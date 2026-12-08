<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * API config sync: push config to the SearchUs API when settings are saved.
 * Shared helpers and push logic so dev-only api-client can use them; save flow runs regardless of dev mode.
 *
 * Cache clear rule: clear query cache only when a save actually changes something that affects search results.
 * - fw_si_config: clear only if at least one search-affecting key changed (not when only layout keys changed).
 * - enabled_media_types / intent_synonyms_raw: clear only if the option value actually changed.
 * - smart_404_enabled: never clear cache (only controls whether we show results on 404 pages; cached results stay valid).
 */

/**
 * Normalize a stored or POSTed value to bool for fw_si_include_logo_icon_placeholder_named_media.
 *
 * @param mixed $v Raw option value.
 * @return bool
 */
function fw_si_sanitize_include_logo_icon_placeholder_named_media_value( $v ) {
  if ( $v === null || $v === '' ) {
    return false;
  }
  if ( is_array( $v ) ) {
    $v = end( $v );
    if ( $v === false ) {
      return false;
    }
  }
  if ( is_bool( $v ) ) {
    return $v;
  }
  if ( is_numeric( $v ) ) {
    return ( (int) $v ) !== 0;
  }
  if ( is_string( $v ) ) {
    $low = strtolower( trim( $v ) );
    if ( in_array( $low, array( '0', 'false', 'no', 'off' ), true ) ) {
      return false;
    }
    if ( in_array( $low, array( '1', 'true', 'yes', 'on' ), true ) ) {
      return true;
    }
  }
  return ! empty( $v ) && $v !== '0' && $v !== 0;
}

/**
 * Whether logo/icon/favicon/sprite/placeholder-named images may be stored in the index (API reads inverted as exclude_*).
 * UI default: unchecked (do not include). If the site never saved the new option, migrate from legacy
 * fw_si_exclude_logo_icon_placeholder_named_media (exclude default was on → include off).
 *
 * @return bool
 */
function fw_si_get_include_logo_icon_placeholder_named_media(): bool {
  // Use a sentinel so "option missing" (never saved) can fall back to legacy exclude;
  // stored false / '' / 0 must not fall through to legacy or the UI reads wrong.
  $absent = '__fw_si_include_logo_opt_absent__';
  $v      = get_option( 'fw_si_include_logo_icon_placeholder_named_media', $absent );
  if ( $v !== $absent ) {
    return fw_si_sanitize_include_logo_icon_placeholder_named_media_value( $v );
  }
  $legacy = get_option( 'fw_si_exclude_logo_icon_placeholder_named_media', null );
  if ( $legacy !== null && $legacy !== '' ) {
    return ! fw_si_sanitize_include_logo_icon_placeholder_named_media_value( $legacy );
  }
  return false;
}

/**
 * Keep legacy exclude option the inverse of include so the two never disagree in the database.
 *
 * @param mixed $old_value Previous option value.
 * @param mixed $value     New stored value (after sanitize_option).
 */
function fw_si_sync_exclude_option_with_logo_include_save( $old_value, $value ) {
  $inc = fw_si_sanitize_include_logo_icon_placeholder_named_media_value( $value );
  update_option( 'fw_si_exclude_logo_icon_placeholder_named_media', ! $inc, false );
  wp_cache_delete( 'fw_si_exclude_logo_icon_placeholder_named_media', 'options' );
}

/**
 * Config keys that affect display/layout only. Changing only these does not require clearing the API query cache.
 *
 * @return array<string>
 */
function fw_si_config_keys_layout_only() {
  return [
    'serp_text_direction',
    'serp_display_mode',
    'serp_excerpt_length',
    'serp_fallback_text',
    'serp_pagination_mode',
    'serp_per_page_list',
    'serp_per_page_tile',
    'serp_wc_buy_now_destination',
    'vertical_order',
  ];
}

/**
 * Normalize a config value so Save-with-no-edits does not look like a change
 * (0.2 vs "0.2", true vs 1, array key order).
 *
 * @param mixed $v Raw stored or POSTed value.
 * @return mixed
 */
