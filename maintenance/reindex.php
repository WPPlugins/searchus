<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Full reindex and indexing orchestration. Runtime debug files must not be written under
 * {@see FW_SI_PLUGIN_DIR}; use {@see fw_si_get_writable_runtime_upload_dir()} (uploads) instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FW_SI_REINDEX_TIME_LIMIT' ) ) {
	/** Seconds for admin/cron reindex batches (matches stale lock recovery window). */
	define( 'FW_SI_REINDEX_TIME_LIMIT', 900 );
}

/**
 * Raise PHP max execution time for long-running reindex/cron work (capped; not unlimited).
 *
 * @param int|null $seconds Optional override; clamped 60–3600.
 */
function fw_si_extend_time_limit_for_batch( ?int $seconds = null ): void {
	if ( ! function_exists( 'set_time_limit' ) ) {
		return;
	}
	if ( $seconds === null ) {
		$seconds = defined( 'FW_SI_REINDEX_TIME_LIMIT' ) ? (int) FW_SI_REINDEX_TIME_LIMIT : 900;
	}
	$seconds = max( 60, min( 3600, $seconds ) );
	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Capped batch limit for admin/cron reindex after capability/nonce checks.
	set_time_limit( $seconds );
}

/* =========================================================
   SHARED INDEXING HELPERS (VERTICAL-SAFE)
========================================================= */

/**
 * Remove a post from the index across ALL verticals
 * Safe, idempotent, defensive
 */
function fw_si_remove_post_from_index( $post_id, array &$index ) {

  $pid = (string) (int) $post_id;

  foreach ( $index as $vertical => &$items ) {
    if ( ! is_array( $items ) ) continue;

    // Primary removal (keyed)
    if ( isset( $items[ $pid ] ) ) {
      unset( $items[ $pid ] );
      continue;
    }

    // Defensive sweep (legacy / malformed entries)
    foreach ( $items as $k => $entry ) {
      if (
        is_array( $entry ) &&
        isset( $entry['id'] ) &&
        (string) $entry['id'] === $pid
      ) {
        unset( $items[ $k ] );
      }
    }
  }

  unset( $items ); // break reference

  // Prune token_map: remove tokens that no longer have any documents (so in-memory index matches API after push).
  if ( isset( $index['token_map'] ) && is_array( $index['token_map'] ) ) {
    foreach ( $index['token_map'] as $token => $pids ) {
      if ( ! is_array( $pids ) || empty( $pids ) ) {
        unset( $index['token_map'][ $token ] );
      }
    }
  }
}

/**
 * Normalize API blob so each content/media/product item has keywords in PHP shape (keywords['absolute']).
 * API returns flat keywords (token => weight); PHP scoring expects $data['keywords']['absolute'].
 *
 * @param array $index Index blob returned by the search service.
 * @return array Same index with normalized keywords per item.
 */
function fw_si_normalize_api_blob_keywords( array $index ) {
  foreach ( array( 'content', 'media', 'product' ) as $bucket ) {
    if ( empty( $index[ $bucket ] ) || ! is_array( $index[ $bucket ] ) ) {
      continue;
    }
    foreach ( $index[ $bucket ] as $pid => $entry ) {
      if ( ! is_array( $entry ) || ! isset( $entry['keywords'] ) ) {
        continue;
      }
      $kw = $entry['keywords'];
      if ( isset( $kw['absolute'] ) && is_array( $kw['absolute'] ) ) {
        continue;
      }
      if ( is_array( $kw ) && ! empty( $kw ) ) {
        $index[ $bucket ][ $pid ]['keywords'] = array( 'absolute' => $kw );
      }
    }
  }
  return $index;
}

/**
 * Register tokens for fast query lookup (token_map).
 * Includes index-time synonym expansion.
 *
 * Not used by the main reindex path: plugin sends raw_zones to the API; the service builds
 * the index and token_map. Retained for dev tooling.
 */
function fw_si_register_tokens_for_index(
  array &$index,
  string $pid,
  array $keywords,
  $synonym_map_cached = null,
  $intent_mode_cached = null
) {
  if ( empty( $keywords['absolute'] ) ) {
    return;
  }

  if ( empty( $index['token_map'] ) || ! is_array( $index['token_map'] ) ) {
    $index['token_map'] = [];
  }

  $tokens_to_register = array_keys( $keywords['absolute'] );
  $page_tokens_set    = array_flip( $tokens_to_register );

  // Index-time synonym expansion (bidirectional); use cached map/mode when provided (reindex avoids get_option+parse per post).
  $map  = $synonym_map_cached;
  $mode = $intent_mode_cached;
  if ( $map === null && function_exists( 'fw_si_get_synonym_map' ) ) {
    $map = fw_si_get_synonym_map();
  }
  if ( $mode === null && function_exists( 'fw_si_config' ) ) {
    $mode = fw_si_config( 'intent_expansion_mode' );
  }
  if ( $mode !== 'strict' && ! empty( $map ) && function_exists( 'fw_si_tokenize' ) ) {
        $expanded = [];

        // Forward: canonical on page → add phrase tokens
        foreach ( $tokens_to_register as $token ) {
          if ( isset( $map[ $token ] ) ) {
            foreach ( $map[ $token ] as $phrase ) {
              foreach ( fw_si_tokenize( $phrase ) as $phrase_token ) {
                if ( $phrase_token !== '' ) {
                  $expanded[ $phrase_token ] = true;
                }
              }
            }
          }
        }

        // Reverse: phrase token on page → add canonical
        foreach ( $map as $canonical => $phrases ) {
          foreach ( $phrases as $phrase ) {
            $phrase_tokens = fw_si_tokenize( $phrase );
            if ( empty( $phrase_tokens ) ) {
              continue;
            }
            $page_has_all = true;
            foreach ( $phrase_tokens as $pt ) {
              if ( ! isset( $page_tokens_set[ $pt ] ) ) {
                $page_has_all = false;
                break;
              }
            }
            if ( $page_has_all ) {
              $expanded[ $canonical ] = true;
              break;
            }
          }
        }

        $tokens_to_register = array_unique( array_merge( $tokens_to_register, array_keys( $expanded ) ) );
  }

  foreach ( $tokens_to_register as $token ) {
    if ( ! isset( $index['token_map'][ $token ] ) ) {
      $index['token_map'][ $token ] = [];
    }

    $index['token_map'][ $token ][ $pid ] = true;
  }
}

/**
 * Index a single post into the keyword index
 * Safe to call from reindex OR auto-crawl
 * Vertical-aware + idempotent
 *
 * @param int|string $post_id              Post ID.
 * @param array      $index                Index to mutate.
 * @param WP_Post|null $post               Optional. Pre-fetched post (reindex passes to avoid duplicate get_post).
 * @param array|null   $synonym_map_cached  Optional. Pre-fetched synonym map (reindex passes to avoid get_option+parse per post).
 * @param string|null $intent_mode_cached  Optional. Pre-fetched intent_expansion_mode (reindex passes to avoid fw_si_config per post).
 * @param bool        $batch_mode          Optional. True during bulk reindex: builds head data from post meta (no HTTP). Default false.
 * @return bool True when a content, product, or media (attachment) index row was written.
 */
