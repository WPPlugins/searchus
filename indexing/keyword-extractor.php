<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================
   KEYWORD EXTRACTION
========================================================= */

/**
 * Strip all shortcode-like tags from HTML (any plugin/theme). Used before DOM/tokenization so raw
 * shortcodes (e.g. [elfsight_pricing_table id="27"], [vc_row], [wpb_text_column]) never appear in
 * content_block_text or tokens. Name must start with a letter to avoid stripping citations like [1].
 *
 * @param string $html Raw HTML that may contain shortcodes.
 * @return string HTML with shortcode tags removed.
 */
function fw_si_strip_all_shortcodes_from_html( string $html ): string {
  // Opening/self-closing: [name] or [name attr="value" ...]
  $html = preg_replace( '/\[[a-zA-Z][a-zA-Z0-9_-]*(?:\s+[^\]]*)?\s*\]/', '', $html );
  // Closing: [/name]
  $html = preg_replace( '/\[\/[a-zA-Z][a-zA-Z0-9_-]*\s*\]/', '', $html );
  // Trailing unclosed shortcode at end of string.
  $html = preg_replace( '/\[[a-zA-Z][a-zA-Z0-9_-]*(?:\s+[^\]]*)?\s*$/', '', $html );
  return $html;
}

/**
 * Single pipeline for "content block HTML → prepared DOM" used by index and 6.4b. Strips all
 * shortcodes, loads into DOM, runs strip_excluded_nodes. Returns the DOMDocument or null on failure.
 *
 * @param string $html Content block HTML (or any fragment to treat as body).
 * @return DOMDocument|null Prepared DOM, or null if load failed.
 */
function fw_si_prepare_content_block_dom( string $html ): ?DOMDocument {
  $html = fw_si_strip_all_shortcodes_from_html( $html );
  libxml_use_internal_errors( true );
  $dom = new DOMDocument();
  $loaded = @$dom->loadHTML( '<?xml encoding="utf-8"?><!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>' );
  libxml_clear_errors();
  if ( ! $loaded ) {
    return null;
  }
  if ( function_exists( 'fw_si_strip_excluded_nodes' ) ) {
    fw_si_strip_excluded_nodes( $dom );
  }
  return $dom;
}

/**
 * Tags whose text must not run into the next element's text ("Hall 100</dd><dt>Hours" → "Hall 100 Hours").
 * Inline tags (span, strong, a…) are left out so "Funnel<strong>Won</strong>" stays one word.
 */
const FW_SI_BLOCK_TEXT_TAGS = [
  'address', 'article', 'aside', 'blockquote', 'br', 'caption', 'dd', 'details', 'div', 'dl', 'dt',
  'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
  'hr', 'legend', 'li', 'main', 'nav', 'ol', 'option', 'p', 'pre', 'section', 'summary', 'table',
  'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
];

/**
 * Text of a DOM node, with a space where block, list, table, and definition elements meet.
 *
 * @param DOMNode $node Node.
 * @return string
 */
function fw_si_dom_block_text( DOMNode $node ): string {
  if ( $node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE ) {
    return (string) $node->nodeValue;
  }
  if ( ! $node->hasChildNodes() ) {
    return ( $node->nodeType === XML_ELEMENT_NODE && in_array( strtolower( $node->nodeName ), FW_SI_BLOCK_TEXT_TAGS, true ) ) ? ' ' : '';
  }
  $out = '';
  foreach ( $node->childNodes as $child ) {
    if ( $child->nodeType === XML_ELEMENT_NODE && in_array( strtolower( $child->nodeName ), FW_SI_BLOCK_TEXT_TAGS, true ) ) {
      $out .= ' ' . fw_si_dom_block_text( $child ) . ' ';
    } elseif ( $child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE || $child->nodeType === XML_ELEMENT_NODE ) {
      $out .= fw_si_dom_block_text( $child );
    }
  }
  return $out;
}

/**
 * wp_strip_all_tags() with a space where block, list, table, and definition elements meet.
 *
 * @param string $html HTML fragment.
 * @return string
 */
function fw_si_strip_tags_block_spaced( string $html ): string {
  $pattern = '#<(?=/?(?:' . implode( '|', FW_SI_BLOCK_TEXT_TAGS ) . ')\b)#i';
  return wp_strip_all_tags( (string) preg_replace( $pattern, ' <', $html ) );
}

/**
 * Extract raw text by zone only (no tokenization, no scoring). Used to send raw zones to the search service.
 *
 * @param int|mixed        $post_id          Post ID.
 * @param array|null       $head             Optional. Pre-fetched head data from fw_si_get_frontend_head_data.
 * @param \WP_Post|null    $post             Optional. Pre-loaded post object (avoids redundant get_post).
 * @param string|null      $rendered_content Optional. Pre-rendered HTML from apply_filters('the_content').
 * @param array|null       $url_data         Optional. Pre-computed result from fw_si_get_url_tokens_with_weight.
 * @return array{title?: string, h1?: string, h2?: string, h3plus?: string, body?: string, emphasis?: string, meta?: string, url?: string} Zone name → raw text. Empty array on failure.
 */