function fw_si_normalize_config_value_for_compare( $v ) {
  if ( is_array( $v ) ) {
    ksort( $v );
    foreach ( $v as $k => $item ) {
      $v[ $k ] = fw_si_normalize_config_value_for_compare( $item );
    }
    return $v;
  }
  if ( is_bool( $v ) ) {
    return $v ? 1 : 0;
  }
  if ( is_numeric( $v ) ) {
    return (float) $v;
  }
  return $v;
}

/**
 * Whether two option values are different (arrays compared by JSON for simplicity).
 *
 * @param mixed $old
 * @param mixed $new
 * @return bool
 */
function fw_si_option_value_changed( $old, $new ) {
  return wp_json_encode( fw_si_normalize_config_value_for_compare( $old ) )
    !== wp_json_encode( fw_si_normalize_config_value_for_compare( $new ) );
}

/**
 * Whether old and new config differ on at least one search-affecting key (not layout-only).
 *
 * @param array $old_config
 * @param array $new_config
 * @return bool
 */
function fw_si_config_has_search_affecting_changes( $old_config, $new_config ) {
  $layout_only = array_flip( fw_si_config_keys_layout_only() );
  $old = is_array( $old_config ) ? $old_config : [];
  $new = is_array( $new_config ) ? $new_config : [];
  $all_keys = array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) );
  foreach ( $all_keys as $key ) {
    if ( isset( $layout_only[ $key ] ) ) {
      continue;
    }
    $old_val = array_key_exists( $key, $old ) ? $old[ $key ] : null;
    $new_val = array_key_exists( $key, $new ) ? $new[ $key ] : null;
    if ( fw_si_option_value_changed( $old_val, $new_val ) ) {
      return true;
    }
  }
  return false;
}

/**
 * Push config when fw_si_config is saved. Clear cache only if a search-affecting key changed.
 */
function fw_si_maybe_push_config_to_api_on_config_save( $old_value, $new_value ) {
  // Ship-config download applies many options in one request; do not push mid-apply (partial DB → corrupt API snapshot).
  if ( ! empty( $GLOBALS['fw_si_remote_setup_applying'] ) ) {
    return;
  }
  $clear_cache = fw_si_config_has_search_affecting_changes( $old_value, $new_value );
  fw_si_push_config_to_api( $clear_cache );
}

/**
 * Push config when enabled_media_types or synonyms is saved. Clear cache only if value actually changed.
 */
function fw_si_maybe_push_config_to_api_on_other_save( $old_value, $new_value ) {
  if ( ! empty( $GLOBALS['fw_si_remote_setup_applying'] ) ) {
    return;
  }
  $clear_cache = fw_si_option_value_changed( $old_value, $new_value );
  fw_si_push_config_to_api( $clear_cache );
}

/**
 * The first save of an option never stored before runs add_option, not update_option.
 *
 * @param string $option Option name.
 * @param mixed  $value  Saved value.
 */
function fw_si_maybe_push_config_to_api_on_first_save( $option, $value ) {
  fw_si_maybe_push_config_to_api_on_other_save( '', $value );
}

/**
 * Push config when Smart 404 is toggled. Do not clear query cache — Smart 404 only controls whether
 * we show search results on 404 pages; it does not change which results the search service returns for a query.
 */
function fw_si_maybe_push_config_to_api_on_smart404_save( $old_value, $new_value ) {
  if ( ! empty( $GLOBALS['fw_si_remote_setup_applying'] ) ) {
    return;
  }
  fw_si_push_config_to_api( false );
}

