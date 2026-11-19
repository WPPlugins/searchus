<?php
/**
 * Uninstall — remove plugin data when the plugin is deleted (Plugins > Delete).
 *
 * Runs only when WP_UNINSTALL_PLUGIN is defined (WordPress core when user deletes the plugin).
 * Does NOT run on: plugin Deactivate, Reactivate, or “Deactivate license” in settings — those
 * never wipe settings or analytics; license deactivate only clears key/plan and reindex flag.
 *
 * Covers: Search page, all fw_si_* options, fw_si_* transients, analytics custom tables,
 * and scheduled cron hooks (crawl tick, analytics retention, precache, scheduled reindex).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$fw_si_wp_load = dirname( __FILE__ ) . '/../../../wp-load.php';
if ( ! is_file( $fw_si_wp_load ) ) {
	$fw_si_wp_load = dirname( __FILE__ ) . '/../../../../wp-load.php';
}
if ( ! is_file( $fw_si_wp_load ) ) {
	return;
}
require_once $fw_si_wp_load; // required-files: dynamic -- WordPress core's wp-load.php, not a plugin file.

global $wpdb;

/**
 * Per-site cleanup (multisite: call inside switch_to_blog).
 */
function fw_si_uninstall_cleanup_site() {
	global $wpdb;

	// Cron hooks registered by the plugin (clear before dropping tables / options).
	$fw_si_cron_hooks = array(
		'fw_si_analytics_retention_cleanup',
		'fw_si_precache_daily',
		'fw_si_scheduled_reindex',
		'fw_si_crawl_tick',
		'fw_si_crawl_confirm_check',
		'fw_si_live_refresh_vocab',
		'fw_si_attribution_fetch',
		'fw_si_reindex_job_check',
	);
	foreach ( $fw_si_cron_hooks as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// 4.2a: Remove auto-created Search page and clear its options.
	$search_page_id = (int) get_option( 'fw_si_search_page_id', 0 );
	if ( $search_page_id > 0 ) {
		$post = get_post( $search_page_id );
		if ( $post && $post->post_type === 'page' ) {
			wp_delete_post( $search_page_id, true );
		}
	}
	delete_option( 'fw_si_search_page_id' );
	delete_option( 'fw_si_search_page_slug' );

	// An.2: Custom tables (must match analytics/analytics-schema.php suffixes).
	$table_hour_stats = $wpdb->prefix . 'fw_si_query_stats_hourly';
	$table_hour_click = $wpdb->prefix . 'fw_si_query_click_url_hourly';
	$table_stats      = $wpdb->prefix . 'fw_si_query_stats_daily';
	$table_click      = $wpdb->prefix . 'fw_si_query_click_url_daily';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall: drop plugin analytics tables only.
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table_hour_click ) . '`' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table_hour_stats ) . '`' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table_click ) . '`' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $table_stats ) . '`' );

	// All fw_si_* options — collect names first so we can invalidate the object cache.
	// Without cache invalidation, persistent caches (Redis on Kinsta) serve stale values
	// after reinstall, causing inflated "not indexed" counts and other display bugs.
	// Preserve fw_si_api_site_binding so reinstall reuses the same API identity.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: list fw_si_* options before delete.
	$fw_si_opt_names = $wpdb->get_col( $wpdb->prepare(
		"SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s",
		$wpdb->esc_like( 'fw_si_' ) . '%'
	) );
	if ( ! empty( $fw_si_opt_names ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Uninstall: bulk delete plugin options (keep site binding).
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM $wpdb->options WHERE option_name LIKE %s AND option_name != %s",
			$wpdb->esc_like( 'fw_si_' ) . '%',
			'fw_si_api_site_binding'
		) );
		foreach ( $fw_si_opt_names as $_opt ) {
			if ( $_opt === 'fw_si_api_site_binding' ) {
				continue;
			}
			wp_cache_delete( $_opt, 'options' );
		}
	}

	// Plugin transients (_transient_* / _transient_timeout_*).
	$trans_like     = '_transient_' . $wpdb->esc_like( 'fw_si_' ) . '%';
	$trans_to_like  = '_transient_timeout_' . $wpdb->esc_like( 'fw_si_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: list plugin transients.
	$fw_si_trans_names = $wpdb->get_col( $wpdb->prepare(
		"SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
		$trans_like, $trans_to_like
	) );
	if ( ! empty( $fw_si_trans_names ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Uninstall: delete transient option rows.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $trans_like ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $trans_to_like ) );
		foreach ( $fw_si_trans_names as $_tr ) {
			wp_cache_delete( $_tr, 'options' );
		}
	}

	// Belt-and-suspenders: flush the alloptions cache so autoloaded options don't persist.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: core multisite blog IDs only.
	$fw_si_blog_ids = $wpdb->get_col( "SELECT blog_id FROM $wpdb->blogs" );
	if ( is_array( $fw_si_blog_ids ) ) {
		foreach ( $fw_si_blog_ids as $fw_si_blog_id ) {
			$fw_si_blog_id = (int) $fw_si_blog_id;
			if ( $fw_si_blog_id < 1 ) {
				continue;
			}
			switch_to_blog( $fw_si_blog_id );
			fw_si_uninstall_cleanup_site();
			restore_current_blog();
		}
	}
} else {
	fw_si_uninstall_cleanup_site();
}
