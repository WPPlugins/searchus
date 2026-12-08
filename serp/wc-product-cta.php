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
 * Buy Now destination from Ecommerce → WooCommerce.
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
 * The words the results page's results are for when the service fixed the spelling ("rad bakpac" shown as red
 * backpacks), so options and photos match them. Set by the results page; '' means what was typed.
 *
 * @param string|null $set Words to use, or null to read.
 * @return string
 */
function fw_si_wc_serp_results_query( ?string $set = null ): string {
  static $query = '';
  if ( $set !== null ) {
    $query = $set;
  }
  return $query;
}

/**
 * Current public search query string for SERP (color preselect, etc.).
 */
function fw_si_wc_get_serp_search_query(): string {
  $fixed = fw_si_wc_serp_results_query();
  if ( $fixed !== '' ) {
    return $fixed;
  }
  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public SERP ?s= read-only.
  if ( isset( $_GET['s'] ) ) {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    return sanitize_text_field( wp_unslash( (string) $_GET['s'] ) );
  }
  if ( function_exists( 'get_search_query' ) ) {
    return (string) get_search_query( false );
  }
  return '';
}

/**
 * Color tokens in a search query → WooCommerce option slugs (variant alias map).
 *
 * @param string $query Search query.
 * @return array<string,true> Map of color slug => true.
 */
function fw_si_wc_query_color_slugs( string $query ): array {
  if ( $query === '' || ! function_exists( 'fw_si_wc_query_variant_option_slugs' ) ) {
    return [];
  }
  $wanted = fw_si_wc_query_variant_option_slugs( $query );
  /**
   * Filter color-like option slugs detected from a SERP query.
   *
   * @param array<string,true> $wanted Slug map.
   * @param string             $query  Original query.
   */
  $wanted = apply_filters( 'fw_si_wc_query_color_slugs', $wanted, $query );
  return is_array( $wanted ) ? $wanted : [];
}

/**
 * Size / option tokens in a search query → attribute slugs (variant alias map).
 *
 * @param string $query Search query.
 * @return array<string,true> Map of size slug => true.
 */
function fw_si_wc_query_size_slugs( string $query ): array {
  if ( $query === '' || ! function_exists( 'fw_si_wc_query_variant_option_slugs' ) ) {
    return [];
  }
  $wanted = fw_si_wc_query_variant_option_slugs( $query );
  /**
   * Filter size-like option slugs detected from a SERP query for variation preselect.
   *
   * @param array<string,true> $wanted Slug map.
   * @param string             $query  Original query.
   */
  $wanted = apply_filters( 'fw_si_wc_query_size_slugs', $wanted, $query );
  return is_array( $wanted ) ? $wanted : [];
}

/**
 * Whether an attribute key is color-like (variation preselect / filtering helpers).
 */
/**
 * Category ids on a product, including parents, so a pin on Shoes matches a running shoe filed under the child.
 *
 * @return list<int>
 */
function fw_si_wc_product_cat_ids( int $product_id ): array {
  $ids = $product_id > 0 ? wp_get_post_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] ) : [];
  if ( ! is_array( $ids ) ) {
    return [];
  }
  $all = [];
  foreach ( $ids as $id ) {
    $id = (int) $id;
    if ( $id <= 0 ) {
      continue;
    }
    $all[] = $id;
    foreach ( get_ancestors( $id, 'product_cat' ) as $anc ) {
      $all[] = (int) $anc;
    }
  }
  return array_values( array_unique( $all ) );
}

/**
 * Colors and sizes the typed pairs assign to this product.
 * Null when the search isn't grouped (the card uses every color word, as before).
 * An empty color map means the dropdown stays on "Select Color".
 *
 * @return array{color:array<string,true>,size:array<string,true>}|null
 */
