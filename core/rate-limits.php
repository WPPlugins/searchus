<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Layered rate limit constants by tier (F1.1i).
 *
 * RPM/burst-style limits for API abuse protection. Free monthly query caps
 * are enforced on the API (license_usage), not via the Free `daily_cap` key below
 * (kept as a numeric legacy field name in tier metadata only).
 *
 * Layered protection by tier.
 */

// Free
define( 'FW_SI_FREE_PER_VISITOR_QPS', 1 );
define( 'FW_SI_FREE_PER_VISITOR_BURST', 3 );
define( 'FW_SI_FREE_GLOBAL_QPS', 15 );
define( 'FW_SI_FREE_DAILY_CAP', 1000 );
define( 'FW_SI_FREE_DAILY_WARNING_AT', 800 ); // 80%
if ( ! defined( 'FW_SI_REINDEX_SETUP_WINDOW_SECONDS' ) ) {
  define( 'FW_SI_REINDEX_SETUP_WINDOW_SECONDS', 7 * 24 * 3600 );
}
if ( ! defined( 'FW_SI_REINDEX_COOLDOWN_SECONDS' ) ) {
  define( 'FW_SI_REINDEX_COOLDOWN_SECONDS', 24 * 3600 );
}

// Paid Basic
define( 'FW_SI_BASIC_PER_VISITOR_QPS', 2 );
define( 'FW_SI_BASIC_PER_VISITOR_BURST', 5 );
define( 'FW_SI_BASIC_GLOBAL_SUSTAINED_QPS', 20 );
define( 'FW_SI_BASIC_GLOBAL_BURST_QPS', 100 );
define( 'FW_SI_BASIC_GLOBAL_BURST_SECONDS', 10 );
define( 'FW_SI_BASIC_DAILY_CAP', 20000 );

// Paid Pro
define( 'FW_SI_PRO_PER_VISITOR_QPS', 3 );
define( 'FW_SI_PRO_PER_VISITOR_BURST', 10 );
define( 'FW_SI_PRO_GLOBAL_SUSTAINED_QPS', 60 );
define( 'FW_SI_PRO_GLOBAL_BURST_QPS', 150 );
define( 'FW_SI_PRO_GLOBAL_BURST_SECONDS', 15 );
define( 'FW_SI_PRO_DAILY_CAP', 500000 );
define( 'FW_SI_PRO_MONTHLY_SOFT_CAP', 5000000 );

/**
 * True when the site is still inside the first-activation setup window (7 days).
 *
 * Used by SearchUs Dev Tools for reindex-limit diagnostics only — not for production reindex gating
 * (limits come from GET /v1/usage and the API reindex endpoints).
 */
function fw_si_reindex_is_in_setup( ?int $at_timestamp = null ): bool {
  $option_key = defined( 'FW_SI_OPTION_FIRST_ACTIVATED_AT' )
    ? FW_SI_OPTION_FIRST_ACTIVATED_AT
    : 'fw_si_first_activated_at';
  $now = $at_timestamp ?? time();
  $first_activated = (int) get_option( $option_key, 0 );

  return $first_activated > 0
    && ( $now - $first_activated ) <= FW_SI_REINDEX_SETUP_WINDOW_SECONDS;
}

/**
 * Seconds until next allowed reindex for current tier.
 *
 * Returns:
 * - 0 when reindex is allowed now
 * - remaining cooldown seconds when blocked (API usage or last 429 cache)
 */
function fw_si_reindex_seconds_until_next_allowed( ?int $at_timestamp = null ): int {
  $elig = fw_si_get_reindex_eligibility( false );
  return empty( $elig['allowed'] ) ? max( 0, (int) $elig['retry_after_seconds'] ) : 0;
}

/** @var string Option: unix timestamp until reindex is allowed (from last API 429). */
if ( ! defined( 'FW_SI_OPTION_REINDEX_BLOCKED_UNTIL' ) ) {
  define( 'FW_SI_OPTION_REINDEX_BLOCKED_UNTIL', 'fw_si_reindex_blocked_until' );
}

/**
 * Store reindex block until timestamp from API retry_after_seconds.
 *
 * @param int    $retry_after_seconds From API.
 * @param string $limit_code          Optional API code.
 * @param string $detail              Optional API detail message.
 */
function fw_si_record_reindex_api_block( $retry_after_seconds, $limit_code = '', $detail = '' ) {
  $retry_after_seconds = max( 0, (int) $retry_after_seconds );
  if ( $retry_after_seconds <= 0 ) {
    return;
  }
  $until = time() + $retry_after_seconds;
  update_option( FW_SI_OPTION_REINDEX_BLOCKED_UNTIL, $until, false );
  wp_cache_delete( FW_SI_OPTION_REINDEX_BLOCKED_UNTIL, 'options' );
  update_option(
    'fw_si_reindex_blocked_meta',
    array(
      'limit_code' => (string) $limit_code,
      'detail'     => (string) $detail,
      'recorded_at'=> time(),
    ),
    false
  );
  wp_cache_delete( 'fw_si_reindex_blocked_meta', 'options' );
}

