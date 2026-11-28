<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * WooCommerce SERP variant option aliases (query language → attribute term slugs).
 * Same YAML-style map format as Intent synonyms. Used for variation preselect / thumb matching.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Built-in starter pack (retail sizes + common colors). Editable in Ecommerce → WooCommerce.
 *
 * @return string YAML-style map text.
 */
function fw_si_wc_default_variant_aliases_raw(): string {
	$lines = [
		'# Product option aliases for SearchUs SERP preselect (WooCommerce variations).',
		'# Format matches Intent → Synonyms:',
		'#   store_option_slug:',
		'#   - query phrase people type',
		'#   - another phrase',
		'# Canonical slugs match when they appear in the query (you need not list them as - lines).',
		'# Single-token synonyms that look like option slugs (e.g. xxl under 2xl) are also',
		'# accepted as selectable values so either Woo term slug can preselect.',
		'# Lines starting with # are comments.',
		'',
		'# --- Apparel sizes ---',
		'3xl:',
		'- xxxl',
		'- xxxlarge',
		'- 3 x large',
		'',
		'2xl:',
		'- xxl',
		'- xx-large',
		'- xxlarge',
		'- xx large',
		'- extra extra large',
		'- extra-extra-large',
		'- double extra large',
		'- 2 x large',
		'- 2x large',
		'- 2 xl',
		'- 2-xl',
		'',
		'xl:',
		'- x-large',
		'- xlarge',
		'- x large',
		'- extra large',
		'- extra-large',
		'',
		'l:',
		'- large',
		'',
		'm:',
		'- medium',
		'',
		's:',
		'- small',
		'',
		'xs:',
		'- extra small',
		'- extra-small',
		'',
		'xxs:',
		'- xx small',
		'- xx-small',
		'',
		'# --- Shoe sizes (spoken "size N") ---',
	];

	foreach ( [ 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20 ] as $n ) {
		$lines[] = $n . ':';
		$lines[] = '- size ' . $n;
		$lines[] = '- sz ' . $n;
		$lines[] = '';
	}

	// Colors: the built-in color words written out (the store's own colors first, then the rest of the list).
	// What is here is exactly what search uses; edit or delete any line.
	[ $text ] = fw_si_wc_merge_color_lines( implode( "\n", $lines ) );
	return $text;
}

/**
 * Built-in color words. Typed basic word => [ single-word shades, full-phrase shades ] it reaches.
 * Written into the alias box (starter list and Suggest More) so every mapping is visible and editable there;
 * the search service uses only what the box says. Words that mean other things count only as full phrases
 * ("hunter green", not "hunter"); khaki, cherry, lime, amber, peach and bone are left out on purpose.
 *
 * @return array<string, array{0: string[], 1: string[]}>
 */
function fw_si_wc_color_families(): array {
	return [
		'red'        => [ [ 'burgundy', 'maroon', 'wine', 'crimson', 'scarlet', 'ruby', 'brick' ], [] ],
		'orange'     => [ [ 'rust', 'tangerine', 'coral' ], [ 'burnt orange' ] ],
		'yellow'     => [ [ 'mustard', 'lemon', 'canary', 'butter' ], [] ],
		'green'      => [ [ 'olive', 'sage', 'emerald', 'mint', 'teal' ], [ 'forest green', 'hunter green', 'army green', 'lime green' ] ],
		'blue'       => [ [ 'navy', 'cobalt', 'indigo', 'denim', 'aqua', 'turquoise', 'teal' ], [ 'navy blue', 'royal blue', 'sky blue' ] ],
		'purple'     => [ [ 'violet', 'lavender', 'plum', 'lilac', 'eggplant', 'mauve' ], [] ],
		'pink'       => [ [ 'blush', 'rose', 'fuchsia', 'magenta', 'salmon', 'coral', 'mauve' ], [] ],
		'brown'      => [ [ 'tan', 'camel', 'chocolate', 'mocha', 'espresso', 'chestnut', 'coffee', 'taupe' ], [] ],
		'black'      => [ [ 'onyx', 'ebony' ], [ 'jet black' ] ],
		'white'      => [ [ 'ivory', 'off white', 'eggshell', 'cream' ], [ 'snow white' ] ],
		'gray'       => [ [ 'charcoal', 'slate', 'graphite', 'pewter', 'taupe' ], [ 'heather gray', 'heather grey', 'ash gray', 'ash grey' ] ],
		'beige'      => [ [ 'sand', 'oatmeal', 'nude', 'stone', 'ecru', 'tan', 'taupe' ], [] ],
		'metallic'   => [ [ 'gold', 'silver', 'bronze', 'copper', 'champagne' ], [ 'rose gold' ] ],
		'multicolor' => [ [ 'multi', 'multicolor', 'rainbow', 'assorted' ], [ 'multi color' ] ],
	];
}

/**
 * Shade words that almost always mean the color, pointing back to the basic color ("onyx" → Black).
 * Ambiguous shades (coffee, wine, olive, sand, rose, cream, gold, charcoal, ivory, ebony, mint, plum, navy) are not here.
 *
 * @return array<string, string[]>
 */
function fw_si_wc_color_point_back(): array {
	return [
		'black'  => [ 'onyx', 'jet black' ],
		'red'    => [ 'crimson', 'scarlet' ],
		'blue'   => [ 'cobalt' ],
		'purple' => [ 'lavender', 'violet', 'lilac' ],
		'pink'   => [ 'fuchsia', 'magenta' ],
		'green'  => [ 'emerald' ],
		'white'  => [ 'eggshell', 'off white' ],
	];
}