function fw_si_extract_raw_zones_from_post( $post_id, $head = null, $post = null, $rendered_content = null, $url_data = null ) {
  if ( $post === null ) {
    $post = get_post( $post_id );
  }
  if ( ! $post || $post->post_status !== 'publish' ) {
    return [];
  }
  if ( ! is_array( $head ) && function_exists( 'fw_si_get_frontend_head_data' ) ) {
    $head = fw_si_get_frontend_head_data( $post_id );
  }
  $head = is_array( $head ) ? $head : [];
  $content_block = $head['content_block'] ?? '';
  if ( $content_block !== '' && strlen( $content_block ) > 500 ) {
    $html = $content_block;
  } elseif ( is_string( $rendered_content ) && $rendered_content !== '' ) {
    $html = $rendered_content;
  } else {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $html = (string) apply_filters( 'the_content', $post->post_content );
  }
  $is_product = ( $post->post_type === 'product' );
  // Products may lack HTML body but still have SKU/attributes worth indexing.
  if ( $html === '' && ! $is_product ) {
    return [];
  }
  $zones = [];
  if ( ! empty( $head['title'] ) ) {
    $zones['title'] = trim( (string) $head['title'] );
  }
  if ( ! empty( $head['description'] ) ) {
    $zones['meta'] = trim( (string) $head['description'] );
  }
  if ( $url_data === null ) {
    $url_data = function_exists( 'fw_si_get_url_tokens_with_weight' ) ? fw_si_get_url_tokens_with_weight( $post_id ) : [];
  }
  $url_tokens = isset( $url_data['tokens'] ) && is_array( $url_data['tokens'] ) ? $url_data['tokens'] : [];
  if ( ! empty( $url_tokens ) ) {
    $zones['url'] = implode( ' ', $url_tokens );
  }
  if ( $html !== '' ) {
    $dom = fw_si_prepare_content_block_dom( $html );
    if ( $dom === null && ! $is_product ) {
      return [];
    }
    if ( $dom !== null ) {
      // Always collect outbound links for AI linked_products. Strip link words from
      // body zones only when inbound scoring is on (so those words move to the target).
      if ( function_exists( 'fw_si_inbound_links_enabled' ) && fw_si_inbound_links_enabled() && function_exists( 'fw_si_inbound_collect_and_strip' ) ) {
        $GLOBALS['fw_si_inbound_content_links'][ (int) $post_id ] = fw_si_inbound_collect_and_strip( $dom );
      } elseif ( function_exists( 'fw_si_inbound_collect' ) ) {
        $GLOBALS['fw_si_inbound_content_links'][ (int) $post_id ] = fw_si_inbound_collect( $dom );
      }
      $h1_text = [];
      foreach ( $dom->getElementsByTagName( 'h1' ) as $n ) {
        $h1_text[] = trim( fw_si_dom_block_text( $n ) );
      }
      if ( ! empty( $h1_text ) ) {
        $zones['h1'] = implode( ' ', array_filter( $h1_text ) );
      }
      $h2_text = [];
      foreach ( $dom->getElementsByTagName( 'h2' ) as $n ) {
        $h2_text[] = trim( fw_si_dom_block_text( $n ) );
      }
      if ( ! empty( $h2_text ) ) {
        $zones['h2'] = implode( ' ', array_filter( $h2_text ) );
      }
      $h3plus_text = [];
      foreach ( [ 'h3', 'h4', 'h5', 'h6' ] as $tag ) {
        foreach ( $dom->getElementsByTagName( $tag ) as $n ) {
          $h3plus_text[] = trim( fw_si_dom_block_text( $n ) );
        }
      }
      if ( ! empty( $h3plus_text ) ) {
        $zones['h3plus'] = implode( ' ', array_filter( $h3plus_text ) );
      }
      $body_el = $dom->getElementsByTagName( 'body' )->item( 0 );
      if ( $body_el ) {
        $body_text = trim( fw_si_dom_block_text( $body_el ) );
        if ( $body_text !== '' ) {
          $zones['body'] = $body_text;
        }
      }
      $em_text = [];
      foreach ( [ 'strong', 'em', 'i' ] as $tag ) {
        foreach ( $dom->getElementsByTagName( $tag ) as $n ) {
          $em_text[] = trim( $n->textContent ?? '' );
        }
      }
      if ( ! empty( $em_text ) ) {
        $zones['emphasis'] = implode( ' ', array_filter( $em_text ) );
      }
    }
  }
  if ( $is_product ) {
    $zones = fw_si_merge_product_searchable_zones( (int) $post_id, $zones );
  }
  return $zones;
}

/**
 * Append scanned WooCommerce catalog fields into known API zones (title/h2/body/emphasis/meta).
 * Dynamically reads attributes, terms, and variation values per product — no hard-coded lists.
 * Unknown zone keys are ignored by the API; only known zones are used.
 *
 * @param int                  $post_id Product post ID.
 * @param array<string,string> $zones   Existing raw zones.
 * @return array<string,string>
 */
function fw_si_merge_product_searchable_zones( int $post_id, array $zones ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return $zones;
  }
  $bag = fw_si_collect_product_searchable_fields( $post_id );
  if ( empty( $bag ) ) {
    return $zones;
  }

  // Each SKU, UPC, EAN, or ISBN is one indexed word (the sku zone). Hyphen and underscore forms are expanded on the API.
  if ( ! empty( $bag['skus'] ) ) {
    $zones['sku'] = implode( "\n", $bag['skus'] );
  }

  // Attribute values (color red, size 10) + brands: protected emphasis so multi-token queries
  // like "red running shoes" can match attribute + title tokens without body-only demotion.
  if ( ! empty( $bag['attributes'] ) ) {
    $attr_text = implode( ' ', $bag['attributes'] );
    $zones['emphasis'] = trim( ( isset( $zones['emphasis'] ) ? $zones['emphasis'] . ' ' : '' ) . $attr_text );
  }

  // Taxonomy names + short description + full bag for broader recall (categories, tags, etc.).
  $body_bits = [];
  if ( ! empty( $bag['short_description'] ) ) {
    $body_bits[] = $bag['short_description'];
  }
  if ( ! empty( $bag['terms'] ) ) {
    $body_bits[] = implode( ' ', $bag['terms'] );
  }
  if ( ! empty( $bag['attributes'] ) ) {
    $body_bits[] = implode( ' ', $bag['attributes'] );
  }
  if ( ! empty( $body_bits ) ) {
    $zones['body'] = trim( ( isset( $zones['body'] ) ? $zones['body'] . ' ' : '' ) . implode( ' ', $body_bits ) );
  }

  return $zones;
}

/**
 * WooCommerce GTIN, UPC, EAN, or ISBN. Same search treatment as a SKU.
 *
 * @param WC_Product $product Product or variation.
 * @return string
 */
function fw_si_product_barcode( $product ): string {
  $codes = fw_si_product_barcode_values( $product );
  return $codes[0] ?? '';
}

/**
 * Official WooCommerce barcode plus the fields common Woo plugins already store.
 *
 * @param WC_Product $product Product or variation.
 * @return string[]
 */
function fw_si_product_barcode_values( $product ): array {
  if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
    return [];
  }
  $codes = [];
  if ( method_exists( $product, 'get_global_unique_id' ) ) {
    $native = trim( (string) $product->get_global_unique_id() );
    if ( $native !== '' ) {
      $codes[] = $native;
    }
  }
  $post_id = (int) $product->get_id();
  $meta_keys = [
    '_global_unique_id',
    '_alg_ean',
    '_wpm_gtin_code',
    'hwp_product_gtin',
    '_ts_gtin',
    '_wepos_barcode',
    '_izettle_barcode',
    '_atum_barcode',
  ];
  /**
   * Extra product meta keys that hold a GTIN, UPC, EAN, or ISBN.
   *
   * @param string[]   $meta_keys Meta keys.
   * @param WC_Product $product   Product or variation.
   */
  $meta_keys = apply_filters( 'fw_si_product_barcode_meta_keys', $meta_keys, $product );
  if ( is_array( $meta_keys ) ) {
    foreach ( $meta_keys as $key ) {
      if ( ! is_string( $key ) || $key === '' ) {
        continue;
      }
      $value = trim( (string) get_post_meta( $post_id, $key, true ) );
      if ( $value !== '' ) {
        $codes[] = $value;
      }
    }
  }
  return array_values( array_unique( $codes ) );
}

/**
 * Scan one product for searchable catalog fields currently attached (not a global store vocabulary).
 *
 * @param int $post_id Product post ID.
 * @return array{skus?: string[], attributes?: string[], terms?: string[], short_description?: string}
 */
