<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * FunnelWon Search Engine – Crawl confirmation
 *
 * A page the API accepted but has not confirmed stays in the crawl queue as
 * "Sent – waiting for confirmation" (option fw_si_crawl_awaiting, keyed by post ID).
 * It leaves only when the API says that fingerprint is stored.
 *
 * Checks run on a schedule from one WP-Cron event, batched in one request.
 * A page is resent only when the API says it is not stored, or stored as a
 * different version. An unreachable API only delays the next check.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'FW_SI_CRAWL_AWAITING', 'fw_si_crawl_awaiting' );
define( 'FW_SI_CRAWL_CONFIRM_HOOK', 'fw_si_crawl_confirm_check' );
define( 'FW_SI_CRAWL_CONFIRM_MAX_RESENDS', 3 );

/**
 * @return array<int, array<string, mixed>>
 */
function fw_si_get_crawl_awaiting() {
  wp_cache_delete( FW_SI_CRAWL_AWAITING, 'options' );
  $map = get_option( FW_SI_CRAWL_AWAITING, [] );
  return is_array( $map ) ? $map : [];
}

function fw_si_save_crawl_awaiting( array $map ) {
  if ( empty( $map ) ) {
    delete_option( FW_SI_CRAWL_AWAITING );
  } else {
    update_option( FW_SI_CRAWL_AWAITING, $map, false );
  }
  fw_si_schedule_crawl_confirm_check( $map );
}

function fw_si_crawl_awaiting_forget( $post_id ) {
  $map = fw_si_get_crawl_awaiting();
  if ( isset( $map[ (int) $post_id ] ) ) {
    unset( $map[ (int) $post_id ] );
    fw_si_save_crawl_awaiting( $map );
  }
}

function fw_si_clear_crawl_awaiting() {
  delete_option( FW_SI_CRAWL_AWAITING );
  wp_clear_scheduled_hook( FW_SI_CRAWL_CONFIRM_HOOK );
}

/**
 * Seconds between checks. The first value counts from the send, each next one from the previous check.
 * Removals use the save schedule. Filter fw_si_crawl_confirm_delays shortens these for testing.
 *
 * @return array<int, int>
 */
function fw_si_crawl_confirm_delays( $fast ) {
  $delays = $fast
    ? [ 10, 50, 240, HOUR_IN_SECONDS, 3 * HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS ]
    : [ 32 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 3 * HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS ];
  $delays = apply_filters( 'fw_si_crawl_confirm_delays', $delays, (bool) $fast );
  $delays = is_array( $delays ) ? array_values( array_filter( array_map( 'intval', $delays ), function ( $d ) {
    return $d > 0;
  } ) ) : [];
  return $delays ? $delays : [ HOUR_IN_SECONDS ];
}

/** Daily check for a page that ran out of scheduled checks. */
function fw_si_crawl_confirm_stuck_interval() {
  return max( 1, (int) apply_filters( 'fw_si_crawl_confirm_stuck_interval', DAY_IN_SECONDS ) );
}

function fw_si_crawl_entry_is_fast( array $entry ) {
  // Resends ride the regular flush, so they follow the background schedule.
  return ! empty( $entry['commit_now'] ) || ( ( $entry['action'] ?? '' ) === 'remove' && empty( $entry['resends'] ) );
}

/**
 * True when the API did not have this page and it is queued to be sent again.
 */
function fw_si_crawl_is_resend( $post_id ) {
  $map = fw_si_get_crawl_awaiting();
  $entry = $map[ (int) $post_id ] ?? null;
  return is_array( $entry ) && ! empty( $entry['requeued'] );
}

/**
 * When the API gave its next flush time, check just after it.
 */
function fw_si_crawl_after_flush( $flush_at, $now ) {
  $flush_at = (int) $flush_at;
  if ( $flush_at > $now && $flush_at <= $now + 2 * HOUR_IN_SECONDS ) {
    return $flush_at + (int) apply_filters( 'fw_si_crawl_confirm_flush_margin', 90 );
  }
  return 0;
}