/**
 * The words a shopper types for each basic color.
 *
 * @return array<string, string[]>
 */
function fw_si_wc_color_spellings(): array {
	$out = [];
	foreach ( array_keys( fw_si_wc_color_families() ) as $family ) {
		$out[ $family ] = [ $family ];
	}
	$out['gray']       = [ 'gray', 'grey' ];
	$out['multicolor'] = [ 'multicolor', 'multi', 'rainbow' ];
	return $out;
}

/**
 * Phrases ending in a basic color word ("royal blue", "dark green"). They always mean that color, so each one
 * is written under the store color it should check (see fw_si_wc_color_alias_entries).
 *
 * @return array<string, string[]> Basic color => phrases.
 */
function fw_si_wc_color_phrases(): array {
	$spellings = fw_si_wc_color_spellings();
	$out       = [];
	foreach ( fw_si_wc_color_families() as $family => $shades ) {
		foreach ( $shades[1] as $phrase ) {
			foreach ( $spellings[ $family ] as $w ) {
				if ( substr( $phrase, -strlen( ' ' . $w ) ) === ' ' . $w ) {
					$out[ $family ][] = $phrase;
				}
			}
		}
	}
	foreach ( [ 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink', 'brown', 'gray' ] as $family ) {
		foreach ( $spellings[ $family ] as $w ) {
			$out[ $family ][] = 'light ' . $w;
			$out[ $family ][] = 'dark ' . $w;
		}
	}
	return $out;
}

/**
 * Words a shopper types for one color, from the built-in list: the basic words that reach it ("olive" ← green,
 * "light blue" ← blue) and, for a basic color, the shade words that point back ("black" ← onyx).
 *
 * @param string $label Color name.
 * @return string[]
 */
function fw_si_wc_color_words_for( string $label ): array {
	$name  = fw_si_wc_normalize_alias_phrase( $label );
	$has   = static function ( string $haystack, string $phrase ): bool {
		return strpos( ' ' . $haystack . ' ', ' ' . $phrase . ' ' ) !== false;
	};
	$typed = fw_si_wc_color_spellings();
	$out   = [];
	foreach ( fw_si_wc_color_families() as $family => $shades ) {
		$words    = $typed[ $family ];
		$is_basic = in_array( $name, $words, true );
		if ( $is_basic ) {
			// The basic color itself: its other spelling and the shade words that point back.
			foreach ( $words as $w ) {
				if ( $w !== $name ) {
					$out[] = $w;
				}
			}
			foreach ( fw_si_wc_color_point_back()[ $family ] ?? [] as $w ) {
				$out[] = $w;
			}
			continue;
		}
		$reached = false;
		foreach ( $words as $w ) {
			$reached = $reached || $has( $name, $w );
		}
		foreach ( $shades[0] as $s ) {
			$reached = $reached || $name === $s || $has( $name, $s );
		}
		foreach ( $shades[1] as $p ) {
			$reached = $reached || $has( $name, $p );
		}
		if ( $reached ) {
			foreach ( $words as $w ) {
				$out[] = $w;
			}
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Color entries for the alias box: the store's own colors first, then every other color in the built-in list
 * (used as soon as the store adds that color).
 *
 * @return array{sold: array<string, string[]>, more: array<string, string[]>}
 */
function fw_si_wc_color_alias_entries(): array {
	$sold  = [];
	$names = [];
	foreach ( fw_si_wc_store_colors() as $slug => $label ) {
		$sold[ $slug ] = fw_si_wc_color_words_for( $label );
		$names[ fw_si_wc_normalize_alias_phrase( $label ) ] = (string) $slug;
	}
	// "royal blue" goes under a store shade it names ("navy blue" → Navy), else the basic color ("royal blue"
	// → Blue), else every color the basic word reaches. A phrase that is a store color's own name needs no line.
	$spellings = fw_si_wc_color_spellings();
	foreach ( fw_si_wc_color_phrases() as $family => $phrases ) {
		$own = null;
		foreach ( $spellings[ $family ] as $w ) {
			if ( $own === null && isset( $names[ $w ] ) ) {
				$own = $names[ $w ];
			}
		}
		foreach ( array_unique( $phrases ) as $phrase ) {
			if ( isset( $names[ $phrase ] ) ) {
				continue;
			}
			$targets = [];
			foreach ( $names as $name => $slug ) {
				if ( ! in_array( $name, $spellings[ $family ], true ) && strpos( ' ' . $phrase . ' ', ' ' . $name . ' ' ) !== false ) {
					$targets[] = $slug;
				}
			}
			if ( $targets === [] && $own !== null ) {
				$targets[] = $own;
			}
			if ( $targets === [] ) {
				foreach ( $sold as $slug => $words ) {
					if ( array_intersect( $spellings[ $family ], $words ) !== [] ) {
						$targets[] = (string) $slug;
					}
				}
			}
			foreach ( $targets as $slug ) {
				if ( ! in_array( $phrase, $sold[ $slug ], true ) ) {
					$sold[ $slug ][] = $phrase;
				}
			}
		}
	}
	$more = [];
	$list = [];
	foreach ( fw_si_wc_color_families() as $family => $shades ) {
		$list[] = $family === 'multicolor' ? '' : $family;
		foreach ( array_merge( $shades[0], $shades[1] ) as $shade ) {
			$list[] = $shade;
		}
	}
	foreach ( array_unique( array_filter( $list ) ) as $color ) {
		if ( isset( $names[ $color ] ) || in_array( $color, [ 'metallic' ], true ) ) {
			continue;
		}
		$words = fw_si_wc_color_words_for( $color );
		if ( $words !== [] ) {
			$more[ sanitize_title( $color ) ] = $words;
		}
	}
	return [ 'sold' => $sold, 'more' => $more ];
}

/**
 * Add the built-in color words to an alias list without reordering it: new lines go under their existing
 * entry; colors the list does not have yet are added at the end ("Colors you sell", then "More colors").
 *
 * @param string $raw Alias box text.
 * @return array{0: string, 1: int} New text and the number of lines added.
 */
function fw_si_wc_merge_color_lines( string $raw ): array {
	$lines   = preg_split( '/\r\n|\r|\n/', $raw );
	$lines   = is_array( $lines ) ? $lines : [];
	$have    = fw_si_wc_parse_alias_text( $raw );
	$last    = [];
	$current = null;
	foreach ( $lines as $i => $line ) {
		$st = trim( (string) $line );
		if ( substr( $st, -1 ) === ':' && $st[0] !== '#' && $st[0] !== '-' ) {
			$current          = fw_si_wc_normalize_alias_phrase( rtrim( $st, ':' ) );
			$last[ $current ] = $i;
		} elseif ( $current !== null && preg_match( '/^-\s*\S/', $st ) ) {
			$last[ $current ] = $i;
		} elseif ( $st === '' || $st[0] === '#' ) {
			$current = null;
		}
	}
	$entries = fw_si_wc_color_alias_entries();
	$inserts = [];
	$append  = [ 'sold' => [], 'more' => [] ];
	$added   = 0;
	foreach ( $entries as $part => $map ) {
		foreach ( $map as $slug => $words ) {
			$key   = fw_si_wc_normalize_alias_phrase( (string) $slug );
			$known = $have[ $key ] ?? [];
			$fresh = array_values( array_diff( $words, $known ) );
			if ( isset( $last[ $key ] ) ) {
				if ( $fresh !== [] ) {
					$inserts[ $last[ $key ] ] = array_merge( $inserts[ $last[ $key ] ] ?? [], $fresh );
					$added += count( $fresh );
				}
			} else {
				$append[ $part ][ $slug ] = $words;
				$added                   += max( 1, count( $words ) );
			}
		}
	}
	$out = [];
	foreach ( $lines as $i => $line ) {
		$out[] = $line;
		foreach ( $inserts[ $i ] ?? [] as $w ) {
			$out[] = '- ' . $w;
		}
	}
	$headings = [
		'sold' => '# --- Colors you sell ---',
		'more' => '# --- More colors (used as soon as you add the color) ---',
	];
	foreach ( $append as $part => $map ) {
		if ( $map === [] ) {
			continue;
		}
		if ( $out !== [] && trim( (string) end( $out ) ) !== '' ) {
			$out[] = '';
		}
		$out[] = $headings[ $part ];
		foreach ( $map as $slug => $words ) {
			$out[] = $slug . ':';
			foreach ( $words as $w ) {
				$out[] = '- ' . $w;
			}
		}
		$out[] = '';
	}
	return [ rtrim( implode( "\n", $out ) ) . "\n", $added ];
}

/**
 * Parse alias text into normalized entry => normalized phrases (no filter, no cache).
 *
 * @param string $raw Alias box text.
 * @return array<string, string[]>
 */
function fw_si_wc_parse_alias_text( string $raw ): array {
	$map     = [];
	$current = null;
	foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: [] as $line ) {
		$line = trim( (string) $line );
		if ( $line === '' || $line[0] === '#' ) {
			continue;
		}
		if ( substr( $line, -1 ) === ':' ) {
			$current         = fw_si_wc_normalize_alias_phrase( rtrim( $line, ':' ) );
			$map[ $current ] = $map[ $current ] ?? [];
			continue;
		}
		if ( $current !== null && preg_match( '/^-\s*(.+)$/', $line, $m ) ) {
			$map[ $current ][] = fw_si_wc_normalize_alias_phrase( $m[1] );
		}
	}
	return $map;
}

/**
 * The store's color options (WooCommerce attributes named Color / Colour): slug => name.
 *
 * @return array<string, string>
 */
function fw_si_wc_store_colors(): array {
	static $cached = null;
	if ( $cached !== null ) {
		return $cached;
	}
	$cached = [];
	if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
		return $cached;
	}
	foreach ( (array) wc_get_attribute_taxonomies() as $tax ) {
		$name  = isset( $tax->attribute_name ) ? strtolower( (string) $tax->attribute_name ) : '';
		$label = isset( $tax->attribute_label ) ? strtolower( (string) $tax->attribute_label ) : '';
		if ( ! preg_match( '/colou?r/', $name . ' ' . $label ) ) {
			continue;
		}
		$taxonomy = function_exists( 'wc_attribute_taxonomy_name' ) ? wc_attribute_taxonomy_name( $name ) : 'pa_' . $name;
		if ( ! taxonomy_exists( $taxonomy ) ) {
			continue;
		}
		$terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 200 ] );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( is_object( $term ) ) {
					$cached[ strtolower( (string) $term->slug ) ] = (string) $term->name;
				}
			}
		}
	}
	return $cached;
}

