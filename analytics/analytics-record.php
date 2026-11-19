<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Record search/click events into hourly analytics buckets (An.2); compaction moves older hours to daily.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether to log analytics diagnostics to error_log (Ship-001). Same gate as fw_si_debug_plugin_log_enabled() (FW_SI_DIAGNOSTIC_LOG in wp-config).
 */
function fw_si_analytics_debug_log(): bool {
	if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) ) {
		return fw_si_debug_plugin_log_enabled();
	}
	if ( function_exists( 'fw_si_debug_api_http_log_enabled' ) ) {
		return fw_si_debug_api_http_log_enabled();
	}
	return defined( 'FW_SI_DIAGNOSTIC_LOG' ) && FW_SI_DIAGNOSTIC_LOG;
}

/**
 * Request path + query string for Smart 404 analytics (no host/scheme).
 *
 * @return string e.g. /missing-page or /path?foo=1 (max 191 chars).
 */
function fw_si_analytics_broken_path_from_request(): string {
	if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
		return '';
	}
	$raw = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	$parts = wp_parse_url( $raw );
	if ( ! is_array( $parts ) ) {
		return '';
	}
	$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
	$qstr = isset( $parts['query'] ) && is_string( $parts['query'] ) ? $parts['query'] : '';
	$out = $path;
	if ( $qstr !== '' ) {
		$out .= '?' . $qstr;
	}
	$out = str_replace( [ "\r", "\n", "\0" ], '', $out );
	return substr( $out, 0, 191 );
}

if ( ! defined( 'FW_SI_ANALYTICS_SEARCH_DEDUPE_TTL' ) ) {
	define( 'FW_SI_ANALYTICS_SEARCH_DEDUPE_TTL', 600 );
}

/**
 * Expire the visitor ID cookie older versions set on every page; analytics never identifies visitors.
 */
function fw_si_analytics_expire_legacy_visitor_cookie(): void {
	if ( is_admin() || headers_sent() || ! isset( $_COOKIE['fw_si_analytics_uid'] ) ) {
		return;
	}
	$args = [
		'expires'  => time() - YEAR_IN_SECONDS,
		'path'     => ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? COOKIEPATH : '/',
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	];
	if ( defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ) {
		$args['domain'] = COOKIE_DOMAIN;
	}
	setcookie( 'fw_si_analytics_uid', '', $args );
	unset( $_COOKIE['fw_si_analytics_uid'] );
}

add_action( 'init', 'fw_si_analytics_expire_legacy_visitor_cookie', 1 );

/**
 * Click-table markers: rows whose click_url ends with one of these record an event, not a result click.
 */
if ( ! defined( 'FW_SI_ANALYTICS_MARKER_RESULTS_PAGE' ) ) {
	define( 'FW_SI_ANALYTICS_MARKER_RESULTS_PAGE', '#searchus-results-page' );
}
if ( ! defined( 'FW_SI_ANALYTICS_MARKER_ADD_TO_CART' ) ) {
	define( 'FW_SI_ANALYTICS_MARKER_ADD_TO_CART', '#searchus-add-to-cart' );
}

/**
 * Where a search came from: search = results page after Enter / the search button,
 * serp_live = results page updated as the visitor typed, live = Predictive Search dropdown,
 * smart404 = 404 recovery. Each fits the 20-character source column.
 *
 * @return string[]
 */
function fw_si_analytics_sources(): array {
	return [ 'search', 'serp_live', 'live', 'smart404' ];
}

function fw_si_analytics_clean_source( string $source ): string {
	return in_array( $source, fw_si_analytics_sources(), true ) ? $source : 'search';
}

/**
 * Normalize query/source/broken_path the same way as record_search (for dedupe + client mirror).
 *
 * @return array{query:string,source:string,broken_path:string,sig:string}|null Null when query empty.
 */
