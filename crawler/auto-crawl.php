<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * FunnelWon Search Engine – Auto Crawl (v1.1)
 *
 * Responsibilities:
 * - Queue posts for incremental indexing
 * - Queue posts for removal when unpublished
 * - Triggered via save_post and transition_post_status
 *
 * DOES NOT:
 * - Execute indexing logic
 * - Mutate index data
 * - Contain UI concerns
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/* =========================================================
   CONSTANTS
========================================================= */

define( 'FW_SI_CRAWL_QUEUE_OPTION', 'fw_si_crawl_queue' );
/* =========================================================
   TEST MODE
========================================================= */

// Fast crawl mode defaults to off. Toggle via dev tools for bulk queue testing.

/* =========================================================
   HELPERS
========================================================= */

function fw_si_get_crawl_queue() {
  $queue = get_option( FW_SI_CRAWL_QUEUE_OPTION, [] );
  return is_array( $queue ) ? $queue : [];
}

/**
 * Pages a person just saved. The crawl writes these immediately.
 * Background sitemap pages are not listed here.
 *
 * @return array<int, int>
 */
function fw_si_get_crawl_commit_now_map() {
  $ids = get_option( 'fw_si_crawl_commit_now', [] );
  return is_array( $ids ) ? $ids : [];
}

function fw_si_mark_crawl_commit_now( $post_id ) {
  $post_id = (int) $post_id;
  if ( $post_id <= 0 ) {
    return;
  }
  $ids = fw_si_get_crawl_commit_now_map();
  $ids[ $post_id ] = time();
  update_option( 'fw_si_crawl_commit_now', $ids, false );
}

function fw_si_consume_crawl_commit_now( $post_id ) {
  $post_id = (int) $post_id;
  $ids = fw_si_get_crawl_commit_now_map();
  $hit = isset( $ids[ $post_id ] );
  if ( $hit ) {
    unset( $ids[ $post_id ] );
    update_option( 'fw_si_crawl_commit_now', $ids, false );
  }
  return $hit;
}

/**
 * Put a page back on the crawl queue without the unchanged-content gate.
 * Used when the API has not committed the page yet.
 *
 * @param int  $post_id Post ID.
 * @param bool $prepend Removals stay at the front.
 */
function fw_si_requeue_crawl_post( $post_id, $prepend = false ) {
  $post_id = (int) $post_id;
  if ( $post_id <= 0 ) {
    return;
  }
  $queue = fw_si_get_crawl_queue();
  $queue = array_values( array_map( 'intval', $queue ) );
  $queue = array_values( array_filter( $queue, function ( $id ) use ( $post_id ) {
    return (int) $id !== $post_id;
  } ) );
  if ( $prepend ) {
    array_unshift( $queue, $post_id );
  } else {
    $queue[] = $post_id;
  }
  update_option( FW_SI_CRAWL_QUEUE_OPTION, $queue, false );
  global $wpdb;
  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue must be visible on the next request.
  $wpdb->replace(
    $wpdb->options,
    [
      'option_name'  => FW_SI_CRAWL_QUEUE_OPTION,
      'option_value' => maybe_serialize( $queue ),
      'autoload'     => 'no',
    ],
    [ '%s', '%s', '%s' ]
  );
  if ( defined( 'FW_SI_CRAWL_QUEUE_SIZE' ) ) {
    update_option( FW_SI_CRAWL_QUEUE_SIZE, count( $queue ), false );
  }
}

/**
 * Resolve stable post-modified reference timestamp.
 * Primary source: post_modified_gmt. Fallback: latest revision modified_gmt.
 */
function fw_si_get_post_modified_reference_ts( $post_id, $post = null ): int {
  if ( ! $post ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    return 0;
  }

  $post_modified_ts = strtotime( (string) $post->post_modified_gmt . ' UTC' );
  if ( $post_modified_ts ) {
    return (int) $post_modified_ts;
  }

  if ( ! post_type_supports( $post->post_type, 'revisions' ) ) {
    return 0;
  }

  $revisions = wp_get_post_revisions( $post->ID, [
    'numberposts' => 1,
    'orderby'     => 'date',
    'order'       => 'DESC',
    'fields'      => 'ids',
  ] );
  if ( empty( $revisions ) ) {
    return 0;
  }

  $revision_id = (int) reset( $revisions );
  $revision = $revision_id > 0 ? get_post( $revision_id ) : null;
  if ( ! $revision ) {
    return 0;
  }

  $revision_modified_ts = strtotime( (string) $revision->post_modified_gmt . ' UTC' );
  return $revision_modified_ts ? (int) $revision_modified_ts : 0;
}

/**
 * Build deterministic content fingerprint for enqueue gating.
 */
function fw_si_build_post_content_fingerprint( $post_id, $post = null ): string {
  if ( ! $post ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    return '';
  }

  $payload = [
    'v'            => 1,
    'id'           => (int) $post_id,
    'type'         => (string) $post->post_type,
    'status'       => (string) $post->post_status,
    'title'        => (string) $post->post_title,
    'content'      => (string) $post->post_content,
    'excerpt'      => (string) $post->post_excerpt,
    'parent'       => (int) $post->post_parent,
    'menu_order'   => (int) $post->menu_order,
    'thumb_id'     => (int) get_post_thumbnail_id( $post_id ),
  ];
  // Bump when product extraction rules change without post_content changing (ST-016 related strip).
  if ( (string) $post->post_type === 'product' ) {
    $payload['extract'] = 'relstrip-1';
  }
  $json = wp_json_encode( $payload );
  return is_string( $json ) ? sha1( $json ) : '';
}

