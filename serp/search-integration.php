<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Localized strings for serp/js/fw-si-media-modal.js. Call immediately after wp_enqueue_script( 'fw-si-media-modal', ... ).
 */
function fw_si_localize_media_modal_script(): void {
	if ( ! wp_script_is( 'fw-si-media-modal', 'enqueued' ) ) {
		return;
	}
	wp_localize_script(
		'fw-si-media-modal',
		'fwSiMediaModalI18n',
		array(
			'confirmOpenDownload' => __( 'This document will open/download now. Continue?', 'searchus' ),
		)
	);
}

/**
 * WordPress search integration (F1.1h).
 *
 * Hooks into ?s=query to use FunnelWon search unless the merchant chose
 * Default WordPress Search Results in settings. Free quota is not enforced
 * by switching the site to core search.
 */

/**
 * Redirect /searchus/?s=* to /?s=* when Site's Theme template is selected.
 *
 * The /searchus/ path is only valid when FunnelWon SERP template is active.
 * This handles old bookmarks or cached URLs gracefully.
 */
add_action( 'template_redirect', function (): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}

	// Only redirect when NOT using FunnelWon SERP template
	if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template() ) {
		return;
	}

	// Check if we're on the FunnelWon search page path with an s= parameter
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path = strtok( $request_uri, '?' );
	$path = rtrim( $path, '/' );

	$search_slug = get_option( 'fw_si_search_page_slug', 'searchus' );
	if ( $path !== '/' . $search_slug ) {
		return;
	}

	// Has s= parameter? Redirect to standard WordPress search URL
	$s = sanitize_text_field( fw_si_public_query_string( 's', '' ) );
	if ( $s !== '' ) {
		$redirect_url = home_url( '/?s=' . rawurlencode( $s ) );
		wp_safe_redirect( $redirect_url, 301 );
		exit;
	}
}, 1 );

/**
 * Flatten grouped/flat results to ordered post IDs for the_posts.
 */
function fw_si_results_to_post_ids( array $results ): array {
  $ids = [];
  $vertical_order = function_exists( 'fw_si_config' )
    ? ( fw_si_config( 'vertical_order', [] ) ?: [ 'content', 'media', 'product', 'other' ] )
    : [ 'content', 'media', 'product', 'other' ];

  if ( isset( $results['all'] ) ) {
    foreach ( $results['all'] as $pid => $_ ) {
      $ids[] = $pid;
    }
  } else {
    foreach ( $vertical_order as $v ) {
      if ( empty( $results[ $v ] ) || ! is_array( $results[ $v ] ) ) {
        continue;
      }
      foreach ( $results[ $v ] as $pid => $_ ) {
        $ids[] = $pid;
      }
    }
  }

  return $ids;
}

/**
 * Get favicon URL for a result (per-host). Same domain: site icon. External: Google favicon API.
 *
 * @param string $url Result permalink.
 * @return string|null Favicon URL or null if none.
 */
function fw_si_serp_favicon_url( string $url ): ?string {
  $site_host_raw   = wp_parse_url( home_url(), PHP_URL_HOST );
  $result_host_raw = wp_parse_url( $url, PHP_URL_HOST );
  $site_host       = is_string( $site_host_raw ) ? $site_host_raw : '';
  $result_host     = is_string( $result_host_raw ) ? $result_host_raw : '';
  if ( $site_host && $result_host && strtolower( $site_host ) === strtolower( $result_host ) ) {
    return get_site_icon_url( 32 ) ?: null;
  }
  if ( $result_host ) {
    return 'https://www.google.com/s2/favicons?domain=' . rawurlencode( $result_host ) . '&sz=32';
  }
  return null;
}

/**
 * Resolve result ID to attachment ID (for media).
 */
function fw_si_resolve_post_id( $pid ): ?int {
  if ( is_numeric( $pid ) ) {
    return (int) $pid;
  }
  if ( is_string( $pid ) && str_starts_with( $pid, 'media:attachment:' ) ) {
    return (int) str_replace( 'media:attachment:', '', $pid );
  }
  return null;
}

/**
 * Convert FunnelWon results to WP_Post array for the_posts filter.
 */
