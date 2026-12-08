<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Payload-driven SERP content block 
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The search as typed with the words the service left out crossed out ("red <del>ferari</del>"), for the heading.
 *
 * @param string             $query   Search as typed.
 * @param array<string,true> $dropped Lowercase words left out (they match nothing in this search).
 * @return string HTML (escaped).
 */
function fw_si_serp_query_with_dropped_html( string $query, array $dropped ): string {
  $out = [];
  foreach ( preg_split( '/\s+/', trim( $query ) ) as $word ) {
    if ( $word === '' ) {
      continue;
    }
    if ( isset( $dropped[ strtolower( $word ) ] ) ) {
      $out[] = '<del class="fw-si-serp-dropped-word">' . esc_html( $word ) . '</del><span class="screen-reader-text"> ' . esc_html__( '(no results)', 'searchus' ) . '</span>';
    } else {
      $out[] = esc_html( $word );
    }
  }
  return implode( ' ', $out );
}

/**
 * Typed words replaced by a spelling/partial fix ("shoe" when results are for "shot").
 * Used to cross them out in the search box; not the same as spell_dropped (unmatched words).
 *
 * @return string[]
 */
function fw_si_serp_spell_replaced_words( string $original, string $suggestion ): array {
  $suggestion_keys = [];
  foreach ( preg_split( '/\s+/', strtolower( trim( $suggestion ) ) ) as $word ) {
    if ( $word !== '' ) {
      $suggestion_keys[ $word ] = true;
    }
  }
  $out = [];
  foreach ( preg_split( '/\s+/', trim( $original ) ) as $word ) {
    if ( $word !== '' && empty( $suggestion_keys[ strtolower( $word ) ] ) ) {
      $out[] = $word;
    }
  }
  return $out;
}

/**
 * "Did you mean A, B or C?" for the other words the service offered after a spelling fix (each has results).
 *
 * @param string[] $links Up to three link HTML strings, already escaped.
 * @return string HTML, or '' when there are none.
 */
function fw_si_serp_did_you_mean_html( array $links ): string {
  $links = array_values( array_slice( $links, 0, 3 ) );
  if ( ! $links ) {
    return '';
  }
  if ( count( $links ) === 1 ) {
    $list = $links[0];
  } elseif ( count( $links ) === 2 ) {
    /* translators: 1, 2: other search words the visitor may have meant (links) */
    $list = sprintf( esc_html__( '%1$s or %2$s', 'searchus' ), $links[0], $links[1] );
  } else {
    /* translators: 1, 2, 3: other search words the visitor may have meant (links) */
    $list = sprintf( esc_html__( '%1$s, %2$s or %3$s', 'searchus' ), $links[0], $links[1], $links[2] );
  }
  /* translators: %s: one to three other search words the visitor may have meant (links) */
  return sprintf( esc_html__( 'Did you mean %s?', 'searchus' ), $list );
}

/**
 * Normalize candidate media URL (wrapper for shared hero extractor).
 *
 * @param string $url Raw URL.
 * @return string
 */
function fw_si_serp_normalize_media_url( string $url ): string {
  return function_exists( 'fw_si_hero_normalize_media_url' ) ? fw_si_hero_normalize_media_url( $url ) : trim( stripslashes( str_replace( '\/', '/', trim( fw_si_decode_extracted_text( $url ) ) ) ) );
}

/**
 * Whether a candidate URL is image-like (wrapper for shared hero extractor).
 *
 * @param string $url Candidate URL.
 * @return bool
 */
function fw_si_serp_is_image_like_url( string $url ): bool {
  return function_exists( 'fw_si_hero_is_image_like_url' ) ? fw_si_hero_is_image_like_url( $url ) : false;
}

/**
 * When attachment mime_type is empty or wrong, infer media modal kind from the file URL extension.
 *
 * @param string $url Direct file URL (e.g. uploads path).
 * @return string One of pdf, document, video, audio, or ''.
 */
function fw_si_serp_infer_attachment_media_modal_kind_from_url( string $url ): string {
  $path_raw = wp_parse_url( $url, PHP_URL_PATH );
  $path     = is_string( $path_raw ) ? $path_raw : '';
  if ( $path === '' ) {
    return '';
  }
  $ext = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
  if ( $ext === '' ) {
    return '';
  }
  static $video_exts = [ 'webm', 'mp4', 'm4v', 'mpeg', 'mpg', 'mov', 'ogv', 'avi', 'mkv', '3gp', '3g2' ];
  static $audio_exts = [ 'mp3', 'wav', 'm4a', 'aac', 'flac', 'opus', 'wma', 'oga', 'ogg' ];
  static $pdf_exts   = [ 'pdf' ];
  static $doc_exts   = [ 'doc', 'docx' ];
  if ( in_array( $ext, $video_exts, true ) ) {
    return 'video';
  }
  if ( in_array( $ext, $audio_exts, true ) ) {
    return 'audio';
  }
  if ( in_array( $ext, $pdf_exts, true ) ) {
    return 'pdf';
  }
  if ( in_array( $ext, $doc_exts, true ) ) {
    return 'document';
  }
  return '';
}

/**
 * Prefer the direct attachment file URL for media modal / preview fetches.
 *
 * Attachment permalinks are often rewritten by SEO plugins (e.g. Rank Math) into HTML
 * pages. Putting those into img/video/iframe src leaves a blank preview pane.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $fallback_url  URL to use when the file URL is unavailable.
 * @return string
 */
function fw_si_serp_media_modal_file_url( int $attachment_id, string $fallback_url = '' ): string {
  if ( $attachment_id > 0 ) {
    $file_url = wp_get_attachment_url( $attachment_id );
    if ( is_string( $file_url ) && $file_url !== '' ) {
      return $file_url;
    }
  }
  return $fallback_url;
}

/**
 * Resolve a candidate result URL into a safe media-modal fetch URL.
 *
 * Keeps embed URLs and already-direct file URLs. When the candidate maps to a WP
 * attachment, prefers wp_get_attachment_url().
 *
 * @param string $candidate_url Result / permalink / file URL from the payload.
 * @param string $modal_kind    data-media-modal kind (video_embed is left unchanged).
 * @return string
 */
function fw_si_serp_resolve_media_modal_url( string $candidate_url, string $modal_kind = '' ): string {
  if ( $candidate_url === '' || $modal_kind === 'video_embed' ) {
    return $candidate_url;
  }
  if ( fw_si_serp_infer_attachment_media_modal_kind_from_url( $candidate_url ) !== '' ) {
    return $candidate_url;
  }
  if ( function_exists( 'fw_si_serp_is_image_like_url' ) && fw_si_serp_is_image_like_url( $candidate_url ) ) {
    return $candidate_url;
  }
  $aid = 0;
  if ( function_exists( 'url_to_postid' ) ) {
    $aid = (int) url_to_postid( $candidate_url );
  }
  if ( $aid <= 0 && function_exists( 'attachment_url_to_postid' ) ) {
    $aid = (int) attachment_url_to_postid( $candidate_url );
  }
  if ( $aid > 0 && get_post_type( $aid ) === 'attachment' ) {
    return fw_si_serp_media_modal_file_url( $aid, $candidate_url );
  }
  return $candidate_url;
}

/**
 * Extract first image URL from HTML markup.
 *
 * @param string $html HTML content.
 * @return string
 */
function fw_si_serp_extract_first_img_url( string $html ): string {
  if ( $html === '' ) {
    return '';
  }
  if ( preg_match( '/<img\s[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
    $url = fw_si_serp_normalize_media_url( $m[1] );
    return fw_si_serp_is_image_like_url( $url ) ? $url : '';
  }
  return '';
}

/**
 * Extract first CSS background image URL (wrapper for shared hero extractor).
 *
 * @param string $html HTML or shortcode content.
 * @return string
 */
function fw_si_serp_extract_first_background_image_url( string $html ): string {
  return function_exists( 'fw_si_hero_extract_first_background_image_url' ) ? fw_si_hero_extract_first_background_image_url( $html ) : '';
}

/**
 * Extract first hero-style image URL from builder sources (wrapper for shared hero extractor).
 * SERP fallback when index meta has no hero; uses cached content when provided.
 *
 * @param int    $post_id Post ID.
 * @param string $rendered_content Content after the_content filters.
 * @param string $raw_content Raw post_content.
 * @return string
 */
function fw_si_serp_extract_hero_image_url( int $post_id, string $rendered_content, string $raw_content ): string {
  if ( function_exists( 'fw_si_hero_extract_for_post' ) ) {
    $elementor = ( $raw_content !== '' || $rendered_content !== '' ) ? get_post_meta( $post_id, '_elementor_data', true ) : null;
    return fw_si_hero_extract_for_post( $post_id, [
      'rendered_content' => $rendered_content !== '' ? $rendered_content : null,
      'raw_content'      => $raw_content !== '' ? $raw_content : null,
      'elementor_data'   => is_string( $elementor ) ? $elementor : null,
    ] );
  }
  return '';
}

/**
 * Extract first video URL from HTML/raw content for client-side frame preview.
 *
 * @param string $html HTML or raw content.
 * @return string
 */
function fw_si_serp_extract_first_video_url( string $html ): string {
  if ( $html === '' ) {
    return '';
  }
  $decoded = fw_si_decode_extracted_text( $html );

  if ( preg_match( '/<(?:video|source)\s[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $decoded, $m ) ) {
    return fw_si_serp_normalize_media_url( $m[1] );
  }
  if ( preg_match( '/https?:\/\/[^\s"\']+\.(?:mp4|webm|ogv|mov)(?:\?[^\s"\']*)?/i', $decoded, $m ) ) {
    return fw_si_serp_normalize_media_url( $m[0] );
  }

  return '';
}

/**
 * Split plain text into sentence-like chunks.
 *
 * @param string $text Source text.
 * @return array<int, string>
 */
function fw_si_serp_split_sentences( string $text ): array {
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );
  if ( $text === '' ) {
    return [];
  }

  // Protect common abbreviations so sentence splitting doesn't break addresses (e.g., "W. State St.").
  $text = preg_replace( '/\b([NSEW])\./', '$1__DOT__', $text );
  $text = str_ireplace(
    [ 'St.', 'Ave.', 'Rd.', 'Dr.', 'Ste.', 'No.' ],
    [ 'St__DOT__', 'Ave__DOT__', 'Rd__DOT__', 'Dr__DOT__', 'Ste__DOT__', 'No__DOT__' ],
    $text
  );

  $parts = preg_split( '/(?<=[\.\!\?])\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
  if ( ! is_array( $parts ) ) {
    return [];
  }
  $out = [];
  foreach ( $parts as $part ) {
    $part = str_replace( '__DOT__', '.', $part );
    $part = trim( (string) $part );
    if ( $part === '' ) {
      continue;
    }
    $out[] = $part;
  }

  // Merge orphan directional fragments (e.g., "9201 W." or "Address: 9201 W.") with following street sentence.
  $merged = [];
  for ( $i = 0; $i < count( $out ); $i++ ) {
    $current = $out[ $i ];
    if ( preg_match( '/^(?:[A-Za-z ]+:\s*)?\d{2,6}\s+[NSEW]\.$/i', $current ) && isset( $out[ $i + 1 ] ) ) {
      $merged[] = trim( $current . ' ' . $out[ $i + 1 ] );
      $i++;
      continue;
    }
    $merged[] = $current;
  }
  if ( ! empty( $merged ) ) {
    return $merged;
  }
  return $out;
}

/**
 * Reject sentence fragments that look like code/shortcodes/junk.
 *
 * @param string $sentence Candidate sentence.
 * @return bool
 */
function fw_si_serp_is_noise_sentence( string $sentence ): bool {
  $s = trim( $sentence );
  if ( $s === '' ) {
    return true;
  }
  if ( preg_match( '/\[(?:\/)?[a-z0-9_-]+/i', $s ) ) {
    return true;
  }
  if ( preg_match( '/(?:mkd_|vc_|wpb_|css=|el_class=|content_width=|content_aligment=)/i', $s ) ) {
    return true;
  }
  if ( preg_match( '/(?:\{|\}|\=\>|<\/?[a-z]+[^>]*>)/i', $s ) ) {
    return true;
  }
  if ( preg_match( '/(?:https?:\/\/|www\.)\S+/i', $s ) ) {
    return true;
  }
  // Exclude address/location/contact fragments from SERP excerpts.
  if ( preg_match( '/\b(?:address|suite|ste\.?|unit|floor|service area|phone|email|zip|postal|po box)\b/i', $s ) ) {
    return true;
  }
  if ( preg_match( '/\b\d{2,6}\s+[a-z0-9\.\-\' ]+(?:st|street|ave|avenue|rd|road|blvd|boulevard|dr|drive|ln|lane|way|ct|court|pkwy|parkway)\b/i', $s ) ) {
    return true;
  }
  if ( preg_match( '/\b[A-Z][a-z]+,\s*[A-Z]{2}\s*\d{5}(?:-\d{4})?\b/', $s ) ) {
    return true;
  }
  return false;
}

/**
 * Extract cleaned text from a post using existing exclusion rules.
 *
 * @param int $post_id Post ID.
 * @param int $max_chars Max chars.
 * @return string
 */
function fw_si_serp_get_clean_text_from_post_with_exclusions( int $post_id, int $max_chars = 600 ): string {
  $post = get_post( $post_id );
  if ( ! $post || ! is_string( $post->post_content ) || trim( $post->post_content ) === '' ) {
    return '';
  }

  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
  $html = (string) apply_filters( 'the_content', $post->post_content );
  if ( $html === '' ) {
    return '';
  }

  if ( class_exists( 'DOMDocument' ) && function_exists( 'fw_si_strip_excluded_nodes' ) ) {
    libxml_use_internal_errors( true );
    $dom = new DOMDocument();
    $loaded = $dom->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>' );
    if ( $loaded ) {
      fw_si_strip_excluded_nodes( $dom );
      $body_nodes = $dom->getElementsByTagName( 'body' );
      if ( $body_nodes->length > 0 ) {
        $body_html = '';
        foreach ( $body_nodes->item(0)->childNodes as $child ) {
          $body_html .= $dom->saveHTML( $child );
        }
        $html = $body_html !== '' ? $body_html : $html;
      }
    }
    libxml_clear_errors();
  }

  if ( function_exists( 'fw_si_strip_headings_and_links_from_html' ) ) {
    $html = fw_si_strip_headings_and_links_from_html( $html );
  }

  $text = trim( wp_strip_all_tags( $html ) );
  $text = preg_replace( '/\s+/', ' ', $text );
  if ( $text === '' ) {
    return '';
  }

  if ( function_exists( 'fw_si_trim_serp_description' ) ) {
    return fw_si_trim_serp_description( $text, $max_chars );
  }
  return $text;
}

/**
 * Build a single canonical excerpt text shared by all length modes.
 * UI mode differences are handled only by line clamp (1/2/4).
 *
 * @param int    $post_id      Post ID.
 * @param string $excerpt_text Indexed excerpt text.
 * @param string $length_mode  short|medium|long (kept for signature compatibility).
 * @return string
 */
function fw_si_serp_get_excerpt_for_length_mode( int $post_id, string $excerpt_text, string $length_mode ): string {
  $clean_text = function ( string $value ): string {
    if ( function_exists( 'fw_si_trim_serp_description' ) ) {
      return fw_si_trim_serp_description( $value, 900 );
    }
    $value = trim( wp_strip_all_tags( $value ) );
    return preg_replace( '/\s+/', ' ', $value );
  };
  $normalize = function ( string $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9]+/i', '', $value ) );
  };
  $strlen_fn = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
  $target_chars = 650;

  // Start with the indexed excerpt (from live page meta description at index time).
  $base = $clean_text( $excerpt_text );
  if ( $base === '' ) {
    $base = '';
  }

  $base_len = call_user_func( $strlen_fn, $base );

  // If the excerpt already meets the target, return it as-is.
  if ( $base_len >= $target_chars ) {
    if ( $base !== '' && ! preg_match( '/[\.!\?]$/', $base ) ) {
      $base .= '.';
    }
    return $base;
  }

  // Excerpt is short — top up with fallback text only (no post meta at query time).
  $fallback_raw = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_fallback_text', '' ) : '';
  $fallback_text = is_string( $fallback_raw ) ? $clean_text( $fallback_raw ) : '';

  if ( $fallback_text === '' ) {
    if ( $base !== '' && ! preg_match( '/[\.!\?]$/', $base ) ) {
      $base .= '.';
    }
    return $base;
  }

  $fallback_sentences = [];
  foreach ( fw_si_serp_split_sentences( $fallback_text ) as $sentence ) {
    if ( fw_si_serp_is_noise_sentence( $sentence ) ) {
      continue;
    }
    $fallback_sentences[] = trim( $sentence );
  }
  $fallback_count = count( $fallback_sentences );
  if ( $fallback_count === 0 ) {
    if ( $base !== '' && ! preg_match( '/[\.!\?]$/', $base ) ) {
      $base .= '.';
    }
    return $base;
  }

  // Build from excerpt sentences first, then append fallback sentences
  // (deterministic rotation by post_id so adjacent results vary).
  $selected = [];
  $taken    = [];
  if ( $base !== '' ) {
    foreach ( fw_si_serp_split_sentences( $base ) as $sentence ) {
      $sentence = trim( $sentence );
      if ( $sentence === '' || fw_si_serp_is_noise_sentence( $sentence ) ) {
        continue;
      }
      $key = $normalize( $sentence );
      if ( $key === '' || isset( $taken[ $key ] ) ) {
        continue;
      }
      $selected[] = $sentence;
      $taken[ $key ] = true;
    }
  }

  $offset = abs( crc32( (string) $post_id ) ) % $fallback_count;
  for ( $i = 0; $i < $fallback_count; $i++ ) {
    $idx = ( $offset + $i ) % $fallback_count;
    $candidate = $fallback_sentences[ $idx ];
    $key = $normalize( $candidate );
    if ( $key === '' || isset( $taken[ $key ] ) ) {
      continue;
    }
    $selected[] = $candidate;
    $taken[ $key ] = true;
    $built = trim( implode( ' ', $selected ) );
    if ( call_user_func( $strlen_fn, $built ) >= $target_chars ) {
      break;
    }
  }

  if ( empty( $selected ) ) {
    return '';
  }

  $built = trim( implode( ' ', $selected ) );
  if ( $built !== '' && ! preg_match( '/[\.!\?]$/', $built ) ) {
    $built .= '.';
  }
  return $built;
}

/**
 * Verify an attachment is actually referenced in its parent content.
 * This avoids showing "Go to page" when parent linkage exists but no on-page usage.
 *
 * @param int $attachment_id Attachment ID.
 * @param int $parent_id     Parent post ID.
 * @return bool
 */
function fw_si_serp_attachment_has_verified_container_page( int $attachment_id, int $parent_id ): bool {
  if ( $attachment_id <= 0 || $parent_id <= 0 ) {
    return false;
  }

  $parent = get_post( $parent_id );
  if ( ! $parent || ! is_string( $parent->post_content ) || trim( $parent->post_content ) === '' ) {
    return false;
  }

  $raw_content = (string) $parent->post_content;
  $attachment_url = wp_get_attachment_url( $attachment_id );
  $search_haystacks = [ $raw_content ];

  if ( function_exists( 'apply_filters' ) ) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $rendered = (string) apply_filters( 'the_content', $raw_content );
    if ( $rendered !== '' ) {
      $search_haystacks[] = $rendered;
    }
  }

  $id_markers = [
    'wp-image-' . $attachment_id,
    '"id":' . $attachment_id,
    '"attachment_id":' . $attachment_id,
    '[gallery ids="' . $attachment_id,
  ];

  foreach ( $search_haystacks as $haystack ) {
    foreach ( $id_markers as $marker ) {
      if ( strpos( $haystack, $marker ) !== false ) {
        return true;
      }
    }
    if ( is_string( $attachment_url ) && $attachment_url !== '' ) {
      if ( strpos( $haystack, $attachment_url ) !== false ) {
        return true;
      }
      $normalized_url = str_replace( '\/', '/', $attachment_url );
      if ( $normalized_url !== $attachment_url && strpos( $haystack, $normalized_url ) !== false ) {
        return true;
      }
    }
  }

  return false;
}

/**
 * Title-case text while preserving short acronyms (e.g. SEO, PDF, RevOps).
 *
 * @param string $text Raw title.
 * @return string
 */