function fw_si_analytics_normalize_search_analytics_context( string $query, string $source, string $broken_path ): ?array {
	$query = preg_replace( '/\s+/', ' ', trim( $query ) );
	$query = substr( $query, 0, 191 );
	if ( $query === '' ) {
		return null;
	}
	$source = fw_si_analytics_clean_source( $source );
	$broken_path = str_replace( [ "\r", "\n", "\0" ], '', trim( $broken_path ) );
	$broken_path = substr( $broken_path, 0, 191 );
	if ( $source === 'smart404' && $broken_path === '' ) {
		$broken_path = fw_si_analytics_broken_path_from_request();
	}
	if ( $source !== 'smart404' ) {
		$broken_path = '';
	}
	$sig = hash( 'sha256', $source . "\x1e" . $query . "\x1e" . $broken_path, false );

	return [
		'query'        => $query,
		'source'       => $source,
		'broken_path'  => $broken_path,
		'sig'          => $sig,
	];
}

/**
 * Transient key for "same normalized search within TTL" (per visitor).
 */
function fw_si_analytics_search_dedupe_transient_key( string $visitor_uid, string $sig ): string {
	return 'fw_si_asd_' . md5( $visitor_uid . '|' . $sig );
}

/**
 * ES5 sessionStorage mirror: same signature keys, 10-minute first-seen map (extends server dedupe for SPA/future beacons).
 */
function fw_si_analytics_print_search_dedupe_client_mirror( string $sig ): void {
	if ( defined( 'FW_SI_ANALYTICS_CLIENT_DEDUPE_DONE' ) && FW_SI_ANALYTICS_CLIENT_DEDUPE_DONE ) {
		return;
	}
	define( 'FW_SI_ANALYTICS_CLIENT_DEDUPE_DONE', true );
	$sig_json = wp_json_encode( $sig );
	if ( ! is_string( $sig_json ) ) {
		return;
	}
	$handle = 'fw-si-analytics-dedupe-inline';
	$deps   = array();
	if ( wp_script_is( 'fw-si-analytics-click', 'enqueued' ) || wp_script_is( 'fw-si-analytics-click', 'registered' ) ) {
		$deps[] = 'fw-si-analytics-click';
	}
	wp_register_script( $handle, false, $deps, FW_SI_VERSION, true );
	wp_enqueue_script( $handle );
	wp_add_inline_script( $handle, '(function(s){try{var t=600000,k="fwSiAnalyticsSrchDedupe",n=Date.now(),o={},u=sessionStorage.getItem(k);if(u){try{o=JSON.parse(u)||{}}catch(e1){o={}}}if(typeof o!=="object"||!o){o={};}var p={},x;for(x in o){if(Object.prototype.hasOwnProperty.call(o,x)&&n-o[x]<t){p[x]=o[x];}}o=p;if(!o[s]){o[s]=n;}sessionStorage.setItem(k,JSON.stringify(o));}catch(e2){}})(' . $sig_json . ');', 'after' );
}

/**
 * Theme / classic search results: mirror dedupe client state when SERP block did not render.
 */
function fw_si_analytics_footer_search_dedupe_client_mirror(): void {
	if ( is_admin() || ! is_search() ) {
		return;
	}
	if ( defined( 'FW_SI_ANALYTICS_CLIENT_DEDUPE_DONE' ) && FW_SI_ANALYTICS_CLIENT_DEDUPE_DONE ) {
		return;
	}
	$q = get_search_query();
	if ( ! is_string( $q ) || $q === '' ) {
		return;
	}
	if ( ! function_exists( 'fw_si_analytics_normalize_search_analytics_context' ) ) {
		return;
	}
	$ctx = fw_si_analytics_normalize_search_analytics_context( $q, 'search', '' );
	if ( ! is_array( $ctx ) || empty( $ctx['sig'] ) ) {
		return;
	}
	fw_si_analytics_print_search_dedupe_client_mirror( (string) $ctx['sig'] );
}

add_action( 'wp_footer', 'fw_si_analytics_footer_search_dedupe_client_mirror', 19 );