/**
 * Set next_check_at after a check (or the send). Marks the entry stuck when the schedule runs out.
 */
function fw_si_crawl_schedule_entry( array $entry, $now, $flush_at = 0 ) {
  if ( ! empty( $entry['stuck'] ) ) {
    $entry['next_check_at'] = $now + fw_si_crawl_confirm_stuck_interval();
    return $entry;
  }
  $delays = fw_si_crawl_confirm_delays( fw_si_crawl_entry_is_fast( $entry ) );
  $step = (int) ( $entry['checks'] ?? 0 );
  if ( $step >= count( $delays ) ) {
    $entry['stuck'] = true;
    $entry['next_check_at'] = $now + fw_si_crawl_confirm_stuck_interval();
    return $entry;
  }
  $next = $now + $delays[ $step ];
  $after = fw_si_crawl_after_flush( $flush_at, $now );
  if ( $after > 0 && ( $step > 0 || ! fw_si_crawl_entry_is_fast( $entry ) ) ) {
    // Checks before the flush can only answer "waiting". A save's first check stays at about 10s.
    $next = $after;
  }
  $entry['next_check_at'] = max( $now + 1, $next );
  return $entry;
}

/**
 * Record a page the API accepted but has not confirmed.
 */
function fw_si_crawl_mark_awaiting( $post_id, $fingerprint, $action, $commit_now ) {
  $post_id = (int) $post_id;
  $action = $action === 'remove' ? 'remove' : 'index';
  $ack = isset( $GLOBALS['fw_si_last_delta_ack'] ) && is_array( $GLOBALS['fw_si_last_delta_ack'] ) ? $GLOBALS['fw_si_last_delta_ack'] : [];
  $map = fw_si_get_crawl_awaiting();
  $prev = isset( $map[ $post_id ] ) && is_array( $map[ $post_id ] ) ? $map[ $post_id ] : [];
  $same = $prev && ( $prev['action'] ?? '' ) === $action && (string) ( $prev['fp'] ?? '' ) === (string) $fingerprint;
  $now = time();
  $entry = [
    'fp'           => (string) $fingerprint,
    'action'       => $action,
    'commit_now'   => (bool) $commit_now,
    'sent_at'      => $now,
    'job_id'       => isset( $ack['job_id'] ) ? (string) $ack['job_id'] : '',
    'checks'       => 0,
    'total_checks' => $same ? (int) ( $prev['total_checks'] ?? 0 ) : 0,
    'resends'      => $same ? (int) ( $prev['resends'] ?? 0 ) : 0,
    'stuck'        => false,
    'requeued'     => false,
    'last_state'   => 'sent',
  ];
  $map[ $post_id ] = fw_si_crawl_schedule_entry( $entry, $now, isset( $ack['flush_at'] ) ? (int) $ack['flush_at'] : 0 );
  fw_si_save_crawl_awaiting( $map );
}

/**
 * True when this exact version is already sent and waiting, so sending it again would only repeat work.
 */
function fw_si_crawl_is_awaiting_same( $post_id, $fingerprint, $action ) {
  $map = fw_si_get_crawl_awaiting();
  $entry = $map[ (int) $post_id ] ?? null;
  if ( ! is_array( $entry ) || ! empty( $entry['requeued'] ) || ( $entry['action'] ?? '' ) !== $action ) {
    return false;
  }
  if ( $action === 'remove' ) {
    return true;
  }
  return (string) $fingerprint !== '' && hash_equals( (string) ( $entry['fp'] ?? '' ), (string) $fingerprint );
}

/**
 * Entries the cron should check (sent, not put back on the to-send queue).
 *
 * @return array<int, array<string, mixed>>
 */
function fw_si_crawl_checkable_entries( array $map ) {
  $queued = array_flip( array_map( 'intval', function_exists( 'fw_si_get_crawl_queue' ) ? fw_si_get_crawl_queue() : [] ) );
  $out = [];
  foreach ( $map as $pid => $entry ) {
    if ( ! is_array( $entry ) || ! empty( $entry['requeued'] ) || isset( $queued[ (int) $pid ] ) ) {
      continue;
    }
    $out[ (int) $pid ] = $entry;
  }
  return $out;
}

