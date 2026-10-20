<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Product search facets (phase 1): result-pool categories, price range, and
 * variation attributes. Shown only for product-only SERP / Shopping tab, via
 * a slide-out drawer (not a permanent rail).
 *
 * Query params (shareable / paginated):
 * - fw_fcat   CSV of product_cat term IDs
 * - fw_fmin   min price (inclusive)
 * - fw_fmax   max price (inclusive)
 * - fw_fa_{taxonomy}  CSV of attribute option slugs (e.g. fw_fa_pa_color=blue,navy)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Master switch for product facets.
 *
 * @return bool
 */
function fw_si_product_facets_enabled(): bool {
	if ( ! function_exists( 'wc_get_product' ) ) {
		return false;
	}
	/**
	 * Enable/disable product facet drawer on the SERP.
	 *
	 * @param bool $enabled Default true when WooCommerce is present.
	 */
	return (bool) apply_filters( 'fw_si_product_facets_enabled', true );
}

/**
 * Whether current SERP context is product-facet mode (Shopping tab or products-only embed).
 *
 * @param string               $view  SERP view slug.
 * @param array<string,mixed>|null $embed Active embed or null.
 * @return bool
 */
function fw_si_serp_is_product_facet_mode( string $view, $embed = null ): bool {
	if ( ! fw_si_product_facets_enabled() ) {
		return false;
	}
	if ( $view === 'products' ) {
		return true;
	}
	if ( is_array( $embed ) && function_exists( 'fw_si_search_embed_is_products_only' )
		&& fw_si_search_embed_is_products_only( $embed ) ) {
		return true;
	}
	return false;
}

/**
 * Absolute floor for product facet price inputs ($0 allowed).
 *
 * @return float
 */
function fw_si_product_facet_price_input_floor(): float {
	/**
	 * Filter absolute min allowed in facet price inputs.
	 *
	 * @param float $floor Floor amount.
	 */
	return (float) apply_filters( 'fw_si_product_facet_price_input_floor', 0.0 );
}

/**
 * Absolute ceiling for product facet price inputs (high-ticket SKUs, real estate, etc.).
 * Not limited by the current result-set min/max (browser `max` / clamping).
 *
 * @return float
 */
function fw_si_product_facet_price_input_ceiling(): float {
	/**
	 * Filter absolute max allowed in facet price inputs.
	 *
	 * @param float $ceiling Ceiling amount.
	 */
	return (float) apply_filters( 'fw_si_product_facet_price_input_ceiling', 100000000.0 );
}

/**
 * Clamp a user price amount into the input floor/ceiling.
 *
 * @param float $amount Amount.
 * @return float
 */
function fw_si_product_facet_clamp_price_input( float $amount ): float {
	$floor   = fw_si_product_facet_price_input_floor();
	$ceiling = fw_si_product_facet_price_input_ceiling();
	if ( $ceiling < $floor ) {
		$ceiling = $floor;
	}
	return max( $floor, min( $ceiling, $amount ) );
}

/**
 * Empty selection shape.
 *
 * @return array{cats:int[],min:?float,max:?float,attrs:array<string,string[]>}
 */
function fw_si_product_facet_empty_selection(): array {
	return [
		'cats'           => [],
		'min'            => null,
		'max'            => null,
		'attrs'          => [],
		'size_apparel'   => [],
		'size_footwear'  => [],
		'size_hat'       => [],
	];
}

/**
 * Sanitize a list of positive ints from CSV / array input.
 *
 * @param mixed $raw Input.
 * @return int[]
 */
function fw_si_product_facet_parse_id_list( $raw ): array {
	if ( is_array( $raw ) ) {
		$parts = $raw;
	} else {
		$parts = preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : [];
	}
	$out = [];
	foreach ( $parts as $p ) {
		$n = (int) $p;
		if ( $n > 0 ) {
			$out[ $n ] = true;
		}
	}
	return array_map( 'intval', array_keys( $out ) );
}

/**
 * Sanitize CSV of attribute option slugs.
 *
 * @param mixed $raw Input.
 * @return string[]
 */
function fw_si_product_facet_parse_slug_list( $raw ): array {
	if ( is_array( $raw ) ) {
		$parts = $raw;
	} else {
		$parts = preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : [];
	}
	$out = [];
	foreach ( $parts as $p ) {
		$slug = sanitize_title( (string) $p );
		// Keep numeric-ish sizes (7, 10.5) — sanitize_title may alter dots; preserve carefully.
		$raw_s = strtolower( trim( (string) $p ) );
		if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $raw_s ) ) {
			$slug = $raw_s;
		}
		if ( $slug === '' ) {
			continue;
		}
		$out[ $slug ] = true;
	}
	return array_keys( $out );
}

/**
 * Parse active product facet selection from the request (GET).
 *
 * Accepts both CSV (fw_fcat=1,2) and array (fw_fcat[]=1&fw_fcat[]=2) forms.
 *
 * @return array{cats:int[],min:?float,max:?float,attrs:array<string,string[]>}
 */
function fw_si_parse_product_facet_selection(): array {
	$sel = fw_si_product_facet_empty_selection();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public SERP filters (read-only ranking).
	$get = isset( $_GET ) && is_array( $_GET ) ? wp_unslash( $_GET ) : [];

	// Fallback: parse QUERY_STRING when $_GET is incomplete (some hosts/rewrites drop array keys).
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed below with sanitizers.
	$qs = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
	if ( $qs !== '' ) {
		$from_qs = [];
		parse_str( $qs, $from_qs );
		if ( is_array( $from_qs ) ) {
			// Prefer $_GET values when set; fill missing facet keys from QUERY_STRING.
			foreach ( $from_qs as $k => $v ) {
				if ( ! is_string( $k ) ) {
					continue;
				}
				if ( ! array_key_exists( $k, $get ) ) {
					$get[ $k ] = $v;
					continue;
				}
				// If $_GET has empty string but QS has array (or vice versa), prefer richer.
				if ( $get[ $k ] === '' && $v !== '' && $v !== null ) {
					$get[ $k ] = $v;
				}
				if ( ! is_array( $get[ $k ] ) && is_array( $v ) ) {
					$get[ $k ] = $v;
				}
			}
		}
	}

	if ( isset( $get['fw_fcat'] ) ) {
		$sel['cats'] = fw_si_product_facet_parse_id_list( $get['fw_fcat'] );
	}

	if ( isset( $get['fw_fmin'] ) && $get['fw_fmin'] !== '' && is_numeric( $get['fw_fmin'] ) ) {
		$sel['min'] = fw_si_product_facet_clamp_price_input( (float) $get['fw_fmin'] );
	}
	if ( isset( $get['fw_fmax'] ) && $get['fw_fmax'] !== '' && is_numeric( $get['fw_fmax'] ) ) {
		$sel['max'] = fw_si_product_facet_clamp_price_input( (float) $get['fw_fmax'] );
	}
	if ( $sel['min'] !== null && $sel['max'] !== null && $sel['min'] > $sel['max'] ) {
		$tmp        = $sel['min'];
		$sel['min'] = $sel['max'];
		$sel['max'] = $tmp;
	}

	// Attribute facets: fw_fa_pa_color=blue,navy (not size — those use fw_fsz_*).
	// Brand sources (pa_brand, product_brand, …) collapse to one canonical key.
	foreach ( $get as $key => $val ) {
		$key = (string) $key;
		if ( strpos( $key, 'fw_fa_' ) !== 0 ) {
			continue;
		}
		$tax = sanitize_key( substr( $key, strlen( 'fw_fa_' ) ) );
		$tax = rtrim( $tax, '[]' );
		$tax = fw_si_product_facet_normalize_attr_tax_key( $tax );
		if ( $tax === '' || fw_si_product_facet_tax_is_size( $tax ) ) {
			continue;
		}
		$slugs = fw_si_product_facet_parse_slug_list( $val );
		if ( $slugs !== [] ) {
			if ( isset( $sel['attrs'][ $tax ] ) && is_array( $sel['attrs'][ $tax ] ) ) {
				$sel['attrs'][ $tax ] = array_values( array_unique( array_merge( $sel['attrs'][ $tax ], $slugs ) ) );
			} else {
				$sel['attrs'][ $tax ] = $slugs;
			}
		}
	}
	if ( isset( $get['fw_fa'] ) && is_array( $get['fw_fa'] ) ) {
		foreach ( $get['fw_fa'] as $tax => $val ) {
			$tax = fw_si_product_facet_normalize_attr_tax_key( sanitize_key( (string) $tax ) );
			if ( $tax === '' ) {
				continue;
			}
			// Size taxes are handled as apparel/footwear families, not generic attrs.
			if ( fw_si_product_facet_tax_is_size( $tax ) ) {
				continue;
			}
			$slugs = fw_si_product_facet_parse_slug_list( $val );
			if ( $slugs !== [] ) {
				if ( isset( $sel['attrs'][ $tax ] ) && is_array( $sel['attrs'][ $tax ] ) ) {
					$sel['attrs'][ $tax ] = array_values( array_unique( array_merge( $sel['attrs'][ $tax ], $slugs ) ) );
				} else {
					$sel['attrs'][ $tax ] = $slugs;
				}
			}
		}
	}

	// Product-line size systems (same WC size attribute, separate query params).
	if ( isset( $get['fw_fsz_apparel'] ) ) {
		$sel['size_apparel'] = fw_si_product_facet_parse_slug_list( $get['fw_fsz_apparel'] );
	}
	if ( isset( $get['fw_fsz_footwear'] ) ) {
		$sel['size_footwear'] = fw_si_product_facet_parse_slug_list( $get['fw_fsz_footwear'] );
	}
	if ( isset( $get['fw_fsz_hat'] ) ) {
		$sel['size_hat'] = fw_si_product_facet_parse_slug_list( $get['fw_fsz_hat'] );
	}

	// Progressive disclosure: secondary filters require a category selection.
	if ( empty( $sel['cats'] ) ) {
		$sel['min']           = null;
		$sel['max']           = null;
		$sel['attrs']         = [];
		$sel['size_apparel']  = [];
		$sel['size_footwear'] = [];
		$sel['size_hat']      = [];
	} else {
		// Drop generic size attr keys if someone still used fw_fa_pa_size.
		if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
			foreach ( array_keys( $sel['attrs'] ) as $tax ) {
				if ( fw_si_product_facet_tax_is_size( (string) $tax ) ) {
					unset( $sel['attrs'][ $tax ] );
				}
			}
		}
	}

	/**
	 * Filter parsed product facet selection.
	 *
	 * @param array $sel Selection bag.
	 */
	$filtered = apply_filters( 'fw_si_parse_product_facet_selection', $sel );
	return is_array( $filtered ) ? $filtered : $sel;
}

/**
 * Whether a facet option slug is among the selected slugs (case/sanitize tolerant).
 *
 * @param string   $slug     Option slug from catalog.
 * @param string[] $selected Selected slugs.
 * @return bool
 */
