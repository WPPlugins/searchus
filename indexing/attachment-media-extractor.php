<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Accumulate media metadata during indexing; call with $flush = true to persist.
 * Avoids per-attachment update_option calls during full reindex.
 */
function fw_si_media_meta_accumulate( string $type = '', int $aid = 0, $value = null, bool $flush = false ): void {
  static $buffer = [ 'media_meta' => [], 'caption_tracks' => [] ];

  if ( ! $flush ) {
    $buffer[ $type ][ $aid ] = $value;
    return;
  }

  if ( ! empty( $buffer['media_meta'] ) ) {
    $existing = get_option( 'fw_si_media_meta_map', [] );
    if ( ! is_array( $existing ) ) { $existing = []; }
    foreach ( $buffer['media_meta'] as $id => $meta ) {
      $existing[ $id ] = $meta;
    }
    update_option( 'fw_si_media_meta_map', $existing, false );
  }

  if ( ! empty( $buffer['caption_tracks'] ) ) {
    $existing = get_option( 'fw_si_caption_tracks_map', [] );
    if ( ! is_array( $existing ) ) { $existing = []; }
    foreach ( $buffer['caption_tracks'] as $id => $tracks ) {
      $existing[ $id ] = $tracks;
    }
    update_option( 'fw_si_caption_tracks_map', $existing, false );
  }

  $buffer = [ 'media_meta' => [], 'caption_tracks' => [] ];
}

/**
 * Apply &lt;video&gt;+&lt;track&gt; rows from the in-request map to zones, caption_tracks, and timing.
 *
 * @param array[]     $map_tracks Parsed track rows.
 * @param int         $aid        Attachment ID.
 * @param string      $src        Attachment URL.
 * @param array       $raw_zones  Mutated.
 * @param array       $caption_tracks Mutated.
 * @param array|null  $media_timing Mutated when array.
 * @param bool        $cc_synced_from_html_map Mutated.
 */
function fw_si_media_apply_cc_from_html_map_tracks(
  array $map_tracks,
  int $aid,
  string $src,
  array &$raw_zones,
  array &$caption_tracks,
  ?array &$media_timing,
  bool &$cc_synced_from_html_map
): void {
  if ( empty( $map_tracks ) ) {
    return;
  }
  $cc_synced_from_html_map = true;
  if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_CC_CAPTURE] SYNC aid=' . $aid . ' attachment_url=' . (string) $src . ' map_tracks=' . wp_json_encode( $map_tracks ) );
  }
  $best_url = '';
  foreach ( $map_tracks as $t ) {
    if ( isset( $t['kind'] ) && $t['kind'] === 'captions' && ! empty( $t['url'] ) ) {
      $best_url = $t['url'];
      break;
    }
  }
  if ( $best_url === '' ) {
    foreach ( $map_tracks as $t ) {
      if ( ! empty( $t['url'] ) ) {
        $best_url = $t['url'];
        break;
      }
    }
  }
  if ( $best_url !== '' && function_exists( 'fw_si_parse_caption_file_to_text' ) ) {
    $body_text = (string) fw_si_parse_caption_file_to_text( $best_url );
    if ( $body_text !== '' ) {
      $raw_zones['captions'] = $body_text;
      // Mirror into body so older API builds (body pool only) still index CC text.
      $raw_zones['body'] = $body_text;
    }
  }
  $caption_tracks = $map_tracks;
  fw_si_media_meta_accumulate( 'caption_tracks', $aid, $caption_tracks );
  if ( is_array( $media_timing ) ) {
    $media_timing['cc_via_map'] = (int) ( $media_timing['cc_via_map'] ?? 0 ) + 1;
  }
  if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_CC] attachment_id=' . $aid . ' HIT via video+track map, tracks=' . count( $caption_tracks ) );
  }
}

/**
 * Build one media extract tuple for a single attachment (same shape as items from fw_si_extract_media_attachments()).
 * Used when an attachment is indexed via the post loop (e.g. attachment in index_post_types, published).
 *
 * @param int          $aid           Attachment post ID.
 * @param array|null   $allowed       Enabled media type strings; null = read from options (same as full extract).
 * @param array|null   $media_timing  Optional. By-ref bucket: keys video_probe (getID3), video_cc (captions only).
 * @param bool         $skip_video_closed_captions When true, skip map/merge/legacy caption discovery (eligible-URL count / pre-content extract only).
 * @return array|null Null if media indexing off, type not allowed, or unsupported mime.
 */
