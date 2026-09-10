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

    // Which post types are indexed
    'index_post_types' => ['page', 'post'],

    // Vertical display order (left → right OR top → bottom)
    'vertical_order' => [
      'content',
      'media',
      'product',
      'other',
    ],

    // Show images (and other media) in the All tab. When false, All shows content + products only.
    'allow_images_in_all' => true,

    // SERP display
    'serp_group_results' => false, // Group by vertical (content, media, product); when false, flat list (default off)

    // Max results per type (SERP > Layout > Results Grouping). 0 = Unlimited. Single source for query + payload.
    'serp_result_caps' => [
      'pages'    => 10,
      'posts'    => 10,
      'products' => 8,
      'image'    => 6,
      'pdf'      => 6,
      'document' => 6,
      'video'    => 6,
      'audio'    => 6,
      'embed'    => 6,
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
    // Analytics option names (match analytics-schema.php constants)
    'fw_si_analytics_enabled'         => false,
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
    $v = isset( $raw[ $k ] ) ? (int) $raw[ $k ] : ( ( $defaults['serp_result_caps'][ $k ] ?? 10 ) );
    $caps[ $k ] = in_array( $v, $allowed, true ) ? $v : 10;
  }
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