<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Display scale for score values (scoring runs on the search service).
 */
if ( ! defined( 'FW_SI_DISPLAY_SCALE' ) ) {
  define( 'FW_SI_DISPLAY_SCALE', 1000 );
}

/**
 * Central config defaults
 * (pure data only)
 */
function fw_si_config_defaults() {
  return [

    // Which post types are indexed (include products so WooCommerce stores index them without a first save).
    'index_post_types' => ['page', 'post', 'product'],

    // Vertical display order (left → right OR top → bottom)
    'vertical_order' => [
      'content',
      'media',
      'product',
      'other',
    ],

    // SERP > Layout > All Tab Results: which types the All tab (and Smart 404) shows, and how.
    // mode: score = one list mixed by relevance; group = one block per type in `order`.
    // order: every type, saved even in score mode; show: the checked types.
    'serp_all' => [
      'mode'  => 'score',
      'order' => [ 'pages', 'posts', 'products', 'image', 'pdf', 'document', 'video', 'audio' ],
      'show'  => [ 'pages', 'posts', 'products' ],
    ],

    // Max per type in the All tab (rows of All Tab Results). 0 = Unlimited. Other tabs are never limited.
    // `embed` follows `video` (video embeds share the Videos row).
    'serp_result_caps' => [
      'pages'    => 0,
      'posts'    => 0,
      'products' => 0,
      'image'    => 0,
      'pdf'      => 0,
      'document' => 0,
      'video'    => 0,
      'audio'    => 0,
      'embed'    => 0,
    ],

    // Query-time boosts (ensure correct page wins when scores are close)
    'primary_intent_query_boost' => 1.5,  // When page primary_token matches query intent
    'url_segment_query_boost'    => 1.5,   // When query token matches last URL path segment
    'multi_token_match_boost'    => 1.2,   // When multiple query tokens match the page

    // Product-only (variant attrs: color/size/etc.). Content/media searches ignore these.
    'commerce_variant_ranking'   => true,
    'commerce_coverage_exponent' => 1.75,
    'commerce_type_miss_mode'    => 'penalize', // penalize | hide | off
    'commerce_type_miss_penalty' => 0.05,

    // Media type score multipliers (query-time; demotes images vs content; PDFs rank with content)
    'media_type_multipliers' => [
      'image'    => 0.2,
      'pdf'      => 1.0,
      'document' => 1.0,
      'video'    => 0.5,
      'audio'    => 0.5,
      'embed'    => 0.25,
    ],

    // Ranking weights (used when building config from fw_si_rank_* options)
    'title_weight'     => 5,
    'h1_weight'        => 4,
    'h2_weight'        => 2,
    'h3plus_weight'    => 1,
    'body_weight'      => 0.5,
    'emphasis_weight'  => 1,

    // Ranking multipliers
    'blog_multiplier'     => 0.4,
    'page_multiplier'     => 1,
    'product_multiplier'  => 1,
    'homepage_boost'      => 0.7,
    'url_depth_enabled'   => true,

    // Intent
    'intent_match_floor'    => 0.7,
    'intent_expansion_mode'  => 'balanced',
    'intent_fallback_mode'   => 'penalize',

    // SERP layout (not in sanitize fallback elsewhere)
    'serp_text_direction'  => 'auto',
    'serp_display_mode'   => 'list',
    'serp_excerpt_length' => 'medium',
    'serp_fallback_text'  => '',
    'serp_pagination_mode' => 'regular',
    'serp_per_page_list'   => 10,
    'serp_per_page_tile'   => 6,
    // SERP bg: solid paint by default; true = transparent so theme background shows through.
    'serp_theme_bg_transparent' => false,
    // SERP frame: full | auto (match site chrome) | custom (px|%).
    'serp_frame_width_mode' => 'full',
    'serp_frame_width'      => 0,
    'serp_frame_width_unit' => 'px',
    // WooCommerce Buy Now on product result cards (Ecommerce → WooCommerce).
    'serp_wc_buy_now_destination' => 'checkout',

    // Body tags (comma-separated in UI; stored as array)
    'body_tags' => [ 'p', 'div', 'span', 'li' ],

    // Search service language for indexing/query (server offers choices via GET /v1/search-locales).
    'search_content_locale' => 'en',

  ];
}

