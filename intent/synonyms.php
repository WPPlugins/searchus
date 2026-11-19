<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================
   SYNONYM-AWARE INTENT MATCHER
========================================================= */

function fw_si_token_matches_keywords( $token, array $keywords ) {
  return isset( $keywords[ $token ] );
}

/* =========================================================
   SYNONYM MAP (UI-BACKED, INTENT CANONICALIZATION)
========================================================= */

function fw_si_get_synonym_map() {

  $raw = get_option( 'fw_si_intent_synonyms_raw', '' );

  if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
    return [];
  }

  $lines = preg_split( '/\r\n|\r|\n/', $raw );
  $map   = [];
  $current = null;

  foreach ( $lines as $line ) {

    $line = trim( $line );

    // Skip empty lines or comments
    if ( $line === '' || str_starts_with( $line, '#' ) ) {
      continue;
    }

    // Canonical intent key (e.g. "revops:")
    if ( substr( $line, -1 ) === ':' ) {
      $key = strtolower( rtrim( $line, ':' ) );
      $key = trim( $key );

      if ( $key !== '' ) {
        $current = $key;
        if ( ! isset( $map[ $current ] ) ) {
          $map[ $current ] = [];
        }
      }

      continue;
    }

    // Synonym entry (e.g. "- revenue operations")
    if ( $current && preg_match( '/^-\s*(.+)$/', $line, $m ) ) {
      $phrase = strtolower( trim( $m[1] ) );
      if ( $phrase !== '' ) {
        $map[ $current ][] = $phrase;
      }
    }
  }

  // Normalize: de-dupe, reindex
  foreach ( $map as $k => $phrases ) {
    $phrases = array_values( array_unique( $phrases ) );
    if ( empty( $phrases ) ) {
      unset( $map[ $k ] );
    } else {
      $map[ $k ] = $phrases;
    }
  }

  return $map;
}

/**
 * Normalize a query or synonym phrase for phrase-level matching.
 */
function fw_si_normalize_synonym_query( string $query ): string {
  $query = strtolower( trim( $query ) );
  if ( $query === '' ) {
    return '';
  }
  return preg_replace( '/\s+/u', ' ', $query ) ?? $query;
}

/**
 * True when a synonym phrase appears as whole words inside a normalized query.
 */
function fw_si_synonym_phrase_in_query( string $phrase_norm, string $query_norm ): bool {
  if ( $phrase_norm === '' || $query_norm === '' ) {
    return false;
  }
  $pattern = '/(?:^|\s)' . preg_quote( $phrase_norm, '/' ) . '(?:\s|$)/u';
  return (bool) preg_match( $pattern, ' ' . $query_norm . ' ' );
}

/**
 * Longest phrase-level synonym match for a query (e.g. "search ads" → ppc, not seo via "search").
 *
 * @param string     $query Raw user query.
 * @param array|null $map   Optional synonym map; defaults to stored map.
 * @return array|null ['phrase' => string, 'canonical' => string] or null.
 */
function fw_si_find_best_synonym_phrase_match( string $query, ?array $map = null ): ?array {
  $norm = fw_si_normalize_synonym_query( $query );
  if ( $norm === '' ) {
    return null;
  }

  $map = is_array( $map ) ? $map : fw_si_get_synonym_map();
  if ( empty( $map ) ) {
    return null;
  }

  $best     = null;
  $best_len = 0;

  foreach ( $map as $canonical => $phrases ) {
    if ( $norm === $canonical ) {
      return null;
    }

    foreach ( $phrases as $phrase ) {
      $phrase_norm = fw_si_normalize_synonym_query( $phrase );
      if ( $phrase_norm === '' || $phrase_norm === $canonical ) {
        continue;
      }

      $matches = ( $norm === $phrase_norm ) || fw_si_synonym_phrase_in_query( $phrase_norm, $norm );
      if ( ! $matches ) {
        continue;
      }

      $len = strlen( $phrase_norm );
      if ( $len > $best_len ) {
        $best     = [
          'phrase'    => $phrase_norm,
          'canonical' => $canonical,
        ];
        $best_len = $len;
      }
    }
  }

  return $best;
}

/**
 * Build precomputed synonym expansion map for query-time lookup.
 * Each token in a synonym group (canonical + tokenized phrases) expands to the full group.
 *
 * Example Intent config:
 *   hoodie:
 *   - hoodies
 * Token group after plural fold may be {hoodie, hoody}; each maps to both so
 * search "hoodie" matches titles indexed from "Hoodies" (hoody).
 * Product-type singular/plural belongs here — not variant option aliases.
 *
 * @return array [ token => [ expanded tokens... ], ... ]
 */