add_action( 'update_option_fw_si_config', 'fw_si_maybe_push_config_to_api_on_config_save', 10, 2 );
// First save on a fresh install is add_option, not update_option (ST-004).
add_action( 'add_option_fw_si_config', function ( $option, $value ) {
  fw_si_maybe_push_config_to_api_on_config_save( [], $value );
}, 10, 2 );
add_action( 'update_option_fw_si_enabled_media_types', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_include_logo_icon_placeholder_named_media', 'fw_si_sync_exclude_option_with_logo_include_save', 5, 2 );
add_action( 'update_option_fw_si_include_logo_icon_placeholder_named_media', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_intent_synonyms_raw', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_wc_variant_aliases_raw', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_short_words_keep_raw', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_short_words_ignore_raw', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'update_option_fw_si_stop_words_raw', 'fw_si_maybe_push_config_to_api_on_other_save', 10, 2 );
add_action( 'add_option_fw_si_intent_synonyms_raw', 'fw_si_maybe_push_config_to_api_on_first_save', 10, 2 );
add_action( 'add_option_fw_si_wc_variant_aliases_raw', 'fw_si_maybe_push_config_to_api_on_first_save', 10, 2 );
add_action( 'add_option_fw_si_short_words_keep_raw', 'fw_si_maybe_push_config_to_api_on_first_save', 10, 2 );
add_action( 'add_option_fw_si_short_words_ignore_raw', 'fw_si_maybe_push_config_to_api_on_first_save', 10, 2 );
add_action( 'update_option_fw_si_smart_404_enabled', 'fw_si_maybe_push_config_to_api_on_smart404_save', 10, 2 );
add_action( 'update_option_fw_si_live_search', 'fw_si_maybe_push_config_to_api_on_live_save', 10, 2 );

/**
 * Push config when the Predictive Search All tab settings change (other Predictive Search settings stay in the plugin).
 * Clears cached searches so dropdown previews pick up the new All tab.
 */
function fw_si_maybe_push_config_to_api_on_live_save( $old_value, $new_value ) {
  if ( ! empty( $GLOBALS['fw_si_remote_setup_applying'] ) ) {
    return;
  }
  $pick = function ( $v ) {
    $v = is_array( $v ) ? $v : [];
    return [
      'all_same' => $v['all_same'] ?? 1,
      'all'      => $v['all'] ?? null,
      'all_caps' => $v['all_caps'] ?? null,
    ];
  };
  if ( ! fw_si_option_value_changed( $pick( $old_value ), $pick( $new_value ) ) ) {
    return;
  }
  fw_si_push_config_to_api( true );
}

/**
 * Query API base URL (no trailing slash). Default https://query.searchus.io.
 * Legacy installs may still store https://api.funnelwon.com — that remains valid during sunset.
 *
 * Returns empty string if the stored URL uses a non-HTTPS scheme (Sec-7g).
 * Callers already treat empty base URL as "no API available" and abort.
 *
 * @return string
 */
function fw_si_get_api_base_url() {
  $url = get_option( 'fw_si_api_base_url', '' );
  $url = is_string( $url ) ? trim( $url ) : '';
  if ( $url === '' ) {
    return 'https://query.searchus.io';
  }
  $url = rtrim( $url, '/' );
  if ( strncmp( $url, 'https://', 8 ) !== 0 ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Sec-7g: Blocked non-HTTPS API base URL. Only https:// is allowed.' );
    return '';
  }
  return $url;
}

/**
 * Index / embed worker API base URL (no trailing slash).
 * ST013 dual-URL: search/config stay on Query; index/reindex/jobs use the worker.
 *
 * Empty option → https://index.searchus.io (post-cutover default). Merchants do not
 * need to set this. If the stored URL is non-HTTPS, returns empty (Sec-7g); callers
 * that resolve via fw_si_get_api_base_for_path() then fall back to the Query base.
 *
 * @return string
 */
function fw_si_get_worker_base_url() {
  $url = get_option( 'fw_si_worker_base_url', '' );
  $url = is_string( $url ) ? trim( $url ) : '';
  if ( $url === '' ) {
    return 'https://index.searchus.io';
  }
  $url = rtrim( $url, '/' );
  if ( strncmp( $url, 'https://', 8 ) !== 0 ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Sec-7g: Blocked non-HTTPS worker base URL. Only https:// is allowed.' );
    return '';
  }
  return $url;
}

/**
 * Whether this API path should use the worker base (ST013).
 *
 * @param string $path Path beginning with /v1/...
 * @return bool
 */
function fw_si_path_uses_worker_base( $path ) {
  $path = is_string( $path ) ? $path : '';
  if ( $path === '' ) {
    return false;
  }
  if ( $path[0] !== '/' ) {
    $path = '/' . $path;
  }
  if ( strpos( $path, '/v1/index' ) === 0 ) {
    return true;
  }
  if ( strpos( $path, '/v1/reindex' ) === 0 ) {
    return true;
  }
  if ( strpos( $path, '/v1/jobs' ) === 0 ) {
    return true;
  }
  if ( strpos( $path, '/v1/ai/suggest-config' ) === 0 ) {
    return true;
  }
  return false;
}

/**
 * Resolve Query vs worker base for a path. If worker URL is blocked empty, fall back to Query.
 *
 * @param string $path API path (e.g. /v1/query or /v1/index).
 * @return string Base URL with no trailing slash, or empty string.
 */
function fw_si_get_api_base_for_path( $path ) {
  if ( function_exists( 'fw_si_path_uses_worker_base' ) && fw_si_path_uses_worker_base( $path ) ) {
    $worker = function_exists( 'fw_si_get_worker_base_url' ) ? fw_si_get_worker_base_url() : '';
    if ( $worker !== '' ) {
      return $worker;
    }
  }
  return function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
}

/**
 * Normalize host/site_id for API so activation and usage always send the same value.
 * Lowercase, trim, strip trailing dot, strip :443/:80. Matches API normalization.
 *
 * @param string $host Host or site_id (e.g. from wp_parse_url or option).
 * @return string Normalized non-empty string, or empty string.
 */
function fw_si_normalize_site_id( $host ) {
  if ( ! is_string( $host ) ) {
    return '';
  }
  $s = trim( $host );
  if ( $s === '' ) {
    return '';
  }
  $s = strtolower( $s );
  if ( substr( $s, -1 ) === '.' ) {
    $s = rtrim( $s, '.' );
  }
  if ( substr( $s, -4 ) === ':443' || substr( $s, -3 ) === ':80' ) {
    $s = preg_replace( '/:(443|80)$/', '', $s );
    $s = trim( $s );
  }
  return $s;
}

/**
 * Hostnames where many unrelated installs share the same string (site.local, private LAN IPs, etc.).
 * For these we append a per–WordPress-install binding token to the hostname in X-Site-ID so the API does not merge tenants.
 * Real production hostnames stay host-only so URLs and dashboards stay readable.
 *
 * @param string $host_normalized Lowercase host from fw_si_normalize_site_id (no :443/:80).
 */
function fw_si_is_ambiguous_api_hostname( $host_normalized ) {
  if ( ! is_string( $host_normalized ) ) {
    return false;
  }
  $h = strtolower( trim( $host_normalized ) );
  if ( $h === '' ) {
    return true;
  }
  if ( $h === 'localhost' ) {
    return true;
  }
  // WordPress Playground (playground.wordpress.net/scope:…/) — shared hostname, not a unique production domain.
  if ( $h === 'playground.wordpress.net' ) {
    return true;
  }
  if ( preg_match( '/\.(local|localhost|test)$/', $h ) ) {
    return true;
  }
  if ( preg_match( '/^(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3})$/', $h ) ) {
    return true;
  }
  if ( function_exists( 'fw_si_is_staging_preview_hostname' ) && fw_si_is_staging_preview_hostname( $h ) ) {
    return true;
  }
  return false;
}

/**
 * Hosted preview / staging hostnames (not a customer's live production domain).
 * Skips HTTP domain proof and uses install binding like other ambiguous hosts.
 *
 * @param string $host_normalized Lowercase host.
 * @return bool
 */
function fw_si_is_staging_preview_hostname( $host_normalized ) {
  $h = is_string( $host_normalized ) ? strtolower( trim( $host_normalized ) ) : '';
  if ( $h === '' ) {
    return false;
  }
  $suffixes = array(
    '.kinsta.cloud',
    '.kinsta.page',
    '.wpcomstaging.com',
    '.mystagingwebsite.com',
    '.cloudwaysapps.com',
    '.wpenginepowered.com',
  );
  foreach ( $suffixes as $suffix ) {
    if ( strlen( $h ) > strlen( $suffix ) && substr( $h, -strlen( $suffix ) ) === $suffix ) {
      return true;
    }
  }
  return false;
}

/**
 * Create and persist a random binding token (one per WordPress install). Not derived from email or license key.
 *
 * @return string Non-empty hex string.
 */
function fw_si_ensure_api_site_binding() {
  $opt = defined( 'FW_SI_OPTION_API_SITE_BINDING' ) ? FW_SI_OPTION_API_SITE_BINDING : 'fw_si_api_site_binding';
  $existing = get_option( $opt, '' );
  if ( is_string( $existing ) && $existing !== '' ) {
    return $existing;
  }
  try {
    $val = bin2hex( random_bytes( 8 ) );
  } catch ( Exception $e ) {
    $val = substr( md5( (string) wp_rand() . microtime( true ) . ( function_exists( 'wp_nonce_tick' ) ? (string) wp_nonce_tick() : '' ) ), 0, 16 );
  }
  update_option( $opt, $val, false );
  wp_cache_delete( $opt, 'options' );
  return $val;
}

/**
 * Whether the effective API Site ID uses the host–binding composite (ambiguous host + binding token).
 *
 * @return bool
 */
function fw_si_site_id_uses_install_binding() {
  $custom = get_option( 'fw_si_site_id', '' );
  if ( is_string( $custom ) && trim( $custom ) !== '' ) {
    return false;
  }
  $domain = wp_parse_url( home_url(), PHP_URL_HOST );
  if ( empty( $domain ) ) {
    $domain = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '';
  }
  $host = fw_si_normalize_site_id( is_string( $domain ) ? $domain : '' );
  if ( ! fw_si_is_ambiguous_api_hostname( $host ) ) {
    return false;
  }
  $opt     = defined( 'FW_SI_OPTION_API_SITE_BINDING' ) ? FW_SI_OPTION_API_SITE_BINDING : 'fw_si_api_site_binding';
  $binding = get_option( $opt, '' );
  if ( is_string( $binding ) && $binding !== '' ) {
    return true;
  }
  if ( function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated() ) {
    return false;
  }
  return true;
}

/**
 * Site ID for API auth (X-Site-ID). Required for Config, Index, Query, and Usage API.
 *
 * - Custom Dev "Site ID" (fw_si_site_id) wins when set — full override.
 * - Ambiguous dev hosts (.local, private IP, localhost, …): `{host}-{binding}` with a per-install random token
 *   (host first so lists/dropdowns sort by hostname; binding disambiguates installs — not a substitute for HMAC).
 * - Already-activated legacy installs on ambiguous hosts keep host-only until license is removed (then binding is created).
 * - Normal production hostnames: hostname only.
 *
 * @return string
 */
function fw_si_get_site_id() {
  $id = get_option( 'fw_si_site_id', '' );
  $id = is_string( $id ) ? trim( $id ) : '';
  if ( $id !== '' ) {
    return fw_si_normalize_site_id( $id );
  }

  $domain = wp_parse_url( home_url(), PHP_URL_HOST );
  if ( empty( $domain ) ) {
    $domain = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?: '';
  }
  $host_raw = is_string( $domain ) ? $domain : '';
  $host     = fw_si_normalize_site_id( $host_raw );

  if ( fw_si_is_ambiguous_api_hostname( $host ) ) {
    $opt_binding = defined( 'FW_SI_OPTION_API_SITE_BINDING' ) ? FW_SI_OPTION_API_SITE_BINDING : 'fw_si_api_site_binding';
    $binding     = get_option( $opt_binding, '' );
    $binding     = is_string( $binding ) ? trim( $binding ) : '';

    if ( $binding === '' && function_exists( 'fw_si_is_license_activated' ) && fw_si_is_license_activated() ) {
      return $host;
    }

    if ( $binding === '' ) {
      $binding = fw_si_ensure_api_site_binding();
    }
    if ( $binding !== '' && $host !== '' ) {
      return fw_si_normalize_site_id( $host . '-' . $binding );
    }
  }

  return $host;
}

/**
 * Human-readable Site ID for admin UI (dropdowns, hints). For `{host}-{16-hex}` composite ids
 * (ambiguous dev hosts), returns the hostname only. API calls still use fw_si_get_site_id().
 *
 * @return string
 */
function fw_si_get_site_id_for_display() {
  $full = fw_si_get_site_id();
  if ( ! is_string( $full ) || $full === '' ) {
    return $full;
  }
  if ( preg_match( '/^(.+)-([a-f0-9]{16})$/', strtolower( $full ), $m ) ) {
    return $m[1];
  }
  return $full;
}

/**
 * Last four characters of the install-binding hex when site id is composite (host-hex or legacy hex-host).
 * Used in admin button labels so parallel local installs can tell which environment is active.
 *
 * @return string Four lowercase hex chars, or empty string.
 */
function fw_si_get_site_id_binding_last4() {
  $full = fw_si_get_site_id();
  if ( ! is_string( $full ) || $full === '' ) {
    return '';
  }
  $lower = strtolower( $full );
  if ( preg_match( '/^(.+)-([a-f0-9]{16})$/', $lower, $m ) ) {
    return substr( $m[2], -4 );
  }
  if ( preg_match( '/^([a-f0-9]{16})-(.+)$/', $lower, $m2 ) ) {
    return substr( $m2[1], -4 );
  }
  return '';
}

/**
 * Build config payload for POST /v1/config (ranking, intent, SERP, caps).
 *
 * @return array
 */
function fw_si_build_config_payload_for_api() {
  $config = get_option( 'fw_si_config', [] );
  $config = is_array( $config ) ? $config : [];
  $defaults = function_exists( 'fw_si_config_defaults' ) ? fw_si_config_defaults() : [];
  $payload = array_merge( $defaults, $config );
  // Add rank options (stored as separate options in plugin)
  $rank_keys = [ 'fw_si_rank_title', 'fw_si_rank_body', 'fw_si_rank_media', 'fw_si_rank_h1', 'fw_si_rank_h2', 'fw_si_rank_h3plus', 'fw_si_rank_emphasis' ];
  $map = [ 'fw_si_rank_title' => 'title_weight', 'fw_si_rank_body' => 'body_weight', 'fw_si_rank_h1' => 'h1_weight', 'fw_si_rank_h2' => 'h2_weight', 'fw_si_rank_h3plus' => 'h3plus_weight', 'fw_si_rank_emphasis' => 'emphasis_weight' ];
  foreach ( $rank_keys as $opt ) {
    $val = get_option( $opt, null );
    if ( $val !== null && isset( $map[ $opt ] ) ) {
      $payload[ $map[ $opt ] ] = (float) $val;
    }
  }
  // SERP result caps so API returns same max counts as plugin
  if ( function_exists( 'fw_si_get_serp_result_caps' ) ) {
    $serp_caps = fw_si_get_serp_result_caps();
    $payload['content_cap'] = isset( $serp_caps['content_cap'] ) ? (int) $serp_caps['content_cap'] : 20;
    $payload['media_cap']   = isset( $serp_caps['media_cap'] ) ? (int) $serp_caps['media_cap'] : 36;
    $payload['product_cap'] = isset( $serp_caps['product_cap'] ) ? (int) $serp_caps['product_cap'] : 8;
    $payload['flat_cap']    = isset( $serp_caps['flat_cap'] ) ? (int) $serp_caps['flat_cap'] : 64;
    if ( ! empty( $serp_caps['caps'] ) && is_array( $serp_caps['caps'] ) ) {
      $payload['serp_result_caps'] = $serp_caps['caps'];
    }
  }
  $payload['media_per_parent_cap'] = (int) get_option( 'fw_si_media_per_parent_cap', 4 );
  // All Tab Results: mode, checked types in display order, per-type maxes (serp_result_caps above).
  unset( $payload['serp_all'], $payload['serp_group_results'], $payload['allow_images_in_all'] );
  if ( function_exists( 'fw_si_get_all_tab_settings' ) ) {
    $all_tab = fw_si_get_all_tab_settings( 'serp' );
    $payload['serp_all_mode']  = $all_tab['mode'];
    $payload['serp_all_types'] = $all_tab['types'];
    // Predictive Search dropdown: null = same as the results page.
    $payload['live_all'] = null;
    if ( fw_si_all_tab_live_override_active() ) {
      $live_tab = fw_si_get_all_tab_settings( 'live' );
      $payload['live_all'] = [
        'mode'  => $live_tab['mode'],
        'types' => $live_tab['types'],
        'caps'  => $live_tab['caps'],
      ];
    }
  }
  // Enabled media types so API filters payload media same as plugin (py-2.1)
  $enabled_media = get_option( 'fw_si_enabled_media_types', [] );
  if ( ! is_array( $enabled_media ) || empty( $enabled_media ) ) {
    $enabled_media = function_exists( 'fw_si_media_types' ) ? fw_si_media_types() : [ 'image', 'pdf', 'document', 'video', 'audio', 'embed' ];
  }
  $payload['enabled_media_types'] = array_values( $enabled_media );
  // Image junk-name policy: API excludes unless user checks Include logo... (stored as include_*; invert for API).
  $payload['exclude_logo_icon_placeholder_named_media_assets'] = ! fw_si_get_include_logo_icon_placeholder_named_media();
  // Index post types (pages, posts, products) so API excludes unchecked types from payload
  $index_pt = function_exists( 'fw_si_config' ) ? fw_si_config( 'index_post_types', [ 'page', 'post', 'product' ] ) : [ 'page', 'post', 'product' ];
  if ( ! is_array( $index_pt ) || empty( $index_pt ) ) {
    $index_pt = [ 'page', 'post' ];
  }
  $payload['index_post_types'] = array_values( $index_pt );
  $payload['page_on_front'] = (int) get_option( 'page_on_front', 0 );
  $payload['inbound_links'] = function_exists( 'fw_si_inbound_links_enabled' ) && fw_si_inbound_links_enabled();
  // Smart 404: so API and plugin can align behavior
  $payload['smart_404_enabled'] = (bool) get_option( 'fw_si_smart_404_enabled', true );
  // Synonyms: so API has current map for query-time expansion without requiring reindex
  if ( function_exists( 'fw_si_get_synonym_map' ) ) {
    $synonym_map = fw_si_get_synonym_map();
    $payload['synonym_map'] = is_array( $synonym_map ) ? $synonym_map : [];
  } else {
    $payload['synonym_map'] = [];
  }
  // Variant Option Aliases (Ecommerce → WooCommerce): the search service turns typed words into checked filters
  // with them ("large" → L, "sandstone" → Tan). Saving that box pushes this config again.
  $payload['variant_alias_map'] = function_exists( 'fw_si_wc_get_variant_alias_map' ) ? (object) fw_si_wc_get_variant_alias_map() : (object) [];
  // Stop words: Intent → Words; API uses them during tokenization (index + query).
  $stop_raw = get_option( defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw', '' );
  $stop_raw = is_string( $stop_raw ) ? $stop_raw : '';
  // Empty matches what the settings screen shows: the plugin default list.
  if ( trim( $stop_raw ) === '' && defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ) {
    $stop_raw = FW_SI_DEFAULT_STOP_WORDS;
  }
  $stop_lines = array_filter( array_map( 'trim', explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $stop_raw ) ) ) );
  $payload['stop_words'] = array_values( array_unique( array_map( function ( $w ) {
    return strtolower( sanitize_text_field( $w ) );
  }, $stop_lines ) ) );
  // Short words keep/ignore (Intent → Words). Applied on the next full reindex when the API rebuilds the site list.
  $payload['short_words_keep']   = function_exists( 'fw_si_short_words_keep_list' ) ? fw_si_short_words_keep_list() : [];
  $payload['short_words_ignore'] = function_exists( 'fw_si_short_words_ignore_list' ) ? fw_si_short_words_ignore_list() : [];
  return $payload;
}

