<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Immutable JSON keys on SearchUs query/usage payloads for service-supplied attribution HTML.
 * Values must match the API; see Docs/PAYLOAD-CONTRACT.md.
 */
const FW_SI_Q_ATTRIB_LEGACY          = 'branding_html';
const FW_SI_Q_ATTRIB_BELOW_RESULTS   = 'branding_html_below_results';
const FW_SI_Q_ATTRIB_UNDER_SEARCH    = 'branding_html_under_search';
const FW_SI_Q_ATTRIB_PLACEMENT       = 'branding_placement';

/**
 * Search result payload assembly for the SERP and theme search integration.
 *
 * `fw_si_get_search_results()` requests ranked results from the SearchUs API
 * (`fw_si_query_api()` → POST /v1/query) when a site ID is configured, then
 * applies in-plugin enrichments (promotions, hero images, synonym display).
 * Returns an empty/error-shaped payload when the site ID is missing or the API
 * cannot return a valid result set. See Docs/PAYLOAD-CONTRACT.md for payload shape.
 */

/**
 * @param array $ids    Result IDs in order.
 * @param array $results Per-id rows from the index scorer.
 * @return array{ids:array<int|string>,variant_urls:array}
 */
function fw_si_dedupe_video_variant_ids( array $ids, array $results ): array {
  $out_ids        = [];
  $cluster_owner  = [];
  $variant_urls   = [];
  $seen_url_per_owner = [];

  foreach ( $ids as $pid ) {
    $row = $results[ $pid ] ?? null;
    if ( ! is_array( $row ) ) {
      $out_ids[] = $pid;
      continue;
    }

    $media_type = (string) ( $row['media_type'] ?? $row['meta']['media_type'] ?? $row['meta']['type'] ?? 'image' );
    // Cluster video and embed together so .mp4 and .webm variants show as one result.
    if ( $media_type !== 'video' && $media_type !== 'embed' ) {
      $out_ids[] = $pid;
      continue;
    }

    $meta = is_array( $row['meta'] ?? null ) ? $row['meta'] : [];
    $url  = trim( (string) ( $meta['url'] ?? '' ) );
    if ( $url === '' ) {
      $out_ids[] = $pid;
      continue;
    }

    $parent_id = (int) ( $meta['parent'] ?? $meta['post_parent'] ?? $meta['container_post_id'] ?? 0 );
    $path_raw = wp_parse_url( $url, PHP_URL_PATH );
    $path     = is_string( $path_raw ) ? $path_raw : '';
    $stem = strtolower( preg_replace( '/\.[a-z0-9]{2,5}$/i', '', $path ) );
    $stem = preg_replace( '/\s+/', '', $stem );
    if ( $stem === '' ) {
      $title = (string) ( $row['title'] ?? '' );
      $stem = strtolower( preg_replace( '/[^a-z0-9]+/i', '', $title ) );
    }
    if ( $stem === '' ) {
      $out_ids[] = $pid;
      continue;
    }

    $cluster_key = $parent_id . '|' . $stem;
    if ( ! isset( $cluster_owner[ $cluster_key ] ) ) {
      $cluster_owner[ $cluster_key ] = $pid;
      $out_ids[] = $pid;
      $variant_urls[ $pid ] = [];
      $seen_url_per_owner[ $pid ] = [ $url => true ];
      continue;
    }

    $owner = $cluster_owner[ $cluster_key ];
    if ( ! isset( $variant_urls[ $owner ] ) ) {
      $variant_urls[ $owner ] = [];
    }
    if ( ! isset( $seen_url_per_owner[ $owner ] ) ) {
      $seen_url_per_owner[ $owner ] = [];
    }
    if ( ! isset( $seen_url_per_owner[ $owner ][ $url ] ) ) {
      $variant_urls[ $owner ][] = $url;
      $seen_url_per_owner[ $owner ][ $url ] = true;
    }
  }

  return [
    'ids'          => array_values( $out_ids ),
    'variant_urls' => $variant_urls,
  ];
}

/**
 * Build site-wide vertical capabilities from index contents.
 *
 * @param array $index Full keyword index.
 * @return array<string,bool>
 */
