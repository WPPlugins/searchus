<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * 404 recovery template.
 *
 * Renders theme header, "Page not found" message, and the payload-driven SERP
 * block with similar results. Branding slots (API-0) are output by the SERP block when the API returns them.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Public 404 recovery; GET params display-only; template locals are not global hooks.

// Signal that we're serving 404 recovery (so SERP assets enqueue even after is_404 is cleared).
$GLOBALS['fw_si_serving_404_recovery'] = true;

// So the theme renders full header/footer instead of a minimal 404 layout.
global $wp_query;
$fw_si_original_wp_query_backup = $wp_query;
$fw_si_header_wp_query_tmp      = null;
if ( $wp_query instanceof WP_Query ) {
	$wp_query->is_404 = false;
	// Some themes only output full header when viewing a "normal" page. Simulate home page so
	// is_front_page()/is_home() or similar return true and the theme renders full header/nav.
	$front_id = (int) get_option( 'page_on_front', 0 );
	if ( $front_id > 0 ) {
		$fw_si_header_wp_query_tmp = new WP_Query( array( 'page_id' => $front_id, 'post_type' => 'page' ) );
	} else {
		$fw_si_header_wp_query_tmp = new WP_Query( array( 'post_type' => 'post', 'posts_per_page' => 1, 'post_status' => 'publish' ) );
	}
	if ( $fw_si_header_wp_query_tmp && $fw_si_header_wp_query_tmp->have_posts() ) {
		$GLOBALS['wp_query'] = $fw_si_header_wp_query_tmp;
		$wp_query             = $fw_si_header_wp_query_tmp;
		$fw_si_header_wp_query_tmp->the_post();
	}
}

$fw_si_recovery_query = fw_si_derive_query_from_404_url();
$view  = sanitize_key( fw_si_public_query_string( 'view', 'all' ) );
$allowed_views = [ 'all', 'content', 'media', 'images', 'videos', 'products' ];
if ( ! in_array( $view, $allowed_views, true ) ) {
	$view = 'all';
}

$form_action = '';
if ( function_exists( 'fw_si_get_search_page_url' ) ) {
	$form_action = fw_si_get_search_page_url();
}
$form_action = $form_action !== '' ? $form_action : home_url( '/' );

/**
 * Allow themes/plugins to customize 404 recovery header.
 * - fw_si_404_recovery_header_handled: return true to skip our header (caller must output it).
 * - fw_si_404_recovery_header_name: return a name (e.g. 'full') to use get_header($name) instead of get_header().
 */
$header_handled = apply_filters( 'fw_si_404_recovery_header_handled', false );
if ( ! $header_handled ) {
	$header_name = apply_filters( 'fw_si_404_recovery_header_name', '' );
	get_header( $header_name !== '' ? sanitize_key( $header_name ) : '' );
	// Block themes: header.php may be minimal. Output the header template part so nav/logo show.
	if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() && function_exists( 'block_header_area' ) ) {
		block_header_area();
	}
}

// Restore original query so our content block runs in correct context.
$GLOBALS['wp_query'] = $fw_si_original_wp_query_backup;
if ( function_exists( 'wp_reset_postdata' ) ) {
	wp_reset_postdata();
}

if ( function_exists( 'fw_si_render_serp_content_block' ) ) {
	$payload = null;
	$recovery_h1 = '';
	$recovery_query_text = '';
	$hide_recovery_detail = false;
	if ( function_exists( 'fw_si_get_search_results' ) ) {
		$payload = fw_si_get_search_results(
			$fw_si_recovery_query,
			[
				'apply_result_control' => true,
				'context'              => 'smart404',
			]
		);
	}
	// Analytics: do not call fw_si_analytics_record_search here — fw_si_render_serp_content_block()
	// records smart404 searches once when it renders (avoids double count with preloaded payload).
	if ( is_array( $payload ) && function_exists( 'fw_si_build_smart404_h1' ) ) {
		$recovery_h1 = fw_si_build_smart404_h1( $fw_si_recovery_query, $payload );
	}
	if ( $recovery_h1 !== '' ) {
		$recovery_query_text = $recovery_h1;
	} else {
		$hide_recovery_detail = true;
	}
	fw_si_render_serp_content_block( $fw_si_recovery_query, $view, $form_action, true, $recovery_h1, $payload, $recovery_query_text, $hide_recovery_detail );
}

// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

get_footer();