/**
 * One WP-Cron event at the earliest check. No event when nothing is waiting.
 */
function fw_si_schedule_crawl_confirm_check( $map = null ) {
  if ( ! is_array( $map ) ) {
    $map = fw_si_get_crawl_awaiting();
  }
  $earliest = 0;
  foreach ( fw_si_crawl_checkable_entries( $map ) as $entry ) {
    $at = (int) ( $entry['next_check_at'] ?? 0 );
    if ( $at > 0 && ( $earliest === 0 || $at < $earliest ) ) {
      $earliest = $at;
    }
  }
  $next = wp_next_scheduled( FW_SI_CRAWL_CONFIRM_HOOK );
  if ( $earliest === 0 ) {
    if ( $next ) {
      wp_clear_scheduled_hook( FW_SI_CRAWL_CONFIRM_HOOK );
    }
    return;
  }
  $earliest = max( $earliest, time() + 1 );
  // An earlier event finds nothing due and reschedules itself without an API call.
  if ( $next && (int) $next <= $earliest ) {
    return;
  }
  if ( $next ) {
    wp_clear_scheduled_hook( FW_SI_CRAWL_CONFIRM_HOOK );
  }
  wp_schedule_single_event( $earliest, FW_SI_CRAWL_CONFIRM_HOOK );
}

/**
 * POST /v1/index/confirm. Returns doc id => state, 'missing' when the API has no such endpoint yet,
 * or null when the API could not be reached.
 *
 * @param array<int, array<string, mixed>> $due
 * @return array{states: array<string, string>, flush_at: int}|string|null
 */
function fw_si_crawl_confirm_request( array $due ) {
  $base    = function_exists( 'fw_si_get_api_base_for_path' ) ? fw_si_get_api_base_for_path( '/v1/index/confirm' ) : ( function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '' );
  $site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
  if ( $base === '' || $site_id === '' ) {
    return null;
  }
  $docs = [];
  foreach ( $due as $pid => $entry ) {
    $docs[] = [
      'id'          => (string) $pid,
      'fingerprint' => (string) ( $entry['fp'] ?? '' ),
      'action'      => ( $entry['action'] ?? '' ) === 'remove' ? 'remove' : 'index',
    ];
  }
  $url  = rtrim( $base, '/' ) . '/v1/index/confirm';
  $body = wp_json_encode( [ 'docs' => $docs ] );
  $headers = [
    'Content-Type' => 'application/json',
    'X-Site-ID'    => $site_id,
  ];
  if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
    $headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $body );
  }
  $response = wp_remote_post( $url, [ 'timeout' => 15, 'headers' => $headers, 'body' => $body ] );
  if ( is_wp_error( $response ) ) {
    return null;
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code === 404 || $code === 405 ) {
    return 'missing';
  }
  if ( $code !== 200 ) {
    return null;
  }
  $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
  if ( ! is_array( $decoded ) || ! isset( $decoded['docs'] ) || ! is_array( $decoded['docs'] ) ) {
    return null;
  }
  $states = [];
  foreach ( $decoded['docs'] as $id => $row ) {
    if ( is_array( $row ) && isset( $row['state'] ) ) {
      $states[ (string) $id ] = (string) $row['state'];
    }
  }
  return [ 'states' => $states, 'flush_at' => isset( $decoded['flush_at'] ) ? (int) $decoded['flush_at'] : 0 ];
}

/**
 * Older API without /v1/index/confirm: poll the async job, otherwise resend.
 * An identical resend after the flush is answered "already stored" without a write.
 *
 * @return string stored | waiting | resend | unreachable
 */
