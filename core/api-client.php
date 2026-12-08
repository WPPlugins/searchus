<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Index classification debug lines: same gate as fw_si_debug_plugin_log_enabled() (tier.php, Ship-001).
 *
 * @return bool
 */
function fw_si_debug_index_classification_enabled() {
  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) ) {
    return fw_si_debug_plugin_log_enabled();
  }
  return defined( 'FW_SI_DIAGNOSTIC_LOG' ) && FW_SI_DIAGNOSTIC_LOG;
}

/**
 * Gate SearchUs API / reindex / query diagnostic error_log lines (Ship-001). Alias of fw_si_debug_plugin_log_enabled().
 *
 * @return bool
 */
function fw_si_debug_api_http_log_enabled() {
  return fw_si_debug_index_classification_enabled();
}

/**
 * One-line JSON for Fly / wp-content/debug.log (no secrets; ids/counts only).
 *
 * @param string               $event Short snake_case name.
 * @param array<string, mixed> $data  Scalars and small arrays only.
 */
function fw_si_debug_log_index_classification( $event, array $data = [] ) {
  if ( ! fw_si_debug_index_classification_enabled() ) {
    return;
  }
  $data['event'] = (string) $event;
  $data['ts']    = gmdate( 'c' );
  fw_si_plugin_diagnostic_log( '[FW_SI_INDEX_CLASSIFY] ' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
}

/**
 * Snapshot of raw HTTP JSON vs unwrapped blob immediately before persisting classification.
 *
 * @param string $push_endpoint v1/reindex | v1/index.
 * @param array  $api_blob      Unwrapped index-shaped response.
 * @param int    $items_sent_n  Documents in POST body.
 */
function fw_si_debug_log_index_push_classification_snapshot( $push_endpoint, array $api_blob, $items_sent_n ) {
  if ( ! fw_si_debug_index_classification_enabled() ) {
    return;
  }
  $raw = isset( $GLOBALS['fw_si_last_index_http_decoded'] ) && is_array( $GLOBALS['fw_si_last_index_http_decoded'] )
    ? $GLOBALS['fw_si_last_index_http_decoded']
    : null;
  $raw_keys = $raw ? array_values( array_slice( array_keys( $raw ), 0, 40 ) ) : [];
  $path     = ( $raw && function_exists( 'fw_si_diag_find_ineligible_path' ) )
    ? fw_si_diag_find_ineligible_path( $raw )
    : null;
  $blob_keys = array_values( array_slice( array_keys( $api_blob ), 0, 40 ) );
  $diag      = function_exists( 'fw_si_diag_ineligible_counts_from_blob' )
    ? fw_si_diag_ineligible_counts_from_blob( $api_blob )
    : [];
  $in_meaningful = false;
  if ( array_key_exists( 'ineligible', $api_blob ) && is_array( $api_blob['ineligible'] )
    && function_exists( 'fw_si_api_ineligible_stats_has_meaningful_data' ) ) {
    $in_meaningful = fw_si_api_ineligible_stats_has_meaningful_data( $api_blob['ineligible'] );
  }
  $ic = ( array_key_exists( 'index_capped', $api_blob ) && is_array( $api_blob['index_capped'] ) )
    ? $api_blob['index_capped']
    : null;
  $ic_snap = null;
  if ( is_array( $ic ) ) {
    $ic_snap = [
      'entries_n' => ( ! empty( $ic['entries'] ) && is_array( $ic['entries'] ) ) ? count( $ic['entries'] ) : 0,
      'ids_n'     => ( ! empty( $ic['ids'] ) && is_array( $ic['ids'] ) ) ? count( $ic['ids'] ) : 0,
      'count'     => array_key_exists( 'count', $ic ) ? (int) $ic['count'] : 0,
    ];
  }
  fw_si_debug_log_index_classification(
    'push_blob_snapshot',
    [
      'endpoint'                     => (string) $push_endpoint,
      'items_sent_n'                 => (int) $items_sent_n,
      'raw_top_keys'                 => $raw_keys,
      'raw_ineligible_key_path'      => $path,
      'unwrapped_top_keys'           => $blob_keys,
      'doc_content_n'                => isset( $api_blob['content'] ) && is_array( $api_blob['content'] ) ? count( $api_blob['content'] ) : 0,
      'doc_media_n'                  => isset( $api_blob['media'] ) && is_array( $api_blob['media'] ) ? count( $api_blob['media'] ) : 0,
      'doc_product_n'                => isset( $api_blob['product'] ) && is_array( $api_blob['product'] ) ? count( $api_blob['product'] ) : 0,
      'blob_has_index_capped_array'  => is_array( $ic ),
      'blob_ineligible_key_exists'   => array_key_exists( 'ineligible', $api_blob ),
      'blob_ineligible_is_array'     => array_key_exists( 'ineligible', $api_blob ) && is_array( $api_blob['ineligible'] ),
      'blob_ineligible_meaningful'   => $in_meaningful,
      'diag_ineligible_unwrapped'    => $diag,
      'index_capped_shape'           => $ic_snap,
    ]
  );
}

/**
 * Count documents in an API index blob (content + media + product keys).
 *
 * @param array $blob Decoded JSON from POST /v1/index or /v1/reindex.
 * @return int
 */
function fw_si_count_urls_in_api_blob( array $blob ) {
  $c = isset( $blob['content'] ) && is_array( $blob['content'] ) ? count( $blob['content'] ) : 0;
  $m = isset( $blob['media'] ) && is_array( $blob['media'] ) ? count( $blob['media'] ) : 0;
  $p = isset( $blob['product'] ) && is_array( $blob['product'] ) ? count( $blob['product'] ) : 0;
  return $c + $m + $p;
}

/**
 * Gateways often wrap the index blob (e.g. { "payload": { "content": ..., "ineligible": ... } }).
 * Without unwrapping, the plugin never sees top-level `ineligible` and bulk “at cap” reasons overwrite per-URL truth.
 *
 * @param mixed $decoded Value from json_decode( ..., true ).
 * @return array|null Index-shaped array, or null if not usable.
 */
function fw_si_unwrap_api_index_blob( $decoded ) {
  if ( ! is_array( $decoded ) ) {
    return null;
  }
  if (
    isset( $decoded['token_map'] ) || isset( $decoded['content'] ) || isset( $decoded['ineligible'] )
    || isset( $decoded['index_capped'] )
    || isset( $decoded['media'] ) || isset( $decoded['product'] )
  ) {
    return $decoded;
  }
  foreach ( array( 'payload', 'data', 'index', 'result', 'body' ) as $key ) {
    if ( empty( $decoded[ $key ] ) || ! is_array( $decoded[ $key ] ) ) {
      continue;
    }
    $inner = $decoded[ $key ];
    if (
      isset( $inner['token_map'] ) || isset( $inner['content'] ) || isset( $inner['ineligible'] )
      || isset( $inner['index_capped'] )
      || isset( $inner['media'] ) || isset( $inner['product'] )
    ) {
      // Some gateways put `ineligible` / `index_capped` on the wrapper only; peeling the inner blob drops them.
      foreach ( array( 'ineligible', 'index_capped' ) as $meta_key ) {
        $inner_has = array_key_exists( $meta_key, $inner ) && is_array( $inner[ $meta_key ] );
        if ( ! $inner_has && array_key_exists( $meta_key, $decoded ) && is_array( $decoded[ $meta_key ] ) ) {
          $inner[ $meta_key ] = $decoded[ $meta_key ];
        }
      }
      return $inner;
    }
  }
  return $decoded;
}

/**
 * Resolve `ineligible` stats for persistence when the unwrapped index blob is ambiguous.
 *
 * Bug fix: PHP `isset( $blob['ineligible'] )` is false when JSON had `"ineligible": null` or the key
 * was dropped next to a present `index_capped`. The old code then stored a fake empty ineligible row
 * (count 0), hiding real API classifications and breaking 675 − indexed = capped + ineligible arithmetic.
 *
 * @param array $unwrapped_blob Output of fw_si_unwrap_api_index_blob().
 * @return array|null Ineligible stats array (count, ids, entries), or null if not found anywhere.
 */
function fw_si_api_ineligible_stats_has_meaningful_data( array $in ): bool {
  return ( ! empty( $in['entries'] ) && is_array( $in['entries'] ) )
    || ( ! empty( $in['ids'] ) && is_array( $in['ids'] ) )
    || ( array_key_exists( 'count', $in ) && (int) $in['count'] > 0 );
}

function fw_si_deep_find_ineligible_stats_in_tree( $node, $depth = 0 ) {
  if ( $depth > 12 || ! is_array( $node ) ) {
    return null;
  }
  if ( array_key_exists( 'ineligible', $node ) && is_array( $node['ineligible'] ) ) {
    $in = $node['ineligible'];
    if ( fw_si_api_ineligible_stats_has_meaningful_data( $in ) ) {
      return $in;
    }
  }
  foreach ( $node as $child ) {
    if ( ! is_array( $child ) ) {
      continue;
    }
    $found = fw_si_deep_find_ineligible_stats_in_tree( $child, $depth + 1 );
    if ( $found !== null ) {
      return $found;
    }
  }
  return null;
}

function fw_si_resolve_ineligible_stats_from_api_response( array $unwrapped_blob ) {
  if ( array_key_exists( 'ineligible', $unwrapped_blob ) && is_array( $unwrapped_blob['ineligible'] )
    && fw_si_api_ineligible_stats_has_meaningful_data( $unwrapped_blob['ineligible'] ) ) {
    return $unwrapped_blob['ineligible'];
  }
  $raw = isset( $GLOBALS['fw_si_last_index_http_decoded'] ) && is_array( $GLOBALS['fw_si_last_index_http_decoded'] )
    ? $GLOBALS['fw_si_last_index_http_decoded']
    : null;
  if ( $raw === null ) {
    return null;
  }
  $trees = array( $raw );
  $again = fw_si_unwrap_api_index_blob( $raw );
  if ( is_array( $again ) ) {
    $trees[] = $again;
  }
  foreach ( $trees as $tree ) {
    if ( ! is_array( $tree ) ) {
      continue;
    }
    if ( array_key_exists( 'ineligible', $tree ) && is_array( $tree['ineligible'] )
      && fw_si_api_ineligible_stats_has_meaningful_data( $tree['ineligible'] ) ) {
      return $tree['ineligible'];
    }
    foreach ( array( 'payload', 'data', 'index', 'result', 'body' ) as $k ) {
      if ( ! isset( $tree[ $k ] ) || ! is_array( $tree[ $k ] ) ) {
        continue;
      }
      $inner = $tree[ $k ];
      if ( array_key_exists( 'ineligible', $inner ) && is_array( $inner['ineligible'] )
        && fw_si_api_ineligible_stats_has_meaningful_data( $inner['ineligible'] ) ) {
        return $inner['ineligible'];
      }
    }
  }
  $deep = fw_si_deep_find_ineligible_stats_in_tree( $raw );
  if ( $deep !== null ) {
    return $deep;
  }
  if ( is_array( $again ) ) {
    $deep2 = fw_si_deep_find_ineligible_stats_in_tree( $again );
    if ( $deep2 !== null ) {
      return $deep2;
    }
  }
  if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
    fw_si_debug_log_index_classification(
      'ineligible_resolver_gave_up',
      [
        'had_raw_global'     => isset( $GLOBALS['fw_si_last_index_http_decoded'] ) && is_array( $GLOBALS['fw_si_last_index_http_decoded'] ),
        'unwrapped_keys'     => array_values( array_slice( array_keys( $unwrapped_blob ), 0, 20 ) ),
        'deep_scan_tried'    => true,
      ]
    );
  }
  return null;
}

/**
 * Where an `ineligible` key appears in a decoded JSON tree (admin diagnostics only).
 *
 * @param array  $arr   Decoded JSON (assoc).
 * @param string $prefix Path prefix for recursion.
 * @param int    $depth  Guard depth.
 * @return string|null e.g. "(root)", "payload", "data.index"; null if not found.
 */
function fw_si_diag_find_ineligible_path( array $arr, $prefix = '', $depth = 0 ) {
  if ( $depth > 8 ) {
    return null;
  }
  if ( array_key_exists( 'ineligible', $arr ) ) {
    return $prefix === '' ? '(root)' : $prefix;
  }
  foreach ( array( 'payload', 'data', 'index', 'result', 'body' ) as $k ) {
    if ( ! empty( $arr[ $k ] ) && is_array( $arr[ $k ] ) ) {
      $next = $prefix === '' ? $k : $prefix . '.' . $k;
      $found = fw_si_diag_find_ineligible_path( $arr[ $k ], $next, $depth + 1 );
      if ( $found !== null ) {
        return $found;
      }
    }
  }
  return null;
}

/**
 * Counts from unwrapped blob `ineligible` (admin diagnostics).
 *
 * @param array $blob Unwrapped index response.
 * @return array{count: int, ids_n: int, entries_n: int}
 */
function fw_si_diag_ineligible_counts_from_blob( array $blob ) {
  $out = array(
    'count'     => 0,
    'ids_n'     => 0,
    'entries_n' => 0,
  );
  if ( empty( $blob['ineligible'] ) || ! is_array( $blob['ineligible'] ) ) {
    return $out;
  }
  $in = $blob['ineligible'];
  if ( isset( $in['count'] ) ) {
    $out['count'] = max( 0, (int) $in['count'] );
  }
  if ( ! empty( $in['ids'] ) && is_array( $in['ids'] ) ) {
    $out['ids_n'] = count( $in['ids'] );
  }
  if ( ! empty( $in['entries'] ) && is_array( $in['entries'] ) ) {
    $out['entries_n'] = count( $in['entries'] );
  }
  if ( $out['count'] === 0 && $out['ids_n'] > 0 ) {
    $out['count'] = $out['ids_n'];
  }
  return $out;
}

