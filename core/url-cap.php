<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * FunnelWon Search Engine – URL/index cap (tier-based, API + fallback)
 *
 * Effective cap comes from: API (tier / account overrides) → Free fallback (10000).
 * Overrides are managed in SearchSaaS admin; no dev-only override in plugin.
 *
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Fallback index cap when API usage sync is unavailable (conservative default). */
if ( ! defined( 'FW_SI_FREE_URL_CAP_FALLBACK' ) ) {
  define( 'FW_SI_FREE_URL_CAP_FALLBACK', 10000 );
}

define( 'FW_SI_OPTION_TIER_URL_CAP', 'fw_si_tier_url_cap' );

/** Transient key for batched eligible-URL count (invalidated on post changes). */
define( 'FW_SI_TRANSIENT_ELIGIBLE_URL_COUNT', 'fw_si_eligible_url_count_v1' );

/** Last API index blob document ids (after full reindex push), merged on delta; used for optional not-indexed diagnostics. */
define( 'FW_SI_OPTION_LAST_API_INDEX_DOC_MAP', 'fw_si_last_api_index_doc_map' );

/**
 * Last index push: content/API rule failures only (e.g. empty_keywords after normalization).
 * Not plan-cap losses — see FW_SI_OPTION_LAST_INDEX_CAPPED_STATS.
 * Shape: count, ids[], entries[{id,code,detail}], updated_at.
 */
define( 'FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS', 'fw_si_last_index_ineligible_stats' );

/**
 * Last full index: had searchable tokens but were not stored because the plan index cap was reached (API index_capped).
 * Shape: same as FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS.
 */
define( 'FW_SI_OPTION_LAST_INDEX_CAPPED_STATS', 'fw_si_last_index_capped_stats' );

/** Documents in the items[] array of the last successful full-index API push (for reconciliation vs cap/ineligible). */
define( 'FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT', 'fw_si_last_full_index_push_item_count' );

/**
 * Invalidate cached eligible URL count (call on publish/unpublish/delete).
 */
function fw_si_invalidate_eligible_url_count_cache() {
  delete_transient( FW_SI_TRANSIENT_ELIGIBLE_URL_COUNT );
}

/**
 * Published posts/pages/products in index_post_types, excluding crawl URL rules (matches reindex loop).
 *
 * @return int
 */
function fw_si_compute_eligible_content_url_count(): int {
  if ( ! function_exists( 'fw_si_config' ) ) {
    return 0;
  }
  $post_types = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( empty( $post_types ) || ! is_array( $post_types ) ) {
    $post_types = [ 'post', 'page' ];
  }
  $total     = 0;
  $per       = 200;
  $max_pages = 5000;
  $search_pid = function_exists( 'fw_si_get_search_page_id' ) ? fw_si_get_search_page_id() : 0;
  for ( $page = 1; $page <= $max_pages; $page++ ) {
    // Match full reindex: date + ID so OFFSET pages never skip/duplicate tied publish dates.
    $posts = get_posts(
      [
        'post_type'              => $post_types,
        'post_status'            => 'publish',
        'posts_per_page'         => $per,
        'paged'                  => $page,
        'orderby'                => [
          'date' => 'DESC',
          'ID'   => 'DESC',
        ],
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
      ]
    );
    if ( empty( $posts ) ) {
      break;
    }
    foreach ( $posts as $pid ) {
      if ( $search_pid > 0 && (int) $pid === $search_pid ) {
        continue;
      }
      if ( function_exists( 'fw_si_is_crawl_url_excluded' ) ) {
        $permalink = get_permalink( $pid );
        if ( is_string( $permalink ) && $permalink !== '' && fw_si_is_crawl_url_excluded( $permalink ) ) {
          continue;
        }
      }
      $total++;
    }
    if ( count( $posts ) < $per ) {
      break;
    }
  }
  return $total;
}

/**
 * Media rows the indexer would include when media indexing is enabled (same source as full reindex).
 *
 * @return int
 */
function fw_si_compute_eligible_media_url_count(): int {
  if ( ! (bool) get_option( 'fw_si_enable_media', true ) ) {
    return 0;
  }
  if ( ! function_exists( 'fw_si_extract_media_attachments' ) ) {
    return 0;
  }
  // Skip video CC: this runs before reindex content loop; map is empty and legacy HTTP would duplicate ~10s+ work.
  $items = fw_si_extract_media_attachments( false, true );
  return is_array( $items ) ? count( $items ) : 0;
}

/**
 * Eligible index URLs on this site: content (by post types + exclusions) + media list when enabled.
 * Cached briefly; invalidated on post status transitions and deletes.
 *
 * @return int
 */
function fw_si_count_eligible_index_urls(): int {
  $cached = get_transient( FW_SI_TRANSIENT_ELIGIBLE_URL_COUNT );
  if ( $cached !== false ) {
    return (int) $cached;
  }
  $n = fw_si_compute_eligible_content_url_count() + fw_si_compute_eligible_media_url_count();
  set_transient( FW_SI_TRANSIENT_ELIGIBLE_URL_COUNT, $n, 120 );
  return $n;
}

add_action(
  'transition_post_status',
  function ( $new_status, $old_status, $post ) {
    if ( ! is_object( $post ) || empty( $post->ID ) ) {
      return;
    }
    fw_si_invalidate_eligible_url_count_cache();
  },
  10,
  3
);
add_action( 'before_delete_post', 'fw_si_invalidate_eligible_url_count_cache' );

/**
 * Effective URL/index cap for the current account.
 *
 * Resolution: API-provided cap (from usage/plan + account overrides) → Free fallback (10000).
 *
 * @return int Cap value; 10000+ (or 0 if API returns 0).
 */
function fw_si_get_url_cap(): int {
  $api_cap = get_option( FW_SI_OPTION_TIER_URL_CAP, null );
  if ( $api_cap !== null && $api_cap !== '' ) {
    $v = (int) $api_cap;
    return max( 0, $v );
  }
  return (int) FW_SI_FREE_URL_CAP_FALLBACK;
}

/**
 * Number of URLs currently in the index (content + media + product).
 * Count is stored at reindex (fw_si_api_indexed_url_count); index lives on API.
 *
 * @return int
 */