/**
 * Shared unchanged-content gate for save/discovery queue paths (F1.2d).
 *
 * @return array{should_queue:bool,fingerprint:string,reason:string}
 */
function fw_si_get_crawl_enqueue_decision( $post_id, $post = null, int $sitemap_lastmod_ts = 0 ): array {
  static $decision_cache = [];
  static $index_meta_cache = null;

  $cache_key = (int) $post_id . '|' . (int) $sitemap_lastmod_ts;
  if ( isset( $decision_cache[ $cache_key ] ) ) {
    return $decision_cache[ $cache_key ];
  }

  if ( ! $post ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    $decision_cache[ $cache_key ] = [ 'should_queue' => false, 'fingerprint' => '', 'reason' => 'missing_post' ];
    return $decision_cache[ $cache_key ];
  }

  // Keep removal queueing for unpublished transitions.
  if ( $post->post_status !== 'publish' ) {
    $decision_cache[ $cache_key ] = [ 'should_queue' => true, 'fingerprint' => '', 'reason' => 'unpublished_transition' ];
    return $decision_cache[ $cache_key ];
  }

  if ( $index_meta_cache === null ) {
    $index_meta_cache = get_option( 'fw_si_index_meta', [] );
    $index_meta_cache = is_array( $index_meta_cache ) ? $index_meta_cache : [];
  }

  $post_meta = is_array( $index_meta_cache[ $post_id ] ?? null ) ? $index_meta_cache[ $post_id ] : [];
  // Re-published after removal: always queue (fingerprint check is for "already in index, unchanged" only).
  // A removal still waiting for confirmation counts too: the old fingerprint is only cleared once it is confirmed.
  if ( ( $post_meta['last_action'] ?? '' ) === 'removed'
    || ( function_exists( 'fw_si_crawl_is_awaiting_same' ) && fw_si_crawl_is_awaiting_same( $post_id, '', 'remove' ) ) ) {
    $decision_cache[ $cache_key ] = [ 'should_queue' => true, 'fingerprint' => '', 'reason' => 're_published_after_removal' ];
    return $decision_cache[ $cache_key ];
  }
  $last_indexed_at = (int) ( $post_meta['last_indexed_at'] ?? 0 );
  $last_full_reindex_at = (int) get_option( 'fw_si_last_full_reindex_at', 0 );
  $reference_indexed_at = max( $last_indexed_at, $last_full_reindex_at );

  if ( $reference_indexed_at <= 0 ) {
    $decision_cache[ $cache_key ] = [ 'should_queue' => true, 'fingerprint' => '', 'reason' => 'never_indexed' ];
    return $decision_cache[ $cache_key ];
  }

  $current_fingerprint = fw_si_build_post_content_fingerprint( $post_id, $post );
  $stored_fingerprint = (string) ( $post_meta['content_fingerprint'] ?? '' );

  if (
    $stored_fingerprint !== '' &&
    $current_fingerprint !== '' &&
    hash_equals( $stored_fingerprint, $current_fingerprint )
  ) {
    $decision_cache[ $cache_key ] = [ 'should_queue' => false, 'fingerprint' => $current_fingerprint, 'reason' => 'unchanged_fingerprint' ];
    return $decision_cache[ $cache_key ];
  }

  // Fallback for legacy rows with no fingerprint stored yet.
  if ( $stored_fingerprint === '' ) {
    $modified_ref = fw_si_get_post_modified_reference_ts( $post_id, $post );
    $modified_is_older = $modified_ref > 0 && $modified_ref <= $reference_indexed_at;
    $sitemap_is_older = $sitemap_lastmod_ts <= 0 || $sitemap_lastmod_ts <= $reference_indexed_at;
    if ( $modified_is_older && $sitemap_is_older ) {
      $decision_cache[ $cache_key ] = [ 'should_queue' => false, 'fingerprint' => $current_fingerprint, 'reason' => 'unchanged_fallback' ];
      return $decision_cache[ $cache_key ];
    }
  }

  $decision_cache[ $cache_key ] = [ 'should_queue' => true, 'fingerprint' => $current_fingerprint, 'reason' => 'changed' ];
  return $decision_cache[ $cache_key ];
}

/**
 * Resolve configured sitemap URL to an absolute URL.
 */
function fw_si_get_sitemap_url(): string {
  $raw = trim( (string) get_option( 'fw_si_sitemap_url', '/sitemap.xml' ) );
  if ( $raw === '' ) {
    $raw = '/sitemap.xml';
  }
  if ( preg_match( '#^https?://#i', $raw ) ) {
    return $raw;
  }
  if ( str_starts_with( $raw, '/' ) ) {
    return home_url( $raw );
  }
  return home_url( '/' . ltrim( $raw, '/' ) );
}

/**
 * Normalize one crawl-exclusion rule line to path form (matches fw_si_get_crawl_exclusion_rules).
 *
 * @param string $row Raw line (absolute http(s) URL or site path rule).
 * @return string Normalized path (e.g. /foo, /bar/*) or empty string if invalid.
 */
