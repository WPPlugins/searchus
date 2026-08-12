<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pre-cache: warm the API query cache with top N queries.
 * Primary source: top tokens from API index. Secondary: top queries by count from the log.
 */

if ( ! defined( 'FW_SI_OPTION_QUERY_LOG' ) ) {
	define( 'FW_SI_OPTION_QUERY_LOG', 'fw_si_query_log' );
}

/** Max query log entries (query => count). Keep top by count. */
if ( ! defined( 'FW_SI_QUERY_LOG_MAX' ) ) {
	define( 'FW_SI_QUERY_LOG_MAX', 500 );
}

/** Default number of queries to pre-cache. */
if ( ! defined( 'FW_SI_PRECACHE_LIMIT' ) ) {
	define( 'FW_SI_PRECACHE_LIMIT', 20 );
}

/**
 * Normalize query for log/cache key consistency (trim, single spaces).
 *
 * @param string $query Raw query string.
 * @return string Normalized query.
 */
function fw_si_normalize_query_for_log( $query ) {
	$q = is_string( $query ) ? trim( $query ) : '';
	$q = preg_replace( '/\s+/', ' ', $q );
	return $q;
}

/**
 * Log a query for pre-cache stats. Call when a search result is cached.
 * Keeps top FW_SI_QUERY_LOG_MAX entries by count.
 *
 * @param string $query Query string (will be normalized).
 */
function fw_si_log_query_for_precache( $query ) {
	$q = fw_si_normalize_query_for_log( $query );
	if ( $q === '' ) {
		return;
	}
	$log = get_option( FW_SI_OPTION_QUERY_LOG, [] );
	if ( ! is_array( $log ) ) {
		$log = [];
	}
	if ( isset( $log[ $q ] ) ) {
		$log[ $q ] = (int) $log[ $q ] + 1;
	} else {
		$log[ $q ] = 1;
	}
	arsort( $log, SORT_NUMERIC );
	$log = array_slice( $log, 0, FW_SI_QUERY_LOG_MAX, true );
	update_option( FW_SI_OPTION_QUERY_LOG, $log, false );
}

/** Number of top tokens to use for precache (by document frequency / index). */
if ( ! defined( 'FW_SI_PRECACHE_TOKENS_LIMIT' ) ) {
	define( 'FW_SI_PRECACHE_TOKENS_LIMIT', 20 );
}

/** Number of top log queries to add (excluding any that duplicate tokens). */
if ( ! defined( 'FW_SI_PRECACHE_LOG_LIMIT' ) ) {
	define( 'FW_SI_PRECACHE_LOG_LIMIT', 20 );
}

/**
 * Get top tokens for precache (highest usage/count from index). Fetches from API when
 * fw_si_fetch_top_tokens_from_api is available. Filter fw_si_top_tokens_for_precache can override.
 *
 * @param int $limit Max number of tokens.
 * @return string[] List of token strings (normalized).
 */
function fw_si_get_top_tokens_from_index( $limit = 20 ) {
	$tokens = [];
	if ( function_exists( 'fw_si_fetch_top_tokens_from_api' ) ) {
		// Always force refresh for pre-cache runs so we see post-reindex token_map.
		$tokens = fw_si_fetch_top_tokens_from_api( $limit, true );
	}
	return apply_filters( 'fw_si_top_tokens_for_precache', $tokens, $limit );
}

/**
 * Get list of queries to pre-cache: 20 top tokens, then 20 top queries by count from the log
 * that are not duplicates of the top tokens.
 *
 * @param int $limit Unused; kept for backward compatibility.
 * @return string[] List of query strings (normalized).
 */
function fw_si_get_top_queries_for_precache( $limit = 0 ) {
	$token_limit = (int) ( defined( 'FW_SI_PRECACHE_TOKENS_LIMIT' ) ? FW_SI_PRECACHE_TOKENS_LIMIT : 20 );
	$log_limit   = (int) ( defined( 'FW_SI_PRECACHE_LOG_LIMIT' ) ? FW_SI_PRECACHE_LOG_LIMIT : 20 );

	$tokens = fw_si_get_top_tokens_from_index( $token_limit );
	$queries = [];
	$seen = [];
	foreach ( $tokens as $t ) {
		$q = fw_si_normalize_query_for_log( $t );
		if ( $q !== '' && ! isset( $seen[ $q ] ) ) {
			$queries[] = $q;
			$seen[ $q ] = true;
		}
	}

	$log = get_option( FW_SI_OPTION_QUERY_LOG, [] );
	if ( ! is_array( $log ) ) {
		$log = [];
	}
	arsort( $log, SORT_NUMERIC );
	$from_log = array_keys( $log );
	$added = 0;
	foreach ( $from_log as $q ) {
		if ( $added >= $log_limit ) {
			break;
		}
		$q = fw_si_normalize_query_for_log( $q );
		if ( $q === '' || isset( $seen[ $q ] ) ) {
			continue;
		}
		$queries[] = $q;
		$seen[ $q ] = true;
		$added++;
	}

	return $queries;
}