function fw_si_get_indexed_url_count(): int {
  return (int) get_option( 'fw_si_api_indexed_url_count', 0 );
}

/**
 * True when the stored index is at (or over) the current plan's index cap.
 * Usage/plan headroom is the source of truth — leftover index_capped counts from a
 * previous (lower) plan must not be treated as "this plan's limit was reached".
 *
 * @return bool
 */
function fw_si_index_is_at_current_plan_cap(): bool {
  $cap = fw_si_get_url_cap();
  if ( $cap <= 0 ) {
    return false;
  }
  return fw_si_get_indexed_url_count() >= $cap;
}

/**
 * Drop leftover plan-cap classification when the current plan still has index slots.
 * Typical case: reindex under Free stored ~100 and marked extras as capped; license was
 * then upgraded; the next full reindex stores more URLs but omits index_capped, so the
 * old count would otherwise keep driving the "plan limit reached" dialog.
 */
function fw_si_discard_stale_index_capped_stats_if_under_plan_cap(): void {
  if ( fw_si_index_is_at_current_plan_cap() ) {
    return;
  }
  if ( fw_si_get_last_api_index_capped_count() <= 0 ) {
    return;
  }
  fw_si_set_last_index_capped_stats(
    array(
      'count'   => 0,
      'ids'     => array(),
      'entries' => array(),
    )
  );
}

/**
 * Map attachment mime type to media type (matches attachment-media-extractor logic).
 *
 * @param string $mime
 * @return string
 */
function fw_si_attachment_mime_to_media_type( $mime ) {
  $mime = (string) $mime;
  if ( strpos( $mime, 'image/' ) === 0 ) {
    return 'image';
  }
  if ( $mime === 'application/pdf' ) {
    return 'pdf';
  }
  if ( strpos( $mime, 'application/msword' ) === 0 || strpos( $mime, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ) === 0 ) {
    return 'document';
  }
  if ( strpos( $mime, 'video/' ) === 0 ) {
    return 'video';
  }
  if ( strpos( $mime, 'audio/' ) === 0 ) {
    return 'audio';
  }
  return '';
}

/**
 * All eligible index rows (same rules as fw_si_count_eligible_index_urls). Admin/diagnostic only.
 *
 * @return array<int, array{id: string, title: string, url: string, vertical: string, post_type?: string, media_type?: string}>
 */
function fw_si_collect_eligible_index_candidates() {
  $rows = [];
  if ( ! function_exists( 'fw_si_config' ) ) {
    return $rows;
  }
  $post_types = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( empty( $post_types ) || ! is_array( $post_types ) ) {
    $post_types = [ 'post', 'page' ];
  }
  $per       = 200;
  $max_pages = 5000;
  $search_pid = function_exists( 'fw_si_get_search_page_id' ) ? fw_si_get_search_page_id() : 0;
  for ( $page = 1; $page <= $max_pages; $page++ ) {
    // Match full reindex: date + ID so OFFSET pages never skip/duplicate tied publish dates.
    $posts = get_posts(
      [
        'post_type'              => $post_types,
        'post_status'            => 'publish',
        'posts_per_page'         => $per,
        'paged'                  => $page,
        'orderby'                => [
          'date' => 'DESC',
          'ID'   => 'DESC',
        ],
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
      ]
    );
    if ( empty( $posts ) ) {
      break;
    }
    foreach ( $posts as $pid ) {
      $pid = (int) $pid;
      if ( $pid < 1 ) {
        continue;
      }
      if ( $search_pid > 0 && $pid === $search_pid ) {
        continue;
      }
      if ( function_exists( 'fw_si_is_crawl_url_excluded' ) ) {
        $permalink = get_permalink( $pid );
        if ( is_string( $permalink ) && $permalink !== '' && fw_si_is_crawl_url_excluded( $permalink ) ) {
          continue;
        }
      }
      $ptype    = get_post_type( $pid );
      $ptype    = is_string( $ptype ) ? $ptype : '';
      $vertical = ( $ptype === 'product' ) ? 'product' : 'content';
      $title    = get_the_title( $pid );
      $url      = get_permalink( $pid );
      $rows[]   = [
        'id'        => (string) $pid,
        'title'     => is_string( $title ) ? $title : '',
        'url'       => is_string( $url ) ? $url : '',
        'vertical'  => $vertical,
        'post_type' => $ptype,
      ];
    }
    if ( count( $posts ) < $per ) {
      break;
    }
  }
  if ( (bool) get_option( 'fw_si_enable_media', true ) && function_exists( 'fw_si_extract_media_attachments' ) ) {
    $media_items = fw_si_extract_media_attachments();
    if ( is_array( $media_items ) ) {
      foreach ( $media_items as $m ) {
        if ( ! is_array( $m ) || empty( $m['id'] ) ) {
          continue;
        }
        $mid  = (string) $m['id'];
        $meta = isset( $m['meta'] ) && is_array( $m['meta'] ) ? $m['meta'] : [];
        $url  = isset( $meta['url'] ) ? (string) $meta['url'] : '';
        $mt   = isset( $m['media_type'] ) ? (string) $m['media_type'] : '';
        $tit  = isset( $m['title'] ) ? (string) $m['title'] : '';
        $rows[] = [
          'id'         => $mid,
          'title'      => $tit,
          'url'        => $url,
          'vertical'   => 'media',
          'media_type' => $mt,
        ];
      }
    }
  }
  return $rows;
}

/**
 * User-facing detail for an API ineligible code when the API omitted `detail`.
 *
 * @param string $code       API code (empty_keywords, cap_slot_exceeded, beyond_oversend_batch).
 * @param string $api_detail Optional detail from API (used when non-empty).
 * @return string
 */
