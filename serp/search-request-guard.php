<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Keeps search from tying up PHP workers that real visitors need:
 * - Crawlers and scripts asking for a search page get a tiny page before the theme and other plugins start up.
 *   On the Free plan, search engine and AI crawlers get the full results page with its attribution instead.
 * - Search boxes submit straight to the SearchUs results page, so visitors skip the /?s= redirect request.
 * - Paid plans: robots.txt and a robots meta tag keep crawlers off search result pages.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalized path: leading slash, no trailing slash, '/' for the site root.
 *
 * @param string $path URL path.
 * @return string
 */
function fw_si_normalize_url_path( string $path ): string {
	return '/' . trim( $path, '/' );
}

/**
 * Search request read from the raw URL, usable before WordPress parses the request.
 * 'home' = /?s=…, 'page' = SearchUs results page with ?s=…, '' = anything else (feeds, previews, REST, admin, POST).
 *
 * @return string
 */
function fw_si_early_search_request_kind(): string {
	static $kind = null;
	if ( $kind !== null ) {
		return $kind;
	}
	$kind = '';
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $kind;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( $method !== 'GET' && $method !== 'HEAD' ) {
		return $kind;
	}
	if ( trim( fw_si_public_query_string( 's', '' ) ) === '' ) {
		return $kind;
	}
	foreach ( array( 'feed', 'rest_route', 'customize_changeset_uuid', 'customize_theme', 'preview', 'p', 'page_id' ) as $arg ) {
		if ( fw_si_public_query_string( $arg, '' ) !== '' ) {
			return $kind;
		}
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
	$path = fw_si_normalize_url_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
	$home = fw_si_normalize_url_path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	$base = $home === '/' ? '' : $home;
	if ( $path === $home || $path === $base . '/index.php' ) {
		$kind = 'home';
		return $kind;
	}
	$slug = (string) get_option( defined( 'FW_SI_OPTION_SEARCH_PAGE_SLUG' ) ? FW_SI_OPTION_SEARCH_PAGE_SLUG : 'fw_si_search_page_slug', '' );
	if ( $slug !== '' ) {
		$page = $base . '/' . $slug;
		if ( $path === $page || strpos( $path . '/', $page . '/' ) === 0 ) {
			$kind = 'page';
		}
	}
	return $kind;
}

/**
 * Crawlers and scripts never get SearchUs results (no API call), so building the full results page for them
 * only spends a PHP worker. Answer before the theme and the remaining plugins start up.
 */
function fw_si_early_bot_search_response(): void {
	if ( fw_si_early_search_request_kind() === '' ) {
		return;
	}
	if ( ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) || ! get_option( 'fw_si_crawl_enabled', true ) ) {
		return;
	}
	if ( ! fw_si_is_bot_request_early() ) {
		return;
	}
	// Free plan: search engine and AI crawlers read the full results page (and its attribution).
	if ( function_exists( 'fw_si_crawlers_read_results_pages' ) && fw_si_crawlers_read_results_pages()
		&& function_exists( 'fw_si_search_crawler_name' ) && fw_si_search_crawler_name() !== '' ) {
		return;
	}
	/**
	 * Whether crawlers and scripts asking for a search page get the short page instead of the full results page.
	 *
	 * @param bool $short True to send the short page.
	 */
	if ( ! apply_filters( 'fw_si_bot_search_short_page', true ) ) {
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared constant read by page cache plugins.
		define( 'DONOTCACHEPAGE', true );
	}
	if ( ! headers_sent() ) {
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset', 'UTF-8' ) );
		header( 'X-Robots-Tag: noindex, follow' );
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( $method !== 'HEAD' ) {
		$name = (string) get_bloginfo( 'name' );
		echo '<!DOCTYPE html><html><head><meta charset="' . esc_attr( (string) get_option( 'blog_charset', 'UTF-8' ) ) . '"><meta name="robots" content="noindex, follow"><title>'
			. esc_html( $name ) . '</title></head><body><p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $name ) . '</a></p>';
		// The service's attribution, as on the full results page (stored copy; no API call).
		if ( function_exists( 'fw_si_service_attribution' ) && function_exists( 'fw_si_serp_api0_emit_under' ) && function_exists( 'fw_si_serp_api0_emit_below' ) ) {
			$slots = fw_si_service_attribution();
			fw_si_serp_api0_emit_under( $slots['under'] );
			fw_si_serp_api0_emit_below( $slots['below'] );
		}
		echo '</body></html>';
	}
	exit;
}
add_action( 'plugins_loaded', 'fw_si_early_bot_search_response', -9999 );

/**
 * SearchUs results page URL that site search boxes should submit to, or '' to leave them alone
 * (WordPress results, theme template, no results page, or a results page URL with a query string,
 * which a GET form would drop).
 *
 * @return string
 */
function fw_si_search_form_target_url(): string {
	static $url = null;
	if ( $url !== null ) {
		return $url;
	}
	$url = '';
	if ( is_admin() || ! function_exists( 'fw_si_use_funnelwon_serp_template' ) || ! fw_si_use_funnelwon_serp_template() ) {
		return $url;
	}
	if ( ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
		return $url;
	}
	/**
	 * Whether site search boxes submit straight to the SearchUs results page (skipping the /?s= redirect).
	 *
	 * @param bool $retarget True to point search boxes at the results page.
	 */
	if ( ! apply_filters( 'fw_si_retarget_search_forms', true ) || ! function_exists( 'fw_si_get_search_page_url' ) ) {
		return $url;
	}
	$page = fw_si_get_search_page_url();
	if ( $page === '' || (string) wp_parse_url( $page, PHP_URL_QUERY ) !== '' ) {
		return $url;
	}
	$url = $page;
	return $url;
}

/**
 * True when a form action is this site's home URL with no query string (where WordPress search boxes submit).
 *
 * @param string $action Form action (decoded).
 * @return bool
 */
function fw_si_is_home_search_action( string $action ): bool {
	$parts = wp_parse_url( trim( $action ) );
	if ( ! is_array( $parts ) || ! empty( $parts['query'] ) || trim( $action ) === '' ) {
		return false;
	}
	$home = wp_parse_url( home_url( '/' ) );
	if ( isset( $parts['host'] ) && strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
		return false;
	}
	return fw_si_normalize_url_path( (string) ( $parts['path'] ?? '/' ) ) === fw_si_normalize_url_path( (string) ( $home['path'] ?? '/' ) );
}

/**
 * Point a search form's action at the SearchUs results page when it submits to the home URL.
 *
 * @param mixed $html Form HTML (get_search_form, core/search block, WooCommerce product search).
 * @return mixed
 */
function fw_si_retarget_search_form_html( $html ) {
	if ( ! is_string( $html ) || $html === '' || stripos( $html, '<form' ) === false ) {
		return $html;
	}
	$target = fw_si_search_form_target_url();
	if ( $target === '' ) {
		return $html;
	}
	$out = preg_replace_callback(
		'/<form\b[^>]*>/i',
		static function ( array $m ) use ( $target ): string {
			$tag = $m[0];
			if ( preg_match( '/\bmethod\s*=\s*(["\']?)post\1/i', $tag ) || ! preg_match( '/\baction\s*=\s*(["\'])(.*?)\1/i', $tag, $a ) ) {
				return $tag;
			}
			if ( ! fw_si_is_home_search_action( html_entity_decode( $a[2], ENT_QUOTES ) ) ) {
				return $tag;
			}
			return str_replace( $a[0], 'action=' . $a[1] . esc_url( $target ) . $a[1], $tag );
		},
		$html
	);
	return is_string( $out ) ? $out : $html;
}
add_filter( 'get_search_form', 'fw_si_retarget_search_form_html', 99 );
add_filter( 'render_block_core/search', 'fw_si_retarget_search_form_html', 99 );
add_filter( 'get_product_search_form', 'fw_si_retarget_search_form_html', 99 );

/**
 * Search boxes a theme writes by hand (not get_search_form()): point them at the results page when submitted.
 */
function fw_si_print_search_form_retarget_script(): void {
	$target = fw_si_search_form_target_url();
	if ( $target === '' ) {
		return;
	}
	$home = fw_si_normalize_url_path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	$js   = '(function(){var t=' . wp_json_encode( $target ) . ',h=' . wp_json_encode( $home ) . ';'
		. 'function n(p){p=(p||"/").replace(/\/+$/,"");return p===""?"/":p;}'
		. 'document.addEventListener("submit",function(e){var f=e.target,a,act;'
		. 'if(!f||f.tagName!=="FORM"||(f.getAttribute("method")||"get").toLowerCase()!=="get"||!f.querySelector(\'input[name="s"]\')){return;}'
		. 'act=f.getAttribute("action");if(!act){return;}a=document.createElement("a");a.href=act;'
		. 'if(a.search||a.host!==location.host||n(a.pathname)!==h){return;}f.setAttribute("action",t);},true);})();';
	wp_print_inline_script_tag( $js );
}
add_action( 'wp_footer', 'fw_si_print_search_form_retarget_script', 99 );

/**
 * Whether robots.txt and the results page's robots meta keep crawlers off search results.
 * Paid plans only: on the Free plan, search engines are welcome to crawl results pages.
 *
 * @return bool
 */
function fw_si_robots_block_search(): bool {
	if ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) {
		return false;
	}
	$block = ! ( function_exists( 'fw_si_crawlers_read_results_pages' ) && fw_si_crawlers_read_results_pages() );
	/**
	 * Whether SearchUs asks crawlers to stay off search result URLs (robots.txt Disallow + noindex).
	 *
	 * @param bool $block Default: true on paid plans, false on the Free plan.
	 */
	return (bool) apply_filters( 'fw_si_robots_disallow_search', $block );
}