/**
 * Record one search execution for analytics.
 * Writes only when the API counted this request toward billing (usage_counted).
 * A cached result did not hit the API and must not be recorded.
 *
 * @param string $query                 Search query (will be trimmed and length-capped).
 * @param string $source                'search' (main SERP) or 'smart404' (404 recovery).
 * @param int    $total_results_returned Number of results returned.
 * @param string $broken_path           For smart404: URL path (+ query string) that 404'd; '' for normal search.
 * @param bool   $usage_counted         True only when this request's API response set usage_counted.
 * @param int    $searched_at           Unix time of a search counted later in a batch (core/cached-search-queue.php); 0 = now.
 */
function fw_si_analytics_record_search( string $query, string $source, int $total_results_returned, string $broken_path = '', bool $usage_counted = false, int $searched_at = 0 ): void {
	if ( ! $usage_counted ) {
		return;
	}
	if ( fw_si_analytics_debug_log() ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search called query=' . substr( $query, 0, 80 ) . ' source=' . $source . ' total_returned=' . $total_results_returned );
	}
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: FW_SI_OPTION_ANALYTICS_ENABLED not defined' );
		}
		return;
	}
	$enabled = get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false );
	if ( ! function_exists( 'fw_si_analytics_opt_in_enabled' ) || ! fw_si_analytics_opt_in_enabled( $enabled ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: option disabled raw=' . wp_json_encode( $enabled ) );
		}
		return;
	}
	if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: hourly table constant not defined' );
		}
		return;
	}

	$ctx = fw_si_analytics_normalize_search_analytics_context( $query, $source, $broken_path );
	if ( ! is_array( $ctx ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: query empty after normalize' );
		}
		return;
	}
	$query       = $ctx['query'];
	$source      = $ctx['source'];
	$broken_path = $ctx['broken_path'];
	$dedupe_sig  = $ctx['sig'];

	// One write per PHP request. Repeat searches that each hit the API are separate requests and each count.
	// A batch records searches from many visitors' requests, so each is written.
	static $fw_si_analytics_recorded = array();
	if ( $searched_at <= 0 ) {
		if ( isset( $fw_si_analytics_recorded[ $dedupe_sig ] ) ) {
			return;
		}
		$fw_si_analytics_recorded[ $dedupe_sig ] = true;
	}

	if ( function_exists( 'fw_si_analytics_table_exists' ) && ! fw_si_analytics_table_exists() && function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search ran install_tables; table_exists now=' . ( fw_si_analytics_table_exists() ? '1' : '0' ) );
		}
	}

	global $wpdb;
	$bucket  = $searched_at > 0 ? fw_si_analytics_hour_bucket_for_time( $searched_at ) : fw_si_analytics_hour_bucket_for_now();
	$now     = $searched_at > 0 ? wp_date( 'Y-m-d H:i:s', $searched_at ) : current_time( 'mysql' );
	$zero    = $total_results_returned === 0 ? 1 : 0;
	$qhash   = fw_si_analytics_query_hash( $query );
	$bphash  = fw_si_analytics_broken_path_hash( $broken_path );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics event insert into custom hourly table.
	$result = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY ) . '` (query_hash, query, broken_path_hash, broken_path, stat_local_date, hour_start_utc, source, search_count, total_results_returned, click_count, zero_results_count, last_searched_at)
			VALUES (%s, %s, %s, %s, %s, %s, %s, 1, %d, 0, %d, %s)
			ON DUPLICATE KEY UPDATE
			search_count = search_count + 1,
			total_results_returned = total_results_returned + %d,
			zero_results_count = zero_results_count + %d,
			last_searched_at = %s',
			$qhash,
			$query,
			$bphash,
			$broken_path,
			$bucket['stat_local_date'],
			$bucket['hour_start_utc'],
			$source,
			$total_results_returned,
			$zero,
			$now,
			$total_results_returned,
			$zero,
			$now
		)
	);
	if ( fw_si_analytics_debug_log() ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search INSERT result=' . wp_json_encode( $result ) . ' table=' . $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY . ' hour_utc=' . $bucket['hour_start_utc'] . ( $wpdb->last_error ? ' last_error=' . $wpdb->last_error : '' ) );
	}
}