function fw_si_map_api_ineligible_code_to_detail( $code, $api_detail = '' ) {
  $api_detail = is_string( $api_detail ) ? trim( $api_detail ) : '';
  if ( $api_detail !== '' ) {
    return $api_detail;
  }
  $code = (string) $code;
  switch ( $code ) {
    case 'empty_keywords':
      return 'The API did not store this document because it had no searchable keywords after tokenization and zone scoring.';
    case 'logo-icon-placeholder-named_asset_filtered':
      return 'Excluded: this image matched the logo/icon/favicon/sprite/placeholder naming rule (file URL, alt, or title). Check "Include logo, icon, favicon, sprite, and placeholder image names" next to Image Files if you need it searchable.';
    case 'cap_slot_exceeded':
      return 'Not stored: your plan index cap was reached before this document (batch order: content and products before media).';
    case 'beyond_oversend_batch':
      return 'Not stored: this item was beyond the maximum batch size accepted for this index request.';
    case 'ineligible_ids_only':
      return 'API listed this document id in ineligible.ids without a per-id entry (gateway may strip `entries` or the response was truncated). Prefer a host that returns full `ineligible.entries`.';
    default:
      return $code !== '' ? ( 'Reported by the indexer as ineligible (code: ' . $code . ').' ) : 'Reported by the indexer as ineligible.';
  }
}

/**
 * @param array<string, mixed> $entries
 * @return array{count: int, ids: array<int, string>, entries: array<int, array<string, string>>, updated_at: int}
 */
function fw_si_build_stats_payload_from_entries( array $entries, $updated_at = null ) {
  $ts = null !== $updated_at ? (int) $updated_at : time();
  $ids = [];
  foreach ( $entries as $e ) {
    if ( is_array( $e ) && ! empty( $e['id'] ) ) {
      $ids[] = (string) $e['id'];
    }
  }
  return [
    'count'      => count( $entries ),
    'ids'        => $ids,
    'entries'    => array_values( $entries ),
    'updated_at' => $ts,
  ];
}

/**
 * Split legacy merged `ineligible` (all codes in one list) into content vs plan-cap buckets.
 *
 * @param array<string, mixed> $in
 * @return array{content: array<string, mixed>, capped: array<string, mixed>}
 */
function fw_si_partition_legacy_ineligible_blob( array $in ) {
  $entries_norm = [];
  if ( ! empty( $in['entries'] ) && is_array( $in['entries'] ) ) {
    foreach ( $in['entries'] as $e ) {
      if ( ! is_array( $e ) || ! isset( $e['id'] ) ) {
        continue;
      }
      $eid = (string) $e['id'];
      if ( $eid === '' ) {
        continue;
      }
      $entries_norm[] = [
        'id'     => $eid,
        'code'   => isset( $e['code'] ) ? (string) $e['code'] : '',
        'detail' => isset( $e['detail'] ) ? (string) $e['detail'] : '',
      ];
    }
  }
  $content_e = [];
  $capped_e  = [];
  foreach ( $entries_norm as $e ) {
    if ( $e['code'] === 'cap_slot_exceeded' ) {
      $capped_e[] = $e;
    } else {
      $content_e[] = $e;
    }
  }
  $ts = isset( $in['updated_at'] ) ? (int) $in['updated_at'] : time();
  return [
    'content' => fw_si_build_stats_payload_from_entries( $content_e, $ts ),
    'capped'  => fw_si_build_stats_payload_from_entries( $capped_e, $ts ),
  ];
}

/**
 * One-time per request: if capped stats are empty but merged ineligible still lists cap_slot_exceeded, split into two options.
 */
function fw_si_migrate_merged_ineligible_stats_if_needed() {
  static $done = false;
  if ( $done ) {
    return;
  }
  $done = true;
  $cap_row = get_option( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, null );
  if ( is_array( $cap_row ) && ! empty( $cap_row['entries'] ) ) {
    return;
  }
  $in_row = get_option( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, null );
  if ( ! is_array( $in_row ) || empty( $in_row['entries'] ) ) {
    return;
  }
  $has_cap = false;
  foreach ( $in_row['entries'] as $e ) {
    if ( ! is_array( $e ) ) {
      continue;
    }
    if ( ( isset( $e['code'] ) ? (string) $e['code'] : '' ) === 'cap_slot_exceeded' ) {
      $has_cap = true;
      break;
    }
  }
  if ( ! $has_cap ) {
    return;
  }
  $split = fw_si_partition_legacy_ineligible_blob( $in_row );
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, $split['content'] );
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, $split['capped'] );
}

/**
 * Persist one classification bucket (content ineligible or index capped).
 *
 * @param string               $option_key fw_si_* option name.
 * @param array<string, mixed> $stats      count, ids, entries, optional updated_at.
 */
function fw_si_store_index_classification_stats( $option_key, array $stats ) {
  $entries_out = [];
  if ( isset( $stats['entries'] ) && is_array( $stats['entries'] ) ) {
    foreach ( $stats['entries'] as $e ) {
      if ( ! is_array( $e ) || ! isset( $e['id'] ) ) {
        continue;
      }
      $eid = (string) $e['id'];
      if ( $eid === '' ) {
        continue;
      }
      $entries_out[] = [
        'id'     => $eid,
        'code'   => isset( $e['code'] ) ? (string) $e['code'] : '',
        'detail' => isset( $e['detail'] ) ? (string) $e['detail'] : '',
      ];
    }
  }
  $count = ! empty( $entries_out ) ? count( $entries_out ) : ( isset( $stats['count'] ) ? max( 0, (int) $stats['count'] ) : 0 );
  $ids   = ! empty( $entries_out ) ? array_column( $entries_out, 'id' ) : (
    isset( $stats['ids'] ) && is_array( $stats['ids'] )
      ? array_values( array_map( 'strval', $stats['ids'] ) )
      : []
  );
  if ( ! empty( $entries_out ) && count( $ids ) !== $count ) {
    $ids = array_column( $entries_out, 'id' );
  }
  $row = [
    'count'      => $count,
    'ids'        => $ids,
    'entries'    => $entries_out,
    'updated_at' => isset( $stats['updated_at'] ) ? (int) $stats['updated_at'] : time(),
  ];
  update_option( $option_key, $row, false );
  wp_cache_delete( $option_key, 'options' );
}

/**
 * Map of document id => [ code, detail ] from the last persisted API classification (content ineligible + index capped).
 *
 * @return array<string, array{code: string, detail: string}>
 */
