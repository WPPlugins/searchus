<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Plugin Name: SearchUs – Site Search for WordPress and WooCommerce
 * Description: Intelligent indexing, intent scoring, and SERP control for WordPress.
 * Version: 3.1.8
 * Author: FunnelWon
 * Author URI: https://searchus.io
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 5.9
 * Requires PHP: 7.4
 * Text Domain: searchus
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/core/php-compat.php';

/**
 * Read the settings SearchUs uses on every request in one query instead of one each (WordPress 6.4+).
 * Names that are not in the database are remembered as missing for the request, so they cost no query either.
 * The list only saves queries; a setting left off it is still read normally.
 */
function fw_si_prime_request_options(): void {
	if ( ! function_exists( 'wp_prime_option_caches' ) ) {
		return;
	}
	wp_prime_option_caches(
		[
			'fw_si_settings_locked',
			'fw_si_crawl_enabled',
			'fw_si_analytics_enabled',
			'fw_si_analytics_db_version',
			'fw_si_exclude_urls_home_default_v1',
			'fw_si_exclude_urls_empty_backfill_v2',
			'fw_si_patch',
			'fw_si_slug_migrated_to_searchus',
			'fw_si_search_page_id',
			'fw_si_search_page_slug',
			'fw_si_activation_verify_created_at',
			'fw_si_domain_proof_token',
			'fw_si_search_embeds',
			'fw_si_enable_media',
			'fw_si_license_key',
			'fw_si_signing_secret',
			'fw_si_reindex_job_id',
			'fw_si_reindex_running',
			'fw_si_search_fallback',
			'fw_si_search_result_source',
			'fw_si_serp_template',
			'fw_si_config',
			'fw_si_stop_words_raw',
			'fw_si_live_vocab_scope_sig',
		]
	);
}
fw_si_prime_request_options();

/**
 * Read the settings a search uses in one query (results page, Smart 404, Predictive Search preview).
 */
function fw_si_prime_search_options(): void {
	static $done = false;
	if ( $done || ! function_exists( 'wp_prime_option_caches' ) ) {
		return;
	}
	$done = true;
	wp_prime_option_caches(
		[
			'fw_si_site_id',
			'fw_si_api_site_binding',
			'fw_si_api_base_url',
			'fw_si_worker_base_url',
			'fw_si_license_plan',
			'fw_si_api_backoff',
			'fw_si_query_cache_refresh',
			'fw_si_query_cache_map',
			'fw_si_query_cache_doc_map',
			'fw_si_query_cache_key_to_docs',
			'fw_si_result_control_pins',
			'fw_si_result_control_inserts',
			'fw_si_hero_image_map',
			'fw_si_smart_404_enabled',
			'fw_si_smart404_analytics_enabled',
			'fw_si_analytics_timezone',
		]
	);
}

/**
 * Text domain: searchus (Domain Path: /languages).
 * Translations are loaded automatically by WordPress 4.6+ when hosted on WordPress.org
 * (and from WP_LANG_DIR/plugins/). Do not call load_plugin_textdomain() — Plugin Check discourages it.
 */
add_filter( 'safe_style_css', function ( $styles ) {
	return array_merge( $styles, [ 'display', 'visibility', 'clip-path', 'transform', 'pointer-events' ] );
} );

if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action( 'admin_notices', function () {
		/* translators: %s: Current PHP version as reported by the server. */
		$requires_php = __( 'requires PHP 7.4 or higher. Your server is running PHP %s.', 'searchus' );
		$php_version_notice = sprintf( $requires_php, PHP_VERSION );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'SearchUs – Site Search for WordPress and WooCommerce', 'searchus' ) . '</strong> ' . esc_html( $php_version_notice ) . '</p></div>';
	} );
	return;
}

/* =========================================================
   PLUGIN ACTIVATION
========================================================= */

register_activation_hook( __FILE__, function () {
  // Settings lock defaults true; pre_update_option would block fw_si_* updates without this flag.
  // That prevented fw_si_first_activated_at (and search page options) from persisting on activate.
  $GLOBALS['fw_si_plugin_activation'] = true;
  try {
    fw_si_run_obsolete_option_cleanup();
    // Clear any existing edit sessions on activation to prevent TTL mismatches
    delete_option( 'fw_si_edit_session' );
    // Main SERP analytics: on by default — seed row if absent (runs after full plugin parse; schema is loaded).
    if ( function_exists( 'fw_si_seed_analytics_enabled_default' ) ) {
      fw_si_seed_analytics_enabled_default();
    } elseif ( get_option( 'fw_si_analytics_enabled', null ) === null ) {
      add_option( 'fw_si_analytics_enabled', '1', '', false );
      wp_cache_delete( 'fw_si_analytics_enabled', 'options' );
    }
    // Flag so next request redirects to our settings page instead of Plugins list
    set_transient( 'fw_si_redirect_after_activate', '1', 60 );
    // serp/search-page.php (loaded later in this file): search page + fw_si_first_activated_at.
    if ( function_exists( 'fw_si_on_plugin_activation' ) ) {
      fw_si_on_plugin_activation();
    }
    // Clear WordPress object cache
    wp_cache_flush();
  } finally {
    unset( $GLOBALS['fw_si_plugin_activation'] );
  }
} );

// After activation, send user to SearchUs settings page instead of Plugins list
add_action( 'admin_init', function () {
  if ( ! current_user_can( 'manage_options' ) ) {
    return;
  }
  if ( get_transient( 'fw_si_redirect_after_activate' ) !== '1' ) {
    return;
  }
  global $pagenow;
  if ( $pagenow !== 'plugins.php' ) {
    return;
  }
  delete_transient( 'fw_si_redirect_after_activate' );
  wp_safe_redirect( admin_url( 'admin.php?page=searchus' ) );
  exit;
}, 1 );

// After a successful upload/update of this plugin, add "Go to SearchUs Settings" link on the success screen.
add_filter( 'update_plugin_complete_actions', function ( $actions, $plugin ) {
  if ( $plugin === plugin_basename( __FILE__ ) ) {
    $actions['fw_si_settings'] = '<a href="' . esc_url( admin_url( 'admin.php?page=searchus' ) ) . '">'
      . esc_html__( 'Go to SearchUs Settings', 'searchus' ) . '</a>';
  }
  return $actions;
}, 10, 2 );

add_filter( 'install_plugin_complete_actions', function ( $actions, $api, $plugin ) {
  if ( $plugin === plugin_basename( __FILE__ ) ) {
    $actions['fw_si_settings'] = '<a href="' . esc_url( admin_url( 'admin.php?page=searchus' ) ) . '">'
      . esc_html__( 'Go to SearchUs Settings', 'searchus' ) . '</a>';
  }
  return $actions;
}, 10, 3 );

