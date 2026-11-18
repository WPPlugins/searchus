<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Admin Suggest helpers for two *separate* systems:
 * - Intent synonyms → engine language_synonyms (shopper language; not product catalog structure)
 * - Variant option aliases → engine catalog_variants (Woo option labels; Ecommerce only)
 *
 * Neither system is commerce score “catalog rules” (type_tokens / modifiers at index time).
 * Calls POST /v1/ai/suggest-config when licensed; else local draft. Additive only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Free-plan monthly assist budget (UTC calendar month). Paid plans are unlimited. */
const FW_SI_AI_ASSIST_FREE_MONTHLY_CAP = 5;

/** @deprecated Use FW_SI_AI_ASSIST_FREE_MONTHLY_CAP; kept for older includes / greps. */
const FW_SI_AI_ASSIST_MONTHLY_CAP = FW_SI_AI_ASSIST_FREE_MONTHLY_CAP;

/**
 * Paid plans (Growth/Pro/Enterprise/Custom) have no assist quota.
 * Free and unlicensed sites share the free monthly cap. Same UI either way.
 */
function fw_si_ai_assist_is_unlimited(): bool {
	if ( function_exists( 'fw_si_tier' ) && fw_si_tier() === 'paid' ) {
		return true;
	}
	// Fallback if tier helper missing: non-Free plan label from activation.
	if ( function_exists( 'fw_si_plan' ) && strtolower( (string) fw_si_plan() ) !== 'free' ) {
		return true;
	}
	return false;
}

/**
 * Effective monthly cap. 0 = unlimited.
 */
function fw_si_ai_assist_monthly_cap(): int {
	if ( fw_si_ai_assist_is_unlimited() ) {
		return 0;
	}
	return (int) FW_SI_AI_ASSIST_FREE_MONTHLY_CAP;
}

/**
 * @return array{ym:string,count:int}
 */
function fw_si_ai_assist_usage_state(): array {
	$ym    = gmdate( 'Y-m' );
	$raw   = get_option( 'fw_si_ai_assist_usage', [] );
	if ( ! is_array( $raw ) ) {
		$raw = [];
	}
	$state_ym = isset( $raw['ym'] ) ? (string) $raw['ym'] : '';
	$count    = isset( $raw['count'] ) ? (int) $raw['count'] : 0;
	if ( $state_ym !== $ym ) {
		return [ 'ym' => $ym, 'count' => 0 ];
	}
	return [ 'ym' => $ym, 'count' => max( 0, $count ) ];
}

/**
 * @return int Assists remaining this calendar month (UTC). PHP_INT_MAX when unlimited.
 */
function fw_si_ai_assist_remaining(): int {
	if ( fw_si_ai_assist_is_unlimited() ) {
		return PHP_INT_MAX;
	}
	$state = fw_si_ai_assist_usage_state();
	$cap   = fw_si_ai_assist_monthly_cap();
	return max( 0, $cap - (int) $state['count'] );
}

/**
 * Record one assist (free plan only). Paid plans are not metered here.
 */
function fw_si_ai_assist_increment_usage(): void {
	if ( fw_si_ai_assist_is_unlimited() ) {
		return;
	}
	$state = fw_si_ai_assist_usage_state();
	$state['count'] = (int) $state['count'] + 1;
	update_option( 'fw_si_ai_assist_usage', $state, false );
}

/**
 * Known spoken phrases for retail option slugs found in the catalog.
 *
 * @return array<string, list<string>>
 */
function fw_si_ai_retail_phrase_pack(): array {
	return [
		'3xl'  => [ 'xxxl', 'xxxlarge', '3 x large' ],
		'2xl'  => [
			'xxl', 'xx-large', 'xxlarge', 'xx large', 'extra extra large',
			'extra-extra-large', 'double extra large', '2 x large', '2x large', '2 xl', '2-xl',
		],
		'xl'   => [ 'x-large', 'xlarge', 'x large', 'extra large', 'extra-large' ],
		'l'    => [ 'large' ],
		'm'    => [ 'medium' ],
		's'    => [ 'small' ],
		'xs'   => [ 'extra small', 'extra-small' ],
		'xxs'  => [ 'xx small', 'xx-small' ],
		'gray' => [ 'grey' ],
		'grey' => [ 'gray' ],
	];
}

/**
 * Decode HTML entities and normalize for phrase matching.
 *
 * @param string $text Raw.
 * @return string
 */