function fw_si_build_index_vertical_capabilities( array $index ): array {
  $caps = [
    'all'       => true,
    'images'    => false,
    'media'     => false,
    'videos'    => false,
    'documents' => false,
    'audio'     => false,
    'products'  => false,
  ];

  $content_items = isset( $index['content'] ) && is_array( $index['content'] ) ? $index['content'] : [];
  $media_items   = isset( $index['media'] ) && is_array( $index['media'] ) ? $index['media'] : [];
  $product_items = isset( $index['product'] ) && is_array( $index['product'] ) ? $index['product'] : [];

  $caps['products'] = ! empty( $product_items );
  $caps['media']    = ! empty( $media_items );

  if ( ! empty( $media_items ) ) {
    foreach ( $media_items as $media_row ) {
      if ( ! is_array( $media_row ) ) {
        continue;
      }
      $media_type = (string) ( $media_row['media_type'] ?? $media_row['type'] ?? $media_row['meta']['media_type'] ?? $media_row['meta']['type'] ?? '' );
      if ( $media_type === 'image' ) {
        $caps['images'] = true;
      } elseif ( in_array( $media_type, [ 'video', 'embed' ], true ) ) {
        $caps['videos'] = true;
      } elseif ( in_array( $media_type, [ 'pdf', 'document' ], true ) ) {
        $caps['documents'] = true;
      } elseif ( $media_type === 'audio' ) {
        $caps['audio'] = true;
      }
    }
  }

  // "All" should remain available even on sparse/empty indexes.
  $caps['all'] = true;

  return $caps;
}

/**
 * Fill payload hero_images for content result IDs that have no hero (e.g. API payload missing index hero).
 * Same logic as in-plugin content_uncapped fallback: run fw_si_hero_extract_for_post so SERP shows video/poster.
 *
 * @param array $payload Payload with 'content' (array of IDs) and 'hero_images' (id => url).
 * @return array Payload with hero_images filled for content IDs where possible.
 */
function fw_si_fill_payload_hero_for_content( array $payload ): array {
  $content_ids = isset( $payload['content'] ) && is_array( $payload['content'] ) ? $payload['content'] : [];
  if ( empty( $content_ids ) ) {
    return $payload;
  }
  $hero_images = isset( $payload['hero_images'] ) && is_array( $payload['hero_images'] ) ? $payload['hero_images'] : [];
  $local_map = get_option( 'fw_si_hero_image_map', [] );
  if ( ! is_array( $local_map ) ) { $local_map = []; }
  foreach ( $content_ids as $cid ) {
    $pid_key = is_string( $cid ) ? $cid : (int) $cid;
    if ( isset( $hero_images[ $pid_key ] ) && $hero_images[ $pid_key ] !== '' ) {
      continue;
    }
    $post_id = is_numeric( $pid_key ) ? (int) $pid_key : (int) str_replace( 'media:attachment:', '', (string) $pid_key );
    if ( $post_id <= 0 ) {
      continue;
    }
    if ( isset( $local_map[ $post_id ] ) && is_string( $local_map[ $post_id ] ) && $local_map[ $post_id ] !== '' ) {
      $hero_images[ $pid_key ] = $local_map[ $post_id ];
    }
  }
  $payload['hero_images'] = $hero_images;
  return $payload;
}

