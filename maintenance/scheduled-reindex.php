<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Scheduled reindex (F1.2c). Cron runs for all plans; reindex quota is enforced by the SearchUs API.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'FW_SI_SCHEDULED_REINDEX_HOOK', 'fw_si_scheduled_reindex' );

/**
 * Cron handler: run full reindex when not already running.
 */
add_action( FW_SI_SCHEDULED_REINDEX_HOOK, function () {

  $running = get_option( 'fw_si_reindex_running', false );
  if ( $running ) {
    $started = (int) get_option( 'fw_si_reindex_started_at', 0 );
    if ( $started > 0 && ( time() - $started ) > 15 * 60 ) {
      delete_option( 'fw_si_reindex_running' );
      delete_option( 'fw_si_reindex_started_at' );
    } else {
      return;
    }
  }

  if ( function_exists( 'fw_si_extend_time_limit_for_batch' ) ) {
    fw_si_extend_time_limit_for_batch();
  }
  if ( function_exists( 'ignore_user_abort' ) ) {
    // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
    ignore_user_abort( true );
  }

  if ( function_exists( 'fw_si_execute_full_reindex' ) ) {
    fw_si_execute_full_reindex();
  }
} );

/**
 * Schedule daily reindex if not already scheduled.
 */
function fw_si_schedule_reindex_cron() {
  if ( wp_next_scheduled( FW_SI_SCHEDULED_REINDEX_HOOK ) ) {
    return;
  }
  wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', FW_SI_SCHEDULED_REINDEX_HOOK );
}

/**
 * Unschedule reindex cron (deactivation).
 */
function fw_si_unschedule_reindex_cron() {
  wp_clear_scheduled_hook( FW_SI_SCHEDULED_REINDEX_HOOK );
}

add_action( 'init', 'fw_si_schedule_reindex_cron', 20 );

register_deactivation_hook( FW_SI_PLUGIN_DIR . '/fw-search-indexer.php', 'fw_si_unschedule_reindex_cron' );
