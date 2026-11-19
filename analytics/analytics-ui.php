<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Analytics admin UI: enable toggle, retention, time filters, tables (main + Smart 404s).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clear analytics timezone override (use WordPress Settings → General).
 */
add_action(
	'admin_post_fw_si_analytics_use_wp_timezone',
	function (): void {
		check_admin_referer( 'fw_si_analytics_use_wp_tz' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'searchus' ) );
		}
		if ( defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) {
			update_option( FW_SI_OPTION_ANALYTICS_TIMEZONE, '', false );
		}
		$ref = wp_get_referer();
		wp_safe_redirect( $ref ? $ref : admin_url() );
		exit;
	}
);

/**
 * One-time notice after Analytics was switched on for an existing install.
 */
add_action( 'admin_notices', function (): void {
	if ( get_option( 'fw_si_analytics_default_on_notice', '' ) !== '1' || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check for where the notice shows.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( $page !== 'searchus' ) {
		return;
	}
	$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_dismiss_analytics_on_notice' ), 'fw_si_dismiss_analytics_on_notice' );
	echo '<div class="notice notice-info"><p>';
	esc_html_e( 'SearchUs Analytics is now on. Search counts are stored in this site’s database only and are never sent to SearchUs. They power the Analytics tab and popular search suggestions. You can turn Analytics off any time in the Analytics tab.', 'searchus' );
	echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'searchus' ) . '</a>';
	echo '</p></div>';
} );

add_action(
	'admin_post_fw_si_dismiss_analytics_on_notice',
	function (): void {
		check_admin_referer( 'fw_si_dismiss_analytics_on_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'searchus' ) );
		}
		delete_option( 'fw_si_analytics_default_on_notice' );
		$ref = wp_get_referer();
		wp_safe_redirect( $ref ? $ref : admin_url( 'admin.php?page=searchus' ) );
		exit;
	}
);

/**
 * Register analytics options (allowed to save when settings form is submitted).
 */
add_action( 'admin_init', function (): void {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) || ! defined( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS' ) ) {
		return;
	}
	register_setting( 'fw_si_settings', FW_SI_OPTION_ANALYTICS_ENABLED, [
		'type'              => 'string',
		'sanitize_callback' => function ( $v ) {
			// options.php may omit keys when controls are disabled or truncated POST. Never coerce missing → off (wipes on every save).
			if ( fw_si_settings_option_page() === 'fw_si_settings' ) {
				if ( ! fw_si_settings_post_has( 'fw_si_analytics_enabled' ) ) {
					$cur = get_option( FW_SI_OPTION_ANALYTICS_ENABLED, '0' );
					$out = ( function_exists( 'fw_si_analytics_opt_in_enabled' ) && fw_si_analytics_opt_in_enabled( $cur ) ) ? '1' : '0';
				} else {
					$raw = sanitize_text_field( fw_si_settings_post_scalar_string( 'fw_si_analytics_enabled', '0' ) );
					$out = ( function_exists( 'fw_si_analytics_opt_in_enabled' ) && fw_si_analytics_opt_in_enabled( $raw ) ) ? '1' : '0';
				}
			} else {
				$out = ( function_exists( 'fw_si_analytics_opt_in_enabled' ) && fw_si_analytics_opt_in_enabled( $v ) ) ? '1' : '0';
			}
			return $out;
		},
		'default' => '1',
	] );
	register_setting( 'fw_si_settings', FW_SI_OPTION_ANALYTICS_RETENTION_DAYS, [
		'type'              => 'integer',
		'sanitize_callback' => function ( $v ) {
			$v = (int) $v;
			if ( in_array( $v, [ 30, 90, 365 ], true ) ) {
				return $v;
			}
			return 90;
		},
		'default' => 90,
	] );
	register_setting( 'fw_si_settings', 'fw_si_analytics_include_smart404', [
		'type'              => 'boolean',
		'sanitize_callback' => function ( $v ) {
			if ( fw_si_settings_option_page() === 'fw_si_settings' && ! fw_si_settings_post_has( 'fw_si_analytics_include_smart404' ) ) {
				$out = (bool) get_option( 'fw_si_analytics_include_smart404', false );
			} else {
				$out = (bool) $v;
			}
			return $out;
		},
		'default' => false,
	] );
	if ( defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) {
		register_setting( 'fw_si_settings', FW_SI_OPTION_ANALYTICS_TIMEZONE, [
			'type'              => 'string',
			'sanitize_callback' => function ( $v ) {
				if ( ! is_string( $v ) ) {
					return '';
				}
				$v = trim( $v );
				if ( $v === '' ) {
					return '';
				}
				try {
					new DateTimeZone( $v );
					return $v;
				} catch ( Exception $e ) {
					return '';
				}
			},
			'default' => '',
		] );
	}
}, 5 );

/**
 * Range slugs allowed for the given retention (presets cannot exceed stored history).
 *
 * @param int $retention_days 30, 90, or 365.
 * @return string[] e.g. [ 'today', '7d', '30d' ] or with '90d' / '365d' appended.
 */
function fw_si_analytics_allowed_range_slugs( int $retention_days ): array {
	if ( ! in_array( $retention_days, [ 30, 90, 365 ], true ) ) {
		$retention_days = 90;
	}
	$out = [ 'today', '7d', '30d' ];
	if ( $retention_days >= 90 ) {
		$out[] = '90d';
	}
	if ( $retention_days >= 365 ) {
		$out[] = '365d';
	}
	return $out;
}

/**
 * Map legacy or invalid range slugs; clamp to allowed list for retention.
 */
function fw_si_analytics_normalize_range_slug( string $range, int $retention_days ): string {
	$allowed = fw_si_analytics_allowed_range_slugs( $retention_days );
	if ( $range === 'month' ) {
		$range = '30d';
	}
	if ( $range === 'all' ) {
		return $allowed[ count( $allowed ) - 1 ];
	}
	if ( in_array( $range, $allowed, true ) ) {
		return $range;
	}
	return $allowed[ count( $allowed ) - 1 ];
}

/**
 * Get date range from slug, capped by data retention (oldest kept stat_date).
 *
 * All boundaries use the analytics effective timezone (override or WordPress Settings → General).
 * Presets are inclusive calendar-day spans—not rolling 24-hour windows.
 *
 * @param string $range         today|7d|30d|90d|365d (legacy: month→30d, all→widest allowed).
 * @param int    $retention_days Stored option 30, 90, or 365.
 * @return array{0: string, 1: string} [ Y-m-d from, Y-m-d to ] (site-local calendar dates).
 */