function fw_si_index_single_post( $post_id, array &$index, $post = null, $synonym_map_cached = null, $intent_mode_cached = null, $batch_mode = false ) {

  if ( $post === null ) {
    $post = get_post( $post_id );
  }
  if ( ! $post || $post->post_status !== 'publish' ) {
    return false;
  }

  // Never index the plugin's own search results page regardless of caller.
  if ( function_exists( 'fw_si_get_search_page_id' ) && (int) $post_id === fw_si_get_search_page_id() ) {
    return false;
  }
  if ( get_post_meta( $post_id, '_fw_si_search_page', true ) === '1' ) {
    return false;
  }

  $vertical = fw_si_resolve_vertical( $post_id, $post );

  // Attachment posts: same media pipeline as fw_si_extract_media_attachments() (id media:attachment:{id}).
  if ( $vertical === 'images' ) {
    if ( ! empty( $index ) ) {
      fw_si_remove_post_from_index( $post_id, $index );
    }
    if ( ! function_exists( 'fw_si_media_extract_tuple_for_attachment' ) ) {
      return false;
    }
    $tuple = fw_si_media_extract_tuple_for_attachment( (int) $post_id );
    if ( function_exists( 'fw_si_media_meta_accumulate' ) ) {
      fw_si_media_meta_accumulate( '', 0, null, true );
    }
    if ( $tuple === null ) {
      return false;
    }
    fw_si_index_media_extract_tuple_into_index( $index, $tuple );
    return true;
  }

  // Ensure vertical bucket exists
  if ( empty( $index[ $vertical ] ) || ! is_array( $index[ $vertical ] ) ) {
    $index[ $vertical ] = [];
  }

  // Canonical purge (skip on cold index to avoid PHP reference wipe)
    if ( ! empty( $index ) ) {
      fw_si_remove_post_from_index( $post_id, $index );
    }

  // Products always index from their own data: the fetched page adds template text (related products,
  // theme blocks) the content fingerprint can't see, and single updates must match a full re-index.
  $use_local_head = $batch_mode || $vertical === 'product';

  // Render content once; reused for head data, zone extraction, and hero extraction.
  $rendered_content = null;
  if ( $use_local_head && $post && $post->post_content !== '' ) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $rendered_content = (string) apply_filters( 'the_content', $post->post_content );
  }

  $head = [];
  if ( $use_local_head && function_exists( 'fw_si_build_head_data_local' ) ) {
    $head = fw_si_build_head_data_local( $post_id, $post, $rendered_content );
  } elseif ( function_exists( 'fw_si_get_frontend_head_data' ) ) {
    $head = fw_si_get_frontend_head_data( $post_id );
  }
  $head = is_array( $head ) ? $head : [];

  // Content and product: extraction only; send raw zones so the service builds keywords. No in-plugin scoring or token_map.
  if ( ( $vertical === 'content' || $vertical === 'product' ) && function_exists( 'fw_si_extract_raw_zones_from_post' ) ) {
    if ( $post && function_exists( 'fw_si_cc_collect_video_tracks_for_indexed_post' ) ) {
      fw_si_cc_collect_video_tracks_for_indexed_post( (int) $post_id, $post, $rendered_content );
    }
    if ( $post && function_exists( 'fw_si_cc_cheap_scan_stored_post_for_debug' ) ) {
      fw_si_cc_cheap_scan_stored_post_for_debug( $post );
    }
    // Pre-compute permalink and URL tokens once for this post (used in zones, meta, favicon).
    $permalink = get_permalink( $post_id );
    $url_data  = function_exists( 'fw_si_get_url_tokens_with_weight' ) ? fw_si_get_url_tokens_with_weight( $post_id ) : [];

    $raw_zones = fw_si_extract_raw_zones_from_post( $post_id, $head, $post, $rendered_content, $url_data );
    if ( empty( $raw_zones ) ) {
      $raw_zones = [ 'title' => function_exists( 'fw_si_get_best_title' ) ? fw_si_get_best_title( $post_id, $head ) : get_the_title( $post_id ) ];
      if ( ! empty( $url_data['tokens'] ) && is_array( $url_data['tokens'] ) ) {
        $raw_zones['url'] = implode( ' ', $url_data['tokens'] );
      }
    }
    $meta = [
      'url'       => $permalink,
      'image'     => null,
      'price'     => null,
    ];
    $taxonomies = fw_si_indexed_post_taxonomies( (int) $post_id, $post );
    if ( ! empty( $taxonomies ) ) {
      $meta['taxonomies'] = $taxonomies;
    }
    if ( isset( $url_data['depth'] ) ) {
      $meta['url_depth'] = (int) $url_data['depth'];
    }
    if ( function_exists( 'fw_si_hero_extract_for_post' ) ) {
      if ( $rendered_content === null && $post->post_content !== '' ) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
        $rendered_content = (string) apply_filters( 'the_content', $post->post_content );
      }
      $elementor_data = get_post_meta( $post_id, '_elementor_data', true );
      $hero_url = fw_si_hero_extract_for_post( $post_id, [
        'rendered_content' => is_string( $rendered_content ) ? $rendered_content : '',
        'raw_content'      => $post->post_content,
        'elementor_data'   => is_string( $elementor_data ) ? $elementor_data : null,
      ] );
      if ( $hero_url !== '' ) {
        $meta['image'] = $hero_url;
        $meta['hero_image_url'] = $hero_url;
      }
    }
    if ( function_exists( 'fw_si_serp_favicon_url' ) ) {
      $favicon = fw_si_serp_favicon_url( $permalink );
      $meta['favicon_url'] = $favicon ?: '';
    }
    $excerpt_text = function_exists( 'fw_si_extract_serp_description' ) ? fw_si_extract_serp_description( $post_id, $head, $post, $rendered_content ) : '';
    if ( $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
      $product = wc_get_product( $post_id );
      if ( $product ) {
        $long_description = trim( wp_strip_all_tags( fw_si_decode_extracted_text( (string) $product->get_description() ) ) );
        if ( $long_description !== '' ) {
          $excerpt_text = function_exists( 'fw_si_trim_serp_description' ) ? fw_si_trim_serp_description( $long_description, 280 ) : $long_description;
          if ( substr( $excerpt_text, -3 ) !== '...' ) {
            $excerpt_text = rtrim( rtrim( $excerpt_text, '.' ) ) . '...';
          }
        }
        $meta['product_price_html'] = (string) $product->get_price_html();
        $meta['product_view_url'] = $meta['url'];
        $meta['product_description'] = $excerpt_text;
        if ( function_exists( 'fw_si_wc_build_product_cta_meta' ) ) {
          $meta = array_merge( $meta, fw_si_wc_build_product_cta_meta( $product, (int) $post_id ) );
        }
        // Filterable catalog fields (price/brand/attrs/rating). Ranking does not use these.
        // When filters.woo is present the API writes facet + commerce (step 6/7); skip the
        // local PHP tokenizer for commerce so tokens match the site tokenizer on the API.
        if ( function_exists( 'fw_si_build_product_filter_meta' ) ) {
          $filters = fw_si_build_product_filter_meta( (int) $post_id, $product );
          if ( $filters !== [] ) {
            $meta['filters'] = $filters;
          }
        }
        if ( empty( $meta['filters']['woo'] ) && function_exists( 'fw_si_build_product_commerce_meta' ) ) {
          $commerce = fw_si_build_product_commerce_meta( (int) $post_id );
          if ( ! empty( $commerce ) ) {
            $meta['commerce'] = $commerce;
          }
        }
      }
    }
    $entry = [
      'id'         => (int) $post_id,
      'type'       => $post->post_type,
      'vertical'   => $vertical,
      'title'      => function_exists( 'fw_si_get_best_title' ) ? fw_si_get_best_title( $post_id, $head ) : get_the_title( $post_id ),
      'keywords'   => [ 'absolute' => [] ],
      'raw_zones'  => $raw_zones,
      'excerpt'    => $excerpt_text,
      'meta'       => $meta,
      '_hero_checked' => true,
    ];
    // Always attach content outbound links when present (A1b linked_products).
    // Menu/footer links still follow the inbound_links setting (scoring feature).
    $content_links = $GLOBALS['fw_si_inbound_content_links'][ (int) $post_id ] ?? [];
    $menu_links    = [];
    if ( function_exists( 'fw_si_inbound_links_enabled' ) && fw_si_inbound_links_enabled() && function_exists( 'fw_si_inbound_nav_menu_links' ) ) {
      $menu_links = fw_si_inbound_nav_menu_links();
    }
    $links = array_merge( is_array( $content_links ) ? $content_links : [], is_array( $menu_links ) ? $menu_links : [] );
    if ( $links !== [] ) {
      $entry['links'] = $links;
    }
    $index[ $vertical ][ (int) $post_id ] = $entry;
    return true;
  }

  return false;
}