function fw_si_wc_grouped_preselect( int $product_id ): ?array {
  $groups = $GLOBALS['fw_si_facet_groups'] ?? null;
  $pins   = $GLOBALS['fw_si_facet_pins'] ?? null;
  if ( ! is_array( $groups ) || $groups === [] || ! is_array( $pins ) ) {
    return null;
  }
  $mine = array_fill_keys( fw_si_wc_product_cat_ids( $product_id ), true );
  $color = [];
  $size  = [];
  foreach ( $pins as $key => $where ) {
    if ( ! is_array( $where ) ) {
      continue;
    }
    $hit = false;
    foreach ( $where as $cid ) {
      if ( isset( $mine[ (int) $cid ] ) ) {
        $hit = true;
        break;
      }
    }
    if ( ! $hit || ! is_string( $key ) ) {
      continue;
    }
    if ( preg_match( '/^attr:pa_colou?r:(.+)$/', $key, $m ) ) {
      $color[ strtolower( $m[1] ) ] = true;
    } elseif ( preg_match( '/^size_(?:apparel|footwear|hat):(.+)$/', $key, $m ) ) {
      $size[ strtolower( $m[1] ) ] = true;
    }
  }
  return [ 'color' => $color, 'size' => $size ];
}

function fw_si_wc_attr_key_is_color( string $key ): bool {
  $k = strtolower( $key );
  return ( strpos( $k, 'color' ) !== false || strpos( $k, 'colour' ) !== false );
}

/**
 * Whether an attribute key is size-like.
 */
function fw_si_wc_attr_key_is_size( string $key ): bool {
  $k = strtolower( $key );
  return ( strpos( $k, 'size' ) !== false );
}

/**
 * Whether a variation option slug is among the wanted preselect slugs (case / numeric tolerant).
 *
 * @param array<string,true> $wanted Slug => true.
 * @param string             $slug   Variation option slug.
 */
function fw_si_wc_wanted_has_slug( array $wanted, string $slug ): bool {
  if ( $slug === '' || $wanted === [] ) {
    return false;
  }
  if ( ! empty( $wanted[ $slug ] ) ) {
    return true;
  }
  $low = strtolower( $slug );
  foreach ( $wanted as $key => $_true ) {
    $key = (string) $key;
    if ( $key === '' ) {
      continue;
    }
    if ( strtolower( $key ) === $low ) {
      return true;
    }
    if ( is_numeric( $key ) && is_numeric( $slug ) && (float) $key === (float) $slug ) {
      return true;
    }
  }
  return false;
}

/**
 * Add-to-cart URL for Buy Now (simple product or variation ID) when destination is configured.
 *
 * @param int                    $add_to_cart_id Product or variation post ID for add-to-cart.
 * @param WC_Product|object|null $product        Optional product (for filters).
 * @param string|null            $destination    checkout|cart|off; null = results-page setting.
 */
function fw_si_wc_get_buy_now_url( int $add_to_cart_id, $product = null, ?string $destination = null ): string {
  if ( $destination === null ) {
    $destination = fw_si_wc_get_serp_buy_now_destination();
  }
  if ( $add_to_cart_id <= 0 || $destination === 'off' ) {
    return '';
  }

  $base = '';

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

  $url = add_query_arg( [ 'add-to-cart' => $add_to_cart_id ], $base );

  /**
   * Filter Buy Now URL for a WooCommerce product or variation.
   *
   * @param string                 $url            Add-to-cart URL.
   * @param int                    $add_to_cart_id Product or variation ID.
   * @param WC_Product|object|null $product        WooCommerce product when available.
   */
  return (string) apply_filters( 'fw_si_wc_buy_now_url', $url, $add_to_cart_id, $product );
}

/**
 * Build in-stock variation matrix for SERP dropdowns (variable products only).
 * Only purchasable, in-stock variations are included so UI never lists OOS combos.
 *
 * @param WC_Product|object $product   Variable product.
 * @param int               $parent_id Parent product ID.
 * @param string            $query     Search query (color preselect).
 * @return array<string,mixed>|null Matrix for JSON, or null if not usable.
 */
