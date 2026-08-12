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

	$lines = array_merge(
		$lines,
		[
			'# --- Colors ---',
			'black:',
			'white:',
			'navy:',
			'red:',
			'olive:',
			'tan:',
			'blue:',
			'gray:',
			'- grey',
			'',
		]
	);

	return implode( "\n", $lines );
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
	$text = strtolower( $text );
	$text = str_replace( [ '-', '_' ], ' ', $text );
	$text = preg_replace( '/\s+/', ' ', $text );
	return is_string( $text ) ? trim( $text ) : '';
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
 * Search query → candidate WooCommerce attribute option slugs from the alias map.
 *
 * Longest phrase first (extra extra large before extra large / large).
 * Single-token synonyms that look like slugs expand so both 2xl and xxl can match stock.
 *
 * @param string $query Search query.
 * @return array<string,true> Map of slug => true.
 */
function fw_si_wc_query_variant_option_slugs( string $query ): array {
	if ( $query === '' ) {
		return [];
	}

	$map = fw_si_wc_get_variant_alias_map();
	if ( $map === [] ) {
		return [];
	}

	$q_norm = fw_si_wc_normalize_alias_phrase( $query );
	if ( $q_norm === '' ) {
		return [];
	}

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