// Ensure core scripts (e.g. mediaelement) are registered before other plugins enqueue wp-mediaelement.
// Prevents "dependencies that are not registered: mediaelement" notice when load order would otherwise miss it.
add_action( 'init', function () {
  if ( function_exists( 'wp_scripts' ) ) {
    wp_scripts();
  }
  if ( function_exists( 'wp_script_is' ) && ! wp_script_is( 'mediaelement', 'registered' ) && function_exists( 'includes_url' ) ) {
    wp_register_script(
      'mediaelement',
      includes_url( 'js/mediaelement/mediaelement.min.js' ),
      array(),
      '4.2.17',
      true
    );
  }
}, 0 );

/* =========================================================
   CONSTANTS
========================================================= */

define( 'FW_SI_VERSION', '3.1.8' );
define( 'FW_SI_PATCH', 13 );
define( 'FW_SI_PLUGIN_DIR', __DIR__ );
/** Send cap + this many extra candidates to API; server keeps first cap with tokens (matches FunnelWon API FW_SI_INDEX_OVERSEND default 1000). */
if ( ! defined( 'FW_SI_INDEX_OVERSEND' ) ) {
  define( 'FW_SI_INDEX_OVERSEND', 1000 );
}

// Index and search are 100% API. No stored index; reindex pushes to API. Search results from API only.

/**
 * Task 30 / 4.2: Remove retired options from wp_options (idempotent).
 *
 * Before adding a name: grep the plugin for get_option/register_setting/update_option that still
 * use it — do not delete active keys. Dev snapshot names are safe; they are recreated when needed.
 */
function fw_si_run_obsolete_option_cleanup() {
  $obsolete_options = array(
    'fw_si_safe_mode', // Removed patch 2 — no UI or code path.
    'fw_si_keyword_index', // Local blob removed — index lives on API only.
    'fw_si_search_backend', // Local vs API selector removed (5.5c15); option unused in codebase.
    'fw_si_dev_local_index_snapshot', // Never written in current code; retired dev path.
  );
  foreach ( $obsolete_options as $opt ) {
    delete_option( $opt );
    wp_cache_delete( $opt, 'options' );
  }
}

if ( is_file( FW_SI_PLUGIN_DIR . '/vendor/autoload.php' ) ) {
	require_once FW_SI_PLUGIN_DIR . '/vendor/autoload.php';
}

define( 'FW_SI_OPTION_SITEMAP',                'fw_si_sitemap_url' );
define( 'FW_SI_OPTION_EXCLUDE_URLS',           'fw_si_exclude_urls_raw' );
define( 'FW_SI_OPTION_EXCLUDE_CLASSES',        'fw_si_exclude_classes' );
define( 'FW_SI_OPTION_EXCLUDE_IDS',            'fw_si_exclude_ids' );
define( 'FW_SI_OPTION_STOP_WORDS',             'fw_si_stop_words_raw' );
define( 'FW_SI_OPTION_SHORT_WORDS_KEEP',       'fw_si_short_words_keep_raw' );
define( 'FW_SI_OPTION_SHORT_WORDS_IGNORE',     'fw_si_short_words_ignore_raw' );
define( 'FW_SI_DEFAULT_EXCLUDE_URLS',          '/' );
define( 'FW_SI_DEFAULT_EXCLUDE_CLASSES',       "footer\nheader\nnav\nsite-header\nsite-footer\nnavigation\nrelated\nupsells\nup-sells" );
define( 'FW_SI_DEFAULT_EXCLUDE_IDS',           "footer\nheader\nnav\nsite-header\nsite-footer\nnavigation" );
define( 'FW_SI_DEFAULT_STOP_WORDS',            "the\nand\nwith\nfor\nthat\nthis\nfrom\ninto\nyour\nare\nwas\nwere\nhas\nhave\nhad\nnot\nbut\nyou\nthey\ntheir\nits\nour\nall\ncan\nwill\nimg\nthese\nthose\nthem\nthen\nthan\nthere\nhere\nwhat\nwhich\nwho\nwhom\nwhen\nwhere\nwhy\nhow\nbeen\nbeing\nwould\ncould\nshould\nalso\njust\nvery\na\nan\nof\nto\nin\non\nat\nis\nit\nbe\nby\nor\nas\nif\nso\ndo\nam\nmy\nme\nwe\nhe\ni" );
define( 'FW_SI_OPTION_FIRST_ACTIVATED_AT',     'fw_si_first_activated_at' );
define( 'FW_SI_OPTION_LAST_FULL_REINDEX_AT',   'fw_si_last_full_reindex_at' );
/** Per-WP-install random token; prefixed to X-Site-ID on ambiguous dev hosts (.local, private IP, etc.). */
define( 'FW_SI_OPTION_API_SITE_BINDING', 'fw_si_api_site_binding' );

/* =========================================================
   CORE
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/core/config.php';
require_once FW_SI_PLUGIN_DIR . '/core/vertical-resolver.php';
require_once FW_SI_PLUGIN_DIR . '/core/tier.php';
require_once FW_SI_PLUGIN_DIR . '/core/rate-limits.php';
require_once FW_SI_PLUGIN_DIR . '/core/url-cap.php';
require_once FW_SI_PLUGIN_DIR . '/core/query-limits.php';
require_once FW_SI_PLUGIN_DIR . '/core/text-helpers.php';
require_once FW_SI_PLUGIN_DIR . '/core/path-helpers.php';
require_once FW_SI_PLUGIN_DIR . '/core/request-input.php';
require_once FW_SI_PLUGIN_DIR . '/core/api-config-sync.php';
require_once FW_SI_PLUGIN_DIR . '/core/search-locale.php';
require_once FW_SI_PLUGIN_DIR . '/core/query-cache.php';
require_once FW_SI_PLUGIN_DIR . '/core/query-guard.php';
require_once FW_SI_PLUGIN_DIR . '/core/service-attribution.php';
require_once FW_SI_PLUGIN_DIR . '/core/service-status.php';
require_once FW_SI_PLUGIN_DIR . '/core/license.php';
require_once FW_SI_PLUGIN_DIR . '/core/activation-verify.php';
require_once FW_SI_PLUGIN_DIR . '/core/hmac-auth.php';
require_once FW_SI_PLUGIN_DIR . '/core/remote-setup-sync.php';
require_once FW_SI_PLUGIN_DIR . '/serp/serp-theme.php';

/* =========================================================
   ADMIN (UI + SETTINGS)
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/admin/admin-menu.php';
require_once FW_SI_PLUGIN_DIR . '/admin/settings-renderers.php';
require_once FW_SI_PLUGIN_DIR . '/admin/settings-sanitize.php';
require_once FW_SI_PLUGIN_DIR . '/admin/settings-register.php';
require_once FW_SI_PLUGIN_DIR . '/admin/faq-panel.php';
require_once FW_SI_PLUGIN_DIR . '/admin/settings-page.php';
require_once FW_SI_PLUGIN_DIR . '/admin/ai-assist.php';
require_once FW_SI_PLUGIN_DIR . '/admin/setup-wizard.php';

/* =========================================================
   ANALYTICS (query stats, retention, admin UI)
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/analytics/analytics-schema.php';
require_once FW_SI_PLUGIN_DIR . '/analytics/analytics-record.php';
require_once FW_SI_PLUGIN_DIR . '/analytics/analytics-cron.php';
require_once FW_SI_PLUGIN_DIR . '/analytics/analytics-ui.php';

/* =========================================================
   MAINTENANCE / PATCH DETECTION
========================================================= */