/**
 * Public taxonomy term slugs used by API-aware search scopes.
 *
 * Keep this generic so embeds can scope any registered content taxonomy. Private
 * and internal taxonomies are omitted, and each list is bounded for payload size.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Optional post object.
 * @return array<string, string[]>
 */
function fw_si_indexed_post_taxonomies( int $post_id, $post = null ): array {
  if ( $post_id <= 0 ) {
    return [];
  }
  if ( ! $post ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    return [];
  }

  $taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
  if ( ! is_array( $taxonomies ) ) {
    return [];
  }

  $out = [];
  foreach ( $taxonomies as $taxonomy => $tax_obj ) {
    if ( ! is_object( $tax_obj ) || empty( $tax_obj->public ) ) {
      continue;
    }
    $terms = wp_get_object_terms( $post_id, (string) $taxonomy, [ 'fields' => 'slugs' ] );
    if ( is_wp_error( $terms ) || ! is_array( $terms ) || empty( $terms ) ) {
      continue;
    }
    $slugs = [];
    foreach ( array_slice( $terms, 0, 50 ) as $term_slug ) {
      $slug = sanitize_title( (string) $term_slug );
      if ( $slug !== '' ) {
        $slugs[] = $slug;
      }
    }
    if ( ! empty( $slugs ) ) {
      $out[ sanitize_key( (string) $taxonomy ) ] = array_values( array_unique( $slugs ) );
    }
  }
  return $out;
}

/**
 * Merge one extract-style media tuple into $index['media'] (same shape as full media reindex loop).
 *
 * @param array $index Index to mutate.
 * @param array $media Item from fw_si_extract_media_attachments() / fw_si_media_extract_tuple_for_attachment().
 */
function fw_si_index_media_extract_tuple_into_index( array &$index, array $media ) {
  if ( empty( $media['id'] ) ) {
    return;
  }
  if ( empty( $index['media'] ) || ! is_array( $index['media'] ) ) {
    $index['media'] = [];
  }

  $media_id   = (string) $media['id'];
  $media_meta = is_array( $media['meta'] ?? null ) ? $media['meta'] : [];
  $media_alt  = $media_meta['alt'] ?? '';

  $media_excerpt = '';
  if ( ! empty( $media_alt ) && function_exists( 'fw_si_trim_serp_description' ) ) {
    $media_excerpt = fw_si_trim_serp_description( $media_alt, 120 );
  }

  $media_meta_entry = array_merge( $media_meta, [ 'alt' => $media_alt ] );
  if ( function_exists( 'fw_si_serp_favicon_url' ) && ! empty( $media_meta['url'] ) ) {
    $favicon = fw_si_serp_favicon_url( $media_meta['url'] );
    $media_meta_entry['favicon_url'] = $favicon ?: '';
  }

  $index['media'][ $media_id ] = [
    'id'         => $media_id,
    'type'       => $media['type'] ?? 'image',
    'media_type' => $media['media_type'] ?? $media['type'] ?? 'image',
    'parent'     => $media['parent'] ?? null,
    'vertical'   => 'media',
    'title'      => $media['title'] ?? 'Image',
    'raw_zones'  => isset( $media['raw_zones'] ) && is_array( $media['raw_zones'] ) ? $media['raw_zones'] : [],
    'keywords'   => [ 'absolute' => [] ],
    'excerpt'    => $media_excerpt,
    'meta'       => $media_meta_entry,
  ];
}

/**
 * Index all media attachments (FULL REINDEX ONLY)
 *
 * @param array      $index     Index to mutate.
 * @param int|null   $max_items Optional. Max media items to add (F1.1f URL cap). Null = no limit.
 */
function fw_si_index_media_attachments( array &$index, $max_items = null ) {

  if ( ! function_exists( 'fw_si_extract_media_attachments' ) ) {
    return;
  }

  if ( empty( $index['media'] ) || ! is_array( $index['media'] ) ) {
    $index['media'] = [];
  }

  $t_extract = microtime( true );
  $media_items = fw_si_extract_media_attachments();
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: media extract_attachments=' . round( microtime( true ) - $t_extract, 2 ) . 's count=' . count( $media_items ) );
  }
  $t_loop = microtime( true );
  $added = 0;

  foreach ( $media_items as $media ) {

    if ( $max_items !== null && $added >= $max_items ) {
      break;
    }
    if ( empty( $media['id'] ) ) {
      continue;
    }

    fw_si_index_media_extract_tuple_into_index( $index, $media );
    $added++;
  }
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: media build_entries_loop=' . round( microtime( true ) - $t_loop, 2 ) . 's added=' . $added );
  }
}

/**
 * Build log entries for "Removed from index (Disabled)" when inclusion types are turned off.
 * Used during full reindex so All Index Logs shows both full_reindex and disabled-type removals.
 *
 * @param array $old_index Existing keyword index (before replace).
 * @param int   $run_time  Timestamp for the run (reindex_completed_at).
 * @return array List of log entries: [ ['post_id' => 0, 'label' => 'All Products', 'time' => ..., 'action' => 'removed', 'reason' => 'Disabled'], ... ]
 */
