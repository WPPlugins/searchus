<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Server-driven search language options (GET /v1/search-locales) + stored site choice (fw_si_config).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fallback when API is unreachable (must match allowed codes).
 *
 * @return array<int, array{code: string, label: string}>
 */
function fw_si_default_search_locales() {
	return [
		[
			'code'  => 'en',
			'label' => __( 'English', 'searchus' ),
		],
	];
}

/**
 * Fetch locale list from API (cached per site).
 *
 * @return array<int, array{code: string, label: string}>
 */
function fw_si_fetch_search_locales_from_api() {
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $site_id === '' || ! function_exists( 'fw_si_get_api_base_url' ) ) {
		return fw_si_default_search_locales();
	}
	$cache_key = 'fw_si_search_locales_' . md5( $site_id );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) && ! empty( $cached ) ) {
		return $cached;
	}
	$base = fw_si_get_api_base_url();
	if ( $base === '' ) {
		return fw_si_default_search_locales();
	}
	$url = rtrim( $base, '/' ) . '/v1/search-locales';
	$headers = [ 'X-Site-ID' => $site_id ];
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'GET', $url, '' );
	}
	$response = wp_remote_get(
		$url,
		[
			'timeout' => 15,
			'headers' => $headers,
		]
	);
	if ( is_wp_error( $response ) ) {
		return fw_si_default_search_locales();
	}
	$code = wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		return fw_si_default_search_locales();
	}
	$body    = wp_remote_retrieve_body( $response );
	$decoded = json_decode( $body, true );
	if ( ! is_array( $decoded ) || empty( $decoded['locales'] ) || ! is_array( $decoded['locales'] ) ) {
		return fw_si_default_search_locales();
	}
	$out = [];
	foreach ( $decoded['locales'] as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$c = isset( $row['code'] ) ? sanitize_key( (string) $row['code'] ) : '';
		if ( $c === '' ) {
			continue;
		}
		$label = isset( $row['label'] ) && is_string( $row['label'] ) ? sanitize_text_field( $row['label'] ) : $c;
		$out[] = [ 'code' => $c, 'label' => $label ];
	}
	if ( empty( $out ) ) {
		return fw_si_default_search_locales();
	}
	set_transient( $cache_key, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

/**
 * Locales to show in admin (API list or default).
 *
 * @return array<int, array{code: string, label: string}>
 */
function fw_si_get_search_locale_choices() {
	return fw_si_fetch_search_locales_from_api();
}

/**
 * Allowed locale codes for validation.
 *
 * @return string[]
 */
function fw_si_get_search_locale_choice_codes() {
	$codes = [];
	foreach ( fw_si_get_search_locale_choices() as $row ) {
		if ( ! empty( $row['code'] ) ) {
			$codes[] = $row['code'];
		}
	}
	return array_values( array_unique( $codes ) );
}

/**
 * Stored + validated search language for API requests (default en).
 *
 * @return string
 */
function fw_si_get_effective_search_content_locale() {
	$def = 'en';
	if ( function_exists( 'fw_si_config' ) ) {
		$v = fw_si_config( 'search_content_locale', $def );
		$v = is_string( $v ) ? sanitize_key( $v ) : $def;
	} else {
		$v = $def;
	}
	$allowed = fw_si_get_search_locale_choice_codes();
	if ( empty( $allowed ) ) {
		$allowed = [ 'en' ];
	}
	return in_array( $v, $allowed, true ) ? $v : $def;
}

/**
 * Add search_locale to index/reindex POST body from site settings.
 *
 * @param array<string, mixed> $body Request body (modified in place).
 */
function fw_si_append_search_locale_to_index_body( array &$body ) {
	$body['search_locale'] = fw_si_get_effective_search_content_locale();
}