function fw_si_get_last_api_ineligible_by_id_map(): array {
  fw_si_migrate_merged_ineligible_stats_if_needed();
  $map = [];
  foreach ( array( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, FW_SI_OPTION_LAST_INDEX_CAPPED_STATS ) as $opt ) {
    $row = get_option( $opt, null );
    if ( ! is_array( $row ) ) {
      continue;
    }
    if ( ! empty( $row['entries'] ) && is_array( $row['entries'] ) ) {
      foreach ( $row['entries'] as $e ) {
        if ( ! is_array( $e ) || ! isset( $e['id'] ) ) {
          continue;
        }
        $id = (string) $e['id'];
        if ( $id === '' ) {
          continue;
        }
        $map[ $id ] = [
          'code'   => isset( $e['code'] ) ? (string) $e['code'] : '',
          'detail' => isset( $e['detail'] ) ? (string) $e['detail'] : '',
        ];
      }
    }
    if ( ! empty( $row['ids'] ) && is_array( $row['ids'] ) ) {
      foreach ( $row['ids'] as $id ) {
        $sid = (string) $id;
        if ( $sid === '' || isset( $map[ $sid ] ) ) {
          continue;
        }
        $map[ $sid ] = [
          'code'   => 'ineligible_ids_only',
          'detail' => '',
        ];
      }
    }
  }
  return $map;
}

/**
 * Items eligible on WordPress but absent from the last stored API index id map.
 *
 * @param int $limit Max rows (1–2000).
 * @return array<int, array<string, string>>
 */
function fw_si_get_published_not_indexed_list( $limit = 500 ) {
  $payload = fw_si_get_published_not_indexed_payload( $limit );
  return isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : [];
}

/**
 * Build per-URL “not indexed” rows plus meta (snapshot time, reason heuristics).
 * Items include: (1) eligible WP URLs whose id is absent from the stored API doc-id map, and
 * (2) eligible URLs the API listed in `ineligible.entries` on the last push if not already in (1)
 * (covers empty_keywords after a delta while the doc map still lists the id).
 * Can be expensive on large sites; admin UI uses fw_si_get_published_not_indexed_count() only.
 * Kept for troubleshooting / tooling — not called from the settings screen.
 *
 * @param int $limit Max items to return.
 * @return array{items: array, meta: array}
 */
