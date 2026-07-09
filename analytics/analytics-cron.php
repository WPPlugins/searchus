<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * WP-Cron: daily retention cleanup for analytics tables.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron hook name for analytics retention.
 */
if ( ! defined( 'FW_SI_ANALYTICS_CRON_RETENTION' ) ) {
	define( 'FW_SI_ANALYTICS_CRON_RETENTION', 'fw_si_analytics_retention_cleanup' );
}

/**
 * Schedule daily cron on plugin load if not already scheduled.
 */
add_action( 'plugins_loaded', function (): void {
	if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) ) {
		return;
	}
	if ( wp_next_scheduled( FW_SI_ANALYTICS_CRON_RETENTION ) ) {
		return;
	}
	wp_schedule_event( time(), 'daily', FW_SI_ANALYTICS_CRON_RETENTION );
}, 20 );

/**
 * Compact hourly → daily, then delete daily rows older than retention.
 */
add_action( FW_SI_ANALYTICS_CRON_RETENTION, function (): void {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS' ) || ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) ) {
		return;
	}
	if ( function_exists( 'fw_si_analytics_run_compaction' ) ) {
		fw_si_analytics_run_compaction();
	}
	$days = (int) get_option( FW_SI_OPTION_ANALYTICS_RETENTION_DAYS, 90 );
	if ( $days < 1 ) {
		$days = 90;
	}
	$cutoff = fw_si_analytics_local_date_start_of_today_minus_days( $days );
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron retention on plugin analytics tables.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS ) . '` WHERE stat_date < %s',
			$cutoff
		)
	);
	if ( defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM `' . esc_sql( $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL ) . '` WHERE stat_date < %s',
				$cutoff
			)
		);
	}
} );