function fw_si_normalize_crawl_exclude_rule_line( string $row ): string {
  $row = trim( str_replace( "\0", '', $row ) );
  if ( $row === '' ) {
    return '';
  }

  $parts = wp_parse_url( $row );
  if ( is_array( $parts ) && isset( $parts['scheme'] ) && (string) $parts['scheme'] !== '' ) {
    $sc = strtolower( (string) $parts['scheme'] );
    if ( 'http' !== $sc && 'https' !== $sc ) {
      return '';
    }
    $san = esc_url_raw( $row );
    if ( $san === '' ) {
      return '';
    }
    $parts = wp_parse_url( $san );
  }

  $path = ( is_array( $parts ) && isset( $parts['path'] ) && (string) $parts['path'] !== '' )
    ? (string) $parts['path']
    : $row;
  $path = trim( str_replace( "\0", '', $path ) );
  if ( $path === '' ) {
    return '';
  }
  if ( ! str_starts_with( $path, '/' ) ) {
    $path = '/' . ltrim( $path, '/' );
  }
  if ( $path !== '/' && ! str_contains( $path, '*' ) ) {
    $path = untrailingslashit( $path );
    if ( $path === '' ) {
      $path = '/';
    }
  }

  return $path;
}

/**
 * Sanitize stored newline-delimited crawl URL/path exclusions (Settings API).
 *
 * @param mixed $v Raw POST value.
 * @return string
 */
function fw_si_sanitize_exclude_urls_raw_for_storage( $v ): string {
  $raw = is_string( $v ) ? $v : '';
  $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
  $raw = str_replace( "\0", '', $raw );
  $lines = array_map( 'trim', explode( "\n", $raw ) );
  $out   = [];
  foreach ( $lines as $line ) {
    if ( $line === '' ) {
      continue;
    }
    $n = fw_si_normalize_crawl_exclude_rule_line( $line );
    if ( $n !== '' ) {
      $out[] = $n;
    }
  }
  $out = array_slice( array_values( array_unique( $out ) ), 0, 2000 );

  return implode( "\n", $out );
}

/**
 * Parse and normalize crawl exclusion rules (one per line).
 *
 * Supports:
 * - Full URL (converted to path)
 * - Path rules (e.g. /do-not-crawl/)
 * - Wildcards (e.g. /private/*)
 *
 * @return array<int,string>
 */
function fw_si_get_crawl_exclusion_rules(): array {
  $raw = get_option( FW_SI_OPTION_EXCLUDE_URLS, '' );
  if ( $raw === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_URLS' ) ) {
    $raw = FW_SI_DEFAULT_EXCLUDE_URLS;
  }
  if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
    return [];
  }

  $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
  $rows = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
  $rules = [];

  foreach ( $rows as $row ) {
    $path = fw_si_normalize_crawl_exclude_rule_line( $row );
    if ( $path !== '' ) {
      $rules[] = $path;
    }
  }

  return array_values( array_unique( $rules ) );
}

/**
 * Determine whether URL/path matches configured crawl exclusions.
 *
 * @param string $url_or_path Full URL or path.
 */
function fw_si_is_crawl_url_excluded( string $url_or_path ): bool {
  $url_or_path = trim( $url_or_path );
  if ( $url_or_path === '' ) {
    return false;
  }

  $parts = wp_parse_url( $url_or_path );
  $path  = is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : $url_or_path;
  if ( $path === '' ) {
    $path = '/';
  }
  if ( ! str_starts_with( $path, '/' ) ) {
    $path = '/' . ltrim( $path, '/' );
  }

  $path_exact = $path === '/' ? '/' : untrailingslashit( $path );
  if ( $path_exact === '' ) {
    $path_exact = '/';
  }

  // Always exclude the search results page (e.g. /searchus/) from index and crawl.
  if ( function_exists( 'fw_si_get_search_page_id' ) ) {
    $sid = fw_si_get_search_page_id();
    if ( $sid > 0 ) {
      $search_url = get_permalink( $sid );
      if ( is_string( $search_url ) && $search_url !== '' ) {
        $sp = wp_parse_url( $search_url );
        $search_path = isset( $sp['path'] ) ? trim( (string) $sp['path'] ) : '';
        if ( $search_path !== '' && ! str_starts_with( $search_path, '/' ) ) {
          $search_path = '/' . $search_path;
        }
        $search_path_exact = $search_path === '/' ? '/' : untrailingslashit( $search_path );
        if ( $search_path_exact === '' ) {
          $search_path_exact = '/';
        }
        if ( $path === $search_path || $path_exact === $search_path_exact ) {
          return true;
        }
      }
    }
  }

  $rules = fw_si_get_crawl_exclusion_rules();
  if ( empty( $rules ) ) {
    return false;
  }

  foreach ( $rules as $rule ) {
    // Directory wildcard semantics:
    // "/parent/*" excludes descendants only, not "/parent" itself.
    if ( str_ends_with( $rule, '/*' ) ) {
      $parent = substr( $rule, 0, -2 );
      $parent = $parent === '' ? '/' : untrailingslashit( $parent );
      if ( $parent === '' ) {
        $parent = '/';
      }
      if ( $path_exact !== $parent && str_starts_with( $path_exact, $parent . '/' ) ) {
        return true;
      }
      continue;
    }

    if ( str_contains( $rule, '*' ) ) {
      $regex = '#^' . str_replace( '\*', '.*', preg_quote( $rule, '#' ) ) . '$#i';
      if ( preg_match( $regex, $path ) || preg_match( $regex, $path_exact ) ) {
        return true;
      }
      continue;
    }

    if ( $path === $rule || $path_exact === $rule ) {
      return true;
    }
  }

  return false;
}

