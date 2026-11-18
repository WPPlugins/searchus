<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * FunnelWon Search Engine – Auto Crawl Processor (v3.2)
 *
 * Responsibilities:
 * - Process queued posts incrementally
 * - Add/update single post on API index (extract, push delta)
 * - Remove unpublished content from API index (push delta)
 *
 * DOES NOT:
 * - Clear full index
 * - Touch media (media stays full-reindex only)
 * - Run full reindex
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'FW_SI_CRAWL_LAST_RUN',   'fw_si_crawl_last_run' );
define( 'FW_SI_CRAWL_LAST_POST',  'fw_si_crawl_last_post' );
define( 'FW_SI_CRAWL_RECENT',     'fw_si_crawl_recent' );
/** Max entries kept in recent log (All Index Logs shows this many with pagination). */
define( 'FW_SI_CRAWL_RECENT_MAX', 100 );
define( 'FW_SI_INDEX_META', 'fw_si_index_meta' );
define( 'FW_SI_CRAWL_RUNNING',        'fw_si_crawl_running' );
define( 'FW_SI_CRAWL_QUEUE_SIZE',     'fw_si_crawl_queue_size' );
define( 'FW_SI_CRAWL_LAST_STARTED',   'fw_si_crawl_last_started' );
define( 'FW_SI_CRAWL_LAST_FINISHED',  'fw_si_crawl_last_finished' );


/**
 * Trim the shared activity log to FW_SI_CRAWL_RECENT_MAX entries, but keep the last 10 full reindexes
 * even when many single-page updates came after them (Reindex Logs reads only those).
 *
 * @param array $recent Log entries, newest first.
 * @return array
 */
function fw_si_trim_recent_log( array $recent ): array {
	$kept      = array_slice( $recent, 0, FW_SI_CRAWL_RECENT_MAX );
	$reindexes = 0;
	foreach ( $kept as $item ) {
		if ( is_array( $item ) && ( $item['action'] ?? '' ) === 'full_reindex' ) {
			$reindexes++;
		}
	}
	foreach ( array_slice( $recent, FW_SI_CRAWL_RECENT_MAX ) as $item ) {
		if ( $reindexes >= 10 ) {
			break;
		}
		if ( is_array( $item ) && ( $item['action'] ?? '' ) === 'full_reindex' ) {
			$kept[] = $item;
			$reindexes++;
		}
	}
	return $kept;
}

/* =========================================================
   INDEX ENGINE METADATA
========================================================= */
function fw_si_get_index_meta_map() {
  $meta = get_option( FW_SI_INDEX_META, [] );
  return is_array( $meta ) ? $meta : [];
}

function fw_si_update_index_meta( $post_id, array $data ) {
  $meta = fw_si_get_index_meta_map();
  $meta[ $post_id ] = array_merge(
    $meta[ $post_id ] ?? [],
    $data
  );
  update_option( FW_SI_INDEX_META, $meta, false );
}

/* =========================================================
   PROCESS SINGLE QUEUED ITEM (push to API)
========================================================= */

