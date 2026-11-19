<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Attribution HTML supplied by the SearchUs service, kept from the last API response that carried it
 * (search, usage or word list), so pages that make no API call can still show it.
 * The plugin holds no attribution of its own: when the service sends none (paid plans), none is shown.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const FW_SI_OPTION_SERVICE_ATTRIBUTION = 'fw_si_service_attribution';

/**
 * Stored attribution slots. live_place is where Predictive Search shows the live credit, as decided
 * by the service: 'footer' (dropdown footer) or 'above_input' (above the overlay's search box).
 *
 * @return array{below:string,under:string,live:string,live_place:string}
 */
function fw_si_service_attribution(): array {
	$saved = get_option( FW_SI_OPTION_SERVICE_ATTRIBUTION, [] );
	$saved = is_array( $saved ) ? $saved : [];
	return [
		'below'      => isset( $saved['below'] ) ? (string) $saved['below'] : '',
		'under'      => isset( $saved['under'] ) ? (string) $saved['under'] : '',
		'live'       => isset( $saved['live'] ) ? (string) $saved['live'] : '',
		'live_place' => isset( $saved['live_place'] ) ? fw_si_service_attribution_live_place( $saved['live_place'] ) : 'footer',
	];
}

/**
 * Known live credit placements; anything else falls back to the dropdown footer.
 *
 * @param mixed $value Placement from the service.
 */
function fw_si_service_attribution_live_place( $value ): string {
	return ( is_string( $value ) && $value === 'above_input' ) ? 'above_input' : 'footer';
}

/**
 * Stored attribution; when nothing has been stored yet, ask the service in the background
 * (GET /v1/usage via WP-Cron, not a billed search) so no visitor's page waits on the API.
 * Bots never trigger the request.
 *
 * @return array{below:string,under:string,live:string}
 */
function fw_si_service_attribution_ensure(): array {
	if ( get_option( FW_SI_OPTION_SERVICE_ATTRIBUTION, null ) === null
		&& ! get_transient( 'fw_si_attribution_retry' )
		&& ! ( function_exists( 'fw_si_is_bot_request' ) && fw_si_is_bot_request() ) ) {
		// Ask at most once an hour if the service is unreachable.
		set_transient( 'fw_si_attribution_retry', 1, HOUR_IN_SECONDS );
		if ( ! wp_next_scheduled( 'fw_si_attribution_fetch' ) ) {
			wp_schedule_single_event( time(), 'fw_si_attribution_fetch' );
		}
	}
	return fw_si_service_attribution();
}

/**
 * WP-Cron: fetch usage once; fw_si_fetch_usage_from_api() stores the attribution it carries.
 */
function fw_si_service_attribution_fetch(): void {
	if ( function_exists( 'fw_si_fetch_usage_from_api' ) ) {
		fw_si_fetch_usage_from_api();
	}
}
add_action( 'fw_si_attribution_fetch', 'fw_si_service_attribution_fetch' );

/**
 * Stored slots with the service's random box class blanked, for comparing two copies.
 *
 * @param array<string,string> $slots Attribution slots.
 * @return array<string,string>
 */
function fw_si_service_attribution_unclassed( array $slots ): array {
	foreach ( [ 'below', 'under', 'live' ] as $k ) {
		if ( isset( $slots[ $k ] ) ) {
			$slots[ $k ] = (string) preg_replace( '/^<div class="fw[0-9a-f]{6,32}"/', '<div class=""', $slots[ $k ] );
		}
	}
	return $slots;
}

/**
 * Keep the attribution from an API response. Only keys present in the response are updated,
 * so a response without attribution fields leaves the stored copy alone.
 *
 * @param mixed $data Decoded API response (query payload, usage, or word list payload).
 */
function fw_si_service_attribution_store( $data ): void {
	if ( ! is_array( $data ) ) {
		return;
	}
	$k_below  = 'branding_html_below_results';
	$k_under  = 'branding_html_under_search';
	$k_legacy = 'branding_html';
	$k_live   = 'branding_html_live';
	$has_slots = array_key_exists( $k_below, $data ) || array_key_exists( $k_under, $data );
	if ( ! $has_slots && ! array_key_exists( $k_legacy, $data ) && ! array_key_exists( $k_live, $data ) ) {
		return;
	}
	$cur = fw_si_service_attribution();
	$new = $cur;
	if ( $has_slots ) {
		$new['below'] = isset( $data[ $k_below ] ) ? trim( (string) $data[ $k_below ] ) : '';
		$new['under'] = isset( $data[ $k_under ] ) ? trim( (string) $data[ $k_under ] ) : '';
	}
	if ( array_key_exists( $k_legacy, $data ) && ( ! $has_slots || ( $new['below'] === '' && $new['under'] === '' ) ) ) {
		$legacy       = trim( (string) $data[ $k_legacy ] );
		$prominent    = isset( $data['branding_placement'] ) && $data['branding_placement'] === 'prominent_under_search';
		$new['below'] = $prominent ? '' : $legacy;
		$new['under'] = $prominent ? $legacy : '';
	}
	if ( array_key_exists( $k_live, $data ) ) {
		$new['live']       = trim( (string) $data[ $k_live ] );
		$new['live_place'] = fw_si_service_attribution_live_place( $data['branding_live_placement'] ?? 'footer' );
	} elseif ( $has_slots || array_key_exists( $k_legacy, $data ) ) {
		// Older service responses carry no live fields: keep today's footer credit.
		$new['live']       = $new['below'] !== '' ? $new['below'] : $new['under'];
		$new['live_place'] = 'footer';
	}
	// Saved even when empty (paid plans), so the background fetch is not repeated. The service sends a new
	// random box class on every response; a new class alone is saved at most once an hour, not on every search.
	$saved = get_option( FW_SI_OPTION_SERVICE_ATTRIBUTION, null );
	$stale = ! is_array( $saved ) || (int) ( $saved['at'] ?? 0 ) < time() - HOUR_IN_SECONDS;
	if ( $saved === null
		|| fw_si_service_attribution_unclassed( $new ) !== fw_si_service_attribution_unclassed( $cur )
		|| ( $new !== $cur && $stale ) ) {
		$new['at'] = time();
		update_option( FW_SI_OPTION_SERVICE_ATTRIBUTION, $new, true );
	}
}