function fw_si_get_published_not_indexed_payload( $limit = 500 ) {
  $limit = max( 1, min( 2000, (int) $limit ) );
  $row   = get_option( FW_SI_OPTION_LAST_API_INDEX_DOC_MAP, null );
  $api_ids = ( is_array( $row ) && ! empty( $row['ids'] ) && is_array( $row['ids'] ) ) ? $row['ids'] : null;

  if ( $api_ids === null && function_exists( 'fw_si_dev_tools_plugin_loaded' ) && fw_si_dev_tools_plugin_loaded()
    && function_exists( 'fw_si_get_indexed_url_count' ) && function_exists( 'fw_si_fetch_index_snapshot_from_api' )
    && fw_si_get_indexed_url_count() > 0 ) {
    if ( fw_si_fetch_index_snapshot_from_api( false ) ) {
      $row     = get_option( FW_SI_OPTION_LAST_API_INDEX_DOC_MAP, null );
      $api_ids = ( is_array( $row ) && ! empty( $row['ids'] ) && is_array( $row['ids'] ) ) ? $row['ids'] : null;
    }
  }

  $candidates      = fw_si_collect_eligible_index_candidates();
  $missing_doc_map = [];
  $snapshot_at       = ( is_array( $row ) && ! empty( $row['updated_at'] ) ) ? (int) $row['updated_at'] : 0;
  $snapshot_cnt      = ( is_array( $row ) && isset( $row['doc_count'] ) ) ? (int) $row['doc_count'] : ( is_array( $api_ids ) ? count( $api_ids ) : 0 );

  foreach ( $candidates as $c ) {
    if ( empty( $c['id'] ) ) {
      continue;
    }
    if ( $api_ids === null ) {
      continue;
    }
    $cid = (string) $c['id'];
    $in_doc_map = isset( $api_ids[ $cid ] );
    if ( ! $in_doc_map && $cid !== '' && ctype_digit( $cid ) ) {
      $in_doc_map = isset( $api_ids[ (int) $cid ] );
    }
    if ( ! $in_doc_map ) {
      $detail = 'Eligible in WordPress but this document id was not present in the last API index response returned after a full reindex. Common causes: API omitted items with no searchable tokens after normalization, plan index cap reached, or you need a fresh Reindex after upgrading the plugin.';
      $c['reason']        = 'missing_from_last_api_index_response';
      $c['reason_detail'] = $detail;
      $missing_doc_map[]  = $c;
    }
  }

  $inelig_by_id = fw_si_get_last_api_ineligible_by_id_map();
  foreach ( $missing_doc_map as $k => $c ) {
    if ( ! is_array( $c ) || empty( $c['id'] ) ) {
      continue;
    }
    $mid = (string) $c['id'];
    if ( ! isset( $inelig_by_id[ $mid ] ) ) {
      continue;
    }
    $ent                                     = $inelig_by_id[ $mid ];
    $code                                    = isset( $ent['code'] ) ? (string) $ent['code'] : '';
    $missing_doc_map[ $k ]['reason']          = 'api_ineligible';
    $missing_doc_map[ $k ]['ineligible_code'] = $code;
    $missing_doc_map[ $k ]['reason_detail']   = fw_si_map_api_ineligible_code_to_detail(
      $code,
      isset( $ent['detail'] ) ? (string) $ent['detail'] : ''
    );
  }

  $total_missing_pre = count( $missing_doc_map );
  $eligible_n        = count( $candidates );
  $usage_count       = fw_si_get_indexed_url_count();
  $plan_cap          = fw_si_get_url_cap();
  // Every eligible WordPress id is either in the snapshot or on the missing list (no unexplained gap).
  $accounts_all_eligible = (
    $api_ids !== null
    && $total_missing_pre > 0
    && $eligible_n === $snapshot_cnt + $total_missing_pre
    && $snapshot_cnt === $usage_count
  );
  // Snapshot count matches the plan cap stored in WordPress (batch order: content before media).
  $likely_at_plan_cap = (
    $plan_cap > 0
    && $accounts_all_eligible
    && $snapshot_cnt === $plan_cap
  );
  // More eligible URLs than the plan allows — missing rows may be past the cap (batch order), not "no tokens".
  $eligible_over_plan = ( $plan_cap > 0 && $eligible_n > $plan_cap );
  // Only when eligible EXCEEDS plan: indexed count below plan cap implies API trim / overflow. If eligible <= plan
  // (e.g. 607 vs 10k), the gap is NOT plan-limited — see api_omitted_empty_keywords (SearchSaaS drops docs with
  // zero keywords after normalization; prepare_full_index_items + select_first_n_items_with_keywords).
  $likely_effective_api_trim = (
    $accounts_all_eligible
    && ! $likely_at_plan_cap
    && $eligible_over_plan
    && $snapshot_cnt < $plan_cap
  );
  // Index still has headroom under plan cap but some ids are missing → often empty keyword map on API (not “at cap”).
  // Use snapshot_cnt < plan_cap (not eligible_n <= plan_cap) so large eligible counts under a high cap are not mislabeled.
  $likely_omitted_no_keywords = (
    $accounts_all_eligible
    && ! $likely_at_plan_cap
    && ! $likely_effective_api_trim
    && $plan_cap > 0
    && $snapshot_cnt < $plan_cap
  );
  if ( $likely_at_plan_cap ) {
    $cap_detail = 'Totals match “at plan cap”: indexed count equals your cap and every eligible URL is either in the snapshot or on this list. This reason is applied to all missing rows when that pattern matches—it does not prove this specific URL lost only to the cap (the API can still skip items with no searchable tokens). Full reindex sends all configured post types together (usually newest publish date first), then media—not a strict page→post→product pass. Upgrade the plan, reduce eligible URLs, or improve titles/alt text where needed.';
    foreach ( $missing_doc_map as $k => $row ) {
      if ( ! is_array( $row ) ) {
        continue;
      }
      if ( isset( $row['reason'] ) && $row['reason'] === 'api_ineligible' ) {
        continue;
      }
      $missing_doc_map[ $k ]['reason']        = 'beyond_plan_index_limit';
      $missing_doc_map[ $k ]['reason_detail'] = $cap_detail;
    }
  } elseif ( $likely_effective_api_trim ) {
    $eff_detail = 'The API stored ' . $snapshot_cnt . ' documents, but WordPress reports a plan limit of ' . ( $plan_cap > 0 ? (string) $plan_cap : 'unlimited (0)' ) . '. All eligible URLs are accounted for (indexed + this list), so these rows were almost certainly cut by the API’s effective index limit during full reindex (batch order: posts/pages before attachments). Refresh your license or site settings so the plugin cap matches billing; if it still happens, the account may have a lower server-side cap—contact support. Purely numeric filenames can still produce no tokens.';
    foreach ( $missing_doc_map as $k => $row ) {
      if ( ! is_array( $row ) ) {
        continue;
      }
      if ( isset( $row['reason'] ) && $row['reason'] === 'api_ineligible' ) {
        continue;
      }
      $missing_doc_map[ $k ]['reason']        = 'api_effective_index_limit';
      $missing_doc_map[ $k ]['reason_detail'] = $eff_detail;
    }
  } elseif ( $likely_omitted_no_keywords ) {
    $kw_detail = 'Snapshot doc count (' . $snapshot_cnt . ') is below your plan index cap (' . $plan_cap . '), so this gap is unlikely to be “at cap” alone. The API only persists documents that have at least one keyword after zone scoring and tokenization (empty keyword maps are skipped). Typical causes: title/alt too short for the tokenizer, filename with no letter tokens (e.g. 404.jpg), or outdated API behavior—run a full reindex after upgrades. Confirm on the API host: log line FW_SI_INDEX full submit includes cap=, incoming_items=, selected_with_tokens=.';
    foreach ( $missing_doc_map as $k => $row ) {
      if ( ! is_array( $row ) ) {
        continue;
      }
      if ( isset( $row['reason'] ) && $row['reason'] === 'api_ineligible' ) {
        continue;
      }
      $missing_doc_map[ $k ]['reason']        = 'api_omitted_empty_keywords';
      $missing_doc_map[ $k ]['reason_detail'] = $kw_detail;
    }
  } else {
    foreach ( $missing_doc_map as $k => $row ) {
      if ( ! is_array( $row ) ) {
        continue;
      }
      if ( isset( $row['reason'] ) && $row['reason'] === 'api_ineligible' ) {
        continue;
      }
      if ( $plan_cap > 0 && $usage_count >= $plan_cap ) {
        $missing_doc_map[ $k ]['reason_detail'] = 'Index cap reached for your plan—additional URLs may not be stored. Items with very little searchable text can also be omitted by the API.';
      }
    }
  }

  // Eligible URLs the API reported ineligible on the last push but not already listed (e.g. still in doc map after delta).
  $candidate_by_id = [];
  foreach ( $candidates as $c ) {
    if ( ! empty( $c['id'] ) ) {
      $candidate_by_id[ (string) $c['id'] ] = $c;
    }
  }
  $listed_ids = [];
  foreach ( $missing_doc_map as $row ) {
    if ( is_array( $row ) && ! empty( $row['id'] ) ) {
      $listed_ids[ (string) $row['id'] ] = true;
    }
  }
  $missing_ineligible_extra = [];
  foreach ( $inelig_by_id as $iid => $ent ) {
    $sid = (string) $iid;
    if ( $sid === '' || isset( $listed_ids[ $sid ] ) ) {
      continue;
    }
    if ( ! isset( $candidate_by_id[ $sid ] ) ) {
      continue;
    }
    $c         = $candidate_by_id[ $sid ];
    $code      = isset( $ent['code'] ) ? (string) $ent['code'] : '';
    $detail    = fw_si_map_api_ineligible_code_to_detail(
      $code,
      isset( $ent['detail'] ) ? (string) $ent['detail'] : ''
    );
    $in_local  = false;
    if ( is_array( $api_ids ) ) {
      $in_local = isset( $api_ids[ $sid ] );
      if ( ! $in_local && $sid !== '' && ctype_digit( $sid ) ) {
        $in_local = isset( $api_ids[ (int) $sid ] );
      }
    }
    $c['reason']                   = 'api_ineligible';
    $c['ineligible_code']          = $code;
    $c['indexed_in_local_doc_map'] = $in_local;
    if ( $in_local ) {
      $detail .= ' This id is still listed in the plugin document-id map (common after a delta push). Search may omit it until a full reindex refreshes the map from the API blob.';
    }
    $c['reason_detail'] = $detail;
    $missing_ineligible_extra[] = $c;
  }

  $missing_all = array_merge( $missing_doc_map, $missing_ineligible_extra );

  usort(
    $missing_all,
    function ( $a, $b ) {
      return strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
    }
  );

  $total_missing = count( $missing_all );
  $truncated     = $total_missing > $limit;
  $items         = $truncated ? array_slice( $missing_all, 0, $limit ) : $missing_all;

  $usage_count   = fw_si_get_indexed_url_count();
  $eligible_n    = count( $candidates );
  $usage_vs_snap = ( $snapshot_cnt > 0 && $usage_count > 0 && abs( $usage_count - $snapshot_cnt ) > 2 );

  $plan_cap_meta = fw_si_get_url_cap();
  $note_default  = 'Reason codes: see each item. missing_from_last_api_index_response = id not in stored doc map. api_ineligible = API returned this id in ineligible.entries (see ineligible_code); indexed_in_local_doc_map true means the plugin map still lists the id (often after delta) while the indexer said ineligible. beyond_plan_index_limit / api_effective_index_limit / api_omitted_empty_keywords = bulk heuristics for rows missing from the doc map only.';
  if ( $api_ids === null ) {
    $note = 'No API index snapshot yet. Run one full site Reindex so the plugin can compare eligible URLs to the document IDs the API returned.';
    if ( count( $inelig_by_id ) === 0
      && ( fw_si_get_last_api_ineligible_count() > 0 || fw_si_get_last_api_index_capped_count() > 0 ) ) {
      $note .= ' Your site shows ineligible/capped totals from GET /usage, but those rows had no per-document ids — often because reindex was async and the job result did not yet include a snapshot (upgrade SearchUs + plugin), or the job record expired before poll. After upgrading, run Reindex again and reload this export.';
    }
  } elseif ( $usage_vs_snap ) {
    $note = 'usage.index_count from the API (' . $usage_count . ') differs from snapshot document count (' . $snapshot_cnt . '). The list uses snapshot ids; the header count uses eligible minus usage—numbers may not match exactly.';
  } elseif ( ! empty( $likely_at_plan_cap ) ) {
    $note = 'All missing rows fit the plan document limit: indexed count equals your cap (' . $plan_cap_meta . ') and eligible = indexed + missing. Item reason beyond_plan_index_limit is a bulk label for that pattern (not per-URL proof of cap vs empty keywords). Reindex sends content post types in one batch (typically by date, newest first), then media. Field limit is the export row cap for items[]; plan_index_cap is your billing limit.';
  } elseif ( ! empty( $likely_effective_api_trim ) ) {
    $note = 'You have more eligible URLs than your plan cap; indexed count is below that cap and eligible = indexed + missing. Missing rows are likely past the API batch limit (posts/pages before media).';
  } elseif ( ! empty( $likely_omitted_no_keywords ) ) {
    $note = 'Snapshot doc count is below your plan cap (' . $plan_cap_meta . '). Missing rows are often documents the API did not store because they had no keywords after normalization. Rows with reason api_ineligible use the indexer’s per-id code when the API returned `ineligible.entries`.';
  } else {
    $note = $note_default;
  }

  $meta = [
    'last_api_ineligible_count'                => fw_si_get_last_api_ineligible_count(),
    'last_api_index_capped_count'              => function_exists( 'fw_si_get_last_api_index_capped_count' ) ? fw_si_get_last_api_index_capped_count() : 0,
    'last_full_index_push_item_count'          => function_exists( 'fw_si_get_last_full_index_push_item_count' ) ? fw_si_get_last_full_index_push_item_count() : 0,
    'last_index_reconciliation_gap'            => function_exists( 'fw_si_get_last_index_run_reconciliation_gap_count' ) ? fw_si_get_last_index_run_reconciliation_gap_count() : 0,
    'snapshot_at'                              => $snapshot_at,
    'snapshot_at_readable'                     => $snapshot_at > 0 ? gmdate( 'c', $snapshot_at ) : null,
    'snapshot_doc_count'                       => $snapshot_cnt,
    'usage_index_count'                        => $usage_count,
    'plan_index_cap'                           => $plan_cap_meta,
    'likely_at_plan_document_cap'              => (bool) $likely_at_plan_cap,
    'likely_effective_api_index_trim'          => (bool) $likely_effective_api_trim,
    'likely_omitted_empty_keywords_after_api'  => (bool) $likely_omitted_no_keywords,
    'eligible_count'                           => $eligible_n,
    'missing_count'                            => $total_missing,
    'items_returned'                           => count( $items ),
    'truncated'                                => $truncated,
    // Max rows in items[] for this HTTP response (default 500, clamped 1–2000). Not billing cap — see plan_index_cap.
    'limit'                                    => $limit,
    'limit_explanation'                        => 'Maximum missing-URL rows returned in items[] for this export. When truncated is true, missing_count is the full total. This is not plan_index_cap.',
    'has_snapshot'                             => $api_ids !== null,
    'rows_missing_from_doc_map'                => count( $missing_doc_map ),
    'rows_from_last_api_ineligible_only'       => count( $missing_ineligible_extra ),
    'note'                                     => $note,
  ];

  if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
    $meta['export_is_generated_per_request'] = true;
    $meta['export_hint']                     = 'This JSON is built when you load the link (not a static file). After reindex completes, refresh to see updated items/meta.';
    // Push/delta diagnostics: built in core/api-client.php (fw_si_get_last_index_push_diagnostics).
    if ( function_exists( 'fw_si_get_last_index_push_diagnostics' ) ) {
      $meta['push_diagnostics'] = fw_si_get_last_index_push_diagnostics();
    }
  }

  return [
    'items' => $items,
    'meta'  => $meta,
  ];
}