/**
 * After a successful index push: store compact facts for Tools → not-indexed JSON troubleshooting.
 *
 * @param string     $endpoint       v1/reindex or v1/index.
 * @param array|null $raw_decoded    json_decode of HTTP body before unwrap (may equal blob).
 * @param array      $unwrapped_blob Blob passed to persist + apply_ineligible.
 */
function fw_si_record_index_push_diagnostics( $endpoint, $raw_decoded, array $unwrapped_blob ) {
  $opt = 'fw_si_last_index_push_diagnostics';
  $raw_keys = is_array( $raw_decoded ) ? array_values( array_slice( array_keys( $raw_decoded ), 0, 40 ) ) : array();
  $path     = is_array( $raw_decoded ) ? fw_si_diag_find_ineligible_path( $raw_decoded ) : null;
  $blob_keys = array_values( array_slice( array_keys( $unwrapped_blob ), 0, 35 ) );
  $bc        = fw_si_diag_ineligible_counts_from_blob( $unwrapped_blob );
  $sample_ids = array();
  if ( ! empty( $unwrapped_blob['ineligible']['ids'] ) && is_array( $unwrapped_blob['ineligible']['ids'] ) ) {
    foreach ( array_slice( $unwrapped_blob['ineligible']['ids'], 0, 20 ) as $sid ) {
      $sample_ids[] = (string) $sid;
    }
  }
  $inel_row = get_option( 'fw_si_last_index_ineligible_stats', null );
  $persist_n   = 0;
  $persist_ent = 0;
  if ( is_array( $inel_row ) ) {
    if ( isset( $inel_row['count'] ) ) {
      $persist_n = max( 0, (int) $inel_row['count'] );
    }
    if ( ! empty( $inel_row['entries'] ) && is_array( $inel_row['entries'] ) ) {
      $persist_ent = count( $inel_row['entries'] );
    }
    if ( $persist_n === 0 && ! empty( $inel_row['ids'] ) && is_array( $inel_row['ids'] ) ) {
      $persist_n = count( $inel_row['ids'] );
    }
  }
  $row = array(
    'recorded_at'              => time(),
    'recorded_at_readable'     => gmdate( 'c', time() ),
    'push_succeeded'           => true,
    'endpoint'                 => (string) $endpoint,
    'raw_top_level_keys'       => $raw_keys,
    'ineligible_path_in_raw'   => $path,
    'unwrapped_top_level_keys' => $blob_keys,
    'blob_ineligible_count'    => $bc['count'],
    'blob_ineligible_ids_n'    => $bc['ids_n'],
    'blob_ineligible_entries_n'=> $bc['entries_n'],
    'sample_ineligible_ids'    => $sample_ids,
    'persisted_ineligible_count_after_apply' => $persist_n,
    'persisted_entries_n'      => $persist_ent,
    'unwrap_used_inner_layer'  => is_array( $raw_decoded )
      ? ( ! isset( $raw_decoded['content'] ) && ! isset( $raw_decoded['token_map'] )
        && ( isset( $unwrapped_blob['content'] ) || isset( $unwrapped_blob['token_map'] ) ) )
      : null,
    'how_to_read'              => 'If blob_ineligible_count > 0 but persisted_* is 0, apply_ineligible or option storage failed. If ineligible_path_in_raw is not (root) but unwrapped keys include ineligible, unwrap is working. export_json is rebuilt on every request (not a cached file).',
  );
  update_option( $opt, $row, false );
  wp_cache_delete( $opt, 'options' );
}

/**
 * Lightweight preflight: POST /v1/reindex with empty items (limit check runs before item validation).
 * For APIs without reindex_* on GET /v1/usage. Does not write push diagnostics.
 *
 * @return array{allowed:bool,retry_after_seconds:int,limit_code:string,message:string,source:string}|null Null on transport/unknown.
 */
function fw_si_probe_full_reindex_allowed_via_api() {
  $base    = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/reindex' ) : ( function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '' );
  $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $base === '' || $site_id === '' ) {
    return null;
  }
  $url          = rtrim( $base, '/' ) . '/v1/reindex';
  $encoded_body = wp_json_encode( array( 'items' => array() ) );
  $headers      = array(
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $encoded_body );
  }
  $response = wp_remote_post(
    $url,
    array(
      'timeout' => 20,
      'headers' => $headers,
      'body'    => $encoded_body,
    )
  );
  if ( is_wp_error( $response ) ) {
    return null;
  }
  $code     = (int) wp_remote_retrieve_response_code( $response );
  $res_body = wp_remote_retrieve_body( $response );
  if ( $code === 429 ) {
    $parsed = fw_si_parse_api_error_body_for_display( is_string( $res_body ) ? $res_body : '' );
    return array(
      'allowed'             => false,
      'retry_after_seconds' => $parsed['retry_after_seconds'],
      'limit_code'          => $parsed['code'],
      'message'             => $parsed['message'],
      'source'              => 'probe',
    );
  }
  if ( $code === 400 ) {
    return array(
      'allowed'             => true,
      'retry_after_seconds' => 0,
      'limit_code'          => '',
      'message'             => '',
      'source'              => 'probe',
    );
  }
  return null;
}

/**
 * Strip machine-readable cooldown suffix from API detail (plugin shows its own line).
 *
 * @param string $message API detail text.
 * @return string
 */
function fw_si_clean_api_detail_message_for_display( $message ) {
  $message = trim( (string) $message );
  if ( $message === '' ) {
    return '';
  }
  $message = preg_replace( '/\s*\.?\s*Next allowed in \d+ seconds\.?\s*/i', ' ', $message );
  $message = preg_replace( '/\s{2,}/', ' ', $message );
  return trim( $message, " \t\n\r\0\x0B." );
}

/**
 * Parse SearchUs API error JSON (or excerpt) for admin display.
 *
 * @param string $detail Response body or excerpt from fw_si_push_attempt_fail.
 * @return array{message:string,code:string,retry_after_seconds:int,upgrade_url:string}
 */
