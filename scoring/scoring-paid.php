<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Paid scoring — full pipeline (intent, authority, multipliers).
 *
 * Wrapper around fw_si_run_scoring_pipeline for clear Free vs Paid branching.
 * Later: may call API instead of local pipeline.
 *
 * @param string|int $pid
 * @param array      $score_data
 * @param array      $context
 * @return array
 */
function fw_si_run_paid_scoring( $pid, array $score_data, array $context ): array {
  if ( ! function_exists( 'fw_si_run_scoring_pipeline' ) ) {
    return $score_data;
  }
  return fw_si_run_scoring_pipeline( $pid, $score_data, $context );
}
