<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * FunnelWon Scoring Core — Portable scoring logic
 *
 * Pure logic: takes query tokens, candidates, index; returns ordered IDs with scores.
 * No HTTP, no WordPress. Reusable by API (copy or shared package).
 *
 * @package FunnelWon_Search
 */

/**
 * Default config values for scoring (used when caller does not supply overrides)
 */
function fw_si_scoring_core_defaults(): array {
  return [
    'intent_expansion_mode'    => 'balanced',
    'intent_match_floor'       => 0.7,
    'intent_fallback_mode'     => 'penalize',
    'multi_token_match_boost'   => 1.2,
    'primary_intent_query_boost' => 1.5,
    'url_segment_query_boost'   => 1.5,
    'media_type_multipliers'    => [
      'image'    => 0.2,
      'pdf'      => 1.0,
      'document' => 1.0,
      'video'    => 0.5,
      'audio'    => 0.5,
      'embed'    => 0.25,
    ],
    // Product-vertical only (items with meta.commerce.has_variant_attrs). Content/media ignore these.
    'commerce_variant_ranking'    => true,
    'commerce_coverage_exponent'  => 1.75,
    'commerce_type_miss_mode'     => 'penalize', // penalize | hide | off
    'commerce_type_miss_penalty'  => 0.05,
  ];
}

/**
 * Catalog type/modifier token sets from scoring config (built by API from product meta).
 *
 * @param array $cfg Scoring config.
 * @return array{0: array<string,bool>, 1: array<string,bool>} type_set, modifier_set
 */
function fw_si_scoring_commerce_vocab( array $cfg ): array {
  $type_set = [];
  $mod_set  = [];
  foreach ( (array) ( $cfg['commerce_type_tokens'] ?? [] ) as $t ) {
    $t = is_string( $t ) ? $t : '';
    if ( $t !== '' ) {
      $type_set[ $t ] = true;
    }
  }
  foreach ( (array) ( $cfg['commerce_modifier_tokens'] ?? [] ) as $t ) {
    $t = is_string( $t ) ? $t : '';
    if ( $t !== '' ) {
      $mod_set[ $t ] = true;
    }
  }
  return [ $type_set, $mod_set ];
}

/**
 * True when this candidate is a product with color/size/etc. attributes (ranking scope).
 *
 * @param array $data Index item.
 */
function fw_si_scoring_is_commerce_variant_product( array $data ): bool {
  if ( ( $data['vertical'] ?? '' ) !== 'product' ) {
    return false;
  }
  $meta = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : [];
  $c    = isset( $meta['commerce'] ) && is_array( $meta['commerce'] ) ? $meta['commerce'] : [];
  if ( ! empty( $c['has_variant_attrs'] ) ) {
    return true;
  }
  // Fallback: any stored commerce attribute tokens imply variant-style product.
  if ( ! empty( $c['modifier_tokens'] ) && is_array( $c['modifier_tokens'] ) ) {
    return true;
  }
  return false;
}

/**
 * Prefer product-type (category) tokens as primary_token; never let pure color/size win.
 *
 * @param array<string,float> $keywords Absolute keyword weights.
 * @param array               $meta     Item meta (may contain commerce).
 * @return string|null
 */
function fw_si_scoring_prefer_product_primary_token( array $keywords, array $meta ): ?string {
  if ( $keywords === [] ) {
    return null;
  }
  $c       = isset( $meta['commerce'] ) && is_array( $meta['commerce'] ) ? $meta['commerce'] : [];
  $type_set = [];
  $mod_set  = [];
  foreach ( (array) ( $c['type_tokens'] ?? [] ) as $t ) {
    if ( is_string( $t ) && $t !== '' && isset( $keywords[ $t ] ) ) {
      $type_set[ $t ] = true;
    }
  }
  foreach ( (array) ( $c['modifier_tokens'] ?? [] ) as $t ) {
    if ( is_string( $t ) && $t !== '' ) {
      $mod_set[ $t ] = true;
    }
  }
  $ordered = array_keys( $keywords );
  usort(
    $ordered,
    static function ( $a, $b ) use ( $keywords ) {
      $sa = (float) $keywords[ $a ];
      $sb = (float) $keywords[ $b ];
      if ( $sa === $sb ) {
        return strcmp( (string) $a, (string) $b );
      }
      return ( $sa > $sb ) ? -1 : 1;
    }
  );
  foreach ( $ordered as $tok ) {
    if ( isset( $type_set[ $tok ] ) ) {
      return (string) $tok;
    }
  }
  foreach ( $ordered as $tok ) {
    if ( ! isset( $mod_set[ $tok ] ) ) {
      return (string) $tok;
    }
  }
  return (string) $ordered[0];
}