add_action( 'plugins_loaded', function () {

  $stored_patch = (int) get_option( 'fw_si_patch', 0 );

  // 4.2 / 30: On upgrade (stored patch older than current), remove obsolete options once.
  // Skip stored_patch === 0 so brand-new installs do not run extra deletes every request before fw_si_patch is set.
  if ( $stored_patch > 0 && $stored_patch < FW_SI_PATCH ) {
    fw_si_run_obsolete_option_cleanup();
  }

  /**
   * If plugin patch is newer than what we've recorded,
   * flag maintenance but do NOT auto-run anything.
   * User-confirmed cleanup only.
   */
  if (
      $stored_patch !== FW_SI_PATCH &&
      ! get_option( 'fw_si_reindex_required' )
    ) {
      update_option(
        'fw_si_reindex_required',
        [
          'reason' => 'patch_mismatch',
          'from'   => $stored_patch,
          'to'     => FW_SI_PATCH,
          'time'   => time(),
        ],
        false
      );
    }

});

/* =========================================================
   ADMIN ASSETS
========================================================= */

if ( get_option( 'fw_si_settings_locked', null ) === null ) {
  add_option( 'fw_si_settings_locked', true, '', false );
}

/**
 * HARD BLOCK SETTINGS SAVES WHEN LOCKED
 * This prevents updates even if JS/CSS fails
 */
add_filter( 'pre_update_option', function ( $value, $option ) {

  // HARD BYPASS — allow all writes during active reindex
  if ( get_option( 'fw_si_reindex_running', false ) ) {
    return $value;
  }

  // Ship-config download (GET /v1/plugin-setup): applies allowlisted options via AJAX, not the settings form.
  if ( isset( $GLOBALS['fw_si_remote_setup_applying'] ) && $GLOBALS['fw_si_remote_setup_applying'] ) {
    return $value;
  }

  // Plugin activation: must allow fw_si_* writes (lock defaults true before settings form exists).
  if ( ! empty( $GLOBALS['fw_si_plugin_activation'] ) ) {
    return $value;
  }

  // Ignore non-FunnelWon options entirely
  if ( ! str_starts_with( $option, 'fw_si_' ) ) {
    return $value;
  }

  // Always allow the lock toggle itself
  if ( $option === 'fw_si_settings_locked' ) {
    return $value;
  }

  // DEV-only: allow tier/testing options when locked (4.13a — dev bootstrap defines the allow list)
  if ( function_exists( 'fw_si_allow_locked_dev_option' ) && fw_si_allow_locked_dev_option( $option ) ) {
    return $value;
  }

  // ALWAYS allow reindex state, install binding token, and edit sessions (authoritative system state)
  $fw_si_lock_bypass = [ 'fw_si_reindex_running', 'fw_si_reindex_started_at', 'fw_si_edit_session', 'fw_si_live_vocab', 'fw_si_live_vocab_version', 'fw_si_live_vocab_scope_sig', 'fw_si_live_past_rows', 'fw_si_live_past_built', 'fw_si_service_attribution' ];
  // Auto-crawl bookkeeping (queue, index records, crawl log, cached-search invalidation). Not merchant settings.
  array_push(
    $fw_si_lock_bypass,
    'fw_si_crawl_queue',
    'fw_si_crawl_queue_size',
    'fw_si_crawl_running',
    'fw_si_crawl_last_started',
    'fw_si_crawl_last_finished',
    'fw_si_crawl_last_run',
    'fw_si_crawl_last_post',
    'fw_si_crawl_recent',
    'fw_si_crawl_last_ui_refresh',
    'fw_si_crawl_commit_now',
    'fw_si_crawl_awaiting',
    'fw_si_index_meta',
    'fw_si_sitemap_last_seeded_at',
    'fw_si_hero_image_map',
    'fw_si_api_indexed_url_count',
    'fw_si_last_api_index_doc_map',
    'fw_si_last_delta_index_diagnostics',
    'fw_si_query_cache_map',
    'fw_si_query_cache_key_to_docs',
    'fw_si_query_cache_doc_map',
    'fw_si_query_cache_refresh'
  );
  if ( defined( 'FW_SI_OPTION_API_SITE_BINDING' ) ) {
    $fw_si_lock_bypass[] = FW_SI_OPTION_API_SITE_BINDING;
  }
  // Domain proof during activation (token served to the API). Not a merchant setting.
  $fw_si_lock_bypass[] = 'fw_si_domain_proof_token';
  // Setup walkthrough progress / "Exit Setup Forever". Not a merchant setting.
  $fw_si_lock_bypass[] = 'fw_si_setup_wizard_state';
  // Service status from the SearchUs service (WordPress search fallback, attribution check). Not merchant settings.
  $fw_si_lock_bypass[] = 'fw_si_search_fallback';
  $fw_si_lock_bypass[] = 'fw_si_attribution_check';
  $fw_si_lock_bypass[] = 'fw_si_api_backoff';
  // Plan, URL cap, and env type from activation / usage sync. Service state — not merchant settings (ST-001).
  $fw_si_lock_bypass[] = 'fw_si_license_plan';
  $fw_si_lock_bypass[] = 'fw_si_tier_url_cap';
  $fw_si_lock_bypass[] = 'fw_si_site_env_type';
  if ( in_array( $option, $fw_si_lock_bypass, true ) ) {
    return $value;
  }

  // Block updates when locked unless coming from settings form
  // Clear cache before checking lock state to ensure fresh value
  wp_cache_delete( 'fw_si_settings_locked', 'options' );

  // phpcs:disable WordPress.Security.NonceVerification.Missing -- option_page is only read to detect saves from the registered settings screen; options.php verifies the form nonce before pre_update_option runs.
  if (
    get_option( 'fw_si_settings_locked', true ) &&
    ! (
      isset( $_POST['option_page'] ) &&
      sanitize_key( wp_unslash( $_POST['option_page'] ) ) === 'fw_si_settings'
    )
  ) {
    return get_option( $option );
  }
  // phpcs:enable WordPress.Security.NonceVerification.Missing

  return $value;

}, 10, 2 );