function fw_si_serp_title_case_preserve_acronyms( string $text ): string {
  $text = str_replace( [ '-', '_' ], ' ', $text );
  $text = trim( preg_replace( '/\s+/', ' ', $text ) );
  if ( $text === '' ) {
    return '';
  }

  $parts = preg_split( '/(\s+|-)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
  if ( ! is_array( $parts ) ) {
    return $text;
  }

  foreach ( $parts as $i => $part ) {
    if ( trim( $part ) === '' || $part === '-' ) {
      continue;
    }
    if ( preg_match( '/[0-9]/', $part ) ) {
      continue;
    }
    if ( preg_match( '/^[A-Z]{2,6}$/', $part ) ) {
      continue;
    }
    if ( preg_match( '/^[A-Z][a-z]+(?:[A-Z][a-z]+)+$/', $part ) ) {
      continue;
    }
    $parts[ $i ] = ucfirst( strtolower( $part ) );
  }

  return implode( '', $parts );
}

/**
 * Human-readable file size.
 *
 * @param int $bytes Raw bytes.
 * @return string
 */
function fw_si_serp_human_bytes( int $bytes ): string {
  if ( $bytes <= 0 ) {
    return '';
  }
  if ( function_exists( 'size_format' ) ) {
    return strtoupper( (string) size_format( $bytes, 1 ) );
  }
  $units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
  $size = (float) $bytes;
  $u = 0;
  while ( $size >= 1024 && $u < count( $units ) - 1 ) {
    $size /= 1024;
    $u++;
  }
  return strtoupper( round( $size, 1 ) . $units[ $u ] );
}

/**
 * Build media metadata line for card subtitle.
 *
 * @param string $media_type Media type.
 * @param array  $meta       Result metadata.
 * @return string
 */
function fw_si_serp_build_media_meta_line( string $media_type, array $meta ): string {
  $parts = [];

  $width = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
  $height = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
  if ( in_array( $media_type, [ 'image', 'video', 'embed' ], true ) && $width > 0 && $height > 0 ) {
    $parts[] = $width . 'x' . $height;
  }

  $size_text = fw_si_serp_human_bytes( isset( $meta['file_size_bytes'] ) ? (int) $meta['file_size_bytes'] : 0 );
  if ( $size_text !== '' ) {
    $parts[] = $size_text;
  }

  $format = strtoupper( trim( (string) ( $meta['format'] ?? '' ) ) );
  if ( $format === '' && ! empty( $meta['mime'] ) ) {
    $mime = (string) $meta['mime'];
    $slash_pos = strpos( $mime, '/' );
    if ( $slash_pos !== false ) {
      $format = strtoupper( substr( $mime, $slash_pos + 1 ) );
    }
  }
  if ( $format !== '' ) {
    $parts[] = $format;
  }

  $line = implode( ' | ', $parts );
  if ( $line === '' && $media_type === 'video_embed' ) {
    return __( 'Embed', 'searchus' );
  }
  return $line;
}

/**
 * Short formatted price for Buy Now / Buy product button labels (current price only).
 *
 * @param array<string,mixed> $meta Result row meta.
 */
function fw_si_serp_product_button_price_text( array $meta ): string {
  $text = trim( (string) ( $meta['product_price_text'] ?? '' ) );
  if ( $text !== '' && stripos( $text, 'original price' ) === false && stripos( $text, 'current price' ) === false ) {
    return $text;
  }

  $sources = array_filter( [ $text, trim( wp_strip_all_tags( (string) ( $meta['product_price_html'] ?? '' ) ) ) ] );
  foreach ( $sources as $source ) {
    if ( preg_match( '/Current price is:\s*([$£€¥]\s*\d[\d,]*(?:\.\d{2})?)/i', $source, $match ) ) {
      return trim( (string) $match[1] );
    }
  }

  foreach ( $sources as $source ) {
    if ( preg_match_all( '/[$£€¥]\s*\d[\d,]*(?:\.\d{2})?/', $source, $matches ) && ! empty( $matches[0] ) ) {
      return trim( (string) end( $matches[0] ) );
    }
  }

  return $text;
}

/**
 * Resolve product CTA from indexed meta (legacy indexes without product_cta still work).
 *
 * @param array<string,mixed> $meta Result row meta.
 * @return array{type:string,url:string,label:string,show:bool}
 */
function fw_si_serp_resolve_product_cta( array $meta ): array {
  $price_text = fw_si_serp_product_button_price_text( $meta );

  $cta = isset( $meta['product_cta'] ) ? sanitize_key( (string) $meta['product_cta'] ) : '';

  if ( $cta === '' ) {
    if ( ! empty( $meta['product_buy_now_enabled'] ) && ! empty( $meta['product_buy_now_url'] ) ) {
      $cta = 'buy_now';
    } elseif ( ! empty( $meta['product_variations'] ) && is_array( $meta['product_variations'] ) ) {
      $cta = 'choose_variation';
    } elseif ( ! empty( $meta['product_is_variable'] ) && ! empty( $meta['product_in_stock'] ) && ! empty( $meta['product_purchasable'] ) ) {
      $cta = 'view_product';
    } elseif ( empty( $meta['product_in_stock'] ) || empty( $meta['product_purchasable'] ) ) {
      $cta = 'out_of_stock';
    } else {
      $cta = 'view_product';
    }
  }

  $url = '';
  if ( $cta === 'buy_now' ) {
    $url = (string) ( $meta['product_buy_now_url'] ?? '' );
    if ( $url === '' ) {
      $url = (string) ( $meta['product_cta_url'] ?? '' );
    }
  } elseif ( $cta === 'external' ) {
    $url = (string) ( $meta['product_cta_url'] ?? '' );
  }

  $show = false;
  if ( $cta === 'buy_now' && $url !== '' ) {
    $show = true;
  } elseif ( $cta === 'external' && $url !== '' ) {
    $show = true;
  } elseif ( $cta === 'choose_variation' && ! empty( $meta['product_variations'] ) ) {
    $show = true;
  } elseif ( $cta === 'out_of_stock' ) {
    $show = true;
  }

  $label = '';
  if ( $cta === 'buy_now' ) {
    $label = __( 'Buy Now', 'searchus' );
    if ( $price_text !== '' ) {
      $label .= ' ' . $price_text;
    }
  } elseif ( $cta === 'choose_variation' ) {
    $label = __( 'Buy Now', 'searchus' );
    if ( $price_text !== '' ) {
      $label .= ' ' . $price_text;
    }
  } elseif ( $cta === 'external' ) {
    $label = trim( (string) ( $meta['product_cta_label'] ?? '' ) );
    if ( $label === '' ) {
      $label = __( 'Buy product', 'searchus' );
    }
    if ( $price_text !== '' ) {
      $label .= ' ' . $price_text;
    }
  } elseif ( $cta === 'out_of_stock' ) {
    $label = __( 'Out of stock', 'searchus' );
  }

  return [
    'type'  => $cta,
    'url'   => $url,
    'label' => $label,
    'show'  => $show,
  ];
}

/**
 * Render product action row (Buy Now, variation pickers, external buy, or out-of-stock).
 * view_product omits the row — title links to the product.
 *
 * @param array<string,mixed>     $meta  Result row meta.
 * @param array<string,string>    $attrs Optional extra HTML attributes on the primary link.
 */
function fw_si_serp_render_product_actions( array $meta, array $attrs = [] ): void {
  $cta = fw_si_serp_resolve_product_cta( $meta );
  if ( ! $cta['show'] ) {
    return;
  }

  // Variable product: in-stock variation matrix + two-way attribute selects + Buy Now.
  if ( $cta['type'] === 'choose_variation' && ! empty( $meta['product_variations'] ) && is_array( $meta['product_variations'] ) ) {
    $matrix = $meta['product_variations'];
    $json   = wp_json_encode( $matrix );
    if ( ! is_string( $json ) || $json === '' ) {
      return;
    }
    $buy_label = isset( $matrix['buy_label'] ) ? (string) $matrix['buy_label'] : __( 'Buy Now', 'searchus' );
    $choose    = isset( $matrix['choose_label'] ) ? (string) $matrix['choose_label'] : __( 'Select options', 'searchus' );
    $attrs_def = isset( $matrix['attributes'] ) && is_array( $matrix['attributes'] ) ? $matrix['attributes'] : [];
    $vars      = isset( $matrix['variations'] ) && is_array( $matrix['variations'] ) ? $matrix['variations'] : [];
    $pre       = isset( $matrix['preselect'] ) && is_array( $matrix['preselect'] ) ? $matrix['preselect'] : [];

    // Labels for each attribute key from in-stock variations only.
    $options_by_attr = [];
    foreach ( $vars as $vrow ) {
      if ( ! is_array( $vrow ) || empty( $vrow['attrs'] ) || ! is_array( $vrow['attrs'] ) ) {
        continue;
      }
      $labs = isset( $vrow['labels'] ) && is_array( $vrow['labels'] ) ? $vrow['labels'] : [];
      foreach ( $vrow['attrs'] as $ak => $av ) {
        $ak = (string) $ak;
        $av = (string) $av;
        if ( $ak === '' || $av === '' ) {
          continue;
        }
        if ( ! isset( $options_by_attr[ $ak ] ) ) {
          $options_by_attr[ $ak ] = [];
        }
        if ( ! isset( $options_by_attr[ $ak ][ $av ] ) ) {
          $options_by_attr[ $ak ][ $av ] = isset( $labs[ $ak ] ) ? (string) $labs[ $ak ] : $av;
        }
      }
    }

    echo '<div class="fw-si-serp-product-actions fw-si-serp-product-actions--variable" data-fw-si-variable-product';
    echo ' data-fw-si-variations="' . esc_attr( $json ) . '">';
    echo '<div class="fw-si-serp-var-fields">';
    foreach ( $attrs_def as $adef ) {
      if ( ! is_array( $adef ) ) {
        continue;
      }
      $key   = isset( $adef['key'] ) ? (string) $adef['key'] : '';
      $label = isset( $adef['label'] ) ? (string) $adef['label'] : $key;
      if ( $key === '' || empty( $options_by_attr[ $key ] ) ) {
        continue;
      }
      $selected = isset( $pre[ $key ] ) ? (string) $pre[ $key ] : '';
      $pid     = isset( $matrix['product_id'] ) ? (int) $matrix['product_id'] : 0;
      $field_id = 'fw-si-var-' . $pid . '-' . sanitize_title( $key );
      echo '<label class="fw-si-serp-var-field" for="' . esc_attr( $field_id ) . '">';
      echo '<span class="fw-si-serp-var-label">' . esc_html( $label ) . '</span>';
      echo '<select class="fw-si-serp-select fw-si-serp-var-select" id="' . esc_attr( $field_id ) . '" data-attr-key="' . esc_attr( $key ) . '">';
      echo '<option value="">' . esc_html( sprintf( /* translators: %s: attribute name */ __( 'Select %s', 'searchus' ), $label ) ) . '</option>';
      // Initial options: all in-stock values for this attr (JS narrows two-way after load).
      asort( $options_by_attr[ $key ], SORT_NATURAL | SORT_FLAG_CASE );
      foreach ( $options_by_attr[ $key ] as $slug => $opt_label ) {
        echo '<option value="' . esc_attr( (string) $slug ) . '"' . selected( $selected, (string) $slug, false ) . '>' . esc_html( (string) $opt_label ) . '</option>';
      }
      echo '</select></label>';
    }
    echo '</div>';
    echo '<a href="#" class="fw-si-serp-product-btn fw-si-serp-product-btn--primary fw-si-serp-var-buy fw-si-serp-product-btn--disabled" aria-disabled="true" data-buy-label="' . esc_attr( $buy_label ) . '" data-choose-label="' . esc_attr( $choose ) . '"';
    foreach ( $attrs as $key => $val ) {
      if ( $val === '' || ! is_string( $key ) ) {
        continue;
      }
      echo ' ' . esc_attr( $key ) . '="' . esc_attr( $val ) . '"';
    }
    echo ' rel="noopener">' . esc_html( $choose ) . '</a>';
    echo '</div>';
    return;
  }

  echo '<div class="fw-si-serp-product-actions">';
  if ( in_array( $cta['type'], [ 'buy_now', 'external' ], true ) ) {
    echo '<a href="' . esc_url( $cta['url'] ) . '" class="fw-si-serp-product-btn fw-si-serp-product-btn--primary"';
    foreach ( $attrs as $key => $val ) {
      if ( $val === '' || ! is_string( $key ) ) {
        continue;
      }
      echo ' ' . esc_attr( $key ) . '="' . esc_attr( $val ) . '"';
    }
    echo ' rel="noopener">' . esc_html( $cta['label'] ) . '</a>';
  } else {
    echo '<span class="fw-si-serp-product-oos">' . esc_html( $cta['label'] ) . '</span>';
  }
  echo '</div>';
}

/**
 * Flatten API/index rows that nest file fields under meta.
 *
 * @param array $row_meta Raw result_meta row.
 * @return array
 */
function fw_si_serp_flatten_result_meta_for_display( array $row_meta ): array {
  if ( isset( $row_meta['meta'] ) && is_array( $row_meta['meta'] ) ) {
    $inner = $row_meta['meta'];
    unset( $row_meta['meta'] );
    return array_merge( $inner, $row_meta );
  }
  return $row_meta;
}

/**
 * Map an uploads URL path to a local filesystem path under wp_upload_dir()['basedir'].
 *
 * @param string $url Full URL (payload or attachment URL).
 * @return string Absolute path or ''.
 */
function fw_si_serp_uploads_fs_path_from_url( string $url ): string {
  if ( function_exists( 'fw_si_uploads_fs_path_from_url' ) ) {
    return fw_si_uploads_fs_path_from_url( $url );
  }
  $url = trim( $url );
  if ( $url === '' ) {
    return '';
  }
  $parts = wp_parse_url( $url );
  if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
    return '';
  }
  $url_path = (string) $parts['path'];
  $uploads  = wp_upload_dir();
  if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
    return '';
  }
  $bu = wp_parse_url( $uploads['baseurl'] );
  if ( ! is_array( $bu ) || empty( $bu['path'] ) ) {
    return '';
  }
  $base_path = untrailingslashit( (string) $bu['path'] );
  if ( $base_path === '' || strpos( $url_path, $base_path ) !== 0 ) {
    return '';
  }
  $rel = ltrim( substr( $url_path, strlen( $base_path ) ), '/' );
  if ( $rel === '' ) {
    return '';
  }
  $cand = path_join( $uploads['basedir'], $rel );
  $cand = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $cand ) : $cand;
  if ( $cand !== '' && is_file( $cand ) ) {
    return $cand;
  }
  return '';
}

/**
 * Resolve uploads file from URL path using WP_CONTENT_DIR (works when baseurl path ≠ request path, e.g. API domain mismatch).
 *
 * @param string $url Full URL.
 * @return string Absolute path or ''.
 */
function fw_si_serp_uploads_path_via_wp_content_dir( string $url ): string {
  if ( function_exists( 'fw_si_uploads_path_via_wp_content_dir' ) ) {
    return fw_si_uploads_path_via_wp_content_dir( $url );
  }
  $url = trim( $url );
  if ( $url === '' || ! defined( 'WP_CONTENT_DIR' ) ) {
    return '';
  }
  $parts = wp_parse_url( $url );
  if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
    return '';
  }
  $url_path = (string) $parts['path'];
  $needle   = '/wp-content/uploads/';
  $pos      = strpos( $url_path, $needle );
  if ( $pos === false ) {
    return '';
  }
  $after = substr( $url_path, $pos + strlen( $needle ) );
  $after = ltrim( $after, '/' );
  if ( $after === '' ) {
    return '';
  }
  $base_uploads = path_join( WP_CONTENT_DIR, 'uploads' );
  $cand         = path_join( $base_uploads, $after );
  $cand         = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $cand ) : $cand;
  return ( $cand !== '' && is_file( $cand ) ) ? $cand : '';
}

/**
 * Local uploads file path from URL only (no attachment post).
 *
 * @param string $url Full URL.
 * @return string Path or ''.
 */
function fw_si_serp_resolve_uploads_local_file_from_url( string $url ): string {
  if ( function_exists( 'fw_si_uploads_local_path_from_url' ) ) {
    return fw_si_uploads_local_path_from_url( $url );
  }
  $u = fw_si_serp_uploads_fs_path_from_url( $url );
  if ( $u !== '' ) {
    return $u;
  }
  return fw_si_serp_uploads_path_via_wp_content_dir( $url );
}

/**
 * Try HTTP HEAD to fill file_size_bytes (same-host or home_url(path) loopback for uploads).
 *
 * @param array  $out         Meta array (may gain file_size_bytes).
 * @param string $result_url  URL to probe.
 * @return array
 */
function fw_si_serp_meta_apply_content_length_from_head( array $out, string $result_url ): array {
  if ( ( ! empty( $out['file_size_bytes'] ) && (int) $out['file_size_bytes'] > 0 ) || $result_url === ''
    || ! function_exists( 'wp_remote_head' ) || ! function_exists( 'home_url' ) ) {
    return $out;
  }
  $u_parts = wp_parse_url( $result_url );
  $heads   = [];
  if ( is_array( $u_parts ) && ! empty( $u_parts['host'] ) ) {
    $h_parts = wp_parse_url( home_url( '/' ) );
    if ( is_array( $h_parts ) && ! empty( $h_parts['host'] ) ) {
      $uh = strtolower( preg_replace( '/^www\./i', '', (string) $u_parts['host'] ) );
      $hh = strtolower( preg_replace( '/^www\./i', '', (string) $h_parts['host'] ) );
      if ( $uh === $hh ) {
        $heads[] = $result_url;
      }
    }
    if ( ! empty( $u_parts['path'] ) && strpos( (string) $u_parts['path'], '/wp-content/uploads/' ) !== false ) {
      $loop = home_url( (string) $u_parts['path'] );
      if ( is_string( $loop ) && $loop !== '' && $loop !== $result_url ) {
        $heads[] = $loop;
      }
    }
  }
  foreach ( array_values( array_unique( $heads ) ) as $head_url ) {
    $hu        = wp_parse_url( $head_url );
    $host      = is_array( $hu ) && ! empty( $hu['host'] ) ? (string) $hu['host'] : '';
    $sslverify = ( strlen( $host ) > 6 && substr( $host, -6 ) === '.local' ) ? false : true;
    $head_resp = wp_remote_head(
      $head_url,
      [
        'timeout'     => 2,
        'redirection' => 2,
        'sslverify'   => $sslverify,
      ]
    );
    if ( ! is_wp_error( $head_resp ) ) {
      $cl = wp_remote_retrieve_header( $head_resp, 'content-length' );
      if ( is_string( $cl ) && ctype_digit( trim( $cl ) ) ) {
        $out['file_size_bytes'] = (int) trim( $cl );
        break;
      }
    }
  }
  return $out;
}

/**
 * Read video width/height/size via bundled getID3 (frontend-safe; wp_read_video_metadata lives in wp-admin only).
 *
 * @param string $file Absolute filesystem path.
 * @return array{width:int,height:int,filesize:int}
 */
function fw_si_serp_probe_video_file_with_getid3( string $file ): array {
  $out = [ 'width' => 0, 'height' => 0, 'filesize' => 0 ];
  if ( $file === '' || ! is_file( $file ) || ! is_readable( $file ) ) {
    return $out;
  }
  $id3 = function_exists( 'fw_si_get_getid3_analyzer' ) ? fw_si_get_getid3_analyzer() : null;
  if ( $id3 === null ) {
    return $out;
  }
  $data = $id3->analyze( $file );
  if ( ! is_array( $data ) ) {
    return $out;
  }
  if ( ! empty( $data['video']['resolution_x'] ) ) {
    $out['width'] = (int) $data['video']['resolution_x'];
  }
  if ( ! empty( $data['video']['resolution_y'] ) ) {
    $out['height'] = (int) $data['video']['resolution_y'];
  }
  if ( ! empty( $data['filesize'] ) ) {
    $out['filesize'] = (int) $data['filesize'];
  }
  return $out;
}

/**
 * Best local filesystem path for an attachment (for filesize / video probe).
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $result_url    URL shown in SERP (payload), may differ from wp_get_attachment_url.
 * @return string Path or ''.
 */
function fw_si_serp_resolve_attachment_local_file( int $attachment_id, string $result_url = '' ): string {
  if ( $attachment_id <= 0 ) {
    return '';
  }
  $candidates = [];
  $p1         = get_attached_file( $attachment_id, true );
  if ( is_string( $p1 ) && $p1 !== '' ) {
    $candidates[] = $p1;
  }
  $p2 = get_attached_file( $attachment_id, false );
  if ( is_string( $p2 ) && $p2 !== '' && $p2 !== $p1 ) {
    $candidates[] = $p2;
  }
  foreach ( $candidates as $p ) {
    if ( is_file( $p ) ) {
      return $p;
    }
  }
  $u_att = wp_get_attachment_url( $attachment_id );
  if ( is_string( $u_att ) && $u_att !== '' ) {
    $from_att = fw_si_serp_uploads_fs_path_from_url( $u_att );
    if ( $from_att !== '' ) {
      return $from_att;
    }
    $from_att2 = fw_si_serp_uploads_path_via_wp_content_dir( $u_att );
    if ( $from_att2 !== '' ) {
      return $from_att2;
    }
  }
  if ( $result_url !== '' ) {
    $from_res = fw_si_serp_uploads_fs_path_from_url( $result_url );
    if ( $from_res !== '' ) {
      return $from_res;
    }
    $from_res2 = fw_si_serp_uploads_path_via_wp_content_dir( $result_url );
    if ( $from_res2 !== '' ) {
      return $from_res2;
    }
  }
  return '';
}

/**
 * Fill width, height, file size, mime, format from the local attachment when the query payload omits them.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param array  $row_meta      Merged index meta (may be empty).
 * @param string $result_url    SERP file URL from payload (improves disk lookup vs get_attached_file alone).
 * @return array
 */