function fw_si_collect_product_searchable_fields( int $post_id ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return [];
  }
  $product = wc_get_product( $post_id );
  if ( ! $product ) {
    return [];
  }

  $skus       = [];
  $attributes = [];
  $terms      = [];

  $parent_sku = trim( (string) $product->get_sku() );
  if ( $parent_sku !== '' ) {
    $skus[] = $parent_sku;
  }
  foreach ( fw_si_product_barcode_values( $product ) as $parent_barcode ) {
    $skus[] = $parent_barcode;
  }

  $short = trim( fw_si_strip_tags_block_spaced( (string) $product->get_short_description() ) );
  if ( $short !== '' && function_exists( 'fw_si_decode_extracted_text' ) ) {
    $short = trim( fw_si_strip_tags_block_spaced( fw_si_decode_extracted_text( $short ) ) );
  }

  // Global + custom product attributes on this product only.
  $product_attrs = $product->get_attributes();
  if ( is_array( $product_attrs ) ) {
    foreach ( $product_attrs as $attr ) {
      if ( is_a( $attr, 'WC_Product_Attribute' ) ) {
        if ( $attr->is_taxonomy() ) {
          $tax = $attr->get_name();
          if ( is_string( $tax ) && $tax !== '' && taxonomy_exists( $tax ) ) {
            $attr_terms = wp_get_post_terms( $post_id, $tax, [ 'fields' => 'names' ] );
            if ( ! is_wp_error( $attr_terms ) && is_array( $attr_terms ) ) {
              foreach ( $attr_terms as $name ) {
                $name = trim( (string) $name );
                if ( $name !== '' ) {
                  $attributes[] = $name;
                }
              }
            }
          }
        } else {
          $options = $attr->get_options();
          if ( is_array( $options ) ) {
            foreach ( $options as $opt ) {
              $name = trim( (string) $opt );
              if ( $name !== '' ) {
                $attributes[] = $name;
              }
            }
          }
        }
      }
    }
  }

  // Variation SKUs + chosen attribute values (whatever exists on children — no preset list).
  if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
    $child_ids = $product->get_children();
    if ( is_array( $child_ids ) ) {
      foreach ( $child_ids as $child_id ) {
        $child = wc_get_product( (int) $child_id );
        if ( ! $child ) {
          continue;
        }
        $child_sku = trim( (string) $child->get_sku() );
        if ( $child_sku !== '' ) {
          $skus[] = $child_sku;
        }
        foreach ( fw_si_product_barcode_values( $child ) as $child_barcode ) {
          $skus[] = $child_barcode;
        }
        $var_attrs = $child->get_attributes();
        if ( ! is_array( $var_attrs ) ) {
          continue;
        }
        foreach ( $var_attrs as $tax_or_key => $value ) {
          $value = trim( (string) $value );
          if ( $value === '' ) {
            continue;
          }
          $tax = is_string( $tax_or_key ) ? $tax_or_key : '';
          if ( $tax !== '' && taxonomy_exists( $tax ) ) {
            $term = get_term_by( 'slug', $value, $tax );
            if ( $term && ! is_wp_error( $term ) && ! empty( $term->name ) ) {
              $attributes[] = (string) $term->name;
              continue;
            }
          }
          // Custom attribute or unresolved slug: index the raw label/value.
          $attributes[] = str_replace( [ '-', '_' ], ' ', $value );
        }
      }
    }
  }

  // Categories, tags, and common brand taxonomies if registered on this site.
  $term_taxonomies = [ 'product_cat', 'product_tag', 'product_brand', 'pwb-brand', 'yith_product_brand' ];
  /**
   * Filter which taxonomies contribute term names to product search text.
   *
   * @param string[] $term_taxonomies Taxonomy names.
   * @param int      $post_id         Product ID.
   */
  $term_taxonomies = apply_filters( 'fw_si_product_search_term_taxonomies', $term_taxonomies, $post_id );
  if ( is_array( $term_taxonomies ) ) {
    foreach ( $term_taxonomies as $tax ) {
      if ( ! is_string( $tax ) || $tax === '' || ! taxonomy_exists( $tax ) ) {
        continue;
      }
      $tax_terms = wp_get_post_terms( $post_id, $tax, [ 'fields' => 'names' ] );
      if ( is_wp_error( $tax_terms ) || ! is_array( $tax_terms ) ) {
        continue;
      }
      foreach ( $tax_terms as $name ) {
        $name = trim( (string) $name );
        if ( $name !== '' ) {
          $terms[] = $name;
        }
      }
    }
  }

  $skus       = array_values( array_unique( array_filter( array_map( 'strval', $skus ) ) ) );
  $attributes = array_values( array_unique( array_filter( array_map( 'strval', $attributes ) ) ) );
  $terms      = array_values( array_unique( array_filter( array_map( 'strval', $terms ) ) ) );

  $out = [];
  if ( $skus !== [] ) {
    $out['skus'] = $skus;
  }
  if ( $attributes !== [] ) {
    $out['attributes'] = $attributes;
  }
  if ( $terms !== [] ) {
    $out['terms'] = $terms;
  }
  if ( $short !== '' ) {
    $out['short_description'] = $short;
  }
  return $out;
}

/**
 * Commerce ranking signals for products with real catalog attributes (color/size/etc.).
 * Stored on index meta.commerce — query scoring uses this only for product vertical;
 * posts/pages/media never get these fields so content search is unchanged.
 *
 * @param int $post_id Product post ID.
 * @return array{has_variant_attrs:bool,modifier_tokens:string[],type_tokens:string[]}|array{}
 */
function fw_si_build_product_commerce_meta( int $post_id ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return [];
  }
  $product = wc_get_product( $post_id );
  if ( ! $product ) {
    return [];
  }

  $has_variant_attrs = false;
  if ( $product->is_type( 'variable' ) ) {
    $has_variant_attrs = true;
  }
  $product_attrs = $product->get_attributes();
  if ( is_array( $product_attrs ) ) {
    foreach ( $product_attrs as $attr ) {
      if ( ! is_a( $attr, 'WC_Product_Attribute' ) ) {
        continue;
      }
      $opts = $attr->get_options();
      if ( is_array( $opts ) && count( $opts ) > 0 ) {
        $has_variant_attrs = true;
        break;
      }
      if ( method_exists( $attr, 'get_variation' ) && $attr->get_variation() ) {
        $has_variant_attrs = true;
        break;
      }
    }
  }

  $modifier_tokens = [];
  $type_tokens     = [];
  $tokenize          = function_exists( 'fw_si_tokenize' ) ? 'fw_si_tokenize' : null;

  $attr_labels = [];
  $bag         = fw_si_collect_product_searchable_fields( $post_id );
  if ( ! empty( $bag['attributes'] ) && is_array( $bag['attributes'] ) ) {
    $attr_labels = $bag['attributes'];
  }

  if ( $tokenize ) {
    foreach ( $attr_labels as $label ) {
      foreach ( (array) $tokenize( (string) $label ) as $t ) {
        if ( is_string( $t ) && $t !== '' ) {
          $modifier_tokens[] = $t;
        }
      }
    }
  }

  // product_cat only = product type/intent heads (not tags/brands).
  if ( taxonomy_exists( 'product_cat' ) ) {
    $cats = wp_get_post_terms( $post_id, 'product_cat', [ 'fields' => 'names' ] );
    if ( ! is_wp_error( $cats ) && is_array( $cats ) && $tokenize ) {
      foreach ( $cats as $name ) {
        foreach ( (array) $tokenize( (string) $name ) as $t ) {
          if ( is_string( $t ) && $t !== '' ) {
            $type_tokens[] = $t;
          }
        }
      }
    }
  }

  $modifier_tokens = array_values( array_unique( $modifier_tokens ) );
  $type_tokens     = array_values( array_unique( $type_tokens ) );

  // Still useful without variation attrs if categories exist, but enforcement is has_variant_attrs-gated at score time.
  if ( ! $has_variant_attrs && $modifier_tokens === [] && $type_tokens === [] ) {
    return [];
  }

  return [
    'has_variant_attrs' => (bool) $has_variant_attrs,
    'modifier_tokens'   => $modifier_tokens,
    'type_tokens'       => $type_tokens,
  ];
}