/**
 * Defaults for standalone options (not in fw_si_config).
 * Keys must match option names used in get_option() / register_setting.
 */
function fw_si_standalone_option_defaults() {
  $def = fw_si_config_defaults();
  return [
    'fw_si_sitemap_url'            => '/sitemap.xml',
    'fw_si_exclude_urls_raw'       => '/',
    'fw_si_exclude_classes'        => '',
    'fw_si_exclude_ids'            => '',
    'fw_si_stop_words_raw'        => ( defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ? FW_SI_DEFAULT_STOP_WORDS : '' ),
    'fw_si_enable_media'           => true,
    'fw_si_enabled_media_types'    => [ 'image' ],
    'fw_si_search_result_source'   => 'funnelwon',
    'fw_si_serp_template'          => 'funnelwon',
    'fw_si_smart_404_enabled'      => true,
    // Ranking weights stored as separate options
    'fw_si_rank_title'    => $def['title_weight'],
    'fw_si_rank_body'     => $def['body_weight'],
    'fw_si_rank_media'    => 1,
    'fw_si_rank_h1'       => $def['h1_weight'],
    'fw_si_rank_h2'       => $def['h2_weight'],
    'fw_si_rank_h3plus'   => $def['h3plus_weight'],
    'fw_si_rank_emphasis' => $def['emphasis_weight'],
    // Ship-config dense sync: same defaults as register_setting / runtime (see remote-setup-sync.php)
    'fw_si_multi_user_mode'       => false,
    'fw_si_intent_synonyms_raw'   => '',
    'fw_si_wc_variant_aliases_raw' => '',
    'fw_si_include_logo_icon_placeholder_named_media' => false,
    'fw_si_include_video_closed_captions' => false,
    'fw_si_include_pdf_body'      => true,
    'fw_si_include_document_body' => true,
    'fw_si_media_per_parent_cap'  => 4,
    'fw_si_settings_locked'       => true,
    'fw_si_crawl_enabled'         => true,
    'fw_si_fast_crawl_mode'       => false,
    'fw_si_result_control_pins'    => [ 'rules' => [] ],
    'fw_si_result_control_inserts' => [ 'rows' => [] ],
    'fw_si_search_embeds'          => [],
    'fw_si_term_highlight'         => [
      'results_enabled' => 0,
      'page_enabled'    => 0,
      'match_query'     => 1,
      'match_synonyms'  => 0,
      'color'           => '#FFE58A',
    ],
    // Analytics option names (match analytics-schema.php constants)
    'fw_si_analytics_enabled'         => true,
    'fw_si_analytics_retention_days'  => 90,
    'fw_si_analytics_timezone'        => '',
    'fw_si_analytics_include_smart404' => false,
    'fw_si_smart404_analytics_enabled' => false,
  ];
}

/**
 * Return the default value for a setting (for UI display and reset).
 * $key: option name (e.g. 'fw_si_rank_title') or fw_si_config key (e.g. 'blog_multiplier').
 * For config keys, returns the value from fw_si_config_defaults(). For standalone options, uses fw_si_standalone_option_defaults().
 */
function fw_si_get_setting_default( $key ) {
  $config_def = fw_si_config_defaults();
  if ( isset( $config_def[ $key ] ) ) {
    return $config_def[ $key ];
  }
  $standalone = fw_si_standalone_option_defaults();
  if ( isset( $standalone[ $key ] ) ) {
    return $standalone[ $key ];
  }
  return null;
}

/**
 * Central config accessor
 * Safe defaults ensure zero behavior change
 */
function fw_si_config( string $key, $default = null ) {
  $defaults = fw_si_config_defaults();
  $opts = get_option( 'fw_si_config', [] );

  return $opts[$key] ?? $defaults[$key] ?? $default;
}

/** Value used for "Unlimited" in result-cap math (single source for query + payload). */
define( 'FW_SI_CAP_UNLIMITED', 999999 );