function fw_si_serp_enrich_attachment_result_meta_from_wp( int $attachment_id, array $row_meta, string $result_url = '', array $precomputed = [] ): array {
  $out = $row_meta;
  foreach ( [ 'file_size_bytes', 'width', 'height' ] as $num_key ) {
    if ( isset( $out[ $num_key ] ) && is_string( $out[ $num_key ] ) && is_numeric( $out[ $num_key ] ) ) {
      $out[ $num_key ] = (int) $out[ $num_key ];
    }
  }

  if ( ! empty( $precomputed ) ) {
    foreach ( [ 'width', 'height', 'file_size_bytes', 'mime', 'format' ] as $pk ) {
      if ( isset( $precomputed[ $pk ] ) && ( empty( $out[ $pk ] ) || ( is_numeric( $out[ $pk ] ) && (int) $out[ $pk ] <= 0 ) || ( is_string( $out[ $pk ] ) && trim( $out[ $pk ] ) === '' ) ) ) {
        $out[ $pk ] = $precomputed[ $pk ];
      }
    }
    $has_all = ! empty( $out['width'] ) && (int) $out['width'] > 0
      && ! empty( $out['height'] ) && (int) $out['height'] > 0
      && ! empty( $out['file_size_bytes'] ) && (int) $out['file_size_bytes'] > 0
      && ! empty( $out['mime'] ) && trim( (string) $out['mime'] ) !== ''
      && ! empty( $out['format'] ) && trim( (string) $out['format'] ) !== '';
    if ( $has_all ) {
      return $out;
    }
  }

  if ( $attachment_id <= 0 ) {
    return $out;
  }
  $att = get_post( $attachment_id );
  if ( ! $att instanceof WP_Post || $att->post_type !== 'attachment' ) {
    return $out;
  }

  $mime = (string) get_post_mime_type( $attachment_id );
  if ( $mime !== '' && ( empty( $out['mime'] ) || trim( (string) $out['mime'] ) === '' ) ) {
    $out['mime'] = $mime;
  }

  $meta = wp_get_attachment_metadata( $attachment_id );
  if ( is_array( $meta ) ) {
    $w = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
    $h = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
    if ( $w > 0 && ( empty( $out['width'] ) || (int) $out['width'] <= 0 ) ) {
      $out['width'] = $w;
    }
    if ( $h > 0 && ( empty( $out['height'] ) || (int) $out['height'] <= 0 ) ) {
      $out['height'] = $h;
    }
    if ( ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 ) && isset( $meta['filesize'] ) ) {
      $fs = (int) $meta['filesize'];
      if ( $fs > 0 ) {
        $out['file_size_bytes'] = $fs;
      }
    }
  }

  $local_file = fw_si_serp_resolve_attachment_local_file( $attachment_id, $result_url );
  if ( $local_file !== '' ) {
    if ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 ) {
      $sz = @filesize( $local_file );
      if ( is_int( $sz ) && $sz > 0 ) {
        $out['file_size_bytes'] = $sz;
      }
    }
    $need_video_probe = ( $mime !== '' && strpos( $mime, 'video/' ) === 0 )
      && (
        ( empty( $out['width'] ) || (int) $out['width'] <= 0 )
        || ( empty( $out['height'] ) || (int) $out['height'] <= 0 )
        || ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 )
      );
    if ( $need_video_probe ) {
      $vm = fw_si_serp_probe_video_file_with_getid3( $local_file );
      if ( ( empty( $out['width'] ) || (int) $out['width'] <= 0 ) && $vm['width'] > 0 ) {
        $out['width'] = $vm['width'];
      }
      if ( ( empty( $out['height'] ) || (int) $out['height'] <= 0 ) && $vm['height'] > 0 ) {
        $out['height'] = $vm['height'];
      }
      if ( ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 ) && $vm['filesize'] > 0 ) {
        $out['file_size_bytes'] = $vm['filesize'];
      }
    }
  }

  $url = $result_url !== '' ? $result_url : (string) wp_get_attachment_url( $attachment_id );
  if ( is_string( $url ) && $url !== '' ) {
    $path_raw     = wp_parse_url( $url, PHP_URL_PATH );
    $path_for_ext = is_string( $path_raw ) ? $path_raw : '';
    $ext          = strtolower( (string) pathinfo( $path_for_ext, PATHINFO_EXTENSION ) );
    if ( $ext !== '' && ( empty( $out['format'] ) || trim( (string) $out['format'] ) === '' ) ) {
      $out['format'] = $ext;
    }
  }

  $url_for_head = $result_url !== '' ? $result_url : ( is_string( $url ) ? $url : '' );
  return fw_si_serp_meta_apply_content_length_from_head( $out, $url_for_head );
}

/**
 * Enrich size (and video dimensions / image dimensions) from disk + HEAD when there is no attachment ID — e.g. paid inserts.
 *
 * @param array  $row_meta    Saved injection / payload meta.
 * @param string $url         Result link URL.
 * @param string $modal_kind  image|pdf|document|video|audio from modal mapping.
 * @return array
 */
function fw_si_serp_enrich_media_meta_from_url_only( array $row_meta, string $url, string $modal_kind ): array {
  $out = $row_meta;
  foreach ( [ 'file_size_bytes', 'width', 'height' ] as $num_key ) {
    if ( isset( $out[ $num_key ] ) && is_string( $out[ $num_key ] ) && is_numeric( $out[ $num_key ] ) ) {
      $out[ $num_key ] = (int) $out[ $num_key ];
    }
  }
  $url = trim( $url );
  if ( $url === '' ) {
    return $out;
  }
  $path_raw     = wp_parse_url( $url, PHP_URL_PATH );
  $path_for_ext = is_string( $path_raw ) ? $path_raw : '';
  $ext          = strtolower( (string) pathinfo( $path_for_ext, PATHINFO_EXTENSION ) );
  if ( $ext !== '' && ( empty( $out['format'] ) || trim( (string) $out['format'] ) === '' ) ) {
    $out['format'] = $ext;
  }
  $video_exts = [ 'webm', 'mp4', 'm4v', 'mov', 'ogv', 'ogg', 'avi', 'mkv' ];
  $image_exts = [ 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff' ];
  $is_video_hint = ( $modal_kind === 'video' ) || in_array( $ext, $video_exts, true );
  $is_image_hint = ( $modal_kind === 'image' ) || in_array( $ext, $image_exts, true );
  if ( ( empty( $out['mime'] ) || trim( (string) $out['mime'] ) === '' ) && $ext !== '' ) {
    if ( $modal_kind === 'pdf' || $ext === 'pdf' ) {
      $out['mime'] = 'application/pdf';
    } elseif ( $is_video_hint ) {
      $types = [
        'webm' => 'video/webm',
        'mp4'  => 'video/mp4',
        'm4v'  => 'video/mp4',
        'mov'  => 'video/quicktime',
        'ogv'  => 'video/ogg',
        'ogg'  => 'video/ogg',
        'avi'  => 'video/x-msvideo',
        'mkv'  => 'video/x-matroska',
      ];
      $out['mime'] = isset( $types[ $ext ] ) ? $types[ $ext ] : 'video/' . $ext;
    } elseif ( $is_image_hint && function_exists( 'wp_check_filetype' ) ) {
      $chk = wp_check_filetype( 'x.' . $ext );
      if ( is_array( $chk ) && ! empty( $chk['type'] ) ) {
        $out['mime'] = (string) $chk['type'];
      }
    }
  }
  $local = fw_si_serp_resolve_uploads_local_file_from_url( $url );
  if ( $local !== '' ) {
    if ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 ) {
      $sz = @filesize( $local );
      if ( is_int( $sz ) && $sz > 0 ) {
        $out['file_size_bytes'] = $sz;
      }
    }
    if ( $is_image_hint
      && ( ( empty( $out['width'] ) || (int) $out['width'] <= 0 ) || ( empty( $out['height'] ) || (int) $out['height'] <= 0 ) ) ) {
      if ( function_exists( 'getimagesize' ) ) {
        $gis = @getimagesize( $local );
        if ( is_array( $gis ) && isset( $gis[0], $gis[1] ) ) {
          $w = (int) $gis[0];
          $h = (int) $gis[1];
          if ( $w > 0 && ( empty( $out['width'] ) || (int) $out['width'] <= 0 ) ) {
            $out['width'] = $w;
          }
          if ( $h > 0 && ( empty( $out['height'] ) || (int) $out['height'] <= 0 ) ) {
            $out['height'] = $h;
          }
        }
      }
    }
    if ( $is_video_hint
      && (
        ( empty( $out['width'] ) || (int) $out['width'] <= 0 )
        || ( empty( $out['height'] ) || (int) $out['height'] <= 0 )
        || ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 )
      ) ) {
      $vm = fw_si_serp_probe_video_file_with_getid3( $local );
      if ( ( empty( $out['width'] ) || (int) $out['width'] <= 0 ) && $vm['width'] > 0 ) {
        $out['width'] = $vm['width'];
      }
      if ( ( empty( $out['height'] ) || (int) $out['height'] <= 0 ) && $vm['height'] > 0 ) {
        $out['height'] = $vm['height'];
      }
      if ( ( empty( $out['file_size_bytes'] ) || (int) $out['file_size_bytes'] <= 0 ) && $vm['filesize'] > 0 ) {
        $out['file_size_bytes'] = $vm['filesize'];
      }
    }
  }
  return fw_si_serp_meta_apply_content_length_from_head( $out, $url );
}

/**
 * Breadcrumb row type glyph (matches organic results) for SERP URL line — organic posts and paid inserts.
 *
 * @param string $result_type page|post|product|image|pdf|doc|video|audio (or injection slug; unknown → page).
 */
function fw_si_serp_render_result_type_breadcrumb_icon( string $result_type ): void {
  $allowed = [ 'page', 'post', 'product', 'image', 'pdf', 'doc', 'video', 'audio' ];
  $t       = sanitize_key( $result_type );
  if ( $t === 'document' ) {
    $t = 'doc';
  }
  if ( $t === 'video_embed' ) {
    $t = 'video';
  }
  if ( ! in_array( $t, $allowed, true ) ) {
    $t = 'page';
  }
  $icon_w = 18;
  $icon_h = 18;
  $vb     = '0 0 24 24';
  $sw     = '1.5';
  echo '<span class="fw-si-serp-result-type-icon fw-si-serp-result-type-icon--' . esc_attr( $t ) . '" aria-hidden="true">';
  switch ( $t ) {
    case 'page':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M6 7h12M6 11h10M6 15h8" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round"/></svg>';
      break;
    case 'post':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M6 7h12M6 11h10M6 15h8" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round"/></svg>';
      break;
    case 'product':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 19a2 2 0 1 0 4 0 2 2 0 1 0-4 0M15 19a2 2 0 1 0 4 0 2 2 0 1 0-4 0M17 17H6V3H4M6 5l14 1-1 7H6" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      break;
    case 'image':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="2" y="2" width="20" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><circle cx="10" cy="9" r="3" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '"/><path d="M2 20l5-6 4 4 6-8 5 6" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      break;
    case 'pdf':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M6 6h8v2H6V6zM6 10h12v1.5H6V10zM6 14h8v1.5H6V14z" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      break;
    case 'doc':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M6 6h8v2H6V6zM6 10h12v1.5H6V10zM6 14h8v1.5H6V14z" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      break;
    case 'video':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M10 9l6 3.5-6 3.5V9z" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linejoin="round"/></svg>';
      break;
    case 'audio':
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M10 9l6 3.5-6 3.5V9z" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linejoin="round"/></svg>';
      break;
    default:
      echo '<svg width="' . (int) $icon_w . '" height="' . (int) $icon_h . '" viewBox="' . esc_attr( $vb ) . '" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="2" width="18" height="20" rx="1.5" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" fill="none"/><path d="M6 7h12M6 11h10M6 15h8" stroke="currentColor" stroke-width="' . esc_attr( $sw ) . '" stroke-linecap="round"/></svg>';
  }
  echo '</span> ';
}

/**
 * Whether a post may appear on Smart 404 recovery (same rules as prior payload_ids_to_posts filter).
 *
 * @param WP_Post $post Post object.
 * @return bool
 */
function fw_si_serp_post_allowed_for_404_recovery( WP_Post $post ): bool {
  $allowed_types = [ 'page', 'post', 'product' ];
  $post_type     = get_post_type( $post->ID );
  if ( in_array( $post_type, $allowed_types, true ) ) {
    return true;
  }
  if ( $post_type !== 'attachment' ) {
    return false;
  }
  $mime = (string) get_post_mime_type( $post->ID );
  return str_starts_with( $mime, 'image/' ) || str_starts_with( $mime, 'video/' );
}

/**
 * Look up payload map value by slice id (int, media:attachment:N, etc.).
 *
 * @param array<string|int,mixed> $map
 * @param mixed                   $lookup_rid Original id from payload slice.
 * @param int                     $post_id    Resolved post ID.
 * @return mixed|null
 */
function fw_si_serp_payload_map_lookup( array $map, $lookup_rid, int $post_id ) {
  if ( function_exists( 'fw_si_result_control_map_get' ) ) {
    $v = fw_si_result_control_map_get( $map, $lookup_rid );
    if ( $v !== null ) {
      return $v;
    }
  }
  if ( array_key_exists( $post_id, $map ) ) {
    return $map[ $post_id ];
  }
  $alt = 'media:attachment:' . $post_id;
  if ( array_key_exists( $alt, $map ) ) {
    return $map[ $alt ];
  }
  return null;
}

/**
 * Render the SERP content block.
 *
 * @param string|null $query           Search query. Omit or null = use get_search_query().
 * @param string|null $view            SERP view (all, images, media, videos, documents, audio, products). Omit or null = use fw_si_get_serp_view().
 * @param string|null $form_action     Form action URL. Omit or null = home_url( '/' ). Pass Search page URL when on Search page.
 * @param bool        $is_404_recovery  True when rendering Smart 404 recovery view; uses "Page not found; here are similar results" copy.
 * @param string|null $recovery_h1      Smart 404 H1 override text (already sanitized/derived from matched intent terms).
 * @param array|null  $preloaded_payload Optional. Pre-fetched payload to avoid duplicate query computation.
 * @param string|null $recovery_query_text Optional. Smart 404 matched-query display text for subheading.
 * @param bool        $hide_recovery_detail True to hide matched query/synonym detail in Smart 404 subheading.
 */