function fw_si_ai_normalize_phrase( string $text ): string {
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = strtolower( trim( $text ) );
	// Normalize common “and” forms after entity decode.
	$text = str_replace( [ '&', '+' ], ' and ', $text );
	$text = str_replace( [ '-', '_' ], ' ', $text );
	$text = preg_replace( '/\s+/', ' ', $text );
	return is_string( $text ) ? trim( $text ) : '';
}

/**
 * Product-type singular ↔ plural pairs (intent synonyms only; not size/color).
 *
 * @return array<string, string> singular => plural
 */
function fw_si_ai_product_type_pairs(): array {
	return [
		'shoe'     => 'shoes',
		'boot'     => 'boots',
		'sneaker'  => 'sneakers',
		'sandal'   => 'sandals',
		'hoodie'   => 'hoodies',
		'jacket'   => 'jackets',
		'coat'     => 'coats',
		'pant'     => 'pants',
		'short'    => 'shorts',
		'shirt'    => 'shirts',
		'tshirt'   => 'tshirts',
		'tee'      => 'tees',
		'hat'      => 'hats',
		'cap'      => 'caps',
		'backpack' => 'backpacks',
		'bag'      => 'bags',
		'dress'    => 'dresses',
		'sock'     => 'socks',
		'sweater'  => 'sweaters',
		'sweatshirt' => 'sweatshirts',
		'polo'     => 'polos',
		'jean'     => 'jeans',
		'watch'    => 'watches',
		'belt'     => 'belts',
		'sunglass' => 'sunglasses',
		'glove'    => 'gloves',
		'scarf'    => 'scarves',
	];
}

/**
 * Alternate shopper language for Intent synonyms (not variant option aliases).
 * Stemmer gaps (hoodie/hoody) AND true cross-type language (shoe/sneaker/trainer).
 * Skip forms here when the stemmer already unifies them (handled at suggest time).
 *
 * @return array<string, list<string>>
 */
function fw_si_ai_product_spelling_variants(): array {
	return [
		// Footwear: shoppers say sneakers; catalogs usually say shoes.
		'shoe'     => [ 'sneaker', 'sneakers', 'trainer', 'trainers', 'footwear' ],
		'sneaker'  => [ 'shoe', 'shoes', 'trainer', 'trainers', 'footwear' ],
		'trainer'  => [ 'shoe', 'shoes', 'sneaker', 'sneakers', 'footwear' ],
		'trainers' => [ 'shoe', 'shoes', 'sneaker', 'sneakers', 'footwear' ],
		// Stemmer gap + spelling
		'hoodie'   => [ 'hoody' ],
		'hoody'    => [ 'hoodie', 'hoodies' ],
		'pant'     => [ 'trousers', 'trouser' ],
		'trouser'  => [ 'pant', 'pants' ],
		'hat'      => [ 'cap' ],
		'cap'      => [ 'hat' ],
		'tshirt'   => [ 'tee', 't shirt', 't-shirt' ],
		'tee'      => [ 'tshirt', 't shirt', 't-shirt' ],
	];
}

/**
 * Shopper-intent modifiers OK as multi-word type phrases from categories (Running Shoes).
 *
 * @return list<string>
 */
function fw_si_ai_intent_modifiers(): array {
	return [
		'running', 'hiking', 'walking', 'trail', 'casual', 'athletic', 'sports',
		'kids', 'mens', 'men', 'womens', 'women', 'boys', 'girls',
		'winter', 'summer', 'outdoor', 'indoor', 'work', 'safety',
	];
}

/**
 * Merch-line / SEO fluff from titles — never Intent synonyms of product type.
 *
 * @return list<string>
 */
function fw_si_ai_style_junk_tokens(): array {
	return [
		'classic', 'premium', 'performance', 'lightweight', 'comfort', 'essential',
		'everyday', 'metro', 'utility', 'active', 'sport', 'forge', 'velocity',
		'pulse', 'ridge', 'peak', 'core', 'flex', 'cloud', 'summit', 'drift',
		'urban', 'loom', 'apex', 'motion', 'northstar', 'redline', 'trailforge',
		'everfield', 'harbor', 'pine', 'canyon', 'works',
	];
}

/**
 * True when an attribute option is size/color-like (belongs in variant aliases, not intent synonyms).
 *
 * @param array<string,mixed> $row Option row.
 */