function fw_si_results_to_posts( array $results ): array {
  $ids = fw_si_results_to_post_ids( $results );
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

/* =========================================================
   HOOKS
========================================================= */

/**
 * Body class on FunnelWon SERP so themes can show logo (e.g. when they hide it for .search).
 */
add_filter( 'body_class', function ( $classes ) {
  if ( ! is_search() ) {
    return $classes;
  }
  if ( function_exists( 'fw_si_is_funnelwon_template' ) && fw_si_is_funnelwon_template() ) {
    $classes[] = 'fw-si-serp';
  }
  return $classes;
}, 10 );

/**
 * True when we should load SERP front-end assets (CSS/JS) and analytics click script.
 * FunnelWon Search page is often a Page template: is_search() may be false while ?s= is present.
 */
function fw_si_should_enqueue_serp_frontend_assets(): bool {
  if ( is_search() || is_404() ) {
    return true;
  }
  if ( ! empty( $GLOBALS['fw_si_serving_404_recovery'] ) ) {
    return true;
  }
  if ( function_exists( 'fw_si_is_request_on_search_page_path' ) && fw_si_is_request_on_search_page_path() ) {
    return true;
  }
  return false;
}

/**
 * Enqueue SERP layout helper: grows .fw-si-serp-main when document is shorter than viewport (no CSS guessing).
 */
function fw_si_enqueue_serp_layout_script(): void {
  if ( ! apply_filters( 'fw_si_serp_layout_fill_viewport', true ) ) {
    return;
  }
  $path = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-serp-layout.js';
  if ( ! file_exists( $path ) ) {
    return;
  }
  wp_enqueue_script(
    'fw-si-serp-layout',
    plugin_dir_url( __FILE__ ) . 'js/fw-si-serp-layout.js',
    [],
    filemtime( $path ),
    true
  );
}

/**
 * Variable product color/size pickers + variation Buy Now on SERP cards.
 */
function fw_si_enqueue_serp_variable_product_script(): void {
  $path = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-serp-variable-product.js';
  if ( ! file_exists( $path ) ) {
    return;
  }
  wp_enqueue_script(
    'fw-si-serp-variable-product',
    plugin_dir_url( __FILE__ ) . 'js/fw-si-serp-variable-product.js',
    [],
    filemtime( $path ),
    true
  );
}

/**
 * SERP front-end stylesheet when FunnelWon results are active.
 */
add_action( 'wp_enqueue_scripts', function () {
  if ( ! fw_si_should_enqueue_serp_frontend_assets() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  $css_path = FW_SI_PLUGIN_DIR . '/serp/css/fw-si-serp.css';
  if ( ! file_exists( $css_path ) ) {
    return;
  }
  wp_enqueue_style(
    'fw-si-serp',
    plugin_dir_url( __FILE__ ) . 'css/fw-si-serp.css',
    [],
    filemtime( $css_path )
  );

  $js_path = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-excerpt-clamp.js';
  if ( file_exists( $js_path ) ) {
    wp_enqueue_script(
      'fw-si-excerpt-clamp',
      plugin_dir_url( __FILE__ ) . 'js/fw-si-excerpt-clamp.js',
      [],
      filemtime( $js_path ),
      true
    );
  }

  $search_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-serp-search.js';
  if ( file_exists( $search_js ) ) {
    wp_enqueue_script(
      'fw-si-serp-search',
      plugin_dir_url( __FILE__ ) . 'js/fw-si-serp-search.js',
      [],
      filemtime( $search_js ),
      true
    );
  }

  $media_modal_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-media-modal.js';
  if ( file_exists( $media_modal_js ) ) {
    wp_enqueue_script(
      'fw-si-media-modal',
      plugin_dir_url( __FILE__ ) . 'js/fw-si-media-modal.js',
      [],
      filemtime( $media_modal_js ),
      true
    );
    fw_si_localize_media_modal_script();
  }

  fw_si_enqueue_serp_layout_script();
  if ( function_exists( 'fw_si_enqueue_serp_variable_product_script' ) ) {
    fw_si_enqueue_serp_variable_product_script();
  }
  $facets_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-product-facets.js';
  if ( file_exists( $facets_js ) ) {
    wp_enqueue_script(
      'fw-si-product-facets',
      plugin_dir_url( __FILE__ ) . 'js/fw-si-product-facets.js',
      [],
      filemtime( $facets_js ),
      true
    );
  }
}, 50 );

/**
 * Analytics result-click tracking: enqueue wherever the FunnelWon SERP block runs (not only core is_search()).
 */
add_action( 'wp_enqueue_scripts', function () {
  if ( ! fw_si_should_enqueue_serp_frontend_assets() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  $analytics_click_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-analytics-click.js';
  if ( ! file_exists( $analytics_click_js ) ) {
    return;
  }
  wp_enqueue_script(
    'fw-si-analytics-click',
    plugin_dir_url( __FILE__ ) . 'js/fw-si-analytics-click.js',
    [],
    filemtime( $analytics_click_js ),
    true
  );
  wp_localize_script( 'fw-si-analytics-click', 'fw_si_analytics_click', [
    'url'   => admin_url( 'admin-ajax.php' ),
    'nonce' => wp_create_nonce( 'fw_si_analytics_click' ),
  ] );
}, 11 );

/**
 * True when the current request path is our FW-Search page (used to avoid forcing 404 on that page).
 */
function fw_si_is_request_on_search_page_path(): bool {
  if ( ! function_exists( 'fw_si_use_funnelwon_serp_template' ) || ! fw_si_use_funnelwon_serp_template() ) {
    return false;
  }
  $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
  $path = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
  if ( $path === '' ) {
    $path = '/';
  }
  $path = rtrim( $path, '/' ) ?: '/';
  if ( function_exists( 'fw_si_get_search_page_url' ) ) {
    $url = fw_si_get_search_page_url();
    if ( $url === '' ) {
      return false;
    }
    $search_page_path_raw = wp_parse_url( $url, PHP_URL_PATH );
    $search_page_path     = is_string( $search_page_path_raw ) ? $search_page_path_raw : '';
  } else {
    $search_page_path = '/' . get_option( 'fw_si_search_page_slug', 'searchus' );
  }
  if ( $search_page_path === '' ) {
    $search_page_path = '/' . get_option( 'fw_si_search_page_slug', 'searchus' );
  }
  $search_page_path = rtrim( $search_page_path, '/' ) ?: '/';
  return ( $path === $search_page_path || strpos( $path . '/', $search_page_path . '/' ) === 0 );
}

/**
 * pre_get_posts: When using FunnelWon search (not WP default), short-circuit
 * WP's default search to avoid double work. We'll replace in the_posts.
 * Do NOT short-circuit when the request is for our FW-Search page path: then the main query
 * must remain the page query so is_page() stays true and Rank Math / themes don't treat it as 404.
 */
add_action( 'pre_get_posts', function ( WP_Query $query ) {
  if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return; // User chose Default WordPress Search Results — let WP run normally
  }
  if ( ! get_option( 'fw_si_crawl_enabled', true ) ) {
    return;
  }
  // On our Search page (/searchus/?s=...): keep main query as the page so we don't trigger 404 (e.g. Rank Math redirect).
  if ( fw_si_is_request_on_search_page_path() ) {
    return;
  }

  // Short-circuit: return empty so WP doesn't run expensive search.
  // We'll replace in the_posts.
  $query->set( 'post__in', [ 0 ] );
}, 5 );

/**
 * the_posts: Replace with FunnelWon results when not WP default.
 */
add_filter( 'the_posts', function ( array $posts, WP_Query $query ): array {
  if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
    return $posts;
  }
  if ( function_exists( 'fw_si_is_license_activated' ) && ! fw_si_is_license_activated() ) {
    return $posts; // 5.5b: Unactivated — do not serve FunnelWon results
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return $posts; // User chose Default WordPress Search Results
  }
  if ( ! get_option( 'fw_si_crawl_enabled', true ) ) {
    return $posts;
  }

  $search_query = get_search_query();
  if ( $search_query === '' ) {
    return $posts;
  }

  $apply_rc = function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template();
  // fw_si_redirect_search_to_page() sends this request to the Search page, which runs (and bills) the search.
  // Searching here as well would bill the visitor twice for one search.
  if ( $apply_rc && ! fw_si_is_request_on_search_page_path()
    && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
    && ! ( function_exists( 'is_customize_preview' ) && is_customize_preview() )
    && function_exists( 'fw_si_get_search_page_id' ) && fw_si_get_search_page_id() > 0 ) {
    return $posts;
  }
  $payload  = fw_si_get_search_results(
    $search_query,
    [
      'apply_result_control' => $apply_rc,
      'context'              => $apply_rc ? 'funnelwon_serp' : 'theme_search',
    ]
  );
  $view    = fw_si_get_serp_view();
  $slice   = isset( $payload[ $view ] ) ? $payload[ $view ] : ( $payload['all'] ?? [] );

  $GLOBALS['fw_si_search_payload']           = $payload;
  $GLOBALS['fw_si_search_payload_query_key'] = $search_query;

  $is_junk = function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $search_query );
  $usage_counted = is_array( $payload ) && ! empty( $payload['_fw_usage_counted'] );
  // Continued from live search: the API counted the session already, but this is still the visitor's search.
  if ( ! $usage_counted && is_array( $payload ) && function_exists( 'fw_si_live_claim_serp_session' ) ) {
    $usage_counted = fw_si_live_claim_serp_session( $search_query );
  }
  if ( ! $is_junk && $usage_counted && function_exists( 'fw_si_analytics_record_search' ) ) {
    $total_returned = is_array( $payload['all'] ?? null ) ? count( $payload['all'] ) : 0;
    if ( function_exists( 'fw_si_analytics_debug_log' ) && fw_si_analytics_debug_log() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] the_posts calling record_search query=' . substr( $search_query, 0, 80 ) . ' total_returned=' . $total_returned );
    }
    fw_si_analytics_record_search( $search_query, 'search', $total_returned, '', true );
  }

  if ( empty( $slice ) ) {
    return [];
  }

  $funnelwon_posts = fw_si_payload_ids_to_posts( $slice );
  return $funnelwon_posts;
}, 10, 2 );