/**
 * SERP result caps: single source for query-engine and search-results.
 * Reads serp_result_caps (pages, posts, products, image, pdf, document, video, audio, embed).
 * Each value 0 = Unlimited (treated as FW_SI_CAP_UNLIMITED in sums).
 *
 * @return array{ caps: array, content_cap: int, media_cap: int, product_cap: int, flat_cap: int }
 */
function fw_si_get_serp_result_caps(): array {
  $defaults = fw_si_config_defaults();
  $raw     = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_result_caps', $defaults['serp_result_caps'] ?? [] ) : ( $defaults['serp_result_caps'] ?? [] );
  $keys    = [ 'pages', 'posts', 'products', 'image', 'pdf', 'document', 'video', 'audio', 'embed' ];
  $allowed = [ 0, 1, 2, 4, 6, 10 ];
  $caps    = [];
  foreach ( $keys as $k ) {
    $v = isset( $raw[ $k ] ) ? (int) $raw[ $k ] : ( ( $defaults['serp_result_caps'][ $k ] ?? 0 ) );
    $caps[ $k ] = in_array( $v, $allowed, true ) ? $v : 0;
  }
  // Video embeds share the Videos row.
  $caps['embed'] = $caps['video'];
  $eff = function ( $n ) {
    return $n === 0 ? FW_SI_CAP_UNLIMITED : $n;
  };
  $cap = function ( $sum ) {
    return (int) min( $sum, FW_SI_CAP_UNLIMITED );
  };
  $content_cap = $cap( $eff( $caps['pages'] ) + $eff( $caps['posts'] ) );
  $media_cap   = $cap(
    $eff( $caps['image'] ) + $eff( $caps['pdf'] ) + $eff( $caps['document'] ) +
    $eff( $caps['video'] ) + $eff( $caps['audio'] ) + $eff( $caps['embed'] )
  );
  $product_cap = $cap( $eff( $caps['products'] ) );
  $flat_cap    = $cap(
    $eff( $caps['pages'] ) + $eff( $caps['posts'] ) + $eff( $caps['products'] ) +
    $eff( $caps['image'] ) + $eff( $caps['pdf'] ) + $eff( $caps['document'] ) +
    $eff( $caps['video'] ) + $eff( $caps['audio'] ) + $eff( $caps['embed'] )
  );
  return [
    'caps'        => $caps,
    'content_cap' => $content_cap,
    'media_cap'   => $media_cap,
    'product_cap' => $product_cap,
    'flat_cap'    => $flat_cap,
  ];
}

/* =========================================================
   ALL TAB RESULTS (SERP > Layout; Predictive Search can override)
========================================================= */

/**
 * Type rows of the All tab panel, in their default order.
 *
 * @return string[]
 */
function fw_si_all_tab_types(): array {
  return [ 'pages', 'posts', 'products', 'image', 'pdf', 'document', 'video', 'audio' ];
}

/**
 * Normalize a saved/posted All tab panel: mode, full order, checked types.
 *
 * @param mixed $raw Saved or posted array.
 * @return array{mode:string,order:string[],show:string[]}
 */
function fw_si_all_tab_clean( $raw ): array {
  $def   = fw_si_config_defaults()['serp_all'];
  $types = fw_si_all_tab_types();
  $raw   = is_array( $raw ) ? $raw : [];

  $mode = isset( $raw['mode'] ) ? sanitize_key( (string) $raw['mode'] ) : $def['mode'];
  $mode = in_array( $mode, [ 'score', 'group' ], true ) ? $mode : $def['mode'];

  $order = [];
  $raw_order = isset( $raw['order'] ) && is_array( $raw['order'] ) ? $raw['order'] : $def['order'];
  foreach ( $raw_order as $t ) {
    $t = sanitize_key( (string) $t );
    if ( in_array( $t, $types, true ) && ! in_array( $t, $order, true ) ) {
      $order[] = $t;
    }
  }
  // Types missing from a saved order keep their default place at the end.
  foreach ( $types as $t ) {
    if ( ! in_array( $t, $order, true ) ) {
      $order[] = $t;
    }
  }

  $show = [];
  $raw_show = isset( $raw['show'] ) && is_array( $raw['show'] ) ? $raw['show'] : ( array_key_exists( 'show', $raw ) ? [] : $def['show'] );
  foreach ( $raw_show as $t ) {
    $t = sanitize_key( (string) $t );
    if ( in_array( $t, $types, true ) && ! in_array( $t, $show, true ) ) {
      $show[] = $t;
    }
  }

  return [
    'mode'  => $mode,
    'order' => $order,
    'show'  => $show,
  ];
}

