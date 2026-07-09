<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * FunnelWon Scoring Pipeline
 *
 * Canonical scoring order orchestrator.
 * This file defines the execution order ONLY.
 * Individual scoring logic lives in signal files.
 */

/**
 * Run the full scoring pipeline for a result
 *
 * @param string|int $pid
 * @param array      $score_data  Output from token scoring
 * @param array      $context     Query + page context
 * @return array
 */
define( 'FW_SI_DISPLAY_SCALE', 1000 );

function fw_si_run_scoring_pipeline( $pid, array $score_data, array $context ): array {

    $score = $score_data['score'];
    if ( isset( $score_data['display'] ) && is_numeric( $score_data['display'] ) ) {
      // upstream display values are ignored by design
    }

    // Pipeline owns display scaling
    $display = (float) $score;

    $debug = $score_data['_debug'] ?? [];

  /*
   * =====================================================
   * 1. TOKEN SCORE (already applied)
   * =====================================================
   * No-op here. This is the baseline.
   */

  /*
   * =====================================================
   * 2. PAGE TYPE MULTIPLIER
   * =====================================================
   */
  if ( ! empty( $context['page_type_multiplier'] ) ) {
    $before = $score;
    $score   *= $context['page_type_multiplier'];
    $display *= $context['page_type_multiplier'];

    $debug['page_type'] = [
      'multiplier'   => $context['page_type_multiplier'],
      'score_before' => $before,
      'score_after'  => $score,
    ];
  }

   /*
   * =====================================================
   * 4. AUTHORITY (PIPELINE-OWNED)
   * =====================================================
   */
  if ( function_exists( 'fw_si_get_topic_authority_multiplier' ) ) {

    [ $authority_multiplier, $authority_debug ] =
      fw_si_get_topic_authority_multiplier( $pid, $context );

    if ( is_numeric( $authority_multiplier ) ) {
      $before = $score;
      $score   *= $authority_multiplier;
      $display *= $authority_multiplier;

      $debug['authority'] = [
        'multiplier'   => $authority_multiplier,
        'score_before' => $before,
        'score_after'  => $score,
        'signals'      => $authority_debug,
      ];
    }
  }

  /*
   * =====================================================
   * FINAL
   * =====================================================
   */
      return [
          'score'   => round( $score, 6 ),
          'display' => round( $score * FW_SI_DISPLAY_SCALE, 2 ),
          'matches' => $score_data['matches'] ?? [],
          '_debug'  => $debug,
        ];
}