/**
 * Slugs of the store's color options (WooCommerce attributes named Color / Colour), for the starter list.
 *
 * @return string[]
 */
function fw_si_wc_store_color_slugs(): array {
	static $cached = null;
	if ( $cached !== null ) {
		return $cached;
	}
	if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
		$cached = [];
		return $cached;
	}
	$out = [];
	foreach ( (array) wc_get_attribute_taxonomies() as $tax ) {
		$name  = isset( $tax->attribute_name ) ? strtolower( (string) $tax->attribute_name ) : '';
		$label = isset( $tax->attribute_label ) ? strtolower( (string) $tax->attribute_label ) : '';
		if ( ! preg_match( '/colou?r/', $name . ' ' . $label ) ) {
			continue;
		}
		$taxonomy = function_exists( 'wc_attribute_taxonomy_name' ) ? wc_attribute_taxonomy_name( $name ) : 'pa_' . $name;
		if ( ! taxonomy_exists( $taxonomy ) ) {
			continue;
		}
		$terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 200, 'fields' => 'slugs' ] );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $slug ) {
				$out[] = strtolower( (string) $slug );
			}
		}
	}
	$cached = array_values( array_unique( $out ) );
	return $cached;
}

/**
 * Raw textarea value for admin + runtime. Never-written option uses starter pack.
 * Empty string after user save means no aliases (starter pack not reapplied).
 *
 * @return string
 */
