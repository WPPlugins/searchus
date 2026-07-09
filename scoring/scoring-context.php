<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Scoring Context Builder
 *
 * Normalizes all inputs used by the scoring pipeline.
 * This file contains ZERO scoring logic.
 */

/**
 * Build scoring context for a single result
 *
 * @param string|int $pid
 * @param array      $score_data
 * @param array      $query_tokens
 * @param array      $data
 * @return array
 */
function fw_si_build_scoring_context(
  $pid,
  array $score_data,
  array $query_tokens,
  array $data
): array {

  $context = [
    // --- identity ---
    'pid'        => $pid,
    'vertical'   => $data['vertical'] ?? 'content',
    'is_media'   => ( $data['vertical'] ?? 'content' ) === 'media',

    // --- query ---
    'query_tokens' => $query_tokens,

  ];

  return $context;
}