/**
 * Fetch and parse sitemap URLs (supports sitemap index + urlset).
 *
 * @param string $sitemap_url URL to parse.
 * @param int    $max_urls    Hard cap to avoid oversized sitemap runs.
 * @param int    $depth        Recursion depth (for sitemap index).
 * @param int    $max_depth    Max recursion depth.
 * @return array<int,array{loc:string,lastmod:string}>
 */
function fw_si_collect_sitemap_urls( string $sitemap_url, int $max_urls = 5000, int $depth = 0, int $max_depth = 2 ): array {
  if ( $sitemap_url === '' || $depth > $max_depth || $max_urls <= 0 ) {
    return [];
  }

  $response = wp_safe_remote_get( $sitemap_url, [ 'timeout' => 8 ] );
  if ( is_wp_error( $response ) ) {
    return [];
  }
  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code < 200 || $code >= 300 ) {
    return [];
  }

  $body = (string) wp_remote_retrieve_body( $response );
  if ( trim( $body ) === '' ) {
    return [];
  }

  $prev = libxml_use_internal_errors( true );
  $xml = simplexml_load_string( $body );
  libxml_clear_errors();
  libxml_use_internal_errors( $prev );
  if ( ! $xml ) {
    return [];
  }

  $root = strtolower( $xml->getName() );
  $rows = [];

  if ( $root === 'sitemapindex' ) {
    foreach ( $xml->sitemap as $node ) {
      $child_loc = trim( (string) $node->loc );
      if ( $child_loc === '' ) {
        continue;
      }
      $remaining = $max_urls - count( $rows );
      if ( $remaining <= 0 ) {
        break;
      }
      $rows = array_merge(
        $rows,
        fw_si_collect_sitemap_urls( $child_loc, $remaining, $depth + 1, $max_depth )
      );
    }
  } elseif ( $root === 'urlset' ) {
    foreach ( $xml->url as $node ) {
      $loc = trim( (string) $node->loc );
      if ( $loc === '' ) {
        continue;
      }
      $rows[] = [
        'loc'     => $loc,
        'lastmod' => trim( (string) $node->lastmod ),
      ];
      if ( count( $rows ) >= $max_urls ) {
        break;
      }
    }
  }

  return $rows;
}

/**
 * Seed crawl queue from sitemap-discovered URLs.
 * Discovery-only: URL must resolve to a published WP post in allowed types.
 *
 * @param bool $force Ignore seed cooldown window.
 * @return int Number of queued post IDs.
 */
function fw_si_seed_crawl_queue_from_sitemap( bool $force = false ): int {
  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return 0;
  }

  if ( ! get_option( 'fw_si_crawl_enabled', true ) ) {
    return 0;
  }

  $cooldown_seconds = 6 * HOUR_IN_SECONDS;
  $seeded_at = (int) get_option( 'fw_si_sitemap_last_seeded_at', 0 );
  if ( ! $force && $seeded_at > 0 && ( time() - $seeded_at ) < $cooldown_seconds ) {
    return 0;
  }

  $allowed_post_types = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! is_array( $allowed_post_types ) || empty( $allowed_post_types ) ) {
    $allowed_post_types = [ 'post', 'page' ];
  }

  $rows = fw_si_collect_sitemap_urls( fw_si_get_sitemap_url() );
  if ( empty( $rows ) ) {
    update_option( 'fw_si_sitemap_last_seeded_at', time(), false );
    return 0;
  }

  $queued = 0;
  $seen_post_ids = [];

  foreach ( $rows as $row ) {
    $loc = trim( (string) ( $row['loc'] ?? '' ) );
    if ( $loc === '' ) {
      continue;
    }
    if ( fw_si_is_crawl_url_excluded( $loc ) ) {
      continue;
    }

    // Normalize for URL-to-post mapping (drop query/fragment only).
    $parts = wp_parse_url( $loc );
    if ( is_array( $parts ) ) {
      $scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
      $host = (string) ( $parts['host'] ?? '' );
      $port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
      $path = (string) ( $parts['path'] ?? '' );
      if ( $host !== '' ) {
        $loc = $scheme . $host . $port . $path;
      }
    }
    $post_id = (int) url_to_postid( $loc );
    if ( $post_id <= 0 || isset( $seen_post_ids[ $post_id ] ) ) {
      continue;
    }

    $post = get_post( $post_id );
    if ( ! $post || $post->post_status !== 'publish' ) {
      continue;
    }
    if ( ! in_array( $post->post_type, $allowed_post_types, true ) ) {
      continue;
    }

    $entry_lastmod = trim( (string) ( $row['lastmod'] ?? '' ) );
    $entry_lastmod_ts = $entry_lastmod !== '' ? strtotime( $entry_lastmod ) : 0;
    $decision = fw_si_get_crawl_enqueue_decision( $post_id, $post, (int) $entry_lastmod_ts );
    if ( ! $decision['should_queue'] ) {
      continue;
    }

    // Skip internal unchanged gate here because sitemap path already computed decision with lastmod.
    fw_si_queue_post_for_crawl( $post_id, true );
    $seen_post_ids[ $post_id ] = true;
    $queued++;
  }

  update_option( 'fw_si_sitemap_last_seeded_at', time(), false );
  return $queued;
}