/**
 * POST query/index config to /v1/config. Requires site_id and base URL.
 *
 * Does not update the plugin-setup snapshot (GET/POST /v1/plugin-setup); that backup is refreshed by
 * “Upload Settings Configuration”, the hourly cron, or explicitly after Download applies (see remote-setup-sync).
 *
 * @param bool $clear_cache Whether to clear API query cache after successful push (default true).
 * @return array{ ok: bool, code: int, body: string, error: string }
 */
function fw_si_push_config_to_api( $clear_cache = true ) {
  $base = fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    return [ 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'Site ID is empty. Set it in Tools.' ];
  }
  $payload = fw_si_build_config_payload_for_api();
  $url = $base . '/v1/config';
  $config_encoded = wp_json_encode( [ 'payload' => $payload ] );
  $config_headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $config_headers = fw_si_merge_hmac_headers( $config_headers, 'POST', $url, $config_encoded );
  }
  $response = wp_remote_post(
    $url,
    [
      'timeout' => 15,
      'headers' => $config_headers,
      'body'    => $config_encoded,
    ]
  );
  if ( is_wp_error( $response ) ) {
    return [ 'ok' => false, 'code' => 0, 'body' => '', 'error' => $response->get_error_message() ];
  }
  $code = wp_remote_retrieve_response_code( $response );
  $body = wp_remote_retrieve_body( $response );
  $ok = $code >= 200 && $code < 300;
  if ( $ok && $clear_cache ) {
    fw_si_clear_api_query_cache();
  }
  return [
    'ok'    => $ok,
    'code'  => $code,
    'body'  => $body,
    'error' => $ok ? '' : ( $body ?: 'HTTP ' . $code ),
  ];
}