function fw_si_reindex_disabled_removal_log_entries( array $old_index, $run_time ) {
  $run_time = (int) $run_time;
  $entries = [];
  $allowed_post_types = function_exists( 'fw_si_config' ) ? fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] ) : [ 'post', 'page', 'product' ];
  if ( ! is_array( $allowed_post_types ) ) {
    $allowed_post_types = [ 'post', 'page' ];
  }
  $media_enabled = (bool) get_option( 'fw_si_enable_media', true );
  $enabled_media_types = get_option( 'fw_si_enabled_media_types', [] );
  if ( ! is_array( $enabled_media_types ) ) {
    $enabled_media_types = function_exists( 'fw_si_media_types' ) ? fw_si_media_types() : [ 'image' ];
  }
  $skip_keys = [ 'token_map', '_vertical_capabilities', '_synonym_expansion' ];
  $content_type_labels = [ 'post' => 'All Posts', 'page' => 'All Pages', 'product' => 'All Products' ];
  $media_type_labels = [ 'image' => 'Images', 'video' => 'Videos', 'audio' => 'Audio', 'document' => 'Documents', 'pdf' => 'PDF', 'embed' => 'Embed' ];

  foreach ( $old_index as $vertical => $items ) {
    if ( in_array( $vertical, $skip_keys, true ) || ! is_array( $items ) ) {
      continue;
    }
    if ( $vertical === 'content' ) {
      $by_type = [];
      foreach ( $items as $entry ) {
        $pt = isset( $entry['type'] ) ? $entry['type'] : '';
        if ( $pt === '' && isset( $entry['id'] ) ) {
          $p = get_post( (int) $entry['id'] );
          $pt = $p ? $p->post_type : '';
        }
        if ( $pt !== '' && ! in_array( $pt, $allowed_post_types, true ) && isset( $content_type_labels[ $pt ] ) ) {
          $by_type[ $pt ] = ( $by_type[ $pt ] ?? 0 ) + 1;
        }
      }
      foreach ( $by_type as $pt => $count ) {
        if ( $count > 0 && isset( $content_type_labels[ $pt ] ) ) {
          $entries[] = [
            'post_id' => 0,
            'label'   => $content_type_labels[ $pt ],
            'time'    => $run_time,
            'action'  => 'removed',
            'reason'  => 'Disabled',
          ];
        }
      }
      continue;
    }
    if ( $vertical === 'product' ) {
      if ( ! in_array( 'product', $allowed_post_types, true ) && count( $items ) > 0 ) {
        $entries[] = [
          'post_id' => 0,
          'label'   => 'All Products',
          'time'    => $run_time,
          'action'  => 'removed',
          'reason'  => 'Disabled',
        ];
      }
      continue;
    }
    if ( $vertical === 'images' ) {
      if ( ! $media_enabled || ! in_array( 'image', $enabled_media_types, true ) ) {
        if ( count( $items ) > 0 ) {
          $entries[] = [
            'post_id' => 0,
            'label'   => 'Images',
            'time'    => $run_time,
            'action'  => 'removed',
            'reason'  => 'Disabled',
          ];
        }
      }
      continue;
    }
    if ( $vertical === 'media' ) {
      if ( ! $media_enabled ) {
        if ( count( $items ) > 0 ) {
          $entries[] = [
            'post_id' => 0,
            'label'   => 'All Media',
            'time'    => $run_time,
            'action'  => 'removed',
            'reason'  => 'Disabled',
          ];
        }
      } else {
        $by_media_type = [];
        foreach ( $items as $entry ) {
          $mt = isset( $entry['media_type'] ) ? $entry['media_type'] : ( isset( $entry['type'] ) ? $entry['type'] : 'image' );
          if ( ! in_array( $mt, $enabled_media_types, true ) && isset( $media_type_labels[ $mt ] ) ) {
            $by_media_type[ $mt ] = ( $by_media_type[ $mt ] ?? 0 ) + 1;
          }
        }
        foreach ( $by_media_type as $mt => $count ) {
          if ( $count > 0 && isset( $media_type_labels[ $mt ] ) ) {
            $entries[] = [
              'post_id' => 0,
              'label'   => $media_type_labels[ $mt ],
              'time'    => $run_time,
              'action'  => 'removed',
              'reason'  => 'Disabled',
            ];
          }
        }
      }
      continue;
    }
  }

  return $entries;
}

/**
 * Phase 9 / task 29: Keep only fw_si_index_meta rows for post IDs present in the index blob.
 * Uses normalized numeric IDs so string/int keys both match. Skips non-numeric bucket keys.
 *
 * When full reindex push succeeds, pass the API-returned blob so meta matches the capped/stored
 * index; otherwise pass the in-memory index built during the run.
 *
 * @param array $index_meta Current option value (post_id => meta row).
 * @param array $index_blob Index with optional content, media, product buckets.
 * @return array Pruned map (preserves original key type for each kept row).
 */
function fw_si_prune_index_meta_to_match_index_blob( array $index_meta, array $index_blob ) {
  $allowed = [];
  foreach ( array( 'content', 'media', 'product' ) as $bucket ) {
    if ( empty( $index_blob[ $bucket ] ) || ! is_array( $index_blob[ $bucket ] ) ) {
      continue;
    }
    foreach ( array_keys( $index_blob[ $bucket ] ) as $k ) {
      if ( ! is_numeric( $k ) ) {
        continue;
      }
      $id = (int) $k;
      if ( $id < 1 ) {
        continue;
      }
      $allowed[ (string) $id ] = true;
    }
  }
  $out = [];
  foreach ( $index_meta as $pid => $row ) {
    if ( ! is_numeric( $pid ) ) {
      continue;
    }
    $sid = (string) (int) $pid;
    if ( ! isset( $allowed[ $sid ] ) ) {
      continue;
    }
    $out[ $pid ] = is_array( $row ) ? $row : [];
  }
  return $out;
}

/**
 * Prepend one "Full Site Reindex" row to the crawl recent array (in-memory).
 * Caller saves fw_si_crawl_recent after removals + this row.
 *
 * @param array       $recent     By reference; existing log rows.
 * @param array       $post_types Post types included in this run (page, post, product).
 * @param int         $completed_at Unix timestamp for the log entry.
 * @param string|null $reason     Optional (e.g. async job id for UI).
 */
function fw_si_prepend_full_reindex_log_row( array &$recent, array $post_types, int $completed_at, ?string $reason = null ): void {
  $content_labels = [ 'page' => 'Pages', 'post' => 'Posts', 'product' => 'Products' ];
  $media_labels   = [ 'image' => 'Images', 'pdf' => 'PDF', 'video' => 'Videos', 'audio' => 'Audio', 'document' => 'Documents', 'embed' => 'Embed' ];
  $included_parts = [];
  foreach ( [ 'page', 'post', 'product' ] as $pt ) {
    if ( in_array( $pt, $post_types, true ) && isset( $content_labels[ $pt ] ) ) {
      $included_parts[] = $content_labels[ $pt ];
    }
  }
  if ( get_option( 'fw_si_enable_media', true ) ) {
    // Match extractors: unset option means all media types (ST-003 log display).
    $enabled = get_option( 'fw_si_enabled_media_types', function_exists( 'fw_si_media_types' ) ? fw_si_media_types() : [] );
    if ( is_array( $enabled ) ) {
      foreach ( array_keys( $media_labels ) as $mt ) {
        if ( in_array( $mt, $enabled, true ) && isset( $media_labels[ $mt ] ) ) {
          $included_parts[] = $media_labels[ $mt ];
        }
      }
    }
  }
  $included_str = ! empty( $included_parts ) ? implode( ', ', $included_parts ) : '';
  array_unshift(
    $recent,
    [
      'post_id'  => 0,
      'label'    => 'Full Site Reindex',
      'time'     => $completed_at,
      'action'   => 'full_reindex',
      'reason'   => $reason,
      'included' => $included_str,
    ]
  );
}