/** Max brands stored on meta.filters (variable catalogs can be noisy). */
const FW_SI_FILTER_BRAND_CAP = 24;
/** Max attribute keys on meta.filters. */
const FW_SI_FILTER_ATTR_KEY_CAP = 32;
/** Max values per attribute key. */
const FW_SI_FILTER_ATTR_VALUE_CAP = 48;

/**
 * Integer minor units for a Woo price string/number (10 ** store decimals).
 * Null when the value is missing or not numeric. Zero is a valid free price.
 *
 * @param mixed $price Woo price (string|int|float|null).
 */
function fw_si_wc_price_to_cents( $price ): ?int {
  if ( $price === null || $price === '' ) {
    return null;
  }
  if ( ! is_numeric( $price ) ) {
    return null;
  }
  $decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
  if ( $decimals < 0 ) {
    $decimals = 0;
  }
  if ( $decimals > 6 ) {
    $decimals = 6;
  }
  return (int) round( (float) $price * pow( 10, $decimals ) );
}

/**
 * Lowercase, trimmed label for filter matching (brands / attribute values).
 */
function fw_si_normalize_filter_label( string $raw ): string {
  $s = $raw;
  if ( function_exists( 'fw_si_decode_extracted_text' ) ) {
    $s = fw_si_decode_extracted_text( $s );
  }
  $s = wp_strip_all_tags( $s );
  $s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
  $s = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $s ) ) );
  return $s;
}

/**
 * Stable attribute key: pa_color → color, Color/Size → color_size-safe slug.
 */
function fw_si_product_filter_attr_key( string $name ): string {
  $k = strtolower( trim( $name ) );
  if ( strpos( $k, 'pa_' ) === 0 ) {
    $k = substr( $k, 3 );
  }
  $k = str_replace( [ ' ', '-' ], '_', $k );
  $k = (string) preg_replace( '/[^a-z0-9_]/', '', $k );
  return $k;
}

/**
 * Whether an attribute key is brand-like (values also go on filters.brands).
 */
function fw_si_product_filter_key_is_brand( string $key ): bool {
  return in_array( $key, [ 'brand', 'brands', 'manufacturer', 'make', 'vendor' ], true );
}

/**
 * Snapshot related / upsell / cross-sell product IDs for the index (ST-016).
 * IDs only — neighbor titles must not enter keyword zones. Uses Woo getters so
 * auto-related (categories/tags) is captured even when _related_ids meta is empty.
 *
 * @param int         $post_id Product post ID.
 * @param object|null $product Optional WC_Product.
 * @return array{related?: int[], upsells?: int[], crosssells?: int[]}
 */
function fw_si_collect_product_related_ids( int $post_id, $product = null ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return [];
  }
  if ( $product === null ) {
    $product = wc_get_product( $post_id );
  }
  if ( ! $product || ! is_object( $product ) ) {
    return [];
  }
  $out = [];
  $related = [];
  if ( function_exists( 'wc_get_related_products' ) ) {
    foreach ( (array) wc_get_related_products( $post_id, 12 ) as $rid ) {
      $rid = (int) $rid;
      if ( $rid > 0 && $rid !== $post_id ) {
        $related[] = $rid;
      }
    }
  }
  if ( $related !== [] ) {
    $out['related'] = array_values( array_unique( $related ) );
  }
  if ( method_exists( $product, 'get_upsell_ids' ) ) {
    $ups = array_values( array_unique( array_filter( array_map( 'intval', (array) $product->get_upsell_ids() ) ) ) );
    if ( $ups !== [] ) {
      $out['upsells'] = $ups;
    }
  }
  if ( method_exists( $product, 'get_cross_sell_ids' ) ) {
    $cross = array_values( array_unique( array_filter( array_map( 'intval', (array) $product->get_cross_sell_ids() ) ) ) );
    if ( $cross !== [] ) {
      $out['crosssells'] = $cross;
    }
  }
  return $out;
}

/**
 * Raw WooCommerce product record for API classification (facet family, sizes, commerce).
 * No line-family or size-bucket decisions here — those move to the API when this is present.
 *
 * @param int         $post_id Product post ID.
 * @param object|null $product Optional WC_Product.
 * @return array<string,mixed>
 */