function fw_si_product_facet_slug_is_selected( string $slug, array $selected ): bool {
	$slug = (string) $slug;
	if ( $slug === '' || $selected === [] ) {
		return false;
	}
	$slug_l = strtolower( $slug );
	$slug_s = sanitize_title( $slug );
	foreach ( $selected as $s ) {
		$s = (string) $s;
		if ( $s === $slug || strtolower( $s ) === $slug_l ) {
			return true;
		}
		if ( sanitize_title( $s ) === $slug_s && $slug_s !== '' ) {
			return true;
		}
		// Numeric sizes (7 vs 7.0).
		if ( is_numeric( $s ) && is_numeric( $slug ) && (float) $s === (float) $slug ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether any drawer selection is active.
 *
 * @param array<string,mixed> $sel Selection.
 * @return bool
 */
function fw_si_product_facet_selection_active( array $sel ): bool {
	if ( ! empty( $sel['cats'] ) ) {
		return true;
	}
	if ( isset( $sel['min'] ) && $sel['min'] !== null ) {
		return true;
	}
	if ( isset( $sel['max'] ) && $sel['max'] !== null ) {
		return true;
	}
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( $sel['attrs'] as $slugs ) {
			if ( is_array( $slugs ) && $slugs !== [] ) {
				return true;
			}
		}
	}
	if ( ! empty( $sel['size_apparel'] ) && is_array( $sel['size_apparel'] ) ) {
		return true;
	}
	if ( ! empty( $sel['size_footwear'] ) && is_array( $sel['size_footwear'] ) ) {
		return true;
	}
	if ( ! empty( $sel['size_hat'] ) && is_array( $sel['size_hat'] ) ) {
		return true;
	}
	return false;
}

/**
 * Count discrete active facet choices (for badge).
 *
 * @param array<string,mixed> $sel Selection.
 * @return int
 */
function fw_si_product_facet_selection_count( array $sel ): int {
	$n = 0;
	if ( ! empty( $sel['cats'] ) && is_array( $sel['cats'] ) ) {
		$n += count( $sel['cats'] );
	}
	if ( isset( $sel['min'] ) && $sel['min'] !== null ) {
		$n++;
	}
	if ( isset( $sel['max'] ) && $sel['max'] !== null ) {
		$n++;
	}
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( $sel['attrs'] as $slugs ) {
			if ( is_array( $slugs ) ) {
				$n += count( $slugs );
			}
		}
	}
	if ( ! empty( $sel['size_apparel'] ) && is_array( $sel['size_apparel'] ) ) {
		$n += count( $sel['size_apparel'] );
	}
	if ( ! empty( $sel['size_footwear'] ) && is_array( $sel['size_footwear'] ) ) {
		$n += count( $sel['size_footwear'] );
	}
	if ( ! empty( $sel['size_hat'] ) && is_array( $sel['size_hat'] ) ) {
		$n += count( $sel['size_hat'] );
	}
	return $n;
}

/**
 * Query args to preserve facets on pagination / tab links / forms.
 *
 * @param array<string,mixed> $sel Selection.
 * @return array<string,string>
 */
function fw_si_product_facet_query_args( array $sel ): array {
	$args = [];
	if ( ! empty( $sel['cats'] ) && is_array( $sel['cats'] ) ) {
		$args['fw_fcat'] = implode( ',', array_map( 'intval', $sel['cats'] ) );
	}
	// Secondary only when categories active.
	if ( empty( $sel['cats'] ) ) {
		return $args;
	}
	if ( isset( $sel['min'] ) && $sel['min'] !== null ) {
		$args['fw_fmin'] = (string) $sel['min'];
	}
	if ( isset( $sel['max'] ) && $sel['max'] !== null ) {
		$args['fw_fmax'] = (string) $sel['max'];
	}
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( $sel['attrs'] as $tax => $slugs ) {
			if ( ! is_array( $slugs ) || $slugs === [] ) {
				continue;
			}
			$tax = sanitize_key( (string) $tax );
			if ( $tax === '' || fw_si_product_facet_tax_is_size( $tax ) ) {
				continue;
			}
			$tax = fw_si_product_facet_normalize_attr_tax_key( $tax );
			$args[ 'fw_fa_' . $tax ] = implode( ',', $slugs );
		}
	}
	if ( ! empty( $sel['size_apparel'] ) && is_array( $sel['size_apparel'] ) ) {
		$args['fw_fsz_apparel'] = implode( ',', $sel['size_apparel'] );
	}
	if ( ! empty( $sel['size_footwear'] ) && is_array( $sel['size_footwear'] ) ) {
		$args['fw_fsz_footwear'] = implode( ',', $sel['size_footwear'] );
	}
	if ( ! empty( $sel['size_hat'] ) && is_array( $sel['size_hat'] ) ) {
		$args['fw_fsz_hat'] = implode( ',', $sel['size_hat'] );
	}
	return $args;
}

/**
 * Keys used by product facets (for remove_query_arg clear-all).
 *
 * @param array<string,mixed> $sel Selection (to discover attr keys).
 * @return string[]
 */
function fw_si_product_facet_query_keys( array $sel = [] ): array {
	$keys = [ 'fw_fcat', 'fw_fmin', 'fw_fmax', 'fw_page', 'fw_fsz_apparel', 'fw_fsz_footwear', 'fw_fsz_hat' ];
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( array_keys( $sel['attrs'] ) as $tax ) {
			$keys[] = 'fw_fa_' . sanitize_key( (string) $tax );
		}
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Enumerate public GET keys for remove_query_arg clear-all only (no state change).
	if ( isset( $_GET ) && is_array( $_GET ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same block as above.
		foreach ( array_keys( $_GET ) as $k ) {
			if ( is_string( $k ) && ( strpos( $k, 'fw_fa_' ) === 0 || strpos( $k, 'fw_fsz_' ) === 0 ) ) {
				$keys[] = $k;
			}
		}
	}
	return array_values( array_unique( $keys ) );
}

/**
 * Resolve payload result ids to product post IDs (deduped, order preserved).
 *
 * Uses the full search-result id list by default — do not re-cap below what
 * the query already returned. A low second cap drops whole categories that
 * appear later in ranking (e.g. Pants on a large "*", ranked below shoes).
 *
 * Very large catalogs (millions+) cannot be faceted by loading every product
 * into PHP; facet domains should come from search aggregations / a bounded
 * hit pool from the API. This function only materializes ids the SERP already
 * has in the payload.
 *
 * @param array $ids Payload product list.
 * @return int[]
 */
function fw_si_product_facet_normalize_product_ids( array $ids ): array {
	$out  = [];
	$seen = [];
	/**
	 * Optional hard cap on product IDs used for SERP product facets.
	 * Default 0 = no cap (every product id in the search payload).
	 * Only set a positive limit for emergency memory protection; prefer
	 * shrinking the API hit list instead of re-capping here.
	 *
	 * @param int $limit 0 = unlimited relative to payload size.
	 */
	$limit = (int) apply_filters( 'fw_si_product_facet_pool_limit', 0 );
	foreach ( $ids as $id ) {
		if ( $limit > 0 && count( $out ) >= $limit ) {
			break;
		}
		$pid = function_exists( 'fw_si_result_id_to_product_post_id' )
			? fw_si_result_id_to_product_post_id( $id )
			: 0;
		if ( $pid <= 0 ) {
			// Fallback: numeric product posts.
			if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) {
				$pid = (int) $id;
				if ( $pid > 0 && get_post_type( $pid ) !== 'product' ) {
					$pid = 0;
				}
			}
		}
		if ( $pid <= 0 || isset( $seen[ $pid ] ) ) {
			continue;
		}
		$seen[ $pid ] = true;
		$out[]        = $pid;
	}
	return $out;
}

/**
 * Known brand taxonomies (Woo Brands, Perfect Brands, YITH, etc.).
 *
 * @return string[]
 */
function fw_si_product_facet_brand_taxonomies(): array {
	$candidates = [
		'product_brand',
		'product_brands',
		'pwb-brand',
		'yith_product_brand',
		'berocket_brand',
	];
	/**
	 * Filter product brand taxonomies recognized by product facets.
	 *
	 * @param string[] $candidates Taxonomy names.
	 */
	$candidates = apply_filters( 'fw_si_product_facet_brand_taxonomies', $candidates );
	$out        = [];
	foreach ( (array) $candidates as $tax ) {
		$tax = sanitize_key( (string) $tax );
		if ( $tax !== '' && taxonomy_exists( $tax ) ) {
			$out[] = $tax;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Whether a taxonomy / attribute is a brand dimension.
 *
 * @param string $tax Taxonomy (pa_brand, product_brand, …).
 * @return bool
 */
function fw_si_product_facet_tax_is_brand( string $tax ): bool {
	$tax = strtolower( sanitize_key( $tax ) );
	if ( $tax === '' ) {
		return false;
	}
	if ( in_array( $tax, fw_si_product_facet_brand_taxonomies(), true ) ) {
		return true;
	}
	// Global attribute "Brand" (pa_brand) and similar.
	if ( preg_match( '/(?:^|_)brands?$/', $tax ) ) {
		return true;
	}
	/**
	 * Filter whether a taxonomy is treated as Brand for product facets.
	 *
	 * @param bool   $is_brand Default.
	 * @param string $tax      Taxonomy.
	 */
	return (bool) apply_filters( 'fw_si_product_facet_tax_is_brand', false, $tax );
}

/**
 * Canonical key used in the drawer/selection bag for all brand sources.
 *
 * Prefer a registered brand taxonomy (admin "Brands") when present so URLs /
 * labels line up with WP; otherwise use pa_brand (attribute).
 *
 * @return string
 */
function fw_si_product_facet_canonical_brand_key(): string {
	$taxes = fw_si_product_facet_brand_taxonomies();
	if ( $taxes !== [] ) {
		// Prefer WooCommerce native product_brand when registered.
		if ( in_array( 'product_brand', $taxes, true ) ) {
			return 'product_brand';
		}
		return (string) $taxes[0];
	}
	return 'pa_brand';
}

/**
 * Normalize attribute selection keys so pa_brand / product_brand share one bag.
 *
 * @param string $tax Raw tax from request or map.
 * @return string
 */
function fw_si_product_facet_normalize_attr_tax_key( string $tax ): string {
	$tax = sanitize_key( $tax );
	if ( $tax === '' ) {
		return '';
	}
	if ( fw_si_product_facet_tax_is_brand( $tax ) ) {
		return fw_si_product_facet_canonical_brand_key();
	}
	return $tax;
}

/**
 * Collect live attribute option slugs for a product (parent + variation values).
 * Brands are merged from global attributes *and* brand taxonomies.
 *
 * @param WC_Product|object $product Product.
 * @return array<string,array<string,string>> tax => [ slug => label ]
 */
function fw_si_product_facet_product_attribute_map( $product ): array {
	$map = [];
	if ( ! is_object( $product ) || ! method_exists( $product, 'get_attributes' ) ) {
		return fw_si_product_facet_merge_brand_sources( $product, $map );
	}
	$attrs = $product->get_attributes();
	if ( ! is_array( $attrs ) ) {
		return fw_si_product_facet_merge_brand_sources( $product, $map );
	}
	foreach ( $attrs as $attr ) {
		if ( is_object( $attr ) && method_exists( $attr, 'get_id' ) ) {
			// WC_Product_Attribute.
			if ( method_exists( $attr, 'get_variation' ) && ! $attr->get_variation() && method_exists( $attr, 'is_taxonomy' ) && ! $attr->is_taxonomy() ) {
				// Keep non-taxonomy filterable attrs as custom: skip for phase 1 hard filter reliability.
			}
			if ( method_exists( $attr, 'is_taxonomy' ) && $attr->is_taxonomy() ) {
				$tax = method_exists( $attr, 'get_name' ) ? (string) $attr->get_name() : '';
				$tax = sanitize_key( $tax );
				if ( $tax === '' || strpos( $tax, 'pa_' ) !== 0 ) {
					continue;
				}
				$options = method_exists( $attr, 'get_options' ) ? $attr->get_options() : [];
				if ( ! is_array( $options ) ) {
					continue;
				}
				foreach ( $options as $opt ) {
					if ( is_numeric( $opt ) ) {
						$term = get_term( (int) $opt, $tax );
						if ( $term && ! is_wp_error( $term ) ) {
							$slug = (string) $term->slug;
							$name = (string) $term->name;
							if ( $slug !== '' ) {
								$map[ $tax ][ $slug ] = $name !== '' ? $name : $slug;
							}
						}
					} else {
						$slug = sanitize_title( (string) $opt );
						$raw  = strtolower( trim( (string) $opt ) );
						if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $raw ) ) {
							$slug = $raw;
						}
						if ( $slug !== '' ) {
							$map[ $tax ][ $slug ] = (string) $opt;
						}
					}
				}
			}
		} elseif ( is_string( $attr ) ) {
			// Legacy serialised attributes skipped.
			continue;
		}
	}

	// Variation-level options sometimes only live on children for variable products.
	if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) && method_exists( $product, 'get_available_variations' ) ) {
		// Avoid get_available_variations (heavy); use attribute taxonomies already loaded + children meta when missing.
		// If tax attribute options already present, good enough for phase 1.
	}

	return fw_si_product_facet_merge_brand_sources( $product, $map );
}

/**
 * Fold brand attribute + brand taxonomy terms into one canonical Brand facet key.
 *
 * When a product has brands in *both* places, taxonomy terms are treated as primary
 * for listing order, but attribute values are still kept so filters match either source.
 *
 * @param WC_Product|object|null $product Product.
 * @param array<string,array<string,string>> $map Attribute map so far.
 * @return array<string,array<string,string>>
 */
function fw_si_product_facet_merge_brand_sources( $product, array $map ): array {
	$product_id = 0;
	if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
		$product_id = (int) $product->get_id();
	}

	$from_attr = [];
	$from_tax  = [];

	// Pull any brand-like keys already in the attribute map.
	foreach ( $map as $tax => $slug_labels ) {
		if ( ! fw_si_product_facet_tax_is_brand( (string) $tax ) ) {
			continue;
		}
		if ( is_array( $slug_labels ) ) {
			foreach ( $slug_labels as $slug => $label ) {
				$slug = (string) $slug;
				if ( $slug === '' ) {
					continue;
				}
				$from_attr[ $slug ] = (string) ( $label !== '' ? $label : $slug );
			}
		}
		unset( $map[ $tax ] );
	}

	// Brand taxonomies (admin Brands column / Brands menu).
	if ( $product_id > 0 ) {
		foreach ( fw_si_product_facet_brand_taxonomies() as $tax ) {
			$terms = get_the_terms( $product_id, $tax );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$slug = (string) $term->slug;
				$name = (string) $term->name;
				if ( $slug === '' ) {
					continue;
				}
				$from_tax[ $slug ] = $name !== '' ? $name : $slug;
			}
		}
	}

	/**
	 * Filter brand slug=>label maps collected for one product.
	 *
	 * @param array<string,string> $from_tax  From brand taxonomies.
	 * @param array<string,string> $from_attr From global attributes (pa_brand…).
	 * @param int                  $product_id Product ID.
	 */
	$filtered = apply_filters( 'fw_si_product_facet_product_brand_maps', [ $from_tax, $from_attr ], $product_id );
	if ( is_array( $filtered ) && count( $filtered ) >= 2 ) {
		$from_tax  = is_array( $filtered[0] ) ? $filtered[0] : $from_tax;
		$from_attr = is_array( $filtered[1] ) ? $filtered[1] : $from_attr;
	}

	// Union: taxonomy values first (primary when both present), then attribute values.
	// Same slug from either source remains one option; attr-only brands still appear.
	$merged = $from_tax;
	foreach ( $from_attr as $slug => $label ) {
		if ( ! isset( $merged[ $slug ] ) ) {
			$merged[ $slug ] = $label;
		}
	}

	if ( $merged !== [] ) {
		$map[ fw_si_product_facet_canonical_brand_key() ] = $merged;
	}

	return $map;
}

