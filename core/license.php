<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * License activation state for 5.5b (plugin registration & license activation).
 * Plugin is "activated" when a valid license key has been stored after successful API validation.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option name for the stored license key (set only after successful POST /license/activate).
 */
define( 'FW_SI_OPTION_LICENSE_KEY', 'fw_si_license_key' );

/**
 * Option name for plan name from activate response (e.g. "Free", "Growth").
 */
define( 'FW_SI_OPTION_LICENSE_PLAN', 'fw_si_license_plan' );

/**
 * Persist license key to DB and clear options cache so the next request sees it (avoids Redis/object cache not updating).
 * Use this instead of update_option for the license key when activation must stick across workers/cache.
 */
function fw_si_persist_license_key( $key ) {
	$key = is_string( $key ) ? trim( $key ) : '';
	global $wpdb;
	$opt_key = FW_SI_OPTION_LICENSE_KEY;
	if ( $key === '' ) {
		delete_option( $opt_key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- License key row; bypass stale cache.
		$wpdb->delete( $wpdb->options, array( 'option_name' => $opt_key ), array( '%s' ) );
	} else {
		update_option( $opt_key, $key, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_id FROM $wpdb->options WHERE option_name = %s LIMIT 1",
				$opt_key
			)
		);
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->options,
				array(
					'option_value' => $key,
					'autoload'     => 'no',
				),
				array( 'option_name' => $opt_key ),
				array( '%s', '%s' ),
				array( '%s' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $opt_key,
					'option_value' => $key,
					'autoload'     => 'no',
				),
				array( '%s', '%s', '%s' )
			);
		}
	}
	wp_cache_delete( $opt_key, 'options' );
}

/**
 * Read license key directly from DB so activation state is not affected by stale object cache (Redis).
 * Use this only for the activation check; other code can keep using get_option.
 *
 * @return string
 */
function fw_si_get_license_key_from_db() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$value = $wpdb->get_var( $wpdb->prepare(
		"SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1",
		FW_SI_OPTION_LICENSE_KEY
	) );
	return is_string( $value ) ? trim( $value ) : '';
}

/**
 * Whether the plugin has an active license (key stored after successful API activation).
 * When false, the plugin shows the Unactivated view (register or paste key).
 * Reads key from DB on purpose so a refresh always sees the current state (no stale Redis).
 *
 * @return bool
 */
function fw_si_is_license_activated() {
	$key = fw_si_get_license_key_from_db();
	if ( $key !== '' ) {
		return true;
	}
	// Fallback when direct DB read is empty but update_option succeeded (some SQLite / Playground paths).
	$opt = get_option( FW_SI_OPTION_LICENSE_KEY, '' );
	$opt = is_string( $opt ) ? trim( $opt ) : '';
	if ( $opt !== '' ) {
		return true;
	}
	// Reload after activate may not see the option yet (object cache / different worker). Restore from transient.
	$stored = get_transient( 'fw_si_license_just_activated_key' );
	$stored = is_string( $stored ) ? trim( $stored ) : '';
	if ( $stored !== '' ) {
		fw_si_persist_license_key( $stored );
		delete_transient( 'fw_si_license_just_activated_key' );
		return true;
	}
	return false;
}

/**
 * Uncached GET /v1/usage. Optional one-shot transient from activate merges classification-only fields.
 *
 * Never return the activate blob as the full usage payload: activate may echo stale index_count
 * for the same X-Site-ID (domain) while the license is new — GET /v1/usage is authoritative for caps/counts.
 *
 * @return array|null
 */