/**
 * Read crawl queue directly from DB (bypasses option cache). Use when displaying queue count.
 */
function fw_si_get_crawl_queue_from_db() {
  global $wpdb;
  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass options cache for crawl queue display.
  $raw = $wpdb->get_var( $wpdb->prepare(
    "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
    FW_SI_CRAWL_QUEUE_OPTION
  ) );
  $queue = is_string( $raw ) ? maybe_unserialize( $raw ) : [];
  return is_array( $queue ) ? $queue : [];
}

function fw_si_clear_crawl_queue() {
  update_option( FW_SI_CRAWL_QUEUE_OPTION, [], false );

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Crawl queue cleared' );
  }
}

function fw_si_run_next_crawl_item( $is_manual = false ) {

  if ( ! function_exists( 'fw_si_process_next_crawl_item' ) ) {
    return false;
  }

  $queue = fw_si_get_crawl_queue();
  if ( empty( $queue ) ) {
    return false;
  }

  fw_si_process_next_crawl_item( $is_manual );
  return true;
}

/**
 * Add post ID to crawl queue (deduped)
 * Safe for publish, update, unpublish.
 * Queueing is independent of Safe Mode: queue always; Safe Mode only affects whether we process the queue.
 */
/**
 * @param int  $post_id           Post ID to queue.
 * @param bool $skip_content_gate If true, skip fingerprint/unchanged gate.
 * @param bool $prepend           If true, add to front of queue (for removals so they run next).
 * @param bool $commit_now        If true, the next crawl writes this page immediately (a person just saved it).
 * @param bool $is_removal        If true, the item is being deleted (still published at queue time).
 */
function fw_si_queue_post_for_crawl( $post_id, $skip_content_gate = false, $prepend = false, $commit_now = false, $is_removal = false ) {

  if ( ! empty( $GLOBALS['fw_si_inline_crawl_processed'][ $post_id ] ) ) {
    return;
  }

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl called post_id=' . $post_id );
  }

  if ( wp_is_post_revision( $post_id ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: skip revision' );
    }
    return;
  }
  if ( wp_is_post_autosave( $post_id ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: skip autosave' );
    }
    return;
  }

  $post = get_post( $post_id );
  if ( ! $post ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: no post' );
    }
    return;
  }
  if ( function_exists( 'fw_si_get_search_page_id' ) && (int) $post_id === fw_si_get_search_page_id() ) {
    return;
  }
  if ( get_post_meta( $post_id, '_fw_si_search_page', true ) === '1' ) {
    return;
  }
  if ( ! empty( $GLOBALS['fw_si_creating_search_page'] ) ) {
    return;
  }
  // Exclusion gates adds/updates only. Removals always go through: a non-public post's
  // permalink can resolve to "/" (?p=ID), which matches the default homepage exclusion.
  $is_removal = $is_removal || $post->post_status !== 'publish';
  $post_url   = $is_removal ? '' : get_permalink( $post_id );
  if ( is_string( $post_url ) && $post_url !== '' && fw_si_is_crawl_url_excluded( $post_url ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: skipped by URL exclusion post_id=' . $post_id . ' path=' . wp_parse_url( $post_url, PHP_URL_PATH ) );
    }
    return;
  }

  $queue = fw_si_get_crawl_queue();

  if ( in_array( (int) $post_id, $queue, true ) ) {
    if ( ! $prepend ) {
      if ( $commit_now ) {
        fw_si_mark_crawl_commit_now( $post_id );
      }
      if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
        fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: already in queue' );
      }
      return;
    }
    // For removal: move to front by removing existing then we'll unshift below.
    $queue = array_values( array_filter( $queue, function ( $id ) use ( $post_id ) {
      return (int) $id !== (int) $post_id;
    } ) );
  }

  // Already sent and waiting for confirmation: a background re-queue would only send it again.
  if ( ! $commit_now && ! $is_removal && ! fw_si_crawl_is_forced( $post_id ) && function_exists( 'fw_si_crawl_is_awaiting_same' )
    && fw_si_crawl_is_awaiting_same( $post_id, fw_si_build_post_content_fingerprint( $post_id, $post ), 'index' ) ) {
    return;
  }

  if ( ! $skip_content_gate ) {
    $decision = fw_si_get_crawl_enqueue_decision( $post_id, $post, 0 );
    if ( ! $decision['should_queue'] ) {
      if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
        fw_si_plugin_diagnostic_log( '[FW_SI] queue_post_for_crawl: unchanged skip post_id=' . $post_id . ' reason=' . $decision['reason'] );
      }
      return;
    }
  }

  // 8.4: Index URL cap — when at or over cap, do not enqueue *new* URLs.
  // Already-indexed posts must still be allowed through so content updates get re-crawled.
  if ( ! $is_removal && $post->post_status === 'publish' && function_exists( 'fw_si_get_url_cap' ) && function_exists( 'fw_si_get_indexed_url_count' ) ) {
    $url_cap = fw_si_get_url_cap();
    $indexed_count = fw_si_get_indexed_url_count();
    if ( $url_cap > 0 && $indexed_count >= $url_cap ) {
      $cap_meta = get_option( 'fw_si_index_meta', [] );
      $cap_meta = is_array( $cap_meta ) ? $cap_meta : [];
      $cap_entry = $cap_meta[ $post_id ] ?? null;
      $already_indexed = $cap_entry && is_array( $cap_entry ) && ( empty( $cap_entry['last_action'] ) || $cap_entry['last_action'] !== 'removed' );
      if ( ! $already_indexed ) {
        if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
          fw_si_plugin_diagnostic_log( '[FW_SI] Index at URL cap: indexed_count=' . $indexed_count . ' url_cap=' . $url_cap . ', not enqueueing NEW post ' . $post_id );
        }
        return;
      }
      if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
        fw_si_plugin_diagnostic_log( '[FW_SI] At URL cap but post ' . $post_id . ' already indexed — allowing re-crawl for content update' );
      }
    }
  }

  if ( $prepend ) {
    array_unshift( $queue, (int) $post_id );
  } else {
    $queue[] = (int) $post_id;
  }
  if ( $commit_now ) {
    fw_si_mark_crawl_commit_now( $post_id );
  }
  update_option( FW_SI_CRAWL_QUEUE_OPTION, $queue, false );
  // Force write directly to DB so admin read (next request) always sees it (bypasses any option cache/filters)
  global $wpdb;
  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ensure queue row visible immediately.
  $wpdb->replace(
    $wpdb->options,
    [
      'option_name'  => FW_SI_CRAWL_QUEUE_OPTION,
      'option_value' => maybe_serialize( $queue ),
      'autoload'     => 'no',
    ],
    [ '%s', '%s', '%s' ]
  );

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] Queued post for crawl: ' . $post_id . ' (queue size now ' . count( $queue ) . ')' );
  }

  fw_si_schedule_crawl_tick();
}