/**
 * Approximate count of eligible URLs not represented in the API index (eligible − indexed).
 * Uses fw_si_api_indexed_url_count (synced from usage after push); refresh usage if stale.
 *
 * @return int
 */
function fw_si_get_published_not_indexed_count(): int {
  $eligible = fw_si_count_eligible_index_urls();
  $indexed  = fw_si_get_indexed_url_count();
  return max( 0, $eligible - $indexed );
}

/**
 * Count of URLs the API classified as content/rule failures (e.g. empty_keywords), not plan-cap losses.
 *
 * @return int
 */
function fw_si_get_last_api_ineligible_count(): int {
  fw_si_migrate_merged_ineligible_stats_if_needed();
  $row = get_option( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, null );
  if ( ! is_array( $row ) ) {
    return 0;
  }
  if ( isset( $row['count'] ) ) {
    return max( 0, (int) $row['count'] );
  }
  if ( ! empty( $row['ids'] ) && is_array( $row['ids'] ) ) {
    return count( $row['ids'] );
  }
  return 0;
}

/**
 * Count of URLs that had searchable tokens but were not stored because the plan index cap was reached.
 *
 * @return int
 */
function fw_si_get_last_api_index_capped_count(): int {
  fw_si_migrate_merged_ineligible_stats_if_needed();
  $row = get_option( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, null );
  if ( ! is_array( $row ) ) {
    return 0;
  }
  if ( isset( $row['count'] ) ) {
    return max( 0, (int) $row['count'] );
  }
  if ( ! empty( $row['ids'] ) && is_array( $row['ids'] ) ) {
    return count( $row['ids'] );
  }
  return 0;
}