function fw_si_wc_get_variant_aliases_raw(): string {
	// false = option never saved; '' = user cleared/saved empty.
	$v = get_option( 'fw_si_wc_variant_aliases_raw', false );
	if ( $v === false ) {
		return fw_si_wc_default_variant_aliases_raw();
	}
	return is_string( $v ) ? $v : '';
}

/**
 * Normalize a query or phrase for multi-word matching.
 *
 * @param string $text Raw text.
 * @return string Lowercase, hyphens→spaces, collapsed whitespace.
 */
function fw_si_wc_normalize_alias_phrase( string $text ): string {
	if ( function_exists( 'fw_si_fold_typography' ) ) {
		$text = fw_si_fold_typography( $text );
	}
	$text = strtolower( $text );
	$text = str_replace( [ '-', '_' ], ' ', $text );
	$text = preg_replace( '/\s+/', ' ', $text );
	return is_string( $text ) ? trim( $text ) : '';
}

/**
 * Number + unit phrases shoppers type ("16 oz", "256 gb", "12oz") for option-name matching.
 *
 * @param string $q_norm Normalized query (spaces, lowercased).
 * @return list<string> Distinct phrases, longest first.
 */
function fw_si_wc_query_measure_phrases( string $q_norm ): array {
	if ( $q_norm === '' || ! preg_match( '/\d/', $q_norm ) ) {
		return [];
	}
	$units = 'oz|lb|lbs|pound|pounds|kg|g|mg|ml|l|cl|dl|qt|pt|gal|gb|tb|mb|kb|mm|cm|m|in|ft|hz|khz|mhz|ghz|v|w|wh|mah|mp';
	$out   = [];
	$norm_unit = static function ( string $u ): string {
		$u = strtolower( $u );
		if ( $u === 'pound' || $u === 'pounds' || $u === 'lbs' ) {
			return 'lb';
		}
		return $u;
	};
	if ( preg_match_all( '/\b(\d+(?:\.\d+)?)\s+(' . $units . ')\b/u', $q_norm, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$u     = $norm_unit( (string) $row[2] );
			$out[] = $row[1] . ' ' . $u;
			$out[] = $row[1] . $u;
			// Keep the typed unit too so "1 pound" still matches a label that says pound.
			if ( $u !== strtolower( (string) $row[2] ) ) {
				$out[] = $row[1] . ' ' . strtolower( (string) $row[2] );
				$out[] = $row[1] . strtolower( (string) $row[2] );
			}
		}
	}
	if ( preg_match_all( '/\b(\d+(?:\.\d+)?)(' . $units . ')\b/u', $q_norm, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$u     = $norm_unit( (string) $row[2] );
			$out[] = $row[1] . $u;
			$out[] = $row[1] . ' ' . $u;
			if ( $u !== strtolower( (string) $row[2] ) ) {
				$out[] = $row[1] . strtolower( (string) $row[2] );
				$out[] = $row[1] . ' ' . strtolower( (string) $row[2] );
			}
		}
	}
	// Size-system prefixes ("eu 42", "us10") — same extraction as number+unit so longer queries can match.
	$systems = 'eu|us|uk|jp|au|br|kr|cn';
	if ( preg_match_all( '/\b(' . $systems . ')\s+(\d+(?:\.\d+)?)\b/u', $q_norm, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$out[] = $row[1] . ' ' . $row[2];
			$out[] = $row[1] . $row[2];
		}
	}
	if ( preg_match_all( '/\b(' . $systems . ')(\d+(?:\.\d+)?)\b/u', $q_norm, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$out[] = $row[1] . $row[2];
			$out[] = $row[1] . ' ' . $row[2];
		}
	}
	$out = array_values( array_unique( array_filter( $out ) ) );
	usort(
		$out,
		static function ( $a, $b ) {
			return strlen( (string) $b ) - strlen( (string) $a );
		}
	);
	return $out;
}

/**
 * Live WooCommerce attribute terms (slug + normalized name/slug forms) for preselect matching.
 *
 * @return list<array{slug:string,norms:list<string>}>
 */