/**
 * Clear all cached API query responses so the next search uses fresh API config/index.
 * Called after config push so synonym/config changes take effect immediately.
 *
 * Ranking multipliers affect every query, so this drops the whole search cache.
 * Uses delete_transient() first so object-cache hosts (Redis) actually drop entries;
 * SQL only catches leftovers still in wp_options.
 */
function fw_si_clear_api_query_cache() {
  $map = [];
  if ( defined( 'FW_SI_OPTION_QUERY_CACHE_MAP' ) ) {
    $raw = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
    if ( is_array( $raw ) ) {
      $map = $raw;
    }
  }
  foreach ( array_keys( $map ) as $cache_key ) {
    if ( is_string( $cache_key ) && $cache_key !== '' ) {
      delete_transient( $cache_key );
    }
  }

  global $wpdb;
  if ( $wpdb && isset( $wpdb->options ) ) {
    $like = $wpdb->esc_like( '_transient_fw_si_query_' ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete leftover API query transients after object-cache deletes.
    $wpdb->query( $wpdb->prepare( "DELETE FROM " . $wpdb->options . " WHERE option_name LIKE %s", $like ) );
    $like_timeout = $wpdb->esc_like( '_transient_timeout_fw_si_query_' ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( "DELETE FROM " . $wpdb->options . " WHERE option_name LIKE %s", $like_timeout ) );
  }

  if ( function_exists( 'fw_si_query_cache_clear_map' ) ) {
    fw_si_query_cache_clear_map();
  }
  if ( function_exists( 'fw_si_query_cache_clear_key_to_docs' ) ) {
    fw_si_query_cache_clear_key_to_docs();
  }
  if ( function_exists( 'fw_si_invalidate_top_tokens_cache' ) ) {
    fw_si_invalidate_top_tokens_cache();
  }
}

/**
 * Normalize Ranking > AI option (handles WP string "0"/"1").
 *
 * @param mixed $v Raw option value.
 */
function fw_si_ai_ranking_truthy( $v ): bool {
  if ( $v === null || $v === '' || $v === false ) {
    return false;
  }
  if ( is_bool( $v ) ) {
    return $v;
  }
  if ( is_numeric( $v ) ) {
    return ( (int) $v ) !== 0;
  }
  if ( is_string( $v ) ) {
    $low = strtolower( trim( $v ) );
    if ( in_array( $low, [ '0', 'false', 'no', 'off' ], true ) ) {
      return false;
    }
    if ( in_array( $low, [ '1', 'true', 'yes', 'on' ], true ) ) {
      return true;
    }
  }
  return ! empty( $v );
}

/**
 * Whether storefront / Predictive Search should allow AI ranking on the query API.
 * Default off. Harness callers can still pass options['ai'] explicitly.
 */
function fw_si_ai_ranking_enabled(): bool {
  $raw = get_option( 'fw_si_ai_ranking', '__default_off__' );
  if ( $raw === '__default_off__' ) {
    return false;
  }
  return fw_si_ai_ranking_truthy( $raw );
}

/**
 * Drop cached searches when AI ranking is toggled so Index vs AI does not stick.
 *
 * @param mixed $old_value Previous option value.
 * @param mixed $value     New option value.
 */
function fw_si_ai_ranking_option_updated( $old_value, $value ): void {
  // First save when option was missing: prior default is off.
  $before = ( $old_value === false || $old_value === null )
    ? false
    : fw_si_ai_ranking_truthy( $old_value );
  $after = fw_si_ai_ranking_truthy( $value );
  if ( $before === $after ) {
    return;
  }
  fw_si_clear_api_query_cache();
}
add_action( 'update_option_fw_si_ai_ranking', 'fw_si_ai_ranking_option_updated', 10, 2 );