/**
 * Human label for an attribute taxonomy.
 *
 * @param string $tax Taxonomy (pa_color).
 * @return string
 */
function fw_si_product_facet_attribute_label( string $tax ): string {
	$tax = sanitize_key( $tax );
	if ( fw_si_product_facet_tax_is_brand( $tax ) ) {
		return __( 'Brand', 'searchus' );
	}
	if ( function_exists( 'wc_attribute_label' ) ) {
		$label = wc_attribute_label( $tax );
		if ( is_string( $label ) && $label !== '' ) {
			return $label;
		}
	}
	$name = taxonomy_exists( $tax ) ? get_taxonomy( $tax ) : null;
	if ( $name && ! empty( $name->labels->singular_name ) ) {
		return (string) $name->labels->singular_name;
	}
	$plain = preg_replace( '/^pa_/', '', $tax );
	return $plain !== '' ? ucwords( str_replace( [ '-', '_' ], ' ', (string) $plain ) ) : $tax;
}

/**
 * Whether a size option slug is footwear (numeric) vs apparel (letter grades).
 *
 * @param string $slug Option slug.
 * @return string 'shoe'|'apparel'|'other'
 */
function fw_si_product_facet_size_option_kind( string $slug ): string {
	$slug = strtolower( trim( $slug ) );
	if ( $slug === '' ) {
		return 'other';
	}
	// US/UK shoe sizes like 7, 10.5, 13.
	if ( preg_match( '/^[0-9]{1,2}(?:\.[05])?$/', $slug ) ) {
		return 'shoe';
	}
	// Common apparel letter grades (incl. WC title-case slugs).
	$apparel = [
		'xxxs', 'xxs', 'xs', 's', 'm', 'l', 'xl', 'xxl', 'xxxl', 'xxxxl',
		'2xl', '3xl', '4xl', '5xl', '6xl',
		'one-size', 'onesize', 'os', 'osfa',
	];
	if ( in_array( $slug, $apparel, true ) ) {
		return 'apparel';
	}
	if ( preg_match( '/^(?:xx?x?s|x?s|m|x?l|xx?x?l|\d+x\.?l)$/i', $slug ) ) {
		return 'apparel';
	}
	return 'other';
}

/**
 * Whether a product attribute taxonomy is a size dimension.
 *
 * @param string $tax Taxonomy name.
 * @return bool
 */
function fw_si_product_facet_tax_is_size( string $tax ): bool {
	$tax = strtolower( sanitize_key( $tax ) );
	if ( $tax === '' ) {
		return false;
	}
	// pa_size, size, product_size, shoe-size, clothing_size, etc.
	if ( preg_match( '/(?:^|_)size(?:$|_)/', $tax ) ) {
		return true;
	}
	return (bool) apply_filters( 'fw_si_product_facet_tax_is_size', false, $tax );
}

/**
 * Lightweight plural → singular for product type matching.
 *
 * @param string $token Token.
 * @return string
 */
function fw_si_product_facet_singularize_token( string $token ): string {
	$t = strtolower( trim( $token ) );
	if ( strlen( $t ) < 4 ) {
		return $t;
	}
	$irregular = [
		'hoodies'    => 'hoodie',
		'shoes'      => 'shoe',
		'boots'      => 'boot',
		'sneakers'   => 'sneaker',
		'sandals'    => 'sandal',
		'shirts'     => 'shirt',
		'tshirts'    => 'tshirt',
		'tees'       => 'tee',
		'jackets'    => 'jacket',
		'sweaters'   => 'sweater',
		'hats'       => 'hat',
		'caps'       => 'cap',
		'pants'      => 'pant',
		'shorts'     => 'short',
		'dresses'    => 'dress',
		'skirts'     => 'skirt',
		'bags'       => 'bag',
		'backpacks'  => 'backpack',
	];
	if ( isset( $irregular[ $t ] ) ) {
		return $irregular[ $t ];
	}
	if ( substr( $t, -3 ) === 'ies' && strlen( $t ) > 4 ) {
		return substr( $t, 0, -3 ) . 'y';
	}
	if ( substr( $t, -2 ) === 'es' && strlen( $t ) > 4 && ! in_array( substr( $t, -3, 1 ), [ 's', 'x', 'z' ], true ) ) {
		// Keep simple: shoes → shoe handled; boxes → box rare.
	}
	if ( substr( $t, -1 ) === 's' && substr( $t, -2 ) !== 'ss' ) {
		return substr( $t, 0, -1 );
	}
	return $t;
}

/**
 * Infer product line family from free-text type tokens.
 *
 * @param string[] $tokens Type tokens.
 * @return string footwear|apparel|hat|accessory|unknown
 */
function fw_si_product_facet_infer_line_family( array $tokens ): string {
	$footwear = [
		'shoe', 'boot', 'sneaker', 'sandal', 'footwear', 'trainer', 'loafer',
		'hiking', 'cleat', 'slipper',
	];
	$apparel  = [
		'hoodie', 'shirt', 'tshirt', 'tee', 'sweater', 'sweatshirt', 'pullover',
		'jacket', 'coat', 'pant', 'short', 'dress', 'skirt', 'top', 'blouse',
		'jean', 'legging', 'sock', 'underwear', 'bra', 'hoodie', 'trouser',
		'cardigan', 'vest', 'polo', 'parka', 'anorak', 'windbreaker',
	];
	// Headwear gets its own size system (S/M/L → "Hat Sizes"), not clothing.
	$hat = [
		'hat', 'cap', 'beanie', 'visor', 'fedora', 'trilby', 'beret', 'headwear',
	];
	// Non-sized / non-apparel-size accessories (bags, etc.).
	$accessory = [
		'bag', 'backpack', 'belt', 'scarf', 'glove',
		'wallet', 'watch', 'sunglass', 'pack',
	];

	$scores = [ 'footwear' => 0, 'apparel' => 0, 'hat' => 0, 'accessory' => 0 ];
	foreach ( $tokens as $tok ) {
		$t = fw_si_product_facet_singularize_token( (string) $tok );
		foreach ( $footwear as $w ) {
			if ( $t === $w || strpos( $t, $w ) === 0 ) {
				$scores['footwear']++;
			}
		}
		foreach ( $apparel as $w ) {
			if ( $t === $w || strpos( $t, $w ) === 0 ) {
				$scores['apparel']++;
			}
		}
		foreach ( $hat as $w ) {
			if ( $t === $w || strpos( $t, $w ) === 0 ) {
				$scores['hat']++;
			}
		}
		foreach ( $accessory as $w ) {
			if ( $t === $w || strpos( $t, $w ) === 0 ) {
				$scores['accessory']++;
			}
		}
	}
	arsort( $scores );
	$top = (string) key( $scores );
	if ( (int) $scores[ $top ] <= 0 ) {
		return 'unknown';
	}
	return $top;
}

/**
 * Which size facet bucket a product option belongs to for shared `pa_size`.
 *
 * @param string $family Product line family.
 * @param string $slug   Size option slug.
 * @return string|null apparel|footwear|hat|null (null = do not show size for this product)
 */
function fw_si_product_facet_size_bucket_for_product( string $family, string $slug ): ?string {
	$family = strtolower( $family );
	if ( $family === 'footwear' ) {
		return 'footwear';
	}
	if ( $family === 'hat' ) {
		return 'hat';
	}
	if ( $family === 'apparel' ) {
		return 'apparel';
	}
	// Bags / generic accessories: no size facet even if bad data still has pa_size.
	if ( $family === 'accessory' ) {
		return null;
	}
	// Unknown: shoe-like digits → footwear; letter grades → clothing (default "rest").
	$sk = fw_si_product_facet_size_option_kind( $slug );
	if ( $sk === 'shoe' ) {
		return 'footwear';
	}
	if ( $sk === 'apparel' ) {
		return 'apparel';
	}
	return null;
}

/**
 * Extract facet context from the original search query.
 *
 * @param string $query Full search string.
 * @return array{
 *   type_tokens:string[],
 *   size_kind:?string,
 *   line_family:string,
 *   residual:string
 * }
 */
function fw_si_product_facet_query_context( string $query ): array {
	$raw = trim( $query );
	$out = [
		'type_tokens'  => [],
		'size_kind'    => null, // apparel|shoe|null
		'line_family'  => 'unknown',
		'residual'     => $raw,
	];
	if ( $raw === '' ) {
		return $out;
	}

	// Residual after price language is stripped.
	$work = $raw;
	if ( function_exists( 'fw_si_parse_query_price_constraints' ) ) {
		$pc = fw_si_parse_query_price_constraints( $raw );
		if ( is_array( $pc ) && ! empty( $pc['search_query'] ) ) {
			$work = (string) $pc['search_query'];
		} elseif ( is_array( $pc ) && ! empty( $pc['active'] ) && (string) ( $pc['search_query'] ?? '' ) === '' ) {
			$work = '';
		}
	}

	// Detect size system from query (before stripping).
	$size_kind_votes = [ 'apparel' => 0, 'shoe' => 0 ];
	if ( function_exists( 'fw_si_wc_query_variant_option_slugs' ) ) {
		$slugs = fw_si_wc_query_variant_option_slugs( $raw );
		foreach ( array_keys( is_array( $slugs ) ? $slugs : [] ) as $slug ) {
			$kind = fw_si_product_facet_size_option_kind( (string) $slug );
			if ( $kind === 'apparel' || $kind === 'shoe' ) {
				$size_kind_votes[ $kind ]++;
			}
		}
	}
	// Bare patterns: "size 2xl" / "size 11".
	if ( preg_match_all( '/\b(?:size|sz)\s*[:=\-]?\s*([a-z0-9][a-z0-9.\-]*)/i', $raw, $mm ) ) {
		foreach ( $mm[1] as $raw_sz ) {
			$kind = fw_si_product_facet_size_option_kind( strtolower( (string) $raw_sz ) );
			if ( $kind === 'apparel' || $kind === 'shoe' ) {
				$size_kind_votes[ $kind ]++;
			}
		}
	}
	if ( $size_kind_votes['apparel'] > 0 && $size_kind_votes['shoe'] === 0 ) {
		$out['size_kind'] = 'apparel';
	} elseif ( $size_kind_votes['shoe'] > 0 && $size_kind_votes['apparel'] === 0 ) {
		$out['size_kind'] = 'shoe';
	} elseif ( $size_kind_votes['apparel'] > $size_kind_votes['shoe'] ) {
		$out['size_kind'] = 'apparel';
	} elseif ( $size_kind_votes['shoe'] > $size_kind_votes['apparel'] ) {
		$out['size_kind'] = 'shoe';
	}

	// Strip variant phrases (color/size language) so “hoodie blue 2xl” → hoodie.
	if ( function_exists( 'fw_si_wc_get_variant_alias_map' ) && function_exists( 'fw_si_wc_normalize_alias_phrase' ) ) {
		$map     = fw_si_wc_get_variant_alias_map();
		$residue = function_exists( 'fw_si_wc_normalize_alias_phrase' )
			? fw_si_wc_normalize_alias_phrase( $work )
			: strtolower( $work );
		$phrases = [];
		if ( is_array( $map ) ) {
			foreach ( $map as $slug => $list ) {
				$phrases[] = fw_si_wc_normalize_alias_phrase( (string) $slug );
				if ( is_array( $list ) ) {
					foreach ( $list as $phrase ) {
						$phrases[] = fw_si_wc_normalize_alias_phrase( (string) $phrase );
					}
				}
			}
		}
		$phrases = array_values( array_unique( array_filter( $phrases ) ) );
		usort(
			$phrases,
			static function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);
		foreach ( $phrases as $phrase ) {
			if ( $phrase === '' || strpos( $residue, $phrase ) === false ) {
				continue;
			}
			// Allow trailing punctuation (query often has "2xl, blue").
			$boundary = '/(?:^|\s)' . preg_quote( $phrase, '/' ) . '(?=\s|[,\.;:!?\/]|$)(?:[,\.;:!?\/])?/';
			if ( strpos( $phrase, ' ' ) === false ) {
				if ( ! preg_match( $boundary, $residue ) ) {
					continue;
				}
			}
			$residue = preg_replace( $boundary, ' ', $residue );
			$residue = fw_si_wc_normalize_alias_phrase( is_string( $residue ) ? $residue : '' );
		}
		// Strip leftover "size" / "sz" operators and stray commas.
		$residue = preg_replace( '/\b(?:size|sz|color|colour)\b/i', ' ', $residue );
		$residue = preg_replace( '/[,\.;:!?\/]+/', ' ', is_string( $residue ) ? $residue : '' );
		$work    = trim( preg_replace( '/\s+/', ' ', is_string( $residue ) ? $residue : '' ) );
	}

	$out['residual'] = $work;

	// Type tokens.
	$stop = [
		'the', 'a', 'an', 'and', 'or', 'for', 'with', 'from', 'in', 'on', 'of', 'to',
		'by', 'at', 'is', 'are', 'my', 'our', 'your', 'this', 'that', 'mens', 'men',
		'womens', 'women', 'kids', 'boys', 'girls', 'new', 'best',
	];
	$parts = preg_split( '/[^a-z0-9]+/i', strtolower( $work ), -1, PREG_SPLIT_NO_EMPTY );
	$parts = is_array( $parts ) ? $parts : [];
	$tokens = [];
	foreach ( $parts as $p ) {
		$p = (string) $p;
		if ( strlen( $p ) < 3 ) {
			continue;
		}
		if ( in_array( $p, $stop, true ) ) {
			continue;
		}
		// Skip pure numbers (already stripped as sizes ideally).
		if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $p ) ) {
			continue;
		}
		// Skip residual size/color option tokens that didn't strip (e.g. 2xl).
		$kind = fw_si_product_facet_size_option_kind( $p );
		if ( $kind === 'apparel' || $kind === 'shoe' ) {
			continue;
		}
		$tokens[] = fw_si_product_facet_singularize_token( $p );
	}
	$tokens = array_values( array_unique( $tokens ) );
	$out['type_tokens'] = $tokens;
	$out['line_family'] = fw_si_product_facet_infer_line_family( $tokens );

	// If no explicit size system in query, infer from product line.
	if ( $out['size_kind'] === null ) {
		if ( $out['line_family'] === 'footwear' ) {
			$out['size_kind'] = 'shoe';
		} elseif ( $out['line_family'] === 'apparel' ) {
			$out['size_kind'] = 'apparel';
		}
	}

	/**
	 * Filter query context used for product facet type-locking.
	 *
	 * @param array  $out   Context.
	 * @param string $query Original query.
	 */
	$filtered = apply_filters( 'fw_si_product_facet_query_context', $out, $raw );
	return is_array( $filtered ) ? $filtered : $out;
}

