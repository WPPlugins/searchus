<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================
   Admin page title (logo + By FunnelWon)
========================================================= */

/**
 * Echo SearchUs logo and smaller "By FunnelWon" for settings screen h1 (flex-aligned).
 */
function fw_si_render_admin_title_brand() {
	if ( ! defined( 'FW_SI_PLUGIN_DIR' ) ) {
		echo '<span class="fw-si-plugin-title-brand">';
		echo '<span class="fw-si-plugin-title-fallback">' . esc_html__( 'SearchUs AI', 'searchus' ) . '</span>';
		echo '<span class="fw-si-plugin-title-sep" aria-hidden="true">–</span>';
		echo '<span class="fw-si-plugin-title-by">' . esc_html__( 'By FunnelWon', 'searchus' ) . '</span>';
		echo '</span>';
		return;
	}
	$plugin_file = FW_SI_PLUGIN_DIR . '/fw-search-indexer.php';
	$rel         = 'admin/images/fw-searchus-logo.png';
	$path        = FW_SI_PLUGIN_DIR . '/' . $rel;
	$url         = plugins_url( $rel, $plugin_file );

	echo '<span class="fw-si-plugin-title-brand">';
	if ( is_readable( $path ) ) {
		printf(
			'<img src="%1$s" alt="%2$s" class="fw-si-plugin-title-logo" />',
			esc_url( $url ),
			esc_attr__( 'SearchUs AI – Site Search for WordPress and WooCommerce', 'searchus' )
		);
	} else {
		echo '<span class="fw-si-plugin-title-fallback">' . esc_html__( 'SearchUs AI', 'searchus' ) . '</span>';
	}
	echo '<span class="fw-si-plugin-title-sep" aria-hidden="true">–</span>';
	echo '<span class="fw-si-plugin-title-by">' . esc_html__( 'By FunnelWon', 'searchus' ) . '</span>';
	echo '</span>';
}

/* =========================================================
   FunnelWon - Admin Notices (Top of Page)
========================================================= */

/**
 * Handle license restore POST before any output so redirect works (avoids "headers already sent").
 * Runs on admin_init priority 1 so we can redirect before script-loader or other code sends output.
 */
add_action( 'admin_init', function () {
  if ( ! current_user_can( 'manage_options' ) ) {
    return;
  }
  if ( ! isset( $_POST['fw_si_license_key_restore'] ) || ! isset( $_POST['_wpnonce'] ) ) {
    return;
  }
  if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'fw_si_restore_license_after_activate' ) ) {
    return;
  }
  $key = isset( $_POST['fw_si_license_key_restore'] ) ? sanitize_text_field( wp_unslash( $_POST['fw_si_license_key_restore'] ) ) : '';
  $key = is_string( $key ) ? trim( $key ) : '';
  if ( $key === '' ) {
    return;
  }
  if ( function_exists( 'fw_si_persist_license_key' ) ) {
    fw_si_persist_license_key( $key );
  } else {
    $opt_key = defined( 'FW_SI_OPTION_LICENSE_KEY' ) ? FW_SI_OPTION_LICENSE_KEY : 'fw_si_license_key';
    update_option( $opt_key, $key, false );
    wp_cache_delete( $opt_key, 'options' );
  }
  set_transient( 'fw_si_license_just_activated', '1', 120 );
  set_transient( 'fw_si_license_just_activated_key', $key, 120 );
  $dt_restore = isset( $_POST['fw_si_domain_type_restore'] ) ? sanitize_text_field( wp_unslash( $_POST['fw_si_domain_type_restore'] ) ) : '';
  if ( $dt_restore === 'testing' ) { $dt_restore = 'dev'; }
  if ( in_array( $dt_restore, array( 'primary', 'stage', 'dev' ), true ) ) {
    update_option( 'fw_si_site_env_type', $dt_restore, false );
    wp_cache_delete( 'fw_si_site_env_type', 'options' );
  }
  nocache_headers();
  wp_safe_redirect( admin_url( 'admin.php?page=searchus&fw_activated=' . time() ) );
  exit;
}, 1 );

/**
 * Handle deactivate-license POST before any output so redirect works (avoids "headers already sent").
 * Runs on admin_init priority 1 so we redirect before script-loader or any other output.
 */
add_action( 'admin_init', function () {
  if ( ! current_user_can( 'manage_options' ) ) {
    return;
  }
  if (
    ! isset( $_POST['fw_si_deactivate_license'] ) ||
    ! isset( $_POST['_wpnonce'] ) ||
    ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'fw_si_deactivate_license' )
  ) {
    return;
  }
  $license_key = defined( 'FW_SI_OPTION_LICENSE_KEY' ) ? get_option( FW_SI_OPTION_LICENSE_KEY, '' ) : get_option( 'fw_si_license_key', '' );
  $license_key = is_string( $license_key ) ? trim( $license_key ) : '';
  $domain      = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $domain === '' && function_exists( 'fw_si_normalize_site_id' ) ) {
    $raw    = wp_parse_url( home_url(), PHP_URL_HOST );
    $raw    = empty( $raw ) ? ( wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '' ) : $raw;
    $domain = fw_si_normalize_site_id( is_string( $raw ) ? $raw : '' );
  } elseif ( $domain === '' ) {
    $domain = wp_parse_url( home_url(), PHP_URL_HOST );
    if ( empty( $domain ) ) {
      $domain = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '';
    }
    $domain = is_string( $domain ) ? trim( $domain ) : '';
  }
  if ( $license_key !== '' && $domain !== '' ) {
    $base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
    $url  = rtrim( $base, '/' ) . '/v1/license/deactivate';
    wp_remote_post(
      $url,
      array(
        'timeout' => 15,
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array( 'license_key' => $license_key, 'domain' => $domain ) ),
      )
    );
  }
  if ( function_exists( 'fw_si_persist_license_key' ) ) {
    fw_si_persist_license_key( '' );
  } else {
    $opt_key = defined( 'FW_SI_OPTION_LICENSE_KEY' ) ? FW_SI_OPTION_LICENSE_KEY : 'fw_si_license_key';
    update_option( $opt_key, '', false );
    wp_cache_delete( $opt_key, 'options' );
  }
  if ( defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ) {
    update_option( FW_SI_OPTION_LICENSE_PLAN, '', false );
    wp_cache_delete( FW_SI_OPTION_LICENSE_PLAN, 'options' );
  }
  if ( function_exists( 'fw_si_persist_signing_secret' ) ) {
    fw_si_persist_signing_secret( '' );
  }
  delete_option( 'fw_si_site_env_type' );
  delete_option( 'fw_si_domain_locked' );
  delete_option( 'fw_si_reindex_required' );
  wp_cache_delete( 'fw_si_reindex_required', 'options' );
  delete_transient( 'fw_si_license_just_activated' );
  delete_transient( 'fw_si_license_just_activated_key' );
  // Setup wizard (Driver.js) is gated by fw_si_setup_wizard_state; dismissed/completed persist unless reset.
  // After license deactivate, show onboarding again on the unlicensed settings view.
  if ( function_exists( 'fw_si_wizard_state_defaults' ) ) {
    update_option( 'fw_si_setup_wizard_state', fw_si_wizard_state_defaults(), false );
    wp_cache_delete( 'fw_si_setup_wizard_state', 'options' );
  }
  if ( function_exists( 'wp_cache_flush' ) ) {
    wp_cache_flush();
  }
  header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
  header( 'Pragma: no-cache' );
  wp_safe_redirect( add_query_arg( array( 'page' => 'searchus', 'fw_deactivated' => time() ), admin_url( 'admin.php' ) ) );
  exit;
}, 1 );

add_action( 'admin_notices', function () {

  // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Sanitized $_GET keys for in-admin notices on our settings page only (no state change).

  if (
    ! isset( $_GET['page'] ) ||
    sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'searchus'
  ) {
    return;
  }

  // Align fw_si_api_indexed_url_count + tier cap with GET /usage before notices run (admin_notices fires before settings page body).
  // Avoids yellow "over limit" using stale 583 while blue Usage shows 0/100 after a license change.
  if ( function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated() && function_exists( 'fw_si_sync_local_index_stats_from_api' ) ) {
    fw_si_sync_local_index_stats_from_api();
  }

  $is_save = isset( $_GET['settings-updated'] );

  if ( $is_save && function_exists( 'fw_si_refresh_edit_session' ) ) {
    fw_si_refresh_edit_session();
  }

  // Success after save: WordPress already prints "Settings saved." via wp-admin/options-head.php (settings_errors).
  // Do not echo a second notice here — it duplicates that message.

  // Large options.php forms: PHP drops POST variables beyond max_input_vars (often 1000) with no error.
  if ( current_user_can( 'manage_options' ) ) {
    $fw_si_miv = (int) ini_get( 'max_input_vars' );
    if ( $fw_si_miv > 0 && $fw_si_miv < 3000 ) {
      echo '<div class="notice notice-warning"><p>';
      echo esc_html(
        sprintf(
          /* translators: 1: Current PHP max_input_vars value (integer). */
          __(
            'PHP max_input_vars is %1$d. Saving this screen sends many fields; if the limit is too low, some settings can be dropped silently (looks like random options not saving). Ask your host to raise max_input_vars to 3000 or higher in php.ini or .user.ini. If allowed, you can try early ini_set in wp-config.php before loading WordPress.',
            'searchus'
          ),
          $fw_si_miv
        )
      );
      echo '</p></div>';
    }
  }

    
/* =========================================
   EDIT SESSION NOTICE (Read-Only Users)
========================================= */

$edit_session = fw_si_get_edit_session();

// Only show "Editing in progress" notice if Multi-User Mode is enabled
$multi_user_mode = function_exists( 'fw_si_is_multi_user_mode_enabled' ) ? fw_si_is_multi_user_mode_enabled() : false;
$current_user_id = get_current_user_id();
$is_active_editor = fw_si_is_active_editor();

if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
  fw_si_plugin_diagnostic_log( '[DEBUG] Page Load Notice Check: current_user=' . $current_user_id . ', multi_user_mode=' . ( $multi_user_mode ? 'ON' : 'OFF' ) . ', has_session=' . ( $edit_session ? 'YES' : 'NO' ) . ', is_active_editor=' . ( $is_active_editor ? 'YES' : 'NO' ) );
}

if ( $multi_user_mode && $edit_session && ! $is_active_editor ) {

  $user = get_user_by( 'id', (int) $edit_session['user_id'] );
  $name = $user ? $user->display_name : __( 'Another user', 'searchus' );

  $remaining = max( 0, (int) $edit_session['expires_at'] - time() );
  $minutes   = ceil( $remaining / 60 );

  $remaining = max( 0, (int) $edit_session['expires_at'] - time() );
  
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[DEBUG] Page Load Notice: Rendering notice for editor=' . $name . ' (user_id=' . $edit_session['user_id'] . '), expires_at=' . $edit_session['expires_at'] . ', remaining=' . $remaining . 's' );
  }
  ?>
  <div class="notice notice-info fw-si-edit-session-notice" data-expires-at="<?php echo esc_attr( (int) $edit_session['expires_at'] ); ?>">
    <p>
      <strong><?php esc_html_e( 'Editing in progress.', 'searchus' ); ?></strong><br>
      <?php
      echo esc_html( sprintf(
        /* translators: %s: Display name of the user who holds the edit lock. */
        __( '%s is currently editing SearchUs AI – Site Search for WordPress and WooCommerce settings. You can view configuration, but editing is temporarily disabled.', 'searchus' ),
        $name
      ) );
      ?>
    </p>
    <?php if ( $remaining > 0 ): ?>
    <p class="description fw-si-edit-session-countdown">
      <?php echo esc_html__( 'Editing access may become available in', 'searchus' ); ?> <span class="fw-si-edit-session-remaining">—</span>.
    </p>
    <?php endif; ?>
  </div>
  <?php
} else {
  if ( $edit_session && ! $is_active_editor ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[DEBUG] Page Load Notice: NOT rendering (multi_user_mode=OFF, session exists but user is not editor)' );
    }
  }
}

  /* =========================================
     INDEX OVER CAP NOTICE — only when activated
     ========================================= */
  $show_activated_notices = function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated();
  if ( $show_activated_notices && function_exists( 'fw_si_get_url_cap' ) && function_exists( 'fw_si_get_indexed_url_count' ) ) {
    $url_cap = fw_si_get_url_cap();
    if ( $url_cap > 0 ) {
      $used = fw_si_get_indexed_url_count();
      if ( $used > $url_cap ) {
        ?>
        <div class="notice notice-warning is-dismissible">
          <p>
            <strong><?php esc_html_e( 'Index exceeds plan limit.', 'searchus' ); ?></strong><br>
            <?php
            echo esc_html(
              sprintf(
                /* translators: 1: URL count synced from API, 2: plan URL cap */
                __( 'SearchUs reports %1$s URLs counted toward this license; your plan allows %2$s. Run a full reindex to trim the index to the cap, or upgrade for a higher limit. (The blue Usage box uses the same API numbers.)', 'searchus' ),
                number_format_i18n( (int) $used ),
                number_format_i18n( (int) $url_cap )
              )
            );
            ?>
          </p>
        </div>
        <?php
      }
    }
  }

  /* SERP theme reset flash (transient only — avoids sticky ?fw_serp_theme_reset=1 via Save referer). */
  if ( get_transient( 'fw_si_serp_theme_reset_notice' ) ) {
    delete_transient( 'fw_si_serp_theme_reset_notice' );
    if ( ! $is_save ) {
      echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'SERP colors were reset to defaults.', 'searchus' ) . '</p></div>';
    }
  }

  /* =========================================
     SAVE WINS - suppress all action notices
     ========================================= */
  if ( $is_save ) {
    echo '<div class="notice notice-success is-dismissible"><p>'
      . esc_html__( 'Settings saved.', 'searchus' )
      . '</p></div>';
    return;
  }

  if ( isset( $_GET['fw_si_serp_reset_denied'] ) && sanitize_text_field( wp_unslash( (string) $_GET['fw_si_serp_reset_denied'] ) ) === '1' ) {
    echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Reset Colors is only available while settings are unlocked for editing.', 'searchus' ) . '</p></div>';
  }

  /* =========================================
   REINDEX REQUIRED NOTICE — only when activated (no reindex nag on activation screen)
========================================= */
  $fw_notice = isset( $_GET['fw_notice'] )
    ? sanitize_key( wp_unslash( $_GET['fw_notice'] ) )
    : null;

  if ( $fw_notice === 'reindex_required_complete' ) {
    delete_option( 'fw_si_reindex_required' );
  }

  // Reindex notice is shown only via JS (fw_si_check_reindex_required AJAX) so it never appears on the activation screen.
  // PHP used to output it here when $show_activated_notices; that path could show a stale notice after deactivate (e.g. cache).
  // JS runs only when .fw-si-unactivated is absent and backend returns required: true only when license is activated.

  /* =========================================
     ACTION NOTICES (lock / reindex)
     ========================================= */
  if ( ! $fw_notice ) {
      return;
    }

  $map = [
    'locked'    => __( 'Settings locked.', 'searchus' ),
    'unlocked'  => __( 'Settings unlocked.', 'searchus' ),
    'reindexed' => __( 'Search index rebuilt successfully.', 'searchus' ),
    'crawl_enabled'  => __( 'Index engine enabled.', 'searchus' ),
    'crawl_paused'   => __( 'Index engine paused.', 'searchus' ),
    'crawl_ran' => __( 'One queued item was indexed.', 'searchus' ),
    'crawl_cleared' => __( 'Crawl queue cleared.', 'searchus' ),
    'reindex_required_complete' => __( 'Search index rebuilt for the current version.', 'searchus' ),
  ];

  if ( isset($map[$fw_notice]) ) {
      echo '<div class="notice notice-success is-dismissible"><p>'
        . esc_html( $map[$fw_notice] )
        . '</p></div>';
    }

  // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
});

/* =========================================================
   REINDEX GLOBAL STATE HELPERS
========================================================= */

/**
 * Clear reindex state and restore lock/crawl from pre-reindex values.
 * Used by stale cleanup and by "Reset to fresh trial" (ensures clean UI after reset).
 */
function fw_si_clear_reindex_state() {
	delete_option( 'fw_si_reindex_running' );
	delete_option( 'fw_si_reindex_started_at' );
	delete_option( 'fw_si_reindex_job_id' );
	delete_transient( 'fw_si_poll_fail_count' );
	$prev_lock = get_option( 'fw_si_settings_locked_before_reindex', true );
	update_option( 'fw_si_settings_locked', (bool) $prev_lock, false );
	delete_option( 'fw_si_settings_locked_before_reindex' );
	$prev_crawl = get_option( 'fw_si_crawl_enabled_before_reindex', true );
	update_option( 'fw_si_crawl_enabled', (bool) $prev_crawl, false );
	delete_option( 'fw_si_crawl_enabled_before_reindex' );
}

/**
 * Clear stale reindex state (recovery from crashed/interrupted reindex).
 * Same 15-minute threshold as fw_si_run_reindex and scheduled-reindex.
 */
function fw_si_clear_stale_reindex_state() {
	$running = get_option( 'fw_si_reindex_running', false );
	if ( ! $running ) {
		return;
	}
	$started = (int) get_option( 'fw_si_reindex_started_at', 0 );
	$stale_after = 15 * 60;
	if ( $started <= 0 || ( time() - $started ) <= $stale_after ) {
		return;
	}
	fw_si_clear_reindex_state();
}

function fw_si_is_reindex_running() {
	return (bool) get_option( 'fw_si_reindex_running', false );
}
/* =========================================================
   GLOBAL MUTABILITY CHECK (AUTHORITATIVE)
========================================================= */

function fw_si_is_mutable() {

  if ( get_option( 'fw_si_reindex_running', false ) ) {
    return false;
  }

  $settings_locked = (bool) get_option( 'fw_si_settings_locked', true );
  $session = fw_si_get_edit_session();

  // Unlocked with no session = stale; treat as locked
  if ( ! $settings_locked && ! $session ) {
    return false;
  }

  // Unlocked but another user has the session (Multi-User Mode only)
  if ( ! $settings_locked && fw_si_edit_session_blocks_current_user() ) {
    return false;
  }

  return ! $settings_locked;
}

/**
 * Whether the current user may change settings on the main SearchUs settings screen.
 * Matches the $can_edit gate used when rendering that page (unlock + edit session).
 */
function fw_si_settings_page_can_edit(): bool {
	$settings_locked = (bool) get_option( 'fw_si_settings_locked', true );

	return ! $settings_locked && ! fw_si_edit_session_blocks_current_user();
}

/* =========================================================
   USAGE NOTICE (top banner — show only with real usage; dismiss + 80% re-show)
========================================================= */

if ( ! defined( 'FW_SI_USER_META_USAGE_NOTICE_DISMISSED' ) ) {
	define( 'FW_SI_USER_META_USAGE_NOTICE_DISMISSED', 'fw_si_usage_notice_dismissed' );
}

/**
 * Billable query pool for admin usage line (GET /v1/usage: query_pool_total = included + blocks on paid primary).
 *
 * @param array<string,mixed> $usage Usage payload from API.
 * @return int|null Positive cap, or null if unknown.
 */
function fw_si_usage_query_display_cap( array $usage ): ?int {
	$pool = isset( $usage['query_pool_total'] ) ? (int) $usage['query_pool_total'] : 0;
	if ( $pool > 0 ) {
		return $pool;
	}
	$qc = isset( $usage['query_cap'] ) ? (int) $usage['query_cap'] : 0;
	return $qc > 0 ? $qc : null;
}

/**
 * Query usage percent string for notice (matches X / pool denominator).
 *
 * @param array<string,mixed> $usage Usage payload from API.
 */
function fw_si_usage_query_percent_string( array $usage ): ?string {
	$qu  = isset( $usage['query_usage'] ) ? (int) $usage['query_usage'] : ( isset( $usage['query_count'] ) ? (int) $usage['query_count'] : 0 );
	$cap = fw_si_usage_query_display_cap( $usage );
	if ( $cap === null || $cap <= 0 ) {
		return null;
	}
	$pct = (int) round( ( $qu / $cap ) * 100.0 );
	return (string) $pct . '%';
}

/**
 * Highest usage percent among period (overall) queries and finite index cap (for re-show threshold).
 *
 * @param array<string,mixed> $usage Usage payload from API.
 * @return float|null Null when no capped percentage applies (e.g. all unlimited).
 */
function fw_si_usage_notice_max_percent( array $usage ): ?float {
	$cap_unl = defined( 'FW_SI_CAP_UNLIMITED' ) ? (int) FW_SI_CAP_UNLIMITED : 999999;
	$qu      = isset( $usage['query_usage'] ) ? (int) $usage['query_usage'] : ( isset( $usage['query_count'] ) ? (int) $usage['query_count'] : 0 );
	$qc      = fw_si_usage_query_display_cap( $usage );
	$idx_used = isset( $usage['index_count'] ) ? (int) $usage['index_count'] : 0;
	$idx_cap  = isset( $usage['index_cap'] ) && $usage['index_cap'] !== '' && $usage['index_cap'] !== null
		? (int) $usage['index_cap']
		: null;

	$pcts = [];
	if ( $qc !== null && $qc > 0 ) {
		$pcts[] = ( $qu / $qc ) * 100.0;
	}
	if ( $idx_cap !== null && $idx_cap >= 0 && $idx_cap < $cap_unl && $idx_cap > 0 ) {
		$iu = max( 0, $idx_used );
		$pcts[] = min( 100.0, ( $iu / $idx_cap ) * 100.0 );
	}
	if ( empty( $pcts ) ) {
		return null;
	}
	return max( $pcts );
}

/**
 * Whether usage counts justify showing the banner (period/overall queries and indexed URLs only).
 *
 * @param array<string,mixed> $usage Usage payload from API.
 */
function fw_si_usage_notice_has_usage( array $usage ): bool {
	$qu    = isset( $usage['query_usage'] ) ? (int) $usage['query_usage'] : ( isset( $usage['query_count'] ) ? (int) $usage['query_count'] : 0 );
	$idx_u = isset( $usage['index_count'] ) ? (int) $usage['index_count'] : 0;
	if ( $qu > 0 || $idx_u > 0 ) {
		return true;
	}
	// Show the usage banner whenever the API reports finite plan limits, even at 0/0 counts
	// (month rollover, transient gaps, or first load) so the block does not vanish silently.
	$cap_unl = defined( 'FW_SI_CAP_UNLIMITED' ) ? (int) FW_SI_CAP_UNLIMITED : 999999;
	$idx_cap = isset( $usage['index_cap'] ) && $usage['index_cap'] !== '' && $usage['index_cap'] !== null
		? (int) $usage['index_cap']
		: null;
	if ( $idx_cap !== null && $idx_cap > 0 && $idx_cap < $cap_unl ) {
		return true;
	}
	$qcap = isset( $usage['query_cap'] ) ? (int) $usage['query_cap'] : 0;
	if ( $qcap > 0 ) {
		return true;
	}
	$pool = isset( $usage['query_pool_total'] ) ? (int) $usage['query_pool_total'] : 0;
	return $pool > 0;
}

/**
 * Whether to render the usage banner on the main SearchUs settings screen (page=searchus body).
 * Does not consult dismiss user meta — merchants need reliable caps/usage; dismiss only hides until reload (JS).
 *
 * @param array<string,mixed> $usage Usage payload from GET /v1/usage.
 */
function fw_si_should_render_settings_usage_banner( array $usage ): bool {
	if ( ! is_array( $usage ) || ! empty( $usage['invalid'] ) ) {
		return false;
	}
	if ( fw_si_usage_notice_has_usage( $usage ) ) {
		return true;
	}
	$plan = isset( $usage['plan_name'] ) && is_string( $usage['plan_name'] ) ? trim( $usage['plan_name'] ) : '';
	return $plan !== '' && strcasecmp( $plan, 'Free' ) !== 0;
}

/**
 * Whether to render the dismissible usage notice for the current admin user.
 */
function fw_si_should_render_usage_notice( array $usage ): bool {
	if ( ! fw_si_usage_notice_has_usage( $usage ) ) {
		return false;
	}
	$uid = get_current_user_id();
	if ( ! $uid ) {
		return true;
	}
	$dismissed = get_user_meta( $uid, FW_SI_USER_META_USAGE_NOTICE_DISMISSED, true );
	if ( $dismissed !== '1' && $dismissed !== 1 && $dismissed !== true ) {
		return true;
	}
	$over        = isset( $usage['overage_blocks'] ) ? (int) $usage['overage_blocks'] : 0;
	$over_billed = isset( $usage['overage_blocks_billed'] ) ? (int) $usage['overage_blocks_billed'] : 0;
	// Attribution on (over the allowance and not paying): show again even if dismissed.
	if ( $over > 0 || $over_billed > 0 || ! empty( $usage['attribution_reason'] ) ) {
		return true;
	}
	$max_pct = fw_si_usage_notice_max_percent( $usage );
	if ( $max_pct === null ) {
		// No %-of-cap to compare to 80%; still show if there is any metered usage so dismiss is not a black hole.
		$qu2    = isset( $usage['query_usage'] ) ? (int) $usage['query_usage'] : ( isset( $usage['query_count'] ) ? (int) $usage['query_count'] : 0 );
		$idx_u2 = isset( $usage['index_count'] ) ? (int) $usage['index_count'] : 0;
		return $qu2 > 0 || $idx_u2 > 0;
	}
	return $max_pct >= 80.0;
}

/* =========================================================
   EDIT SESSION HELPERS (Single Active Editor)
========================================================= */

/**
 * Debug log for edit session (only when FW_SI_DEBUG_EDIT_SESSION is defined and true).
 *
 * Enable: Add to wp-config.php (before "That's all, stop editing"):
 *   define( 'FW_SI_DEBUG_EDIT_SESSION', true );
 *
 * Also requires FW_SI_DIAGNOSTIC_LOG (see tier.php). Log location: wp-content/debug.log (enable WP_DEBUG_LOG if you use debug.log).
 * On Kinsta: MyKinsta → Sites → Site → Logs, or SSH and tail wp-content/debug.log.
 */
function fw_si_edit_session_log( $message, $context = [] ) {
  if ( ! defined( 'FW_SI_DEBUG_EDIT_SESSION' ) || ! FW_SI_DEBUG_EDIT_SESSION ) {
    return;
  }
  if ( ! function_exists( 'fw_si_debug_plugin_log_enabled' ) || ! fw_si_debug_plugin_log_enabled() ) {
    return;
  }
  $user = wp_get_current_user();
  $uid  = get_current_user_id();
  $line = '[FW_SI] ' . $message . ' | user_id=' . $uid . ' user=' . ( $user->display_name ?: '?' );
  if ( ! empty( $context ) ) {
    $line .= ' | ' . json_encode( $context );
  }
  fw_si_plugin_diagnostic_log( $line );
}

function fw_si_get_edit_session() {
  $session = get_option( 'fw_si_edit_session', null );

  if ( ! is_array( $session ) ) {
    return null;
  }

  $user_id    = isset( $session['user_id'] ) ? (int) $session['user_id'] : 0;
  $expires_at = isset( $session['expires_at'] ) ? (int) $session['expires_at'] : 0;

  if ( ! $user_id || ! $expires_at ) {
    return null;
  }

  // Expired session - clean up
  if ( time() >= $expires_at ) {
    delete_option( 'fw_si_edit_session' );
    return null;
  }

  // Check if session was created with a different TTL (detect config changes)
  $current_ttl = fw_si_get_edit_session_ttl();
  $session_ttl = isset( $session['ttl'] ) ? (int) $session['ttl'] : null;
  
  // If TTL changed significantly (more than 10% difference), invalidate old session
  if ( $session_ttl !== null && abs( $session_ttl - $current_ttl ) > ( $current_ttl * 0.1 ) ) {
    delete_option( 'fw_si_edit_session' );
    return null;
  }

  return [
    'user_id'    => $user_id,
    'expires_at' => $expires_at,
  ];
}

/**
 * Read edit session directly from DB, bypassing object cache.
 * Use when consistency across requests is critical (e.g. claim flow).
 *
 * @return array|null Same shape as fw_si_get_edit_session(), or null
 */
function fw_si_get_edit_session_from_db() {
  global $wpdb;

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass object cache for edit session consistency.
  $value = $wpdb->get_var( $wpdb->prepare(
    "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
    'fw_si_edit_session'
  ) );

  if ( $value === null || $value === '' ) {
    return null;
  }

  $session = maybe_unserialize( $value );
  if ( ! is_array( $session ) ) {
    return null;
  }

  $user_id    = isset( $session['user_id'] ) ? (int) $session['user_id'] : 0;
  $expires_at = isset( $session['expires_at'] ) ? (int) $session['expires_at'] : 0;

  if ( ! $user_id || ! $expires_at ) {
    return null;
  }

  if ( time() >= $expires_at ) {
    delete_option( 'fw_si_edit_session' );
    return null;
  }

  // Check if session was created with a different TTL
  $current_ttl = fw_si_get_edit_session_ttl();
  $session_ttl = isset( $session['ttl'] ) ? (int) $session['ttl'] : null;
  
  // If TTL changed significantly (more than 10% difference), invalidate old session
  if ( $session_ttl !== null && abs( $session_ttl - $current_ttl ) > ( $current_ttl * 0.1 ) ) {
    delete_option( 'fw_si_edit_session' );
    return null;
  }

  return [
    'user_id'    => $user_id,
    'expires_at' => $expires_at,
  ];
}

/**
 * Check if the current user is the active editor
 */
function fw_si_is_active_editor() {
  $session = fw_si_get_edit_session();
  if ( ! $session ) return false;

  return (int) $session['user_id'] === get_current_user_id();
}

/**
 * Whether another admin's edit session stops the current user from editing.
 * Only with Multi-User Mode on; with it off, any admin can unlock and edit.
 */
function fw_si_edit_session_blocks_current_user(): bool {
  if ( ! ( function_exists( 'fw_si_is_multi_user_mode_enabled' ) && fw_si_is_multi_user_mode_enabled() ) ) {
    return false;
  }
  return fw_si_get_edit_session() && ! fw_si_is_active_editor();
}

/**
 * Get edit session TTL in seconds.
 * For testing: add define( 'FW_SI_EDIT_SESSION_TTL', 30 ); to wp-config.php to use 30s.
 *
 * @return int
 */
function fw_si_get_edit_session_ttl() {
  if ( defined( 'FW_SI_EDIT_SESSION_TTL' ) && FW_SI_EDIT_SESSION_TTL > 0 ) {
    return (int) FW_SI_EDIT_SESSION_TTL;
  }
  return 1800;
}

/**
 * Attempt to claim the edit session for the current user
 * Returns true on success, false if another editor owns it
 *
 * @param int  $ttl   Session TTL in seconds (default from fw_si_get_edit_session_ttl())
 * @param bool $force If true, take over even when another user has it (reclaim)
 */
function fw_si_claim_edit_session( $ttl = null, $force = false ) {
  global $wpdb;

  if ( $ttl === null ) {
    $ttl = fw_si_get_edit_session_ttl();
  }

  $current_user = get_current_user_id();
  if ( ! $current_user ) return false;

  /* Serialize claims to prevent race when two users unlock simultaneously */
  $lock_name = 'fw_si_claim_edit_session';
  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock for edit-session claim.
  $acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
  if ( $acquired != 1 ) {
    fw_si_edit_session_log( 'claim_lock_timeout' );
    return false;
  }

  /* Read directly from DB to avoid stale object cache / read-replica lag */
  $existing = fw_si_get_edit_session_from_db();

  fw_si_edit_session_log( 'claim_inside_lock', [
    'existing' => $existing ? $existing['user_id'] : null,
    'current'  => $current_user,
  ] );

  /* Session already owned by another user — block unless force (take over) */
  if ( ! $force && $existing && (int) $existing['user_id'] !== $current_user ) {
    fw_si_edit_session_log( 'claim_blocked_in_fn', [ 'owner' => $existing['user_id'] ] );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    return false;
  }

  /* Re-check immediately before write */
  $existing = fw_si_get_edit_session_from_db();
  if ( ! $force && $existing && (int) $existing['user_id'] !== $current_user ) {
    fw_si_edit_session_log( 'claim_blocked_recheck', [ 'owner' => $existing['user_id'] ] );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    return false;
  }

  update_option(
    'fw_si_edit_session',
    [
      'user_id'    => $current_user,
      'expires_at' => time() + (int) $ttl,
      'ttl'        => (int) $ttl,  // Store TTL to detect config changes
    ],
    false
  );
  
  // Force cache refresh to ensure immediate reads get the fresh value
  wp_cache_delete( 'fw_si_edit_session', 'options' );

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
  $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
  return true;
}

/**
 * Refresh the active edit session (extend expiry)
 */
function fw_si_refresh_edit_session( $ttl = null ) {
  if ( $ttl === null ) {
    $ttl = fw_si_get_edit_session_ttl();
  }

  if ( ! fw_si_is_active_editor() ) {
    return false;
  }

  $session = fw_si_get_edit_session();
  if ( ! $session ) return false;

  update_option(
    'fw_si_edit_session',
    [
      'user_id'    => (int) $session['user_id'],
      'expires_at' => time() + (int) $ttl,
      'ttl'        => (int) $ttl,  // Store TTL to detect config changes
    ],
    false
  );
  
  // Force cache refresh to ensure immediate reads get the fresh value
  wp_cache_delete( 'fw_si_edit_session', 'options' );

  return true;
}

/**
 * Release the edit session if owned by current user
 */
function fw_si_release_edit_session() {

  if ( ! fw_si_is_active_editor() ) {
    return false;
  }

  delete_option( 'fw_si_edit_session' );
  return true;
}

/* =========================================================
   AJAX - EDIT SESSION STATE
========================================================= */

