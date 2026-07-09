<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Determine topic authority multiplier for a page
 *
 * @param int|string $pid
 * @param array $context  Scoring context (query_tokens, page_keywords, etc.)
 * @return array [ multiplier, debug ]
 */
function fw_si_get_topic_authority_multiplier(
      $pid,
      array $context
    ): array {

  $multiplier = 1.0;
  $debug = [];
  $query_tokens  = $context['query_tokens']  ?? [];
  $page_keywords = $context['page_keywords'] ?? [];

  // Only applies to content (never media)
  if ( ! is_int( $pid ) ) {
    return [ 1.0, null ];
  }

  // --- URL TOKEN MATCH ---
  $url_data   = fw_si_get_url_tokens_with_weight( $pid );
  $url_tokens = $url_data['tokens'] ?? [];
  $url_match = array_intersect( $query_tokens, $url_tokens );

  if ( ! empty( $url_match ) ) {
    $multiplier += 0.75;
    $debug['url_match'] = $url_match;
  }

  // --- TITLE TOKEN MATCH ---
  $title_tokens = fw_si_extract_title_tokens( $pid );
  $title_match = array_intersect( $query_tokens, $title_tokens );

  if ( ! empty( $title_match ) ) {
    $multiplier += 0.75;
    $debug['title_match'] = $title_match;
  }

  // --- KEYWORD DOMINANCE ---
  $top_keywords = array_slice(
    array_keys( $page_keywords ),
    0,
    5,
    true
  );

  $dominant_match = array_intersect( $query_tokens, $top_keywords );

  if ( ! empty( $dominant_match ) ) {
    $multiplier += 0.5;
    $debug['keyword_dominance'] = $dominant_match;
  }

  return [
    min( $multiplier, 3.0 ), // hard cap
    $debug
  ];
}