/**
 * Normalize per-type All tab maximums. 0 = Unlimited; allowed 1, 2, 4, 6, 10.
 *
 * @param mixed $raw Saved or posted caps.
 * @return array<string,int> Includes `embed` (same as `video`).
 */
function fw_si_all_tab_caps_clean( $raw ): array {
  $raw     = is_array( $raw ) ? $raw : [];
  $allowed = [ 0, 1, 2, 4, 6, 10 ];
  $out     = [];
  foreach ( fw_si_all_tab_types() as $t ) {
    $v         = isset( $raw[ $t ] ) ? (int) $raw[ $t ] : 0;
    $out[ $t ] = in_array( $v, $allowed, true ) ? $v : 0;
  }
  $out['embed'] = $out['video'];
  return $out;
}

/**
 * Whether Predictive Search uses its own All tab panel instead of the results page's.
 */
function fw_si_all_tab_live_override_active(): bool {
  if ( ! function_exists( 'fw_si_live_search_settings' ) ) {
    return false;
  }
  $live = fw_si_live_search_settings();
  return empty( $live['all_same'] );
}

/**
 * Effective All tab settings.
 *
 * @param string $context 'serp' (results page, Smart 404, theme search) or 'live' (Predictive Search dropdown).
 * @return array{mode:string,order:string[],show:string[],types:string[],caps:array<string,int>}
 */
function fw_si_get_all_tab_settings( string $context = 'serp' ): array {
  if ( $context === 'live' && fw_si_all_tab_live_override_active() ) {
    $live  = fw_si_live_search_settings();
    $panel = fw_si_all_tab_clean( $live['all'] ?? [] );
    $caps  = fw_si_all_tab_caps_clean( $live['all_caps'] ?? [] );
  } else {
    $panel = fw_si_all_tab_clean( fw_si_config( 'serp_all', fw_si_config_defaults()['serp_all'] ) );
    $caps  = fw_si_get_serp_result_caps()['caps'];
  }
  // Checked types in display order (what the search service receives).
  $panel['types'] = array_values( array_filter( $panel['order'], function ( $t ) use ( $panel ) {
    return in_array( $t, $panel['show'], true );
  } ) );
  $panel['caps'] = $caps;
  return $panel;
}

/**
 * Which All tab types are indexed under Crawl > Inclusion (unindexed rows are greyed out in the panel).
 *
 * @return array<string,bool>
 */
function fw_si_all_tab_indexed_types(): array {
  $post_types = fw_si_config( 'index_post_types', [ 'page', 'post', 'product' ] );
  $post_types = is_array( $post_types ) ? $post_types : [];
  $media_on   = (bool) get_option( 'fw_si_enable_media', true );
  $all_media  = function_exists( 'fw_si_media_types' ) ? fw_si_media_types() : [ 'image', 'pdf', 'document', 'video', 'audio', 'embed' ];
  $media      = get_option( 'fw_si_enabled_media_types', $all_media );
  $media      = is_array( $media ) ? $media : [];
  $out = [
    'pages'    => in_array( 'page', $post_types, true ),
    'posts'    => in_array( 'post', $post_types, true ),
    'products' => in_array( 'product', $post_types, true ) && class_exists( 'WooCommerce' ),
  ];
  foreach ( [ 'image', 'pdf', 'document', 'video', 'audio' ] as $t ) {
    $out[ $t ] = $media_on && ( in_array( $t, $media, true ) || ( $t === 'video' && in_array( 'embed', $media, true ) ) );
  }
  return $out;
}

/**
 * All tab type of each result id in a payload, from the tab lists the service returns.
 * Ids in no list (pins, injections) are left out and always kept.
 *
 * @param array $payload Search payload.
 * @param bool  $split_content Tell pages from posts (one primed post query).
 * @return array<string,string> id => type
 */