function fw_si_process_next_crawl_item( $is_manual = false ) {

  if ( ! function_exists( 'fw_si_index_single_post' ) ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Auto-crawl aborted: indexing helpers missing' );
    return;
  }

  // Crawl-enabled check is applied later for add/update; removals always run so unpublish/draft take effect.
  if ( ! $is_manual && function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }

  if ( function_exists( 'fw_si_clear_stale_reindex_state' ) ) {
    fw_si_clear_stale_reindex_state();
  }

  if ( get_option( 'fw_si_reindex_running' ) ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Auto-crawl skipped: reindex active' );
    return;
  }

  $queue = get_option( 'fw_si_crawl_queue', [] );
  if ( empty( $queue ) || ! is_array( $queue ) ) {
    return;
  }

  update_option( FW_SI_CRAWL_RUNNING, true, false );
  update_option( FW_SI_CRAWL_QUEUE_SIZE, count( $queue ), false );
  if ( ! get_option( FW_SI_CRAWL_LAST_STARTED ) ) {
    update_option( FW_SI_CRAWL_LAST_STARTED, time(), false );
  }

  $post_id = (int) array_shift( $queue );
  update_option( 'fw_si_crawl_queue', $queue, false );
  update_option( FW_SI_CRAWL_QUEUE_SIZE, count( $queue ), false );

  fw_si_plugin_diagnostic_log( '[FW_SI][QUEUE_AFTER_UPDATE] ' . wp_json_encode( get_option( 'fw_si_crawl_queue', [] ) ) );

  $post = get_post( $post_id );
  $recent = get_option( FW_SI_CRAWL_RECENT, [] );
  if ( ! is_array( $recent ) ) {
    $recent = [];
  }

  // Never index the plugin's own search results page.
  if (
    ( function_exists( 'fw_si_get_search_page_id' ) && (int) $post_id === fw_si_get_search_page_id() )
    || get_post_meta( $post_id, '_fw_si_search_page', true ) === '1'
  ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Auto-crawl skipped: post is FW-Search page id=' . $post_id );
    if ( empty( $queue ) ) {
      update_option( FW_SI_CRAWL_RUNNING, false, false );
      update_option( FW_SI_CRAWL_LAST_FINISHED, time(), false );
      delete_option( FW_SI_CRAWL_LAST_STARTED );
      update_option( FW_SI_CRAWL_QUEUE_SIZE, 0, false );
    }
    return;
  }

  // Removal: post missing or not published → tell API to remove this id from index.
  // The fingerprint is cleared only after the database write. Until then it waits for confirmation.
  if ( ! $post || $post->post_status !== 'publish' ) {
    if ( fw_si_crawl_is_awaiting_same( $post_id, '', 'remove' ) ) {
      fw_si_crawl_finish_if_queue_empty();
      return;
    }
    $push_result = true;
    if ( function_exists( 'fw_si_push_index_delta' ) ) {
      // A resent removal waits for the shared database flush like any background push.
      $push_result = fw_si_push_index_delta( [], [ (string) $post_id ], fw_si_crawl_is_resend( $post_id ) );
    }
    if ( $push_result === 'pending' || $push_result === 'buffered' ) {
      fw_si_crawl_mark_awaiting( $post_id, '', 'remove', false );
      return;
    }
    if ( $push_result !== true ) {
      fw_si_requeue_crawl_post( $post_id, true );
      return;
    }
    fw_si_crawl_awaiting_forget( $post_id );
    fw_si_commit_crawl_removal_meta( $post_id, $post, $recent );
    return;
  }

  // Add/update: when crawl is disabled, re-queue so we don't lose the item; only removals run when disabled.
  if ( ! $is_manual && ! get_option( 'fw_si_crawl_enabled', true ) ) {
    array_unshift( $queue, $post_id );
    update_option( 'fw_si_crawl_queue', $queue, false );
    update_option( FW_SI_CRAWL_QUEUE_SIZE, count( $queue ), false );
    update_option( FW_SI_CRAWL_RUNNING, false, false );
    return;
  }

  // A page already stored with this content is not sent again, even if it was queued earlier.
  $content_fingerprint = '';
  if ( function_exists( 'fw_si_build_post_content_fingerprint' ) ) {
    $content_fingerprint = fw_si_build_post_content_fingerprint( $post_id, $post );
  }
  $stored_fingerprint = '';
  if ( function_exists( 'fw_si_get_index_meta_map' ) ) {
    $stored_meta = fw_si_get_index_meta_map();
    // A removed page is no longer in the index, so its old fingerprint must not skip the re-add.
    // Same for a removal that was sent but not yet confirmed.
    if ( is_array( $stored_meta ) && isset( $stored_meta[ $post_id ]['content_fingerprint'] )
      && ( $stored_meta[ $post_id ]['last_action'] ?? '' ) !== 'removed'
      && ! fw_si_crawl_is_awaiting_same( $post_id, '', 'remove' ) ) {
      $stored_fingerprint = (string) $stored_meta[ $post_id ]['content_fingerprint'];
    }
  }
  // Price, stock, and variation changes are sent even when the text is unchanged.
  $forced = function_exists( 'fw_si_consume_crawl_force' ) && fw_si_consume_crawl_force( $post_id );
  if (
    ! $forced &&
    $content_fingerprint !== '' &&
    $stored_fingerprint !== '' &&
    hash_equals( $stored_fingerprint, $content_fingerprint )
  ) {
    if ( function_exists( 'fw_si_consume_crawl_commit_now' ) ) {
      fw_si_consume_crawl_commit_now( $post_id );
    }
    fw_si_crawl_awaiting_forget( $post_id );
    fw_si_commit_crawl_index_meta( $post_id, $content_fingerprint, $recent );
    return;
  }

  // This version is already sent and waiting for confirmation. Only a fresh save sends it again (written now).
  $commit_now_map = function_exists( 'fw_si_get_crawl_commit_now_map' ) ? fw_si_get_crawl_commit_now_map() : [];
  if ( ! $forced && empty( $commit_now_map[ $post_id ] ) && fw_si_crawl_is_awaiting_same( $post_id, $content_fingerprint, 'index' ) ) {
    fw_si_crawl_finish_if_queue_empty();
    return;
  }

  // Add/update: build single-post index and push delta to API
  $index = [ 'content' => [], 'media' => [], 'product' => [] ];
  $synonym_map = function_exists( 'fw_si_get_synonym_map' ) ? fw_si_get_synonym_map() : null;
  $intent_mode = function_exists( 'fw_si_config' ) ? fw_si_config( 'intent_expansion_mode' ) : null;
  fw_si_index_single_post( $post_id, $index, $post, $synonym_map, $intent_mode );

  $items = [];
  if ( function_exists( 'fw_si_index_to_api_items' ) ) {
    $items = fw_si_index_to_api_items( $index );
  }
  if ( ! empty( $items ) && function_exists( 'fw_si_enrich_api_items_hero' ) ) {
    $items = fw_si_enrich_api_items_hero( $items );
  }

  if ( function_exists( 'fw_si_push_index_delta' ) && ! empty( $items ) ) {
    $commit_now = function_exists( 'fw_si_consume_crawl_commit_now' ) && fw_si_consume_crawl_commit_now( $post_id );
    $content_fingerprint = '';
    if ( function_exists( 'fw_si_build_post_content_fingerprint' ) ) {
      $content_fingerprint = fw_si_build_post_content_fingerprint( $post_id, $post );
    }
    // Background crawls wait for the shared database flush. A page someone just saved writes now.
    $fingerprints = $content_fingerprint !== '' ? [ (string) $post_id => $content_fingerprint ] : [];
    $push_result = fw_si_push_index_delta( $items, [], ! $commit_now, $fingerprints );
    if ( $push_result === 'pending' || $push_result === 'buffered' ) {
      if ( function_exists( 'fw_si_query_cache_remember_page_tokens' ) ) {
        fw_si_query_cache_remember_page_tokens( $post_id, fw_si_query_cache_tokens_for_items( $items ) );
      }
      fw_si_crawl_mark_awaiting( $post_id, $content_fingerprint, 'index', $commit_now );
      return;
    }
    if ( $push_result !== true ) {
      if ( $commit_now && function_exists( 'fw_si_mark_crawl_commit_now' ) ) {
        fw_si_mark_crawl_commit_now( $post_id );
      }
      fw_si_requeue_crawl_post( $post_id, false );
      return;
    }
    fw_si_crawl_awaiting_forget( $post_id );
    fw_si_commit_crawl_index_meta( $post_id, $content_fingerprint, $recent );
    return;
  }

  $meta = fw_si_get_index_meta_map();
  $existing = $meta[ $post_id ] ?? [];
  $is_first = empty( $existing['first_indexed_at'] );
  // Indexed count: fw_si_push_index_delta → GET /v1/usage sync on success.
  $content_fingerprint = '';
  if ( function_exists( 'fw_si_build_post_content_fingerprint' ) ) {
    $content_fingerprint = fw_si_build_post_content_fingerprint( $post_id, $post );
  }
  fw_si_update_index_meta( $post_id, [
    'first_indexed_at'    => $existing['first_indexed_at'] ?? time(),
    'last_indexed_at'     => time(),
    'last_action'         => $is_first ? 'indexed_first' : 'reindexed',
    'content_fingerprint' => $content_fingerprint,
  ] );

  $action = $is_first ? 'indexed_first' : 'reindexed';
  array_unshift( $recent, [
    'post_id' => $post_id,
    'time'    => time(),
    'action'  => $action,
    'reason'  => null,
  ] );
  update_option( FW_SI_CRAWL_RECENT, fw_si_trim_recent_log( $recent ), false );
  update_option( FW_SI_CRAWL_LAST_RUN, time(), false );
  update_option( FW_SI_CRAWL_LAST_POST, $post_id, false );
  update_option( 'fw_si_crawl_last_ui_refresh', time(), false );

  if ( empty( $queue ) ) {
    update_option( FW_SI_CRAWL_RUNNING, false, false );
    update_option( FW_SI_CRAWL_LAST_FINISHED, time(), false );
    delete_option( FW_SI_CRAWL_LAST_STARTED );
    update_option( FW_SI_CRAWL_QUEUE_SIZE, 0, false );
  }
}