function fw_si_parse_api_error_body_for_display( $detail ) {
  $out = array(
    'message'              => '',
    'code'                 => '',
    'retry_after_seconds'  => 0,
    'upgrade_url'          => (string) apply_filters( 'fw_si_manage_subscription_url', 'https://searchus.io/account' ),
  );
  $detail = trim( (string) $detail );
  if ( $detail === '' ) {
    return $out;
  }

  $decoded = json_decode( $detail, true );
  if ( is_array( $decoded ) ) {
    if ( ! empty( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
      $out['message'] = $decoded['detail'];
    } elseif ( ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
      $out['message'] = $decoded['message'];
    }
    if ( ! empty( $decoded['code'] ) ) {
      $out['code'] = (string) $decoded['code'];
    }
    if ( isset( $decoded['retry_after_seconds'] ) ) {
      $out['retry_after_seconds'] = max( 0, (int) $decoded['retry_after_seconds'] );
    }
    if ( ! empty( $decoded['upgrade_url'] ) && is_string( $decoded['upgrade_url'] ) ) {
      $parsed_upgrade = esc_url_raw( $decoded['upgrade_url'] );
      if ( $parsed_upgrade !== '' ) {
        $out['upgrade_url'] = $parsed_upgrade;
      }
    }
    $out['message'] = fw_si_clean_api_detail_message_for_display( $out['message'] );
    return $out;
  }

  if ( preg_match( '/"detail"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $detail, $m ) ) {
    $out['message'] = stripcslashes( $m[1] );
  } else {
    $out['message'] = $detail;
  }
  if ( preg_match( '/"code"\s*:\s*"([^"]+)"/', $detail, $m ) ) {
    $out['code'] = $m[1];
  }
  if ( preg_match( '/"retry_after_seconds"\s*:\s*(\d+)/', $detail, $m ) ) {
    $out['retry_after_seconds'] = max( 0, (int) $m[1] );
  }

  $out['message'] = fw_si_clean_api_detail_message_for_display( $out['message'] );
  return $out;
}

/**
 * Human-readable cooldown duration for plan-limit errors.
 *
 * @param int $seconds retry_after_seconds from API.
 * @return string Empty when seconds <= 0.
 */
function fw_si_format_retry_after_seconds_for_display( $seconds ) {
  $seconds = max( 0, (int) $seconds );
  if ( $seconds <= 0 ) {
    return '';
  }
  if ( $seconds < 60 ) {
    return sprintf(
      /* translators: %d: seconds until retry is allowed */
      _n( '%d second', '%d seconds', $seconds, 'searchus' ),
      $seconds
    );
  }
  if ( $seconds < 3600 ) {
    $mins = (int) round( $seconds / 60 );
    return ( 1 === $mins )
      ? sprintf(
        /* translators: %d: minutes until retry is allowed */
        _x( '%d minute', 'retry countdown', 'searchus' ),
        $mins
      )
      : sprintf(
        /* translators: %d: minutes until retry is allowed */
        _x( '%d minutes', 'retry countdown', 'searchus' ),
        $mins
      );
  }
  $hours = (int) floor( $seconds / 3600 );
  $mins  = (int) round( ( $seconds % 3600 ) / 60 );
  if ( $mins > 0 ) {
    return sprintf(
      /* translators: 1: whole hours, 2: remaining minutes */
      __( '%1$d hours %2$d minutes', 'searchus' ),
      $hours,
      $mins
    );
  }
  return sprintf(
    /* translators: %d: hours until retry is allowed */
    _n( '%d hour', '%d hours', $hours, 'searchus' ),
    $hours
  );
}

/**
 * User-facing notice when local reindex finished but API push failed.
 *
 * @param array<string, mixed>|null $push_diag fw_si_last_index_push_diagnostics option value.
 * @return array{message:string,message_html:string,upgrade_url:string,limit_code:string}
 */
function fw_si_build_index_push_failure_admin_notice( $push_diag ) {
  $upgrade_url = (string) apply_filters( 'fw_si_manage_subscription_url', 'https://searchus.io/account' );
  $fallback    = __( 'SearchUs could not update your cloud index. Try again later or manage your plan on the SearchUs account site.', 'searchus' );

  if ( ! is_array( $push_diag ) ) {
    return fw_si_pack_index_push_failure_notice( $fallback, $upgrade_url, '' );
  }

  $attempts = isset( $push_diag['attempts'] ) && is_array( $push_diag['attempts'] ) ? $push_diag['attempts'] : array();
  $parsed   = null;
  foreach ( $attempts as $attempt ) {
    if ( ! is_array( $attempt ) || empty( $attempt['detail'] ) ) {
      continue;
    }
    $row = fw_si_parse_api_error_body_for_display( (string) $attempt['detail'] );
    if ( $row['message'] !== '' ) {
      $parsed = $row;
      break;
    }
  }

  if ( $parsed === null ) {
    return fw_si_pack_index_push_failure_notice( $fallback, $upgrade_url, '' );
  }

  if ( $parsed['upgrade_url'] !== '' ) {
    $upgrade_url = $parsed['upgrade_url'];
  }

  $plain_parts = array();
  $html_parts  = array();
  if ( $parsed['message'] !== '' ) {
    $plain_parts[] = $parsed['message'];
    $html_parts[]  = '<p>' . esc_html( $parsed['message'] ) . '</p>';
  }
  $retry_h = fw_si_format_retry_after_seconds_for_display( $parsed['retry_after_seconds'] );
  if ( $retry_h !== '' ) {
    $retry_line = sprintf(
      /* translators: %s: human-readable duration, e.g. "23 hours 40 minutes" */
      __( 'You can try another full reindex in about %s.', 'searchus' ),
      $retry_h
    );
    $plain_parts[] = $retry_line;
    $html_parts[]  = '<p>' . esc_html( $retry_line ) . '</p>';
  }

  return fw_si_pack_index_push_failure_notice(
    implode( "\n\n", $plain_parts ),
    $upgrade_url,
    $parsed['code'],
    $html_parts
  );
}

/**
 * Plain + HTML bodies for index push failure (admin dialog).
 *
 * @param string              $plain_body   Plain text (paragraphs joined).
 * @param string              $upgrade_url  Account URL.
 * @param string              $limit_code   API error code.
 * @param array<int, string>  $html_parts   Optional extra <p> blocks before manage link.
 * @return array{message:string,message_html:string,upgrade_url:string,limit_code:string}
 */
function fw_si_pack_index_push_failure_notice( $plain_body, $upgrade_url, $limit_code, array $html_parts = array() ) {
  $upgrade_url = (string) $upgrade_url;
  $link_html   = sprintf(
    '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
    esc_url( $upgrade_url ),
    esc_html( $upgrade_url )
  );
  $manage_plain = sprintf(
    /* translators: %s: account URL */
    _x( 'Manage your plan or limits: %s', 'plain URL in API notice', 'searchus' ),
    $upgrade_url
  );
  $manage_html = '<p>' . sprintf(
    /* translators: %s: account link HTML */
    _x( 'Manage your plan or limits: %s', 'HTML link in API notice', 'searchus' ),
    $link_html
  ) . '</p>';

  $plain = trim( (string) $plain_body );
  if ( $plain === '' ) {
    $plain = $manage_plain;
  } else {
    $plain .= "\n\n" . $manage_plain;
  }

  $html = implode( '', $html_parts ) . $manage_html;

  return array(
    'message'      => $plain,
    'message_html' => wp_kses_post( $html ),
    'upgrade_url'  => $upgrade_url,
    'limit_code'   => (string) $limit_code,
  );
}

/**
 * Append one failed step for the current fw_si_maybe_push_index_snapshots() run (HTTP / JSON / config).
 *
 * @param string $endpoint v1/reindex | v1/index | n/a.
 * @param string $reason   Short machine-readable code.
 * @param string $detail   Safe excerpt (no secrets).
 */
function fw_si_push_attempt_fail( $endpoint, $reason, $detail = '' ) {
  if ( ! isset( $GLOBALS['fw_si_last_push_attempt_log'] ) || ! is_array( $GLOBALS['fw_si_last_push_attempt_log'] ) ) {
    $GLOBALS['fw_si_last_push_attempt_log'] = [];
  }
  $d = (string) $detail;
  if ( function_exists( 'mb_substr' ) ) {
    $d = mb_substr( $d, 0, 400 );
  } else {
    $d = substr( $d, 0, 400 );
  }
  $GLOBALS['fw_si_last_push_attempt_log'][] = array(
    'endpoint' => (string) $endpoint,
    'reason'   => (string) $reason,
    'detail'   => $d,
  );
}

/**
 * Persist diagnostics when both reindex and index POSTs failed to return an index blob.
 *
 * @param array<int, array<string, string>> $attempts From fw_si_push_attempt_fail.
 */
function fw_si_record_index_push_diagnostics_failed( array $attempts ) {
  if ( function_exists( 'fw_si_record_reindex_api_block_from_attempts' ) ) {
    fw_si_record_reindex_api_block_from_attempts( $attempts );
  }
  $opt       = 'fw_si_last_index_push_diagnostics';
  $snap      = get_option( 'fw_si_last_api_index_doc_map', null );
  $snap_at   = ( is_array( $snap ) && isset( $snap['updated_at'] ) ) ? (int) $snap['updated_at'] : 0;
  $last_rx   = (int) get_option( 'fw_si_last_full_reindex_at', 0 );
  $base       = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/reindex' ) : ( function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '' );
  $host       = $base !== '' ? (string) wp_parse_url( $base, PHP_URL_HOST ) : '';
  $query_base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
  $worker_base = function_exists( 'fw_si_get_worker_base_url' ) ? fw_si_get_worker_base_url() : '';
  $row       = array(
    'recorded_at'                      => time(),
    'recorded_at_readable'             => gmdate( 'c', time() ),
    'push_succeeded'                   => false,
    'attempts'                       => $attempts,
    'api_base_url_host'              => $host,
    'query_base_url_host'            => $query_base !== '' ? (string) wp_parse_url( $query_base, PHP_URL_HOST ) : '',
    'worker_base_url_host'           => $worker_base !== '' ? (string) wp_parse_url( $worker_base, PHP_URL_HOST ) : '',
    'site_id_configured'             => function_exists( 'fw_si_get_site_id' ) && fw_si_get_site_id() !== '',
    'snapshot_doc_map_updated_at'    => $snap_at,
    'snapshot_doc_map_updated_readable'=> $snap_at > 0 ? gmdate( 'c', $snap_at ) : null,
    'last_full_reindex_at'           => $last_rx,
    'last_full_reindex_readable'     => $last_rx > 0 ? gmdate( 'c', $last_rx ) : null,
    'snapshot_older_than_last_reindex'=> ( $last_rx > 0 && $snap_at > 0 && $last_rx > $snap_at + 30 ),
    'how_to_read'                    => 'Local reindex can finish while API push fails; Tools export still shows an old snapshot until push succeeds. Use attempts[] for HTTP errors, empty Site ID, or bad JSON. Define FW_SI_DIAGNOSTIC_LOG in wp-config and search logs for [FW_SI].',
  );
  update_option( $opt, $row, false );
  wp_cache_delete( $opt, 'options' );
}

/**
 * Store compact diagnostics after POST /v1/index with delta:true (auto-crawl / save).
 * Separate from fw_si_last_index_push_diagnostics so full-reindex rows are not overwritten.
 *
 * @param bool  $ok    Whether the API accepted the delta.
 * @param array $extra Safe scalar fields only (counts, endpoint, reason, detail excerpt).
 */
function fw_si_record_delta_index_diagnostics( $ok, array $extra = [] ) {
  $opt = 'fw_si_last_delta_index_diagnostics';
  $index_base = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/index' ) : '';
  $row = array_merge(
    array(
      'recorded_at'          => time(),
      'recorded_at_readable' => gmdate( 'c', time() ),
      'push_succeeded'       => (bool) $ok,
      'endpoint'             => 'v1/index',
      'delta'                => true,
      'api_base_url_host'    => $index_base !== '' ? (string) wp_parse_url( $index_base, PHP_URL_HOST ) : '',
    ),
    $extra
  );
  update_option( $opt, $row, false );
  wp_cache_delete( $opt, 'options' );
}

/**
 * Last delta diagnostics row for export (optional).
 *
 * @return array<string, mixed>|null
 */
function fw_si_get_last_delta_index_diagnostics() {
  $row = get_option( 'fw_si_last_delta_index_diagnostics', null );
  return is_array( $row ) ? $row : null;
}

/**
 * Last recorded index push diagnostics (admin).
 *
 * @return array<string, mixed>
 */
function fw_si_get_last_index_push_diagnostics() {
  $delta_diag = function_exists( 'fw_si_get_last_delta_index_diagnostics' ) ? fw_si_get_last_delta_index_diagnostics() : null;

  $snap     = get_option( 'fw_si_last_api_index_doc_map', null );
  $snap_at  = ( is_array( $snap ) && isset( $snap['updated_at'] ) ) ? (int) $snap['updated_at'] : 0;
  $last_rx  = (int) get_option( 'fw_si_last_full_reindex_at', 0 );
  $snap_cmp = array(
    'snapshot_doc_map_updated_at'          => $snap_at,
    'snapshot_doc_map_updated_readable'    => $snap_at > 0 ? gmdate( 'c', $snap_at ) : null,
    'last_full_reindex_at'                 => $last_rx,
    'last_full_reindex_readable'           => $last_rx > 0 ? gmdate( 'c', $last_rx ) : null,
    'snapshot_older_than_last_reindex'     => ( $last_rx > 0 && $snap_at > 0 && $last_rx > $snap_at + 30 ),
  );

  $row = get_option( 'fw_si_last_index_push_diagnostics', null );
  if ( ! is_array( $row ) ) {
    return array_merge(
      $snap_cmp,
      array(
        'full_push_diagnostics_recorded' => false,
        'delta_diagnostics'              => $delta_diag,
        'message'                        => 'No row yet from the last full-site reindex API push (success or failure). That option is written only inside fw_si_maybe_push_index_snapshots(). meta.snapshot_at can still be recent: incremental delta pushes (save post / auto-crawl) update fw_si_last_api_index_doc_map.updated_at via fw_si_merge_delta_into_last_api_index_doc_map without writing the full-push row. See delta_diagnostics after a publish/save, or run a full Reindex to populate full-push diagnostics.',
        'how_to_read'                    => 'full_push_diagnostics_recorded=false is normal if only delta pushes ran. Compare snapshot_older_than_last_reindex: true suggests reindex finished locally but full API push did not refresh the doc map. Code: core/api-client.php (fw_si_maybe_push_index_snapshots, fw_si_push_index_delta, fw_si_get_last_index_push_diagnostics); export: core/url-cap.php meta.push_diagnostics.',
        'debug_code_locations'           => array(
          'full_push_path'   => 'core/api-client.php — fw_si_maybe_push_index_snapshots(), fw_si_record_index_push_diagnostics(), fw_si_record_index_push_diagnostics_failed()',
          'delta_push_path'  => 'core/api-client.php — fw_si_push_index_delta(), fw_si_record_delta_index_diagnostics()',
          'export_meta_push' => 'core/url-cap.php — fw_si_get_published_not_indexed_payload() merges fw_si_get_last_index_push_diagnostics() into meta.push_diagnostics',
        ),
      )
    );
  }

  $row['snapshot_doc_map_updated_at']       = $snap_at;
  $row['snapshot_doc_map_updated_readable'] = $snap_at > 0 ? gmdate( 'c', $snap_at ) : null;
  $row['last_full_reindex_at']              = $last_rx;
  $row['last_full_reindex_readable']        = $last_rx > 0 ? gmdate( 'c', $last_rx ) : null;
  $row['snapshot_older_than_last_reindex']  = ( $last_rx > 0 && $snap_at > 0 && $last_rx > $snap_at + 30 );
  $row['full_push_diagnostics_recorded']     = true;
  $row['delta_diagnostics']                  = $delta_diag;
  $row['debug_code_locations']               = array(
    'full_push_path'   => 'core/api-client.php — fw_si_maybe_push_index_snapshots(), fw_si_record_index_push_diagnostics(), fw_si_record_index_push_diagnostics_failed()',
    'delta_push_path'  => 'core/api-client.php — fw_si_push_index_delta(), fw_si_record_delta_index_diagnostics()',
    'export_meta_push' => 'core/url-cap.php — fw_si_get_published_not_indexed_payload() merges fw_si_get_last_index_push_diagnostics() into meta.push_diagnostics',
  );
  return $row;
}

/**
 * Build id => vertical bucket map from API index blob keys (content/media/product).
 * Preserves string keys (e.g. media:attachment:123) as returned by the API.
 *
 * @param array $blob Decoded index JSON from POST /v1/reindex or /v1/index.
 * @return array<string, string> Document id => bucket name.
 */
function fw_si_api_blob_to_id_vertical_map( array $blob ) {
  $map = [];
  foreach ( array( 'content', 'product', 'media' ) as $bucket ) {
    if ( empty( $blob[ $bucket ] ) || ! is_array( $blob[ $bucket ] ) ) {
      continue;
    }
    foreach ( array_keys( $blob[ $bucket ] ) as $k ) {
      $key = is_string( $k ) ? $k : (string) $k;
      if ( $key === '' ) {
        continue;
      }
      $map[ $key ] = $bucket;
    }
  }
  return $map;
}

/**
 * Store document ids from last successful full index push (for "published not indexed" UI).
 *
 * @param array $api_blob Response blob from API.
 */
function fw_si_persist_last_api_index_doc_map( array $api_blob ) {
  $ids = fw_si_api_blob_to_id_vertical_map( $api_blob );
  $opt_key = defined( 'FW_SI_OPTION_LAST_API_INDEX_DOC_MAP' ) ? FW_SI_OPTION_LAST_API_INDEX_DOC_MAP : 'fw_si_last_api_index_doc_map';
  update_option(
    $opt_key,
    array(
      'updated_at' => time(),
      'ids'        => $ids,
      'doc_count'  => count( $ids ),
    ),
    false
  );
  wp_cache_delete( $opt_key, 'options' );
}

/**
 * Persist API doc-id map from async job poll result (SearchSaaS `snapshot_document_id_vertical` on completed jobs).
 *
 * @param array<int|string, string> $id_to_vertical Document id => content|media|product.
 */
function fw_si_persist_last_api_index_doc_map_from_vertical_map( array $id_to_vertical ) {
  $ids = array();
  foreach ( $id_to_vertical as $id => $vert ) {
    $sid = (string) $id;
    if ( $sid === '' ) {
      continue;
    }
    $v = is_string( $vert ) ? $vert : (string) $vert;
    if ( ! in_array( $v, array( 'content', 'media', 'product' ), true ) ) {
      continue;
    }
    $ids[ $sid ] = $v;
  }
  $opt_key = defined( 'FW_SI_OPTION_LAST_API_INDEX_DOC_MAP' ) ? FW_SI_OPTION_LAST_API_INDEX_DOC_MAP : 'fw_si_last_api_index_doc_map';
  update_option(
    $opt_key,
    array(
      'updated_at' => time(),
      'ids'        => $ids,
      'doc_count'  => count( $ids ),
    ),
    false
  );
  wp_cache_delete( $opt_key, 'options' );
}

/**
 * After async index/reindex job completes: persist doc map + classification like synchronous POST /v1/reindex.
 *
 * @param array<string, mixed> $job_result The `result` object from GET /v1/jobs/{id} when status is completed,
 *                                          or the JSON body from GET /v1/index/snapshot.
 * @param string|null          $diag_endpoint Optional label for Tools diagnostics (default: async job).
 */
function fw_si_apply_async_index_job_result_to_plugin( array $job_result, $diag_endpoint = null ) {
  $snap = isset( $job_result['snapshot_document_id_vertical'] ) ? $job_result['snapshot_document_id_vertical'] : null;
  if ( is_array( $snap ) && $snap !== array() ) {
    fw_si_persist_last_api_index_doc_map_from_vertical_map( $snap );
    update_option( 'fw_si_api_indexed_url_count', count( $snap ), false );
    wp_cache_delete( 'fw_si_api_indexed_url_count', 'options' );
  }
  $pushed   = isset( $job_result['item_count'] ) ? max( 0, (int) $job_result['item_count'] ) : 0;
  $is_delta = ! empty( $job_result['delta'] );
  if ( $pushed > 0 && ! $is_delta && defined( 'FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT' ) ) {
    update_option( FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT, $pushed, false );
    wp_cache_delete( FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT, 'options' );
  }
  $blob = array();
  if ( ! empty( $job_result['ineligible'] ) && is_array( $job_result['ineligible'] ) ) {
    $blob['ineligible'] = $job_result['ineligible'];
  }
  if ( array_key_exists( 'index_capped', $job_result ) && is_array( $job_result['index_capped'] ) ) {
    $blob['index_capped'] = $job_result['index_capped'];
  } elseif ( ! $is_delta ) {
    // Full reindex with no cap-loss payload: clear leftover counts from a previous plan.
    $blob['index_capped'] = array(
      'count'   => 0,
      'ids'     => array(),
      'entries' => array(),
    );
  }
  if ( $blob !== array() && function_exists( 'fw_si_apply_ineligible_stats_from_api_blob' ) ) {
    fw_si_apply_ineligible_stats_from_api_blob( $blob );
  }
  if ( function_exists( 'fw_si_record_index_push_diagnostics' ) ) {
    $ep = $diag_endpoint !== null ? (string) $diag_endpoint : 'v1/jobs/async';
    fw_si_record_index_push_diagnostics( $ep, $job_result, $blob );
  }
}

/**
 * Pull compact index snapshot from API when job poll has no result (404) or stale WordPress options.
 * Returns false unless SearchUs Dev Tools is active (same gate as admin query test).
 *
 * @param bool $force When true, skip failure cooldown (reindex poll completion).
 * @return bool True if a non-empty doc map was stored.
 */
function fw_si_fetch_index_snapshot_from_api( $force = false ) {
  if ( ! function_exists( 'fw_si_dev_tools_plugin_loaded' ) || ! fw_si_dev_tools_plugin_loaded() ) {
    return false;
  }
  if ( ! $force ) {
    $cool = get_transient( 'fw_si_index_snapshot_fetch_fail_cooldown' );
    if ( $cool ) {
      return false;
    }
  }
  $base    = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/index/snapshot' ) : ( function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '' );
  $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $base === '' || $site_id === '' ) {
    return false;
  }
  $url = rtrim( $base, '/' ) . '/v1/index/snapshot';
  $headers = array(
    'X-Site-ID' => $site_id,
  );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'GET', $url, '' );
  }
  $response = wp_remote_get(
    $url,
    array(
      'timeout' => 45,
      'headers' => $headers,
    )
  );
  if ( is_wp_error( $response ) ) {
    if ( ! $force ) {
      set_transient( 'fw_si_index_snapshot_fetch_fail_cooldown', 1, 300 );
    }
    return false;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code !== 200 ) {
    if ( ! $force ) {
      set_transient( 'fw_si_index_snapshot_fetch_fail_cooldown', 1, 300 );
    }
    return false;
  }
  $body    = wp_remote_retrieve_body( $response );
  $decoded = json_decode( $body, true );
  if ( ! is_array( $decoded ) || empty( $decoded['snapshot_document_id_vertical'] ) || ! is_array( $decoded['snapshot_document_id_vertical'] ) ) {
    if ( ! $force ) {
      set_transient( 'fw_si_index_snapshot_fetch_fail_cooldown', 1, 300 );
    }
    return false;
  }
  fw_si_apply_async_index_job_result_to_plugin( $decoded, 'v1/index/snapshot' );
  delete_transient( 'fw_si_index_snapshot_fetch_fail_cooldown' );
  return true;
}