/**
 * Haystack text for type matching a product.
 *
 * @param int $product_id Product ID.
 * @return string Lowercase blob.
 */
function fw_si_product_facet_product_type_haystack( int $product_id ): string {
	$parts = [];
	$post  = get_post( $product_id );
	if ( $post instanceof WP_Post ) {
		$parts[] = (string) $post->post_title;
		$parts[] = (string) $post->post_name;
		$parts[] = wp_strip_all_tags( (string) $post->post_excerpt );
	}
	$taxes = [ 'product_cat', 'product_tag' ];
	if ( taxonomy_exists( 'product_brand' ) ) {
		$taxes[] = 'product_brand';
	}
	foreach ( $taxes as $tax ) {
		$terms = get_the_terms( $product_id, $tax );
		if ( ! is_array( $terms ) ) {
			continue;
		}
		foreach ( $terms as $term ) {
			if ( $term && ! is_wp_error( $term ) ) {
				$parts[] = (string) $term->name;
				$parts[] = (string) $term->slug;
			}
		}
	}
	return strtolower( implode( ' ', $parts ) );
}

/**
 * Narrow product IDs to those that match query type tokens when possible.
 *
 * @param int[]               $ids     Product IDs.
 * @param array<string,mixed> $context Query context.
 * @return int[]
 */
function fw_si_product_facet_type_aligned_ids( array $ids, array $context ): array {
	$tokens = isset( $context['type_tokens'] ) && is_array( $context['type_tokens'] )
		? $context['type_tokens']
		: [];
	if ( $tokens === [] || $ids === [] ) {
		return $ids;
	}

	$scored = [];
	foreach ( $ids as $pid ) {
		$pid = (int) $pid;
		if ( $pid <= 0 ) {
			continue;
		}
		$hay   = fw_si_product_facet_product_type_haystack( $pid );
		$score = 0;
		foreach ( $tokens as $tok ) {
			$tok = (string) $tok;
			if ( $tok === '' || strlen( $tok ) < 3 ) {
				continue;
			}
			// Word-ish boundary match so "hat" does not match "that".
			if ( preg_match( '/(?:^|[^a-z0-9])' . preg_quote( $tok, '/' ) . '(?:s|es)?(?:[^a-z0-9]|$)/i', $hay ) ) {
				$score += 2;
			} elseif ( strpos( $hay, $tok ) !== false ) {
				$score += 1;
			}
		}
		if ( $score > 0 ) {
			$scored[ $pid ] = $score;
		}
	}

	if ( $scored === [] ) {
		return $ids;
	}

	// Prefer higher scores; keep original relative order within same score via stable uasort.
	$order = array_flip( array_values( array_map( 'intval', $ids ) ) );
	uksort(
		$scored,
		static function ( $a, $b ) use ( $scored, $order ) {
			if ( $scored[ $a ] !== $scored[ $b ] ) {
				return $scored[ $b ] <=> $scored[ $a ];
			}
			return ( $order[ $a ] ?? 0 ) <=> ( $order[ $b ] ?? 0 );
		}
	);
	$aligned = array_map( 'intval', array_keys( $scored ) );

	$min_keep = (int) apply_filters( 'fw_si_product_facet_type_align_min', 2 );
	if ( $min_keep < 1 ) {
		$min_keep = 1;
	}
	// Only lock when we retained a meaningful slice of the pool (avoid over-narrow on weak matches).
	$ratio = count( $aligned ) / max( 1, count( $ids ) );
	$min_ratio = (float) apply_filters( 'fw_si_product_facet_type_align_min_ratio', 0.02 );
	if ( count( $aligned ) < $min_keep ) {
		return $ids;
	}
	if ( $ratio < $min_ratio && count( $aligned ) < 5 ) {
		return $ids;
	}

	/**
	 * Filter type-aligned product IDs for facet catalog.
	 *
	 * @param int[] $aligned Aligned IDs.
	 * @param int[] $ids     Original IDs.
	 * @param array $context Context.
	 */
	$filtered = apply_filters( 'fw_si_product_facet_type_aligned_ids', $aligned, $ids, $context );
	return is_array( $filtered ) ? array_values( array_map( 'intval', $filtered ) ) : $aligned;
}

/**
 * Infer product line family for one product from categories + title.
 *
 * footwear | apparel | hat | accessory | unknown — used to treat the same
 * global `pa_size` attribute as shoe / clothing / hat sizes without
 * requiring merchants to create separate attributes.
 *
 * @param int $product_id Product ID.
 * @return string
 */
function fw_si_product_facet_product_line_family( int $product_id ): string {
	static $cache = [];
	if ( isset( $cache[ $product_id ] ) ) {
		return $cache[ $product_id ];
	}
	$tokens = [];
	$post   = get_post( $product_id );
	if ( $post instanceof WP_Post ) {
		$parts = preg_split( '/[^a-z0-9]+/i', strtolower( (string) $post->post_title ), -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $parts ) ) {
			foreach ( $parts as $p ) {
				if ( strlen( (string) $p ) >= 3 ) {
					$tokens[] = fw_si_product_facet_singularize_token( (string) $p );
				}
			}
		}
	}
	$terms = get_the_terms( $product_id, 'product_cat' );
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$blob = strtolower( (string) $term->name . ' ' . (string) $term->slug );
			$bits = preg_split( '/[^a-z0-9]+/i', $blob, -1, PREG_SPLIT_NO_EMPTY );
			if ( is_array( $bits ) ) {
				foreach ( $bits as $b ) {
					if ( strlen( (string) $b ) >= 3 ) {
						$tokens[] = fw_si_product_facet_singularize_token( (string) $b );
					}
				}
			}
		}
	}
	// Expand apparel/footwear category keywords that might be short or multi-word slugs.
	$joined = implode( ' ', $tokens );
	if ( preg_match( '/\b(shoe|boot|sneaker|sandal|footwear|cleat|loafer|slipper)\b/', $joined ) ) {
		$tokens[] = 'shoe';
	}
	if ( preg_match( '/\b(jacket|hoodie|shirt|pant|dress|skirt|short|sweater|coat|top|tee|jean)\b/', $joined ) ) {
		$tokens[] = 'jacket';
	}
	if ( preg_match( '/\b(hat|cap|beanie|visor|fedora|headwear)\b/', $joined ) ) {
		$tokens[] = 'hat';
	}
	if ( preg_match( '/\b(backpack|rucksack|knapsack|daypack)\b/', $joined ) ) {
		$tokens[] = 'backpack';
	}
	$family = fw_si_product_facet_infer_line_family( array_values( array_unique( $tokens ) ) );
	/**
	 * Filter inferred product line family for faceting.
	 *
	 * @param string $family     footwear|apparel|hat|accessory|unknown
	 * @param int    $product_id Product ID.
	 */
	$family = (string) apply_filters( 'fw_si_product_facet_product_line_family', $family, $product_id );
	if ( ! in_array( $family, [ 'footwear', 'apparel', 'hat', 'accessory', 'unknown' ], true ) ) {
		$family = 'unknown';
	}
	$cache[ $product_id ] = $family;
	return $family;
}

/**
 * Whether product belongs to any of the selected category IDs (incl. ancestors of product terms).
 *
 * @param int   $product_id Product ID.
 * @param int[] $cat_ids    Selected term IDs.
 * @return bool
 */