add_action( 'wp_ajax_fw_si_get_edit_session', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  $session = fw_si_get_edit_session();
  $multi_user_mode = function_exists( 'fw_si_is_multi_user_mode_enabled' ) ? fw_si_is_multi_user_mode_enabled() : false;
  $current_user_id = get_current_user_id();

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[DEBUG] fw_si_get_edit_session AJAX: current_user=' . $current_user_id . ', multi_user_mode=' . ( $multi_user_mode ? 'ON' : 'OFF' ) );
  }

  if ( ! $session ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[DEBUG] fw_si_get_edit_session AJAX: No active session' );
    }
    wp_send_json_success([
      'active'      => false,
      'is_editor'   => false,
      'expires_at'  => null,
      'editor_name' => null,
      'locked'      => (bool) get_option( 'fw_si_settings_locked', true ),
    ]);
  }

  $user   = get_user_by( 'id', (int) $session['user_id'] );
  $locked = (bool) get_option( 'fw_si_settings_locked', true );
  $is_active_editor = fw_si_is_active_editor();

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[DEBUG] fw_si_get_edit_session AJAX: session_user=' . $session['user_id'] . ', is_active_editor=' . ( $is_active_editor ? 'YES' : 'NO' ) . ', expires_at=' . $session['expires_at'] );
  }

  // Multi-User OFF: Hide editor name from non-editors (no "editing in progress" warnings)
  $editor_name = null;
  if ( $multi_user_mode || $is_active_editor ) {
    $editor_name = $user ? $user->display_name : null;
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[DEBUG] fw_si_get_edit_session AJAX: Revealing editor_name=' . $editor_name . ' (multi_user_mode=' . ( $multi_user_mode ? 'ON' : 'OFF' ) . ')' );
    }
  } else {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[DEBUG] fw_si_get_edit_session AJAX: Hiding editor_name (multi_user_mode=OFF and user is not editor)' );
    }
  }

  wp_send_json_success([
    'active'      => true,
    'is_editor'   => $is_active_editor,
    'expires_at'  => (int) $session['expires_at'],
    'editor_name' => $editor_name,
    'locked'      => $locked,
  ]);
});


/**
 * Lock AJAX must return JSON when the page has been open long enough for the nonce to expire.
 * check_ajax_referer() dies with "-1", which the lock button treats as "settings are locked".
 */
function fw_si_require_lock_ajax_nonce(): void {
  $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';
  if ( ! wp_verify_nonce( $nonce, 'fw_si_lock_toggle' ) ) {
    wp_send_json_error( [ 'reason' => 'nonce_expired' ] );
  }
}

add_filter( 'heartbeat_received', function ( $response, $data ) {
  if ( empty( $data['fw_si_refresh_nonces'] ) || ! current_user_can( 'manage_options' ) ) {
    return $response;
  }
  $response['fw_si_lock_nonce']  = wp_create_nonce( 'fw_si_lock_toggle' );
  $response['fw_si_admin_nonce'] = wp_create_nonce( 'fw_si_admin_settings' );
  return $response;
}, 10, 2 );

add_action( 'wp_ajax_fw_si_claim_edit_session', function () {

  fw_si_require_lock_ajax_nonce();
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  $force = ! empty( sanitize_text_field( wp_unslash( $_POST['force'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in fw_si_require_lock_ajax_nonce().
  // Multi-User Mode off: no single-editor rule; unlocking just records the latest editor.
  if ( ! ( function_exists( 'fw_si_is_multi_user_mode_enabled' ) && fw_si_is_multi_user_mode_enabled() ) ) {
    $force = true;
  }

  /* Use direct DB read to avoid stale object cache (Redis, etc.) or read-replica lag. */
  $existing = fw_si_get_edit_session_from_db();

  fw_si_edit_session_log( 'claim_ajax', [
    'force'    => $force,
    'existing' => $existing ? [ 'user_id' => $existing['user_id'], 'expires_at' => $existing['expires_at'] ] : null,
    'current'  => get_current_user_id(),
    'blog_id'  => get_current_blog_id(),
  ] );

  /* Block only when another user owns the session; same user can use multiple tabs. */
  if ( ! $force && $existing && (int) $existing['user_id'] !== get_current_user_id() ) {
    fw_si_edit_session_log( 'claim_blocked_precheck', [ 'owner' => $existing['user_id'] ] );
    $user = get_user_by( 'id', (int) $existing['user_id'] );

    wp_send_json_error([
      'editor_name' => $user ? $user->display_name : __( 'Another user', 'searchus' ),
      'expires_at'  => (int) $existing['expires_at'],
      'reason'      => 'held_by_other',
    ]);
  }

  // Retry claim once — GET_LOCK can miss under brief contention after long idle tabs re-focus.
  $claimed = fw_si_claim_edit_session( null, $force );
  if ( ! $claimed ) {
    usleep( 250000 ); // 250ms
    $claimed = fw_si_claim_edit_session( null, $force );
  }
  if ( ! $claimed ) {
    fw_si_edit_session_log( 'claim_blocked_inside' );
    $session = fw_si_get_edit_session_from_db();
    // Same user still owns session: treat as success (contention resolved by re-read).
    if ( $session && (int) $session['user_id'] === get_current_user_id() ) {
      $claimed = true;
      $session = fw_si_claim_edit_session( null, true ) ? fw_si_get_edit_session_from_db() : $session;
    }
  }
  if ( ! $claimed ) {
    $session = fw_si_get_edit_session_from_db();
    $user    = $session ? get_user_by( 'id', (int) $session['user_id'] ) : null;

    wp_send_json_error([
      'editor_name' => $user ? $user->display_name : __( 'Another user', 'searchus' ),
      'expires_at'  => $session ? (int) $session['expires_at'] : null,
      'reason'      => 'claim_failed',
    ]);
  }

  $session = fw_si_get_edit_session();
  if ( ! $session ) {
    $session = fw_si_get_edit_session_from_db();
  }
  $locked = (bool) get_option( 'fw_si_settings_locked', true );

  fw_si_edit_session_log( 'claim_success', [ 'expires_at' => $session ? $session['expires_at'] : null ] );

  wp_send_json_success([
    'expires_at' => $session ? (int) $session['expires_at'] : null,
    'locked'     => $locked,
  ]);
});


add_action( 'wp_ajax_fw_si_refresh_edit_session', function () {

  fw_si_require_lock_ajax_nonce();
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  if ( ! fw_si_refresh_edit_session() ) {
    wp_send_json_error();
  }

  $session = fw_si_get_edit_session();

  wp_send_json_success([
    'expires_at' => $session ? (int) $session['expires_at'] : null,
  ]);
});  

/* =========================================================
   AJAX - TOGGLE SETTINGS LOCK
========================================================= */
add_action( 'wp_ajax_fw_si_toggle_lock_ajax', function () {

  fw_si_require_lock_ajax_nonce();
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  // Prefer explicit locked=0|1 (avoids flip races after idle tabs). Fall back to toggle.
  $has_desired = array_key_exists( 'locked', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in fw_si_require_lock_ajax_nonce().
  if ( $has_desired ) {
    $locked = (bool) (int) sanitize_text_field( wp_unslash( (string) $_POST['locked'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in fw_si_require_lock_ajax_nonce().
  } else {
    $locked = ! (bool) get_option( 'fw_si_settings_locked', true );
  }

  update_option( 'fw_si_settings_locked', $locked, false );
  
  // FORCE cache refresh (Kinsta / persistent object cache safe)
  wp_cache_delete( 'fw_si_settings_locked', 'options' );
  wp_cache_flush();

  // When locking, release edit session so another user can claim it
  if ( $locked ) {
    fw_si_release_edit_session();
  }

  wp_send_json_success([
    'locked' => $locked,
  ]);
});

/* =========================================================
   INDEX ENGINE UI STATE (READ-ONLY)
========================================================= */

function fw_si_get_index_ui_state( $post_id ) {

  $meta = get_option( 'fw_si_index_meta', [] );
  $entry = $meta[ $post_id ] ?? [];

  return [
    'first_indexed_at' => $entry['first_indexed_at'] ?? null,
    'last_indexed_at'  => $entry['last_indexed_at'] ?? null,
    'last_removed_at'  => $entry['last_removed_at'] ?? null,
    'last_action'      => $entry['last_action'] ?? null,
  ];
}

/* =========================================================
   INDEX ENGINE - ACTIVITY STATS RENDER
========================================================= */

function fw_si_render_index_engine_stats() {
  $crawl_enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  $queue = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
  $queue_size = function_exists( 'fw_si_get_crawl_queue_display_count' ) ? fw_si_get_crawl_queue_display_count( $queue ) : ( is_array( $queue ) ? count( $queue ) : 0 );
  $last_run = get_option( 'fw_si_crawl_last_run', 0 );

  // Status text: when disabled always show "Auto-Crawl Disabled"; when enabled show queue state
  $status_text = fw_si_get_crawl_status_text( $crawl_enabled, $queue_size, fw_si_get_crawl_awaiting_only_count( $queue ) );
  ?>
  <p class="description">
    <strong><?php esc_html_e( 'Status:', 'searchus' ); ?></strong> <span class="fw-si-index-status"><?php echo esc_html( $status_text ); ?></span><br>
    <strong><?php esc_html_e( 'Queued items:', 'searchus' ); ?></strong> <span class="fw-si-queue-count"><?php echo esc_html( $queue_size ); ?></span>
  </p>
  <?php
}

/* =========================================================
   REINDEX LIMIT STATUS DISPLAY
========================================================= */

function fw_si_render_reindex_limit_status() {
  echo '<p class="description" id="fw-si-reindex-limit-status"><strong>' . esc_html__( 'Reindex limits:', 'searchus' ) . '</strong> ';
  esc_html_e( 'Managed by your SearchUs plan on the service. If a reindex is not allowed, you will be told when you try.', 'searchus' );
  echo '</p>';
}

/* =========================================================
   REINDEX BUTTON RENDER
========================================================= */

function fw_si_render_reindex_button() {
  if ( fw_si_is_reindex_running() ) {
    ?>
    <span class="fw-si-reindex-running">
      <span class="dashicons dashicons-update spin"></span>
      <?php esc_html_e( 'Reindexing', 'searchus' ); ?>
    </span>
    <?php
  } else {
    ?>

    <button
      type="button"
      class="button fw-si-reindex fw-drawer-button"
    >
      <span class="dashicons dashicons-update" aria-hidden="true"></span>
      <span><?php esc_html_e( 'Reindex', 'searchus' ); ?></span>
    </button>

    <?php
  }
}

/**
 * Billing / subscription management URL (usage banner, upgrade CTAs).
 *
 * @return string
 */
function fw_si_get_manage_subscription_url(): string {
  return (string) apply_filters( 'fw_si_manage_subscription_url', 'https://searchus.io/account' );
}

/* =========================================================
   URL USAGE EXTRAS (All Index Logs — not-indexed count + at-cap messaging; no full JSON export)
========================================================= */
function fw_si_render_url_usage_block() {
  if ( ! function_exists( 'fw_si_get_url_cap' ) || ! function_exists( 'fw_si_get_indexed_url_count' ) ) {
    return;
  }
  $url_cap = fw_si_get_url_cap();
  if ( $url_cap <= 0 ) {
    return;
  }
  $used          = fw_si_get_indexed_url_count();
  $not_indexed   = function_exists( 'fw_si_get_published_not_indexed_count' ) ? fw_si_get_published_not_indexed_count() : 0;
  $not_display   = function_exists( 'fw_si_get_usage_not_indexed_display_count' ) ? fw_si_get_usage_not_indexed_display_count() : $not_indexed;

  // After reinstall with no classification stats, the raw eligible count is inflated by
  // default media settings (orphaned attachments). The display function returns 0 in that
  // case — also zero out the raw count so this notification block doesn't show it.
  if ( $not_display <= 0 && $not_indexed > 0 ) {
    $_fw_cap_opt  = defined( 'FW_SI_OPTION_LAST_INDEX_CAPPED_STATS' ) ? FW_SI_OPTION_LAST_INDEX_CAPPED_STATS : 'fw_si_last_index_capped_stats';
    $_fw_inel_opt = defined( 'FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS' ) ? FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS : 'fw_si_last_index_ineligible_stats';
    if ( ! is_array( get_option( $_fw_cap_opt, null ) ) && ! is_array( get_option( $_fw_inel_opt, null ) ) ) {
      $not_indexed = 0;
    }
  }

  $at_cap        = ( $used >= $url_cap );
  $sub_url       = fw_si_get_manage_subscription_url();
  $faq_inel_url  = function_exists( 'fw_si_get_faq_ineligible_not_indexed_url' ) ? fw_si_get_faq_ineligible_not_indexed_url() : '';
  $capped_n      = function_exists( 'fw_si_get_last_api_index_capped_count' ) ? fw_si_get_last_api_index_capped_count() : 0;
  $content_n     = function_exists( 'fw_si_get_last_api_ineligible_count' ) ? fw_si_get_last_api_ineligible_count() : 0;
  $sent_n        = function_exists( 'fw_si_get_last_full_index_push_item_count' ) ? fw_si_get_last_full_index_push_item_count() : 0;
  $reconcile_gap = function_exists( 'fw_si_get_last_index_run_reconciliation_gap_count' ) ? fw_si_get_last_index_run_reconciliation_gap_count() : max( 0, $not_indexed - $capped_n - $content_n );

  if ( $at_cap ) {
    echo '<div class="fw-si-index-limit-reached">';
    echo '<p class="description fw-si-url-usage-not-indexed" style="margin:0 0 8px 0;">';
    echo esc_html(
      sprintf(
        /* translators: %s: URLs stored (equals plan cap) */
        __( 'Index limit reached (%s URLs stored).', 'searchus' ),
        number_format_i18n( $used )
      )
    );
    echo '</p>';
    if ( $capped_n > 0 ) {
      echo '<p class="description" style="margin:0 0 8px 0;">';
      echo esc_html(
        sprintf(
          /* translators: %s: eligible URLs not stored because the API plan cap was reached. */
          __( '%s additional eligible URLs were not stored. Use Crawl > Inclusion to prioritize content and media within your plan limit.', 'searchus' ),
          number_format_i18n( $capped_n )
        )
      );
      echo '</p>';
    }
    echo '<p class="fw-si-index-limit-upgrade-row" style="margin:0 0 12px 0;">';
    printf(
      '<a href="#crawl-settings" class="button fw-si-open-crawl-settings">%s</a> ',
      esc_html__( 'Review Crawl Inclusion', 'searchus' )
    );
    printf(
      '<a href="%s" target="_blank" rel="noopener noreferrer" class="button button-primary">%s</a>',
      esc_url( $sub_url ),
      esc_html__( 'Upgrade Subscription', 'searchus' )
    );
    echo '</p>';
    echo '</div>';
  } elseif ( $not_indexed > 0 ) {
    $near_cap = ( $url_cap > 0 && $used >= $url_cap * 0.95 );
    echo '<p class="description fw-si-url-usage-not-indexed" style="margin:0 0 12px 0;">';
    if ( $content_n > 0 && $not_display <= 0 ) {
      echo esc_html(
        sprintf(
          /* translators: %s: Number of URLs excluded by content rules. */
          __( '%s URLs excluded by content rules (e.g. logo/icon/favicon naming policy). These were sent to the indexer but did not qualify for search results.', 'searchus' ),
          number_format_i18n( $content_n )
        )
      );
    } elseif ( $content_n > 0 && $not_display > 0 && $near_cap ) {
      echo esc_html(
        sprintf(
          /* translators: 1: Count of published URLs not indexed (plan cap), 2: Count of URLs excluded by content rules. */
          __( '%1$s published URLs are not indexed, likely due to your plan’s index cap. Additionally, %2$s URLs were excluded by content rules (e.g. logo/icon/favicon naming policy).', 'searchus' ),
          number_format_i18n( $not_display ),
          number_format_i18n( $content_n )
        )
      );
      if ( $faq_inel_url !== '' ) {
        echo ' ';
        printf(
          '<a href="%s">%s</a>',
          esc_url( $faq_inel_url ),
          esc_html__( 'Read more', 'searchus' )
        );
      }
    } elseif ( $content_n > 0 && $not_display > 0 ) {
      echo esc_html(
        sprintf(
          /* translators: 1: Count of published URLs not indexed, 2: Count of URLs excluded by content rules. */
          __( '%1$s published URLs are not indexed (may include items excluded by indexer rules). %2$s URLs were excluded by content rules (e.g. logo/icon/favicon naming policy).', 'searchus' ),
          number_format_i18n( $not_display ),
          number_format_i18n( $content_n )
        )
      );
    } elseif ( $not_display > 0 && $near_cap ) {
      echo esc_html(
        sprintf(
          /* translators: %s: Count of published URLs not indexed. */
          __( '%s published URLs are not indexed, likely due to your plan’s index cap.', 'searchus' ),
          number_format_i18n( $not_display )
        )
      );
      if ( $faq_inel_url !== '' ) {
        echo ' ';
        printf(
          '<a href="%s">%s</a>',
          esc_url( $faq_inel_url ),
          esc_html__( 'Read more', 'searchus' )
        );
      }
    } elseif ( $not_display > 0 ) {
      echo esc_html(
        sprintf(
          /* translators: %s: Count of published URLs not indexed. */
          __( '%s published URLs are not indexed (may include items excluded by indexer rules or with no searchable content).', 'searchus' ),
          number_format_i18n( $not_display )
        )
      );
    }
    echo '</p>';
  }
}

/* =========================================================
   INDEX ENGINE - RECENT ACTIVITY RENDER
========================================================= */

function fw_si_render_recent_index_updates( $filter = 'all', $limit = 10, $all_log_page = null, $container_suffix = '' ) {

  // One read per request: first call loads recent + queue; subsequent calls reuse (all three log panels).
  static $cached_recent = null;
  static $cached_queue  = null;
  if ( $cached_recent === null ) {
    wp_cache_delete( 'fw_si_crawl_recent', 'options' );
    $cached_recent = get_option( 'fw_si_crawl_recent', [] );
    $cached_queue  = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
  }
  $recent = is_array( $cached_recent ) ? $cached_recent : [];
  $queue  = $cached_queue;
  $queue_size = is_array( $queue ) ? count( $queue ) : 0;
  
  // Filter logs by type
  $filtered = [];
  foreach ( $recent as $item ) {
    $action = $item['action'] ?? 'indexed';
    
    if ( $filter === 'reindex' ) {
      // Full reindex system events + disabled-type removals from same run (7.2)
      if ( $action === 'full_reindex' || ( $action === 'removed' && ( $item['reason'] ?? '' ) === 'Disabled' ) ) {
        $filtered[] = $item;
      }
    } elseif ( $filter === 'auto-crawl' ) {
      // Only auto-crawl activity: exclude full reindex and reindex-run removals (Disabled)
      if ( $action === 'full_reindex' ) {
        continue;
      }
      if ( $action === 'removed' && ( $item['reason'] ?? '' ) === 'Disabled' ) {
        continue;
      }
      $filtered[] = $item;
    } else {
      // 'all' - everything
      $filtered[] = $item;
    }
  }
  
  $recent = $filtered;
  // All Index Logs: pagination (10 per page)
  $per_page = 10;
  $total = count( $recent );
  $current_page = 1;
  $paginated = $recent;
  if ( $filter !== 'all' ) {
    $safe_limit = max( 1, (int) $limit );
    $paginated = array_slice( $recent, 0, $safe_limit );
  } elseif ( $total > $per_page ) {
    if ( $all_log_page !== null ) {
      $current_page = max( 1, (int) $all_log_page );
    } else {
      // Full page load / refresh: always start on page 1 (no URL param; pagination is AJAX-only).
      $current_page = 1;
    }
    $max_page = (int) ceil( $total / $per_page );
    $current_page = min( $current_page, $max_page );
    $offset = ( $current_page - 1 ) * $per_page;
    $paginated = array_slice( $recent, $offset, $per_page );
  }
  
  $refresh_rate = function_exists( 'fw_si_admin_logs_refresh_seconds' )
    ? (string) fw_si_admin_logs_refresh_seconds()
    : '30';
  
  // Dynamic container ID based on filter (optional suffix for second "all" panel, e.g. reindex drawer, to avoid duplicate IDs)
  $container_id = 'fw-si-logs-' . $filter . ( $container_suffix !== '' ? '-' . $container_suffix : '' );
  ?>

  <div id="<?php echo esc_attr( $container_id ); ?>">

    <?php
    $queue_rows = ( $filter !== 'reindex' && function_exists( 'fw_si_get_crawl_queue_status_rows' ) ) ? fw_si_get_crawl_queue_status_rows( 20 ) : [];
    if ( ! empty( $queue_rows ) ) :
    ?>
    <h4><?php esc_html_e( 'Crawl Queue', 'searchus' ); ?></h4>
    <ul class="fw-si-crawl-queue-status">
      <?php foreach ( $queue_rows as $queue_pid => $queue_label ) : ?>
        <li><?php echo esc_html( get_the_title( $queue_pid ) ?: __( '(Deleted post)', 'searchus' ) ); ?> — <em><?php echo esc_html( $queue_label ); ?></em></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <h4><?php esc_html_e( 'Recent Index Updates', 'searchus' ); ?> <span style="font-weight:normal;color:#666;">(<?php
      echo esc_html( sprintf(
        /* translators: %s: Refresh interval in seconds (numeric string). */
        __( 'refreshes every %ss', 'searchus' ),
        $refresh_rate
      ) );
    ?>)</span></h4>

    <?php if ( empty( $recent ) ): ?>

    <p class="description"><?php esc_html_e( 'No recent index activity.', 'searchus' ); ?></p>

    <?php else: ?>

      <?php if ( $filter === 'all' && $total > $per_page ): ?>
      <p class="description" style="margin-bottom:8px;"><?php
        echo esc_html( sprintf(
          /* translators: %s: Total number of log entries. */
          __( 'Showing %s entries, 10 per page.', 'searchus' ),
          $total
        ) );
      ?></p>
      <?php endif; ?>

      <ul>
        <?php foreach ( $paginated as $i => $item ): ?>
          <?php
            $pid    = (int) ( $item['post_id'] ?? 0 );
            $ptime  = (int) ( $item['time'] ?? 0 );
            $action = $item['action'] ?? 'indexed';
            $reason = $item['reason'] ?? null;

            // Show row when: has post_id, or is reindex/full_reindex, or is removed (Disabled) with label (7.2)
            if (
              ! $pid &&
              ! in_array(
                ( $item['action'] ?? '' ),
                [ 'reindexed', 'full_reindex' ],
                true
              ) &&
              ( ( $item['action'] ?? '' ) !== 'removed' || empty( $item['label'] ) )
            ) continue;

            $is_latest = ( $i === 0 ) && ( $filter !== 'all' || empty( $current_page ) || $current_page === 1 );
          ?>
          <li class="<?php echo $is_latest ? 'fw-si-recent-latest' : ''; ?>">
            <?php
                  if ( $pid ) {
                    echo esc_html( get_the_title( $pid ) ?: __( '(Deleted post)', 'searchus' ) );
                  } else {
                    echo esc_html( $item['label'] ?? __( 'System Event', 'searchus' ) );
                  }
                ?>
            - <?php
                $dt_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
                // IMPORTANT:
                // Use wp_date() instead of date_i18n() to avoid double timezone offsets
                echo esc_html( wp_date( $dt_format, $ptime ) );
                ?>

            <?php if ( $action === 'removed' ): ?>
              <span class="fw-si-badge fw-si-badge--removed">
                <?php
                echo esc_html( sprintf(
                  /* translators: %s: Reason the item was removed (e.g. unpublished). */
                  __( 'Removed from index (%s)', 'searchus' ),
                  $reason ?: __( 'unpublished', 'searchus' )
                ) );
                ?>
              </span>

            <?php elseif ( $action === 'indexed_first' ): ?>
              <span class="fw-si-badge fw-si-badge--first">
                <?php esc_html_e( 'First indexed', 'searchus' ); ?>
              </span>

            <?php elseif ( $action === 'full_reindex' ): ?>
              <span class="fw-si-badge fw-si-badge--full-reindex">
                <?php esc_html_e( 'Full Reindex', 'searchus' ); ?><?php echo ! empty( $item['included'] ) ? ' (' . esc_html( $item['included'] ) . ')' : ''; ?>
              </span>

            <?php elseif ( $action === 'reindexed' ): ?>
              <span class="fw-si-badge fw-si-badge--reindexed">
                <?php esc_html_e( 'Reindexed', 'searchus' ); ?>
              </span>

            <?php elseif ( $action === 'skipped_api_only' || $action === 'edited' ): ?>
              <?php
              // API-only: auto-crawl no longer updates the API index per post; full reindex updates search.
              // Legacy log rows may still use action "edited".
              $pending_label = ( $action === 'edited' )
                ? __( 'Edited — run full reindex for search', 'searchus' )
                : __( 'Run full reindex for search', 'searchus' );
              ?>
              <span class="fw-si-badge fw-si-badge--api-pending" title="<?php echo esc_attr( is_string( $reason ) ? $reason : '' ); ?>">
                <?php echo esc_html( $pending_label ); ?>
              </span>

            <?php elseif ( $action === 'indexed' ): ?>
              <span class="fw-si-badge fw-si-badge--reindexed">
                <?php echo esc_html__( 'Indexed', 'searchus' ); ?>
              </span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>

      <?php if ( $filter === 'all' && $total > $per_page && isset( $max_page ) ): ?>
      <nav class="fw-si-log-pagination" style="margin-top:12px;" aria-label="All Index Logs pagination">
        <span class="displaying-num" style="margin-right:12px;"><?php
          echo esc_html( sprintf(
            /* translators: 1: Current page number, 2: Total number of pages. */
            __( 'Page %1$s of %2$s', 'searchus' ),
            $current_page,
            $max_page
          ) );
        ?></span>
        <?php
        $base_url = add_query_arg( 'page', 'searchus', admin_url( 'admin.php' ) );
        if ( $current_page > 1 ) {
          $prev_url = add_query_arg( 'fw_si_all_log_page', $current_page - 1, $base_url );
          echo '<a href="' . esc_url( $prev_url ) . '" class="button button-small fw-si-all-log-page-link" style="margin-right:4px;" data-page="' . (int) ( $current_page - 1 ) . '">&laquo; ' . esc_html__( 'Previous', 'searchus' ) . '</a>';
        }
        $start = max( 1, $current_page - 2 );
        $end = min( $max_page, $current_page + 2 );
        for ( $p = $start; $p <= $end; $p++ ) {
          $link_url = $p === 1 ? remove_query_arg( 'fw_si_all_log_page', $base_url ) : add_query_arg( 'fw_si_all_log_page', $p, $base_url );
          if ( $p === $current_page ) {
            echo ' <span class="button button-small button-primary" style="margin-right:4px;">' . (int) $p . '</span>';
          } else {
            echo ' <a href="' . esc_url( $link_url ) . '" class="button button-small fw-si-all-log-page-link" style="margin-right:4px;" data-page="' . (int) $p . '">' . (int) $p . '</a>';
          }
        }
        if ( $current_page < $max_page ) {
          $next_url = add_query_arg( 'fw_si_all_log_page', $current_page + 1, $base_url );
          echo ' <a href="' . esc_url( $next_url ) . '" class="button button-small fw-si-all-log-page-link" data-page="' . (int) ( $current_page + 1 ) . '">' . esc_html__( 'Next', 'searchus' ) . ' &raquo;</a>';
        }
        ?>
      </nav>
      <?php endif; ?>

    <?php endif; ?>

  </div>

  <?php
}

/* =========================================================
   AJAX - GET INDEX ENGINE STATE (Option C)
========================================================= */
add_action( 'wp_ajax_fw_si_get_index_engine_state', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  // Crawl state (queue from DB so we see what was written on save)
  $crawl_enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  $queue         = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
  $queue_size    = function_exists( 'fw_si_get_crawl_queue_display_count' ) ? fw_si_get_crawl_queue_display_count( $queue ) : ( is_array( $queue ) ? count( $queue ) : 0 );
  $last_run      = (int) get_option( 'fw_si_crawl_last_run', 0 );

  // Reindex state
  $reindex_running = (bool) get_option( 'fw_si_reindex_running', false );

  // Recent index activity
  $recent = get_option( 'fw_si_crawl_recent', [] );
  $recent = is_array( $recent ) ? array_slice( $recent, 0, 10 ) : [];

  $recent_items = [];

  foreach ( $recent as $item ) {

  $pid = (int) ( $item['post_id'] ?? 0 );

  $recent_items[] = [
    'post_id' => $pid,
    'title'   => $pid
      ? ( get_the_title( $pid ) ?: __( '(Deleted post)', 'searchus' ) )
      : ( $item['label'] ?? __( 'System Event', 'searchus' ) ),
    'time'    => (int) ( $item['time'] ?? 0 ),
    'action'  => $item['action'] ?? 'indexed',
    'reason'  => $item['reason'] ?? null,
  ];
}

  $payload = [
    'crawl' => [
      'enabled'    => $crawl_enabled,
      'queue_size'=> $queue_size,
      'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
      'last_run'  => $last_run ?: null,
    ],
    'reindex' => [
      'running' => $reindex_running,
    ],
    'recent' => $recent_items,
  ];

  $smart404_debug = get_transient( 'fw_si_smart404_debug' );
  if ( is_array( $smart404_debug ) ) {
    $payload['smart404_debug'] = $smart404_debug;
  }

  wp_send_json_success( $payload );
});

// =========================================================
// Published not indexed (legacy JSON endpoint — count only; no per-URL export)
// =========================================================
add_action( 'wp_ajax_fw_si_get_published_not_indexed_list', function () {
  if ( ! isset( $_REQUEST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ), 'fw_si_not_indexed_list' ) ) {
    wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'searchus' ) ], 403 );
  }
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  $count = function_exists( 'fw_si_get_published_not_indexed_count' ) ? fw_si_get_published_not_indexed_count() : 0;
  $payload = [
    'success' => true,
    'data'    => [
      'count'   => $count,
      'items'   => [],
      'meta'    => [
        'message' => __( 'Per-URL export is disabled. The All Index Logs area shows the count only.', 'searchus' ),
      ],
    ],
  ];
  header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
  echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
  exit;
});

// =========================================================
// Published not indexed — full JSON (Plugin Settings → Tools only; can be slow on large sites)
// =========================================================
$fw_si_cb_export_not_indexed_full = function () {
  $nonce_raw = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
  if ( $nonce_raw === '' && isset( $_REQUEST['_nonce'] ) ) {
    $nonce_raw = sanitize_text_field( wp_unslash( $_REQUEST['_nonce'] ) );
  }
  if ( $nonce_raw === '' || ! wp_verify_nonce( $nonce_raw, 'fw_si_not_indexed_full' ) ) {
    wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'searchus' ) ], 403 );
  }
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  if ( ! function_exists( 'fw_si_dev_tools_plugin_loaded' ) || ! fw_si_dev_tools_plugin_loaded() ) {
    status_header( 403 );
    header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
    echo wp_json_encode(
      [
        'success' => false,
        'data'    => [
          'message' => __( 'This diagnostic export requires the SearchUs Dev Tools companion plugin to be installed and activated.', 'searchus' ),
        ],
      ],
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    );
    exit;
  }
  $export = function_exists( 'fw_si_get_published_not_indexed_payload' ) ? fw_si_get_published_not_indexed_payload( 2000 ) : [ 'items' => [], 'meta' => [] ];
  $items  = isset( $export['items'] ) && is_array( $export['items'] ) ? $export['items'] : [];
  $meta   = isset( $export['meta'] ) && is_array( $export['meta'] ) ? $export['meta'] : [];
  $payload = [
    'success' => true,
    'data'    => [
      'items' => $items,
      'count' => count( $items ),
      'meta'  => $meta,
    ],
  ];
  header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
  echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
  exit;
};
add_action( 'wp_ajax_fw_si_export_not_indexed_full', $fw_si_cb_export_not_indexed_full );

// =========================================================
// Index Activity - READ ONLY (Option C Telemetry)
// =========================================================
add_action( 'wp_ajax_fw_si_get_index_activity_state', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  $queue = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );

  $state = [
      'running'    => (bool) get_option( 'fw_si_reindex_running', false ),
      'queue_size'=> function_exists( 'fw_si_get_crawl_queue_display_count' ) ? fw_si_get_crawl_queue_display_count( $queue ) : ( is_array( $queue ) ? count( $queue ) : 0 ),
      'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
      'last_run'  => get_option( 'fw_si_crawl_last_run' ) ?: null,
    ];

  wp_send_json_success( $state );
});

/* =========================================================
   AJAX - REFRESH RECENT INDEX UPDATES
========================================================= */

