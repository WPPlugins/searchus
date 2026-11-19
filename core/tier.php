<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Plan/tier detection. Single source of truth: plan name (Free, Starter, Growth, Scale, Pro, Enterprise, Custom).
 * API and plugin use the same concept; binary "free vs paid" is derived from plan.
 *
 * Plan comes from the option set on license activation (fw_si_license_plan).
 */

/** Canonical plan names (API and plugin). */
define( 'FW_SI_PLANS', 'Free,Starter,Growth,Scale,Pro,Enterprise,Custom' );

/**
 * Whether dev mode is enabled: wp-config constant FW_SI_DEV_MODE and/or the companion
 * SearchUs Dev Tools plugin (folder `SearchUs-Dev-Tools`, filter). Customer builds omit the companion plugin.
 */
function fw_si_dev_mode_enabled(): bool {
  if ( defined( 'FW_SI_DEV_MODE' ) && FW_SI_DEV_MODE ) {
    return true;
  }
  return (bool) apply_filters( 'fw_si_dev_mode_enabled', false );
}

/**
 * Whether plugin diagnostic lines may go to PHP error_log (Ship-001).
 * Opt-in only — not tied to WP_DEBUG or FW_SI_DEV_MODE.
 *
 * Enable in wp-config.php (before "That's all, stop editing"):
 *   define( 'FW_SI_DIAGNOSTIC_LOG', true );
 *
 * @return bool
 */
function fw_si_debug_plugin_log_enabled(): bool {
  return defined( 'FW_SI_DIAGNOSTIC_LOG' ) && FW_SI_DIAGNOSTIC_LOG;
}

/**
 * Write one line to PHP error_log when fw_si_debug_plugin_log_enabled() is true.
 *
 * @param string $message
 */
function fw_si_plugin_diagnostic_log( $message ) {
  if ( ! fw_si_debug_plugin_log_enabled() ) {
    return;
  }
  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Central opt-in diagnostic sink (FW_SI_DIAGNOSTIC_LOG); callers must not call error_log directly.
  error_log( $message );
}

/**
 * Writable directory under {@see wp_upload_dir()} for optional SearchUs runtime files (debug exports, etc.).
 * WordPress.org policy: do not write runtime data under the plugin directory (FW_SI_PLUGIN_DIR).
 *
 * @param string $subdir Slug subdirectory under uploads (default `searchus` to match the plugin slug).
 * @return string|null Absolute path with trailing slash, or null if uploads are unavailable.
 */
function fw_si_get_writable_runtime_upload_dir( string $subdir = 'searchus' ): ?string {
  $upload = wp_upload_dir();
  if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
    return null;
  }
  $subdir = trim( str_replace( [ "\0", "\r", "\n" ], '', $subdir ), '/' );
  if ( $subdir === '' ) {
    $subdir = 'searchus';
  }
  $base = trailingslashit( $upload['basedir'] ) . $subdir;
  if ( ! wp_mkdir_p( $base ) ) {
    return null;
  }
  $index_file = trailingslashit( $base ) . 'index.php';
  if ( ! is_file( $index_file ) ) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- One-line uploads silencer; directory is not web-served as listing in normal WP setups.
    file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
  }
  return trailingslashit( $base );
}

/**
 * True when the SearchUs Dev Tools companion plugin is active (defines FW_SEARCHUS_DEV_TOOLS_LOADED).
 * Customer / WordPress.org builds omit that plugin; use this to gate dev-only admin URLs.
 */
function fw_si_dev_tools_plugin_loaded(): bool {
  return defined( 'FW_SEARCHUS_DEV_TOOLS_LOADED' ) && FW_SEARCHUS_DEV_TOOLS_LOADED;
}

/**
 * Current plan name: 'Free' | 'Starter' | 'Growth' | 'Scale' | 'Pro' | 'Enterprise' | 'Custom'.
 * From activation response (stored in fw_si_license_plan); default 'Free' if no license or not set.
 */
function fw_si_plan(): string {
  $plans = array( 'Free', 'Starter', 'Growth', 'Scale', 'Pro', 'Enterprise', 'Custom' );

  // From activation response (stored in fw_si_license_plan)
  $opt = defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ? FW_SI_OPTION_LICENSE_PLAN : 'fw_si_license_plan';
  $stored = get_option( $opt, '' );
  $stored = is_string( $stored ) ? trim( $stored ) : '';
  if ( $stored !== '' ) {
    // Normalize to canonical casing for comparison
    $lower = strtolower( $stored );
    foreach ( $plans as $p ) {
      if ( strtolower( $p ) === $lower ) {
        return $p;
      }
    }
    return $stored;
  }
  return 'Free';
}

/**
 * Current tier: 'free' | 'paid'. Derived from fw_si_plan() (license label).
 *
 * Used for API query-cache keys, POST /v1/query body.tier, and X-Tier header only.
 * Do not use to hide settings, block HTTP, or gate ranking/intent/media features.
 *
 * @return string 'free'|'paid'
 */
function fw_si_tier(): string {
  return strtolower( fw_si_plan() ) !== 'free' ? 'paid' : 'free';
}

/**
 * Seconds between admin log panel auto-refreshs (all plans — not a feature gate).
 *
 * @return int
 */
function fw_si_admin_logs_refresh_seconds(): int {
  return 30;
}