function fw_si_get_search_results( string $query, array $options = [] ): array {
  if ( function_exists( 'fw_si_prime_search_options' ) ) {
    fw_si_prime_search_options();
  }
  $qt_debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
  $qt_start = $qt_debug ? microtime( true ) : 0;

  // Smart 404 queries come from URL paths and keep their own 200-character cap.
  if ( ( $options['context'] ?? '' ) !== 'smart404' && function_exists( 'fw_si_cap_search_query' ) ) {
    $query = fw_si_cap_search_query( $query );
  }

  // The sentence goes to the API whole. The API parses the money phrase, applies the
  // indexed public price, and returns price_chip. This plugin does not strip it
  // and does not drop products with the live Woo price afterward.
  $price_constraints = function_exists( 'fw_si_parse_query_price_constraints' )
    ? fw_si_parse_query_price_constraints( $query )
    : null;
  $api_query = $query;
  // Residual keywords for synonym display / promotions. The API search uses $api_query.
  $keyword_query = ( is_array( $price_constraints ) && ! empty( $price_constraints['search_query'] ) )
    ? (string) $price_constraints['search_query']
    : $query;
  if ( trim( $keyword_query ) === '' || $keyword_query === '*' ) {
    $keyword_query = $query;
  }

  $fw_si_is_smart404 = ( $options['context'] ?? '' ) === 'smart404';
  // Crawlers, monitors and scripts: no API call, so nothing is billed or recorded. Search engine and AI
  // crawlers on a Smart 404 page, or on a results page on the Free plan, are the exception: the service
  // never counts their searches and returns results when the request's address is the crawler's.
  $fw_si_bot     = function_exists( 'fw_si_is_bot_request' ) && fw_si_is_bot_request();
  $fw_si_crawler = ( $fw_si_bot && empty( $options['live_preview'] ) && function_exists( 'fw_si_search_crawler_name' )
    && ( $fw_si_is_smart404 || ( function_exists( 'fw_si_crawlers_read_results_pages' ) && fw_si_crawlers_read_results_pages() ) ) )
    ? fw_si_search_crawler_name() : '';
  if ( $fw_si_crawler !== '' ) {
    $fw_si_bot = false;
  }
  // Only stop words: the API would drop every word and still bill the search, so skip it.
  // Live previews are exempt: their last word is a prefix ("and" may complete to "android").
  $fw_si_stop_only = empty( $options['live_preview'] ) && function_exists( 'fw_si_is_stop_words_only_query' ) && fw_si_is_stop_words_only_query( $api_query );
  // A missing URL made only of scanner path words (/admin/login, /api/config) is a probe, not a visitor.
  $fw_si_probe = $fw_si_is_smart404 && function_exists( 'fw_si_is_smart404_probe_query' ) && fw_si_is_smart404_probe_query( $api_query );
  if ( $fw_si_bot || $fw_si_stop_only || $fw_si_probe ) {
    if ( $fw_si_bot ) {
      // A page cache must not keep this empty page and serve it to visitors.
      if ( ! defined( 'DONOTCACHEPAGE' ) ) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared constant read by page cache plugins.
        define( 'DONOTCACHEPAGE', true );
      }
      if ( ! headers_sent() ) {
        nocache_headers();
      }
    }
    $empty = fw_si_empty_payload();
    if ( $fw_si_stop_only ) {
      $empty['_fw_stop_words_only'] = true;
    }
    // Attribution the service sent with its last response.
    if ( function_exists( 'fw_si_service_attribution_ensure' ) ) {
      $slots = fw_si_service_attribution_ensure();
      $empty[ FW_SI_Q_ATTRIB_BELOW_RESULTS ] = $slots['below'];
      $empty[ FW_SI_Q_ATTRIB_UNDER_SEARCH ]  = $slots['under'];
    }
    return $empty;
  }

  $scope_embed = null;
  if ( ! empty( $options['fw_scope'] ) && is_string( $options['fw_scope'] ) && function_exists( 'fw_si_get_search_embed' ) ) {
    $scope_embed = fw_si_get_search_embed( $options['fw_scope'] );
  } elseif ( function_exists( 'fw_si_get_active_search_embed' ) ) {
    $scope_embed = fw_si_get_active_search_embed();
  }

  if ( function_exists( 'fw_si_query_api' ) ) {
    $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
    if ( $site_id !== '' ) {
      $qt_api_start = $qt_debug ? microtime( true ) : 0;
      $api_options = [];
      if ( $scope_embed && function_exists( 'fw_si_search_embed_api_filters' ) ) {
        $api_options['filters'] = fw_si_search_embed_api_filters( $scope_embed );
      }
      if ( ! empty( $options['facets'] ) && is_array( $options['facets'] ) ) {
        $api_options['facets'] = $options['facets'];
      }
      // Shopping sort (C slice 2): relevance | price_asc | price_desc | newest.
      if ( ! empty( $options['sort'] ) && is_string( $options['sort'] ) ) {
        $api_options['sort'] = sanitize_key( $options['sort'] );
      }
      // Results page of this plugin asks for the category pool. Live previews and
      // Smart 404 stay on the short response older plugins already use.
      if ( empty( $options['live_preview'] ) && ! $fw_si_is_smart404 ) {
        $api_options['pool'] = 'category';
      }
      // Harness / tools: same SERP layers, but allow bypassing transient + usage log.
      foreach ( [ 'skip_cache', 'skip_log' ] as $pass_key ) {
        if ( ! empty( $options[ $pass_key ] ) ) {
          $api_options[ $pass_key ] = true;
        }
      }
      // Bake-off / harness may set ai explicitly. Otherwise send Ranking > AI (default off).
      if ( array_key_exists( 'ai', $options ) ) {
        if ( $options['ai'] === true || $options['ai'] === 1 || $options['ai'] === '1' ) {
          $api_options['ai'] = true;
        } elseif ( $options['ai'] === false || $options['ai'] === 0 || $options['ai'] === '0' ) {
          $api_options['ai'] = false;
        }
      } elseif ( function_exists( 'fw_si_ai_ranking_enabled' ) ) {
        $api_options['ai'] = fw_si_ai_ranking_enabled();
      } else {
        $api_options['ai'] = false;
      }
      foreach ( [ 'live_session', 'live_preview' ] as $live_key ) {
        if ( ! empty( $options[ $live_key ] ) ) {
          $api_options[ $live_key ] = $options[ $live_key ];
        }
      }
      if ( $fw_si_is_smart404 ) {
        $api_options['source'] = 'smart404';
      }
      if ( $fw_si_crawler !== '' ) {
        $api_options['crawler'] = $fw_si_crawler;
        // REMOTE_ADDR only: forwarded-for headers are set by whoever sends the request.
        $remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
        /**
         * Address sent to the service to verify a crawler's search (default REMOTE_ADDR).
         * Behind a proxy that does not restore the visitor's address, return the trusted client address here.
         *
         * @param string $remote_addr Request address.
         */
        $api_options['crawler_ip'] = (string) apply_filters( 'fw_si_search_crawler_ip', $remote_addr );
      }
      // Results page reached from live search (Enter / See all): same session, so it is not counted twice.
      if ( empty( $api_options['live_session'] ) && function_exists( 'fw_si_public_query_string' ) ) {
        $from_live = fw_si_public_query_string( 'fw_ls', '' );
        if ( $from_live !== '' ) {
          $api_options['live_session'] = $from_live;
        }
      }
      $payload = fw_si_query_api( $api_query, $api_options );
      if ( $qt_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] api_call=' . round( ( microtime( true ) - $qt_api_start ) * 1000 ) . 'ms api_query=' . substr( $api_query, 0, 60 ) ); }

      if ( is_array( $payload ) && ! empty( $payload['_fw_error'] ) ) {
        $empty = fw_si_empty_payload();
        $empty['_fw_error']        = true;
        $empty['_fw_error_code']   = isset( $payload['_fw_error_code'] ) ? (int) $payload['_fw_error_code'] : 0;
        $empty['_fw_error_detail'] = isset( $payload['_fw_error_detail'] ) ? (string) $payload['_fw_error_detail'] : '';
        $fw_si_refusal = function_exists( 'fw_si_service_refusal_code' ) ? fw_si_service_refusal_code( $empty['_fw_error_code'], $empty['_fw_error_detail'] ) : '';
        if ( $fw_si_refusal !== '' ) {
          fw_si_search_fallback_set( $fw_si_refusal );
          $empty['_fw_wp_fallback'] = true;
        } elseif ( function_exists( 'fw_si_api_outage_should_fallback' )
          && fw_si_api_outage_should_fallback( $empty['_fw_error_code'], $empty['_fw_error_detail'] ) ) {
          // F1: this request only — next search tries SearchUs again.
          $empty['_fw_wp_fallback'] = true;
        }
        return $empty;
      }
      if ( is_array( $payload ) && array_key_exists( 'all', $payload ) ) {
        // All Tab Results before promotions, so pinned and injected results always stay in All.
        if ( function_exists( 'fw_si_apply_all_tab_to_payload' ) && function_exists( 'fw_si_get_all_tab_settings' ) ) {
          $payload = fw_si_apply_all_tab_to_payload( $payload, fw_si_get_all_tab_settings( empty( $options['live_preview'] ) ? 'serp' : 'live' ) );
        }
        $qt_promo_start = $qt_debug ? microtime( true ) : 0;
        if ( function_exists( 'fw_si_apply_promotions_to_payload' ) ) {
          // A preview may show results for a finished word ("red sh" → "red shoe"); rules follow what is shown.
          $promo_query = $keyword_query;
          if ( ! empty( $options['live_preview'] ) && isset( $payload['live']['completed']['query'] )
            && is_string( $payload['live']['completed']['query'] ) && trim( $payload['live']['completed']['query'] ) !== '' ) {
            $promo_query = $payload['live']['completed']['query'];
          }
          $payload = fw_si_apply_promotions_to_payload( $payload, $promo_query, $options );
        }
        if ( $qt_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] promotions=' . round( ( microtime( true ) - $qt_promo_start ) * 1000 ) . 'ms' ); }

        $qt_hero_start = $qt_debug ? microtime( true ) : 0;
        $payload = fw_si_fill_payload_hero_for_content( $payload );
        if ( $qt_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] hero_fill=' . round( ( microtime( true ) - $qt_hero_start ) * 1000 ) . 'ms' ); }

        $qt_syn_start = $qt_debug ? microtime( true ) : 0;
        if ( function_exists( 'fw_si_get_synonym_match_for_display' ) ) {
          $payload['synonym_match'] = fw_si_get_synonym_match_for_display( $keyword_query );
        }
        if ( $qt_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] synonyms=' . round( ( microtime( true ) - $qt_syn_start ) * 1000 ) . 'ms' ); }

        if ( $qt_debug ) {
          $content_count = isset( $payload['content'] ) && is_array( $payload['content'] ) ? count( $payload['content'] ) : 0;
          $all_count = isset( $payload['all'] ) && is_array( $payload['all'] ) ? count( $payload['all'] ) : 0;
          fw_si_plugin_diagnostic_log( '[FW_SI_QT] total_search=' . round( ( microtime( true ) - $qt_start ) * 1000 ) . 'ms results_all=' . $all_count . ' results_content=' . $content_count );
        }

        // Search Embeds: filter payload when form used [searchus_search scope="…"] / ?fw_scope=
        if ( $scope_embed && function_exists( 'fw_si_apply_search_embed_scope' ) ) {
          $payload = fw_si_apply_search_embed_scope( $payload, $scope_embed );
        }

        // Results All: float full color/size matches (parity with Predictive All). Live preview sorts its own slice.
        if ( empty( $options['live_preview'] ) && function_exists( 'fw_si_serp_promote_attr_matched_in_all' ) ) {
          $attr_q = $keyword_query;
          $sk     = (string) ( $payload['spell_kind'] ?? '' );
          $ss     = isset( $payload['spell_suggestion'] ) && is_string( $payload['spell_suggestion'] ) ? trim( $payload['spell_suggestion'] ) : '';
          if ( in_array( $sk, [ 'spelling', 'partial' ], true ) && $ss !== '' ) {
            $attr_q = $ss;
          }
          $payload = fw_si_serp_promote_attr_matched_in_all( $payload, $attr_q );
        }

        return $payload;
      }
    }
    return fw_si_empty_payload();
  }

  return fw_si_empty_payload();
}