function fw_si_wc_attribute_term_match_rows(): array {
	static $rows = null;
	if ( $rows !== null ) {
		return $rows;
	}
	$rows = [];
	if ( ! function_exists( 'wc_get_attribute_taxonomies' ) || ! function_exists( 'get_terms' ) ) {
		return $rows;
	}
	$taxes = wc_get_attribute_taxonomies();
	if ( ! is_array( $taxes ) ) {
		return $rows;
	}
	foreach ( $taxes as $tax_obj ) {
		$name = isset( $tax_obj->attribute_name ) ? (string) $tax_obj->attribute_name : '';
		if ( $name === '' ) {
			continue;
		}
		$taxonomy = function_exists( 'wc_attribute_taxonomy_name' )
			? wc_attribute_taxonomy_name( $name )
			: 'pa_' . $name;
		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			]
		);
		if ( ! is_array( $terms ) ) {
			continue;
		}
		foreach ( $terms as $term ) {
			if ( ! is_object( $term ) || empty( $term->slug ) ) {
				continue;
			}
			$slug = strtolower( (string) $term->slug );
			$norms = [];
			foreach ( [ (string) ( $term->name ?? '' ), $slug ] as $raw ) {
				$n = fw_si_wc_normalize_alias_phrase( $raw );
				if ( $n !== '' ) {
					$norms[ $n ] = true;
					$compact     = str_replace( ' ', '', $n );
					if ( $compact !== '' && $compact !== $n ) {
						$norms[ $compact ] = true;
					}
				}
			}
			if ( $norms === [] ) {
				continue;
			}
			$rows[] = [
				'slug'  => $slug,
				'norms' => array_keys( $norms ),
			];
		}
	}
	return $rows;
}

/**
 * Option slugs whose name/slug contains a typed measure ("16 oz" → grande-16-oz) or equals the query.
 *
 * @param string $q_norm Normalized full query.
 * @return array<string,true>
 */
