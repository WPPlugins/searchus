<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Cached visitor searches are counted in batches, so a visitor's page never waits for the count.
 *
 * A search answered from the site's saved results still counts toward the plan. Instead of asking the
 * service during the page (0.3–1 s of a PHP worker), the page saves one small row; WP-Cron sends up to
 * 200 rows about every 5 minutes to POST /v1/query-counts and deletes them. The service applies the same
 * rules as for a single count, including the plan's rate limits at the time each search was made, and
 * answers per search. Search analytics records a search only once the service has counted it, so
 * Analytics and the plan's search count stay the same. Rows that cannot be sent are kept and sent later
 * (dropped after a day).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const FW_SI_CACHED_SEARCH_QUEUE_PREFIX = 'fw_si_cq_';
const FW_SI_CACHED_SEARCH_FLUSH_HOOK   = 'fw_si_cached_search_flush';
const FW_SI_CACHED_SEARCH_BATCH        = 200;
const FW_SI_CACHED_SEARCH_INTERVAL     = 5 * MINUTE_IN_SECONDS;

/**
 * Stage a cached visitor search to be counted from WP-Cron. The row is written when the page finishes,
 * together with what search analytics needs (fw_si_cached_search_queue_note_analytics()).
 *
 * @param string $query  Search the visitor submitted.
 * @param string $source 'smart404' for a Smart 404 recovery search; '' otherwise.
 * @return string Queue id to keep on the payload ('_fw_usage_queued'), or '' when the search is not queued.
 */
function fw_si_cached_search_queue_add( string $query, string $source = '' ): string {
	if ( trim( $query ) === '' || ( function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $query ) ) ) {
		return '';
	}
	// While the service asked for a pause, cached results are shown without being counted (as before).
	if ( function_exists( 'fw_si_api_backoff' ) && fw_si_api_backoff() ) {
		return '';
	}
	$id = FW_SI_CACHED_SEARCH_QUEUE_PREFIX . str_replace( '.', '', uniqid( '', true ) ) . wp_rand( 100, 999 );
	if ( empty( $GLOBALS['fw_si_cached_search_staged'] ) ) {
		$GLOBALS['fw_si_cached_search_staged'] = [];
		add_action( 'shutdown', 'fw_si_cached_search_queue_write', 0 );
	}
	$GLOBALS['fw_si_cached_search_staged'][ $id ] = [
		'q' => $query,
		's' => $source === 'smart404' ? 'smart404' : '',
		't' => time(),
	];
	return $id;
}

/**
 * Keep what search analytics records with a staged search; it is recorded once the service counts it.
 *
 * @param string $id                     Queue id from fw_si_cached_search_queue_add().
 * @param string $source                 Analytics source ('search', 'smart404', …).
 * @param int    $total_results_returned Results shown.
 * @param string $broken_path            Smart 404: the missing address; '' otherwise.
 * @return bool True when the search is queued (the caller must not record it now).
 */
function fw_si_cached_search_queue_note_analytics( string $id, string $source, int $total_results_returned, string $broken_path = '' ): bool {
	if ( ! isset( $GLOBALS['fw_si_cached_search_staged'][ $id ] ) ) {
		return false;
	}
	if ( ! isset( $GLOBALS['fw_si_cached_search_staged'][ $id ]['a'] ) ) {
		$GLOBALS['fw_si_cached_search_staged'][ $id ]['a'] = [ $source, $total_results_returned, $broken_path ];
	}
	return true;
}

/**
 * Shutdown: write the page's staged searches and make sure a send is scheduled.
 */
function fw_si_cached_search_queue_write(): void {
	$staged = isset( $GLOBALS['fw_si_cached_search_staged'] ) && is_array( $GLOBALS['fw_si_cached_search_staged'] ) ? $GLOBALS['fw_si_cached_search_staged'] : [];
	$GLOBALS['fw_si_cached_search_staged'] = [];
	$written = false;
	foreach ( $staged as $id => $row ) {
		$written = add_option( $id, $row, '', false ) || $written;
	}
	if ( ! $written ) {
		return;
	}
	$next = wp_next_scheduled( FW_SI_CACHED_SEARCH_FLUSH_HOOK );
	if ( ! $next ) {
		wp_schedule_single_event( time() + FW_SI_CACHED_SEARCH_INTERVAL, FW_SI_CACHED_SEARCH_FLUSH_HOOK );
	} elseif ( $next < time() - 10 * MINUTE_IN_SECONDS ) {
		// WP-Cron is not running here (DISABLE_WP_CRON without a server cron): send after this page is delivered.
		add_action( 'shutdown', 'fw_si_cached_search_flush_after_response', 1 );
	}
}

/**
 * Send waiting counts once the visitor's page has been delivered (sites where WP-Cron does not run).
 */
function fw_si_cached_search_flush_after_response(): void {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}
	wp_clear_scheduled_hook( FW_SI_CACHED_SEARCH_FLUSH_HOOK );
	fw_si_cached_search_flush();
}

/**
 * WP-Cron: send up to 200 waiting counts, record the counted ones in search analytics, and delete them.
 * Reschedules when more are waiting or the send failed.
 */