function fw_si_media_extract_tuple_for_attachment( int $aid, ?array $allowed = null, ?array &$media_timing = null, bool $skip_video_closed_captions = false ): ?array {
  if ( ! get_option( 'fw_si_enable_media', true ) ) {
    return null;
  }
  if ( $allowed === null ) {
    $allowed = get_option(
      'fw_si_enabled_media_types',
      fw_si_media_types()
    );
  }
  if ( ! is_array( $allowed ) || empty( $allowed ) ) {
    return null;
  }

  $src = wp_get_attachment_url( $aid );
  if ( ! is_string( $src ) ) {
    $src = '';
  }
  $mime = (string) get_post_mime_type( $aid );
  $media_type = '';
  if ( strpos( $mime, 'image/' ) === 0 ) {
    $media_type = 'image';
  } elseif ( $mime === 'application/pdf' ) {
    $media_type = 'pdf';
  } elseif ( strpos( $mime, 'application/msword' ) === 0 || strpos( $mime, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ) === 0 ) {
    $media_type = 'document';
  } elseif ( strpos( $mime, 'video/' ) === 0 ) {
    $media_type = 'video';
  } elseif ( strpos( $mime, 'audio/' ) === 0 ) {
    $media_type = 'audio';
  } else {
    return null;
  }
  if ( ! in_array( $media_type, $allowed, true ) ) {
    return null;
  }

  $attached_path = get_attached_file( $aid );
  if ( ! is_string( $attached_path ) ) {
    $attached_path = '';
  }

  $alt   = get_post_meta( $aid, '_wp_attachment_image_alt', true );
  $title = get_the_title( $aid );
  $filename = '';
  if ( $src !== '' ) {
    $fn = pathinfo( (string) basename( $src ), PATHINFO_FILENAME );
    $filename = is_string( $fn ) ? $fn : '';
  } elseif ( $attached_path !== '' ) {
    $fn = pathinfo( basename( $attached_path ), PATHINFO_FILENAME );
    $filename = is_string( $fn ) ? $fn : '';
  }
  $filename = $filename !== '' ? str_replace( [ '-', '_' ], ' ', $filename ) : '';
  $parent_id = (int) get_post_field( 'post_parent', $aid );

  $attachment_meta = wp_get_attachment_metadata( $aid );
  $width = 0;
  $height = 0;
  if ( is_array( $attachment_meta ) ) {
    $width = isset( $attachment_meta['width'] ) ? (int) $attachment_meta['width'] : 0;
    $height = isset( $attachment_meta['height'] ) ? (int) $attachment_meta['height'] : 0;
  }

  $file_size_bytes = 0;
  if ( $attached_path !== '' && file_exists( $attached_path ) && is_readable( $attached_path ) ) {
    $file_size_bytes = (int) filesize( $attached_path );
  }

  if ( $media_type === 'video' && ( $width <= 0 || $height <= 0 || $file_size_bytes <= 0 ) && $attached_path !== '' && is_file( $attached_path ) && is_readable( $attached_path ) ) {
    $t_probe = ( is_array( $media_timing ) ) ? microtime( true ) : null;
    $id3 = function_exists( 'fw_si_get_getid3_analyzer' ) ? fw_si_get_getid3_analyzer() : null;
    if ( $id3 !== null ) {
      $id3_data = $id3->analyze( $attached_path );
      if ( is_array( $id3_data ) ) {
        if ( $width <= 0 && ! empty( $id3_data['video']['resolution_x'] ) ) {
          $width = (int) $id3_data['video']['resolution_x'];
        }
        if ( $height <= 0 && ! empty( $id3_data['video']['resolution_y'] ) ) {
          $height = (int) $id3_data['video']['resolution_y'];
        }
        if ( $file_size_bytes <= 0 && ! empty( $id3_data['filesize'] ) ) {
          $file_size_bytes = (int) $id3_data['filesize'];
        }
      }
    }
    if ( is_array( $media_timing ) && $t_probe !== null ) {
      $media_timing['video_probe'] = (float) ( $media_timing['video_probe'] ?? 0 ) + microtime( true ) - $t_probe;
    }
  }
  $path = '';
  if ( $src !== '' ) {
    $pu = wp_parse_url( $src, PHP_URL_PATH );
    $path = is_string( $pu ) ? $pu : '';
  } elseif ( $attached_path !== '' ) {
    $path = '/' . ltrim( str_replace( '\\', '/', $attached_path ), '/' );
  }
  $ext = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
  $format = $ext !== '' ? $ext : strtolower( (string) substr( $mime, strpos( $mime, '/' ) !== false ? strpos( $mime, '/' ) + 1 : 0 ) );

  $poster_url = '';
  if ( $media_type === 'video' ) {
    if ( $parent_id > 0 ) {
      $parent_thumb_id = get_post_thumbnail_id( $parent_id );
      if ( $parent_thumb_id ) {
        $poster_url = (string) wp_get_attachment_image_url( (int) $parent_thumb_id, 'medium' );
      }
    }
  }

  $raw_zones = [];
  if ( is_string( $title ) && trim( $title ) !== '' ) {
    $raw_zones['title'] = trim( $title );
  }
  if ( is_string( $alt ) && trim( $alt ) !== '' ) {
    $raw_zones['alt'] = trim( $alt );
  }
  if ( is_string( $filename ) && trim( $filename ) !== '' ) {
    $raw_zones['filename'] = trim( $filename );
  }
  
  $body_text = '';

  if ( $media_type === 'pdf' && get_option( 'fw_si_include_pdf_body', true ) && is_string( $attached_path ) && $attached_path !== '' && is_readable( $attached_path ) && function_exists( 'fw_si_extract_pdf_text' ) ) {
    $body_text = (string) fw_si_extract_pdf_text( $attached_path );
    if ( $body_text !== '' ) {
      $raw_zones['attachment_body'] = $body_text;
      $raw_zones['body']          = $body_text;
    }
  }

  if ( $media_type === 'document' && get_option( 'fw_si_include_document_body', true ) && is_string( $attached_path ) && $attached_path !== '' && function_exists( 'fw_si_extract_document_text' ) ) {
    $body_text = (string) fw_si_extract_document_text( $attached_path );
    if ( $body_text !== '' ) {
      $raw_zones['attachment_body'] = $body_text;
      $raw_zones['body']          = $body_text;
    }
  }


  // Video CC: only video/* attachments (mime + $media_type === 'video'). Other types skip this entire block.
  $caption_tracks = [];
  if ( ! $skip_video_closed_captions && $media_type === 'video' && get_option( 'fw_si_include_video_closed_captions', false ) ) {
    $t_cc = ( is_array( $media_timing ) ) ? microtime( true ) : null;
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_CC_CAPTURE] media_row aid=' . $aid . ' mime=' . $mime . ' media_type=video attachment_url=' . (string) $src );
    }
    if ( is_array( $media_timing ) ) {
      $media_timing['cc_inspected'] = (int) ( $media_timing['cc_inspected'] ?? 0 ) + 1;
    }
    if ( function_exists( 'fw_si_cc_cheap_debug_media_video_row' ) ) {
      fw_si_cc_cheap_debug_media_video_row( $aid, (string) $src );
    }
    $map_tracks = function_exists( 'fw_si_video_track_map_lookup' ) ? fw_si_video_track_map_lookup( (string) $src ) : null;
    $cc_synced_from_html_map = false;
    if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
      fw_si_cc_pipeline_log(
        'video_cc_enter',
        [
          'aid'          => $aid,
          'url'          => (string) $src,
          'map_pre_hit'  => ( $map_tracks !== null && ! empty( $map_tracks ) ) ? 1 : 0,
          'map_key_ct'   => function_exists( 'fw_si_video_track_map_set' ) ? count( fw_si_video_track_map_set() ) : 0,
        ]
      );
    }
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
      $mk     = function_exists( 'fw_si_video_track_map_set' ) ? fw_si_video_track_map_set() : [];
      $sample = array_slice( array_keys( $mk ), 0, 6 );
      fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] media_lookup aid=' . $aid . ' attachment_src=' . (string) $src . ' map_keys=' . count( $mk ) . ' lookup_nonempty=' . ( $map_tracks !== null && ! empty( $map_tracks ) ? '1' : '0' ) . ' sample_map_keys=' . wp_json_encode( $sample ) );
    }

    if ( $map_tracks !== null && ! empty( $map_tracks ) ) {
      fw_si_media_apply_cc_from_html_map_tracks( $map_tracks, $aid, (string) $src, $raw_zones, $caption_tracks, $media_timing, $cc_synced_from_html_map );
    }

    // Sidecar .vtt/.srt next to the file before any HTTP merge (cheap I/O).
    if ( empty( $caption_tracks ) ) {
      $video_path = get_attached_file( $aid );
      if ( is_string( $video_path ) && $video_path !== '' && is_file( $video_path ) ) {
        $dir  = dirname( $video_path );
        $base = pathinfo( $video_path, PATHINFO_FILENAME );
        $try  = [ $dir . '/' . $base . '.vtt', $dir . '/' . $base . '.srt', $dir . '/captions.vtt', $dir . '/captions.srt' ];
        $single_video_in_dir = function_exists( 'fw_si_count_video_attachments_in_directory' ) ? fw_si_count_video_attachments_in_directory( $dir ) === 1 : false;
        foreach ( $try as $path ) {
          if ( ! is_file( $path ) || ! is_readable( $path ) ) { continue; }
          $bname = basename( $path );
          if ( ( $bname === 'captions.vtt' || $bname === 'captions.srt' ) && ! $single_video_in_dir ) { continue; }
          $raw_file = @file_get_contents( $path );
          if ( $raw_file === false || $raw_file === '' ) { continue; }
          $ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
          if ( $ext === 'vtt' && function_exists( 'fw_si_parse_vtt_to_text' ) ) {
            $text = fw_si_parse_vtt_to_text( $raw_file );
          } elseif ( $ext === 'srt' && function_exists( 'fw_si_parse_srt_to_text' ) ) {
            $text = fw_si_parse_srt_to_text( $raw_file );
          } else {
            $text = '';
          }
          if ( $text !== '' ) {
            $raw_zones['captions'] = $text;
            $raw_zones['body']     = $text;
          }
          $upload_dir = wp_get_upload_dir();
          $base_dir = isset( $upload_dir['basedir'] ) ? rtrim( $upload_dir['basedir'], '/' ) : '';
          $base_url = isset( $upload_dir['baseurl'] ) ? rtrim( $upload_dir['baseurl'], '/' ) : '';
          if ( $base_dir !== '' && $base_url !== '' && strpos( $path, $base_dir ) === 0 ) {
            $caption_tracks = [ [ 'url' => $base_url . substr( $path, strlen( $base_dir ) ), 'kind' => 'captions', 'srclang' => 'en', 'label' => '' ] ];
            fw_si_media_meta_accumulate( 'caption_tracks', $aid, $caption_tracks );
          }
          break;
        }
      }
      $cc_sidecar_filled = ! empty( $caption_tracks )
        || ( isset( $raw_zones['captions'] ) && is_string( $raw_zones['captions'] ) && trim( $raw_zones['captions'] ) !== '' );
      if ( is_array( $media_timing ) && $cc_sidecar_filled ) {
        $media_timing['cc_via_sidecar'] = (int) ( $media_timing['cc_via_sidecar'] ?? 0 ) + 1;
      }
    }
    if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
      fw_si_cc_pipeline_log(
        'after_sidecar',
        [
          'aid'            => $aid,
          'tracks_len'     => count( $caption_tracks ),
          'captions_filled' => ( isset( $raw_zones['captions'] ) && is_string( $raw_zones['captions'] ) && trim( $raw_zones['captions'] ) !== '' ) ? 1 : 0,
        ]
      );
    }

    // HTTP merge: skip for all videos when stored-content scan already proved <video>+<track> works (cheap path).
    $cc_skip_http_after_cheap = function_exists( 'fw_si_cc_stored_content_video_map_proven' ) && fw_si_cc_stored_content_video_map_proven();

    // HTTP merge fetch only when stored post_content / Elementor meta contains both this file and a <track> tag.
    if ( empty( $caption_tracks ) && ! $cc_skip_http_after_cheap && function_exists( 'fw_si_cc_merge_map_from_attachment_parent_fetch' ) ) {
      $suggests = function_exists( 'fw_si_cc_stored_content_suggests_html_track_for_attachment' )
        ? fw_si_cc_stored_content_suggests_html_track_for_attachment( $aid, (string) $src )
        : true;
      $try_merge = ! function_exists( 'fw_si_cc_stored_content_suggests_html_track_for_attachment' ) || $suggests;
      if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
        fw_si_cc_pipeline_log(
          'merge_gate',
          [
            'aid'              => $aid,
            'stored_suggests'  => $suggests ? 1 : 0,
            'will_run_merge'   => $try_merge ? 1 : 0,
          ]
        );
      }
      if ( $try_merge ) {
        if ( is_array( $media_timing ) ) {
          $media_timing['cc_parent_merge_calls'] = (int) ( $media_timing['cc_parent_merge_calls'] ?? 0 ) + 1;
          fw_si_cc_merge_map_from_attachment_parent_fetch( $aid, (string) $src, $media_timing );
        } else {
          fw_si_cc_merge_map_from_attachment_parent_fetch( $aid, (string) $src );
        }
        $map_tracks = function_exists( 'fw_si_video_track_map_lookup' ) ? fw_si_video_track_map_lookup( (string) $src ) : null;
        if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
          fw_si_cc_pipeline_log(
            'after_merge_fetch',
            [
              'aid'         => $aid,
              'map_hit'     => ( $map_tracks !== null && ! empty( $map_tracks ) ) ? 1 : 0,
              'track_rows'  => ( $map_tracks !== null && is_array( $map_tracks ) ) ? count( $map_tracks ) : 0,
            ]
          );
        }
        if ( $map_tracks !== null && ! empty( $map_tracks ) ) {
          fw_si_media_apply_cc_from_html_map_tracks( $map_tracks, $aid, (string) $src, $raw_zones, $caption_tracks, $media_timing, $cc_synced_from_html_map );
        }
      }
    } elseif ( empty( $caption_tracks ) && $cc_skip_http_after_cheap && is_array( $media_timing ) ) {
      $media_timing['cc_merge_skipped_cheap_proven'] = (int) ( $media_timing['cc_merge_skipped_cheap_proven'] ?? 0 ) + 1;
    }

    if ( empty( $caption_tracks ) && ! $cc_skip_http_after_cheap ) {
      if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
        fw_si_cc_pipeline_log( 'legacy_enter', [ 'aid' => $aid ] );
      }
      if ( function_exists( 'fw_si_get_video_caption_text' ) ) {
        $body_text = (string) fw_si_get_video_caption_text( $aid, (string) $src );
        if ( $body_text !== '' ) {
          $raw_zones['captions'] = $body_text;
          $raw_zones['body']     = $body_text;
        }
      }
      if ( function_exists( 'fw_si_get_video_caption_urls' ) ) {
        $caption_tracks = fw_si_get_video_caption_urls( $aid, (string) $src );
        if ( ! empty( $caption_tracks ) ) {
          fw_si_media_meta_accumulate( 'caption_tracks', $aid, $caption_tracks );
        }
      }
      if ( is_array( $media_timing ) ) {
        $media_timing['cc_via_legacy'] = (int) ( $media_timing['cc_via_legacy'] ?? 0 ) + 1;
      }
      if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        fw_si_plugin_diagnostic_log( '[FW_SI_CC] attachment_id=' . $aid . ' legacy fallback, tracks=' . count( $caption_tracks ) );
      }
    } elseif ( empty( $caption_tracks ) && $cc_skip_http_after_cheap && is_array( $media_timing ) ) {
      $media_timing['cc_legacy_skipped_cheap_proven'] = (int) ( $media_timing['cc_legacy_skipped_cheap_proven'] ?? 0 ) + 1;
    }
    if ( function_exists( 'fw_si_cc_pipeline_log' ) ) {
      $captions_on = isset( $raw_zones['captions'] ) && is_string( $raw_zones['captions'] ) && trim( $raw_zones['captions'] ) !== '';
      fw_si_cc_pipeline_log(
        'video_cc_exit',
        [
          'aid'         => $aid,
          'tracks_len'  => count( $caption_tracks ),
          'html_map'    => $cc_synced_from_html_map ? 1 : 0,
          'has_captions_zone' => $captions_on ? 1 : 0,
        ]
      );
    }
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! $cc_synced_from_html_map ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_CC_CAPTURE] NO_MAP_SYNC aid=' . $aid . ' attachment_url=' . (string) $src . ' mime=' . $mime . ' (video URL did not match any HTML video src key in map after lookup/merge)' );
    }
    if ( is_array( $media_timing ) ) {
      $cc_has = ! empty( $caption_tracks ) || ( isset( $raw_zones['captions'] ) && is_string( $raw_zones['captions'] ) && $raw_zones['captions'] !== '' );
      if ( $cc_has ) {
        $media_timing['cc_with_captions'] = (int) ( $media_timing['cc_with_captions'] ?? 0 ) + 1;
      }
    }
    if ( is_array( $media_timing ) && $t_cc !== null ) {
      $media_timing['video_cc'] = (float) ( $media_timing['video_cc'] ?? 0 ) + microtime( true ) - $t_cc;
    }
  }

  if ( empty( $raw_zones ) && $format !== '' && ctype_alpha( $format ) && strlen( $format ) >= 2 ) {
    $raw_zones['format'] = $format;
  }
  if ( empty( $raw_zones ) ) {
    $raw_zones['title'] = 'media-attachment-' . (int) $aid;
  }

  $media_title = $alt ?: $title ?: $filename ?: ucfirst( $media_type );

  fw_si_media_meta_accumulate( 'media_meta', $aid, [
    'width'           => $width > 0 ? $width : 0,
    'height'          => $height > 0 ? $height : 0,
    'file_size_bytes' => $file_size_bytes > 0 ? $file_size_bytes : 0,
    'mime'            => $mime,
    'format'          => $format,
  ] );

  $taxonomies = [];
  if ( function_exists( 'fw_si_indexed_post_taxonomies' ) ) {
    $taxonomies = fw_si_indexed_post_taxonomies( (int) $aid );
    if ( $parent_id > 0 ) {
      $parent_taxonomies = fw_si_indexed_post_taxonomies( $parent_id );
      foreach ( $parent_taxonomies as $taxonomy => $term_slugs ) {
        $existing = isset( $taxonomies[ $taxonomy ] ) && is_array( $taxonomies[ $taxonomy ] )
          ? $taxonomies[ $taxonomy ]
          : [];
        $taxonomies[ $taxonomy ] = array_values( array_unique( array_merge( $existing, $term_slugs ) ) );
      }
    }
  }

  return [
    'id'         => "media:attachment:{$aid}",
    'type'       => $media_type,
    'media_type' => $media_type,
    'parent'     => $parent_id,
    'vertical'   => 'media',
    'title'      => $media_title,
    'raw_zones'  => $raw_zones,
    'keywords'   => [ 'absolute' => [] ],
    'meta'       => [
      'url'   => $src,
      'image' => $media_type === 'image' ? $src : '',
      'alt'   => $alt,
      'mime'  => $mime,
      'format' => $format,
      'width' => $width > 0 ? $width : null,
      'height' => $height > 0 ? $height : null,
      'file_size_bytes' => $file_size_bytes > 0 ? $file_size_bytes : null,
      'poster_url' => $poster_url,
      'caption_tracks' => ! empty( $caption_tracks ) ? wp_json_encode( $caption_tracks ) : null,
      'taxonomies' => $taxonomies,
    ],
  ];
}

