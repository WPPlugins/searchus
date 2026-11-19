<?php
/**
 * Ship-config: snapshot allowlisted WordPress options to API (POST /v1/plugin-setup),
 * restore after reinstall (GET /v1/plugin-setup), list peers (GET /v1/plugin-setup/sources),
 * and download from same-license domain (GET ?from_site=). Separate from POST /v1/config (query engine).
 *
 * Push uses a dense snapshot: every allowlisted key is sent with an explicit value (plugin defaults
 * when the option was never saved) so staging can overwrite prod scoring/multipliers. Environment-specific
 * keys (site id, API URL, env label, domain lock, sitemap URL, legacy exclude-logo option) are only sent when stored.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option names we never read, send, or apply (secrets, PII, usage-shaped keys).
 *
 * @return array<string, true>
 */
function fw_si_remote_setup_forbidden_map() {
	$map = array(
		'fw_si_signing_secret'            => true,
		'fw_si_signing_secret_domain'      => true,
		'fw_si_query_log'                  => true,
		'fw_si_license_key'                => true,
		'fw_si_license_plan'               => true,
		'fw_si_tier_url_cap'               => true,
		'fw_si_api_indexed_url_count'      => true,
		'fw_si_reindex_running'            => true,
		'fw_si_reindex_started_at'         => true,
		'fw_si_reindex_job_id'             => true,
		'fw_si_reindex_required'           => true,
		'fw_si_edit_session'               => true,
		'fw_si_dev_api_index_snapshot'     => true,
		'fw_si_last_api_index_doc_map'     => true,
		'fw_si_last_index_ineligible_stats' => true,
		'fw_si_last_index_capped_stats'    => true,
		'fw_si_last_full_reindex_at'       => true,
		'fw_si_last_delta_index_diagnostics' => true,
		'fw_si_last_index_push_diagnostics' => true,
		'fw_si_last_full_index_push_item_count' => true,
		'fw_si_query_cache_map'            => true,
		'fw_si_query_cache_key_to_docs'    => true,
		'fw_si_query_cache_doc_map'        => true,
		'fw_si_media_meta_map'             => true,
		'fw_si_caption_tracks_map'         => true,
		'fw_si_hero_image_map'             => true,
		'fw_si_crawl_queue'                => true,
		'fw_si_crawl_awaiting'             => true,
		'fw_si_crawl_recent'               => true,
		'fw_si_crawl_last_run'             => true,
		'fw_si_index_meta'                 => true,
		'fw_si_local_fetch_port'           => true,
		'fw_si_analytics_db_version'       => true,
		'fw_si_patch'                      => true,
		'fw_si_dev_tier'                   => true,
	);
	if ( defined( 'FW_SI_OPTION_LICENSE_KEY' ) ) {
		$map[ FW_SI_OPTION_LICENSE_KEY ] = true;
	}
	if ( defined( 'FW_SI_OPTION_LICENSE_PLAN' ) ) {
		$map[ FW_SI_OPTION_LICENSE_PLAN ] = true;
	}
	if ( defined( 'FW_SI_OPTION_SIGNING_SECRET' ) ) {
		$map[ FW_SI_OPTION_SIGNING_SECRET ] = true;
	}
	if ( defined( 'FW_SI_OPTION_SIGNING_SECRET_DOMAIN' ) ) {
		$map[ FW_SI_OPTION_SIGNING_SECRET_DOMAIN ] = true;
	}
	if ( defined( 'FW_SI_OPTION_QUERY_LOG' ) ) {
		$map[ FW_SI_OPTION_QUERY_LOG ] = true;
	}
	if ( defined( 'FW_SI_OPTION_QUERY_CACHE_MAP' ) ) {
		$map[ FW_SI_OPTION_QUERY_CACHE_MAP ] = true;
	}
	if ( defined( 'FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS' ) ) {
		$map[ FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS ] = true;
	}
	return $map;
}

/**
 * Allowlisted setup options (merchant configuration only).
 *
 * @return string[]
 */