function fw_si_build_product_woo_raw( int $post_id, $product = null ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return [];
  }
  if ( $product === null ) {
    $product = wc_get_product( $post_id );
  }
  if ( ! $product || ! is_object( $product ) ) {
    return [];
  }

  $title = '';
  $post  = get_post( $post_id );
  if ( $post instanceof WP_Post ) {
    $title = (string) $post->post_title;
  }

  $cats = [];
  $seen = [];
  $terms = get_the_terms( $post_id, 'product_cat' );
  if ( is_array( $terms ) ) {
    foreach ( $terms as $term ) {
      if ( ! $term || is_wp_error( $term ) || $term->slug === 'uncategorized' ) {
        continue;
      }
      $chain = [ $term ];
      foreach ( (array) get_ancestors( (int) $term->term_id, 'product_cat' ) as $aid ) {
        $anc = get_term( (int) $aid, 'product_cat' );
        if ( $anc && ! is_wp_error( $anc ) ) {
          $chain[] = $anc;
        }
      }
      foreach ( $chain as $t ) {
        $tid = (int) $t->term_id;
        if ( isset( $seen[ $tid ] ) ) {
          continue;
        }
        $seen[ $tid ] = true;
        $cats[]       = [
          'id'     => $tid,
          'name'   => (string) $t->name,
          'slug'   => (string) $t->slug,
          'parent' => (int) $t->parent,
        ];
      }
    }
  }

  $attrs = [];
  $map   = function_exists( 'fw_si_product_facet_product_attribute_map' )
    ? fw_si_product_facet_product_attribute_map( $product )
    : [];
  if ( ! is_array( $map ) ) {
    $map = [];
  }
  $product_attrs = method_exists( $product, 'get_attributes' ) ? $product->get_attributes() : [];
  $variation_taxes = [];
  // Taxonomy attrs (pa_*) plus custom variation attrs the map skips (tax=0).
  if ( is_array( $product_attrs ) ) {
    foreach ( $product_attrs as $attr_key => $attr ) {
      if ( ! is_a( $attr, 'WC_Product_Attribute' ) ) {
        continue;
      }
      $tax = sanitize_key( (string) $attr->get_name() );
      if ( $tax === '' ) {
        $tax = sanitize_key( (string) $attr_key );
      }
      if ( $tax === '' ) {
        continue;
      }
      if ( method_exists( $attr, 'get_variation' ) && $attr->get_variation() ) {
        $variation_taxes[ $tax ] = true;
      }
      if ( isset( $map[ $tax ] ) ) {
        continue;
      }
      // Custom (non-taxonomy) attribute: options are plain strings.
      if ( method_exists( $attr, 'is_taxonomy' ) && $attr->is_taxonomy() ) {
        continue;
      }
      $options = [];
      foreach ( (array) $attr->get_options() as $opt ) {
        $raw  = trim( (string) $opt );
        $slug = sanitize_title( $raw );
        $low  = strtolower( $raw );
        if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $low ) ) {
          $slug = $low;
        }
        if ( $slug !== '' ) {
          $options[ $slug ] = $raw !== '' ? $raw : $slug;
        }
      }
      if ( $options !== [] ) {
        $map[ $tax ] = $options;
      }
    }
  }
  foreach ( $map as $tax => $slug_labels ) {
    $tax = sanitize_key( (string) $tax );
    if ( $tax === '' || ! is_array( $slug_labels ) || $slug_labels === [] ) {
      continue;
    }
    $label = function_exists( 'fw_si_product_facet_attribute_label' )
      ? fw_si_product_facet_attribute_label( $tax )
      : $tax;
    $options = [];
    foreach ( $slug_labels as $slug => $opt_label ) {
      $slug = strtolower( (string) $slug );
      if ( $slug === '' ) {
        continue;
      }
      $options[ $slug ] = (string) ( $opt_label !== '' ? $opt_label : $slug );
    }
    if ( $options === [] ) {
      continue;
    }
    $attrs[ $tax ] = [
      'label'     => (string) $label,
      'options'   => $options,
      'variation' => ! empty( $variation_taxes[ $tax ] ) || ( function_exists( 'fw_si_product_facet_tax_is_size' ) && fw_si_product_facet_tax_is_size( $tax ) ),
    ];
  }

  $vars = null;
  if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) && function_exists( 'fw_si_product_facet_variation_rows' ) ) {
    $vars = [];
    $rows = fw_si_product_facet_variation_rows( [ $post_id ] );
    foreach ( $rows[ $post_id ] ?? [] as $row ) {
      $parts = function_exists( 'fw_si_product_facet_variation_row_parts' )
        ? fw_si_product_facet_variation_row_parts( $row )
        : [ 'attrs' => is_array( $row ) ? $row : [], 'price' => '' ];
      // Must not reuse $attrs — that map is the parent option catalog for woo.attrs.
      $var_attrs = $parts['attrs'];
      if ( ! is_array( $var_attrs ) || $var_attrs === [] ) {
        continue;
      }
      $flat = [];
      foreach ( $var_attrs as $tax => $slug ) {
        $tax  = sanitize_key( (string) $tax );
        $slug = strtolower( trim( (string) $slug ) );
        if ( $tax !== '' && $slug !== '' ) {
          $flat[ $tax ] = $slug;
        }
      }
      if ( $flat === [] ) {
        continue;
      }
      // Per-variation cents for Shopping price sort when a size/option is pinned.
      $price_raw = (string) ( $parts['price'] ?? '' );
      if ( $price_raw !== '' && function_exists( 'fw_si_wc_price_to_cents' ) ) {
        $cents = fw_si_wc_price_to_cents( $price_raw );
        if ( $cents !== null ) {
          $flat['_p'] = (string) (int) $cents;
        }
      }
      $vars[] = $flat;
    }
  }

  $price_cents = null;
  if ( isset( $product ) && method_exists( $product, 'get_price' ) ) {
    $raw = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
    if ( function_exists( 'fw_si_wc_price_to_cents' ) ) {
      $price_cents = fw_si_wc_price_to_cents( $raw );
    }
  }

  $out = [
    'title' => $title,
    'cats'  => $cats,
    'attrs' => $attrs,
    'vars'  => $vars,
  ];
  if ( $price_cents !== null ) {
    $out['price_cents'] = $price_cents;
  }
  return $out;
}

/**
 * Structured product fields for later intent filters (price / brand / attrs / sort).
 * Ranking does not read this object. Stored on index meta.filters and pushed with the item.
 *
 * @param int         $post_id Product post ID.
 * @param object|null $product Optional WC_Product (avoids a second lookup).
 * @return array<string, mixed> Empty when not a product / Woo inactive.
 */