function fw_si_crawl_confirm_legacy( array $entry ) {
  $job_id = (string) ( $entry['job_id'] ?? '' );
  if ( $job_id === '' || ! function_exists( 'fw_si_poll_job_status' ) ) {
    return 'resend';
  }
  $status = fw_si_poll_job_status( $job_id );
  if ( $status === null ) {
    return 'unreachable';
  }
  if ( ! empty( $status['_gone'] ) ) {
    return 'resend';
  }
  $job_status = (string) ( $status['status'] ?? '' );
  if ( $job_status === 'failed' ) {
    return 'resend';
  }
  if ( $job_status !== 'completed' ) {
    return 'waiting';
  }
  $result = isset( $status['result'] ) && is_array( $status['result'] ) ? $status['result'] : [];
  if ( array_key_exists( 'committed', $result ) && ! $result['committed'] ) {
    return 'resend';
  }
  return 'stored';
}

/**
 * The API confirmed this version. Store the fingerprint (or the removal) and leave the queue.
 *
 * @return bool True when cached searches should refresh.
 */
function fw_si_crawl_confirmed( $post_id, array $entry ) {
  $post_id = (int) $post_id;
  if ( function_exists( 'fw_si_query_cache_invalidate_for_doc_ids' ) ) {
    fw_si_query_cache_invalidate_for_doc_ids( [ (string) $post_id ] );
  }
  $post = get_post( $post_id );
  if ( ( $entry['action'] ?? '' ) === 'remove' ) {
    if ( $post && $post->post_status === 'publish' ) {
      // Republished after the removal was sent: send the page again.
      fw_si_requeue_crawl_post( $post_id, false );
      return true;
    }
    fw_si_commit_crawl_removal_meta( $post_id, $post );
    return true;
  }
  if ( function_exists( 'fw_si_query_cache_invalidate_for_post' ) ) {
    fw_si_query_cache_invalidate_for_post( $post_id );
  }
  // An older version was confirmed. fw_si_commit_crawl_index_meta refuses it, and the page goes back on the queue.
  if ( ! fw_si_commit_crawl_index_meta( $post_id, (string) ( $entry['fp'] ?? '' ) ) ) {
    fw_si_requeue_crawl_post( $post_id, ! $post || $post->post_status !== 'publish' );
  }
  return true;
}

/**
 * Before 3.0.0 a sent page lived in the fw_si_pending_delta_job transient. Move it into the waiting list.
 */
function fw_si_crawl_migrate_pending_job() {
  $pending = get_transient( 'fw_si_pending_delta_job' );
  if ( $pending === false ) {
    return;
  }
  delete_transient( 'fw_si_pending_delta_job' );
  $post_id = is_array( $pending ) ? (int) ( $pending['post_id'] ?? 0 ) : 0;
  if ( $post_id <= 0 ) {
    return;
  }
  $GLOBALS['fw_si_last_delta_ack'] = [ 'job_id' => (string) ( $pending['job_id'] ?? '' ), 'flush_at' => 0 ];
  fw_si_crawl_mark_awaiting( $post_id, (string) ( $pending['fingerprint'] ?? '' ), (string) ( $pending['action'] ?? 'index' ), ! empty( $pending['commit_now'] ) );
  $GLOBALS['fw_si_last_delta_ack'] = [];
}

/**
 * Check every entry that is due, in one request. Runs from its own cron event and from each crawl tick.
 */
