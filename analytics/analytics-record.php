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
 * First-party cookie so server-side dedupe keys are per-browser (not shared across all anonymous users).
 */
function fw_si_analytics_maybe_set_visitor_uid_cookie(): void {
	if ( is_admin() ) {
		return;
	}
	if ( headers_sent() ) {
		return;
	}
	$cname = 'fw_si_analytics_uid';
	if ( isset( $_COOKIE[ $cname ] ) && is_string( $_COOKIE[ $cname ] ) ) {
		$v = preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_COOKIE[ $cname ] ) ) ) );
		if ( strlen( $v ) === 32 ) {
			return;
		}
	}
	$n = bin2hex( random_bytes( 16 ) );
	$args = [
		'expires'  => time() + YEAR_IN_SECONDS,
		'path'     => ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? COOKIEPATH : '/',
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	];
	if ( defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ) {
		$args['domain'] = COOKIE_DOMAIN;
	}
	setcookie( $cname, $n, $args );
	$_COOKIE[ $cname ] = $n;
}

add_action( 'init', 'fw_si_analytics_maybe_set_visitor_uid_cookie', 1 );

/**
 * @return string 32-char hex visitor id, or '' if cookie blocked (caller may fall back).
 */
function fw_si_analytics_get_visitor_uid_for_dedupe(): string {
	$cname = 'fw_si_analytics_uid';
	if ( isset( $_COOKIE[ $cname ] ) && is_string( $_COOKIE[ $cname ] ) ) {
		$v = preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_COOKIE[ $cname ] ) ) ) );
		if ( strlen( $v ) === 32 ) {
			return $v;
		}
	}
	return '';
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
	$source = $source === 'smart404' ? 'smart404' : 'search';
	$broken_path = str_replace( [ "\r", "\n", "\0" ], '', trim( $broken_path ) );
	$broken_path = substr( $broken_path, 0, 191 );
	if ( $source === 'smart404' && $broken_path === '' ) {
		$broken_path = fw_si_analytics_broken_path_from_request();
	}
	if ( $source === 'search' ) {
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
 * Only writes when analytics are enabled; normalizes query and buckets by local hour (effective timezone).
 *
 * @param string $query                 Search query (will be trimmed and length-capped).
 * @param string $source                'search' (main SERP) or 'smart404' (404 recovery).
 * @param int    $total_results_returned Number of results returned.
 * @param string $broken_path           For smart404: URL path (+ query string) that 404'd; '' for normal search.
 */
function fw_si_analytics_record_search( string $query, string $source, int $total_results_returned, string $broken_path = '' ): void {
	if ( fw_si_analytics_debug_log() ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search called query=' . substr( $query, 0, 80 ) . ' source=' . $source . ' total_returned=' . $total_results_returned );
	}
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: FW_SI_OPTION_ANALYTICS_ENABLED not defined' );
		}
		return;
	}
	$is_smart404 = ( $source === 'smart404' );
	if ( $is_smart404 && ! (bool) get_option( 'fw_si_smart404_analytics_enabled', false ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: Smart404 analytics disabled in settings' );
		}
		return;
	}
	// Main SERP tab metrics: only record on the SearchUs SERP template path (not theme/native SERP), even if opt-in is on.
	if ( ! $is_smart404 && function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: main search analytics require FunnelWon SERP template' );
		}
		return;
	}
	$enabled = get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false );
	if ( ! $is_smart404 && ( ! function_exists( 'fw_si_analytics_opt_in_enabled' ) || ! fw_si_analytics_opt_in_enabled( $enabled ) ) ) {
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

	$visitor_uid = fw_si_analytics_get_visitor_uid_for_dedupe();
	if ( $visitor_uid === '' ) {
		$ra = ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		$ua = ( isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		$visitor_uid = 'anon_' . md5( $ra . "\x1e" . $ua );
	}
	$dedupe_key = fw_si_analytics_search_dedupe_transient_key( $visitor_uid, $dedupe_sig );
	if ( false !== get_transient( $dedupe_key ) ) {
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search SKIP: dedupe within TTL key=' . $dedupe_key );
		}
		return;
	}

	if ( function_exists( 'fw_si_analytics_table_exists' ) && ! fw_si_analytics_table_exists() && function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
		if ( fw_si_analytics_debug_log() ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] record_search ran install_tables; table_exists now=' . ( fw_si_analytics_table_exists() ? '1' : '0' ) );
		}
	}

	global $wpdb;
	$bucket  = fw_si_analytics_hour_bucket_for_now();
	$now     = current_time( 'mysql' );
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
	if ( false !== $result && empty( $wpdb->last_error ) ) {
		set_transient( $dedupe_key, 1, FW_SI_ANALYTICS_SEARCH_DEDUPE_TTL );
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
 * Increment click_count for a query hour bucket and per-target URL when $click_url is valid http(s).
 *
 * @param string $query      Search query (normalized, max 191 chars).
 * @param string $source     'search' or 'smart404'.
 * @param string $click_url    Destination URL (optional).
 * @param string $broken_path   Smart 404 path key (must match record_search row; omit for normal search).
 * @param string $injection_id  Paid insert id when click is on a synthetic result (optional).
 */
function fw_si_analytics_record_click( string $query, string $source, string $click_url = '', string $broken_path = '', string $injection_id = '' ): void {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ) {
		return;
	}
	$is_smart404 = ( $source === 'smart404' );
	if ( $is_smart404 && ! (bool) get_option( 'fw_si_smart404_analytics_enabled', false ) ) {
		return;
	}
	if ( ! $is_smart404 && function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) {
		return;
	}
	$enabled = get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false );
	if ( ! $is_smart404 && ( ! function_exists( 'fw_si_analytics_opt_in_enabled' ) || ! fw_si_analytics_opt_in_enabled( $enabled ) ) ) {
		return;
	}
	if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		return;
	}

	$query = preg_replace( '/\s+/', ' ', trim( $query ) );
	$query = substr( $query, 0, 191 );
	if ( $query === '' ) {
		return;
	}
	$source = $source === 'smart404' ? 'smart404' : 'search';
	$broken_path = str_replace( [ "\r", "\n", "\0" ], '', trim( $broken_path ) );
	$broken_path = substr( $broken_path, 0, 191 );
	if ( $source === 'search' ) {
		$broken_path = '';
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