/* =========================================================
   TEST MODE SCHEDULER
========================================================= */

/**
 * Seconds until next crawl tick (F1.2a, F1.2e).
 * Fast mode: 5 sec. Normal: 1 min.
 */
function fw_si_get_crawl_tick_interval_seconds() {
  if ( get_option( 'fw_si_fast_crawl_mode', false ) ) {
    return 5;
  }
  return 60;
}

/**
 * Schedule a near-immediate tick (3s) for single-page publish/edit.
 * Gives the save request time to complete so the frontend fetch gets fresh content.
 * Replaces any pending tick with the faster one.
 */
function fw_si_schedule_fast_tick() {
  $next = wp_next_scheduled( 'fw_si_crawl_tick' );
  if ( $next && $next <= time() + 5 ) {
    return; // Already have a tick within 5s
  }
  if ( $next ) {
    wp_unschedule_event( $next, 'fw_si_crawl_tick' );
  }
  wp_schedule_single_event( time() + 3, 'fw_si_crawl_tick' );
}

function fw_si_schedule_crawl_tick() {

  if ( wp_next_scheduled( 'fw_si_crawl_tick' ) ) {
    return;
  }

  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }

  $interval = fw_si_get_crawl_tick_interval_seconds();
  wp_schedule_single_event( time() + $interval, 'fw_si_crawl_tick' );
}

/* =========================================================
   HOOKS
========================================================= */

/**
 * Queue posts on save (publish + update)
 */
add_action( 'transition_post_status', 'fw_si_handle_status_transition', 10, 3 );

/**
 * Fallback: queue published post on save_post (e.g. classic editor or when transition_post_status doesn't fire).
 * fw_si_queue_post_for_crawl dedupes, so safe to call from multiple hooks.
 */
add_action( 'save_post', 'fw_si_handle_save_post_queue', 20, 2 );

/**
 * Queue a product when it or one of its variations goes in or out of stock (orders, imports, quick edit).
 * A variation queues its parent, so search filters and Buy Now dropdowns drop sold-out sizes and colors.
 *
 * @param int    $product_id Product or variation ID.
 * @param string $status     New stock status.
 * @param mixed  $product    WC_Product.
 */
function fw_si_queue_product_on_stock_status( $product_id, $status = '', $product = null ) {
  $product_id = (int) $product_id;
  if ( is_object( $product ) && method_exists( $product, 'get_parent_id' ) && (int) $product->get_parent_id() > 0 ) {
    $product_id = (int) $product->get_parent_id();
  } elseif ( get_post_type( $product_id ) === 'product_variation' ) {
    $product_id = (int) wp_get_post_parent_id( $product_id );
  }
  if ( $product_id <= 0 || ! in_array( 'product', (array) fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] ), true ) ) {
    return;
  }
  // Price and stock are not part of the content fingerprint: mark this product to be sent even though its text is unchanged.
  fw_si_mark_crawl_force( $product_id );
  fw_si_queue_post_for_crawl( $product_id, true, false, false );
}
add_action( 'woocommerce_product_set_stock_status', 'fw_si_queue_product_on_stock_status', 20, 3 );
add_action( 'woocommerce_variation_set_stock_status', 'fw_si_queue_product_on_stock_status', 20, 3 );
// Variation edits in the product screen (price, attributes) save the variation, not the parent.
add_action( 'woocommerce_save_product_variation', 'fw_si_queue_product_on_stock_status', 20, 1 );