function fw_si_all_tab_payload_types( array $payload, bool $split_content ): array {
  $map   = [];
  $lists = [ 'products' => 'products', 'images' => 'image', 'videos' => 'video', 'audio' => 'audio' ];
  foreach ( $lists as $list => $type ) {
    foreach ( ( isset( $payload[ $list ] ) && is_array( $payload[ $list ] ) ? $payload[ $list ] : [] ) as $id ) {
      $map[ (string) $id ] = $type;
    }
  }
  $meta_map = isset( $payload['result_meta'] ) && is_array( $payload['result_meta'] ) ? $payload['result_meta'] : [];
  foreach ( ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) ? $payload['documents'] : [] ) as $id ) {
    $meta = isset( $meta_map[ (string) $id ] ) && is_array( $meta_map[ (string) $id ] ) ? $meta_map[ (string) $id ] : [];
    $mime = strtolower( (string) ( $meta['mime'] ?? '' ) );
    $fmt  = strtolower( (string) ( $meta['format'] ?? '' ) );
    $url  = strtolower( (string) ( $meta['url'] ?? '' ) );
    $is_pdf = $mime === 'application/pdf' || $fmt === 'pdf' || substr( (string) strtok( $url, '?' ), -4 ) === '.pdf';
    $map[ (string) $id ] = $is_pdf ? 'pdf' : 'document';
  }
  $content = isset( $payload['content'] ) && is_array( $payload['content'] ) ? $payload['content'] : [];
  if ( $content === [] ) {
    return $map;
  }
  $all_ids = isset( $payload['all'] ) && is_array( $payload['all'] ) ? array_flip( array_map( 'strval', $payload['all'] ) ) : [];
  if ( ! $split_content ) {
    foreach ( $content as $id ) {
      if ( ! isset( $map[ (string) $id ] ) ) {
        $map[ (string) $id ] = 'posts';
      }
    }
    return $map;
  }
  $post_ids = [];
  foreach ( $content as $id ) {
    if ( isset( $all_ids[ (string) $id ] ) && is_numeric( $id ) && (int) $id > 0 ) {
      $post_ids[] = (int) $id;
    }
  }
  if ( $post_ids !== [] && function_exists( '_prime_post_caches' ) ) {
    _prime_post_caches( $post_ids, false, false );
  }
  foreach ( $content as $id ) {
    if ( isset( $map[ (string) $id ] ) ) {
      continue;
    }
    // Same rule as the service: pages are pages, every other content type counts as a post.
    $map[ (string) $id ] = ( is_numeric( $id ) && get_post_type( (int) $id ) === 'page' ) ? 'pages' : 'posts';
  }
  return $map;
}

/**
 * Apply All tab settings to a payload: keep checked types, limit each type, order by group.
 * The search service does this itself once it supports the panel (it then stamps `all_tab`);
 * this keeps older service versions correct. Same result when run twice. Other tabs are untouched.
 *
 * @param array $payload  Search payload.
 * @param array $settings fw_si_get_all_tab_settings().
 * @return array
 */
