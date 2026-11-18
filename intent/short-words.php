<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Short words (TV, HP, XL) and merchant keep/ignore for Intent → Words.
 * Mirrors SearchSaaS app/short_words.py derive rules for the admin UI and PHP tokenizer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cap on derived catalog shorts (same as API). */
const FW_SI_SHORT_WORDS_MAX = 300;

/**
 * Never auto-derived; merchant Keep can still add these (with a UI warning).
 *
 * @return list<string>
 */
function fw_si_short_words_never(): array {
	return [
		'a', 'am', 'an', 'as', 'at', 'be', 'by', 'co', 'do', 'go', 'he', 'hi', 'if', 'in', 'is', 'it',
		'me', 'my', 'no', 'of', 'oh', 'ok', 'on', 'or', 'so', 'to', 'up', 'us', 'we', 'ya', 'ye', 'yo',
		'ah', 'eh', 'uh', 'um', 'hm', 'mm', 'ha', 'ho', 'lo', 'oi', 'ow', 'oy', 'aw', 'ay', 'ew',
	];
}

/**
 * English built-in shorts (API BUILT_IN_EN).
 *
 * @return list<string>
 */
function fw_si_short_words_built_in_en(): array {
	return [ 'tv', 'pc', 'hd', 'ai', 'vr', 'ar', 'ui', 'ux', 'qr', 'uv', 'ev', 'dj', 'uk', 'eu' ];
}

/**
 * Store-type packs: detect signals => words added.
 *
 * @return array<string, array{detect:list<string>, add:list<string>, label:string}>
 */
function fw_si_short_words_packs(): array {
	return [
		'shoes'       => [
			'detect' => [ 'shoe', 'shoes', 'sneaker', 'sneakers', 'boot', 'boots', 'footwear', 'sandal', 'sandals' ],
			'add'    => [ 'ww', 'ee' ],
			'label'  => __( 'Shoes', 'searchus' ),
		],
		'clothing'    => [
			'detect' => [ 'shirt', 'shirts', 'hoodie', 'hoodies', 'jacket', 'jackets', 'pants', 'dress', 'dresses', 'apparel', 'clothing', 'tee', 'tees', 'sweater', 'sweaters' ],
			'add'    => [ 'xs', 'xl' ],
			'label'  => __( 'Clothing', 'searchus' ),
		],
		'electronics' => [
			'detect' => [ 'tv', 'tvs', 'television', 'televisions', 'laptop', 'laptops', 'phone', 'phones', 'camera', 'cameras', 'audio', 'computer', 'computers', 'monitor', 'monitors', 'tablet', 'tablets', 'headphones', 'electronics', 'speakers' ],
			'add'    => [ 'tv', 'pc', 'hd', 'gb', 'tb', 'mb', 'ac', 'dc', 'uv', 'ir', 'ps', 'cd', 'io' ],
			'label'  => __( 'Electronics', 'searchus' ),
		],
		'food'        => [
			'detect' => [ 'coffee', 'tea', 'food', 'snacks', 'pantry', 'grocery', 'beans', 'spices', 'treats' ],
			'add'    => [ 'gf', 'df' ],
			'label'  => __( 'Food & coffee', 'searchus' ),
		],
		'beauty'      => [
			'detect' => [ 'skincare', 'makeup', 'fragrance', 'fragrances', 'beauty', 'serum', 'serums', 'cosmetics', 'foundation', 'lipstick', 'moisturizer', 'sunscreen' ],
			'add'    => [ 'bb', 'cc', 'dd', 'uv' ],
			'label'  => __( 'Beauty', 'searchus' ),
		],
		'jewelry'     => [
			'detect' => [ 'jewelry', 'jewellery', 'ring', 'rings', 'necklace', 'necklaces', 'bracelet', 'bracelets', 'earrings', 'pendant', 'pendants' ],
			'add'    => [ 'ss' ],
			'label'  => __( 'Jewelry', 'searchus' ),
		],
		'vehicles'    => [
			'detect' => [ 'auto', 'automotive', 'car', 'cars', 'truck', 'trucks', 'vehicle', 'vehicles' ],
			'add'    => [ 'gt', 'rs', 'st', 'se', 'le', 'ls', 'lt', 'ex', 'si', 'rv', 'ev', 'ac' ],
			'label'  => __( 'Vehicles', 'searchus' ),
		],
	];
}