function fw_si_wc_query_slugs_from_attribute_terms( string $q_norm ): array {
	$wanted = [];
	if ( $q_norm === '' ) {
		return $wanted;
	}
	$phrases = fw_si_wc_query_measure_phrases( $q_norm );
	// Exact whole-query match against an option label (e.g. "grande 16 oz").
	if ( ! in_array( $q_norm, $phrases, true ) ) {
		$phrases[] = $q_norm;
	}
	$q_compact = str_replace( ' ', '', $q_norm );
	if ( $q_compact !== '' && $q_compact !== $q_norm && ! in_array( $q_compact, $phrases, true ) ) {
		$phrases[] = $q_compact;
	}
	// Each typed word vs option name ("grande sage" → sage), not only the full string.
	$word_exact = [];
	foreach ( preg_split( '/\s+/', $q_norm ) ?: [] as $tok ) {
		$tok = (string) $tok;
		if ( $tok === '' ) {
			continue;
		}
		// Skip 1–2 letter filler ("oz", "in"); aliases still cover xl/xs/etc.
		if ( strlen( $tok ) < 3 && ! preg_match( '/\d/', $tok ) ) {
			continue;
		}
		$word_exact[ $tok ] = true;
	}

	foreach ( fw_si_wc_attribute_term_match_rows() as $row ) {
		$slug  = $row['slug'];
		$norms = $row['norms'];
		$hit   = false;
		foreach ( $norms as $norm ) {
			// Full query, compact form, or any typed word equals the option name/slug ("sage").
			if (
				$norm === $q_norm
				|| ( $q_compact !== '' && $norm === $q_compact )
				|| isset( $word_exact[ $norm ] )
			) {
				$hit = true;
				break;
			}
			// Multi-word digit-bearing labels inside a longer query ("nike eu 42 black" → eu-42).
			if ( strpos( $norm, ' ' ) === false || ! preg_match( '/\d/', $norm ) ) {
				continue;
			}
			if ( preg_match( '/(?:^|\s)' . preg_quote( $norm, '/' ) . '(?:\s|$)/', $q_norm ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			foreach ( $phrases as $phrase ) {
				if ( $phrase === '' || strlen( $phrase ) < 3 ) {
					continue;
				}
				// Measure phrases and digit-bearing queries only for containment (avoid "oz" → every size).
				if ( ! preg_match( '/\d/', $phrase ) ) {
					continue;
				}
				foreach ( $norms as $norm ) {
					if ( $phrase === $norm ) {
						$hit = true;
						break 2;
					}
					if ( strpos( $phrase, ' ' ) !== false ) {
						if ( preg_match( '/(?:^|\s)' . preg_quote( $phrase, '/' ) . '(?:\s|$)/', $norm ) ) {
							$hit = true;
							break 2;
						}
					} elseif ( $norm === $phrase ) {
						$hit = true;
						break 2;
					} else {
						// Compact containment ("16oz" in "grande16oz") but not digit prefixes ("eu4" ↛ "eu40").
						$compact = str_replace( ' ', '', $norm );
						$pos     = ( $compact !== '' ) ? strpos( $compact, $phrase ) : false;
						if ( $pos !== false ) {
							$after = $pos + strlen( $phrase );
							$before_ok = ( $pos === 0 || ! ctype_digit( $compact[ $pos - 1 ] ) );
							$after_ok  = ( $after >= strlen( $compact ) || ! ctype_digit( $compact[ $after ] ) );
							if ( $before_ok && $after_ok ) {
								$hit = true;
								break 2;
							}
						}
					}
				}
			}
		}
		if ( $hit ) {
			$wanted[ $slug ] = true;
		}
	}
	return $wanted;
}

/**
 * Parse variant alias map (same structure as fw_si_get_synonym_map).
 *
 * @return array<string, list<string>> Map of option slug => list of query phrases.
 */
function fw_si_wc_get_variant_alias_map(): array {
	static $cache = null;
	static $cache_raw = null;

	$raw = fw_si_wc_get_variant_aliases_raw();
	if ( $cache !== null && $cache_raw === $raw ) {
		return $cache;
	}

	$map     = [];
	$current = null;
	$lines   = preg_split( '/\r\n|\r|\n/', $raw );
	if ( ! is_array( $lines ) ) {
		$lines = [];
	}

	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( $line === '' || str_starts_with( $line, '#' ) ) {
			continue;
		}

		if ( substr( $line, -1 ) === ':' ) {
			$key = strtolower( rtrim( $line, ':' ) );
			$key = trim( $key );
			// Allow numeric size keys (7, 10.5) and multi-char slugs.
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
		$phrases = array_values( array_unique( $phrases ) );
		if ( empty( $phrases ) && $k === '' ) {
			unset( $map[ $k ] );
		} else {
			$map[ $k ] = $phrases;
		}
	}

	/**
	 * Filter parsed WooCommerce variant alias map.
	 *
	 * @param array<string, list<string>> $map Canonical option slug => phrases.
	 * @param string                      $raw Raw map text.
	 */
	$map = apply_filters( 'fw_si_wc_variant_alias_map', $map, $raw );
	if ( ! is_array( $map ) ) {
		$map = [];
	}

	$cache     = $map;
	$cache_raw = $raw;
	return $map;
}

/**
 * Product-type words for this store: option phrases that collide with them must not
 * drive color/size ranking (espresso-colored mugs for "espresso machine").
 *
 * Built from synonym keys, common product-type pairs, single-word categories, the last
 * token of multi-word categories, and any leading category-slug segment shared by 2+
 * categories (espresso from espresso-machines / espresso-cups).
 *
 * @return array<string,true> Normalized phrase => true.
 */
function fw_si_wc_product_type_words_for_option_guard(): array {
	static $cache = null;
	if ( is_array( $cache ) ) {
		return $cache;
	}
	$out = [];
	$add = static function ( string $phrase ) use ( &$out ): void {
		$n = fw_si_wc_normalize_alias_phrase( $phrase );
		if ( $n !== '' ) {
			$out[ $n ] = true;
		}
	};

	if ( function_exists( 'fw_si_get_synonym_map' ) ) {
		foreach ( array_keys( (array) fw_si_get_synonym_map() ) as $key ) {
			$add( (string) $key );
		}
	}
	if ( function_exists( 'fw_si_ai_product_type_pairs' ) ) {
		foreach ( fw_si_ai_product_type_pairs() as $singular => $plural ) {
			$add( (string) $singular );
			$add( (string) $plural );
		}
	}

	// Leading slug token → distinct term IDs (need 2+ cats: espresso-machines + espresso-cups).
	// Do not count name+slug twice, and do not treat a single green-tea / black-tea as a color block.
	$leading_term_ids = [];
	if ( taxonomy_exists( 'product_cat' ) ) {
		$terms = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			]
		);
		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! $term instanceof WP_Term ) {
					continue;
				}
				$term_id = (int) $term->term_id;
				$name_n  = fw_si_wc_normalize_alias_phrase( (string) $term->name );
				$slug_n  = fw_si_wc_normalize_alias_phrase( str_replace( '-', ' ', (string) $term->slug ) );
				foreach ( [ $name_n, $slug_n ] as $phrase ) {
					if ( $phrase === '' ) {
						continue;
					}
					$parts = preg_split( '/\s+/', $phrase ) ?: [];
					$parts = array_values( array_filter( array_map( 'strval', $parts ) ) );
					if ( $parts === [] ) {
						continue;
					}
					if ( count( $parts ) === 1 ) {
						$add( $parts[0] );
					} else {
						// Multi-word: last token is the product type (tea, machines, cups).
						$add( $parts[ count( $parts ) - 1 ] );
					}
				}
				// Shared leading prefix only from slug (stable), one vote per category term.
				if ( $slug_n !== '' ) {
					$slug_parts = preg_split( '/\s+/', $slug_n ) ?: [];
					$slug_parts = array_values( array_filter( array_map( 'strval', $slug_parts ) ) );
					if ( count( $slug_parts ) >= 2 ) {
						$lead = $slug_parts[0];
						if ( $lead !== '' ) {
							if ( ! isset( $leading_term_ids[ $lead ] ) ) {
								$leading_term_ids[ $lead ] = [];
							}
							$leading_term_ids[ $lead ][ $term_id ] = true;
						}
					}
				}
			}
		}
	}
	foreach ( $leading_term_ids as $word => $ids ) {
		if ( count( $ids ) >= 2 ) {
			$add( (string) $word );
		}
	}

	/**
	 * Product-type words that must not promote color/size ranking when they appear in the query.
	 *
	 * @param array<string,true> $out Normalized phrase map.
	 */
	$out = apply_filters( 'fw_si_wc_product_type_words_for_option_guard', $out );
	$cache = is_array( $out ) ? $out : [];
	return $cache;
}

/**
 * True when this option phrase is also a product-type word on the store.
 */
function fw_si_wc_option_phrase_is_product_type_word( string $phrase ): bool {
	$n = fw_si_wc_normalize_alias_phrase( $phrase );
	if ( $n === '' ) {
		return false;
	}
	$types = fw_si_wc_product_type_words_for_option_guard();
	return isset( $types[ $n ] );
}

/**
 * Category modifiers that look like colors/options but name a product type with the trailing word.
 * Example: green-tea → green is blocked as a color when the query also contains tea.
 *
 * @return array<string, array<string,true>> modifier => ( type_word => true )
 */