function fw_si_build_synonym_expansion_map(): array {
  $map = fw_si_get_synonym_map();
  if ( empty( $map ) || ! function_exists( 'fw_si_tokenize' ) ) {
    return [];
  }

  $expansion = [];

  foreach ( $map as $canonical => $phrases ) {
    $group = [];
    $add_group = static function ( string $t ) use ( &$group ): void {
      $t = strtolower( trim( $t ) );
      if ( $t !== '' && ! in_array( $t, $group, true ) ) {
        $group[] = $t;
      }
    };

    // Canonical key (may be multi-word) → tokens + raw key when single-token-ish.
    $canon = is_string( $canonical ) ? strtolower( trim( $canonical ) ) : '';
    if ( $canon !== '' ) {
      $add_group( $canon );
      foreach ( fw_si_tokenize( $canon ) as $t ) {
        $add_group( (string) $t );
      }
    }
    foreach ( (array) $phrases as $phrase ) {
      if ( ! is_string( $phrase ) || $phrase === '' ) {
        continue;
      }
      $add_group( $phrase );
      foreach ( fw_si_tokenize( $phrase ) as $t ) {
        $add_group( (string) $t );
      }
    }

    // Clique: every group member expands to every member (incl. self).
    foreach ( $group as $t ) {
      if ( ! isset( $expansion[ $t ] ) ) {
        $expansion[ $t ] = [];
      }
      foreach ( $group as $g ) {
        if ( ! in_array( $g, $expansion[ $t ], true ) ) {
          $expansion[ $t ][] = $g;
        }
      }
    }
  }

  return $expansion;
}

function fw_si_resolve_intent_tokens( array $tokens, array $keywords ): array {

  $mode = fw_si_config( 'intent_expansion_mode' );

  // STRICT: raw tokens only
  if ( $mode === 'strict' ) {
    return $tokens;
  }

  $map = fw_si_get_synonym_map();
  if ( empty( $map ) ) {
    return $tokens;
  }

  $expansion = function_exists( 'fw_si_build_synonym_expansion_map' )
    ? fw_si_build_synonym_expansion_map()
    : [];

  $forms = static function ( string $t ) use ( $expansion ): array {
    if ( isset( $expansion[ $t ] ) && is_array( $expansion[ $t ] ) && $expansion[ $t ] !== [] ) {
      return $expansion[ $t ];
    }
    return [ $t ];
  };

  // BALANCED: any synonym form hits keywords → keep raw roles (scoring expands forms)
  if ( $mode === 'balanced' ) {
    foreach ( $tokens as $t ) {
      $t = is_string( $t ) ? $t : '';
      if ( $t === '' ) {
        continue;
      }
      foreach ( $forms( $t ) as $f ) {
        if ( isset( $keywords[ $f ] ) ) {
          return $tokens;
        }
      }
    }
  }

  // AGGRESSIVE or BALANCED fallback: full synonym clique per query token
  $resolved = [];
  $seen     = [];
  foreach ( $tokens as $t ) {
    $t = is_string( $t ) ? $t : '';
    if ( $t === '' ) {
      continue;
    }
    foreach ( $forms( $t ) as $f ) {
      if ( ! isset( $seen[ $f ] ) ) {
        $seen[ $f ] = true;
        $resolved[] = $f;
      }
    }
  }

  return array_values( $resolved );
}

/**
 * Resolve query tokens to the set of tokens to check for primary intent alignment.
 * Returns query tokens plus any canonicals they map to via synonyms.
 * Used at query time to boost pages whose primary_token matches user intent.
 *
 * Uses precomputed expansion map from index when available; falls back to live resolution.
 *
 * @param array      $query_tokens Tokenized search query
 * @param array|null $index        Optional. Full index containing _synonym_expansion. If null, loaded from DB.
 * @param string     $query_string Optional raw query for phrase-level synonym matching.
 * @return array Unique tokens to check against primary_token
 */
function fw_si_resolve_query_tokens_for_intent_check( array $query_tokens, ?array $index = null, string $query_string = '' ): array {
  $index = is_array( $index ) ? $index : [];
  $query_string = trim( $query_string );
  if ( $query_string === '' && ! empty( $query_tokens ) ) {
    $query_string = implode( ' ', $query_tokens );
  }

  $phrase_match = function_exists( 'fw_si_find_best_synonym_phrase_match' )
    ? fw_si_find_best_synonym_phrase_match( $query_string )
    : null;

  if ( is_array( $phrase_match ) && ! empty( $phrase_match['canonical'] ) ) {
    $check = $query_tokens;
    $check[] = $phrase_match['canonical'];
    return array_values( array_unique( $check ) );
  }

  // Debug: force fallback mode via filter (for testing)
  $force_fallback = apply_filters( 'fw_si_force_synonym_fallback', false );

  // Use precomputed expansion map if available (built at reindex time; not stored in plugin)
  $expansion_map = $index['_synonym_expansion'] ?? null;
  if ( ! $force_fallback && is_array( $expansion_map ) && ! empty( $expansion_map ) ) {
    $check = [];
    foreach ( $query_tokens as $qt ) {
      if ( isset( $expansion_map[ $qt ] ) ) {
        foreach ( $expansion_map[ $qt ] as $expanded ) {
          $check[] = $expanded;
        }
      } else {
        $check[] = $qt;
      }
    }
    return array_values( array_unique( $check ) );
  }

  // Fallback: live resolution (pre-P.1 behavior or when map missing)
  $check = $query_tokens;
  $map   = fw_si_get_synonym_map();
  if ( empty( $map ) || ! function_exists( 'fw_si_tokenize' ) ) {
    return array_values( array_unique( $check ) );
  }
  foreach ( $query_tokens as $qt ) {
    $check[] = $qt;
    foreach ( $map as $canonical => $phrases ) {
      if ( $qt === $canonical ) {
        $check[] = $canonical;
        break;
      }
      foreach ( $phrases as $phrase ) {
        $phrase_tokens = fw_si_tokenize( $phrase );
        if ( in_array( $qt, $phrase_tokens, true ) ) {
          $check[] = $canonical;
          break 2;
        }
      }
    }
  }
  return array_values( array_unique( $check ) );
}