add_action( 'wp_ajax_fw_si_refresh_all_logs', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  // Optional page for All Index Logs (AJAX pagination: no full reload)
  $all_log_page = isset( $_POST['fw_si_all_log_page'] ) ? max( 1, absint( sanitize_text_field( wp_unslash( $_POST['fw_si_all_log_page'] ) ) ) ) : null;

  // Render all three log sections
  ob_start();
  fw_si_render_recent_index_updates( 'auto-crawl', 10 );
  $auto_crawl_html = ob_get_clean();
  
  ob_start();
  fw_si_render_recent_index_updates( 'reindex', 10 );
  $reindex_html = ob_get_clean();
  
  ob_start();
  fw_si_render_recent_index_updates( 'all', 100, $all_log_page );
  $all_html = ob_get_clean();

  ob_start();
  fw_si_render_recent_index_updates( 'all', 100, $all_log_page, 'reindex' );
  $all_html_reindex = ob_get_clean();

  // Keep crawl worker alive when queue has items and crawl is enabled.
  if ( function_exists( 'fw_si_schedule_crawl_tick' ) ) {
    $queue_for_tick = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
    $queue_for_tick = is_array( $queue_for_tick ) ? $queue_for_tick : [];
    if ( ! empty( $queue_for_tick ) && get_option( 'fw_si_crawl_enabled', true ) && ! get_option( 'fw_si_reindex_running', false ) ) {
      fw_si_schedule_crawl_tick();
    }
  }
  if ( function_exists( 'fw_si_schedule_crawl_confirm_check' ) ) {
    fw_si_schedule_crawl_confirm_check();
  }

  // Include engine + activity so the poll can update Status and Queued items (e.g. after editing a page)
  $queue          = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
  $queue_size     = function_exists( 'fw_si_get_crawl_queue_display_count' ) ? fw_si_get_crawl_queue_display_count( $queue ) : ( is_array( $queue ) ? count( $queue ) : 0 );
  $crawl_enabled  = (bool) get_option( 'fw_si_crawl_enabled', false );
  $last_run       = (int) get_option( 'fw_si_crawl_last_run', 0 );
  $reindex_running = (bool) get_option( 'fw_si_reindex_running', false );

  // URL usage extras for All Index Logs (not-indexed / at-cap; updates when auto-crawl runs)
  $url_usage_html = '';
  if ( function_exists( 'fw_si_get_url_cap' ) && fw_si_get_url_cap() > 0 ) {
    ob_start();
    fw_si_render_url_usage_block();
    $url_usage_html = ob_get_clean();
  }

  wp_send_json_success([
    'auto_crawl_html' => $auto_crawl_html,
    'reindex_html' => $reindex_html,
    'all_html' => $all_html,
    'all_html_reindex' => $all_html_reindex,
    'url_usage_html' => $url_usage_html,
    'engine' => [
      'crawl' => [
        'enabled'    => $crawl_enabled,
        'queue_size' => $queue_size,
        'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
        'last_run'   => $last_run ?: null,
      ],
      'reindex' => [
        'running' => $reindex_running,
      ],
    ],
    'activity' => [
      'running'    => $reindex_running,
      'queue_size' => $queue_size,
      'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
      'last_run'   => $last_run ?: null,
    ],
  ]);
});

/* =========================================================
   AJAX - TOGGLE CRAWL (INDEX ENGINE)
========================================================= */

add_action( 'wp_ajax_fw_si_toggle_crawl_ajax', function () {

  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
  if ( ! wp_verify_nonce( $nonce, 'fw_si_toggle_crawl' ) ) {
    wp_send_json_error([
      'message' => __( 'Invalid or expired request. Please refresh the page.', 'searchus' )
    ]);
  }

  if ( ! fw_si_is_mutable() ) {
    wp_send_json_error([
      'message' => __( 'Settings are locked or system is busy.', 'searchus' )
    ]);
  }

  $enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  $enabled = ! $enabled;

  update_option( 'fw_si_crawl_enabled', $enabled );

  wp_send_json_success([
    'enabled' => $enabled
  ]);
});

/* =========================================================
   AJAX - TOGGLE CRAWL (BATCHED)
   Combines: toggle + refresh session + engine state + activity state
   Reduces 4 HTTP calls to 1
========================================================= */
add_action( 'wp_ajax_fw_si_toggle_crawl_batch', function () {
    
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
  if ( ! wp_verify_nonce( $nonce, 'fw_si_toggle_crawl' ) ) {
    wp_send_json_error([
      'message' => __( 'Invalid or expired request. Please refresh the page.', 'searchus' )
    ]);
  }

  if ( ! fw_si_is_mutable() ) {
    wp_send_json_error([
      'message' => __( 'Settings are locked or system is busy.', 'searchus' )
    ]);
  }

  // 1. Toggle crawl state
  $enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  $enabled = ! $enabled;
  update_option( 'fw_si_crawl_enabled', $enabled );

  // 2. Refresh edit session
  fw_si_refresh_edit_session();
  $session = fw_si_get_edit_session();

  // 3. Read shared state once; queue from DB so we see what was written on save
  wp_cache_delete( 'fw_si_crawl_recent', 'options' );
  $crawl_enabled   = $enabled; // Already have this from toggle
  $queue           = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : get_option( 'fw_si_crawl_queue', [] );
  $queue_size      = function_exists( 'fw_si_get_crawl_queue_display_count' ) ? fw_si_get_crawl_queue_display_count( $queue ) : ( is_array( $queue ) ? count( $queue ) : 0 );
  $last_run        = (int) get_option( 'fw_si_crawl_last_run', 0 );
  $reindex_running = (bool) get_option( 'fw_si_reindex_running', false );
  $recent          = get_option( 'fw_si_crawl_recent', [] );
  $recent          = is_array( $recent ) ? array_slice( $recent, 0, 10 ) : [];

  // Build recent items
  $recent_items = [];
  foreach ( $recent as $item ) {
    $pid = (int) ( $item['post_id'] ?? 0 );
    $recent_items[] = [
      'post_id' => $pid,
      'title'   => $pid
        ? ( get_the_title( $pid ) ?: __( '(Deleted post)', 'searchus' ) )
        : ( $item['label'] ?? __( 'System Event', 'searchus' ) ),
      'time'    => (int) ( $item['time'] ?? 0 ),
      'action'  => $item['action'] ?? 'indexed',
      'reason'  => $item['reason'] ?? null,
    ];
  }

  // 4. Build combined response
  $response = [
    'enabled' => $enabled, // From toggle action
    'session' => [
      'expires_at' => $session ? (int) $session['expires_at'] : null,
    ],
    'engine' => [
      'crawl' => [
        'enabled'    => $crawl_enabled,
        'queue_size' => $queue_size,
        'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
        'last_run'   => $last_run ?: null,
      ],
      'reindex' => [
        'running' => $reindex_running,
      ],
      'recent' => $recent_items,
    ],
    'activity' => [
      'running'    => $reindex_running,
      'queue_size' => $queue_size,
      'awaiting_only' => fw_si_get_crawl_awaiting_only_count( $queue ),
      'last_run'   => $last_run ?: null,
    ],
  ];

  // Include Smart 404 debug if present
  $smart404_debug = get_transient( 'fw_si_smart404_debug' );
  if ( is_array( $smart404_debug ) ) {
    $response['engine']['smart404_debug'] = $smart404_debug;
  }

  wp_send_json_success( $response );
});

/* =========================================================
   AJAX - DISCOVER SITEMAP
   Probes active SEO plugin paths, WP core, and common
   fallbacks; only tries a path if its owning plugin is active.
========================================================= */
add_action( 'wp_ajax_fw_si_discover_sitemap', function () {
  $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
  if ( ! wp_verify_nonce( $nonce, 'fw_si_discover_sitemap' ) ) {
    wp_send_json_error( [ 'message' => __( 'Invalid or expired request.', 'searchus' ) ] );
  }
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }

  $candidates = [];

  // 1. Active SEO plugin — only add path if the plugin is confirmed active.
  if ( class_exists( 'RankMath' ) || function_exists( 'rank_math' ) ) {
    $candidates[] = [ 'path' => '/sitemap_index.xml', 'source' => 'Rank Math' ];
  }
  if ( defined( 'WPSEO_VERSION' ) ) {
    $candidates[] = [ 'path' => '/sitemap_index.xml', 'source' => 'Yoast SEO' ];
  }
  if ( defined( 'AIOSEO_VERSION' ) || class_exists( 'AIOSEO\\Plugin\\AIOSEO' ) ) {
    $candidates[] = [ 'path' => '/aioseo-sitemap.xml', 'source' => 'All in One SEO' ];
    $candidates[] = [ 'path' => '/sitemap.xml',        'source' => 'All in One SEO' ];
  }
  if ( defined( 'SEOPRESS_VERSION' ) ) {
    $candidates[] = [ 'path' => '/sitemaps.xml', 'source' => 'SEOPress' ];
  }
  if ( defined( 'JEOD_VERSION' ) || class_exists( 'SQ_Classes_ObjController' ) ) {
    $candidates[] = [ 'path' => '/sitemap.xml', 'source' => 'Squirrly SEO' ];
  }
  if ( defined( 'JEOD_STARTER_VERSION' ) || class_exists( 'The_SEO_Framework\\Load' ) ) {
    $candidates[] = [ 'path' => '/sitemap.xml', 'source' => 'The SEO Framework' ];
  }

  // 2. WordPress core sitemap (5.5+).
  if ( function_exists( 'wp_sitemaps_get_server' ) ) {
    $candidates[] = [ 'path' => '/wp-sitemap.xml', 'source' => 'WordPress' ];
  }

  // 3. Generic fallbacks — always try common paths (deduped) after plugin-specific probes.
  $common = [
    [ 'path' => '/sitemap_index.xml', 'source' => 'common' ],
    [ 'path' => '/sitemap.xml',       'source' => 'common' ],
  ];
  if ( function_exists( 'wp_sitemaps_get_server' ) ) {
    array_unshift( $common, [ 'path' => '/wp-sitemap.xml', 'source' => 'WordPress' ] );
  }
  $seen_paths = [];
  foreach ( $candidates as $c ) {
    if ( isset( $c['path'] ) && is_string( $c['path'] ) ) {
      $seen_paths[ $c['path'] ] = true;
    }
  }
  foreach ( $common as $c ) {
    if ( empty( $seen_paths[ $c['path'] ] ) ) {
      $candidates[] = $c;
      $seen_paths[ $c['path'] ] = true;
    }
  }

  $home = home_url();
  /** @var bool $ssl_verify Local dev hosts often use self-signed TLS for loopback fetches. */
  $ssl_verify = (bool) apply_filters(
    'fw_si_discover_sitemap_sslverify',
    ! ( function_exists( 'fw_si_is_local_development_url' ) && fw_si_is_local_development_url( $home ) )
  );
  $http_args  = [ 'timeout' => 8, 'redirection' => 3, 'sslverify' => $ssl_verify ];

  foreach ( $candidates as $c ) {
    $url  = $home . $c['path'];
    $resp = wp_remote_get( $url, $http_args );
    if ( is_wp_error( $resp ) && $ssl_verify && function_exists( 'fw_si_is_local_development_url' ) && fw_si_is_local_development_url( $home ) ) {
      $http_args['sslverify'] = false;
      $resp = wp_remote_get( $url, $http_args );
    }
    if ( is_wp_error( $resp ) ) {
      continue;
    }
    $code = (int) wp_remote_retrieve_response_code( $resp );
    if ( $code < 200 || $code >= 300 ) {
      continue;
    }
    $ct = wp_remote_retrieve_header( $resp, 'content-type' );
    if ( is_string( $ct ) && stripos( $ct, 'html' ) !== false ) {
      continue;
    }
    $body = wp_remote_retrieve_body( $resp );
    if ( $body === '' ) {
      continue;
    }
    // Rank Math / Yoast may prepend an xml-stylesheet PI before the root element.
    $body_for_xml = preg_replace( '/<\?xml-stylesheet[^?]*\?>\s*/i', '', $body );
    if ( ! is_string( $body_for_xml ) || $body_for_xml === '' ) {
      $body_for_xml = $body;
    }
    libxml_use_internal_errors( true );
    $xml = simplexml_load_string( $body_for_xml );
    libxml_clear_errors();
    if ( $xml === false ) {
      continue;
    }
    $root = strtolower( $xml->getName() );
    if ( $root !== 'urlset' && $root !== 'sitemapindex' ) {
      continue;
    }

    wp_send_json_success( [
      'url'    => $url,
      'source' => $c['source'],
    ] );
  }

  // 4. Last resort: robots.txt Sitemap: directive.
  $robots_url  = $home . '/robots.txt';
  $robots_resp = wp_remote_get( $robots_url, [ 'timeout' => 6, 'sslverify' => $ssl_verify ] );
  if ( is_wp_error( $robots_resp ) && $ssl_verify && function_exists( 'fw_si_is_local_development_url' ) && fw_si_is_local_development_url( $home ) ) {
    $robots_resp = wp_remote_get( $robots_url, [ 'timeout' => 6, 'sslverify' => false ] );
  }
  if ( ! is_wp_error( $robots_resp ) ) {
    $robots_code = (int) wp_remote_retrieve_response_code( $robots_resp );
    if ( $robots_code >= 200 && $robots_code < 300 ) {
      $robots_body = wp_remote_retrieve_body( $robots_resp );
      if ( preg_match_all( '/^\s*Sitemap:\s*(.+)/mi', $robots_body, $matches ) ) {
        foreach ( $matches[1] as $sm_url ) {
          $sm_url = trim( $sm_url );
          if ( $sm_url === '' ) {
            continue;
          }
          $resp = wp_remote_get( $sm_url, $http_args );
          if ( is_wp_error( $resp ) && ! empty( $http_args['sslverify'] ) && function_exists( 'fw_si_is_local_development_url' ) && fw_si_is_local_development_url( $sm_url ) ) {
            $retry_args = $http_args;
            $retry_args['sslverify'] = false;
            $resp = wp_remote_get( $sm_url, $retry_args );
          }
          if ( is_wp_error( $resp ) ) {
            continue;
          }
          $code = (int) wp_remote_retrieve_response_code( $resp );
          if ( $code < 200 || $code >= 300 ) {
            continue;
          }
          $body = wp_remote_retrieve_body( $resp );
          if ( $body === '' ) {
            continue;
          }
          $body_for_xml = preg_replace( '/<\?xml-stylesheet[^?]*\?>\s*/i', '', $body );
          if ( ! is_string( $body_for_xml ) || $body_for_xml === '' ) {
            $body_for_xml = $body;
          }
          libxml_use_internal_errors( true );
          $xml = simplexml_load_string( $body_for_xml );
          libxml_clear_errors();
          if ( $xml === false ) {
            continue;
          }
          $root = strtolower( $xml->getName() );
          if ( $root !== 'urlset' && $root !== 'sitemapindex' ) {
            continue;
          }
          wp_send_json_success( [
            'url'    => $sm_url,
            'source' => 'robots.txt',
          ] );
        }
      }
    }
  }

  wp_send_json_error( [ 'message' => __( 'No valid sitemap found. You can enter the URL manually.', 'searchus' ) ] );
});

/**
 * Build the completion message from API-authoritative index classifications.
 *
 * @return array{
 *   message:string,
 *   message_html:string,
 *   capped:bool,
 *   api_url_count:int,
 *   index_capped_count:int,
 *   upgrade_url:string
 * }
 */
function fw_si_reindex_completion_summary(): array {
  if ( function_exists( 'fw_si_discard_stale_index_capped_stats_if_under_plan_cap' ) ) {
    fw_si_discard_stale_index_capped_stats_if_under_plan_cap();
  }
  $stored = function_exists( 'fw_si_get_indexed_url_count' )
    ? fw_si_get_indexed_url_count()
    : (int) get_option( 'fw_si_api_indexed_url_count', 0 );
  $capped = function_exists( 'fw_si_get_last_api_index_capped_count' )
    ? fw_si_get_last_api_index_capped_count()
    : 0;
  $at_plan_cap = function_exists( 'fw_si_index_is_at_current_plan_cap' )
    ? fw_si_index_is_at_current_plan_cap()
    : false;
  $sub_url = function_exists( 'fw_si_get_manage_subscription_url' )
    ? fw_si_get_manage_subscription_url()
    : 'https://searchus.io/account';

  // Only show the upgrade dialog when this plan's index cap was actually reached.
  // Leftover capped counts from a previous (lower) plan must not trigger it.
  if ( $capped <= 0 || ! $at_plan_cap ) {
    return array(
      'message'            => __( 'Reindex completed', 'searchus' ),
      'message_html'       => '',
      'capped'             => false,
      'api_url_count'      => max( 0, $stored ),
      'index_capped_count' => 0,
      'upgrade_url'        => $sub_url,
    );
  }

  $message = sprintf(
    /* translators: 1: URLs stored by SearchUs, 2: eligible URLs not stored because the API plan cap was reached. */
    __( 'Reindex completed. SearchUs stored %1$s URLs. %2$s additional eligible URLs were not stored because your plan’s index limit was reached. To prioritize what is indexed, review Crawl > Inclusion, or manage your plan.', 'searchus' ),
    number_format_i18n( $stored ),
    number_format_i18n( $capped )
  );

  $message_html  = '<p>' . esc_html( $message ) . '</p>';
  $message_html .= '<p class="fw-si-index-limit-upgrade-row">';
  $message_html .= sprintf(
    '<a href="#crawl-settings" class="button fw-si-open-crawl-settings">%s</a> ',
    esc_html__( 'Review Crawl Inclusion', 'searchus' )
  );
  $message_html .= sprintf(
    '<a href="%s" target="_blank" rel="noopener noreferrer" class="button button-primary">%s</a>',
    esc_url( $sub_url ),
    esc_html__( 'Upgrade Subscription', 'searchus' )
  );
  $message_html .= '</p>';

  return array(
    'message'            => $message,
    'message_html'       => $message_html,
    'capped'             => true,
    'api_url_count'      => max( 0, $stored ),
    'index_capped_count' => max( 0, $capped ),
    'upgrade_url'        => $sub_url,
  );
}

/* =========================================================
   AJAX - RUN FULL REINDEX
========================================================= */
add_action( 'wp_ajax_fw_si_run_reindex', function () {

  check_ajax_referer( 'fw_si_run_reindex', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  // Prevent timeout: reindex can take minutes on large sites (capped, not unlimited).
  // Reindex runs server-side: if user closes browser, opens another plugin, or navigates
  // away, this request continues until completion and the index is saved.
  if ( function_exists( 'fw_si_extend_time_limit_for_batch' ) ) {
    fw_si_extend_time_limit_for_batch();
  }
  if ( function_exists( 'ignore_user_abort' ) ) {
    // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Allow reindex to finish if browser disconnects.
    ignore_user_abort( true );
  }
    
      // HARD BLOCK - prevent concurrent reindex (with stale-lock recovery)
      $running = get_option( 'fw_si_reindex_running' );
      if ( $running ) {
        $started = (int) get_option( 'fw_si_reindex_started_at', 0 );
        $stale_after = 15 * 60; // 15 minutes
        if ( $started > 0 && ( time() - $started ) > $stale_after ) {
          delete_option( 'fw_si_reindex_running' );
          delete_option( 'fw_si_reindex_started_at' );
        } else {
          wp_send_json_error([
            'message' => __( 'Reindex already running. Wait for it to finish or refresh the page and try again.', 'searchus' )
          ]);
        }
      }

    // Preflight: GET /v1/usage reindex_* fields (or cached last 429) — avoid local crawl when API will reject.
    if ( function_exists( 'fw_si_get_reindex_eligibility' ) ) {
      $elig = fw_si_get_reindex_eligibility( true );
      if ( empty( $elig['allowed'] ) ) {
        $notice = function_exists( 'fw_si_build_reindex_limit_notice_from_eligibility' )
          ? fw_si_build_reindex_limit_notice_from_eligibility( $elig )
          : array(
            'message'      => isset( $elig['message'] ) ? (string) $elig['message'] : __( 'Reindex is not available right now.', 'searchus' ),
            'message_html' => '',
            'upgrade_url'  => fw_si_get_manage_subscription_url(),
            'limit_code'   => isset( $elig['limit_code'] ) ? (string) $elig['limit_code'] : '',
          );
        wp_send_json_error(
          array(
            'message'      => $notice['message'],
            'message_html' => isset( $notice['message_html'] ) ? $notice['message_html'] : '',
            'upgrade_url'  => $notice['upgrade_url'],
            'plan_limit'   => true,
            'limit_code'   => $notice['limit_code'],
            'preflight'    => true,
          )
        );
      }
    }

    // Execute shared reindex logic.
    fw_si_execute_full_reindex();

  // A.0-4.1 Phase 2: async — API accepted job, tell JS to poll.
  $async_job_id = get_option( 'fw_si_reindex_job_id', '' );
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] REINDEX done: async_job_id=' . ( $async_job_id !== '' ? $async_job_id : '(none — sync mode)' ) );
  }
  if ( $async_job_id !== '' ) {
    wp_send_json_success( array(
      'async'   => true,
      'job_id'  => $async_job_id,
      'message' => __( 'Reindex submitted — indexing in progress on server.', 'searchus' ),
    ) );
  }

  $push_diag = get_option( 'fw_si_last_index_push_diagnostics', null );
  $push_ok   = is_array( $push_diag ) && ! empty( $push_diag['push_succeeded'] );
  $api_count = (int) get_option( 'fw_si_api_indexed_url_count', 0 );

  if ( ! $push_ok && is_array( $push_diag ) ) {
    $notice = function_exists( 'fw_si_build_index_push_failure_admin_notice' )
      ? fw_si_build_index_push_failure_admin_notice( $push_diag )
      : array(
        'message'      => __( 'SearchUs could not update your cloud index. Try again later or manage your plan on the SearchUs account site.', 'searchus' ),
        'message_html' => '',
        'upgrade_url'  => fw_si_get_manage_subscription_url(),
        'limit_code'   => '',
      );
    wp_send_json_error( array(
      'message'      => $notice['message'],
      'message_html' => isset( $notice['message_html'] ) ? $notice['message_html'] : '',
      'upgrade_url'  => $notice['upgrade_url'],
      'plan_limit'   => $notice['limit_code'] !== '',
      'limit_code'   => $notice['limit_code'],
    ) );
  }

  $summary = fw_si_reindex_completion_summary();
  // Preserve the directly observed API count if local usage sync has not caught up yet.
  if ( $summary['api_url_count'] <= 0 && $api_count > 0 ) {
    $summary['api_url_count'] = $api_count;
  }
  wp_send_json_success( $summary );
});

/* =========================================================
   AJAX - POLL REINDEX JOB (A.0-4.1 Phase 2 async)
========================================================= */
add_action( 'wp_ajax_fw_si_poll_reindex_job', function () {
  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( array( 'message' => __( 'Unauthorized', 'searchus' ) ) );
  }

  $job_id = get_option( 'fw_si_reindex_job_id', '' );
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] POLL enter: job_id=' . $job_id );
  }
  if ( $job_id === '' ) {
    wp_send_json_success( array( 'status' => 'no_job' ) );
  }

  // Wall-clock timeout: must exceed starvation cap (5min) + queue wait at scale.
  $started_at = (int) get_option( 'fw_si_reindex_started_at', 0 );
  if ( $started_at > 0 && ( time() - $started_at ) > 600 ) {
    fw_si_reindex_clear_async_job( true );
    wp_send_json_error( array(
      'status'  => 'failed',
      'job_id'  => $job_id,
      'message' => __( 'Reindex timed out. Your index may still be processing on the server — try refreshing the page in a moment.', 'searchus' ),
    ) );
  }

  if ( ! function_exists( 'fw_si_poll_job_status' ) ) {
    wp_send_json_error( array( 'message' => __( 'Poll function not available.', 'searchus' ) ) );
  }

  $result = fw_si_poll_job_status( $job_id );
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] POLL result: ' . wp_json_encode( $result ) );
  }
  if ( $result === null ) {
    $fail_count = (int) get_transient( 'fw_si_poll_fail_count' );
    $fail_count++;
    set_transient( 'fw_si_poll_fail_count', $fail_count, 600 );
    if ( $fail_count >= 24 ) {
      fw_si_reindex_clear_async_job( true );
      wp_send_json_error( array(
        'status'  => 'failed',
        'job_id'  => $job_id,
        'message' => __( 'Could not reach the indexing server. Your index may still be processing — try refreshing the page in a moment.', 'searchus' ),
      ) );
    }
    wp_send_json_success( array( 'status' => 'polling', 'job_id' => $job_id ) );
  }
  delete_transient( 'fw_si_poll_fail_count' );

  $status = isset( $result['status'] ) ? (string) $result['status'] : 'unknown';

  if ( $status === 'completed' ) {
    fw_si_reindex_finish_async_job( $job_id, $result );
    $summary = fw_si_reindex_completion_summary();
    // ST-005: prefer job snapshot / result count when usage sync still reports 0.
    $job_count = 0;
    if ( isset( $result['result'] ) && is_array( $result['result'] ) ) {
      $jr = $result['result'];
      if ( isset( $jr['url_count'] ) && is_numeric( $jr['url_count'] ) ) {
        $job_count = max( 0, (int) $jr['url_count'] );
      } elseif ( isset( $jr['snapshot_document_id_vertical'] ) && is_array( $jr['snapshot_document_id_vertical'] ) ) {
        $job_count = count( $jr['snapshot_document_id_vertical'] );
      } elseif ( isset( $jr['item_count'] ) && is_numeric( $jr['item_count'] ) ) {
        $job_count = max( 0, (int) $jr['item_count'] );
      }
    }
    if ( $summary['api_url_count'] <= 0 && $job_count > 0 ) {
      $summary['api_url_count'] = $job_count;
      update_option( 'fw_si_api_indexed_url_count', $job_count, false );
      wp_cache_delete( 'fw_si_api_indexed_url_count', 'options' );
    }
    $summary['status'] = 'completed';
    $summary['job_id'] = $job_id;
    wp_send_json_success( $summary );
  }

  if ( $status === 'failed' ) {
    fw_si_reindex_clear_async_job( false );
    $error = isset( $result['error'] ) ? (string) $result['error'] : __( 'Unknown error', 'searchus' );
    wp_send_json_error( array(
      'status'  => 'failed',
      'job_id'  => $job_id,
      'message' => __( 'Reindex failed on server: ', 'searchus' ) . $error,
    ) );
  }

  wp_send_json_success( array(
    'status' => $status,
    'job_id' => $job_id,
  ) );
});

/* =========================================================
   AJAX - REGISTER ACCOUNT (in-plugin registration)
========================================================= */
add_action( 'wp_ajax_fw_si_register_account', function () {
  check_ajax_referer( 'fw_si_register_account', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Unauthorized', 'searchus' ) ] );
  }

  $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
  // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Account password for JSON API body; must not be altered by sanitize_text_field.
  $password = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
  if ( $email === '' || $password === '' ) {
    wp_send_json_error( [ 'message' => __( 'Email and password are required.', 'searchus' ) ] );
  }

  $base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
  $url  = rtrim( $base, '/' ) . '/v1/account/register';
  $res  = wp_remote_post(
    $url,
    array(
      'timeout' => 30,
      'headers' => array( 'Content-Type' => 'application/json' ),
      'body'    => wp_json_encode( array( 'email' => $email, 'password' => $password, 'site' => substr( home_url(), 0, 255 ) ) ),
    )
  );

  if ( is_wp_error( $res ) ) {
    wp_send_json_error( [ 'message' => $res->get_error_message() ] );
  }
  $code = wp_remote_retrieve_response_code( $res );
  $body = wp_remote_retrieve_body( $res );
  $data = json_decode( $body, true );
  if ( $code >= 200 && $code < 300 ) {
    wp_send_json_success( array( 'message' => __( 'We emailed a 6-digit code. Enter it below to verify your account.', 'searchus' ) ) );
  }
  $msg = __( 'Registration failed.', 'searchus' );
  if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
    $msg = $data['message'];
  } elseif ( isset( $data['detail'] ) ) {
    if ( is_string( $data['detail'] ) ) {
      $msg = $data['detail'];
    } elseif ( is_array( $data['detail'] ) ) {
      $pieces = array();
      foreach ( $data['detail'] as $err ) {
        if ( isset( $err['msg'] ) && is_string( $err['msg'] ) ) {
          $clean = preg_replace( '/^Value error,\s*/i', '', $err['msg'] );
          $pieces[] = $clean;
        }
      }
      if ( ! empty( $pieces ) ) {
        $msg = implode( ' ', $pieces );
      }
    }
  }
  wp_send_json_error( array( 'message' => sanitize_text_field( $msg ) ) );
});

/* =========================================================
   AJAX - VERIFY ACCOUNT EMAIL CODE (6-digit from signup email)
========================================================= */
add_action( 'wp_ajax_fw_si_verify_account_code', function () {
  check_ajax_referer( 'fw_si_verify_account_code', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Unauthorized', 'searchus' ) ] );
  }

  $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
  $code  = isset( $_POST['code'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
  if ( $email === '' || ! preg_match( '/^\d{6}$/', $code ) ) {
    wp_send_json_error( [ 'message' => __( 'Enter the 6-digit code from your email.', 'searchus' ) ] );
  }

  $base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
  $url  = rtrim( $base, '/' ) . '/v1/account/verify-code';
  $res  = wp_remote_post(
    $url,
    array(
      'timeout' => 30,
      'headers' => array( 'Content-Type' => 'application/json' ),
      'body'    => wp_json_encode( array( 'email' => $email, 'code' => $code ) ),
    )
  );

  if ( is_wp_error( $res ) ) {
    wp_send_json_error( [ 'message' => $res->get_error_message() ] );
  }
  $http = wp_remote_retrieve_response_code( $res );
  $data = json_decode( wp_remote_retrieve_body( $res ), true );
  if ( $http >= 200 && $http < 300 ) {
    $license_key = ( is_array( $data ) && isset( $data['license_key'] ) && is_string( $data['license_key'] ) )
      ? $data['license_key']
      : '';
    wp_send_json_success(
      array(
        'message'     => __( 'Email verified. Your API key is filled in below — select an environment and click Activate.', 'searchus' ),
        'license_key' => $license_key,
      )
    );
  }
  $msg = __( 'Invalid or expired verification code.', 'searchus' );
  if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
    $msg = $data['message'];
  } elseif ( isset( $data['detail'] ) ) {
    if ( is_string( $data['detail'] ) ) {
      $msg = $data['detail'];
    } elseif ( is_array( $data['detail'] ) ) {
      $pieces = array();
      foreach ( $data['detail'] as $err ) {
        if ( isset( $err['msg'] ) && is_string( $err['msg'] ) ) {
          $pieces[] = preg_replace( '/^Value error,\s*/i', '', $err['msg'] );
        }
      }
      if ( ! empty( $pieces ) ) {
        $msg = implode( ' ', $pieces );
      }
    }
  }
  wp_send_json_error( array( 'message' => sanitize_text_field( $msg ) ) );
});

/* =========================================================
   AJAX - ACTIVATE LICENSE
========================================================= */
add_action( 'wp_ajax_fw_si_activate_license', function () {
  check_ajax_referer( 'fw_si_activate_license', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Unauthorized', 'searchus' ) ] );
  }

  $license_key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
  $license_key = trim( $license_key );
  if ( $license_key === '' ) {
    wp_send_json_error( [ 'message' => __( 'API key is required.', 'searchus' ) ] );
  }

  $domain_type_raw = isset( $_POST['domain_type'] ) ? sanitize_text_field( wp_unslash( $_POST['domain_type'] ) ) : '';
  $domain_type = in_array( $domain_type_raw, array( 'primary', 'stage', 'dev', 'testing' ), true ) ? $domain_type_raw : '';

  // Use same normalized domain as GET /usage so activation and re-validation match (fixes reload-back-to-activation).
  $domain = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $domain === '' ) {
    $raw = wp_parse_url( home_url(), PHP_URL_HOST );
    if ( empty( $raw ) ) {
      $raw = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '';
    }
    $domain = function_exists( 'fw_si_normalize_site_id' ) ? fw_si_normalize_site_id( is_string( $raw ) ? $raw : '' ) : ( is_string( $raw ) ? trim( $raw ) : '' );
  }

  $activate_body = array( 'license_key' => $license_key, 'domain' => $domain );
  if ( $domain_type !== '' ) {
    $activate_body['domain_type'] = $domain_type;
  }
  if ( function_exists( 'fw_si_domain_proof_activate_fields' ) ) {
    $activate_body = fw_si_domain_proof_activate_fields( $activate_body );
  }

  $base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
  $url  = rtrim( $base, '/' ) . '/v1/license/activate';
  $res  = wp_remote_post(
    $url,
    array(
      'timeout' => 30,
      'headers' => array( 'Content-Type' => 'application/json' ),
      'body'    => wp_json_encode( $activate_body ),
    )
  );

  if ( is_wp_error( $res ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_ACTIVATE] wp_error domain=' . $domain . ' err=' . $res->get_error_message() );
    }
    wp_send_json_error( [ 'message' => $res->get_error_message() ] );
  }
  $code = wp_remote_retrieve_response_code( $res );
  $body = wp_remote_retrieve_body( $res );
  $body_len = is_string( $body ) ? strlen( $body ) : 0;
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_ACTIVATE] response domain=' . $domain . ' code=' . $code . ' body_len=' . $body_len );
  }
  $data = is_string( $body ) && $body !== '' ? json_decode( $body, true ) : null;
  if ( $code >= 200 && $code < 300 && is_array( $data ) && isset( $data['status'] ) && $data['status'] === 'pending_verification' ) {
    $proof = function_exists( 'fw_si_domain_proof_complete' )
      ? fw_si_domain_proof_complete( $license_key, $domain, $data )
      : array( 'state' => 'pending', 'message' => __( 'Domain verification is required.', 'searchus' ) );
    if ( $proof['state'] !== 'verified' ) {
      wp_send_json_error( array( 'message' => isset( $proof['message'] ) ? $proof['message'] : '' ) );
    }
    $data = $proof['data'];
  }
  if ( $code >= 200 && $code < 300 ) {
    if ( function_exists( 'fw_si_domain_proof_clear' ) ) {
      fw_si_domain_proof_clear();
    }
    if ( function_exists( 'fw_si_persist_license_key' ) ) {
      fw_si_persist_license_key( $license_key );
    } else {
      $opt_key = defined( 'FW_SI_OPTION_LICENSE_KEY' ) ? FW_SI_OPTION_LICENSE_KEY : 'fw_si_license_key';
      update_option( $opt_key, $license_key, false );
      wp_cache_delete( $opt_key, 'options' );
    }
    // Grace period: do not clear key on next load if GET /usage returns 403 (e.g. API/delay or domain lookup quirk).
    set_transient( 'fw_si_license_just_activated', '1', 120 );
    // Store key in transient so reload (which may not see update_option yet due to object cache/worker) can restore it.
    set_transient( 'fw_si_license_just_activated_key', $license_key, 120 );
    $plan_val = null;
    if ( is_array( $data ) ) {
      if ( isset( $data['plan'] ) ) {
        $plan_val = is_string( $data['plan'] ) ? $data['plan'] : ( isset( $data['plan']['name'] ) ? $data['plan']['name'] : '' );
      } elseif ( isset( $data['tier'] ) && is_string( $data['tier'] ) ) {
        $plan_val = $data['tier'];
      }
    }
    if ( $plan_val !== null && $plan_val !== '' && defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ) {
      update_option( FW_SI_OPTION_LICENSE_PLAN, $plan_val, false );
      wp_cache_delete( FW_SI_OPTION_LICENSE_PLAN, 'options' );
    }
    // Store index cap from API so fw_si_get_url_cap() and "Index exceeds plan limit" use correct limit (not 250 fallback).
    if ( isset( $data['index_cap'] ) && $data['index_cap'] !== '' && $data['index_cap'] !== null ) {
      $cap = max( 0, (int) $data['index_cap'] );
      update_option( 'fw_si_tier_url_cap', $cap, false );
      wp_cache_delete( 'fw_si_tier_url_cap', 'options' );
    }
    // Sec-7: Store signing secret for HMAC request signing.
    if ( isset( $data['signing_secret'] ) && is_string( $data['signing_secret'] ) && trim( $data['signing_secret'] ) !== '' ) {
      if ( function_exists( 'fw_si_persist_signing_secret' ) ) {
        fw_si_persist_signing_secret( $data['signing_secret'] );
      }
    }
    // 11c-env: Store the env type. Prefer the API response; fall back to what the user selected.
    $env_val = '';
    if ( isset( $data['domain_type'] ) && is_string( $data['domain_type'] ) && trim( $data['domain_type'] ) !== '' ) {
      $env_val = strtolower( trim( $data['domain_type'] ) );
    } elseif ( $domain_type !== '' ) {
      $env_val = strtolower( trim( $domain_type ) );
    }
    if ( $env_val === 'testing' ) { $env_val = 'dev'; }
    if ( in_array( $env_val, array( 'primary', 'stage', 'dev' ), true ) ) {
      update_option( 'fw_si_site_env_type', $env_val, false );
      wp_cache_delete( 'fw_si_site_env_type', 'options' );
    }
    if ( function_exists( 'fw_si_clear_activation_verify' ) ) {
      fw_si_clear_activation_verify();
    }
    if ( function_exists( 'fw_si_remote_setup_try_pull_after_activation' ) ) {
      fw_si_remote_setup_try_pull_after_activation();
    }
    // When dev mode on, sync dev tools from activation (plan, index cap, backend, first_activated_at).
    if ( function_exists( 'fw_si_dev_mode_enabled' ) && fw_si_dev_mode_enabled() && function_exists( 'fw_si_sync_dev_tools_from_plan' ) ) {
      $plan_canonical = function_exists( 'fw_si_dev_plan_canonical' ) ? fw_si_dev_plan_canonical( $plan_val ?? '' ) : 'Free';
      $index_cap      = isset( $data['index_cap'] ) ? max( 0, (int) $data['index_cap'] ) : 100;
      $first_at       = isset( $data['first_activated_at'] ) && is_string( $data['first_activated_at'] ) ? $data['first_activated_at'] : null;
      fw_si_sync_dev_tools_from_plan( $plan_canonical, $index_cap, $first_at );
    }
    // Skip GET /v1/usage only if activate payload already has query caps (activate response usually has index_cap only — partial blob hid query line until refresh).
    if ( is_array( $data ) && isset( $data['query_cap'] ) && ( isset( $data['query_usage'] ) || isset( $data['query_count'] ) ) ) {
      $usage_blob = array();
      // Omit index_count: activate payload can mirror domain-level counts; GET /v1/usage is authoritative.
      $usage_keys = array( 'query_usage', 'query_count', 'query_cap', 'query_pool_total', 'usage_percent', 'next_reset', 'overage_blocks', 'overage_block_size', 'overage_blocks_billed', 'credit_price_cents', 'credit_monthly_cap', 'credits_billable', 'attribution_reason', 'index_cap', 'plan_name', 'message', 'first_activated_at', 'daily_query_usage', 'daily_query_cap', 'domain_type', 'domain_locked', 'locked_env_types', 'index_capped_count', 'index_ineligible_count' );
      foreach ( $usage_keys as $k ) {
        if ( array_key_exists( $k, $data ) ) {
          $usage_blob[ $k ] = $data[ $k ];
        }
      }
      if ( isset( $data['plan'] ) && is_string( $data['plan'] ) && ! isset( $usage_blob['plan_name'] ) ) {
        $usage_blob['plan_name'] = $data['plan'];
      } elseif ( isset( $data['tier'] ) && is_string( $data['tier'] ) && ! isset( $usage_blob['plan_name'] ) ) {
        $usage_blob['plan_name'] = $data['tier'];
      }
      if ( ! empty( $usage_blob ) ) {
        set_transient( 'fw_si_usage_from_activate', $usage_blob, 120 );
      }
    }
    wp_send_json_success( array( 'message' => __( 'Activated.', 'searchus' ) ) );
  }
  $msg = __( 'Activation failed.', 'searchus' );
  if ( is_array( $data ) ) {
    if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
      $msg = $data['message'];
    } elseif ( isset( $data['detail'] ) ) {
      $msg = is_string( $data['detail'] ) ? $data['detail'] : wp_json_encode( $data['detail'] );
    }
  }
  if ( $code > 0 && ( $msg === __( 'Activation failed.', 'searchus' ) || strpos( $msg, 'Activation failed' ) === 0 ) ) {
    $msg = sprintf(
      /* translators: %d: HTTP status code from the activation request. */
      __( 'Activation failed (HTTP %d).', 'searchus' ),
      $code
    ) . ( $msg !== __( 'Activation failed.', 'searchus' ) ? ' ' . $msg : '' );
  }
  wp_send_json_error( array( 'message' => $msg ) );
});