/**
 * After delta push, merge added items and removals into the stored id map (keeps list accurate without full reindex).
 *
 * @param array<int, array<string, mixed>> $items      Payload items (must include id + vertical).
 * @param array<int, string|int>          $remove_ids IDs removed from index.
 */
function fw_si_merge_delta_into_last_api_index_doc_map( array $items, array $remove_ids ) {
  $opt_key = defined( 'FW_SI_OPTION_LAST_API_INDEX_DOC_MAP' ) ? FW_SI_OPTION_LAST_API_INDEX_DOC_MAP : 'fw_si_last_api_index_doc_map';
  $row     = get_option( $opt_key, null );
  if ( ! is_array( $row ) || empty( $row['ids'] ) || ! is_array( $row['ids'] ) ) {
    return;
  }
  $ids = $row['ids'];
  foreach ( $remove_ids as $rid ) {
    $k = (string) $rid;
    unset( $ids[ $k ] );
  }
  foreach ( $items as $item ) {
    if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
      continue;
    }
    $vid   = (string) $item['id'];
    $vert  = isset( $item['vertical'] ) ? (string) $item['vertical'] : '';
    $valid = array( 'content', 'media', 'product' );
    if ( $vid === '' || ! in_array( $vert, $valid, true ) ) {
      continue;
    }
    $ids[ $vid ] = $vert;
  }
  $row['updated_at'] = time();
  $row['ids']        = $ids;
  $row['doc_count']  = count( $ids );
  update_option( $opt_key, $row, false );
  wp_cache_delete( $opt_key, 'options' );
}

/**
 * API client for config and index. Loaded so reindex/crawl can push index to the search service.
 * Config push on save lives in core/api-config-sync.php (all users).
 */

/**
 * Poll job status from API (A.0-4.1 Phase 2).
 * GET /v1/jobs/{job_id} — HMAC-protected.
 *
 * @param string $job_id UUID from 202 response.
 * @return array|null { job_id, status, job_type, result?, error?, ... } or null on failure.
 */
function fw_si_poll_job_status( $job_id ) {
  $base    = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/jobs' ) : fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' || $job_id === '' || $base === '' ) {
    return null;
  }
  $url = rtrim( $base, '/' ) . '/v1/jobs/' . rawurlencode( $job_id );
  $headers = array(
    'X-Site-ID' => $site_id,
  );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'GET', $url, '' );
  }
  $response = wp_remote_get( $url, array(
    'timeout' => 15,
    'headers' => $headers,
  ) );
  if ( is_wp_error( $response ) ) {
    return null;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code === 404 ) {
    return array( 'status' => 'completed', '_gone' => true );
  }
  if ( $code !== 200 ) {
    return null;
  }
  $body = wp_remote_retrieve_body( $response );
  $decoded = json_decode( $body, true );
  return is_array( $decoded ) ? $decoded : null;
}

/**
 * POST config + full index to API in one request (POST /v1/reindex).
 * Used when API supports combined reindex to avoid separate config and index calls.
 *
 * @param array      $items       From fw_si_index_to_api_items() + enrich.
 * @param array|null $synonym_map Optional. Canonical → phrase list.
 * @param array      $config      From fw_si_build_config_payload_for_api().
 * @return array|null Decoded index blob on success; null on failure or if API does not support endpoint.
 */
function fw_si_post_reindex_to_api( array $items, $synonym_map, array $config ) {
  $base = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/reindex' ) : fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    fw_si_push_attempt_fail( 'v1/reindex', 'empty_site_id', 'Set Site ID in plugin Tools / licensing.' );
    return null;
  }
  if ( $base === '' ) {
    fw_si_push_attempt_fail( 'v1/reindex', 'empty_base_url', 'Worker/Query API base URL is missing or blocked.' );
    return null;
  }
  $url = rtrim( $base, '/' ) . '/v1/reindex';
  $body = [
    'config' => $config,
    'items'  => $items,
  ];
  if ( $synonym_map !== null && is_array( $synonym_map ) ) {
    $body['synonym_map'] = empty( $synonym_map ) ? (object) [] : (object) $synonym_map;
  }
  if ( function_exists( 'fw_si_append_search_locale_to_index_body' ) ) {
    fw_si_append_search_locale_to_index_body( $body );
  }
  $page_on_front = (int) get_option( 'page_on_front', 0 );
  $body['page_on_front'] = $page_on_front;

  $encoded_body = wp_json_encode( $body );
  $headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $encoded_body );
  }
  $response = wp_remote_post(
    $url,
    [
      'timeout' => 90,
      'headers' => $headers,
      'body'    => $encoded_body,
    ]
  );
  if ( is_wp_error( $response ) ) {
    fw_si_push_attempt_fail( 'v1/reindex', 'wp_http_error', $response->get_error_message() );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API reindex POST wp_error: ' . $response->get_error_message() );
    }
    return null;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code === 404 || $code === 501 ) {
    fw_si_push_attempt_fail( 'v1/reindex', 'endpoint_not_implemented', 'HTTP ' . $code . ' (will try /v1/index next).' );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API reindex POST ' . $code . ' (endpoint not implemented); falling back to config + index.' );
    }
    return null;
  }
  // A.0-4.1 Phase 2: async mode — API returns 202 with job_id.
  if ( $code === 202 ) {
    $res_body = wp_remote_retrieve_body( $response );
    $decoded  = json_decode( $res_body, true );
    if ( is_array( $decoded ) && ! empty( $decoded['job_id'] ) ) {
      return array( '_async' => true, 'job_id' => (string) $decoded['job_id'], 'poll_url' => isset( $decoded['poll_url'] ) ? (string) $decoded['poll_url'] : '' );
    }
    fw_si_push_attempt_fail( 'v1/reindex', 'async_202_no_job_id', $res_body );
    return null;
  }
  if ( $code < 200 || $code >= 300 ) {
    $res_body = wp_remote_retrieve_body( $response );
    fw_si_push_attempt_fail( 'v1/reindex', 'http_' . $code, $res_body );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API reindex POST HTTP ' . $code . ': ' . substr( $res_body, 0, 500 ) );
    }
    return null;
  }
  $res_body = wp_remote_retrieve_body( $response );
  $decoded  = json_decode( $res_body, true );
  if ( is_array( $decoded ) ) {
    $GLOBALS['fw_si_last_index_http_decoded'] = $decoded;
  }
  $blob = fw_si_unwrap_api_index_blob( $decoded );
  if ( ! is_array( $blob ) ) {
    $hint = is_array( $decoded )
      ? 'top_keys=' . implode( ',', array_slice( array_keys( $decoded ), 0, 20 ) )
      : 'json_not_object';
    fw_si_push_attempt_fail( 'v1/reindex', 'response_not_index_blob', $hint );
    return null;
  }
  return $blob;
}

/**
 * When FW_SI_DIAGNOSTIC_LOG is true: log ranked keyword tokens for a page whose meta.url contains a substring (default revops).
 * Uses the index blob returned by POST /v1/reindex or /v1/index (log-scaled weights); sorts by weight desc.
 *
 * @param array  $api_blob Decoded API response (content/media/product).
 * @param string $needle   Case-insensitive URL substring to match.
 */
function fw_si_debug_log_api_blob_top50_for_url( array $api_blob, $needle = 'revops' ) {
  if ( ! fw_si_debug_api_http_log_enabled() ) {
    return;
  }
  $needle = strtolower( (string) $needle );
  if ( $needle === '' ) {
    return;
  }
  foreach ( [ 'content', 'product', 'media' ] as $bucket ) {
    if ( empty( $api_blob[ $bucket ] ) || ! is_array( $api_blob[ $bucket ] ) ) {
      continue;
    }
    foreach ( $api_blob[ $bucket ] as $cid => $row ) {
      if ( ! is_array( $row ) ) {
        continue;
      }
      $meta = isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : [];
      $u    = isset( $meta['url'] ) ? strtolower( (string) $meta['url'] ) : '';
      if ( $u === '' || strpos( $u, $needle ) === false ) {
        continue;
      }
      $kw = isset( $row['keywords'] ) && is_array( $row['keywords'] ) ? $row['keywords'] : [];
      if ( $kw === [] ) {
        fw_si_plugin_diagnostic_log( '[FW_SI_DEBUG_TOP50] bucket=' . $bucket . ' id=' . $cid . ' url=' . ( $meta['url'] ?? '' ) . ' keywords=EMPTY' );
        continue;
      }
      arsort( $kw, SORT_NUMERIC );
      $ordered = array_keys( $kw );
      $top50   = array_slice( $ordered, 0, 50 );
      $in50    = array_slice( $kw, 0, 50, true );
      fw_si_plugin_diagnostic_log(
        '[FW_SI_DEBUG_TOP50] bucket=' . $bucket . ' id=' . $cid . ' url=' . ( $meta['url'] ?? '' )
        . ' stored_token_count=' . count( $ordered ) . ' ranked_top50_tokens=' . wp_json_encode( $top50 )
      );
      fw_si_plugin_diagnostic_log( '[FW_SI_DEBUG_TOP50] id=' . $cid . ' top50_log_weights=' . wp_json_encode( $in50 ) );
    }
  }
}

/**
 * Push current index to the search service. Used by full reindex.
 * Tries combined POST /v1/reindex (config + index) first; falls back to POST /v1/config then POST /v1/index.
 * Index lives on API; caller does not store the blob.
 * Optionally store snapshots when dev mode is on (for comparison).
 *
 * @param array $index In-memory index (content, media, product, token_map, etc.) built for this reindex.
 * @return array|null Decoded index blob on success; null on failure.
 */