function fw_si_apply_all_tab_to_payload( array $payload, array $settings ): array {
  if ( empty( $payload['all'] ) || ! is_array( $payload['all'] ) ) {
    return $payload;
  }
  $stamp = isset( $payload['all_tab'] ) && is_array( $payload['all_tab'] ) ? $payload['all_tab'] : null;
  if ( $stamp && ( $stamp['mode'] ?? '' ) === $settings['mode'] && ( $stamp['types'] ?? null ) === $settings['types'] ) {
    return $payload;
  }
  $types    = $settings['types'];
  $caps     = $settings['caps'];
  $all_shown = count( $types ) === count( fw_si_all_tab_types() );
  $any_cap  = false;
  foreach ( fw_si_all_tab_types() as $t ) {
    if ( ! empty( $caps[ $t ] ) ) {
      $any_cap = true;
      break;
    }
  }
  if ( $all_shown && ! $any_cap && $settings['mode'] === 'score' ) {
    return $payload;
  }
  // Preview payloads hold only the top few All rows, so unticked types can crowd out ticked ones.
  // Each tab's own top rows are added as candidates, then the list is cut back to the preview size.
  $preview_size = 0;
  if ( isset( $payload['live'] ) ) {
    $preview_size = count( $payload['all'] );
    $seen         = array_flip( array_map( 'strval', $payload['all'] ) );
    foreach ( [ 'content', 'products', 'images', 'videos', 'documents', 'audio' ] as $list ) {
      foreach ( ( isset( $payload[ $list ] ) && is_array( $payload[ $list ] ) ? $payload[ $list ] : [] ) as $id ) {
        if ( ! isset( $seen[ (string) $id ] ) ) {
          $seen[ (string) $id ] = true;
          $payload['all'][]     = $id;
        }
      }
    }
  }
  $split = $settings['mode'] === 'group'
    || in_array( 'pages', $types, true ) !== in_array( 'posts', $types, true )
    || ! empty( $caps['pages'] ) || ! empty( $caps['posts'] );
  $map = fw_si_all_tab_payload_types( $payload, $split );
  if ( ! $split ) {
    // Pages and posts are treated alike here; either name stands for both.
    $types = in_array( 'pages', $types, true ) || in_array( 'posts', $types, true )
      ? array_values( array_unique( array_map( function ( $t ) {
        return $t === 'pages' ? 'posts' : $t;
      }, $types ) ) )
      : $types;
  }

  $kept   = [];
  $counts = [];
  $blocks = array_fill_keys( $types, [] );
  $other  = [];
  foreach ( $payload['all'] as $id ) {
    $type = $map[ (string) $id ] ?? '';
    if ( $type === '' ) {
      $other[] = $id;
      $kept[]  = $id;
      continue;
    }
    if ( ! in_array( $type, $types, true ) ) {
      continue;
    }
    $cap = (int) ( $caps[ $type ] ?? 0 );
    $counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
    if ( $cap > 0 && $counts[ $type ] > $cap ) {
      continue;
    }
    $blocks[ $type ][] = $id;
    $kept[]            = $id;
  }
  if ( $settings['mode'] === 'group' ) {
    $kept = $other;
    foreach ( $types as $t ) {
      $kept = array_merge( $kept, $blocks[ $t ] );
    }
  }
  // Preview payloads are already cut to a few rows; their result_count stays the full count.
  if ( $preview_size > 0 ) {
    $kept = array_slice( $kept, 0, $preview_size );
  } elseif ( count( $kept ) !== count( $payload['all'] ) ) {
    $payload['result_count'] = count( $kept );
  }
  $payload['all'] = array_values( $kept );
  return $payload;
}

/**
 * Multi-user mode: takeover detection and cross-tab lock sync when enabled.
 */
function fw_si_is_multi_user_mode_enabled(): bool {
  return (bool) get_option( 'fw_si_multi_user_mode', false );
}
/**
 * Option key: which search results to use (Level 1).
 * Values: 'wp_default' | 'funnelwon'
 */
define( 'FW_SI_OPTION_SEARCH_RESULT_SOURCE', 'fw_si_search_result_source' );

/**
 * Runtime capability helpers
 * (safe to use anywhere)
 */

/**
 * True when user chose "Default WordPress Search Results" — theme template; API still supplies results.
 */
function fw_si_use_wp_default_search(): bool {
  return get_option( FW_SI_OPTION_SEARCH_RESULT_SOURCE, 'funnelwon' ) === 'wp_default';
}

/**
 * True when user chose "FunnelWon Search Results" and "FunnelWon Template" — full SERP page, redirect to /searchus/.
 */
function fw_si_use_funnelwon_serp_template(): bool {
  if ( fw_si_use_wp_default_search() ) {
    return false;
  }
  return get_option( 'fw_si_serp_template', 'funnelwon' ) === 'funnelwon';
}

/**
 * True when using the full FunnelWon SERP template (redirect + our page template).
 * @deprecated Use fw_si_use_funnelwon_serp_template() for redirect/template logic.
 */
function fw_si_is_funnelwon_template() {
  return fw_si_use_funnelwon_serp_template();
}