function fw_si_ai_attr_row_is_variant_only( array $row ): bool {
	$attr = strtolower( (string) ( $row['attr'] ?? '' ) );
	if ( $attr !== '' ) {
		if ( strpos( $attr, 'size' ) !== false || strpos( $attr, 'color' ) !== false || strpos( $attr, 'colour' ) !== false ) {
			return true;
		}
	}
	$slug  = strtolower( trim( (string) ( $row['slug'] ?? '' ) ) );
	$label = fw_si_ai_normalize_phrase( (string) ( $row['label'] ?? '' ) );
	$pack  = fw_si_ai_retail_phrase_pack();
	if ( isset( $pack[ $slug ] ) || preg_match( '/^[0-9]+(?:\.(?:0|5))?$/', $slug ) ) {
		return true;
	}
	// Short clothing-size tokens.
	if ( in_array( $slug, [ 'xxs', 'xs', 's', 'm', 'l', 'xl', '2xl', '3xl', 'xxl', 'xxxl' ], true ) ) {
		return true;
	}
	// Color word alone.
	$colors = [ 'red', 'blue', 'black', 'white', 'tan', 'navy', 'olive', 'gray', 'grey', 'green', 'yellow', 'orange', 'purple', 'pink', 'brown', 'beige' ];
	if ( in_array( $slug, $colors, true ) || in_array( $label, $colors, true ) ) {
		return true;
	}
	return false;
}

/**
 * Drop synonym groups with no phrases (noise).
 *
 * @param array<string, list<string>> $map Map.
 * @return array<string, list<string>>
 */
function fw_si_ai_prune_empty_groups( array $map ): array {
	$out = [];
	foreach ( $map as $k => $phrases ) {
		$phrases = array_values( array_filter( (array) $phrases, static function ( $p ) {
			return is_string( $p ) && fw_si_ai_normalize_phrase( $p ) !== '';
		} ) );
		if ( $phrases === [] ) {
			continue;
		}
		$out[ $k ] = $phrases;
	}
	return $out;
}

/**
 * True when tokenizer already maps A and B onto overlapping stems (no synonym needed).
 * e.g. shoe ↔ shoes; not hoodie ↔ hoodies (→ hoodie vs hoody).
 */
function fw_si_ai_language_stems_overlap( string $a, string $b ): bool {
	$a = strtolower( trim( $a ) );
	$b = strtolower( trim( $b ) );
	if ( $a === '' || $b === '' ) {
		return false;
	}
	if ( $a === $b ) {
		return true;
	}
	if ( function_exists( 'fw_si_tokenize' ) ) {
		$ta = fw_si_tokenize( $a );
		$tb = fw_si_tokenize( $b );
		if ( $ta !== [] && $tb !== [] && array_intersect( $ta, $tb ) !== [] ) {
			return true;
		}
		return false;
	}
	if ( function_exists( 'fw_si_normalize_plural' ) ) {
		return fw_si_normalize_plural( $a ) === fw_si_normalize_plural( $b );
	}
	return false;
}

/**
 * Intent → Synonyms draft: *language only* (not sizes/colors, not SEO title scraps).
 * Catalog is used to detect product *types* on the site.
 * Includes: stemmer gaps (hoodie/hoody) and cross-type shopper words (shoe ↔ sneaker).
 *
 * @param array<string,mixed> $catalog Optional site sample for type presence.
 * @return array<string, list<string>>
 */
