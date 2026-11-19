<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Analytics DB schema: daily + hourly rollups, install/upgrade, compaction (An.2).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom analytics tables; dbDelta/DML have no WP API.

/**
 * Option key: analytics enabled (1 = on, 0 = off). When off, no writes and UI shows disabled message.
 */
if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ) {
	define( 'FW_SI_OPTION_ANALYTICS_ENABLED', 'fw_si_analytics_enabled' );
}

/**
 * Option key: retention days (30, 90, or 365). Cron deletes rows older than this.
 */
if ( ! defined( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS' ) ) {
	define( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS', 'fw_si_analytics_retention_days' );
}

/**
 * Option key: PHP timezone identifier override; empty string = use WordPress timezone.
 */
if ( ! defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) {
	define( 'FW_SI_OPTION_ANALYTICS_TIMEZONE', 'fw_si_analytics_timezone' );
}

/**
 * Whether main SERP analytics recording is explicitly enabled (fw_si_analytics_enabled).
 * Strict opt-in: only boolean true, integer 1, or string "1" count as on.
 * Do not treat "yes"/"on"/"true" as enabled — ship-config JSON and imports often use those.
 *
 * @param mixed $raw Value from get_option() or POST.
 */
function fw_si_analytics_opt_in_enabled( $raw ): bool {
	if ( is_array( $raw ) ) {
		$raw = end( $raw );
	}
	if ( is_string( $raw ) ) {
		$raw = trim( $raw );
	}
	return $raw === true || $raw === 1 || $raw === '1';
}

/**
 * Ensure the analytics option row exists and is on when missing (fresh install / reinstall).
 * Counts stay in this site's database; they feed Analytics and popular search suggestions.
 */
function fw_si_seed_analytics_enabled_default(): void {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ) {
		return;
	}
	$key = FW_SI_OPTION_ANALYTICS_ENABLED;
	// Option missing from DB: get_option( ..., null ) === null only for absent row.
	if ( get_option( $key, null ) !== null ) {
		return;
	}
	add_option( $key, '1', '', false );
	wp_cache_delete( $key, 'options' );
}

/**
 * One-time switch for installs from when Analytics shipped off: turn it on and show a notice once.
 * A saved "off" cannot be told apart from the old default, so every install that was off is switched.
 */
function fw_si_analytics_default_on_migrate(): void {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) || get_option( 'fw_si_analytics_default_on_v1', '' ) === '1' ) {
		return;
	}
	// Settings Lock blocks fw_si_* writes; this plugin upgrade step uses the same pass as activation.
	$was = ! empty( $GLOBALS['fw_si_plugin_activation'] );
	$GLOBALS['fw_si_plugin_activation'] = true;
	if ( ! fw_si_analytics_opt_in_enabled( get_option( FW_SI_OPTION_ANALYTICS_ENABLED, '0' ) ) ) {
		update_option( FW_SI_OPTION_ANALYTICS_ENABLED, '1', false );
		update_option( 'fw_si_analytics_default_on_notice', '1', false );
	}
	update_option( 'fw_si_analytics_default_on_v1', '1', true );
	if ( ! $was ) {
		unset( $GLOBALS['fw_si_plugin_activation'] );
	}
}

/**
 * Table name (without prefix): daily search aggregates (post-compaction / older than hourly window).
 */