function fw_si_wc_category_modifier_type_pairs(): array {
	static $cache = null;
	if ( is_array( $cache ) ) {
		return $cache;
	}
	$out = [];
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		$cache = [];
		return $cache;
	}
	$terms = get_terms(
		[
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
		]
	);
	if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
		$cache = [];
		return $cache;
	}
	foreach ( $terms as $term ) {
		if ( ! $term instanceof WP_Term ) {
			continue;
		}
		$slug_n = fw_si_wc_normalize_alias_phrase( str_replace( '-', ' ', (string) $term->slug ) );
		if ( $slug_n === '' ) {
			continue;
		}
		$parts = preg_split( '/\s+/', $slug_n ) ?: [];
		$parts = array_values( array_filter( array_map( 'strval', $parts ) ) );
		if ( count( $parts ) < 2 ) {
			continue;
		}
		$modifier = $parts[0];
		$type     = $parts[ count( $parts ) - 1 ];
		if ( $modifier === '' || $type === '' || $modifier === $type ) {
			continue;
		}
		if ( ! isset( $out[ $modifier ] ) ) {
			$out[ $modifier ] = [];
		}
		$out[ $modifier ][ $type ] = true;
	}
	/**
	 * Modifier → product-type pairs for option-guard (e.g. green → tea).
	 *
	 * @param array<string, array<string,true>> $out Map.
	 */
	$out   = apply_filters( 'fw_si_wc_category_modifier_type_pairs', $out );
	$cache = is_array( $out ) ? $out : [];
	return $cache;
}

/**
 * True when phrase looks like a color/option but is naming a product type present in the query
 * (green in "green tea" via green-tea category; not green in "green hoodie").
 */