/**
 * @param string $raw Textarea (one word per line).
 * @return list<string> Lowercase 1–2 letter alpha tokens (keep allows len 2 only in derive).
 */
function fw_si_short_words_parse_lines( string $raw ): array {
	$out = [];
	foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: [] as $line ) {
		$w = strtolower( trim( (string) $line ) );
		if ( $w === '' || str_starts_with( $w, '#' ) ) {
			continue;
		}
		// One token per line; strip non-letters.
		if ( preg_match( '/^[a-z]{1,3}$/', $w ) ) {
			$out[] = $w;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * @return list<string>
 */
function fw_si_short_words_keep_list(): array {
	$raw = get_option( 'fw_si_short_words_keep_raw', '' );
	$raw = is_string( $raw ) ? $raw : '';
	$keep = [];
	foreach ( fw_si_short_words_parse_lines( $raw ) as $w ) {
		if ( strlen( $w ) === 2 ) {
			$keep[] = $w;
		}
	}
	return $keep;
}

/**
 * @return list<string>
 */
function fw_si_short_words_ignore_list(): array {
	$raw = get_option( 'fw_si_short_words_ignore_raw', '' );
	$raw = is_string( $raw ) ? $raw : '';
	return fw_si_short_words_parse_lines( $raw );
}

/**
 * Two-letter words inside a store name ("LG", "TV & Home", "TVs" → tv).
 *
 * @return list<string>
 */
function fw_si_short_words_from_name( string $name ): array {
	// Wi-Fi / USB-C style pairs are joins, not two catalog shorts (wi + fi).
	$name = preg_replace( '/\b([^\W\d_]{1,2})[-]([^\W\d_]{1,2})\b/u', ' ', $name ) ?? $name;
	$name = preg_replace( '/[^\w\s&-]+/u', ' ', $name ) ?? $name;
	$found = [];
	$never = array_fill_keys( fw_si_short_words_never(), true );
	if ( preg_match_all( '/[^\W\d_]+/u', $name, $m ) ) {
		foreach ( $m[0] as $word ) {
			$low = strtolower( (string) $word );
			if ( strlen( $low ) === 2 && ! isset( $never[ $low ] ) ) {
				$found[ $low ] = true;
			} elseif ( preg_match( '/^[A-Z]{2}s$/', (string) $word ) && ! isset( $never[ substr( $low, 0, 2 ) ] ) ) {
				$found[ substr( $low, 0, 2 ) ] = true;
			}
		}
	}
	return array_keys( $found );
}

/**
 * Catalog / taxonomy names used to derive shorts (best-effort mirror of API derive).
 *
 * @return array{names:list<string>, signals:array<string,true>, footwear:bool, review:list<array{term:string,word:string}>}
 */
function fw_si_short_words_catalog_scan(): array {
	$names   = [];
	$signals = [];
	$footwear = false;
	$review  = [];
	$never   = array_fill_keys( fw_si_short_words_never(), true );

	$note_never = static function ( string $term ) use ( &$review, $never ): void {
		foreach ( fw_si_short_words_from_name( $term ) as $_w ) {
			// Already filtered never out of from_name; check raw tokens in term for hints.
		}
		if ( preg_match_all( '/[^\W\d_]+/u', $term, $m ) ) {
			foreach ( $m[0] as $word ) {
				$low = strtolower( (string) $word );
				if ( strlen( $low ) === 2 && isset( $never[ $low ] ) ) {
					$review[] = [
						'term' => $term,
						'word' => $low,
					];
				}
			}
		}
	};

	if ( taxonomy_exists( 'product_cat' ) ) {
		$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$n = (string) $t->name;
				$names[] = $n;
				$note_never( $n );
				foreach ( preg_split( '/\s+/', strtolower( $n ) ) ?: [] as $sw ) {
					if ( $sw !== '' ) {
						$signals[ $sw ] = true;
					}
				}
			}
		}
	}

	if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
		foreach ( wc_get_attribute_taxonomies() as $tax ) {
			$slug = isset( $tax->attribute_name ) ? (string) $tax->attribute_name : '';
			if ( $slug === '' ) {
				continue;
			}
			$taxonomy = function_exists( 'wc_attribute_taxonomy_name' ) ? wc_attribute_taxonomy_name( $slug ) : 'pa_' . $slug;
			$terms    = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false ] );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $t ) {
				$n = (string) $t->name;
				$names[] = $n;
				$note_never( $n );
				if ( strpos( strtolower( $slug ), 'size' ) !== false || preg_match( '/\b(us|uk|eu)\b/i', $n ) ) {
					$footwear = $footwear || (bool) preg_match( '/\b(us|uk|eu)\s*\d/i', $n );
				}
			}
		}
	}

	foreach ( [ 'product_tag', 'post_tag', 'category' ] as $tax ) {
		if ( ! taxonomy_exists( $tax ) ) {
			continue;
		}
		$terms = get_terms( [ 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 200 ] );
		if ( ! is_array( $terms ) ) {
			continue;
		}
		foreach ( $terms as $t ) {
			$slug = (string) $t->slug;
			if ( strpos( $slug, '-' ) !== false ) {
				continue;
			}
			$names[] = $slug;
			$names[] = (string) $t->name;
		}
	}

	// Dedupe review rows.
	$seen_r = [];
	$rev_out = [];
	foreach ( $review as $row ) {
		$key = $row['word'] . '|' . $row['term'];
		if ( isset( $seen_r[ $key ] ) ) {
			continue;
		}
		$seen_r[ $key ] = true;
		$rev_out[]      = $row;
	}

	return [
		'names'    => $names,
		'signals'  => $signals,
		'footwear' => $footwear,
		'review'   => array_slice( $rev_out, 0, 20 ),
	];
}