if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) ) {
	define( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS', 'fw_si_query_stats_daily' );
}

/**
 * Table name (without prefix): daily per-URL clicks.
 */
if ( ! defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL' ) ) {
	define( 'FW_SI_ANALYTICS_TABLE_CLICK_URL', 'fw_si_query_click_url_daily' );
}

/**
 * Table name (without prefix): hourly search aggregates (last ~7 local calendar days).
 */
if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
	define( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY', 'fw_si_query_stats_hourly' );
}

/**
 * Table name (without prefix): hourly per-URL clicks.
 */
if ( ! defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) ) {
	define( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY', 'fw_si_query_click_url_hourly' );
}

/**
 * DB version for analytics schema; bump to run upgrade (An.2 = 4).
 */
define( 'FW_SI_ANALYTICS_DB_VERSION', 4 );

/**
 * Effective timezone for all analytics bucketing, compaction, and UI ranges.
 */
function fw_si_analytics_effective_timezone(): DateTimeZone {
	$raw = get_option( FW_SI_OPTION_ANALYTICS_TIMEZONE, '' );
	if ( ! is_string( $raw ) || $raw === '' ) {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}
	try {
		return new DateTimeZone( $raw );
	} catch ( Exception $e ) {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}
}

/**
 * Whether a non-empty analytics timezone override is set and differs from WordPress (offset at “now”).
 *
 * Uses offset comparison so equivalent zones (e.g. UTC vs +00:00) do not trigger a warning.
 */
function fw_si_analytics_timezone_override_differs_from_wp(): bool {
	$raw = get_option( FW_SI_OPTION_ANALYTICS_TIMEZONE, '' );
	if ( ! is_string( $raw ) || $raw === '' ) {
		return false;
	}
	try {
		$ot = new DateTimeZone( $raw );
		$wt = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$n  = new DateTimeImmutable( 'now' );
		return $ot->getOffset( $n ) !== $wt->getOffset( $n );
	} catch ( Exception $e ) {
		return false;
	}
}

/**
 * MD5 of normalized query (for hourly unique keys).
 */
function fw_si_analytics_query_hash( string $query ): string {
	$q = preg_replace( '/\s+/', ' ', trim( $query ) );
	return md5( $q );
}

/**
 * MD5 of broken_path (empty string hashes consistently).
 */
function fw_si_analytics_broken_path_hash( string $broken_path ): string {
	return md5( $broken_path );
}

/**
 * Current local calendar date (Y-m-d) for analytics, using effective timezone.
 *
 * @return string Y-m-d
 */
function fw_si_analytics_stat_date_for_now(): string {
	try {
		$tz = fw_si_analytics_effective_timezone();
		$d  = new DateTimeImmutable( 'now', $tz );
		return $d->format( 'Y-m-d' );
	} catch ( Exception $e ) {
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( 'Y-m-d' );
		}
		return gmdate( 'Y-m-d' );
	}
}

/**
 * Local calendar date at start of “today” minus N full days (effective timezone).
 *
 * @param int $days_back Non-negative. 0 = today’s date; 6 = first day of a 7-day inclusive window with today.
 * @return string Y-m-d
 */
function fw_si_analytics_local_date_start_of_today_minus_days( int $days_back ): string {
	$days_back = max( 0, $days_back );
	try {
		$tz = fw_si_analytics_effective_timezone();
		$d  = new DateTimeImmutable( 'today', $tz );
		if ( $days_back > 0 ) {
			$d = $d->sub( new DateInterval( 'P' . $days_back . 'D' ) );
		}
		return $d->format( 'Y-m-d' );
	} catch ( Exception $e ) {
		return gmdate( 'Y-m-d', strtotime( '-' . $days_back . ' days' ) );
	}
}

/**
 * Start of current local hour as UTC datetime string (mysql) + local calendar date for that bucket.
 *
 * @return array{stat_local_date:string,hour_start_utc:string}
 */
function fw_si_analytics_hour_bucket_for_now(): array {
	return fw_si_analytics_hour_bucket_for_time( time() );
}

/**
 * Hour bucket (site-local date and UTC hour start) for a Unix time.
 *
 * @param int $timestamp Unix time.
 * @return array{stat_local_date:string,hour_start_utc:string}
 */
function fw_si_analytics_hour_bucket_for_time( int $timestamp ): array {
	$tz = fw_si_analytics_effective_timezone();
	$now = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $tz );
	$h   = (int) $now->format( 'G' );
	$hour_start_local = $now->setTime( $h, 0, 0 );
	$utc              = $hour_start_local->setTimezone( new DateTimeZone( 'UTC' ) );
	return [
		'stat_local_date' => $hour_start_local->format( 'Y-m-d' ),
		'hour_start_utc'  => $utc->format( 'Y-m-d H:i:s' ),
	];
}

/**
 * Oldest local calendar date that still uses hourly storage (today − 6).
 */
function fw_si_analytics_hourly_window_floor_date(): string {
	return fw_si_analytics_local_date_start_of_today_minus_days( 6 );
}