function fw_si_wc_option_phrase_blocked_as_category_modifier( string $phrase, string $q_norm ): bool {
	$n = fw_si_wc_normalize_alias_phrase( $phrase );
	if ( $n === '' || $q_norm === '' ) {
		return false;
	}
	$pairs = fw_si_wc_category_modifier_type_pairs();
	if ( empty( $pairs[ $n ] ) ) {
		return false;
	}
	foreach ( $pairs[ $n ] as $type_word => $_true ) {
		$type_word = (string) $type_word;
		if ( $type_word === '' ) {
			continue;
		}
		if ( preg_match( '/(?:^|\s)' . preg_quote( $type_word, '/' ) . '(?:\s|$)/', $q_norm ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Search query → candidate WooCommerce attribute option slugs from the alias map.
 *
 * Longest phrase first (extra extra large before extra large / large).
 * Single-token synonyms that look like slugs expand so both 2xl and xxl can match stock.
 * Phrases that are also product-type words on this store are skipped so "espresso machine"
 * does not promote espresso-colored products.
 *
 * @param string $query Search query.
 * @return array<string,true> Map of slug => true.
 */
function fw_si_wc_query_variant_option_slugs( string $query ): array {
	if ( $query === '' ) {
		return [];
	}

	$q_norm = fw_si_wc_normalize_alias_phrase( $query );
	if ( $q_norm === '' ) {
		return [];
	}

	$map = fw_si_wc_get_variant_alias_map();

	// phrase (normalized) => list of canonical slugs.
	$phrase_to_slugs = [];
	foreach ( $map as $slug => $phrases ) {
		$slug_n = fw_si_wc_normalize_alias_phrase( (string) $slug );
		if ( $slug_n !== '' ) {
			if ( ! isset( $phrase_to_slugs[ $slug_n ] ) ) {
				$phrase_to_slugs[ $slug_n ] = [];
			}
			$phrase_to_slugs[ $slug_n ][] = (string) $slug;
		}
		foreach ( $phrases as $phrase ) {
			$p = fw_si_wc_normalize_alias_phrase( (string) $phrase );
			if ( $p === '' ) {
				continue;
			}
			if ( ! isset( $phrase_to_slugs[ $p ] ) ) {
				$phrase_to_slugs[ $p ] = [];
			}
			$phrase_to_slugs[ $p ][] = (string) $slug;
		}
	}

	// Longest phrase first so multi-word sizes win.
	$phrases_sorted = array_keys( $phrase_to_slugs );
	usort(
		$phrases_sorted,
		static function ( $a, $b ) {
			return strlen( (string) $b ) - strlen( (string) $a );
		}
	);

	$wanted  = [];
	$residue = $q_norm;

	$add_slug = static function ( array &$wanted, string $slug ): void {
		$slug = strtolower( trim( $slug ) );
		// Keep numeric sizes (7) without sanitize_title turning them oddly.
		if ( $slug === '' ) {
			return;
		}
		// Prefer WC-style slug normalization for wordy values; digits stay digits.
		if ( ! preg_match( '/^[0-9]+(?:\.[05])?$/', $slug ) ) {
			$slug = sanitize_title( $slug );
		}
		if ( $slug === '' ) {
			return;
		}
		$wanted[ $slug ] = true;
	};

	foreach ( $phrases_sorted as $phrase ) {
		if ( $phrase === '' || strpos( $residue, $phrase ) === false ) {
			continue;
		}
		// Require word-ish boundaries for short tokens so "red" does not match inside "bored".
		if ( strpos( $phrase, ' ' ) === false ) {
			if ( ! preg_match( '/(?:^|\s)' . preg_quote( $phrase, '/' ) . '(?:\s|$)/', $residue ) ) {
				continue;
			}
		}
		// Product-type word in the query (espresso, boot): not a color/size filter.
		if ( fw_si_wc_option_phrase_is_product_type_word( (string) $phrase ) ) {
			continue;
		}
		// Category modifier + type in query (green + tea via green-tea): not a color filter.
		if ( fw_si_wc_option_phrase_blocked_as_category_modifier( (string) $phrase, $q_norm ) ) {
			continue;
		}
		foreach ( $phrase_to_slugs[ $phrase ] as $slug ) {
			$add_slug( $wanted, (string) $slug );
		}
		// Strip matched multi-word (or single-token) so shorter nested phrases do not double-hit.
		$residue = preg_replace(
			'/(?:^|\s)' . preg_quote( $phrase, '/' ) . '(?=\s|$)/',
			' ',
			$residue
		);
		$residue = fw_si_wc_normalize_alias_phrase( is_string( $residue ) ? $residue : '' );
	}

	// "size 2xl" / "sz 10" when the value is a known phrase or slug (even if not written as "size N" synonym).
	if ( preg_match_all( '/\b(?:size|sz)\s*[:=\-]?\s*([a-z0-9][a-z0-9.\-]*)/i', $q_norm, $m ) ) {
		foreach ( $m[1] as $raw ) {
			$norm = fw_si_wc_normalize_alias_phrase( (string) $raw );
			if ( $norm !== '' && isset( $phrase_to_slugs[ $norm ] ) ) {
				foreach ( $phrase_to_slugs[ $norm ] as $slug ) {
					$add_slug( $wanted, (string) $slug );
				}
			}
			// Bare digit as slug (e.g. size 10 → 10) when that canonical exists in the map.
			if ( isset( $map[ $norm ] ) ) {
				$add_slug( $wanted, $norm );
			}
			$as_title = sanitize_title( (string) $raw );
			if ( $as_title !== '' && isset( $map[ $as_title ] ) ) {
				$add_slug( $wanted, $as_title );
			}
		}
	}

	// Expand: single-token synonyms of a matched slug are also acceptable option values (2xl list includes xxl).
	if ( $wanted !== [] ) {
		foreach ( array_keys( $wanted ) as $slug ) {
			$phrases = isset( $map[ $slug ] ) && is_array( $map[ $slug ] ) ? $map[ $slug ] : [];
			foreach ( $phrases as $phrase ) {
				$p = fw_si_wc_normalize_alias_phrase( (string) $phrase );
				if ( $p === '' || strpos( $p, ' ' ) !== false ) {
					continue;
				}
				// Prefer sanitize_title for non-numeric.
				if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $p ) ) {
					$add_slug( $wanted, $p );
				} else {
					$as_slug = sanitize_title( $p );
					if ( $as_slug !== '' ) {
						$add_slug( $wanted, $as_slug );
					}
				}
			}
		}
	}

	// Option labels themselves: "16 oz" → Grande 16 oz (grande-16-oz) without a dedicated alias line.
	foreach ( fw_si_wc_query_slugs_from_attribute_terms( $q_norm ) as $term_slug => $_true ) {
		$term_slug = (string) $term_slug;
		if ( fw_si_wc_option_phrase_is_product_type_word( $term_slug ) ) {
			continue;
		}
		if ( fw_si_wc_option_phrase_blocked_as_category_modifier( $term_slug, $q_norm ) ) {
			continue;
		}
		$add_slug( $wanted, $term_slug );
	}

	/**
	 * Filter slugs detected from the variant alias map for a SERP query.
	 *
	 * @param array<string,true> $wanted Slug map.
	 * @param string             $query  Original query.
	 */
	$wanted = apply_filters( 'fw_si_wc_query_variant_option_slugs', $wanted, $query );
	return is_array( $wanted ) ? $wanted : [];
}

/**
 * Sanitize variant alias option (Settings API). Mirrors synonym sanitize rules.
 *
 * @param mixed $v Raw POST value.
 * @return string
 */
function fw_si_sanitize_wc_variant_aliases_raw_option( $v ) {
	$key      = 'fw_si_wc_variant_aliases_raw';
	$opt_page = function_exists( 'fw_si_settings_option_page' ) ? fw_si_settings_option_page() : '';
	if ( $opt_page === 'fw_si_settings' && function_exists( 'fw_si_settings_post_has' ) && ! fw_si_settings_post_has( $key ) ) {
		$existing = get_option( $key, false );
		if ( $existing === false ) {
			// Never saved — keep “unset” so starter pack still applies at runtime.
			// Settings API requires a string return; re-store absence by not writing empty when omitted.
			// Returning existing absence: use special empty that sanitize stores... actually update_option will set.
			// When field omitted under lock, do not change: return get_option with default starter text only if we must write.
			// Prefer returning current DB value string — if false, avoid writing default as “saved” — return without saving.
			// WP will still call update_option with returned value. return existing string or default without claiming “saved empty”.
			return is_string( $existing ) ? $existing : fw_si_wc_default_variant_aliases_raw();
		}
		return is_string( $existing ) ? $existing : '';
	}

	if ( ! is_string( $v ) ) {
		return '';
	}

	$v = sanitize_textarea_field( $v );
	$v = str_replace( "\0", '', $v );
	$max_bytes = 512 * 1024;
	if ( strlen( $v ) > $max_bytes ) {
		$v = substr( $v, 0, $max_bytes );
	}

	$lines = preg_split( '/\r\n|\r|\n/', $v );
	$out   = [];
	if ( ! is_array( $lines ) ) {
		$lines = [];
	}

	foreach ( $lines as $line ) {
		$line = str_replace( "\0", '', (string) $line );
		$t    = trim( $line );
		if ( $t === '' ) {
			$out[] = '';
			continue;
		}
		if ( str_starts_with( $t, '#' ) ) {
			$out[] = sanitize_text_field( $t );
			continue;
		}
		if ( preg_match( '/^-\s*(.+)$/', $t, $m ) ) {
			$phrase = sanitize_text_field( trim( (string) $m[1] ) );
			if ( $phrase === '' ) {
				continue;
			}
			$out[] = '- ' . $phrase;
			continue;
		}
		if ( str_ends_with( $t, ':' ) ) {
			$out[] = sanitize_text_field( $t );
			continue;
		}
		$out[] = sanitize_text_field( $t );
	}

	return implode( "\n", $out );
}