function fw_si_build_product_filter_meta( int $post_id, $product = null ): array {
  if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
    return [];
  }
  if ( $product === null ) {
    $product = wc_get_product( $post_id );
  }
  if ( ! $product || ! is_object( $product ) ) {
    return [];
  }

  $decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
  if ( $decimals < 0 ) {
    $decimals = 0;
  }
  if ( $decimals > 6 ) {
    $decimals = 6;
  }

  $out = [
    'price_decimals' => $decimals,
  ];
  if ( function_exists( 'get_woocommerce_currency' ) ) {
    $currency = strtoupper( (string) get_woocommerce_currency() );
    if ( $currency !== '' ) {
      $out['currency'] = $currency;
    }
  }

  $min_cents = null;
  $max_cents = null;
  $price_cents = null;

  $type = method_exists( $product, 'get_type' ) ? (string) $product->get_type() : '';

  if ( $type === 'variable' && method_exists( $product, 'get_variation_price' ) ) {
    $min_cents = fw_si_wc_price_to_cents( $product->get_variation_price( 'min', true ) );
    $max_cents = fw_si_wc_price_to_cents( $product->get_variation_price( 'max', true ) );
    $price_cents = $min_cents;
  } elseif ( $type === 'grouped' && method_exists( $product, 'get_children' ) ) {
    $child_cents = [];
    foreach ( (array) $product->get_children() as $child_id ) {
      $child = wc_get_product( (int) $child_id );
      if ( ! $child ) {
        continue;
      }
      $raw = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $child ) : $child->get_price();
      $c   = fw_si_wc_price_to_cents( $raw );
      if ( $c !== null ) {
        $child_cents[] = $c;
      }
    }
    if ( $child_cents !== [] ) {
      $min_cents   = min( $child_cents );
      $max_cents   = max( $child_cents );
      $price_cents = $min_cents;
    }
  } else {
    $raw = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
    $price_cents = fw_si_wc_price_to_cents( $raw );
    $min_cents   = $price_cents;
    $max_cents   = $price_cents;
  }

  if ( $price_cents !== null ) {
    $out['price_cents'] = $price_cents;
  }
  if ( $min_cents !== null ) {
    $out['price_min_cents'] = $min_cents;
  }
  if ( $max_cents !== null ) {
    $out['price_max_cents'] = $max_cents;
  }

  $brands = [];
  $brand_taxes = [ 'product_brand', 'pwb-brand', 'yith_product_brand' ];
  /**
   * Taxonomies whose term names are stored on meta.filters.brands.
   *
   * @param string[] $brand_taxes Taxonomy names.
   * @param int      $post_id     Product ID.
   */
  $brand_taxes = apply_filters( 'fw_si_product_filter_brand_taxonomies', $brand_taxes, $post_id );
  if ( is_array( $brand_taxes ) ) {
    foreach ( $brand_taxes as $tax ) {
      if ( ! is_string( $tax ) || $tax === '' || ! taxonomy_exists( $tax ) ) {
        continue;
      }
      $terms = wp_get_post_terms( $post_id, $tax, [ 'fields' => 'names' ] );
      if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
        continue;
      }
      foreach ( $terms as $name ) {
        $label = fw_si_normalize_filter_label( (string) $name );
        if ( $label !== '' ) {
          $brands[] = $label;
        }
      }
    }
  }

  $attrs      = [];
  $attr_count = 0;
  $product_attrs = method_exists( $product, 'get_attributes' ) ? $product->get_attributes() : [];
  if ( is_array( $product_attrs ) ) {
    foreach ( $product_attrs as $attr ) {
      if ( ! is_a( $attr, 'WC_Product_Attribute' ) ) {
        continue;
      }
      if ( $attr_count >= FW_SI_FILTER_ATTR_KEY_CAP ) {
        break;
      }
      $key = fw_si_product_filter_attr_key( (string) $attr->get_name() );
      if ( $key === '' ) {
        continue;
      }
      $values = [];
      if ( $attr->is_taxonomy() ) {
        $tax = $attr->get_name();
        if ( is_string( $tax ) && $tax !== '' && taxonomy_exists( $tax ) ) {
          $terms = wp_get_post_terms( $post_id, $tax, [ 'fields' => 'names' ] );
          if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
            foreach ( $terms as $name ) {
              $label = fw_si_normalize_filter_label( (string) $name );
              if ( $label !== '' ) {
                $values[] = $label;
              }
            }
          }
        }
      } else {
        $options = $attr->get_options();
        if ( is_array( $options ) ) {
          foreach ( $options as $opt ) {
            $label = fw_si_normalize_filter_label( (string) $opt );
            if ( $label !== '' ) {
              $values[] = $label;
            }
          }
        }
      }
      $values = array_values( array_unique( $values ) );
      if ( count( $values ) > FW_SI_FILTER_ATTR_VALUE_CAP ) {
        $values = array_slice( $values, 0, FW_SI_FILTER_ATTR_VALUE_CAP );
      }
      if ( $values === [] ) {
        continue;
      }
      $attrs[ $key ] = $values;
      $attr_count++;
      if ( fw_si_product_filter_key_is_brand( $key ) ) {
        foreach ( $values as $label ) {
          $brands[] = $label;
        }
      }
    }
  }

  $brands = array_values( array_unique( array_filter( $brands, 'strlen' ) ) );
  if ( count( $brands ) > FW_SI_FILTER_BRAND_CAP ) {
    $brands = array_slice( $brands, 0, FW_SI_FILTER_BRAND_CAP );
  }
  if ( $brands !== [] ) {
    $out['brands'] = $brands;
  }
  if ( $attrs !== [] ) {
    $out['attrs'] = $attrs;
  }

  $review_count = method_exists( $product, 'get_review_count' ) ? (int) $product->get_review_count() : 0;
  if ( $review_count > 0 && method_exists( $product, 'get_average_rating' ) ) {
    $rating = (float) $product->get_average_rating();
    if ( $rating > 0 ) {
      $out['rating']       = round( $rating, 2 );
      $out['review_count'] = $review_count;
    }
  }

  $created_ts = null;
  if ( method_exists( $product, 'get_date_created' ) ) {
    $created = $product->get_date_created();
    if ( is_object( $created ) && method_exists( $created, 'getTimestamp' ) ) {
      $created_ts = (int) $created->getTimestamp();
    }
  }
  if ( ( $created_ts === null || $created_ts <= 0 ) && function_exists( 'get_post_time' ) ) {
    $created_ts = (int) get_post_time( 'U', true, $post_id );
  }
  if ( $created_ts !== null && $created_ts > 0 ) {
    $out['created_ts'] = $created_ts;
  }

  // Search filter drawer: category IDs (with parents), product line, options by slug, and in-stock variations.
  if ( function_exists( 'fw_si_product_facet_fact' ) ) {
    $fact = fw_si_product_facet_fact( $post_id );
    if ( is_array( $fact ) ) {
      // Category id => [ name, parent id ], so the API can name boxes and draw the tree without WordPress.
      $cat_tree = [];
      foreach ( $fact['cats'] as $cat_id ) {
        $term = get_term( (int) $cat_id, 'product_cat' );
        if ( $term && ! is_wp_error( $term ) ) {
          $cat_tree[ (string) $cat_id ] = [ (string) $term->name, (int) $term->parent ];
        }
      }
      $attr_labels = [];
      foreach ( array_keys( $fact['attrs'] ) as $tax ) {
        $attr_labels[ (string) $tax ] = function_exists( 'fw_si_product_facet_attribute_label' ) ? fw_si_product_facet_attribute_label( (string) $tax ) : (string) $tax;
      }
      $out['facet'] = [
        'cats'        => $fact['cats'],
        'cat_tree'    => $cat_tree,
        'family'      => $fact['family'],
        'attrs'       => $fact['attrs'],
        'attr_labels' => $attr_labels,
        'sizes'       => $fact['sizes'],
        'vars'        => $fact['vars'],
        'vtax'        => $fact['vtax'],
      ];
    }
  }

  // Raw Woo record for the API classifier (step 6). Keep sending the facet blob too until
  // this site reindexes; the API overwrites facet/commerce when woo is present.
  if ( function_exists( 'fw_si_build_product_woo_raw' ) ) {
    $woo = fw_si_build_product_woo_raw( $post_id, $product );
    if ( is_array( $woo ) && $woo !== [] ) {
      $out['woo'] = $woo;
    }
  }

  // Related / upsell / cross-sell IDs for the API (ST-016). Not keyword text — map only.
  if ( function_exists( 'fw_si_collect_product_related_ids' ) ) {
    $related = fw_si_collect_product_related_ids( $post_id, $product );
    if ( is_array( $related ) && $related !== [] ) {
      $out['related_products'] = $related;
    }
  }

  /**
   * Filter structured product filter fields before they are stored on the index.
   *
   * @param array<string, mixed> $out     Filter payload.
   * @param int                  $post_id Product ID.
   * @param object               $product WC_Product.
   */
  $filtered = apply_filters( 'fw_si_product_filter_meta', $out, $post_id, $product );
  return is_array( $filtered ) ? $filtered : $out;
}

/** @var int Keyword caps: parity with SearchSaaS app/zone_scoring.py */
const FW_SI_KEYWORD_PROTECTED_CAP = 50;
const FW_SI_KEYWORD_BODY_TIER1    = 25;
const FW_SI_KEYWORD_BODY_TIER2    = 25;
const FW_SI_KEYWORD_BODY_TIER2_MULT = 0.75;

/**
 * Token appears in a protected zone (not body-only pool). Parity with API zone_scoring.
 *
 * @param array<string, int> $raw_title
 * @param array<string, int> $raw_h1
 * @param array<string, int> $raw_h2
 * @param array<string, int> $raw_h3plus
 * @param array<string, int> $raw_em
 * @param array<string, int> $raw_meta
 * @param array<string, int> $raw_url
 */
function fw_si_keyword_token_is_protected( $token, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_em, $raw_meta, $raw_url ) {
  return isset( $raw_title[ $token ] ) || isset( $raw_h1[ $token ] ) || isset( $raw_h2[ $token ] )
    || isset( $raw_h3plus[ $token ] ) || isset( $raw_em[ $token ] ) || isset( $raw_meta[ $token ] )
    || isset( $raw_url[ $token ] );
}