/* =========================================================
   ADMIN ENQUEUE SCRIPTS
========================================================= */

add_action( 'admin_enqueue_scripts', function ( $hook ) {

  // Only load on SearchUs by FunnelWon settings page (toplevel menu slug searchus)
  if ( $hook !== 'toplevel_page_searchus' ) {
    return;
  }

    $css_path = FW_SI_PLUGIN_DIR . '/admin/css/fw-si-admin.css';
	$js_path  = FW_SI_PLUGIN_DIR . '/admin/js/fw-si-admin.js';

	$css_ver = file_exists( $css_path ) ? filemtime( $css_path ) : time();
	$js_ver  = file_exists( $js_path )  ? filemtime( $js_path )  : time();
	
  // Admin CSS
	wp_enqueue_style(
	  'fw-si-admin-css',
	  plugin_dir_url( __FILE__ ) . 'admin/css/fw-si-admin.css',
	  [],
	  $css_ver
	);

	// Admin JS
	wp_enqueue_script(
      'fw-si-admin-js',
      plugin_dir_url( __FILE__ ) . 'admin/js/fw-si-admin.js',
      [ 'jquery', 'jquery-ui-sortable', 'heartbeat', 'wp-date' ],
      $js_ver,
      true
    );

	// Localize JS (MUST match JS handle)
	$localize = [
      'locked'        => (bool) get_option( 'fw_si_settings_locked', true ),
      'lockNonce'    => wp_create_nonce( 'fw_si_lock_toggle' ),
      'adminNonce'   => wp_create_nonce( 'fw_si_admin_settings' ),
      'reindexNonce' => wp_create_nonce( 'fw_si_run_reindex' ),
      'resetSettingsNonce' => wp_create_nonce( 'fw_si_reset_all_settings' ),
      'clearCacheNonce'  => wp_create_nonce( 'fw_si_clear_search_cache' ),
      'precacheNonce'    => wp_create_nonce( 'fw_si_run_precache' ),
      'sitemapDiscoverNonce' => wp_create_nonce( 'fw_si_discover_sitemap' ),
      'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
      'resultControlNonce' => wp_create_nonce( 'fw_si_result_control_save' ),
      'reorderPreviewMax'  => 25,
      'reorderResultPrefix' => __( 'Result', 'searchus' ),
      'reorderInjectedPrefix' => __( 'Injected', 'searchus' ),
      /* translators: %s: Previous title or label for a reordered search result. */
      'reorderPreviouslyFormat' => __( '(Previously %s)', 'searchus' ),
      'dateFormat' => get_option( 'date_format' ),
      'timeFormat' => get_option( 'time_format' ),
      'timezone'   => wp_timezone_string(),
      'editSessionTTL' => function_exists( 'fw_si_get_edit_session_ttl' ) ? fw_si_get_edit_session_ttl() : 1800,
      'multiUserMode' => function_exists( 'fw_si_is_multi_user_mode_enabled' ) ? fw_si_is_multi_user_mode_enabled() : false,
      'injectionExcerptMin' => defined( 'FW_SI_INJECTION_EXCERPT_MIN_CHARS' ) ? (int) FW_SI_INJECTION_EXCERPT_MIN_CHARS : 120,

      // ── i18n: user-facing strings for JS ──
      'i18nGenericError'             => __( 'Error', 'searchus' ),
      'i18nReindexFailedServer'      => __( 'Reindex failed on server.', 'searchus' ),
      'i18nCollapse'                 => __( 'Collapse', 'searchus' ),
      'i18nExpand'                   => __( 'Expand', 'searchus' ),
      'i18nDelete'                   => __( 'Delete', 'searchus' ),
      'i18nDeleting'                 => __( 'Deleting...', 'searchus' ),
      /* translators: %s = comma-separated list of query phrases where the URL is a duplicate */
      'i18nInjectionDupBlock'        => __( 'This URL already appears in organic search results for: %s. Duplicate injections are automatically skipped on the SERP, so this injection will not display. Remove the URL from the injection or from the index first.', 'searchus' ),
      'i18nSaveTimeout'              => __( 'Save is taking longer than expected. The page did not finish loading — check whether your changes were saved, then try again.', 'searchus' ),
      'i18nClose'                    => __( 'Close', 'searchus' ),
      'i18nMinimize'                 => __( 'Minimize', 'searchus' ),
      'i18nReindexInProgress'        => __( 'Reindex in progress.', 'searchus' ),
      'i18nReindexRebuildingMsg'     => __( 'Search index is rebuilding. Controls are temporarily locked.', 'searchus' ),
      'i18nDisableCrawling'          => __( 'Disable Crawling', 'searchus' ),
      'i18nEnableCrawling'           => __( 'Enable Crawling', 'searchus' ),
      'i18nStatusActiveReindexing'   => __( 'Active — Reindexing', 'searchus' ),
      'i18nStatusActive'             => __( 'Active', 'searchus' ),
      'i18nStatusPaused'             => __( 'Paused', 'searchus' ),
      'i18nIndexingPaused'           => __( 'Indexing is paused.', 'searchus' ),
      'i18nIndexingPausedMsg'        => __( '1 or more items are queued for crawling. Once crawling is enabled, these will be processed automatically.', 'searchus' ),
      'i18nStatusUnknown'            => __( 'Unknown', 'searchus' ),
      'i18nStatusAutoCrawlDisabled'  => __( 'Auto-Crawl Disabled', 'searchus' ),
      'i18nStatusActiveProcessing'   => __( 'Active — Processing queue', 'searchus' ),
      /* translators: %d: Number of pages sent to the service and waiting for it to confirm they are indexed. */
      'i18nStatusWaitingConfirm'     => __( 'Waiting for confirmation (%d)', 'searchus' ),
      'i18nStatusIdleNoQueued'       => __( 'Idle — No queued items', 'searchus' ),
      'i18nReindexingBtn'            => __( 'Reindexing…', 'searchus' ),
      'i18nLockedTooltip'            => __( 'Settings are Locked - Click Unlock Settings to make edits', 'searchus' ),
      'i18nLockedClearCache'         => __( 'Settings are locked. Unlock settings to clear cache.', 'searchus' ),
      'i18nFailedClearCache'         => __( 'Failed to clear cache.', 'searchus' ),
      'i18nLockedPreCache'           => __( 'Settings are locked. Unlock settings to run pre-cache.', 'searchus' ),
      'i18nPreCacheFailed'           => __( 'Pre-cache failed.', 'searchus' ),
      'i18nResetUnavailable'         => __( 'Reset endpoint is not available. Please refresh and try again.', 'searchus' ),
      'i18nLockedReset'              => __( 'Settings are locked. Unlock settings to reset.', 'searchus' ),
      'i18nConfirmResetDefaults'     => __( 'Reset all settings to defaults? This cannot be undone.', 'searchus' ),
      'i18nConfirmResetFinal'        => __( 'Final confirmation: this will overwrite your current settings. Continue?', 'searchus' ),
      'i18nFailedResetSettings'      => __( 'Failed to reset settings.', 'searchus' ),
      'i18nConfirmReplaceSynonyms'   => __( 'Replace all existing synonyms?', 'searchus' ),
      'i18nConfirmReplaceVariantAliases' => __( 'Replace all existing variant option aliases?', 'searchus' ),
      'i18nConfirmReplaceExclusions' => __( 'Replace all existing crawl exclusion rules?', 'searchus' ),
      'i18nSuggestWorking'           => __( 'Suggesting…', 'searchus' ),
      'i18nSuggestFailed'            => __( 'Suggest failed. Try again.', 'searchus' ),
      'i18nSuggestLocked'            => __( 'Unlock settings to use Suggest.', 'searchus' ),
      'i18nConfirmReindexPaid'       => __( "Rebuild the search index now?\n\n• During reindex, the site search will use the current index.", 'searchus' ),
      'i18nLockedCrawling'           => __( 'Settings are locked. Unlock settings to change crawling.', 'searchus' ),
      'i18nEnabling'                 => __( 'Enabling...', 'searchus' ),
      'i18nDisabling'                => __( 'Disabling...', 'searchus' ),
      'i18nLockedReindex'            => __( 'Settings are locked. Unlock settings to reindex.', 'searchus' ),
      'i18nAnalyzing'                => __( 'Analyzing...', 'searchus' ),
      'i18nRunFullReindex'           => __( 'Run Full Reindex', 'searchus' ),
      'i18nReindexFailed'            => __( 'Reindex failed. Check your license and try again.', 'searchus' ),
      'i18nOk'                       => __( 'OK', 'searchus' ),
      'i18nReindexRequestFailed'     => __( 'Reindex request failed. This may be a timeout on large sites. Refresh the page to check if the reindex completed in the background.', 'searchus' ),
      'i18nAnotherUser'              => __( 'Another user', 'searchus' ),
      'i18nEditingInProgress'        => __( 'Editing in progress.', 'searchus' ),
      /* translators: %s = editor display name */
      'i18nEditSessionMsg'           => __( '%s is currently editing SearchUs settings. You can view configuration, but editing is temporarily disabled.', 'searchus' ),
      /* translators: %s: Remaining time until editing may be available (human-readable, e.g. countdown). */
      'i18nEditSessionCountdown'     => __( 'Editing access may become available in %s.', 'searchus' ),
      'i18nUnlockSettings'           => __( 'Unlock Settings', 'searchus' ),
      'i18nLockSettings'             => __( 'Lock Settings', 'searchus' ),
      'i18nLockDescLocked'           => __( '- Settings are read-only to prevent accidental changes.', 'searchus' ),
      'i18nLockDescUnlocked'         => __( '- Changes are enabled. Remember to lock settings when finished.', 'searchus' ),
      'i18nUnlocking'                => __( 'Unlocking...', 'searchus' ),
      'i18nLocking'                  => __( 'Locking...', 'searchus' ),
      'i18nDismissNotice'            => __( 'Dismiss this notice.', 'searchus' ),
      'i18nConfirmDisableSearch'     => __( "Disable SearchUs Search?\n\nThis will disable all plugin features (crawling, ranking, Smart 404, etc.) and use WordPress default search.\n\nContinue?", 'searchus' ),
      /* translators: %s = user display name */
      'i18nTakeoverAlert'            => __( '%s has taken over. Refreshing…', 'searchus' ),
      'i18nSettingsCurrentlyLocked'  => __( 'Settings are currently locked.', 'searchus' ),
      /* translators: %s = countdown timer string like "2:30" */
      'i18nTryAgainIn'               => __( ' Try again in %s.', 'searchus' ),
      /* translators: %s = editor display name */
      'i18nCurrentlyEditingSettings' => __( '%s is currently editing these settings.', 'searchus' ),
      'i18nTakeoverConfirm'          => __( "\n\nTake over? (They will be locked out.)", 'searchus' ),
      'i18nEditSessionVerifyFailed'  => __( 'Could not verify edit session. Please refresh the page and try again.', 'searchus' ),
      'i18nMilitaryTime'             => __( 'Military Time:', 'searchus' ),
      'i18nPagination'               => __( 'Pagination', 'searchus' ),
      'i18nReorderEmptyMsg'          => __( 'Enter a query above and click "Show results" to load the preview list.', 'searchus' ),
      'i18nNoResultsForQuery'        => __( 'No results for this query.', 'searchus' ),
      'i18nPromoted'                 => __( '(Promoted)', 'searchus' ),
      'i18nCouldNotLoadResults'      => __( 'Could not load results.', 'searchus' ),
      'i18nRemovingReorderRule'      => __( 'Removing reorder rule…', 'searchus' ),
      'i18nCouldNotRemoveRule'       => __( 'Could not remove reorder rule.', 'searchus' ),
      'i18nSavingReorderRule'        => __( 'Saving reorder rule…', 'searchus' ),
      'i18nReorderRuleSaveFailed'    => __( 'Reorder rule save failed.', 'searchus' ),
      'i18nRemoving'                 => __( 'Removing…', 'searchus' ),
      'i18nRemoveFailed'             => __( 'Remove failed', 'searchus' ),
      'i18nVideoEmbedUrlNote'        => __( 'Paste a single embed URL (https://www.youtube.com/embed/… or player.vimeo.com/…) or the full iframe block from the host\'s share dialog (we read src). Watch links are converted when possible. Must end up as https on an allowed host. After the first save, this cannot be changed.', 'searchus' ),
      'i18nExcerptNotUsedEmbed'      => __( 'Not used for video embed injections. The SERP shows an "Embed" line; the modal uses an iframe player.', 'searchus' ),
      'i18nExcerptNotUsedMedia'      => __( 'Not used for this media type. The SERP shows size and format from the file URL when available (same as organic media results).', 'searchus' ),
      /* translators: %d: Minimum excerpt length in characters (UTF-8). */
      'i18nExcerptRequired'          => __( 'Required for this type: at least %d characters (UTF-8). For products this is the short description under the price.', 'searchus' ),
      'i18nSelectContentType'        => __( 'Please select a content type before saving an injection.', 'searchus' ),
      /* translators: %1$d = min chars, %2$d = entered chars */
      'i18nExcerptMinChars'          => __( 'Excerpt must be at least %1$d characters (%2$d entered). Use Clear form if you only want to save other settings.', 'searchus' ),
    ];
	// Main Analytics: sync checkbox to “effective” state (FunnelWon SERP + opt-in), matching named control on Analytics tab.
	$fw_si_analytics_main_checked = false;
	if (
		function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template()
		&& defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' )
		&& function_exists( 'fw_si_analytics_opt_in_enabled' )
	) {
		$fw_si_analytics_main_checked = fw_si_analytics_opt_in_enabled(
			get_option( FW_SI_OPTION_ANALYTICS_ENABLED, false )
		);
	}
	$localize['analyticsMainChecked'] = $fw_si_analytics_main_checked ? '1' : '';
	// Reindex: show-as-running on this page load (used to start polling until server says done).
	$localize['reindexRunning'] = function_exists( 'fw_si_is_reindex_running' ) && fw_si_is_reindex_running();
	// Reindex confirm: same copy for all plans (limits enforced by the service).
    // A.0-4.1 Phase 2: pass pending async job_id so JS resumes polling on page load.
    $async_job = get_option( 'fw_si_reindex_job_id', '' );
    if ( $async_job !== '' ) {
      $localize['reindexJobId'] = $async_job;
    }
    if ( function_exists( 'fw_si_consume_precache_pending_flag' ) ) {
      $localize['precacheAutoRun'] = fw_si_consume_precache_pending_flag();
    } else {
      $localize['precacheAutoRun'] = (bool) get_transient( 'fw_si_precache_pending' );
      if ( $localize['precacheAutoRun'] ) {
        delete_transient( 'fw_si_precache_pending' );
      }
    }
    $localize['allTab'] = [
      /* translators: 1: result type (e.g. Pages), 2: new position, 3: number of rows. Read out after reordering the All tab. */
      'moved' => __( '%1$s: position %2$d of %3$d', 'searchus' ),
    ];
    // Intent → Words: conflict alerts (Keep / Ignore / Stop).
    $fw_si_sw_auto = [];
    if ( function_exists( 'fw_si_short_words_groups' ) ) {
      $fw_si_sw_g = fw_si_short_words_groups();
      $fw_si_sw_auto = array_values(
        array_unique(
          array_merge(
            $fw_si_sw_g['catalog'] ?? [],
            $fw_si_sw_g['built_in'] ?? [],
            $fw_si_sw_g['effective'] ?? []
          )
        )
      );
      foreach ( $fw_si_sw_g['packs'] ?? [] as $fw_si_sw_pw ) {
        if ( is_array( $fw_si_sw_pw ) ) {
          $fw_si_sw_auto = array_values( array_unique( array_merge( $fw_si_sw_auto, $fw_si_sw_pw ) ) );
        }
      }
    }
    $localize['shortWords'] = [
      'never' => function_exists( 'fw_si_short_words_never' ) ? fw_si_short_words_never() : [],
      'auto'  => $fw_si_sw_auto,
      /* translators: %s: comma-separated two-letter words */
      'i18nKeepIgnore' => __( 'Also in Ignore: %s. Ignore wins — these words will not be kept.', 'searchus' ),
      /* translators: %s: comma-separated two-letter words */
      'i18nKeepStop'   => __( 'Also in Stop Words: %s. Keep still wins for these two-letter words (they stay searchable). Remove from Stop Words if you only want them dropped as filler elsewhere.', 'searchus' ),
      /* translators: %s: comma-separated two-letter words */
      'i18nKeepNever'  => __( 'Normally blocked as filler: %s. Keeping them matches both the acronym and everyday use (e.g. “it” matches IT and “it”). Prefer capital-letter indexing for acronyms when you can.', 'searchus' ),
      /* translators: %s: comma-separated two-letter words */
      'i18nIgnoreKeep' => __( 'Also in Keep: %s. Ignore wins — remove from Keep, or clear Ignore, so the lists stay clear.', 'searchus' ),
      /* translators: %s: comma-separated two-letter words */
      'i18nIgnoreOnly' => __( 'Not on the auto list or Keep: %s. Harmless, but they do nothing until those words appear.', 'searchus' ),
      'i18nCaseNote'   => __( '“IT” and “it” are the same word (always lowercase). You cannot keep one spelling and block the other.', 'searchus' ),
    ];
    wp_localize_script( 'fw-si-admin-js', 'fwSiData', $localize );

});

