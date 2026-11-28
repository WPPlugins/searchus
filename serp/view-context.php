<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Determine active SERP view
 * Supported views:
 * - all
 * - content
 * - media
 * - images
 * - products (future)
 * - videos
 * - documents
 * - audio
 */
function fw_si_get_serp_view(): string {
  // Empty view defaults later; allow products-only embeds to pick Shopping without ?view=.
  $raw_view = fw_si_public_query_string( 'view', '' );
  $view     = sanitize_key( is_string( $raw_view ) ? $raw_view : '' );

  $allowed = [
    'all',
    'content',
    'media',
    'images',
    'products',
    'videos',
    'documents',
    'audio',
  ];

  if ( $view !== '' && ! in_array( $view, $allowed, true ) ) {
    $view = 'all';
  }

  // Scoped embeds: default view (e.g. products-only → products). Also rewrite bare "all"
  // so All/Shopping are not duplicative for products-only.
  if ( function_exists( 'fw_si_get_active_search_embed' ) && function_exists( 'fw_si_search_embed_default_view' ) ) {
    $embed = fw_si_get_active_search_embed();
    if ( is_array( $embed ) && empty( $embed['include_all'] ) ) {
      $def = fw_si_search_embed_default_view( $embed );
      if ( $view === '' || ( $view === 'all' && $def !== 'all' && function_exists( 'fw_si_search_embed_is_products_only' ) && fw_si_search_embed_is_products_only( $embed ) ) ) {
        $view = $def;
      }
    }
  }

  if ( $view === '' ) {
    // Buying-intent price browse on a store → Shopping (POOL-21). Explicit ?view= stays.
    $view = ( function_exists( 'fw_si_should_default_serp_to_products' ) && fw_si_should_default_serp_to_products() )
      ? 'products'
      : 'all';
  }

  return in_array( $view, $allowed, true ) ? $view : 'all';
}

/**
 * Bare / filler money browse ("under $100", "everything under $100") on a site that sells products.
 * Default the SERP to Shopping; All / other tabs stay available if the shopper clicks them.
 *
 * @return bool
 */
function fw_si_should_default_serp_to_products(): bool {
  if ( ! in_array( 'product', (array) fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] ), true ) ) {
    return false;
  }
  if ( ! class_exists( 'WooCommerce', false ) ) {
    return false;
  }
  $counts = wp_count_posts( 'product' );
  $published = ( is_object( $counts ) && isset( $counts->publish ) ) ? (int) $counts->publish : 0;
  if ( $published < 1 ) {
    return false;
  }
  $q = '';
  if ( function_exists( 'fw_si_public_query_string' ) ) {
    $q = trim( (string) fw_si_public_query_string( 's', '' ) );
  }
  if ( $q === '' && isset( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $q = trim( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
  }
  if ( $q === '' || ! function_exists( 'fw_si_parse_query_price_constraints' ) || ! function_exists( 'fw_si_is_price_browse_leftover' ) ) {
    return false;
  }
  $pc = fw_si_parse_query_price_constraints( $q );
  if ( ! function_exists( 'fw_si_price_constraints_active' ) || ! fw_si_price_constraints_active( $pc ) ) {
    return false;
  }
  $leftover = isset( $pc['search_query'] ) ? (string) $pc['search_query'] : '';
  return fw_si_is_price_browse_leftover( $leftover );
}

/**
 * View helpers (compatibility layer)
 */

function fw_si_is_all_view(): bool {
  return fw_si_get_serp_view() === 'all';
}

function fw_si_is_media_view(): bool {
  return fw_si_get_serp_view() === 'media';
}

function fw_si_is_images_view(): bool {
  return fw_si_get_serp_view() === 'images';
}

function fw_si_is_content_view(): bool {
  return fw_si_get_serp_view() === 'content';
}

function fw_si_is_videos_view(): bool {
  return fw_si_get_serp_view() === 'videos';
}

function fw_si_is_documents_view(): bool {
  return fw_si_get_serp_view() === 'documents';
}

function fw_si_is_audio_view(): bool {
  return fw_si_get_serp_view() === 'audio';
}