function fw_si_render_serp_content_block( $query = null, $view = null, $form_action = null, $is_404_recovery = false, $recovery_h1 = null, $preloaded_payload = null, $recovery_query_text = null, $hide_recovery_detail = false ): void {
  if ( $query !== null ) {
    $search_query = $query;
  } else {
    $raw_s = sanitize_text_field( fw_si_public_query_string( 's', '' ) );
    if ( $raw_s !== '' ) {
      $search_query = ( trim( $raw_s ) === '*' ) ? '*' : $raw_s;
    } else {
      $search_query = function_exists( 'get_search_query' ) ? get_search_query() : '';
    }
  }
	$current_view = $view !== null ? $view : ( function_exists( 'fw_si_get_serp_view' ) ? fw_si_get_serp_view() : 'all' );

  // Media tab omitted: child tabs (Images, Videos, Documents, Audio) are enough; no separate "Media" tab in the tab bar.
  $tabs = [
    [ 'id' => 'all', 'label' => __( 'All', 'searchus' ) ],
    [ 'id' => 'images', 'label' => __( 'Images', 'searchus' ) ],
    [ 'id' => 'videos', 'label' => __( 'Videos', 'searchus' ) ],
    [ 'id' => 'documents', 'label' => __( 'Documents', 'searchus' ) ],
    [ 'id' => 'audio', 'label' => __( 'Audio', 'searchus' ) ],
    [ 'id' => 'products', 'label' => __( 'Shopping', 'searchus' ) ],
  ];

  $serp_text_dir = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_text_direction', 'auto' ) : 'auto';
  if ( ! in_array( $serp_text_dir, [ 'auto', 'ltr', 'rtl' ], true ) ) {
    $serp_text_dir = 'auto';
  }

  $layout    = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_display_mode', 'list' ) : 'list';
  $excerpt_length_mode = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_excerpt_length', 'medium' ) : 'medium';
  $resolve_results_layout_class = static function ( $view, $layout_mode, $is_404 ) {
    if ( $view === 'images' ) {
      return 'images-grid';
    }
    if ( in_array( $view, [ 'media', 'videos', 'documents', 'audio' ], true ) ) {
      return 'grid';
    }
    if ( $view === 'products' ) {
      return 'shopping-grid';
    }
    if ( $is_404 ) {
      return 'grid';
    }
    return $layout_mode;
  };
  $results_layout_class = $resolve_results_layout_class( $current_view, $layout, $is_404_recovery );
  $is_tile_layout = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true );
  $pagination_mode = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_pagination_mode', 'regular' ) : 'regular';
  if ( ! in_array( $pagination_mode, [ 'regular', 'continuous' ], true ) ) {
    $pagination_mode = 'regular';
  }
  $list_per_page_allowed = [ 10, 25, 50, 100 ];
  $tile_per_page_allowed = [ 6, 12, 18, 30 ];
  $default_list_per_page = function_exists( 'fw_si_config' ) ? (int) fw_si_config( 'serp_per_page_list', 10 ) : 10;
  $default_tile_per_page = function_exists( 'fw_si_config' ) ? (int) fw_si_config( 'serp_per_page_tile', 6 ) : 6;
  if ( ! in_array( $default_list_per_page, $list_per_page_allowed, true ) ) {
    $default_list_per_page = 10;
  }
  if ( ! in_array( $default_tile_per_page, $tile_per_page_allowed, true ) ) {
    $default_tile_per_page = 6;
  }
  $per_page_allowed = $is_tile_layout ? $tile_per_page_allowed : $list_per_page_allowed;
  $per_page_default = $is_tile_layout ? $default_tile_per_page : $default_list_per_page;
  $per_page_override = (int) sanitize_text_field( fw_si_public_query_string( 'per_page', '0' ) );
  $per_page          = in_array( $per_page_override, $per_page_allowed, true ) ? $per_page_override : $per_page_default;
  // Shopping-only sort (C slice 2). All tab never shows or applies this.
  $fw_sort = function_exists( 'fw_si_get_serp_sort' ) ? fw_si_get_serp_sort() : 'relevance';
  if ( ! function_exists( 'fw_si_serp_allowed_sorts' ) || ! in_array( $fw_sort, fw_si_serp_allowed_sorts(), true ) ) {
    $fw_sort = 'relevance';
  }
  $current_page      = max( 1, (int) sanitize_text_field( fw_si_public_query_string( 'fw_page', '1' ) ) );
  $total_pages = 1;
  if ( ! in_array( $excerpt_length_mode, [ 'short', 'medium', 'long' ], true ) ) {
    $excerpt_length_mode = 'medium';
  }
  $site_name = get_bloginfo( 'name' );
  $is_images_view = ( $current_view === 'images' );
  $form_action   = $form_action !== null && $form_action !== '' ? $form_action : home_url( '/' );
  $fw_scope_embed = function_exists( 'fw_si_get_active_search_embed' ) ? fw_si_get_active_search_embed() : null;
  $fw_scope_id    = ( is_array( $fw_scope_embed ) && ! empty( $fw_scope_embed['id'] ) ) ? (string) $fw_scope_embed['id'] : '';
  $fw_scope_label = ( is_array( $fw_scope_embed ) && ! empty( $fw_scope_embed['label'] ) ) ? (string) $fw_scope_embed['label'] : '';
  $fw_scope_products_only = is_array( $fw_scope_embed ) && function_exists( 'fw_si_search_embed_is_products_only' )
    ? fw_si_search_embed_is_products_only( $fw_scope_embed )
    : false;
  if ( $fw_scope_id !== '' ) {
    $form_action = add_query_arg( 'fw_scope', $fw_scope_id, $form_action );
  }
  // URL to run same query without scope (search everything on the site).
  $form_action_global = $form_action;
  if ( $fw_scope_id !== '' ) {
    $form_action_global = remove_query_arg( 'fw_scope', $form_action );
  }
  $serp_placeholder = __( 'Search...', 'searchus' );
  if ( is_array( $fw_scope_embed ) && function_exists( 'fw_si_search_embed_serp_placeholder' ) ) {
    $serp_placeholder = fw_si_search_embed_serp_placeholder( $fw_scope_embed );
  }
  // Analytics source: Smart 404, results updated as the visitor typed, or a search they submitted.
  $fw_si_results_source = $is_404_recovery
    ? 'smart404'
    : ( function_exists( 'fw_si_live_serp_typed_request' ) && fw_si_live_serp_typed_request() ? 'serp_live' : 'search' );
  $tab_visibility = [
    'all'       => true,
    'images'    => true,
    'media'     => false, // Media tab not shown; child tabs (Images, Videos, Documents, Audio) only.
    'videos'    => true,
    'documents' => true,
    'audio'     => true,
    'products'  => true,
  ];
  ?>
  <main class="fw-si-serp-main<?php echo $is_images_view ? ' fw-si-serp-main--images' : ''; ?><?php echo $is_404_recovery ? ' fw-si-serp-main--404-recovery' : ''; ?><?php echo $fw_scope_id !== '' ? ' fw-si-serp-main--scoped' : ''; ?><?php echo $fw_scope_products_only ? ' fw-si-serp-main--products-only' : ''; ?>" role="main"<?php if ( $serp_text_dir !== 'auto' ) { echo ' dir="' . esc_attr( $serp_text_dir ) . '"'; } ?>>
    <div class="fw-si-serp-inner">

      <h1 class="fw-si-serp-page-title">
        <?php
        if ( $is_404_recovery ) {
          $recovery_h1 = is_string( $recovery_h1 ) ? trim( $recovery_h1 ) : '';
          if ( $recovery_h1 !== '' ) {
            echo esc_html( $recovery_h1 );
          } else {
            esc_html_e( 'Recovery Mode', 'searchus' );
          }
        } elseif ( is_array( $fw_scope_embed ) && function_exists( 'fw_si_search_embed_serp_title' ) ) {
          echo esc_html( fw_si_search_embed_serp_title( $fw_scope_embed ) );
        } else {
          printf(
            /* translators: %s: Site (blog) name. */
            esc_html__( 'Search %s', 'searchus' ),
            esc_html( $site_name )
          );
        }
        ?>
      </h1>

      <?php if ( ! $is_404_recovery && is_array( $fw_scope_embed ) && $fw_scope_id !== '' ) : ?>
        <?php
        $scope_phrase = function_exists( 'fw_si_search_embed_serp_scope_phrase' )
          ? fw_si_search_embed_serp_scope_phrase( $fw_scope_embed )
          : ( $fw_scope_label !== '' ? $fw_scope_label : __( 'Limited results', 'searchus' ) );
        $limit_copy = function_exists( 'fw_si_search_embed_serp_limit_copy' )
          ? fw_si_search_embed_serp_limit_copy( $fw_scope_embed )
          : __( 'Search is limited to products', 'searchus' );
        // Remove scope chip: same query + page, no fw_scope (sitewide search).
        $clear_scope_args = [ 'view' => 'all' ];
        if ( $search_query !== '' ) {
          $clear_scope_args['s'] = $search_query;
        }
        if ( $per_page > 0 ) {
          $clear_scope_args['per_page'] = $per_page;
        }
        $clear_scope_url = add_query_arg( $clear_scope_args, $form_action_global );
        ?>
        <div class="fw-si-serp-scope-row">
          <p class="fw-si-serp-scope-banner" role="status"><?php echo esc_html( $limit_copy ); ?></p>
          <a
            class="fw-si-serp-scope-chip"
            href="<?php echo esc_url( $clear_scope_url ); ?>"
            title="<?php echo esc_attr__( 'Remove filter and search everything on this site', 'searchus' ); ?>"
          >
            <span class="fw-si-serp-scope-chip__label"><?php echo esc_html( $scope_phrase ); ?></span>
            <span class="fw-si-serp-scope-chip__remove" aria-hidden="true">×</span>
            <span class="screen-reader-text">
              <?php
              printf(
                /* translators: %s: scope chip label e.g. Products */
                esc_html__( 'Remove %s filter', 'searchus' ),
                esc_html( $scope_phrase )
              );
              ?>
            </span>
          </a>
        </div>
      <?php endif; ?>

      <?php
      // NL price constraint chip (e.g. "under $100") — same visual language as scope chips.
      $fw_price_constraints = null;
      if ( ! $is_404_recovery && $search_query !== '' && function_exists( 'fw_si_parse_query_price_constraints' ) ) {
        $fw_price_constraints = fw_si_parse_query_price_constraints( $search_query );
        if ( ! function_exists( 'fw_si_price_constraints_active' ) || ! fw_si_price_constraints_active( $fw_price_constraints ) ) {
          $fw_price_constraints = null;
        }
      }
      if ( is_array( $fw_price_constraints ) ) :
        $price_label = isset( $fw_price_constraints['label'] ) ? (string) $fw_price_constraints['label'] : '';
        $price_copy  = function_exists( 'fw_si_price_constraints_serp_limit_copy' )
          ? fw_si_price_constraints_serp_limit_copy( $fw_price_constraints )
          : $price_label;
        $clear_price_q = isset( $fw_price_constraints['search_query'] )
          ? trim( (string) $fw_price_constraints['search_query'] )
          : '';
        $clear_price_args = [ 'view' => $current_view ];
        if ( $clear_price_q !== '' ) {
          $clear_price_args['s'] = $clear_price_q;
        }
        if ( $per_page > 0 ) {
          $clear_price_args['per_page'] = $per_page;
        }
        $clear_price_url = add_query_arg( $clear_price_args, $form_action );
        if ( $clear_price_q === '' ) {
          $clear_price_url = remove_query_arg( 's', $clear_price_url );
        }
        ?>
        <div class="fw-si-serp-scope-row fw-si-serp-scope-row--price">
          <?php if ( $price_copy !== '' && ( ! is_array( $fw_scope_embed ) || $fw_scope_id === '' ) ) : ?>
          <p class="fw-si-serp-scope-banner" role="status"><?php echo esc_html( $price_copy ); ?></p>
          <?php elseif ( $price_copy !== '' ) : ?>
          <p class="fw-si-serp-scope-banner fw-si-serp-scope-banner--secondary" role="status"><?php echo esc_html( $price_copy ); ?></p>
          <?php endif; ?>
          <?php if ( $price_label !== '' ) : ?>
          <a
            class="fw-si-serp-scope-chip fw-si-serp-scope-chip--price"
            href="<?php echo esc_url( $clear_price_url ); ?>"
            title="<?php echo esc_attr__( 'Remove price filter', 'searchus' ); ?>"
          >
            <span class="fw-si-serp-scope-chip__label"><?php echo esc_html( $price_label ); ?></span>
            <span class="fw-si-serp-scope-chip__remove" aria-hidden="true">×</span>
            <span class="screen-reader-text">
              <?php
              printf(
                /* translators: %s: price chip label e.g. Under $100 */
                esc_html__( 'Remove %s filter', 'searchus' ),
                esc_html( $price_label )
              );
              ?>
            </span>
          </a>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <form role="search" method="get" class="fw-si-serp-search-form" action="<?php echo esc_url( $form_action ); ?>">
        <label for="fw-si-serp-search-input" class="fw-si-serp-search-label"><?php esc_html_e( 'Search', 'searchus' ); ?></label>
        <input type="hidden" name="view" value="<?php echo esc_attr( $current_view ); ?>" />
        <input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $per_page ); ?>" />
        <?php if ( $fw_scope_id !== '' ) : ?>
        <input type="hidden" name="fw_scope" value="<?php echo esc_attr( $fw_scope_id ); ?>" />
        <?php endif; ?>
        <?php fw_si_echo_action_query_hidden_inputs( $form_action, [ 's', 'view', 'per_page', 'fw_scope' ] ); ?>
        <div class="fw-si-serp-search-box">
          <span class="fw-si-serp-search-left">
            <button type="button" class="fw-si-serp-search-clear" aria-label="<?php esc_attr_e( 'Clear search', 'searchus' ); ?>" title="<?php esc_attr_e( 'Clear', 'searchus' ); ?>">
              <svg width="18" height="18" viewBox="0 0 18 18" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M13.5 4.5L4.5 13.5M4.5 4.5l9 9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
            </button>
            <span class="fw-si-serp-search-divider" aria-hidden="true">|</span>
          </span>
          <input type="search" id="fw-si-serp-search-input" class="fw-si-serp-search-input" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="<?php echo esc_attr( $serp_placeholder ); ?>" autocomplete="off" />
          <button type="submit" class="fw-si-serp-search-submit" aria-label="<?php esc_attr_e( 'Search', 'searchus' ); ?>">
            <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M9 16A7 7 0 1 0 9 2a7 7 0 0 0 0 14zM18 18l-4.35-4.35" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
          </button>
        </div>
      </form>

      <?php
      $payload = is_array( $preloaded_payload ) ? $preloaded_payload : null;
      $serp_display = [];
      $view_ids = [];
      $fw_facet_sel     = function_exists( 'fw_si_product_facet_empty_selection' ) ? fw_si_product_facet_empty_selection() : [];
      $fw_facet_catalog = null;
      $fw_facet_mode    = false;
      $fw_facet_query_args = [];
      $qt_serp_debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
      $qt_serp_block_start = $qt_serp_debug ? microtime( true ) : 0;
      // Filters applied with no words left (the category was removed): show every product matching them.
      $fw_si_filters_only = ( $search_query === '' && ! $is_404_recovery
        && function_exists( 'fw_si_product_facet_filters_only_request' ) && fw_si_product_facet_filters_only_request()
        && function_exists( 'fw_si_serp_is_product_facet_mode' )
        && fw_si_serp_is_product_facet_mode( $current_view, is_array( $fw_scope_embed ) ? $fw_scope_embed : null ) );
	if ( ( $search_query !== '' || $fw_si_filters_only ) && ( $payload !== null || function_exists( 'fw_si_get_search_results' ) ) ) {
        $fw_si_payload_reused_from_loop = false;
        // Shopping view: the search service returns the filter drawer with the results.
        $fw_facet_request = ( ! $is_404_recovery && $payload === null
          && function_exists( 'fw_si_product_facets_enabled' ) && fw_si_product_facets_enabled()
          && function_exists( 'fw_si_serp_is_product_facet_mode' )
          && fw_si_serp_is_product_facet_mode( $current_view, is_array( $fw_scope_embed ) ? $fw_scope_embed : null )
          && function_exists( 'fw_si_product_facet_api_request' ) )
          ? fw_si_product_facet_api_request( $search_query )
          : null;
        if ( $payload === null && ! $is_404_recovery
          && isset( $GLOBALS['fw_si_search_payload'], $GLOBALS['fw_si_search_payload_query_key'] )
          && is_array( $GLOBALS['fw_si_search_payload'] )
          && (string) $GLOBALS['fw_si_search_payload_query_key'] === (string) $search_query
          && ( $fw_facet_request === null || isset( $GLOBALS['fw_si_search_payload']['facets'] ) ) ) {
          $payload                        = $GLOBALS['fw_si_search_payload'];
          $fw_si_payload_reused_from_loop = true;
        }
        if ( $payload === null ) {
          $rc_opts = function_exists( 'fw_si_result_control_search_options_for_block' )
            ? fw_si_result_control_search_options_for_block( $is_404_recovery )
            : [];
          $fw_si_api_words = $search_query;
          if ( $fw_facet_request !== null ) {
            $rc_opts['facets'] = $fw_facet_request;
            $fw_si_api_words   = function_exists( 'fw_si_product_facet_api_words' ) ? fw_si_product_facet_api_words( $search_query ) : $search_query;
          }
          // Pass sort whenever Shopping is active (or cheapest default already set price_asc).
          if ( $fw_sort !== 'relevance' && ( $current_view === 'products' || $fw_sort === 'price_asc' ) ) {
            $rc_opts['sort'] = $fw_sort;
          }
          $payload = fw_si_get_search_results( $fw_si_api_words, $rc_opts );
        }
        if ( $qt_serp_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] serp_payload_ready=' . round( ( microtime( true ) - $qt_serp_block_start ) * 1000 ) . 'ms' ); }
        if ( ! $is_404_recovery ) {
          $payload_tab_visibility = $payload['tab_visibility'] ?? [];
          if ( is_array( $payload_tab_visibility ) ) {
            $tab_visibility = array_merge( $tab_visibility, $payload_tab_visibility );
          }
          // Prefer a visible tab for the active scope (products-only → Shopping, not All).
          if ( empty( $tab_visibility[ $current_view ] ) ) {
            $preferred = is_array( $fw_scope_embed ) && function_exists( 'fw_si_search_embed_default_view' )
              ? fw_si_search_embed_default_view( $fw_scope_embed )
              : 'all';
            if ( ! empty( $tab_visibility[ $preferred ] ) ) {
              $current_view = $preferred;
            } else {
              $fallback_order = [ 'all', 'products', 'images', 'videos', 'documents', 'audio' ];
              $picked         = '';
              foreach ( $fallback_order as $cand ) {
                if ( ! empty( $tab_visibility[ $cand ] ) ) {
                  $picked = $cand;
                  break;
                }
              }
              $current_view = $picked !== '' ? $picked : 'all';
            }
          }
          // C slice 2: AI cheapest hint may land Shopping + price_asc when ?view= was empty.
          $fw_explicit_view = sanitize_key( (string) fw_si_public_query_string( 'view', '' ) );
          $fw_explicit_sort = sanitize_key( (string) fw_si_public_query_string( 'fw_sort', '' ) );
          if ( $fw_explicit_view === '' && ! empty( $payload['suggested_view'] ) && (string) $payload['suggested_view'] === 'products'
            && ! empty( $tab_visibility['products'] ) ) {
            $current_view = 'products';
          }
          if ( $fw_explicit_sort === '' && ! empty( $payload['suggested_sort'] )
            && function_exists( 'fw_si_serp_allowed_sorts' )
            && in_array( (string) $payload['suggested_sort'], fw_si_serp_allowed_sorts(), true ) ) {
            $fw_sort = (string) $payload['suggested_sort'];
          }
          // Refresh layout class after possible view rewrite.
          $results_layout_class = $resolve_results_layout_class( $current_view, $layout, $is_404_recovery );
          $is_images_view       = ( $current_view === 'images' );
        }
        $view_ids = $payload[ $current_view ] ?? $payload['all'] ?? [];
        $view_ids = is_array( $view_ids ) ? $view_ids : [];

        // Product facets (phase 1): Shopping tab / products-only only.
        $fw_facet_sel     = function_exists( 'fw_si_product_facet_empty_selection' ) ? fw_si_product_facet_empty_selection() : [];
        $fw_facet_catalog = null;
        $fw_facet_mode    = ! $is_404_recovery
          && function_exists( 'fw_si_serp_is_product_facet_mode' )
          && fw_si_serp_is_product_facet_mode( $current_view, is_array( $fw_scope_embed ) ? $fw_scope_embed : null );
        // The service already filtered products by the checked boxes; WordPress only draws the drawer.
        if ( $fw_facet_mode && is_array( $payload['facets'] ?? null ) && function_exists( 'fw_si_product_facet_catalog_from_api' ) ) {
          $fw_facet_sel     = fw_si_product_facet_selection_from_api( $payload['facets'] );
          $fw_facet_catalog = fw_si_product_facet_catalog_from_api( $payload['facets'] );
          $GLOBALS['fw_si_facet_selection'] = $fw_facet_sel;
          // Card dropdowns read these: a paired color applies only to its category.
          $fw_si_groups = $payload['facets']['groups'] ?? [];
          $fw_si_pins   = $payload['facets']['pins'] ?? [];
          $GLOBALS['fw_si_facet_groups'] = is_array( $fw_si_groups ) ? array_map( 'intval', $fw_si_groups ) : [];
          $GLOBALS['fw_si_facet_pins']   = is_array( $fw_si_pins ) ? $fw_si_pins : [];
          if ( function_exists( 'fw_si_product_facet_query_args' ) ) {
            $fw_facet_query_args = fw_si_product_facet_query_args( $fw_facet_sel );
          }
        }

        $slice = $view_ids;
        if ( ! $is_404_recovery && $pagination_mode === 'regular' ) {
          $total_items = count( $view_ids );
          $total_pages = max( 1, (int) ceil( $total_items / max( 1, $per_page ) ) );
          $current_page = min( $current_page, $total_pages );
          $offset = ( $current_page - 1 ) * $per_page;
          $slice = array_slice( $view_ids, $offset, $per_page );
        }

        // Category pool: also render the rest of the downloaded set as hidden
        // cards (pool-held) so Shopping can change color/size/page locally with
        // no second API call. Facts/ids already ship in the facets payload.
        $fw_pool_render_ids = $slice;
        $fw_pool_held_keys  = [];
        if ( $fw_facet_mode && ! $is_404_recovery && is_array( $payload ) ) {
          $fw_pool_ids = [];
          $fv          = isset( $payload['filter_var'] ) && is_array( $payload['filter_var'] ) ? $payload['filter_var'] : null;
          if ( is_array( $fv ) && isset( $fv['products'] ) && is_array( $fv['products'] ) ) {
            $fw_pool_ids = array_map( 'strval', $fv['products'] );
          } elseif ( isset( $payload['facets']['set'] ) && is_array( $payload['facets']['set'] ) ) {
            $fw_pool_ids = array_map( 'strval', $payload['facets']['set'] );
          }
          if ( $fw_pool_ids !== [] ) {
            $seen = [];
            $fw_pool_render_ids = [];
            foreach ( $slice as $rid ) {
              $key = (string) $rid;
              if ( isset( $seen[ $key ] ) ) {
                continue;
              }
              $seen[ $key ]           = true;
              $fw_pool_render_ids[]   = $rid;
            }
            foreach ( $view_ids as $rid ) {
              $key = (string) $rid;
              if ( isset( $seen[ $key ] ) ) {
                continue;
              }
              $seen[ $key ]         = true;
              $fw_pool_render_ids[] = $rid;
              $fw_pool_held_keys[ $key ] = true;
            }
            foreach ( $fw_pool_ids as $rid ) {
              $key = (string) $rid;
              if ( isset( $seen[ $key ] ) ) {
                continue;
              }
              $seen[ $key ]         = true;
              $fw_pool_render_ids[] = $rid;
              $fw_pool_held_keys[ $key ] = true;
            }
          }
        }

        $qt_build_start = $qt_serp_debug ? microtime( true ) : 0;
        if ( function_exists( 'fw_si_prime_result_post_caches' ) ) {
          $prime_ids = $is_404_recovery ? array_slice( $slice, 0, 12 ) : $fw_pool_render_ids;
          fw_si_prime_result_post_caches( $prime_ids );
        }
        foreach ( $fw_pool_render_ids as $rid ) {
          if ( $is_404_recovery && count( $serp_display ) >= 6 ) {
            break;
          }
          $is_syn = function_exists( 'fw_si_result_control_is_synthetic_result_id' ) && fw_si_result_control_is_synthetic_result_id( $rid );
          if ( $is_syn ) {
            $serp_display[] = [
              'type'      => 'synthetic',
              'rid'       => (string) $rid,
              'pool_held' => isset( $fw_pool_held_keys[ (string) $rid ] ),
            ];
            continue;
          }
          $resolved = function_exists( 'fw_si_resolve_post_id' ) ? fw_si_resolve_post_id( $rid ) : null;
          if ( $resolved === null && ( is_int( $rid ) || ( is_string( $rid ) && is_numeric( $rid ) && (string) (int) $rid === (string) $rid ) ) ) {
            $resolved = (int) $rid;
          }
          if ( $resolved === null || $resolved <= 0 ) {
            continue;
          }
          $post = get_post( $resolved );
          if ( ! $post instanceof WP_Post ) {
            continue;
          }
          if ( $is_404_recovery && ! fw_si_serp_post_allowed_for_404_recovery( $post ) ) {
            continue;
          }
          $serp_display[] = [
            'type'       => 'post',
            'post'       => $post,
            'lookup_rid' => $rid,
            'pool_held'  => isset( $fw_pool_held_keys[ (string) $rid ] ),
          ];
        }
        if ( $qt_serp_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] serp_build_display=' . round( ( microtime( true ) - $qt_build_start ) * 1000 ) . 'ms posts_resolved=' . count( $serp_display ) . ' slice=' . count( $slice ) ); }
        $fw_si_analytics_bp = '';
        if ( $is_404_recovery && function_exists( 'fw_si_analytics_broken_path_from_request' ) ) {
          $fw_si_analytics_bp = fw_si_analytics_broken_path_from_request();
        }
        $fw_si_analytics_src = $fw_si_results_source;
        // Filters-only results have no words to record.
        $fw_si_is_junk = $fw_si_filters_only || ( function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $search_query ) );
        $fw_si_usage_counted = is_array( $payload ) && ! empty( $payload['_fw_usage_counted'] );
        $fw_si_usage_queued  = is_array( $payload ) && ! empty( $payload['_fw_usage_queued'] ) && function_exists( 'fw_si_cached_search_queue_note_analytics' );
        // Continued from live search: the API counted the session already, but this is still the visitor's search.
        if ( ! $fw_si_usage_counted && ! $fw_si_usage_queued && ! $is_404_recovery && ! $fw_si_filters_only && is_array( $payload ) && function_exists( 'fw_si_live_claim_serp_session' ) ) {
          $fw_si_usage_counted = fw_si_live_claim_serp_session( $search_query );
        }
        if ( ! $fw_si_payload_reused_from_loop && ! $fw_si_is_junk && $fw_si_usage_queued ) {
          // Counted later in a batch: analytics records it once the service has counted it.
          fw_si_cached_search_queue_note_analytics( (string) $payload['_fw_usage_queued'], $fw_si_analytics_src, isset( $payload['all'] ) && is_array( $payload['all'] ) ? count( $payload['all'] ) : 0, $fw_si_analytics_bp );
        } elseif ( ! $fw_si_payload_reused_from_loop && ! $fw_si_is_junk && $fw_si_usage_counted && function_exists( 'fw_si_analytics_record_search' ) && is_array( $payload ) ) {
          $total_returned = isset( $payload['all'] ) && is_array( $payload['all'] ) ? count( $payload['all'] ) : 0;
          if ( function_exists( 'fw_si_analytics_debug_log' ) && fw_si_analytics_debug_log() ) {
            fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] block calling record_search query=' . substr( $search_query, 0, 80 ) . ' source=' . $fw_si_analytics_src . ' total_returned=' . $total_returned );
          }
          fw_si_analytics_record_search( $search_query, $fw_si_analytics_src, $total_returned, $fw_si_analytics_bp, true );
        }
        $fw_si_mirror_smart404_ok = ! $is_404_recovery || (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
        if ( ! $fw_si_payload_reused_from_loop && $fw_si_mirror_smart404_ok && $search_query !== '' && is_array( $payload ) && function_exists( 'fw_si_analytics_normalize_search_analytics_context' ) && function_exists( 'fw_si_analytics_print_search_dedupe_client_mirror' ) ) {
          $fw_si_ctx = fw_si_analytics_normalize_search_analytics_context( $search_query, $fw_si_analytics_src, $fw_si_analytics_bp );
          if ( is_array( $fw_si_ctx ) && ! empty( $fw_si_ctx['sig'] ) ) {
            fw_si_analytics_print_search_dedupe_client_mirror( (string) $fw_si_ctx['sig'] );
          }
        }
      }

      $fw_si_api0_u = '';
      $fw_si_api0_b = '';
      if ( ( $search_query !== '' || $fw_si_filters_only ) && isset( $payload ) && is_array( $payload ) ) {
        $fw_si_bb = function_exists( 'fw_si_serp_api0_slots_from_payload' ) ? fw_si_serp_api0_slots_from_payload( $payload ) : [ 'below' => '', 'under' => '' ];
        $fw_si_api0_u = $fw_si_bb['under'];
      } elseif ( $search_query === '' && function_exists( 'fw_si_service_attribution_ensure' ) ) {
        // The service's attribution from its latest response: no search to run, so no API call on this page.
        $fw_si_bb     = fw_si_service_attribution_ensure();
        $fw_si_api0_u = $fw_si_bb['under'];
        $fw_si_api0_b = $fw_si_bb['below'];
      }
      if ( function_exists( 'fw_si_serp_api0_emit_under' ) && $fw_si_api0_u !== '' ) {
        fw_si_serp_api0_emit_under( $fw_si_api0_u );
      }
      if ( $search_query === '' && ! $fw_si_filters_only && function_exists( 'fw_si_serp_api0_emit_below' ) && $fw_si_api0_b !== '' ) {
        fw_si_serp_api0_emit_below( $fw_si_api0_b, true );
      }
      ?>

      <?php if ( ( $search_query !== '' || $fw_si_filters_only ) && $payload !== null ) : ?>
        <?php
        // Spelling help from the service (spell_kind):
        // - spelling: what was typed found nothing; the heading shows the fixed words, the line under it says so.
        // - partial: a word matching nothing was fixed to one that fits the other words ("red bakpak" as red
        //   backpacks); the heading shows the fixed words.
        // - dropped / suggest: words matching nothing were left out (spell_dropped) and appear crossed out in the
        //   heading ("red ~~ferari~~"); suggest also offers a close fix ("Did you mean camping stove?").
        // Up to three "Did you mean" words follow; each has results. Joined words ("t shirt" as tshirt) are the
        // same search to the visitor, so nothing is shown for them.
        $spell_heading  = '';
        $spell_line     = '';
        $spell_dropped  = [];
        $spell_kind     = (string) ( $payload['spell_kind'] ?? '' );
        $spell_original = isset( $payload['spell_original'] ) && is_string( $payload['spell_original'] ) && $payload['spell_original'] !== '' ? $payload['spell_original'] : $search_query;
        $spell_fix      = is_string( $payload['spell_suggestion'] ?? null ) ? trim( $payload['spell_suggestion'] ) : '';
        if ( ! $is_404_recovery && in_array( $spell_kind, [ 'spelling', 'partial', 'suggest', 'dropped' ], true ) ) {
          $spell_words = is_array( $payload['spell_alternatives'] ?? null ) ? $payload['spell_alternatives'] : [];
          // Cross out left-out words for dropped/suggest and for spelling/partial headings ("pink shot"
          // after "pink shoes" still crosses out pink when it matches nothing).
          foreach ( is_array( $payload['spell_dropped'] ?? null ) ? $payload['spell_dropped'] : [] as $dropped_word ) {
            if ( is_string( $dropped_word ) && $dropped_word !== '' ) {
              $spell_dropped[ strtolower( $dropped_word ) ] = true;
            }
          }
          if ( in_array( $spell_kind, [ 'dropped', 'suggest' ], true ) ) {
            if ( $spell_kind === 'suggest' && $spell_fix !== '' ) {
              array_unshift( $spell_words, $spell_fix );
            }
          } elseif ( $spell_fix !== '' && strtolower( trim( $spell_original ) ) !== strtolower( $spell_fix ) ) {
            $spell_heading = $spell_fix;
            if ( $spell_kind === 'spelling' ) {
              $spell_line = sprintf(
                /* translators: %s: search term the visitor typed, which found nothing (the results below are for a corrected spelling) */
                esc_html__( 'No results for %s.', 'searchus' ),
                '<strong>' . esc_html( $spell_original ) . '</strong>'
              );
            }
          }
          $spell_links = [];
          foreach ( $spell_words as $spell_word ) {
            if ( is_string( $spell_word ) && trim( $spell_word ) !== '' && count( $spell_links ) < 3 ) {
              $spell_links[] = '<a href="' . esc_url( add_query_arg( [ 's' => $spell_word, 'view' => $current_view ], $form_action ) ) . '">' . esc_html( $spell_word ) . '</a>';
            }
          }
          if ( $spell_links ) {
            $spell_line = trim( $spell_line . ' ' . fw_si_serp_did_you_mean_html( $spell_links ) );
          }
        }
        // Typed words the spelling fix replaced ("shoe" → "shot"): cross out in the search box only.
        $spell_input_strike = [];
        if ( ! $is_404_recovery && in_array( $spell_kind, [ 'spelling', 'partial' ], true ) && $spell_fix !== '' ) {
          foreach ( fw_si_serp_spell_replaced_words( $spell_original, $spell_fix ) as $replaced_word ) {
            $spell_input_strike[ strtolower( $replaced_word ) ] = $replaced_word;
          }
        }
        // Product options and colour photos follow the words the results are for.
        $spell_match_query = $spell_heading !== '' ? $spell_heading : $search_query;
        if ( function_exists( 'fw_si_term_highlight_set_applied_query' ) ) {
          fw_si_term_highlight_set_applied_query( (string) $spell_match_query );
        }
        if ( function_exists( 'fw_si_wc_serp_results_query' ) ) {
          fw_si_wc_serp_results_query( $spell_heading );
        }
        ?>
        <?php if ( $spell_input_strike ) : ?>
        <span class="fw-si-serp-input-strike-words" hidden aria-hidden="true">
          <?php foreach ( $spell_input_strike as $strike_word ) : ?>
            <span data-fw-si-strike-word="<?php echo esc_attr( $strike_word ); ?>"></span>
          <?php endforeach; ?>
        </span>
        <?php endif; ?>
        <?php if ( ! $is_404_recovery ) : ?>
        <?php
            $tabs_to_render = array_values( array_filter( $tabs, function ( $tab ) use ( $tab_visibility ) {
              $tab_id = (string) ( $tab['id'] ?? '' );
              // Respect payload tab_visibility for all tabs (including All when scope hides it).
              return $tab_id !== '' && ! empty( $tab_visibility[ $tab_id ] );
            } ) );
            // Single tab (e.g. products-only Shopping) is redundant with the scope banner — omit the bar.
            $show_serp_tabs = count( $tabs_to_render ) > 1;
        ?>
        <?php if ( $show_serp_tabs ) : ?>
        <nav class="fw-si-serp-tabs" aria-label="<?php esc_attr_e( 'Search result types', 'searchus' ); ?>">
          <ul class="fw-si-serp-tabs-list" role="tablist">
            <?php foreach ( $tabs_to_render as $tab ) : ?>
              <?php
              $tab_args = [ 's' => $search_query, 'view' => $tab['id'] ];
              $url    = add_query_arg( $tab_args, $form_action );
              $active = $current_view === $tab['id'];
              ?>
              <li class="fw-si-serp-tab-item" role="presentation">
                <a href="<?php echo esc_url( $url ); ?>"
                   class="fw-si-serp-tab-link<?php echo $active ? ' fw-si-serp-tab-active' : ''; ?>"
                   role="tab"
                   aria-selected="<?php echo $active ? 'true' : 'false'; ?>">
                  <?php echo esc_html( $tab['label'] ); ?>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        </nav>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        // Use payload result_count for "all" view so video variants count as 2 (Option C); otherwise count of current view IDs.
        $count = $is_404_recovery ? count( $serp_display ) : ( ( $current_view === 'all' && isset( $payload['result_count'] ) && empty( $fw_facet_query_args ) ) ? (int) $payload['result_count'] : count( $view_ids ) );
        $show_per_page_control = ( ! $is_404_recovery && $pagination_mode === 'regular' && $count > min( $per_page_allowed ) );
        // Sort: Shopping / products tab only (never All — pages mixed in).
        $show_sort_control     = ( ! $is_404_recovery && $fw_facet_mode && $count > 0 );
        $fw_si_show_pager      = ( ! $is_404_recovery && $pagination_mode === 'regular' && $count > 0 && $total_pages > 1 );
        $fw_si_show_facets     = ( $fw_facet_mode && is_array( $fw_facet_catalog ) && ! empty( $fw_facet_catalog['has_facets'] ) && function_exists( 'fw_si_render_product_facets_ui' ) );
        $fw_si_page_link_args = array_merge(
          [
            's'        => $search_query,
            'view'     => $current_view,
            'per_page' => $per_page,
          ],
          is_array( $fw_facet_query_args ) ? $fw_facet_query_args : []
        );
        if ( $show_sort_control && $fw_sort !== '' && $fw_sort !== 'relevance' ) {
          $fw_si_page_link_args['fw_sort'] = $fw_sort;
        }
        ?>
        <?php if ( ! ( $is_404_recovery && empty( $serp_display ) ) || $spell_line !== '' ) : ?>
        <div class="fw-si-serp-status">
          <?php if ( $spell_line !== '' ) : ?>
          <p class="fw-si-serp-status__group fw-si-serp-spell-suggestion"><?php echo $spell_line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Translated text is escaped; links are built with esc_url / esc_html above. ?></p>
          <?php endif; ?>
          <?php if ( ! ( $is_404_recovery && empty( $serp_display ) ) ) : ?>
          <h2 class="fw-si-serp-status__group fw-si-serp-heading">
            <?php
            if ( $is_404_recovery ) {
              $recovery_query_text = is_string( $recovery_query_text ) ? trim( $recovery_query_text ) : '';
              if ( $hide_recovery_detail || $recovery_query_text === '' ) {
                esc_html_e( 'Page not found; here are similar results.', 'searchus' );
              } else {
                printf(
                  /* translators: %s: search query used to find similar results */
                  esc_html__( 'Page not found; here are similar results for %s', 'searchus' ),
                  '<span class="fw-si-serp-heading-query">' . esc_html( $recovery_query_text ) . '</span>'
                );
              }
            } else {
              if ( $fw_si_filters_only && is_array( $fw_facet_catalog ) && function_exists( 'fw_si_product_facet_selection_heading' ) ) {
                // No words: the heading names the filters ("Black, Blue, Size 10").
                $fw_si_heading_query = esc_html( fw_si_product_facet_selection_heading( $fw_facet_catalog, $fw_facet_sel ) );
              } else {
                $fw_si_heading_query = $spell_dropped ? fw_si_serp_query_with_dropped_html( $spell_heading !== '' ? $spell_heading : $search_query, $spell_dropped ) : esc_html( $spell_heading !== '' ? $spell_heading : $search_query );
              }
              $fw_si_heading_query = '<span class="fw-si-serp-heading-query">' . $fw_si_heading_query . '</span>';
              if ( $count > 0 ) {
                printf(
                  /* translators: 1: number of results, 2: search query */
                  esc_html( _n( '%1$s Search Result for: %2$s', '%1$s Search Results for: %2$s', $count, 'searchus' ) ),
                  esc_html( number_format_i18n( $count ) ),
                  $fw_si_heading_query // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_html pieces.
                );
              } else {
                printf(
                  /* translators: %s: search query */
                  esc_html__( 'Search Results for: %s', 'searchus' ),
                  $fw_si_heading_query // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_html pieces.
                );
              }
            }
            $synonym = $payload['synonym_match'] ?? null;
            if ( ! ( $is_404_recovery && $hide_recovery_detail ) && $synonym && ! empty( $synonym['query'] ) && ! empty( $synonym['canonical'] ) ) {
              printf(
                /* translators: 1: matched query term, 2: canonical synonym */
                esc_html__( ' (%1$s is a synonym of %2$s)', 'searchus' ),
                '<span class="fw-si-serp-synonym-query">' . esc_html( $synonym['query'] ) . '</span>',
                '<span class="fw-si-serp-synonym-canonical">' . esc_html( $synonym['canonical'] ) . '</span>'
              );
            }
            ?>
          </h2>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ( $is_404_recovery && $count > 0 ) : ?>
          <div class="fw-si-serp-results-meta">
            <p class="fw-si-serp-result-count">
              <?php
              printf(
                /* translators: %d: number of results */
                esc_html__( '%d Results', 'searchus' ),
                (int) $count
              );
              ?>
            </p>
          </div>
        <?php endif; ?>
        <?php if ( $fw_si_show_facets ) : ?>
          <?php // Category and Filter buttons with their chips; the browser fills in the chips. ?>
          <div class="fw-si-serp-chips" data-fw-si-chips>
            <?php
            fw_si_render_product_facets_ui(
              $fw_facet_catalog,
              $fw_facet_sel,
              $form_action,
              $search_query,
              $current_view,
              $fw_scope_id,
              $per_page
            );
            ?>
          </div>
        <?php endif; ?>
        <?php if ( $fw_si_show_pager || $show_per_page_control || $show_sort_control ) : ?>
          <div class="fw-si-serp-results-meta fw-si-serp-results-meta--pager">
            <?php if ( $fw_si_show_pager ) : ?>
              <nav class="fw-si-serp-pagination fw-si-serp-pagination--inline" aria-label="<?php esc_attr_e( 'Pagination', 'searchus' ); ?>">
                <?php if ( $current_page > 1 ) : ?>
                  <a class="fw-si-serp-pagination__link" href="<?php echo esc_url( add_query_arg( array_merge( $fw_si_page_link_args, [ 'fw_page' => $current_page - 1 ] ), $form_action ) ); ?>">
                    <?php esc_html_e( 'Previous', 'searchus' ); ?>
                  </a>
                <?php endif; ?>
                <span class="fw-si-serp-pagination__status">
                  <?php
                  printf(
                    /* translators: 1: Current page number, 2: Total number of pages. */
                    esc_html__( 'Page %1$d of %2$d', 'searchus' ),
                    (int) $current_page,
                    (int) $total_pages
                  );
                  ?>
                </span>
                <?php if ( $current_page < $total_pages ) : ?>
                  <a class="fw-si-serp-pagination__link" href="<?php echo esc_url( add_query_arg( array_merge( $fw_si_page_link_args, [ 'fw_page' => $current_page + 1 ] ), $form_action ) ); ?>">
                    <?php esc_html_e( 'Next', 'searchus' ); ?>
                  </a>
                <?php endif; ?>
              </nav>
            <?php endif; ?>
            <?php if ( $fw_si_show_pager && ( $show_per_page_control || $show_sort_control ) ) : ?>
              <?php // Desktop: pages left, controls right. Phones: side by side with this dash between. ?>
              <span class="fw-si-serp-results-meta-sep fw-si-serp-results-meta-sep--join" aria-hidden="true">–</span>
            <?php endif; ?>
            <?php if ( $show_sort_control || $show_per_page_control ) : ?>
              <div class="fw-si-serp-meta-controls">
            <?php if ( $show_sort_control ) : ?>
              <form class="fw-si-serp-sort-form" method="get" action="<?php echo esc_url( $form_action ); ?>">
                <input type="hidden" name="s" value="<?php echo esc_attr( $search_query ); ?>" />
                <input type="hidden" name="view" value="<?php echo esc_attr( $current_view ); ?>" />
                <input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $per_page ); ?>" />
                <?php if ( $fw_scope_id !== '' ) : ?>
                <input type="hidden" name="fw_scope" value="<?php echo esc_attr( $fw_scope_id ); ?>" />
                <?php endif; ?>
                <?php if ( function_exists( 'fw_si_product_facet_echo_hidden_inputs' ) && is_array( $fw_facet_sel ) ) {
                  fw_si_product_facet_echo_hidden_inputs( $fw_facet_sel );
                } ?>
                <?php
                $fw_sort_skip = [ 's', 'view', 'fw_scope', 'per_page', 'fw_sort', 'fw_page' ];
                if ( function_exists( 'fw_si_product_facet_query_args' ) && is_array( $fw_facet_sel ) ) {
                  $fw_sort_skip = array_merge( $fw_sort_skip, array_map( 'strval', array_keys( fw_si_product_facet_query_args( $fw_facet_sel ) ) ) );
                }
                fw_si_echo_action_query_hidden_inputs( $form_action, $fw_sort_skip );
                $fw_sort_options = [
                  'relevance'  => __( 'Best match', 'searchus' ),
                  'price_asc'  => __( 'Price: low → high', 'searchus' ),
                  'price_desc' => __( 'Price: high → low', 'searchus' ),
                  'newest'     => __( 'Newest', 'searchus' ),
                ];
                ?>
                <label for="fw-si-serp-sort"><?php esc_html_e( 'Sort:', 'searchus' ); ?></label>
                <select id="fw-si-serp-sort" class="fw-si-serp-select" name="fw_sort" onchange="this.form.submit()">
                  <?php foreach ( $fw_sort_options as $fw_sort_key => $fw_sort_label ) : ?>
                    <option value="<?php echo esc_attr( $fw_sort_key ); ?>" <?php selected( $fw_sort, $fw_sort_key ); ?>>
                      <?php echo esc_html( $fw_sort_label ); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </form>
            <?php endif; ?>
            <?php if ( $show_per_page_control ) : ?>
              <form class="fw-si-serp-per-page-form" method="get" action="<?php echo esc_url( $form_action ); ?>">
                <input type="hidden" name="s" value="<?php echo esc_attr( $search_query ); ?>" />
                <input type="hidden" name="view" value="<?php echo esc_attr( $current_view ); ?>" />
                <?php if ( $show_sort_control ) : ?>
                <input type="hidden" name="fw_sort" value="<?php echo esc_attr( $fw_sort ); ?>" />
                <?php endif; ?>
                <?php if ( $fw_scope_id !== '' ) : ?>
                <input type="hidden" name="fw_scope" value="<?php echo esc_attr( $fw_scope_id ); ?>" />
                <?php endif; ?>
                <?php if ( function_exists( 'fw_si_product_facet_echo_hidden_inputs' ) && is_array( $fw_facet_sel ) ) {
                  fw_si_product_facet_echo_hidden_inputs( $fw_facet_sel );
                } ?>
                <?php
                $fw_per_page_skip = [ 's', 'view', 'fw_scope', 'per_page', 'fw_sort' ];
                if ( function_exists( 'fw_si_product_facet_query_args' ) && is_array( $fw_facet_sel ) ) {
                  $fw_per_page_skip = array_merge( $fw_per_page_skip, array_map( 'strval', array_keys( fw_si_product_facet_query_args( $fw_facet_sel ) ) ) );
                }
                fw_si_echo_action_query_hidden_inputs( $form_action, $fw_per_page_skip );
                ?>
                <label for="fw-si-serp-per-page"><?php esc_html_e( 'Results Per Page:', 'searchus' ); ?></label>
                <select id="fw-si-serp-per-page" class="fw-si-serp-select" name="per_page" onchange="this.form.submit()">
                  <?php foreach ( $per_page_allowed as $per_page_option ) : ?>
                    <option value="<?php echo esc_attr( (string) $per_page_option ); ?>" <?php selected( $per_page, $per_page_option ); ?>>
                      <?php echo esc_html( (string) $per_page_option ); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </form>
            <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ( ! empty( $serp_display ) ) : ?>
          <?php
          $continuous_scroll_enabled = ( ! $is_404_recovery && $pagination_mode === 'continuous' );
          $results_extra_class  = $is_404_recovery ? ' fw-si-serp-results--404-recovery' : '';
          $result_meta_map      = $payload['result_meta'] ?? [];
          $site_host_parsed     = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
          $site_host_raw        = is_string( $site_host_parsed ) ? $site_host_parsed : '';
          $site_host_norm       = strtolower( preg_replace( '/^www\./i', '', $site_host_raw ) );
          ?>
          <?php
          $fw_si_results_broken_path = ( $is_404_recovery && function_exists( 'fw_si_analytics_broken_path_from_request' ) ) ? fw_si_analytics_broken_path_from_request() : '';
          ?>
          <div class="fw-si-serp-results fw-si-serp-results--<?php echo esc_attr( $results_layout_class ); ?><?php echo esc_attr( $results_extra_class ); ?>"<?php echo $continuous_scroll_enabled ? ' data-pagination-mode="continuous" data-page-size="' . esc_attr( (string) $per_page ) . '"' : ''; ?> data-fw-search-query="<?php echo esc_attr( $search_query ); ?>" data-fw-search-source="<?php echo esc_attr( $fw_si_results_source ); ?>" data-fw-broken-path="<?php echo esc_attr( $fw_si_results_broken_path ); ?>">
            <?php
            $render_index = 0;
            $qt_render_start = $qt_serp_debug ? microtime( true ) : 0;
            $fw_si_caption_map_preloaded = get_option( 'fw_si_caption_tracks_map', [] );
            if ( ! is_array( $fw_si_caption_map_preloaded ) ) { $fw_si_caption_map_preloaded = []; }
            $fw_si_media_meta_preloaded = get_option( 'fw_si_media_meta_map', [] );
            if ( ! is_array( $fw_si_media_meta_preloaded ) ) { $fw_si_media_meta_preloaded = []; }
            $fw_si_live_product_cta = function_exists( 'fw_si_serp_collect_live_product_cta_overrides' )
              ? fw_si_serp_collect_live_product_cta_overrides( $serp_display )
              : [];
            foreach ( $serp_display as $row ) {
              if ( isset( $row['type'] ) && $row['type'] === 'synthetic' ) {
                $rid = isset( $row['rid'] ) ? (string) $row['rid'] : '';
                if ( $rid === '' ) {
                  continue;
                }
                $is_lazy_hidden   = $continuous_scroll_enabled && $render_index >= $per_page;
                $result_item_class = 'fw-si-serp-result' . ( $is_lazy_hidden ? ' fw-si-serp-result--lazy' : '' );
                $urls_map         = $payload['urls'] ?? [];
                $titles_map       = $payload['titles'] ?? [];
                $excerpts_map     = $payload['excerpts'] ?? [];
                $favicons_map     = $payload['favicons'] ?? [];
                $link             = '';
                if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                  $tmp = fw_si_result_control_map_get( $urls_map, $rid );
                  if ( is_string( $tmp ) ) {
                    $link = $tmp;
                  }
                }
                if ( $link === '' && isset( $urls_map[ $rid ] ) && is_string( $urls_map[ $rid ] ) ) {
                  $link = $urls_map[ $rid ];
                }
                if ( $link === '' ) {
                  $render_index++;
                  continue;
                }
                $title = '';
                if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                  $tmp = fw_si_result_control_map_get( $titles_map, $rid );
                  if ( is_string( $tmp ) ) {
                    $title = $tmp;
                  }
                }
                if ( $title === '' && isset( $titles_map[ $rid ] ) && is_string( $titles_map[ $rid ] ) ) {
                  $title = $titles_map[ $rid ];
                }
                if ( $title === '' ) {
                  $title = $link;
                }
                $excerpt_base = '';
                if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                  $tmp = fw_si_result_control_map_get( $excerpts_map, $rid );
                  if ( is_string( $tmp ) ) {
                    $excerpt_base = $tmp;
                  }
                }
                if ( $excerpt_base === '' && isset( $excerpts_map[ $rid ] ) && is_string( $excerpts_map[ $rid ] ) ) {
                  $excerpt_base = $excerpts_map[ $rid ];
                }
                $syn_meta = [];
                if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                  $tmp = fw_si_result_control_map_get( $result_meta_map, $rid );
                  if ( is_array( $tmp ) ) {
                    $syn_meta = $tmp;
                  }
                }
                if ( empty( $syn_meta ) && isset( $result_meta_map[ $rid ] ) && is_array( $result_meta_map[ $rid ] ) ) {
                  $syn_meta = $result_meta_map[ $rid ];
                }
                $injection_id = isset( $syn_meta['injection_id'] ) ? (string) $syn_meta['injection_id'] : '';
                $inject_serp_type = 'post';
                if ( function_exists( 'fw_si_injection_content_type_to_serp_class' ) && isset( $syn_meta['type'] ) ) {
                  $inject_serp_type = fw_si_injection_content_type_to_serp_class( (string) $syn_meta['type'] );
                }
                $icon_url     = '';
                if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                  $tmp = fw_si_result_control_map_get( $favicons_map, $rid );
                  if ( is_string( $tmp ) && $tmp !== '' ) {
                    $icon_url = $tmp;
                  }
                }
                if ( $icon_url === '' && function_exists( 'fw_si_serp_favicon_url' ) ) {
                  $icon_url = fw_si_serp_favicon_url( $link );
                }
                if ( $icon_url === '' ) {
                  $icon_url = get_site_icon_url( 32 );
                }
                $host_raw = wp_parse_url( $link, PHP_URL_HOST );
                $path_raw = wp_parse_url( $link, PHP_URL_PATH );
                $host     = is_string( $host_raw ) ? $host_raw : '';
                $path     = is_string( $path_raw ) ? $path_raw : '';
                $path = $path !== '' ? $path : '/';
                $host_norm = strtolower( preg_replace( '/^www\./i', '', $host ) );
                if ( $host !== '' && $site_host_norm !== '' && $host_norm === $site_host_norm ) {
                  $url_display = $path;
                } else {
                  $url_display = $host ? ( $host . $path ) : ( $path ?: $link );
                }
                $article_id = 'fw-si-inject-' . preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $rid );
                $syn_is_product = ( $current_view === 'all' && $inject_serp_type === 'product' );
                if ( $syn_is_product ) {
                  $hero_images_syn = isset( $payload['hero_images'] ) && is_array( $payload['hero_images'] ) ? $payload['hero_images'] : [];
                  $synth_thumb     = '';
                  if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                    $thtmp = fw_si_result_control_map_get( $hero_images_syn, $rid );
                    if ( is_string( $thtmp ) && $thtmp !== '' ) {
                      $synth_thumb = $thtmp;
                    }
                  }
                  if ( $synth_thumb === '' && isset( $hero_images_syn[ $rid ] ) && is_string( $hero_images_syn[ $rid ] ) ) {
                    $synth_thumb = $hero_images_syn[ $rid ];
                  }
                  $show_product_thumb_on_top = $current_view === 'all' && $results_layout_class === 'list';
                  $show_thumb_in_grid        = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true ) && ! $show_product_thumb_on_top;
                  $show_thumb_area_syn       = $show_product_thumb_on_top || $show_thumb_in_grid;
                  $is_grid_card_syn          = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true );
                  // Paid inserts: show title exactly as saved (no automatic title-casing).
                  $display_title_syn = (string) $title;
                  $title_class_syn           = 'fw-si-serp-result-title';
                  if ( $is_grid_card_syn ) {
                    $title_class_syn .= ' fw-si-serp-result-title--clamp-2';
                  }
                  $product_desc_syn = trim( (string) ( $syn_meta['product_description'] ?? $excerpt_base ) );
                  if ( $product_desc_syn === '' ) {
                    $product_desc_syn = $excerpt_base;
                  }
                  if ( $product_desc_syn !== '' && substr( $product_desc_syn, -3 ) !== '...' ) {
                    $product_desc_syn = rtrim( rtrim( $product_desc_syn, '.' ) ) . '...';
                  }
                  $inject_product_attrs = [ 'data-fw-injected' => '1' ];
                  if ( $injection_id !== '' ) {
                    $inject_product_attrs['data-fw-injection-id'] = $injection_id;
                  }
                  ?>
              <article class="<?php echo esc_attr( $result_item_class ); ?> fw-si-serp-result--default fw-si-serp-result--type-product fw-si-serp-result--paid-insert" id="<?php echo esc_attr( $article_id ); ?>"<?php echo $is_lazy_hidden ? ' style="display:none !important;"' : ''; ?>>
                <?php if ( $show_thumb_area_syn ) : ?>
                  <a href="<?php echo esc_url( $link ); ?>" class="fw-si-serp-result-thumb"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1">
                    <?php if ( $synth_thumb !== '' ) : ?>
                      <img src="<?php echo esc_url( $synth_thumb ); ?>" alt="" loading="lazy" />
                    <?php else : ?>
                      <?php
                      $synth_placeholder = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="225" height="225" viewBox="0 0 225 225"><rect fill="#f1f3f4" width="225" height="225"/><rect x="82" y="72" width="61" height="81" rx="2" fill="none" stroke="#bdc1c6" stroke-width="2"/><path d="M90 90h43M90 102h30M90 114h38" stroke="#bdc1c6" stroke-width="2" stroke-linecap="round"/></svg>' );
                      ?>
                      <img src="<?php echo esc_attr( $synth_placeholder ); ?>" alt="" class="fw-si-serp-result-thumb-placeholder" loading="lazy" width="225" height="225" />
                    <?php endif; ?>
                  </a>
                <?php endif; ?>
                <div class="fw-si-serp-result-body">
                  <div class="fw-si-serp-result-header">
                    <?php if ( ! $show_thumb_area_syn ) : ?>
                      <span class="fw-si-serp-result-icon">
                        <?php
                        if ( $icon_url ) {
                          echo '<img src="' . esc_url( $icon_url ) . '" width="32" height="32" alt="" class="fw-si-serp-result-favicon" loading="lazy" />';
                        } else {
                          echo '<span class="fw-si-serp-result-icon-placeholder" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="18" height="24" x="7" y="4" rx="1" stroke="#9aa0a6" stroke-width="1.5" fill="none"/><path d="M11 9h10M11 13h10M11 17h6" stroke="#9aa0a6" stroke-width="1.5" stroke-linecap="round"/></svg></span>';
                        }
                        ?>
                      </span>
                    <?php endif; ?>
                    <div class="fw-si-serp-result-meta">
                      <h2 class="<?php echo esc_attr( $title_class_syn ); ?>">
                        <a href="<?php echo esc_url( $link ); ?>"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php echo esc_html( $display_title_syn ); ?></a>
                      </h2>
                      <div class="fw-si-serp-result-url fw-si-serp-result-url--breadcrumb">
                        <?php
                        fw_si_serp_render_result_type_breadcrumb_icon( 'product' );
                        echo '<span class="fw-si-serp-result-url-text">' . esc_html( $url_display ) . '</span>';
                        ?>
                      </div>
                    </div>
                  </div>
                  <?php if ( $product_desc_syn !== '' ) : ?>
                    <div class="fw-si-excerpt fw-si-excerpt--<?php echo esc_attr( $excerpt_length_mode ); ?>">
                      <span class="fw-si-text"><?php echo esc_html( $product_desc_syn ); ?></span>
                    </div>
                  <?php endif; ?>
                  <?php fw_si_serp_render_product_actions( $syn_meta, $inject_product_attrs ); ?>
                </div>
              </article>
                <?php
                  $render_index++;
                  continue;
                }
                $syn_is_image = ( $current_view === 'all' && $inject_serp_type === 'image' );
                if ( $syn_is_image ) {
                  $hero_images_syn_img = isset( $payload['hero_images'] ) && is_array( $payload['hero_images'] ) ? $payload['hero_images'] : [];
                  $synth_thumb_img     = $link;
                  if ( function_exists( 'fw_si_result_control_map_get' ) ) {
                    $thimg = fw_si_result_control_map_get( $hero_images_syn_img, $rid );
                    if ( is_string( $thimg ) && $thimg !== '' ) {
                      $synth_thumb_img = $thimg;
                    }
                  }
                  if ( $synth_thumb_img === '' && isset( $hero_images_syn_img[ $rid ] ) && is_string( $hero_images_syn_img[ $rid ] ) ) {
                    $synth_thumb_img = $hero_images_syn_img[ $rid ];
                  }
                  $show_thumb_top_img   = $current_view === 'all' && $results_layout_class === 'list';
                  $show_thumb_grid_img  = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true ) && ! $show_thumb_top_img;
                  $show_thumb_area_img  = $show_thumb_top_img || $show_thumb_grid_img;
                  $is_grid_img_syn      = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true );
                  $display_title_img = (string) $title;
                  $title_class_img      = 'fw-si-serp-result-title';
                  if ( $is_grid_img_syn ) {
                    $title_class_img .= ' fw-si-serp-result-title--clamp-2';
                  }
                  $syn_meta_img_line     = is_array( $syn_meta ) ? $syn_meta : [];
                  if ( function_exists( 'fw_si_serp_enrich_attachment_result_meta_from_wp' ) ) {
                    $aid_img_line = function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( (string) $link ) : 0;
                    if ( $aid_img_line > 0 ) {
                      $precomp_img = isset( $fw_si_media_meta_preloaded[ $aid_img_line ] ) && is_array( $fw_si_media_meta_preloaded[ $aid_img_line ] ) ? $fw_si_media_meta_preloaded[ $aid_img_line ] : [];
                      $syn_meta_img_line = fw_si_serp_enrich_attachment_result_meta_from_wp( $aid_img_line, $syn_meta_img_line, (string) $link, $precomp_img );
                    } elseif ( function_exists( 'fw_si_serp_enrich_media_meta_from_url_only' ) ) {
                      $syn_meta_img_line = fw_si_serp_enrich_media_meta_from_url_only( $syn_meta_img_line, (string) $link, 'image' );
                    }
                  }
                  $media_line_img        = function_exists( 'fw_si_serp_build_media_meta_line' ) ? fw_si_serp_build_media_meta_line( 'image', $syn_meta_img_line ) : '';
                  $syn_media_url         = fw_si_serp_resolve_media_modal_url( (string) $link, 'image' );
                  ?>
              <article class="<?php echo esc_attr( $result_item_class ); ?> fw-si-serp-result--image fw-si-serp-result--type-image fw-si-serp-result--paid-insert" id="<?php echo esc_attr( $article_id ); ?>"<?php echo $is_lazy_hidden ? ' style="display:none !important;"' : ''; ?>>
                <?php if ( $show_thumb_area_img ) : ?>
                  <a href="<?php echo esc_url( $link ); ?>" class="fw-si-serp-result-thumb fw-si-media-open" data-media-modal="image" data-media-url="<?php echo esc_attr( $syn_media_url ); ?>"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1">
                    <img src="<?php echo esc_url( $synth_thumb_img ); ?>" alt="" loading="lazy" />
                  </a>
                <?php endif; ?>
                <div class="fw-si-serp-result-body">
                  <div class="fw-si-serp-result-header">
                    <?php if ( ! $show_thumb_area_img ) : ?>
                      <span class="fw-si-serp-result-icon">
                        <?php
                        if ( $icon_url ) {
                          echo '<img src="' . esc_url( $icon_url ) . '" width="32" height="32" alt="" class="fw-si-serp-result-favicon" loading="lazy" />';
                        } else {
                          echo '<span class="fw-si-serp-result-icon-placeholder" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="18" height="24" x="7" y="4" rx="1" stroke="#9aa0a6" stroke-width="1.5" fill="none"/><path d="M11 9h10M11 13h10M11 17h6" stroke="#9aa0a6" stroke-width="1.5" stroke-linecap="round"/></svg></span>';
                        }
                        ?>
                      </span>
                    <?php endif; ?>
                    <div class="fw-si-serp-result-meta">
                      <h2 class="<?php echo esc_attr( $title_class_img ); ?>">
                        <a href="<?php echo esc_url( $link ); ?>" class="fw-si-media-open" data-media-modal="image" data-media-url="<?php echo esc_attr( $syn_media_url ); ?>"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php echo esc_html( $display_title_img ); ?></a>
                      </h2>
                      <div class="fw-si-serp-result-url fw-si-serp-result-url--breadcrumb">
                        <?php
                        fw_si_serp_render_result_type_breadcrumb_icon( 'image' );
                        echo '<span class="fw-si-serp-result-url-text">' . esc_html( $url_display ) . '</span>';
                        ?>
                      </div>
                    </div>
                  </div>
                  <?php if ( $media_line_img !== '' ) : ?>
                    <div class="fw-si-serp-meta-line"><?php echo esc_html( $media_line_img ); ?></div>
                  <?php endif; ?>
                </div>
              </article>
                <?php
                  $render_index++;
                  continue;
                }
                $syn_modal_kind = '';
                if ( function_exists( 'fw_si_injection_content_type_to_media_modal_kind' ) && isset( $syn_meta['type'] ) ) {
                  $syn_modal_kind = fw_si_injection_content_type_to_media_modal_kind( (string) $syn_meta['type'] );
                }
                if ( $syn_modal_kind === '' && is_string( $link ) && $link !== '' ) {
                  $syn_modal_kind = fw_si_serp_infer_attachment_media_modal_kind_from_url( (string) $link );
                }
                $syn_modal_title_for_attr = '';
                if ( $syn_modal_kind !== '' ) {
                  if ( $syn_modal_kind === 'video_embed' ) {
                    $syn_modal_title_for_attr = trim( (string) $title );
                  }
                  $syn_meta_flat           = fw_si_serp_flatten_result_meta_for_display( $syn_meta );
                  $path_syn_raw            = wp_parse_url( $link, PHP_URL_PATH );
                  $path_syn                = is_string( $path_syn_raw ) ? $path_syn_raw : '';
                  $ext_syn                 = strtolower( (string) pathinfo( $path_syn, PATHINFO_EXTENSION ) );
                  if ( $ext_syn !== '' && ( empty( $syn_meta_flat['format'] ) || trim( (string) $syn_meta_flat['format'] ) === '' ) ) {
                    $syn_meta_flat['format'] = $ext_syn;
                  }
                  if ( function_exists( 'fw_si_serp_enrich_attachment_result_meta_from_wp' ) ) {
                    $aid_syn_line = function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( (string) $link ) : 0;
                    if ( $aid_syn_line > 0 ) {
                      $precomp_syn = isset( $fw_si_media_meta_preloaded[ $aid_syn_line ] ) && is_array( $fw_si_media_meta_preloaded[ $aid_syn_line ] ) ? $fw_si_media_meta_preloaded[ $aid_syn_line ] : [];
                      $syn_meta_flat = fw_si_serp_enrich_attachment_result_meta_from_wp( $aid_syn_line, $syn_meta_flat, (string) $link, $precomp_syn );
                    } elseif ( function_exists( 'fw_si_serp_enrich_media_meta_from_url_only' ) ) {
                      $syn_meta_flat = fw_si_serp_enrich_media_meta_from_url_only( $syn_meta_flat, (string) $link, (string) $syn_modal_kind );
                    }
                  }
                  $mt_syn_line    = $syn_modal_kind === 'document' ? 'document' : $syn_modal_kind;
                  $media_line_syn = function_exists( 'fw_si_serp_build_media_meta_line' ) ? fw_si_serp_build_media_meta_line( $mt_syn_line, $syn_meta_flat ) : '';
                  $display_title_syn_med = (string) $title;
                  $syn_media_url         = fw_si_serp_resolve_media_modal_url( (string) $link, (string) $syn_modal_kind );
                  ?>
              <article class="<?php echo esc_attr( $result_item_class ); ?> fw-si-serp-result--default fw-si-serp-result--type-<?php echo esc_attr( $inject_serp_type ); ?> fw-si-serp-result--paid-insert" id="<?php echo esc_attr( $article_id ); ?>"<?php echo $is_lazy_hidden ? ' style="display:none !important;"' : ''; ?>>
                <div class="fw-si-serp-result-body">
                  <div class="fw-si-serp-result-header">
                    <span class="fw-si-serp-result-icon">
                      <?php
                      echo '<a href="' . esc_url( $link ) . '" class="fw-si-serp-result-favicon-link fw-si-media-open" data-media-modal="' . esc_attr( $syn_modal_kind ) . '" data-media-url="' . esc_attr( $syn_media_url ) . '"' . ( $syn_modal_kind === 'video_embed' && $syn_modal_title_for_attr !== '' ? ' data-media-modal-title="' . esc_attr( $syn_modal_title_for_attr ) . '"' : '' ) . ( $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : '' ) . ' data-fw-injected="1">';
                      if ( $icon_url ) {
                        echo '<img src="' . esc_url( $icon_url ) . '" width="32" height="32" alt="" class="fw-si-serp-result-favicon" loading="lazy" />';
                      } else {
                        echo '<span class="fw-si-serp-result-icon-placeholder" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="18" height="24" x="7" y="4" rx="1" stroke="#9aa0a6" stroke-width="1.5" fill="none"/><path d="M11 9h10M11 13h10M11 17h6" stroke="#9aa0a6" stroke-width="1.5" stroke-linecap="round"/></svg></span>';
                      }
                      echo '</a>';
                      ?>
                    </span>
                    <div class="fw-si-serp-result-meta">
                      <h2 class="fw-si-serp-result-title">
                        <a href="<?php echo esc_url( $link ); ?>" class="fw-si-media-open" data-media-modal="<?php echo esc_attr( $syn_modal_kind ); ?>" data-media-url="<?php echo esc_attr( $syn_media_url ); ?>"<?php echo ( $syn_modal_kind === 'video_embed' && $syn_modal_title_for_attr !== '' ) ? ' data-media-modal-title="' . esc_attr( $syn_modal_title_for_attr ) . '"' : ''; ?><?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php echo esc_html( $display_title_syn_med ); ?></a>
                      </h2>
                      <div class="fw-si-serp-result-url fw-si-serp-result-url--breadcrumb">
                        <?php
                        fw_si_serp_render_result_type_breadcrumb_icon( (string) $inject_serp_type );
                        ?>
                        <a href="<?php echo esc_url( $link ); ?>" class="fw-si-serp-result-url-text fw-si-media-open" data-media-modal="<?php echo esc_attr( $syn_modal_kind ); ?>" data-media-url="<?php echo esc_attr( $syn_media_url ); ?>"<?php echo ( $syn_modal_kind === 'video_embed' && $syn_modal_title_for_attr !== '' ) ? ' data-media-modal-title="' . esc_attr( $syn_modal_title_for_attr ) . '"' : ''; ?><?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php echo esc_html( $url_display ); ?></a>
                      </div>
                    </div>
                  </div>
                  <?php if ( $media_line_syn !== '' ) : ?>
                    <div class="fw-si-serp-meta-line"><?php echo esc_html( $media_line_syn ); ?></div>
                  <?php endif; ?>
                </div>
              </article>
                <?php
                $render_index++;
                continue;
                }
                ?>
              <article class="<?php echo esc_attr( $result_item_class ); ?> fw-si-serp-result--default fw-si-serp-result--type-<?php echo esc_attr( $inject_serp_type ); ?> fw-si-serp-result--paid-insert" id="<?php echo esc_attr( $article_id ); ?>"<?php echo $is_lazy_hidden ? ' style="display:none !important;"' : ''; ?>>
                <div class="fw-si-serp-result-body">
                  <div class="fw-si-serp-result-header">
                    <span class="fw-si-serp-result-icon">
                      <?php
                      if ( $icon_url ) {
                        echo '<img src="' . esc_url( $icon_url ) . '" width="32" height="32" alt="" class="fw-si-serp-result-favicon" loading="lazy" />';
                      } else {
                        echo '<span class="fw-si-serp-result-icon-placeholder" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="18" height="24" x="7" y="4" rx="1" stroke="#9aa0a6" stroke-width="1.5" fill="none"/><path d="M11 9h10M11 13h10M11 17h6" stroke="#9aa0a6" stroke-width="1.5" stroke-linecap="round"/></svg></span>';
                      }
                      ?>
                    </span>
                    <div class="fw-si-serp-result-meta">
                      <h2 class="fw-si-serp-result-title">
                        <a href="<?php echo esc_url( $link ); ?>"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php echo esc_html( $title ); ?></a>
                      </h2>
                      <div class="fw-si-serp-result-url fw-si-serp-result-url--breadcrumb">
                        <?php
                        fw_si_serp_render_result_type_breadcrumb_icon( (string) $inject_serp_type );
                        ?>
                        <span class="fw-si-serp-result-url-text"><?php echo esc_html( $url_display ); ?></span>
                      </div>
                    </div>
                  </div>
                  <?php if ( $excerpt_base !== '' ) : ?>
                    <div class="fw-si-excerpt fw-si-excerpt--<?php echo esc_attr( $excerpt_length_mode ); ?>" data-readmore>
                      <span class="fw-si-text"><?php echo esc_html( $excerpt_base ); ?></span>
                      <a href="<?php echo esc_url( $link ); ?>" class="fw-si-read-more"<?php echo $injection_id !== '' ? ' data-fw-injection-id="' . esc_attr( $injection_id ) . '"' : ''; ?> data-fw-injected="1"><?php esc_html_e( 'Read more', 'searchus' ); ?></a>
                    </div>
                  <?php endif; ?>
                </div>
              </article>
                <?php
                $render_index++;
                continue;
              }
              $post = isset( $row['post'] ) ? $row['post'] : null;
              if ( ! $post instanceof WP_Post ) {
                continue;
              }
              $lookup_rid = isset( $row['lookup_rid'] ) ? $row['lookup_rid'] : $post->ID;
              $is_pool_held   = ! empty( $row['pool_held'] );
              $is_lazy_hidden = ( $continuous_scroll_enabled && $render_index >= $per_page ) || $is_pool_held;
              $result_item_class = 'fw-si-serp-result'
                . ( $is_lazy_hidden && ! $is_pool_held ? ' fw-si-serp-result--lazy' : '' )
                . ( $is_pool_held ? ' fw-si-serp-result--pool-held' : '' );
              setup_postdata( $post );
              $post_id       = $post->ID;
              $post_type     = get_post_type( $post_id );
              $is_attachment = $post_type === 'attachment';
              $row_meta_raw  = fw_si_serp_payload_map_lookup( $result_meta_map, $lookup_rid, $post_id );
              $row_meta      = is_array( $row_meta_raw ) ? $row_meta_raw : [];
              if ( $post_type === 'product' && isset( $fw_si_live_product_cta[ $post_id ] ) ) {
                $row_meta = array_merge( $row_meta, $fw_si_live_product_cta[ $post_id ] );
              }
              $mime          = $is_attachment ? (string) get_post_mime_type( $post_id ) : '';
              $is_image      = $mime !== '' && strpos( $mime, 'image/' ) === 0;
              $is_pdf        = ( $mime === 'application/pdf' || $mime === 'application/x-pdf' );
              $is_doc        = $mime !== '' && ( strpos( $mime, 'application/msword' ) === 0 || strpos( $mime, 'application/vnd.openxmlformats-officedocument' ) === 0 );
              $is_video      = $mime !== '' && strpos( $mime, 'video/' ) === 0;
              $is_audio      = $mime !== '' && strpos( $mime, 'audio/' ) === 0;
              $urls_map      = $payload['urls'] ?? [];
              $link_raw      = fw_si_serp_payload_map_lookup( $urls_map, $lookup_rid, $post_id );
              // Permalink / result URL for href + breadcrumb. Modal fetch URL is separate
              // (SEO plugins often rewrite attachment permalinks into HTML).
              $link          = is_string( $link_raw ) && $link_raw !== '' ? $link_raw : get_permalink( $post_id );
              $media_url     = $is_attachment ? fw_si_serp_media_modal_file_url( (int) $post_id, (string) $link ) : (string) $link;
              if ( $is_attachment && ! $is_image && ! $is_pdf && ! $is_doc && ! $is_video && ! $is_audio ) {
                $inferred_kind = fw_si_serp_infer_attachment_media_modal_kind_from_url( $media_url );
                if ( $inferred_kind === 'pdf' ) {
                  $is_pdf = true;
                } elseif ( $inferred_kind === 'document' ) {
                  $is_doc = true;
                } elseif ( $inferred_kind === 'video' ) {
                  $is_video = true;
                } elseif ( $inferred_kind === 'audio' ) {
                  $is_audio = true;
                }
              }
              $media_variants_map = $payload['media_variants'] ?? [];
              $hero_images_map = $payload['hero_images'] ?? [];
              $media_modal_kind = '';
              if ( $is_image ) {
                $media_modal_kind = 'image';
              } elseif ( $is_pdf ) {
                $media_modal_kind = 'pdf';
              } elseif ( $is_doc ) {
                $media_modal_kind = 'document';
              } elseif ( $is_video ) {
                $media_modal_kind = 'video';
              } elseif ( $is_audio ) {
                $media_modal_kind = 'audio';
              }
              if ( $media_modal_kind !== '' && ! $is_attachment ) {
                $media_url = fw_si_serp_resolve_media_modal_url( (string) $media_url, $media_modal_kind );
              }
              $container_page_url = '';
              if ( $is_attachment ) {
                $parent_id = (int) wp_get_post_parent_id( $post_id );
                if ( $parent_id > 0 && fw_si_serp_attachment_has_verified_container_page( $post_id, $parent_id ) ) {
                  $container_page_url = get_permalink( $parent_id );
                }
              }
              $has_media_modal    = $media_modal_kind !== '';
              $mm_variants_json   = '';
              $mm_captions_json   = '';
              if ( $has_media_modal && $media_modal_kind === 'video' ) {
                $variant_raw  = fw_si_serp_payload_map_lookup( $media_variants_map, $lookup_rid, $post_id );
                $variant_urls = is_array( $variant_raw ) ? $variant_raw : [];
                if ( is_array( $variant_urls ) && ! empty( $variant_urls ) ) {
                  $variants_json = wp_json_encode( array_values( $variant_urls ) );
                  if ( is_string( $variants_json ) && $variants_json !== '' ) {
                    $mm_variants_json = $variants_json;
                  }
                }
                $caption_tracks_raw = ( isset( $fw_si_caption_map_preloaded[ $post_id ] ) && is_array( $fw_si_caption_map_preloaded[ $post_id ] ) ) ? $fw_si_caption_map_preloaded[ $post_id ] : [];
                fw_si_plugin_diagnostic_log( '[FW_SI_CC_SERP] rid=' . $lookup_rid . ' post=' . $post_id . ' local_map_has=' . ( ! empty( $caption_tracks_raw ) ? 'yes(' . count( $caption_tracks_raw ) . ')' : 'no' ) );
                if ( ! empty( $caption_tracks_raw ) ) {
                  $captions_json = wp_json_encode( array_values( $caption_tracks_raw ) );
                  if ( is_string( $captions_json ) && $captions_json !== '' ) {
                    $mm_captions_json = $captions_json;
                  }
                }
              }
              if ( $current_view === 'all' ) {
                if ( $post_type === 'product' ) {
                  $result_type = 'product';
                } elseif ( $is_image ) {
                  $result_type = 'image';
                } elseif ( $is_pdf ) {
                  $result_type = 'pdf';
                } elseif ( $is_doc ) {
                  $result_type = 'doc';
                } elseif ( $is_video ) {
                  $result_type = 'video';
                } elseif ( $is_audio ) {
                  $result_type = 'audio';
                } elseif ( $post_type === 'page' ) {
                  $result_type = 'page';
                } elseif ( $post_type === 'post' ) {
                  $result_type = 'post';
                } else {
                  $result_type = 'page';
                }
              } else {
                $result_type = '';
              }
              $is_product_card    = $post_type === 'product';
              $show_product_thumb_on_top = $is_product_card && $current_view === 'all' && $results_layout_class === 'list';
              $show_thumb_on_top  = ( $is_image && ( $current_view === 'images' || $current_view === 'media' || $current_view === 'all' ) ) || $show_product_thumb_on_top;
              $show_thumb_in_grid = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true ) && ! $show_thumb_on_top && ! $is_image;
              $show_thumb_area    = $show_thumb_on_top || $show_thumb_in_grid;
              $is_media_card      = $is_image || $is_pdf || $is_doc || $is_video || $is_audio;
              $is_grid_card       = in_array( $results_layout_class, [ 'grid', 'images-grid', 'shopping-grid' ], true );
              $video_preview_url  = $is_video ? (string) $media_url : '';
              $content_raw_cache  = '';
              if ( $video_preview_url === '' && $post_type !== 'attachment' && $is_grid_card && $current_view !== 'all' ) {
                $content_raw_cache = (string) get_post_field( 'post_content', $post_id );
                if ( $content_raw_cache !== '' ) {
                  $video_preview_url = fw_si_serp_extract_first_video_url( $content_raw_cache );
                }
              }
              ?>
              <article class="<?php echo esc_attr( $result_item_class ); ?> fw-si-serp-result--<?php echo $is_image ? 'image' : 'default'; ?> fw-si-serp-result--type-<?php echo esc_attr( $result_type ?: 'default' ); ?>" id="post-<?php echo (int) $post_id; ?>" data-fw-result-id="<?php echo esc_attr( (string) $lookup_rid ); ?>"<?php echo $is_lazy_hidden ? ' hidden style="display:none !important;"' : ''; ?>>
                <?php if ( $show_thumb_area ) : ?>
                  <a href="<?php echo esc_url( $link ); ?>" class="fw-si-serp-result-thumb<?php echo $has_media_modal ? ' fw-si-media-open' : ''; ?>"
                  <?php if ( $has_media_modal ) : ?>
                    data-media-modal="<?php echo esc_attr( $media_modal_kind ); ?>" data-media-url="<?php echo esc_attr( $media_url ); ?>"
                    <?php if ( $container_page_url !== '' ) : ?>
                    data-container-url="<?php echo esc_attr( $container_page_url ); ?>"
                    <?php endif; ?>
                    <?php if ( $mm_variants_json !== '' ) : ?>
                    data-media-variants="<?php echo esc_attr( $mm_variants_json ); ?>"
                    <?php endif; ?>
                    <?php if ( $mm_captions_json !== '' ) : ?>
                    data-media-captions="<?php echo esc_attr( $mm_captions_json ); ?>"
                    <?php endif; ?>
                  <?php endif; ?>
                  <?php if ( $video_preview_url !== '' ) : ?> data-video-preview="<?php echo esc_attr( $video_preview_url ); ?>"<?php endif; ?>>
                    <?php
                    if ( $show_thumb_on_top ) {
                      $thumb_html = wp_get_attachment_image( $post_id, 'medium' );
                      if ( ! $thumb_html && $is_product_card ) {
                        $product_thumb_id = 0;
                        if ( function_exists( 'fw_si_serp_product_color_matched_thumb_id' ) && isset( $search_query ) && is_string( $search_query ) ) {
                          $product_thumb_id = fw_si_serp_product_color_matched_thumb_id( (int) $post_id, $spell_match_query ?? $search_query );
                        }
                        if ( ! $product_thumb_id ) {
                          $product_thumb_id = get_post_thumbnail_id( $post_id );
                        }
                        if ( $product_thumb_id ) {
                          $thumb_html = wp_get_attachment_image( $product_thumb_id, 'medium' );
                        }
                      }
                      if ( $thumb_html ) {
                        echo wp_kses_post( $thumb_html );
                      } else {
                        $thumb_src = '';
                        if ( $is_product_card ) {
                          $product_thumb_id = 0;
                          if ( function_exists( 'fw_si_serp_product_color_matched_thumb_id' ) && isset( $search_query ) && is_string( $search_query ) ) {
                            $product_thumb_id = fw_si_serp_product_color_matched_thumb_id( (int) $post_id, $spell_match_query ?? $search_query );
                          }
                          if ( ! $product_thumb_id ) {
                            $product_thumb_id = get_post_thumbnail_id( $post_id );
                          }
                          if ( $product_thumb_id ) {
                            $thumb_src = wp_get_attachment_image_url( $product_thumb_id, 'medium' ) ?: wp_get_attachment_image_url( $product_thumb_id, 'thumbnail' );
                          }
                        }
                        if ( $thumb_src === '' ) {
                          $thumb_src = wp_get_attachment_image_url( $post_id, 'medium' ) ?: wp_get_attachment_image_url( $post_id, 'thumbnail' ) ?: wp_get_attachment_url( $post_id );
                        }
                        if ( $thumb_src ) {
                          echo '<img src="' . esc_url( $thumb_src ) . '" alt="" loading="lazy" />';
                        }
                      }
                    } else {
                      // Grid fallback cascade. Videos prefer poster/featured only, then placeholder.
                      $thumb_id         = get_post_thumbnail_id( $post_id );
                      if ( $is_product_card && function_exists( 'fw_si_serp_product_color_matched_thumb_id' ) && isset( $search_query ) && is_string( $search_query ) ) {
                        $color_thumb = fw_si_serp_product_color_matched_thumb_id( (int) $post_id, $spell_match_query ?? $search_query );
                        if ( $color_thumb ) {
                          $thumb_id = $color_thumb;
                        }
                      }
                      $thumb_src        = $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'medium' ) : null;
                      $is_logo_fallback = false;

                      if ( ! $thumb_src ) {
                        $thumb_raw = fw_si_serp_payload_map_lookup( $hero_images_map, $lookup_rid, $post_id );
                        $thumb_src = is_string( $thumb_raw ) ? $thumb_raw : '';
                      }

                      if ( ! $thumb_src && ! $is_video && $post_type !== 'attachment' ) {
                        $content_raw = $content_raw_cache !== '' ? $content_raw_cache : (string) get_post_field( 'post_content', $post_id );
                        if ( ! $thumb_src ) {
                          $thumb_src = fw_si_serp_extract_hero_image_url( $post_id, $content_raw, $content_raw );
                        }
                        if ( $content_raw !== '' && ! $thumb_src ) {
                          $thumb_src = fw_si_serp_extract_first_img_url( $content_raw );
                        }
                        if ( $content_raw !== '' && ! $thumb_src ) {
                          $video_preview_url = fw_si_serp_extract_first_video_url( $content_raw );
                        }
                      }

                      if ( ! $thumb_src && ! $is_video && $video_preview_url === '' && ! $is_pdf && ! $is_doc && ! $is_audio ) {
                        $logo_id = get_theme_mod( 'custom_logo', 0 );
                        if ( $logo_id ) {
                          $thumb_src = wp_get_attachment_image_url( (int) $logo_id, 'medium' );
                        }
                        if ( ! $thumb_src ) {
                          $thumb_src = get_site_icon_url( 512 );
                        }
                        if ( $thumb_src ) {
                          $is_logo_fallback = true;
                        }
                      }

                      if ( $thumb_src ) {
                        if ( $is_logo_fallback ) {
                          echo '<img src="' . esc_url( $thumb_src ) . '" alt="" class="fw-si-serp-result-thumb-logo" loading="lazy" />';
                        } else {
                          echo '<img src="' . esc_url( $thumb_src ) . '" alt="" loading="lazy" />';
                        }
                        if ( $is_video ) {
                          echo '<span class="fw-si-serp-video-play-overlay" aria-hidden="true"></span>';
                        }
                      } else {
                        $default_placeholder = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="225" height="225" viewBox="0 0 225 225"><rect fill="#f1f3f4" width="225" height="225"/><rect x="82" y="72" width="61" height="81" rx="2" fill="none" stroke="#bdc1c6" stroke-width="2"/><path d="M90 90h43M90 102h30M90 114h38" stroke="#bdc1c6" stroke-width="2" stroke-linecap="round"/></svg>' );
                        if ( $is_pdf || $is_doc || $is_audio ) {
                          $secondary_hex = function_exists( 'fw_si_serp_theme_effective_hex_for_ui' )
                            ? fw_si_serp_theme_effective_hex_for_ui( 'secondary' )
                            : '#5f6368';
                          $r = hexdec( substr( $secondary_hex, 1, 2 ) );
                          $g = hexdec( substr( $secondary_hex, 3, 2 ) );
                          $b = hexdec( substr( $secondary_hex, 5, 2 ) );
                          $mr = (int) round( $r + ( 255 - $r ) * 0.30 );
                          $mg = (int) round( $g + ( 255 - $g ) * 0.30 );
                          $mb = (int) round( $b + ( 255 - $b ) * 0.30 );
                          $ac = esc_attr( sprintf( '#%02x%02x%02x', $mr, $mg, $mb ) );
                          $link_path_raw = wp_parse_url( $link, PHP_URL_PATH );
                          $link_path     = is_string( $link_path_raw ) ? $link_path_raw : '';
                          $file_ext      = strtoupper( pathinfo( $link_path, PATHINFO_EXTENSION ) );
                          if ( $file_ext === '' ) {
                            if ( $is_pdf ) { $file_ext = 'PDF'; }
                            elseif ( $is_doc ) { $file_ext = 'DOCX'; }
                            elseif ( $is_audio ) { $file_ext = 'MP3'; }
                          }
                          $ext_xml = '<text x="112" y="202" text-anchor="middle" fill="' . $ac . '" font-size="22" font-weight="700" font-family="system-ui,sans-serif">' . esc_attr( $file_ext ) . '</text>';
                          if ( $is_pdf || $is_doc ) {
                            $default_placeholder = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="225" height="225" viewBox="0 0 225 225"><rect fill="#f3f5f8" width="225" height="225"/><rect x="50" y="31" width="124" height="140" rx="9" fill="none" stroke="' . $ac . '" stroke-width="3.5"/><rect x="72" y="55" width="52" height="13" rx="3" fill="none" stroke="' . $ac . '" stroke-width="2.5"/><path d="M72 83h80M72 103h80M72 123h55" stroke="' . $ac . '" stroke-width="2.5" stroke-linecap="round"/>' . $ext_xml . '</svg>' );
                          } else {
                            $default_placeholder = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="225" height="225" viewBox="0 0 225 225"><rect fill="#f3f5f8" width="225" height="225"/><rect x="50" y="31" width="124" height="140" rx="9" fill="none" stroke="' . $ac . '" stroke-width="3.5"/><path d="M95 69l46 32-46 32V69z" fill="none" stroke="' . $ac . '" stroke-width="3.5" stroke-linejoin="round"/>' . $ext_xml . '</svg>' );
                          }
                        } elseif ( $video_preview_url !== '' ) {
                          $default_placeholder = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="225" height="225" viewBox="0 0 225 225"><rect width="225" height="225" fill="#000000"/></svg>' );
                        }
                        echo '<img src="' . esc_attr( $default_placeholder ) . '" alt="" class="fw-si-serp-result-thumb-placeholder" loading="lazy" width="225" height="225" />';
                        if ( $is_video ) {
                          echo '<span class="fw-si-serp-video-play-overlay" aria-hidden="true"></span>';
                        }
                      }
                    }
                    ?>
                  </a>
                <?php endif; ?>
                <div class="fw-si-serp-result-body">
                  <div class="fw-si-serp-result-header">
                    <?php if ( ! $show_thumb_area ) : ?>
                      <span class="fw-si-serp-result-icon">
                        <?php
                        $favicons_map = $payload['favicons'] ?? [];
                        $icon_raw     = fw_si_serp_payload_map_lookup( $favicons_map, $lookup_rid, $post_id );
                        $icon_url     = is_string( $icon_raw ) && $icon_raw !== '' ? $icon_raw : null;
                        if ( ! $icon_url && function_exists( 'fw_si_serp_favicon_url' ) ) {
                          $icon_url = fw_si_serp_favicon_url( $link );
                        }
                        if ( ! $icon_url ) {
                          $icon_url = get_site_icon_url( 32 );
                        }
                        if ( $has_media_modal ) {
                          echo '<a href="' . esc_url( $link ) . '" class="fw-si-serp-result-favicon-link fw-si-media-open" data-media-modal="' . esc_attr( $media_modal_kind ) . '" data-media-url="' . esc_attr( $media_url ) . '"' . ( $container_page_url !== '' ? ' data-container-url="' . esc_attr( $container_page_url ) . '"' : '' ) . ( $mm_variants_json !== '' ? ' data-media-variants="' . esc_attr( $mm_variants_json ) . '"' : '' ) . ( $mm_captions_json !== '' ? ' data-media-captions="' . esc_attr( $mm_captions_json ) . '"' : '' ) . '>';
                        }
                        if ( $icon_url ) {
                          echo '<img src="' . esc_url( $icon_url ) . '" width="32" height="32" alt="" class="fw-si-serp-result-favicon" loading="lazy" />';
                        } else {
                          echo '<span class="fw-si-serp-result-icon-placeholder" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="18" height="24" x="7" y="4" rx="1" stroke="#9aa0a6" stroke-width="1.5" fill="none"/><path d="M11 9h10M11 13h10M11 17h6" stroke="#9aa0a6" stroke-width="1.5" stroke-linecap="round"/></svg></span>';
                        }
                        if ( $has_media_modal ) {
                          echo '</a>';
                        }
                        ?>
                      </span>
                    <?php endif; ?>
                    <div class="fw-si-serp-result-meta">
                      <?php
                      $titles_map = $payload['titles'] ?? [];
                      $title_raw  = fw_si_serp_payload_map_lookup( $titles_map, $lookup_rid, $post_id );
                      $title      = is_string( $title_raw ) && $title_raw !== '' ? $title_raw : get_the_title( $post_id );
                      // Product/media cards keep the stored title (USB-C, Zip-Off). ST-010.
                      $display_title = (string) $title;
                      $title_class = 'fw-si-serp-result-title';
                      if ( $is_grid_card && ( $is_media_card || $is_product_card ) ) {
                        $title_class .= ' fw-si-serp-result-title--clamp-2';
                      }
                      ?>
                      <h2 class="<?php echo esc_attr( $title_class ); ?>">
                        <?php
                        ?>
                        <a href="<?php echo esc_url( $link ); ?>"<?php echo $has_media_modal ? ' class="fw-si-media-open"' : ''; ?>
                        <?php if ( $has_media_modal ) : ?>
                          data-media-modal="<?php echo esc_attr( $media_modal_kind ); ?>" data-media-url="<?php echo esc_attr( $media_url ); ?>"
                          <?php if ( $container_page_url !== '' ) : ?>data-container-url="<?php echo esc_attr( $container_page_url ); ?>"<?php endif; ?>
                          <?php if ( $mm_variants_json !== '' ) : ?>data-media-variants="<?php echo esc_attr( $mm_variants_json ); ?>"<?php endif; ?>
                          <?php if ( $mm_captions_json !== '' ) : ?>data-media-captions="<?php echo esc_attr( $mm_captions_json ); ?>"<?php endif; ?>
                        <?php endif; ?>><?php echo esc_html( $display_title ); ?></a>
                        <?php
                        $fw_si_meaning_id = isset( $payload['meaning_lifted'] ) ? (string) $payload['meaning_lifted'] : '';
                        if ( $fw_si_meaning_id !== '' && ( $fw_si_meaning_id === (string) $lookup_rid || $fw_si_meaning_id === (string) $post_id ) ) {
                          echo ' <span class="fw-si-meaning-mark" title="' . esc_attr__( 'Added from the meaning of your search', 'searchus' ) . '">' . esc_html__( 'AI', 'searchus' ) . '</span>';
                        }
                        ?>
                      </h2>
                      <div class="fw-si-serp-result-url fw-si-serp-result-url--breadcrumb">
                        <?php
                        if ( $result_type ) {
                          fw_si_serp_render_result_type_breadcrumb_icon( (string) $result_type );
                        }
                        $host_raw = wp_parse_url( $link, PHP_URL_HOST );
                        $path_raw = wp_parse_url( $link, PHP_URL_PATH );
                        $host     = is_string( $host_raw ) ? $host_raw : '';
                        $path     = is_string( $path_raw ) ? $path_raw : '';
                        $path = $path !== '' ? $path : '/';
                        $host_norm = strtolower( preg_replace( '/^www\./i', '', $host ) );
                        if ( $host !== '' && $site_host_norm !== '' && $host_norm === $site_host_norm ) {
                          $display = $path;
                        } else {
                          $display = $host ? ( $host . $path ) : ( $path ?: $link );
                        }
                        if ( $has_media_modal ) {
                          echo '<a href="' . esc_url( $link ) . '" class="fw-si-serp-result-url-text fw-si-media-open" data-media-modal="' . esc_attr( $media_modal_kind ) . '" data-media-url="' . esc_attr( $media_url ) . '"' . ( $container_page_url !== '' ? ' data-container-url="' . esc_attr( $container_page_url ) . '"' : '' ) . ( $mm_variants_json !== '' ? ' data-media-variants="' . esc_attr( $mm_variants_json ) . '"' : '' ) . ( $mm_captions_json !== '' ? ' data-media-captions="' . esc_attr( $mm_captions_json ) . '"' : '' ) . '>' . esc_html( $display ) . '</a>';
                        } else {
                          echo '<span class="fw-si-serp-result-url-text">' . esc_html( $display ) . '</span>';
                        }
                        ?>
                      </div>
                    </div>
                  </div>
                  <?php
                  $excerpts_map = $payload['excerpts'] ?? [];
                  $excerpt_raw  = fw_si_serp_payload_map_lookup( $excerpts_map, $lookup_rid, $post_id );
                  $excerpt_base = is_string( $excerpt_raw ) ? (string) $excerpt_raw : '';
                  $media_type_for_meta = '';
                  if ( $is_doc ) {
                    $media_type_for_meta = 'document';
                  } elseif ( $is_pdf ) {
                    $media_type_for_meta = 'pdf';
                  } elseif ( $is_video ) {
                    $media_type_for_meta = 'video';
                  } elseif ( $is_audio ) {
                    $media_type_for_meta = 'audio';
                  } elseif ( $is_image ) {
                    $media_type_for_meta = 'image';
                  }
                  $row_for_meta = is_array( $row_meta ) ? $row_meta : [];
                  if ( $is_media_card ) {
                    $row_for_meta = fw_si_serp_flatten_result_meta_for_display( $row_for_meta );
                    if ( $is_attachment ) {
                      $precomp = isset( $fw_si_media_meta_preloaded[ $post_id ] ) && is_array( $fw_si_media_meta_preloaded[ $post_id ] ) ? $fw_si_media_meta_preloaded[ $post_id ] : [];
                      $row_for_meta = fw_si_serp_enrich_attachment_result_meta_from_wp( $post_id, $row_for_meta, (string) $link, $precomp );
                    }
                  }
                  $media_meta_line = $is_media_card ? fw_si_serp_build_media_meta_line( $media_type_for_meta, $row_for_meta ) : '';
                  if ( $is_media_card && $media_meta_line === '' && $is_attachment ) {
                    $precomp_fb = isset( $fw_si_media_meta_preloaded[ $post_id ] ) && is_array( $fw_si_media_meta_preloaded[ $post_id ] ) ? $fw_si_media_meta_preloaded[ $post_id ] : [];
                    $fb_link_path_raw = wp_parse_url( (string) $link, PHP_URL_PATH );
                    $fb_link_path     = is_string( $fb_link_path_raw ) ? $fb_link_path_raw : '';
                    $fb_meta          = ! empty( $precomp_fb ) ? $precomp_fb : [
                      'mime'   => (string) get_post_mime_type( $post_id ),
                      'format' => strtolower( (string) pathinfo( $fb_link_path, PATHINFO_EXTENSION ) ),
                    ];
                    $media_meta_line = fw_si_serp_build_media_meta_line(
                      $media_type_for_meta,
                      $fb_meta
                    );
                  }
                  ?>
                  <?php if ( $is_media_card && $media_meta_line !== '' ) : ?>
                    <div class="fw-si-serp-meta-line"><?php echo esc_html( $media_meta_line ); ?></div>
                  <?php elseif ( $is_product_card ) : ?>
                    <?php
                    $product_desc = trim( (string) ( $row_meta['product_description'] ?? $excerpt_base ) );
                    if ( $product_desc === '' ) {
                      $product_desc = $excerpt_base;
                    }
                    if ( $product_desc !== '' && substr( $product_desc, -3 ) !== '...' ) {
                      $product_desc = rtrim( rtrim( $product_desc, '.' ) ) . '...';
                    }
                    ?>
                    <?php if ( $product_desc !== '' ) : ?>
                      <div class="fw-si-excerpt fw-si-excerpt--<?php echo esc_attr( $excerpt_length_mode ); ?>">
                        <span class="fw-si-text"><?php echo esc_html( $product_desc ); ?></span>
                      </div>
                    <?php endif; ?>
                    <?php fw_si_serp_render_product_actions( $row_meta ); ?>
                  <?php elseif ( ! $is_image && ! $is_media_card ) : ?>
                    <?php
                    $excerpt_text = fw_si_serp_get_excerpt_for_length_mode( $post_id, $excerpt_base, (string) $excerpt_length_mode );
                    $has_excerpt  = $excerpt_text !== '';
                    ?>
                    <div class="fw-si-excerpt fw-si-excerpt--<?php echo esc_attr( $excerpt_length_mode ); ?>" data-readmore>
                      <?php if ( $has_excerpt ) : ?>
                        <span class="fw-si-text"><?php echo esc_html( $excerpt_text ); ?></span>
                      <?php endif; ?>
                      <a href="<?php echo esc_url( $link ); ?>" class="fw-si-read-more<?php echo $has_media_modal ? ' fw-si-media-open' : ''; ?>"
                      <?php if ( $has_media_modal ) : ?>
                        data-media-modal="<?php echo esc_attr( $media_modal_kind ); ?>" data-media-url="<?php echo esc_attr( $media_url ); ?>"
                        <?php if ( $container_page_url !== '' ) : ?>data-container-url="<?php echo esc_attr( $container_page_url ); ?>"<?php endif; ?>
                        <?php if ( $mm_variants_json !== '' ) : ?>data-media-variants="<?php echo esc_attr( $mm_variants_json ); ?>"<?php endif; ?>
                        <?php if ( $mm_captions_json !== '' ) : ?>data-media-captions="<?php echo esc_attr( $mm_captions_json ); ?>"<?php endif; ?>
                      <?php endif; ?>><?php esc_html_e( 'Read more', 'searchus' ); ?></a>
                    </div>
                  <?php endif; ?>
                </div>
              </article>
              <?php
              $render_index++;
            }
            if ( $qt_serp_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] serp_render_loop=' . round( ( microtime( true ) - $qt_render_start ) * 1000 ) . 'ms rendered=' . $render_index . ' serp_total=' . round( ( microtime( true ) - $qt_serp_block_start ) * 1000 ) . 'ms' ); }
            wp_reset_postdata();
            ?>
          </div>
          <?php if ( $continuous_scroll_enabled && count( $serp_display ) > $per_page ) : ?>
            <div class="fw-si-serp-load-more-sentinel" aria-hidden="true"></div>
          <?php endif; ?>
          <?php if ( ! $is_404_recovery && $pagination_mode === 'regular' && $total_pages > 1 ) : ?>
            <div class="fw-si-serp-pagination-bottom">
              <p class="fw-si-serp-result-count">
                <?php
                printf(
                  /* translators: %d: number of results */
                  esc_html__( '%d Results', 'searchus' ),
                  (int) $count
                );
                ?>
              </p>
              <span class="fw-si-serp-results-meta-sep" aria-hidden="true">-</span>
              <nav class="fw-si-serp-pagination fw-si-serp-pagination--inline" aria-label="<?php esc_attr_e( 'Pagination', 'searchus' ); ?>">
                <?php if ( $current_page > 1 ) : ?>
                  <a class="fw-si-serp-pagination__link" href="<?php echo esc_url( add_query_arg( array_merge( is_array( $fw_si_page_link_args ) ? $fw_si_page_link_args : [], [ 'fw_page' => $current_page - 1 ] ), $form_action ) ); ?>">
                    <?php esc_html_e( 'Previous', 'searchus' ); ?>
                  </a>
                <?php endif; ?>
                <span class="fw-si-serp-pagination__status">
                  <?php
                  printf(
                    /* translators: 1: Current page number, 2: Total number of pages. */
                    esc_html__( 'Page %1$d of %2$d', 'searchus' ),
                    (int) $current_page,
                    (int) $total_pages
                  );
                  ?>
                </span>
                <?php if ( $current_page < $total_pages ) : ?>
                  <a class="fw-si-serp-pagination__link" href="<?php echo esc_url( add_query_arg( array_merge( is_array( $fw_si_page_link_args ) ? $fw_si_page_link_args : [], [ 'fw_page' => $current_page + 1 ] ), $form_action ) ); ?>">
                    <?php esc_html_e( 'Next', 'searchus' ); ?>
                  </a>
                <?php endif; ?>
              </nav>
            </div>
          <?php endif; ?>
        <?php else : ?>

          <div class="fw-si-serp-content">
            <?php
            if ( ! empty( $payload['_fw_wp_fallback'] ) ) {
              $fw_si_wp_search_url = add_query_arg( 's', rawurlencode( (string) $search_query ), home_url( '/' ) );
              $no_results_text     = '<a href="' . esc_url( $fw_si_wp_search_url ) . '">' . esc_html__( 'Continue to search results', 'searchus' ) . '</a>';
              echo '<script>window.location.replace(' . wp_json_encode( esc_url_raw( $fw_si_wp_search_url ) ) . ');</script>';
            } elseif ( ! empty( $payload['_fw_error'] ) ) {
              $err_code   = isset( $payload['_fw_error_code'] ) ? (int) $payload['_fw_error_code'] : 0;
              $err_detail = isset( $payload['_fw_error_detail'] ) ? (string) $payload['_fw_error_detail'] : '';
              if ( current_user_can( 'manage_options' ) ) {
                if ( $err_code === 401 ) {
                  $no_results_text = __( 'Authentication failed', 'searchus' ) . ': ' . esc_html( $err_detail );
                } elseif ( $err_code === 429 ) {
                  $no_results_text = __( 'Rate limited', 'searchus' ) . ': ' . esc_html( $err_detail );
                } elseif ( $err_code === 0 ) {
                  $no_results_text = __( 'Could not reach search API', 'searchus' ) . ': ' . esc_html( $err_detail );
                } else {
                  $no_results_text = __( 'Search API error', 'searchus' ) . ' (HTTP ' . $err_code . '): ' . esc_html( $err_detail );
                }
              } else {
                $no_results_text = __( 'Search is temporarily unavailable. Please try again later.', 'searchus' );
              }
            } elseif ( ! $is_404_recovery && ! empty( $payload['_fw_stop_words_only'] ) ) {
              $no_results_text = __( 'Try a more specific search. Common words like “and” or “the” are skipped.', 'searchus' );
            } elseif ( ! $is_404_recovery && $current_view === 'all' && is_array( $payload ) && empty( $fw_facet_query_args ) && function_exists( 'fw_si_serp_all_tab_fallback_html' )
              && ( $fw_si_all_fallback = fw_si_serp_all_tab_fallback_html( $payload, is_array( $tab_visibility ) ? $tab_visibility : [], (string) $search_query, (string) $form_action, (string) $fw_scope_id ) ) !== '' ) {
              $no_results_text = $fw_si_all_fallback;
            } elseif ( $is_404_recovery ) {
              $no_results_text = __( 'Page not found. We couldn\'t find similar pages. Try searching above.', 'searchus' );
            } elseif ( $fw_scope_products_only ) {
              $no_results_text = sprintf(
                /* translators: %s: the user's search query */
                __( 'No products matched “%s”.', 'searchus' ),
                $search_query
              );
              $no_results_text .= "\n" . __( 'You’re searching products only. Try product names, styles, sizes, colors, or a budget — for example “red shoes size 7” or “red shoes under $100”.', 'searchus' );
              $global_url = add_query_arg(
                [
                  's'    => $search_query,
                  'view' => 'all',
                ],
                $form_action_global
              );
              $no_results_text .= "\n" . sprintf(
                /* translators: %s: URL to sitewide search without product scope */
                __( '<a href="%s">Search everything on this site</a>', 'searchus' ),
                esc_url( $global_url )
              );
            } elseif ( $fw_scope_id !== '' ) {
              $scope_phrase = function_exists( 'fw_si_search_embed_serp_scope_phrase' ) && is_array( $fw_scope_embed )
                ? fw_si_search_embed_serp_scope_phrase( $fw_scope_embed )
                : __( 'this scope', 'searchus' );
              $no_results_text = sprintf(
                /* translators: 1: search query, 2: scope phrase e.g. Products */
                __( 'No results for “%1$s” within %2$s.', 'searchus' ),
                $search_query,
                $scope_phrase
              );
              $global_url = add_query_arg(
                [
                  's'    => $search_query,
                  'view' => 'all',
                ],
                $form_action_global
              );
              $no_results_text .= "\n" . sprintf(
                /* translators: %s: URL to sitewide search without scope */
                __( '<a href="%s">Search everything on this site</a>', 'searchus' ),
                esc_url( $global_url )
              );
            } else {
              $no_results_text = isset( $payload['no_results_display'] ) && (string) $payload['no_results_display'] !== '' ? (string) $payload['no_results_display'] : __( 'No results found.', 'searchus' );
            }
            $allowed_no_results = array(
              'a'  => array( 'href' => true ),
              'br' => array(),
            );
            $no_results_safe = wp_kses( $no_results_text, $allowed_no_results );
            ?>
            <p class="fw-si-serp-no-results"><?php echo wp_kses( nl2br( $no_results_safe, false ), $allowed_no_results ); ?></p>
            <?php
            if ( is_array( $payload ) && function_exists( 'fw_si_serp_api0_slots_from_payload' ) && function_exists( 'fw_si_serp_api0_emit_below' ) ) {
              $fw_si_bb_nr = fw_si_serp_api0_slots_from_payload( $payload );
              fw_si_serp_api0_emit_below( $fw_si_bb_nr['below'] );
            }
            ?>
          </div>

        <?php endif; ?>

        <?php
        if ( ! empty( $serp_display ) && is_array( $payload ) && function_exists( 'fw_si_serp_api0_slots_from_payload' ) && function_exists( 'fw_si_serp_api0_emit_below' ) ) {
          $fw_si_bb_ok = fw_si_serp_api0_slots_from_payload( $payload );
          fw_si_serp_api0_emit_below( $fw_si_bb_ok['below'] );
        }
        ?>

        <div id="fw-si-media-modal" class="fw-si-media-modal">
          <div class="fw-si-media-modal__backdrop" data-fw-si-modal-close="1"></div>
          <div class="fw-si-media-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="fw-si-media-modal-title">
            <div class="fw-si-media-modal__header">
              <h3 id="fw-si-media-modal-title" class="fw-si-media-modal__title"><?php esc_html_e( 'Media Preview', 'searchus' ); ?></h3>
              <div class="fw-si-media-modal__header-actions">
                <button type="button" class="fw-si-media-modal__toggle-size" data-fw-si-modal-expand="0" aria-label="<?php esc_attr_e( 'Expand to full screen', 'searchus' ); ?>" title="<?php esc_attr_e( 'Expand to full screen', 'searchus' ); ?>">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V4h16v8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M9 15l6-6M15 9H9M15 9v6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <button type="button" class="fw-si-media-modal__close" data-fw-si-modal-close="1" aria-label="<?php esc_attr_e( 'Close preview', 'searchus' ); ?>">
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M7 7l10 10M17 7L7 17" stroke="currentColor" stroke-width="2.45" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
              </div>
            </div>
            <div class="fw-si-media-modal__body"></div>
            <div class="fw-si-media-modal__footer">
              <a href="#" class="fw-si-media-modal__action fw-si-media-modal__container-link" target="_blank" rel="noopener noreferrer" style="display:none;"><?php esc_html_e( 'Go to page', 'searchus' ); ?></a>
              <a href="#" class="fw-si-media-modal__action fw-si-media-modal__action--primary fw-si-media-modal__open-new" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in new tab', 'searchus' ); ?></a>
            </div>
          </div>
        </div>

      <?php else : ?>
      <?php endif; ?>

    </div>
  </main>
  <?php
}