/**
 * Queue inline admin/front script for flush before scripts print (avoid raw &lt;script&gt; in PHP output).
 *
 * @param string $handle   Registered script handle.
 * @param string $data     JavaScript without wrapping &lt;script&gt; tags.
 * @param string $position Optional. Passed to wp_add_inline_script (default 'after').
 */
function fw_si_queue_inline_script( string $handle, string $data, string $position = 'after' ): void {
	if ( $data === '' || $handle === '' ) {
		return;
	}
	if ( ! isset( $GLOBALS['fw_si_inline_script_queue'] ) || ! is_array( $GLOBALS['fw_si_inline_script_queue'] ) ) {
		$GLOBALS['fw_si_inline_script_queue'] = [];
	}
	if ( ! isset( $GLOBALS['fw_si_inline_script_queue'][ $handle ] ) ) {
		$GLOBALS['fw_si_inline_script_queue'][ $handle ] = [];
	}
	$GLOBALS['fw_si_inline_script_queue'][ $handle ][] = [
		'data'     => $data,
		'position' => $position,
	];
}

/**
 * Queue inline CSS for flush before styles print.
 *
 * @param string $handle Registered style handle.
 * @param string $data   CSS without wrapping &lt;style&gt; tags.
 */
function fw_si_queue_inline_style( string $handle, string $data ): void {
	if ( $data === '' || $handle === '' ) {
		return;
	}
	if ( ! isset( $GLOBALS['fw_si_inline_style_queue'] ) || ! is_array( $GLOBALS['fw_si_inline_style_queue'] ) ) {
		$GLOBALS['fw_si_inline_style_queue'] = [];
	}
	if ( ! isset( $GLOBALS['fw_si_inline_style_queue'][ $handle ] ) ) {
		$GLOBALS['fw_si_inline_style_queue'][ $handle ] = [];
	}
	$GLOBALS['fw_si_inline_style_queue'][ $handle ][] = $data;
}