/**
 * Clear the running flag once nothing is left to send.
 */
function fw_si_crawl_finish_if_queue_empty() {
  $queue = get_option( 'fw_si_crawl_queue', [] );
  if ( ! empty( $queue ) ) {
    return;
  }
  update_option( FW_SI_CRAWL_RUNNING, false, false );
  update_option( FW_SI_CRAWL_LAST_FINISHED, time(), false );
  delete_option( FW_SI_CRAWL_LAST_STARTED );
  update_option( FW_SI_CRAWL_QUEUE_SIZE, 0, false );
}

/**
 * Record a published page as indexed. Returns false when the page changed after it was sent.
 */
function fw_si_commit_crawl_index_meta( $post_id, $sent_fingerprint = '', $recent = null ) {
  $post_id = (int) $post_id;
  $post = get_post( $post_id );
  if ( ! $post || $post->post_status !== 'publish' ) {
    return false;
  }
  $current = '';
  if ( function_exists( 'fw_si_build_post_content_fingerprint' ) ) {
    $current = fw_si_build_post_content_fingerprint( $post_id, $post );
  }
  if ( $sent_fingerprint !== '' && $current !== '' && ! hash_equals( (string) $sent_fingerprint, (string) $current ) ) {
    return false;
  }
  $meta = fw_si_get_index_meta_map();
  $existing = $meta[ $post_id ] ?? [];
  $is_first = empty( $existing['first_indexed_at'] );
  fw_si_update_index_meta( $post_id, [
    'first_indexed_at'    => $existing['first_indexed_at'] ?? time(),
    'last_indexed_at'     => time(),
    'last_action'         => $is_first ? 'indexed_first' : 'reindexed',
    'content_fingerprint' => $current,
  ] );
  if ( ! is_array( $recent ) ) {
    $recent = get_option( FW_SI_CRAWL_RECENT, [] );
    if ( ! is_array( $recent ) ) {
      $recent = [];
    }
  }
  array_unshift( $recent, [
    'post_id' => $post_id,
    'time'    => time(),
    'action'  => $is_first ? 'indexed_first' : 'reindexed',
    'reason'  => null,
  ] );
  update_option( FW_SI_CRAWL_RECENT, fw_si_trim_recent_log( $recent ), false );
  update_option( FW_SI_CRAWL_LAST_RUN, time(), false );
  update_option( FW_SI_CRAWL_LAST_POST, $post_id, false );
  update_option( 'fw_si_crawl_last_ui_refresh', time(), false );
  $queue = get_option( 'fw_si_crawl_queue', [] );
  if ( empty( $queue ) ) {
    update_option( FW_SI_CRAWL_RUNNING, false, false );
    update_option( FW_SI_CRAWL_LAST_FINISHED, time(), false );
    delete_option( FW_SI_CRAWL_LAST_STARTED );
    update_option( FW_SI_CRAWL_QUEUE_SIZE, 0, false );
  }
  return true;
}