function fw_si_remote_setup_allowlisted_option_names() {
	$sitemap = defined( 'FW_SI_OPTION_SITEMAP' ) ? FW_SI_OPTION_SITEMAP : 'fw_si_sitemap_url';
	$exclude_urls = defined( 'FW_SI_OPTION_EXCLUDE_URLS' ) ? FW_SI_OPTION_EXCLUDE_URLS : 'fw_si_exclude_urls_raw';
	$exclude_classes = defined( 'FW_SI_OPTION_EXCLUDE_CLASSES' ) ? FW_SI_OPTION_EXCLUDE_CLASSES : 'fw_si_exclude_classes';
	$exclude_ids = defined( 'FW_SI_OPTION_EXCLUDE_IDS' ) ? FW_SI_OPTION_EXCLUDE_IDS : 'fw_si_exclude_ids';
	$stop = defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw';

	$keys = array(
		$sitemap,
		$exclude_urls,
		$exclude_classes,
		$exclude_ids,
		$stop,
		'fw_si_config',
		'fw_si_multi_user_mode',
		'fw_si_intent_synonyms_raw',
		'fw_si_short_words_keep_raw',
		'fw_si_short_words_ignore_raw',
		'fw_si_wc_variant_aliases_raw',
		'fw_si_enable_media',
		'fw_si_include_logo_icon_placeholder_named_media',
		'fw_si_exclude_logo_icon_placeholder_named_media',
		'fw_si_enabled_media_types',
		'fw_si_include_video_closed_captions',
		'fw_si_include_pdf_body',
		'fw_si_include_document_body',
		'fw_si_media_per_parent_cap',
		'fw_si_rank_title',
		'fw_si_rank_body',
		'fw_si_rank_media',
		'fw_si_rank_h1',
		'fw_si_rank_h2',
		'fw_si_rank_h3plus',
		'fw_si_rank_emphasis',
		'fw_si_search_result_source',
		'fw_si_serp_template',
		'fw_si_smart_404_enabled',
		'fw_si_smart404_analytics_enabled',
		'fw_si_settings_locked',
		'fw_si_crawl_enabled',
		'fw_si_site_env_type',
		'fw_si_domain_locked',
		'fw_si_site_id',
		'fw_si_api_base_url',
		'fw_si_worker_base_url',
		'fw_si_fast_crawl_mode',
		'fw_si_result_control_pins',
		'fw_si_result_control_inserts',
		'fw_si_search_embeds',
		'fw_si_term_highlight',
	);
	// Literal key: must always ship (do not depend on FW_SI_OPTION_ANALYTICS_ENABLED being defined at allowlist build time).
	$keys[] = 'fw_si_analytics_enabled';
	if ( defined( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS' ) ) {
		$keys[] = FW_SI_OPTION_ANALYTICS_RETENTION_DAYS;
	}
	if ( defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) {
		$keys[] = FW_SI_OPTION_ANALYTICS_TIMEZONE;
	}
	$keys[] = 'fw_si_analytics_include_smart404';

	$keys = apply_filters( 'fw_si_remote_setup_allowlisted_options', $keys );
	$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
	return $keys;
}

/**
 * Options we never fabricate defaults for: tied to this WordPress install or legacy pairing.
 *
 * @return array<string, true>
 */
function fw_si_remote_setup_env_specific_option_map() {
	$sitemap = defined( 'FW_SI_OPTION_SITEMAP' ) ? FW_SI_OPTION_SITEMAP : 'fw_si_sitemap_url';
	$map     = array(
		'fw_si_site_id'                                  => true,
		'fw_si_api_site_binding'                         => true,
		'fw_si_api_base_url'                             => true,
		'fw_si_worker_base_url'                          => true,
		'fw_si_site_env_type'                            => true,
		'fw_si_domain_locked'                            => true,
		$sitemap                                         => true,
		'fw_si_exclude_logo_icon_placeholder_named_media' => true,
	);
	return $map;
}

/**
 * Option names stored only as top-level wp_options (Settings API), not inside the fw_si_config array.
 * If these appear inside fw_si_config in old snapshots, they are stale/wrong vs get_option — strip on export/apply.
 *
 * @return string[]
 */
function fw_si_remote_setup_media_suboptions_standalone_only() {
	return array(
		'fw_si_include_logo_icon_placeholder_named_media',
		'fw_si_include_video_closed_captions',
		'fw_si_include_pdf_body',
		'fw_si_include_document_body',
	);
}

/**
 * Coerce API/JSON values to bool for checkbox options (1, "1", "true", etc.).
 *
 * @param mixed $raw From JSON decode.
 * @return bool|null Null if not coercible.
 */
function fw_si_remote_setup_coerce_bool( $raw ) {
	if ( is_bool( $raw ) ) {
		return $raw;
	}
	if ( is_int( $raw ) || is_float( $raw ) ) {
		return ( (int) $raw ) !== 0;
	}
	if ( is_string( $raw ) ) {
		$low = strtolower( trim( $raw ) );
		if ( in_array( $low, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $low, array( '0', 'false', 'no', 'off', '' ), true ) ) {
			return false;
		}
	}
	return null;
}

/**
 * Re-apply media sub-options from snapshot after main apply loop so they win over any fw_si_config noise.
 * Logo / favicon include is handled separately (see fw_si_remote_setup_normalize_logo_placeholder_options).
 *
 * @param array<string, mixed> $options Raw payload options.
 */
function fw_si_remote_setup_apply_media_suboptions_from_payload( array $options ) {
	$allowed = array_flip( fw_si_remote_setup_allowlisted_option_names() );
	foreach ( fw_si_remote_setup_media_suboptions_standalone_only() as $name ) {
		if ( $name === 'fw_si_include_logo_icon_placeholder_named_media' ) {
			continue;
		}
		if ( ! array_key_exists( $name, $options ) || ! isset( $allowed[ $name ] ) ) {
			continue;
		}
		$b = fw_si_remote_setup_coerce_bool( $options[ $name ] );
		if ( $b === null ) {
			continue;
		}
		update_option( $name, $b, false );
		wp_cache_delete( $name, 'options' );
	}
}

/**
 * Resolve logo / favicon / placeholder “include in index” from the snapshot and sync the legacy exclude option.
 *
 * The admin UI uses fw_si_get_include_logo_icon_placeholder_named_media(), which prefers the include option
 * but falls back to legacy fw_si_exclude_logo_icon_placeholder_named_media. If apply skips or omits include
 * (JSON quirks, peer download skipping exclude write) those two can disagree and the checkbox flips randomly.
 *
 * @param array<string, mixed> $options Raw payload options.
 */
function fw_si_remote_setup_normalize_logo_placeholder_options( array $options ) {
	$inc     = 'fw_si_include_logo_icon_placeholder_named_media';
	$exc     = 'fw_si_exclude_logo_icon_placeholder_named_media';
	$allowed = array_flip( fw_si_remote_setup_allowlisted_option_names() );

	$include = null;
	if ( array_key_exists( $inc, $options ) && isset( $allowed[ $inc ] ) ) {
		$include = fw_si_remote_setup_coerce_bool( $options[ $inc ] );
	}
	if ( $include === null && array_key_exists( $exc, $options ) && isset( $allowed[ $exc ] ) ) {
		$ex = fw_si_remote_setup_coerce_bool( $options[ $exc ] );
		if ( $ex !== null ) {
			$include = ! $ex;
		}
	}

	if ( $include === null ) {
		return;
	}

	update_option( $inc, $include, false );
	wp_cache_delete( $inc, 'options' );
	update_option( $exc, ! $include, false );
	wp_cache_delete( $exc, 'options' );
}

/**
 * Effective fw_si_config for export (merged runtime values, same as fw_si_config() per key).
 *
 * @return array<string, mixed>
 */
function fw_si_remote_setup_effective_fw_si_config() {
	if ( ! function_exists( 'fw_si_config_defaults' ) || ! function_exists( 'fw_si_config' ) ) {
		return array();
	}
	$defaults = fw_si_config_defaults();
	$stored   = get_option( 'fw_si_config', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	$skip     = array_flip( fw_si_remote_setup_media_suboptions_standalone_only() );
	$keys     = array_keys( array_merge( $defaults, $stored ) );
	$out      = array();
	foreach ( $keys as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}
		if ( isset( $skip[ $key ] ) ) {
			continue;
		}
		$out[ $key ] = fw_si_config( $key );
	}
	ksort( $out );
	return $out;
}

/**
 * @return array<string, mixed>
 */
function fw_si_remote_setup_collect_options() {
	$forbidden = fw_si_remote_setup_forbidden_map();
	$out       = array();
	$absent    = '__FW_SI_REMOTE_SETUP_OPTION_ABSENT__';
	$env_only  = fw_si_remote_setup_env_specific_option_map();

	foreach ( fw_si_remote_setup_allowlisted_option_names() as $name ) {
		if ( isset( $forbidden[ $name ] ) ) {
			continue;
		}
		if ( strpos( $name, 'fw_si_' ) !== 0 ) {
			continue;
		}

		if ( isset( $env_only[ $name ] ) ) {
			$val = get_option( $name, $absent );
			if ( $val !== $absent ) {
				$out[ $name ] = $val;
			}
			continue;
		}

		if ( $name === 'fw_si_config' ) {
			$out[ $name ] = fw_si_remote_setup_effective_fw_si_config();
			continue;
		}

		if ( $name === 'fw_si_include_logo_icon_placeholder_named_media' ) {
			$out[ $name ] = function_exists( 'fw_si_get_include_logo_icon_placeholder_named_media' )
				? fw_si_get_include_logo_icon_placeholder_named_media()
				: (bool) get_option( $name, false );
			continue;
		}

		if ( in_array( $name, array( 'fw_si_include_video_closed_captions', 'fw_si_include_pdf_body', 'fw_si_include_document_body' ), true ) ) {
			$val = get_option( $name, $absent );
			if ( $val === $absent ) {
				if ( function_exists( 'fw_si_get_setting_default' ) ) {
					$def = fw_si_get_setting_default( $name );
					if ( $def !== null ) {
						$out[ $name ] = (bool) $def;
					}
				}
			} else {
				$out[ $name ] = ! empty( $val ) && $val !== '0' && $val !== 0;
			}
			continue;
		}

		$val = get_option( $name, $absent );
		if ( $val === $absent ) {
			if ( function_exists( 'fw_si_get_setting_default' ) ) {
				$def = fw_si_get_setting_default( $name );
				if ( $def !== null ) {
					$out[ $name ] = $def;
				}
			}
		} else {
			$out[ $name ] = $val;
		}
	}

	return $out;
}

/**
 * @param array<string, mixed> $options From API JSON.
 * @param bool                 $from_other_domain When true (download from another license slot), skip env-specific options so site id, API URL, lock, sitemap URL, etc. stay local.
 * @return array{ applied: int, skipped_peer: int } applied = options written; skipped_peer = allowlisted keys present in payload but skipped because this site must keep its own (only when from_other_domain).
 */
function fw_si_remote_setup_apply_options( array $options, $from_other_domain = false ) {
	$forbidden = fw_si_remote_setup_forbidden_map();
	$allowed   = array_flip( fw_si_remote_setup_allowlisted_option_names() );
	$skip_env  = ( $from_other_domain && function_exists( 'fw_si_remote_setup_env_specific_option_map' ) )
		? fw_si_remote_setup_env_specific_option_map()
		: array();
	$count        = 0;
	$skipped_peer = 0;
	$GLOBALS['fw_si_remote_setup_applying'] = true;
	try {
		$strip_from_config = array_flip( fw_si_remote_setup_media_suboptions_standalone_only() );
		foreach ( $options as $name => $value ) {
			if ( ! is_string( $name ) || strpos( $name, 'fw_si_' ) !== 0 ) {
				continue;
			}
			if ( isset( $forbidden[ $name ] ) || ! isset( $allowed[ $name ] ) ) {
				continue;
			}
			if ( isset( $skip_env[ $name ] ) ) {
				++$skipped_peer;
				continue;
			}
			if ( $name === 'fw_si_config' && is_array( $value ) ) {
				foreach ( array_keys( $strip_from_config ) as $sub ) {
					unset( $value[ $sub ] );
				}
			}
			// Main SERP analytics opt-in: normalize to '1'/'0' (matches register_setting + fw_si_analytics_opt_in_enabled).
			if ( $name === 'fw_si_analytics_enabled' ) {
				$b = fw_si_remote_setup_coerce_bool( $value );
				if ( $b !== null ) {
					$value = $b ? '1' : '0';
				} elseif ( function_exists( 'fw_si_analytics_opt_in_enabled' ) ) {
					$value = fw_si_analytics_opt_in_enabled( $value ) ? '1' : '0';
				} else {
					$value = '0';
				}
			}
			if ( $name === 'fw_si_smart404_analytics_enabled' ) {
				$b = fw_si_remote_setup_coerce_bool( $value );
				if ( $b !== null ) {
					$value = $b;
				}
			}
			// Never replace a non-empty local embeds list with empty from a stale/peer snapshot.
			if ( $name === 'fw_si_search_embeds' && function_exists( 'fw_si_search_embeds_count_raw' ) ) {
				$incoming_n = fw_si_search_embeds_count_raw( $value );
				$local_n    = fw_si_search_embeds_count_raw( get_option( 'fw_si_search_embeds', [] ) );
				if ( $incoming_n === 0 && $local_n > 0 ) {
					continue;
				}
			}
			update_option( $name, $value, false );
			wp_cache_delete( $name, 'options' );
			++$count;
		}
		fw_si_remote_setup_apply_media_suboptions_from_payload( $options );
		fw_si_remote_setup_normalize_logo_placeholder_options( $options );
	} finally {
		$GLOBALS['fw_si_remote_setup_applying'] = false;
	}
	return array(
		'applied'        => $count,
		'skipped_peer'   => $skipped_peer,
	);
}

/**
 * Turn API error bodies (often JSON with "detail") into a short string for admin messages.
 *
 * @param string $body Raw response body.
 * @param int    $code HTTP status code.
 * @return string
 */
function fw_si_remote_setup_format_api_error( $body, $code ) {
	$fallback = 'HTTP ' . (int) $code;
	if ( ! is_string( $body ) || $body === '' ) {
		return $fallback;
	}
	$trim = trim( $body );
	$data = json_decode( $trim, true );
	if ( is_array( $data ) ) {
		if ( isset( $data['detail'] ) && is_string( $data['detail'] ) && $data['detail'] !== '' ) {
			return $data['detail'];
		}
		if ( isset( $data['message'] ) && is_string( $data['message'] ) && $data['message'] !== '' ) {
			return $data['message'];
		}
	}
	if ( strlen( $trim ) > 220 ) {
		return $fallback;
	}
	return $trim;
}

/**
 * Push allowlisted options to API.
 *
 * @param bool $skip_if_unchanged Hourly cron skips the upload when this snapshot was already saved.
 * @return array{ ok: bool, code: int, body: string, error: string, keys: int }
 */
function fw_si_remote_setup_push_to_api( $skip_if_unchanged = false ) {
	$base    = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $base === '' || $site_id === '' ) {
		return array( 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'Missing API base or site ID.', 'keys' => 0 );
	}
	if ( ! function_exists( 'fw_si_get_signing_secret' ) || fw_si_get_signing_secret() === '' ) {
		return array( 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'No signing secret.', 'keys' => 0 );
	}
	if ( function_exists( 'fw_si_is_license_activated' ) && ! fw_si_is_license_activated() ) {
		return array( 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'License not activated.', 'keys' => 0 );
	}

	$options = fw_si_remote_setup_collect_options();
	$body    = wp_json_encode( array( 'options' => $options ) );
	if ( ! is_string( $body ) ) {
		return array( 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'Encode failed.', 'keys' => 0 );
	}
	$hash = md5( $body );
	if ( $skip_if_unchanged && hash_equals( (string) get_option( 'fw_si_remote_setup_pushed_hash', '' ), $hash ) ) {
		return array( 'ok' => true, 'code' => 0, 'body' => '', 'error' => '', 'keys' => count( $options ) );
	}
	$max = 9 * 1024 * 1024;
	if ( strlen( $body ) > $max ) {
		fw_si_plugin_diagnostic_log( '[FW_SI] remote_setup: payload too large, skip push.' );
		return array( 'ok' => false, 'code' => 0, 'body' => '', 'error' => 'Payload too large.', 'keys' => 0 );
	}

	$url     = rtrim( $base, '/' ) . '/v1/plugin-setup';
	$headers = array(
		'Content-Type' => 'application/json',
		'X-Site-ID'    => $site_id,
	);
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $body );
	}
	$response = wp_remote_post(
		$url,
		array(
			'timeout' => 30,
			'headers' => $headers,
			'body'    => $body,
		)
	);
	if ( is_wp_error( $response ) ) {
		return array(
			'ok'    => false,
			'code'  => 0,
			'body'  => '',
			'error' => $response->get_error_message(),
			'keys'  => count( $options ),
		);
	}
	$code      = wp_remote_retrieve_response_code( $response );
	$resp_body = wp_remote_retrieve_body( $response );
	$ok        = $code >= 200 && $code < 300;
	if ( $ok ) {
		update_option( 'fw_si_remote_setup_pushed_hash', $hash, false );
	}
	return array(
		'ok'    => $ok,
		'code'  => $code,
		'body'  => is_string( $resp_body ) ? $resp_body : '',
		'error' => $ok ? '' : fw_si_remote_setup_format_api_error( is_string( $resp_body ) ? $resp_body : '', $code ),
		'keys'  => count( $options ),
	);
}