/**
 * Attach queued inline scripts/styles to registered handles (wp_add_inline_*).
 */
function fw_si_flush_queued_inline_assets(): void {
	static $flushed = false;
	if ( $flushed ) {
		return;
	}
	$flushed = true;

	$script_queue = isset( $GLOBALS['fw_si_inline_script_queue'] ) && is_array( $GLOBALS['fw_si_inline_script_queue'] )
		? $GLOBALS['fw_si_inline_script_queue']
		: [];
	foreach ( $script_queue as $handle => $items ) {
		if ( ! is_string( $handle ) || $handle === '' || ! is_array( $items ) ) {
			continue;
		}
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			continue;
		}
		if ( ! wp_script_is( $handle, 'enqueued' ) ) {
			wp_enqueue_script( $handle );
		}
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['data'] ) || ! is_string( $item['data'] ) ) {
				continue;
			}
			wp_add_inline_script( $handle, $item['data'], $item['position'] ?? 'after' );
		}
	}
	$GLOBALS['fw_si_inline_script_queue'] = [];

	$style_queue = isset( $GLOBALS['fw_si_inline_style_queue'] ) && is_array( $GLOBALS['fw_si_inline_style_queue'] )
		? $GLOBALS['fw_si_inline_style_queue']
		: [];
	foreach ( $style_queue as $handle => $chunks ) {
		if ( ! is_string( $handle ) || $handle === '' || ! is_array( $chunks ) ) {
			continue;
		}
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			continue;
		}
		if ( ! wp_style_is( $handle, 'enqueued' ) ) {
			wp_enqueue_style( $handle );
		}
		foreach ( $chunks as $css ) {
			if ( is_string( $css ) && $css !== '' ) {
				wp_add_inline_style( $handle, $css );
			}
		}
	}
	$GLOBALS['fw_si_inline_style_queue'] = [];
}