/**
 * Execute full reindex (shared by AJAX and scheduled cron).
 * Handles setup, content/media loop, save, and teardown.
 * Reindex frequency limits are enforced by the SearchUs API, not local tier math.
 *
 * @return bool True on success.
 */
function fw_si_execute_full_reindex() {

  // Preserve settings lock state before reindex
  update_option(
    'fw_si_settings_locked_before_reindex',
    get_option( 'fw_si_settings_locked', true ),
    false
  );
  update_option( 'fw_si_settings_locked', true, false );

  // Preserve crawl state before reindex
  update_option(
    'fw_si_crawl_enabled_before_reindex',
    get_option( 'fw_si_crawl_enabled', true ),
    false
  );
  update_option( 'fw_si_crawl_enabled', false, false );

  update_option( 'fw_si_reindex_running', true, false );
  update_option( 'fw_si_reindex_started_at', time(), false );

  delete_option( 'fw_si_crawl_queue' );
  // The full push replaces every page, so nothing sent earlier still needs confirming.
  if ( function_exists( 'fw_si_clear_crawl_awaiting' ) ) {
    fw_si_clear_crawl_awaiting();
  }

  // No stored index; pass empty for disabled-type removal log (no prior state to diff).
  $old_index = [];

  $post_types = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( empty( $post_types ) || ! is_array( $post_types ) ) {
    $post_types = [ 'post', 'page' ];
  }

  $index = [];
  $index_meta = get_option( 'fw_si_index_meta', [] );
  $index_meta = is_array( $index_meta ) ? $index_meta : [];
  $paged = 1;
  $per_page = 100;

  // Force fresh read of URL cap (tier / account overrides) so reindex uses same cap as UI (avoids stale object cache).
  if ( function_exists( 'wp_cache_delete' ) ) {
    wp_cache_delete( 'fw_si_tier_url_cap', 'options' );
  }
  $url_cap = function_exists( 'fw_si_get_url_cap' ) ? fw_si_get_url_cap() : ( defined( 'FW_SI_FREE_URL_CAP_FALLBACK' ) ? (int) FW_SI_FREE_URL_CAP_FALLBACK : 250 );
  $oversend = defined( 'FW_SI_INDEX_OVERSEND' ) ? max( 0, (int) FW_SI_INDEX_OVERSEND ) : 1000;
  // Send every eligible URL when possible so SearchUs can classify cap vs content (empty keywords); floor at cap + oversend.
  $eligible_n = function_exists( 'fw_si_count_eligible_index_urls' ) ? fw_si_count_eligible_index_urls() : 0;
  $send_limit = ( $url_cap > 0 ) ? max( $url_cap + $oversend, $eligible_n ) : 0;
  $total_indexed = 0;
  $skipped_crawl_excluded = 0;
  $skipped_crawl_excluded_urls = [];
  $skipped_index_returned_false = 0;
  $skipped_index_false_details = [];
  $content_loop_seen = 0;
  $fw_si_search_page_id = function_exists( 'fw_si_get_search_page_id' ) ? fw_si_get_search_page_id() : 0;

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: url_cap=' . $url_cap . ' send_limit=' . ( $send_limit > 0 ? $send_limit : 'unlimited' ) . ' eligible_n=' . $eligible_n . ' (content+media candidates for API)' );
  }

  $reindex_timing = [ 'content' => 0, 'media' => 0, 'post_media' => 0, 'api_push' => 0, 'save' => 0 ];
  $reindex_ts = microtime( true );

  if ( function_exists( 'fw_si_cc_cheap_path_registry_reset' ) ) {
    fw_si_cc_cheap_path_registry_reset();
  }
  if ( function_exists( 'fw_si_video_track_map_set' ) ) {
    fw_si_video_track_map_set( '', null, true );
  }

  // Cache synonym map and intent mode once for the whole content loop (avoids get_option + parse per post).
  $reindex_synonym_map = function_exists( 'fw_si_get_synonym_map' ) ? fw_si_get_synonym_map() : null;
  $reindex_intent_mode = function_exists( 'fw_si_config' ) ? fw_si_config( 'intent_expansion_mode' ) : null;

  do {
    // ORDER BY post_date alone is non-unique (demo catalogs share timestamps). Paginated
    // OFFSET queries then skip/duplicate rows and permanent full reindexes miss random products.
    // Secondary post ID makes page windows disjoint while keeping newest-first for send order.
    $posts = get_posts( [
      'post_type'              => $post_types,
      'post_status'            => 'publish',
      'posts_per_page'         => $per_page,
      'paged'                  => $paged,
      'orderby'                => [
        'date' => 'DESC',
        'ID'   => 'DESC',
      ],
      'fields'                 => 'ids',
      'no_found_rows'          => true,
      'update_post_meta_cache' => false,
      'update_term_meta_cache' => false,
    ] );

    if ( empty( $posts ) ) {
      break;
    }

    // Batch-prime the post object cache and meta cache for this page of IDs
    // so per-post get_post / get_post_meta calls are free cache hits.
    _prime_post_caches( $posts, true, true );

    foreach ( $posts as $pid ) {
      $content_loop_seen++;
      if ( $send_limit > 0 && $total_indexed >= $send_limit ) {
        if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
          fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: send_limit reached at total_indexed=' . $total_indexed . ' pid=' . $pid );
        }
        break 2;
      }
      if ( $fw_si_search_page_id > 0 && (int) $pid === $fw_si_search_page_id ) {
        $skipped_crawl_excluded++;
        continue;
      }
      if ( function_exists( 'fw_si_is_crawl_url_excluded' ) ) {
        $permalink = get_permalink( $pid );
        if ( is_string( $permalink ) && $permalink !== '' && fw_si_is_crawl_url_excluded( $permalink ) ) {
          $skipped_crawl_excluded++;
          if ( count( $skipped_crawl_excluded_urls ) < 50 ) {
            $skipped_crawl_excluded_urls[] = $pid . ':' . $permalink;
          }
          continue;
        }
      }
      $post = get_post( $pid );
      $did_index = fw_si_index_single_post( $pid, $index, $post, $reindex_synonym_map, $reindex_intent_mode, true );
      if ( ! $did_index ) {
        $skipped_index_returned_false++;
        if ( count( $skipped_index_false_details ) < 50 ) {
          $pt = is_object( $post ) ? $post->post_type : 'null';
          $ps = is_object( $post ) ? $post->post_status : 'null';
          $v  = function_exists( 'fw_si_resolve_vertical' ) ? fw_si_resolve_vertical( (int) $pid, $post ) : '?';
          $skipped_index_false_details[] = $pid . ':type=' . $pt . ':status=' . $ps . ':vertical=' . $v;
        }
      }
      if ( $did_index ) {
        $existing_meta = is_array( $index_meta[ $pid ] ?? null ) ? $index_meta[ $pid ] : [];
        $is_first_index = empty( $existing_meta['first_indexed_at'] );
        $content_fingerprint = function_exists( 'fw_si_build_post_content_fingerprint' )
          ? fw_si_build_post_content_fingerprint( $pid, $post )
          : '';
        $index_meta[ $pid ] = array_merge(
          $existing_meta,
          [
            'first_indexed_at'    => $existing_meta['first_indexed_at'] ?? time(),
            'last_indexed_at'     => time(),
            'last_action'         => $is_first_index ? 'indexed_first' : 'reindexed',
            'content_fingerprint' => $content_fingerprint,
          ]
        );
        $total_indexed++;
      }
    }
    $paged++;
  } while ( true );

  $reindex_timing['content'] = round( microtime( true ) - $reindex_ts, 2 );
  if ( function_exists( 'fw_si_cc_cheap_debug_content_pass_summary' ) ) {
    fw_si_cc_cheap_debug_content_pass_summary();
  }
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: after content loop total_indexed=' . $total_indexed . ' content_loop_seen=' . $content_loop_seen . ' skipped_crawl_excluded=' . $skipped_crawl_excluded . ' skipped_index_false=' . $skipped_index_returned_false . ' url_cap=' . $url_cap . ' time=' . $reindex_timing['content'] . 's' );
    if ( $skipped_crawl_excluded > 0 ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: crawl-excluded URLs: ' . implode( ' | ', $skipped_crawl_excluded_urls ) );
    }
    if ( $skipped_index_returned_false > 0 ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: index_single_post returned false: ' . implode( ' | ', $skipped_index_false_details ) );
    }
  }

  // Reset media extraction cache so the next call runs fresh. The URL-cap count call
  // (fw_si_count_eligible_index_urls) may have triggered an early extraction before the content loop.
  if ( function_exists( 'fw_si_extract_media_attachments' ) ) {
    fw_si_extract_media_attachments( true );
  }
  // Clear stale caption tracks — only tracks discovered during this reindex should persist.
  delete_option( 'fw_si_caption_tracks_map' );

  $reindex_ts = microtime( true );
  if ( function_exists( 'fw_si_index_media_attachments' ) ) {
    $max_media = ( $send_limit > 0 ) ? max( 0, $send_limit - $total_indexed ) : null;
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() && $max_media !== null ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: max_media slots for this run=' . $max_media );
    }
    fw_si_index_media_attachments( $index, $max_media );
  }
  $reindex_timing['media'] = round( microtime( true ) - $reindex_ts, 2 );
  $reindex_ts = microtime( true );

  // P.1: Precomputed synonym expansion map for fast query-time lookup
  if ( function_exists( 'fw_si_build_synonym_expansion_map' ) ) {
    $index['_synonym_expansion'] = fw_si_build_synonym_expansion_map();
  }

  if ( function_exists( 'fw_si_build_index_vertical_capabilities' ) ) {
    $index['_vertical_capabilities'] = fw_si_build_index_vertical_capabilities( $index );
  }
  $reindex_timing['post_media'] = round( microtime( true ) - $reindex_ts, 2 );
  $content_count = isset( $index['content'] ) && is_array( $index['content'] ) ? count( $index['content'] ) : 0;
  $media_count  = isset( $index['media'] ) && is_array( $index['media'] ) ? count( $index['media'] ) : 0;
  $product_count = isset( $index['product'] ) && is_array( $index['product'] ) ? count( $index['product'] ) : 0;
  $index_total = $content_count + $media_count + $product_count;
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: saving index content=' . $content_count . ' media=' . $media_count . ' product=' . $product_count . ' total=' . $index_total . ' time_so_far=' . ( $reindex_timing['content'] + $reindex_timing['media'] + $reindex_timing['post_media'] ) . 's' );
  }
  // Push config + index to API. Tries combined POST /v1/reindex first; fallback is POST /v1/config then POST /v1/index.
  $reindex_ts = microtime( true );
  $api_index_blob_for_meta = null;
  if ( function_exists( 'fw_si_maybe_push_index_snapshots' ) ) {
    $api_index_blob_for_meta = fw_si_maybe_push_index_snapshots( $index );
  }
  $reindex_timing['api_push'] = round( microtime( true ) - $reindex_ts, 2 );

  // A.0-4.1 Phase 2: async — API accepted payload and will build index in background.
  if ( is_array( $api_index_blob_for_meta ) && ! empty( $api_index_blob_for_meta['_async'] ) ) {
    $async_job_id = (string) $api_index_blob_for_meta['job_id'];
    update_option( 'fw_si_reindex_job_id', $async_job_id, false );
    wp_cache_delete( 'fw_si_reindex_job_id', 'options' );
    $previous = get_option( 'fw_si_crawl_enabled_before_reindex', true );
    update_option( 'fw_si_crawl_enabled', (bool) $previous, false );
    $prev_lock = get_option( 'fw_si_settings_locked_before_reindex', true );
    update_option( 'fw_si_settings_locked', (bool) $prev_lock, false );
    delete_option( 'fw_si_settings_locked_before_reindex' );
    delete_option( 'fw_si_crawl_enabled_before_reindex' );
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: async push accepted — job_id=' . $async_job_id . ' api_push=' . $reindex_timing['api_push'] . 's' );
    }
    // Same visibility as sync path: Reindex Logs UI + last reindex time (async used to return early and skip this).
    $reindex_completed_at = time();
    $option_key = defined( 'FW_SI_OPTION_LAST_FULL_REINDEX_AT' ) ? FW_SI_OPTION_LAST_FULL_REINDEX_AT : 'fw_si_last_full_reindex_at';
    update_option( $option_key, $reindex_completed_at, false );
    wp_cache_delete( $option_key, 'options' );
    delete_option( 'fw_si_reindex_required' );
    if ( function_exists( 'fw_si_invalidate_eligible_url_count_cache' ) ) {
      fw_si_invalidate_eligible_url_count_cache();
    }
    if ( defined( 'FW_SI_PATCH' ) ) {
      update_option( 'fw_si_patch', FW_SI_PATCH, false );
    }
    update_option( 'fw_si_crawl_last_run', $reindex_completed_at, false );
    $recent = get_option( 'fw_si_crawl_recent', [] );
    $recent = is_array( $recent ) ? $recent : [];
    $removal_entries = function_exists( 'fw_si_reindex_disabled_removal_log_entries' )
      ? fw_si_reindex_disabled_removal_log_entries( $old_index, $reindex_completed_at )
      : [];
    foreach ( array_reverse( $removal_entries ) as $entry ) {
      array_unshift( $recent, $entry );
    }
    $async_reason = 'Async API — job_id=' . $async_job_id;
    fw_si_prepend_full_reindex_log_row( $recent, $post_types, $reindex_completed_at, $async_reason );
    update_option( 'fw_si_crawl_recent', function_exists( 'fw_si_trim_recent_log' ) ? fw_si_trim_recent_log( $recent ) : array_slice( $recent, 0, 100 ), false );
    wp_cache_delete( 'fw_si_crawl_recent', 'options' );

    // Precache runs when async job completes (poll handler), not when the job is only queued.
    return true;
  }

  $reindex_ts = microtime( true );
  // Indexed count comes from API response + GET /v1/usage inside fw_si_maybe_push_index_snapshots / sync.
  if ( function_exists( 'fw_si_invalidate_eligible_url_count_cache' ) ) {
    fw_si_invalidate_eligible_url_count_cache();
  }
  // Task 30: drop legacy local index + other retired options (index is on API; list in fw-search-indexer.php).
  if ( function_exists( 'fw_si_run_obsolete_option_cleanup' ) ) {
    fw_si_run_obsolete_option_cleanup();
  } else {
    delete_option( 'fw_si_keyword_index' );
    wp_cache_delete( 'fw_si_keyword_index', 'options' );
  }
  // Task 29: Drop index_meta for posts not in the stored index (API blob after successful push caps trim; else local run).
  $blob_for_meta_prune = is_array( $api_index_blob_for_meta ) ? $api_index_blob_for_meta : $index;
  $index_meta          = fw_si_prune_index_meta_to_match_index_blob( $index_meta, $blob_for_meta_prune );
  update_option( 'fw_si_index_meta', $index_meta, false );
  wp_cache_delete( 'fw_si_index_meta', 'options' );
  $reindex_timing['save'] = round( microtime( true ) - $reindex_ts, 2 );
  $total_sec = $reindex_timing['content'] + $reindex_timing['media'] + $reindex_timing['post_media'] + $reindex_timing['api_push'] + $reindex_timing['save'];
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex timing: content=' . $reindex_timing['content'] . 's media=' . $reindex_timing['media'] . 's post_media=' . $reindex_timing['post_media'] . 's api_push=' . $reindex_timing['api_push'] . 's save=' . $reindex_timing['save'] . 's total=' . round( $total_sec, 2 ) . 's' );
  }

  $reindex_completed_at = time();
  $option_key = defined( 'FW_SI_OPTION_LAST_FULL_REINDEX_AT' ) ? FW_SI_OPTION_LAST_FULL_REINDEX_AT : 'fw_si_last_full_reindex_at';
  update_option( $option_key, $reindex_completed_at, false );
  wp_cache_delete( $option_key, 'options' );

  delete_option( 'fw_si_reindex_required' );
  if ( defined( 'FW_SI_PATCH' ) ) {
    update_option( 'fw_si_patch', FW_SI_PATCH, false );
  }
  // fw_si_safe_mode and other retired keys: removed by fw_si_run_obsolete_option_cleanup() earlier in this run.

  $previous = get_option( 'fw_si_crawl_enabled_before_reindex', true );
  update_option( 'fw_si_crawl_enabled', (bool) $previous, false );

  $prev_lock = get_option( 'fw_si_settings_locked_before_reindex', true );
  update_option( 'fw_si_settings_locked', (bool) $prev_lock, false );

  delete_option( 'fw_si_settings_locked_before_reindex' );
  delete_option( 'fw_si_crawl_enabled_before_reindex' );
  delete_option( 'fw_si_reindex_running' );
  delete_option( 'fw_si_reindex_started_at' );

  update_option( 'fw_si_crawl_last_run', $reindex_completed_at, false );

  $recent = get_option( 'fw_si_crawl_recent', [] );
  $recent = is_array( $recent ) ? $recent : [];
  // 7.2: Add "Removed from index (Disabled)" entries when inclusion types were turned off
  $removal_entries = function_exists( 'fw_si_reindex_disabled_removal_log_entries' )
    ? fw_si_reindex_disabled_removal_log_entries( $old_index, $reindex_completed_at )
    : [];
  foreach ( array_reverse( $removal_entries ) as $entry ) {
    array_unshift( $recent, $entry );
  }
  fw_si_prepend_full_reindex_log_row( $recent, $post_types, $reindex_completed_at, null );
  update_option( 'fw_si_crawl_recent', function_exists( 'fw_si_trim_recent_log' ) ? fw_si_trim_recent_log( $recent ) : array_slice( $recent, 0, 100 ), false );
  wp_cache_delete( 'fw_si_crawl_recent', 'options' );

  if ( function_exists( 'fw_si_trigger_post_reindex_precache' ) ) {
    fw_si_trigger_post_reindex_precache();
  } else {
    do_action( 'fw_si_reindex_completed' );
  }

  return true;
}