function fw_si_analytics_date_range( string $range, int $retention_days ): array {
	$today = fw_si_analytics_local_date_start_of_today_minus_days( 0 );
	if ( ! in_array( $retention_days, [ 30, 90, 365 ], true ) ) {
		$retention_days = 90;
	}
	$range = fw_si_analytics_normalize_range_slug( sanitize_key( $range ), $retention_days );
	// Matches retention cron: delete rows with stat_date before this local calendar date.
	$oldest_kept = fw_si_analytics_local_date_start_of_today_minus_days( (int) $retention_days );

	switch ( $range ) {
		case 'today':
			$from = $today;
			break;
		case '7d':
			$from = fw_si_analytics_local_date_start_of_today_minus_days( 6 );
			break;
		case '30d':
			$from = fw_si_analytics_local_date_start_of_today_minus_days( 29 );
			break;
		case '90d':
			$from = fw_si_analytics_local_date_start_of_today_minus_days( 89 );
			break;
		case '365d':
			$from = fw_si_analytics_local_date_start_of_today_minus_days( 364 );
			break;
		default:
			$from = $today;
	}

	if ( $from < $oldest_kept ) {
		$from = $oldest_kept;
	}

	return [ $from, $today ];
}

/**
 * Merge stat rows into $by_key (query + broken_path); collapses rare duplicate source rows.
 *
 * @param array<string, array{query:string,broken_path:string,searches:int,results:int,clicks:int,zeros:int}> $by_key
 * @param array<int, array<string, mixed>> $rows
 * @param array<string, array{searches:int,clicks:int}> $source_totals Optional per-source searches/clicks.
 */
function fw_si_analytics_stats_merge_rows( array &$by_key, array $rows, array &$source_totals = [] ): void {
	foreach ( $rows as $row ) {
		$q = (string) ( $row['query'] ?? '' );
		if ( $q === '' ) {
			continue;
		}
		$src = (string) ( $row['source'] ?? '' );
		if ( ! isset( $source_totals[ $src ] ) ) {
			$source_totals[ $src ] = [ 'searches' => 0, 'clicks' => 0 ];
		}
		$source_totals[ $src ]['searches'] += (int) ( $row['searches'] ?? 0 );
		$source_totals[ $src ]['clicks']   += (int) ( $row['clicks'] ?? 0 );
		$bp  = (string) ( $row['broken_path'] ?? '' );
		$key = $q . "\x1e" . $bp;
		if ( ! isset( $by_key[ $key ] ) ) {
			$by_key[ $key ] = [
				'query'       => $q,
				'broken_path' => $bp,
				'searches'    => 0,
				'results'     => 0,
				'clicks'      => 0,
				'zeros'       => 0,
			];
		}
		$by_key[ $key ]['searches'] += (int) ( $row['searches'] ?? 0 );
		$by_key[ $key ]['results']  += (int) ( $row['results'] ?? 0 );
		$by_key[ $key ]['clicks']   += (int) ( $row['clicks'] ?? 0 );
		$by_key[ $key ]['zeros']    += (int) ( $row['zeros'] ?? 0 );
	}
}

/**
 * Fetch aggregated stats from hourly (recent local days) + daily (older), merged.
 *
 * @param string      $date_from    Y-m-d.
 * @param string      $date_to      Y-m-d.
 * @param string|string[]|null $source_filter 'search', 'live', 'smart404', a list of those, or null for all.
 * @return array{ top_searches: array, zero_result_queries: array, recovered_result_queries: array, ctr_by_url: array, searches_by_local_hour: int[], aggregate_totals: array<string,int>, live_summary: array<string,int> }
 */