add_action( 'admin_print_footer_scripts', 'fw_si_flush_queued_inline_assets', 1 );
add_action( 'wp_print_footer_scripts', 'fw_si_flush_queued_inline_assets', 1 );

/**
 * Queue inline admin/front script when the handle is registered (avoid raw &lt;script&gt; in PHP output).
 *
 * @param string $handle   Registered script handle.
 * @param string $data     JavaScript without wrapping &lt;script&gt; tags.
 * @param string $position Optional. Passed to wp_add_inline_script (default 'after').
 */
function fw_si_wp_add_inline_script_if_enqueued( $handle, $data, $position = 'after' ) {
	if ( ! is_string( $data ) || $data === '' || ! is_string( $handle ) || $handle === '' ) {
		return;
	}
	fw_si_queue_inline_script( $handle, $data, is_string( $position ) ? $position : 'after' );
}

/**
 * Queue inline CSS when the style handle is registered.
 *
 * @param string $handle Registered style handle.
 * @param string $data   CSS without wrapping &lt;style&gt; tags.
 */
function fw_si_wp_add_inline_style_if_enqueued( $handle, $data ) {
	if ( ! is_string( $data ) || $data === '' || ! is_string( $handle ) || $handle === '' ) {
		return;
	}
	fw_si_queue_inline_style( $handle, $data );
}

/* =========================================================
   CRAWL ENABLED/DISABLE + STATE
   (Settings lock toggle POST: admin/settings-register.php — admin_post_fw_si_toggle_lock with cap + nonce.)
========================================================= */

//

if ( get_option( 'fw_si_crawl_enabled', null ) === null ) {
  add_option( 'fw_si_crawl_enabled', true, '', false );
}

// Main SERP analytics: on by default (explicit 1 in DB), plus the one-time switch for installs that shipped with it off.
if ( function_exists( 'fw_si_seed_analytics_enabled_default' ) ) {
	fw_si_seed_analytics_enabled_default();
}
if ( function_exists( 'fw_si_analytics_default_on_migrate' ) ) {
	fw_si_analytics_default_on_migrate();
}
// Excluded URLs: default "/" (homepage). New installs + one-time backfill for legacy empty string in DB.
if ( defined( 'FW_SI_OPTION_EXCLUDE_URLS' ) && get_option( 'fw_si_exclude_urls_home_default_v1', '' ) !== '1' ) {
  $fw_si_excl_key = FW_SI_OPTION_EXCLUDE_URLS;
  $fw_si_excl_cur = get_option( $fw_si_excl_key, null );
  if ( $fw_si_excl_cur === null ) {
    add_option( $fw_si_excl_key, '/', '', false );
  } elseif ( $fw_si_excl_cur === '' ) {
    update_option( $fw_si_excl_key, '/', false );
  }
  update_option( 'fw_si_exclude_urls_home_default_v1', '1', false );
  wp_cache_delete( $fw_si_excl_key, 'options' );
  wp_cache_delete( 'notoptions', 'options' );
}

// One-time repair: "/" was wiped to "" when Settings Lock disabled the textarea on save (sanitize saw missing POST).
if ( defined( 'FW_SI_OPTION_EXCLUDE_URLS' ) && get_option( 'fw_si_exclude_urls_empty_backfill_v2', '' ) !== '1' ) {
  $fw_si_excl_key = FW_SI_OPTION_EXCLUDE_URLS;
  if ( get_option( 'fw_si_exclude_urls_home_default_v1', '' ) === '1' ) {
    $fw_si_excl_cur = get_option( $fw_si_excl_key, '/' );
    if ( ! is_string( $fw_si_excl_cur ) || trim( $fw_si_excl_cur ) === '' ) {
      update_option( $fw_si_excl_key, '/', false );
      wp_cache_delete( $fw_si_excl_key, 'options' );
    }
  }
  update_option( 'fw_si_exclude_urls_empty_backfill_v2', '1', false );
}

add_action( 'admin_post_fw_si_toggle_crawl', function () {

  check_admin_referer( 'fw_si_toggle_crawl', 'nonce' );

  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'Unauthorized', 'searchus' ) );
  }

  $enabled = (bool) get_option( 'fw_si_crawl_enabled', true );
  $new     = ! $enabled;

  update_option( 'fw_si_crawl_enabled', $new, false );

  // If crawl was just ENABLED, kick the queue into gear
  if ( ! $enabled ) {
    if ( ! wp_next_scheduled( 'fw_si_crawl_tick' ) ) {
      $interval = function_exists( 'fw_si_get_crawl_tick_interval_seconds' )
        ? fw_si_get_crawl_tick_interval_seconds()
        : 60;
      wp_schedule_single_event( time() + $interval, 'fw_si_crawl_tick' );
    }
  }

  wp_safe_redirect(
    add_query_arg(
      'fw_notice',
      $enabled ? 'crawl_paused' : 'crawl_enabled',
      admin_url( 'admin.php?page=searchus' )
    )
  );
  exit;
});