/**
 * Clear cached reindex block after successful push or when API says allowed.
 */
function fw_si_clear_reindex_api_block() {
  delete_option( FW_SI_OPTION_REINDEX_BLOCKED_UNTIL );
  delete_option( 'fw_si_reindex_blocked_meta' );
  wp_cache_delete( FW_SI_OPTION_REINDEX_BLOCKED_UNTIL, 'options' );
  wp_cache_delete( 'fw_si_reindex_blocked_meta', 'options' );
}

/**
 * Cached block retry seconds remaining (0 if none or expired).
 *
 * @return int
 */
function fw_si_get_cached_reindex_block_retry_after(): int {
  $until = (int) get_option( FW_SI_OPTION_REINDEX_BLOCKED_UNTIL, 0 );
  if ( $until <= 0 ) {
    return 0;
  }
  $remaining = $until - time();
  if ( $remaining <= 0 ) {
    fw_si_clear_reindex_api_block();
    return 0;
  }
  return $remaining;
}

/**
 * Normalize reindex eligibility from GET /v1/usage fields.
 *
 * @param array<string, mixed> $usage Usage payload.
 * @return array{allowed:bool,retry_after_seconds:int,limit_code:string,message:string,source:string}|null Null when usage lacks fields.
 */
function fw_si_reindex_eligibility_from_usage( array $usage ) {
  if ( ! array_key_exists( 'reindex_allowed', $usage ) ) {
    return null;
  }
  $allowed = ! empty( $usage['reindex_allowed'] );
  $retry   = isset( $usage['reindex_retry_after_seconds'] ) ? max( 0, (int) $usage['reindex_retry_after_seconds'] ) : 0;
  $code    = isset( $usage['reindex_limit_code'] ) && is_string( $usage['reindex_limit_code'] ) ? $usage['reindex_limit_code'] : '';
  $message = isset( $usage['reindex_limit_message'] ) && is_string( $usage['reindex_limit_message'] ) ? trim( $usage['reindex_limit_message'] ) : '';
  if ( $message === '' && ! empty( $usage['message'] ) && is_string( $usage['message'] ) ) {
    $message = trim( $usage['message'] );
  }
  return array(
    'allowed'              => $allowed,
    'retry_after_seconds'  => $allowed ? 0 : $retry,
    'limit_code'           => $code,
    'message'              => $message,
    'source'               => 'usage',
  );
}

/**
 * Whether a full reindex is allowed (API usage authoritative; 429 cache fallback).
 *
 * @param bool $force_refresh When true, bypass per-request usage cache.
 * @return array{allowed:bool,retry_after_seconds:int,limit_code:string,message:string,source:string}
 */
function fw_si_get_reindex_eligibility( $force_refresh = false ) {
  $fallback_allowed = array(
    'allowed'             => true,
    'retry_after_seconds' => 0,
    'limit_code'          => '',
    'message'             => '',
    'source'              => 'unknown',
  );

  if ( function_exists( 'fw_si_fetch_usage_from_api' ) ) {
    $usage = fw_si_fetch_usage_from_api( $force_refresh );
    if ( is_array( $usage ) && ! empty( $usage['invalid'] ) ) {
      $usage = null;
    }
    if ( is_array( $usage ) ) {
      $from_usage = fw_si_reindex_eligibility_from_usage( $usage );
      if ( $from_usage !== null ) {
        if ( $from_usage['allowed'] ) {
          fw_si_clear_reindex_api_block();
          return $from_usage;
        }
        if ( $from_usage['retry_after_seconds'] > 0 ) {
          fw_si_record_reindex_api_block(
            $from_usage['retry_after_seconds'],
            $from_usage['limit_code'],
            $from_usage['message']
          );
        }
        return $from_usage;
      }
      if ( function_exists( 'fw_si_probe_full_reindex_allowed_via_api' ) ) {
        $probe = fw_si_probe_full_reindex_allowed_via_api();
        if ( $probe !== null ) {
          if ( $probe['allowed'] ) {
            fw_si_clear_reindex_api_block();
            return $probe;
          }
          if ( $probe['retry_after_seconds'] > 0 ) {
            fw_si_record_reindex_api_block(
              $probe['retry_after_seconds'],
              $probe['limit_code'],
              $probe['message']
            );
          }
          return $probe;
        }
      }
    }
  }

  $cached_retry = fw_si_get_cached_reindex_block_retry_after();
  if ( $cached_retry > 0 ) {
    $meta    = get_option( 'fw_si_reindex_blocked_meta', array() );
    $meta    = is_array( $meta ) ? $meta : array();
    $detail  = isset( $meta['detail'] ) ? (string) $meta['detail'] : '';
    $code    = isset( $meta['limit_code'] ) ? (string) $meta['limit_code'] : '';
    if ( $detail === '' ) {
      $detail = __( 'Reindex limit reached. Try again later or manage your plan on the SearchUs account site.', 'searchus' );
    }
    return array(
      'allowed'             => false,
      'retry_after_seconds' => $cached_retry,
      'limit_code'          => $code,
      'message'             => $detail,
      'source'              => 'cache',
    );
  }

  return $fallback_allowed;
}