function fw_si_maybe_push_index_snapshots( array $index ) {
  $GLOBALS['fw_si_last_push_attempt_log']  = [];
  $GLOBALS['fw_si_last_index_http_decoded'] = null;
  if ( ! function_exists( 'fw_si_index_to_api_items' ) ) {
    fw_si_push_attempt_fail( 'n/a', 'missing_fw_si_index_to_api_items', '' );
    if ( function_exists( 'fw_si_record_index_push_diagnostics_failed' ) ) {
      fw_si_record_index_push_diagnostics_failed( $GLOBALS['fw_si_last_push_attempt_log'] );
    }
    unset( $GLOBALS['fw_si_last_push_attempt_log'] );
    return null;
  }
  $dev_mode = function_exists( 'fw_si_dev_mode_enabled' ) && fw_si_dev_mode_enabled();
  $t_prepare = microtime( true );
  $items = fw_si_index_to_api_items( $index );
  $items = fw_si_enrich_api_items_hero( $items );
  $synonym_map = function_exists( 'fw_si_get_synonym_map' ) ? fw_si_get_synonym_map() : null;
  if ( fw_si_debug_api_http_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: api_push prepare (items+hero)=' . round( microtime( true ) - $t_prepare, 2 ) . 's' );
  }
  $t_post = microtime( true );
  $api_blob      = null;
  $push_endpoint = 'v1/index';
  if ( function_exists( 'fw_si_build_config_payload_for_api' ) && function_exists( 'fw_si_post_reindex_to_api' ) ) {
    $config = fw_si_build_config_payload_for_api();
    $api_blob = fw_si_post_reindex_to_api( $items, $synonym_map, $config );
    if ( $api_blob !== null ) {
      $push_endpoint = 'v1/reindex';
    }
    if ( $api_blob !== null && fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: api_push POST /v1/reindex (combined)=' . round( microtime( true ) - $t_post, 2 ) . 's' );
    }
  }
  // A.0-4.1 Phase 2: detect async 202 response — store job_id and return early.
  if ( is_array( $api_blob ) && ! empty( $api_blob['_async'] ) ) {
    $job_id = (string) $api_blob['job_id'];
    update_option( 'fw_si_reindex_job_id', $job_id, false );
    wp_cache_delete( 'fw_si_reindex_job_id', 'options' );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: async mode — job_id=' . $job_id . ' enqueued on API, returning early.' );
    }
    unset( $GLOBALS['fw_si_last_index_http_decoded'], $GLOBALS['fw_si_last_push_attempt_log'] );
    return $api_blob;
  }
  if ( $api_blob === null ) {
    if ( function_exists( 'fw_si_push_config_to_api' ) ) {
      fw_si_push_config_to_api( false );
    }
    $api_blob = function_exists( 'fw_si_post_index_to_api' ) ? fw_si_post_index_to_api( $items, $synonym_map ) : null;
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: api_push POST /v1/index=' . round( microtime( true ) - $t_post, 2 ) . 's' );
    }
  }
  // Check async from fallback /v1/index path too.
  if ( is_array( $api_blob ) && ! empty( $api_blob['_async'] ) ) {
    $job_id = (string) $api_blob['job_id'];
    update_option( 'fw_si_reindex_job_id', $job_id, false );
    wp_cache_delete( 'fw_si_reindex_job_id', 'options' );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Reindex: async mode (fallback) — job_id=' . $job_id . ' enqueued on API, returning early.' );
    }
    unset( $GLOBALS['fw_si_last_index_http_decoded'], $GLOBALS['fw_si_last_push_attempt_log'] );
    return $api_blob;
  }
  if ( $api_blob === null ) {
    $attempts = isset( $GLOBALS['fw_si_last_push_attempt_log'] ) && is_array( $GLOBALS['fw_si_last_push_attempt_log'] )
      ? $GLOBALS['fw_si_last_push_attempt_log']
      : [];
    if ( empty( $attempts ) ) {
      $attempts[] = array(
        'endpoint' => 'unknown',
        'reason'   => 'no_failure_logged',
        'detail'   => 'Push returned null before any step logged a failure (unexpected).',
      );
    }
    if ( function_exists( 'fw_si_record_index_push_diagnostics_failed' ) ) {
      fw_si_record_index_push_diagnostics_failed( $attempts );
    }
    unset( $GLOBALS['fw_si_last_index_http_decoded'], $GLOBALS['fw_si_last_push_attempt_log'] );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index push failed or returned invalid response. Check Site ID, API URL, and network.' );
    }
    return null;
  }
  $push_item_count = is_array( $items ) ? count( $items ) : 0;
  if ( $push_item_count > 0 && defined( 'FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT' ) ) {
    update_option( FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT, $push_item_count, false );
    wp_cache_delete( FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT, 'options' );
  }
  if ( function_exists( 'fw_si_debug_log_api_blob_top50_for_url' ) ) {
    fw_si_debug_log_api_blob_top50_for_url( $api_blob, 'revops' );
  }
  $api_total = fw_si_count_urls_in_api_blob( $api_blob );
  update_option( 'fw_si_api_indexed_url_count', $api_total, false );
  wp_cache_delete( 'fw_si_api_indexed_url_count', 'options' );
  if ( function_exists( 'fw_si_persist_last_api_index_doc_map' ) ) {
    fw_si_persist_last_api_index_doc_map( $api_blob );
  }
  if ( function_exists( 'fw_si_debug_log_index_push_classification_snapshot' ) ) {
    fw_si_debug_log_index_push_classification_snapshot( $push_endpoint, $api_blob, $push_item_count );
  }
  if ( function_exists( 'fw_si_apply_ineligible_stats_from_api_blob' ) ) {
    fw_si_apply_ineligible_stats_from_api_blob( $api_blob );
  }
  if ( function_exists( 'fw_si_record_index_push_diagnostics' ) ) {
    $raw_for_diag = ( isset( $GLOBALS['fw_si_last_index_http_decoded'] ) && is_array( $GLOBALS['fw_si_last_index_http_decoded'] ) )
      ? $GLOBALS['fw_si_last_index_http_decoded']
      : null;
    fw_si_record_index_push_diagnostics( $push_endpoint, $raw_for_diag, $api_blob );
  }
  if ( function_exists( 'fw_si_clear_reindex_api_block' ) ) {
    fw_si_clear_reindex_api_block();
  }
  unset( $GLOBALS['fw_si_last_index_http_decoded'], $GLOBALS['fw_si_last_push_attempt_log'] );
  if ( function_exists( 'fw_si_sync_local_index_stats_from_api' ) ) {
    fw_si_sync_local_index_stats_from_api();
  }
  if ( $dev_mode ) {
    $expected_content = isset( $index['content'] ) && is_array( $index['content'] ) ? count( $index['content'] ) : 0;
    $expected_media   = isset( $index['media'] ) && is_array( $index['media'] ) ? count( $index['media'] ) : 0;
    $expected_product = isset( $index['product'] ) && is_array( $index['product'] ) ? count( $index['product'] ) : 0;
    $actual_content   = isset( $api_blob['content'] ) && is_array( $api_blob['content'] ) ? count( $api_blob['content'] ) : 0;
    $actual_media     = isset( $api_blob['media'] ) && is_array( $api_blob['media'] ) ? count( $api_blob['media'] ) : 0;
    $actual_product   = isset( $api_blob['product'] ) && is_array( $api_blob['product'] ) ? count( $api_blob['product'] ) : 0;
    // API may store fewer docs than plugin sent (cap + first-N-with-tokens); snapshot still useful.
    update_option( 'fw_si_dev_api_index_snapshot', $api_blob, false );
    if ( ( $actual_content !== $expected_content || $actual_media !== $expected_media || $actual_product !== $expected_product ) && fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index counts differ from in-memory (expected with oversend/cap trim). Local content=' . $expected_content . ' media=' . $expected_media . ' product=' . $expected_product . '; API content=' . $actual_content . ' media=' . $actual_media . ' product=' . $actual_product );
    }
  }
  return $api_blob;
}

/**
 * GET config from API.
 *
 * @return array{ ok: bool, code: int, payload: array, error: string }
 */
function fw_si_fetch_config_from_api() {
  $base = fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    return [ 'ok' => false, 'code' => 0, 'payload' => [], 'error' => 'Site ID is empty.' ];
  }
  $url = $base . '/v1/config';
  $cfg_headers = [ 'X-Site-ID' => $site_id ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $cfg_headers = fw_si_merge_hmac_headers( $cfg_headers, 'GET', $url );
  }
  $response = wp_remote_get(
    $url,
    [
      'timeout' => 15,
      'headers' => $cfg_headers,
    ]
  );
  if ( is_wp_error( $response ) ) {
    return [ 'ok' => false, 'code' => 0, 'payload' => [], 'error' => $response->get_error_message() ];
  }
  $code = wp_remote_retrieve_response_code( $response );
  $body = wp_remote_retrieve_body( $response );
  $decoded = json_decode( $body, true );
  $payload = is_array( $decoded ) && isset( $decoded['payload'] ) ? $decoded['payload'] : [];
  return [
    'ok'      => $code >= 200 && $code < 300,
    'code'    => $code,
    'payload' => $payload,
    'error'   => $code >= 200 && $code < 300 ? '' : ( $body ?: 'HTTP ' . $code ),
  ];
}

/**
 * Fetch top tokens by usage/count from the API (for pre-cache). Index lives on API; token
 * frequency is computed there. Non-empty results cached 1 hour per site_id + limit.
 *
 * @param int  $limit          Max number of tokens (default 20).
 * @param bool $force_refresh  Skip local cache and re-fetch from API.
 * @return string[] List of token strings, highest usage first. Empty if API does not support the endpoint or on failure.
 */
function fw_si_fetch_top_tokens_from_api( $limit = 20, $force_refresh = false ) {
	$limit = max( 1, min( 100, (int) $limit ) );
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $site_id === '' ) {
		return [];
	}
	$cache_key = 'fw_si_top_tokens_' . md5( $site_id . "\0" . $limit );
	if ( ! $force_refresh ) {
		$cached = get_transient( $cache_key );
		// Ignore cached empty lists (often stale from a pre-reindex or failed fetch).
		if ( is_array( $cached ) && $cached !== [] ) {
			return array_slice( $cached, 0, $limit );
		}
	}
	$base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	if ( $base === '' ) {
		return [];
	}
	$url = rtrim( $base, '/' ) . '/v1/top-tokens?limit=' . $limit;
	$tt_headers = [ 'X-Site-ID' => $site_id ];
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$tt_headers = fw_si_merge_hmac_headers( $tt_headers, 'GET', $url );
	}
	$response = wp_remote_get(
		$url,
		[
			'timeout' => 15,
			'headers' => $tt_headers,
		]
	);
	if ( is_wp_error( $response ) ) {
		return [];
	}
	$code = wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		return [];
	}
	$body = wp_remote_retrieve_body( $response );
	$decoded = json_decode( $body, true );
	if ( ! is_array( $decoded ) ) {
		return [];
	}
	$tokens = [];
	if ( ! empty( $decoded['payload']['tokens'] ) && is_array( $decoded['payload']['tokens'] ) ) {
		$tokens = $decoded['payload']['tokens'];
	} elseif ( ! empty( $decoded['payload'] ) && is_array( $decoded['payload'] ) && isset( $decoded['payload'][0] ) ) {
		$tokens = $decoded['payload'];
	}
	$out = [];
	foreach ( $tokens as $t ) {
		if ( is_string( $t ) && trim( $t ) !== '' ) {
			$out[] = trim( $t );
		}
	}
	// Only long-cache non-empty lists so a failed/empty fetch does not block pre-cache for an hour.
	if ( $out !== [] ) {
		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
	} else {
		delete_transient( $cache_key );
	}
	return array_slice( $out, 0, $limit );
}

/**
 * Drop cached top-token lists so the next pre-cache reads a fresh index.
 */