/* =========================================================
   AJAX - CHANGE ENVIRONMENT TYPE (11c-env)
========================================================= */
add_action( 'wp_ajax_fw_si_change_env_type', function () {
  check_ajax_referer( 'fw_si_change_env_type', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( array( 'message' => __( 'Unauthorized', 'searchus' ) ) );
  }

  $env_type = isset( $_POST['env_type'] ) ? sanitize_text_field( wp_unslash( $_POST['env_type'] ) ) : '';
  if ( ! in_array( $env_type, array( 'primary', 'stage', 'dev' ), true ) ) {
    wp_send_json_error( array( 'message' => __( 'Invalid environment type.', 'searchus' ) ) );
  }

  $license_key = function_exists( 'fw_si_get_license_key_from_db' ) ? fw_si_get_license_key_from_db() : '';
  if ( $license_key === '' ) {
    wp_send_json_error( array( 'message' => __( 'No API key found.', 'searchus' ) ) );
  }

  $domain = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $domain === '' ) {
    $raw = wp_parse_url( home_url(), PHP_URL_HOST );
    $domain = is_string( $raw ) ? trim( $raw ) : '';
  }

  $activate_env = array(
    'license_key'   => $license_key,
    'domain'        => $domain,
    'domain_type'   => $env_type,
  );
  if ( function_exists( 'fw_si_domain_proof_activate_fields' ) ) {
    $activate_env = fw_si_domain_proof_activate_fields( $activate_env );
  }

  $base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
  $url  = rtrim( $base, '/' ) . '/v1/license/activate';
  $res  = wp_remote_post(
    $url,
    array(
      'timeout' => 30,
      'headers' => array( 'Content-Type' => 'application/json' ),
      'body'    => wp_json_encode( $activate_env ),
    )
  );

  if ( is_wp_error( $res ) ) {
    wp_send_json_error( array( 'message' => $res->get_error_message() ) );
  }

  $code = wp_remote_retrieve_response_code( $res );
  if ( $code < 200 || $code >= 300 ) {
    $body = wp_remote_retrieve_body( $res );
    $decoded = is_string( $body ) ? json_decode( $body, true ) : null;
    $err = is_array( $decoded ) && isset( $decoded['detail'] ) ? $decoded['detail'] : ( 'HTTP ' . $code );
    wp_send_json_error( array( 'message' => is_string( $err ) ? $err : wp_json_encode( $err ) ) );
  }

  $body_data = json_decode( wp_remote_retrieve_body( $res ), true );
  if ( is_array( $body_data ) && isset( $body_data['status'] ) && $body_data['status'] === 'pending_verification' ) {
    $proof = function_exists( 'fw_si_domain_proof_complete' )
      ? fw_si_domain_proof_complete( $license_key, $domain, $body_data )
      : array( 'state' => 'pending', 'message' => __( 'Domain verification is required.', 'searchus' ) );
    if ( $proof['state'] !== 'verified' ) {
      wp_send_json_error( array( 'message' => isset( $proof['message'] ) ? $proof['message'] : __( 'Domain verification is required.', 'searchus' ) ) );
    }
    $body_data = $proof['data'];
  }

  update_option( 'fw_si_site_env_type', $env_type, false );
  wp_cache_delete( 'fw_si_site_env_type', 'options' );

  if ( function_exists( 'fw_si_clear_activation_verify' ) ) {
    fw_si_clear_activation_verify();
  }
  if ( is_array( $body_data ) && isset( $body_data['signing_secret'] ) && is_string( $body_data['signing_secret'] ) && trim( $body_data['signing_secret'] ) !== '' ) {
    if ( function_exists( 'fw_si_persist_signing_secret' ) ) {
      fw_si_persist_signing_secret( $body_data['signing_secret'] );
    }
  }

  if ( is_array( $body_data ) ) {
    $dl_val = ! empty( $body_data['domain_locked'] ) ? '1' : '0';
    update_option( 'fw_si_domain_locked', $dl_val, false );
    wp_cache_delete( 'fw_si_domain_locked', 'options' );
  }

  wp_send_json_success( array( 'message' => __( 'Environment type updated.', 'searchus' ) ) );
});

/* =========================================================
   AJAX - TOGGLE DOMAIN LOCK (Sec-7j)
========================================================= */
add_action( 'wp_ajax_fw_si_toggle_domain_lock', function () {
  check_ajax_referer( 'fw_si_toggle_domain_lock', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( array( 'message' => __( 'Unauthorized', 'searchus' ) ) );
  }

  $locked = isset( $_POST['locked'] ) && sanitize_text_field( wp_unslash( (string) $_POST['locked'] ) ) === '1';

  $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $site_id === '' ) {
    wp_send_json_error( array( 'message' => __( 'Site ID is not configured.', 'searchus' ) ) );
  }

  $base     = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
  $url      = trailingslashit( $base ) . 'v1/license/domain-lock';
  $body_json = wp_json_encode( array( 'locked' => $locked ) );
  $headers  = array(
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $body_json );
  }

  $res = wp_remote_post( $url, array(
    'timeout' => 30,
    'headers' => $headers,
    'body'    => $body_json,
  ) );

  if ( is_wp_error( $res ) ) {
    wp_send_json_error( array( 'message' => $res->get_error_message() ) );
  }

  $code = (int) wp_remote_retrieve_response_code( $res );
  $body = wp_remote_retrieve_body( $res );
  $data = is_string( $body ) ? json_decode( $body, true ) : null;

  if ( $code >= 200 && $code < 300 && is_array( $data ) ) {
    update_option( 'fw_si_domain_locked', $locked ? '1' : '0', false );
    wp_cache_delete( 'fw_si_domain_locked', 'options' );
    wp_send_json_success( array(
      'message'       => isset( $data['message'] ) ? $data['message'] : __( 'Domain lock updated.', 'searchus' ),
      'domain_locked' => $locked,
    ) );
  }

  $detail = ( is_array( $data ) && isset( $data['detail'] ) ) ? $data['detail'] : 'HTTP ' . $code;
  wp_send_json_error( array( 'message' => $detail ) );
});

/* =========================================================
   AJAX - CHECK INDEX ENGINE STATE (PASSIVE POLL)
========================================================= */
add_action( 'wp_ajax_fw_si_check_index_engine_state', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  wp_send_json_success([
    'enabled' => (bool) get_option( 'fw_si_crawl_enabled', true ),
  ]);
});

/* =========================================================
   AJAX - REFRESH INDEX ENGINE UI (Drawer Body)
========================================================= */
add_action( 'wp_ajax_fw_si_refresh_index_engine_ui', function () {

  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  ob_start();
  fw_si_render_index_engine_header();
  $header_html = ob_get_clean();

  ob_start();
  ?>
    <div class="fw-drawer-content">

      <?php fw_si_render_index_engine_stats(); ?>

      <h3 id="crawl-log-subtabs" class="nav-tab-wrapper fw-si-subtabs">
        <a href="#" class="nav-tab nav-tab-active" data-subtab="crawl-log-list"><?php esc_html_e( 'Auto-Crawl Logs', 'searchus' ); ?></a>
      </h3>

      <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="crawl-log-list" style="display:block;">
        <p class="description">
          <?php esc_html_e( 'Shows individual posts indexed, reindexed, or removed from the search index (last 10 entries).', 'searchus' ); ?>
        </p>

        <?php fw_si_render_recent_index_updates( 'auto-crawl', 10 ); ?>
      </div>

    </div>
  <?php
  $body_html = ob_get_clean();

  wp_send_json_success([
    'header_html' => $header_html,
    'body_html'   => $body_html,
  ]);
});

/* =========================================================
   AJAX - CHECK REINDEX REQUIRED (P.1 synonym change notice)
========================================================= */
add_action( 'wp_ajax_fw_si_check_reindex_required', function () {
  check_ajax_referer( 'fw_si_admin_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error();
  }

  if ( ! function_exists( 'fw_si_is_license_activated' ) || ! fw_si_is_license_activated() ) {
    wp_send_json_success( array( 'required' => false, 'reason' => '', 'message' => '' ) );
  }

  $pending = get_option( 'fw_si_reindex_required' );
  $reason  = '';
  $message = '';

  if ( $pending === 'synonyms_changed' ) {
    $reason  = 'synonyms_changed';
    $message = '<strong>' . esc_html__( 'Reindex required.', 'searchus' ) . '</strong><br>' . esc_html__( 'Your synonym list has changed. Run Reindex to update the precomputed synonym map.', 'searchus' ) . '<br><span class="description">' . esc_html__( 'Search will continue to work using live synonym resolution, but reindexing improves query performance.', 'searchus' ) . '</span>';
  } elseif ( $pending === 'short_words_changed' ) {
    $reason  = 'short_words_changed';
    $message = '<strong>' . esc_html__( 'Reindex required.', 'searchus' ) . '</strong><br>' . esc_html__( 'Your short-word list has changed. Run Reindex so older pages keep or drop those words the same way new pages do.', 'searchus' );
  } elseif ( is_array( $pending ) ) {
    $reason  = 'plugin_update';
    $message = '<strong>' . esc_html__( 'Reindex recommended.', 'searchus' ) . '</strong><br>' . esc_html__( 'A recent plugin update may have changed how search data is structured.', 'searchus' );
  }

  wp_send_json_success([
    'required' => ! empty( $pending ),
    'reason'   => $reason,
    'message'  => $message,
  ]);
});


/* =========================================================
   AJAX - CLEAR SEARCH RESULT CACHE
========================================================= */
add_action( 'wp_ajax_fw_si_clear_search_cache', function () {
  check_ajax_referer( 'fw_si_clear_search_cache', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  if ( function_exists( 'fw_si_clear_api_query_cache' ) ) {
    fw_si_clear_api_query_cache();
  }
  wp_send_json_success( [ 'message' => __( 'Search result cache cleared.', 'searchus' ) ] );
});


/* =========================================================
   AJAX - SYNC SETTINGS CONFIGURATION (Ship-config → API)
========================================================= */
add_action( 'wp_ajax_fw_si_sync_settings_configuration', function () {
  check_ajax_referer( 'fw_si_plugin_setup', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  if ( ! function_exists( 'fw_si_remote_setup_push_to_api' ) ) {
    wp_send_json_error( [ 'message' => __( 'Upload is not available in this version.', 'searchus' ) ] );
  }
  $res = fw_si_remote_setup_push_to_api();
  if ( ! $res['ok'] ) {
    $err = isset( $res['error'] ) && is_string( $res['error'] ) ? $res['error'] : __( 'Upload failed.', 'searchus' );
    wp_send_json_error( [ 'message' => $err ] );
  }
  $keys = isset( $res['keys'] ) ? (int) $res['keys'] : 0;
  wp_send_json_success(
    [
      'message' => sprintf(
        /* translators: %d: number of option keys uploaded */
        __( 'Settings configuration uploaded (%d options).', 'searchus' ),
        $keys
      ),
      'keys'    => $keys,
    ]
  );
} );

add_action( 'wp_ajax_fw_si_plugin_setup_list_sources', function () {
  check_ajax_referer( 'fw_si_plugin_setup', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  if ( ! function_exists( 'fw_si_remote_setup_fetch_sources_from_api' ) ) {
    wp_send_json_error( [ 'message' => __( 'This feature is not available in this version.', 'searchus' ) ] );
  }
  $res = fw_si_remote_setup_fetch_sources_from_api();
  if ( empty( $res['ok'] ) ) {
    $err = isset( $res['error'] ) && is_string( $res['error'] ) ? $res['error'] : __( 'Could not load sources.', 'searchus' );
    wp_send_json_error( [ 'message' => $err ] );
  }
  $sources = isset( $res['sources'] ) && is_array( $res['sources'] ) ? $res['sources'] : [];
  wp_send_json_success( [ 'sources' => $sources ] );
} );

add_action( 'wp_ajax_fw_si_plugin_setup_download', function () {
  check_ajax_referer( 'fw_si_plugin_setup', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  $source_site_id = isset( $_POST['source_site_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['source_site_id'] ) ) : '';
  if ( $source_site_id === '' ) {
    wp_send_json_error( [ 'message' => __( 'Select an environment to download from.', 'searchus' ) ] );
  }
  if ( strlen( $source_site_id ) > 512 ) {
    wp_send_json_error( [ 'message' => __( 'Invalid source.', 'searchus' ) ] );
  }
  if ( ! function_exists( 'fw_si_remote_setup_pull_from_api' ) ) {
    wp_send_json_error( [ 'message' => __( 'Download is not available in this version.', 'searchus' ) ] );
  }
  $pull_target = $source_site_id;
  $current_sid = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $current_sid !== '' && function_exists( 'fw_si_normalize_site_id' ) && fw_si_normalize_site_id( $source_site_id ) === $current_sid ) {
    $pull_target = '';
  }
  $res = fw_si_remote_setup_pull_from_api( $pull_target );
  if ( empty( $res['ok'] ) ) {
    $err = isset( $res['error'] ) && is_string( $res['error'] ) ? $res['error'] : __( 'Download failed.', 'searchus' );
    wp_send_json_error( [ 'message' => $err ] );
  }
  $applied = isset( $res['applied'] ) ? (int) $res['applied'] : 0;
  $skipped = isset( $res['skipped_peer'] ) ? (int) $res['skipped_peer'] : 0;
  if ( $applied > 0 && $skipped > 0 ) {
    $msg = sprintf(
      /* translators: 1: number of options applied, 2: site-specific keys skipped from peer snapshot */
      __( 'Downloaded and applied %1$d settings (%2$d site-specific values from the source were left unchanged on this site). Reloading…', 'searchus' ),
      $applied,
      $skipped
    );
  } elseif ( $applied > 0 ) {
    $msg = sprintf(
      /* translators: %d: number of options applied */
      __( 'Downloaded and applied %d settings. Reloading…', 'searchus' ),
      $applied
    );
  } elseif ( $skipped > 0 ) {
    $msg = sprintf(
      /* translators: %d: number of site-specific keys in snapshot that were not applied */
      __( 'Download completed. No settings were merged; the snapshot contained %d site-specific values from the source only (unchanged on this site).', 'searchus' ),
      $skipped
    );
  } else {
    $msg = __( 'Download completed; nothing new was applied (snapshot may be empty or already matched this site).', 'searchus' );
  }
  wp_send_json_success(
    [
      'message'      => $msg,
      'applied'      => $applied,
      'skipped_peer' => $skipped,
      'reload_admin' => ( $applied > 0 ),
    ]
  );
} );


/* =========================================================
   AJAX - DELETE SINGLE QUERY CACHE ENTRY
========================================================= */
add_action( 'wp_ajax_fw_si_delete_single_cache', function () {
  check_ajax_referer( 'fw_si_clear_search_cache', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }

  $cache_key = isset( $_POST['cache_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cache_key'] ) ) : '';
  if ( $cache_key === '' ) {
    wp_send_json_error( [ 'message' => __( 'No cache key provided.', 'searchus' ) ] );
  }

  delete_transient( $cache_key );

  if ( function_exists( 'fw_si_query_cache_unregister' ) ) {
    fw_si_query_cache_unregister( $cache_key );
  }
  if ( function_exists( 'fw_si_query_cache_unregister_key_from_docs' ) ) {
    fw_si_query_cache_unregister_key_from_docs( $cache_key );
  }

  wp_send_json_success( [ 'message' => __( 'Cache entry deleted.', 'searchus' ) ] );
});


add_action( 'wp_ajax_fw_si_run_precache', function () {
  check_ajax_referer( 'fw_si_run_precache', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    if ( function_exists( 'fw_si_plugin_diagnostic_log' ) ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] AJAX handler: permission denied' );
    }
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }
  if ( function_exists( 'fw_si_plugin_diagnostic_log' ) ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] AJAX handler entered' );
  }
  $stats = [ 'queries_count' => 0, 'tokens_count' => 0, 'log_count' => 0, 'cached_before' => 0, 'cached_after' => 0 ];
  if ( function_exists( 'fw_si_run_precache' ) ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] AJAX handler: calling fw_si_run_precache()' );
    $stats = fw_si_run_precache( null, 0 );
    fw_si_plugin_diagnostic_log( '[FW_SI_PRECACHE] AJAX handler: done — queries=' . ( isset( $stats['queries_count'] ) ? $stats['queries_count'] : 0 ) . ' cached_after=' . ( isset( $stats['cached_after'] ) ? $stats['cached_after'] : 0 ) );
  }
  $n = isset( $stats['queries_count'] ) ? (int) $stats['queries_count'] : 0;
  $after = isset( $stats['cached_after'] ) ? (int) $stats['cached_after'] : 0;
  $before = isset( $stats['cached_before'] ) ? (int) $stats['cached_before'] : 0;
  $tokens = isset( $stats['tokens_count'] ) ? (int) $stats['tokens_count'] : 0;
  $log = isset( $stats['log_count'] ) ? (int) $stats['log_count'] : 0;
  $filled = isset( $stats['filled'] ) ? (int) $stats['filled'] : 0;
  if ( $n === 0 ) {
    $message = sprintf(
      /* translators: 1: Count of top tokens from API, 2: Count of queries in the local log. */
      __( 'Pre-cache: no queries to warm. Top tokens from API: %1$s; queries in log: %2$s. Run some front-end searches first, or ensure GET /v1/top-tokens returns tokens for this site. Refresh the page to see the Query Cache table.', 'searchus' ),
      $tokens,
      $log
    );
  } elseif ( $filled === 0 || $after === 0 ) {
    $message = sprintf(
      /* translators: 1: number of queries run 2: how many returned non-empty results */
      __( 'Pre-cache ran %1$d queries; %2$d returned results that could be cached. Empty results are not stored. Check the index is built for this site ID, then refresh this page.', 'searchus' ),
      $n,
      $filled
    );
  } else {
    $message = sprintf(
      /* translators: 1: number of queries run, 2: cache size after, 3: cache size before */
      __( 'Pre-cache completed. Ran %1$d queries; cache has %2$d entries (was %3$d).', 'searchus' ),
      $n,
      $after,
      $before
    );
  }
  wp_send_json_success( [ 'message' => $message, 'precache' => $stats ] );
});

/* =========================================================
   AJAX - RESET ALL SETTINGS TO DEFAULTS
========================================================= */
add_action( 'wp_ajax_fw_si_reset_all_settings', function () {
  check_ajax_referer( 'fw_si_reset_all_settings', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => __( 'Permission denied.', 'searchus' ) ] );
  }

  // Define all plugin options to reset
  // NOT reset: index, crawl queue, search page, synonyms, inclusions, exclusions, pinning
  // NOTE: We do NOT reset fw_si_settings_locked - keep current lock state
  $options_to_reset = [
    // Core settings (excluding lock - don't change lock state on reset)
    'fw_si_multi_user_mode'       => false,
    'fw_si_crawl_enabled'         => true,
    'fw_si_smart_404_enabled'            => true,
    'fw_si_smart404_analytics_enabled'   => true,

    // Search result source and template
    'fw_si_search_result_source'  => 'funnelwon',
    'fw_si_serp_template'         => 'funnelwon',
    
    // Ranking weights (individual options)
    'fw_si_rank_title'            => 5,
    'fw_si_rank_h1'               => 4,
    'fw_si_rank_h2'               => 2,
    'fw_si_rank_h3plus'           => 1,
    'fw_si_rank_body'             => 0.5,
    'fw_si_rank_emphasis'         => 1,
    
    // Config options (must match actual config keys)
    'fw_si_config'                => [
      // Intent
      'intent_expansion_mode'  => 'balanced',
      'intent_fallback_mode'   => 'penalize',
      'intent_match_floor'     => 0.7,
      
      // SERP Layout
      'serp_display_mode'      => 'list',
      'serp_excerpt_length'    => 'medium',
      'serp_all'               => fw_si_config_defaults()['serp_all'],
      'serp_result_caps'       => fw_si_config_defaults()['serp_result_caps'],
      'serp_theme_bg_transparent' => false,
      'serp_frame_width_mode'  => 'full',
      'serp_frame_width'       => 0,
      'serp_frame_width_unit'  => 'px',
      'serp_pagination_mode'   => 'regular',
      'serp_per_page_list'     => 10,
      'serp_per_page_tile'     => 6,
      
      // Ranking multipliers
      'homepage_boost'         => 0.7,
      'blog_multiplier'        => 0.4,
      'page_multiplier'       => 1,
      'product_multiplier'     => 1,
      'url_depth_enabled'      => true,
      
      // Media type multipliers
      'media_type_multipliers' => [
        'image'    => 0.2,
        'pdf'      => 1.0,
        'document' => 1.0,
        'video'    => 0.5,
        'audio'    => 0.5,
        'embed'    => 0.25,
      ],
      
      // Body tags
      'body_tags'              => [ 'p', 'div', 'span', 'li' ],
      
      // NOTE: index_post_types, fw_si_enable_media, fw_si_enabled_media_types 
      // are NOT reset - they belong to the Inclusion tab which users configure
    ],
    
    // Clear reindex required flag
    'fw_si_reindex_required'      => false,
    
    // NOTE: The following are NOT reset:
    // INCLUSION TAB:
    //   - fw_si_sitemap_url (Sitemap URL)
    //   - index_post_types (inside fw_si_config, preserved via merge)
    //   - fw_si_enable_media, fw_si_enabled_media_types (Media Asset Types)
    // EXCLUSION TAB:
    //   - fw_si_exclude_classes (Exclude CSS Classes)
    //   - fw_si_exclude_ids (Exclude Element IDs)
    //   - fw_si_exclude_urls_raw (URL/path exclusions)
    // PINNING:
    //   - fw_si_serp_pinning (Pinned Results)
    // SYNONYMS / VARIANT ALIASES:
    //   - Synonym mappings
    //   - fw_si_wc_variant_aliases_raw (Ecommerce variant option aliases)
  ];

  foreach ( $options_to_reset as $option_name => $default_value ) {
    // For standalone options (not arrays), delete first then add fresh
    // This ensures clean reset even if option type changed
    if ( ! is_array( $default_value ) ) {
      delete_option( $option_name );
      add_option( $option_name, $default_value );
    } elseif ( $option_name === 'fw_si_config' ) {
      // SPECIAL: Merge with existing config to preserve Inclusion/Exclusion settings
      // Keys like index_post_types are NOT in $default_value, so they stay as-is
      $existing_config = get_option( 'fw_si_config', [] );
      $merged_config   = array_merge( $existing_config, $default_value );
      update_option( $option_name, $merged_config );
    } else {
      update_option( $option_name, $default_value );
    }
  }
  
  // Clear object cache to ensure fresh values on reload
  wp_cache_flush();

  // NOTE: Do NOT delete edit session - user is actively editing, keep their session alive

  wp_send_json_success( [ 'message' => __( 'All settings have been reset to defaults.', 'searchus' ) ] );
});


/* =========================================================
   AJAX - REFRESH INDEX ENGINE UI (Drawer Header)
========================================================= */
function fw_si_render_index_engine_header() {

  $crawl_enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  ?>

  <div class="fw-drawer-main">

    <button
      type="button"
      class="button fw-drawer-button <?php echo $crawl_enabled ? 'button-primary' : ''; ?>"
      data-action="toggle-crawl-ajax"
      data-nonce="<?php echo esc_attr( wp_create_nonce( 'fw_si_toggle_crawl' ) ); ?>"
    >
      <span class="fw-drawer-icon" aria-hidden="true">
        <!-- Spider SVG -->
        <svg
          viewBox="2 2 12 12"
          width="16"
          height="16"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
          aria-hidden="true"
        >
          <!-- Body -->
          <circle
            cx="8"
            cy="9"
            r="3.4"
            stroke="currentColor"
            stroke-width="1.6"
          />

          <!-- Head -->
          <circle
            cx="8"
            cy="5.4"
            r="1.8"
            fill="currentColor"
          />

          <!-- Legs (left) -->
          <line x1="4.6" y1="6.4" x2="2.2" y2="4.2" stroke="currentColor" stroke-width="1.6"/>
          <line x1="4.2" y1="9"   x2="2.0" y2="9"   stroke="currentColor" stroke-width="1.6"/>
          <line x1="5.0" y1="11.8"x2="3.2" y2="14.2"stroke="currentColor" stroke-width="1.6"/>

          <!-- Legs (right) -->
          <line x1="11.4" y1="6.4" x2="13.8" y2="4.2" stroke="currentColor" stroke-width="1.6"/>
          <line x1="11.8" y1="9"   x2="14.0" y2="9"   stroke="currentColor" stroke-width="1.6"/>
          <line x1="11.0" y1="11.8"x2="12.8" y2="14.2"stroke="currentColor" stroke-width="1.6"/>
        </svg>
      </span>

      <span class="fw-drawer-label-text">
        <?php echo $crawl_enabled ? esc_html__( 'Disable Crawling', 'searchus' ) : esc_html__( 'Enable Crawling', 'searchus' ); ?>
      </span>
    </button>

    <span class="fw-drawer-text fw-drawer-text-two-lines">
      - <?php esc_html_e( 'Controls whether automatic crawling and index updates are active.', 'searchus' ); ?><br>
      - <?php
      $crawl_interval_sec = function_exists( 'fw_si_get_crawl_tick_interval_seconds' )
        ? (int) fw_si_get_crawl_tick_interval_seconds()
        : 60;
      if ( $crawl_interval_sec >= 60 && $crawl_interval_sec % 60 === 0 ) {
        $mins = (int) ( $crawl_interval_sec / 60 );
        $batch_interval = ( 1 === $mins )
          ? sprintf(
            /* translators: %d: auto-crawl batch interval in minutes */
            _x( '%d minute', 'crawl batch interval', 'searchus' ),
            $mins
          )
          : sprintf(
            /* translators: %d: auto-crawl batch interval in minutes */
            _x( '%d minutes', 'crawl batch interval', 'searchus' ),
            $mins
          );
      } else {
        $batch_interval = sprintf(
          /* translators: %d: crawl tick interval in seconds */
          __( '%d seconds', 'searchus' ),
          $crawl_interval_sec
        );
      }
      echo esc_html( sprintf(
        /* translators: %s: Batch interval phrase (e.g. "1 minute"). */
        __( 'Content updates are processed in batches every %s.', 'searchus' ),
        $batch_interval
      ) );
      ?>
    </span>

  </div>

  <?php
}

/* =========================================================
   UNACTIVATED VIEW (register or paste license key)
========================================================= */

/**
 * Renders the initial Unactivated view: register form, link to dashboard, license key input.
 * Shown when fw_si_is_license_activated() is false.
 */