/**
 * The same word written with or without a space or hyphen ("t shirt", "t-shirt", "tshirt"): not a synonym worth
 * telling the visitor about.
 *
 * @param string $a Phrase.
 * @param string $b Phrase.
 * @return bool
 */
function fw_si_synonym_is_same_word( string $a, string $b ): bool {
  $join = static function ( string $s ): string {
    return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s ) );
  };
  $a = $join( $a );
  $b = $join( $b );
  if ( $a === '' || $b === '' ) {
    return false;
  }
  return $a === $b || fw_si_tokenize( $a ) === fw_si_tokenize( $b );
}

/**
 * Get synonym match info for SERP display (e.g. "developer" synonym of "website").
 *
 * @param string $query User's search query.
 * @return array|null ['query' => string, 'canonical' => string] or null if no synonym match.
 */
function fw_si_get_synonym_match_for_display( string $query ): ?array {
  $match = fw_si_find_synonym_match_for_display( $query );
  if ( $match !== null && fw_si_synonym_is_same_word( (string) $match['query'], (string) $match['canonical'] ) ) {
    return null;
  }
  return $match;
}

/**
 * The first synonym the query matches, for fw_si_get_synonym_match_for_display().
 *
 * @param string $query User's search query.
 * @return array|null ['query' => string, 'canonical' => string] or null if no synonym match.
 */
function fw_si_find_synonym_match_for_display( string $query ): ?array {
  $query = trim( $query );
  if ( $query === '' || ! function_exists( 'fw_si_tokenize' ) ) {
    return null;
  }

  $phrase_match = fw_si_find_best_synonym_phrase_match( $query );
  if ( is_array( $phrase_match ) && ! empty( $phrase_match['phrase'] ) && ! empty( $phrase_match['canonical'] ) ) {
    return [
      'query'     => $phrase_match['phrase'],
      'canonical' => $phrase_match['canonical'],
    ];
  }

  $tokens = fw_si_tokenize( $query );
  $map    = fw_si_get_synonym_map();
  if ( empty( $map ) ) {
    return null;
  }
  foreach ( $tokens as $qt ) {
    foreach ( $map as $canonical => $phrases ) {
      if ( $qt === $canonical ) {
        return null;
      }
      foreach ( $phrases as $phrase ) {
        $phrase_norm = fw_si_normalize_synonym_query( $phrase );
        if ( $phrase_norm === '' ) {
          continue;
        }
        if ( str_contains( $phrase_norm, ' ' ) ) {
          continue;
        }
        $phrase_tokens = fw_si_tokenize( $phrase );
        if ( in_array( $qt, $phrase_tokens, true ) ) {
          return [ 'query' => $qt, 'canonical' => $canonical ];
        }
      }
    }
  }
  return null;
}

/**
 * Sanitize intent synonym definitions for storage (Settings API).
 * options.php omits disabled fields when Settings Lock is on — preserve the existing option in that case.
 *
 * @param mixed $v Raw POST value.
 * @return string
 */
function fw_si_sanitize_intent_synonyms_raw_option( $v ) {
  $key = 'fw_si_intent_synonyms_raw';
  $opt_page = fw_si_settings_option_page();
  if ( $opt_page === 'fw_si_settings' && ! fw_si_settings_post_has( $key ) ) {
    $existing = get_option( $key, '' );
    return is_string( $existing ) ? $existing : '';
  }

  if ( ! is_string( $v ) ) {
    return '';
  }

  $v = sanitize_textarea_field( $v );
  $v = str_replace( "\0", '', $v );
  // Guardrail: keep wp_options row bounded (synonyms are plain text / YAML-style).
  $max_bytes = 512 * 1024;
  if ( strlen( $v ) > $max_bytes ) {
    $v = substr( $v, 0, $max_bytes );
  }

  $lines = preg_split( '/\r\n|\r|\n/', $v );
  $out   = [];

  foreach ( $lines as $line ) {
    $line = str_replace( "\0", '', $line );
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
      $phrase = sanitize_text_field( trim( $m[1] ) );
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