/**
 * Normalize clicked URL for analytics storage (http/https only; capped length).
 * Optional injection_id varies url_hash so paid inserts track separately from organic same URL.
 *
 * @param string $url           Raw clicked URL.
 * @param string $injection_id  Paid insert id (empty for organic).
 * @return array{0:string,1:string} Safe URL and hash for PRIMARY KEY.
 */
function fw_si_analytics_sanitize_click_url( string $url, string $injection_id = '' ): array {
	$url = trim( $url );
	if ( $url === '' ) {
		return [ '', '' ];
	}
	$url = esc_url_raw( $url );
	if ( $url === '' ) {
		return [ '', '' ];
	}
	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), [ 'http', 'https' ], true ) ) {
		return [ '', '' ];
	}
	$url = substr( $url, 0, 512 );
	$hash_src = $url;
	if ( $injection_id !== '' ) {
		$hash_src .= "\x00inject\x00" . $injection_id;
	}
	$hash = md5( $hash_src );

	return [ $url, $hash ];
}

/**
 * Same gates as result-click recording: Smart 404 has its own switch; search and live need
 * the SearchUs results template and Analytics turned on.
 */
function fw_si_analytics_click_recording_allowed( string $source ): bool {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) || ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		return false;
	}
	if ( $source === 'smart404' ) {
		return (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
	}
	if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) {
		return false;
	}
	return function_exists( 'fw_si_analytics_opt_in_enabled' ) && fw_si_analytics_opt_in_enabled( get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false ) );
}

/**
 * Product or variation ID from a WooCommerce add-to-cart link, or 0.
 */
function fw_si_analytics_add_to_cart_id_from_url( string $url ): int {
	if ( $url === '' || strpos( $url, 'add-to-cart=' ) === false ) {
		return 0;
	}
	$q = wp_parse_url( $url, PHP_URL_QUERY );
	if ( ! is_string( $q ) ) {
		return 0;
	}
	parse_str( $q, $args );
	return isset( $args['add-to-cart'] ) ? absint( $args['add-to-cart'] ) : 0;
}

/**
 * Record an event in the per-URL click table only (no result click counted on the search row).
 * Used for markers: went to results page, added to cart.
 *
 * @param string $query       Search query.
 * @param string $source      search|smart404|live.
 * @param string $marker_url  http(s) URL ending in a FW_SI_ANALYTICS_MARKER_* fragment.
 * @param string $broken_path Smart 404 path key.
 */
function fw_si_analytics_record_marker( string $query, string $source, string $marker_url, string $broken_path = '' ): void {
	if ( ! fw_si_analytics_click_recording_allowed( $source ) || ! defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) ) {
		return;
	}
	$query = substr( preg_replace( '/\s+/', ' ', trim( $query ) ), 0, 191 );
	if ( $query === '' ) {
		return;
	}
	$source      = fw_si_analytics_clean_source( $source );
	$broken_path = $source === 'smart404' ? substr( str_replace( [ "\r", "\n", "\0" ], '', trim( $broken_path ) ), 0, 191 ) : '';
	list( $safe_url, $url_hash ) = fw_si_analytics_sanitize_click_url( $marker_url );
	if ( $safe_url === '' ) {
		return;
	}
	if ( function_exists( 'fw_si_analytics_table_exists' ) && ! fw_si_analytics_table_exists() && function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
	}
	$bucket = fw_si_analytics_hour_bucket_for_now();
	$now    = current_time( 'mysql' );
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics event insert into custom hourly table.
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY ) . '` (query_hash, query, broken_path_hash, broken_path, stat_local_date, hour_start_utc, source, url_hash, click_url, click_count, last_clicked_at)
			VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, 1, %s)
			ON DUPLICATE KEY UPDATE click_count = click_count + 1, last_clicked_at = %s',
			fw_si_analytics_query_hash( $query ),
			$query,
			fw_si_analytics_broken_path_hash( $broken_path ),
			$broken_path,
			$bucket['stat_local_date'],
			$bucket['hour_start_utc'],
			$source,
			$url_hash,
			$safe_url,
			$now,
			$now
		)
	);
}