function fw_si_invalidate_top_tokens_cache() {
	global $wpdb;
	if ( ! $wpdb || ! isset( $wpdb->options ) ) {
		return;
	}
	$like = $wpdb->esc_like( '_transient_fw_si_top_tokens_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $like ) );
	$like_timeout = $wpdb->esc_like( '_transient_timeout_fw_si_top_tokens_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $like_timeout ) );
}

/**
 * Convert plugin index (content/media/product) to the format expected by the index endpoint.
 * Content entries with raw_zones send zone text only; the service builds keywords.
 *
 * @param array $index In-memory index (content, media, product) from reindex.
 * @return array<int, array>
 */
function fw_si_index_to_api_items( array $index ) {
  $items = [];
  // Content and product before media so product verticals are prioritized over attachments in API receive order.
  $verticals = [ 'content' => 'content', 'product' => 'product', 'media' => 'media' ];
  foreach ( $verticals as $vertical => $bucket_key ) {
    if ( empty( $index[ $bucket_key ] ) || ! is_array( $index[ $bucket_key ] ) ) {
      continue;
    }
    foreach ( $index[ $bucket_key ] as $id => $entry ) {
      if ( ! is_array( $entry ) ) {
        continue;
      }
      $raw_zones = isset( $entry['raw_zones'] ) && is_array( $entry['raw_zones'] ) && ! empty( $entry['raw_zones'] )
        ? $entry['raw_zones']
        : null;
      if ( $raw_zones !== null ) {
        // Omit primary_token so the API derives it at index time (R1-b). Do not hardcode null.
        $items[] = [
          'id'         => (string) ( isset( $entry['id'] ) ? $entry['id'] : $id ),
          'type'       => (string) ( $entry['type'] ?? $bucket_key ),
          'vertical'   => $vertical,
          'title'      => (string) ( $entry['title'] ?? '' ),
          'raw_zones'  => $raw_zones,
          'meta'       => is_array( $entry['meta'] ?? null ) ? $entry['meta'] : [],
          'excerpt'    => (string) ( $entry['excerpt'] ?? '' ),
          'media_type' => isset( $entry['media_type'] ) ? (string) $entry['media_type'] : null,
          'parent'     => isset( $entry['parent'] ) ? (int) $entry['parent'] : null,
        ];
        if ( ! empty( $entry['links'] ) && is_array( $entry['links'] ) ) {
          $items[ count( $items ) - 1 ]['links'] = $entry['links'];
        }
        continue;
      }
      $keywords = isset( $entry['keywords']['absolute'] ) && is_array( $entry['keywords']['absolute'] )
        ? $entry['keywords']['absolute']
        : [];
      $items[] = [
        'id'            => (string) ( isset( $entry['id'] ) ? $entry['id'] : $id ),
        'type'          => (string) ( $entry['type'] ?? $bucket_key ),
        'vertical'      => $vertical,
        'title'         => (string) ( $entry['title'] ?? '' ),
        'keywords'      => $keywords,
        'meta'          => is_array( $entry['meta'] ?? null ) ? $entry['meta'] : [],
        'excerpt'       => (string) ( $entry['excerpt'] ?? '' ),
        'primary_token' => isset( $entry['primary_token'] ) ? (string) $entry['primary_token'] : null,
        'media_type'    => isset( $entry['media_type'] ) ? (string) $entry['media_type'] : null,
        'parent'        => isset( $entry['parent'] ) ? (int) $entry['parent'] : null,
      ];
    }
  }
  return $items;
}

/**
 * Enrich content items with hero_image_url when missing (so API SERP matches PHP).
 * For each content item without meta.hero_image_url/poster_url/image, runs fw_si_hero_extract_for_post
 * and sets meta.hero_image_url (and meta.image) so the API index has hero for video-hero pages etc.
 *
 * @param array<int, array> $items From fw_si_index_to_api_items().
 * @return array<int, array> Same items with meta enriched where needed.
 */
function fw_si_enrich_api_items_hero( array $items ) {
  if ( ! function_exists( 'fw_si_hero_extract_for_post' ) ) {
    return $items;
  }
  $hero_map = get_option( 'fw_si_hero_image_map', [] );
  if ( ! is_array( $hero_map ) ) { $hero_map = []; }
  $hero_map_changed = false;
  foreach ( $items as $i => $item ) {
    if ( ! is_array( $item ) || ( $item['vertical'] ?? '' ) !== 'content' ) {
      continue;
    }
    $meta = isset( $item['meta'] ) && is_array( $item['meta'] ) ? $item['meta'] : [];
    $post_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
    if ( $post_id <= 0 ) {
      continue;
    }
    $has_hero = ! empty( $meta['hero_image_url'] ) || ! empty( $meta['poster_url'] ) || ! empty( $meta['image'] );
    if ( $has_hero ) {
      $existing_url = ! empty( $meta['hero_image_url'] ) ? $meta['hero_image_url'] : ( ! empty( $meta['poster_url'] ) ? $meta['poster_url'] : $meta['image'] );
      if ( is_string( $existing_url ) && $existing_url !== '' ) {
        $hero_map[ $post_id ] = $existing_url;
        $hero_map_changed = true;
      }
      continue;
    }
    // Items freshly built in this reindex already had hero extraction attempted;
    // re-running the same extraction would produce the same (empty) result.
    if ( ! empty( $item['_hero_checked'] ) ) {
      continue;
    }
    $post = get_post( $post_id );
    if ( ! $post || $post->post_type === 'attachment' ) {
      continue;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $rendered   = apply_filters( 'the_content', $post->post_content );
    $elementor  = get_post_meta( $post_id, '_elementor_data', true );
    $hero_url   = fw_si_hero_extract_for_post( $post_id, [
      'rendered_content' => is_string( $rendered ) ? $rendered : '',
      'raw_content'      => $post->post_content,
      'elementor_data'   => is_string( $elementor ) ? $elementor : null,
    ] );
    if ( $hero_url !== '' ) {
      $items[ $i ]['meta'] = array_merge( $meta, [
        'hero_image_url' => $hero_url,
        'image'          => $hero_url,
      ] );
      $hero_map[ $post_id ] = $hero_url;
      $hero_map_changed = true;
    }
  }
  if ( $hero_map_changed ) {
    update_option( 'fw_si_hero_image_map', $hero_map, false );
  }
  return $items;
}

/**
 * Push incremental index update to API (add/update items and/or remove by id).
 * Used by auto-crawl when a post is edited, published, or unpublished.
 * API must support merge/remove semantics; if it only does full replace, backend must be updated.
 *
 * @param array<int, array> $items        From fw_si_index_to_api_items() (one or more items).
 * @param array             $remove_ids   Optional. IDs to remove from index (e.g. [ '123', '456' ] for content).
 * @param bool              $defer_commit When true, a background crawl waits for the shared database flush.
 * @param array             $fingerprints Optional. Doc id => content fingerprint, so /v1/index/confirm can confirm that version.
 * @return bool|string True when the database has the page. False on failure.
 *                     "buffered" when the API is holding it. "pending" when an async job is still open.
 *                     For both, $GLOBALS['fw_si_last_delta_ack'] holds job_id and flush_at when the API sent them.
 */
function fw_si_push_index_delta( array $items, array $remove_ids = [], $defer_commit = false, array $fingerprints = [] ) {
  $GLOBALS['fw_si_last_delta_ack'] = [];
  $base = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/index' ) : fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
      fw_si_record_delta_index_diagnostics(
        false,
        array(
          'reason'         => 'empty_site_id',
          'detail'         => 'Set Site ID in plugin settings / licensing before delta push.',
          'items_pushed'   => count( $items ),
          'remove_ids_n'   => count( $remove_ids ),
        )
      );
    }
    return false;
  }
  $url = $base . '/v1/index';
  $body = [
    'items'        => $items,
    'remove_ids'   => array_values( array_map( 'strval', $remove_ids ) ),
    'delta'        => true,
    'defer_commit' => (bool) $defer_commit,
  ];
  if ( ! empty( $fingerprints ) ) {
    $body['doc_fingerprints'] = (object) array_map( 'strval', $fingerprints );
  }
  if ( function_exists( 'fw_si_append_search_locale_to_index_body' ) ) {
    fw_si_append_search_locale_to_index_body( $body );
  }
  $page_on_front = (int) get_option( 'page_on_front', 0 );
  $body['page_on_front'] = $page_on_front;
  $synonym_map = function_exists( 'fw_si_get_synonym_map' ) ? fw_si_get_synonym_map() : null;
  if ( $synonym_map !== null && is_array( $synonym_map ) ) {
    $body['synonym_map'] = empty( $synonym_map ) ? (object) [] : (object) $synonym_map;
  }
  $delta_encoded = wp_json_encode( $body );
  $delta_headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'     => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $delta_headers = fw_si_merge_hmac_headers( $delta_headers, 'POST', $url, $delta_encoded );
  }
  $response = wp_remote_post(
    $url,
    [
      'timeout' => 30,
      'headers' => $delta_headers,
      'body'    => $delta_encoded,
    ]
  );
  if ( is_wp_error( $response ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index delta POST wp_error: ' . $response->get_error_message() );
    }
    if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
      $em = $response->get_error_message();
      fw_si_record_delta_index_diagnostics(
        false,
        array(
          'reason'       => 'wp_remote_error',
          'detail'       => function_exists( 'mb_substr' ) ? mb_substr( $em, 0, 400 ) : substr( $em, 0, 400 ),
          'items_pushed' => count( $items ),
          'remove_ids_n' => count( $remove_ids ),
        )
      );
    }
    return false;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  // A.0-4.1 Phase 2: async — API accepted delta and will process in background.
  if ( $code === 202 ) {
    $res_body = wp_remote_retrieve_body( $response );
    $decoded  = json_decode( $res_body, true );
    $job_id   = ( is_array( $decoded ) && ! empty( $decoded['job_id'] ) ) ? (string) $decoded['job_id'] : '';
    if ( $job_id === '' ) {
      return false;
    }
    $GLOBALS['fw_si_last_delta_ack'] = array(
      'job_id'   => $job_id,
      'flush_at' => isset( $decoded['flush_at'] ) ? (int) $decoded['flush_at'] : 0,
    );
    if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
      fw_si_record_delta_index_diagnostics( true, array( 'async' => true, 'job_id' => $job_id, 'items_pushed' => count( $items ), 'remove_ids_n' => count( $remove_ids ) ) );
    }
    // Removals: drop caches that still list those ids. Adds: clear overlapping queries now so live
    // previews don't keep pre-index rankings until confirmation (doc-id invalidation can't see new ids).
    if ( ! empty( $remove_ids ) && function_exists( 'fw_si_query_cache_invalidate_for_doc_ids' ) ) {
      fw_si_query_cache_invalidate_for_doc_ids( array_values( array_map( 'strval', $remove_ids ) ) );
    }
    if ( ! empty( $items ) && function_exists( 'fw_si_query_cache_invalidate_for_page_tokens' ) ) {
      fw_si_query_cache_invalidate_for_page_tokens( fw_si_query_cache_tokens_for_items( $items ) );
    }
    return 'pending';
  }
  if ( $code < 200 || $code >= 300 ) {
    $res_body = wp_remote_retrieve_body( $response );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index delta POST HTTP ' . $code . ': ' . substr( $res_body, 0, 500 ) );
    }
    if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
      $excerpt = function_exists( 'mb_substr' ) ? mb_substr( (string) $res_body, 0, 400 ) : substr( (string) $res_body, 0, 400 );
      fw_si_record_delta_index_diagnostics(
        false,
        array(
          'reason'         => 'http_error',
          'http_code'      => $code,
          'detail'         => $excerpt,
          'items_pushed'   => count( $items ),
          'remove_ids_n'   => count( $remove_ids ),
        )
      );
    }
    return false;
  }

  $res_body = wp_remote_retrieve_body( $response );
  $decoded  = json_decode( $res_body, true );
  $committed_known = is_array( $decoded ) && array_key_exists( 'committed', $decoded );
  $committed = ! $committed_known || ! empty( $decoded['committed'] );

  // Invalidate only cached queries that contain the affected doc IDs (keep other 99).
  if ( function_exists( 'fw_si_query_cache_invalidate_for_doc_ids' ) ) {
    $affected_ids = array_values( array_map( 'strval', $remove_ids ) );
    foreach ( $items as $item ) {
      if ( is_array( $item ) && isset( $item['id'] ) ) {
        $affected_ids[] = (string) $item['id'];
      }
    }
    $affected_ids = array_values( array_unique( $affected_ids ) );
    if ( ! empty( $affected_ids ) ) {
      fw_si_query_cache_invalidate_for_doc_ids( $affected_ids );
    }
  }

  // Token overlap clears queries that should start ranking the new docs (incl. live previews).
  // Run even when the API buffers/async-acks so a later flush is not required for cache correctness.
  if ( ! empty( $items ) && function_exists( 'fw_si_query_cache_invalidate_for_page_tokens' ) ) {
    fw_si_query_cache_invalidate_for_page_tokens( fw_si_query_cache_tokens_for_items( $items ) );
  }

  if ( ! $committed ) {
    $GLOBALS['fw_si_last_delta_ack'] = array(
      'job_id'   => '',
      'flush_at' => isset( $decoded['flush_at'] ) ? (int) $decoded['flush_at'] : 0,
    );
    if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
      fw_si_record_delta_index_diagnostics(
        true,
        array(
          'buffered'     => true,
          'items_pushed' => count( $items ),
          'remove_ids_n' => count( $remove_ids ),
        )
      );
    }
    return 'buffered';
  }

  if ( function_exists( 'fw_si_sync_local_index_stats_from_api' ) && ! $committed_known ) {
    fw_si_sync_local_index_stats_from_api();
  }

  if ( function_exists( 'fw_si_merge_delta_into_last_api_index_doc_map' ) ) {
    fw_si_merge_delta_into_last_api_index_doc_map( $items, $remove_ids );
  }

  if ( function_exists( 'fw_si_record_delta_index_diagnostics' ) ) {
    fw_si_record_delta_index_diagnostics(
      true,
      array(
        'items_pushed' => count( $items ),
        'remove_ids_n' => count( $remove_ids ),
      )
    );
  }

  do_action( 'fw_si_index_delta_committed' );
  return true;
}

/**
 * POST index items to API; return decoded blob or null on failure.
 *
 * @param array<int, array> $items       From fw_si_index_to_api_items().
 * @param array|null        $synonym_map Optional. Canonical → phrase list.
 * @return array|null Decoded index blob (token_map, content, media, product, etc.) or null.
 */
function fw_si_post_index_to_api( array $items, $synonym_map = null ) {
  $base = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/index' ) : fw_si_get_api_base_url();
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    fw_si_push_attempt_fail( 'v1/index', 'empty_site_id', 'Set Site ID in plugin Tools / licensing.' );
    return null;
  }
  if ( $base === '' ) {
    fw_si_push_attempt_fail( 'v1/index', 'empty_base_url', 'Worker/Query API base URL is missing or blocked.' );
    return null;
  }
  $url = $base . '/v1/index';
  $body = [ 'items' => $items ];
  if ( $synonym_map !== null && is_array( $synonym_map ) ) {
    $body['synonym_map'] = empty( $synonym_map ) ? (object) [] : (object) $synonym_map;
  }
  if ( function_exists( 'fw_si_append_search_locale_to_index_body' ) ) {
    fw_si_append_search_locale_to_index_body( $body );
  }
  // py-1.5: API applies homepage_boost to content item whose id equals page_on_front
  $page_on_front = (int) get_option( 'page_on_front', 0 );
  $body['page_on_front'] = $page_on_front;
  $full_encoded = wp_json_encode( $body );
  $full_headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $full_headers = fw_si_merge_hmac_headers( $full_headers, 'POST', $url, $full_encoded );
  }
  $response = wp_remote_post(
    $url,
    [
      'timeout' => 60,
      'headers' => $full_headers,
      'body'    => $full_encoded,
    ]
  );
  if ( is_wp_error( $response ) ) {
    fw_si_push_attempt_fail( 'v1/index', 'wp_http_error', $response->get_error_message() );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index POST wp_error: ' . $response->get_error_message() );
    }
    return null;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  // A.0-4.1 Phase 2: async mode — API returns 202 with job_id.
  if ( $code === 202 ) {
    $res_body = wp_remote_retrieve_body( $response );
    $decoded  = json_decode( $res_body, true );
    if ( is_array( $decoded ) && ! empty( $decoded['job_id'] ) ) {
      return array( '_async' => true, 'job_id' => (string) $decoded['job_id'], 'poll_url' => isset( $decoded['poll_url'] ) ? (string) $decoded['poll_url'] : '' );
    }
    fw_si_push_attempt_fail( 'v1/index', 'async_202_no_job_id', $res_body );
    return null;
  }
  if ( $code < 200 || $code >= 300 ) {
    $res_body = wp_remote_retrieve_body( $response );
    fw_si_push_attempt_fail( 'v1/index', 'http_' . $code, $res_body );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API index POST HTTP ' . $code . ': ' . substr( $res_body, 0, 500 ) );
    }
    return null;
  }
  $res_body = wp_remote_retrieve_body( $response );
  $decoded  = json_decode( $res_body, true );
  if ( ! is_array( $decoded ) && fw_si_debug_api_http_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] API index POST response was not valid JSON array.' );
  }
  if ( is_array( $decoded ) ) {
    $GLOBALS['fw_si_last_index_http_decoded'] = $decoded;
  }
  $blob = fw_si_unwrap_api_index_blob( $decoded );
  if ( ! is_array( $blob ) ) {
    $hint = is_array( $decoded )
      ? 'top_keys=' . implode( ',', array_slice( array_keys( $decoded ), 0, 20 ) )
      : 'json_not_object';
    fw_si_push_attempt_fail( 'v1/index', 'response_not_index_blob', $hint );
    return null;
  }
  return $blob;
}

if ( ! defined( 'FW_SI_OPTION_API_BACKOFF' ) ) {
  /** Option: visitor searches skip the API until this time (after HTTP 429 Retry-After, or the API not answering). */
  define( 'FW_SI_OPTION_API_BACKOFF', 'fw_si_api_backoff' );
}

/**
 * Active API pause for visitor searches: ['until' => unix time, 'code' => 429 or 0], or [] when none.
 * Stored autoloaded, so checking it on every search costs no database query.
 *
 * @return array{until?:int,code?:int}
 */
