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
	// The search service's checked boxes (from typed words) win once the results page has them.
	if ( isset( $GLOBALS['fw_si_facet_selection'] ) && is_array( $GLOBALS['fw_si_facet_selection'] ) ) {
		return $GLOBALS['fw_si_facet_selection'];
	}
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

	// Drop generic size attr keys if someone still used fw_fa_pa_size.
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( array_keys( $sel['attrs'] ) as $tax ) {
			if ( fw_si_product_facet_tax_is_size( (string) $tax ) ) {
				unset( $sel['attrs'][ $tax ] );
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
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public SERP filter markers.
	if ( isset( $_GET['fw_f'] ) ) {
		$args['fw_f'] = '1';
		// The shopper's own words, without the category names the search box also shows.
		if ( isset( $_GET['fw_t'] ) && is_scalar( $_GET['fw_t'] ) ) {
			$args['fw_t'] = sanitize_text_field( wp_unslash( (string) $_GET['fw_t'] ) );
		}
		if ( isset( $_GET['fw_scoped'] ) ) {
			$args['fw_scoped'] = '1';
			if ( isset( $_GET['fw_pin'] ) && is_scalar( $_GET['fw_pin'] ) ) {
				$args['fw_pin'] = sanitize_text_field( wp_unslash( (string) $_GET['fw_pin'] ) );
			}
			if ( isset( $_GET['fw_grp'] ) && is_scalar( $_GET['fw_grp'] ) ) {
				$args['fw_grp'] = sanitize_text_field( wp_unslash( (string) $_GET['fw_grp'] ) );
			}
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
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
/**
 * Checked options first, then options with matches, then empty ones. Order inside each group stays as given.
 *
 * @param array<int,array<string,mixed>> $options Options.
 * @param string[]                        $selected Selected slugs.
 * @return array<int,array<string,mixed>>
 */
function fw_si_product_facet_promote_matched_options( array $options, array $selected ): array {
	$checked = [];
	$matched = [];
	$empty   = [];
	foreach ( $options as $opt ) {
		$slug = (string) ( $opt['slug'] ?? '' );
		$on   = $slug !== '' && fw_si_product_facet_slug_is_selected( $slug, $selected );
		if ( $on ) {
			$checked[] = $opt;
		} elseif ( (int) ( $opt['count'] ?? 0 ) > 0 ) {
			$matched[] = $opt;
		} else {
			$empty[] = $opt;
		}
	}
	return array_merge( $checked, $matched, $empty );
}

/**
 * Keep the category tree, but lift branches that are checked or have matches above empty siblings.
 *
 * @param array<int,array<string,mixed>> $options Category rows.
 * @param int[]                           $selected_ids Selected category IDs.
 * @return array<int,array<string,mixed>>
 */
function fw_si_product_facet_order_category_options( array $options, array $selected_ids ): array {
	$rows      = [];
	$by_parent = [];
	foreach ( $options as $opt ) {
		$id = (int) ( $opt['id'] ?? 0 );
		if ( $id <= 0 ) {
			continue;
		}
		$rows[ $id ] = $opt;
		$by_parent[ (int) ( $opt['parent'] ?? 0 ) ][] = $id;
	}
	if ( $rows === [] ) {
		return $options;
	}
	$sort = static function ( array $ids ) use ( $rows, $selected_ids ): array {
		usort(
			$ids,
			static function ( $a, $b ) use ( $rows, $selected_ids ) {
				$rank = static function ( $id ) use ( $rows, $selected_ids ): int {
					if ( in_array( (int) $id, $selected_ids, true ) ) {
						return 0;
					}
					return (int) ( $rows[ $id ]['count'] ?? 0 ) > 0 ? 1 : 2;
				};
				$ra = $rank( $a );
				$rb = $rank( $b );
				if ( $ra !== $rb ) {
					return $ra <=> $rb;
				}
				return strcasecmp( (string) ( $rows[ $a ]['label'] ?? '' ), (string) ( $rows[ $b ]['label'] ?? '' ) );
			}
		);
		return $ids;
	};
	$out  = [];
	$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $rows, $by_parent, $sort ): void {
		foreach ( $sort( $by_parent[ $parent ] ?? [] ) as $id ) {
			$row            = $rows[ $id ];
			$row['depth']   = $depth;
			$out[]          = $row;
			$walk( (int) $id, $depth + 1 );
		}
	};
	$walk( 0, 0 );
	return count( $out ) === count( $rows ) ? $out : $options;
}

/**
 * Filter drawer request for the search service. The service turns typed words into checked boxes on a fresh
 * search; once the shopper applied the drawer (fw_f), their boxes are sent instead.
 *
 * @param string $search_query Typed search.
 * @return array<string,mixed>
 */
function fw_si_product_facet_api_request( string $search_query ): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public SERP filter marker.
	$edited = isset( $_GET['fw_f'] );
	$req    = [ 'recognize' => ! $edited ];
	if ( $edited ) {
		// Black checked under Hats limits hats only. The sentence is not asked to place it.
		$shopper_pins = fw_si_product_facet_shopper_pins_from_request();
		if ( $shopper_pins !== null ) {
			$req['pins']   = (object) $shopper_pins;
			$req['groups'] = fw_si_product_facet_shopper_groups_from_request();
		}
		// The service is sent only the shopper's own words. The search box still has the whole sentence, so
		// "red shoes and black hats" keeps pairing red with shoes and black with hats.
		if ( $search_query !== '' ) {
			$req['group_query'] = function_exists( 'fw_si_cap_search_query' ) ? fw_si_cap_search_query( $search_query ) : $search_query;
		}
		$sel = fw_si_parse_product_facet_selection();
		// Slugs go as strings: PHP turns numeric slugs ("10") into integers, which the service rejects.
		$strings = static function ( $list ): array {
			return array_values( array_map( 'strval', (array) $list ) );
		};
		$attrs = [];
		foreach ( (array) ( $sel['attrs'] ?? [] ) as $tax => $slugs ) {
			$attrs[ (string) $tax ] = $strings( $slugs );
		}
		$req['selection'] = [
			'cats'          => array_values( array_map( 'intval', (array) ( $sel['cats'] ?? [] ) ) ),
			'attrs'         => (object) $attrs,
			'size_apparel'  => $strings( $sel['size_apparel'] ?? [] ),
			'size_footwear' => $strings( $sel['size_footwear'] ?? [] ),
			'size_hat'      => $strings( $sel['size_hat'] ?? [] ),
			'min'           => $sel['min'] ?? null,
			'max'           => $sel['max'] ?? null,
		];
	}
	// The typed sentence still contains the money phrase. The API seeds the slider.
	if ( preg_replace( '/\s+/', '', $search_query ) === '*' && current_user_can( 'manage_options' ) ) {
		$req['admin_all'] = true;
	}
	return $req;
}

/**
 * Inclusive min/max from a typed money phrase ("tents under 500 dollars"), or both null.
 *
 * @param string $search_query Full typed search (before price strip).
 * @return array{min:?float,max:?float}
 */
function fw_si_product_facet_price_selection_from_query( string $search_query ): array {
	$out = [ 'min' => null, 'max' => null ];
	if ( $search_query === '' || ! function_exists( 'fw_si_parse_query_price_constraints' ) ) {
		return $out;
	}
	$pc = fw_si_parse_query_price_constraints( $search_query );
	if ( ! function_exists( 'fw_si_price_constraints_active' ) || ! fw_si_price_constraints_active( $pc ) ) {
		return $out;
	}
	if ( isset( $pc['min'] ) && $pc['min'] !== null ) {
		$out['min'] = fw_si_product_facet_clamp_price_input( (float) $pc['min'] );
	}
	if ( isset( $pc['max'] ) && $pc['max'] !== null ) {
		$out['max'] = fw_si_product_facet_clamp_price_input( (float) $pc['max'] );
	}
	return $out;
}

/**
 * Seed drawer price from typed NL when the shopper has not applied their own boxes yet.
 *
 * @param array<string,mixed>      $sel          Selection from the API.
 * @param string                   $search_query Full typed search.
 * @param array<string,mixed>|null $facets       Service facets section (optional).
 * @return array<string,mixed>
 */
function fw_si_product_facet_seed_price_from_query( array $sel, string $search_query, $facets = null ): array {
	// The API parsed the sentence. A miss leaves min/max empty on purpose.
	unset( $search_query, $facets );
	return $sel;
}

/**
 * Keyword residue after stripping a typed money phrase, or null when none.
 *
 * Used so Apply / clear-price drop "under 500 dollars" from `s` once price lives on the slider.
 *
 * @param string $search_query Full typed search.
 * @return string|null
 */
function fw_si_product_facet_query_without_price( string $search_query ): ?string {
	if ( $search_query === '' || ! function_exists( 'fw_si_parse_query_price_constraints' ) ) {
		return null;
	}
	$pc = fw_si_parse_query_price_constraints( $search_query );
	if ( ! function_exists( 'fw_si_price_constraints_active' ) || ! fw_si_price_constraints_active( $pc ) ) {
		return null;
	}
	return isset( $pc['search_query'] ) ? trim( (string) $pc['search_query'] ) : '';
}

/**
 * Words sent to the search service after Apply. The search box also shows the checked categories' names
 * ("red casual shoes"); the boxes already carry those, so only the shopper's own words (fw_t: "red") are sent.
 *
 * @param string $search_query Search box text.
 * @return string
 */
function fw_si_product_facet_api_words( string $search_query ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public SERP filter markers.
	if ( ! isset( $_GET['fw_f'], $_GET['fw_t'] ) || ! is_scalar( $_GET['fw_t'] ) ) {
		return $search_query;
	}
	$words = sanitize_text_field( wp_unslash( (string) $_GET['fw_t'] ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return function_exists( 'fw_si_cap_search_query' ) ? fw_si_cap_search_query( $words ) : $words;
}

/**
 * Applied filters with no words left (the shopper removed the category and nothing typed remained):
 * the results are every product matching the filters.
 *
 * @return bool
 */
function fw_si_product_facet_filters_only_request(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public SERP filter marker.
	if ( ! isset( $_GET['fw_f'] ) ) {
		return false;
	}
	return fw_si_product_facet_selection_count( fw_si_parse_product_facet_selection() ) > 0;
}

/**
 * Categories the checked boxes stand for, the same rule as the search service: every child checked is the
 * parent; a checked child narrows its checked parent (Shoes + Casual Shoes is Casual Shoes).
 *
 * @param int[] $cats        Checked category ids.
 * @param array $cat_options Drawer category options (id, parent).
 * @return int[]
 */
function fw_si_product_facet_effective_cats( array $cats, array $cat_options ): array {
	$checked  = array_map( 'intval', $cats );
	$children = [];
	foreach ( $cat_options as $opt ) {
		$children[ (int) ( $opt['parent'] ?? 0 ) ][] = (int) ( $opt['id'] ?? 0 );
	}
	$below = static function ( int $id ) use ( $children ): array {
		$out   = [];
		$stack = $children[ $id ] ?? [];
		while ( $stack ) {
			$k = array_pop( $stack );
			if ( ! in_array( $k, $out, true ) ) {
				$out[] = $k;
				$stack = array_merge( $stack, $children[ $k ] ?? [] );
			}
		}
		return $out;
	};
	// Every child checked is the parent (Casual + Running Shoes is Shoes), up the tree.
	do {
		$added = false;
		foreach ( $children as $parent => $kids ) {
			if ( $parent > 0 && ! in_array( $parent, $checked, true ) && $kids && ! array_diff( $kids, $checked ) ) {
				$checked[] = $parent;
				$added     = true;
			}
		}
	} while ( $added );
	$eff = $checked;
	foreach ( $checked as $c ) {
		$kids = $children[ $c ] ?? [];
		if ( $kids && ! array_diff( $kids, $checked ) ) {
			$eff = array_values( array_diff( $eff, $below( $c ) ) );
		}
	}
	return array_values(
		array_filter(
			$eff,
			static function ( $c ) use ( $eff, $below ) {
				return ! array_intersect( $below( (int) $c ), $eff );
			}
		)
	);
}

/**
 * Chip text when every option in a filter group is checked: "All Colors", "All Brands".
 * English labels are made plural ("Color" → "Colors"); other languages keep the label as it is.
 *
 * @param string $label Group label (attribute name).
 * @return string
 */
/**
 * Plural group name for chip text ("Color" → "Colors"), English only; other languages keep the label.
 *
 * @param string $label Group label.
 * @return string
 */
/**
 * "Shoes" → "Shoe", "Running Shoes" → "Running Shoe". A name that does not end in s stays as it is.
 *
 * @param string $name Category name.
 * @return string
 */
function fw_si_product_facet_singular_cat( string $name ): string {
	$name = trim( $name );
	if ( preg_match( '/^(.*\s)?(\S+?)s$/u', $name, $m ) && strlen( $m[2] ) >= 3 ) {
		return $m[1] . $m[2];
	}
	return $name;
}

/**
 * Label for a list that belongs to one category: "Shoe Colors", "Hat Brands", "Shoe Sizes".
 *
 * @param string $cat_name Category name, e.g. Shoes.
 * @param string $kind     attr|size.
 * @param string $label    The shared list's name, e.g. Color or Brand.
 * @return string
 */
function fw_si_product_facet_scoped_label( string $cat_name, string $kind, string $label ): string {
	$one = fw_si_product_facet_singular_cat( $cat_name );
	if ( $kind === 'size' ) {
		/* translators: %s: category, singular, e.g. Shoe or Hat */
		return sprintf( __( '%s Sizes', 'searchus' ), $one );
	}
	/* translators: 1: category, singular, e.g. Shoe. 2: filter, plural, e.g. Colors or Brands */
	return sprintf( __( '%1$s %2$s', 'searchus' ), $one, fw_si_product_facet_group_noun( $label ) );
}

function fw_si_product_facet_group_noun( string $label ): string {
	if ( $label === '' || strpos( (string) get_locale(), 'en' ) !== 0 ) {
		return $label;
	}
	if ( preg_match( '/s$/i', $label ) ) {
		return $label;
	}
	if ( preg_match( '/(x|z|ch|sh)$/i', $label ) ) {
		return $label . 'es';
	}
	if ( preg_match( '/[^aeiou]y$/i', $label ) ) {
		return substr( $label, 0, -1 ) . 'ies';
	}
	return $label . 's';
}

/**
 * "All …" row label for a filter group.
 *
 * @param string $label Group label.
 * @return string
 */
function fw_si_product_facet_all_label( string $label ): string {
	/* translators: %s: filter group name, plural, e.g. Colors or Brands */
	$text = sprintf( __( 'All %s', 'searchus' ), fw_si_product_facet_group_noun( $label ) );
	return (string) apply_filters( 'fw_si_product_facet_all_label', $text, $label );
}

/**
 * Heading text for filters-only results ("Black, Blue, Size 10"), from the drawer's own option labels.
 *
 * @param array $catalog Drawer catalog.
 * @param array $sel     Applied selection.
 * @return string
 */
function fw_si_product_facet_selection_heading( array $catalog, array $sel ): string {
	$parts    = [];
	$cat_opts = (array) ( $catalog['categories']['options'] ?? [] );
	$cats     = fw_si_product_facet_effective_cats( array_map( 'intval', (array) ( $sel['cats'] ?? [] ) ), $cat_opts );
	foreach ( $cat_opts as $opt ) {
		if ( in_array( (int) ( $opt['id'] ?? 0 ), $cats, true ) ) {
			$parts[] = (string) $opt['label'];
		}
	}
	foreach ( (array) ( $catalog['attributes'] ?? [] ) as $block ) {
		$picked = (array) ( $sel['attrs'][ (string) ( $block['tax'] ?? '' ) ] ?? [] );
		foreach ( (array) ( $block['options'] ?? [] ) as $opt ) {
			if ( in_array( (string) ( $opt['slug'] ?? '' ), array_map( 'strval', $picked ), true ) ) {
				$parts[] = (string) $opt['label'];
			}
		}
	}
	foreach ( (array) ( $catalog['size_groups'] ?? [] ) as $block ) {
		$picked = (array) ( $sel[ 'size_' . (string) ( $block['family'] ?? '' ) ] ?? [] );
		foreach ( (array) ( $block['options'] ?? [] ) as $opt ) {
			if ( in_array( (string) ( $opt['slug'] ?? '' ), array_map( 'strval', $picked ), true ) ) {
				/* translators: %s: size option, e.g. 11 or XL */
				$parts[] = sprintf( __( 'Size %s', 'searchus' ), (string) $opt['label'] );
			}
		}
	}
	if ( ( isset( $sel['min'] ) && $sel['min'] !== null ) || ( isset( $sel['max'] ) && $sel['max'] !== null ) ) {
		$parts[] = sprintf(
			/* translators: 1: min price, 2: max price */
			__( '%1$s – %2$s', 'searchus' ),
			fw_si_product_facet_format_money( (float) ( $sel['min'] ?? 0 ) ),
			isset( $sel['max'] ) && $sel['max'] !== null ? fw_si_product_facet_format_money( (float) $sel['max'] ) : '…'
		);
	}
	return implode( ', ', $parts );
}

/**
 * Checked boxes from the service's facets section, in the drawer's selection shape.
 *
 * @param array<string,mixed> $facets Service facets section.
 * @return array<string,mixed>
 */
function fw_si_product_facet_selection_from_api( array $facets ): array {
	$sel = fw_si_product_facet_empty_selection();
	$raw = isset( $facets['selection'] ) && is_array( $facets['selection'] ) ? $facets['selection'] : [];
	$sel['cats'] = array_values( array_map( 'intval', (array) ( $raw['cats'] ?? [] ) ) );
	foreach ( (array) ( $raw['attrs'] ?? [] ) as $tax => $slugs ) {
		$tax = sanitize_key( (string) $tax );
		if ( $tax !== '' && is_array( $slugs ) && $slugs !== [] ) {
			$sel['attrs'][ $tax ] = array_values( array_map( 'strval', $slugs ) );
		}
	}
	foreach ( [ 'size_apparel', 'size_footwear', 'size_hat' ] as $key ) {
		$sel[ $key ] = array_values( array_map( 'strval', (array) ( $raw[ $key ] ?? [] ) ) );
	}
	$sel['min'] = isset( $raw['min'] ) && is_numeric( $raw['min'] ) ? (float) $raw['min'] : null;
	$sel['max'] = isset( $raw['max'] ) && is_numeric( $raw['max'] ) ? (float) $raw['max'] : null;
	return $sel;
}

/**
 * Drawer catalog built only from the service's facets section (no database reads).
 *
 * @param array<string,mixed> $facets Service facets section.
 * @return array<string,mixed>
 */
function fw_si_product_facet_catalog_from_api( array $facets ): array {
	$counts = isset( $facets['counts'] ) && is_array( $facets['counts'] ) ? $facets['counts'] : [];
	$tree   = isset( $facets['cat_tree'] ) && is_array( $facets['cat_tree'] ) ? $facets['cat_tree'] : [];

	$cat_rows = [];
	$children = [];
	foreach ( $tree as $id => $pair ) {
		$id = (int) $id;
		if ( $id <= 0 || ! is_array( $pair ) ) {
			continue;
		}
		$cat_rows[ $id ] = [
			'id'     => $id,
			'slug'   => (string) $id,
			'label'  => (string) ( $pair[0] ?? '' ),
			'count'  => (int) ( $counts['cats'][ (string) $id ] ?? 0 ),
			'parent' => (int) ( $pair[1] ?? 0 ),
		];
	}
	foreach ( $cat_rows as $id => $row ) {
		$parent = isset( $cat_rows[ $row['parent'] ] ) ? $row['parent'] : 0;
		$children[ $parent ][] = $id;
	}
	$cat_options = [];
	$walk        = static function ( int $parent, int $depth ) use ( &$walk, &$cat_options, $children, $cat_rows ): void {
		$ids = $children[ $parent ] ?? [];
		usort(
			$ids,
			static function ( $a, $b ) use ( $cat_rows ) {
				return strcasecmp( $cat_rows[ $a ]['label'], $cat_rows[ $b ]['label'] );
			}
		);
		foreach ( $ids as $id ) {
			$row           = $cat_rows[ $id ];
			$row['depth']  = $depth;
			$row['parent'] = $parent;
			$cat_options[] = $row;
			$walk( (int) $id, $depth + 1 );
		}
	};
	$walk( 0, 0 );

	$price_block = null;
	$p           = isset( $counts['price'] ) && is_array( $counts['price'] ) ? $counts['price'] : null;
	$sel_price   = isset( $facets['selection'] ) && is_array( $facets['selection'] ) ? $facets['selection'] : [];
	$picked_min  = isset( $sel_price['min'] ) && is_numeric( $sel_price['min'] ) ? (float) $sel_price['min'] : null;
	$picked_max  = isset( $sel_price['max'] ) && is_numeric( $sel_price['max'] ) ? (float) $sel_price['max'] : null;
	// The price bounds cover the whole starting set, so they do not shrink when other boxes are checked
	// (InYourMouth leaves one $19.99 product, but "up to $50" is still a price the shopper set).
	$set_prices = [];
	foreach ( (array) ( $facets['facts'] ?? [] ) as $fact ) {
		if ( is_array( $fact ) && isset( $fact['p'] ) && is_numeric( $fact['p'] ) ) {
			$set_prices[] = (float) $fact['p'];
		}
	}
	if ( $set_prices ) {
		$p = [ 'min' => min( $set_prices ), 'max' => max( $set_prices ) ];
	}
	$has_range   = $p && isset( $p['min'], $p['max'] ) && (float) $p['max'] - (float) $p['min'] >= 0.01;
	// An applied price stays editable (and gets its chip) even when one price is left in the set.
	if ( $has_range || $picked_min !== null || $picked_max !== null ) {
		$lo = $p && isset( $p['min'] ) ? (float) $p['min'] : 0.0;
		$hi = $p && isset( $p['max'] ) ? (float) $p['max'] : 0.0;
		if ( $picked_min !== null ) {
			$lo = min( $lo, $picked_min );
		}
		if ( $picked_max !== null ) {
			$hi = max( $hi, $picked_max );
		}
		$price_block = [
			'key'   => 'price',
			'label' => __( 'Price', 'searchus' ),
			'min'   => (float) floor( $lo ),
			'max'   => (float) ceil( max( $hi, $lo + 1 ) ),
		];
	}

	$options     = isset( $facets['options'] ) && is_array( $facets['options'] ) ? $facets['options'] : [];
	$labels      = isset( $facets['attr_labels'] ) && is_array( $facets['attr_labels'] ) ? $facets['attr_labels'] : [];
	// Up to 20 filter groups (the drawer shows 8, the rest under More filters) and 500 options a group (lists scroll).
	$max_attrs   = (int) apply_filters( 'fw_si_product_facet_max_attributes', 20 );
	$max_options = (int) apply_filters( 'fw_si_product_facet_max_attribute_options', 500 );
	// How many products in the starting set carry each attribute: a detail on few products ("Gift wrap" on two)
	// is left out, and the rest are ordered by how many products use them.
	$set_facts = isset( $facets['facts'] ) && is_array( $facets['facts'] ) ? $facets['facts'] : [];
	$coverage  = [];
	foreach ( $set_facts as $fact ) {
		foreach ( (array) ( is_array( $fact ) ? ( $fact['a'] ?? [] ) : [] ) as $tax => $slugs ) {
			if ( ! empty( $slugs ) ) {
				$coverage[ (string) $tax ] = ( $coverage[ (string) $tax ] ?? 0 ) + 1;
			}
		}
	}
	$min_share = (float) apply_filters( 'fw_si_product_facet_min_attribute_share', 0.05 );
	$rank        = [];
	$picked      = isset( $facets['selection'] ) && is_array( $facets['selection'] ) ? $facets['selection'] : [];
	// A checked option with no products in the set (typed "xl" when no hoodie comes in XL) is still listed, at 0,
	// so the shopper can see why nothing shows and uncheck it.
	$options['attr'] = isset( $options['attr'] ) && is_array( $options['attr'] ) ? $options['attr'] : [];
	foreach ( (array) ( $picked['attrs'] ?? [] ) as $tax => $slugs ) {
		foreach ( (array) $slugs as $slug ) {
			$slug = (string) $slug;
			if ( $slug !== '' && ! isset( $options['attr'][ (string) $tax ][ $slug ] ) ) {
				$options['attr'][ (string) $tax ][ $slug ] = ucwords( str_replace( '-', ' ', $slug ) );
			}
		}
	}
	foreach ( [ 'apparel', 'hat', 'footwear' ] as $family ) {
		foreach ( (array) ( $picked[ 'size_' . $family ] ?? [] ) as $slug ) {
			$slug = (string) $slug;
			if ( $slug !== '' && ! isset( $options['size'][ $family ][ $slug ] ) ) {
				$options['size'][ $family ][ $slug ] = $family === 'footwear' ? $slug : strtoupper( $slug );
			}
		}
	}
	foreach ( (array) ( $options['attr'] ?? [] ) as $tax => $opts ) {
		// A one-option group is hidden, unless that option is checked: the shopper must be able to uncheck it.
		if ( ! is_array( $opts ) || ( count( $opts ) < 2 && empty( $picked['attrs'][ $tax ] ) ) ) {
			continue;
		}
		$tax  = (string) $tax;
		if ( $set_facts !== [] && empty( $picked['attrs'][ $tax ] ) && ( $coverage[ $tax ] ?? 0 ) < $min_share * count( $set_facts ) ) {
			continue;
		}
		$pri  = in_array( $tax, [ 'pa_color', 'pa_colour' ], true ) ? 2 : ( fw_si_product_facet_tax_is_brand( $tax ) ? 1 : 0 );
		$rank[ $tax ] = $pri * 1000000 + ( $set_facts !== [] ? ( $coverage[ $tax ] ?? 0 ) : count( $opts ) );
	}
	arsort( $rank );
	$attr_blocks = [];
	foreach ( array_keys( $rank ) as $tax ) {
		if ( $max_attrs > 0 && count( $attr_blocks ) >= $max_attrs ) {
			break;
		}
		$rows = [];
		foreach ( $options['attr'][ $tax ] as $slug => $label ) {
			$rows[] = [
				'slug'  => (string) $slug,
				'label' => (string) $label,
				'count' => (int) ( $counts['attr'][ $tax ][ (string) $slug ] ?? 0 ),
			];
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcasecmp( $a['label'], $b['label'] );
			}
		);
		// A typed word that matched this option in two groups ("orange": Color and Scent) checks neither;
		// the service asks for both options to be listed first.
		$first = [];
		foreach ( (array) ( $facets['promote'] ?? [] ) as $p ) {
			if ( is_array( $p ) && ( $p['g'] ?? '' ) === 'attr:' . $tax ) {
				$first[] = (string) ( $p['v'] ?? '' );
			}
		}
		if ( $first !== [] ) {
			usort(
				$rows,
				static function ( $a, $b ) use ( $first ) {
					return (int) ! in_array( $a['slug'], $first, true ) - (int) ! in_array( $b['slug'], $first, true );
				}
			);
		}
		if ( $max_options > 0 && count( $rows ) > $max_options ) {
			$rows = array_slice( $rows, 0, $max_options );
		}
		$attr_blocks[] = [
			'key'     => 'attr_' . $tax,
			'tax'     => $tax,
			'label'   => (string) ( $labels[ $tax ] ?? fw_si_product_facet_attribute_label( $tax ) ),
			'options' => $rows,
		];
	}

	$size_labels = [
		'apparel'  => __( 'Clothing size', 'searchus' ),
		'hat'      => __( 'Hat Sizes', 'searchus' ),
		'footwear' => __( 'Shoe size', 'searchus' ),
	];
	$size_blocks = [];
	foreach ( $size_labels as $family => $label ) {
		$opts = isset( $options['size'][ $family ] ) && is_array( $options['size'][ $family ] ) ? $options['size'][ $family ] : [];
		if ( $opts === [] || ( count( $opts ) < 2 && empty( $picked[ 'size_' . $family ] ) ) ) {
			continue;
		}
		$rows = [];
		foreach ( $opts as $slug => $opt_label ) {
			$rows[] = [
				'slug'  => (string) $slug,
				'label' => (string) $opt_label,
				'count' => (int) ( $counts['size'][ $family ][ (string) $slug ] ?? 0 ),
			];
		}
		$rows = fw_si_product_facet_sort_size_options( $rows, $family === 'footwear' ? 'footwear' : 'apparel' );
		$size_blocks[] = [
			'key'     => 'size_' . $family,
			'family'  => $family,
			'label'   => $label,
			'options' => $rows,
		];
	}

	$cat_parent = [];
	foreach ( $cat_rows as $id => $row ) {
		$cat_parent[ (string) $id ] = (int) $row['parent'];
	}
	$client = [
		'compact'     => true,
		'partial'     => ! empty( $facets['partial'] ),
		// What the starting set covers, so the browser knows when "Show N results" is exact.
		'selection'   => isset( $facets['selection'] ) && is_array( $facets['selection'] ) ? $facets['selection'] : [],
		// Top-level categories the starting set covers (Running Shoes loads all of Shoes).
		'start_cats'  => isset( $facets['start_cats'] ) && is_array( $facets['start_cats'] ) ? array_map( 'intval', $facets['start_cats'] ) : null,
		'cat_parent'  => $cat_parent,
		'products'    => empty( $facets['partial'] ) && isset( $facets['facts'] ) && is_array( $facets['facts'] ) ? $facets['facts'] : [],
		// Same order as products, so a color or size change can show a card that was not on the first paint.
		'ids'         => empty( $facets['partial'] ) && isset( $facets['set'] ) && is_array( $facets['set'] ) ? array_map( 'strval', $facets['set'] ) : [],
		'recognized'  => isset( $facets['recognized'] ) && is_array( $facets['recognized'] ) ? $facets['recognized'] : [],
		'leftover'    => (string) ( $facets['leftover'] ?? '' ),
		'scope'       => (string) ( $facets['scope'] ?? '' ),
		// Applied options that limit only some of the checked categories (box key → category ids): chip "M Hats".
		'applies'     => isset( $facets['applies'] ) && is_array( $facets['applies'] ) ? $facets['applies'] : (object) [],
		// Box key → category ids the typed words paired it with, so the drawer's live count matches the results.
		'pins'        => isset( $facets['pins'] ) && is_array( $facets['pins'] ) ? $facets['pins'] : (object) [],
		'groups'      => isset( $facets['groups'] ) && is_array( $facets['groups'] ) ? array_map( 'intval', $facets['groups'] ) : [],
		'by_cat'      => isset( $facets['by_cat'] ) && is_array( $facets['by_cat'] ) ? $facets['by_cat'] : [],
		'attr_labels' => $labels,
		'i18n'        => [
			// Two samples of the store's price format, so the browser writes prices the same way.
			'money_1'      => html_entity_decode( fw_si_product_facet_format_money( 1.0 ), ENT_QUOTES, 'UTF-8' ),
			'money_1000'   => html_entity_decode( fw_si_product_facet_format_money( 1000.0 ), ENT_QUOTES, 'UTF-8' ),
			'empty_prompt' => __( "Type what you're looking for", 'searchus' ),
			/* translators: %d: number of products (always 1) the checked filters would show */
			'show_one'     => __( '%d result', 'searchus' ),
			/* translators: %d: number of products the checked filters would show */
			'show_many'    => __( '%d results', 'searchus' ),
			'show_none'    => __( 'No results', 'searchus' ),
			'pending'      => __( 'Filter edits were not saved', 'searchus' ),
			'apply'        => __( 'Apply filters', 'searchus' ),
			'discard'      => __( 'Discard edits', 'searchus' ),
			'loading'      => __( 'Loading…', 'searchus' ),
			'btn_category'   => __( 'Category', 'searchus' ),
			'btn_category_1' => __( 'Category:', 'searchus' ),
			'btn_categories' => __( 'Categories:', 'searchus' ),
			'btn_filter'     => __( 'Filter', 'searchus' ),
			'btn_filter_1'   => __( 'Filter:', 'searchus' ),
			'btn_filters'    => __( 'Filters:', 'searchus' ),
			/* translators: %d: number of categories or filters selected */
			'chip_multiple' => __( 'Multiple (%d)', 'searchus' ),
			/* translators: %d: number of categories, all of them selected */
			'chip_all'      => __( 'All (%d)', 'searchus' ),
			/* translators: %s: size option or options, e.g. 11 or 9, 10 */
			'chip_size'     => __( 'Size %s', 'searchus' ),
			/* translators: 1: filter group, plural, e.g. Shoe Sizes or Colors; 2: how many options are checked */
			'chip_many'     => __( 'Multiple %1$s (%2$d)', 'searchus' ),
			/* translators: 1: an applied filter option, e.g. M or Red; 2: the categories it limits, e.g. Hats */
			'chip_scoped'   => __( '%1$s %2$s', 'searchus' ),
			/* translators: %s: chip text, e.g. Red */
			'chip_remove'   => __( 'Remove %s', 'searchus' ),
			/* translators: 1: current page, 2: total pages */
			'page_status'   => __( 'Page %1$d of %2$d', 'searchus' ),
			'page_prev'     => __( 'Previous', 'searchus' ),
			'page_next'     => __( 'Next', 'searchus' ),
			/* translators: %s: search query */
			'doc_title'     => __( 'Search results for %s', 'searchus' ),
			'site_name'     => get_bloginfo( 'name', 'display' ),
			/* translators: %d: number of results */
			'results_n'     => __( '%d Results', 'searchus' ),
		],
	];

	return [
		'pool_ids'            => [],
		'has_facets'          => $cat_options !== [] || $price_block !== null || $attr_blocks !== [] || $size_blocks !== [],
		'context_locked'      => false,
		'requires_category'   => false,
		'categories_selected' => ! empty( $facets['selection']['cats'] ),
		'categories'          => [
			'key'     => 'cats',
			'label'   => __( 'Category', 'searchus' ),
			'options' => $cat_options,
		],
		'price'               => $price_block,
		'attributes'          => $attr_blocks,
		'size_groups'         => $size_blocks,
		'client_index'        => $client,
	];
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
/**
 * In-stock variation attributes for variable products, loaded in one query per batch.
 *
 * @param int[] $parent_ids Product IDs.
 * @return array<int,array<int,array<string,string>>> parent ID => list of [ taxonomy => slug ].
 */
function fw_si_product_facet_variation_rows( array $parent_ids ): array {
	static $cache = [];
	global $wpdb;
	$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', $parent_ids ) ) ) );
	$missing    = array_values( array_diff( $parent_ids, array_keys( $cache ) ) );
	foreach ( array_chunk( $missing, 400 ) as $chunk ) {
		foreach ( $chunk as $pid ) {
			$cache[ $pid ] = [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$attr_like    = $wpdb->esc_like( 'attribute_pa_' ) . '%';
		// $placeholders is only "%d,%d,…" from array_fill — not user input. PHPCS cannot see that through prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$prepared = $wpdb->prepare(
			"SELECT p.ID AS vid, p.post_parent AS pid, m.meta_key, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'product_variation' AND p.post_status = 'publish' AND p.post_parent IN ($placeholders) AND ( m.meta_key LIKE %s OR m.meta_key IN ( '_stock_status', '_price' ) )",
			array_merge( $chunk, [ $attr_like ] )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched facet pool read.
		$rows = $wpdb->get_results( $prepared );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$vars = [];
		foreach ( (array) $rows as $row ) {
			$vid = (int) $row->vid;
			if ( ! isset( $vars[ $vid ] ) ) {
				$vars[ $vid ] = [
					'pid'   => (int) $row->pid,
					'attrs' => [],
					'stock' => '',
					'price' => '',
				];
			}
			$key = (string) $row->meta_key;
			if ( $key === '_stock_status' ) {
				$vars[ $vid ]['stock'] = (string) $row->meta_value;
			} elseif ( $key === '_price' ) {
				$vars[ $vid ]['price'] = (string) $row->meta_value;
			} else {
				$tax = sanitize_key( substr( $key, strlen( 'attribute_' ) ) );
				if ( $tax !== '' ) {
					$vars[ $vid ]['attrs'][ $tax ] = strtolower( trim( (string) $row->meta_value ) );
				}
			}
		}
		foreach ( $vars as $var ) {
			if ( $var['stock'] === 'outofstock' || $var['price'] === '' ) {
				continue;
			}
			$cache[ $var['pid'] ][] = $var['attrs'];
		}
	}
	$out = [];
	foreach ( $parent_ids as $pid ) {
		$out[ $pid ] = $cache[ $pid ] ?? [];
	}
	return $out;
}

/**
 * Facts one product needs for filtering and counting, built once per request.
 *
 * @param int $product_id Product ID.
 * @return array<string,mixed>|null
 */
function fw_si_product_facet_fact( int $product_id ): ?array {
	static $cache = [];
	if ( array_key_exists( $product_id, $cache ) ) {
		return $cache[ $product_id ];
	}
	$cache[ $product_id ] = null;
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
	if ( ! $product ) {
		return null;
	}
	$cats  = [];
	$terms = get_the_terms( $product_id, 'product_cat' );
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( ! $term || is_wp_error( $term ) || $term->slug === 'uncategorized' ) {
				continue;
			}
			$cats[] = (int) $term->term_id;
			foreach ( (array) get_ancestors( (int) $term->term_id, 'product_cat' ) as $aid ) {
				$cats[] = (int) $aid;
			}
		}
	}
	$price = function_exists( 'fw_si_wc_product_effective_filter_price' ) ? fw_si_wc_product_effective_filter_price( $product ) : null;
	$family = fw_si_product_facet_product_line_family( $product_id );
	$attrs  = [];
	$sizes  = [];
	foreach ( fw_si_product_facet_product_attribute_map( $product ) as $tax => $slug_labels ) {
		$tax = sanitize_key( (string) $tax );
		if ( $tax === '' || ! is_array( $slug_labels ) || $slug_labels === [] ) {
			continue;
		}
		foreach ( $slug_labels as $slug => $label ) {
			$slug = strtolower( (string) $slug );
			if ( $slug === '' ) {
				continue;
			}
			$label = (string) ( $label !== '' ? $label : $slug );
			if ( fw_si_product_facet_tax_is_size( $tax ) ) {
				$sizes[ $slug ] = $label;
			} else {
				$attrs[ $tax ][ $slug ] = $label;
			}
		}
	}
	$vars = null;
	$vtax = [];
	if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) ) {
		$vars = [];
		$rows = fw_si_product_facet_variation_rows( [ $product_id ] );
		foreach ( $rows[ $product_id ] ?? [] as $row ) {
			$var = [
				'a' => [],
				's' => null,
			];
			foreach ( $row as $tax => $slug ) {
				if ( fw_si_product_facet_tax_is_size( (string) $tax ) ) {
					$var['s']      = (string) $slug;
					$vtax['size'] = true;
				} else {
					$tax                = fw_si_product_facet_normalize_attr_tax_key( (string) $tax );
					$var['a'][ $tax ] = (string) $slug;
					$vtax[ $tax ]      = true;
				}
			}
			$vars[] = $var;
		}
	}
	$cache[ $product_id ] = [
		'id'     => $product_id,
		'cats'   => array_values( array_unique( $cats ) ),
		'price'  => $price === null ? null : round( (float) $price, 2 ),
		'family' => $family,
		'attrs'  => $attrs,
		'sizes'  => $sizes,
		'vars'   => $vars,
		'vtax'   => array_keys( $vtax ),
	];
	return $cache[ $product_id ];
}

/**
 * Size group key (size_footwear, size_apparel, size_hat) for one size on a product, or ''.
 */
function fw_si_product_facet_fact_size_key( array $fact, string $slug ): string {
	$bucket = fw_si_product_facet_size_bucket_for_product( (string) ( $fact['family'] ?? '' ), $slug );
	return $bucket === null ? '' : 'size_' . $bucket;
}

/**
 * Whether a product passes the selection, ignoring one group so that group can be counted.
 * Groups: cats, price, size, attr:{taxonomy}. Inside a group any checked option matches; every group must match.
 * On a variable product, color, size, and other variation options must all be on one in-stock variation.
 *
 * @param array<string,mixed> $fact Product facts.
 * @param array<string,mixed> $sel  Selection.
 * @param string              $skip Group to ignore, or ''.
 * @return array{ok:bool,vars:array<int,array<string,mixed>>|null}
 */
function fw_si_product_facet_fact_check( array $fact, array $sel, string $skip = '' ): array {
	$fail = [
		'ok'   => false,
		'vars' => null,
	];
	if ( $skip !== 'cats' && ! empty( $sel['cats'] ) && is_array( $sel['cats'] ) ) {
		if ( array_intersect( array_map( 'intval', $sel['cats'] ), $fact['cats'] ) === [] ) {
			return $fail;
		}
	}
	if ( $skip !== 'price' ) {
		$min = isset( $sel['min'] ) && $sel['min'] !== null ? (float) $sel['min'] : null;
		$max = isset( $sel['max'] ) && $sel['max'] !== null ? (float) $sel['max'] : null;
		if ( $min !== null || $max !== null ) {
			if ( $fact['price'] === null || ( $min !== null && $fact['price'] < $min ) || ( $max !== null && $fact['price'] > $max ) ) {
				return $fail;
			}
		}
	}
	$vtax      = array_flip( $fact['vtax'] );
	$is_var    = is_array( $fact['vars'] );
	$var_attrs = [];
	if ( ! empty( $sel['attrs'] ) && is_array( $sel['attrs'] ) ) {
		foreach ( $sel['attrs'] as $tax => $slugs ) {
			$tax = fw_si_product_facet_normalize_attr_tax_key( sanitize_key( (string) $tax ) );
			if ( $tax === '' || ! is_array( $slugs ) || $slugs === [] || $skip === 'attr:' . $tax || fw_si_product_facet_tax_is_size( $tax ) ) {
				continue;
			}
			if ( $is_var && isset( $vtax[ $tax ] ) ) {
				$var_attrs[ $tax ] = $slugs;
				continue;
			}
			$have = $fact['attrs'][ $tax ] ?? [];
			if ( $have === [] || ! fw_si_product_facet_slug_labels_match_selection( $have, $slugs ) ) {
				return $fail;
			}
		}
	}
	$size_sel = [];
	if ( $skip !== 'size' ) {
		foreach ( [ 'size_apparel', 'size_footwear', 'size_hat' ] as $key ) {
			if ( ! empty( $sel[ $key ] ) && is_array( $sel[ $key ] ) ) {
				$size_sel[ $key ] = $sel[ $key ];
			}
		}
	}
	$size_ok = static function ( string $slug ) use ( $fact, $size_sel ): bool {
		$key = fw_si_product_facet_fact_size_key( $fact, $slug );
		return $key !== '' && isset( $size_sel[ $key ] ) && fw_si_product_facet_slug_is_selected( $slug, $size_sel[ $key ] );
	};
	$var_size = $size_sel !== [] && $is_var && isset( $vtax['size'] );
	if ( $size_sel !== [] && ! $var_size ) {
		$hit = false;
		foreach ( array_keys( $fact['sizes'] ) as $slug ) {
			if ( $size_ok( (string) $slug ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return $fail;
		}
	}
	if ( ! $is_var ) {
		return [
			'ok'   => true,
			'vars' => null,
		];
	}
	$kept = [];
	foreach ( $fact['vars'] as $var ) {
		foreach ( $var_attrs as $tax => $slugs ) {
			$got = (string) ( $var['a'][ $tax ] ?? '' );
			if ( $got !== '' && ! fw_si_product_facet_slug_is_selected( $got, $slugs ) ) {
				continue 2;
			}
		}
		if ( $var_size ) {
			$got = (string) ( $var['s'] ?? '' );
			if ( $got !== '' && ! $size_ok( $got ) ) {
				continue;
			}
		}
		$kept[] = $var;
	}
	if ( ( $var_attrs !== [] || $var_size ) && $kept === [] ) {
		return $fail;
	}
	return [
		'ok'   => true,
		'vars' => $kept,
	];
}

/**
 * Options a passing product offers in one group, limited to its matching variations.
 *
 * @param array<string,mixed>                    $fact  Product facts.
 * @param string                                 $group size or attr:{taxonomy}.
 * @param array<int,array<string,mixed>>|null    $vars  Variations left by fw_si_product_facet_fact_check().
 * @return string[] Slugs.
 */
function fw_si_product_facet_fact_group_options( array $fact, string $group, ?array $vars ): array {
	$vtax = array_flip( $fact['vtax'] );
	if ( $group === 'size' ) {
		if ( $vars === null || ! isset( $vtax['size'] ) ) {
			return array_map( 'strval', array_keys( $fact['sizes'] ) );
		}
		$out = [];
		foreach ( $vars as $var ) {
			$slug = (string) ( $var['s'] ?? '' );
			if ( $slug === '' ) {
				return array_map( 'strval', array_keys( $fact['sizes'] ) );
			}
			$out[ $slug ] = true;
		}
		return array_keys( $out );
	}
	$tax = substr( $group, 5 );
	if ( $vars === null || ! isset( $vtax[ $tax ] ) ) {
		return array_map( 'strval', array_keys( $fact['attrs'][ $tax ] ?? [] ) );
	}
	$out = [];
	foreach ( $vars as $var ) {
		$slug = (string) ( $var['a'][ $tax ] ?? '' );
		if ( $slug === '' ) {
			return array_map( 'strval', array_keys( $fact['attrs'][ $tax ] ?? [] ) );
		}
		$out[ $slug ] = true;
	}
	return array_keys( $out );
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
 * Open a closed multi-select. The option list is printed by the caller, then closed.
 *
 * @param string[] $selected_labels Labels of checked options.
 */
function fw_si_product_facet_echo_multiselect_open( array $selected_labels, string $label = '' ): void {
	$selected_labels = array_values( array_filter( array_map( 'strval', $selected_labels ) ) );
	$empty           = __( 'Any', 'searchus' );
	$summary         = $selected_labels !== [] ? implode( ', ', $selected_labels ) : $empty;
	// data-fw-si-ms-label: the group name the tight layout shows inside the dropdown ("Color", "Color: Red").
	echo '<div class="fw-si-facet-ms" data-fw-si-ms data-fw-si-ms-empty="' . esc_attr( $empty ) . '"'
		. ( $label !== '' ? ' data-fw-si-ms-label="' . esc_attr( $label ) . '"' : '' )
		/* translators: shown after a filter name when every option is checked, e.g. "Color: All" */
		. ' data-fw-si-ms-allword="' . esc_attr__( 'All', 'searchus' ) . '"'
		. ' data-fw-si-ms-find="' . esc_attr__( 'Type to find', 'searchus' ) . '">';
	echo '<button type="button" class="fw-si-facet-ms__btn" data-fw-si-ms-toggle aria-expanded="false">';
	echo '<span class="fw-si-facet-ms__value" data-fw-si-ms-value>' . esc_html( $summary ) . '</span>';
	echo '</button>';
}

/**
 * "All Colors" / "All Categories" row at the top of a dropdown: ticks or clears every option, and is ticked
 * while every option is. Not a filter box itself (no data-fw-si-facet), so it is never sent.
 *
 * @param string $label   Row text.
 * @param bool   $checked Every option is checked.
 * @param int    $count   Options in the dropdown (no row for fewer than two).
 */
function fw_si_product_facet_echo_all_option( string $label, bool $checked, int $count ): void {
	if ( $count < 2 || $label === '' ) {
		return;
	}
	echo '<li class="fw-si-serp-facets__option fw-si-serp-facets__option--all"><label>';
	echo '<input type="checkbox" data-fw-si-all-toggle' . ( $checked ? ' checked' : '' ) . ' />';
	echo '<span class="fw-si-serp-facets__option-label">' . esc_html( $label ) . '</span>';
	echo '</label></li>';
}

/**
 * Close a multi-select opened by fw_si_product_facet_echo_multiselect_open().
 */
function fw_si_product_facet_echo_multiselect_close(): void {
	echo '</div>';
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
/**
 * Pins the shopper set by checking a box under one category (fw_scoped=1). Null when the drawer has one shared list.
 *
 * @return array<string,int[]>|null Box key => category ids. An empty array means the split lists are showing and nothing is checked.
 */
function fw_si_product_facet_shopper_pins_from_request(): ?array {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public SERP filter markers.
	if ( ! isset( $_GET['fw_scoped'] ) ) {
		return null;
	}
	$raw  = isset( $_GET['fw_pin'] ) && is_scalar( $_GET['fw_pin'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['fw_pin'] ) ) : '';
	$pins = [];
	foreach ( explode( ',', $raw ) as $part ) {
		$part = trim( $part );
		$at   = strrpos( $part, '@' );
		if ( $part === '' || $at === false ) {
			continue;
		}
		$key = strtolower( substr( $part, 0, $at ) );
		$cid = (int) substr( $part, $at + 1 );
		if ( $cid <= 0 || ! preg_match( '/^(attr:[a-z0-9_]+|size_(?:apparel|footwear|hat)):[a-z0-9._-]+$/', $key ) ) {
			continue;
		}
		$pins[ $key ][] = $cid;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return $pins;
}

/**
 * Categories the split lists were drawn for.
 *
 * @return int[]
 */
function fw_si_product_facet_shopper_groups_from_request(): array {
	// Public SERP query arg (filter marker), not a privileged form action.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	if ( ! isset( $_GET['fw_grp'] ) || ! is_scalar( $_GET['fw_grp'] ) ) {
		return [];
	}
	$raw = sanitize_text_field( wp_unslash( (string) $_GET['fw_grp'] ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$ids = [];
	foreach ( explode( ',', $raw ) as $part ) {
		$id = (int) $part;
		if ( $id > 0 ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/**
 * Checked categories that are not an ancestor of another checked category.
 * Shoes stays when only Shoes is checked. Running and Casual stay, and Shoes drops, when both children are checked.
 *
 * @param int[] $selected   Checked category ids.
 * @param array $cat_parent Child id (string) => parent id.
 * @return int[]
 */
function fw_si_product_facet_leaf_ids( array $selected, array $cat_parent ): array {
	$selected = array_values( array_unique( array_filter( array_map( 'intval', $selected ) ) ) );
	$leaves   = [];
	foreach ( $selected as $id ) {
		$ancestor = false;
		foreach ( $selected as $other ) {
			if ( $other === $id ) {
				continue;
			}
			$p     = isset( $cat_parent[ (string) $other ] ) ? (int) $cat_parent[ (string) $other ] : 0;
			$guard = 0;
			while ( $p > 0 && $guard < 12 ) {
				if ( $p === $id ) {
					$ancestor = true;
					break;
				}
				$p = isset( $cat_parent[ (string) $p ] ) ? (int) $cat_parent[ (string) $p ] : 0;
				++$guard;
			}
			if ( $ancestor ) {
				break;
			}
		}
		if ( ! $ancestor ) {
			$leaves[] = $id;
		}
	}
	return $leaves;
}

/**
 * Whether this box is checked. A split list (a category id) follows the pin: Black under Hats is not Black under Shoes.
 *
 * @param int                  $cat      0 for a shared list.
 * @param string               $box_key  attr:pa_color:black or size_hat:m.
 * @param bool                 $selected The slug is in the shared selection.
 * @param array<string,mixed>  $pins     Box key => category ids.
 * @return bool
 */
function fw_si_product_facet_box_checked( int $cat, string $box_key, bool $selected, array $pins ): bool {
	if ( $cat <= 0 ) {
		return $selected;
	}
	if ( isset( $pins[ $box_key ] ) && is_array( $pins[ $box_key ] ) && $pins[ $box_key ] ) {
		return in_array( $cat, array_map( 'intval', $pins[ $box_key ] ), true );
	}
	return $selected;
}

/**
 * One row per shared filter, or one row per category when two or more categories offer that filter.
 * A category with none of them gets no row.
 *
 * @param array $groups     Drawer groups (kind, block, picked).
 * @param array $by_cat     Category id => attr/size counts.
 * @param int[] $leaves     Categories to draw a list for.
 * @param array $cat_labels Category id => name.
 * @return array
 */
function fw_si_product_facet_split_rows( array $groups, array $by_cat, array $leaves, array $cat_labels ): array {
	$offerers_for = static function ( array $entry ) use ( $by_cat, $leaves ): array {
		$have = [];
		foreach ( $leaves as $cid ) {
			$bucket = isset( $by_cat[ (string) $cid ] ) && is_array( $by_cat[ (string) $cid ] ) ? $by_cat[ (string) $cid ] : [];
			if ( $entry['kind'] === 'attr' ) {
				$tax    = (string) ( $entry['block']['tax'] ?? '' );
				$counts = isset( $bucket['attr'][ $tax ] ) && is_array( $bucket['attr'][ $tax ] ) ? $bucket['attr'][ $tax ] : [];
			} else {
				$fam    = (string) ( $entry['block']['family'] ?? '' );
				$counts = isset( $bucket['size'][ $fam ] ) && is_array( $bucket['size'][ $fam ] ) ? $bucket['size'][ $fam ] : [];
			}
			if ( $counts !== [] ) {
				$have[] = $cid;
			}
		}
		return $have;
	};
	$split = [];
	foreach ( $groups as $entry ) {
		$have = $offerers_for( $entry );
		if ( count( $have ) >= 2 ) {
			$key           = $entry['kind'] === 'attr'
				? 'a:' . (string) ( $entry['block']['tax'] ?? '' )
				: 's:' . (string) ( $entry['block']['family'] ?? '' );
			$split[ $key ] = $have;
		}
	}
	if ( $split === [] ) {
		$rows = [];
		foreach ( $groups as $entry ) {
			$entry['cat'] = 0;
			$rows[]       = $entry;
		}
		return $rows;
	}
	$per_cat = [];
	foreach ( $leaves as $cid ) {
		$per_cat[ $cid ] = [];
	}
	$place_under = static function ( array $entry, int $cid ) use ( $by_cat, &$per_cat ): void {
		$bucket = isset( $by_cat[ (string) $cid ] ) && is_array( $by_cat[ (string) $cid ] ) ? $by_cat[ (string) $cid ] : [];
		$counts = $entry['kind'] === 'attr'
			? (array) ( $bucket['attr'][ (string) ( $entry['block']['tax'] ?? '' ) ] ?? [] )
			: (array) ( $bucket['size'][ (string) ( $entry['block']['family'] ?? '' ) ] ?? [] );
		$opts = [];
		foreach ( (array) ( $entry['block']['options'] ?? [] ) as $opt ) {
			$slug = strtolower( (string) ( $opt['slug'] ?? '' ) );
			if ( $slug === '' || ! isset( $counts[ $slug ] ) ) {
				continue;
			}
			$opt['count'] = (int) $counts[ $slug ];
			$opts[]       = $opt;
		}
		// One option does not narrow the category, so the list is not shown.
		if ( count( $opts ) < 2 ) {
			return;
		}
		$copy                     = $entry;
		$copy['block']            = $entry['block'];
		$copy['block']['options'] = $opts;
		$copy['cat']              = $cid;
		$per_cat[ $cid ][]        = $copy;
	};
	$shared = [];
	foreach ( $groups as $entry ) {
		$key = $entry['kind'] === 'attr'
			? 'a:' . (string) ( $entry['block']['tax'] ?? '' )
			: 's:' . (string) ( $entry['block']['family'] ?? '' );
		$under = $split[ $key ] ?? $offerers_for( $entry );
		// One category has this list (hat sizes, shoe sizes): it sits with that category, not under both.
		if ( $under === [] ) {
			$entry['cat'] = 0;
			$shared[]     = $entry;
			continue;
		}
		foreach ( $under as $cid ) {
			$place_under( $entry, (int) $cid );
			if ( ! empty( $per_cat[ $cid ] ) ) {
				$last = count( $per_cat[ $cid ] ) - 1;
				$per_cat[ $cid ][ $last ]['cat_label'] = (string) ( $cat_labels[ $cid ] ?? '' );
			}
		}
	}
	$rows = [];
	foreach ( $leaves as $cid ) {
		if ( empty( $per_cat[ $cid ] ) ) {
			continue;
		}
		$rows[] = [
			'kind'  => 'heading',
			'cat'   => $cid,
			'label' => (string) ( $cat_labels[ $cid ] ?? '' ),
		];
		foreach ( $per_cat[ $cid ] as $row ) {
			$rows[] = $row;
		}
	}
	foreach ( $shared as $row ) {
		$rows[] = $row;
	}
	return $rows;
}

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

	// Clear all filters keeps only the words that were not filters ("waterproof"); fw_f stops them being re-checked.
	$leftover   = isset( $catalog['client_index']['leftover'] ) ? (string) $catalog['client_index']['leftover'] : $search_query;
	$clear_args = [
		's'    => $leftover,
		'view' => $view,
		'fw_f' => '1',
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
	$selected_cats_for_order = ! empty( $sel['cats'] ) && is_array( $sel['cats'] )
		? array_map( 'intval', $sel['cats'] )
		: [];
	$cat_options = fw_si_product_facet_order_category_options( $cat_options, $selected_cats_for_order );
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
	$show_secondary = ( $price || $attr_blocks !== [] || $size_groups !== [] );

	// Same order in every category: sizes, then colors, then brands, then the rest. Up to 20; the first 8
	// shared lists show and the rest sit under More filters, unless one is checked.
	$size_entries = [];
	$color_groups = [];
	$brand_groups = [];
	$later_attrs  = [];
	foreach ( $size_groups as $block ) {
		$size_entries[] = [ 'kind' => 'size', 'block' => $block, 'picked' => ! empty( $sel[ 'size_' . (string) ( $block['family'] ?? '' ) ] ) ];
	}
	foreach ( $attr_blocks as $block ) {
		$tax   = (string) ( $block['tax'] ?? '' );
		$entry = [ 'kind' => 'attr', 'block' => $block, 'picked' => ! empty( $sel['attrs'][ $tax ] ) ];
		if ( in_array( $tax, [ 'pa_color', 'pa_colour' ], true ) ) {
			$color_groups[] = $entry;
		} elseif ( fw_si_product_facet_tax_is_brand( $tax ) ) {
			$brand_groups[] = $entry;
		} else {
			$later_attrs[] = $entry;
		}
	}
	$ordered_groups = array_slice( array_merge( $size_entries, $color_groups, $brand_groups, $later_attrs ), 0, 20 );
	$cat_labels     = [];
	foreach ( $cat_options as $opt ) {
		$oid = (int) ( $opt['id'] ?? 0 );
		if ( $oid > 0 ) {
			$cat_labels[ $oid ] = (string) ( $opt['label'] ?? '' );
		}
	}
	$cat_parent = isset( $catalog['client_index']['cat_parent'] ) && is_array( $catalog['client_index']['cat_parent'] )
		? $catalog['client_index']['cat_parent']
		: [];
	$by_cat     = isset( $catalog['client_index']['by_cat'] ) && is_array( $catalog['client_index']['by_cat'] )
		? $catalog['client_index']['by_cat']
		: [];
	$facet_pins = isset( $catalog['client_index']['pins'] ) && is_array( $catalog['client_index']['pins'] )
		? $catalog['client_index']['pins']
		: [];
	$leaves     = count( $selected_cats ) >= 2 ? fw_si_product_facet_leaf_ids( $selected_cats, $cat_parent ) : [];
	$render_rows = fw_si_product_facet_split_rows( $ordered_groups, $by_cat, $leaves, $cat_labels );
	$groups_first = 8;
	$more_count   = 0;
	$shared_i     = 0;
	foreach ( $render_rows as $ri => $entry ) {
		if ( ( $entry['kind'] ?? '' ) === 'heading' || (int) ( $entry['cat'] ?? 0 ) > 0 ) {
			continue;
		}
		if ( $shared_i >= $groups_first && empty( $entry['picked'] ) ) {
			$render_rows[ $ri ]['more'] = true;
			++$more_count;
		}
		++$shared_i;
	}
	// The tighter layout (the name inside the dropdown) is added in the browser, and only when the open
	// sections still do not fit. A count of dropdowns is not the trigger.
	$compact = false;

	// Product facts from the search service, so the browser recounts with the same rule.
	$client_index = isset( $catalog['client_index'] ) && is_array( $catalog['client_index'] )
		? $catalog['client_index']
		: [ 'products' => [], 'attr_labels' => [], 'i18n' => [] ];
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
	// Buttons count separately: the Category button counts categories, the Filter button everything else.
	$cat_n    = ( $cat_options !== [] && count( $selected_cats ) === count( $cat_options ) )
		? count( $cat_options )
		: count( fw_si_product_facet_effective_cats( $selected_cats, $cat_options ) );
	// A group with every option checked is one filter ("All Colors").
	$group_n  = static function ( array $picked, array $block ): int {
		$n_opts = count( (array) ( $block['options'] ?? [] ) );
		return ( $n_opts > 1 && count( $picked ) >= $n_opts ) ? 1 : count( $picked );
	};
	$filter_n = 0;
	foreach ( $attr_blocks as $block ) {
		$filter_n += $group_n( (array) ( $sel['attrs'][ (string) ( $block['tax'] ?? '' ) ] ?? [] ), $block );
	}
	foreach ( $size_groups as $block ) {
		$filter_n += $group_n( (array) ( $sel[ 'size_' . (string) ( $block['family'] ?? '' ) ] ?? [] ), $block );
	}
	if ( ( isset( $sel['min'] ) && $sel['min'] !== null ) || ( isset( $sel['max'] ) && $sel['max'] !== null ) ) {
		$filter_n++;
	}
	$filter_icon = '<svg class="fw-si-serp-filter-btn__icon" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"><path d="M2 3.5h12M4 8h8M6 12.5h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
	$filter_svg_allowed = [
		'svg'  => [ 'class' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'aria-hidden' => true, 'xmlns' => true ],
		'path' => [ 'd' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true ],
	];
	?>
	<?php if ( $cat_options !== [] ) : ?>
	<span class="fw-si-serp-chips__group" data-fw-si-chips-cats>
		<button
			type="button"
			class="fw-si-serp-filter-btn fw-si-serp-cat-btn"
			aria-haspopup="dialog"
			aria-controls="fw-si-serp-facets-drawer"
			data-fw-si-cat-open
		>
			<?php echo wp_kses( $filter_icon, $filter_svg_allowed ); ?>
			<span class="fw-si-serp-filter-btn__count"<?php echo $cat_n > 1 ? '' : ' hidden'; ?>><?php echo esc_html( (string) $cat_n ); ?></span>
			<span class="fw-si-serp-filter-btn__label"><?php echo esc_html( $cat_n > 1 ? __( 'Categories:', 'searchus' ) : ( $cat_n === 1 ? __( 'Category:', 'searchus' ) : __( 'Category', 'searchus' ) ) ); ?></span>
		</button>
	</span>
	<?php endif; ?>
	<span class="fw-si-serp-chips__group" data-fw-si-chips-filters>
		<button
			type="button"
			class="fw-si-serp-filter-btn"
			id="fw-si-serp-filter-open"
			aria-haspopup="dialog"
			aria-controls="fw-si-serp-facets-drawer"
			data-fw-si-facets-open
		>
			<?php echo wp_kses( $filter_icon, $filter_svg_allowed ); ?>
			<span class="fw-si-serp-filter-btn__count"<?php echo $filter_n > 1 ? '' : ' hidden'; ?>><?php echo esc_html( (string) $filter_n ); ?></span>
			<span class="fw-si-serp-filter-btn__label"><?php echo esc_html( $filter_n > 1 ? __( 'Filters:', 'searchus' ) : ( $filter_n === 1 ? __( 'Filter:', 'searchus' ) : __( 'Filter', 'searchus' ) ) ); ?></span>
		</button>
	</span>

	<?php
	$query_no_price = function_exists( 'fw_si_product_facet_query_without_price' )
		? fw_si_product_facet_query_without_price( $search_query )
		: null;
	?>
	<div
		class="fw-si-serp-facets"
		data-fw-si-facets
		<?php if ( $query_no_price !== null ) : ?>
		data-fw-si-query-no-price="<?php echo esc_attr( $query_no_price ); ?>"
		<?php endif; ?>
		hidden
	>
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
				<div class="fw-si-serp-facets__heading">
					<h2 class="fw-si-serp-facets__title" id="fw-si-serp-facets-title"><?php esc_html_e( 'Refine Search', 'searchus' ); ?></h2>
					<p class="fw-si-serp-facets__count" data-fw-si-facets-count aria-live="polite" hidden></p>
				</div>
				<button type="button" class="fw-si-serp-facets__close" data-fw-si-facets-close aria-label="<?php esc_attr_e( 'Close filters', 'searchus' ); ?>">
					<span aria-hidden="true">×</span>
				</button>
			</div>

			<form class="fw-si-serp-facets__form<?php echo $compact ? ' fw-si-serp-facets--compact' : ''; ?>" method="get" action="<?php echo esc_url( $form_action ); ?>" autocomplete="off" data-fw-si-facets-form>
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
					<h3 class="fw-si-serp-facets__section" data-fw-si-cat-section><?php esc_html_e( 'Category', 'searchus' ); ?></h3>
					<fieldset class="fw-si-serp-facets__group" data-fw-si-cat-group>
						<legend class="screen-reader-text"><?php echo esc_html( (string) ( $catalog['categories']['label'] ?? __( 'Category', 'searchus' ) ) ); ?></legend>
						<?php // Applied category shows as one chip; × clears it and shows the dropdown. Filled in by the browser. ?>
						<div class="fw-si-chip fw-si-cat-chip" data-fw-si-cat-chip hidden>
							<button type="button" class="fw-si-chip__name" data-fw-si-cat-chip-edit></button>
							<button type="button" class="fw-si-chip__x" data-fw-si-cat-chip-clear aria-label="<?php esc_attr_e( 'Remove category', 'searchus' ); ?>">×</button>
						</div>
						<?php
						$cat_summary = [];
						foreach ( $cat_options as $opt ) {
							$oid = (int) ( $opt['id'] ?? 0 );
							if ( $oid > 0 && in_array( $oid, $selected_cats, true ) ) {
								$cat_summary[] = (string) ( $opt['label'] ?? '' );
							}
						}
						$cat_summary = array_filter( $cat_summary );
						fw_si_product_facet_echo_multiselect_open( $cat_summary );
						?>
						<ul class="fw-si-serp-facets__options">
							<?php fw_si_product_facet_echo_all_option( __( 'All Categories', 'searchus' ), count( $selected_cats ) >= count( $cat_options ), count( $cat_options ) ); ?>
							<?php foreach ( $cat_options as $opt ) :
								$oid   = (int) ( $opt['id'] ?? 0 );
								$olab  = (string) ( $opt['label'] ?? '' );
								$ocnt  = (int) ( $opt['count'] ?? 0 );
								$depth = (int) ( $opt['depth'] ?? 0 );
								if ( $oid <= 0 || $olab === '' ) {
									continue;
								}
								$checked = in_array( $oid, $selected_cats, true );
								$input_id = 'fw-si-fcat-' . $oid;
								?>
								<li class="fw-si-serp-facets__option<?php echo $ocnt < 1 ? ' is-zero' : ''; ?>" style="padding-left:<?php echo esc_attr( (string) ( $depth * 0.85 ) ); ?>rem">
									<label for="<?php echo esc_attr( $input_id ); ?>">
										<input
											type="checkbox"
											data-fw-si-facet="cat"
											id="<?php echo esc_attr( $input_id ); ?>"
											value="<?php echo esc_attr( (string) $oid ); ?>"
											<?php checked( $checked ); ?>
										/>
										<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
										<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
									</label>
								</li>
							<?php endforeach; ?>
							</ul>
						<?php fw_si_product_facet_echo_multiselect_close(); ?>
						</fieldset>
					<?php endif; ?>

					<?php /* Secondary facets: PHP SSR when cats already in URL; JS rebuilds on category click. */ ?>
					<div class="fw-si-serp-facets__secondary" data-fw-si-facets-secondary>
					<?php if ( $show_secondary ) : ?>
					<h3 class="fw-si-serp-facets__section"><?php esc_html_e( 'Filters', 'searchus' ); ?></h3>
					<?php endif; ?>
					<?php if ( $show_secondary && $price ) : ?>
					<fieldset class="fw-si-serp-facets__group fw-si-serp-facets__group--price">
						<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( (string) $price['label'] ); ?></legend>
						<?php
						// The store's currency symbol sits inside each box ("$0", "0 €"), before or after per its price format.
						$cur_sample = html_entity_decode( fw_si_product_facet_format_money( 1.0 ), ENT_QUOTES, 'UTF-8' );
						$cur_pre    = '';
						$cur_post   = '';
						if ( preg_match( '/^(\D*?)\s*1(?:\D?0+)?\s*(\D*)$/u', $cur_sample, $cur_m ) ) {
							$cur_pre  = trim( $cur_m[1] );
							$cur_post = trim( $cur_m[2] );
						}
						$cur_class = $cur_pre !== '' ? ' has-cur-pre' : ( $cur_post !== '' ? ' has-cur-post' : '' );
						// Two-handle slider over the starting set's prices; the boxes below stay in step for exact amounts.
						$slider_lo = (int) floor( $pool_min > 0 ? min( $pool_min, $input_floor ) : $input_floor );
						$slider_hi = (int) ceil( max( $pool_max, $slider_lo + 1 ) );
						?>
						<div class="fw-si-price-slider" data-fw-si-price-slider>
							<div class="fw-si-price-slider__track" aria-hidden="true"><div class="fw-si-price-slider__fill" data-fw-si-price-fill></div></div>
							<input type="range" class="fw-si-price-slider__range" data-fw-si-range-min min="<?php echo esc_attr( (string) $slider_lo ); ?>" max="<?php echo esc_attr( (string) $slider_hi ); ?>" step="1" value="<?php echo esc_attr( (string) (int) round( max( $slider_lo, min( $slider_hi, $sel_min ) ) ) ); ?>" aria-label="<?php esc_attr_e( 'Minimum price', 'searchus' ); ?>" />
							<input type="range" class="fw-si-price-slider__range" data-fw-si-range-max min="<?php echo esc_attr( (string) $slider_lo ); ?>" max="<?php echo esc_attr( (string) $slider_hi ); ?>" step="1" value="<?php echo esc_attr( (string) (int) round( max( $slider_lo, min( $slider_hi, $sel_max ) ) ) ); ?>" aria-label="<?php esc_attr_e( 'Maximum price', 'searchus' ); ?>" />
						</div>
						<div class="fw-si-serp-facets__price-inputs">
							<label class="fw-si-serp-facets__price-field<?php echo esc_attr( $cur_class ); ?>">
								<span class="screen-reader-text"><?php esc_html_e( 'Minimum price', 'searchus' ); ?></span>
								<?php if ( $cur_pre !== '' || $cur_post !== '' ) : ?><span class="fw-si-serp-facets__price-cur" aria-hidden="true"><?php echo esc_html( $cur_pre !== '' ? $cur_pre : $cur_post ); ?></span><?php endif; ?>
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
							<label class="fw-si-serp-facets__price-field<?php echo esc_attr( $cur_class ); ?>">
								<span class="screen-reader-text"><?php esc_html_e( 'Maximum price', 'searchus' ); ?></span>
								<?php if ( $cur_pre !== '' || $cur_post !== '' ) : ?><span class="fw-si-serp-facets__price-cur" aria-hidden="true"><?php echo esc_html( $cur_pre !== '' ? $cur_pre : $cur_post ); ?></span><?php endif; ?>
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
					</fieldset>
					<?php endif; ?>

					<?php
					if ( $show_secondary ) :
					$cat_wrap = false;
					foreach ( $render_rows as $entry ) :
						$row_cat = (int) ( $entry['cat'] ?? 0 );
						if ( ( $entry['kind'] ?? '' ) === 'heading' ) :
							$heading = (string) ( $entry['label'] ?? '' );
							if ( $heading === '' ) {
								continue;
							}
							if ( $cat_wrap ) {
								echo '</div></div>';
							}
							$cat_wrap = true;
							?>
							<div class="fw-si-serp-facets__cat" data-fw-si-cat-block>
							<h3 class="fw-si-serp-facets__section fw-si-serp-facets__section--cat" data-fw-si-cat-heading="<?php echo esc_attr( (string) $row_cat ); ?>">
								<button type="button" class="fw-si-serp-facets__cat-toggle" data-fw-si-cat-toggle aria-expanded="true"><?php echo esc_html( $heading ); ?></button>
								<span class="fw-si-serp-facets__cat-summary" data-fw-si-cat-summary></span>
							</h3>
							<div data-fw-si-cat-body>
							<?php
							continue;
						endif;
						if ( $row_cat === 0 && $cat_wrap ) {
							echo '</div></div>';
							$cat_wrap = false;
						}
						$block    = $entry['block'];
						$pin_cat  = (int) ( $entry['cat'] ?? 0 );
						$pin_name = (string) ( $entry['cat_label'] ?? '' );
						$is_more  = ! empty( $entry['more'] );
						if ( $entry['kind'] === 'attr' ) :
						$tax   = sanitize_key( (string) ( $block['tax'] ?? '' ) );
						$label = (string) ( $block['label'] ?? '' );
						if ( $pin_cat > 0 && $pin_name !== '' && $label !== '' ) {
							$label = fw_si_product_facet_scoped_label( $pin_name, 'attr', $label );
						}
						$opts  = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
						if ( $tax === '' || count( $opts ) < 2 ) {
							continue;
						}
						$selected_slugs = isset( $sel['attrs'][ $tax ] ) && is_array( $sel['attrs'][ $tax ] )
							? $sel['attrs'][ $tax ]
							: [];
						$opts = fw_si_product_facet_promote_matched_options( $opts, $selected_slugs );
						$attr_on = [];
						foreach ( $opts as $opt ) {
							$slug = (string) ( $opt['slug'] ?? '' );
							$on   = $slug !== '' && fw_si_product_facet_box_checked(
								$pin_cat,
								'attr:' . $tax . ':' . strtolower( $slug ),
								fw_si_product_facet_slug_is_selected( $slug, $selected_slugs ),
								$facet_pins
							);
							if ( $on ) {
								$attr_on[ $slug ] = (string) ( $opt['label'] ?? $slug );
							}
						}
						$attr_summary = array_values( $attr_on );
						// No name= on checkboxes — Apply navigates with CSV query args (reliable rehydrate).
						?>
						<fieldset class="fw-si-serp-facets__group" data-fw-si-all="<?php echo esc_attr( fw_si_product_facet_all_label( $label ) ); ?>" data-fw-si-noun="<?php echo esc_attr( fw_si_product_facet_group_noun( $label ) ); ?>"<?php echo $is_more ? ' data-fw-si-more hidden' : ''; ?>>
							<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( $label ); ?></legend>
							<?php fw_si_product_facet_echo_multiselect_open( $attr_summary, $label ); ?>
							<ul class="fw-si-serp-facets__options">
								<?php fw_si_product_facet_echo_all_option( fw_si_product_facet_all_label( $label ), count( $opts ) > 1 && count( $attr_summary ) >= count( $opts ), count( $opts ) ); ?>
								<?php foreach ( $opts as $opt ) :
									$slug = (string) ( $opt['slug'] ?? '' );
									$olab = (string) ( $opt['label'] ?? $slug );
									$ocnt = (int) ( $opt['count'] ?? 0 );
									if ( $slug === '' ) {
										continue;
									}
									$checked  = isset( $attr_on[ $slug ] );
									$input_id = 'fw-si-fa-' . $tax . '-' . sanitize_html_class( $slug ) . ( $pin_cat > 0 ? '-c' . $pin_cat : '' );
									?>
									<li class="fw-si-serp-facets__option<?php echo $ocnt < 1 ? ' is-zero' : ''; ?>">
										<label for="<?php echo esc_attr( $input_id ); ?>">
											<input
												type="checkbox"
												data-fw-si-facet="attr"
												data-fw-si-attr-tax="<?php echo esc_attr( $tax ); ?>"
												<?php echo $pin_cat > 0 ? 'data-fw-si-pin-cat="' . esc_attr( (string) $pin_cat ) . '"' : ''; ?>
												id="<?php echo esc_attr( $input_id ); ?>"
												value="<?php echo esc_attr( $slug ); ?>"
												<?php checked( $checked ); ?>
											/>
											<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
											<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php fw_si_product_facet_echo_multiselect_close(); ?>
						</fieldset>
					<?php
						else :
						$family = sanitize_key( (string) ( $block['family'] ?? '' ) );
						$label  = (string) ( $block['label'] ?? '' );
						$opts   = isset( $block['options'] ) && is_array( $block['options'] ) ? $block['options'] : [];
						if ( ! in_array( $family, [ 'apparel', 'footwear', 'hat' ], true ) || count( $opts ) < 2 ) {
							continue;
						}
						$sel_key = 'size_apparel';
						if ( $family === 'footwear' ) {
							$sel_key = 'size_footwear';
						} elseif ( $family === 'hat' ) {
							$sel_key = 'size_hat';
						}
						$selected_slugs = isset( $sel[ $sel_key ] ) && is_array( $sel[ $sel_key ] ) ? $sel[ $sel_key ] : [];
						$size_on = [];
						foreach ( $opts as $opt ) {
							$slug = (string) ( $opt['slug'] ?? '' );
							$on   = $slug !== '' && fw_si_product_facet_box_checked(
								$pin_cat,
								'size_' . $family . ':' . strtolower( $slug ),
								fw_si_product_facet_slug_is_selected( $slug, $selected_slugs ),
								$facet_pins
							);
							if ( $on ) {
								$size_on[ $slug ] = (string) ( $opt['label'] ?? $slug );
							}
						}
						$size_summary = array_values( $size_on );
						$fallback_label = __( 'Clothing size', 'searchus' );
						if ( $family === 'footwear' ) {
							$fallback_label = __( 'Shoe size', 'searchus' );
						} elseif ( $family === 'hat' ) {
							$fallback_label = __( 'Hat Sizes', 'searchus' );
						}
						// One size group reads "All Sizes"; with shoes and clothing both listed, name which sizes.
						// The collapsed chip always names which sizes ("Multiple Shoe Sizes"); the "All" row stays
						// "All Sizes" when this is the only size group on the page.
						$size_noun = __( 'Clothing Sizes', 'searchus' );
						if ( $family === 'footwear' ) {
							$size_noun = __( 'Shoe Sizes', 'searchus' );
						} elseif ( $family === 'hat' ) {
							$size_noun = __( 'Hat Sizes', 'searchus' );
						}
						$all_sizes = __( 'All Sizes', 'searchus' );
						if ( count( $size_groups ) > 1 ) {
							$all_sizes = $family === 'footwear' ? __( 'All Shoe Sizes', 'searchus' ) : ( $family === 'hat' ? __( 'All Hat Sizes', 'searchus' ) : __( 'All Clothing Sizes', 'searchus' ) );
						}
						if ( $pin_cat > 0 && $pin_name !== '' ) {
							$label     = fw_si_product_facet_scoped_label( $pin_name, 'size', '' );
							$size_noun = $label;
							/* translators: %s: size list, e.g. Shoe Sizes */
							$all_sizes = sprintf( __( 'All %s', 'searchus' ), $label );
						}
						?>
						<fieldset class="fw-si-serp-facets__group" data-fw-si-all="<?php echo esc_attr( $all_sizes ); ?>" data-fw-si-noun="<?php echo esc_attr( $size_noun ); ?>"<?php echo $is_more ? ' data-fw-si-more hidden' : ''; ?>>
							<legend class="fw-si-serp-facets__group-title"><?php echo esc_html( $label !== '' ? $label : $fallback_label ); ?></legend>
							<?php fw_si_product_facet_echo_multiselect_open( $size_summary, $label !== '' ? $label : $fallback_label ); ?>
							<ul class="fw-si-serp-facets__options">
								<?php fw_si_product_facet_echo_all_option( $all_sizes, count( $opts ) > 1 && count( $size_summary ) >= count( $opts ), count( $opts ) ); ?>
								<?php foreach ( $opts as $opt ) :
									$slug = (string) ( $opt['slug'] ?? '' );
									$olab = (string) ( $opt['label'] ?? $slug );
									$ocnt = (int) ( $opt['count'] ?? 0 );
									if ( $slug === '' ) {
										continue;
									}
									$checked  = isset( $size_on[ $slug ] );
									$input_id = 'fw-si-fsz-' . $family . '-' . sanitize_html_class( $slug ) . ( $pin_cat > 0 ? '-c' . $pin_cat : '' );
									?>
									<li class="fw-si-serp-facets__option<?php echo $ocnt < 1 ? ' is-zero' : ''; ?>">
										<label for="<?php echo esc_attr( $input_id ); ?>">
											<input
												type="checkbox"
												data-fw-si-facet="size"
												data-fw-si-size-family="<?php echo esc_attr( $family ); ?>"
												<?php echo $pin_cat > 0 ? 'data-fw-si-pin-cat="' . esc_attr( (string) $pin_cat ) . '"' : ''; ?>
												id="<?php echo esc_attr( $input_id ); ?>"
												value="<?php echo esc_attr( $slug ); ?>"
												<?php checked( $checked ); ?>
											/>
											<span class="fw-si-serp-facets__option-label"><?php echo esc_html( $olab ); ?></span>
											<span class="fw-si-serp-facets__option-count"><?php echo esc_html( (string) $ocnt ); ?></span>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php fw_si_product_facet_echo_multiselect_close(); ?>
						</fieldset>
					<?php
						endif;
					endforeach;
					if ( $cat_wrap ) {
						echo '</div></div>';
					}
					if ( $more_count > 0 ) :
						?>
						<button type="button" class="fw-si-serp-facets__more" data-fw-si-more-toggle aria-expanded="false"
							data-more="<?php /* translators: %d: number of filter groups not shown */ echo esc_attr( sprintf( __( 'More filters (%d)', 'searchus' ), $more_count ) ); ?>"
							data-less="<?php esc_attr_e( 'Fewer filters', 'searchus' ); ?>"><?php /* translators: %d: number of filter groups not shown */ echo esc_html( sprintf( __( 'More filters (%d)', 'searchus' ), $more_count ) ); ?></button>
						<?php
					endif;
					endif;
					?>
					</div>

					<script type="application/json" data-fw-si-facets-payload><?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON payload for JS; encode handles unicode.
						echo wp_json_encode( $client_payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
					?></script>
				</div>

				<div class="fw-si-serp-facets__footer">
					<a class="fw-si-serp-facets__clear" href="<?php echo esc_url( $clear_url ); ?>" role="button" data-fw-si-facets-clear>
						<?php esc_html_e( 'Clear filters', 'searchus' ); ?>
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
