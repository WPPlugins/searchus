<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * URL tokens and weight for index-time use (e.g. zone weighting).
 * When url_depth_enabled: homepage (depth 0) → weight 1.0 (excluded from curve); depth 1 → 1.5, 2 → 1.0, 3+ → 0.5.
 * When url_depth_enabled off: all weights 1.0.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fw_si_get_url_tokens_with_weight( $post_id ) {

  $url = get_permalink( $post_id );
  if ( ! $url ) return [];

  $path_raw = wp_parse_url( $url, PHP_URL_PATH );
  $path     = trim( is_string( $path_raw ) ? $path_raw : '', '/' );

  $url_depth_on = function_exists( 'fw_si_config' ) && fw_si_config( 'url_depth_enabled', true );

  // Homepage (depth 0): weight 1.0 — excluded from URL depth curve; use Homepage Multiplier for the page.
  if ( $path === '' ) {
    return [
      'tokens' => fw_si_tokenize( get_bloginfo( 'name' ) ),
      'weight' => 1.0,
      'depth'  => 0,
    ];
  }

  $segments = array_values( array_filter( explode( '/', $path ) ) );
  $depth    = count( $segments );

  if ( ! $url_depth_on ) {
    $weight = 1.0;
  } elseif ( $depth === 1 ) {
    $weight = 1.5;
  } elseif ( $depth === 2 ) {
    $weight = 1.0;
  } else {
    $weight = 0.5;
  }

  $tokens = [];
  foreach ( $segments as $seg ) {
    $tokens = array_merge(
      $tokens,
      fw_si_tokenize( str_replace( '-', ' ', $seg ) )
    );
  }

  return [
    'tokens' => $tokens,
    'weight' => $weight,
    'depth'  => $depth,
  ];
}