/**
 * Document count from the last successful full-index POST body (items array).
 *
 * @return int
 */
function fw_si_get_last_full_index_push_item_count(): int {
  return max( 0, (int) get_option( FW_SI_OPTION_LAST_FULL_INDEX_PUSH_ITEM_COUNT, 0 ) );
}

/**
 * Gap between “what we sent” + “what is stored” vs API-reported cap + ineligible.
 *
 * Preferred: last push sent N docs, indexed count I, API cap C, API ineligible R → gap = N − I − C − R
 * (every submitted doc should land in exactly one of stored / cap / ineligible). This still works when
 * eligible−indexed is lower than (N−I) due to transient/cache drift.
 *
 * Fallback when no push count yet: eligible − indexed − C − R.
 *
 * @return int
 */
function fw_si_get_last_index_run_reconciliation_gap_count(): int {
  $cap = fw_si_get_last_api_index_capped_count();
  $in  = fw_si_get_last_api_ineligible_count();
  $indexed = fw_si_get_indexed_url_count();
  $sent    = fw_si_get_last_full_index_push_item_count();
  if ( $sent > 0 ) {
    return max( 0, $sent - $indexed - $cap - $in );
  }
  $raw = fw_si_get_published_not_indexed_count();
  return max( 0, $raw - $cap - $in );
}

/**
 * When eligible URLs exceed the plan cap but the stored index count is still below that cap, treat the
 * shortfall (cap − indexed) as unfilled slots — commonly items the API skipped as ineligible (no tokens).
 * Returns 0 when eligible ≤ cap (small sites) or when indexed ≥ cap (index full; persistent ineligible
 * at full cap requires SearchUs `ineligible` in the response or a future local skip list).
 *
 * @return int
 */
function fw_si_get_live_cap_slot_ineligible_estimate(): int {
  $cap = fw_si_get_url_cap();
  if ( $cap <= 0 ) {
    return 0;
  }
  if ( fw_si_count_eligible_index_urls() <= $cap ) {
    return 0;
  }
  $indexed = fw_si_get_indexed_url_count();
  if ( $indexed >= $cap ) {
    return 0;
  }
  return max( 0, $cap - $indexed );
}

/**
 * Documents to subtract from the raw eligible−indexed gap for usage messaging (Idx-metrics).
 * When SearchUs returns split stats (index_capped), only content ineligible counts here — cap losses stay visible as “plan cap”.
 *
 * @return int
 */
function fw_si_get_effective_index_ineligible_adjustment_count(): int {
  fw_si_migrate_merged_ineligible_stats_if_needed();
  $cap_row = get_option( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, null );
  $has_split = is_array( $cap_row ) && (
    ! empty( $cap_row['entries'] )
    || ( isset( $cap_row['count'] ) && (int) $cap_row['count'] > 0 )
  );
  if ( $has_split ) {
    return fw_si_get_last_api_ineligible_count();
  }
  return max( fw_si_get_last_api_ineligible_count(), fw_si_get_live_cap_slot_ineligible_estimate() );
}

/**
 * Usage-banner / “not indexed” line: raw eligible gap minus content-only ineligible when API reports split classification.
 *
 * @return int
 */
function fw_si_get_usage_not_indexed_display_count(): int {
  $cap_opt  = defined( 'FW_SI_OPTION_LAST_INDEX_CAPPED_STATS' ) ? FW_SI_OPTION_LAST_INDEX_CAPPED_STATS : 'fw_si_last_index_capped_stats';
  $inel_opt = defined( 'FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS' ) ? FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS : 'fw_si_last_index_ineligible_stats';
  $cap_row  = get_option( $cap_opt, null );
  $inel_row = get_option( $inel_opt, null );

  // Count-only stats from /v1/usage (no per-entry data from a reindex yet).
  // Use the API-sourced index_capped count directly — local eligible count is unreliable
  // after reinstall (default media settings inflate it with orphaned attachments).
  if ( is_array( $cap_row )
    && isset( $cap_row['count'] ) && (int) $cap_row['count'] >= 0
    && ( empty( $cap_row['entries'] ) || ! is_array( $cap_row['entries'] ) || count( $cap_row['entries'] ) === 0 )
  ) {
    return max( 0, (int) $cap_row['count'] );
  }

  // No classification stats at all — fresh install or reinstall before any reindex.
  // Local computation is unreliable (media settings inflate eligible count). Return 0
  // and let the user see accurate numbers after their first reindex.
  if ( ! is_array( $cap_row ) && ! is_array( $inel_row ) ) {
    return 0;
  }

  $raw = fw_si_get_published_not_indexed_count();
  $sub = fw_si_get_effective_index_ineligible_adjustment_count();
  return max( 0, $raw - $sub );
}

/**
 * Store content ineligible stats from SearchUs (full or delta). Overwrites previous.
 *
 * @param array $stats Optional keys: count (int), ids (string[]), entries (list of id/code/detail), updated_at (int).
 */
function fw_si_set_last_index_ineligible_stats( array $stats ): void {
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, $stats );
}

