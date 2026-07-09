<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Execute an internal search query. Search runs on API only; no in-plugin index.
 * Retained for signature compatibility; callers use API for results.
 *
 * @param string $query   Search query string.
 * @param array  $options Optional. ['all_views' => true] = skip view filter.
 * @return array Grouped results by vertical (empty).
 */
function fw_si_run_query( string $query, array $options = [] ): array {
  return [];
}