/**
 * Derived groups for the Words admin screen + effective keep set for the PHP tokenizer.
 *
 * @return array{
 *   catalog:list<string>,
 *   built_in:list<string>,
 *   packs:array<string, list<string>>,
 *   pack_labels:array<string, string>,
 *   keep_merchant:list<string>,
 *   ignore:list<string>,
 *   effective:list<string>,
 *   review:list<array{term:string,word:string}>
 * }
 */
function fw_si_short_words_groups(): array {
	$scan    = fw_si_short_words_catalog_scan();
	$never   = array_fill_keys( fw_si_short_words_never(), true );
	$counts  = [];
	foreach ( $scan['names'] as $n ) {
		foreach ( fw_si_short_words_from_name( (string) $n ) as $w ) {
			$counts[ $w ] = ( $counts[ $w ] ?? 0 ) + 1;
		}
	}
	arsort( $counts );
	$catalog = array_slice( array_keys( $counts ), 0, FW_SI_SHORT_WORDS_MAX );

	$locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
	$built  = str_starts_with( strtolower( $locale ), 'en' ) ? fw_si_short_words_built_in_en() : [];

	$pack_words  = [];
	$pack_labels = [];
	$signals     = $scan['signals'];
	foreach ( fw_si_short_words_packs() as $key => $pack ) {
		$hit = false;
		foreach ( $pack['detect'] as $d ) {
			if ( isset( $signals[ $d ] ) ) {
				$hit = true;
				break;
			}
		}
		if ( $key === 'shoes' && ! empty( $scan['footwear'] ) ) {
			$hit = true;
		}
		if ( ! $hit ) {
			continue;
		}
		$pack_words[ $key ]  = $pack['add'];
		$pack_labels[ $key ] = $pack['label'];
	}

	$merchant = fw_si_short_words_keep_list();
	$ignore   = fw_si_short_words_ignore_list();
	$ignore_m = array_fill_keys( $ignore, true );

	$effective = [];
	foreach ( array_merge( $catalog, $built ) as $w ) {
		if ( ! isset( $ignore_m[ $w ] ) && ! isset( $never[ $w ] ) ) {
			$effective[ $w ] = true;
		}
	}
	foreach ( $pack_words as $words ) {
		foreach ( $words as $w ) {
			if ( ! isset( $ignore_m[ $w ] ) ) {
				$effective[ $w ] = true;
			}
		}
	}
	foreach ( $merchant as $w ) {
		if ( ! isset( $ignore_m[ $w ] ) ) {
			$effective[ $w ] = true; // Merchant may add never-list words.
		}
	}

	return [
		'catalog'       => $catalog,
		'built_in'      => $built,
		'packs'         => $pack_words,
		'pack_labels'   => $pack_labels,
		'keep_merchant' => $merchant,
		'ignore'        => $ignore,
		'effective'     => array_keys( $effective ),
		'review'        => $scan['review'],
	];
}