function fw_si_api_backoff(): array {
  $v = get_option( FW_SI_OPTION_API_BACKOFF, null );
  if ( $v === null ) {
    add_option( FW_SI_OPTION_API_BACKOFF, [], '', true );
    return [];
  }
  return ( is_array( $v ) && (int) ( $v['until'] ?? 0 ) > time() ) ? $v : [];
}

/**
 * Pause visitor searches for $seconds (1–120). A longer pause already running is kept.
 *
 * @param int $seconds Pause length.
 * @param int $code    429 (service asked to slow down) or 0 (service did not answer).
 */
function fw_si_api_backoff_start( int $seconds, int $code ): void {
  $until = time() + max( 1, min( 120, $seconds ) );
  $cur   = fw_si_api_backoff();
  if ( (int) ( $cur['until'] ?? 0 ) >= $until ) {
    return;
  }
  update_option( FW_SI_OPTION_API_BACKOFF, [ 'until' => $until, 'code' => $code ], true );
}

/**
 * Start a pause when the service answered 429 (uses its Retry-After) or could not be reached in time.
 * Without it, every search during the burst or outage holds a PHP worker for the full HTTP timeout.
 *
 * @param array|WP_Error $response wp_remote_post() result.
 */
function fw_si_api_backoff_note_response( $response ): void {
  if ( is_wp_error( $response ) ) {
    /**
     * Seconds visitor searches skip the API after it could not be reached in time.
     *
     * @param int $seconds Default 10.
     */
    fw_si_api_backoff_start( (int) apply_filters( 'fw_si_api_unreachable_pause_seconds', 10 ), 0 );
    return;
  }
  if ( (int) wp_remote_retrieve_response_code( $response ) === 429 ) {
    $retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
    fw_si_api_backoff_start( $retry > 0 ? $retry : 5, 429 );
  }
}

/**
 * Tell the service to count a visitor search that was answered from the local cache.
 * Does not send the cached results and does not ask the service to rank again.
 *
 * @param string $query        Search text the visitor submitted.
 * @param string $live_session Optional live search session id; the service counts one search per session.
 * @param bool   $is_preview   True for a Predictive Search preview.
 * @param string $source       'smart404' for a Smart 404 recovery search; empty otherwise.
 * @param string $crawler      Search engine or AI crawler short name; empty for visitors.
 * @param string $crawler_ip   The crawler request's address, verified by the service.
 * @return bool True when the service counted the search.
 */
function fw_si_report_cached_search_usage( string $query, string $live_session = '', bool $is_preview = false, string $source = '', string $crawler = '', string $crawler_ip = '' ): bool {
  $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $site_id === '' || $query === '' ) {
    return false;
  }
  if ( function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $query ) ) {
    return false;
  }
  // The cached results are still shown; the search is just not counted while the service asked for a pause.
  if ( fw_si_api_backoff() ) {
    return false;
  }
  $base = fw_si_get_api_base_url();
  $url  = $base . '/v1/query-count';
  $body = [ 'query' => $query ];
  if ( function_exists( 'fw_si_tier' ) ) {
    $body['tier'] = fw_si_tier();
  }
  if ( $source === 'smart404' ) {
    $body['source'] = 'smart404';
  }
  if ( $crawler !== '' && ! $is_preview ) {
    $body['crawler']    = $crawler;
    $body['crawler_ip'] = $crawler_ip;
  }
  if ( $live_session !== '' ) {
    // A preview, or the results page reached from the typing session (counted differently).
    if ( $is_preview ) {
      $body['live'] = true;
    }
    $body['live_session'] = $live_session;
  }
  $encoded = wp_json_encode( $body );
  $headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $encoded );
  }
  $response = wp_remote_post(
    $url,
    [
      /**
       * Seconds a visitor's page waits for the service to count a cached search.
       *
       * @param int $timeout Default 3.
       */
      'timeout' => (int) apply_filters( 'fw_si_query_count_timeout', 3 ),
      'headers' => $headers,
      'body'    => $encoded,
    ]
  );
  fw_si_api_backoff_note_response( $response );
  if ( is_wp_error( $response ) ) {
    return false;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code < 200 || $code >= 300 ) {
    $err     = json_decode( wp_remote_retrieve_body( $response ), true );
    $refusal = function_exists( 'fw_si_service_refusal_code' ) && is_array( $err ) && isset( $err['detail'] ) && is_string( $err['detail'] )
      ? fw_si_service_refusal_code( $code, $err['detail'] ) : '';
    if ( $refusal !== '' ) {
      // This cached search was already shown; the next ones use WordPress search.
      fw_si_search_fallback_set( $refusal );
    }
    return false;
  }
  $decoded = json_decode( wp_remote_retrieve_body( $response ), true );
  return is_array( $decoded ) && ! empty( $decoded['usage_counted'] );
}

/**
 * Run search query via the search service; return payload or null. Cache by query when not debug.
 * When options['debug'] is true, use the debug endpoint and return payload with debug_results (no cache).
 *
 * @param string $query   Search query string.
 * @param array  $options Optional. ['debug' => true] = use debug endpoint and return debug_results.
 *                        ['filters' => array] = API-side embed/scope filters (included in cache key).
 *                        ['live_session' => string] = live search session id (one counted search per session).
 *                        ['live_preview' => int] = live search preview: completes a partial last word, top N results.
 *                        ['source' => 'smart404'] = Smart 404 recovery search (the service drops scanner path probes).
 *                        ['skip_cache' => true] = do not read/write the query transient (harness / after deploy).
 *                        ['skip_log' => true] = do not count usage or write precache logs.
 * @return array|null Payload (all, content, media, ...) or debug payload (debug_results); null on failure.
 */