/**
 * List other license slots that have a saved setup snapshot (GET /v1/plugin-setup/sources).
 *
 * @return array{ ok: bool, sources: list<array<string,mixed>>, error: string }
 */
function fw_si_remote_setup_fetch_sources_from_api() {
	$base    = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $base === '' || $site_id === '' ) {
		return array( 'ok' => false, 'sources' => array(), 'error' => __( 'Missing API base or site ID.', 'searchus' ) );
	}
	if ( ! function_exists( 'fw_si_get_signing_secret' ) || fw_si_get_signing_secret() === '' ) {
		return array( 'ok' => false, 'sources' => array(), 'error' => __( 'No signing secret.', 'searchus' ) );
	}
	if ( function_exists( 'fw_si_is_license_activated' ) && ! fw_si_is_license_activated() ) {
		return array( 'ok' => false, 'sources' => array(), 'error' => __( 'License not activated.', 'searchus' ) );
	}

	$url     = rtrim( $base, '/' ) . '/v1/plugin-setup/sources';
	$headers = array( 'X-Site-ID' => $site_id );
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'GET', $url, '' );
	}
	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 30,
			'headers' => $headers,
		)
	);
	if ( is_wp_error( $response ) ) {
		return array( 'ok' => false, 'sources' => array(), 'error' => $response->get_error_message() );
	}
	$code = wp_remote_retrieve_response_code( $response );
	$body = wp_remote_retrieve_body( $response );
	if ( $code < 200 || $code >= 300 ) {
		return array(
			'ok'      => false,
			'sources' => array(),
			'error'   => fw_si_remote_setup_format_api_error( is_string( $body ) ? $body : '', $code ),
		);
	}
	$data = is_string( $body ) && $body !== '' ? json_decode( $body, true ) : null;
	// API must return sources as a JSON array; null (legacy bug) or missing key → treat as empty list.
	$sources_raw = null;
	if ( is_array( $data ) && array_key_exists( 'sources', $data ) ) {
		$sources_raw = $data['sources'];
	}
	if ( ! is_array( $sources_raw ) ) {
		return array( 'ok' => true, 'sources' => array(), 'error' => '' );
	}
	return array( 'ok' => true, 'sources' => array_values( $sources_raw ), 'error' => '' );
}