/**
 * Empty All tab, but another tab has results (e.g. only images matched and images are not shown in All):
 * "No pages found. See N images" linking to that tab. Empty string when no other tab has results.
 *
 * @param array  $payload        Search payload.
 * @param array  $tab_visibility Tab id => visible.
 * @param string $search_query   Query.
 * @param string $form_action    Results page URL.
 * @param string $scope_id       Search Embed scope id, if any.
 * @return string HTML (a link) for the no-results line.
 */
function fw_si_serp_all_tab_fallback_html( array $payload, array $tab_visibility, string $search_query, string $form_action, string $scope_id = '' ): string {
  foreach ( [ 'images', 'videos', 'documents', 'audio', 'products' ] as $tab ) {
    $n = isset( $payload[ $tab ] ) && is_array( $payload[ $tab ] ) ? count( $payload[ $tab ] ) : 0;
    if ( $n < 1 || empty( $tab_visibility[ $tab ] ) ) {
      continue;
    }
    switch ( $tab ) {
      case 'images':
        /* translators: %d: number of image results */
        $see = sprintf( _n( 'See %d image', 'See %d images', $n, 'searchus' ), $n );
        break;
      case 'videos':
        /* translators: %d: number of video results */
        $see = sprintf( _n( 'See %d video', 'See %d videos', $n, 'searchus' ), $n );
        break;
      case 'documents':
        /* translators: %d: number of document results */
        $see = sprintf( _n( 'See %d document', 'See %d documents', $n, 'searchus' ), $n );
        break;
      case 'audio':
        /* translators: %d: number of audio results */
        $see = sprintf( _n( 'See %d audio file', 'See %d audio files', $n, 'searchus' ), $n );
        break;
      default:
        /* translators: %d: number of product results */
        $see = sprintf( _n( 'See %d product', 'See %d products', $n, 'searchus' ), $n );
    }
    $args = [ 's' => $search_query, 'view' => $tab ];
    if ( $scope_id !== '' ) {
      $args['fw_scope'] = $scope_id;
    }
    return esc_html__( 'No pages found.', 'searchus' ) . ' <a href="' . esc_url( add_query_arg( $args, $form_action ) ) . '">' . esc_html( $see ) . '</a>';
  }
  return '';
}