function fw_si_cached_search_flush(): void {
	global $wpdb;
	$like = $wpdb->esc_like( FW_SI_CACHED_SEARCH_QUEUE_PREFIX ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue rows are read once per batch.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d",
			$like,
			FW_SI_CACHED_SEARCH_BATCH
		),
		ARRAY_A
	);
	if ( ! is_array( $rows ) || ! $rows ) {
		return;
	}
	$items  = [];
	$values = [];
	$stale  = [];
	$send   = [];
	foreach ( $rows as $r ) {
		$v = maybe_unserialize( $r['option_value'] );
		if ( ! is_array( $v ) || empty( $v['q'] ) || (int) ( $v['t'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			$stale[] = $r;
			continue;
		}
		$items[]  = [
			'query'  => (string) $v['q'],
			'source' => ( $v['s'] ?? '' ) === 'smart404' ? 'smart404' : 'search',
			't'      => (int) $v['t'],
		];
		$values[] = $v;
		$send[]   = $r;
	}
	$result = $items ? fw_si_send_cached_search_counts( $items ) : [ 'status' => 'sent', 'counted' => [] ];
	if ( $result['status'] === 'retry' ) {
		fw_si_cached_search_delete_rows( $stale );
		$wait = function_exists( 'fw_si_api_backoff' ) && fw_si_api_backoff() ? max( 60, (int) fw_si_api_backoff()['until'] - time() ) : FW_SI_CACHED_SEARCH_INTERVAL;
		wp_schedule_single_event( time() + $wait, FW_SI_CACHED_SEARCH_FLUSH_HOOK );
		return;
	}
	if ( $result['status'] === 'sent' && function_exists( 'fw_si_analytics_record_search' ) ) {
		foreach ( $values as $i => $v ) {
			if ( empty( $result['counted'][ $i ] ) || ! isset( $v['a'] ) || ! is_array( $v['a'] ) ) {
				continue;
			}
			list( $source, $total, $broken_path ) = array_pad( $v['a'], 3, '' );
			fw_si_analytics_record_search( (string) $v['q'], (string) $source, (int) $total, (string) $broken_path, true, (int) $v['t'] );
		}
	}
	fw_si_cached_search_delete_rows( array_merge( $stale, $send ) );
	if ( count( $rows ) >= FW_SI_CACHED_SEARCH_BATCH && ! wp_next_scheduled( FW_SI_CACHED_SEARCH_FLUSH_HOOK ) ) {
		wp_schedule_single_event( time() + 5, FW_SI_CACHED_SEARCH_FLUSH_HOOK );
	}
}
add_action( FW_SI_CACHED_SEARCH_FLUSH_HOOK, 'fw_si_cached_search_flush' );

/**
 * Delete queue rows in one query (and their object cache entries).
 *
 * @param array $rows Rows with option_id and option_name.
 */
function fw_si_cached_search_delete_rows( array $rows ): void {
	global $wpdb;
	$ids = array_values( array_filter( array_map( 'absint', wp_list_pluck( $rows, 'option_id' ) ) ) );
	if ( ! $ids ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue rows are deleted by id in WP-Cron.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
	foreach ( $rows as $r ) {
		wp_cache_delete( (string) $r['option_name'], 'options' );
	}
}

/**
 * POST the batch to the service.
 *
 * @param array $items List of ['query' => string, 'source' => 'search'|'smart404', 't' => int].
 * @return array{status:string,counted:bool[]} status 'sent' (delete the rows), 'retry' (keep them) or
 *                                             'drop' (delete without counting); counted is per item.
 */
function fw_si_send_cached_search_counts( array $items ): array {
	$none    = array_fill( 0, count( $items ), false );
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $site_id === '' || ! function_exists( 'fw_si_get_api_base_url' ) ) {
		return [ 'status' => 'drop', 'counted' => $none ];
	}
	if ( function_exists( 'fw_si_api_backoff' ) && fw_si_api_backoff() ) {
		return [ 'status' => 'retry', 'counted' => $none ];
	}
	$url     = fw_si_get_api_base_url() . '/v1/query-counts';
	$encoded = wp_json_encode(
		[
			'tier'  => function_exists( 'fw_si_tier' ) ? fw_si_tier() : 'free',
			'items' => $items,
		]
	);
	$headers = [
		'Content-Type' => 'application/json',
		'X-Site-ID'    => $site_id,
	];
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $encoded );
	}
	$response = wp_remote_post(
		$url,
		[
			'timeout' => 15,
			'headers' => $headers,
			'body'    => $encoded,
		]
	);
	if ( function_exists( 'fw_si_api_backoff_note_response' ) ) {
		fw_si_api_backoff_note_response( $response );
	}
	if ( is_wp_error( $response ) ) {
		return [ 'status' => 'retry', 'counted' => $none ];
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code >= 200 && $code < 300 ) {
		$body    = json_decode( wp_remote_retrieve_body( $response ), true );
		$counted = is_array( $body ) && isset( $body['counted'] ) && is_array( $body['counted'] ) ? array_values( $body['counted'] ) : [];
		$out     = [];
		foreach ( array_keys( $items ) as $i ) {
			$out[] = ! empty( $counted[ $i ] );
		}
		return [ 'status' => 'sent', 'counted' => $out ];
	}
	if ( $code === 404 || $code === 405 ) {
		// Service without the batch endpoint: count one at a time (in WP-Cron, not on a visitor's page).
		$out = [];
		foreach ( $items as $item ) {
			$out[] = function_exists( 'fw_si_report_cached_search_usage' )
				&& fw_si_report_cached_search_usage( $item['query'], '', false, $item['source'] === 'smart404' ? 'smart404' : '' );
		}
		return [ 'status' => 'sent', 'counted' => $out ];
	}
	if ( $code === 403 ) {
		$err     = json_decode( wp_remote_retrieve_body( $response ), true );
		$refusal = function_exists( 'fw_si_service_refusal_code' ) && is_array( $err ) && isset( $err['detail'] ) && is_string( $err['detail'] )
			? fw_si_service_refusal_code( $code, $err['detail'] ) : '';
		if ( $refusal !== '' && function_exists( 'fw_si_search_fallback_set' ) ) {
			fw_si_search_fallback_set( $refusal );
		}
		return [ 'status' => 'drop', 'counted' => $none ];
	}
	return [ 'status' => 'retry', 'counted' => $none ];
}