function fw_si_render_unactivated_view() {
	$register_nonce = wp_create_nonce( 'fw_si_register_account' );
	$verify_nonce   = wp_create_nonce( 'fw_si_verify_account_code' );
	$activate_nonce = wp_create_nonce( 'fw_si_activate_license' );
	$restore_nonce  = wp_create_nonce( 'fw_si_restore_license_after_activate' );
	$ajax_url       = admin_url( 'admin-ajax.php' );
	$settings_url   = admin_url( 'admin.php?page=searchus' );
	$dashboard_url  = 'https://searchus.io';
	?>
	<div class="wrap fw-si-admin fw-si-unactivated">
		<h1 class="fw-si-plugin-title fw-si-plugin-title--unactivated"><?php fw_si_render_admin_title_brand(); ?></h1>
		<p class="fw-si-unactivated-intro">
			<?php esc_html_e( 'Activate your plugin with a SearchUs by FunnelWon account. Register below or use your existing API key.', 'searchus' ); ?>
		</p>
		<?php
		if ( function_exists( 'fw_si_is_wizard_active' ) && ! fw_si_is_wizard_active() ) {
			$restart_url = wp_nonce_url(
				add_query_arg( 'fw_si_restart_wizard', '1', $settings_url ),
				'fw_si_restart_wizard'
			);
			?>
			<div class="notice notice-info inline" style="margin:1em 0;">
				<p>
					<?php esc_html_e( 'The setup wizard is hidden because it was skipped or finished earlier.', 'searchus' ); ?>
					<a href="<?php echo esc_url( $restart_url ); ?>"><?php esc_html_e( 'Show the setup wizard again', 'searchus' ); ?></a>
				</p>
			</div>
			<?php
		}
		?>

		<!-- Register (in-plugin) -->
		<div class="fw-si-unactivated-section fw-si-unactivated-register">
			<h2 class="fw-si-unactivated-heading"><?php esc_html_e( 'Create an Account', 'searchus' ); ?></h2>
			<form id="fw-si-register-form" class="fw-si-unactivated-form" method="post" action="">
				<?php wp_nonce_field( 'fw_si_register_account', 'fw_si_register_nonce' ); ?>
				<p>
					<label for="fw_si_register_email"><?php esc_html_e( 'Email', 'searchus' ); ?></label><br>
					<input type="email" id="fw_si_register_email" name="email" required autocomplete="email" class="regular-text" />
				</p>
				<p>
					<label for="fw_si_register_password"><?php esc_html_e( 'Password', 'searchus' ); ?></label><br>
					<input type="password" id="fw_si_register_password" name="password" required autocomplete="new-password" class="regular-text" />
					<br><span class="description"><?php esc_html_e( 'Min 10 characters, at least 1 uppercase letter and 1 number.', 'searchus' ); ?></span>
				</p>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Register', 'searchus' ); ?></button>
					<span class="fw-si-register-alt">
						&ndash;
						<?php
						printf(
							/* translators: %s: URL to dashboard */
							esc_html__( 'Or register at %s', 'searchus' ),
							'<a href="' . esc_url( $dashboard_url ) . '" target="_blank" rel="noopener noreferrer">searchus.io</a>'
						);
						?>
					</span>
					<span class="fw-si-register-message" id="fw-si-register-message" aria-live="polite"></span>
				</p>
			</form>
			<p class="description">
				<?php esc_html_e( 'After registering, we email a 6-digit code. Enter it below to verify, then activate with your API key.', 'searchus' ); ?>
			</p>
			<div class="fw-si-verify-code-panel" id="fw-si-verify-code-panel" style="display: none;">
				<h3 class="fw-si-unactivated-heading"><?php esc_html_e( 'Enter Your Verification Code', 'searchus' ); ?></h3>
				<p class="description" id="fw-si-verify-code-intro"></p>
				<form id="fw-si-verify-code-form" class="fw-si-unactivated-form" method="post" action="">
					<p>
						<label for="fw_si_verify_code"><?php esc_html_e( 'Verification code', 'searchus' ); ?></label><br>
						<input type="text" id="fw_si_verify_code" name="code" class="regular-text fw-si-verify-code-input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" placeholder="000000" />
					</p>
					<p>
						<button type="submit" class="button button-primary" id="fw-si-verify-code-submit"><?php esc_html_e( 'Verify Code', 'searchus' ); ?></button>
						<span class="fw-si-register-message" id="fw-si-verify-code-message" aria-live="polite"></span>
					</p>
				</form>
				<p class="description">
					<?php
					printf(
						/* translators: %s: link to the SearchUs account page */
						esc_html__( 'Already entered the code at searchus.io? Your account is verified. Log in at %s to copy your API key, then paste it below.', 'searchus' ),
						'<a href="' . esc_url( fw_si_get_manage_subscription_url() ) . '" target="_blank" rel="noopener noreferrer">searchus.io</a>'
					);
					?>
				</p>
			</div>
		</div>

		<!-- Activate with license key -->
		<div class="fw-si-unactivated-section fw-si-unactivated-activate">
			<h2 class="fw-si-unactivated-heading"><?php esc_html_e( 'I Already Have an API Key', 'searchus' ); ?></h2>
			<form id="fw-si-activate-form" class="fw-si-unactivated-form" method="post" action="">
				<?php wp_nonce_field( 'fw_si_activate_license', 'fw_si_activate_nonce' ); ?>
				<p>
					<label for="fw_si_license_key"><?php esc_html_e( 'API key', 'searchus' ); ?></label><br>
					<input type="text" id="fw_si_license_key" name="license_key" required autocomplete="off" class="large-text" placeholder="<?php esc_attr_e( 'Paste your API key here', 'searchus' ); ?>" />
				</p>
				<fieldset style="margin:0.75em 0;">
					<legend style="font-weight:600;margin-bottom:0.35em;"><?php esc_html_e( 'What type of environment is this site?', 'searchus' ); ?></legend>
					<label style="display:inline-flex;align-items:center;gap:0.3em;margin-right:1.25em;cursor:pointer;">
						<input type="radio" name="fw_si_domain_type" value="primary">
						<?php esc_html_e( 'Production', 'searchus' ); ?>
					</label>
					<label style="display:inline-flex;align-items:center;gap:0.3em;margin-right:1.25em;cursor:pointer;">
						<input type="radio" name="fw_si_domain_type" value="stage">
						<?php esc_html_e( 'Staging', 'searchus' ); ?>
					</label>
					<label style="display:inline-flex;align-items:center;gap:0.3em;cursor:pointer;">
						<input type="radio" name="fw_si_domain_type" value="dev">
						<?php esc_html_e( 'Dev / Local', 'searchus' ); ?>
					</label>
					<p class="description" style="margin-top:0.35em;"><?php esc_html_e( 'Production uses your plan’s full query allowance. Staging and Dev/Local limits are enforced by the SearchUs service for that environment (see usage in Plugin Settings).', 'searchus' ); ?></p>
				</fieldset>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Activate', 'searchus' ); ?></button>
					<span class="fw-si-activate-message" id="fw-si-activate-message" aria-live="polite"></span>
				</p>
			</form>
			<?php
			$site_id_debug = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
			$site_id_label = function_exists( 'fw_si_get_site_id_for_display' ) ? fw_si_get_site_id_for_display() : $site_id_debug;
			if ( $site_id_debug !== '' ) {
				$p_title = ( $site_id_label !== $site_id_debug )
					? sprintf(
						/* translators: %s: Full X-Site-ID string including install suffix. */
						__( 'Full API Site ID: %s', 'searchus' ),
						$site_id_debug
					)
					: '';
				echo '<p class="description" style="margin-top:0.5em;"' . ( $p_title !== '' ? ' title="' . esc_attr( $p_title ) . '"' : '' ) . '>';
				echo esc_html( sprintf(
					/* translators: %s: Hostname or Site ID label shown in the UI. */
					__( 'Site ID sent to API: %s', 'searchus' ),
					$site_id_label
				) );
				if ( function_exists( 'fw_si_site_id_uses_install_binding' ) && fw_si_site_id_uses_install_binding() ) {
					echo ' ';
					echo esc_html__( 'A unique per-install suffix is added on local/private hosts; hover this line for the full id.', 'searchus' );
				}
				echo '</p>';
			}
			$add_license_redirect = $dashboard_url . '/login?redirect=' . rawurlencode( '/account?tab=licenses&open=add-license' );
			?>
			<p class="fw-si-unactivated-link" style="margin-top:1em;">
				<?php
				printf(
					/* translators: %s: link to dashboard login with add-license redirect */
					esc_html__( 'Already have an account? %s', 'searchus' ),
					'<a href="' . esc_url( $add_license_redirect ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Add another license', 'searchus' ) . '</a>'
				);
				?>
			</p>
		</div>

		<?php ob_start(); ?>
		(function() {
			var registerForm = document.getElementById('fw-si-register-form');
			var activateForm = document.getElementById('fw-si-activate-form');
			var registerMsg = document.getElementById('fw-si-register-message');
			var activateMsg = document.getElementById('fw-si-activate-message');
			var ajaxUrl = <?php echo wp_json_encode( $ajax_url ); ?>;
			var settingsUrl = <?php echo wp_json_encode( $settings_url ); ?>;
			var restoreNonce = <?php echo wp_json_encode( $restore_nonce ); ?>;
			var verifyNonce = <?php echo wp_json_encode( $verify_nonce ); ?>;
			var verifyPanel = document.getElementById('fw-si-verify-code-panel');
			var verifyForm = document.getElementById('fw-si-verify-code-form');
			var verifyMsg = document.getElementById('fw-si-verify-code-message');
			var verifyIntro = document.getElementById('fw-si-verify-code-intro');
			var registeredEmail = '';

			function showVerifyPanel(email) {
				registeredEmail = email || '';
				if (verifyPanel) verifyPanel.style.display = 'block';
				if (verifyIntro) {
					verifyIntro.textContent = <?php echo wp_json_encode( __( 'We sent a 6-digit code to', 'searchus' ) ); ?> + ' ' + registeredEmail + '. ' + <?php echo wp_json_encode( __( 'Type it here — do not reply to the email.', 'searchus' ) ); ?>;
				}
				var codeInput = document.getElementById('fw_si_verify_code');
				if (codeInput) {
					codeInput.value = '';
					codeInput.focus();
				}
			}

			if (registerForm) {
				registerForm.addEventListener('submit', function(e) {
					e.preventDefault();
					var email = document.getElementById('fw_si_register_email').value;
					var password = document.getElementById('fw_si_register_password').value;
					var nonce = document.querySelector('input[name="fw_si_register_nonce"]').value;
					if (!email || !password) return;
					if (password.length < 10) {
						registerMsg.textContent = 'Password must be at least 10 characters.';
						registerMsg.className = 'fw-si-register-message notice notice-error';
						return;
					}
					if (!/[A-Z]/.test(password)) {
						registerMsg.textContent = 'Password must contain at least 1 uppercase letter.';
						registerMsg.className = 'fw-si-register-message notice notice-error';
						return;
					}
					if (!/[0-9]/.test(password)) {
						registerMsg.textContent = 'Password must contain at least 1 number.';
						registerMsg.className = 'fw-si-register-message notice notice-error';
						return;
					}
					registerMsg.textContent = '';
					var data = new FormData();
					data.append('action', 'fw_si_register_account');
					data.append('nonce', nonce);
					data.append('email', email);
					data.append('password', password);
					fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
						.then(function(r) { return r.json(); })
						.then(function(res) {
							if (res && res.success) {
								showVerifyPanel(email);
								registerMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'We emailed a 6-digit code. Enter it below to verify your account.', 'searchus' ) ); ?>;
								registerMsg.className = 'fw-si-register-message notice notice-success';
							} else {
								registerMsg.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Registration failed. Try again or register at searchus.io', 'searchus' ) ); ?>;
								registerMsg.className = 'fw-si-register-message notice notice-error';
							}
						})
						.catch(function() {
							registerMsg.textContent = <?php echo wp_json_encode( __( 'Request failed. Check your connection and try again.', 'searchus' ) ); ?>;
							registerMsg.className = 'fw-si-register-message notice notice-error';
						});
				});
			}

			if (verifyForm) {
				verifyForm.addEventListener('submit', function(e) {
					e.preventDefault();
					var codeInput = document.getElementById('fw_si_verify_code');
					var submitBtn = document.getElementById('fw-si-verify-code-submit');
					var code = codeInput ? String(codeInput.value || '').replace(/\s+/g, '') : '';
					var email = registeredEmail || (document.getElementById('fw_si_register_email') ? document.getElementById('fw_si_register_email').value : '');
					if (verifyMsg) verifyMsg.style.display = '';
					if (!/^\d{6}$/.test(code)) {
						verifyMsg.textContent = <?php echo wp_json_encode( __( 'Enter the 6-digit code from your email.', 'searchus' ) ); ?>;
						verifyMsg.className = 'fw-si-register-message notice notice-error';
						return;
					}
					if (submitBtn) submitBtn.disabled = true;
					var data = new FormData();
					data.append('action', 'fw_si_verify_account_code');
					data.append('nonce', verifyNonce);
					data.append('email', email);
					data.append('code', code);
					fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
						.then(function(r) { return r.json(); })
						.then(function(res) {
							if (submitBtn) submitBtn.disabled = false;
							if (res && res.success) {
								verifyMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Email verified.', 'searchus' ) ); ?>;
								verifyMsg.className = 'fw-si-register-message notice notice-success';
								if (res.data && res.data.license_key) {
									var keyInput = document.getElementById('fw_si_license_key');
									if (keyInput) keyInput.value = res.data.license_key;
								}
								if (codeInput) codeInput.disabled = true;
								if (submitBtn) submitBtn.disabled = true;
							} else {
								verifyMsg.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Invalid or expired verification code.', 'searchus' ) ); ?>;
								verifyMsg.className = 'fw-si-register-message notice notice-error';
							}
						})
						.catch(function() {
							if (submitBtn) submitBtn.disabled = false;
							verifyMsg.textContent = <?php echo wp_json_encode( __( 'Request failed. Check your connection and try again.', 'searchus' ) ); ?>;
							verifyMsg.className = 'fw-si-register-message notice notice-error';
						});
				});
			}

			if (activateForm) {
				activateForm.addEventListener('submit', function(e) {
					e.preventDefault();
					var keyInput = document.getElementById('fw_si_license_key');
					var activateBtn = activateForm.querySelector('button[type="submit"]');
					var key = keyInput ? keyInput.value.trim() : '';
					var nonce = document.querySelector('input[name="fw_si_activate_nonce"]').value;
					if (!key) return;
					var domainTypeEl = document.querySelector('input[name="fw_si_domain_type"]:checked');
					if (!domainTypeEl) {
						activateMsg.textContent = 'Please select an environment type before activating.';
						activateMsg.className = 'fw-si-activate-message notice notice-error';
						return;
					}
					activateMsg.textContent = <?php echo wp_json_encode( __( 'Activating…', 'searchus' ) ); ?>;
					/* notice-info: avoid notice-success until activation succeeds (setup-wizard.js watches success for Phase B). */
					activateMsg.className = 'fw-si-activate-message notice notice-info';
					if (activateBtn) {
						activateBtn.disabled = true;
						activateBtn.setAttribute('aria-busy', 'true');
					}
					var domainType = domainTypeEl.value;
					var data = new FormData();
					data.append('action', 'fw_si_activate_license');
					data.append('nonce', nonce);
					data.append('license_key', key);
					data.append('domain_type', domainType);
					fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
						.then(function(r) { return r.json(); })
						.then(function(res) {
							if (res && res.success) {
								activateMsg.textContent = <?php echo wp_json_encode( __( 'Activated. Reloading…', 'searchus' ) ); ?>;
								activateMsg.className = 'fw-si-activate-message notice notice-success';
								// Short delay so the success message is visible before the page transitions.
								setTimeout(function() {
									var form = document.createElement('form');
									form.method = 'post';
									form.action = settingsUrl;
									var nonceInput = document.createElement('input');
									nonceInput.type = 'hidden';
									nonceInput.name = '_wpnonce';
									nonceInput.value = restoreNonce;
									form.appendChild(nonceInput);
									var pageInput = document.createElement('input');
									pageInput.type = 'hidden';
									pageInput.name = 'page';
									pageInput.value = 'searchus';
									form.appendChild(pageInput);
									var keyInput = document.createElement('input');
									keyInput.type = 'hidden';
									keyInput.name = 'fw_si_license_key_restore';
									keyInput.value = key;
									form.appendChild(keyInput);
									var dtInput = document.createElement('input');
									dtInput.type = 'hidden';
									dtInput.name = 'fw_si_domain_type_restore';
									dtInput.value = domainType;
									form.appendChild(dtInput);
									document.body.appendChild(form);
									form.submit();
								}, 1800);
							} else {
								if (activateBtn) {
									activateBtn.disabled = false;
									activateBtn.removeAttribute('aria-busy');
								}
								activateMsg.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Activation failed. Check the key and try again.', 'searchus' ) ); ?>;
								activateMsg.className = 'fw-si-activate-message notice notice-error';
							}
						})
						.catch(function() {
							if (activateBtn) {
								activateBtn.disabled = false;
								activateBtn.removeAttribute('aria-busy');
							}
							activateMsg.textContent = <?php echo wp_json_encode( __( 'Request failed. Check your connection and try again.', 'searchus' ) ); ?>;
							activateMsg.className = 'fw-si-activate-message notice notice-error';
						});
				});
			}
		})();
		<?php
		if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
			fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
		} else {
			ob_end_clean();
		}
		?>
	</div>
	<?php
}

/* =========================================================
============================================================
   SETTINGS PAGE
============================================================
========================================================= */

function fw_si_settings_page() {
	fw_si_clear_stale_reindex_state();

  $is_activated = function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated();
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_SETTINGS] page load is_activated=' . ( $is_activated ? '1' : '0' ) );
  }

  // Unactivated: show register + license key view only
  if ( function_exists( 'fw_si_is_license_activated' ) && ! fw_si_is_license_activated() ) {
    // After deactivate redirect (?fw_deactivated=), reopen wizard if still suppressed (cache / missed POST reset).
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET flag from our own admin redirect after license deactivate; scoped query args only.
    if (
      isset( $_GET['fw_deactivated'] ) &&
      sanitize_key( wp_unslash( (string) $_GET['fw_deactivated'] ) ) === '1' &&
      function_exists( 'fw_si_wizard_state_defaults' ) &&
      function_exists( 'fw_si_is_wizard_active' ) &&
      ! fw_si_is_wizard_active()
    ) {
      update_option( 'fw_si_setup_wizard_state', fw_si_wizard_state_defaults(), false );
      wp_cache_delete( 'fw_si_setup_wizard_state', 'options' );
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    fw_si_render_unactivated_view();
    return;
  }

  // Re-validate license: fetch usage for display. We never auto-clear the key on 403 (host/API can be flaky).
  // Key is only cleared when the user clicks Deactivate. On 403 we show a notice but keep showing the settings page.
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI_SETTINGS] calling fw_si_fetch_usage_from_api' );
  }
  $fw_si_usage = function_exists( 'fw_si_fetch_usage_from_api' ) ? fw_si_fetch_usage_from_api() : null;
  // Retry once if the first in-request fetch failed (another hook may have cached null after a transient race).
  if ( $fw_si_usage === null && function_exists( 'fw_si_fetch_usage_from_api' ) ) {
    $fw_si_usage = fw_si_fetch_usage_from_api( true );
  }
  if ( is_array( $fw_si_usage ) && ! empty( $fw_si_usage['invalid'] ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI_USAGE] 403/401 — keeping key, showing settings with notice' );
    }
    $fw_si_usage_invalid = true;
  } else {
    $fw_si_usage_invalid = false;
  }

  $fw_si_manage_subscription_url = fw_si_get_manage_subscription_url();

  // Keep tier URL cap in sync with API so fw_si_get_url_cap() and "Index exceeds plan limit" use correct limit (Enterprise 10000, etc.).
  if ( is_array( $fw_si_usage ) && empty( $fw_si_usage['invalid'] ) && isset( $fw_si_usage['index_cap'] ) && $fw_si_usage['index_cap'] !== '' && $fw_si_usage['index_cap'] !== null ) {
    $cap = max( 0, (int) $fw_si_usage['index_cap'] );
    update_option( 'fw_si_tier_url_cap', $cap, false );
    wp_cache_delete( 'fw_si_tier_url_cap', 'options' );
  }

  // When dev mode on and usage has plan_name/index_cap, sync dev tools on upgrade/downgrade (or right after activation).
  if ( is_array( $fw_si_usage ) && empty( $fw_si_usage['invalid'] ) && function_exists( 'fw_si_dev_mode_enabled' ) && fw_si_dev_mode_enabled() && function_exists( 'fw_si_sync_dev_tools_from_plan' ) ) {
    $just_activated = get_transient( 'fw_si_license_just_activated' ) === '1';
    $api_plan_raw  = isset( $fw_si_usage['plan_name'] ) ? trim( (string) $fw_si_usage['plan_name'] ) : '';
    $stored_plan   = function_exists( 'fw_si_get_license_plan_name' ) ? fw_si_get_license_plan_name() : '';
    $api_plan      = function_exists( 'fw_si_dev_plan_canonical' ) ? fw_si_dev_plan_canonical( $api_plan_raw !== '' ? $api_plan_raw : $stored_plan ) : 'Free';
    $stored_canon  = function_exists( 'fw_si_dev_plan_canonical' ) ? fw_si_dev_plan_canonical( $stored_plan ) : 'Free';
    if ( $just_activated || ( $api_plan_raw !== '' && $api_plan !== $stored_canon ) ) {
      $index_cap = isset( $fw_si_usage['index_cap'] ) ? max( 0, (int) $fw_si_usage['index_cap'] ) : 100;
      $first_at  = isset( $fw_si_usage['first_activated_at'] ) && is_string( $fw_si_usage['first_activated_at'] ) ? $fw_si_usage['first_activated_at'] : null;
      fw_si_sync_dev_tools_from_plan( $api_plan, $index_cap, $first_at );
      if ( $api_plan_raw !== '' && defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ) {
        update_option( FW_SI_OPTION_LICENSE_PLAN, $api_plan, false );
        wp_cache_delete( FW_SI_OPTION_LICENSE_PLAN, 'options' );
      }
    }
  }

  // Deactivate-license POST is handled in admin_init priority 1 so redirect runs before any output.

  // Auto-lock when edit session is gone — prevents "unlocked" orphan state on refresh/new tab
  $settings_locked = (bool) get_option( 'fw_si_settings_locked', true );
  $session = fw_si_get_edit_session();
  if ( ! $settings_locked && ! $session ) {
    update_option( 'fw_si_settings_locked', true, false );
    $settings_locked = true;
  }

  // Can edit only when unlocked AND no other admin holds the session (Multi-User Mode only)
  $can_edit = ! $settings_locked && ! fw_si_edit_session_blocks_current_user();
  $locked         = ! $can_edit;
  $is_locked_class = $locked ? 'is-locked' : 'is-unlocked';

  // Check if FunnelWon search is disabled (WordPress Default selected)
  $fw_search_disabled = function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search();
  // SERP > Layout table rows apply only when using SearchUs SERP template (not theme / not WP default search).
  $fw_serp_layout_rows_visible = ! $fw_search_disabled
    && function_exists( 'fw_si_use_funnelwon_serp_template' )
    && fw_si_use_funnelwon_serp_template();
  ?>

  <div class="wrap fw-si-admin<?php echo $fw_search_disabled ? ' fw-si-search-disabled' : ''; ?>" data-search-disabled="<?php echo $fw_search_disabled ? '1' : '0'; ?>" data-fw-serp-layout-rows="<?php echo $fw_serp_layout_rows_visible ? '1' : '0'; ?>">
    <?php settings_errors( 'fw_si_settings' ); ?>
    <!-- =========================================================
       REINDEX OVERLAY (UI BLOCKER)
    ========================================================= -->
  <div
    id="fw-si-reindex-overlay"
    class="fw-si-reindex-overlay"
    aria-hidden="true"
    hidden
  >
    <div class="fw-si-reindex-modal" role="status" aria-live="polite">
      <span class="fw-si-reindex-spinner" aria-hidden="true"></span>
      <div class="fw-si-reindex-text">
        <strong><?php esc_html_e( 'Reindexing search index…', 'searchus' ); ?></strong>
        <div class="fw-si-reindex-subtext">
          <?php esc_html_e( 'This may take several minutes. Exact time depends on the size of your site.', 'searchus' ); ?>
        </div>
      </div>
    </div>
  </div>

	<div
		id="fw-si-save-overlay"
		class="fw-si-reindex-overlay"
		aria-hidden="true"
		hidden
	>
		<div class="fw-si-reindex-modal" role="status" aria-live="polite">
			<span class="fw-si-reindex-spinner" aria-hidden="true"></span>
			<div class="fw-si-reindex-text">
				<strong><?php esc_html_e( 'Saving settings…', 'searchus' ); ?></strong>
				<div class="fw-si-reindex-subtext">
					<?php esc_html_e( 'Please wait.', 'searchus' ); ?>
				</div>
			</div>
		</div>
	</div>

    <?php if ( fw_si_is_reindex_running() ): ?>
  <div class="notice notice-info">
    <p>
      <strong><?php esc_html_e( 'Reindex in progress.', 'searchus' ); ?></strong><br>
      <?php esc_html_e( 'Content updates are being queued and will be processed automatically once reindex completes.', 'searchus' ); ?>
    </p>
  </div>