/**
 * Fetch setup snapshot from API and apply allowlisted keys.
 *
 * @param string $source_site_id Empty = this site's snapshot. Non-empty = same-license peer (GET ?from_site=).
 * @return array{ ok: bool, applied: int, skipped_peer: int, error: string }
 */
function fw_si_remote_setup_pull_from_api( $source_site_id = '' ) {
	$base    = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $base === '' || $site_id === '' ) {
		return array( 'ok' => false, 'applied' => 0, 'skipped_peer' => 0, 'error' => 'Missing API base or site ID.' );
	}
	if ( ! function_exists( 'fw_si_get_signing_secret' ) || fw_si_get_signing_secret() === '' ) {
		return array( 'ok' => false, 'applied' => 0, 'skipped_peer' => 0, 'error' => 'No signing secret.' );
	}

	$from_peer = is_string( $source_site_id ) && $source_site_id !== '';
	$url       = rtrim( $base, '/' ) . '/v1/plugin-setup';
	if ( $from_peer ) {
		$url .= '?from_site=' . rawurlencode( $source_site_id );
	}
	$headers = array( 'X-Site-ID' => $site_id );
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'GET', $url, '' );
	}
	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 30,
			'headers' => $headers,
		)
	);
	if ( is_wp_error( $response ) ) {
		return array( 'ok' => false, 'applied' => 0, 'skipped_peer' => 0, 'error' => $response->get_error_message() );
	}
	$code = wp_remote_retrieve_response_code( $response );
	$body = wp_remote_retrieve_body( $response );
	if ( $code < 200 || $code >= 300 ) {
		return array(
			'ok'           => false,
			'applied'      => 0,
			'skipped_peer' => 0,
			'error'        => fw_si_remote_setup_format_api_error( is_string( $body ) ? $body : '', $code ),
		);
	}
	$data = is_string( $body ) && $body !== '' ? json_decode( $body, true ) : null;
	if ( ! is_array( $data ) || ! isset( $data['options'] ) || ! is_array( $data['options'] ) ) {
		return array( 'ok' => true, 'applied' => 0, 'skipped_peer' => 0, 'error' => '' );
	}
	$result  = fw_si_remote_setup_apply_options( $data['options'], $from_peer );
	$applied = isset( $result['applied'] ) ? (int) $result['applied'] : 0;
	$skipped = isset( $result['skipped_peer'] ) ? (int) $result['skipped_peer'] : 0;
	if ( $applied > 0 && function_exists( 'fw_si_push_config_to_api' ) ) {
		fw_si_push_config_to_api( true );
	}
	// Reconcile API plugin-setup backup with the restored options (not done on ordinary /v1/config saves).
	if ( $applied > 0 && function_exists( 'fw_si_remote_setup_push_to_api' ) ) {
		fw_si_remote_setup_push_to_api();
	}
	if ( $applied > 0 && function_exists( 'fw_si_clear_api_query_cache' ) ) {
		fw_si_clear_api_query_cache();
	}
	// Persistent object cache (e.g. Kinsta) can keep stale options until flushed; admin UI reads options on full page load.
	if ( $applied > 0 && function_exists( 'wp_cache_flush' ) ) {
		wp_cache_flush();
	}
	return array( 'ok' => true, 'applied' => $applied, 'skipped_peer' => $skipped, 'error' => '' );
}