/**
 * Effective two-letter keep set for fw_si_tokenize().
 *
 * @return array<string,true>
 */
function fw_si_short_words_keep_map(): array {
	static $map = null;
	static $sig = null;
	$keep_raw   = (string) get_option( 'fw_si_short_words_keep_raw', '' );
	$ignore_raw = (string) get_option( 'fw_si_short_words_ignore_raw', '' );
	$now        = $keep_raw . "\0" . $ignore_raw;
	if ( $map !== null && $sig === $now ) {
		return $map;
	}
	$sig = $now;
	$map = array_fill_keys( fw_si_short_words_groups()['effective'], true );
	return $map;
}

/**
 * Active stop-word set (merchant list, else defaults) — lowercase keys.
 *
 * @return array<string,true>
 */
function fw_si_short_words_stop_map(): array {
	$words = function_exists( 'fw_si_live_stop_words' ) ? fw_si_live_stop_words() : [];
	return array_fill_keys( is_array( $words ) ? $words : [], true );
}

/**
 * Conflicts / warnings for Intent → Words (Keep, Ignore, Stop).
 * Case is always folded: “IT” and “it” are the same word.
 *
 * Precedence:
 * - Ignore beats Keep and every auto source.
 * - Keep beats Stop for that two-letter word (explicit Keep for “it” / IT support).
 * - Keep may add never-list filler (with a warning).
 *
 * @return array{
 *   keep_ignore:list<string>,
 *   keep_stop:list<string>,
 *   keep_never:list<string>,
 *   ignore_only:list<string>
 * }
 */
function fw_si_short_words_conflicts(): array {
	$keep   = fw_si_short_words_keep_list();
	$ignore = fw_si_short_words_ignore_list();
	$stop   = fw_si_short_words_stop_map();
	$never  = array_fill_keys( fw_si_short_words_never(), true );
	$groups   = fw_si_short_words_groups();
	$auto_src = array_merge( $groups['catalog'] ?? [], $groups['built_in'] ?? [] );
	foreach ( $groups['packs'] ?? [] as $pack_words ) {
		if ( is_array( $pack_words ) ) {
			$auto_src = array_merge( $auto_src, $pack_words );
		}
	}
	$auto = array_fill_keys( $auto_src, true );

	$ignore_m = array_fill_keys( $ignore, true );
	$keep_m   = array_fill_keys( $keep, true );

	$keep_ignore = [];
	foreach ( $keep as $w ) {
		if ( isset( $ignore_m[ $w ] ) ) {
			$keep_ignore[] = $w;
		}
	}

	$keep_stop = [];
	foreach ( $keep as $w ) {
		if ( isset( $stop[ $w ] ) && ! isset( $ignore_m[ $w ] ) ) {
			$keep_stop[] = $w;
		}
	}

	$keep_never = [];
	foreach ( $keep as $w ) {
		if ( isset( $never[ $w ] ) && ! isset( $ignore_m[ $w ] ) ) {
			$keep_never[] = $w;
		}
	}

	$ignore_only = [];
	foreach ( $ignore as $w ) {
		if ( ! isset( $keep_m[ $w ] ) && ! isset( $auto[ $w ] ) ) {
			$ignore_only[] = $w;
		}
	}

	return [
		'keep_ignore' => $keep_ignore,
		'keep_stop'   => $keep_stop,
		'keep_never'  => $keep_never,
		'ignore_only' => $ignore_only,
	];
}

/**
 * Sanitize keep/ignore textarea (Settings API).
 *
 * @param mixed $v Raw.
 * @return string
 */
function fw_si_sanitize_short_words_raw_option( $v ): string {
	if ( ! is_string( $v ) ) {
		return '';
	}
	$lines = [];
	foreach ( fw_si_short_words_parse_lines( $v ) as $w ) {
		$lines[] = $w;
	}
	return implode( "\n", $lines );
}