/**
 * Best (lowest) zone priority index for tie-break; matches API ZONE_PRIORITY.
 *
 * @param array<string, int> $raw_title
 * @param array<string, int> $raw_h1
 * @param array<string, int> $raw_h2
 * @param array<string, int> $raw_h3plus
 * @param array<string, int> $raw_body
 * @param array<string, int> $raw_em
 * @param array<string, int> $raw_meta
 * @param array<string, int> $raw_url
 */
function fw_si_keyword_best_zone_index( $token, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url ) {
  $best = 99;
  if ( isset( $raw_title[ $token ] ) ) {
    $best = min( $best, 0 );
  }
  if ( isset( $raw_h1[ $token ] ) ) {
    $best = min( $best, 1 );
  }
  if ( isset( $raw_h2[ $token ] ) ) {
    $best = min( $best, 2 );
  }
  if ( isset( $raw_h3plus[ $token ] ) ) {
    $best = min( $best, 3 );
  }
  if ( isset( $raw_em[ $token ] ) ) {
    $best = min( $best, 4 );
  }
  if ( isset( $raw_meta[ $token ] ) ) {
    $best = min( $best, 5 );
  }
  if ( isset( $raw_body[ $token ] ) ) {
    $best = min( $best, 6 );
  }
  if ( isset( $raw_url[ $token ] ) ) {
    $best = min( $best, 7 );
  }
  return $best;
}

/**
 * @param int|mixed $post_id Post ID.
 * @param array|null $head   Optional. Pre-fetched head data from fw_si_get_frontend_head_data; when provided, avoids re-fetch during indexing.
 */
