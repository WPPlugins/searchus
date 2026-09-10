<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page-type and structural multipliers
 */

function fw_si_get_page_type_multiplier( $post_id ) {

  $post = get_post( $post_id );
  if ( ! $post ) {
    return 1.0;
  }

  $multiplier = 1.0;

  /**
   * Blog post multiplier
   */
  if ( $post->post_type === 'post' ) {
    $multiplier *= (float) fw_si_config( 'blog_multiplier' );
  }

  if ( $post->post_type === 'page' ) {
    $multiplier *= (float) fw_si_config( 'page_multiplier', 1 );
  }

  /**
   * Product multiplier (e.g. WooCommerce products)
   */
  if ( $post->post_type === 'product' ) {
    $multiplier *= (float) fw_si_config( 'product_multiplier' );
  }

  /**
   * Homepage boost
   */
  if ( fw_si_is_homepage( (int) $post_id ) ) {
    $multiplier *= (float) fw_si_config( 'homepage_boost' );
  }

  /**
   * URL depth (On/Off): hardcoded curve for depth 1+ only. Homepage excluded (handled above).
   */
  if ( ! fw_si_is_homepage( $post_id ) && fw_si_config( 'url_depth_enabled', true ) ) {
    $multiplier *= fw_si_get_url_depth_curve_multiplier( $post_id );
  }

  return $multiplier;
}

/**
 * Determine if a post ID is the site homepage
 */
function fw_si_is_homepage( int $post_id ): bool {
  return (int) get_option( 'page_on_front' ) === $post_id;
}

/**
 * URL depth curve multiplier (depth 1 → 1.5, 2 → 1.0, 3+ → 0.5). Homepage returns 1.0; call only when not homepage.
 */
function fw_si_get_url_depth_curve_multiplier( int $post_id ): float {

  $url = get_permalink( $post_id );
  if ( ! $url ) {
    return 1.0;
  }

  $path_raw = wp_parse_url( $url, PHP_URL_PATH );
  $path     = trim( is_string( $path_raw ) ? $path_raw : '', '/' );
  $depth = $path === '' ? 0 : ( substr_count( $path, '/' ) + 1 );

  if ( $depth <= 0 ) {
    return 1.0;
  }
  if ( $depth === 1 ) {
    return 1.5;
  }
  if ( $depth === 2 ) {
    return 1.0;
  }
  return 0.5;
}