function fw_si_analytics_get_stats( string $date_from, string $date_to, $source_filter ): array {
	$empty_agg = static function (): array {
		return [
			'searches'                   => 0,
			'clicks'                     => 0,
			'zeros'                      => 0,
			'recovered'                  => 0,
			'zero_queries_searches'      => 0,
			'recovered_queries_searches' => 0,
			'carts'                      => 0,
		];
	};
	$debug = function_exists( 'fw_si_analytics_debug_log' ) && fw_si_analytics_debug_log();
	if ( ! defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) ) {
		if ( $debug ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] get_stats SKIP: FW_SI_ANALYTICS_TABLE_QUERY_STATS not defined' );
		}
		return [
			'top_searches'             => [],
			'zero_result_queries'      => [],
			'recovered_result_queries' => [],
			'ctr_by_url'               => [],
			'searches_by_local_hour'   => array_fill( 0, 24, 0 ),
			'aggregate_totals'         => $empty_agg(),
			'live_summary'             => [],
		];
	}
	if ( function_exists( 'fw_si_analytics_table_exists' ) && ! fw_si_analytics_table_exists() && function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
	}
	global $wpdb;
	$table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS;
	if ( $debug ) {
		$sf_dbg = $source_filter === null ? 'null' : implode( ',', (array) $source_filter );
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] get_stats table=' . $table . ' date_from=' . $date_from . ' date_to=' . $date_to . ' source_filter=' . $sf_dbg );
	}
	$today       = fw_si_analytics_local_date_start_of_today_minus_days( 0 );
	$hour_floor  = fw_si_analytics_hourly_window_floor_date();
	$daily_cap   = fw_si_analytics_compaction_cutoff_local_date();
	$hourly_from = max( $date_from, $hour_floor );
	$hourly_to   = min( $date_to, $today );
	$daily_from  = $date_from;
	$daily_to    = min( $date_to, $daily_cap );

	$by_key = [];
	// One source, a list of sources, or null for every source.
	$all_sources   = function_exists( 'fw_si_analytics_sources' ) ? fw_si_analytics_sources() : [ 'search', 'serp_live', 'live', 'smart404' ];
	$sources       = $source_filter === null ? [] : array_values( array_intersect( (array) $source_filter, $all_sources ) );
	// Fixed four-slot IN list (padded by repeating) keeps every query fully prepared.
	$src_in        = array_pad( $sources ? $sources : $all_sources, 4, $sources ? $sources[0] : 'search' );
	$smart404_only = $sources === [ 'smart404' ];
	$source_totals = [];

	if ( $hourly_from <= $hourly_to && defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		$hour_table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics custom hourly table.
		$h_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT query, broken_path, source, SUM(search_count) AS searches, SUM(total_results_returned) AS results, SUM(click_count) AS clicks, SUM(zero_results_count) AS zeros FROM `' . esc_sql( $hour_table ) . '` WHERE stat_local_date >= %s AND stat_local_date <= %s AND source IN (%s, %s, %s, %s) GROUP BY query, broken_path, source',
				$hourly_from,
				$hourly_to,
				$src_in[0],
				$src_in[1],
				$src_in[2],
				$src_in[3]
			),
			ARRAY_A
		);
		if ( is_array( $h_rows ) ) {
			fw_si_analytics_stats_merge_rows( $by_key, $h_rows, $source_totals );
		}
	}

	if ( $daily_from <= $daily_to ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics custom daily table.
		$d_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT query, broken_path, source, SUM(search_count) AS searches, SUM(total_results_returned) AS results, SUM(click_count) AS clicks, SUM(zero_results_count) AS zeros FROM `' . esc_sql( $table ) . '` WHERE stat_date >= %s AND stat_date <= %s AND source IN (%s, %s, %s, %s) GROUP BY query, broken_path, source',
				$daily_from,
				$daily_to,
				$src_in[0],
				$src_in[1],
				$src_in[2],
				$src_in[3]
			),
			ARRAY_A
		);
		if ( is_array( $d_rows ) ) {
			fw_si_analytics_stats_merge_rows( $by_key, $d_rows, $source_totals );
		}
	}

	if ( $debug ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] get_stats merged keys=' . count( $by_key ) . ( $wpdb->last_error ? ' last_error=' . $wpdb->last_error : '' ) );
	}

	$aggregate_totals = $empty_agg();
	foreach ( $by_key as $grow ) {
		$s = (int) $grow['searches'];
		$z = (int) $grow['zeros'];
		$aggregate_totals['searches'] += $s;
		$aggregate_totals['clicks']   += (int) $grow['clicks'];
		$aggregate_totals['zeros']    += $z;
		$r = max( 0, $s - $z );
		$aggregate_totals['recovered'] += $r;
		if ( $z > 0 ) {
			$aggregate_totals['zero_queries_searches'] += $s;
		}
		if ( $r > 0 ) {
			$aggregate_totals['recovered_queries_searches'] += $s;
		}
	}

	$top_pool = $by_key;
	uasort(
		$top_pool,
		function ( $a, $b ) {
			return ( $b['searches'] - $a['searches'] );
		}
	);
	$top_searches = [];
	foreach ( $top_pool as $row ) {
		$searches = (int) $row['searches'];
		$zeros    = (int) $row['zeros'];
		$top_searches[] = [
			'query'       => $row['query'],
			'broken_path' => $row['broken_path'],
			'searches'    => $searches,
			'clicks'      => (int) $row['clicks'],
			'zeros'       => $zeros,
			'recovered'   => max( 0, $searches - $zeros ),
		];
	}

	$zero_result_queries      = [];
	$recovered_result_queries = [];
	if ( ! $smart404_only ) {
		foreach ( $by_key as $row ) {
			if ( (int) $row['zeros'] > 0 ) {
				$zero_result_queries[] = [
					'query'       => $row['query'],
					'broken_path' => $row['broken_path'],
					'zero_count'  => (int) $row['zeros'],
					'searches'    => (int) $row['searches'],
				];
			}
		}
		usort(
			$zero_result_queries,
			function ( $a, $b ) {
				return (int) ( $b['zero_count'] - $a['zero_count'] );
			}
		);
	}

	$ctr_by_url  = [];
	$url_clicks  = [];
	// Event marker counts: carts per query key, and per source (went to results page / added to cart).
	$markers     = [ 'carts_by_key' => [], 'by_source' => [] ];
	$accum_click = static function ( array &$bucket, array &$markers, array $rows ): void {
		foreach ( $rows as $urow ) {
			$uq   = (string) ( $urow['query'] ?? '' );
			$ubp  = (string) ( $urow['broken_path'] ?? '' );
			$uurl = (string) ( $urow['click_url'] ?? '' );
			if ( $uq === '' || $uurl === '' ) {
				continue;
			}
			// Event markers (went to results page, added to cart) are not result clicks.
			if ( strpos( $uurl, '#searchus-' ) !== false ) {
				$usrc = (string) ( $urow['source'] ?? '' );
				$un   = (int) ( $urow['url_clicks'] ?? 0 );
				if ( ! isset( $markers['by_source'][ $usrc ] ) ) {
					$markers['by_source'][ $usrc ] = [ 'serp' => 0, 'cart' => 0 ];
				}
				if ( defined( 'FW_SI_ANALYTICS_MARKER_ADD_TO_CART' ) && strpos( $uurl, FW_SI_ANALYTICS_MARKER_ADD_TO_CART ) !== false ) {
					$markers['by_source'][ $usrc ]['cart'] += $un;
					$mk                                     = $uq . "\x1e" . $ubp;
					$markers['carts_by_key'][ $mk ]         = ( $markers['carts_by_key'][ $mk ] ?? 0 ) + $un;
				} elseif ( defined( 'FW_SI_ANALYTICS_MARKER_RESULTS_PAGE' ) && strpos( $uurl, FW_SI_ANALYTICS_MARKER_RESULTS_PAGE ) !== false ) {
					$markers['by_source'][ $usrc ]['serp'] += $un;
				}
				continue;
			}
			$uk = $uq . "\x1e" . $ubp . "\x1e" . $uurl;
			if ( ! isset( $bucket[ $uk ] ) ) {
				$bucket[ $uk ] = [
					'query'       => $uq,
					'broken_path' => $ubp,
					'click_url'   => $uurl,
					'clicks'      => 0,
				];
			}
			$bucket[ $uk ]['clicks'] += (int) ( $urow['url_clicks'] ?? 0 );
		}
	};

	if ( $hourly_from <= $hourly_to && defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY' ) ) {
		$ch_table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL_HOURLY;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics click URL hourly table.
		$c_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT query, broken_path, source, click_url, SUM(click_count) AS url_clicks FROM `' . esc_sql( $ch_table ) . '` WHERE stat_local_date >= %s AND stat_local_date <= %s AND source IN (%s, %s, %s, %s) GROUP BY query, broken_path, source, click_url',
				$hourly_from,
				$hourly_to,
				$src_in[0],
				$src_in[1],
				$src_in[2],
				$src_in[3]
			),
			ARRAY_A
		);
		if ( is_array( $c_rows ) ) {
			$accum_click( $url_clicks, $markers, $c_rows );
		}
	}

	if ( $daily_from <= $daily_to && defined( 'FW_SI_ANALYTICS_TABLE_CLICK_URL' ) ) {
		$click_table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_CLICK_URL;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics click URL daily table.
		$c2_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT query, broken_path, source, click_url, SUM(click_count) AS url_clicks FROM `' . esc_sql( $click_table ) . '` WHERE stat_date >= %s AND stat_date <= %s AND source IN (%s, %s, %s, %s) GROUP BY query, broken_path, source, click_url',
				$daily_from,
				$daily_to,
				$src_in[0],
				$src_in[1],
				$src_in[2],
				$src_in[3]
			),
			ARRAY_A
		);
		if ( is_array( $c2_rows ) ) {
			$accum_click( $url_clicks, $markers, $c2_rows );
		}
	}

	foreach ( $top_searches as $ti => $ts_row ) {
		$top_searches[ $ti ]['carts'] = (int) ( $markers['carts_by_key'][ $ts_row['query'] . "\x1e" . $ts_row['broken_path'] ] ?? 0 );
	}
	$aggregate_totals['carts'] = (int) array_sum( $markers['carts_by_key'] );

	// Live sessions = sessions that ended in the dropdown (live search rows) + sessions that went on to the results page.
	$live_summary = [];
	if ( ! $sources || in_array( 'live', $sources, true ) ) {
		$live_dropdown = (int) ( $source_totals['live']['searches'] ?? 0 );
		$live_to_serp  = (int) ( $markers['by_source']['live']['serp'] ?? 0 );
		$live_summary  = [
			'sessions'        => $live_dropdown + $live_to_serp,
			'dropdown_clicks' => (int) ( $source_totals['live']['clicks'] ?? 0 ),
			'to_results_page' => $live_to_serp,
		];
	}

	// Results page: searches run with Enter / the button vs. updated while typing.
	$serp_breakdown = [];
	if ( ! $sources || array_intersect( [ 'search', 'serp_live' ], $sources ) ) {
		$serp_breakdown = [
			'enter' => (int) ( $source_totals['search']['searches'] ?? 0 ),
			'typed' => (int) ( $source_totals['serp_live']['searches'] ?? 0 ),
		];
	}

	usort(
		$url_clicks,
		function ( $a, $b ) {
			return (int) ( $b['clicks'] - $a['clicks'] );
		}
	);

	foreach ( $url_clicks as $u ) {
		$lookup       = $u['query'] . "\x1e" . $u['broken_path'];
		$url_clicks_i = (int) $u['clicks'];
		$searches     = isset( $by_key[ $lookup ] ) ? (int) $by_key[ $lookup ]['searches'] : 0;
		$ctr          = $searches > 0 ? round( 100 * $url_clicks_i / $searches, 2 ) : 0.0;
		$row          = [
			'query'       => $u['query'],
			'broken_path' => $u['broken_path'],
			'click_url'   => $u['click_url'],
			'searches'    => $searches,
			'clicks'      => $url_clicks_i,
			'ctr'         => $ctr,
		];
		if ( $smart404_only ) {
			$zeros     = isset( $by_key[ $lookup ] ) ? (int) $by_key[ $lookup ]['zeros'] : 0;
			$recovered = max( 0, $searches - $zeros );
			$row['recovered']     = $recovered;
			$row['recovered_pct'] = $searches > 0 ? round( 100 * $recovered / $searches, 1 ) : 0.0;
		}
		$ctr_by_url[] = $row;
	}

	/*
	 * Smart 404 CTR is built from per-result click rows. With zero clicks, $ctr_by_url stays empty
	 * while aggregate_totals / top_searches still show recovery attempts — UI looked like “Totals only”.
	 * Mirror top_searches into ctr_by_url (empty click_url) so detail rows match the first two tabs.
	 */
	if ( $smart404_only && count( $ctr_by_url ) === 0 && count( $top_searches ) > 0 ) {
		foreach ( $top_searches as $ts ) {
			$searches  = (int) $ts['searches'];
			$zeros     = (int) $ts['zeros'];
			$clicks    = (int) $ts['clicks'];
			$recovered = max( 0, $searches - $zeros );
			$ctr_by_url[] = [
				'query'         => $ts['query'],
				'broken_path'   => $ts['broken_path'],
				'click_url'     => '',
				'searches'      => $searches,
				'clicks'        => $clicks,
				'ctr'           => $searches > 0 ? round( 100 * $clicks / $searches, 2 ) : 0.0,
				'recovered'     => $recovered,
				'recovered_pct' => $searches > 0 ? round( 100 * $recovered / $searches, 1 ) : 0.0,
			];
		}
	}

	/*
	 * Main SERP (and combined) CTR rows normally come from click_url aggregates only. With searches
	 * but no per-URL click rows yet, ctr_by_url was empty while totals still showed searches.
	 */
	if ( ! $smart404_only && count( $ctr_by_url ) === 0 && count( $top_searches ) > 0 ) {
		foreach ( $top_searches as $ts ) {
			$searches = (int) $ts['searches'];
			$clicks   = (int) $ts['clicks'];
			$ctr_by_url[] = [
				'query'       => $ts['query'],
				'broken_path' => $ts['broken_path'],
				'click_url'   => '',
				'searches'    => $searches,
				'clicks'      => $clicks,
				'ctr'         => $searches > 0 ? round( 100 * $clicks / $searches, 2 ) : 0.0,
			];
		}
	}

	$searches_by_local_hour = array_fill( 0, 24, 0 );
	if ( $hourly_from <= $hourly_to && defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) ) {
		$hour_table = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$hutc = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT hour_start_utc, SUM(search_count) AS sc FROM `' . esc_sql( $hour_table ) . '` WHERE stat_local_date >= %s AND stat_local_date <= %s AND source IN (%s, %s, %s, %s) GROUP BY hour_start_utc',
				$hourly_from,
				$hourly_to,
				$src_in[0],
				$src_in[1],
				$src_in[2],
				$src_in[3]
			),
			ARRAY_A
		);
		if ( is_array( $hutc ) ) {
			try {
				$utz   = fw_si_analytics_effective_timezone();
				$utc_z = new DateTimeZone( 'UTC' );
				foreach ( $hutc as $hr ) {
					$utc_s = (string) ( $hr['hour_start_utc'] ?? '' );
					if ( $utc_s === '' ) {
						continue;
					}
					$dt = new DateTimeImmutable( $utc_s, $utc_z );
					$loc = $dt->setTimezone( $utz );
					$h   = (int) $loc->format( 'G' );
					if ( $h >= 0 && $h <= 23 ) {
						$searches_by_local_hour[ $h ] += (int) ( $hr['sc'] ?? 0 );
					}
				}
			} catch ( Exception $e ) {
				$searches_by_local_hour = array_fill( 0, 24, 0 );
			}
		}
	}

	return [
		'top_searches'             => array_values( $top_searches ),
		'zero_result_queries'      => array_values( $zero_result_queries ),
		'recovered_result_queries' => array_values( $recovered_result_queries ),
		'ctr_by_url'               => $ctr_by_url,
		'searches_by_local_hour'   => array_values( $searches_by_local_hour ),
		'aggregate_totals'         => $aggregate_totals,
		'live_summary'             => $live_summary,
		'serp_breakdown'           => $serp_breakdown,
	];
}