/**
 * robots.txt (virtual, generated by WordPress): Disallow search result URLs for every crawler.
 *
 * @param string $output Robots.txt body.
 * @param bool   $public Site is visible to search engines.
 * @return string
 */
function fw_si_robots_txt_disallow_search( $output, $public ) {
	if ( ! $public || ! is_string( $output ) || ! fw_si_robots_block_search() ) {
		return $output;
	}
	$base  = rtrim( fw_si_normalize_url_path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
	$rules = array( 'Disallow: ' . $base . '/*?s=', 'Disallow: ' . $base . '/*&s=' );
	$page  = function_exists( 'fw_si_get_search_page_url' ) ? fw_si_get_search_page_url() : '';
	$path  = $page !== '' ? fw_si_normalize_url_path( (string) wp_parse_url( $page, PHP_URL_PATH ) ) : '/';
	if ( $path !== '/' && $path !== fw_si_normalize_url_path( $base ) ) {
		$rules[] = 'Disallow: ' . $path . '/';
	}
	$rules = array_values( array_filter( $rules, static function ( string $rule ) use ( $output ): bool {
		return stripos( $output, $rule ) === false;
	} ) );
	if ( ! $rules ) {
		return $output;
	}
	$block = implode( "\n", $rules ) . "\n";
	if ( preg_match( '/^User-agent:\s*\*\s*$/mi', $output, $m, PREG_OFFSET_CAPTURE ) ) {
		$at = $m[0][1] + strlen( $m[0][0] );
		return substr( $output, 0, $at ) . "\n" . rtrim( $block, "\n" ) . substr( $output, $at );
	}
	return rtrim( $output ) . "\n\nUser-agent: *\n" . $block;
}
add_filter( 'robots_txt', 'fw_si_robots_txt_disallow_search', 100, 2 );

/**
 * noindex, follow on the SearchUs results page while it shows a search.
 *
 * @param array $robots wp_robots directives.
 * @return array
 */
function fw_si_wp_robots_noindex_search( $robots ) {
	if ( ! is_array( $robots ) || trim( fw_si_public_query_string( 's', '' ) ) === '' ) {
		return $robots;
	}
	// Path check: with ?s= the results page is not is_page() (the search is kept out of the main query).
	if ( ! function_exists( 'fw_si_is_request_on_search_page_path' ) || ! fw_si_is_request_on_search_page_path() || ! fw_si_robots_block_search() ) {
		return $robots;
	}
	$robots['noindex'] = true;
	$robots['follow']  = true;
	return $robots;
}
add_filter( 'wp_robots', 'fw_si_wp_robots_noindex_search', 20 );

/**
 * Whether this request is a SearchUs page whose links search engines should follow: the results page
 * (with or without a search) or a Smart 404 page. Not while the site asks search engines to stay away
 * (Settings > Reading > "Discourage search engines"), which is the owner's site-wide choice.
 */
function fw_si_searchus_page_follows(): bool {
	if ( ! get_option( 'blog_public' ) ) {
		return false;
	}
	if ( ! empty( $GLOBALS['fw_si_serving_404_recovery'] ) ) {
		return true;
	}
	return function_exists( 'fw_si_is_request_on_search_page_path' ) && fw_si_is_request_on_search_page_path();
}

/**
 * "follow" on SearchUs pages: they link to the site's own content. Removes a nofollow set for the page
 * (for example in an SEO plugin's box on the SearchUs page); index or noindex is left as it is.
 *
 * @param array $robots wp_robots directives.
 * @return array
 */
function fw_si_wp_robots_follow_searchus_pages( $robots ) {
	if ( ! is_array( $robots ) || ! fw_si_searchus_page_follows() ) {
		return $robots;
	}
	unset( $robots['nofollow'] );
	$robots['follow'] = true;
	return $robots;
}
add_filter( 'wp_robots', 'fw_si_wp_robots_follow_searchus_pages', 999 );

/**
 * Same for Yoast SEO and Rank Math, which print their own robots tag.
 *
 * @param mixed $robots Robots values, for example [ 'index' => 'noindex', 'follow' => 'nofollow' ].
 * @return mixed
 */
function fw_si_seo_plugin_robots_follow( $robots ) {
	if ( is_array( $robots ) && fw_si_searchus_page_follows() ) {
		$robots['follow'] = 'follow';
	}
	return $robots;
}
add_filter( 'wpseo_robots_array', 'fw_si_seo_plugin_robots_follow', 999 );
add_filter( 'rank_math/frontend/robots', 'fw_si_seo_plugin_robots_follow', 999 );