/**
 * Local dates with stat_local_date <= this belong in daily-only after compaction (today − 7).
 */
function fw_si_analytics_compaction_cutoff_local_date(): string {
	return fw_si_analytics_local_date_start_of_today_minus_days( 7 );
}

/**
 * Create all analytics tables (CREATE TABLE IF NOT EXISTS).
 */
function fw_si_analytics_create_all_tables(): void {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();

	$table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS;
	$sql   = "CREATE TABLE IF NOT EXISTS $table (
		query varchar(191) NOT NULL,
		stat_date date NOT NULL,
		source varchar(20) NOT NULL DEFAULT 'search',
		broken_path varchar(191) NOT NULL DEFAULT '',
		search_count int unsigned NOT NULL DEFAULT 0,
		total_results_returned bigint unsigned NOT NULL DEFAULT 0,
		click_count int unsigned NOT NULL DEFAULT 0,
		zero_results_count int unsigned NOT NULL DEFAULT 0,
		last_searched_at datetime NOT NULL,
		PRIMARY KEY (query, stat_date, source, broken_path),
		KEY date_source (stat_date, source),
		KEY query_key (query(100))
	) $charset_collate;";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL; table name is $wpdb->prefix + constant only.
	$wpdb->query( $sql );

	$click_table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL;
	$sql_click   = "CREATE TABLE IF NOT EXISTS $click_table (
		query varchar(191) NOT NULL,
		stat_date date NOT NULL,
		source varchar(20) NOT NULL DEFAULT 'search',
		broken_path varchar(191) NOT NULL DEFAULT '',
		url_hash char(32) NOT NULL,
		click_url varchar(512) NOT NULL,
		click_count int unsigned NOT NULL DEFAULT 0,
		last_clicked_at datetime NOT NULL,
		PRIMARY KEY (query, stat_date, source, broken_path, url_hash),
		KEY date_source (stat_date, source),
		KEY query_key (query(100))
	) $charset_collate;";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL; table name is $wpdb->prefix + constant only.
	$wpdb->query( $sql_click );

	$hour = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY;
	$sqlh = "CREATE TABLE IF NOT EXISTS $hour (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		query_hash char(32) NOT NULL,
		query varchar(191) NOT NULL,
		broken_path_hash char(32) NOT NULL,
		broken_path varchar(191) NOT NULL DEFAULT '',
		stat_local_date date NOT NULL,
		hour_start_utc datetime NOT NULL,
		source varchar(20) NOT NULL DEFAULT 'search',
		search_count int unsigned NOT NULL DEFAULT 0,
		total_results_returned bigint unsigned NOT NULL DEFAULT 0,
		click_count int unsigned NOT NULL DEFAULT 0,
		zero_results_count int unsigned NOT NULL DEFAULT 0,
		last_searched_at datetime NOT NULL,
		PRIMARY KEY (id),
		UNIQUE KEY uq_hour (query_hash, source, broken_path_hash, hour_start_utc),
		KEY idx_hour_start (hour_start_utc),
		KEY idx_stat_local (stat_local_date, source)
	) $charset_collate;";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL; table name is $wpdb->prefix + constant only.
	$wpdb->query( $sqlh );

	$chour = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY;
	$sqlch = "CREATE TABLE IF NOT EXISTS $chour (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		query_hash char(32) NOT NULL,
		query varchar(191) NOT NULL,
		broken_path_hash char(32) NOT NULL,
		broken_path varchar(191) NOT NULL DEFAULT '',
		stat_local_date date NOT NULL,
		hour_start_utc datetime NOT NULL,
		source varchar(20) NOT NULL DEFAULT 'search',
		url_hash char(32) NOT NULL,
		click_url varchar(512) NOT NULL,
		click_count int unsigned NOT NULL DEFAULT 0,
		last_clicked_at datetime NOT NULL,
		PRIMARY KEY (id),
		UNIQUE KEY uq_chour (query_hash, source, broken_path_hash, url_hash, hour_start_utc),
		KEY idx_hour_start (hour_start_utc),
		KEY idx_stat_local (stat_local_date, source)
	) $charset_collate;";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL; table name is $wpdb->prefix + constant only.
	$wpdb->query( $sqlch );
}