function fw_si_serp_api0_link_kses(): array {
  return [
    'div' => [
      'class' => true,
      'style' => true,
    ],
    'a'   => [
      'href'          => true,
      'target'        => true,
      'style'         => true,
      'rel'           => true,
      'data-nolinker' => true,
    ],
  ];
}

function fw_si_serp_api0_wrap_below(): string {
  return '';
}

function fw_si_serp_api0_wrap_under(): string {
  return '';
}

function fw_si_serp_api0_slots_from_payload( $payload ): array {
  $below = '';
  $under = '';
  if ( is_array( $payload ) ) {
    $kb = FW_SI_Q_ATTRIB_BELOW_RESULTS;
    $ku = FW_SI_Q_ATTRIB_UNDER_SEARCH;
    $kl = FW_SI_Q_ATTRIB_LEGACY;
    $kp = FW_SI_Q_ATTRIB_PLACEMENT;
    $below = isset( $payload[ $kb ] ) ? trim( (string) $payload[ $kb ] ) : '';
    $under = isset( $payload[ $ku ] ) ? trim( (string) $payload[ $ku ] ) : '';
    if ( $below === '' && $under === '' ) {
      $legacy = isset( $payload[ $kl ] ) ? trim( (string) $payload[ $kl ] ) : '';
      if ( $legacy !== '' ) {
        $place = isset( $payload[ $kp ] ) ? (string) $payload[ $kp ] : '';
        if ( $place === 'prominent_under_search' ) {
          $under = $legacy;
        } else {
          $below = $legacy;
        }
      }
    }
  }
  return [
    'below' => $below,
    'under' => $under,
  ];
}