/**
 * Admin notice payload when reindex is blocked (dialog / AJAX).
 *
 * @param array{allowed:bool,retry_after_seconds:int,limit_code:string,message:string} $elig From fw_si_get_reindex_eligibility().
 * @return array{message:string,message_html:string,upgrade_url:string,limit_code:string}
 */
function fw_si_build_reindex_limit_notice_from_eligibility( array $elig ) {
  $detail = isset( $elig['message'] ) ? (string) $elig['message'] : '';
  $code   = isset( $elig['limit_code'] ) ? (string) $elig['limit_code'] : '';
  $retry  = isset( $elig['retry_after_seconds'] ) ? max( 0, (int) $elig['retry_after_seconds'] ) : 0;
  $fake   = array(
    'attempts' => array(
      array(
        'detail' => wp_json_encode(
          array(
            'detail'              => $detail,
            'code'                => $code,
            'retry_after_seconds' => $retry,
          )
        ),
      ),
    ),
  );
  if ( function_exists( 'fw_si_build_index_push_failure_admin_notice' ) ) {
    return fw_si_build_index_push_failure_admin_notice( $fake );
  }
  return array(
    'message'      => $detail,
    'message_html' => '',
    'upgrade_url'  => (string) apply_filters( 'fw_si_manage_subscription_url', 'https://searchus.funnelwon.com/account' ),
    'limit_code'   => $code,
  );
}

/**
 * Record reindex block from failed push attempt log (HTTP 429).
 *
 * @param array<int, array<string, string>> $attempts Push diagnostics attempts.
 */
function fw_si_record_reindex_api_block_from_attempts( array $attempts ) {
  foreach ( $attempts as $attempt ) {
    if ( ! is_array( $attempt ) ) {
      continue;
    }
    $reason = isset( $attempt['reason'] ) ? (string) $attempt['reason'] : '';
    if ( strpos( $reason, 'http_429' ) !== 0 ) {
      continue;
    }
    if ( ! function_exists( 'fw_si_parse_api_error_body_for_display' ) ) {
      break;
    }
    $parsed = fw_si_parse_api_error_body_for_display( isset( $attempt['detail'] ) ? (string) $attempt['detail'] : '' );
    if ( $parsed['retry_after_seconds'] > 0 ) {
      fw_si_record_reindex_api_block(
        $parsed['retry_after_seconds'],
        $parsed['code'],
        $parsed['message']
      );
    } elseif ( $parsed['message'] !== '' ) {
      fw_si_record_reindex_api_block( FW_SI_REINDEX_COOLDOWN_SECONDS, $parsed['code'], $parsed['message'] );
    }
    break;
  }
}

/**
 * Get rate limit config for a tier.
 *
 * @param string $tier 'free'|'basic'|'pro'
 * @return array{per_visitor_qps:int,per_visitor_burst:int,global_sustained_qps:int|null,global_burst_qps:int|null,global_burst_seconds:int|null,daily_cap:int,monthly_soft_cap:int|null}
 */
function fw_si_get_rate_limits_for_tier( string $tier ): array {
  $tier = strtolower( $tier );
  switch ( $tier ) {
    case 'free':
      return [
        'per_visitor_qps'       => FW_SI_FREE_PER_VISITOR_QPS,
        'per_visitor_burst'     => FW_SI_FREE_PER_VISITOR_BURST,
        'global_sustained_qps'  => FW_SI_FREE_GLOBAL_QPS,
        'global_burst_qps'     => null,
        'global_burst_seconds'  => null,
        'daily_cap'             => FW_SI_FREE_DAILY_CAP,
        'monthly_soft_cap'      => null,
      ];
    case 'basic':
      return [
        'per_visitor_qps'       => FW_SI_BASIC_PER_VISITOR_QPS,
        'per_visitor_burst'     => FW_SI_BASIC_PER_VISITOR_BURST,
        'global_sustained_qps'  => FW_SI_BASIC_GLOBAL_SUSTAINED_QPS,
        'global_burst_qps'     => FW_SI_BASIC_GLOBAL_BURST_QPS,
        'global_burst_seconds'  => FW_SI_BASIC_GLOBAL_BURST_SECONDS,
        'daily_cap'             => FW_SI_BASIC_DAILY_CAP,
        'monthly_soft_cap'      => null,
      ];
    case 'pro':
      return [
        'per_visitor_qps'       => FW_SI_PRO_PER_VISITOR_QPS,
        'per_visitor_burst'     => FW_SI_PRO_PER_VISITOR_BURST,
        'global_sustained_qps'  => FW_SI_PRO_GLOBAL_SUSTAINED_QPS,
        'global_burst_qps'     => FW_SI_PRO_GLOBAL_BURST_QPS,
        'global_burst_seconds'  => FW_SI_PRO_GLOBAL_BURST_SECONDS,
        'daily_cap'             => FW_SI_PRO_DAILY_CAP,
        'monthly_soft_cap'      => FW_SI_PRO_MONTHLY_SOFT_CAP,
      ];
    default:
      return fw_si_get_rate_limits_for_tier( 'free' );
  }
}