function fw_si_ai_suggest_language_synonyms( array $catalog = [] ): array {
	$out   = [];
	$pairs = fw_si_ai_product_type_pairs();
	$spells = fw_si_ai_product_spelling_variants();
	$plural_to_sing = [];
	foreach ( $pairs as $sing => $plur ) {
		$plural_to_sing[ $plur ] = $sing;
	}

	// Types seen in catalog sample (presence filter only).
	$types_found = [];
	$mark = static function ( string $token ) use ( &$types_found, $pairs, $plural_to_sing, $spells ): void {
		$token = fw_si_ai_normalize_phrase( $token );
		$token = str_replace( ' ', '', $token );
		if ( $token === '' ) {
			return;
		}
		if ( isset( $pairs[ $token ] ) ) {
			$types_found[ $token ] = true;
			return;
		}
		if ( isset( $plural_to_sing[ $token ] ) ) {
			$types_found[ $plural_to_sing[ $token ] ] = true;
			return;
		}
		if ( isset( $spells[ $token ] ) ) {
			// e.g. "trainers" / "footwear" in a title → mark related product types.
			foreach ( (array) $spells[ $token ] as $t ) {
				$t = fw_si_ai_normalize_phrase( (string) $t );
				$t = str_replace( ' ', '', $t );
				if ( isset( $pairs[ $t ] ) ) {
					$types_found[ $t ] = true;
				} elseif ( isset( $plural_to_sing[ $t ] ) ) {
					$types_found[ $plural_to_sing[ $t ] ] = true;
				}
			}
			// Spelling key itself may be a type (sneaker, hoodie).
			if ( isset( $pairs[ $token ] ) ) {
				$types_found[ $token ] = true;
			}
		}
	};

	foreach ( (array) ( $catalog['categories'] ?? [] ) as $cat ) {
		$name = fw_si_ai_normalize_phrase( (string) $cat );
		$name = str_replace( [ 't shirts', 't shirt' ], [ 'tshirts', 'tshirt' ], $name );
		foreach ( preg_split( '/\s+/', $name ) ?: [] as $w ) {
			$mark( (string) $w );
		}
	}
	foreach ( (array) ( $catalog['titles'] ?? [] ) as $title ) {
		$t = fw_si_ai_normalize_phrase( (string) $title );
		$t = str_replace( [ 't shirts', 't-shirts', 't shirt', 't-shirt' ], [ 'tshirts', 'tshirts', 'tshirt', 'tshirt' ], $t );
		foreach ( preg_split( '/\s+/', $t ) ?: [] as $w ) {
			$mark( (string) $w );
		}
	}

	// No catalog sample → no draft. A blank site should not get a generic product-language pack.
	if ( $types_found === [] ) {
		return [];
	}

	foreach ( array_keys( $types_found ) as $sing ) {
		if ( ! isset( $pairs[ $sing ] ) ) {
			continue;
		}
		$plur = $pairs[ $sing ];
		// Plural only when stemmer does not already unify (shoe/shoes skip; hoodie/hoodies keep).
		if ( ! fw_si_ai_language_stems_overlap( $sing, $plur ) ) {
			fw_si_ai_map_add( $out, $sing, $plur );
		}
		foreach ( (array) ( $spells[ $sing ] ?? [] ) as $alt ) {
			if ( ! fw_si_ai_language_stems_overlap( $sing, (string) $alt ) ) {
				fw_si_ai_map_add( $out, $sing, (string) $alt );
			}
		}
		// reverse: spelling keys that point at this type
		foreach ( $spells as $alt => $targets ) {
			if ( in_array( $sing, $targets, true ) || in_array( $plur, $targets, true ) ) {
				if ( ! fw_si_ai_language_stems_overlap( $sing, (string) $alt ) ) {
					fw_si_ai_map_add( $out, $sing, (string) $alt );
				}
			}
		}
	}

	return fw_si_ai_prune_empty_groups( $out );
}

/**
 * @deprecated Use fw_si_ai_suggest_language_synonyms — kept for older includes.
 *
 * @param array<string,mixed> $catalog Catalog.
 * @return array<string, list<string>>
 */
function fw_si_ai_suggest_synonyms_from_catalog( array $catalog ): array {
	return fw_si_ai_suggest_language_synonyms( $catalog );
}

/**
 * @param string $raw YAML-style map.
 * @return array<string, list<string>>
 */
function fw_si_ai_parse_yaml_map( string $raw ): array {
	$map     = [];
	$current = null;
	$lines   = preg_split( '/\r\n|\r|\n/', $raw );
	if ( ! is_array( $lines ) ) {
		return [];
	}
	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( $line === '' || str_starts_with( $line, '#' ) ) {
			continue;
		}
		if ( str_ends_with( $line, ':' ) ) {
			$key = strtolower( trim( substr( $line, 0, -1 ) ) );
			if ( $key !== '' ) {
				$current = $key;
				if ( ! isset( $map[ $current ] ) ) {
					$map[ $current ] = [];
				}
			}
			continue;
		}
		if ( $current && preg_match( '/^-\s*(.+)$/', $line, $m ) ) {
			$phrase = strtolower( trim( (string) $m[1] ) );
			if ( $phrase !== '' ) {
				$map[ $current ][] = $phrase;
			}
		}
	}
	foreach ( $map as $k => $phrases ) {
		$uniq = [];
		$seen = [];
		foreach ( $phrases as $p ) {
			$n = fw_si_ai_normalize_phrase( (string) $p );
			if ( $n === '' || isset( $seen[ $n ] ) ) {
				continue;
			}
			$seen[ $n ] = true;
			$uniq[]     = $n;
		}
		$map[ $k ] = $uniq;
	}
	return $map;
}