/**
 * template_include: Force our Search page template when URL is /searchus/?s=... even if
 * the main query was forced to 404 (e.g. by Rank Math). Only when user chose "FunnelWon Template".
 * Guard: never run in admin/ajax/REST.
 */
add_filter( 'template_include', function ( string $template ): string {
  if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
    return $template;
  }
  if ( fw_si_public_query_string( 's', '' ) === '' ) {
    return $template;
  }
  if ( function_exists( 'fw_si_is_license_activated' ) && ! fw_si_is_license_activated() ) {
    return $template; // 5.5b: Unactivated — do not serve FunnelWon SERP template
  }
  if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) {
    return $template;
  }
  $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
  $path        = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
  if ( $path === '' ) {
    $path = '/';
  }
  $path = rtrim( $path, '/' ) ?: '/';
  $slug = get_option( 'fw_si_search_page_slug', 'searchus' );
  $search_path = '/' . $slug;
  if ( $path !== $search_path && strpos( $path . '/', $search_path . '/' ) !== 0 ) {
    return $template;
  }
  $page_id = function_exists( 'fw_si_get_search_page_id' ) ? fw_si_get_search_page_id() : 0;
  if ( $page_id <= 0 ) {
    return $template;
  }
  $our_template = FW_SI_PLUGIN_DIR . '/serp/page-template-search.php';
  if ( file_exists( $our_template ) ) {
    return $our_template;
  }
  return $template;
}, 5 );