/* =========================================================
   MEDIA DELETION — STRICT PURGE
========================================================= */

add_action( 'delete_attachment', function ( $attachment_id ) {
	// Index is on API; attachment remains there until next full reindex. No stored index state to update.
	// Intentionally unused (no-op).
}, 10, 1 );

/**
 * Reconcile and clean the existing keyword index
 * Safe, idempotent, no crawling
 */
function fw_si_run_index_cleanup( array &$index ) {

  // Ensure token_map exists
  if ( empty( $index['token_map'] ) || ! is_array( $index['token_map'] ) ) {
    $index['token_map'] = [];
  }

  $valid_post_types = fw_si_config( 'index_post_types', ['post','page','product'] );

  foreach ( $index as $vertical => &$items ) {

    if ( ! is_array( $items ) ) {
      unset( $index[ $vertical ] );
      continue;
    }

    foreach ( $items as $key => $entry ) {

      $entry_id = $entry['id'] ?? null;

        // Defensive guard
        if ( empty( $entry_id ) ) {
          unset( $items[ $key ] );
          continue;
        }

        // MEDIA: never coerce or validate as post_id
        if ( $vertical === 'media' ) {
          continue;
        }

        // CONTENT: must be numeric post ID
        $post_id = (int) $entry_id;
        if ( $post_id <= 0 ) {
          unset( $items[ $key ] );
          continue;
        }

      $post = get_post( $post_id );

      // Post deleted
      if ( ! $post ) {
        unset( $items[ $key ] );
        continue;
      }

      // Post unpublished
      if ( $post->post_status !== 'publish' ) {
        unset( $items[ $key ] );
        continue;
      }

      // Post type no longer indexed
      if ( ! in_array( $post->post_type, $valid_post_types, true ) ) {
        unset( $items[ $key ] );
        continue;
      }

      // Vertical mismatch — move entry
      $expected = fw_si_resolve_vertical( $post_id );
      if ( $expected !== $vertical ) {

        if ( empty( $index[ $expected ] ) ) {
          $index[ $expected ] = [];
        }

        $index[ $expected ][ $post_id ] = $entry;
        unset( $items[ $key ] );
        continue;
      }
    }
  }

  unset( $items );
}
/* =========================================================
   ASYNC FULL REINDEX — FINISH WITHOUT AN OPEN ADMIN PAGE
   The admin screen polls every 2s while open; a WP-Cron check does the
   same every minute so cached searches are cleared and the "running"
   state ends even when nobody keeps the settings page open.
========================================================= */

