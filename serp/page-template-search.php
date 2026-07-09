<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Template Name: FunnelWon Search
 *
 * Page template for the Search page.
 * Renders theme header, payload-driven SERP content (query + view from URL), theme footer.
 * Used when the dedicated Search page is assigned this template.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Public search template; GET args display-only; template locals are not global hooks.

// Never run in admin (e.g. page builders including this file when editing the FW-Search page).
if ( is_admin() ) {
	return;
}

// Debug: log query state when template loads (remove after troubleshooting).
if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
	global $wp_query;
	fw_si_plugin_diagnostic_log( '[FW-Search template] is_404=' . ( isset( $wp_query->is_404 ) && $wp_query->is_404 ? '1' : '0' ) . ' is_page=' . ( is_page() ? '1' : '0' ) . ' queried_object_id=' . ( function_exists( 'get_queried_object_id' ) ? get_queried_object_id() : 'n/a' ) . ' found_posts=' . ( isset( $wp_query->found_posts ) ? (int) $wp_query->found_posts : 'n/a' ) . ' post_count=' . ( isset( $wp_query->post_count ) ? (int) $wp_query->post_count : 'n/a' ) );
}

get_header();

$raw_s = trim( sanitize_text_field( fw_si_public_query_string( 's', '' ) ) );
$fw_si_serp_query = ( $raw_s === '*' ) ? '*' : $raw_s;
$view  = sanitize_key( fw_si_public_query_string( 'view', 'all' ) );
$allowed_views = [ 'all', 'content', 'media', 'images', 'videos', 'documents', 'audio', 'products' ];
if ( ! in_array( $view, $allowed_views, true ) ) {
  $view = 'all';
}

$form_action = '';
if ( function_exists( 'fw_si_get_search_page_url' ) ) {
  $form_action = fw_si_get_search_page_url();
}

if ( function_exists( 'fw_si_render_serp_content_block' ) ) {
  fw_si_render_serp_content_block( $fw_si_serp_query, $view, $form_action !== '' ? $form_action : null );
}

// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

get_footer();
