<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Deduplicate media results by parent.
 * Keeps highest-scoring media per parent.
 */
// Legacy helper ? not used when parent clustering is enabled
function fw_si_dedupe_media_by_parent( array $items ): array {

  $by_parent = [];

  foreach ( $items as $id => $row ) {

    $parent = $row['meta']['parent']
      ?? $row['meta']['post_parent']
      ?? null;

    // If no parent, keep as-is
    if ( ! $parent ) {
      $by_parent[ $id ] = $row;
      continue;
    }

    // Keep highest scoring media per parent
    if (
      ! isset( $by_parent[ $parent ] ) ||
      $row['score'] > $by_parent[ $parent ]['score']
    ) {
      $by_parent[ $parent ] = $row;
    }
  }

  return $by_parent;
}


/**
 * Group search results by vertical and apply per-vertical caps
 *
 * @param array $results Flat array of scored results
 * @return array Grouped results keyed by vertical
 */
function fw_si_group_results_by_vertical( array $results ) {

  if ( empty( $results ) ) {
    return [];
  }

  /**
   * Debug-only ALL view override
   * Requires:
   * - SearchUs Dev Tools companion plugin
   * - fw_si_search_test
   * - debug=1
   * - view=all
   * - admin capability
   */
  // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Dev Tools debug facet only; requires manage_options below.
  $is_debug_all =
      function_exists( 'fw_si_dev_tools_plugin_loaded' ) &&
      fw_si_dev_tools_plugin_loaded() &&
      isset( $_GET['fw_si_search_test'], $_GET['debug'] ) &&
      sanitize_key( wp_unslash( (string) $_GET['debug'] ) ) === '1' &&
      fw_si_get_serp_view() === 'all' &&
      current_user_can( 'manage_options' );
  // phpcs:enable WordPress.Security.NonceVerification.Recommended

  // Same source as query-engine and search-results (SERP > Layout > Max Results Per Type)
  $serp_caps     = function_exists( 'fw_si_get_serp_result_caps' ) ? fw_si_get_serp_result_caps() : null;
  $vertical_caps = $serp_caps !== null
    ? [
        'content' => $serp_caps['content_cap'],
        'media'   => $serp_caps['media_cap'],
        'product' => $serp_caps['product_cap'],
        'other'   => $serp_caps['content_cap'],
      ]
    : [
        'content' => 10,
        'media'   => fw_si_is_media_view() ? 24 : 12,
        'product' => 8,
        'other'   => 5,
      ];

  $grouped = [];

  foreach ( $results as $pid => $row ) {

    $vertical = $row['vertical'] ?? 'content';

    // Skip vertical blocking ONLY in debug ALL view
    if ( ! $is_debug_all ) {

      // Block media in default ALL view
      if ( $vertical === 'media' && fw_si_is_all_view() ) {
          continue;
        }

      // Block content in MEDIA view
      if ( $vertical === 'content' && fw_si_is_media_view() ) {
          continue;
        }
    }

    if ( ! isset( $grouped[ $vertical ] ) ) {
      $grouped[ $vertical ] = [];
    }

    $grouped[ $vertical ][ $pid ] = $row;
  }

  // Apply caps per vertical
  foreach ( $grouped as $vertical => $items ) {

    // STEP 1: Sort this vertical by score (DESC)
    uasort(
      $items,
      fn( $a, $b ) => $b['score'] <=> $a['score']
    );

    /**
     * =====================================================
     * MEDIA DEDUPLICATION + PARENT CLUSTERING
     * =====================================================
     * Per-parent cap from Inclusion → Media Per Page (0 = unlimited).
     * Skipped in debug ALL view so all indexed media appears.
     */
    $per_parent_cap = (int) get_option( 'fw_si_media_per_parent_cap', 4 );
    if ( $vertical === 'media' && ! $is_debug_all && $per_parent_cap > 0 ) {

      $clustered = [];

      foreach ( $items as $id => $row ) {

        $parent = $row['meta']['parent']
          ?? $row['parent']
          ?? 'global';

        if ( ! isset( $clustered[ $parent ] ) ) {
          $clustered[ $parent ] = [];
        }

        if ( count( $clustered[ $parent ] ) >= $per_parent_cap ) {
          continue;
        }

        $clustered[ $parent ][ $id ] = $row;
      }

      $items = [];
      foreach ( $clustered as $group ) {
        foreach ( $group as $id => $row ) {
          $items[ $id ] = $row;
        }
      }
    }

    // Skip caps ONLY in debug ALL view
    if ( ! $is_debug_all ) {

      $cap = $vertical_caps[ $vertical ] ?? $vertical_caps['other'];

      // STEP 2: Apply cap AFTER sorting
      if ( count( $items ) > $cap ) {
        $items = array_slice(
          $items,
          0,
          $cap,
          true
        );
      }
    }

    // STEP 3: Write back to grouped
    $grouped[ $vertical ] = $items;
  }

  return $grouped;
}