/**
 * Record a removal only after the API has deleted the page.
 *
 * @param WP_Post|null $post   Post if it still exists.
 * @param array|null   $recent Recent crawl log.
 */
function fw_si_commit_crawl_removal_meta( $post_id, $post = null, $recent = null ) {
  $post_id = (int) $post_id;
  fw_si_update_index_meta( $post_id, [
    'last_action'     => 'removed',
    'last_removed_at' => time(),
  ] );
  if ( ! is_array( $recent ) ) {
    $recent = get_option( FW_SI_CRAWL_RECENT, [] );
    if ( ! is_array( $recent ) ) {
      $recent = [];
    }
  }
  $reason = ! $post ? 'deleted' : 'unpublished';
  array_unshift( $recent, [
    'post_id' => $post_id,
    'time'    => time(),
    'action'  => 'removed',
    'reason'  => $reason,
    'label'   => $post ? get_the_title( $post_id ) : null,
  ] );
  update_option( FW_SI_CRAWL_RECENT, fw_si_trim_recent_log( $recent ), false );
  update_option( FW_SI_CRAWL_LAST_RUN, time(), false );
  update_option( FW_SI_CRAWL_LAST_POST, $post_id, false );
  update_option( 'fw_si_crawl_last_ui_refresh', time(), false );
  $queue = get_option( 'fw_si_crawl_queue', [] );
  if ( empty( $queue ) ) {
    update_option( FW_SI_CRAWL_RUNNING, false, false );
    update_option( FW_SI_CRAWL_LAST_FINISHED, time(), false );
    delete_option( FW_SI_CRAWL_LAST_STARTED );
    update_option( FW_SI_CRAWL_QUEUE_SIZE, 0, false );
  }
}