function fw_si_serp_api0_slots_from_usage( $usage ): array {
  if ( ! is_array( $usage ) ) {
    return [
      'below' => '',
      'under' => '',
    ];
  }
  $kb = FW_SI_Q_ATTRIB_BELOW_RESULTS;
  $ku = FW_SI_Q_ATTRIB_UNDER_SEARCH;
  $kl = FW_SI_Q_ATTRIB_LEGACY;
  $kp = FW_SI_Q_ATTRIB_PLACEMENT;
  $below = isset( $usage[ $kb ] ) ? trim( (string) $usage[ $kb ] ) : '';
  $under = isset( $usage[ $ku ] ) ? trim( (string) $usage[ $ku ] ) : '';
  if ( $below === '' && $under === '' ) {
    $legacy = isset( $usage[ $kl ] ) ? trim( (string) $usage[ $kl ] ) : '';
    if ( $legacy !== '' ) {
      $place = isset( $usage[ $kp ] ) ? (string) $usage[ $kp ] : '';
      if ( $place === 'prominent_under_search' ) {
        $under = $legacy;
      } else {
        $below = $legacy;
      }
    }
  }
  return [
    'below' => $below,
    'under' => $under,
  ];
}

/**
 * Attribution box from the service: <div class="fw…" style="…">link</div>. The service picks a new random
 * class on every response and sets the box style inline, so the plugin holds no fixed name a rule could target.
 *
 * @return string Box class, or '' when the HTML is not a service box (attribution saved before 3.1.3: link only).
 */
function fw_si_serp_api0_box_class( string $html ): string {
  return preg_match( '/^<div class="(fw[0-9a-f]{6,32})"/', $html, $m ) ? $m[1] : '';
}

/**
 * Print one attribution box and remember it, so the footer guard watches exactly what this page printed.
 *
 * @param string $slot       'below' (under the results) or 'under' (prominent, right under the search box).
 * @param bool   $under_form Below slot printed right under the search box (no search yet): clears a one-row live suggestion list.
 */