function fw_si_product_facet_product_in_selected_cats( int $product_id, array $cat_ids ): bool {
	if ( $cat_ids === [] ) {
		return true;
	}
	$wanted = array_map( 'intval', $cat_ids );
	$terms  = get_the_terms( $product_id, 'product_cat' );
	if ( ! is_array( $terms ) ) {
		return false;
	}
	$have = [];
	foreach ( $terms as $term ) {
		if ( ! $term || is_wp_error( $term ) ) {
			continue;
		}
		$have[] = (int) $term->term_id;
		$anc    = get_ancestors( (int) $term->term_id, 'product_cat' );
		if ( is_array( $anc ) ) {
			foreach ( $anc as $aid ) {
				$have[] = (int) $aid;
			}
		}
	}
	$have = array_unique( $have );
	foreach ( $wanted as $wid ) {
		if ( in_array( $wid, $have, true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Map size_kind tokens (legacy shoe|apparel) to product line for size facets.
 *
 * @param string|null $kind size_kind or line family.
 * @return string|null footwear|apparel|null
 */
function fw_si_product_facet_normalize_size_family( $kind ): ?string {
	if ( ! is_string( $kind ) || $kind === '' ) {
		return null;
	}
	if ( $kind === 'shoe' || $kind === 'footwear' ) {
		return 'footwear';
	}
	if ( $kind === 'apparel' ) {
		return 'apparel';
	}
	return null;
}

/**
 * Resolve which size system the Size facet should show.
 *
 * Priority:
 *  1. Selected categories → majority product line of matching products
 *  2. Majority product line in the (type-aligned) result pool
 *  3. Query product-type residual (hoodie/shoes…), not raw numeric “size 7”
 *  4. Weak fallback: query size_kind from pattern (size 7 → footwear) only if pool is mixed
 *
 * Product category wins over “7 looks like a shoe size” string heuristics.
 *
 * @param int[]               $ids      Pool product IDs.
 * @param array<string,mixed> $context  Query context.
 * @param array<string,mixed> $selection Active facet selection (may have cats).
 * @return string|null footwear|apparel|null
 */
function fw_si_product_facet_resolve_size_family( array $ids, array $context, array $selection = [] ): ?string {
	$sel_cats = isset( $selection['cats'] ) && is_array( $selection['cats'] )
		? array_map( 'intval', $selection['cats'] )
		: [];

	$vote_from_ids = static function ( array $pids ) : array {
		$votes = [ 'footwear' => 0, 'apparel' => 0 ];
		foreach ( $pids as $pid ) {
			$fam = fw_si_product_facet_product_line_family( (int) $pid );
			if ( $fam === 'footwear' ) {
				$votes['footwear']++;
			} elseif ( $fam === 'apparel' ) {
				$votes['apparel']++;
			} elseif ( $fam === 'accessory' ) {
				// Accessories rarely share clothing sizes; skip for size-system vote.
				continue;
			}
		}
		return $votes;
	};

	// 1) Selected categories → product-line of those products.
	if ( $sel_cats !== [] ) {
		$matched = [];
		foreach ( $ids as $pid ) {
			if ( fw_si_product_facet_product_in_selected_cats( (int) $pid, $sel_cats ) ) {
				$matched[] = (int) $pid;
			}
		}
		if ( $matched !== [] ) {
			$votes = $vote_from_ids( $matched );
			if ( $votes['footwear'] > 0 || $votes['apparel'] > 0 ) {
				return $votes['apparel'] >= $votes['footwear'] ? 'apparel' : 'footwear';
			}
		}
	}

	// 2) Majority family in the current product pool.
	$votes = $vote_from_ids( $ids );
	$total = $votes['footwear'] + $votes['apparel'];
	if ( $total > 0 ) {
		// Clear majority (≥55%) locks family without query hints.
		$top     = $votes['apparel'] >= $votes['footwear'] ? 'apparel' : 'footwear';
		$top_n   = $votes[ $top ];
		$share   = $top_n / $total;
		if ( $share >= 0.55 || min( $votes['apparel'], $votes['footwear'] ) === 0 ) {
			return $top;
		}
	}

	// 3) Query residual type (hoodie / shoes), stronger than bare size digit.
	$line = isset( $context['line_family'] ) ? (string) $context['line_family'] : 'unknown';
	$from_line = fw_si_product_facet_normalize_size_family( $line );
	if ( $from_line !== null ) {
		return $from_line;
	}

	// 4) Weak: "size 7" style pattern only when pool is mixed/unknown.
	$from_kind = fw_si_product_facet_normalize_size_family( $context['size_kind'] ?? null );
	if ( $from_kind !== null ) {
		return $from_kind;
	}

	if ( $total > 0 ) {
		return $votes['apparel'] >= $votes['footwear'] ? 'apparel' : 'footwear';
	}
	return null;
}

/**
 * Size facet group label for the active family.
 *
 * @param string|null $family footwear|apparel|null
 * @return string
 */
function fw_si_product_facet_size_group_label( ?string $family ): string {
	if ( $family === 'footwear' ) {
		return __( 'Shoe size', 'searchus' );
	}
	if ( $family === 'apparel' ) {
		return __( 'Clothing size', 'searchus' );
	}
	return __( 'Size', 'searchus' );
}

/**
 * Dominant size system among products in a pool — product category driven.
 *
 * @param int[] $ids Product IDs.
 * @return string|null apparel|footwear|null
 */
function fw_si_product_facet_dominant_size_kind( array $ids ): ?string {
	return fw_si_product_facet_resolve_size_family(
		$ids,
		[ 'size_kind' => null, 'line_family' => 'unknown' ],
		[]
	);
}

/**
 * Sort size options for apparel vs footwear display.
 *
 * @param array       $opts   Options.
 * @param string|null $family footwear|apparel|null
 * @return array
 */
function fw_si_product_facet_sort_size_options( array $opts, ?string $family ): array {
	if ( $family === 'footwear' || $family === 'shoe' ) {
		usort(
			$opts,
			static function ( $a, $b ) {
				return (float) ( $a['slug'] ?? 0 ) <=> (float) ( $b['slug'] ?? 0 );
			}
		);
		return $opts;
	}
	$order = [
		'xxxs' => 1, 'xxs' => 2, 'xs' => 3, 's' => 4, 'm' => 5, 'l' => 6,
		'xl' => 7, 'xxl' => 8, '2xl' => 8, 'xxxl' => 9, '3xl' => 9,
		'xxxxl' => 10, '4xl' => 10, '5xl' => 11, '6xl' => 12,
		'one-size' => 20, 'onesize' => 20, 'os' => 20, 'osfa' => 20,
	];
	usort(
		$opts,
		static function ( $a, $b ) use ( $order, $family ) {
			$sa = strtolower( (string) ( $a['slug'] ?? '' ) );
			$sb = strtolower( (string) ( $b['slug'] ?? '' ) );
			// Numeric clothing sizes (rare) sort after letter sizes if family is apparel.
			if ( $family === 'apparel' && is_numeric( $sa ) && is_numeric( $sb ) ) {
				return (float) $sa <=> (float) $sb;
			}
			$oa = $order[ $sa ] ?? ( is_numeric( $sa ) ? 40 : 50 );
			$ob = $order[ $sb ] ?? ( is_numeric( $sb ) ? 40 : 50 );
			if ( $oa !== $ob ) {
				return $oa <=> $ob;
			}
			return strcasecmp( (string) ( $a['label'] ?? $sa ), (string) ( $b['label'] ?? $sb ) );
		}
	);
	return $opts;
}

/**
 * @deprecated Kept for callers; defers to product-line resolve + sort.
 *
 * @param array               $opts     Options list.
 * @param string              $tax      Attribute taxonomy.
 * @param array<string,mixed> $context  Query context.
 * @param int[]               $pool_ids Pool used for catalog.
 * @return array
 */
function fw_si_product_facet_filter_size_options( array $opts, string $tax, array $context, array $pool_ids ): array {
	if ( ! fw_si_product_facet_tax_is_size( $tax ) ) {
		return $opts;
	}
	$family = fw_si_product_facet_resolve_size_family( $pool_ids, $context, [] );
	return fw_si_product_facet_sort_size_options( $opts, $family );
}

/**
 * Build facet catalog from a product result pool.
 *
 * When $query is provided, the option domain is type-locked to products that
 * match residual type words (e.g. "hoodie"). Size options are taken only from
 * products whose category line matches the active size family (footwear vs
 * apparel) — not by guessing from the option slug alone. Active selection
 * (e.g. Category = Jackets) further scopes which products contribute sizes.
 *
 * @param int[]               $product_ids Product post IDs (search hits).
 * @param string              $query       Optional original search query for context.
 * @param array<string,mixed> $selection   Active facet selection for context (cats, etc.).
 * @return array{
 *   pool_ids:int[],
 *   has_facets:bool,
 *   context_locked:bool,
 *   categories:array{key:string,label:string,options:array<int,array{id:int,slug:string,label:string,count:int}>},
 *   price:array{key:string,label:string,min:float,max:float}|null,
 *   attributes:array<int,array{key:string,tax:string,label:string,options:array<int,array{slug:string,label:string,count:int}>}>
 * }
 */
function fw_si_build_product_facet_catalog( array $product_ids, string $query = '', array $selection = [] ): array {
	$empty = [
		'pool_ids'            => [],
		'has_facets'          => false,
		'context_locked'      => false,
		'requires_category'   => true,
		'categories_selected' => false,
		'categories'          => [
			'key'     => 'cats',
			'label'   => __( 'Category', 'searchus' ),
			'options' => [],
		],
		'price'               => null,
		'attributes'          => [],
		'size_groups'         => [],
	];

	$ids = fw_si_product_facet_normalize_product_ids( $product_ids );
	if ( $ids === [] || ! function_exists( 'wc_get_product' ) ) {
		return $empty;
	}

	$context = $query !== '' ? fw_si_product_facet_query_context( $query ) : [
		'type_tokens' => [],
		'size_kind'   => null,
		'line_family' => 'unknown',
		'residual'    => '',
	];

	$full_ids     = $ids;
	$ids          = fw_si_product_facet_type_aligned_ids( $ids, $context );
	$context_lock = ( $ids !== $full_ids );

	$sel_cats = isset( $selection['cats'] ) && is_array( $selection['cats'] )
		? array_map( 'intval', $selection['cats'] )
		: [];
	$cats_selected = $sel_cats !== [];

	$empty['pool_ids'] = $ids;

	$cat_counts      = []; // id => row
	$attr_counts     = []; // tax => slug => row (non-size)
	$size_apparel_c  = [];
	$size_footwear_c = [];
	$size_hat_c      = [];
	$price_min       = null;
	$price_max       = null;
	$priced_n        = 0;

	foreach ( $ids as $pid ) {
		$product = wc_get_product( $pid );
		if ( ! $product ) {
			continue;
		}

		$product_family = fw_si_product_facet_product_line_family( (int) $pid );
		$in_sel_cats    = ! $cats_selected || fw_si_product_facet_product_in_selected_cats( (int) $pid, $sel_cats );

		// Categories always counted from full type-aligned pool (so users can switch cats).
		$terms = get_the_terms( $pid, 'product_cat' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				if ( $term->slug === 'uncategorized' ) {
					continue;
				}
				$tid = (int) $term->term_id;
				if ( ! isset( $cat_counts[ $tid ] ) ) {
					$cat_counts[ $tid ] = [
						'id'    => $tid,
						'slug'  => (string) $term->slug,
						'label' => (string) $term->name,
						'count' => 0,
					];
				}
				$cat_counts[ $tid ]['count']++;
			}
		}

		// Secondary facets only after ≥1 category is selected.
		if ( ! $cats_selected || ! $in_sel_cats ) {
			continue;
		}

		if ( function_exists( 'fw_si_wc_product_effective_filter_price' ) ) {
			$p = fw_si_wc_product_effective_filter_price( $product );
			if ( $p !== null ) {
				$priced_n++;
				$price_min = $price_min === null ? $p : min( $price_min, $p );
				$price_max = $price_max === null ? $p : max( $price_max, $p );
			}
		}

		$amap = fw_si_product_facet_product_attribute_map( $product );
		foreach ( $amap as $tax => $slug_labels ) {
			$is_size = fw_si_product_facet_tax_is_size( (string) $tax );

			if ( $is_size ) {
				foreach ( $slug_labels as $slug => $label ) {
					$row_bucket = fw_si_product_facet_size_bucket_for_product( $product_family, (string) $slug );
					if ( $row_bucket === null ) {
						continue;
					}
					if ( $row_bucket === 'footwear' ) {
						if ( ! isset( $size_footwear_c[ $slug ] ) ) {
							$size_footwear_c[ $slug ] = [
								'slug'  => $slug,
								'label' => $label,
								'count' => 0,
							];
						}
						$size_footwear_c[ $slug ]['count']++;
					} elseif ( $row_bucket === 'hat' ) {
						if ( ! isset( $size_hat_c[ $slug ] ) ) {
							$size_hat_c[ $slug ] = [
								'slug'  => $slug,
								'label' => $label,
								'count' => 0,
							];
						}
						$size_hat_c[ $slug ]['count']++;
					} else {
						if ( ! isset( $size_apparel_c[ $slug ] ) ) {
							$size_apparel_c[ $slug ] = [
								'slug'  => $slug,
								'label' => $label,
								'count' => 0,
							];
						}
						$size_apparel_c[ $slug ]['count']++;
					}
				}
				continue;
			}

			if ( ! isset( $attr_counts[ $tax ] ) ) {
				$attr_counts[ $tax ] = [];
			}
			foreach ( $slug_labels as $slug => $label ) {
				if ( ! isset( $attr_counts[ $tax ][ $slug ] ) ) {
					$attr_counts[ $tax ][ $slug ] = [
						'slug'  => $slug,
						'label' => $label,
						'count' => 0,
					];
				}
				$attr_counts[ $tax ][ $slug ]['count']++;
			}
		}
	}

	$cat_options = array_values( $cat_counts );
	usort(
		$cat_options,
		static function ( $a, $b ) {
			if ( (int) $b['count'] !== (int) $a['count'] ) {
				return (int) $b['count'] - (int) $a['count'];
			}
			return strcasecmp( (string) $a['label'], (string) $b['label'] );
		}
	);
	$max_cats = (int) apply_filters( 'fw_si_product_facet_max_categories', 40 );
	if ( $max_cats > 0 && count( $cat_options ) > $max_cats ) {
		$cat_options = array_slice( $cat_options, 0, $max_cats );
	}
	if ( count( $cat_options ) < 1 ) {
		$cat_options = [];
	}

	$price_block = null;
	$attr_blocks = [];
	$size_blocks = [];
	$max_options = (int) apply_filters( 'fw_si_product_facet_max_attribute_options', 30 );

	if ( $cats_selected ) {
		if ( $priced_n >= 2 && $price_min !== null && $price_max !== null && ( $price_max - $price_min ) >= 0.01 ) {
			$pmin = floor( $price_min );
			$pmax = ceil( $price_max );
			if ( $pmax <= $pmin ) {
				$pmax = $pmin + 1;
			}
			$price_block = [
				'key'   => 'price',
				'label' => __( 'Price', 'searchus' ),
				'min'   => (float) $pmin,
				'max'   => (float) $pmax,
			];
		}

		$max_attrs     = (int) apply_filters( 'fw_si_product_facet_max_attributes', 6 );
		$attr_priority = [
			'pa_color'      => 100,
			'pa_colour'     => 100,
			'pa_brand'      => 90,
			'product_brand' => 90,
			'pwb-brand'     => 90,
		];
		// Prefer canonical brand key so it outranks any residual brand attr tax.
		$attr_priority[ fw_si_product_facet_canonical_brand_key() ] = 95;
		$attr_rank = [];
		foreach ( $attr_counts as $tax => $opts ) {
			if ( count( $opts ) < 2 ) {
				continue;
			}
			$pri = $attr_priority[ $tax ] ?? 0;
			if ( $pri === 0 && fw_si_product_facet_tax_is_brand( (string) $tax ) ) {
				$pri = 90;
			}
			$attr_rank[ $tax ] = ( $pri * 1000 ) + count( $opts );
		}
		arsort( $attr_rank );
		$n_attr = 0;
		foreach ( array_keys( $attr_rank ) as $tax ) {
			if ( $max_attrs > 0 && $n_attr >= $max_attrs ) {
				break;
			}
			$opts = array_values( $attr_counts[ $tax ] );
			usort(
				$opts,
				static function ( $a, $b ) {
					if ( (int) $b['count'] !== (int) $a['count'] ) {
						return (int) $b['count'] - (int) $a['count'];
					}
					return strcasecmp( (string) $a['label'], (string) $b['label'] );
				}
			);
			if ( count( $opts ) < 2 ) {
				continue;
			}
			if ( $max_options > 0 && count( $opts ) > $max_options ) {
				$opts = array_slice( $opts, 0, $max_options );
			}
			$attr_blocks[] = [
				'key'     => 'attr_' . $tax,
				'tax'     => $tax,
				'label'   => fw_si_product_facet_attribute_label( $tax ),
				'options' => $opts,
			];
			$n_attr++;
		}

		if ( count( $size_apparel_c ) >= 2 ) {
			$opts = fw_si_product_facet_sort_size_options( array_values( $size_apparel_c ), 'apparel' );
			if ( $max_options > 0 && count( $opts ) > $max_options ) {
				$opts = array_slice( $opts, 0, $max_options );
			}
			$size_blocks[] = [
				'key'     => 'size_apparel',
				'family'  => 'apparel',
				'label'   => __( 'Clothing size', 'searchus' ),
				'options' => $opts,
			];
		}
		if ( count( $size_hat_c ) >= 2 ) {
			$opts = fw_si_product_facet_sort_size_options( array_values( $size_hat_c ), 'apparel' );
			if ( $max_options > 0 && count( $opts ) > $max_options ) {
				$opts = array_slice( $opts, 0, $max_options );
			}
			$size_blocks[] = [
				'key'     => 'size_hat',
				'family'  => 'hat',
				'label'   => __( 'Hat Sizes', 'searchus' ),
				'options' => $opts,
			];
		}
		if ( count( $size_footwear_c ) >= 2 ) {
			$opts = fw_si_product_facet_sort_size_options( array_values( $size_footwear_c ), 'footwear' );
			if ( $max_options > 0 && count( $opts ) > $max_options ) {
				$opts = array_slice( $opts, 0, $max_options );
			}
			$size_blocks[] = [
				'key'     => 'size_footwear',
				'family'  => 'footwear',
				'label'   => __( 'Shoe size', 'searchus' ),
				'options' => $opts,
			];
		}
	}

	$has = ( $cat_options !== [] );

	$catalog = [
		'pool_ids'            => $ids,
		'has_facets'          => $has,
		'context_locked'      => $context_lock,
		'context'             => $context,
		'requires_category'   => true,
		'categories_selected' => $cats_selected,
		'categories'          => [
			'key'     => 'cats',
			'label'   => __( 'Category', 'searchus' ),
			'options' => $cat_options,
		],
		'price'               => $price_block,
		'attributes'          => $attr_blocks,
		'size_groups'         => $size_blocks,
		// Full-pool index so the drawer can expand secondary facets on category click (no Apply needed).
		'client_index'        => fw_si_build_product_facet_client_index( $ids ),
	];

	/**
	 * Filter product facet catalog built from a result pool.
	 *
	 * @param array  $catalog Catalog.
	 * @param int[]  $ids     Product IDs (after type lock).
	 * @param string $query   Original query.
	 * @param array  $selection Active selection.
	 */
	$filtered = apply_filters( 'fw_si_build_product_facet_catalog', $catalog, $ids, $query, $selection );
	return is_array( $filtered ) ? $filtered : $catalog;
}

/**
 * Compact per-product facet data for live drawer updates (no page reload).
 *
 * @param int[] $product_ids Type-aligned pool IDs.
 * @return array{products:array<int,array<string,mixed>>,attr_labels:array<string,string>,i18n:array<string,string>}
 */
function fw_si_build_product_facet_client_index( array $product_ids ): array {
	$products    = [];
	$attr_labels = [];

	foreach ( $product_ids as $pid ) {
		$pid = (int) $pid;
		if ( $pid <= 0 ) {
			continue;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
		if ( ! $product ) {
			continue;
		}

		$cat_ids = [];
		$terms   = get_the_terms( $pid, 'product_cat' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! $term || is_wp_error( $term ) || $term->slug === 'uncategorized' ) {
					continue;
				}
				$cat_ids[] = (int) $term->term_id;
				$anc       = get_ancestors( (int) $term->term_id, 'product_cat' );
				if ( is_array( $anc ) ) {
					foreach ( $anc as $aid ) {
						$cat_ids[] = (int) $aid;
					}
				}
			}
		}
		$cat_ids = array_values( array_unique( array_filter( $cat_ids ) ) );

		$price = null;
		if ( function_exists( 'fw_si_wc_product_effective_filter_price' ) ) {
			$p = fw_si_wc_product_effective_filter_price( $product );
			if ( $p !== null ) {
				$price = round( (float) $p, 2 );
			}
		}

		$attrs = [];
		$sizes = [];
		$amap  = fw_si_product_facet_product_attribute_map( $product );
		foreach ( $amap as $tax => $slug_labels ) {
			$tax = sanitize_key( (string) $tax );
			if ( $tax === '' || ! is_array( $slug_labels ) || $slug_labels === [] ) {
				continue;
			}
			if ( fw_si_product_facet_tax_is_size( $tax ) ) {
				foreach ( $slug_labels as $slug => $label ) {
					$slug = (string) $slug;
					if ( $slug === '' ) {
						continue;
					}
					$sizes[ $slug ] = (string) ( $label !== '' ? $label : $slug );
				}
				continue;
			}
			if ( ! isset( $attr_labels[ $tax ] ) ) {
				$attr_labels[ $tax ] = fw_si_product_facet_attribute_label( $tax );
			}
			$row = [];
			foreach ( $slug_labels as $slug => $label ) {
				$slug = (string) $slug;
				if ( $slug === '' ) {
					continue;
				}
				$row[ $slug ] = (string) ( $label !== '' ? $label : $slug );
			}
			if ( $row !== [] ) {
				$attrs[ $tax ] = $row;
			}
		}

		$products[] = [
			'id'     => $pid,
			'cats'   => $cat_ids,
			'price'  => $price,
			'family' => fw_si_product_facet_product_line_family( $pid ),
			'attrs'  => $attrs,
			'sizes'  => $sizes,
		];
	}

	return [
		'products'    => $products,
		'attr_labels' => $attr_labels,
		'i18n'        => [
			'price'           => __( 'Price', 'searchus' ),
			/* translators: 1: min formatted price, 2: max formatted price available in current category selection */
			'price_range'     => __( 'Available in selection: %1$s – %2$s', 'searchus' ),
			/* translators: 1: min price, 2: max price */
			'price_sep'       => __( '%1$s – %2$s', 'searchus' ),
			'min_price'       => __( 'Minimum price', 'searchus' ),
			'max_price'       => __( 'Maximum price', 'searchus' ),
			'size_apparel'    => __( 'Clothing size', 'searchus' ),
			'size_footwear'   => __( 'Shoe size', 'searchus' ),
			'size_hat'        => __( 'Hat Sizes', 'searchus' ),
			'select_category' => __( 'Select a category to filter by price, color, size, and brand.', 'searchus' ),
		],
	];
}

/**
 * Whether any product slug/label matches a selected facet slug list.
 *
 * @param array<string,string> $slug_labels Product options [ slug => label ].
 * @param string[]             $wanted      Selected slugs.
 * @return bool
 */
function fw_si_product_facet_slug_labels_match_selection( array $slug_labels, array $wanted ): bool {
	if ( $slug_labels === [] || $wanted === [] ) {
		return false;
	}
	$have_slugs = array_map( 'strval', array_keys( $slug_labels ) );
	foreach ( $wanted as $slug ) {
		$slug = (string) $slug;
		if ( $slug === '' ) {
			continue;
		}
		if ( fw_si_product_facet_slug_is_selected( $slug, $have_slugs ) ) {
			return true;
		}
		// Match by label (attr value text vs taxonomy term name).
		foreach ( $slug_labels as $hslug => $label ) {
			$label = (string) $label;
			if ( $label !== '' && (
				strcasecmp( $label, $slug ) === 0
				|| sanitize_title( $label ) === sanitize_title( $slug )
				|| sanitize_title( $label ) === sanitize_title( (string) $hslug )
			) ) {
				return true;
			}
			if ( fw_si_product_facet_slug_is_selected( (string) $hslug, [ $slug ] ) ) {
				return true;
			}
		}
	}
	// Also: wanted slug matches any product slug via selected helper.
	foreach ( $have_slugs as $h ) {
		if ( fw_si_product_facet_slug_is_selected( (string) $h, $wanted ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether a product matches facet selection.
 *
 * @param int                 $product_id Product ID.
 * @param array<string,mixed> $sel        Selection.
 * @return bool
 */
function fw_si_product_matches_facet_selection( int $product_id, array $sel ): bool {
	if ( ! fw_si_product_facet_selection_active( $sel ) ) {
		return true;
	}
	if ( ! function_exists( 'wc_get_product' ) ) {
		return true;
	}
	$product = wc_get_product( $product_id );
	if ( ! $product ) {
		return false;
	}

	// Categories: match ANY selected term (including ancestors of product terms).
	if ( ! empty( $sel['cats'] ) && is_array( $sel['cats'] ) ) {
		$wanted = array_map( 'intval', $sel['cats'] );
		$terms  = get_the_terms( $product_id, 'product_cat' );
		$hit    = false;
		if ( is_array( $terms ) ) {
			$product_term_ids = [];
			foreach ( $terms as $term ) {
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$product_term_ids[] = (int) $term->term_id;
				// Include ancestors so selecting a parent matches child assignments.
				$ancestors = get_ancestors( (int) $term->term_id, 'product_cat' );
				if ( is_array( $ancestors ) ) {
					foreach ( $ancestors as $aid ) {
						$product_term_ids[] = (int) $aid;
					}
				}
			}
			$product_term_ids = array_unique( $product_term_ids );
			foreach ( $wanted as $wid ) {
				if ( in_array( $wid, $product_term_ids, true ) ) {
					$hit = true;
					break;
				}
			}
		}
		if ( ! $hit ) {
			return false;
		}
	}

	// Price.
	$min = isset( $sel['min'] ) && $sel['min'] !== null ? (float) $sel['min'] : null;
	$max = isset( $sel['max'] ) && $sel['max'] !== null ? (float) $sel['max'] : null;
	if ( $min !== null || $max !== null ) {
		if ( function_exists( 'fw_si_wc_product_matches_price_constraints' ) ) {
			if ( ! fw_si_wc_product_matches_price_constraints( $product, $min, $max ) ) {
				return false;
			}
		}
	}

	// Attributes: AND across taxonomies; OR within a taxonomy. (Non-size only.)
	// Brand tax keys collapse so pa_brand selection matches taxonomy brands and vice versa.
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		$amap = fw_si_product_facet_product_attribute_map( $product );
		foreach ( $sel['attrs'] as $tax => $slugs ) {
			if ( ! is_array( $slugs ) || $slugs === [] ) {
				continue;
			}
			$tax = fw_si_product_facet_normalize_attr_tax_key( sanitize_key( (string) $tax ) );
			if ( $tax === '' || fw_si_product_facet_tax_is_size( $tax ) ) {
				continue;
			}
			$have_map = isset( $amap[ $tax ] ) && is_array( $amap[ $tax ] ) ? $amap[ $tax ] : [];
			// Brand bags may also live under the other storage key if merge was skipped.
			if ( fw_si_product_facet_tax_is_brand( $tax ) ) {
				$canon = fw_si_product_facet_canonical_brand_key();
				if ( isset( $amap[ $canon ] ) && is_array( $amap[ $canon ] ) ) {
					$have_map = array_merge( $have_map, $amap[ $canon ] );
				}
				foreach ( $amap as $atk => $rows ) {
					if ( fw_si_product_facet_tax_is_brand( (string) $atk ) && is_array( $rows ) ) {
						$have_map = array_merge( $have_map, $rows );
					}
				}
			}
			if ( $have_map === [] ) {
				return false;
			}
			if ( ! fw_si_product_facet_slug_labels_match_selection( $have_map, $slugs ) ) {
				return false;
			}
		}
	}

	// Size systems: clothing / hat / shoe each gate only their product line.
	$size_apparel  = isset( $sel['size_apparel'] ) && is_array( $sel['size_apparel'] ) ? $sel['size_apparel'] : [];
	$size_footwear = isset( $sel['size_footwear'] ) && is_array( $sel['size_footwear'] ) ? $sel['size_footwear'] : [];
	$size_hat      = isset( $sel['size_hat'] ) && is_array( $sel['size_hat'] ) ? $sel['size_hat'] : [];
	if ( $size_apparel !== [] || $size_footwear !== [] || $size_hat !== [] ) {
		$family = fw_si_product_facet_product_line_family( $product_id );
		$have   = fw_si_product_facet_product_size_slugs( $product );

		if ( $family === 'apparel' ) {
			if ( $size_apparel !== [] && ! fw_si_product_facet_size_slugs_match( $have, $size_apparel ) ) {
				return false;
			}
		} elseif ( $family === 'footwear' ) {
			if ( $size_footwear !== [] && ! fw_si_product_facet_size_slugs_match( $have, $size_footwear ) ) {
				return false;
			}
		} elseif ( $family === 'hat' ) {
			if ( $size_hat !== [] && ! fw_si_product_facet_size_slugs_match( $have, $size_hat ) ) {
				return false;
			}
		} elseif ( $family === 'accessory' ) {
			// Bags / non-size lines: ignore size filters.
		} else {
			// Unknown line: constrain by the size-option kinds the product carries.
			$has_app  = false;
			$has_shoe = false;
			foreach ( $have as $h ) {
				$k = fw_si_product_facet_size_option_kind( (string) $h );
				if ( $k === 'apparel' ) {
					$has_app = true;
				} elseif ( $k === 'shoe' ) {
					$has_shoe = true;
				}
			}
			if ( $size_apparel !== [] && ( $has_app || ! $has_shoe ) ) {
				if ( ! fw_si_product_facet_size_slugs_match( $have, $size_apparel ) ) {
					return false;
				}
			}
			if ( $size_footwear !== [] && ( $has_shoe || ! $has_app ) ) {
				if ( ! fw_si_product_facet_size_slugs_match( $have, $size_footwear ) ) {
					return false;
				}
			}
			// size_hat only gates products classified as hat (above).
		}
	}

	return true;
}

/**
 * Size attribute slugs carried by a WC product.
 *
 * @param WC_Product|object $product Product.
 * @return string[]
 */
function fw_si_product_facet_product_size_slugs( $product ): array {
	$out  = [];
	$amap = fw_si_product_facet_product_attribute_map( $product );
	foreach ( $amap as $tax => $slug_labels ) {
		if ( ! fw_si_product_facet_tax_is_size( (string) $tax ) ) {
			continue;
		}
		if ( ! is_array( $slug_labels ) ) {
			continue;
		}
		foreach ( array_keys( $slug_labels ) as $slug ) {
			$out[] = (string) $slug;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Whether any product size slug is among the wanted selection.
 *
 * @param string[] $product_slugs Product size slugs.
 * @param string[] $wanted        Selected size slugs.
 * @return bool
 */
function fw_si_product_facet_size_slugs_match( array $product_slugs, array $wanted ): bool {
	if ( $product_slugs === [] || $wanted === [] ) {
		return false;
	}
	foreach ( $product_slugs as $slug ) {
		if ( fw_si_product_facet_slug_is_selected( (string) $slug, $wanted ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Filter a list of payload ids by facet selection (products only; keep non-products).
 *
 * @param array               $ids Payload ids.
 * @param array<string,mixed> $sel Selection.
 * @return array
 */
function fw_si_filter_ids_by_product_facets( array $ids, array $sel ): array {
	if ( ! fw_si_product_facet_selection_active( $sel ) ) {
		return $ids;
	}
	$out = [];
	foreach ( $ids as $id ) {
		$pid = function_exists( 'fw_si_result_id_to_product_post_id' )
			? fw_si_result_id_to_product_post_id( $id )
			: 0;
		if ( $pid <= 0 ) {
			// In products view, drop unknown; still keep if numeric product.
			if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( (string) $id ) ) ) {
				$pid = (int) $id;
				if ( get_post_type( $pid ) !== 'product' ) {
					// Not a product — on shopping tab, exclude.
					continue;
				}
			} else {
				continue;
			}
		}
		if ( fw_si_product_matches_facet_selection( $pid, $sel ) ) {
			$out[] = $id;
		}
	}
	return $out;
}

/**
 * Echo hidden inputs to preserve facets on unrelated GET forms (per-page).
 *
 * @param array<string,mixed> $sel Selection.
 */
function fw_si_product_facet_echo_hidden_inputs( array $sel ): void {
	foreach ( fw_si_product_facet_query_args( $sel ) as $key => $val ) {
		echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $val ) . '" />';
	}
}

/**
 * Format money for facet range labels.
 *
 * @param float $amount Amount.
 * @return string
 */
function fw_si_product_facet_format_money( float $amount ): string {
	if ( function_exists( 'fw_si_format_price_constraint_amount' ) ) {
		return fw_si_format_price_constraint_amount( $amount );
	}
	if ( function_exists( 'wc_price' ) ) {
		return trim( wp_strip_all_tags( (string) wc_price( $amount ) ) );
	}
	return '$' . number_format_i18n( $amount, 0 );
}

/**
 * Render the filter trigger button + slide-out drawer.
 *
 * @param array               $catalog   Facet catalog.
 * @param array<string,mixed> $sel       Active selection.
 * @param string              $form_action Form action URL.
 * @param string              $search_query Search query.
 * @param string              $view      Current view.
 * @param string              $fw_scope_id Scope id.
 * @param int                 $per_page  Per page.
 */
function fw_si_render_product_facets_ui(
	array $catalog,
	array $sel,
	string $form_action,
	string $search_query,
	string $view,
	string $fw_scope_id = '',
	int $per_page = 0
): void {
	if ( empty( $catalog['has_facets'] ) ) {
		return;
	}

	$active_n   = fw_si_product_facet_selection_count( $sel );
	$clear_args = [
		's'    => $search_query,
		'view' => $view,
	];
	if ( $fw_scope_id !== '' ) {
		$clear_args['fw_scope'] = $fw_scope_id;
	}
	if ( $per_page > 0 ) {
		$clear_args['per_page'] = $per_page;
	}
	$clear_url = add_query_arg( $clear_args, $form_action );

	$price = isset( $catalog['price'] ) && is_array( $catalog['price'] ) ? $catalog['price'] : null;
	$pool_min = $price ? (float) $price['min'] : 0.0;
	$pool_max = $price ? (float) $price['max'] : 0.0;
	// Input bounds are absolute (0 … 100M). Defaults (no URL price filter): $0 – highest in pool.
	$input_floor   = fw_si_product_facet_price_input_floor();
	$input_ceiling = fw_si_product_facet_price_input_ceiling();
	$sel_min  = isset( $sel['min'] ) && $sel['min'] !== null ? (float) $sel['min'] : $input_floor;
	$sel_max  = isset( $sel['max'] ) && $sel['max'] !== null ? (float) $sel['max'] : $pool_max;
	if ( $price ) {
		$sel_min = fw_si_product_facet_clamp_price_input( $sel_min );
		$sel_max = fw_si_product_facet_clamp_price_input( $sel_max );
		if ( $sel_min > $sel_max ) {
			$sel_min = $input_floor;
			$sel_max = max( $pool_max, $input_floor );
			$sel_max = fw_si_product_facet_clamp_price_input( $sel_max );
		}
	}

	$cat_options = isset( $catalog['categories']['options'] ) && is_array( $catalog['categories']['options'] )
		? $catalog['categories']['options']
		: [];
	$attr_blocks = isset( $catalog['attributes'] ) && is_array( $catalog['attributes'] )
		? $catalog['attributes']
		: [];
	$size_groups = isset( $catalog['size_groups'] ) && is_array( $catalog['size_groups'] )
		? $catalog['size_groups']
		: [];
	$selected_cats = ! empty( $sel['cats'] ) && is_array( $sel['cats'] )
		? array_map( 'intval', $sel['cats'] )
		: [];
	$cats_selected = $selected_cats !== [];
	$show_secondary = $cats_selected && ( $price || $attr_blocks !== [] || $size_groups !== [] );

	// Live index payload (also used when PHP SSR secondary is empty until first Apply).
	$client_index = isset( $catalog['client_index'] ) && is_array( $catalog['client_index'] )
		? $catalog['client_index']
		: ( function_exists( 'fw_si_build_product_facet_client_index' ) && ! empty( $catalog['pool_ids'] ) && is_array( $catalog['pool_ids'] )
			? fw_si_build_product_facet_client_index( $catalog['pool_ids'] )
			: [ 'products' => [], 'attr_labels' => [], 'i18n' => [] ] );
	$client_payload = [
		'index'     => $client_index,
		'selection' => [
			'attrs'          => isset( $sel['attrs'] ) && is_array( $sel['attrs'] ) ? $sel['attrs'] : [],
			'size_apparel'   => isset( $sel['size_apparel'] ) && is_array( $sel['size_apparel'] ) ? $sel['size_apparel'] : [],
			'size_footwear'  => isset( $sel['size_footwear'] ) && is_array( $sel['size_footwear'] ) ? $sel['size_footwear'] : [],
			'size_hat'       => isset( $sel['size_hat'] ) && is_array( $sel['size_hat'] ) ? $sel['size_hat'] : [],
			'min'            => isset( $sel['min'] ) ? $sel['min'] : null,
			'max'            => isset( $sel['max'] ) ? $sel['max'] : null,
		],
	];
	?>
	<button
		type="button"
		class="fw-si-serp-filter-btn"
		id="fw-si-serp-filter-open"
		aria-haspopup="dialog"
		aria-controls="fw-si-serp-facets-drawer"
		data-fw-si-facets-open
	>
		<svg class="fw-si-serp-filter-btn__icon" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
			<path d="M2 3.5h12M4 8h8M6 12.5h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
		</svg>
		<span class="fw-si-serp-filter-btn__label"><?php esc_html_e( 'Filter', 'searchus' ); ?></span>
		<?php if ( $active_n > 0 ) : ?>
			<span class="fw-si-serp-filter-btn__count" aria-label="<?php
				echo esc_attr(
					sprintf(
						/* translators: %d: number of active filters */
						_n( '%d active filter', '%d active filters', $active_n, 'searchus' ),
						$active_n
					)
				);
			?>"><?php echo esc_html( (string) $active_n ); ?></span>
		<?php endif; ?>
	</button>

	<div class="fw-si-serp-facets" data-fw-si-facets hidden>
		<div class="fw-si-serp-facets__backdrop" data-fw-si-facets-close tabindex="-1"></div>
		<div
			class="fw-si-serp-facets__drawer"
			id="fw-si-serp-facets-drawer"
			role="dialog"
			aria-modal="true"
			aria-labelledby="fw-si-serp-facets-title"
			tabindex="-1"
		>
			<div class="fw-si-serp-facets__header">
				<h2 class="fw-si-serp-facets__title" id="fw-si-serp-facets-title"><?php esc_html_e( 'Filter products', 'searchus' ); ?></h2>
				<button type="button" class="fw-si-serp-facets__close" data-fw-si-facets-close aria-label="<?php esc_attr_e( 'Close filters', 'searchus' ); ?>">
					<span aria-hidden="true">×</span>
				</button>
			</div>

			<form class="fw-si-serp-facets__form" method="get" action="<?php echo esc_url( $form_action ); ?>" data-fw-si-facets-form>
				<input type="hidden" name="s" value="<?php echo esc_attr( $search_query ); ?>" />
				<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
				<?php if ( $fw_scope_id !== '' ) : ?>
				<input type="hidden" name="fw_scope" value="<?php echo esc_attr( $fw_scope_id ); ?>" />
				<?php endif; ?>
				<?php if ( $per_page > 0 ) : ?>
				<input type="hidden" name="per_page" value="<?php echo esc_attr( (string) $per_page ); ?>" />
				<?php endif; ?>
				<?php fw_si_echo_action_query_hidden_inputs( $form_action, array_merge( [ 's', 'view', 'fw_scope', 'per_page' ], array_map( 'strval', array_keys( fw_si_product_facet_query_args( $sel ) ) ) ) ); ?>

				<div class="fw-si-serp-facets__body">
					<?php if ( $cat_options !== [] ) : ?>
					<fieldset class="fw-si-serp-facets__group">
						<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( (string) ( $catalog['categories']['label'] ?? __( 'Category', 'searchus' ) ) ); ?></legend>
						<ul class="fw-si-serp-facets__options">
							<?php foreach ( $cat_options as $opt ) :
								$oid   = (int) ( $opt['id'] ?? 0 );
								$olab  = (string) ( $opt['label'] ?? '' );
								$ocnt  = (int) ( $opt['count'] ?? 0 );
								if ( $oid <= 0 || $olab === '' ) {
									continue;
								}
								$checked = in_array( $oid, $selected_cats, true );
								$input_id = 'fw-si-fcat-' . $oid;
								?>
								<li class="fw-si-serp-facets__option">
									<label for="<?php echo esc_attr( $input_id ); ?>">
										<input
											type="checkbox"
											data-fw-si-facet="cat"
											id="<?php echo esc_attr( $input_id ); ?>"
											value="<?php echo esc_attr( (string) $oid ); ?>"
											<?php checked( $checked ); ?>
										/>
										<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
										<?php if ( $ocnt > 0 ) : ?>
										<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
										<?php endif; ?>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
					</fieldset>
					<?php endif; ?>

					<p class="fw-si-serp-facets__hint fw-si-serp-facets__hint--categories" data-fw-si-facets-hint <?php echo $cats_selected ? 'hidden' : ''; ?>>
						<?php esc_html_e( 'Select a category to filter by price, color, size, and brand.', 'searchus' ); ?>
					</p>

					<?php /* Secondary facets: PHP SSR when cats already in URL; JS rebuilds on category click. */ ?>
					<div class="fw-si-serp-facets__secondary" data-fw-si-facets-secondary>
					<?php if ( $show_secondary && $price ) : ?>
					<fieldset class="fw-si-serp-facets__group fw-si-serp-facets__group--price">
						<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( (string) $price['label'] ); ?></legend>
						<p class="fw-si-serp-facets__price-readout" data-fw-si-price-readout>
							<?php
							printf(
								/* translators: 1: min price, 2: max price */
								esc_html__( '%1$s – %2$s', 'searchus' ),
								esc_html( fw_si_product_facet_format_money( $sel_min ) ),
								esc_html( fw_si_product_facet_format_money( $sel_max ) )
							);
							?>
						</p>
						<div class="fw-si-serp-facets__price-inputs">
							<label class="fw-si-serp-facets__price-field">
								<span class="screen-reader-text"><?php esc_html_e( 'Minimum price', 'searchus' ); ?></span>
								<input
									type="number"
									class="fw-si-serp-select fw-si-serp-facets__price-input"
									name="fw_fmin"
									id="fw-si-fmin"
									min="<?php echo esc_attr( (string) (int) $input_floor ); ?>"
									max="<?php echo esc_attr( (string) (int) $input_ceiling ); ?>"
									step="1"
									value="<?php echo esc_attr( (string) (int) round( $sel_min ) ); ?>"
									data-fw-si-price-min
									data-pool-min="<?php echo esc_attr( (string) $pool_min ); ?>"
									data-pool-max="<?php echo esc_attr( (string) $pool_max ); ?>"
									data-default-min="<?php echo esc_attr( (string) (int) $input_floor ); ?>"
									data-default-max="<?php echo esc_attr( (string) $pool_max ); ?>"
								/>
							</label>
							<span class="fw-si-serp-facets__price-sep" aria-hidden="true">–</span>
							<label class="fw-si-serp-facets__price-field">
								<span class="screen-reader-text"><?php esc_html_e( 'Maximum price', 'searchus' ); ?></span>
								<input
									type="number"
									class="fw-si-serp-select fw-si-serp-facets__price-input"
									name="fw_fmax"
									id="fw-si-fmax"
									min="<?php echo esc_attr( (string) (int) $input_floor ); ?>"
									max="<?php echo esc_attr( (string) (int) $input_ceiling ); ?>"
									step="1"
									value="<?php echo esc_attr( (string) (int) round( $sel_max ) ); ?>"
									data-fw-si-price-max
									data-pool-min="<?php echo esc_attr( (string) $pool_min ); ?>"
									data-pool-max="<?php echo esc_attr( (string) $pool_max ); ?>"
									data-default-min="<?php echo esc_attr( (string) (int) $input_floor ); ?>"
									data-default-max="<?php echo esc_attr( (string) $pool_max ); ?>"
								/>
							</label>
						</div>
						<p class="fw-si-serp-facets__hint">
							<?php
							printf(
								/* translators: 1: lowest product price in categories, 2: highest product price */
								esc_html__( 'Available in selection: %1$s – %2$s', 'searchus' ),
								esc_html( fw_si_product_facet_format_money( $pool_min ) ),
								esc_html( fw_si_product_facet_format_money( $pool_max ) )
							);
							?>
						</p>
					</fieldset>
					<?php endif; ?>

					<?php
					if ( $show_secondary ) :
					foreach ( $attr_blocks as $block ) :
						$tax   = sanitize_key( (string) ( $block['tax'] ?? '' ) );
						$label = (string) ( $block['label'] ?? '' );
						$opts  = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
						if ( $tax === '' || $opts === [] ) {
							continue;
						}
						$selected_slugs = isset( $sel['attrs'][ $tax ] ) && is_array( $sel['attrs'][ $tax ] )
							? $sel['attrs'][ $tax ]
							: [];
						// No name= on checkboxes — Apply navigates with CSV query args (reliable rehydrate).
						?>
						<fieldset class="fw-si-serp-facets__group">
							<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( $label ); ?></legend>
							<ul class="fw-si-serp-facets__options">
								<?php foreach ( $opts as $opt ) :
									$slug = (string) ( $opt['slug'] ?? '' );
									$olab = (string) ( $opt['label'] ?? $slug );
									$ocnt = (int) ( $opt['count'] ?? 0 );
									if ( $slug === '' ) {
										continue;
									}
									$checked  = function_exists( 'fw_si_product_facet_slug_is_selected' )
										? fw_si_product_facet_slug_is_selected( $slug, $selected_slugs )
										: in_array( $slug, $selected_slugs, true );
									$input_id = 'fw-si-fa-' . $tax . '-' . sanitize_html_class( $slug );
									?>
									<li class="fw-si-serp-facets__option">
										<label for="<?php echo esc_attr( $input_id ); ?>">
											<input
												type="checkbox"
												data-fw-si-facet="attr"
												data-fw-si-attr-tax="<?php echo esc_attr( $tax ); ?>"
												id="<?php echo esc_attr( $input_id ); ?>"
												value="<?php echo esc_attr( $slug ); ?>"
												<?php checked( $checked ); ?>
											/>
											<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
											<?php if ( $ocnt > 0 ) : ?>
											<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
											<?php endif; ?>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
						</fieldset>
					<?php
					endforeach;

					foreach ( $size_groups as $block ) :
						$family = sanitize_key( (string) ( $block['family'] ?? '' ) );
						$label  = (string) ( $block['label'] ?? '' );
						$opts   = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
						if ( ! in_array( $family, [ 'apparel', 'footwear', 'hat' ], true ) || $opts === [] ) {
							continue;
						}
						$sel_key = 'size_apparel';
						if ( $family === 'footwear' ) {
							$sel_key = 'size_footwear';
						} elseif ( $family === 'hat' ) {
							$sel_key = 'size_hat';
						}
						$selected_slugs = isset( $sel[ $sel_key ] ) && is_array( $sel[ $sel_key ] ) ? $sel[ $sel_key ] : [];
						$fallback_label = __( 'Clothing size', 'searchus' );
						if ( $family === 'footwear' ) {
							$fallback_label = __( 'Shoe size', 'searchus' );
						} elseif ( $family === 'hat' ) {
							$fallback_label = __( 'Hat Sizes', 'searchus' );
						}
						?>
						<fieldset class="fw-si-serp-facets__group">
							<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( $label !== '' ? $label : $fallback_label ); ?></legend>
							<ul class="fw-si-serp-facets__options">
								<?php foreach ( $opts as $opt ) :
									$slug = (string) ( $opt['slug'] ?? '' );
									$olab = (string) ( $opt['label'] ?? $slug );
									$ocnt = (int) ( $opt['count'] ?? 0 );
									if ( $slug === '' ) {
										continue;
									}
									$checked  = fw_si_product_facet_slug_is_selected( $slug, $selected_slugs );
									$input_id = 'fw-si-fsz-' . $family . '-' . sanitize_html_class( $slug );
									?>
									<li class="fw-si-serp-facets__option">
										<label for="<?php echo esc_attr( $input_id ); ?>">
											<input
												type="checkbox"
												data-fw-si-facet="size"
												data-fw-si-size-family="<?php echo esc_attr( $family ); ?>"
												id="<?php echo esc_attr( $input_id ); ?>"
												value="<?php echo esc_attr( $slug ); ?>"
												<?php checked( $checked ); ?>
											/>
											<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
											<?php if ( $ocnt > 0 ) : ?>
											<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
											<?php endif; ?>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
						</fieldset>
					<?php
					endforeach;
					endif;
					?>
					</div>

					<script type="application/json" data-fw-si-facets-payload><?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON payload for JS; encode handles unicode.
						echo wp_json_encode( $client_payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
					?></script>
				</div>

				<div class="fw-si-serp-facets__footer">
					<a class="fw-si-serp-facets__clear" href="<?php echo esc_url( $clear_url ); ?>">
						<?php esc_html_e( 'Clear all', 'searchus' ); ?>
					</a>
					<button type="submit" class="fw-si-serp-facets__apply">
						<?php esc_html_e( 'Apply filters', 'searchus' ); ?>
					</button>
				</div>
			</form>
		</div>
	</div>
	<?php
}

/**
 * Normalize GET multi-value checkbox style (fw_fcat[] / fw_fa_x[]) into parseable selection.
 * Call after parse — parse already handles arrays.
 *
 * When form posts fw_fcat as array, WP puts it in $_GET['fw_fcat']. Good.
 * When price is at full pool range, strip min/max from selection so we don't count "active" noise.
 *
 * @param array<string,mixed> $sel     Selection.
 * @param array               $catalog Catalog.
 * @return array<string,mixed>
 */
function fw_si_product_facet_normalize_selection_against_catalog( array $sel, array $catalog ): array {
	$price = isset( $catalog['price'] ) && is_array( $catalog['price'] ) ? $catalog['price'] : null;
	if ( $price ) {
		$pmin = (float) $price['min'];
		$pmax = (float) $price['max'];
		// $0 (or below data floor) min means “no min filter”.
		if ( isset( $sel['min'] ) && $sel['min'] !== null && (float) $sel['min'] <= 0.51 ) {
			$sel['min'] = null;
		} elseif ( isset( $sel['min'] ) && $sel['min'] !== null && abs( (float) $sel['min'] - $pmin ) < 0.51 ) {
			// Legacy URLs that used pool min as the default “open” bound.
			$sel['min'] = null;
		}
		// Max at or above the highest available price excludes nothing → not an active filter.
		if ( isset( $sel['max'] ) && $sel['max'] !== null && ( (float) $sel['max'] + 0.51 ) >= $pmax ) {
			$sel['max'] = null;
		}
	}

	// Preserve selection taxonomies even if not currently listed (options still re-check when present).
	// Only drop empty attr buckets.
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( $sel['attrs'] as $tax => $slugs ) {
			if ( ! is_array( $slugs ) || $slugs === [] ) {
				unset( $sel['attrs'][ $tax ] );
				continue;
			}
			// Soft-trim: if the attr block exists, keep only slugs still offered (so counts stay honest).
			// If the whole attr was temporarily absent, keep selection for round-trip.
			$allowed_slugs = null;
			if ( ! empty( $catalog['attributes'] ) && is_array( $catalog['attributes'] ) ) {
				foreach ( $catalog['attributes'] as $block ) {
					if ( sanitize_key( (string) ( $block['tax'] ?? '' ) ) !== sanitize_key( (string) $tax ) ) {
						continue;
					}
					$allowed_slugs = [];
					$opts          = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
					foreach ( $opts as $opt ) {
						if ( ! empty( $opt['slug'] ) ) {
							$allowed_slugs[ strtolower( (string) $opt['slug'] ) ] = true;
							$allowed_slugs[ sanitize_title( (string) $opt['slug'] ) ] = true;
						}
					}
					break;
				}
			}
			if ( is_array( $allowed_slugs ) && $allowed_slugs !== [] ) {
				$kept = [];
				foreach ( $slugs as $slug ) {
					$slug = (string) $slug;
					if ( isset( $allowed_slugs[ strtolower( $slug ) ] ) || isset( $allowed_slugs[ sanitize_title( $slug ) ] ) ) {
						$kept[] = $slug;
					} elseif ( function_exists( 'fw_si_product_facet_slug_is_selected' ) && fw_si_product_facet_slug_is_selected( $slug, array_keys( $allowed_slugs ) ) ) {
						// Map back to a catalog slug when possible.
						$kept[] = $slug;
					}
				}
				// Never wipe a non-empty selection solely because of a soft mismatch — keep originals for UI.
				if ( $kept !== [] ) {
					$sel['attrs'][ $tax ] = array_values( array_unique( $kept ) );
				}
			}
		}
	}

	// Categories: prefer ones still listed, but keep original when catalog has no category facet.
	if ( ! empty( $sel['cats'] ) && is_array( $sel['cats'] ) ) {
		$allowed = [];
		$opts    = isset( $catalog['categories']['options'] ) && is_array( $catalog['categories']['options'] )
			? $catalog['categories']['options']
			: [];
		foreach ( $opts as $opt ) {
			if ( ! empty( $opt['id'] ) ) {
				$allowed[ (int) $opt['id'] ] = true;
			}
		}
		if ( $allowed !== [] ) {
			$kept = array_values(
				array_filter(
					array_map( 'intval', $sel['cats'] ),
					static function ( $id ) use ( $allowed ) {
						return isset( $allowed[ $id ] );
					}
				)
			);
			// Keep selection for UI/filter if still has members; do not empty when none match?
			// Empty on mismatch so stale cats do not silently zero results — but then UI unchecks.
			// Prefer keeping cats that still match; if all stale, clear.
			$sel['cats'] = $kept;
		}
	}

	// When categories cleared by catalog normalize, drop secondary size filters.
	if ( empty( $sel['cats'] ) ) {
		$sel['min']           = null;
		$sel['max']           = null;
		$sel['attrs']         = [];
		$sel['size_apparel']  = [];
		$sel['size_footwear'] = [];
		$sel['size_hat']      = [];
		return $sel;
	}

	// Soft-trim size groups against catalog options when listed.
	foreach ( [ 'size_apparel' => 'apparel', 'size_footwear' => 'footwear', 'size_hat' => 'hat' ] as $sel_key => $family ) {
		if ( empty( $sel[ $sel_key ] ) || ! is_array( $sel[ $sel_key ] ) ) {
			$sel[ $sel_key ] = [];
			continue;
		}
		$allowed = null;
		if ( ! empty( $catalog['size_groups'] ) && is_array( $catalog['size_groups'] ) ) {
			foreach ( $catalog['size_groups'] as $block ) {
				if ( sanitize_key( (string) ( $block['family'] ?? '' ) ) !== $family ) {
					continue;
				}
				$allowed = [];
				$opts    = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
				foreach ( $opts as $opt ) {
					if ( ! empty( $opt['slug'] ) ) {
						$allowed[ strtolower( (string) $opt['slug'] ) ]  = true;
						$allowed[ sanitize_title( (string) $opt['slug'] ) ] = true;
					}
				}
				break;
			}
		}
		if ( ! is_array( $allowed ) || $allowed === [] ) {
			continue;
		}
		$kept = [];
		foreach ( $sel[ $sel_key ] as $slug ) {
			$slug = (string) $slug;
			if ( isset( $allowed[ strtolower( $slug ) ] ) || isset( $allowed[ sanitize_title( $slug ) ] ) ) {
				$kept[] = $slug;
			}
		}
		if ( $kept !== [] ) {
			$sel[ $sel_key ] = array_values( array_unique( $kept ) );
		}
	}

	return $sel;
}