define( 'FW_SI_REINDEX_JOB_CHECK_HOOK', 'fw_si_reindex_job_check' );

/**
 * Finish a completed async full reindex: apply the job result, record the time, clear cached searches.
 * Shared by the admin poll and the background check; runs once per job.
 *
 * @param string $job_id Job ID the caller polled.
 * @param array  $result Response from fw_si_poll_job_status().
 * @return bool False when another request already finished this job.
 */
function fw_si_reindex_finish_async_job( string $job_id, array $result ): bool {
  if ( $job_id === '' || (string) get_option( 'fw_si_reindex_job_id', '' ) !== $job_id ) {
    return false;
  }
  $lock = 'fw_si_reindex_finishing';
  $held = get_option( $lock, null );
  if ( is_array( $held ) && time() - (int) ( $held['at'] ?? 0 ) < 300 ) {
    return false;
  }
  if ( $held !== null ) {
    delete_option( $lock );
  }
  // add_option fails when another request inserted the lock first.
  if ( ! add_option( $lock, [ 'job' => $job_id, 'at' => time() ], '', false ) ) {
    return false;
  }

  // Writes happen before the running flag is cleared so Settings Lock lets them through.
  $job_payload = isset( $result['result'] ) && is_array( $result['result'] ) ? $result['result'] : null;
  $snap_ok     = false;
  if ( $job_payload !== null && function_exists( 'fw_si_apply_async_index_job_result_to_plugin' ) ) {
    fw_si_apply_async_index_job_result_to_plugin( $job_payload );
    $snap    = isset( $job_payload['snapshot_document_id_vertical'] ) ? $job_payload['snapshot_document_id_vertical'] : null;
    $snap_ok = is_array( $snap ) && $snap !== [];
  }
  if ( ! $snap_ok && function_exists( 'fw_si_fetch_index_snapshot_from_api' ) ) {
    fw_si_fetch_index_snapshot_from_api( true );
  }
  if ( function_exists( 'fw_si_sync_local_index_stats_from_api' ) ) {
    fw_si_sync_local_index_stats_from_api();
  }
  if ( function_exists( 'fw_si_invalidate_eligible_url_count_cache' ) ) {
    fw_si_invalidate_eligible_url_count_cache();
  }
  $option_key = defined( 'FW_SI_OPTION_LAST_FULL_REINDEX_AT' ) ? FW_SI_OPTION_LAST_FULL_REINDEX_AT : 'fw_si_last_full_reindex_at';
  update_option( $option_key, time(), false );
  wp_cache_delete( $option_key, 'options' );

  fw_si_reindex_clear_async_job( false );
  if ( function_exists( 'fw_si_trigger_post_reindex_precache' ) ) {
    fw_si_trigger_post_reindex_precache( true );
  } else {
    do_action( 'fw_si_reindex_completed' );
  }
  delete_option( $lock );
  return true;
}