/**
 * Run pre-cache: warm the API query cache for the given queries (or top N from log + tokens).
 * Calls fw_si_query_api for each query with skip_log so pre-cache does not inflate the log.
 * Only non-empty API results are registered in the cache map (empty results are not cached).
 *
 * @param array|null $queries Optional. List of query strings. If null, uses fw_si_get_top_queries_for_precache().
 * @param int        $limit   Used only when $queries is null; number of queries to fetch and warm.
 * @return array{ queries_count: int, tokens_count: int, log_count: int, cached_before: int, cached_after: int, filled: int } Stats for UI.
 */
function fw_si_run_precache( $queries = null, $limit = 0 ) {
	$stats = [
		'queries_count'  => 0,
		'tokens_count'   => 0,
		'log_count'      => 0,
		'cached_before'  => 0,
		'cached_after'   => 0,
		'filled'         => 0,
	];
	if ( ! function_exists( 'fw_si_query_api' ) ) {
		return $stats;
	}
	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional long batch warm; cap runaway runtime.
	@set_time_limit( 120 );
	$map_opt = defined( 'FW_SI_OPTION_QUERY_CACHE_MAP' ) ? FW_SI_OPTION_QUERY_CACHE_MAP : 'fw_si_query_cache_map';
	$stats['cached_before'] = 0;
	$map = get_option( $map_opt, [] );
	if ( is_array( $map ) ) {
		$stats['cached_before'] = count( $map );
	}
	if ( $queries === null ) {
		$token_limit = (int) ( defined( 'FW_SI_PRECACHE_TOKENS_LIMIT' ) ? FW_SI_PRECACHE_TOKENS_LIMIT : 20 );
		$tokens = function_exists( 'fw_si_get_top_tokens_from_index' ) ? fw_si_get_top_tokens_from_index( $token_limit ) : [];
		$stats['tokens_count'] = is_array( $tokens ) ? count( $tokens ) : 0;
		$log = get_option( defined( 'FW_SI_OPTION_QUERY_LOG' ) ? FW_SI_OPTION_QUERY_LOG : 'fw_si_query_log', [] );
		$log = is_array( $log ) ? $log : [];
		$stats['log_count'] = count( $log );
		$queries = fw_si_get_top_queries_for_precache( 0 );
		// Avoid double API top-tokens fetch: rebuild from tokens we already have + log.
		if ( is_array( $tokens ) && $tokens !== [] ) {
			$seen = [];
			$queries = [];
			foreach ( $tokens as $t ) {
				$q = fw_si_normalize_query_for_log( $t );
				if ( $q !== '' && ! isset( $seen[ $q ] ) ) {
					$queries[] = $q;
					$seen[ $q ] = true;
				}
			}
			$log_limit = (int) ( defined( 'FW_SI_PRECACHE_LOG_LIMIT' ) ? FW_SI_PRECACHE_LOG_LIMIT : 20 );
			arsort( $log, SORT_NUMERIC );
			$added = 0;
			foreach ( array_keys( $log ) as $q ) {
				if ( $added >= $log_limit ) {
					break;
				}
				$q = fw_si_normalize_query_for_log( $q );
				if ( $q === '' || isset( $seen[ $q ] ) ) {
					continue;
				}
				$queries[] = $q;
				$seen[ $q ] = true;
				$added++;
			}
		}
	}
	if ( empty( $queries ) || ! is_array( $queries ) ) {
		$map = get_option( $map_opt, [] );
		$stats['cached_after'] = is_array( $map ) ? count( $map ) : 0;
		return $stats;
	}
	$normalized = [];
	foreach ( $queries as $q ) {
		$q = fw_si_normalize_query_for_log( $q );
		if ( $q !== '' ) {
			$normalized[] = $q;
		}
	}
	$stats['queries_count'] = count( $normalized );
	if ( $stats['queries_count'] === 0 ) {
		$map = get_option( $map_opt, [] );
		$stats['cached_after'] = is_array( $map ) ? count( $map ) : 0;
		return $stats;
	}

	// Prefer sequential /v1/query: batch endpoint may be missing on API; individual calls are reliable.
	$filled = 0;
	foreach ( $normalized as $q ) {
		$payload = fw_si_query_api( $q, [ 'skip_log' => true ] );
		if ( ! is_array( $payload ) || ! array_key_exists( 'all', $payload ) ) {
			continue;
		}
		$is_empty = empty( $payload['all'] ) && ( empty( $payload['result_count'] ) || (int) $payload['result_count'] === 0 );
		if ( ! $is_empty && empty( $payload['domain_limit_reached'] ) ) {
			$filled++;
		}
	}
	$stats['filled'] = $filled;
	$map = get_option( $map_opt, [] );
	$stats['cached_after'] = is_array( $map ) ? count( $map ) : 0;
	return $stats;
}