/**
 * Added to cart from search: marker on the product's own URL.
 *
 * @param string $query      Search query.
 * @param string $source     search|smart404|live.
 * @param int    $product_id Product or variation ID.
 */
function fw_si_analytics_record_add_to_cart( string $query, string $source, int $product_id, string $broken_path = '' ): void {
	$url = $product_id > 0 ? (string) get_permalink( $product_id ) : '';
	if ( $url === '' ) {
		return;
	}
	fw_si_analytics_record_marker( $query, $source, $url . FW_SI_ANALYTICS_MARKER_ADD_TO_CART, $broken_path );
}

/**
 * Increment click_count for a query hour bucket and per-target URL when $click_url is valid http(s).
 *
 * @param string $query      Search query (normalized, max 191 chars).
 * @param string $source     'search' or 'smart404'.
 * @param string $click_url    Destination URL (optional).
 * @param string $broken_path   Smart 404 path key (must match record_search row; omit for normal search).
 * @param string $injection_id  Paid insert id when click is on a synthetic result (optional).
 */
function fw_si_analytics_record_click( string $query, string $source, string $click_url = '', string $broken_path = '', string $injection_id = '' ): void {
	if ( ! fw_si_analytics_click_recording_allowed( $source ) ) {
		return;
	}

	$query = preg_replace( '/\s+/', ' ', trim( $query ) );
	$query = substr( $query, 0, 191 );
	if ( $query === '' ) {
		return;
	}
	$source = fw_si_analytics_clean_source( $source );
	$broken_path = str_replace( [ "\r", "\n", "\0" ], '', trim( $broken_path ) );
	$broken_path = substr( $broken_path, 0, 191 );
	if ( $source !== 'smart404' ) {
		$broken_path = '';
	}
	// Buy Now / Add to Cart links carry ?add-to-cart=ID; count them as added to cart from search too.
	$cart_id = fw_si_analytics_add_to_cart_id_from_url( $click_url );
	if ( $cart_id > 0 ) {
		fw_si_analytics_record_add_to_cart( $query, $source, $cart_id, $broken_path );
	}
	if ( function_exists( 'fw_si_analytics_table_exists' ) && ! fw_si_analytics_table_exists() && function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
	}

	$bucket = fw_si_analytics_hour_bucket_for_now();
	$now    = current_time( 'mysql' );
	$qhash  = fw_si_analytics_query_hash( $query );
	$bphash = fw_si_analytics_broken_path_hash( $broken_path );

	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY ) . '` (query_hash, query, broken_path_hash, broken_path, stat_local_date, hour_start_utc, source, search_count, total_results_returned, click_count, zero_results_count, last_searched_at)
			VALUES (%s, %s, %s, %s, %s, %s, %s, 0, 0, 1, 0, %s)
			ON DUPLICATE KEY UPDATE click_count = click_count + 1',
			$qhash,
			$query,
			$bphash,
			$broken_path,
			$bucket['stat_local_date'],
			$bucket['hour_start_utc'],
			$source,
			$now
		)
	);

	$injection_id = str_replace( [ "\r", "\n", "\0" ], '', trim( $injection_id ) );
	$injection_id = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $injection_id );
	$injection_id = substr( $injection_id, 0, 64 );
	list( $safe_url, $url_hash ) = fw_si_analytics_sanitize_click_url( $click_url, $injection_id );
	if ( $safe_url === '' || $url_hash === '' || ! defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY ) . '` (query_hash, query, broken_path_hash, broken_path, stat_local_date, hour_start_utc, source, url_hash, click_url, click_count, last_clicked_at)
			VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, 1, %s)
			ON DUPLICATE KEY UPDATE click_count = click_count + 1, last_clicked_at = %s',
			$qhash,
			$query,
			$bphash,
			$broken_path,
			$bucket['stat_local_date'],
			$bucket['hour_start_utc'],
			$source,
			$url_hash,
			$safe_url,
			$now,
			$now
		)
	);
}