<?php endif; ?>
    <?php
    $fw_si_env_type = get_option( 'fw_si_site_env_type', '' );
    $fw_si_env_label = '';
    $fw_si_env_color = '';
    if ( $fw_si_env_type === 'primary' ) {
      $fw_si_env_label = __( 'Production', 'searchus' );
      $fw_si_env_color = '#00a32a';
    } elseif ( $fw_si_env_type === 'stage' ) {
      $fw_si_env_label = __( 'Staging', 'searchus' );
      $fw_si_env_color = '#dba617';
    } elseif ( $fw_si_env_type === 'dev' || $fw_si_env_type === 'testing' ) {
      $fw_si_env_label = __( 'Dev', 'searchus' );
      $fw_si_env_color = '#72aee6';
    }
    $fw_si_plan_for_header = function_exists( 'fw_si_get_license_plan_name' ) ? fw_si_get_license_plan_name() : '';
    ?>
    <h1 class="fw-si-plugin-title" style="display:flex;flex-wrap:wrap;align-items:center;gap:0.35em;margin:0 0 0.5rem;font-size:1.75rem;font-weight:600;line-height:1.3;">
      <?php fw_si_render_admin_title_brand(); ?>
      <span aria-hidden="true" style="margin:0 0.1em;color:#c3c4c7;vertical-align:middle;">–</span>
      <a href="#" id="fw-si-settings-link" class="fw-si-settings-link" style="display:inline-flex;align-items:center;gap:0.35rem;text-decoration:none;color:#1d2327;font-size:14px;font-weight:400;vertical-align:middle;" data-fw-si-open="advanced-plugin-settings">
        <span class="dashicons dashicons-admin-generic" aria-hidden="true" style="font-size:18px;width:18px;height:18px;vertical-align:middle;"></span>
        <span><?php esc_html_e( 'Settings', 'searchus' ); ?></span>
      </a>
      <?php if ( $fw_si_plan_for_header !== '' || $fw_si_env_label !== '' ) : ?>
      <span aria-hidden="true" style="margin:0 0.25em;color:#c3c4c7;vertical-align:middle;">–</span>
      <span style="font-size:13px;font-weight:400;vertical-align:middle;">
        <?php if ( $fw_si_plan_for_header !== '' ) : ?>
          <span><?php echo esc_html( $fw_si_plan_for_header ); ?></span>
        <?php endif; ?>
        <?php if ( $fw_si_env_label !== '' ) : ?>
          <span style="display:inline-block;background:<?php echo esc_attr( $fw_si_env_color ); ?>;color:#fff;padding:1px 8px;border-radius:3px;font-size:11px;font-weight:600;vertical-align:middle;margin-left:4px;"><?php echo esc_html( $fw_si_env_label ); ?></span>
        <?php endif; ?>
      </span>
      <?php endif; ?>
    </h1>

    <?php
    // Usage block: display only API-returned values; accept query_count when query_usage not present.
    // Shown when API reports plan limits or any usage; if dismissed, re-show at ≥80% of a finite cap, overage, or any usage when %-of-cap is unknown.
    if ( is_array( $fw_si_usage ) && empty( $fw_si_usage['invalid'] ) && fw_si_should_render_settings_usage_banner( $fw_si_usage ) ) {
      $qu = isset( $fw_si_usage['query_usage'] ) ? (int) $fw_si_usage['query_usage'] : ( isset( $fw_si_usage['query_count'] ) ? (int) $fw_si_usage['query_count'] : null );
      $qc = fw_si_usage_query_display_cap( $fw_si_usage );
      $pct = fw_si_usage_query_percent_string( $fw_si_usage );
      if ( $pct === null && isset( $fw_si_usage['usage_percent'] ) && $fw_si_usage['usage_percent'] !== '' && $fw_si_usage['usage_percent'] !== null ) {
        $pct = (string) $fw_si_usage['usage_percent'];
      }
      $next = isset( $fw_si_usage['next_reset'] ) ? $fw_si_usage['next_reset'] : null;
      $overage_blocks_billed = isset( $fw_si_usage['overage_blocks_billed'] ) ? (int) $fw_si_usage['overage_blocks_billed'] : 0;
      $overage_block_size = isset( $fw_si_usage['overage_block_size'] ) ? (int) $fw_si_usage['overage_block_size'] : 0;
      $query_cap_included = isset( $fw_si_usage['query_cap'] ) ? (int) $fw_si_usage['query_cap'] : 0;
      $plan_display = '';
      if ( isset( $fw_si_usage['plan_name'] ) && is_string( $fw_si_usage['plan_name'] ) && trim( $fw_si_usage['plan_name'] ) !== '' ) {
        $plan_display = trim( $fw_si_usage['plan_name'] );
      } elseif ( function_exists( 'fw_si_get_license_plan_name' ) ) {
        $plan_display = fw_si_get_license_plan_name();
      }
      if ( $plan_display === '' ) {
        $plan_display = __( 'Your plan', 'searchus' );
      }
      $idx_used = isset( $fw_si_usage['index_count'] ) ? (int) $fw_si_usage['index_count'] : null;
      $idx_cap  = isset( $fw_si_usage['index_cap'] ) && $fw_si_usage['index_cap'] !== '' && $fw_si_usage['index_cap'] !== null
        ? (int) $fw_si_usage['index_cap']
        : null;
      $msg = isset( $fw_si_usage['message'] ) && is_string( $fw_si_usage['message'] ) ? $fw_si_usage['message'] : '';
      $cap_unl = defined( 'FW_SI_CAP_UNLIMITED' ) ? (int) FW_SI_CAP_UNLIMITED : 999999;
      ?>
    <div class="fw-si-usage-block notice notice-info" style="margin-top:0.5em;">
      <button type="button" class="fw-si-usage-dismiss" aria-label="<?php esc_attr_e( 'Dismiss', 'searchus' ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss', 'searchus' ); ?></span></button>
      <div class="fw-si-usage-inner">
        <p class="fw-si-usage-title" style="margin-top:0;">
          <strong><span class="fw-si-usage-plan"><?php echo esc_html( $plan_display ); ?></span> <?php esc_html_e( 'Usage', 'searchus' ); ?><?php if ( $next !== null && $next !== '' ) : ?> - <?php
            echo esc_html( sprintf(
              /* translators: %s: When usage counters reset (localized date/time or phrase). */
              __( 'Resets: %s', 'searchus' ),
              $next
            ) );
          ?><?php endif; ?></strong>
        </p>
        <?php if ( $qc !== null ) : ?>
          <?php
          $qu_show = $qu !== null ? $qu : 0;
          ?>
        <p class="fw-si-usage-queries" style="margin:0.35em 0 0;">
          <?php
          echo esc_html( sprintf(
            /* translators: 1: Queries used (formatted number), 2: Query allowance — included plus any search credits bought this month (formatted number). */
            __( '%1$s / %2$s queries used', 'searchus' ),
            number_format_i18n( $qu_show ),
            number_format_i18n( $qc )
          ) );
          if ( $pct !== null && $pct !== '' ) {
            echo esc_html( ' (' . $pct . ')' );
          }
          ?>
        </p>
          <?php
          if ( $overage_blocks_billed > 0 && $overage_block_size > 0 && $query_cap_included >= 0 ) :
            $fw_si_breakdown = sprintf(
              /* translators: 1: Included monthly searches (formatted). 2: Number of search credits bought this month (formatted). 3: Searches per credit (formatted). */
              _n(
                '%1$s included + %2$s search credit of %3$s searches (billed this month)',
                '%1$s included + %2$s search credits of %3$s searches each (billed this month)',
                $overage_blocks_billed,
                'searchus'
              ),
              number_format_i18n( $query_cap_included ),
              number_format_i18n( $overage_blocks_billed ),
              number_format_i18n( $overage_block_size )
            );
            ?>
        <p class="fw-si-usage-queries-breakdown description" style="margin:0.25em 0 0;"><?php echo esc_html( $fw_si_breakdown ); ?></p>
          <?php endif; ?>
          <?php
          // Search credits (paid production with a subscription): how many this month, out of the plan's automatic limit.
          $fw_si_credit_cap   = isset( $fw_si_usage['credit_monthly_cap'] ) && $fw_si_usage['credit_monthly_cap'] !== null ? (int) $fw_si_usage['credit_monthly_cap'] : 0;
          $fw_si_credit_cents = isset( $fw_si_usage['credit_price_cents'] ) ? (int) $fw_si_usage['credit_price_cents'] : 0;
          if ( ! empty( $fw_si_usage['credits_billable'] ) && $overage_block_size > 0 && $fw_si_credit_cap > 0 ) :
            $fw_si_credit_price = '$' . number_format_i18n( $fw_si_credit_cents / 100, ( $fw_si_credit_cents % 100 ) ? 2 : 0 );
            ?>
        <p class="fw-si-usage-credits description" style="margin:0.25em 0 0;">
          <?php
          echo esc_html( sprintf(
            /* translators: 1: Search credits bought this month. 2: Most added automatically per month. 3: Searches per credit. 4: Price per credit, e.g. $6. */
            __( 'Search credits this month: %1$s of %2$s (+%3$s searches for %4$s each, added automatically)', 'searchus' ),
            number_format_i18n( $overage_blocks_billed ),
            number_format_i18n( $fw_si_credit_cap ),
            number_format_i18n( $overage_block_size ),
            $fw_si_credit_price
          ) );
          ?>
        </p>
          <?php endif; ?>
        <?php endif; ?>
        <?php
        $fw_si_attr_reason = isset( $fw_si_usage['attribution_reason'] ) && is_string( $fw_si_usage['attribution_reason'] ) ? $fw_si_usage['attribution_reason'] : '';
        $fw_si_attr_text   = '';
        if ( $fw_si_attr_reason === 'free_over_limit' ) {
          $fw_si_attr_text = __( 'This site used its Free monthly searches. Search keeps working; the attribution shows until usage resets or until you upgrade.', 'searchus' );
        } elseif ( $fw_si_attr_reason === 'limit_reached' ) {
          $fw_si_attr_text = __( 'This month’s search-credit limit is used. Search keeps working with no further charges; the attribution shows until usage resets or until you upgrade.', 'searchus' );
        } elseif ( $fw_si_attr_reason === 'payment_failed' ) {
          $fw_si_attr_text = __( 'The last search-credit payment didn’t go through. Update your card under Manage Subscription in your SearchUs account; the credit is then added and the attribution comes off.', 'searchus' );
        }
        if ( $fw_si_attr_text !== '' ) :
          ?>
        <p class="fw-si-usage-attribution" style="margin:0.5em 0 0;padding:6px 8px;border-left:3px solid #dba617;background:#fcf9e8;">
          <strong><?php esc_html_e( 'SearchUs attribution is on.', 'searchus' ); ?></strong>
          <?php echo esc_html( $fw_si_attr_text ); ?>
          <a href="<?php echo esc_url( 'https://searchus.io/account?tab=licenses' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open your SearchUs account', 'searchus' ); ?></a>
        </p>
        <?php endif; ?>
        <?php
        if ( $idx_cap !== null && $idx_cap >= 0 ) :
          $iu = $idx_used !== null ? max( 0, $idx_used ) : 0;
          $not_idx_raw      = function_exists( 'fw_si_get_published_not_indexed_count' ) ? fw_si_get_published_not_indexed_count() : 0;
          $not_idx_display  = function_exists( 'fw_si_get_usage_not_indexed_display_count' ) ? fw_si_get_usage_not_indexed_display_count() : $not_idx_raw;
          $faq_inel_url     = function_exists( 'fw_si_get_faq_ineligible_not_indexed_url' ) ? fw_si_get_faq_ineligible_not_indexed_url() : '';
          if ( $idx_cap >= $cap_unl ) {
            $urls_line = sprintf(
              /* translators: %s: Number of URLs indexed. */
              __( '%s URLs indexed (unlimited)', 'searchus' ),
              number_format_i18n( $iu )
            );
          } else {
            $ic = max( 0, $idx_cap );
            $left = max( 0, $ic - $iu );
            $near_cap_hdr = ( $ic > 0 && $iu >= $ic * 0.95 );
            if ( $not_idx_display > 0 && $near_cap_hdr ) {
              $urls_line = sprintf(
                /* translators: 1: URLs used, 2: URL cap, 3: Slots remaining, 4: URLs not indexed (plan cap). */
                __( '%1$s / %2$s URLs used (%3$s slots left - %4$s URLs not indexed, likely due to your plan’s index cap.)', 'searchus' ),
                number_format_i18n( $iu ),
                number_format_i18n( $ic ),
                number_format_i18n( $left ),
                number_format_i18n( $not_idx_display )
              );
            } elseif ( $not_idx_display > 0 ) {
              $urls_line = sprintf(
                /* translators: 1: URLs used, 2: URL cap, 3: Slots remaining. */
                __( '%1$s / %2$s URLs used (%3$s slots left)', 'searchus' ),
                number_format_i18n( $iu ),
                number_format_i18n( $ic ),
                number_format_i18n( $left )
              );
            } else {
              $urls_line = sprintf(
                /* translators: 1: URLs used, 2: URL cap, 3: Slots remaining. */
                __( '%1$s / %2$s URLs used (%3$s slots left)', 'searchus' ),
                number_format_i18n( $iu ),
                number_format_i18n( $ic ),
                number_format_i18n( $left )
              );
            }
          }
          ?>
        <p class="fw-si-usage-urls" style="margin:0.35em 0 0;">
          <?php echo esc_html( $urls_line ); ?>
          <?php if ( $not_idx_display > 0 && $near_cap_hdr && $faq_inel_url !== '' ) : ?>
            <?php echo ' '; ?>
            <?php
            printf(
              '<a href="%s">%s</a>',
              esc_url( $faq_inel_url ),
              esc_html__( 'Read more', 'searchus' )
            );
            ?>
          <?php endif; ?>
        </p>
        <?php endif; ?>
        <p class="fw-si-usage-actions" style="margin:0.75em 0 0;">
          <a href="<?php echo esc_url( $fw_si_manage_subscription_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Manage Subscription', 'searchus' ); ?></a>
        </p>
        <?php if ( $msg !== '' ) : ?>
        <p class="fw-si-usage-message" style="margin:0.35em 0 0;"><?php echo esc_html( $msg ); ?></p>
        <?php endif; ?>
      </div>
    </div>
    <?php } elseif ( ! empty( $fw_si_usage_invalid ) ) { ?>
    <div class="notice notice-warning is-dismissible" style="margin-top:0.5em;">
      <p><?php esc_html_e( 'Could not verify license with server (connection or API issue). Your key is still saved; you can continue using the plugin. If the problem persists, check your connection or try Deactivate then Activate again.', 'searchus' ); ?></p>
    </div>
    <?php } elseif ( $is_activated && $fw_si_usage === null ) { ?>
    <div class="notice notice-warning" style="margin-top:0.5em;">
      <p><strong><?php esc_html_e( 'Usage data could not be loaded.', 'searchus' ); ?></strong>
      <?php esc_html_e( 'The server did not return usage for this site (empty response, timeout, or server error). Your license is still saved. Check your API base URL in Plugin Settings, your connection, and that the SearchUs API is running; then reload this page.', 'searchus' ); ?></p>
      <p style="margin:0.75em 0 0;">
        <a href="<?php echo esc_url( $fw_si_manage_subscription_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Manage Subscription', 'searchus' ); ?></a>
      </p>
    </div>
    <?php } ?>

    <?php if ( $fw_search_disabled ) : ?>
    <div id="fw-si-disabled-banner" class="notice notice-warning">
      <p>
        <strong><?php esc_html_e( 'SearchUs Search is Disabled.', 'searchus' ); ?></strong>
        <?php esc_html_e( 'All plugin features are inactive. Select "SearchUs Search Results" under Results → Design & UX to enable.', 'searchus' ); ?>
      </p>
    </div>
    <?php endif; ?>

		<!-- ===================== -->
		<!-- GLOBAL ACTIONS -->
		<!-- ===================== -->

  <?php
  // Standalone deactivate form (must be outside the options.php form to avoid nested-form / wrong POST target)
  $fw_si_settings_url = admin_url( 'admin.php?page=searchus' );
  ?>
  <form id="fw-si-deactivate-license-form" method="post" action="<?php echo esc_url( $fw_si_settings_url ); ?>" style="display:none;" aria-hidden="true">
    <?php wp_nonce_field( 'fw_si_deactivate_license', '_wpnonce' ); ?>
    <input type="hidden" name="fw_si_deactivate_license" value="1" />
  </form>

  <form method="post" action="options.php" class="<?php echo $locked ? 'fw-ui-locked' : ''; ?>">
    <?php settings_fields( 'fw_si_settings' ); ?>
	
	<!-- Hidden input for Multi-User Mode (synced from drawer checkbox via JS) -->
	<input type="hidden" name="fw_si_multi_user_mode" id="fw_si_multi_user_mode_hidden" value="<?php echo ( function_exists( 'fw_si_is_multi_user_mode_enabled' ) && fw_si_is_multi_user_mode_enabled() ) ? '1' : '0'; ?>" />

		<div class="fw-control-block">

		  <div class="fw-row fw-row--actions">
              
            <!-- STATE CONTROL DRAWER -->
            <div id="lock-drawer" class="fw-control fw-drawer" data-drawer="state-control">

              <div class="fw-drawer-header">

                <div class="fw-drawer-main">

                  <div class="fw-si-lock-bar <?php echo $locked ? 'is-locked' : 'is-unlocked'; ?>" data-is-editor="<?php echo fw_si_is_active_editor() ? '1' : '0'; ?>">

                    <div class="fw-si-lock-bar-inner">
                      <button
                          type="button"
                          class="button fw-drawer-button <?php echo $locked ? 'button-primary' : ''; ?>"
                          id="fw-si-lock-toggle"
                          data-nonce="<?php echo esc_attr( wp_create_nonce( 'fw_si_lock_toggle' ) ); ?>"
                        >
                          <span class="dashicons <?php echo $locked ? 'dashicons-unlock' : 'dashicons-lock'; ?>"></span>
                          <span class="fw-si-lock-label">
                            <?php echo $locked ? esc_html__( 'Unlock Settings', 'searchus' ) : esc_html__( 'Lock Settings', 'searchus' ); ?>
                          </span>
                        </button>
                      <span class="fw-si-lock-desc fw-drawer-text"<?php echo $locked ? '' : ' hidden'; ?>>
                        <?php if ( $locked ): ?>
                          - <?php esc_html_e( 'Settings are read-only to prevent accidental changes.', 'searchus' ); ?>
                        <?php else: ?>
                          - <?php esc_html_e( 'Changes are enabled. Remember to lock settings when finished.', 'searchus' ); ?>
                        <?php endif; ?>
                      </span>

                    <!-- EDIT SESSION TIMER (Editor Only - JS Controlled) -->
                    <div
                      class="fw-si-edit-timer"
                      id="fw-si-edit-timer"
                      <?php echo ( ! $locked && fw_si_is_active_editor() ) ? '' : 'hidden'; ?>

                      aria-live="polite"
                    >
                      <span class="fw-si-edit-timer-text-wrap">
                        <span class="fw-si-edit-timer-line1">- <?php esc_html_e( 'Editing enabled - session expires in', 'searchus' ); ?> <strong>--:--</strong> <span class="dashicons dashicons-clock fw-si-edit-timer-icon" aria-hidden="true"></span></span>
                        <span class="fw-si-edit-timer-line2">- <?php esc_html_e( 'Settings will lock automatically without activity. Remember to lock settings when finished.', 'searchus' ); ?></span>
                      </span>
                    </div>

                    </div>
                  </div>

                </div>

                <button
                  type="button"
                  class="fw-drawer-edge"
                  aria-expanded="false"
                  aria-label="<?php esc_attr_e( 'Expand details', 'searchus' ); ?>"
                >
                  <span class="fw-drawer-label"><?php esc_html_e( 'Expand', 'searchus' ); ?></span>
                  <span class="fw-drawer-chevron" aria-hidden="true">
                    <svg viewBox="0 0 20 12" xmlns="http://www.w3.org/2000/svg">
                      <polyline
                        points="1,1 10,10 19,1"
                        stroke="currentColor"
                        stroke-width="2.5"
                        fill="none"
                      />
                    </svg>
                  </span>
                </button>

              </div>

              <!-- Drawer Body -->
			  <div class="fw-drawer-body">

				<!-- Subtabs (Advanced removed; Tools moved under Plugin Settings) -->
				<h3 id="lock-drawer-tabs" class="nav-tab-wrapper fw-si-subtabs">
				  <a href="#" class="nav-tab nav-tab-active" data-subtab="crawl-settings"><?php esc_html_e( 'Crawl', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="ranking-settings"><?php esc_html_e( 'Ranking', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="intent-settings"><?php esc_html_e( 'Intent', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="lock-serp"><?php esc_html_e( 'Results', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="smart-404s"><?php esc_html_e( 'Smart 404s', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="analytics"><?php esc_html_e( 'Analytics', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="ecommerce-settings"><?php esc_html_e( 'Ecommerce', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="lock-system-settings"><?php esc_html_e( 'Plugin Settings', 'searchus' ); ?></a>
				</h3>

        <div class="fw-si-subtab-panel" data-subtab="lock-serp" style="display:none;">
        <div class="fw-drawer-content drawer-sub-tab">
        <h2><?php esc_html_e( 'Search Results Experience', 'searchus' ); ?></h2>
        <p>
		  <?php esc_html_e( 'Customize how the results are configured and presented.', 'searchus' ); ?>
		</p>

        <h3 id="serp-subtabs" class="nav-tab-wrapper fw-si-subtabs">
		  <a href="#" class="nav-tab nav-tab-active" data-subtab="serp-layout"><?php esc_html_e( 'Design & UX', 'searchus' ); ?></a>
		  <a href="#" class="nav-tab" data-subtab="serp-reordering"><?php esc_html_e( 'Reordering', 'searchus' ); ?></a>
		  <a href="#" class="nav-tab" data-subtab="serp-injections"><?php esc_html_e( 'Injections', 'searchus' ); ?></a>
		  <a href="#" class="nav-tab" data-subtab="serp-search-embeds"><?php esc_html_e( 'Search Embeds', 'searchus' ); ?></a>
		  <a href="#" class="nav-tab" data-subtab="serp-live-search"><?php esc_html_e( 'Predictive Search', 'searchus' ); ?></a>
		</h3>

		<!-- SERP LAYOUT (includes Results content at top) -->
        <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="serp-layout" style="display:block;">
		  <h3><?php esc_html_e( 'Search Results & Presentation', 'searchus' ); ?></h3>
		  <p>
			<?php esc_html_e( 'First choose which search engine to use (WordPress default or SearchUs). If you choose SearchUs, then choose how to present them (theme template or SearchUs Search Engine Results Page (SERP) Template).', 'searchus' ); ?>
		  </p>
		  <table class="form-table">
		  <?php do_settings_fields( 'searchus', 'fw_si_serp_template' ); ?>
		  </table>

		  <div class="fw-si-hide-when-wp-default-search">
		  <div class="fw-si-serp-layout-heading-searchus">
		  <h3><?php esc_html_e( 'SERP Layout & Configuration', 'searchus' ); ?></h3>
		  <p class="description">
			<?php esc_html_e( 'Layout, pagination and excerpts below apply only when you use the SearchUs SERP template.', 'searchus' ); ?>
		  </p>
		  </div>
		  <div class="fw-si-serp-layout-theme-info notice notice-warning inline">
			<p><strong><?php esc_html_e( 'Using WordPress / Your Theme’s Search Template', 'searchus' ); ?></strong></p>
			<p><?php esc_html_e( 'Search still uses your SearchUs index, but the live results page is whatever your theme renders for search. You will not get the SearchUs SERP features below on the front end.', 'searchus' ); ?></p>
			<ul class="fw-si-serp-layout-theme-info-list">
			  <li><?php esc_html_e( 'Analytics does not function while the SearchUs SERP template is not selected.', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'No SearchUs pagination or “load more” behavior — your theme controls paging (often none).', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'No media / vertical tabs (All, Images, Videos, etc.).', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'No list vs tile display mode, SearchUs excerpt length, or fallback excerpt text in the theme loop (unless the theme implements them).', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'Your theme lists the All tab’s results, so All Tab Results below still decides which types appear, in what order, and how many of each.', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'List/Tile Per Page will not function. Your theme/template may control this (often no).', 'searchus' ); ?></li>
			  <li><?php esc_html_e( 'Reordering and injections do not run on your theme’s search template or on Smart 404 recovery while the SearchUS SERP template is not selected.', 'searchus' ); ?></li>
			</ul>
			<p class="description" style="margin-bottom:0;"><?php esc_html_e( 'Choose the SearchUs SERP template if you want to enable these features.', 'searchus' ); ?></p>
		  </div>
		  <table class="form-table fw-si-serp-layout-fields-table">
		  <?php do_settings_fields( 'searchus', 'fw_si_serp_layout' ); ?>
		  </table>
		  <?php
		  if ( function_exists( 'fw_si_render_serp_term_highlight_panel' ) ) {
			  fw_si_render_serp_term_highlight_panel();
		  }
		  ?>
		  </div>
		</div>
		  
		<!-- SERP REORDERING -->
		<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="serp-reordering" style="display:none;">
		  <?php
		  if ( function_exists( 'fw_si_render_serp_reordering_panel' ) ) {
			  fw_si_render_serp_reordering_panel();
		  }
		  ?>
		</div>
		<!-- SERP INJECTIONS -->
		<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="serp-injections" style="display:none;">
		  <?php
		  if ( function_exists( 'fw_si_render_serp_injections_panel' ) ) {
			  fw_si_render_serp_injections_panel();
		  }
		  ?>
		</div>
		<!-- SERP SEARCH EMBEDS -->
		<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="serp-search-embeds" style="display:none;">
		  <?php
		  if ( function_exists( 'fw_si_render_serp_search_embeds_panel' ) ) {
			  fw_si_render_serp_search_embeds_panel();
		  }
		  ?>
		</div>
		<!-- SERP LIVE SEARCH -->
		<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="serp-live-search" style="display:none;">
		  <?php
		  if ( function_exists( 'fw_si_render_serp_live_search_panel' ) ) {
			  fw_si_render_serp_live_search_panel();
		  }
		  ?>
		</div>
	  </div>
    </div>

				<!-- Tab Panel: Crawl (moved from Index Engine drawer) -->
				<div class="fw-si-subtab-panel" data-subtab="crawl-settings" style="display:block;">
				  <div class="fw-drawer-content drawer-sub-tab">
					<h2><?php esc_html_e( 'Crawl', 'searchus' ); ?></h2>
					<p><?php esc_html_e( 'Control what content is crawled, indexed, and excluded from search.', 'searchus' ); ?></p>
					<h3 id="crawl-nested-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active " data-subtab="index-inclusion"><?php esc_html_e( 'Inclusion', 'searchus' ); ?></a>
					  <a href="#" class="nav-tab" data-subtab="index-exclusion"><?php esc_html_e( 'Exclusion', 'searchus' ); ?></a>
					</h3>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="index-inclusion" style="display:block;">
					  <h3><?php esc_html_e( 'Included Content', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Define which content types and media assets are eligible to be indexed.', 'searchus' ); ?></p>
				  <?php
				  if ( function_exists( 'fw_si_wp_add_inline_style_if_enqueued' ) ) {
					  fw_si_wp_add_inline_style_if_enqueued( 'fw-si-admin-css', '#fw-si-inclusion-table td { padding-top: 22px; }' );
				  }
				  ?>
				  <table class="form-table" id="fw-si-inclusion-table">
				  <?php do_settings_fields( 'searchus', 'fw_si_index_inclusion' ); ?>
				  </table>
				</div>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="index-exclusion" style="display:none;">
					  <h3><?php esc_html_e( 'Excluded Content', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Define rules to prevent specific pages, paths, or content from being indexed.', 'searchus' ); ?></p>
					  <table class="form-table">
						<?php do_settings_fields( 'searchus', 'fw_si_index_exclusion' ); ?>
					  </table>
					</div>
				  </div>
				</div>

				<!-- Tab Panel: Ranking (moved from Index Engine drawer) -->
				<div class="fw-si-subtab-panel" data-subtab="ranking-settings" style="display:none;">
				  <div class="fw-drawer-content drawer-sub-tab">
					<h2><?php esc_html_e( 'Ranking Weights, Multipliers & AI', 'searchus' ); ?></h2>
					<p><?php esc_html_e( 'Control how relevance is calculated when matching queries to indexed content.', 'searchus' ); ?></p>
					<p class="description"><?php esc_html_e( 'Plan limits on indexed URLs, monthly queries, and reindexes are enforced by your SearchUs service—not by locking these controls.', 'searchus' ); ?></p>
					<h3 id="ranking-nested-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active" data-subtab="ranking-main"><?php esc_html_e( 'Weights', 'searchus' ); ?></a>
					  <a href="#" class="nav-tab" data-subtab="ranking-multipliers"><?php esc_html_e( 'Multipliers', 'searchus' ); ?></a>
					  <a href="#" class="nav-tab" data-subtab="ranking-ai"><?php esc_html_e( 'AI', 'searchus' ); ?></a>
					</h3>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="ranking-main" style="display:block;">
					  <h3><?php esc_html_e( 'Core Ranking Signals', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Adjust how strongly different content elements influence ranking.', 'searchus' ); ?></p>
					  <table class="form-table">
					  <?php do_settings_fields( 'searchus', 'fw_si_ranking' ); ?>
					  </table>
					</div>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="ranking-multipliers" style="display:none;">
					  <h3><?php esc_html_e( 'Ranking Multipliers', 'searchus' ); ?></h3>
					  <p class="description">
						<?php esc_html_e( 'Adjust score multipliers of homepage, blogs, content types and URL structure.', 'searchus' ); ?></p>
					  <p><strong><?php esc_html_e( 'Key:', 'searchus' ); ?></strong>
						<code>&lt; 1.0</code> = <?php esc_html_e( 'Suppress', 'searchus' ); ?> &nbsp;•&nbsp;
						<code>1.0</code> = <?php esc_html_e( 'Neutral', 'searchus' ); ?> &nbsp;•&nbsp;
						<code>&gt; 1.0</code> = <?php esc_html_e( 'Boost', 'searchus' ); ?></p>
					  <table class="form-table">
					  <?php do_settings_fields( 'searchus', 'fw_si_ranking_multipliers' ); ?>
					  <?php do_settings_fields( 'searchus', 'fw_si_serp_media_ranking' ); ?>
					  </table>
					</div>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="ranking-ai" style="display:none;">
					  <h3><?php esc_html_e( 'AI ranking', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Optionally let SearchUs reshape results after your index scores are calculated.', 'searchus' ); ?></p>
					  <table class="form-table">
					  <?php do_settings_fields( 'searchus', 'fw_si_ranking_ai' ); ?>
					  </table>
					</div>
				  </div>
				</div>

				<!-- Tab Panel: Intent (moved from Index Engine drawer) -->
				<div class="fw-si-subtab-panel" data-subtab="intent-settings" style="display:none;">
				  <div class="fw-drawer-content drawer-sub-tab">
					<h2><?php esc_html_e( 'Intent Matching', 'searchus' ); ?></h2>
					<p><?php esc_html_e( 'Control how search language maps to your content: synonyms for meaning, and which words SearchUs indexes and matches.', 'searchus' ); ?></p>
					<p class="description"><?php esc_html_e( 'Plan limits on indexed URLs, monthly queries, and reindexes are enforced by your SearchUs service—not by locking these controls.', 'searchus' ); ?></p>
					<h3 id="intent-nested-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active" data-subtab="intent-synonyms"><?php esc_html_e( 'Synonyms', 'searchus' ); ?></a>
					  <a href="#" class="nav-tab" data-subtab="intent-words"><?php esc_html_e( 'Words', 'searchus' ); ?></a>
					</h3>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="intent-synonyms" style="display:block;">
					  <h3><?php esc_html_e( 'Synonyms & Intent Detection', 'searchus' ); ?></h3>
					  <p>
					  <?php esc_html_e( 'Define alternate phrases that map to canonical intent concepts. Synonyms are used to find results and in scoring: a page that matches via a synonym gets full scoring weight and can receive the primary-intent boost.', 'searchus' ); ?>
					  </p>
					  <?php $v = get_option( 'fw_si_intent_synonyms_raw', '' ); ?>
					  <table class="form-table">
						<tr>
						  <th><?php esc_html_e( 'Synonym Definitions', 'searchus' ); ?></th>
						  <td>
							<p style="margin:0 0 8px;">
							  <strong><?php esc_html_e( 'Bulk Upload', 'searchus' ); ?></strong>
							</p>
							<input type="file" id="fw-si-synonym-file" accept=".txt,.yml,.yaml">
							<p class="description">
							  <?php esc_html_e( 'Upload a TXT/YML/YAML synonym map (canonical term with list items). Upload replaces the current list.', 'searchus' ); ?>
							</p>
							<p style="margin:12px 0 8px;">
							  <button type="button" class="button" id="fw-si-synonym-suggest" data-fw-si-suggest="synonyms" <?php disabled( $locked ); ?>>
								<?php esc_html_e( 'Suggest More', 'searchus' ); ?>
							  </button>
							  <span class="description" id="fw-si-synonym-suggest-status" style="margin-left:8px;" aria-live="polite"></span>
							</p>
							<p class="description" style="margin:0 0 8px;">
							  <?php
							  if ( function_exists( 'fw_si_ai_assist_is_unlimited' ) && fw_si_ai_assist_is_unlimited() ) {
								  esc_html_e( 'Language synonyms: stemmer gaps and related shopper words (e.g. sneakers ↔ shoes, hoody ↔ hoodie). Not product titles or size/color. Review and Save. Your plan has no monthly assist limit.', 'searchus' );
							  } else {
								  esc_html_e( 'Language synonyms: stemmer gaps and related shopper words (e.g. sneakers ↔ shoes, hoody ↔ hoodie). Not product titles or size/color. Review and Save. Free plans: up to 5 assists per month; over budget you still get a language draft.', 'searchus' );
							  }
							  ?>
							</p>
							<textarea
							  id="fw-si-synonym-textarea"
							  name="fw_si_intent_synonyms_raw"
							  rows="16"
							  class="large-text code"
							  style="margin-top:10px;"
							><?php echo esc_textarea( $v ); ?></textarea>
							<p class="description" style="margin-top:8px;">
							  <?php esc_html_e( 'Use YAML map format:', 'searchus' ); ?> <code>canonical_term:</code> <?php esc_html_e( 'then', 'searchus' ); ?> <code>- synonym</code> <?php esc_html_e( 'lines beneath each term. For example:', 'searchus' ); ?>
							</p>
							<p class="description" style="margin-top:4px;">
							  <code>canonical_term:</code><br>
							  <code>- synonym1</code><br>
							  <code>- synonym2</code>
							</p>
							<p class="description" style="margin-top:4px;">
							  <?php esc_html_e( 'Tip: Keep one canonical term per group and include common variants, abbreviations, and plural/singular forms.', 'searchus' ); ?>
							</p>
						  </td>
						</tr>
					  </table>
					  <h3><?php esc_html_e( 'Intent Detection', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Define intent strictness, expansion, and fallback behavior.', 'searchus' ); ?></p>
					  <table class="form-table">
					  <?php do_settings_fields( 'searchus', 'fw_si_intent' ); ?>
					  </table>
					</div>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="intent-words" style="display:none;">
					  <h3><?php esc_html_e( 'Words', 'searchus' ); ?></h3>
					  <p><?php esc_html_e( 'Control which words SearchUs indexes and matches. Common filler is dropped. Tiny catalog words (TV, HP, sizes with oz) can be kept. Changing short words requires a reindex so older pages match.', 'searchus' ); ?></p>
					  <?php
					  $fw_si_sw_groups = function_exists( 'fw_si_short_words_groups' ) ? fw_si_short_words_groups() : null;
					  $fw_si_sw_keep   = get_option( 'fw_si_short_words_keep_raw', '' );
					  $fw_si_sw_ignore = get_option( 'fw_si_short_words_ignore_raw', '' );
					  $fw_si_sw_keep   = is_string( $fw_si_sw_keep ) ? $fw_si_sw_keep : '';
					  $fw_si_sw_ignore = is_string( $fw_si_sw_ignore ) ? $fw_si_sw_ignore : '';
					  ?>
					  <table class="form-table">
						<tr>
						  <th scope="row"><?php esc_html_e( 'Stop Words', 'searchus' ); ?></th>
						  <td>
							<?php
							if ( function_exists( 'fw_si_render_stop_words' ) ) {
								fw_si_render_stop_words();
							}
							?>
						  </td>
						</tr>
						<tr>
						  <th scope="row"><?php esc_html_e( 'Short words (auto)', 'searchus' ); ?></th>
						  <td>
							<?php if ( is_array( $fw_si_sw_groups ) ) : ?>
							  <?php if ( ! empty( $fw_si_sw_groups['catalog'] ) ) : ?>
								<p style="margin:0 0 6px;"><strong><?php esc_html_e( 'Found in your catalog', 'searchus' ); ?></strong></p>
								<p class="description" style="margin:0 0 12px;">
								  <code><?php echo esc_html( implode( ', ', $fw_si_sw_groups['catalog'] ) ); ?></code>
								</p>
							  <?php endif; ?>
							  <?php if ( ! empty( $fw_si_sw_groups['built_in'] ) ) : ?>
								<p style="margin:0 0 6px;"><strong><?php esc_html_e( 'Built in (English)', 'searchus' ); ?></strong></p>
								<p class="description" style="margin:0 0 12px;">
								  <code><?php echo esc_html( implode( ', ', $fw_si_sw_groups['built_in'] ) ); ?></code>
								</p>
							  <?php endif; ?>
							  <?php if ( ! empty( $fw_si_sw_groups['packs'] ) ) : ?>
								<p style="margin:0 0 6px;"><strong><?php esc_html_e( 'Store type', 'searchus' ); ?></strong></p>
								<?php foreach ( $fw_si_sw_groups['packs'] as $fw_si_pk => $fw_si_pw ) : ?>
								  <p class="description" style="margin:0 0 8px;">
									<?php echo esc_html( (string) ( $fw_si_sw_groups['pack_labels'][ $fw_si_pk ] ?? $fw_si_pk ) ); ?>:
									<code><?php echo esc_html( implode( ', ', $fw_si_pw ) ); ?></code>
								  </p>
								<?php endforeach; ?>
							  <?php endif; ?>
							  <?php if ( ! empty( $fw_si_sw_groups['review'] ) ) : ?>
								<p style="margin:12px 0 6px;"><strong><?php esc_html_e( 'Needs review', 'searchus' ); ?></strong></p>
								<ul class="description" style="margin:0 0 12px; list-style:disc; padding-left:1.25em;">
								  <?php foreach ( $fw_si_sw_groups['review'] as $fw_si_rv ) : ?>
									<li>
									  <?php
									  echo esc_html(
										sprintf(
											/* translators: 1: catalog term name, 2: two-letter word */
											__( '“%1$s” contains “%2$s”, which is not added automatically. Add it under Keep if shoppers should find it.', 'searchus' ),
											(string) ( $fw_si_rv['term'] ?? '' ),
											(string) ( $fw_si_rv['word'] ?? '' )
										)
									  );
									  ?>
									</li>
								  <?php endforeach; ?>
								</ul>
							  <?php endif; ?>
							  <p class="description">
								<?php esc_html_e( 'To drop an auto word, add it under Ignore below. Joins such as “12 oz” → 12oz and “US 10” → us10 always work and are not listed here.', 'searchus' ); ?>
							  </p>
							<?php else : ?>
							  <p class="description"><?php esc_html_e( 'Short-word helpers are unavailable.', 'searchus' ); ?></p>
							<?php endif; ?>
						  </td>
						</tr>
						<tr>
						  <th scope="row"><label for="fw-si-short-words-keep"><?php esc_html_e( 'Short words to keep', 'searchus' ); ?></label></th>
						  <td>
							<textarea id="fw-si-short-words-keep" name="fw_si_short_words_keep_raw" class="large-text code" rows="6" <?php disabled( $locked ); ?>><?php echo esc_textarea( $fw_si_sw_keep ); ?></textarea>
							<p class="description" style="margin-top:6px;">
							  <?php esc_html_e( 'One two-letter word per line (e.g. it for IT support). Words are stored lowercase — “IT” and “it” are the same. Can include filler that is normally blocked. Save, then reindex so older pages match.', 'searchus' ); ?>
							</p>
							<div id="fw-si-short-words-keep-alerts" class="fw-si-words-alerts" aria-live="polite"></div>
						  </td>
						</tr>
						<tr>
						  <th scope="row"><label for="fw-si-short-words-ignore"><?php esc_html_e( 'Short words to ignore', 'searchus' ); ?></label></th>
						  <td>
							<textarea id="fw-si-short-words-ignore" name="fw_si_short_words_ignore_raw" class="large-text code" rows="6" <?php disabled( $locked ); ?>><?php echo esc_textarea( $fw_si_sw_ignore ); ?></textarea>
							<p class="description" style="margin-top:6px;">
							  <?php esc_html_e( 'One word per line. Removes a word from the auto list and from Keep (Ignore wins if the same word is in both). Example: xl when it is page-builder noise.', 'searchus' ); ?>
							</p>
							<div id="fw-si-short-words-ignore-alerts" class="fw-si-words-alerts" aria-live="polite"></div>
						  </td>
						</tr>
						<tr>
						  <th scope="row"><?php esc_html_e( 'How conflicts are resolved', 'searchus' ); ?></th>
						  <td>
							<p class="description" style="margin:0 0 8px;">
							  <?php esc_html_e( 'Ignore always wins over Keep and auto words. Keep wins over Stop Words for that two-letter word (so Keep “it” still matches IT support even though “it” is a default stop word). There is no separate “IT” vs “it” — case is folded. Capital acronyms in page text (IT, US) are handled by the search service when short words are on, without adding filler “it”/“us” site-wide.', 'searchus' ); ?>
							</p>
							<div id="fw-si-short-words-stop-alerts" class="fw-si-words-alerts" aria-live="polite"></div>
						  </td>
						</tr>
					  </table>
					</div>
				  </div>
				</div>

    <!-- Tab Panel: Smart 404 Recovery  -->

    <div class="fw-si-subtab-panel drawer-sub-tab" data-subtab="smart-404s" style="display:none;">

		  <h2><?php esc_html_e( 'Smart 404 Recovery', 'searchus' ); ?></h2>
      <p>
			  <?php esc_html_e( 'Smart 404s intercept invalid URLs and attempt to recover intent by showing relevant search results. This feature works independently of the active search template.', 'searchus' ); ?>
			</p>

		  <h3 id="smart-404-subtabs" class="nav-tab-wrapper fw-si-subtabs">
			<a href="#" class="nav-tab nav-tab-active" data-subtab="smart-404-main">
			  <?php esc_html_e( 'Smart 404s', 'searchus' ); ?>
			</a>
			<a href="#" class="nav-tab" data-subtab="smart-404-analytics"><?php esc_html_e( 'Smart 404s Analytics', 'searchus' ); ?></a>
		  </h3>

		  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="smart-404-main" style="display:block;">
			
			<table class="form-table">
			<?php do_settings_fields( 'searchus', 'fw_si_smart_404' ); ?>
			</table>
		  </div>
		  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="smart-404-analytics" style="display:none;">
			<?php
			if ( function_exists( 'fw_si_analytics_render_panel' ) ) {
				fw_si_analytics_render_panel( true );
			} else {
				echo '<p class="description">' . esc_html__( 'Analytics module loading…', 'searchus' ) . '</p>';
			}
			?>
		  </div>
      </div>

				<!-- Tab Panel: Analytics (main analytics; Smart 404s Analytics is under Smart 404s) — same shell as Intent: bordered panel + grey content strip -->
				<div class="fw-si-subtab-panel" data-subtab="analytics" style="display:none;">
				  <div class="fw-drawer-content drawer-sub-tab">
				  <?php
				  if ( function_exists( 'fw_si_analytics_render_panel' ) ) {
					  fw_si_analytics_render_panel( false );
				  } else {
					  echo '<p class="description">' . esc_html__( 'Analytics module loading…', 'searchus' ) . '</p>';
				  }
				  ?>
				  </div>
				</div>

				<!-- Tab Panel: Ecommerce (storefront / product result cards; provider children e.g. WooCommerce) -->
				<div class="fw-si-subtab-panel" data-subtab="ecommerce-settings" style="display:none;">
				  <div class="fw-drawer-content drawer-sub-tab">
					<h2><?php esc_html_e( 'Ecommerce Config', 'searchus' ); ?></h2>
					<p>
					  <?php esc_html_e( 'Configure how product results appear on the SearchUs results page — buy actions, variants, and store integrations.', 'searchus' ); ?>
					</p>

					<h3 id="ecommerce-nested-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active" data-subtab="ecommerce-woocommerce"><?php esc_html_e( 'WooCommerce', 'searchus' ); ?></a>
					</h3>

					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="ecommerce-woocommerce" style="display:block;">
					  <h3><?php esc_html_e( 'WooCommerce', 'searchus' ); ?></h3>
					  <p class="description">
						<?php esc_html_e( 'WooCommerce product cards on the SearchUs results page (Products tab and product rows on All). Requires WooCommerce and indexed products.', 'searchus' ); ?>
					  </p>
					  <table class="form-table">
						<?php do_settings_fields( 'searchus', 'fw_si_serp_ecommerce' ); ?>
					  </table>

					  <h3><?php esc_html_e( 'Variant Option Aliases', 'searchus' ); ?></h3>
					  <p>
						<?php esc_html_e( 'Map how shoppers type colors, sizes, and other options to your WooCommerce attribute term slugs. Used to check the matching filters when shoppers type those words (for example “hoodie large” checks Size L, “green jacket” checks Olive) and to preselect variation dropdowns on product results (“extra extra large” → 2xl, “5 bedroom” → 5). Same format as Intent synonyms. Does not change search ranking — that uses Intent → Synonyms.', 'searchus' ); ?>
					  </p>
					  <?php
					  $fw_si_variant_aliases = function_exists( 'fw_si_wc_get_variant_aliases_raw' )
						  ? fw_si_wc_get_variant_aliases_raw()
						  : '';
					  ?>
					  <table class="form-table">
						<tr>
						  <th><?php esc_html_e( 'Alias Definitions', 'searchus' ); ?></th>
						  <td>
							<p style="margin:0 0 8px;">
							  <strong><?php esc_html_e( 'Bulk Upload', 'searchus' ); ?></strong>
							</p>
							<input type="file" id="fw-si-variant-alias-file" accept=".txt,.yml,.yaml">
							<p class="description">
							  <?php esc_html_e( 'Upload a TXT/YML/YAML map (canonical option slug with list items). Upload replaces the current list.', 'searchus' ); ?>
							</p>
							<p style="margin:12px 0 8px;">
							  <button type="button" class="button" id="fw-si-variant-alias-suggest" data-fw-si-suggest="variant_aliases" <?php disabled( $locked ); ?>>
								<?php esc_html_e( 'Suggest More', 'searchus' ); ?>
							  </button>
							  <span class="description" id="fw-si-variant-alias-suggest-status" style="margin-left:8px;" aria-live="polite"></span>
							</p>
							<p class="description" style="margin:0 0 8px;">
							  <?php
							  if ( function_exists( 'fw_si_ai_assist_is_unlimited' ) && fw_si_ai_assist_is_unlimited() ) {
								  esc_html_e( 'Catalog-driven spoken forms for WooCommerce option slugs (size 7, extra extra large → 2xl). Not Intent synonyms. Review and Save. No monthly assist limit on your plan.', 'searchus' );
							  } else {
								  esc_html_e( 'Catalog-driven spoken forms for WooCommerce option slugs (size 7, extra extra large → 2xl). Not Intent synonyms. Review and Save. Shares free-plan assist budget with language synonym suggestions.', 'searchus' );
							  }
							  ?>
							</p>
							<textarea
							  id="fw-si-variant-alias-textarea"
							  name="fw_si_wc_variant_aliases_raw"
							  rows="16"
							  class="large-text code"
							  style="margin-top:10px;"
							><?php echo esc_textarea( $fw_si_variant_aliases ); ?></textarea>
							<p class="description" style="margin-top:8px;">
							  <?php esc_html_e( 'Use YAML map format:', 'searchus' ); ?> <code>store_option_slug:</code> <?php esc_html_e( 'then', 'searchus' ); ?> <code>- query phrase</code> <?php esc_html_e( 'lines under each slug. For example:', 'searchus' ); ?>
							</p>
							<p class="description" style="margin-top:4px;">
							  <code>2xl:</code><br>
							  <code>- extra extra large</code><br>
							  <code>- xxl</code>
							</p>
							<p class="description" style="margin-top:4px;">
							  <?php esc_html_e( 'Tip: Canonical (left) should match your product attribute term slug. Single-token phrases that are also slugs (xxl under 2xl) work for either product taxonomy. A starter pack of common apparel sizes and your store’s colors loads until you save your own list.', 'searchus' ); ?></p>
							<p class="description"><?php esc_html_e( 'Colors: this list includes the built-in color words — your colors first (olive ← green, tan ← brown and beige, black ← onyx), then every other color in the built-in list, used as soon as you add that color. What is here is exactly what search uses: edit or delete any line. Suggest More adds lines for colors you add later and never removes yours.', 'searchus' ); ?>
							</p>
						  </td>
						</tr>
					  </table>
					</div>
				  </div>
				</div>

				<!-- Tab Panel: Plugin Settings (Tools is a child tab here) -->
				<div class="fw-si-subtab-panel drawer-sub-tab" data-subtab="lock-system-settings" style="display:none;">
				  <h2><?php esc_html_e( 'Plugin Settings', 'searchus' ); ?></h2>
				  <p><?php esc_html_e( 'Manage your subscription, multi-user mode, server cache and configuration settings.', 'searchus' ); ?></p>
					<?php
					$fw_si_sync_cfg_ready = function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated()
						&& function_exists( 'fw_si_get_signing_secret' ) && fw_si_get_signing_secret() !== ''
						&& function_exists( 'fw_si_get_api_base_url' ) && fw_si_get_api_base_url() !== '';
					?>
				  <h3 id="plugin-settings-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					<a href="#" class="nav-tab nav-tab-active" data-subtab="plugin-settings-subscription"><?php esc_html_e( 'Manage Subscription', 'searchus' ); ?></a>
					<a href="#" class="nav-tab" data-subtab="plugin-settings-multi-user"><?php esc_html_e( 'Multi-User Mode', 'searchus' ); ?></a>
					<a href="#" class="nav-tab" data-subtab="plugin-settings-cache"><?php esc_html_e( 'Search Cache', 'searchus' ); ?></a>
					<a href="#" class="nav-tab" data-subtab="plugin-settings-reset"><?php esc_html_e( 'Settings', 'searchus' ); ?></a>
					<a href="#" class="nav-tab" data-subtab="plugin-settings-faq"><?php esc_html_e( 'FAQs', 'searchus' ); ?></a>
					<?php do_action( 'fw_si_render_tools_tab_nav' ); ?>
				  </h3>
				  <!-- Child: Manage Subscription -->
				  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="plugin-settings-subscription" style="display:block;">
					  <table class="form-table" role="presentation">
						<tr>
						  <th scope="row">
							<label><?php esc_html_e( 'Manage Subscription', 'searchus' ); ?></label>
						  </th>
						  <td>
							<p style="margin:0 0 0.75rem;">
							  <a href="<?php echo esc_url( $fw_si_manage_subscription_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Manage Subscription', 'searchus' ); ?></a>
							</p>
							<p class="description" style="margin:0 0 1.25rem;">
							  <?php esc_html_e( 'Opens your SearchUs account. Sign in there to manage your plan, billing, etc.', 'searchus' ); ?>
							</p>
							<?php
							$plan_name_ps = function_exists( 'fw_si_get_license_plan_name' ) ? fw_si_get_license_plan_name() : '';
							if ( $plan_name_ps !== '' ) {
							  echo '<p class="description" style="margin:0 0 0.75rem;">' . esc_html( sprintf(
							    /* translators: %s: Current license plan name. */
							    __( 'Current plan: %s', 'searchus' ),
							    $plan_name_ps
							  ) ) . '</p>';
							}
							$current_env_ps = get_option( 'fw_si_site_env_type', '' );
							if ( $current_env_ps === 'testing' ) { $current_env_ps = 'dev'; }
							$_fw_locked_env_types = array();
							if ( function_exists( 'fw_si_fetch_usage_from_api' ) ) {
								$usage_env = fw_si_fetch_usage_from_api();
								if ( is_array( $usage_env ) ) {
									if ( $current_env_ps === '' && isset( $usage_env['domain_type'] ) ) {
										$current_env_ps = strtolower( trim( (string) $usage_env['domain_type'] ) );
										if ( $current_env_ps === 'testing' ) { $current_env_ps = 'dev'; }
									}
									if ( ! empty( $usage_env['locked_env_types'] ) && is_array( $usage_env['locked_env_types'] ) ) {
										$_fw_locked_env_types = array_map( 'strtolower', $usage_env['locked_env_types'] );
									}
								}
							}
							if ( $current_env_ps === '' ) { $current_env_ps = 'primary'; }
							$_fw_lock_char = "\xF0\x9F\x94\x92 ";
							?>
							<div style="margin:0 0 1rem;">
								<label for="fw-si-env-type-select" style="font-weight:600;display:block;margin-bottom:0.25em;"><?php esc_html_e( 'Environment type', 'searchus' ); ?></label>
								<select id="fw-si-env-type-select" style="min-width:160px;">
									<option value="primary" <?php selected( $current_env_ps, 'primary' ); ?>><?php echo ( in_array( 'primary', $_fw_locked_env_types, true ) ? esc_html( $_fw_lock_char ) : '' ); ?><?php esc_html_e( 'Production', 'searchus' ); ?></option>
									<option value="stage" <?php selected( $current_env_ps, 'stage' ); ?>><?php echo ( in_array( 'stage', $_fw_locked_env_types, true ) ? esc_html( $_fw_lock_char ) : '' ); ?><?php esc_html_e( 'Staging', 'searchus' ); ?></option>
									<option value="dev" <?php selected( $current_env_ps, 'dev' ); ?>><?php esc_html_e( 'Dev / Local', 'searchus' ); ?></option>
								</select>
								<button type="button" id="fw-si-env-type-save" class="button button-secondary" style="margin-left:4px;"><?php esc_html_e( 'Save', 'searchus' ); ?></button>
								<span id="fw-si-env-type-msg" style="margin-left:8px;" aria-live="polite"></span>
								<p class="description" style="margin:0.35em 0 0;"><?php esc_html_e( 'Changing to Production triggers demotion of the current production domain. Staging and Dev query limits are set on the SearchUs service for that environment.', 'searchus' ); ?></p>
							</div>
							<?php
							// ST013 dual-URL: silent defaults; show resolved hosts for diagnostics only.
							$_fw_query_base  = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
							$_fw_worker_base = function_exists( 'fw_si_get_worker_base_url' ) ? fw_si_get_worker_base_url() : '';
							if ( $_fw_query_base !== '' || $_fw_worker_base !== '' ) :
								?>
							<p class="description" style="margin:0 0 1rem;">
								<?php
								if ( $_fw_query_base !== '' ) {
									echo esc_html(
										sprintf(
											/* translators: %s: Query API base URL (e.g. https://query.searchus.io). */
											__( 'Search / config API: %s', 'searchus' ),
											$_fw_query_base
										)
									);
								}
								if ( $_fw_query_base !== '' && $_fw_worker_base !== '' ) {
									echo '<br>';
								}
								if ( $_fw_worker_base !== '' ) {
									echo esc_html(
										sprintf(
											/* translators: %s: Index/worker API base URL (e.g. https://index.searchus.io). */
											__( 'Index / reindex API: %s', 'searchus' ),
											$_fw_worker_base
										)
									);
								}
								?>
							</p>
							<?php endif; ?>
							<?php wp_nonce_field( 'fw_si_change_env_type', 'fw_si_change_env_nonce' ); ?>
							<?php ob_start(); ?>
							(function(){
								var btn = document.getElementById('fw-si-env-type-save');
								var sel = document.getElementById('fw-si-env-type-select');
								var msg = document.getElementById('fw-si-env-type-msg');
								if (!btn || !sel) return;
								var lockedEnvTypes = <?php echo wp_json_encode( $_fw_locked_env_types ); ?>;
								var lockedLabels = { 'primary': <?php echo wp_json_encode( __( 'Production', 'searchus' ) ); ?>, 'stage': <?php echo wp_json_encode( __( 'Staging', 'searchus' ) ); ?> };
								<?php
								/* translators: 1: Environment label (e.g. Production), 2: Same label for the phrase about switching. */
								$fw_si_locked_env_alert = __( 'The %1$s environment is locked to another domain on this license. Unlock it in the SearchUs dashboard before switching to %2$s.', 'searchus' );
								?>
								var lockedAlertTpl = <?php echo wp_json_encode( $fw_si_locked_env_alert ); ?>;
								btn.addEventListener('click', function(){
									var chosen = sel.value;
									if (lockedEnvTypes && lockedEnvTypes.indexOf(chosen) !== -1) {
										var label = lockedLabels[chosen] || chosen;
										alert(lockedAlertTpl.replace('%1$s', label).replace('%2$s', label));
										return;
									}
									btn.disabled = true;
									msg.textContent = '<?php echo esc_js( __( 'Saving...', 'searchus' ) ); ?>';
									msg.style.color = '';
									var data = new FormData();
									data.append('action', 'fw_si_change_env_type');
									data.append('nonce', document.querySelector('input[name="fw_si_change_env_nonce"]').value);
									data.append('env_type', sel.value);
									fetch('<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', credentials: 'same-origin', body: data })
										.then(function(r){ return r.json(); })
										.then(function(res){
											btn.disabled = false;
											if (res.success) {
												msg.style.color = '#00a32a';
												msg.textContent = '<?php echo esc_js( __( 'Saved. Reloading...', 'searchus' ) ); ?>';
												setTimeout(function(){ location.reload(); }, 1000);
											} else {
												msg.style.color = '#dc3232';
												msg.textContent = (res.data && res.data.message) ? res.data.message : '<?php echo esc_js( __( 'Failed to update.', 'searchus' ) ); ?>';
											}
										})
										.catch(function(){
											btn.disabled = false;
											msg.style.color = '#dc3232';
											msg.textContent = '<?php echo esc_js( __( 'Network error.', 'searchus' ) ); ?>';
										});
								});
							})();
							<?php
							if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
								fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
							} else {
								ob_end_clean();
							}
							$dl_env = strtolower( trim( (string) get_option( 'fw_si_site_env_type', '' ) ) );
							$dl_can_lock = in_array( $dl_env, array( 'primary', 'stage' ), true );
							$dl_is_locked = get_option( 'fw_si_domain_locked', '0' ) === '1';
							$dl_show_controls = $dl_can_lock || $dl_is_locked;
							?>
							<div style="margin:1rem 0 1rem;padding:0.75em 1em;border:1px solid <?php echo $dl_is_locked ? '#00a32a' : '#ddd'; ?>;border-radius:4px;background:<?php echo $dl_is_locked ? '#f0fdf4' : '#fafafa'; ?>;">
								<label style="font-weight:600;display:block;margin-bottom:0.35em;">
									<?php if ( $dl_is_locked ) : ?>
										<span style="color:#00a32a;">&#x1f512;</span>
									<?php else : ?>
										<span style="color:#999;">&#x1f513;</span>
									<?php endif; ?>
									<?php esc_html_e( 'Domain Lock', 'searchus' ); ?>
									<?php if ( $dl_is_locked ) : ?>
										<span style="display:inline-block;background:#00a32a;color:#fff;font-size:11px;padding:1px 6px;border-radius:3px;margin-left:6px;font-weight:500;"><?php esc_html_e( 'Locked', 'searchus' ); ?></span>
									<?php endif; ?>
								</label>
								<?php if ( $dl_show_controls ) : ?>
									<p style="margin:0 0 0.5em;font-size:13px;">
										<?php if ( $dl_is_locked && ! $dl_can_lock ) : ?>
											<?php esc_html_e( 'This domain is locked but its environment type (Dev/Local) does not support locking. Unlock it to resolve this.', 'searchus' ); ?>
										<?php elseif ( $dl_is_locked ) : ?>
											<?php esc_html_e( 'This domain is locked. Cloning the database to a different domain will not be able to activate or use this license slot.', 'searchus' ); ?>
										<?php else : ?>
											<?php esc_html_e( 'Lock this domain to prevent clones from silently consuming your license slots. Recommended for production and staging environments.', 'searchus' ); ?>
										<?php endif; ?>
									</p>
									<button type="button" id="fw-si-domain-lock-btn" class="button <?php echo $dl_is_locked ? 'button-secondary' : 'button-primary'; ?>" style="margin-right:0.5em;">
										<?php echo $dl_is_locked ? esc_html__( 'Unlock Domain', 'searchus' ) : esc_html__( 'Lock Domain', 'searchus' ); ?>
									</button>
									<span id="fw-si-domain-lock-msg" style="font-size:13px;"></span>
									<?php wp_nonce_field( 'fw_si_toggle_domain_lock', 'fw_si_domain_lock_nonce' ); ?>
									<?php ob_start(); ?>
									(function(){
										var btn = document.getElementById('fw-si-domain-lock-btn');
										var msg = document.getElementById('fw-si-domain-lock-msg');
										if (!btn) return;
										var isLocked = <?php echo $dl_is_locked ? 'true' : 'false'; ?>;
										btn.addEventListener('click', function(){
											var confirmMsg = isLocked
												? <?php echo wp_json_encode( __( 'Unlock this domain? New domains will be allowed to activate on this license.', 'searchus' ) ); ?>
												: <?php echo wp_json_encode( __( 'Lock this domain? This prevents clones from using your license slots.', 'searchus' ) ); ?>;
											if (!confirm(confirmMsg)) return;
											btn.disabled = true;
											msg.textContent = <?php echo wp_json_encode( __( 'Saving...', 'searchus' ) ); ?>;
											msg.style.color = '';
											var data = new FormData();
											data.append('action', 'fw_si_toggle_domain_lock');
											data.append('nonce', document.querySelector('input[name="fw_si_domain_lock_nonce"]').value);
											data.append('locked', isLocked ? '0' : '1');
											fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: data })
												.then(function(r){ return r.json(); })
												.then(function(res){
													btn.disabled = false;
													if (res.success) {
														msg.style.color = '#00a32a';
														msg.textContent = <?php echo wp_json_encode( __( 'Saved. Reloading...', 'searchus' ) ); ?>;
														setTimeout(function(){ location.reload(); }, 1000);
													} else {
														msg.style.color = '#dc3232';
														msg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Failed to update.', 'searchus' ) ); ?>;
													}
												})
												.catch(function(){
													btn.disabled = false;
													msg.style.color = '#dc3232';
													msg.textContent = <?php echo wp_json_encode( __( 'Network error.', 'searchus' ) ); ?>;
												});
										});
									})();
									<?php
									if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
										fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
									} else {
										ob_end_clean();
									}
									?>
								<?php else : ?>
									<p style="margin:0;font-size:13px;color:#666;">
										<?php esc_html_e( 'Domain locking is available for Production and Staging environments only. Dev/Local domains cannot be locked because their hostnames are not stable.', 'searchus' ); ?>
									</p>
								<?php endif; ?>
							</div>
							<button type="submit" form="fw-si-deactivate-license-form" class="button button-secondary" onclick="return confirm(<?php echo wp_json_encode( __( 'Deactivate this license? You will need to enter an API key again to use search.', 'searchus' ) ); ?>);"><?php esc_html_e( 'Deactivate License', 'searchus' ); ?></button>
							<p class="description" style="margin:0.5rem 0 0;"><?php esc_html_e( 'Click to remove license from this domain and/or click to use a different key, then paste and activate your new key on the screen that appears.', 'searchus' ); ?></p>
						  </td>
						</tr>
					  </table>
				  </div>

				  <!-- Child: Multi-User Mode -->
				  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="plugin-settings-multi-user" style="display:none;">
					<table class="form-table" role="presentation">
					  <tr>
						<th scope="row">
						  <label for="fw_si_multi_user_mode"><?php esc_html_e( 'Multi-User Mode', 'searchus' ); ?></label>
						</th>
						<td>
							<label for="fw_si_multi_user_mode">
							  <input
								type="checkbox"
								id="fw_si_multi_user_mode"
								value="1"
								<?php checked( function_exists( 'fw_si_is_multi_user_mode_enabled' ) && fw_si_is_multi_user_mode_enabled() ); ?>
							  />
							  <?php esc_html_e( 'Enable multi-user collaboration features', 'searchus' ); ?>
							</label>
							<p class="description">
							  <strong><?php esc_html_e( 'What this enables:', 'searchus' ); ?></strong><br>
							</p>
							<ul style="list-style:disc;margin:0 0 0 20px;padding-left:16px;">
							  <li><?php esc_html_e( 'Detects when another admin takes over editing', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Syncs lock status across your browser tabs', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Shows who\'s currently editing and when their session expires', 'searchus' ); ?></li>
							</ul>
							<p class="description">
							  <br>
							  <strong><?php esc_html_e( 'When to enable:', 'searchus' ); ?></strong><br>
							  <?php esc_html_e( 'Turn this ON if multiple team members edit settings simultaneously.', 'searchus' ); ?><br>
							  <?php esc_html_e( 'Leave OFF for solo admin use to reduce server load (~80% fewer requests).', 'searchus' ); ?>
							</p>
						  </td>
					  </tr>
					</table>
				  </div>

				  <!-- Child: Search Cache -->
				  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="plugin-settings-cache" style="display:none;">
					<table class="form-table" role="presentation">
					  <tr>
						<th scope="row">
						  <label><?php esc_html_e( 'Clear Cache', 'searchus' ); ?></label>
						</th>
						<td>
						  <p style="margin:0 0 0.25rem;">
							<button type="button" id="fw-si-clear-search-cache" class="button button-secondary"><?php esc_html_e( 'Clear Cache', 'searchus' ); ?></button>
						  </p>
						  <p class="description" style="margin:0.5rem 0 0;">
							<?php esc_html_e( 'Clears cached search results so the next search fetches fresh results. Use after bulk content changes if results seem stale. Your host\'s "Clear cache" may also clear this.', 'searchus' ); ?>
						  </p>
						</td>
					  </tr>
					  <tr>
						<th scope="row">
						  <label><?php esc_html_e( 'Pre-Cache', 'searchus' ); ?></label>
						</th>
						<td>
						  <p style="margin:0 0 0.25rem;">
							<button type="button" id="fw-si-run-precache" class="button button-secondary"><?php esc_html_e( 'Pre-Cache', 'searchus' ); ?></button>
						  </p>
						  <p class="description" style="margin:0.5rem 0 0;">
							<?php esc_html_e( 'Warms the query cache with the top 20 tokens (from the API index) and top 20 queries by count from the log (excluding duplicates). Runs automatically after reindex (server + admin), even if settings are locked.', 'searchus' ); ?>
						  </p>
						</td>
					  </tr>
					</table>
					<?php
					// Query cache snapshot for analysis (e.g. why a draft still appears in search).
					$fw_si_cache_map = defined( 'FW_SI_OPTION_QUERY_CACHE_MAP' ) ? get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] ) : [];
					$fw_si_key_to_docs = function_exists( 'fw_si_query_cache_key_to_docs' ) ? fw_si_query_cache_key_to_docs() : [];
					$fw_si_cache_map = is_array( $fw_si_cache_map ) ? $fw_si_cache_map : [];
					$fw_si_key_to_docs = is_array( $fw_si_key_to_docs ) ? $fw_si_key_to_docs : [];
					?>
					<h4 style="margin:1.5rem 0 0.5rem;"><?php esc_html_e( 'Query Cache', 'searchus' ); ?></h4>
					<p class="description" style="margin:0 0 0.5rem;"><?php esc_html_e( 'Shows which queries are cached and which document IDs each result contains. If a draft still appears, find its post ID here and confirm it was invalidated.', 'searchus' ); ?></p>
				<table class="widefat striped">
				  <thead>
					<tr>
					  <th><?php esc_html_e( 'Query', 'searchus' ); ?></th>
					  <th><?php esc_html_e( 'Doc IDs in Result', 'searchus' ); ?></th>
					  <th><?php esc_html_e( 'Transient Exists', 'searchus' ); ?></th>
					</tr>
				  </thead>
				  <tbody>
					<?php
					$fw_si_doc_ids_collapse_threshold = 8;
					if ( empty( $fw_si_cache_map ) ) {
						echo '<tr><td colspan="3">' . esc_html__( 'No cached queries.', 'searchus' ) . '</td></tr>';
					} else {
						foreach ( $fw_si_cache_map as $cache_key => $query ) {
							$doc_ids = isset( $fw_si_key_to_docs[ $cache_key ] ) && is_array( $fw_si_key_to_docs[ $cache_key ] ) ? $fw_si_key_to_docs[ $cache_key ] : [];
							$transient_val = get_transient( $cache_key );
							$exists = $transient_val !== false;
							$full_list = implode( ', ', $doc_ids );
							$show_toggle = count( $doc_ids ) > $fw_si_doc_ids_collapse_threshold;
							$preview_list = $show_toggle
								? implode( ', ', array_slice( $doc_ids, 0, $fw_si_doc_ids_collapse_threshold ) ) . ' … (' . ( count( $doc_ids ) - $fw_si_doc_ids_collapse_threshold ) . ' more)'
								: $full_list;
							echo '<tr>';
							echo '<td>';
							echo esc_html( $query );
							echo '<br><button type="button" class="button button-small fw-si-delete-single-cache" data-cache-key="' . esc_attr( $cache_key ) . '" style="margin-top:4px;color:#a00;">' . esc_html__( 'Delete', 'searchus' ) . '</button>';
							echo '</td>';
							echo '<td class="fw-si-doc-ids-cell">';
							echo '<span class="fw-si-doc-ids-preview">' . esc_html( $preview_list ) . '</span>';
							if ( $show_toggle ) {
								echo '<span class="fw-si-doc-ids-full" style="display:none;" aria-hidden="true">' . esc_html( $full_list ) . '</span>';
								echo ' <button type="button" class="button button-small fw-si-doc-ids-toggle" aria-expanded="false">' . esc_html__( 'Expand', 'searchus' ) . '</button>';
							}
							echo '</td>';
							echo '<td>' . ( $exists ? esc_html__( 'Yes', 'searchus' ) : esc_html__( 'No', 'searchus' ) ) . '</td>';
							echo '</tr>';
						}
					}
					?>
				  </tbody>
				</table>
				  </div>

				  <!-- Child: Settings (reset + sync configuration) -->
				  <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="plugin-settings-reset" style="display:none;">
					<table class="form-table" role="presentation">
					  <tr>
						<th scope="row">
						  <label><?php esc_html_e( 'Reset All Settings', 'searchus' ); ?></label>
						</th>
						<td>
							<button type="button" id="fw-si-reset-all-settings" class="button button-secondary">
							  <?php esc_html_e( 'Reset to Defaults', 'searchus' ); ?>
							</button>
							
							<p class="description">
							  <strong><?php esc_html_e( 'What this does:', 'searchus' ); ?></strong><br>
							  <?php esc_html_e( 'Restores all SearchUs AI – Site Search for WordPress and WooCommerce settings to their factory defaults.', 'searchus' ); ?><br>
							  <?php esc_html_e( 'This includes ranking weights, multipliers, crawl settings, SERP options, and all other configuration.', 'searchus' ); ?><br>
							  <br>
							  <strong><?php esc_html_e( 'What it does NOT affect:', 'searchus' ); ?></strong><br>
							</p>
							<ul style="list-style:disc;margin:0 0 0 20px;padding-left:16px;">
							  <li><?php esc_html_e( 'Your search index (content remains indexed)', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'The Search page created by the plugin', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Any crawl queue items', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Synonyms (Intent tab)', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Inclusions and Exclusions (Crawl tab)', 'searchus' ); ?></li>
							  <li><?php esc_html_e( 'Reordering & injections (Results → Reordering / Injections)', 'searchus' ); ?></li>
							</ul>
							<p class="description">
							  <em style="color:#d63638;"><?php esc_html_e( 'This action cannot be undone. You will be asked to confirm before proceeding.', 'searchus' ); ?></em>
							</p>
						  </td>
						</tr>
					  <tr>
						<th scope="row">
						  <label><?php esc_html_e( 'Upload Settings Configuration', 'searchus' ); ?></label>
						</th>
						<td>
							<input type="hidden" id="fw-si-plugin-setup-nonce" value="<?php echo esc_attr( wp_create_nonce( 'fw_si_plugin_setup' ) ); ?>" />
							<p class="description" style="margin:0 0 0.75rem;">
								<?php esc_html_e( 'Sends a snapshot of allowlisted settings from this WordPress site to the SearchUs API (backup and cross-environment restore). After you change options elsewhere in this admin and use Save, click Upload again if you want that backup to match the site — Download does not upload your current settings.', 'searchus' ); ?>
							</p>
							<p style="margin:0;">
								<button type="button" id="fw-si-upload-settings-config" class="button button-secondary" <?php echo $fw_si_sync_cfg_ready ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Upload Settings Configuration', 'searchus' ); ?></button>
								<span id="fw-si-upload-settings-config-msg" style="margin-left:8px;" aria-live="polite"></span>
							</p>
							<?php if ( ! $fw_si_sync_cfg_ready ) : ?>
								<p class="description" style="margin:0.35rem 0 0;"><?php esc_html_e( 'Activate your license and ensure API signing is active to enable upload and download.', 'searchus' ); ?></p>
							<?php endif; ?>
						</td>
					  </tr>
					  <tr>
						<th scope="row">
						  <label for="fw-si-plugin-setup-source-select"><?php esc_html_e( 'Download Settings Configuration', 'searchus' ); ?></label>
						</th>
						<td>
							<p class="description" style="margin:0 0 0.75rem;">
								<?php esc_html_e( 'Fetches a saved snapshot from the API and merges it into this site (restore). It does not read your screen and push to the server — use Upload above to refresh the API backup after local saves. This site’s own backup appears first when available (e.g. after reinstall on the same domain). Other slots show as Production, Staging, or Dev 1, Dev 2, etc. When the source is another domain, site-specific values (this site’s ID, API URL, environment type, domain lock, sitemap URL, and a few other install-specific options) are not overwritten here.', 'searchus' ); ?>
							</p>
							<p class="description" style="margin:0 0 0.75rem;">
								<?php esc_html_e( 'The count after upload on the source is the size of the snapshot. The count after download here is how many options were actually merged; it is usually lower because site-specific keys in the snapshot are skipped.', 'searchus' ); ?>
							</p>
							<p style="margin:0 0 0.5rem;">
								<label for="fw-si-plugin-setup-source-select" class="screen-reader-text"><?php esc_html_e( 'Source environment', 'searchus' ); ?></label>
								<select id="fw-si-plugin-setup-source-select" style="min-width:min(100%, 28rem);max-width:100%;" <?php echo $fw_si_sync_cfg_ready ? '' : ' disabled="disabled"'; ?>>
									<option value=""><?php esc_html_e( '— Select Environment —', 'searchus' ); ?></option>
								</select>
							</p>
							<p id="fw-si-plugin-setup-sources-status" class="description" style="margin:0.25rem 0 0;min-height:1.2em;" aria-live="polite"></p>
							<p style="margin:0;">
								<button type="button" id="fw-si-download-settings-config" class="button button-secondary" <?php echo $fw_si_sync_cfg_ready ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Download Settings Configuration', 'searchus' ); ?></button>
								<span id="fw-si-download-settings-config-msg" style="margin-left:8px;" aria-live="polite"></span>
							</p>
							<?php ob_start(); ?>
							(function(){
								var tabBar = document.getElementById('plugin-settings-subtabs');
								var sourcesLoadInFlight = false;
								var fwSiPluginSetupSourcesListLoaded = false;
								var confirmDlPeer = <?php echo wp_json_encode( __( 'Replace allowlisted settings on this site with the configuration from the selected environment? When the source is another domain, this site keeps its own site ID, API URL, environment type, domain lock, sitemap URL, and other install-specific options.', 'searchus' ) ); ?>;
								var confirmDlSelf = <?php echo wp_json_encode( __( 'Restore all allowlisted settings from this site’s saved backup on the server? Values in the snapshot (including site ID, API URL, and sitemap URL) will overwrite the matching options here.', 'searchus' ) ); ?>;
								function getNonceEl() { return document.getElementById('fw-si-plugin-setup-nonce'); }
								function getSourcesStatusEl() { return document.getElementById('fw-si-plugin-setup-sources-status'); }
								function loadPluginSetupSources(forceReload) {
									forceReload = !!forceReload;
									if (sourcesLoadInFlight) { return; }
									if (!forceReload && fwSiPluginSetupSourcesListLoaded) { return; }
									var sel = document.getElementById('fw-si-plugin-setup-source-select');
									var nonceEl = getNonceEl();
									var stEl = getSourcesStatusEl();
									if (!sel || sel.disabled || !nonceEl) { return; }
									var prevVal = (sel.value || '').trim();
									sourcesLoadInFlight = true;
									if (stEl) {
										stEl.textContent = <?php echo wp_json_encode( __( 'Loading environments…', 'searchus' ) ); ?>;
										stEl.style.color = '';
									}
									var fd = new FormData();
									fd.append('action', 'fw_si_plugin_setup_list_sources');
									fd.append('nonce', nonceEl.value);
									fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: fd })
										.then(function(r){ return r.json(); })
										.then(function(res){
											sourcesLoadInFlight = false;
											if (!res.success) {
												if (stEl) {
													stEl.style.color = '#dc3232';
													stEl.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Could not load environments.', 'searchus' ) ); ?>;
												}
												return;
											}
											if (stEl) { stEl.textContent = ''; }
											while (sel.firstChild) { sel.removeChild(sel.firstChild); }
											var opt0 = document.createElement('option');
											opt0.value = '';
											opt0.textContent = <?php echo wp_json_encode( __( '— Select Environment —', 'searchus' ) ); ?>;
											sel.appendChild(opt0);
											if (res.data && res.data.sources && res.data.sources.length) {
												for (var i = 0; i < res.data.sources.length; i++) {
													var s = res.data.sources[i];
													if (!s || !s.site_id) { continue; }
													var o = document.createElement('option');
													o.value = s.site_id;
													o.textContent = s.display_label ? s.display_label : s.site_id;
													if (s.is_same_site) {
														o.setAttribute('data-fw-si-self', '1');
													}
													sel.appendChild(o);
												}
											} else if (stEl) {
												stEl.style.color = '#646970';
												stEl.textContent = <?php echo wp_json_encode( __( 'No saved snapshots on the API for this license yet, or another environment uses a different API URL. Upload above (or from another site on the same license), then leave this tab and open Settings again to reload the list.', 'searchus' ) ); ?>;
											}
											fwSiPluginSetupSourcesListLoaded = true;
											if (prevVal) {
												var found = false;
												for (var pv = 0; pv < sel.options.length; pv++) {
													if (sel.options[pv].value === prevVal) {
														sel.selectedIndex = pv;
														found = true;
														break;
													}
												}
												if (!found) {
													sel.selectedIndex = 0;
												}
											}
										})
										.catch(function(){
											sourcesLoadInFlight = false;
											if (stEl) {
												stEl.style.color = '#dc3232';
												stEl.textContent = <?php echo wp_json_encode( __( 'Network error while loading environments.', 'searchus' ) ); ?>;
											}
										});
								}
								window.fwSiLoadPluginSetupSources = function (optForce) {
									loadPluginSetupSources(!!optForce);
								};
								if (tabBar) {
									tabBar.addEventListener('click', function(ev){
										var a = ev.target && ev.target.closest ? ev.target.closest('a[data-subtab="plugin-settings-reset"]') : null;
										if (a) { window.setTimeout(function () { loadPluginSetupSources(true); }, 0); }
									});
								}
								var setupSelEarly = document.getElementById('fw-si-plugin-setup-source-select');
								if (setupSelEarly && !setupSelEarly.disabled) {
									setupSelEarly.addEventListener('focus', function () { loadPluginSetupSources(false); });
								}
								var upBtn = document.getElementById('fw-si-upload-settings-config');
								var upMsg = document.getElementById('fw-si-upload-settings-config-msg');
								var nEl = getNonceEl();
								if (upBtn && !upBtn.disabled && nEl) {
									upBtn.addEventListener('click', function(){
										upBtn.disabled = true;
										upMsg.textContent = <?php echo wp_json_encode( __( 'Uploading…', 'searchus' ) ); ?>;
										upMsg.style.color = '';
										var data = new FormData();
										data.append('action', 'fw_si_sync_settings_configuration');
										data.append('nonce', nEl.value);
										fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: data })
											.then(function(r){ return r.json(); })
											.then(function(res){
												upBtn.disabled = false;
												if (res.success) {
													upMsg.style.color = '#00a32a';
													upMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Uploaded.', 'searchus' ) ); ?>;
													if (typeof window.fwSiLoadPluginSetupSources === 'function') {
														window.fwSiLoadPluginSetupSources(true);
													}
												} else {
													upMsg.style.color = '#dc3232';
													upMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Upload failed.', 'searchus' ) ); ?>;
												}
											})
											.catch(function(){
												upBtn.disabled = false;
												upMsg.style.color = '#dc3232';
												upMsg.textContent = <?php echo wp_json_encode( __( 'Network error.', 'searchus' ) ); ?>;
											});
									});
								}
								var dlBtn = document.getElementById('fw-si-download-settings-config');
								var dlMsg = document.getElementById('fw-si-download-settings-config-msg');
								var dlSel = document.getElementById('fw-si-plugin-setup-source-select');
								if (dlBtn && !dlBtn.disabled && nEl && dlSel) {
									dlBtn.addEventListener('click', function(){
										var sid = (dlSel.value || '').trim();
										if (!sid) {
											dlMsg.style.color = '#dc3232';
											dlMsg.textContent = <?php echo wp_json_encode( __( 'Select an environment first.', 'searchus' ) ); ?>;
											return;
										}
										var dlOpt = dlSel.options[dlSel.selectedIndex];
										var dlIsSelf = dlOpt && dlOpt.getAttribute('data-fw-si-self') === '1';
										if (!window.confirm(dlIsSelf ? confirmDlSelf : confirmDlPeer)) {
											return;
										}
										dlBtn.disabled = true;
										dlMsg.textContent = <?php echo wp_json_encode( __( 'Downloading…', 'searchus' ) ); ?>;
										dlMsg.style.color = '';
										var d2 = new FormData();
										d2.append('action', 'fw_si_plugin_setup_download');
										d2.append('nonce', nEl.value);
										d2.append('source_site_id', sid);
										fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: d2 })
											.then(function(r){ return r.json(); })
											.then(function(res){
												dlBtn.disabled = false;
												if (res.success) {
													dlMsg.style.color = '#00a32a';
													dlMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Done.', 'searchus' ) ); ?>;
													if (res.data && res.data.reload_admin) {
														window.setTimeout(function () { window.location.reload(); }, 400);
													}
												} else {
													dlMsg.style.color = '#dc3232';
													dlMsg.textContent = (res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Download failed.', 'searchus' ) ); ?>;
												}
											})
											.catch(function(){
												dlBtn.disabled = false;
												dlMsg.style.color = '#dc3232';
												dlMsg.textContent = <?php echo wp_json_encode( __( 'Network error.', 'searchus' ) ); ?>;
											});
									});
								}
							})();
							<?php
							if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
								fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
							} else {
								ob_end_clean();
							}
							?>
						</td>
					  </tr>
					</table>
				  </div>

				  <?php
				  if ( function_exists( 'fw_si_render_faq_tab_panel' ) ) {
					  fw_si_render_faq_tab_panel();
				  }
				  ?>

				  <?php do_action( 'fw_si_render_tools_tab_panel' ); ?>
				</div>
                  
                <button
                  type="button"
                  class="fw-drawer-close"
                  aria-label="<?php esc_attr_e( 'Close details', 'searchus' ); ?>"
                >
                  <span class="fw-drawer-chevron" aria-hidden="true">
                    <svg
                      viewBox="0 0 20 12"
                      width="20"
                      height="12"
                      fill="none"
                      xmlns="http://www.w3.org/2000/svg"
                    >
                      <polyline
                        points="1,1 10,10 19,1"
                        stroke="currentColor"
                        stroke-width="2.5"
                        stroke-linecap="square"
                        stroke-linejoin="miter"
                        fill="none"
                      />
                    </svg>
                  </span>
                </button>

			  </div>

            </div>
            <!-- /STATE CONTROL DRAWER -->

            <!-- INDEX ENGINE DRAWER -->
            <div id="crawl-drawer" class="fw-control fw-drawer" data-drawer="index-engine">

              <div class="fw-drawer-header">
                
                <?php fw_si_render_index_engine_header(); ?>
                
                  <button
                  type="button"
                  class="fw-drawer-edge"
                  aria-expanded="false"
                  aria-label="<?php esc_attr_e( 'Expand details', 'searchus' ); ?>"
                >
                  <span class="fw-drawer-label"><?php esc_html_e( 'Expand', 'searchus' ); ?></span>
                  <span class="fw-drawer-chevron" aria-hidden="true">
                    <svg viewBox="0 0 20 12" xmlns="http://www.w3.org/2000/svg">
                      <polyline
                        points="1,1 10,10 19,1"
                        stroke="currentColor"
                        stroke-width="2.5"
                        fill="none"
                      />
                    </svg>
                  </span>
                </button>
              </div>

              <div class="fw-drawer-body">

                <div class="fw-drawer-tabs-container">
                <!-- Top-level tabs: Auto-Crawl Logs, All Index Logs -->
                <h3 id="crawl-drawer-tabs" class="nav-tab-wrapper fw-si-subtabs">
                  <a href="#" class="nav-tab nav-tab-active" data-subtab="crawl-log"><?php esc_html_e( 'Auto-Crawl Logs', 'searchus' ); ?></a>
                  <a href="#" class="nav-tab" data-subtab="crawl-all-logs"><?php esc_html_e( 'All Index Logs', 'searchus' ); ?></a>
                </h3>

                <!-- Tab Panel: Auto-Crawl Log (default when Index Engine drawer is open) -->
                <div class="fw-si-subtab-panel" data-subtab="crawl-log" style="display:block;">
                  <div class="fw-drawer-content drawer-sub-tab">

                    <h2><?php esc_html_e( 'Auto-Crawl', 'searchus' ); ?></h2>

                    <?php fw_si_render_index_engine_stats(); ?>

                    <h3 id="crawl-log-subtabs" class="nav-tab-wrapper fw-si-subtabs">
                      <a href="#" class="nav-tab nav-tab-active" data-subtab="crawl-log-list"><?php esc_html_e( 'Auto-Crawl Logs', 'searchus' ); ?></a>
                    </h3>

                    <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="crawl-log-list" style="display:block;">
                      <p class="description">
                        <?php esc_html_e( 'Shows individual posts indexed, reindexed, or removed from the search index (last 10 entries).', 'searchus' ); ?>
                      </p>

                      <?php fw_si_render_recent_index_updates( 'auto-crawl', 10 ); ?>
                    </div>
                  </div>
                </div>

                <!-- Tab Panel: All Index Logs (live refresh via #fw-si-logs-all) -->
                <div class="fw-si-subtab-panel" data-subtab="crawl-all-logs" style="display:none;">
                  <div class="fw-drawer-content drawer-sub-tab">

                    <h2><?php esc_html_e( 'All Logs', 'searchus' ); ?></h2>
                    <p class="description">
                      <?php esc_html_e( 'Complete log history including both auto-crawl and reindex operations (last 100 entries).', 'searchus' ); ?>
                    </p>

                    <h3 id="crawl-all-logs-subtabs" class="nav-tab-wrapper fw-si-subtabs">
                      <a href="#" class="nav-tab nav-tab-active" data-subtab="crawl-all-logs-list"><?php esc_html_e( 'All Index Logs', 'searchus' ); ?></a>
                    </h3>
                    <div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="crawl-all-logs-list" style="display:block;">
                      <div id="fw-si-url-usage-block">
                        <?php fw_si_render_url_usage_block(); ?>
                      </div>
                      <?php fw_si_render_recent_index_updates( 'all', 100 ); ?>
                    </div>
                  </div>
                </div>
                </div>

                    <button
                      type="button"
                      class="fw-drawer-close"
                      aria-label="<?php esc_attr_e( 'Close details', 'searchus' ); ?>"
                    >
                      <span class="fw-drawer-chevron" aria-hidden="true">
                        <svg viewBox="0 0 20 12" xmlns="http://www.w3.org/2000/svg">
                          <polyline
                            points="1,1 10,10 19,1"
                            stroke="currentColor"
                            stroke-width="2.5"
                            fill="none"
                          />
                        </svg>
                      </span>
                    </button>
              </div>

            </div>
            <!-- /INDEX ENGINE DRAWER -->

			<!-- REINDEX DRAWER -->
			<div id="reindex-drawer" class="fw-control fw-drawer" data-drawer="reindex">

			  <!-- Drawer Header (?60px) -->
			  <div class="fw-drawer-header">

              <div class="fw-drawer-main">

                <span id="fw-si-reindex-button-container">
                  <?php fw_si_render_reindex_button(); ?>
                </span>

                <span class="fw-drawer-text">
                  - <?php esc_html_e( 'Rebuilds the search index; results will use the current index until reindex completes.', 'searchus' ); ?>
                </span>

                <div id="fw-si-reindex-blocked-msg" style="flex-shrink:1;font-size:13px;display:none;align-items:center;gap:6px;min-width:0;">
                  <span style="display:flex;flex-direction:column;gap:2px;min-width:0;overflow:hidden;text-overflow:ellipsis;">
                    <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#d63638;font-weight:500;"></span>
                    <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#646970;">- <?php esc_html_e( 'Rebuilds the search index; results will use the current index until reindex completes.', 'searchus' ); ?></span>
                  </span>
                </div>

            </div>

              <button
                  type="button"
                  class="fw-drawer-edge"
                  aria-expanded="false"
                  aria-label="<?php esc_attr_e( 'Expand details', 'searchus' ); ?>"
                >
                  <span class="fw-drawer-label"><?php esc_html_e( 'Expand', 'searchus' ); ?></span>
                  <span class="fw-drawer-chevron" aria-hidden="true">
                    <svg viewBox="0 0 20 12" xmlns="http://www.w3.org/2000/svg">
                      <polyline
                        points="1,1 10,10 19,1"
                        stroke="currentColor"
                        stroke-width="2.5"
                        fill="none"
                      />
                    </svg>
                  </span>
                </button>

            </div>

			  <!-- Drawer Body -->
			  <div class="fw-drawer-body">

				<div class="fw-drawer-tabs-container">
				<!-- Top-level tabs: Reindex Logs, All Index Logs -->
				<h3 id="reindex-drawer-tabs" class="nav-tab-wrapper fw-si-subtabs">
				  <a href="#" class="nav-tab nav-tab-active" data-subtab="reindex-log"><?php esc_html_e( 'Reindex Logs', 'searchus' ); ?></a>
				  <a href="#" class="nav-tab" data-subtab="reindex-all-logs"><?php esc_html_e( 'All Index Logs', 'searchus' ); ?></a>
				</h3>

				<!-- Tab Panel: Reindex Logs -->
				<div class="fw-si-subtab-panel" data-subtab="reindex-log" style="display:block;">
				  <div class="fw-drawer-content drawer-sub-tab">

					<h2><?php esc_html_e( 'Reindex Logs', 'searchus' ); ?></h2>
					<p class="description">
					  <?php esc_html_e( 'Shows full site reindex operations (last 10 entries).', 'searchus' ); ?>
					</p>

					<?php fw_si_render_reindex_limit_status(); ?>

					<h3 id="reindex-log-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active" data-subtab="reindex-log-list"><?php esc_html_e( 'Reindex Logs', 'searchus' ); ?></a>
					</h3>

					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="reindex-log-list" style="display:block;">
					  <?php fw_si_render_recent_index_updates( 'reindex', 10 ); ?>
					</div>

				  </div>
				</div>

				<!-- Tab Panel: All Index Logs (usage + list refresh via fw_si_refresh_all_logs → #fw-si-url-usage-block-reindex + #fw-si-logs-all-reindex) -->
				<div class="fw-si-subtab-panel" data-subtab="reindex-all-logs" style="display:none;">
				  <div class="fw-drawer-content drawer-sub-tab">

					<h2><?php esc_html_e( 'All Logs', 'searchus' ); ?></h2>
					<p class="description">
					  <?php esc_html_e( 'Complete log history including both auto-crawl and reindex operations (last 100 entries).', 'searchus' ); ?>
					</p>

					<h3 id="reindex-all-logs-subtabs" class="nav-tab-wrapper fw-si-subtabs">
					  <a href="#" class="nav-tab nav-tab-active" data-subtab="reindex-all-logs-list"><?php esc_html_e( 'All Index Logs', 'searchus' ); ?></a>
					</h3>
					<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="reindex-all-logs-list" style="display:block;">
					  <div id="fw-si-url-usage-block-reindex">
						<?php fw_si_render_url_usage_block(); ?>
					  </div>
					  <?php fw_si_render_recent_index_updates( 'all', 100, null, 'reindex' ); ?>
					</div>
				  </div>
				</div>
				</div>
                  
                <button
                  type="button"
                  class="fw-drawer-close"
                  aria-label="<?php esc_attr_e( 'Close details', 'searchus' ); ?>"
                >
                  <span class="fw-drawer-chevron" aria-hidden="true">
                    <svg
                      viewBox="0 0 20 12"
                      width="20"
                      height="12"
                      fill="none"
                      xmlns="http://www.w3.org/2000/svg"
                    >
                      <polyline
                        points="1,1 10,10 19,1"
                        stroke="currentColor"
                        stroke-width="2.5"
                        stroke-linecap="square"
                        stroke-linejoin="miter"
                        fill="none"
                      />
                    </svg>
                  </span>
                </button>

			  </div>

			</div>
			<!-- /REINDEX DRAWER -->

		  </div>
		</div>

	<!-- Plugin Footer -->
	<div class="fw-si-plugin-footer" style="text-align:center;padding:0;color:#888;font-size:13px;">
	  Copyright &copy; <span id="fw-si-footer-year"></span>
	  <a href="https://searchus.io/" target="_blank" rel="noopener noreferrer" style="color:#888;text-decoration:underline;">SearchUs</a>
	  by
	  <a href="https://funnelwon.com" target="_blank" rel="noopener noreferrer" style="color:#888;text-decoration:underline;">FunnelWon.com</a> LLC
	</div>
	<?php
	if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
		fw_si_wp_add_inline_script_if_enqueued(
			'fw-si-admin-js',
			'(function(){var el=document.getElementById("fw-si-footer-year");if(el){el.textContent=new Date().getFullYear();}})();'
		);
	}
	?>

	<!-- ===================== -->
	<!-- SAVE BAR (PRIMARY CTA) - Fixed Position -->
	<!-- ===================== -->

	<div class="fw-si-save-bar">
	  <button
	    type="button"
	    class="fw-si-save-toggle"
	    aria-label="<?php esc_attr_e( 'Toggle save button size', 'searchus' ); ?>"
	    title="<?php esc_attr_e( 'Minimize', 'searchus' ); ?>"
	  >
	    <svg class="fw-si-toggle-icon" width="14" height="14" viewBox="0 0 14 14" xmlns="http://www.w3.org/2000/svg">
	      <path class="fw-si-toggle-line-h" d="M2 7 L12 7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
	      <path class="fw-si-toggle-line-v" d="M7 2 L7 12" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="opacity:0;"/>
	    </svg>
	  </button>
	  
	  <button
        type="submit"
        name="submit"
        class="button button-primary fw-si-save-btn"
        <?php disabled( $locked ); ?>
        <?php if ( $locked ) : ?> aria-disabled="true"<?php endif; ?>
        title="<?php esc_attr_e( 'Save Changes', 'searchus' ); ?>"
      >
        <div class="fw-si-save-icon-wrapper" style="display:none;">
          <svg class="fw-si-save-icon" width="32" height="32" viewBox="0 0 597 598" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M576.000000,599.000000   C391.974182,599.000000 207.948334,599.000000 23.461254,598.531372   C23.022579,591.019287 23.045160,583.975769 23.033720,576.966309   C22.999699,577.000305 22.931654,577.068359 23.403730,577.036804   C45.801075,577.005249 67.726349,577.005249 90.140999,577.005249   C90.140999,488.088715 90.140999,399.628113 90.140999,310.928711   C97.776627,310.928711 104.920837,310.928711 112.035034,311.401184   C112.005013,400.123383 112.005013,488.373108 112.005013,576.653015   C236.914291,576.653015 361.402710,576.653015 485.934937,576.653015   C485.934937,487.846954 485.934937,399.387848 486.406616,310.961639   C493.816528,310.994537 500.754730,310.994537 508.175018,310.994537   C508.175018,399.945221 508.175018,488.406097 508.175018,577.068359   C531.134521,577.068359 553.601440,577.068359 576.034302,577.034302   C576.000305,577.000305 575.932251,576.932251 575.963745,577.404175   C575.996765,584.917419 575.998413,591.958679 576.000000,599.000000  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M23.000000,1.000000   C192.358231,1.000000 361.716461,1.000000 531.537354,1.468590   C531.993164,8.984529 531.986328,16.031878 531.517578,23.042591   C509.812531,23.005955 488.569244,23.005955 466.843353,23.005955   C466.843353,81.929100 466.843353,140.386017 466.843353,199.071289   C459.217102,199.071289 452.076050,199.071289 444.964966,198.598816   C444.994995,139.874908 444.994995,81.623482 444.994995,23.344597   C348.084015,23.344597 251.598755,23.344597 155.065079,23.344597   C155.065079,82.149864 155.065079,140.610565 154.593399,199.038361   C147.184357,199.005463 140.247009,199.005463 132.805466,199.005463   C132.805466,140.042496 132.805466,81.566193 132.805466,22.931650   C95.837692,22.931650 59.384674,22.931650 22.965675,22.965673   C22.999699,22.999697 23.067743,23.067743 23.036270,22.595825   C23.003197,15.082606 23.001598,8.041303 23.000000,1.000000  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M1.000000,577.000000   C1.000000,392.640839 1.000000,208.281677 1.468587,23.461254   C8.980697,23.022581 16.024220,23.045162 23.067743,23.067743   C23.067743,23.067743 22.999699,22.999697 22.997223,23.437750   C22.996496,207.108002 22.998362,390.340179 22.997168,573.572388   C22.997162,574.737732 22.954433,575.903015 22.931654,577.068359   C22.931654,577.068359 22.999699,577.000305 22.561760,576.997742   C15.082546,576.996826 8.041273,576.998413 1.000000,577.000000  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M598.000000,67.000000   C598.000000,237.024902 598.000000,407.049805 597.606506,577.537476   C594.848450,577.666809 592.491150,577.128235 590.117737,577.043396   C585.393921,576.874268 580.661255,576.954834 575.932251,576.932251   C575.932251,576.932251 576.000305,577.000305 576.002808,576.562256   C576.003540,408.420502 576.002075,240.716782 575.996643,73.013062   C575.996582,71.015579 575.947144,69.018097 576.394165,67.011032   C583.911743,67.000969 590.955872,67.000488 598.000000,67.000000  z"/>
            <path fill="#FFFFFF" opacity="1.000000" stroke="none" d=" M598.000000,66.531342   C590.955872,67.000488 583.911743,67.000969 576.425903,67.046051   C575.984253,67.090652 576.074219,67.061684 576.039734,66.590302   C576.005249,59.092426 576.005249,52.065941 576.005249,44.925781   C568.158936,44.925781 561.048584,44.925781 553.943909,44.988113   C553.949524,45.050449 554.074219,45.061680 554.039734,44.590294   C554.005249,37.092426 554.005249,30.065941 554.005249,22.925781   C546.158936,22.925781 539.048584,22.925781 531.923828,22.970772   C531.909363,23.015764 531.979431,23.079226 531.979431,23.079226   C531.986328,16.031878 531.993164,8.984529 532.000000,1.468590   C553.926819,1.000000 575.853699,1.000000 598.000000,1.000000   C598.000000,22.687067 598.000000,44.374874 598.000000,66.531342  z"/>
            <path fill="#FFFFFF" opacity="1.000000" stroke="none" d=" M1.000000,577.468750   C8.041273,576.998413 15.082546,576.996826 22.595779,576.963745   C23.045160,583.975769 23.022579,591.019287 23.000000,598.531372   C15.740432,599.000000 8.480864,599.000000 1.000000,599.000000   C1.000000,591.980713 1.000000,584.959167 1.000000,577.468750  z"/>
            <path fill="#FFFFFF" opacity="1.000000" stroke="none" d=" M23.036270,22.595825   C16.024220,23.045162 8.980697,23.022581 1.468587,23.000000   C1.000000,15.740432 1.000000,8.480865 1.000000,1.000000   C8.019269,1.000000 15.040852,1.000000 22.531218,1.000000   C23.001598,8.041303 23.003197,15.082606 23.036270,22.595825  z"/>
            <path fill="#FFFFFF" opacity="1.000000" stroke="none" d=" M575.963745,577.404175   C580.661255,576.954834 585.393921,576.874268 590.117737,577.043396   C592.491150,577.128235 594.848450,577.666809 597.606506,578.000122   C598.000000,584.927917 598.000000,591.855896 598.000000,599.000000   C590.980652,599.000000 583.959106,599.000000 576.468750,599.000000   C575.998413,591.958679 575.996765,584.917419 575.963745,577.404175  z"/>
            <path fill="#F3F3F3" opacity="1.000000" stroke="none" d=" M575.952515,67.055634   C575.947144,69.018097 575.996582,71.015579 575.996643,73.013062   C576.002075,240.716782 576.003540,408.420502 576.036804,576.596313   C553.601440,577.068359 531.134521,577.068359 508.175018,577.068359   C508.175018,488.406097 508.175018,399.945221 508.175018,310.994537   C500.754730,310.994537 493.816528,310.994537 486.439270,310.996277   C486.000183,310.998047 486.066437,311.066437 486.035767,310.594513   C486.005066,303.183563 486.005066,296.244537 486.005066,289.315979   C361.065460,289.315979 236.618164,289.315979 111.933586,289.315979   C111.933586,296.776093 111.933586,303.921265 111.966690,311.032227   C111.999802,310.998016 112.065048,310.928711 112.065048,310.928711   C104.920837,310.928711 97.776627,310.928711 90.140999,310.928711   C90.140999,399.628113 90.140999,488.088715 90.140999,577.005249   C67.726349,577.005249 45.801075,577.005249 23.403730,577.036804   C22.954433,575.903015 22.997162,574.737732 22.997168,573.572388   C22.998362,390.340179 22.996496,207.108002 22.963200,23.403727   C59.384674,22.931650 95.837692,22.931650 132.805466,22.931650   C132.805466,81.566193 132.805466,140.042496 132.805466,199.005463   C140.247009,199.005463 147.184357,199.005463 154.560760,199.003708   C154.999817,199.001953 154.933578,198.933578 154.964233,199.405502   C154.994904,206.815308 154.994904,213.753189 154.994904,220.682404   C251.933578,220.682404 348.383087,220.682404 445.066437,220.682404   C445.066437,213.221741 445.066437,206.077667 445.033325,198.967773   C445.000214,199.001968 444.934967,199.071289 444.934967,199.071289   C452.076050,199.071289 459.217102,199.071289 466.843353,199.071289   C466.843353,140.386017 466.843353,81.929100 466.843353,23.005955   C488.569244,23.005955 509.812531,23.005955 531.517578,23.042591   C531.979431,23.079226 531.909363,23.015764 531.952271,23.443348   C531.995239,30.899542 531.995239,37.928154 531.995239,45.061680   C539.848938,45.061680 546.961609,45.061680 554.074219,45.061680   C554.074219,45.061680 553.949524,45.050449 553.972412,45.460690   C553.995239,52.899544 553.995239,59.928158 553.995239,67.061684   C561.848938,67.061684 568.961609,67.061684 576.074219,67.061684   C576.074219,67.061684 575.984253,67.090652 575.952515,67.055634  z"/>
            <path fill="#F3F3F3" opacity="1.000000" stroke="none" d=" M485.967560,310.963379   C485.934937,399.387848 485.934937,487.846954 485.934937,576.653015   C361.402710,576.653015 236.914291,576.653015 112.005013,576.653015   C112.005013,488.373108 112.005013,400.123383 112.035034,311.401184   C112.065048,310.928711 111.999802,310.998016 112.438698,311.001526   C180.654785,311.003387 248.431976,310.992615 316.209167,311.002808   C372.828247,311.011322 429.447357,311.044281 486.066437,311.066437   C486.066437,311.066437 486.000183,310.998047 485.967560,310.963379  z"/>
            <path fill="#F3F3F3" opacity="1.000000" stroke="none" d=" M155.032440,199.036621   C155.065079,140.610565 155.065079,82.149864 155.065079,23.344597   C251.598755,23.344597 348.084015,23.344597 444.994995,23.344597   C444.994995,81.623482 444.994995,139.874908 444.964966,198.598816   C444.934967,199.071289 445.000214,199.001968 444.561310,198.998444   C347.726135,198.974472 251.329849,198.954025 154.933578,198.933578   C154.933578,198.933578 154.999817,199.001953 155.032440,199.036621  M377.994995,66.126488   C377.994995,59.199043 377.994995,52.271599 377.994995,45.335342   C355.742218,45.335342 333.935791,45.335342 312.065033,45.335342   C312.065033,52.804028 312.065033,59.937672 311.121674,67.005478   C304.192169,67.005478 297.262665,67.005478 290.329529,67.005478   C290.329529,97.260445 290.329529,127.059235 290.329529,156.928711   C297.794128,156.928711 304.929565,156.928711 312.005005,157.873566   C312.005005,164.800995 312.005005,171.728424 312.005005,178.664673   C334.257812,178.664673 356.064209,178.664673 377.934906,178.664673   C377.934906,171.196030 377.934906,164.062393 378.878296,156.994537   C385.807800,156.994537 392.737305,156.994537 399.670502,156.994537   C399.670502,126.739601 399.670502,96.940819 399.670502,67.071335   C392.205902,67.071335 385.070465,67.071335 377.994995,66.126488  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M576.039734,66.590302   C568.961609,67.061684 561.848938,67.061684 553.995239,67.061684   C553.995239,59.928158 553.995239,52.899544 553.966797,45.398354   C561.048584,44.925781 568.158936,44.925781 576.005249,44.925781   C576.005249,52.065941 576.005249,59.092426 576.039734,66.590302  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M554.039734,44.590294   C546.961609,45.061680 539.848938,45.061680 531.995239,45.061680   C531.995239,37.928154 531.995239,30.899542 531.966797,23.398355   C539.048584,22.925781 546.158936,22.925781 554.005249,22.925781   C554.005249,30.065941 554.005249,37.092426 554.039734,44.590294  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M486.035767,310.594513   C429.447357,311.044281 372.828247,311.011322 316.209167,311.002808   C248.431976,310.992615 180.654785,311.003387 112.405594,311.035767   C111.933586,303.921265 111.933586,296.776093 111.933586,289.315979   C236.618164,289.315979 361.065460,289.315979 486.005066,289.315979   C486.005066,296.244537 486.005066,303.183563 486.035767,310.594513  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M154.964233,199.405502   C251.329849,198.954025 347.726135,198.974472 444.594421,198.964233   C445.066437,206.077667 445.066437,213.221741 445.066437,220.682404   C348.383087,220.682404 251.933578,220.682404 154.994904,220.682404   C154.994904,213.753189 154.994904,206.815308 154.964233,199.405502  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M312.065033,156.928711   C304.929565,156.928711 297.794128,156.928711 290.329529,156.928711   C290.329529,127.059235 290.329529,97.260445 290.329529,67.005478   C297.262665,67.005478 304.192169,67.005478 311.560730,67.003731   C311.999786,67.001984 311.933563,66.933586 311.964233,67.405594   C311.974487,97.607201 311.954010,127.336815 311.966675,157.032227   C311.999786,156.998032 312.065033,156.928711 312.065033,156.928711  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M377.934998,67.071335   C385.070465,67.071335 392.205902,67.071335 399.670502,67.071335   C399.670502,96.940819 399.670502,126.739601 399.670502,156.994537   C392.737305,156.994537 385.807800,156.994537 378.439209,156.996307   C378.000153,156.998077 378.066437,157.066422 378.035767,156.594452   C378.025513,126.392853 378.045959,96.663216 378.033325,66.967789   C378.000244,67.001991 377.934998,67.071335 377.934998,67.071335  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M312.032410,67.036652   C312.065033,59.937672 312.065033,52.804028 312.065033,45.335342   C333.935791,45.335342 355.742218,45.335342 377.994995,45.335342   C377.994995,52.271599 377.994995,59.199043 377.964996,66.598907   C377.934998,67.071335 378.000244,67.001991 377.561340,66.998444   C355.392792,66.974457 333.663177,66.954025 311.933563,66.933586   C311.933563,66.933586 311.999786,67.001984 312.032410,67.036652  z"/>
            <path fill="#000000" opacity="1.000000" stroke="none" d=" M377.967529,156.963425   C377.934906,164.062393 377.934906,171.196030 377.934906,178.664673   C356.064209,178.664673 334.257812,178.664673 312.005005,178.664673   C312.005005,171.728424 312.005005,164.800995 312.035034,157.401138   C312.065033,156.928711 311.999786,156.998032 312.438690,157.001556   C334.607208,157.025543 356.336823,157.045990 378.066437,157.066422   C378.066437,157.066422 378.000153,156.998077 377.967529,156.963425  z"/>
            <path fill="#F3F3F3" opacity="1.000000" stroke="none" d=" M378.035767,156.594452   C356.336823,157.045990 334.607208,157.025543 312.405579,157.035767   C311.954010,127.336815 311.974487,97.607201 311.964233,67.405594   C333.663177,66.954025 355.392792,66.974457 377.594421,66.964241   C378.045959,96.663216 378.025513,126.392853 378.035767,156.594452  z"/>
          </svg>
          <span class="fw-si-save-label"><?php esc_html_e( 'SAVE', 'searchus' ); ?></span>
        </div>
        <span class="fw-si-save-text"><?php esc_html_e( 'Save Changes', 'searchus' ); ?></span>
      </button>
	</div>  

    </form>
  </div>
<?php }