/**
 * After license activation AJAX: restore saved setup from API (same site_id / domain keeps snapshot).
 */
function fw_si_remote_setup_try_pull_after_activation() {
	if ( ! function_exists( 'fw_si_get_signing_secret' ) || fw_si_get_signing_secret() === '' ) {
		return;
	}
	fw_si_remote_setup_pull_from_api();
}

/**
 * @return bool
 */
function fw_si_remote_setup_cron_should_run() {
	if ( ! function_exists( 'fw_si_is_license_activated' ) || ! fw_si_is_license_activated() ) {
		return false;
	}
	if ( ! function_exists( 'fw_si_get_signing_secret' ) || fw_si_get_signing_secret() === '' ) {
		return false;
	}
	return true;
}

/**
 * Schedule hourly snapshot when licensed; clear when not.
 */
function fw_si_maybe_schedule_plugin_setup_cron() {
	$hook = 'fw_si_plugin_setup_cron_tick';
	if ( wp_next_scheduled( $hook ) ) {
		if ( ! fw_si_remote_setup_cron_should_run() ) {
			wp_clear_scheduled_hook( $hook );
		}
		return;
	}
	if ( ! fw_si_remote_setup_cron_should_run() ) {
		return;
	}
	wp_schedule_event( time() + 120, 'hourly', $hook );
}