/**
 * @param array<string, list<string>> $map Map.
 * @param string                      $header Comment header.
 */
function fw_si_ai_map_to_yaml( array $map, string $header = '' ): string {
	$lines = [];
	if ( $header !== '' ) {
		foreach ( explode( "\n", $header ) as $h ) {
			$h = trim( $h );
			if ( $h === '' ) {
				$lines[] = '';
			} elseif ( str_starts_with( $h, '#' ) ) {
				$lines[] = $h;
			} else {
				$lines[] = '# ' . $h;
			}
		}
		$lines[] = '';
	}
	$keys = array_keys( $map );
	usort(
		$keys,
		static function ( $a, $b ) {
			$ad = preg_match( '/^\d/', (string) $a );
			$bd = preg_match( '/^\d/', (string) $b );
			if ( $ad !== $bd ) {
				return $ad ? -1 : 1;
			}
			return strcmp( (string) $a, (string) $b );
		}
	);
	foreach ( $keys as $key ) {
		$lines[] = $key . ':';
		foreach ( (array) ( $map[ $key ] ?? [] ) as $p ) {
			$lines[] = '- ' . $p;
		}
		$lines[] = '';
	}
	return rtrim( implode( "\n", $lines ) ) . ( $map !== [] ? "\n" : '' );
}

/**
 * @param array<string, list<string>> $existing Existing.
 * @param array<string, list<string>> $additions Additions.
 * @return array{0: array<string, list<string>>, 1: int}
 */
function fw_si_ai_merge_maps( array $existing, array $additions ): array {
	$merged = [];
	foreach ( $existing as $k => $phrases ) {
		$merged[ $k ] = array_values( (array) $phrases );
	}
	$added = 0;
	foreach ( $additions as $key => $phrases ) {
		$key_n = fw_si_ai_normalize_phrase( (string) $key );
		if ( $key_n === '' ) {
			$key_n = strtolower( trim( (string) $key ) );
		}
		if ( $key_n === '' ) {
			continue;
		}
		// Keep original key style when existing already has this canonical.
		$store_key = $key_n;
		foreach ( array_keys( $merged ) as $ek ) {
			if ( fw_si_ai_normalize_phrase( (string) $ek ) === $key_n || strtolower( (string) $ek ) === $key_n ) {
				$store_key = (string) $ek;
				break;
			}
		}
		if ( ! isset( $merged[ $store_key ] ) ) {
			$merged[ $store_key ] = [];
		}
		$have = [];
		foreach ( $merged[ $store_key ] as $p ) {
			$have[ fw_si_ai_normalize_phrase( (string) $p ) ] = true;
		}
		foreach ( (array) $phrases as $p ) {
			$n = fw_si_ai_normalize_phrase( (string) $p );
			if ( $n === '' || $n === fw_si_ai_normalize_phrase( $store_key ) ) {
				continue;
			}
			if ( isset( $have[ $n ] ) ) {
				continue;
			}
			$merged[ $store_key ][] = $n;
			$have[ $n ]             = true;
			++$added;
		}
	}
	return [ $merged, $added ];
}

/**
 * @param array<string, list<string>> $target Map.
 * @param string                      $slug   Canonical.
 * @param string                      ...$phrases Phrases.
 */
function fw_si_ai_map_add( array &$target, string $slug, string ...$phrases ): void {
	$slug = strtolower( trim( $slug ) );
	if ( $slug === '' ) {
		return;
	}
	if ( ! isset( $target[ $slug ] ) ) {
		$target[ $slug ] = [];
	}
	$have = [];
	foreach ( $target[ $slug ] as $p ) {
		$have[ fw_si_ai_normalize_phrase( (string) $p ) ] = true;
	}
	$slug_n = fw_si_ai_normalize_phrase( $slug );
	foreach ( $phrases as $p ) {
		$n = fw_si_ai_normalize_phrase( $p );
		if ( $n === '' || $n === $slug_n || isset( $have[ $n ] ) ) {
			continue;
		}
		$target[ $slug ][] = $n;
		$have[ $n ]        = true;
	}
}

/**
 * Collect catalog sample for assist (products / attributes / categories / titles).
 *
 * @return array<string,mixed>
 */
