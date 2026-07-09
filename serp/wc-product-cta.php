<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * WooCommerce product CTA metadata (index + live SERP refresh).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * True when WooCommerce has a published store page that is not the site homepage fallback.
 *
 * @param string $page WooCommerce page key (checkout, cart, shop, myaccount).
 */
function fw_si_wc_is_valid_store_page( string $page ): bool {
  if ( ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'wc_get_page_permalink' ) ) {
    return false;
  }

  $page_id = wc_get_page_id( $page );
  if ( $page_id <= 0 ) {
    return false;
  }

  if ( get_post_status( $page_id ) !== 'publish' ) {
    return false;
  }

  $permalink = wc_get_page_permalink( $page );
  if ( ! is_string( $permalink ) || $permalink === '' ) {
    return false;
  }

  // wc_get_page_permalink() falls back to home_url() when the page is missing.
  if ( untrailingslashit( $permalink ) === untrailingslashit( home_url( '/' ) ) ) {
    return false;
  }

  return true;
}

/**
 * Buy Now destination from SERP > Layout > Ecommerce Config.
 */
function fw_si_wc_get_serp_buy_now_destination(): string {
  $dest = function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_wc_buy_now_destination', 'checkout' ) : 'checkout';
  $dest = sanitize_key( (string) $dest );
  if ( ! in_array( $dest, [ 'checkout', 'cart', 'off' ], true ) ) {
    return 'checkout';
  }
  return $dest;
}

/**
 * Add-to-cart URL for Buy Now when checkout or cart pages are configured.
 *
 * @param int                    $post_id Product post ID.
 * @param WC_Product|object|null $product Optional product (for filters).
 */
function fw_si_wc_get_buy_now_url( int $post_id, $product = null ): string {
  if ( $post_id <= 0 || fw_si_wc_get_serp_buy_now_destination() === 'off' ) {
    return '';
  }

  $destination = fw_si_wc_get_serp_buy_now_destination();
  $base        = '';

  if ( $destination === 'checkout' ) {
    if ( fw_si_wc_is_valid_store_page( 'checkout' ) && function_exists( 'wc_get_checkout_url' ) ) {
      $base = wc_get_checkout_url();
    } elseif ( fw_si_wc_is_valid_store_page( 'cart' ) && function_exists( 'wc_get_cart_url' ) ) {
      $base = wc_get_cart_url();
    }
  } elseif ( fw_si_wc_is_valid_store_page( 'cart' ) && function_exists( 'wc_get_cart_url' ) ) {
    $base = wc_get_cart_url();
  }

  if ( ! is_string( $base ) || $base === '' ) {
    return '';
  }

  $url = add_query_arg( [ 'add-to-cart' => $post_id ], $base );

  /**
   * Filter Buy Now URL for a WooCommerce simple product.
   *
   * @param string                 $url     Add-to-cart URL.
   * @param int                    $post_id Product post ID.
   * @param WC_Product|object|null $product WooCommerce product when available.
   */
  return (string) apply_filters( 'fw_si_wc_buy_now_url', $url, $post_id, $product );
}

/**
 * Build product button CTA fields from a WooCommerce product object.
 *
 * @param WC_Product|object|null $product WooCommerce product.
 * @param int                    $post_id Product post ID.
 * @return array<string,mixed>
 */
function fw_si_wc_build_product_cta_meta( $product, int $post_id ): array {
  $empty = [
    'product_type'            => '',
    'product_price_text'      => '',
    'product_in_stock'        => false,
    'product_purchasable'     => false,
    'product_is_variable'     => false,
    'product_buy_now_enabled' => false,
    'product_buy_now_url'     => '',
    'product_cta'             => 'out_of_stock',
    'product_cta_url'         => '',
  ];

  if ( ! is_object( $product ) || ! method_exists( $product, 'get_type' ) ) {
    return $empty;
  }

  $product_type = (string) $product->get_type();
  $is_variable  = in_array( $product_type, [ 'variable', 'variation' ], true );
  $in_stock     = (bool) $product->is_in_stock();
  $purchasable  = (bool) $product->is_purchasable();
  $active_price = $product->get_price();
  $price_text   = '';
  if ( $active_price !== '' && $active_price !== null && function_exists( 'wc_price' ) ) {
    $price_text = trim( wp_strip_all_tags( fw_si_decode_extracted_text( (string) wc_price( $active_price ) ) ) );
  }

  $meta = [
    'product_type'            => $product_type,
    'product_price_text'      => $price_text,
    'product_in_stock'        => $in_stock,
    'product_purchasable'     => $purchasable,
    'product_is_variable'     => $is_variable,
    'product_buy_now_enabled' => false,
    'product_buy_now_url'     => '',
    'product_cta'             => 'out_of_stock',
    'product_cta_url'         => '',
  ];

  if ( ! $in_stock || ! $purchasable ) {
    return $meta;
  }

  if ( $product_type === 'external' ) {
    $external_url = (string) $product->get_product_url();
    if ( $external_url !== '' ) {
      $meta['product_cta']     = 'external';
      $meta['product_cta_url'] = $external_url;
    } else {
      $meta['product_cta'] = 'view_product';
    }
    return $meta;
  }

  if ( in_array( $product_type, [ 'variable', 'variation', 'grouped' ], true ) ) {
    $meta['product_cta'] = 'view_product';
    return $meta;
  }

  if ( $product_type === 'simple' ) {
    $buy_url = fw_si_wc_get_buy_now_url( $post_id, $product );
    if ( $buy_url !== '' ) {
      $meta['product_cta']             = 'buy_now';
      $meta['product_cta_url']         = $buy_url;
      $meta['product_buy_now_enabled'] = true;
      $meta['product_buy_now_url']     = $buy_url;
      return $meta;
    }
    $meta['product_cta'] = 'view_product';
    return $meta;
  }

  $meta['product_cta'] = 'view_product';
  return $meta;
}

/**
 * Live WooCommerce stock/purchasability for products on the current SERP page.
 *
 * @param array<int,array<string,mixed>> $serp_display Built SERP rows.
 * @return array<int,array<string,mixed>> post_id => CTA meta overrides.
 */
function fw_si_serp_collect_live_product_cta_overrides( array $serp_display ): array {
  if ( ! function_exists( 'wc_get_product' ) ) {
    return [];
  }

  $overrides = [];
  foreach ( $serp_display as $row ) {
    if ( ! is_array( $row ) || ( $row['type'] ?? '' ) !== 'post' ) {
      continue;
    }
    $post = $row['post'] ?? null;
    if ( ! $post instanceof WP_Post || $post->post_type !== 'product' ) {
      continue;
    }
    $post_id = (int) $post->ID;
    if ( $post_id <= 0 || isset( $overrides[ $post_id ] ) ) {
      continue;
    }

    $product = wc_get_product( $post_id );
    $overrides[ $post_id ] = fw_si_wc_build_product_cta_meta( $product, $post_id );
  }

  return $overrides;
}