/**
 * Queue products when a scheduled sale starts or ends (Woo cron / Action Scheduler).
 *
 * Primary path: Woo's sale apply already calls $product->save(), and save_post force-queues
 * products. These hooks are a safety net when the batch list is known. Argument shape is
 * defended (int or list of IDs) so a Woo rename of local variables does not matter.
 *
 * @param int|int[] $product_ids Product ID or list from Woo sale hooks.
 */
function fw_si_queue_products_on_scheduled_sale( $product_ids ) {
  if ( ! is_array( $product_ids ) ) {
    $product_ids = [ $product_ids ];
  }
  foreach ( $product_ids as $product_id ) {
    fw_si_queue_product_on_stock_status( (int) $product_id );
  }
}
// Batch cron safety net (woocommerce_scheduled_sales → wc_scheduled_sales).
add_action( 'wc_after_products_starting_sales', 'fw_si_queue_products_on_scheduled_sale', 20 );
add_action( 'wc_after_products_ending_sales', 'fw_si_queue_products_on_scheduled_sale', 20 );
// Per-product Action Scheduler callbacks (WC 10.5+).
add_action( 'wc_product_start_scheduled_sale', 'fw_si_queue_product_on_stock_status', 20, 1 );
add_action( 'wc_product_end_scheduled_sale', 'fw_si_queue_product_on_stock_status', 20, 1 );

/**
 * Public shopper price changed in meta (sale apply also writes _price after save).
 * Watches the indexed field, not Woo function names. Dedupes with save_post / sale hooks.
 *
 * @param int    $meta_id    Meta row ID.
 * @param int    $object_id  Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Meta value.
 */
function fw_si_queue_product_on_price_meta( $meta_id, $object_id, $meta_key, $meta_value ) {
  if ( ! in_array( (string) $meta_key, [ '_price', '_sale_price', '_regular_price' ], true ) ) {
    return;
  }
  if ( get_post_type( (int) $object_id ) !== 'product' && get_post_type( (int) $object_id ) !== 'product_variation' ) {
    return;
  }
  fw_si_queue_product_on_stock_status( (int) $object_id );
}
add_action( 'updated_post_meta', 'fw_si_queue_product_on_price_meta', 20, 4 );
add_action( 'added_post_meta', 'fw_si_queue_product_on_price_meta', 20, 4 );

/**
 * Products to send once even when their content fingerprint matches (price, stock, or variation changed).
 *
 * @param int $post_id Product ID.
 */
function fw_si_mark_crawl_force( $post_id ) {
  $map = get_option( 'fw_si_crawl_force', [] );
  $map = is_array( $map ) ? $map : [];
  $map[ (int) $post_id ] = time();
  update_option( 'fw_si_crawl_force', $map, false );
}

function fw_si_crawl_is_forced( $post_id ): bool {
  $map = get_option( 'fw_si_crawl_force', [] );
  return is_array( $map ) && isset( $map[ (int) $post_id ] );
}

/**
 * Clear the force mark; returns whether it was set.
 *
 * @param int $post_id Product ID.
 */
function fw_si_consume_crawl_force( $post_id ): bool {
  $map = get_option( 'fw_si_crawl_force', [] );
  if ( ! is_array( $map ) || ! isset( $map[ (int) $post_id ] ) ) {
    return false;
  }
  unset( $map[ (int) $post_id ] );
  update_option( 'fw_si_crawl_force', $map, false );
  return true;
}

/**
 * Block editor saves via REST API; rest_after_insert_* fires after update.
 * Queue published post/page so we catch Gutenberg "Update" regardless of transition_post_status.
 */
add_action( 'rest_after_insert_post', 'fw_si_handle_rest_after_insert', 10, 3 );
add_action( 'rest_after_insert_page', 'fw_si_handle_rest_after_insert', 10, 3 );

/**
 * WP 5.6+: Fires after post (and terms/meta) saved — both classic and REST/block editor.
 * Catches any save path that might not fire save_post or rest_after_insert_*.
 */
add_action( 'wp_after_insert_post', 'fw_si_handle_after_insert_post', 10, 4 );

function fw_si_handle_after_insert_post( $post_id, $post, $update, $post_before ) {

  if ( ! $post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
    return;
  }

  if ( $post->post_status !== 'publish' ) {
    return;
  }

  $allowed = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! in_array( $post->post_type, $allowed, true ) ) {
    return;
  }

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] wp_after_insert_post: queueing post ' . $post_id );
  }
  fw_si_queue_post_for_crawl( $post_id, false, false, true );
}

function fw_si_handle_rest_after_insert( $post, $request, $creating ) {

  if ( ! $post ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert: no $post' );
    }
    return;
  }

  // Use post from DB in case REST $post doesn't reflect final saved state
  $post = get_post( $post->ID );
  if ( ! $post ) {
    return;
  }

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert id=' . $post->ID . ' type=' . $post->post_type . ' status=' . $post->post_status . ' creating=' . ( $creating ? '1' : '0' ) );
  }

  if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert: skip revision/autosave' );
    }
    return;
  }

  if ( $post->post_status !== 'publish' ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert: skip status=' . $post->post_status );
    }
    return;
  }

  $allowed = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! in_array( $post->post_type, $allowed, true ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert: type ' . $post->post_type . ' not in allowed ' . implode( ',', $allowed ) );
    }
    return;
  }

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] rest_after_insert: queueing post ' . $post->ID );
  }
  fw_si_queue_post_for_crawl( $post->ID, false, false, true );
}