/**
 * Extract media attachments for indexing (image/pdf/document/video/audio)
 *
 * Performance: With WP_DEBUG, logs Media timing: loop= (wall time for every attachment: images,
 * PDFs, documents, audio, video getID3 probe, video CC branch). video_probe= getID3 analyze only;
 * video_cc= HTML merge fetch + map lookup, sidecar files, legacy caption discovery — not the rest of
 * the media loop.
 *
 * @param bool $reset_cache               Clear static cache.
 * @param bool $skip_video_closed_captions Skip video CC (map/HTTP/sidecar/legacy) — use for fw_si_count_eligible_index_urls() before content loop has filled the track map.
 * @return array[] Media index entries
 */
function fw_si_extract_media_attachments( bool $reset_cache = false, bool $skip_video_closed_captions = false ): array {
  static $cached_result = null;
  static $cached_skip_cc = null;
  if ( $reset_cache ) {
    $cached_result  = null;
    $cached_skip_cc = null;
    return [];
  }
  if ( $cached_result !== null && $cached_skip_cc === $skip_video_closed_captions ) {
    return $cached_result;
  }

  // =====================================================
  // MEDIA TYPE / GLOBAL MEDIA GUARDS (EARLY EXIT)
  // =====================================================

  // Global media toggle (future-proofing)
  if ( ! get_option( 'fw_si_enable_media', true ) ) {
    $cached_result = [];
    return [];
  }

  // Per-media-type toggle
  $allowed = get_option(
    'fw_si_enabled_media_types',
    fw_si_media_types() // default = all enabled
  );

  if ( ! is_array( $allowed ) || empty( $allowed ) ) {
    return [];
  }

  $media = [];

  $t_query = microtime( true );
  $attachments = get_posts([
    'post_type'      => 'attachment',
    'post_status'    => 'inherit',
    'posts_per_page' => -1,
    'fields'         => 'ids',
  ]);
  $t_query = microtime( true ) - $t_query;

  $t_prime = microtime( true );
  if ( ! empty( $attachments ) ) {
    _prime_post_caches( $attachments, true, false );
  }
  $t_prime = microtime( true ) - $t_prime;

  $media_timing = [
    'video_probe'                    => 0.0,
    'video_cc'                       => 0.0,
    'cc_inspected'                   => 0,
    'cc_via_map'                     => 0,
    'cc_via_sidecar'                 => 0,
    'cc_via_legacy'                  => 0,
    'cc_with_captions'               => 0,
    'cc_parent_merge_calls'          => 0,
    'cc_parent_http'                 => 0,
    'cc_merge_skipped_cheap_proven'  => 0,
    'cc_legacy_skipped_cheap_proven' => 0,
  ];
  $t_loop = microtime( true );
  foreach ( $attachments as $aid ) {
    $tuple = fw_si_media_extract_tuple_for_attachment( (int) $aid, $allowed, $media_timing, $skip_video_closed_captions );
    if ( $tuple !== null ) {
      $media[] = $tuple;
    }
  }
  $t_loop = microtime( true ) - $t_loop;

  fw_si_media_meta_accumulate( '', 0, null, true );

  if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
    $vp = round( (float) ( $media_timing['video_probe'] ?? 0 ), 3 );
    fw_si_plugin_diagnostic_log( '[FW_SI] Media timing: query=' . round( $t_query, 3 ) . 's prime=' . round( $t_prime, 3 ) . 's loop=' . round( $t_loop, 3 ) . 's video_probe=' . $vp . 's items=' . count( $attachments ) . ' (loop=all attachments; video_probe=getID3 only)' );
    $n_in = (int) ( $media_timing['cc_inspected'] ?? 0 );
    if ( $n_in > 0 ) {
      $vc  = round( (float) ( $media_timing['video_cc'] ?? 0 ), 3 );
      $msg = '[FW_SI] Video CC summary: videos_checked=' . $n_in
        . ' processing_s=' . $vc
        . ' via_map=' . (int) ( $media_timing['cc_via_map'] ?? 0 )
        . ' via_sidecar=' . (int) ( $media_timing['cc_via_sidecar'] ?? 0 )
        . ' full_fallback=' . (int) ( $media_timing['cc_via_legacy'] ?? 0 )
        . ' parent_merge_tries=' . (int) ( $media_timing['cc_parent_merge_calls'] ?? 0 )
        . ' parent_page_http=' . (int) ( $media_timing['cc_parent_http'] ?? 0 )
        . ' skip_merge_cheap_proven=' . (int) ( $media_timing['cc_merge_skipped_cheap_proven'] ?? 0 )
        . ' skip_legacy_cheap_proven=' . (int) ( $media_timing['cc_legacy_skipped_cheap_proven'] ?? 0 )
        . ' with_caption_body_or_tracks=' . (int) ( $media_timing['cc_with_captions'] ?? 0 );
      fw_si_plugin_diagnostic_log( $msg );
    }
  }

  $cached_result  = $media;
  $cached_skip_cc = $skip_video_closed_captions;
  return $media;
}