/**
 * Whether the last full reindex successfully pushed to the API (sync path only).
 *
 * @return bool
 */
function fw_si_reindex_push_succeeded_for_precache() {
	if ( get_option( 'fw_si_reindex_job_id', '' ) !== '' ) {
		return false;
	}
	$push_diag = get_option( 'fw_si_last_index_push_diagnostics', null );
	if ( ! is_array( $push_diag ) ) {
		return true;
	}
	return ! empty( $push_diag['push_succeeded'] );
}

/**
 * After a successful full reindex (index on API): clear query cache and queue auto precache.
 *
 * @param bool $api_index_confirmed True when async job poll reported completed (skip push diagnostics check).
 */
function fw_si_trigger_post_reindex_precache( $api_index_confirmed = false ) {
	if ( ! $api_index_confirmed && ! fw_si_reindex_push_succeeded_for_precache() ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] skipped — API push did not succeed' );
		return;
	}
	do_action( 'fw_si_reindex_completed' );
}

/**
 * Deferred pre-cache runner (WP-Cron). Runs even if settings stay locked.
 */
function fw_si_do_deferred_precache() {
	if ( ! function_exists( 'fw_si_run_precache' ) ) {
		return;
	}
	$stats = fw_si_run_precache( null, 0 );
	if ( function_exists( 'fw_si_plugin_diagnostic_log' ) ) {
		fw_si_plugin_diagnostic_log(
			'[FW_SI_PRECACHE] deferred run: queries=' . (int) ( $stats['queries_count'] ?? 0 )
			. ' filled=' . (int) ( $stats['filled'] ?? 0 )
			. ' cached_after=' . (int) ( $stats['cached_after'] ?? 0 )
		);
	}
	// Clear pending only when we actually got entries — otherwise leave it for admin JS backup.
	if ( (int) ( $stats['cached_after'] ?? 0 ) > 0 ) {
		delete_transient( 'fw_si_precache_pending' );
	}
}

/**
 * On reindex completed: clear API query cache, queue deferred pre-cache (server-side),
 * and leave a short-lived flag so admin JS can re-run as backup.
 */
add_action( 'fw_si_reindex_completed', function () {
	if ( function_exists( 'fw_si_clear_api_query_cache' ) ) {
		fw_si_clear_api_query_cache();
	}
	if ( function_exists( 'fw_si_invalidate_top_tokens_cache' ) ) {
		fw_si_invalidate_top_tokens_cache();
	}
	$set_ok = set_transient( 'fw_si_precache_pending', '1', 600 );
	fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] reindex_completed — transient set_ok=' . ( $set_ok ? 'true' : 'false' ) );

	// Server-side warm: does not depend on admin unlock or the next page load.
	$hook = 'fw_si_do_deferred_precache';
	if ( ! wp_next_scheduled( $hook ) ) {
		wp_schedule_single_event( time() + 3, $hook );
	}
	// Kick WP-Cron when possible (local/dev often needs page traffic otherwise).
	if ( function_exists( 'spawn_cron' ) ) {
		spawn_cron( time() );
	}
}, 10, 0 );

add_action( 'fw_si_do_deferred_precache', 'fw_si_do_deferred_precache' );

/**
 * Consume precache-pending transient once (used when localizing admin JS).
 *
 * @return bool
 */
function fw_si_consume_precache_pending_flag() {
	if ( ! get_transient( 'fw_si_precache_pending' ) ) {
		return false;
	}
	delete_transient( 'fw_si_precache_pending' );
	fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] consumed precache_pending — JS will auto-run' );
	return true;
}

// Constant kept for uninstall.php cleanup of any previously scheduled hook.
if ( ! defined( 'FW_SI_PRECACHE_CRON_HOOK' ) ) {
	define( 'FW_SI_PRECACHE_CRON_HOOK', 'fw_si_precache_daily' );
}

// Clear any previously scheduled daily precache cron (no longer needed — precache runs after reindex only).
add_action( 'init', function () {
	$ts = wp_next_scheduled( FW_SI_PRECACHE_CRON_HOOK );
	if ( $ts ) {
		wp_unschedule_event( $ts, FW_SI_PRECACHE_CRON_HOOK );
	}
}, 20 );