function fw_si_extract_keywords_from_post( $post_id, $head = null ) {

  $post = get_post( $post_id );
  if ( ! $post || $post->post_status !== 'publish' ) return [];

  // Prefer live-fetched content (what users see) over the_content (may miss page builders).
  if ( ! is_array( $head ) && function_exists( 'fw_si_get_frontend_head_data' ) ) {
    $head = fw_si_get_frontend_head_data( $post_id );
  }
  $head = is_array( $head ) ? $head : [];
  $content_block = $head['content_block'] ?? '';
  if ( $content_block !== '' && strlen( $content_block ) > 500 ) {
    $html = $content_block;
  } else {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $html = (string) apply_filters( 'the_content', $post->post_content );
  }

  if ( $html === '' ) return [];

  $dom = fw_si_prepare_content_block_dom( $html );
  if ( $dom === null ) return [];

  /**
   * Canonical ranking weights (from fw_si_config)
   */
  $TITLE_WEIGHT  = fw_si_config( 'title_weight' );
  $H1_WEIGHT     = fw_si_config( 'h1_weight' );
  $H2_WEIGHT     = fw_si_config( 'h2_weight' );
  $H3PLUS_WEIGHT = fw_si_config( 'h3plus_weight' );
  $BODY_WEIGHT   = fw_si_config( 'body_weight' );
  $EM_WEIGHT     = fw_si_config( 'emphasis_weight' );
  $META_WEIGHT   = fw_si_config( 'meta_description_weight', 4.0 );

  /**
   * ---------------------------------------------------------
   * PHASE 1: RAW EXTRACTION (SPLIT POOLS)
   * ---------------------------------------------------------
   */
  $raw_title    = [];
  $raw_h1       = [];
  $raw_h2       = [];
  $raw_h3plus   = [];
  $raw_body     = [];
  $raw_em       = [];
  $raw_meta     = [];
  $raw_url      = [];

  // Meta description (reuse $head from above)
  if ( ! empty( $head['description'] ) ) {
    foreach ( fw_si_tokenize( $head['description'] ) as $t ) {
      $raw_meta[ $t ] = ( $raw_meta[ $t ] ?? 0 ) + 1;
    }
  }

  // URL tokens
  $url_data = fw_si_get_url_tokens_with_weight( $post_id );
  if ( ! empty( $url_data['tokens'] ) ) {
    foreach ( $url_data['tokens'] as $t ) {
      $raw_url[ $t ] = ( $raw_url[ $t ] ?? 0 ) + 1;
    }
  }

  // Title
  if ( ! empty( $head['title'] ) ) {
    foreach ( fw_si_tokenize( $head['title'] ) as $t ) {
      $raw_title[ $t ] = ( $raw_title[ $t ] ?? 0 ) + 1;
    }
  }

  // H1
  foreach ( $dom->getElementsByTagName( 'h1' ) as $n ) {
    foreach ( fw_si_tokenize( fw_si_dom_block_text( $n ) ) as $t ) {
      $raw_h1[ $t ] = ( $raw_h1[ $t ] ?? 0 ) + 1;
    }
  }

  // H2
  foreach ( $dom->getElementsByTagName( 'h2' ) as $n ) {
    foreach ( fw_si_tokenize( fw_si_dom_block_text( $n ) ) as $t ) {
      $raw_h2[ $t ] = ( $raw_h2[ $t ] ?? 0 ) + 1;
    }
  }

  // H3+
  foreach ( [ 'h3', 'h4', 'h5', 'h6' ] as $tag ) {
    foreach ( $dom->getElementsByTagName( $tag ) as $n ) {
      foreach ( fw_si_tokenize( fw_si_dom_block_text( $n ) ) as $t ) {
        $raw_h3plus[ $t ] = ( $raw_h3plus[ $t ] ?? 0 ) + 1;
      }
    }
  }

        // Body: all text from content block (after script/style/exclusions). No theme-specific selectors.
        $MAX_BODY_HITS = fw_si_config( 'max_body_hits', 4 );
        $body_hits     = [];
        $body_text     = '';
        $body_el       = $dom->getElementsByTagName( 'body' )->item( 0 );
        if ( $body_el ) {
          $body_text = trim( fw_si_dom_block_text( $body_el ) );
          if ( $body_text !== '' ) {
            foreach ( fw_si_tokenize( $body_text ) as $t ) {
              $body_hits[ $t ] = ( $body_hits[ $t ] ?? 0 ) + 1;
              if ( $body_hits[ $t ] > $MAX_BODY_HITS ) continue;
              $raw_body[ $t ] = ( $raw_body[ $t ] ?? 0 ) + 1;
            }
          }
        }

  // Emphasis
  foreach ( [ 'strong', 'em', 'i' ] as $tag ) {
    foreach ( $dom->getElementsByTagName( $tag ) as $n ) {
      foreach ( fw_si_tokenize( $n->textContent ) as $t ) {
        $raw_em[ $t ] = ( $raw_em[ $t ] ?? 0 ) + 1;
      }
    }
  }

  /**
   * ---------------------------------------------------------
   * PHASE 2: APPLY WEIGHTS (RECOMBINE)
   * ---------------------------------------------------------
   */
  $scores = [];

  foreach ( array_unique( array_merge(
    array_keys( $raw_title ),
    array_keys( $raw_h1 ),
    array_keys( $raw_h2 ),
    array_keys( $raw_h3plus ),
    array_keys( $raw_body ),
    array_keys( $raw_em ),
    array_keys( $raw_meta ),
    array_keys( $raw_url )
  ) ) as $token ) {

    $score = 0.0;

    if ( isset( $raw_meta[$token] ) )   $score += $raw_meta[$token] * $META_WEIGHT;
    if ( isset( $raw_url[$token] ) )    $score += $raw_url[$token] * ( $url_data['weight'] ?? 1 );
    if ( isset( $raw_title[$token] ) )  $score += $raw_title[$token] * $TITLE_WEIGHT;
    if ( isset( $raw_h1[$token] ) )     $score += $raw_h1[$token] * $H1_WEIGHT;
    if ( isset( $raw_h2[$token] ) )     $score += $raw_h2[$token] * $H2_WEIGHT;
    if ( isset( $raw_h3plus[$token] ) ) $score += $raw_h3plus[$token] * $H3PLUS_WEIGHT;
    if ( isset( $raw_em[$token] ) )     $score += $raw_em[$token] * $EM_WEIGHT;
    if ( isset( $raw_body[$token] ) )   $score += $raw_body[$token] * $BODY_WEIGHT;

    if ( $score > 0 ) {

      // Canonical intent protection:
      // If token is a URL slug token, ensure it cannot be dominated by body repetition
      if ( isset( $raw_url[ $token ] ) ) {
        $min_canonical = $raw_url[ $token ] * ( $url_data['weight'] ?? 1 );
        $score = max( $score, $min_canonical );
      }

      $scores[ $token ] = $score;
    }
  }

  /**
   * ---------------------------------------------------------
   * PHASE 3: DUAL POOL + DUAL SCORE OUTPUT (parity with API zone_scoring)
   * ---------------------------------------------------------
   * Protected: top FW_SI_KEYWORD_PROTECTED_CAP by merged score (title, h1–h3+, meta, url, emphasis).
   * Body-only: FW_SI_KEYWORD_BODY_TIER1 then TIER2 by first appearance in body text; tier2 × TIER2_MULT on body weight.
   */
  $merged_scores = $scores;

  $protected_tokens = [];
  foreach ( array_keys( $merged_scores ) as $tok ) {
    if ( fw_si_keyword_token_is_protected( $tok, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_em, $raw_meta, $raw_url ) ) {
      $protected_tokens[] = $tok;
    }
  }

  usort(
    $protected_tokens,
    function ( $a, $b ) use ( $merged_scores, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url ) {
      $sa = $merged_scores[ $a ];
      $sb = $merged_scores[ $b ];
      if ( $sa > $sb ) {
        return -1;
      }
      if ( $sa < $sb ) {
        return 1;
      }
      $za = fw_si_keyword_best_zone_index( $a, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url );
      $zb = fw_si_keyword_best_zone_index( $b, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url );
      if ( $za < $zb ) {
        return -1;
      }
      if ( $za > $zb ) {
        return 1;
      }
      return strcmp( $a, $b );
    }
  );

  $protected_kept = array_slice( $protected_tokens, 0, FW_SI_KEYWORD_PROTECTED_CAP );

  $body_first_order = [];
  $seen_bo          = [];
  if ( $body_text !== '' ) {
    foreach ( fw_si_tokenize( $body_text ) as $t ) {
      if ( $t === '' ) {
        continue;
      }
      if ( isset( $seen_bo[ $t ] ) ) {
        continue;
      }
      $seen_bo[ $t ] = true;
      $body_first_order[] = $t;
    }
  }

  $body_only_ordered = [];
  foreach ( $body_first_order as $t ) {
    if ( ! isset( $raw_body[ $t ] ) ) {
      continue;
    }
    if ( fw_si_keyword_token_is_protected( $t, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_em, $raw_meta, $raw_url ) ) {
      continue;
    }
    $body_only_ordered[] = $t;
  }

  $tier1 = array_slice( $body_only_ordered, 0, FW_SI_KEYWORD_BODY_TIER1 );
  $tier2 = array_slice( $body_only_ordered, FW_SI_KEYWORD_BODY_TIER1, FW_SI_KEYWORD_BODY_TIER2 );

  $scores = [];
  foreach ( $protected_kept as $t ) {
    $scores[ $t ] = $merged_scores[ $t ];
  }
  foreach ( $tier1 as $t ) {
    $scores[ $t ] = $raw_body[ $t ] * $BODY_WEIGHT * 1.0;
  }
  foreach ( $tier2 as $t ) {
    $scores[ $t ] = $raw_body[ $t ] * $BODY_WEIGHT * FW_SI_KEYWORD_BODY_TIER2_MULT;
  }

  $all_final = array_keys( $scores );
  usort(
    $all_final,
    function ( $a, $b ) use ( $scores, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url ) {
      $sa = $scores[ $a ];
      $sb = $scores[ $b ];
      if ( $sa > $sb ) {
        return -1;
      }
      if ( $sa < $sb ) {
        return 1;
      }
      $za = fw_si_keyword_best_zone_index( $a, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url );
      $zb = fw_si_keyword_best_zone_index( $b, $raw_title, $raw_h1, $raw_h2, $raw_h3plus, $raw_body, $raw_em, $raw_meta, $raw_url );
      if ( $za < $zb ) {
        return -1;
      }
      if ( $za > $zb ) {
        return 1;
      }
      return strcmp( $a, $b );
    }
  );

  // =========================================================
  // PRIMARY INTENT BOOST (INDEX-TIME ONLY)
  // =========================================================
  $PRIMARY_INTENT_BOOST = fw_si_config( 'primary_intent_boost', 1.6 );

  if ( ! empty( $all_final ) && $PRIMARY_INTENT_BOOST > 1 ) {
    $primary_token = $all_final[0];
    if ( $primary_token !== '' && isset( $scores[ $primary_token ] ) ) {
      $scores[ $primary_token ] *= $PRIMARY_INTENT_BOOST;
    }
  }

    /**
     * Absolute score (log-scaled to prevent domination)
     */
    $absolute = [];
    foreach ( $scores as $k => $v ) {
      // log(1 + x) keeps growth but dampens extremes
      $absolute[ $k ] = round( log( 1 + $v ), 6 );
    }

    /**
     * Relative score (normalized within page)
     */
    $relative = [];
    $sum = array_sum( $scores );
    if ( $sum ) {
      foreach ( $scores as $k => $v ) {
        $relative[ $k ] = round( $v / $sum, 6 );
      }
    }
    
    // DEBUG: preserve raw weighted scores before normalization
    $raw_weighted = $scores;

    $url_depth = isset( $url_data['depth'] ) ? (int) $url_data['depth'] : 0;

    return [
      'absolute'      => $absolute,
      'relative'      => $relative,
      'url_depth'     => $url_depth,
      'post_modified' => $post->post_modified ? strtotime( $post->post_modified ) : 0,
      'post_type'     => $post->post_type,
      'is_homepage'   => (int) get_option( 'page_on_front' ) === (int) $post_id,

      // DEBUG ONLY (not used for ranking)
      '_raw' => [
        'weighted' => $raw_weighted,
        'sum'      => array_sum( $raw_weighted ),
      ],
    ];
}