function fw_si_fetch_usage_from_api_uncached() {
	$usage_extras_from_activate = null;
	$from_activate              = get_transient( 'fw_si_usage_from_activate' );
	if ( $from_activate !== false ) {
		delete_transient( 'fw_si_usage_from_activate' );
		if ( is_array( $from_activate ) ) {
			$usage_extras_from_activate = $from_activate;
		}
	}
	$key = get_option( FW_SI_OPTION_LICENSE_KEY, '' );
	$key = is_string( $key ) ? trim( $key ) : '';
	if ( $key === '' ) {
		return null;
	}
	// Use same site ID as config/index/query (defaults to this site's domain when Dev Site ID empty)
	$domain = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $domain === '' ) {
		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $domain ) ) {
			$domain = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '';
		}
		$domain = is_string( $domain ) ? $domain : '';
	}
	$base   = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
	$url    = rtrim( $base, '/' ) . '/v1/usage';
	$usage_headers = array(
		'X-Site-ID'     => $domain,
		'X-License-Key' => $key,
		'Accept'        => 'application/json',
	);
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$usage_headers = fw_si_merge_hmac_headers( $usage_headers, 'GET', $url );
	}
	$res    = wp_remote_get(
		$url,
		array(
			'timeout' => 15,
			'headers' => $usage_headers,
		)
	);
	if ( is_wp_error( $res ) ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_USAGE] wp_error site_id=' . $domain . ' err=' . $res->get_error_message() );
		return null;
	}
	$code = wp_remote_retrieve_response_code( $res );
	$body = wp_remote_retrieve_body( $res );
	$body_len = is_string( $body ) ? strlen( $body ) : 0;
	fw_si_plugin_diagnostic_log( '[FW_SI_USAGE] response site_id=' . $domain . ' code=' . $code . ' body_len=' . $body_len );
	$data = is_string( $body ) ? json_decode( $body, true ) : null;
	if ( $code === 401 || $code === 403 ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_USAGE] auth failure (401/403) site_id=' . $domain . ' code=' . $code );
		return array( 'invalid' => true );
	}
	if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
		return null;
	}
	// Merge activate-only classification keys if GET omitted them (do not take index_count from activate).
	if ( is_array( $usage_extras_from_activate ) ) {
		foreach ( array( 'index_capped_count', 'index_ineligible_count' ) as $extra_key ) {
			if ( ! array_key_exists( $extra_key, $data ) && array_key_exists( $extra_key, $usage_extras_from_activate ) ) {
				$data[ $extra_key ] = $usage_extras_from_activate[ $extra_key ];
			}
		}
	}
	return $data;
}

/**
 * Fetch usage from API GET /usage. Cached once per PHP request so admin_notices + settings page share one HTTP call.
 *
 * @param bool $force_refresh When true, ignore the per-request cache and call GET /v1/usage again (e.g. first call returned null).
 * @return array|null Associative array with query_usage, query_cap, query_pool_total, overage_block_size, overage_blocks_billed, usage_percent, next_reset, overage_blocks, index_cap, index_count, plan_name; or null on error; or array with 'invalid' => true on auth failure.
 */
function fw_si_fetch_usage_from_api( $force_refresh = false ) {
	static $fw_si_usage_req_cache = null;
	static $fw_si_usage_req_done  = false;
	if ( $force_refresh ) {
		$fw_si_usage_req_done  = false;
		$fw_si_usage_req_cache = null;
	}
	if ( $fw_si_usage_req_done ) {
		return $fw_si_usage_req_cache;
	}
	$fw_si_usage_req_done  = true;
	$fw_si_usage_req_cache = fw_si_fetch_usage_from_api_uncached();
	if ( is_array( $fw_si_usage_req_cache ) && empty( $fw_si_usage_req_cache['invalid'] ) && function_exists( 'fw_si_service_attribution_store' ) ) {
		fw_si_service_attribution_store( $fw_si_usage_req_cache );
	}
	if ( is_array( $fw_si_usage_req_cache ) && empty( $fw_si_usage_req_cache['invalid'] ) && function_exists( 'fw_si_attribution_check_sync' ) ) {
		fw_si_attribution_check_sync( $fw_si_usage_req_cache );
	}

	if ( is_array( $fw_si_usage_req_cache ) && isset( $fw_si_usage_req_cache['domain_type'] ) ) {
		$api_env = strtolower( trim( (string) $fw_si_usage_req_cache['domain_type'] ) );
		if ( $api_env === 'testing' ) { $api_env = 'dev'; }
		if ( in_array( $api_env, array( 'primary', 'stage', 'dev' ), true ) ) {
			$local_env = get_option( 'fw_si_site_env_type', '' );
			if ( $local_env !== $api_env ) {
				update_option( 'fw_si_site_env_type', $api_env, false );
				wp_cache_delete( 'fw_si_site_env_type', 'options' );
			}
		}
	}

	// Sec-7j: sync domain_locked from API.
	if ( is_array( $fw_si_usage_req_cache ) && isset( $fw_si_usage_req_cache['domain_locked'] ) ) {
		$api_locked = $fw_si_usage_req_cache['domain_locked'] ? '1' : '0';
		$local_locked = get_option( 'fw_si_domain_locked', '0' );
		if ( $local_locked !== $api_locked ) {
			update_option( 'fw_si_domain_locked', $api_locked, false );
			wp_cache_delete( 'fw_si_domain_locked', 'options' );
		}
	}

	return $fw_si_usage_req_cache;
}