/**
 * End the async reindex state (job ID, running flag, retries, background check).
 *
 * @param bool $refresh_stats Re-read the index snapshot and counts from the service (timeout / unreachable).
 */
function fw_si_reindex_clear_async_job( bool $refresh_stats ): void {
  delete_transient( 'fw_si_poll_fail_count' );
  delete_option( 'fw_si_reindex_job_id' );
  delete_option( 'fw_si_reindex_running' );
  delete_option( 'fw_si_reindex_started_at' );
  wp_clear_scheduled_hook( FW_SI_REINDEX_JOB_CHECK_HOOK );
  if ( $refresh_stats ) {
    if ( function_exists( 'fw_si_fetch_index_snapshot_from_api' ) ) {
      fw_si_fetch_index_snapshot_from_api( true );
    }
    if ( function_exists( 'fw_si_sync_local_index_stats_from_api' ) ) {
      fw_si_sync_local_index_stats_from_api();
    }
  }
}

/**
 * Schedule the background check while an async reindex job is pending.
 */
function fw_si_reindex_schedule_job_check(): void {
  if ( (string) get_option( 'fw_si_reindex_job_id', '' ) === '' ) {
    return;
  }
  if ( ! wp_next_scheduled( FW_SI_REINDEX_JOB_CHECK_HOOK ) ) {
    wp_schedule_single_event( time() + MINUTE_IN_SECONDS, FW_SI_REINDEX_JOB_CHECK_HOOK );
  }
}

/**
 * Background check: same outcomes as the admin poll, without an open settings page.
 */
function fw_si_reindex_run_job_check(): void {
  $job_id = (string) get_option( 'fw_si_reindex_job_id', '' );
  if ( $job_id === '' || ! function_exists( 'fw_si_poll_job_status' ) ) {
    return;
  }
  $started_at = (int) get_option( 'fw_si_reindex_started_at', 0 );
  $timed_out  = $started_at > 0 && ( time() - $started_at ) > 600;

  $result = fw_si_poll_job_status( $job_id );
  if ( $result === null ) {
    $fail_count = (int) get_transient( 'fw_si_poll_fail_count' ) + 1;
    set_transient( 'fw_si_poll_fail_count', $fail_count, 600 );
    if ( $timed_out || $fail_count >= 24 ) {
      fw_si_reindex_clear_async_job( true );
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex background check: service unreachable, async state cleared job_id=' . $job_id );
      return;
    }
    fw_si_reindex_schedule_job_check();
    return;
  }
  delete_transient( 'fw_si_poll_fail_count' );

  $status = isset( $result['status'] ) ? (string) $result['status'] : 'unknown';
  if ( $status === 'completed' ) {
    if ( fw_si_reindex_finish_async_job( $job_id, $result ) ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex background check: job completed, finished without admin page job_id=' . $job_id );
    }
    return;
  }
  if ( $status === 'failed' ) {
    fw_si_reindex_clear_async_job( false );
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex background check: job failed on service job_id=' . $job_id );
    return;
  }
  if ( $timed_out ) {
    fw_si_reindex_clear_async_job( true );
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex background check: timed out, async state cleared job_id=' . $job_id );
    return;
  }
  fw_si_reindex_schedule_job_check();
}

add_action( FW_SI_REINDEX_JOB_CHECK_HOOK, 'fw_si_reindex_run_job_check' );
add_action( 'add_option_fw_si_reindex_job_id', 'fw_si_reindex_schedule_job_check' );
add_action( 'update_option_fw_si_reindex_job_id', 'fw_si_reindex_schedule_job_check' );
// Jobs started before this check existed, or whose event was lost: the crawl tick and admin screens re-arm it.
add_action( 'fw_si_crawl_tick', 'fw_si_reindex_schedule_job_check' );
add_action( 'admin_init', 'fw_si_reindex_schedule_job_check' );

register_deactivation_hook(
  FW_SI_PLUGIN_DIR . '/fw-search-indexer.php',
  function () {
    wp_clear_scheduled_hook( FW_SI_REINDEX_JOB_CHECK_HOOK );
  }
);