function fw_si_ai_collect_catalog_sample(): array {
	$out = [
		'attribute_options' => [],
		'categories'        => [],
		'titles'            => [],
	];

	// WooCommerce global attribute terms + product attributes.
	if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
		$taxes = wc_get_attribute_taxonomies();
		if ( is_array( $taxes ) ) {
			foreach ( $taxes as $tax ) {
				$name = isset( $tax->attribute_name ) ? (string) $tax->attribute_name : '';
				if ( $name === '' ) {
					continue;
				}
				$taxonomy = function_exists( 'wc_attribute_taxonomy_name' )
					? wc_attribute_taxonomy_name( $name )
					: 'pa_' . $name;
				if ( ! taxonomy_exists( $taxonomy ) ) {
					continue;
				}
				$terms = get_terms(
					[
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'number'     => 200,
					]
				);
				if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
					continue;
				}
				foreach ( $terms as $term ) {
					if ( ! is_object( $term ) ) {
						continue;
					}
					$out['attribute_options'][] = [
						'slug'  => (string) $term->slug,
						'label' => (string) $term->name,
						'attr'  => $name,
					];
				}
			}
		}
	}

	if ( taxonomy_exists( 'product_cat' ) ) {
		$cats = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 80,
			]
		);
		if ( ! is_wp_error( $cats ) && is_array( $cats ) ) {
			foreach ( $cats as $c ) {
				if ( is_object( $c ) && ! empty( $c->name ) ) {
					$out['categories'][] = (string) $c->name;
				}
			}
		}
	}

	// Recent product titles.
	$q = new WP_Query(
		[
			'post_type'              => 'product',
			'post_status'            => 'publish',
			'posts_per_page'         => 40,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		]
	);
	if ( ! empty( $q->posts ) ) {
		foreach ( $q->posts as $pid ) {
			$t = get_the_title( (int) $pid );
			if ( is_string( $t ) && $t !== '' ) {
				$out['titles'][] = $t;
			}
		}
	}

	// Fallback content titles if no products.
	if ( $out['titles'] === [] ) {
		$q2 = new WP_Query(
			[
				'post_type'              => [ 'post', 'page' ],
				'post_status'            => 'publish',
				'posts_per_page'         => 30,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		foreach ( (array) $q2->posts as $pid ) {
			$t = get_the_title( (int) $pid );
			if ( is_string( $t ) && $t !== '' ) {
				$out['titles'][] = $t;
			}
		}
	}

	return $out;
}

/**
 * Ecommerce → Variant aliases: catalog option labels + spoken forms.
 * Separate engine from Intent language synonyms.
 *
 * @param array<string,mixed> $catalog Catalog.
 * @return array<string, list<string>>
 */
function fw_si_ai_suggest_variants_from_catalog( array $catalog ): array {
	$out  = [];
	$pack = fw_si_ai_retail_phrase_pack();
	$rows = isset( $catalog['attribute_options'] ) && is_array( $catalog['attribute_options'] )
		? $catalog['attribute_options']
		: [];
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$slug  = strtolower( trim( (string) ( $row['slug'] ?? '' ) ) );
		$label = trim( (string) ( $row['label'] ?? '' ) );
		if ( $slug === '' && $label !== '' ) {
			$slug = sanitize_title( $label );
		}
		if ( $slug === '' ) {
			continue;
		}
		fw_si_ai_map_add( $out, $slug, $label );
		if ( preg_match( '/^[0-9]+(?:\.(?:0|5))?$/', $slug ) ) {
			fw_si_ai_map_add( $out, $slug, 'size ' . $slug, 'sz ' . $slug );
		}
		if ( isset( $pack[ $slug ] ) ) {
			fw_si_ai_map_add( $out, $slug, ...$pack[ $slug ] );
		}
		if ( preg_match( '/\bbed|bd\b/i', $label ) && preg_match( '/(\d+)/', $label, $m ) ) {
			$n = $m[1];
			fw_si_ai_map_add( $out, $slug, $n . ' bedroom', $n . ' bedrooms', $n . 'bd', $n . ' br' );
		}
		if ( ! isset( $out[ $slug ] ) ) {
			$out[ $slug ] = [];
		}
	}
	return $out;
}

/**
 * Local dual engines (API parity when offline).
 *
 * @param string               $kind    synonyms|variant_aliases.
 * @param string               $existing_raw Existing YAML.
 * @param array<string,mixed>  $catalog Catalog sample.
 * @return array{merged_raw:string,added_count:int,engine:string,kind:string}
 */
