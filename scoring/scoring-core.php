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
  ];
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

    $keywords_absolute = $data['keywords']['absolute'] ?? [];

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
    $query_dependent_score = 0;
    if ( ! empty( $query_tokens ) && ! empty( $tokens_for_item ) ) {
      foreach ( $tokens_for_item as $check_token ) {
        if ( isset( $keywords_absolute[ $check_token ] ) ) {
          $query_dependent_score += (float) $keywords_absolute[ $check_token ];
          $matched_tokens[] = $check_token;
        }
      }
    }
    if ( $query_dependent_score <= 0 ) {
      // Wildcard "*" / show-all: use stored index score so order is meaningful. Else no match → tiny score so item shows at bottom.
      $query_dependent_score = $is_wildcard ? (float) $data['score'] : 0.0001;
    }

    // ---------- INTENT MATCH SCORE (P.7 / py-1.4) ----------
    // Option A: 1.0 if page primary_token is in tokens_for_item, else 0.0. Used for strictness floor + fallback.
    $primary = $data['primary_token'] ?? null;
    $intent_match_score = ( $primary && in_array( $primary, $tokens_for_item, true ) ) ? 1.0 : 0.0;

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
      if ( $primary && in_array( $primary, $tokens_for_item, true ) && $intent_match_score >= $intent_match_floor ) {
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
        if ( $last_segment !== '' ) {
          foreach ( $query_tokens as $qt ) {
            if ( strtolower( (string) $qt ) === $last_segment ) {
              $boost = (float) ( $cfg['url_segment_query_boost'] ?? 1.5 );
              $s['score'] *= $boost;
              $s['boosts'][] = [ 'type' => 'url_segment', 'factor' => $boost, 'when' => 'query' ];
              break;
            }
          }
        }
      }
    }

    // ---------- MEDIA TYPE MULTIPLIER ----------
    if ( ( $data['vertical'] ?? '' ) === 'media' ) {
      $media_type = $data['media_type'] ?? 'image';
      $mult = isset( $media_multipliers[ $media_type ] ) ? (float) $media_multipliers[ $media_type ] : 0.2;
      $s['score'] *= $mult;
    }

    // ---------- INTENT STRICTNESS FLOOR + FALLBACK (P.7 / py-1.4) ----------
    // Skip only when query is explicit wildcard "*"; otherwise 0.001 and penalize apply to everything.
    if ( ! $is_wildcard && $intent_match_score < $intent_match_floor ) {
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