/**
 * Drop all analytics tables (upgrade / reset).
 */
function fw_si_analytics_drop_all_tables(): void {
	global $wpdb;
	$tables = [
		$wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY,
		$wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY,
		$wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL,
		$wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS,
	];
	foreach ( $tables as $t ) {
		$safe = esc_sql( $t );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped identifier.
		$wpdb->query( "DROP TABLE IF EXISTS `{$safe}`" );
	}
}

/**
 * Upgrade analytics schema (An.2: fresh tables + hourly layer).
 */
function fw_si_analytics_run_upgrade( int $from_version ): void {
	fw_si_analytics_drop_all_tables();
	fw_si_analytics_create_all_tables();
	update_option( 'fw_si_analytics_db_version', FW_SI_ANALYTICS_DB_VERSION, false );
}

/**
 * Create analytics tables; upgrade when stored DB version is behind.
 */
function fw_si_analytics_install_tables(): void {
	$stored = (int) get_option( 'fw_si_analytics_db_version', 0 );
	if ( $stored < FW_SI_ANALYTICS_DB_VERSION ) {
		fw_si_analytics_run_upgrade( $stored );
		return;
	}
	if ( ! fw_si_analytics_table_exists() ) {
		fw_si_analytics_create_all_tables();
		update_option( 'fw_si_analytics_db_version', FW_SI_ANALYTICS_DB_VERSION, false );
	}
}

/**
 * Return true if the query stats daily table exists.
 */
function fw_si_analytics_table_exists(): bool {
	global $wpdb;
	$table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
}

/**
 * Merge hourly rows into daily for local dates <= compaction cutoff; delete merged hourly rows.
 */
function fw_si_analytics_run_compaction(): void {
	if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		return;
	}
	global $wpdb;
	$cutoff = fw_si_analytics_compaction_cutoff_local_date();
	$hour   = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY;
	$daily  = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS;

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Analytics table names are $wpdb->prefix + plugin constants; user data only in prepare() placeholders.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO `{$daily}` (query, stat_date, source, broken_path, search_count, total_results_returned, click_count, zero_results_count, last_searched_at)
			SELECT query, stat_local_date, source, broken_path,
				SUM(search_count), SUM(total_results_returned), SUM(click_count), SUM(zero_results_count), MAX(last_searched_at)
			FROM `{$hour}` WHERE stat_local_date <= %s
			GROUP BY query, stat_local_date, source, broken_path
			ON DUPLICATE KEY UPDATE
				search_count = search_count + VALUES(search_count),
				total_results_returned = total_results_returned + VALUES(total_results_returned),
				click_count = click_count + VALUES(click_count),
				zero_results_count = zero_results_count + VALUES(zero_results_count),
				last_searched_at = GREATEST(last_searched_at, VALUES(last_searched_at))",
			$cutoff
		)
	);

	if ( defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) && defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL' ) ) {
		$chour = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY;
		$cdaily = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$cdaily}` (query, stat_date, source, broken_path, url_hash, click_url, click_count, last_clicked_at)
				SELECT query, stat_local_date, source, broken_path, url_hash, click_url,
					SUM(click_count), MAX(last_clicked_at)
				FROM `{$chour}` WHERE stat_local_date <= %s
				GROUP BY query, stat_local_date, source, broken_path, url_hash, click_url
				ON DUPLICATE KEY UPDATE
					click_count = click_count + VALUES(click_count),
					last_clicked_at = GREATEST(last_clicked_at, VALUES(last_clicked_at))",
				$cutoff
			)
		);
	}

	$wpdb->query( $wpdb->prepare( "DELETE FROM `{$hour}` WHERE stat_local_date <= %s", $cutoff ) );
	if ( defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) ) {
		$chour = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY;
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$chour}` WHERE stat_local_date <= %s", $cutoff ) );
	}
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Run install on plugins_loaded so table exists before any write.
 */
add_action(
	'plugins_loaded',
	function (): void {
		if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) ) {
			return;
		}
		fw_si_analytics_install_tables();
	},
	5
);

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
