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
 * Build precomputed synonym expansion map for query-time lookup.
 * Maps every token (canonical or phrase-derived) to its full expanded set.
 *
 * Example: "developer" maps to ["developer", "website"] if "developer" is a phrase synonym of "website".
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
    // Canonical expands to itself
    if ( ! isset( $expansion[ $canonical ] ) ) {
      $expansion[ $canonical ] = [ $canonical ];
    } elseif ( ! in_array( $canonical, $expansion[ $canonical ], true ) ) {
      $expansion[ $canonical ][] = $canonical;
    }

    // Each phrase token expands to include the canonical
    foreach ( $phrases as $phrase ) {
      $phrase_tokens = fw_si_tokenize( $phrase );
      foreach ( $phrase_tokens as $pt ) {
        if ( $pt === '' ) {
          continue;
        }
        if ( ! isset( $expansion[ $pt ] ) ) {
          $expansion[ $pt ] = [ $pt ];
        }
        if ( ! in_array( $canonical, $expansion[ $pt ], true ) ) {
          $expansion[ $pt ][] = $canonical;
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

  // BALANCED: only expand if no direct match
  if ( $mode === 'balanced' ) {
    foreach ( $tokens as $t ) {
      if ( isset( $keywords[ $t ] ) ) {
        return $tokens;
      }
    }
  }

  // AGGRESSIVE or BALANCED fallback
  $resolved = [];

  foreach ( $tokens as $t ) {
    $matched = false;

    foreach ( $map as $canonical => $phrases ) {

      if ( $t === $canonical ) {
        $resolved[] = $canonical;
        $matched = true;
        break;
      }

      foreach ( $phrases as $phrase ) {
        if ( in_array( $t, fw_si_tokenize( $phrase ), true ) ) {
          $resolved[] = $canonical;
          $matched = true;
          break 2;
        }
      }
    }

    if ( ! $matched ) {
      $resolved[] = $t;
    }
  }

  return array_values( array_unique( $resolved ) );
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
 * @return array Unique tokens to check against primary_token
 */
function fw_si_resolve_query_tokens_for_intent_check( array $query_tokens, ?array $index = null ): array {
  $index = is_array( $index ) ? $index : [];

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
 * Get synonym match info for SERP display (e.g. "developer" synonym of "website").
 *
 * @param string $query User's search query.
 * @return array|null ['query' => string, 'canonical' => string] or null if no synonym match.
 */
function fw_si_get_synonym_match_for_display( string $query ): ?array {
  $query = trim( $query );
  if ( $query === '' || ! function_exists( 'fw_si_tokenize' ) ) {
    return null;
  }
  $tokens = fw_si_tokenize( $query );
  $map = fw_si_get_synonym_map();
  if ( empty( $map ) ) {
    return null;
  }
  foreach ( $tokens as $qt ) {
    foreach ( $map as $canonical => $phrases ) {
      if ( $qt === $canonical ) {
        return null;
      }
      foreach ( $phrases as $phrase ) {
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