/**
 * After index push or delta, align local options with GET /v1/usage (index_count, index_cap, plan_name).
 *
 * @return bool True if usage was fetched and applied (not invalid / not error).
 */
function fw_si_sync_local_index_stats_from_api() {
	if ( ! function_exists( 'fw_si_fetch_usage_from_api' ) ) {
		return false;
	}
	$usage = fw_si_fetch_usage_from_api();
	if ( ! is_array( $usage ) || ! empty( $usage['invalid'] ) ) {
		return false;
	}
	if ( isset( $usage['index_count'] ) && $usage['index_count'] !== '' && $usage['index_count'] !== null ) {
		$n = max( 0, (int) $usage['index_count'] );
		// ST-005: usage can lag the index write; do not wipe a known-good local count with a stale 0.
		$existing = (int) get_option( 'fw_si_api_indexed_url_count', 0 );
		if ( $n > 0 || $existing <= 0 ) {
			update_option( 'fw_si_api_indexed_url_count', $n, false );
			wp_cache_delete( 'fw_si_api_indexed_url_count', 'options' );
		}
	}
	if ( isset( $usage['index_cap'] ) && $usage['index_cap'] !== '' && $usage['index_cap'] !== null ) {
		$cap = max( 0, (int) $usage['index_cap'] );
		$cap_opt = defined( 'FW_SI_OPTION_TIER_URL_CAP' ) ? FW_SI_OPTION_TIER_URL_CAP : 'fw_si_tier_url_cap';
		update_option( $cap_opt, $cap, false );
		wp_cache_delete( $cap_opt, 'options' );
	}
	if ( isset( $usage['plan_name'] ) && is_string( $usage['plan_name'] ) && trim( $usage['plan_name'] ) !== '' ) {
		$plan_opt = defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ? FW_SI_OPTION_LICENSE_PLAN : 'fw_si_license_plan';
		$api_plan = trim( $usage['plan_name'] );
		$stored   = get_option( $plan_opt, '' );
		if ( $stored !== $api_plan ) {
			update_option( $plan_opt, $api_plan, false );
			wp_cache_delete( $plan_opt, 'options' );
		}
	}
	// Seed classification counts from API so the "not indexed" display is correct
	// immediately after activation (before a full reindex populates per-entry data).
	if ( function_exists( 'fw_si_store_index_classification_stats' ) ) {
		$inel_opt = defined( 'FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS' ) ? FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS : 'fw_si_last_index_ineligible_stats';
		$cap_opt  = defined( 'FW_SI_OPTION_LAST_INDEX_CAPPED_STATS' ) ? FW_SI_OPTION_LAST_INDEX_CAPPED_STATS : 'fw_si_last_index_capped_stats';
		if ( isset( $usage['index_ineligible_count'] ) && is_numeric( $usage['index_ineligible_count'] ) ) {
			$existing = get_option( $inel_opt, null );
			$has_entries = ( is_array( $existing ) && ! empty( $existing['entries'] ) && is_array( $existing['entries'] ) );
			if ( ! $has_entries ) {
				fw_si_store_index_classification_stats( $inel_opt, array(
					'count'   => max( 0, (int) $usage['index_ineligible_count'] ),
					'ids'     => array(),
					'entries' => array(),
				) );
			}
		}
		if ( isset( $usage['index_capped_count'] ) && is_numeric( $usage['index_capped_count'] ) ) {
			$at_plan_cap = function_exists( 'fw_si_index_is_at_current_plan_cap' )
				? fw_si_index_is_at_current_plan_cap()
				: false;
			if ( ! $at_plan_cap ) {
				// Blob/usage can still report a previous plan's capped count after an upgrade.
				if ( function_exists( 'fw_si_discard_stale_index_capped_stats_if_under_plan_cap' ) ) {
					fw_si_discard_stale_index_capped_stats_if_under_plan_cap();
				}
			} else {
				$existing    = get_option( $cap_opt, null );
				$has_entries = ( is_array( $existing ) && ! empty( $existing['entries'] ) && is_array( $existing['entries'] ) );
				if ( ! $has_entries ) {
					fw_si_store_index_classification_stats( $cap_opt, array(
						'count'   => max( 0, (int) $usage['index_capped_count'] ),
						'ids'     => array(),
						'entries' => array(),
					) );
				}
			}
		}
	}
	return true;
}

/**
 * Plan name from last successful activate response (e.g. "Free", "Growth").
 *
 * @return string
 */
function fw_si_get_license_plan_name() {
	$plan = get_option( FW_SI_OPTION_LICENSE_PLAN, '' );
	return is_string( $plan ) ? trim( $plan ) : '';
}