function fw_si_query_api( string $query, array $options = [] ) {
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API query skipped: site_id is empty (home_url host may be empty or not set).' );
    }
    return null;
  }
  if ( function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $query ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] Junk query blocked: ' . substr( $query, 0, 120 ) );
    }
    return null;
  }
  $is_debug = ! empty( $options['debug'] );
  $filters  = isset( $options['filters'] ) && is_array( $options['filters'] ) ? $options['filters'] : [];
  if ( ! empty( $filters ) ) {
    ksort( $filters );
    foreach ( $filters as &$filter_value ) {
      if ( is_array( $filter_value ) && array_keys( $filter_value ) === range( 0, count( $filter_value ) - 1 ) ) {
        sort( $filter_value );
      }
    }
    unset( $filter_value );
  }
  $filters_cache = empty( $filters ) ? '' : wp_json_encode( $filters );
  // Shopping view filter drawer: recognized words, starting set, counts. Part of the cache key.
  $facets = isset( $options['facets'] ) && is_array( $options['facets'] ) ? $options['facets'] : null;
  if ( $facets !== null ) {
    $filters_cache .= "\0facets:" . wp_json_encode( $facets );
  }
  $live_preview = isset( $options['live_preview'] ) ? max( 0, (int) $options['live_preview'] ) : 0;
  // Category pool is a different response from the filtered list. Its own cache entry,
  // so an upgrade does not serve a response stored before the pool was requested.
  $pool = ( $live_preview === 0 && isset( $options['pool'] ) && $options['pool'] === 'category' ) ? 'category' : '';
  if ( $pool !== '' ) {
    $filters_cache .= "\0pool:" . $pool;
  }
  // Bake-off harness: ai true/false must not share a cache entry with the default (omit).
  $ai_opt = null;
  if ( array_key_exists( 'ai', $options ) ) {
    if ( $options['ai'] === true || $options['ai'] === 1 || $options['ai'] === '1' ) {
      $ai_opt = true;
    } elseif ( $options['ai'] === false || $options['ai'] === 0 || $options['ai'] === '0' ) {
      $ai_opt = false;
    }
  }
  if ( $ai_opt !== null ) {
    $filters_cache .= "\0ai:" . ( $ai_opt ? '1' : '0' );
  }
  // Shopping product sort — own cache entry per order.
  $sort_opt = '';
  if ( ! empty( $options['sort'] ) && is_string( $options['sort'] ) ) {
    $sort_opt = sanitize_key( $options['sort'] );
    if ( $sort_opt !== '' && $sort_opt !== 'relevance' ) {
      $filters_cache .= "\0sort:" . $sort_opt;
    }
  }
  $query_norm = preg_replace( '/\s+/', '', trim( $query ) );
  $is_wildcard = ( $query_norm === '*' );
  $cache_ttl = $is_debug ? 0 : apply_filters( 'fw_si_query_api_cache_ttl', function_exists( 'fw_si_query_cache_ttl_seconds_until_3am' ) ? fw_si_query_cache_ttl_seconds_until_3am() : ( 30 * DAY_IN_SECONDS ) );
  $tier_for_cache = function_exists( 'fw_si_tier' ) ? fw_si_tier() : 'free';
  $search_loc     = function_exists( 'fw_si_get_effective_search_content_locale' ) ? fw_si_get_effective_search_content_locale() : 'en';
  $cache_key      = 'fw_si_query_' . md5( $site_id . "\0" . $query . "\0" . $tier_for_cache . "\0" . $search_loc . "\0" . $filters_cache );
  $qt_api_debug   = fw_si_debug_api_http_log_enabled();
  $live_session   = isset( $options['live_session'] ) && is_string( $options['live_session'] ) && preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $options['live_session'] )
    ? $options['live_session']
    : '';
  $search_source  = ( isset( $options['source'] ) && $options['source'] === 'smart404' ) ? 'smart404' : '';
  $crawler        = ( $live_preview === 0 && isset( $options['crawler'] ) && is_string( $options['crawler'] ) ) ? sanitize_key( $options['crawler'] ) : '';
  $crawler_ip     = ( $crawler !== '' && isset( $options['crawler_ip'] ) && is_string( $options['crawler_ip'] ) ) ? $options['crawler_ip'] : '';
  // Transient cache applies to all tiers so repeat queries avoid POST /v1/query. Return true from
  // fw_si_query_api_skip_transient_cache to bypass (e.g. if service-supplied attribution HTML must stay in lockstep with usage before TTL).
  $fw_si_skip_query_cache = ! empty( $options['skip_cache'] )
    || (bool) apply_filters( 'fw_si_query_api_skip_transient_cache', false, $tier_for_cache, $query );
  // A cached results-page search has the results page's All tab; skip it when Predictive Search has its own.
  $fw_si_live_own_all = $live_preview > 0 && function_exists( 'fw_si_all_tab_live_override_active' ) && fw_si_all_tab_live_override_active();
  // Never use cache for wildcard so we don't return a stale capped payload (e.g. 21 results).
  if ( ! $is_debug && $cache_ttl > 0 && ! $is_wildcard && ! $fw_si_skip_query_cache && ! $fw_si_live_own_all ) {
    $cached = fw_si_query_cache_get( $cache_key );
    if ( is_array( $cached ) && array_key_exists( 'all', $cached ) ) {
      $cached_empty = empty( $cached['all'] ) && ( empty( $cached['result_count'] ) || (int) $cached['result_count'] === 0 );
      if ( ! $cached_empty ) {
        if ( $qt_api_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] api_source=cache query=' . substr( $query, 0, 40 ) ); }
        if ( function_exists( 'fw_si_query_cache_extend_ttl' ) ) {
          fw_si_query_cache_extend_ttl( $cache_key );
        }
        // A visitor's plain repeat search is counted from WP-Cron in a batch, so the page does not wait for it.
        // Predictive Search sessions and crawler searches still ask the service now: their count depends on it.
        $plain_repeat = $live_session === '' && $live_preview === 0 && $crawler === '' && empty( $options['skip_log'] );
        // Analytics records a queued search only after the service counts it (fw_si_cached_search_queue_note_analytics()).
        if ( $plain_repeat && function_exists( 'fw_si_cached_search_queue_add' ) ) {
          $queued = fw_si_cached_search_queue_add( $query, $search_source );
          if ( $queued !== '' ) {
            $cached['_fw_usage_queued'] = $queued;
          }
        } elseif ( empty( $options['skip_log'] ) && function_exists( 'fw_si_report_cached_search_usage' ) && fw_si_report_cached_search_usage( $query, $live_session, $live_preview > 0, $search_source, $crawler, $crawler_ip ) ) {
          $cached['_fw_usage_counted'] = true;
        }
        return $cached;
      }
      delete_transient( $cache_key );
    }
  }
  if ( $live_preview > 0 ) {
    // Previews are cached apart from full results: the payload is trimmed and a partial last word may be completed.
    // Empty previews are cached briefly so a visitor retyping a miss does not re-query.
    // Word-list version changes with every index change, so object-cache hosts never serve previews from an old index.
    $cache_key = 'fw_si_query_live_' . md5( $cache_key . "\0" . $live_preview . "\0" . (string) get_option( 'fw_si_live_vocab_version', '' ) );
    if ( ! $is_debug && ! $is_wildcard && ! $fw_si_skip_query_cache ) {
      $cached = fw_si_query_cache_get( $cache_key );
      if ( is_array( $cached ) && array_key_exists( 'all', $cached ) ) {
        if ( empty( $options['skip_log'] ) && function_exists( 'fw_si_report_cached_search_usage' ) && fw_si_report_cached_search_usage( $query, $live_session, true ) ) {
          $cached['_fw_usage_counted'] = true;
        }
        return $cached;
      }
    }
  }
  $backoff = $is_debug ? [] : fw_si_api_backoff();
  if ( $backoff ) {
    $wait = max( 1, (int) $backoff['until'] - time() );
    return [
      '_fw_error'        => true,
      '_fw_error_code'   => (int) ( $backoff['code'] ?? 0 ),
      /* translators: %d: seconds until searches are sent to the service again */
      '_fw_error_detail' => sprintf( __( 'Searches paused for %d seconds after the service was busy or unreachable.', 'searchus' ), $wait ),
    ];
  }
  $base = fw_si_get_api_base_url();
  $url  = $is_debug ? ( $base . '/v1/debug/query' ) : ( $base . '/v1/query' );
  // Service uses stored config (pushed on save). Send tier so free-tier limits apply.
  $body = [ 'query' => $query ];
  $tier = function_exists( 'fw_si_tier' ) ? fw_si_tier() : 'free';
  $body['tier'] = $tier;
  if ( function_exists( 'fw_si_get_effective_search_content_locale' ) ) {
    $body['search_locale'] = fw_si_get_effective_search_content_locale();
  }
  if ( ! empty( $filters ) ) {
    $body['filters'] = $filters;
  }
  if ( $facets !== null && $live_preview === 0 ) {
    $body['facets'] = $facets;
  }
  if ( $pool !== '' ) {
    $body['pool'] = 'category';
  }
  if ( $ai_opt !== null ) {
    $body['ai'] = $ai_opt;
  }
  if ( $sort_opt !== '' && $sort_opt !== 'relevance' ) {
    $body['sort'] = $sort_opt;
  }
  if ( $live_session !== '' ) {
    $body['live_session'] = $live_session;
  }
  if ( $live_preview > 0 ) {
    $body['live']          = true;
    $body['preview_limit'] = $live_preview;
  }
  if ( $search_source !== '' ) {
    $body['source'] = $search_source;
  }
  if ( $crawler !== '' ) {
    $body['crawler']    = $crawler;
    $body['crawler_ip'] = $crawler_ip;
  }
  if ( ! $is_debug && function_exists( 'fw_si_query_cache_take_refresh' ) && fw_si_query_cache_take_refresh( $cache_key ) ) {
    $body['cache_refresh'] = true;
  }

  $headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  $headers['X-Tier'] = $tier;
  if ( ! empty( $options['skip_log'] ) ) {
    $headers['X-Precache'] = '1';
  }
  $query_encoded = wp_json_encode( $body );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $query_encoded );
  }

  $qt_http_start = $qt_api_debug ? microtime( true ) : 0;
  // A visitor's page holds a PHP worker while it waits; debug and pre-cache runs are not on a visitor's page.
  $visitor_wait = $is_debug || ! empty( $options['skip_log'] ) ? 15 : (int) apply_filters( 'fw_si_query_api_timeout', 6, $live_preview > 0 );
  $response = wp_remote_post(
    $url,
    [
      'timeout' => $visitor_wait,
      'headers' => $headers,
      'body'    => $query_encoded,
    ]
  );
  if ( ! $is_debug ) {
    fw_si_api_backoff_note_response( $response );
  }
  if ( $qt_api_debug ) { fw_si_plugin_diagnostic_log( '[FW_SI_QT] api_source=http query=' . substr( $query, 0, 40 ) . ' http_ms=' . round( ( microtime( true ) - $qt_http_start ) * 1000 ) ); }
  if ( is_wp_error( $response ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API query POST wp_error: ' . $response->get_error_message() );
    }
    if ( $is_debug ) {
      return [ '_error' => true, '_http_code' => 0, '_message' => $response->get_error_message() ];
    }
    return [
      '_fw_error'        => true,
      '_fw_error_code'   => 0,
      '_fw_error_detail' => $response->get_error_message(),
    ];
  }
  $code = wp_remote_retrieve_response_code( $response );
  if ( $code < 200 || $code >= 300 ) {
    $res_body = wp_remote_retrieve_body( $response );
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API query POST HTTP ' . $code . ': ' . substr( $res_body, 0, 500 ) );
    }
    if ( $is_debug ) {
      $detail_msg = 'HTTP ' . $code;
      $decoded_err = json_decode( $res_body, true );
      if ( is_array( $decoded_err ) && isset( $decoded_err['detail'] ) && is_string( $decoded_err['detail'] ) ) {
        $detail_msg = $decoded_err['detail'];
      }
      $out = [
        '_error'     => true,
        '_http_code' => (int) $code,
        '_message'   => $detail_msg,
        '_body'      => is_string( $res_body ) ? substr( $res_body, 0, 1000 ) : '',
      ];
      if ( $code === 404 || $code === 403 ) {
        $out['_hint'] = 'POST /v1/debug/query must be registered on the Search API. HTTP 404: deploy current API or wrong URL. HTTP 403: set FW_ENABLE_DEBUG_ROUTES=true on the API (staging/support).';
      }
      return $out;
    }
    $detail_msg = 'HTTP ' . $code;
    $decoded_err = json_decode( $res_body, true );
    if ( is_array( $decoded_err ) && isset( $decoded_err['detail'] ) && is_string( $decoded_err['detail'] ) ) {
      $detail_msg = $decoded_err['detail'];
    }
    return [
      '_fw_error'        => true,
      '_fw_error_code'   => (int) $code,
      '_fw_error_detail' => $detail_msg,
    ];
  }
  $res_body = wp_remote_retrieve_body( $response );
  $decoded  = json_decode( $res_body, true );
  if ( ! is_array( $decoded ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API query POST response was not valid JSON.' );
    }
    if ( $is_debug ) {
      return [ '_error' => true, '_http_code' => 200, '_message' => 'Response was not valid JSON.', '_body' => is_string( $res_body ) ? substr( $res_body, 0, 500 ) : '' ];
    }
    return null;
  }
  if ( $is_debug ) {
    return $decoded;
  }
  if ( ! array_key_exists( 'all', $decoded ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API query POST response was not valid payload (missing all key).' );
    }
    return null;
  }
  $fw_usage_counted = ! empty( $decoded['usage_counted'] );
  unset( $decoded['usage_counted'] );
  if ( function_exists( 'fw_si_service_attribution_store' ) ) {
    fw_si_service_attribution_store( $decoded );
  }
  if ( empty( $decoded['all'] ) && ( empty( $decoded['result_count'] ) || (int) $decoded['result_count'] === 0 ) && fw_si_debug_api_http_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] API query returned 0 results. query=' . substr( $query, 0, 80 ) . ' site_id=' . $site_id . ' (Reindex may have failed to push index for this site.)' );
  }
  // Don't cache when Stage/Dev domain limit reached so next request gets fresh check (e.g. after switching domain).
  if ( ! empty( $decoded['domain_limit_reached'] ) && $cache_ttl > 0 ) {
    delete_transient( $cache_key );
    if ( function_exists( 'fw_si_query_cache_unregister' ) ) {
      fw_si_query_cache_unregister( $cache_key );
    }
    if ( function_exists( 'fw_si_query_cache_unregister_key_from_docs' ) ) {
      fw_si_query_cache_unregister_key_from_docs( $cache_key );
    }
    return $decoded;
  }
  // Don't cache empty results so next search (e.g. after reindex/synonym fix) hits API again.
  $is_empty = empty( $decoded['all'] ) && ( empty( $decoded['result_count'] ) || (int) $decoded['result_count'] === 0 );
  if ( $live_preview > 0 ) {
    if ( $cache_ttl > 0 && ! $is_wildcard && ! $fw_si_skip_query_cache && empty( $decoded['live']['limit_reached'] ) ) {
      fw_si_query_cache_set( $cache_key, $decoded, $is_empty ? 10 * MINUTE_IN_SECONDS : $cache_ttl );
      // Register query→key so page-token invalidation can clear live previews when new docs are indexed
      // (doc-id invalidation alone misses brand-new products that were not in the old cached hit list).
      if ( ! $is_empty && function_exists( 'fw_si_query_cache_register' ) ) {
        fw_si_query_cache_register( $cache_key, $query );
      }
      if ( ! $is_empty && function_exists( 'fw_si_query_cache_register_doc_ids' ) ) {
        fw_si_query_cache_register_doc_ids( $cache_key, $decoded );
      }
    }
    if ( $fw_usage_counted && empty( $options['skip_log'] ) ) {
      $decoded['_fw_usage_counted'] = true;
    }
    return $decoded;
  }
  if ( $cache_ttl > 0 && ! $is_wildcard && ! $is_empty && ! $fw_si_skip_query_cache ) {
    fw_si_query_cache_set( $cache_key, $decoded, $cache_ttl );
    if ( function_exists( 'fw_si_query_cache_register' ) ) {
      fw_si_query_cache_register( $cache_key, $query );
    }
    if ( function_exists( 'fw_si_query_cache_register_doc_ids' ) ) {
      fw_si_query_cache_register_doc_ids( $cache_key, $decoded );
    }
    if ( function_exists( 'fw_si_query_cache_schedule_trim' ) ) {
      fw_si_query_cache_schedule_trim();
    }
    if ( ! $is_debug && empty( $options['skip_log'] ) && function_exists( 'fw_si_log_query_for_precache' ) ) {
      fw_si_log_query_for_precache( $query );
    }
  }
  if ( $is_empty && $cache_ttl > 0 ) {
    delete_transient( $cache_key );
    if ( function_exists( 'fw_si_query_cache_unregister' ) ) {
      fw_si_query_cache_unregister( $cache_key );
    }
    if ( function_exists( 'fw_si_query_cache_unregister_key_from_docs' ) ) {
      fw_si_query_cache_unregister_key_from_docs( $cache_key );
    }
  }
  if ( $fw_usage_counted && empty( $options['skip_log'] ) ) {
    $decoded['_fw_usage_counted'] = true;
  }
  return $decoded;
}

/**
 * Run multiple search queries in one API request (POST /v1/queries). Warms cache for each.
 * Falls back to false when API does not support the endpoint (404/501) or on error.
 *
 * @param array $queries List of query strings.
 * @param array $options Optional. ['skip_log' => true] to avoid logging (e.g. for pre-cache).
 * @return int|false Number of queries successfully cached, or false on failure / unsupported.
 */
function fw_si_query_api_batch( array $queries, array $options = [] ) {
  $site_id = fw_si_get_site_id();
  if ( $site_id === '' || empty( $queries ) ) {
    return false;
  }
  $queries = array_values( array_filter( array_map( 'trim', $queries ) ) );
  if ( empty( $queries ) ) {
    return false;
  }
  $base = fw_si_get_api_base_url();
  $url  = rtrim( $base, '/' ) . '/v1/queries';
  $tier = function_exists( 'fw_si_tier' ) ? fw_si_tier() : 'free';
  $body = [
    'queries' => $queries,
    'tier'    => $tier,
  ];
  $batch_headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
    'X-Tier'       => $tier,
  ];
  if ( ! empty( $options['skip_log'] ) ) {
    $batch_headers['X-Precache'] = '1';
  }
  $batch_encoded = wp_json_encode( $body );
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $batch_headers = fw_si_merge_hmac_headers( $batch_headers, 'POST', $url, $batch_encoded );
  }
  $response = wp_remote_post(
    $url,
    [
      'timeout' => 60,
      'headers' => $batch_headers,
      'body'    => $batch_encoded,
    ]
  );
  if ( is_wp_error( $response ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API queries batch POST wp_error: ' . $response->get_error_message() );
    }
    return false;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code === 404 || $code === 501 ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API queries batch POST ' . $code . ' (endpoint not implemented).' );
    }
    return false;
  }
  if ( $code < 200 || $code >= 300 ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      $res_body = wp_remote_retrieve_body( $response );
      fw_si_plugin_diagnostic_log( '[FW_SI] API queries batch POST HTTP ' . $code . ': ' . substr( $res_body, 0, 500 ) );
    }
    return false;
  }
  $res_body = wp_remote_retrieve_body( $response );
  $decoded  = json_decode( $res_body, true );
  if ( ! is_array( $decoded ) || ! isset( $decoded['results'] ) || ! is_array( $decoded['results'] ) ) {
    if ( fw_si_debug_api_http_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] API queries batch response missing or invalid results array.' );
    }
    return false;
  }
  $cache_ttl = apply_filters( 'fw_si_query_api_cache_ttl', function_exists( 'fw_si_query_cache_ttl_seconds_until_3am' ) ? fw_si_query_cache_ttl_seconds_until_3am() : ( 30 * DAY_IN_SECONDS ) );
  $tier_for_cache = $tier;
  $search_loc_batch = function_exists( 'fw_si_get_effective_search_content_locale' ) ? fw_si_get_effective_search_content_locale() : 'en';
  $skip_log = ! empty( $options['skip_log'] );
  $cached = 0;
  $results_list = $decoded['results'];
  foreach ( $queries as $i => $query ) {
    $payload = isset( $results_list[ $i ] ) && is_array( $results_list[ $i ] ) ? $results_list[ $i ] : null;
    if ( $payload === null || ! array_key_exists( 'all', $payload ) ) {
      continue;
    }
    $q = isset( $payload['query'] ) && is_string( $payload['query'] ) ? $payload['query'] : $query;
    $cache_key = 'fw_si_query_' . md5( $site_id . "\0" . $q . "\0" . $tier_for_cache . "\0" . $search_loc_batch . "\0" );
    $is_empty = empty( $payload['all'] ) && ( empty( $payload['result_count'] ) || (int) $payload['result_count'] === 0 );
    if ( $is_empty || ! empty( $payload['domain_limit_reached'] ) ) {
      if ( $is_empty && $cache_ttl > 0 ) {
        delete_transient( $cache_key );
        if ( function_exists( 'fw_si_query_cache_unregister' ) ) {
          fw_si_query_cache_unregister( $cache_key );
        }
        if ( function_exists( 'fw_si_query_cache_unregister_key_from_docs' ) ) {
          fw_si_query_cache_unregister_key_from_docs( $cache_key );
        }
      }
      continue;
    }
    if ( $cache_ttl > 0 ) {
      fw_si_query_cache_set( $cache_key, $payload, $cache_ttl );
      if ( function_exists( 'fw_si_query_cache_register' ) ) {
        fw_si_query_cache_register( $cache_key, $q );
      }
      if ( function_exists( 'fw_si_query_cache_register_doc_ids' ) ) {
        fw_si_query_cache_register_doc_ids( $cache_key, $payload );
      }
      $cached++;
      if ( ! $skip_log && function_exists( 'fw_si_log_query_for_precache' ) ) {
        fw_si_log_query_for_precache( $q );
      }
    }
  }
  if ( $cached > 0 && function_exists( 'fw_si_query_cache_trim_to_top' ) ) {
    fw_si_query_cache_trim_to_top();
  }
  return $cached;
}