/**
 * AJAX: record result click (frontend SERP; works for logged-out users).
 */
add_action( 'wp_ajax_fw_si_analytics_click', function (): void {
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'fw_si_analytics_click' ) ) {
		wp_send_json_error( [ 'message' => __( 'Invalid nonce', 'searchus' ) ], 400 );
	}
	$query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
	$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'search';
	$click_url = isset( $_POST['url'] ) && is_string( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
	$click_url = is_string( $click_url ) ? $click_url : '';
	$broken_path = '';
	if ( isset( $_POST['broken_path'] ) && is_string( $_POST['broken_path'] ) ) {
		$broken_path = sanitize_text_field( wp_unslash( $_POST['broken_path'] ) );
		$broken_path = str_replace( [ "\r", "\n", "\0" ], '', $broken_path );
		$broken_path = substr( $broken_path, 0, 191 );
	}
	$injection_id = isset( $_POST['injection_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['injection_id'] ) ) : '';
	$injection_id = substr( $injection_id, 0, 64 );
	if ( $query !== '' && function_exists( 'fw_si_analytics_record_click' ) ) {
		fw_si_analytics_record_click( $query, $source, $click_url, $broken_path, $injection_id );
	}
	wp_send_json_success();
} );
add_action( 'wp_ajax_nopriv_fw_si_analytics_click', function (): void {
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'fw_si_analytics_click' ) ) {
		wp_send_json_error( [ 'message' => __( 'Invalid nonce', 'searchus' ) ], 400 );
	}
	$query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
	$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'search';
	$click_url = isset( $_POST['url'] ) && is_string( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
	$click_url = is_string( $click_url ) ? $click_url : '';
	$broken_path = '';
	if ( isset( $_POST['broken_path'] ) && is_string( $_POST['broken_path'] ) ) {
		$broken_path = sanitize_text_field( wp_unslash( $_POST['broken_path'] ) );
		$broken_path = str_replace( [ "\r", "\n", "\0" ], '', $broken_path );
		$broken_path = substr( $broken_path, 0, 191 );
	}
	$injection_id = isset( $_POST['injection_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['injection_id'] ) ) : '';
	$injection_id = substr( $injection_id, 0, 64 );
	if ( $query !== '' && function_exists( 'fw_si_analytics_record_click' ) ) {
		fw_si_analytics_record_click( $query, $source, $click_url, $broken_path, $injection_id );
	}
	wp_send_json_success();
} );

/**
 * AJAX: fetch analytics data (admin only).
 */
add_action( 'wp_ajax_fw_si_analytics_fetch', function (): void {
	check_ajax_referer( 'fw_si_analytics_fetch', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Forbidden', 'searchus' ) ], 403 );
	}
	if ( function_exists( 'fw_si_analytics_install_tables' ) ) {
		fw_si_analytics_install_tables();
	}
	$range = sanitize_key( fw_si_public_query_string( 'range', 'today' ) );
	$retention_fetch = (int) get_option( FW_SI_OPTION_ANALYTICS_RETENTION_DAYS, 90 );
	if ( ! in_array( $retention_fetch, [ 30, 90, 365 ], true ) ) {
		$retention_fetch = 90;
	}
	// "Searches from" filter: search_live (default), search, live, smart404, all. Smart 404s panel sends source=smart404.
	$source_only = sanitize_key( fw_si_public_query_string( 'source', '' ) );
	$sources_key = $source_only === 'smart404' ? 'smart404' : sanitize_key( fw_si_public_query_string( 'sources', 'search_live' ) );
	$source_map  = [
		'search_live'  => [ 'search', 'serp_live', 'live' ],
		'search'       => [ 'search', 'serp_live' ],
		'search_enter' => 'search',
		'serp_live'    => 'serp_live',
		'live'         => 'live',
		'smart404'     => 'smart404',
		'all'          => null,
	];
	$source_filter = array_key_exists( $sources_key, $source_map ) ? $source_map[ $sources_key ] : $source_map['search_live'];
	list( $date_from, $date_to ) = fw_si_analytics_date_range( $range, $retention_fetch );
	if ( function_exists( 'fw_si_analytics_debug_log' ) && fw_si_analytics_debug_log() ) {
		$sf_fetch = $source_filter === null ? 'null' : implode( ',', (array) $source_filter );
		fw_si_plugin_diagnostic_log( '[FW_SI_ANALYTICS] fetch range=' . $range . ' date_from=' . $date_from . ' date_to=' . $date_to . ' source_filter=' . $sf_fetch );
	}
	$data = fw_si_analytics_get_stats( $date_from, $date_to, $source_filter );
	wp_send_json_success( $data );
} );

/**
 * Render Analytics panel (main tab or Smart 404s Analytics child).
 *
 * @param bool $smart404_only When true, fix source to smart404 and hide "Include Smart 404" checkbox.
 */
function fw_si_analytics_render_panel( bool $smart404_only ): void {
	$uses_searchus_serp = function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template();
	$opt_raw               = defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) ? get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false ) : false;
	$opt_analytics_enabled = defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' )
		&& function_exists( 'fw_si_analytics_opt_in_enabled' )
		&& fw_si_analytics_opt_in_enabled( $opt_raw );
	// Dependents (retention, charts): only when FunnelWon SERP + opt-in. Enable row: named fields only when SERP allows (see render below).
	$main_dependents_enabled = ! $smart404_only && $uses_searchus_serp && $opt_analytics_enabled;
	$retention               = (int) get_option( 'fw_si_analytics_retention_days', 90 );
	if ( ! in_array( $retention, [ 30, 90, 365 ], true ) ) {
		$retention = 90;
	}
	$fw_si_analytics_woo = ! $smart404_only && class_exists( 'WooCommerce' );
	$panel_id = $smart404_only ? 'fw-si-analytics-smart404' : 'fw-si-analytics-main';
	$fetch_nonce = current_user_can( 'manage_options' ) ? wp_create_nonce( 'fw_si_analytics_fetch' ) : '';
	?>
	<?php
	$analytics_panel_disabled = ( ! $smart404_only && ! $uses_searchus_serp );
	/* translators: 1: Current row offset or slice position, 2: Total rows in the analytics table. */
	$fw_si_analytics_i18n_rows = __( '%1$d of %2$d rows', 'searchus' );
	/* translators: 1: Current page number, 2: Total number of pages. */
	$fw_si_analytics_i18n_page_of = __( 'Page %1$d of %2$d', 'searchus' );
	?>
	<div id="<?php echo esc_attr( $panel_id ); ?>" class="fw-si-analytics-panel" data-smart404-only="<?php echo $smart404_only ? '1' : '0'; ?>" data-analytics-disabled="<?php echo $analytics_panel_disabled ? '1' : '0'; ?>" data-nonce="<?php echo esc_attr( $fetch_nonce ); ?>" data-label-totals="<?php echo esc_attr( __( 'Totals', 'searchus' ) ); ?>" data-analytics-hourly-searches-label="<?php echo esc_attr( __( 'Searches:', 'searchus' ) ); ?>" data-i18n-analytics-previous="<?php echo esc_attr( __( 'Previous', 'searchus' ) ); ?>" data-i18n-analytics-next="<?php echo esc_attr( __( 'Next', 'searchus' ) ); ?>" data-i18n-analytics-rows="<?php echo esc_attr( $fw_si_analytics_i18n_rows ); ?>" data-i18n-analytics-per-page="<?php echo esc_attr( __( 'Results Per Page:', 'searchus' ) ); ?>" data-i18n-analytics-all="<?php echo esc_attr( __( 'All', 'searchus' ) ); ?>" data-i18n-analytics-page-of="<?php echo esc_attr( $fw_si_analytics_i18n_page_of ); ?>" data-woo="<?php echo $fw_si_analytics_woo ? '1' : '0'; ?>">
		<h2><?php echo $smart404_only ? esc_html__( 'Smart 404s Analytics', 'searchus' ) : esc_html__( 'Analytics', 'searchus' ); ?></h2>

		<?php if ( $smart404_only ) : ?>
			<?php
			$sf_recording_saved_on = (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
			?>
			<div id="fw-si-analytics-smart404-recording-notice" class="notice notice-warning inline fw-si-analytics-recording-off-notice" style="margin:12px 0;<?php echo $sf_recording_saved_on ? ' display:none;' : ''; ?>">
				<p><?php esc_html_e( 'Smart404 analytics recording is turned off. Enable it to collect recovery metrics.', 'searchus' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( ! $smart404_only && ! $uses_searchus_serp ) : ?>
			<div class="notice notice-warning inline" style="margin:12px 0;">
				<p><?php esc_html_e( 'Analytics requires the SearchUs Search Engine Results Page (SERP) Template. Switch to the SearchUs SERP template under the SERP tab to enable analytics.', 'searchus' ); ?></p>
			</div>
		<?php elseif ( ! $smart404_only && $uses_searchus_serp ) : ?>
			<div id="fw-si-analytics-search-recording-notice" class="notice notice-warning inline fw-si-analytics-recording-off-notice" style="margin:12px 0;<?php echo $opt_analytics_enabled ? ' display:none;' : ''; ?>">
				<p><?php esc_html_e( 'Search analytics recording is turned off. Enable it to collect search metrics.', 'searchus' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( $analytics_panel_disabled ) : ?>
		<div class="fw-si-analytics-main-serp-locked" style="opacity:0.55;pointer-events:none;user-select:none;" aria-disabled="true">
		<?php endif; ?>

		<?php if ( ! $smart404_only && $analytics_panel_disabled ) : ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Analytics', 'searchus' ); ?></th>
					<td>
						<label>
							<input type="checkbox" disabled="disabled" autocomplete="off" />
							<?php esc_html_e( 'Record Search Queries, Zero-Results and Click Metrics', 'searchus' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Main search analytics only run when the SearchUs SERP template is active. Choose it under the SERP tab to use this control.', 'searchus' ); ?>
							<?php if ( $opt_analytics_enabled ) : ?>
								<?php echo ' '; ?><strong><?php esc_html_e( 'Your recording preference is saved and will apply when you switch to the SearchUs SERP template.', 'searchus' ); ?></strong>
							<?php endif; ?>
						</p>
					</td>
				</tr>
			</table>
		<?php endif; ?>

		<?php if ( ! $smart404_only && ! $analytics_panel_disabled ) : ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Analytics', 'searchus' ); ?></th>
					<td>
						<label>
							<input type="hidden" name="fw_si_analytics_enabled" value="0" />
							<input type="checkbox" name="fw_si_analytics_enabled" value="1" id="fw-si-analytics-main-enable" class="fw-si-analytics-main-enable" autocomplete="off"<?php checked( $opt_analytics_enabled ); ?> />
							<?php esc_html_e( 'Record Search Queries, Zero-Results and Click Metrics', 'searchus' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'On by default. Each search and result click is counted by search words and date in this site’s own database. Nothing is sent to SearchUs, and no personal data or cookies are used. Popular searches in Predictive Search are chosen from these counts, so turning this off also stops those suggestions.', 'searchus' ); ?></p>
					</td>
				</tr>
			</table>
		<?php endif; ?>

		<?php if ( ! $smart404_only ) : ?>
			<fieldset class="fw-si-analytics-main-dependent" <?php echo $main_dependents_enabled ? '' : ' disabled="disabled"'; ?><?php echo $analytics_panel_disabled ? ' data-fw-si-analytics-serp-locked="1"' : ''; ?>>
			<?php if ( $main_dependents_enabled && function_exists( 'fw_si_analytics_timezone_override_differs_from_wp' ) && fw_si_analytics_timezone_override_differs_from_wp() ) : ?>
				<div class="notice notice-warning inline" style="margin:12px 0;">
					<p>
						<?php esc_html_e( 'Analytics is using a different timezone than WordPress (Settings → General). Date ranges and hour buckets follow the analytics timezone below.', 'searchus' ); ?>
						<a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>"><?php esc_html_e( 'WordPress timezone settings', 'searchus' ); ?></a>
						&mdash;
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_analytics_use_wp_timezone' ), 'fw_si_analytics_use_wp_tz' ) ); ?>"><?php esc_html_e( 'Use WordPress timezone', 'searchus' ); ?></a>
					</p>
				</div>
			<?php endif; ?>
			<table class="form-table">
			<tr>
				<th scope="row"><?php esc_html_e( 'Data Retention', 'searchus' ); ?></th>
				<td>
					<select name="fw_si_analytics_retention_days" id="fw_si_analytics_retention_days_main" class="fw-si-analytics-retention-sync regular-text"<?php echo $main_dependents_enabled ? '' : ' disabled="disabled"'; ?>>
						<option value="30" <?php selected( $retention, 30 ); ?>><?php esc_html_e( '30 Days', 'searchus' ); ?></option>
						<option value="90" <?php selected( $retention, 90 ); ?>><?php esc_html_e( '90 Days', 'searchus' ); ?></option>
						<option value="365" <?php selected( $retention, 365 ); ?>><?php esc_html_e( '365 Days', 'searchus' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Older data is removed daily by a scheduled task. Chart time ranges cannot go further back than this—wider presets are hidden automatically.', 'searchus' ); ?></p>
				</td>
			</tr>
				<?php if ( defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) : ?>
					<?php
					$tz_opt = get_option( FW_SI_OPTION_ANALYTICS_TIMEZONE, '' );
					if ( ! is_string( $tz_opt ) ) {
						$tz_opt = '';
					}
					$identifiers = timezone_identifiers_list();
					if ( ! is_array( $identifiers ) ) {
						$identifiers = [];
					}
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Analytics Timezone', 'searchus' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( FW_SI_OPTION_ANALYTICS_TIMEZONE ); ?>" id="fw_si_analytics_timezone_main" class="regular-text fw-si-analytics-timezone-sync"<?php echo $main_dependents_enabled ? '' : ' disabled="disabled"'; ?>>
								<option value=""><?php esc_html_e( 'Same as WordPress (Settings → General)', 'searchus' ); ?></option>
								<?php foreach ( $identifiers as $zid ) : ?>
									<option value="<?php echo esc_attr( $zid ); ?>" <?php selected( $tz_opt, $zid ); ?>><?php echo esc_html( $zid ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Calendar-day presets (“Today”, “Last 7 days”, …) and hour-level storage use this timezone. Empty = match WordPress.', 'searchus' ); ?></p>
						</td>
					</tr>
				<?php endif; ?>
			</table>
			</fieldset>
		<?php elseif ( $smart404_only ) : ?>
			<p class="description"><?php esc_html_e( 'Recovery-only metrics: 404/Broken URL path, Derived Recovery Query, Recovery Attempts, Clicks, Recovered, Recovered % and Click-Through-Rates.', 'searchus' ); ?></p>
			<?php if ( function_exists( 'fw_si_render_smart404_analytics_settings_table' ) ) : ?>
				<?php fw_si_render_smart404_analytics_settings_table(); ?>
			<?php endif; ?>
		<?php endif; ?>

		<div class="fw-si-analytics-filters" style="margin-top:16px;">
			<span><?php esc_html_e( 'Time range:', 'searchus' ); ?></span>
			<?php
			$range_labels = [
				'today' => __( 'Today', 'searchus' ),
				'7d'    => __( 'Last 7 Days', 'searchus' ),
				'30d'   => __( 'Last 30 Days', 'searchus' ),
				'90d'   => __( 'Last 90 Days', 'searchus' ),
				'365d'  => __( 'Last 365 Days', 'searchus' ),
			];
		foreach ( fw_si_analytics_allowed_range_slugs( $retention ) as $slug ) {
			$label = isset( $range_labels[ $slug ] ) ? $range_labels[ $slug ] : $slug;
			printf(
				'<button type="button" class="button fw-si-analytics-range"%s data-range="%s">%s</button>',
				$analytics_panel_disabled ? ' disabled="disabled"' : '',
				esc_attr( $slug ),
				esc_html( $label )
			);
		}
			?>
		<?php if ( ! $smart404_only ) : ?>
			<label style="margin-left:12px;display:inline-block;white-space:nowrap;">
				<?php esc_html_e( 'Searches from:', 'searchus' ); ?>
				<select class="fw-si-analytics-sources" autocomplete="off"<?php echo $analytics_panel_disabled ? ' disabled="disabled"' : ''; ?>>
					<option value="search_live" selected="selected"><?php esc_html_e( 'Results Page + Predictive Search', 'searchus' ); ?></option>
					<option value="search"><?php esc_html_e( 'Results Page (Enter and As You Type)', 'searchus' ); ?></option>
					<option value="search_enter"><?php esc_html_e( 'Results Page: Pressed Enter', 'searchus' ); ?></option>
					<option value="serp_live"><?php esc_html_e( 'Results Page: Updated As They Typed', 'searchus' ); ?></option>
					<option value="live"><?php esc_html_e( 'Predictive Search Dropdown', 'searchus' ); ?></option>
					<option value="smart404"><?php esc_html_e( 'Smart 404', 'searchus' ); ?></option>
					<option value="all"><?php esc_html_e( 'All', 'searchus' ); ?></option>
				</select>
			</label>
		<?php endif; ?>
		</div>
		<p class="description" style="margin:6px 0 0;"><?php esc_html_e( 'Repeat searches answered from saved results can take up to 5 minutes to appear here.', 'searchus' ); ?></p>

		<?php if ( ! $smart404_only ) : ?>
			<div class="fw-si-analytics-summary" style="display:none;margin-top:16px;gap:12px;flex-wrap:wrap;">
				<div class="fw-si-analytics-summary__card" data-summary="searches" title="<?php echo esc_attr__( 'Searches counted in this range for the sources chosen above.', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0</strong>
					<span><?php esc_html_e( 'Total searches', 'searchus' ); ?></span>
				</div>
				<div class="fw-si-analytics-summary__card" data-summary="serp_enter" title="<?php echo esc_attr__( 'Results page searches the visitor ran by pressing Enter or the search button.', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0</strong>
					<span><?php esc_html_e( 'Results page: pressed Enter', 'searchus' ); ?></span>
				</div>
				<div class="fw-si-analytics-summary__card" data-summary="serp_typed" title="<?php echo esc_attr__( 'Results page searches that updated by themselves while the visitor typed (Update Results as You Type).', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0</strong>
					<span><?php esc_html_e( 'Results page: updated as they typed', 'searchus' ); ?></span>
				</div>
				<div class="fw-si-analytics-summary__card" data-summary="live_sessions" title="<?php echo esc_attr__( 'Shoppers who typed in a Predictive Search box: sessions that ended in the dropdown plus sessions that went on to the results page.', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0</strong>
					<span><?php esc_html_e( 'Predictive sessions', 'searchus' ); ?></span>
				</div>
				<div class="fw-si-analytics-summary__card" data-summary="dropdown_rate" title="<?php echo esc_attr__( 'Share of predictive sessions where the shopper clicked a result in the dropdown.', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0%</strong>
					<span><?php esc_html_e( 'Dropdown click rate', 'searchus' ); ?></span>
				</div>
				<div class="fw-si-analytics-summary__card" data-summary="to_results" title="<?php echo esc_attr__( 'Predictive sessions that continued to the full results page. Those searches are counted once, under Results page.', 'searchus' ); ?>">
					<strong class="fw-si-analytics-summary__value">0</strong>
					<span><?php esc_html_e( 'Went to results page', 'searchus' ); ?></span>
				</div>
				<?php if ( $fw_si_analytics_woo ) : ?>
					<div class="fw-si-analytics-summary__card" data-summary="carts" title="<?php echo esc_attr__( 'Products added to the cart straight from search results (Buy Now / Add to cart buttons).', 'searchus' ); ?>">
						<strong class="fw-si-analytics-summary__value">0</strong>
						<span><?php esc_html_e( 'Added to Cart', 'searchus' ); ?></span>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<div class="fw-si-analytics-tables" style="margin-top:16px;">
			<div class="fw-si-analytics-loading" style="display:none;"><?php esc_html_e( 'Loading…', 'searchus' ); ?></div>
			<p class="fw-si-analytics-no-data description" style="margin-top:12px;">
				<?php
				if ( $smart404_only ) {
					echo esc_html__( 'No Smart 404 recovery data for the selected period. Visit a non-existent URL with Smart 404 enabled, or try a wider time range.', 'searchus' );
				} else {
					echo wp_kses_post( __( 'No data for the selected period. Run searches from your search page (e.g. <code>/searchus/?view=all&amp;s=your-query</code>) to see metrics here. Make sure &quot;Enable Analytics&quot; is checked above. Try a wider time range (up to your retention setting) if you expect older data. To see Smart 404 recovery searches, choose &quot;Smart 404&quot; or &quot;All&quot; under &quot;Searches from&quot;.', 'searchus' ) );
				}
				?>
			</p>
			<div class="fw-si-analytics-content">
				<?php
				$fw_si_analytics_subtab_inert_attrs = '';
				if ( $analytics_panel_disabled ) {
					$fw_si_analytics_subtab_inert_attrs = ' tabindex="-1" aria-disabled="true"';
				}
				?>
				<h3 id="fw-si-analytics-view-subtabs" class="nav-tab-wrapper fw-si-analytics-subtabs">
					<a href="#" class="nav-tab nav-tab-active fw-si-analytics-subtab-link" data-fw-analytics-view="top" role="tab" aria-selected="true"<?php echo $fw_si_analytics_subtab_inert_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute fragment when SERP-locked. ?>><?php echo $smart404_only ? esc_html__( '404s Recovered', 'searchus' ) : esc_html__( 'Top Searches', 'searchus' ); ?></a>
					<?php if ( ! $smart404_only ) : ?>
						<a href="#" class="nav-tab fw-si-analytics-subtab-link" data-fw-analytics-view="zero" role="tab" aria-selected="false"<?php echo $fw_si_analytics_subtab_inert_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e( 'Zero Results', 'searchus' ); ?></a>
					<?php endif; ?>
					<a href="#" class="nav-tab fw-si-analytics-subtab-link" data-fw-analytics-view="ctr" role="tab" aria-selected="false"<?php echo $fw_si_analytics_subtab_inert_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo $smart404_only ? esc_html__( '404s Click-Through-Rate', 'searchus' ) : esc_html__( 'Click-Through-Rate', 'searchus' ); ?></a>
					<a href="#" class="nav-tab fw-si-analytics-subtab-link fw-si-analytics-hour-tab" data-fw-analytics-view="hour" role="tab" aria-selected="false" style="display:none;"<?php echo $fw_si_analytics_subtab_inert_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e( 'Hourly Breakdown', 'searchus' ); ?></a>
				</h3>
				<div class="fw-si-analytics-nested fw-si-subtab-panel drawer-sub-sub-tab">
				<div class="fw-si-analytics-subpanel" data-fw-analytics-view="top" style="display:block;margin-top:0;" role="tabpanel">
					<?php if ( $smart404_only ) : ?>
						<div class="fw-si-analytics-datatable">
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--top" aria-live="polite"></div>
							<table class="widefat striped fw-si-analytics-table" data-table="top_searches_smart404">
								<thead><tr><th><?php esc_html_e( '404/Broken URL', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovery Query', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovery Attempts', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicks', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovered', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovered %', 'searchus' ); ?></th></tr></thead>
								<tbody></tbody>
							</table>
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--bottom" aria-live="polite"></div>
						</div>
					<?php else : ?>
						<div class="fw-si-analytics-datatable">
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--top" aria-live="polite"></div>
							<table class="widefat striped fw-si-analytics-table" data-table="top_searches">
								<thead><tr><th><?php esc_html_e( 'Query', 'searchus' ); ?></th><th><?php esc_html_e( 'Searches', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicks', 'searchus' ); ?></th><th><?php esc_html_e( 'Zero Results', 'searchus' ); ?></th><?php if ( $fw_si_analytics_woo ) : ?><th><?php esc_html_e( 'Added to Cart', 'searchus' ); ?></th><?php endif; ?></tr></thead>
								<tbody></tbody>
							</table>
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--bottom" aria-live="polite"></div>
						</div>
					<?php endif; ?>
				</div>
				<?php if ( ! $smart404_only ) : ?>
					<div class="fw-si-analytics-subpanel" data-fw-analytics-view="zero" style="display:none;margin-top:0;" role="tabpanel">
						<div class="fw-si-analytics-datatable">
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--top" aria-live="polite"></div>
							<table class="widefat striped fw-si-analytics-table" data-table="zero_result_queries">
								<thead><tr><th><?php esc_html_e( 'Query', 'searchus' ); ?></th><th><?php esc_html_e( 'Zero Count', 'searchus' ); ?></th><th><?php esc_html_e( 'Searches', 'searchus' ); ?></th></tr></thead>
								<tbody></tbody>
							</table>
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--bottom" aria-live="polite"></div>
						</div>
					</div>
				<?php endif; ?>
				<div class="fw-si-analytics-subpanel" data-fw-analytics-view="ctr" style="display:none;margin-top:0;" role="tabpanel">
					<?php if ( $smart404_only ) : ?>
						<div class="fw-si-analytics-datatable">
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--top" aria-live="polite"></div>
							<table class="widefat striped fw-si-analytics-table" data-table="ctr_by_url_smart404">
								<thead><tr><th><?php esc_html_e( '404/Broken URL', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovery Query', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicked URL', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovery Attempts', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicks', 'searchus' ); ?></th><th><?php esc_html_e( 'CTR %', 'searchus' ); ?></th><th><?php esc_html_e( 'Recovered %', 'searchus' ); ?></th></tr></thead>
								<tbody></tbody>
							</table>
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--bottom" aria-live="polite"></div>
						</div>
					<?php else : ?>
						<div class="fw-si-analytics-datatable">
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--top" aria-live="polite"></div>
							<table class="widefat striped fw-si-analytics-table" data-table="ctr_by_url">
								<thead><tr><th><?php esc_html_e( 'Query', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicked URL', 'searchus' ); ?></th><th><?php esc_html_e( 'Searches', 'searchus' ); ?></th><th><?php esc_html_e( 'Clicks', 'searchus' ); ?></th><th><?php esc_html_e( 'CTR %', 'searchus' ); ?></th></tr></thead>
								<tbody></tbody>
							</table>
							<div class="fw-si-analytics-table-meta fw-si-analytics-table-meta--bottom" aria-live="polite"></div>
						</div>
					<?php endif; ?>
				</div>
				<div class="fw-si-analytics-subpanel" data-fw-analytics-view="hour" style="display:none;margin-top:0;" role="tabpanel">
					<div class="fw-si-analytics-by-hour">
						<h4 style="margin-bottom:4px;"><?php esc_html_e( 'Today’s Searches by Local Hour of Day', 'searchus' ); ?></h4>
						<div class="fw-si-analytics-hour-table-wrap">
							<table class="widefat striped fw-si-analytics-hour-table">
								<tbody>
									<tr class="fw-si-analytics-hour-head-row"></tr>
									<tr class="fw-si-analytics-hour-count-row"></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>
				</div>
			</div>
		</div>

		<?php if ( $analytics_panel_disabled ) : ?>
		</div>
		<?php endif; ?>
	</div>
	<?php
}