/**
 * Store plan-cap losses from SearchUs index_capped (full index).
 *
 * @param array $stats Same shape as fw_si_set_last_index_ineligible_stats.
 */
function fw_si_set_last_index_capped_stats( array $stats ): void {
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, $stats );
}

/**
 * Read optional `ineligible` + `index_capped` from index/reindex API blob and persist.
 * Legacy hosts: only `ineligible` with mixed codes — split cap_slot_exceeded into the capped bucket.
 *
 * @param array $blob Top-level decoded JSON from POST /v1/index or /v1/reindex.
 */
function fw_si_apply_ineligible_stats_from_api_blob( array $blob ): void {
  $ic = ( array_key_exists( 'index_capped', $blob ) && is_array( $blob['index_capped'] ) ) ? $blob['index_capped'] : null;
  if ( is_array( $ic ) ) {
    $inel               = null;
    $ineligible_source  = 'none';
    $used_empty_fallback = false;
    if ( array_key_exists( 'ineligible', $blob ) && is_array( $blob['ineligible'] ) ) {
      $inel              = $blob['ineligible'];
      $ineligible_source = 'blob_direct';
    } elseif ( function_exists( 'fw_si_resolve_ineligible_stats_from_api_response' ) ) {
      $inel = fw_si_resolve_ineligible_stats_from_api_response( $blob );
      $ineligible_source = $inel !== null ? 'resolver' : 'resolver_returned_null';
    }
    if ( $inel === null ) {
      $used_empty_fallback = true;
      $inel                = [
        'count'   => 0,
        'ids'     => [],
        'entries' => [],
      ];
    }
    if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
      $in_ent = ( is_array( $inel ) && ! empty( $inel['entries'] ) && is_array( $inel['entries'] ) ) ? count( $inel['entries'] ) : 0;
      $in_ids = ( is_array( $inel ) && ! empty( $inel['ids'] ) && is_array( $inel['ids'] ) ) ? count( $inel['ids'] ) : 0;
      $in_cnt = ( is_array( $inel ) && array_key_exists( 'count', $inel ) ) ? (int) $inel['count'] : 0;
      $ic_ent = ( ! empty( $ic['entries'] ) && is_array( $ic['entries'] ) ) ? count( $ic['entries'] ) : 0;
      $ic_ids = ( ! empty( $ic['ids'] ) && is_array( $ic['ids'] ) ) ? count( $ic['ids'] ) : 0;
      $ic_cnt = array_key_exists( 'count', $ic ) ? (int) $ic['count'] : 0;
      $blob_in_meaningful = array_key_exists( 'ineligible', $blob ) && is_array( $blob['ineligible'] )
        && function_exists( 'fw_si_api_ineligible_stats_has_meaningful_data' )
        && fw_si_api_ineligible_stats_has_meaningful_data( $blob['ineligible'] );
      fw_si_debug_log_index_classification(
        'apply_split_branch_before_store',
        [
          'branch'                     => 'index_capped_present',
          'ineligible_source'          => $ineligible_source,
          'used_empty_fallback'        => $used_empty_fallback,
          'about_to_store_ineligible'  => [ 'entries_n' => $in_ent, 'ids_n' => $in_ids, 'count_field' => $in_cnt ],
          'about_to_store_index_capped'=> [ 'entries_n' => $ic_ent, 'ids_n' => $ic_ids, 'count_field' => $ic_cnt ],
          'blob_ineligible_meaningful' => $blob_in_meaningful,
        ]
      );
    }
    fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, $inel );
    fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, $ic );
    if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
      $in_row  = get_option( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, null );
      $cap_row = get_option( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, null );
      $pin_ent = ( is_array( $in_row ) && ! empty( $in_row['entries'] ) && is_array( $in_row['entries'] ) ) ? count( $in_row['entries'] ) : 0;
      $pin_cnt = ( is_array( $in_row ) && isset( $in_row['count'] ) ) ? (int) $in_row['count'] : 0;
      $pcap_ent = ( is_array( $cap_row ) && ! empty( $cap_row['entries'] ) && is_array( $cap_row['entries'] ) ) ? count( $cap_row['entries'] ) : 0;
      $pcap_cnt = ( is_array( $cap_row ) && isset( $cap_row['count'] ) ) ? (int) $cap_row['count'] : 0;
      fw_si_debug_log_index_classification(
        'apply_split_branch_after_store',
        [
          'persisted_ineligible_entries_n' => $pin_ent,
          'persisted_ineligible_count_opt' => $pin_cnt,
          'persisted_capped_entries_n'     => $pcap_ent,
          'persisted_capped_count_opt'     => $pcap_cnt,
        ]
      );
    }
    return;
  }
  if ( ! array_key_exists( 'ineligible', $blob ) || ! is_array( $blob['ineligible'] ) ) {
    if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
      fw_si_debug_log_index_classification(
        'apply_skipped_no_legacy_ineligible',
        [
          'branch'                => 'no_index_capped_and_no_top_ineligible',
          'blob_top_keys_sample'  => array_values( array_slice( array_keys( $blob ), 0, 25 ) ),
        ]
      );
    }
    return;
  }
  if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
    fw_si_debug_log_index_classification(
      'apply_legacy_partition_before_store',
      [ 'branch' => 'legacy_merged_ineligible_only' ]
    );
  }
  $split = fw_si_partition_legacy_ineligible_blob( $blob['ineligible'] );
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, $split['content'] );
  fw_si_store_index_classification_stats( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, $split['capped'] );
  if ( function_exists( 'fw_si_debug_log_index_classification' ) ) {
    $in_row  = get_option( FW_SI_OPTION_LAST_INDEX_INELIGIBLE_STATS, null );
    $cap_row = get_option( FW_SI_OPTION_LAST_INDEX_CAPPED_STATS, null );
    fw_si_debug_log_index_classification(
      'apply_legacy_partition_after_store',
      [
        'persisted_ineligible_count_opt' => is_array( $in_row ) && isset( $in_row['count'] ) ? (int) $in_row['count'] : 0,
        'persisted_capped_count_opt'       => is_array( $cap_row ) && isset( $cap_row['count'] ) ? (int) $cap_row['count'] : 0,
      ]
    );
  }
}