function fw_si_ai_run_catalog_suggest( string $kind, string $existing_raw, array $catalog ): array {
	$existing = fw_si_ai_parse_yaml_map( $existing_raw );
	if ( $kind === 'variant_aliases' ) {
		$additions = fw_si_ai_suggest_variants_from_catalog( $catalog );
		$header    = "# Variant option aliases (catalog options + spoken forms)\n# Ecommerce only — not Intent synonyms. Review before Save.";
		$engine    = 'catalog_variants';
	} else {
		$additions = fw_si_ai_suggest_language_synonyms( $catalog );
		$header    = "# Intent language synonyms (spelling / forms the indexer does not unify)\n# Not product catalog structure. Review before Save.";
		$engine    = 'language_synonyms';
	}
	[ $merged, $added ] = fw_si_ai_merge_maps( $existing, $additions );

	$ordered = [];
	foreach ( $existing as $k => $_ ) {
		if ( isset( $merged[ $k ] ) ) {
			$ordered[ $k ] = $merged[ $k ];
		}
	}
	foreach ( $merged as $k => $v ) {
		if ( ! isset( $ordered[ $k ] ) ) {
			$ordered[ $k ] = $v;
		}
	}

	return [
		'merged_raw'  => $ordered !== [] ? fw_si_ai_map_to_yaml( $ordered, $header ) : $existing_raw,
		'added_count' => (int) $added,
		'engine'      => $engine,
		'kind'        => $kind,
	];
}

/**
 * POST /v1/ai/suggest-config when activated; else local catalog.
 *
 * @param string $kind synonyms|variant_aliases
 * @param string $existing_raw Current textarea.
 * @return array{ok:bool,merged_raw?:string,added_count?:int,engine?:string,message?:string,quota?:array,error?:string}
 */
function fw_si_ai_request_suggest( string $kind, string $existing_raw ): array {
	$kind = $kind === 'variant_aliases' ? 'variant_aliases' : 'synonyms';
	$catalog = fw_si_ai_collect_catalog_sample();
	$unlimited        = fw_si_ai_assist_is_unlimited();
	$cap              = fw_si_ai_assist_monthly_cap();
	$remaining_before = fw_si_ai_assist_remaining();
	$quota_exhausted  = ! $unlimited && $remaining_before <= 0;

	$body = [
		'kind'         => $kind,
		'existing_raw' => $existing_raw,
		'catalog'      => $catalog,
	];

	$result = null;
	$engine_note = '';

	// Prefer API when licensed + secret (future LLM path).
	$can_api = function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated()
		&& function_exists( 'fw_si_get_signing_secret' ) && fw_si_get_signing_secret() !== ''
		&& function_exists( 'fw_si_get_api_base_url' ) && fw_si_get_api_base_url() !== '';

	if ( $can_api && function_exists( 'fw_si_get_site_id' ) ) {
		$base = function_exists( 'fw_si_get_api_base_for_path' )
			? rtrim( (string) fw_si_get_api_base_for_path( '/v1/ai/suggest-config' ), '/' )
			: rtrim( (string) fw_si_get_api_base_url(), '/' );
		$url  = $base . '/v1/ai/suggest-config';
		$site = function_exists( 'fw_si_get_site_id' ) ? (string) fw_si_get_site_id() : '';
		$encoded = wp_json_encode( $body );
		if ( ! is_string( $encoded ) ) {
			$encoded = '{}';
		}
		$headers = [
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'X-Site-ID'    => $site,
		];
		if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
			$headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $encoded );
		}
		$response = wp_remote_post(
			$url,
			[
				'timeout' => 45,
				'headers' => $headers,
				'body'    => $encoded,
			]
		);
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$raw  = wp_remote_retrieve_body( $response );
			$data = json_decode( is_string( $raw ) ? $raw : '', true );
			if ( $code >= 200 && $code < 300 && is_array( $data ) && isset( $data['merged_raw'] ) && is_string( $data['merged_raw'] ) ) {
				$result = [
					'merged_raw'  => $data['merged_raw'],
					'added_count' => isset( $data['added_count'] ) ? (int) $data['added_count'] : 0,
					'engine'      => isset( $data['engine'] ) ? (string) $data['engine'] : ( $kind === 'variant_aliases' ? 'catalog_variants' : 'language_synonyms' ),
					'kind'        => $kind,
				];
			}
		}
	}

	if ( $result === null ) {
		$result      = fw_si_ai_run_catalog_suggest( $kind, $existing_raw, $catalog );
		if ( $kind === 'variant_aliases' ) {
			$engine_note = $can_api
				? __( 'Cloud assist unavailable; used catalog option draft on this site.', 'searchus' )
				: __( 'Built from WooCommerce option catalog (variant aliases).', 'searchus' );
		} else {
			$engine_note = $can_api
				? __( 'Cloud assist unavailable; used language synonym draft on this site.', 'searchus' )
				: __( 'Built language synonyms (spelling / stemmer gaps only).', 'searchus' );
		}
	} else {
		$engine_note = __( 'Merged suggestions from SearchUs assist.', 'searchus' );
	}

	// Colors: the built-in color words are written into the list (store colors, then the rest of the list),
	// so everything search uses is visible and editable in the box.
	if ( $kind === 'variant_aliases' && function_exists( 'fw_si_wc_merge_color_lines' ) ) {
		$color_merge           = fw_si_wc_merge_color_lines( (string) $result['merged_raw'] );
		$result['merged_raw']  = $color_merge[0];
		$result['added_count'] = (int) $result['added_count'] + (int) $color_merge[1];
	}

	// Free: count under-cap runs. Always return a draft (paid unlimited; free still drafts when over budget).
	if ( ! $quota_exhausted ) {
		fw_si_ai_assist_increment_usage();
	}

	$remaining_after = fw_si_ai_assist_remaining();
	$message         = $engine_note;
	if ( $quota_exhausted ) {
		$message = sprintf(
			/* translators: %d: free monthly assist cap */
			__( 'Monthly assist budget used (%d). Still added a draft — review and Save. Budget resets next month.', 'searchus' ),
			(int) FW_SI_AI_ASSIST_FREE_MONTHLY_CAP
		);
	} elseif ( (int) $result['added_count'] === 0 ) {
		$message = $kind === 'variant_aliases'
			? __( 'No new option phrases to add — aliases already cover the option sample.', 'searchus' )
			: __( 'No new language phrases to add — synonyms already cover stemmer gaps for types on this site.', 'searchus' );
	} elseif ( $unlimited ) {
		$message = sprintf(
			/* translators: %d: number of phrases added */
			__( 'Added %d phrase(s). Review the list and Save.', 'searchus' ),
			(int) $result['added_count']
		);
	} else {
		$message = sprintf(
			/* translators: 1: number of phrases added 2: remaining assists */
			__( 'Added %1$d phrase(s). %2$d assist(s) left this month. Review the list and Save.', 'searchus' ),
			(int) $result['added_count'],
			$remaining_after
		);
	}

	return [
		'ok'          => true,
		'merged_raw'  => (string) $result['merged_raw'],
		'added_count' => (int) $result['added_count'],
		'engine'      => (string) $result['engine'],
		'message'     => $message,
		'quota'       => [
			'cap'       => $cap,
			'unlimited' => $unlimited,
			'remaining' => $unlimited ? null : $remaining_after,
			'exhausted' => $quota_exhausted,
			'counted'   => ! $unlimited && ! $quota_exhausted,
		],
	];
}