function fw_si_process_crawl_confirmations() {
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }
  if ( get_option( 'fw_si_reindex_running' ) ) {
    return;
  }
  fw_si_crawl_migrate_pending_job();
  $map = fw_si_get_crawl_awaiting();
  if ( empty( $map ) ) {
    fw_si_schedule_crawl_confirm_check( $map );
    return;
  }
  $now = time();
  $due = [];
  foreach ( fw_si_crawl_checkable_entries( $map ) as $pid => $entry ) {
    if ( (int) ( $entry['next_check_at'] ?? 0 ) <= $now ) {
      $due[ $pid ] = $entry;
    }
  }
  if ( empty( $due ) ) {
    fw_si_schedule_crawl_confirm_check( $map );
    return;
  }

  $answer = get_transient( 'fw_si_crawl_confirm_unsupported' ) ? 'missing' : fw_si_crawl_confirm_request( $due );
  if ( $answer === 'missing' ) {
    set_transient( 'fw_si_crawl_confirm_unsupported', 1, 6 * HOUR_IN_SECONDS );
  }
  $flush_at = is_array( $answer ) ? (int) $answer['flush_at'] : 0;
  $states = [];
  foreach ( $due as $pid => $entry ) {
    if ( is_array( $answer ) ) {
      $state = $answer['states'][ (string) $pid ] ?? 'unreachable';
      if ( $state === 'different' || $state === 'unknown' ) {
        $state = 'resend';
      } elseif ( $state !== 'stored' && $state !== 'waiting' ) {
        $state = 'unreachable';
      }
    } elseif ( $answer === 'missing' ) {
      $state = fw_si_crawl_confirm_legacy( $entry );
    } else {
      $state = 'unreachable';
    }
    $states[ $pid ] = $state;
  }

  // Re-read after the request. A page sent again or edited meanwhile keeps its newer entry.
  $map = fw_si_get_crawl_awaiting();
  $now = time();
  $refresh = false;
  foreach ( $states as $pid => $state ) {
    $entry = $map[ $pid ] ?? null;
    if ( ! is_array( $entry ) || ! empty( $entry['requeued'] )
      || (int) ( $entry['sent_at'] ?? 0 ) !== (int) ( $due[ $pid ]['sent_at'] ?? 0 )
      || (string) ( $entry['fp'] ?? '' ) !== (string) ( $due[ $pid ]['fp'] ?? '' ) ) {
      continue;
    }

    if ( $state === 'stored' ) {
      unset( $map[ $pid ] );
      // Save first so the requeue and log helpers below see this page out of the waiting list.
      update_option( FW_SI_CRAWL_AWAITING, $map, false );
      $refresh = fw_si_crawl_confirmed( $pid, $entry ) || $refresh;
      continue;
    }

    $entry['checks']       = (int) ( $entry['checks'] ?? 0 ) + 1;
    $entry['total_checks'] = (int) ( $entry['total_checks'] ?? 0 ) + 1;
    $entry['last_state']   = $state;
    $entry['last_check_at'] = $now;

    if ( $state === 'resend' && empty( $entry['stuck'] ) ) {
      if ( (int) ( $entry['resends'] ?? 0 ) < FW_SI_CRAWL_CONFIRM_MAX_RESENDS ) {
        $entry['resends']  = (int) ( $entry['resends'] ?? 0 ) + 1;
        $entry['requeued'] = true;
        // A resend is always a buffered background push, never written now, so it never wakes the database on its own.
        $entry['commit_now'] = false;
        $entry['next_check_at'] = 0;
        $map[ $pid ] = $entry;
        update_option( FW_SI_CRAWL_AWAITING, $map, false );
        fw_si_requeue_crawl_post( $pid, false );
        if ( function_exists( 'fw_si_schedule_crawl_tick' ) ) {
          fw_si_schedule_crawl_tick();
        }
        continue;
      }
      $entry['stuck'] = true;
    }
    // "Waiting" means search already has this page and only the database write waits for the flush.
    // Refresh cached searches now rather than after the flush; their next run is counted without waking the database.
    if ( $state === 'waiting' && is_array( $answer ) && ( $entry['action'] ?? '' ) === 'index' && empty( $entry['cache_refreshed'] ) ) {
      if ( function_exists( 'fw_si_query_cache_invalidate_for_doc_ids' ) ) {
        fw_si_query_cache_invalidate_for_doc_ids( [ (string) $pid ] );
      }
      if ( function_exists( 'fw_si_query_cache_invalidate_for_page_tokens' ) && function_exists( 'fw_si_query_cache_tokens_for_post' ) ) {
        fw_si_query_cache_invalidate_for_page_tokens( fw_si_query_cache_tokens_for_post( $pid ) );
      }
      $entry['cache_refreshed'] = true;
    }
    $map[ $pid ] = fw_si_crawl_schedule_entry( $entry, $now, $state === 'waiting' ? $flush_at : 0 );
  }

  fw_si_save_crawl_awaiting( $map );
  if ( $refresh ) {
    do_action( 'fw_si_index_delta_committed' );
    if ( function_exists( 'fw_si_crawl_finish_if_queue_empty' ) ) {
      fw_si_crawl_finish_if_queue_empty();
    }
  }
}