/**
 * URL slug tokens for query-time segment boost (hyphenated slugs match each part).
 *
 * @param string $last_segment Lowercased last path segment.
 * @return list<string>
 */
function fw_si_scoring_url_segment_tokens( string $last_segment ): array {
  $last_segment = strtolower( trim( $last_segment ) );
  if ( $last_segment === '' ) {
    return [];
  }
  $tokens = [ $last_segment ];
  if ( strpos( $last_segment, '-' ) !== false ) {
    foreach ( explode( '-', $last_segment ) as $part ) {
      $part = strtolower( trim( $part ) );
      if ( $part !== '' && ! in_array( $part, $tokens, true ) ) {
        $tokens[] = $part;
      }
    }
  }
  return $tokens;
}

/**
 * True when query tokens align with the URL slug (multi-word queries need all tokens).
 *
 * @param list<string> $query_tokens
 * @param string       $last_segment
 */
function fw_si_scoring_query_tokens_match_url_segment( array $query_tokens, string $last_segment ): bool {
  if ( $query_tokens === [] || $last_segment === '' ) {
    return false;
  }
  $url_tokens = array_fill_keys( fw_si_scoring_url_segment_tokens( $last_segment ), true );
  $qts        = [];
  foreach ( $query_tokens as $qt ) {
    $qt = strtolower( trim( (string) $qt ) );
    if ( $qt !== '' ) {
      $qts[] = $qt;
    }
  }
  if ( $qts === [] ) {
    return false;
  }
  $phrase_slug = implode( '-', $qts );
  if ( isset( $url_tokens[ $phrase_slug ] ) ) {
    return true;
  }
  if ( count( $qts ) >= 2 ) {
    foreach ( $qts as $qt ) {
      if ( ! isset( $url_tokens[ $qt ] ) ) {
        return false;
      }
    }
    return true;
  }
  return isset( $url_tokens[ $qts[0] ] );
}

/**
 * Index-time primary intent for content pages (synonym phrase on page → canonical).
 *
 * @param array<string,float>     $keywords    Absolute keyword weights.
 * @param array<string,list>|null $synonym_map Optional synonym map.
 * @return string|null
 */
function fw_si_scoring_infer_content_primary_token( array $keywords, ?array $synonym_map = null ): ?string {
  if ( $keywords === [] ) {
    return null;
  }
  $page_tokens = array_fill_keys( array_keys( $keywords ), true );
  $map         = is_array( $synonym_map ) ? $synonym_map : ( function_exists( 'fw_si_get_synonym_map' ) ? fw_si_get_synonym_map() : [] );
  $best_canonical = null;
  $best_len       = -1;
  if ( ! empty( $map ) && function_exists( 'fw_si_tokenize' ) ) {
    foreach ( $map as $canonical => $phrases ) {
      $can = strtolower( trim( (string) $canonical ) );
      if ( $can === '' ) {
        continue;
      }
      foreach ( (array) $phrases as $phrase ) {
        if ( ! is_string( $phrase ) || $phrase === '' ) {
          continue;
        }
        $phrase_tokens = fw_si_tokenize( $phrase );
        if ( $phrase_tokens === [] ) {
          continue;
        }
        $all_present = true;
        foreach ( $phrase_tokens as $pt ) {
          if ( ! isset( $page_tokens[ $pt ] ) ) {
            $all_present = false;
            break;
          }
        }
        if ( ! $all_present ) {
          continue;
        }
        $phrase_norm = function_exists( 'fw_si_normalize_synonym_query' )
          ? fw_si_normalize_synonym_query( $phrase )
          : strtolower( trim( $phrase ) );
        $len = strlen( $phrase_norm );
        if ( $len > $best_len ) {
          $best_len       = $len;
          $best_canonical = $can;
        }
      }
    }
  }
  if ( $best_canonical !== null ) {
    return $best_canonical;
  }
  $ordered = array_keys( $keywords );
  usort(
    $ordered,
    static function ( $a, $b ) use ( $keywords ) {
      $sa = (float) $keywords[ $a ];
      $sb = (float) $keywords[ $b ];
      if ( $sa === $sb ) {
        return strcmp( (string) $a, (string) $b );
      }
      return ( $sa > $sb ) ? -1 : 1;
    }
  );
  return isset( $ordered[0] ) ? (string) $ordered[0] : null;
}