/* =========================================================
   ADMIN NOTICE CLEANUP (URL ONLY)
========================================================= */

add_action(
  'admin_footer',
  function () {
    if ( ! current_user_can( 'manage_options' ) ) {
      return;
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- page and fw_notice are read-only for client-side URL cleanup after redirect; no state change.
    if (
      isset( $_GET['page'], $_GET['fw_notice'] ) &&
      sanitize_key( wp_unslash( $_GET['page'] ) ) === 'searchus'
    ) {
      fw_si_wp_add_inline_script_if_enqueued(
        'fw-si-admin-js',
        '(function(){if(!history.replaceState)return;var href=window.location.href;var idx=href.indexOf("?");if(idx===-1)return;var base=href.substring(0,idx);var params=href.substring(idx+1).split("&");var filtered=[];for(var i=0;i<params.length;i++){if(params[i].indexOf("fw_notice=")!==0){filtered.push(params[i]);}}var newUrl=base+(filtered.length?"?"+filtered.join("&"):"");history.replaceState(null,"",newUrl);})();'
      );
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
  },
  15
);

/* =========================================================
   MAINTENANCE — RUN INDEX CLEANUP
========================================================= */

add_action( 'admin_post_fw_si_run_reindex_required', function () {

  check_admin_referer( 'fw_si_run_reindex_required', 'nonce' );

  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'Unauthorized', 'searchus' ) );
  }

  $pending = get_option( 'fw_si_reindex_required' );
  if ( empty( $pending ) || ! is_array( $pending ) ) {
    wp_safe_redirect(
      admin_url( 'admin.php?page=searchus' )
    );
    exit;
  }

  // Index is on API; no stored index to clean. Clear maintenance flag and record patch.
  fw_si_run_obsolete_option_cleanup();
  delete_option( 'fw_si_reindex_required' );
  update_option( 'fw_si_patch', FW_SI_PATCH, false );

  wp_safe_redirect(
    add_query_arg(
      'fw_notice',
      'reindex_required_complete',
      admin_url( 'admin.php?page=searchus' )
    )
  );
  exit;
});

/* =========================================================
   SHARED CRAWLER INFRA (DEPENDENCIES)
========================================================= */
require_once FW_SI_PLUGIN_DIR . '/crawler/url-tokens.php';
require_once FW_SI_PLUGIN_DIR . '/crawler/frontend-head.php';

/* =========================================================
   INDEXING ENGINE
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/indexing/tokenizer.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/dom-stripper.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/inbound-links.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/keyword-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/serp-description.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/media-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/pdf-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/document-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/getid3-loader.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/video-caption-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/attachment-media-extractor.php';
require_once FW_SI_PLUGIN_DIR . '/indexing/hero-extractor.php';
/* =========================================================
   MAINTENANCE
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/serp/wc-variant-aliases.php';
require_once FW_SI_PLUGIN_DIR . '/serp/query-price-constraints.php';
require_once FW_SI_PLUGIN_DIR . '/serp/product-facets.php';
require_once FW_SI_PLUGIN_DIR . '/serp/wc-product-cta.php';
require_once FW_SI_PLUGIN_DIR . '/maintenance/reindex.php';
require_once FW_SI_PLUGIN_DIR . '/maintenance/scheduled-reindex.php';

/* =========================================================
   SERP HELPERS
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/serp/titles.php';

/* =========================================================
   INTENT (scoring runs on the search service)
========================================================= */
require_once FW_SI_PLUGIN_DIR . '/intent/synonyms.php';
require_once FW_SI_PLUGIN_DIR . '/intent/short-words.php';

/* =========================================================
   CRAWLER / FRONTEND PARSING
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/crawler/auto-crawl.php';
require_once FW_SI_PLUGIN_DIR . '/crawler/auto-crawl-processor.php';
require_once FW_SI_PLUGIN_DIR . '/crawler/crawl-confirm.php';

/* =========================================================
   SERP ENGINE (QUERY → GROUP → STRUCTURE)
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/serp/view-context.php';
require_once FW_SI_PLUGIN_DIR . '/serp/media-types.php';
require_once FW_SI_PLUGIN_DIR . '/serp/serp-verticals.php';
require_once FW_SI_PLUGIN_DIR . '/serp/query-engine.php';
require_once FW_SI_PLUGIN_DIR . '/serp/spell-suggestion.php';
require_once FW_SI_PLUGIN_DIR . '/serp/search-results.php';
require_once FW_SI_PLUGIN_DIR . '/serp/search-embeds.php';
require_once FW_SI_PLUGIN_DIR . '/serp/result-control-merge.php';
require_once FW_SI_PLUGIN_DIR . '/serp/serp-content-block.php';
// Load Search page (redirect ?s= to /search/, template) only if file exists — avoids fatal if file is missing.
if ( file_exists( FW_SI_PLUGIN_DIR . '/serp/search-page.php' ) ) {
  require_once FW_SI_PLUGIN_DIR . '/serp/search-page.php';
}
require_once FW_SI_PLUGIN_DIR . '/serp/search-integration.php';
require_once FW_SI_PLUGIN_DIR . '/serp/search-request-guard.php';
require_once FW_SI_PLUGIN_DIR . '/serp/smart-404.php';
require_once FW_SI_PLUGIN_DIR . '/admin/result-control-admin.php';
require_once FW_SI_PLUGIN_DIR . '/admin/search-embeds-admin.php';
require_once FW_SI_PLUGIN_DIR . '/admin/live-search-admin.php';
require_once FW_SI_PLUGIN_DIR . '/admin/term-highlight-admin.php';
require_once FW_SI_PLUGIN_DIR . '/serp/term-highlight.php';

/* =========================================================
   API INDEX PUSH (always load so reindex/crawl can push to the search service)
========================================================= */
require_once FW_SI_PLUGIN_DIR . '/core/api-client.php';
require_once FW_SI_PLUGIN_DIR . '/core/cached-search-queue.php';
require_once FW_SI_PLUGIN_DIR . '/core/precache.php';
require_once FW_SI_PLUGIN_DIR . '/core/live-offensive-words.php';
require_once FW_SI_PLUGIN_DIR . '/core/live-search.php';
// Popular searches: on by default, plus the one-time switch for installs that saved it off.
fw_si_live_popular_default_on_migrate();
// Results page: "Update results as you type" by default, plus the one-time switch from the old default.
fw_si_live_serp_instant_default_migrate();

/* =========================================================
   DEBUG (ADMIN ONLY)
========================================================= */

require_once FW_SI_PLUGIN_DIR . '/debug/query-test.php';

// Dev-only UI and AJAX: companion plugin SearchUs-Dev-Tools (defines FW_SEARCHUS_DEV_TOOLS_LOADED).