add_action( FW_SI_CRAWL_CONFIRM_HOOK, 'fw_si_process_crawl_confirmations' );

// Deactivation stops the checks. The waiting list stays, and the admin screen schedules them again after reactivation.
register_deactivation_hook(
  FW_SI_PLUGIN_DIR . '/fw-search-indexer.php',
  function () {
    wp_clear_scheduled_hook( FW_SI_CRAWL_CONFIRM_HOOK );
  }
);

/**
 * Items shown in the crawl queue: to-send IDs plus pages sent and waiting for confirmation.
 */
function fw_si_get_crawl_queue_display_count( $queue = null ) {
  if ( ! is_array( $queue ) ) {
    $queue = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : [];
  }
  $ids = array_flip( array_map( 'intval', is_array( $queue ) ? $queue : [] ) );
  foreach ( array_keys( fw_si_get_crawl_awaiting() ) as $pid ) {
    $ids[ (int) $pid ] = true;
  }
  return count( $ids );
}

/**
 * Pages only waiting for confirmation (or stuck), with nothing left to send for them.
 */
function fw_si_get_crawl_awaiting_only_count( $queue = null ) {
  if ( ! is_array( $queue ) ) {
    $queue = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : [];
  }
  $queued = array_flip( array_map( 'intval', is_array( $queue ) ? $queue : [] ) );
  $count = 0;
  foreach ( fw_si_get_crawl_awaiting() as $pid => $entry ) {
    if ( ! isset( $queued[ (int) $pid ] ) ) {
      $count++;
    }
  }
  return $count;
}

/**
 * Index Engine status line. When nothing is left to send but pages still wait for confirmation, say so.
 */
function fw_si_get_crawl_status_text( $crawl_enabled, $queue_size, $awaiting_only ) {
  if ( ! $crawl_enabled ) {
    return __( 'Auto-Crawl Disabled', 'searchus' );
  }
  if ( $awaiting_only > 0 && $awaiting_only >= $queue_size ) {
    /* translators: %d: Number of pages sent to the service and waiting for it to confirm they are indexed. */
    return sprintf( __( 'Waiting for confirmation (%d)', 'searchus' ), (int) $awaiting_only );
  }
  if ( $queue_size > 0 ) {
    return __( 'Active — Processing queue', 'searchus' );
  }
  return __( 'Idle — No queued items', 'searchus' );
}

/**
 * Admin rows: post ID => status label.
 *
 * @return array<int, string>
 */
function fw_si_get_crawl_queue_status_rows( $limit = 20 ) {
  $queue = function_exists( 'fw_si_get_crawl_queue_from_db' ) ? fw_si_get_crawl_queue_from_db() : [];
  $rows = [];
  foreach ( is_array( $queue ) ? $queue : [] as $pid ) {
    $rows[ (int) $pid ] = __( 'Queued', 'searchus' );
  }
  foreach ( fw_si_get_crawl_awaiting() as $pid => $entry ) {
    $pid = (int) $pid;
    if ( isset( $rows[ $pid ] ) || ! is_array( $entry ) ) {
      continue;
    }
    if ( ! empty( $entry['stuck'] ) ) {
      $checks = isset( $entry['total_checks'] ) ? (int) $entry['total_checks'] : 0;
      $rows[ $pid ] = sprintf(
        /* translators: %d: Number of times SearchUs asked the service whether the page is indexed. */
        _n( 'Not confirmed after %d check', 'Not confirmed after %d checks', $checks, 'searchus' ),
        $checks
      );
    } elseif ( ! empty( $entry['requeued'] ) ) {
      $rows[ $pid ] = __( 'Queued', 'searchus' );
    } else {
      $rows[ $pid ] = __( 'Sent – waiting for confirmation', 'searchus' );
    }
  }
  return array_slice( $rows, 0, max( 1, (int) $limit ), true );
}