/**
 * template_include: When is_search(), use theme's search template only.
 * FunnelWon SERP is served only via the page-template flow (/search/?s=...); see search-page.php (1.6).
 */
add_filter( 'template_include', function ( string $template ): string {
  if ( ! is_search() ) {
    return $template;
  }
  // FunnelWon SERP: page-template flow only (redirect ?s= to /search/ handles the rest).
  $theme_search = get_search_template();
  return $theme_search ?: $template;
}, 20 );

/**
 * SERP wrapper (F0.5.4). Theme search template only.
 */
add_action( 'loop_start', function ( WP_Query $query ) {
  if ( ! $query->is_main_query() || ! is_search() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  if ( function_exists( 'fw_si_is_funnelwon_template' ) && fw_si_is_funnelwon_template() ) {
    return;
  }
  $payload = $GLOBALS['fw_si_search_payload'] ?? null;
  if ( empty( $payload ) ) {
    return;
  }
  $GLOBALS['fw_si_serp_wrapper_open'] = true;
  $current_view  = function_exists( 'fw_si_get_serp_view' ) ? fw_si_get_serp_view() : 'all';
  $content_class = 'fw-si-serp-content';
  if ( $current_view === 'images' ) {
    $content_class .= ' fw-si-serp-content--images-grid';
  }
  echo '<div class="' . esc_attr( $content_class ) . '">';
  if ( function_exists( 'fw_si_serp_api0_slots_from_payload' ) && function_exists( 'fw_si_serp_api0_emit_under' ) ) {
    $fw_si_bb_ls = fw_si_serp_api0_slots_from_payload( $payload );
    fw_si_serp_api0_emit_under( $fw_si_bb_ls['under'] );
  }
}, 10 );

/**
 * After theme search results (F0.5.4).
 */
add_action( 'loop_end', function ( WP_Query $query ) {
  if ( ! $query->is_main_query() || ! is_search() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  if ( function_exists( 'fw_si_is_funnelwon_template' ) && fw_si_is_funnelwon_template() ) {
    return;
  }
  $payload = $GLOBALS['fw_si_search_payload'] ?? null;
  if ( empty( $payload ) ) {
    return;
  }
  if ( function_exists( 'fw_si_serp_api0_slots_from_payload' ) && function_exists( 'fw_si_serp_api0_emit_below' ) ) {
    $fw_si_bb_le = fw_si_serp_api0_slots_from_payload( $payload );
    fw_si_serp_api0_emit_below( $fw_si_bb_le['below'] );
  }
  if ( ! empty( $GLOBALS['fw_si_serp_wrapper_open'] ) ) {
    echo '</div>';
    $GLOBALS['fw_si_serp_wrapper_open'] = false;
  }
}, 10 );

/**
 * Inline SERP footer script (MutationObserver + interval).
 */
add_action( 'wp_footer', function () {
  if ( ! fw_si_should_enqueue_serp_frontend_assets() ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  // Attribution slots come from the query API payload only (omitted when the service allows removal).
  $fw_si_int_payload = $GLOBALS['fw_si_search_payload'] ?? null;
  if ( ! is_array( $fw_si_int_payload ) || ! function_exists( 'fw_si_serp_api0_slots_from_payload' ) ) {
    return;
  }
  $fw_si_int_bb = fw_si_serp_api0_slots_from_payload( $fw_si_int_payload );
  if ( $fw_si_int_bb['below'] === '' && $fw_si_int_bb['under'] === '' ) {
    return;
  }
  $fw_si_int_allowed = function_exists( 'fw_si_serp_api0_link_kses' ) ? fw_si_serp_api0_link_kses() : [ 'a' => [ 'href' => true, 'target' => true, 'style' => true, 'rel' => true, 'data-nolinker' => true ] ];
  $fw_si_pack        = [
    'below' => [
      'html' => $fw_si_int_bb['below'] !== '' ? wp_kses( $fw_si_int_bb['below'], $fw_si_int_allowed ) : '',
    ],
    'under' => [
      'html' => $fw_si_int_bb['under'] !== '' ? wp_kses( $fw_si_int_bb['under'], $fw_si_int_allowed ) : '',
    ],
  ];
  ob_start();
  ?>
  (function(){
    var C='fw-si-serp-api-0',PACK=<?php echo wp_json_encode( $fw_si_pack ); ?>;
    var HREFS=['https://searchus.io','https://funnelwon.com/'];
    var REL='noopener';
    function slotKey(el){
      var k=el.getAttribute('data-fw-si-a0-slot');
      return (k==='under'||k==='below')?k:'below';
    }
    function packFor(el){
      var pk=PACK[slotKey(el)];
      return pk&&pk.html?pk:{html:''};
    }
    function qAll(){return document.querySelectorAll('.'+C)}
    function mk(){
      var p=document.querySelector('.fw-si-serp-content')||document.querySelector('.fw-si-serp-main')||document.body;
      if(!p)return null;
      var slot=PACK.below&&PACK.below.html?'below':(PACK.under&&PACK.under.html?'under':null);
      if(!slot)return null;
      var pk=PACK[slot];
      var d=document.createElement('div');d.className=C;d.setAttribute('data-fw-si-a0-slot',slot);d.innerHTML=pk.html;p.appendChild(d);return d;
    }
    function vis(el){
      if(!el||!el.offsetParent&&el.style.position!=='fixed'&&el.style.position!=='relative')return false;
      var s=window.getComputedStyle?window.getComputedStyle(el):{};
      if(s.display==='none'||s.visibility==='hidden'||parseFloat(s.opacity)<0.1)return false;
      if(el.offsetHeight<1||el.offsetWidth<1)return false;
      return true;
    }
    function fixAncestorOpacity(el){
      if(!el||!window.getComputedStyle)return;
      var n=el.parentElement;
      while(n&&n!==document.body){
        var o=parseFloat(window.getComputedStyle(n).opacity);
        if(o<0.1){n.style.setProperty('opacity','1','important')}
        n=n.parentElement;
      }
    }
    function fixOverlay(el){
      if(!el||!el.getBoundingClientRect||!document.elementFromPoint)return;
      var r=el.getBoundingClientRect();
      var cx=r.left+r.width/2,cy=r.top+r.height/2;
      if(cx<0||cy<0)return;
      var top=document.elementFromPoint(cx,cy);
      if(!top)return;
      if(top===el||el.contains(top))return;
      var m=document.getElementById('fw-si-media-modal');
      if(m&&(top===m||m.contains(top)))return;
      if(top.style)top.style.setProperty('display','none','important');
    }
    function fixLinks(el){
      if(!el)return;
      var links=el.getElementsByTagName('a');
      for(var i=0;i<links.length;i++){
        var a=links[i];
        if(i<HREFS.length&&a.href!==HREFS[i]&&a.getAttribute('href')!==HREFS[i]){
          a.setAttribute('href',HREFS[i]);
        }
        if(a.getAttribute('rel')!==REL){a.setAttribute('rel',REL)}
        if(!a.hasAttribute('data-nolinker')){a.setAttribute('data-nolinker','true')}
      }
    }
    function fix(){
      var els=qAll();
      if(!els||els.length===0){mk();els=qAll()}
      for(var i=0;i<els.length;i++){
        var el=els[i];
        var pk=packFor(el);
        if(!pk.html)continue;
        if(!el.innerHTML||el.innerHTML.indexOf('funnelwon')<0){el.innerHTML=pk.html}
        fixLinks(el);
      }
    }
    function run(){
      var els=qAll();
      if(!els||els.length===0){mk();els=qAll()}
      for(var i=0;i<els.length;i++){
        var el=els[i];
        var pk=packFor(el);
        if(!pk.html)continue;
        fixAncestorOpacity(el);
        fixOverlay(el);
        fixLinks(el);
      }
    }
    if(typeof MutationObserver!=='undefined'){
      var t=null;
      new MutationObserver(function(){
        if(t)return;t=setTimeout(function(){t=null;fix()},200);
      }).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['style','class','href','rel']});
    }
    setInterval(run,3000);
    if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',run)}else{run()}
  })();
  <?php
  $fw_si_api0_js = trim( (string) ob_get_clean() );
  $fw_si_api0_handle = 'fw-si-serp-api0-inline';
  $fw_si_api0_deps  = array();
  if ( wp_script_is( 'fw-si-serp-search', 'enqueued' ) || wp_script_is( 'fw-si-serp-search', 'registered' ) ) {
    $fw_si_api0_deps[] = 'fw-si-serp-search';
  }
  wp_register_script( $fw_si_api0_handle, false, $fw_si_api0_deps, FW_SI_VERSION, true );
  wp_enqueue_script( $fw_si_api0_handle );
  wp_add_inline_script( $fw_si_api0_handle, $fw_si_api0_js, 'after' );
}, 19 );

/**
 * UI context: Store managers only — soft warning when plan query usage (API) is at or above 80% of cap.
 */
add_action( 'wp_footer', function () {
  if ( ! is_search() || ! current_user_can( 'manage_options' ) ) {
    return;
  }
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  if ( ! function_exists( 'fw_si_fetch_usage_from_api' ) ) {
    return;
  }
  $usage = fw_si_fetch_usage_from_api();
  if ( ! is_array( $usage ) || ! empty( $usage['invalid'] ) ) {
    return;
  }
  $qu  = isset( $usage['query_usage'] ) ? (int) $usage['query_usage'] : ( isset( $usage['query_count'] ) ? (int) $usage['query_count'] : 0 );
  $cap = isset( $usage['query_cap'] ) ? (int) $usage['query_cap'] : 0;
  if ( $cap <= 0 || $qu < (int) floor( 0.8 * $cap ) ) {
    return;
  }
  $plan_label = isset( $usage['plan_name'] ) && is_string( $usage['plan_name'] ) && $usage['plan_name'] !== ''
    ? $usage['plan_name']
    : __( 'your plan', 'searchus' );
  ?>
  <div class="fw-si-limit-warning">
    <?php
    echo esc_html(
      sprintf(
        /* translators: 1: queries used this billing month, 2: monthly query cap, 3: plan name from API. */
        __( 'You have used %1$d of %2$d included monthly queries on %3$s. Upgrade for higher limits.', 'searchus' ),
        (int) $qu,
        (int) $cap,
        $plan_label
      )
    );
    ?>
  </div>
  <?php
}, 5 );