/**
 * Score and order candidates by relevance
 *
 * Pure logic: token gate, query-dependent score, boosts, media multiplier.
 * Returns ordered pid => score_data (with score, boosts, matches).
 *
 * @param array $query_tokens      Raw query tokens (for token gate, url segment)
 * @param array $intent_check_tokens Tokens for intent matching (synonym-expanded)
 * @param array $token_map         token => pid => 1 (for token gate)
 * @param array $items             pid => index_item (keywords, score, vertical, meta, primary_token, media_type)
 * @param array $config            Optional overrides (*_boost, media_type_multipliers, skip_token_gate)
 * @return array Ordered [pid => ['score' => float, 'score_original' => float, 'boosts' => [], 'matches' => []], ...]
 */
function fw_si_score_and_order(
  array $query_tokens,
  array $intent_check_tokens,
  array $token_map,
  array $items,
  array $config = []
): array {

  $cfg = array_merge( fw_si_scoring_core_defaults(), $config );
  $skip_token_gate = ! empty( $cfg['skip_token_gate'] );
  $media_multipliers = $cfg['media_type_multipliers'] ?? fw_si_scoring_core_defaults()['media_type_multipliers'];
  $expansion_mode = isset( $cfg['intent_expansion_mode'] ) ? (string) $cfg['intent_expansion_mode'] : 'balanced';
  $intent_match_floor = isset( $cfg['intent_match_floor'] ) ? (float) $cfg['intent_match_floor'] : 0.7;
  $intent_fallback_mode = isset( $cfg['intent_fallback_mode'] ) ? (string) $cfg['intent_fallback_mode'] : 'penalize';
  $is_wildcard = ! empty( $cfg['is_wildcard'] );
  $commerce_on = ! empty( $cfg['commerce_variant_ranking'] );
  [ $catalog_type, $catalog_mod ] = fw_si_scoring_commerce_vocab( $cfg );
  $coverage_exp = (float) ( $cfg['commerce_coverage_exponent'] ?? 1.75 );
  $type_miss_mode = (string) ( $cfg['commerce_type_miss_mode'] ?? 'penalize' );
  $type_miss_penalty = (float) ( $cfg['commerce_type_miss_penalty'] ?? 0.05 );

  // Query roles from catalog vocabulary only (no hard-coded fashion lists).
  $query_type_heads = [];
  $query_content_tokens = [];
  if ( $commerce_on && ! empty( $query_tokens ) ) {
    foreach ( $query_tokens as $qt ) {
      $qt = is_string( $qt ) ? $qt : '';
      if ( $qt === '' ) {
        continue;
      }
      if ( isset( $catalog_type[ $qt ] ) ) {
        $query_type_heads[ $qt ] = true;
      }
      // Content = type heads + non-modifier tokens (brands, models, activity words).
      if ( isset( $catalog_type[ $qt ] ) || ! isset( $catalog_mod[ $qt ] ) ) {
        $query_content_tokens[ $qt ] = true;
      }
    }
  }

  $results = [];

  foreach ( $items as $pid => $data ) {

    if ( empty( $data['keywords'] ) || empty( $data['score'] ) ) {
      continue;
    }

    // ---------- HARD TOKEN MATCH GATE (uses intent_check_tokens so synonym matches can pass in Strict/Aggressive) ----------
    if ( ! $skip_token_gate && ! empty( $intent_check_tokens ) ) {
      $has_match = false;
      foreach ( $intent_check_tokens as $qt ) {
        if ( isset( $token_map[ $qt ][ $pid ] ) ) {
          $has_match = true;
          break;
        }
      }
      if ( ! $has_match ) {
        continue;
      }
    }

    // Nested keywords.absolute = {token:weight} (legacy), else flat token→weight (API).
    // The ranking word "absolute" on a flat map is a number — do not treat it as the nested shape (KW-ABS).
    $keywords_absolute = [];
    if ( isset( $data['keywords'] ) && is_array( $data['keywords'] ) ) {
      $kw_raw = $data['keywords'];
      $nested = $kw_raw['absolute'] ?? null;
      if ( is_array( $nested ) ) {
        $keywords_absolute = $nested;
      } else {
        foreach ( $kw_raw as $tok => $w ) {
          if ( is_int( $w ) || is_float( $w ) || ( is_string( $w ) && is_numeric( $w ) ) ) {
            $keywords_absolute[ (string) $tok ] = (float) $w;
          }
        }
      }
    }

    // Tokens used for scoring and primary-intent boost (per-mode)
    if ( $expansion_mode === 'strict' ) {
      $tokens_for_item = $query_tokens;
    } elseif ( $expansion_mode === 'balanced' && function_exists( 'fw_si_resolve_intent_tokens' ) ) {
      $tokens_for_item = fw_si_resolve_intent_tokens( $query_tokens, $keywords_absolute );
    } else {
      $tokens_for_item = $intent_check_tokens;
    }

    // ---------- QUERY-DEPENDENT SCORE ----------
    $matched_tokens    = [];
    $matched_set       = [];
    $query_dependent_score = 0;
    if ( ! empty( $query_tokens ) && ! empty( $tokens_for_item ) ) {
      foreach ( $tokens_for_item as $check_token ) {
        if ( isset( $keywords_absolute[ $check_token ] ) ) {
          $query_dependent_score += (float) $keywords_absolute[ $check_token ];
          $matched_tokens[] = $check_token;
          $matched_set[ $check_token ] = true;
        }
      }
    }
    if ( $query_dependent_score <= 0 ) {
      // Wildcard "*" / show-all: use stored index score so order is meaningful. Else no match → tiny score so item shows at bottom.
      $query_dependent_score = $is_wildcard ? (float) $data['score'] : 0.0001;
    }

    // ---------- INTENT MATCH SCORE (P.7 / py-1.4) ----------
    $primary = $data['primary_token'] ?? null;
    $intent_match_score = 0.0;
    if ( $primary ) {
      if ( in_array( $primary, $tokens_for_item, true ) ) {
        $intent_match_score = 1.0;
      } elseif ( in_array( $primary, $intent_check_tokens, true ) ) {
        $intent_match_score = 1.0;
      }
    }

    $s = [
      'score'          => $query_dependent_score,
      'score_original' => $query_dependent_score,
      'boosts'         => [],
      'matches'        => $data['matches'] ?? [],
    ];

    // ---------- QUERY-TIME BOOSTS (all plans; weights from saved config) ----------
    $match_count = count( $matched_tokens );
    if ( $match_count >= 2 ) {
      $boost = (float) ( $cfg['multi_token_match_boost'] ?? 1.2 );
      $s['score'] *= $boost;
      $s['boosts'][] = [ 'type' => 'multi_token_match', 'factor' => $boost, 'when' => 'query', 'match_count' => $match_count ];
    }

    if ( ! empty( $query_tokens ) ) {
      if ( $primary && $intent_match_score >= $intent_match_floor ) {
        $boost = (float) ( $cfg['primary_intent_query_boost'] ?? 1.5 );
        $s['score'] *= $boost;
        $s['boosts'][] = [ 'type' => 'primary_intent', 'factor' => $boost, 'when' => 'query' ];
      }

      $url = $data['meta']['url'] ?? '';
      if ( $url !== '' && ( $data['vertical'] ?? 'content' ) === 'content' ) {
        $parsed = wp_parse_url( $url );
        $path   = is_array( $parsed ) ? ( $parsed['path'] ?? '' ) : '';
        $segments = array_filter( explode( '/', trim( $path, '/' ) ) );
        $last_segment = strtolower( (string) end( $segments ) );
        if ( $last_segment !== '' && fw_si_scoring_query_tokens_match_url_segment( $query_tokens, $last_segment ) ) {
          $boost = (float) ( $cfg['url_segment_query_boost'] ?? 1.5 );
          $s['score'] *= $boost;
          $s['boosts'][] = [ 'type' => 'url_segment', 'factor' => $boost, 'when' => 'query' ];
        }
      }
    }

    // ---------- MEDIA TYPE MULTIPLIER ----------
    if ( ( $data['vertical'] ?? '' ) === 'media' ) {
      $media_type = $data['media_type'] ?? 'image';
      $mult = isset( $media_multipliers[ $media_type ] ) ? (float) $media_multipliers[ $media_type ] : 0.2;
      $s['score'] *= $mult;
    }

    // ---------- COMMERCE VARIANT PRODUCTS ONLY (colors/sizes/etc.) ----------
    // Content, media, and products without variant attributes: unchanged path.
    if ( $commerce_on && ! $is_wildcard && fw_si_scoring_is_commerce_variant_product( $data ) ) {
      $meta = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : [];
      $c    = isset( $meta['commerce'] ) && is_array( $meta['commerce'] ) ? $meta['commerce'] : [];
      $item_types = [];
      foreach ( (array) ( $c['type_tokens'] ?? [] ) as $t ) {
        if ( is_string( $t ) && $t !== '' ) {
          $item_types[ $t ] = true;
        }
      }

      // Soft coverage on content tokens (excludes pure catalog modifiers like color/size when vocab known).
      if ( $query_content_tokens !== [] && $coverage_exp > 0 ) {
        $content_total = count( $query_content_tokens );
        $content_hit   = 0;
        foreach ( array_keys( $query_content_tokens ) as $ct ) {
          if ( isset( $matched_set[ $ct ] ) ) {
            $content_hit++;
          }
        }
        if ( $content_total > 0 ) {
          $coverage = $content_hit / $content_total;
          if ( $coverage < 1.0 ) {
            $factor = pow( max( $coverage, 0.0 ), $coverage_exp );
            if ( $factor < 1.0 ) {
              $s['score'] *= $factor;
              $s['boosts'][] = [
                'type'     => 'commerce_coverage',
                'factor'   => $factor,
                'when'     => 'query',
                'coverage' => $coverage,
              ];
            }
          }
        }
      }

      // Type head must match product category when query expresses a catalog type.
      if ( $query_type_heads !== [] && $type_miss_mode !== 'off' ) {
        $type_match = false;
        foreach ( array_keys( $query_type_heads ) as $th ) {
          if ( isset( $item_types[ $th ] ) || isset( $keywords_absolute[ $th ] ) ) {
            // Require category alignment when item published type_tokens; else keyword fallback.
            if ( $item_types !== [] ) {
              if ( isset( $item_types[ $th ] ) ) {
                $type_match = true;
                break;
              }
            } elseif ( isset( $keywords_absolute[ $th ] ) ) {
              $type_match = true;
              break;
            }
          }
        }
        if ( ! $type_match ) {
          if ( $type_miss_mode === 'hide' ) {
            continue;
          }
          // penalize
          $pen = $type_miss_penalty > 0 ? $type_miss_penalty : 0.05;
          $s['score'] *= $pen;
          $s['boosts'][] = [
            'type'   => 'commerce_type_miss',
            'factor' => $pen,
            'when'   => 'query',
          ];
        }
      }
    }

    // ---------- INTENT STRICTNESS FLOOR + FALLBACK (P.7 / py-1.4) ----------
    // Skip only when query is explicit wildcard "*"; otherwise 0.001 and penalize apply to everything.
    // R1-a: null/empty primary means undeclared — not an intent miss (no hide/×0.1).
    if ( ! $is_wildcard && $primary && $intent_match_score < $intent_match_floor ) {
      if ( $intent_fallback_mode === 'hide' ) {
        continue;
      }
      if ( $intent_fallback_mode === 'penalize' ) {
        $s['score'] *= 0.1;
      }
      // keyword: already skipped primary_intent boost above; no further change.
    }

    // min_score 0.001 for all verticals when not wildcard; only wildcard "*" allows all through.
    $min_score = ! $is_wildcard ? 0.001 : 0;
    if ( $s['score'] <= $min_score ) {
      continue;
    }

    $results[ $pid ] = $s;
  }

  uasort( $results, fn( $a, $b ) => $b['score'] <=> $a['score'] );

  return $results;
}

/**
 * Get ordered IDs only (convenience wrapper)
 *
 * @param array $scored_results Output from fw_si_score_and_order
 * @return array Ordered list of post IDs
 */
function fw_si_scoring_core_ordered_ids( array $scored_results ): array {
  return array_keys( $scored_results );
}