function fw_si_handle_save_post_queue( $post_id, $post ) {

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] save_post called post_id=' . $post_id );
  }

  if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
    return;
  }

  // Prefer fresh post from DB (block editor / REST can pass stale or null $post)
  $post = $post && $post->ID === (int) $post_id ? $post : get_post( $post_id );
  if ( ! $post || $post->post_status !== 'publish' ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() && $post ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] save_post: skip status=' . $post->post_status );
    }
    return;
  }

  $allowed = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! in_array( $post->post_type, $allowed, true ) ) {
    if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
      fw_si_plugin_diagnostic_log( '[FW_SI] save_post: type ' . $post->post_type . ' not in allowed' );
    }
    return;
  }

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log( '[FW_SI] save_post: queueing post ' . $post_id );
  }
  // A product save may change only price, stock, or options, none of which are in the content fingerprint.
  if ( $post->post_type === 'product' ) {
    fw_si_mark_crawl_force( $post_id );
  }
  fw_si_queue_post_for_crawl( $post_id, false, false, true );
}

function fw_si_handle_status_transition( $new, $old, $post ) {

  // Revisions / autosaves are never indexed
  if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
    return;
  }

  // Only index configured post types
  $allowed = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! in_array( $post->post_type, $allowed, true ) ) {
    return;
  }

  // CASE 1: Became published — queue and schedule fast tick so content is fetched after save completes.
  if ( $old !== 'publish' && $new === 'publish' ) {
    fw_si_queue_post_for_crawl( $post->ID, true, false, true );
    fw_si_schedule_fast_tick();
    $GLOBALS['fw_si_inline_crawl_processed'][ $post->ID ] = true;
  }

  // CASE 2: Updated while published — queue and schedule fast tick.
  elseif ( $old === 'publish' && $new === 'publish' ) {
    fw_si_queue_post_for_crawl( $post->ID, false, false, true );
    fw_si_schedule_fast_tick();
    $GLOBALS['fw_si_inline_crawl_processed'][ $post->ID ] = true;
  }

  // CASE 3: Was published → now unpublished — queue at front and process immediately (removal doesn't need fresh content).
  elseif ( $old === 'publish' && $new !== 'publish' ) {
    fw_si_queue_post_for_crawl( $post->ID, true, true );
    if ( function_exists( 'fw_si_run_next_crawl_item' ) ) {
      fw_si_run_next_crawl_item();
    }
    $GLOBALS['fw_si_inline_crawl_processed'][ $post->ID ] = true;
  }

  // Everything else → NOOP
}

/**
 * Permanent delete of a still-published post (force delete skips the trash, so no status transition fires).
 * Queue the removal; the next tick runs after the post row is gone and removes it by ID.
 */
add_action( 'before_delete_post', 'fw_si_handle_before_delete_post', 10, 2 );

function fw_si_handle_before_delete_post( $post_id, $post = null ) {

  $post = $post instanceof WP_Post ? $post : get_post( $post_id );
  if ( ! $post || $post->post_status !== 'publish' ) {
    return;
  }
  if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
    return;
  }
  $allowed = fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] );
  if ( ! in_array( $post->post_type, $allowed, true ) ) {
    return;
  }

  fw_si_queue_post_for_crawl( $post->ID, true, true, false, true );
  fw_si_schedule_fast_tick();
  $GLOBALS['fw_si_inline_crawl_processed'][ $post->ID ] = true;
}

/**
 * Deterministic kick when crawl is re-enabled.
 */
add_action( 'update_option_fw_si_crawl_enabled', function ( $old, $new ) {

  if ( ! $old && $new ) {
    if ( function_exists( 'fw_si_seed_crawl_queue_from_sitemap' ) ) {
      fw_si_seed_crawl_queue_from_sitemap( false );
    }
    fw_si_schedule_crawl_tick();
  }

}, 10, 2 );

/* =========================================================
   AUTO-CRAWL TICK (INCREMENTAL)
========================================================= */

add_action( 'fw_si_crawl_tick', function () {

  if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
    return;
  }

  // Confirmations that are due run even when nothing is left to send.
  if ( function_exists( 'fw_si_process_crawl_confirmations' ) ) {
    fw_si_process_crawl_confirmations();
  }

  $queue = fw_si_get_crawl_queue();

  if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
    fw_si_plugin_diagnostic_log(
      '[FW_SI] Auto-crawl tick fired. Queue size: ' . count( $queue )
    );
  }

  if ( empty( $queue ) ) {
    if ( get_option( 'fw_si_crawl_enabled', true ) && function_exists( 'fw_si_seed_crawl_queue_from_sitemap' ) ) {
      fw_si_seed_crawl_queue_from_sitemap( false );
      $queue = fw_si_get_crawl_queue();
    }
    if ( empty( $queue ) ) {
      return;
    }
  }

  // Process exactly one item
  fw_si_run_next_crawl_item();

  // If items remain, schedule the next drain
  fw_si_reschedule_crawl_tick();
});

function fw_si_reschedule_crawl_tick() {

  if ( wp_next_scheduled( 'fw_si_crawl_tick' ) ) {
    return;
  }

  $interval = fw_si_get_crawl_tick_interval_seconds();
  wp_schedule_single_event( time() + $interval, 'fw_si_crawl_tick' );
}