function fw_si_wc_build_serp_variation_matrix( $product, int $parent_id, string $query = '' ): ?array {
  if ( $parent_id <= 0 || ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
    return null;
  }
  if ( ! method_exists( $product, 'get_available_variations' ) || ! method_exists( $product, 'get_variation_attributes' ) ) {
    return null;
  }

  $var_attrs = $product->get_variation_attributes();
  if ( ! is_array( $var_attrs ) || $var_attrs === [] ) {
    return null;
  }

  // Stable attribute order: color-like first, size-like second, then the rest.
  $attr_keys = array_keys( $var_attrs );
  usort(
    $attr_keys,
    static function ( $a, $b ) {
      $rank = static function ( $k ) {
        $k = strtolower( (string) $k );
        if ( strpos( $k, 'color' ) !== false || strpos( $k, 'colour' ) !== false ) {
          return 0;
        }
        if ( strpos( $k, 'size' ) !== false ) {
          return 1;
        }
        return 2;
      };
      $ra = $rank( $a );
      $rb = $rank( $b );
      if ( $ra === $rb ) {
        return strcmp( (string) $a, (string) $b );
      }
      return $ra <=> $rb;
    }
  );

  $attributes = [];
  foreach ( $attr_keys as $tax ) {
    $tax = (string) $tax;
    if ( $tax === '' ) {
      continue;
    }
    $label = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $tax ) : $tax;
    $attributes[] = [
      'key'   => $tax,
      'label' => is_string( $label ) && $label !== '' ? $label : $tax,
    ];
  }
  if ( $attributes === [] ) {
    return null;
  }

  $available = $product->get_available_variations();
  if ( ! is_array( $available ) ) {
    $available = [];
  }

  $variations = [];
  foreach ( $available as $row ) {
    if ( ! is_array( $row ) ) {
      continue;
    }
    $vid = isset( $row['variation_id'] ) ? (int) $row['variation_id'] : 0;
    if ( $vid <= 0 ) {
      continue;
    }
    // Prefer live product checks over array flags.
    $v_prod = function_exists( 'wc_get_product' ) ? wc_get_product( $vid ) : null;
    if ( $v_prod ) {
      if ( ! $v_prod->is_in_stock() || ! $v_prod->is_purchasable() ) {
        continue;
      }
    } else {
      if ( empty( $row['is_in_stock'] ) || empty( $row['is_purchasable'] ) ) {
        continue;
      }
    }

    $raw_attrs = isset( $row['attributes'] ) && is_array( $row['attributes'] ) ? $row['attributes'] : [];
    $attrs     = [];
    $labels    = [];
    $complete  = true;
    foreach ( $attributes as $adef ) {
      $key  = $adef['key'];
      $slug = '';
      // WC keys attributes as attribute_pa_color or attribute_Color.
      $candidates = [
        'attribute_' . $key,
        'attribute_' . sanitize_title( $key ),
        $key,
      ];
      foreach ( $candidates as $ck ) {
        if ( isset( $raw_attrs[ $ck ] ) && (string) $raw_attrs[ $ck ] !== '' ) {
          $slug = sanitize_title( (string) $raw_attrs[ $ck ] );
          break;
        }
      }
      if ( $slug === '' && $v_prod && method_exists( $v_prod, 'get_attributes' ) ) {
        $vattrs = $v_prod->get_attributes();
        if ( is_array( $vattrs ) ) {
          $slug_raw = isset( $vattrs[ $key ] ) ? (string) $vattrs[ $key ] : '';
          if ( $slug_raw === '' ) {
            foreach ( $vattrs as $vk => $vv ) {
              if ( sanitize_title( (string) $vk ) === sanitize_title( $key ) ) {
                $slug_raw = (string) $vv;
                break;
              }
            }
          }
          $slug = sanitize_title( $slug_raw );
        }
      }
      if ( $slug === '' ) {
        $complete = false;
        break;
      }
      $attrs[ $key ] = $slug;
      $disp          = $slug;
      if ( taxonomy_exists( $key ) ) {
        $term = get_term_by( 'slug', $slug, $key );
        if ( $term && ! is_wp_error( $term ) && ! empty( $term->name ) ) {
          $disp = (string) $term->name;
        }
      } else {
        $disp = ucwords( str_replace( [ '-', '_' ], ' ', $slug ) );
      }
      $labels[ $key ] = $disp;
    }
    if ( ! $complete ) {
      continue;
    }

    $price_text = '';
    $price_num  = null;
    if ( $v_prod ) {
      $active_price = $v_prod->get_price();
      if ( $active_price !== '' && $active_price !== null ) {
        $price_num = (float) $active_price;
        if ( function_exists( 'wc_price' ) ) {
          $price_text = trim( wp_strip_all_tags( function_exists( 'fw_si_decode_extracted_text' ) ? fw_si_decode_extracted_text( (string) wc_price( $active_price ) ) : (string) wc_price( $active_price ) ) );
        }
      }
    }

    $image = '';
    if ( ! empty( $row['image']['src'] ) && is_string( $row['image']['src'] ) ) {
      $image = $row['image']['src'];
    } elseif ( $v_prod ) {
      $img_id = (int) $v_prod->get_image_id();
      if ( $img_id > 0 ) {
        $src = wp_get_attachment_image_url( $img_id, 'woocommerce_thumbnail' );
        if ( is_string( $src ) && $src !== '' ) {
          $image = $src;
        }
      }
    }

    $buy_url = fw_si_wc_get_buy_now_url( $vid, $v_prod ? $v_prod : $product );
    if ( $buy_url === '' ) {
      continue;
    }

    $variations[] = [
      'id'         => $vid,
      'attrs'      => $attrs,
      'labels'     => $labels,
      'price'      => $price_num,
      'price_text' => $price_text,
      'image'      => $image,
      'buy_url'    => $buy_url,
    ];
  }

  if ( $variations === [] ) {
    return null;
  }

  $preselect = [];
  $wanted_color   = [];
  $wanted_options = [];
  // Pool response: service already named the option slugs per product. Do not re-parse the query (N2).
  // Empty row for this product falls through so drawer chips still preselect (pa_shoe-size 13).
  $api_map = $GLOBALS['fw_si_api_preselect'] ?? null;
  $api_row = [];
  if ( is_array( $api_map ) && isset( $api_map[ (string) $parent_id ] ) && is_array( $api_map[ (string) $parent_id ] ) ) {
    $api_row = $api_map[ (string) $parent_id ];
  }
  $from_api = false;
  foreach ( $api_row as $api_key => $api_slug ) {
    $api_key  = (string) $api_key;
    $api_slug = (string) $api_slug;
    if ( $api_key === '' || $api_slug === '' ) {
      continue;
    }
    $from_api = true;
    if ( $api_key === 'size' || fw_si_wc_attr_key_is_size( $api_key ) ) {
      $wanted_options[ $api_slug ] = true;
    } elseif ( fw_si_wc_attr_key_is_color( $api_key ) ) {
      $wanted_color[ $api_slug ] = true;
    } else {
      $wanted_options[ $api_slug ] = true;
    }
  }
  if ( ! $from_api ) {
    $grouped = fw_si_wc_grouped_preselect( $parent_id );
    if ( is_array( $grouped ) ) {
      // Typed multi-cat pins (N5). Chip-only sizes still merge from facets below —
      // otherwise "cheapest waterproof boots" + Shoe Size 13 leaves Select Shoe Size.
      $wanted_color   = $grouped['color'];
      $wanted_options = $grouped['size'];
    }
    // Shopping drawer / filter chips (attrs like pa_shoe-size, size_footwear, …).
    // Merged on top of grouped pins so chip Apply matches typed "size 10" preselect.
    $facet_sel   = function_exists( 'fw_si_parse_product_facet_selection' ) ? fw_si_parse_product_facet_selection() : [];
    $from_facets = false;
    if ( ! empty( $facet_sel['attrs'] ) && is_array( $facet_sel['attrs'] ) ) {
      foreach ( $facet_sel['attrs'] as $facet_tax => $facet_slugs ) {
        if ( ! is_array( $facet_slugs ) ) {
          continue;
        }
        $is_color = fw_si_wc_attr_key_is_color( (string) $facet_tax );
        foreach ( $facet_slugs as $facet_slug ) {
          $facet_slug = (string) $facet_slug;
          if ( $facet_slug === '' ) {
            continue;
          }
          $from_facets = true;
          if ( $is_color ) {
            $wanted_color[ $facet_slug ] = true;
          } else {
            $wanted_options[ $facet_slug ] = true;
          }
        }
      }
    }
    foreach ( [ 'size_apparel', 'size_footwear', 'size_hat' ] as $size_key ) {
      if ( empty( $facet_sel[ $size_key ] ) || ! is_array( $facet_sel[ $size_key ] ) ) {
        continue;
      }
      foreach ( $facet_sel[ $size_key ] as $facet_slug ) {
        $facet_slug = (string) $facet_slug;
        if ( $facet_slug !== '' ) {
          $from_facets = true;
          $wanted_options[ $facet_slug ] = true;
        }
      }
    }
    if ( ! $from_facets && ! is_array( $grouped ) ) {
      $wanted_color   = fw_si_wc_query_color_slugs( $query );
      // Same alias map as colors: any buyable variation option the query named (size, storage, material, …).
      $wanted_options = fw_si_wc_query_size_slugs( $query );
    } else {
      // Facets/pins win on the drawer (N5), but typed variation words must still preselect.
      // A Roast chip ("blonde") is not a Size/Grind dim — without this merge,
      // "willow blonde espresso" leaves Grind on "Select Grind" and "1 pound" never picks 1 lb.
      foreach ( fw_si_wc_query_color_slugs( $query ) as $slug => $_true ) {
        $slug = (string) $slug;
        if ( $slug !== '' ) {
          $wanted_color[ $slug ] = true;
        }
      }
      foreach ( fw_si_wc_query_size_slugs( $query ) as $slug => $_true ) {
        $slug = (string) $slug;
        if ( $slug !== '' ) {
          $wanted_options[ $slug ] = true;
        }
      }
    }
  }

  // Color first (drives variation thumbnail matching).
  if ( $wanted_color !== [] ) {
    foreach ( $attributes as $adef ) {
      $key = $adef['key'];
      if ( ! fw_si_wc_attr_key_is_color( $key ) ) {
        continue;
      }
      foreach ( $variations as $v ) {
        $slug = isset( $v['attrs'][ $key ] ) ? (string) $v['attrs'][ $key ] : '';
        if ( $slug !== '' && fw_si_wc_wanted_has_slug( $wanted_color, $slug ) ) {
          $preselect[ $key ] = $slug;
          break 2;
        }
      }
    }
  }

  // Any other buyable variation attribute the query/filters named (size, storage, material, …).
  // Only set a dim when an in-stock variation also satisfies already-chosen preselect dims.
  if ( $wanted_options !== [] ) {
    foreach ( $attributes as $adef ) {
      $key = isset( $adef['key'] ) ? (string) $adef['key'] : '';
      if ( $key === '' || isset( $preselect[ $key ] ) || fw_si_wc_attr_key_is_color( $key ) ) {
        continue;
      }
      $found = '';
      foreach ( $variations as $v ) {
        if ( ! is_array( $v['attrs'] ?? null ) ) {
          continue;
        }
        $ok = true;
        foreach ( $preselect as $pk => $pv ) {
          if ( (string) ( $v['attrs'][ $pk ] ?? '' ) !== (string) $pv ) {
            $ok = false;
            break;
          }
        }
        if ( ! $ok ) {
          continue;
        }
        $slug = isset( $v['attrs'][ $key ] ) ? (string) $v['attrs'][ $key ] : '';
        if ( $slug !== '' && fw_si_wc_wanted_has_slug( $wanted_options, $slug ) ) {
          $found = $slug;
          break;
        }
      }
      if ( $found !== '' ) {
        $preselect[ $key ] = $found;
      }
    }
  }

  return [
    'product_id'   => $parent_id,
    'attributes'   => $attributes,
    'variations'   => $variations,
    'preselect'    => $preselect,
    'buy_label'    => __( 'Buy Now', 'searchus' ),
    'choose_label' => __( 'Select options', 'searchus' ),
  ];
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
    'product_cta_label'       => '',
    'product_variations'      => null,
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
    'product_cta_label'       => '',
    'product_variations'      => null,
  ];

  // Hard OOS only. External/grouped parents are never "purchasable" in Woo for add-to-cart;
  // stock still gates them; grouped falls through to view_product below.
  if ( ! $in_stock ) {
    return $meta;
  }
  if ( ! $purchasable && ! in_array( $product_type, [ 'external', 'grouped' ], true ) ) {
    return $meta;
  }

  if ( $product_type === 'external' ) {
    $external_url = (string) $product->get_product_url();
    if ( $external_url !== '' ) {
      $meta['product_cta']       = 'external';
      $meta['product_cta_url']   = $external_url;
      $meta['product_cta_label'] = method_exists( $product, 'get_button_text' ) ? wp_strip_all_tags( (string) $product->get_button_text() ) : '';
    } else {
      $meta['product_cta'] = 'view_product';
    }
    return $meta;
  }

  if ( $product_type === 'grouped' ) {
    $meta['product_cta'] = 'view_product';
    return $meta;
  }

  if ( $product_type === 'variable' ) {
    $query   = fw_si_wc_get_serp_search_query();
    $matrix  = fw_si_wc_build_serp_variation_matrix( $product, $post_id, $query );
    if ( is_array( $matrix ) && ! empty( $matrix['variations'] ) ) {
      $meta['product_variations'] = $matrix;
      $meta['product_cta']        = 'choose_variation';
      // Prefer a matching variation image from query (red, etc.).
      if ( ! empty( $matrix['preselect'] ) && is_array( $matrix['preselect'] ) ) {
        foreach ( $matrix['variations'] as $vrow ) {
          if ( ! is_array( $vrow ) || empty( $vrow['attrs'] ) || empty( $vrow['image'] ) ) {
            continue;
          }
          $ok = true;
          foreach ( $matrix['preselect'] as $ak => $av ) {
            if ( (string) ( $vrow['attrs'][ $ak ] ?? '' ) !== (string) $av ) {
              $ok = false;
              break;
            }
          }
          if ( $ok ) {
            // Informational only; JS may still update after full selection.
            $meta['product_price_text'] = (string) ( $vrow['price_text'] ?? $price_text );
            break;
          }
        }
      }
      return $meta;
    }
    // Variable but no in-stock combinations → view product only.
    $meta['product_cta'] = 'view_product';
    return $meta;
  }

  if ( $product_type === 'variation' ) {
    // Variation rows in index are uncommon; treat like simple with own ID.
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

/**
 * Prefer a product variation thumbnail that matches a color word in the search query.
 * Example: "red running shoes" → red color variation image when that variation has a thumb.
 * Falls back to 0 so callers use the parent featured image.
 *
 * @param int    $product_id Product post ID.
 * @param string $query      Current search query string.
 * @return int Attachment ID, or 0.
 */
function fw_si_serp_product_color_matched_thumb_id( int $product_id, string $query ): int {
  if ( $product_id <= 0 || $query === '' || ! function_exists( 'wc_get_product' ) ) {
    return 0;
  }
  $product = wc_get_product( $product_id );
  if ( ! $product ) {
    return 0;
  }

  $grouped = fw_si_wc_grouped_preselect( $product_id );
  $wanted  = is_array( $grouped ) ? $grouped['color'] : fw_si_wc_query_color_slugs( $query );
  if ( ! $wanted ) {
    return 0;
  }

  $children = $product->is_type( 'variable' ) && method_exists( $product, 'get_children' )
    ? $product->get_children()
    : array();
  if ( ! is_array( $children ) || ! $children ) {
    return 0;
  }

  foreach ( $children as $vid ) {
    $vid = (int) $vid;
    if ( $vid <= 0 ) {
      continue;
    }
    $color_slug = sanitize_title( (string) get_post_meta( $vid, 'attribute_pa_color', true ) );
    if ( $color_slug === '' || empty( $wanted[ $color_slug ] ) ) {
      continue;
    }
    $img = (int) get_post_thumbnail_id( $vid );
    if ( $img > 0 ) {
      return $img;
    }
  }

  return 0;
}