/**
 * Cron callback: push setup snapshot.
 */
function fw_si_plugin_setup_cron_tick_run() {
	if ( ! fw_si_remote_setup_cron_should_run() ) {
		return;
	}
	fw_si_remote_setup_push_to_api( true );
}

add_action( 'init', 'fw_si_maybe_schedule_plugin_setup_cron', 35 );
add_action( 'fw_si_plugin_setup_cron_tick', 'fw_si_plugin_setup_cron_tick_run' );

/**
 * One backup pull after redirect from activate / restore (reinstall + same domain).
 */
add_action(
	'admin_init',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin GET flag after activation redirect; pull is idempotent and gated by transient.
		if ( ! isset( $_GET['fw_activated'] ) ) {
			return;
		}
		$site = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
		if ( $site === '' ) {
			return;
		}
		$tkey = 'fw_si_rs_pull_' . md5( $site );
		if ( get_transient( $tkey ) ) {
			return;
		}
		if ( ! function_exists( 'fw_si_remote_setup_pull_from_api' ) ) {
			return;
		}
		fw_si_remote_setup_pull_from_api();
		set_transient( $tkey, '1', 300 );
	},
	35
);

register_deactivation_hook(
	FW_SI_PLUGIN_DIR . '/fw-search-indexer.php',
	function () {
		wp_clear_scheduled_hook( 'fw_si_plugin_setup_cron_tick' );
	}
);