function fw_si_serp_api0_emit_box( string $slot, string $html, bool $under_form = false ): void {
  $html = trim( wp_kses( $html, fw_si_serp_api0_link_kses() ) );
  if ( $html === '' ) {
    return;
  }
  $class = fw_si_serp_api0_box_class( $html );
  if ( $class === '' ) {
    // Saved before the service sent boxes; replaced by the next API response.
    $class = 'fw-si-a0-' . $slot;
    $size  = $slot === 'under' ? 'font-size:15px;font-weight:700;margin:0.75em auto 1.25em' : 'font-size:12px;margin:2em auto 1em';
    $html  = '<div class="' . $class . '" style="display:block;text-align:center;max-width:800px;' . $size . '">' . $html . '</div>';
  }
  $GLOBALS['fw_si_serp_api0_printed'][ $slot ] = [
    'html' => $html,
    'cls'  => $class,
  ];
  if ( $under_form ) {
    echo '<div aria-hidden="true" style="height:36px"></div>';
  }
  echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- passed wp_kses above.
}

function fw_si_serp_api0_emit_below( string $html, bool $under_form = false ): void {
  if ( $html === '' ) {
    return;
  }
  fw_si_serp_api0_emit_box( 'below', $html, $under_form );
}

function fw_si_serp_api0_emit_under( string $html ): void {
  if ( $html === '' ) {
    return;
  }
  fw_si_serp_api0_emit_box( 'under', $html );
}

function fw_si_empty_payload(): array {
  return [
    'all'               => [],
    'content'           => [],
    'media'             => [],
    'images'            => [],
    'videos'            => [],
    'documents'         => [],
    'audio'             => [],
    'products'          => [],
    FW_SI_Q_ATTRIB_LEGACY        => '',
    FW_SI_Q_ATTRIB_BELOW_RESULTS => '',
    FW_SI_Q_ATTRIB_UNDER_SEARCH  => '',
    'excerpts'          => [],
    'titles'            => [],
    'urls'              => [],
    'media_variants'    => [],
    'favicons'          => [],
    'result_meta'       => [],
    'hero_images'       => [],
    'result_count'      => 0,
    'tab_visibility'    => [
      'all'       => true,
      'images'    => false,
      'media'     => false,
      'videos'    => false,
      'documents' => false,
      'audio'     => false,
      'products'  => false,
    ],
    'synonym_match'     => null,
    'spell_suggestion'  => null,
  ];
}

/**
 * Load the posts for a page of results, with their meta, terms and featured images, in a few queries
 * instead of several per result.
 *
 * @param array $ids Result IDs (int or "media:attachment:123"); others are skipped.
 */
function fw_si_prime_result_post_caches( array $ids ): void {
  if ( ! function_exists( '_prime_post_caches' ) || ! function_exists( 'fw_si_resolve_post_id' ) ) {
    return;
  }
  $post_ids = [];
  foreach ( $ids as $rid ) {
    $pid = ( is_int( $rid ) || is_string( $rid ) ) ? fw_si_resolve_post_id( $rid ) : null;
    if ( $pid !== null && $pid > 0 ) {
      $post_ids[ $pid ] = $pid;
    }
  }
  if ( ! $post_ids ) {
    return;
  }
  _prime_post_caches( array_values( $post_ids ), true, true );
  $thumbs = [];
  foreach ( $post_ids as $pid ) {
    $thumb = (int) get_post_meta( $pid, '_thumbnail_id', true );
    if ( $thumb > 0 ) {
      $thumbs[ $thumb ] = $thumb;
    }
  }
  if ( $thumbs ) {
    _prime_post_caches( array_values( $thumbs ), false, true );
  }
}

/**
 * Convert payload IDs to WP_Post array for the_posts filter.
 *
 * @param array $ids Array of IDs (int or "media:attachment:123").
 * @return array Array of WP_Post.
 */
function fw_si_payload_ids_to_posts( array $ids ): array {
  fw_si_prime_result_post_caches( $ids );
  $posts = [];
  foreach ( $ids as $pid ) {
    $post_id = fw_si_resolve_post_id( $pid );
    if ( $post_id === null ) {
      continue;
    }
    $post = get_post( $post_id );
    if ( $post instanceof WP_Post ) {
      $posts[] = $post;
    }
  }
  return $posts;
}