/**
 * AJAX: Suggest more for synonyms or variant aliases.
 */
function fw_si_ajax_ai_suggest_config() {
	check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ], 403 );
	}
	if ( (bool) get_option( 'fw_si_settings_locked', true ) ) {
		wp_send_json_error( [ 'message' => __( 'Settings are locked. Unlock settings to use Suggest.', 'searchus' ) ], 403 );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
	$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( (string) $_POST['kind'] ) ) : 'synonyms';
	if ( $kind !== 'variant_aliases' ) {
		$kind = 'synonyms';
	}
	if ( $kind === 'synonyms' ) {
		$indexed = function_exists( 'fw_si_get_indexed_url_count' ) ? fw_si_get_indexed_url_count() : 0;
		if ( $indexed < 1 ) {
			wp_send_json_error(
				[
					'message' => __( 'Index your site first, then use Suggest more.', 'searchus' ),
				]
			);
		}
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_ajax_referer.
	$existing = isset( $_POST['existing_raw'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['existing_raw'] ) ) : '';
	if ( strlen( $existing ) > 512 * 1024 ) {
		$existing = substr( $existing, 0, 512 * 1024 );
	}

	$out = fw_si_ai_request_suggest( $kind, $existing );
	if ( empty( $out['ok'] ) ) {
		wp_send_json_error(
			[
				'message' => $out['error'] ?? __( 'Suggest failed.', 'searchus' ),
			]
		);
	}
	wp_send_json_success( $out );
}
add_action( 'wp_ajax_fw_si_ai_suggest_config', 'fw_si_ajax_ai_suggest_config' );
