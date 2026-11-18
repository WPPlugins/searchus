<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * API query cache: mapping (cache_key => query), trim to top 100, selective invalidation.
 * TTL expires at 3am server time (so pre-cache at 3am aligns with expiry). Set/delete in api-client.
 */

/**
 * TTL in seconds so the transient expires at 3:00 server time on the day that is 30 days from now.
 * Used when setting cache entries so expiry is always at 3am (avoids mid-day churn).
 *
 * @return int Seconds until 3am on (today + 30 days) in WP timezone; minimum 60.
 */
function fw_si_query_cache_ttl_seconds_until_3am() {
	if ( ! function_exists( 'wp_timezone' ) ) {
		return 30 * DAY_IN_SECONDS;
	}
	$tz = wp_timezone();
	$now = new DateTime( 'now', $tz );
	$expiry_date = (clone $now)->modify( '+30 days' );
	$expiry_3am = (clone $expiry_date)->setTime( 3, 0, 0 );
	$ttl = $expiry_3am->getTimestamp() - $now->getTimestamp();
	// Never 0 — 0 would skip set_transient and leave the Query Cache table empty after Pre-Cache.
	return $ttl > 60 ? $ttl : 60;
}

/**
 * Move a cached search's expiry to 3:00am 30 days from now without writing the result again.
 *
 * Database transients store the payload and the timeout separately. Only the timeout is updated.
 * An external object cache has no expiry-only API, so the same saved value is stored again with a new TTL.
 *
 * @param string $cache_key Transient name (fw_si_query_…), not the _transient_ option prefix.
 */
function fw_si_query_cache_extend_ttl( $cache_key ) {
	$cache_key = (string) $cache_key;
	if ( $cache_key === '' ) {
		return;
	}
	$ttl = fw_si_query_cache_ttl_seconds_until_3am();
	if ( wp_using_ext_object_cache() ) {
		$value = wp_cache_get( $cache_key, 'transient' );
		if ( false === $value ) {
			return;
		}
		wp_cache_set( $cache_key, $value, 'transient', $ttl );
		return;
	}
	update_option( '_transient_timeout_' . $cache_key, time() + $ttl, false );
}

if ( ! defined( 'FW_SI_OPTION_QUERY_CACHE_MAP' ) ) {
	define( 'FW_SI_OPTION_QUERY_CACHE_MAP', 'fw_si_query_cache_map' );
}

/** Max number of cached queries to keep (by query log count). */
if ( ! defined( 'FW_SI_QUERY_CACHE_MAX_ENTRIES' ) ) {
	define( 'FW_SI_QUERY_CACHE_MAX_ENTRIES', 100 );
}

/** Option: cache_key => list of document IDs in that cached result (for selective invalidation). */
if ( ! defined( 'FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS' ) ) {
	define( 'FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS', 'fw_si_query_cache_key_to_docs' );
}

/** Option: cache_key => time cleared, for cached searches cleared after an index change. */
if ( ! defined( 'FW_SI_OPTION_QUERY_CACHE_REFRESH' ) ) {
	define( 'FW_SI_OPTION_QUERY_CACHE_REFRESH', 'fw_si_query_cache_refresh' );
}

/**
 * Remember cached searches cleared after an index change. The next run of each tells the API it
 * replaces a cached result, so it is counted like a cached repeat and does not wake the database.
 *
 * @param array $cache_keys Transient keys that were cleared.
 */
function fw_si_query_cache_mark_refresh( array $cache_keys ) {
	if ( empty( $cache_keys ) ) {
		return;
	}
	$marks = get_option( FW_SI_OPTION_QUERY_CACHE_REFRESH, [] );
	$marks = is_array( $marks ) ? $marks : [];
	$now   = time();
	foreach ( $cache_keys as $key ) {
		$marks[ (string) $key ] = $now;
	}
	foreach ( $marks as $key => $at ) {
		if ( (int) $at < $now - DAY_IN_SECONDS ) {
			unset( $marks[ $key ] );
		}
	}
	if ( count( $marks ) > 500 ) {
		arsort( $marks );
		$marks = array_slice( $marks, 0, 500, true );
	}
	update_option( FW_SI_OPTION_QUERY_CACHE_REFRESH, $marks, false );
}

/**
 * True (once) when this search was cleared after an index change and is being run again.
 *
 * @param string $cache_key Transient key.
 * @return bool
 */
function fw_si_query_cache_take_refresh( $cache_key ) {
	$marks = get_option( FW_SI_OPTION_QUERY_CACHE_REFRESH, [] );
	if ( ! is_array( $marks ) || ! isset( $marks[ (string) $cache_key ] ) ) {
		return false;
	}
	$fresh = (int) $marks[ (string) $cache_key ] >= time() - DAY_IN_SECONDS;
	unset( $marks[ (string) $cache_key ] );
	update_option( FW_SI_OPTION_QUERY_CACHE_REFRESH, $marks, false );
	return $fresh;
}

/**
 * Extract document IDs from API payload for selective invalidation.
 * Prefer titles/urls (keyed by doc ID). Fallback: keys of 'all' when they look like doc IDs (not 0-indexed).
 *
 * @param array $payload Decoded API query response.
 * @return array List of document IDs as strings.
 */
function fw_si_query_cache_doc_ids_from_payload( array $payload ) {
	$ids = [];
	if ( ! empty( $payload['titles'] ) && is_array( $payload['titles'] ) ) {
		foreach ( array_keys( $payload['titles'] ) as $id ) {
			$ids[] = (string) $id;
		}
	}
	if ( ! empty( $payload['urls'] ) && is_array( $payload['urls'] ) ) {
		foreach ( array_keys( $payload['urls'] ) as $id ) {
			$ids[] = (string) $id;
		}
	}
	if ( empty( $ids ) && ! empty( $payload['content'] ) && is_array( $payload['content'] ) ) {
		foreach ( $payload['content'] as $id ) {
			$id_str = (string) $id;
			if ( $id_str !== '' && $id_str !== '0' ) {
				$ids[] = $id_str;
			}
		}
	}
	if ( empty( $ids ) && ! empty( $payload['all'] ) && is_array( $payload['all'] ) ) {
		foreach ( array_keys( $payload['all'] ) as $id ) {
			$id_str = (string) $id;
			if ( $id_str !== '' && $id_str !== '0' ) {
				$ids[] = $id_str;
			}
		}
	}
	return array_values( array_unique( $ids ) );
}

if ( ! defined( 'FW_SI_OPTION_QUERY_CACHE_DOC_MAP' ) ) {
	define( 'FW_SI_OPTION_QUERY_CACHE_DOC_MAP', 'fw_si_query_cache_doc_map' );
}

/**
 * Compress a cached search result or the key-to-docs map before it is written to the database.
 * Large results are mostly per-result metadata and shrink about 7x.
 * Every result is compressed, not only large ones: earlier plugin versions cannot read these and
 * fetch fresh results instead, so after a downgrade they never serve a result missing from their doc map.
 *
 * @param mixed $value Value to store.
 * @return mixed Compressed wrapper array, or the value unchanged.
 */
function fw_si_query_cache_pack( $value ) {
	if ( ! is_array( $value ) || ! function_exists( 'gzcompress' ) ) {
		return $value;
	}
	$json = wp_json_encode( $value );
	if ( ! is_string( $json ) ) {
		return $value;
	}
	$z = gzcompress( $json, 6 );
	return is_string( $z ) ? [ '_fw_gz' => bin2hex( $z ) ] : $value;
}

/**
 * Reverse fw_si_query_cache_pack(). Values stored before compression was added pass through unchanged.
 *
 * @param mixed $value Stored value.
 * @return mixed Original value, or false when a compressed value cannot be read.
 */
function fw_si_query_cache_unpack( $value ) {
	if ( ! is_array( $value ) || ! isset( $value['_fw_gz'] ) || count( $value ) !== 1 ) {
		return $value;
	}
	$hex = $value['_fw_gz'];
	if ( ! is_string( $hex ) || ! function_exists( 'gzuncompress' ) || strlen( $hex ) % 2 !== 0 || strspn( $hex, '0123456789abcdef' ) !== strlen( $hex ) ) {
		return false;
	}
	$z    = hex2bin( $hex );
	$json = is_string( $z ) ? gzuncompress( $z ) : false;
	$out  = is_string( $json ) ? json_decode( $json, true ) : null;
	return is_array( $out ) ? $out : false;
}

/**
 * Read a cached search result.
 *
 * @param string $cache_key Transient key.
 * @return mixed Cached payload, or false.
 */
function fw_si_query_cache_get( $cache_key ) {
	return fw_si_query_cache_unpack( get_transient( $cache_key ) );
}

/**
 * Write a cached search result.
 *
 * @param string $cache_key Transient key.
 * @param mixed  $value     Payload.
 * @param int    $ttl       Seconds.
 * @return bool
 */
function fw_si_query_cache_set( $cache_key, $value, $ttl ) {
	return set_transient( $cache_key, fw_si_query_cache_pack( $value ), (int) $ttl );
}

/**
 * Cache key => document IDs map used for selective invalidation.
 * Stored compressed under its own option. Entries written by earlier versions to the uncompressed
 * option are merged in until the next save removes it.
 *
 * @return array
 */
function fw_si_query_cache_key_to_docs() {
	$map    = fw_si_query_cache_unpack( get_option( FW_SI_OPTION_QUERY_CACHE_DOC_MAP, [] ) );
	$map    = is_array( $map ) ? $map : [];
	$legacy = get_option( FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS, [] );
	if ( is_array( $legacy ) && $legacy ) {
		$map = array_replace( $map, $legacy );
	}
	return $map;
}

/**
 * Save the cache key => document IDs map.
 *
 * @param array $map Map.
 */
function fw_si_query_cache_key_to_docs_save( array $map ) {
	update_option( FW_SI_OPTION_QUERY_CACHE_DOC_MAP, fw_si_query_cache_pack( $map ), false );
	if ( false !== get_option( FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS, false ) ) {
		delete_option( FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS );
	}
}

/**
 * Register which document IDs are in this cached result (for selective invalidation on edit/removal).
 *
 * @param string $cache_key Transient key.
 * @param array  $payload   Decoded API query response.
 */
function fw_si_query_cache_register_doc_ids( $cache_key, array $payload ) {
	if ( $cache_key === '' ) {
		return;
	}
	$doc_ids = fw_si_query_cache_doc_ids_from_payload( $payload );
	if ( empty( $doc_ids ) ) {
		return;
	}
	$map = fw_si_query_cache_key_to_docs();
	$map[ $cache_key ] = $doc_ids;
	fw_si_query_cache_key_to_docs_save( $map );
}

/**
 * Remove a cache key from the key-to-docs map (call when deleting a transient).
 *
 * @param string $cache_key Transient key.
 */
function fw_si_query_cache_unregister_key_from_docs( $cache_key ) {
	if ( $cache_key === '' ) {
		return;
	}
	$map = fw_si_query_cache_key_to_docs();
	if ( ! isset( $map[ $cache_key ] ) ) {
		return;
	}
	unset( $map[ $cache_key ] );
	fw_si_query_cache_key_to_docs_save( $map );
}

/**
 * Invalidate only cached queries that contain any of the given document IDs (e.g. after delta remove/update).
 *
 * @param array $doc_ids Document IDs to invalidate (strings, e.g. post IDs or "media:attachment:123").
 */
function fw_si_query_cache_invalidate_for_doc_ids( array $doc_ids ) {
	if ( empty( $doc_ids ) ) {
		return;
	}
	$doc_set = array_flip( array_map( 'strval', $doc_ids ) );
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	$key_to_docs = fw_si_query_cache_key_to_docs();
	$cleared = [];
	foreach ( $key_to_docs as $cache_key => $cached_doc_ids ) {
		if ( ! is_array( $cached_doc_ids ) ) {
			continue;
		}
		$has_match = false;
		foreach ( $cached_doc_ids as $id ) {
			if ( isset( $doc_set[ (string) $id ] ) ) {
				$has_match = true;
				break;
			}
		}
		if ( ! $has_match ) {
			continue;
		}
		delete_transient( $cache_key );
		if ( is_array( $map ) ) {
			unset( $map[ $cache_key ] );
		}
		unset( $key_to_docs[ $cache_key ] );
		$cleared[] = $cache_key;
	}
	if ( $cleared ) {
		if ( is_array( $map ) ) {
			update_option( FW_SI_OPTION_QUERY_CACHE_MAP, $map, false );
		}
		fw_si_query_cache_key_to_docs_save( $key_to_docs );
		fw_si_query_cache_mark_refresh( $cleared );
	}
}

/**
 * Build cache key for a query (must match core/api-client.php).
 *
 * @param string $query Search query.
 * @return string Transient key or empty if site_id unavailable.
 */
function fw_si_get_query_cache_key( $query ) {
	if ( ! function_exists( 'fw_si_get_site_id' ) || ! function_exists( 'fw_si_tier' ) ) {
		return '';
	}
	$site_id = fw_si_get_site_id();
	if ( $site_id === '' ) {
		return '';
	}
	$tier = fw_si_tier();
	$search_loc = function_exists( 'fw_si_get_effective_search_content_locale' )
		? fw_si_get_effective_search_content_locale()
		: 'en';
	return 'fw_si_query_' . md5( $site_id . "\0" . $query . "\0" . $tier . "\0" . $search_loc . "\0" );
}

/**
 * Register a cache key -> query in the mapping (call when setting a transient).
 *
 * @param string $cache_key Transient key.
 * @param string $query     Query string.
 */
function fw_si_query_cache_register( $cache_key, $query ) {
	if ( $cache_key === '' || $query === '' ) {
		return;
	}
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) ) {
		$map = [];
	}
	$map[ $cache_key ] = $query;
	update_option( FW_SI_OPTION_QUERY_CACHE_MAP, $map, false );
}

/**
 * Unregister a cache key from the mapping (call when deleting a transient).
 *
 * @param string $cache_key Transient key.
 */
function fw_si_query_cache_unregister( $cache_key ) {
	if ( $cache_key === '' ) {
		return;
	}
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) ) {
		return;
	}
	unset( $map[ $cache_key ] );
	update_option( FW_SI_OPTION_QUERY_CACHE_MAP, $map, false );
}

/**
 * Clear the cache key -> query mapping (e.g. when clearing all transients).
 */
function fw_si_query_cache_clear_map() {
	delete_option( FW_SI_OPTION_QUERY_CACHE_MAP );
}

/**
 * Clear the cache key -> doc_ids mapping (call when clearing all query transients).
 */
function fw_si_query_cache_clear_key_to_docs() {
	delete_option( FW_SI_OPTION_QUERY_CACHE_DOC_MAP );
	if ( defined( 'FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS' ) ) {
		delete_option( FW_SI_OPTION_QUERY_CACHE_KEY_TO_DOCS );
	}
}

/**
 * Trim cache to top N queries by log count. Delete transients and map entries for the rest.
 *
 * @param int $max Max entries to keep (default FW_SI_QUERY_CACHE_MAX_ENTRIES).
 */
function fw_si_query_cache_trim_to_top( $max = 0 ) {
	if ( $max <= 0 ) {
		$max = (int) ( defined( 'FW_SI_QUERY_CACHE_MAX_ENTRIES' ) ? FW_SI_QUERY_CACHE_MAX_ENTRIES : 100 );
	}
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) || count( $map ) <= $max ) {
		return;
	}
	if ( ! function_exists( 'fw_si_get_top_queries_for_precache' ) ) {
		return;
	}
	$keep_queries = fw_si_get_top_queries_for_precache( $max );
	$keep_keys = [];
	foreach ( $keep_queries as $q ) {
		$key = fw_si_get_query_cache_key( $q );
		if ( $key !== '' ) {
			$keep_keys[ $key ] = true;
		}
	}
	$key_to_docs = fw_si_query_cache_key_to_docs();
	$removed = 0;
	foreach ( array_keys( $map ) as $cache_key ) {
		if ( isset( $keep_keys[ $cache_key ] ) ) {
			continue;
		}
		delete_transient( $cache_key );
		unset( $map[ $cache_key ] );
		unset( $key_to_docs[ $cache_key ] );
		$removed++;
	}
	if ( $removed > 0 ) {
		update_option( FW_SI_OPTION_QUERY_CACHE_MAP, $map, false );
		fw_si_query_cache_key_to_docs_save( $key_to_docs );
	}
}

/**
 * Trim the cache in a cron run once it holds more than FW_SI_QUERY_CACHE_MAX_ENTRIES searches.
 * Trimming asks the service for its top tokens, which a visitor's search should not wait for.
 */
function fw_si_query_cache_schedule_trim() {
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) || count( $map ) <= (int) FW_SI_QUERY_CACHE_MAX_ENTRIES ) {
		return;
	}
	if ( ! wp_next_scheduled( 'fw_si_query_cache_trim' ) ) {
		wp_schedule_single_event( time(), 'fw_si_query_cache_trim' );
	}
}
add_action( 'fw_si_query_cache_trim', 'fw_si_query_cache_trim_to_top' );

/**
 * Get tokens for a query (tokenize; optionally expand with synonyms for overlap check).
 *
 * @param string   $query Query string.
 * @param array|null $index Optional. Keyword index (avoids get_option when caller already has it, e.g. in a loop).
 * @return array List of token strings.
 */
function fw_si_query_cache_tokens_for_query( $query, $index = null ) {
	$tokens = [];
	if ( function_exists( 'fw_si_tokenize' ) ) {
		$tokens = fw_si_tokenize( $query );
		$tokens = is_array( $tokens ) ? $tokens : [];
	}
	if ( function_exists( 'fw_si_resolve_query_tokens_for_intent_check' ) ) {
		$index = is_array( $index ) ? $index : [];
		$expanded = fw_si_resolve_query_tokens_for_intent_check( $tokens, $index, is_string( $query ) ? $query : '' );
		if ( is_array( $expanded ) ) {
			$tokens = array_values( array_unique( array_merge( $tokens, $expanded ) ) );
		}
	}
	return $tokens;
}

/**
 * Words a page was sent with (title, zones, excerpt, keywords, meta such as SKU, URL path), folded like search.
 *
 * @param array $items From fw_si_index_to_api_items().
 * @return array List of token strings.
 */
function fw_si_query_cache_tokens_for_items( array $items ) {
	if ( ! function_exists( 'fw_si_tokenize' ) ) {
		return [];
	}
	$texts = [];
	$add = function ( $value ) use ( &$add, &$texts ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				$add( $v );
			}
		} elseif ( is_string( $value ) && $value !== '' ) {
			$texts[] = $value;
		}
	};
	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$add( $item['title'] ?? '' );
		$add( $item['excerpt'] ?? '' );
		$add( $item['raw_zones'] ?? [] );
		if ( isset( $item['keywords'] ) && is_array( $item['keywords'] ) ) {
			foreach ( $item['keywords'] as $k => $v ) {
				$add( is_string( $k ) ? $k : $v );
			}
		}
		foreach ( (array) ( $item['meta'] ?? [] ) as $k => $v ) {
			// Image and icon URLs only add upload-path words that every page shares.
			if ( preg_match( '/image|favicon|poster|thumb|icon/i', (string) $k ) ) {
				continue;
			}
			if ( is_string( $v ) && preg_match( '#^https?://#i', $v ) ) {
				$v = (string) wp_parse_url( $v, PHP_URL_PATH );
			}
			$add( $v );
		}
	}
	if ( empty( $texts ) ) {
		return [];
	}
	return array_values( array_unique( array_map( 'strval', fw_si_tokenize( implode( ' ', $texts ) ) ) ) );
}

function fw_si_query_cache_page_tokens_key( $post_id ) {
	return 'fw_si_crawl_tokens_' . (int) $post_id;
}

/**
 * Keep a sent page's words until the API confirms it (the confirm step has no items to rebuild from).
 */
function fw_si_query_cache_remember_page_tokens( $post_id, array $tokens ) {
	if ( (int) $post_id <= 0 || empty( $tokens ) ) {
		return;
	}
	set_transient( fw_si_query_cache_page_tokens_key( $post_id ), array_values( $tokens ), 30 * DAY_IN_SECONDS );
}

/**
 * Words of a sent page: those kept at send time, else title, excerpt, slug, content and SKU from the post.
 *
 * @param int $post_id Post ID.
 * @return array List of token strings.
 */
function fw_si_query_cache_tokens_for_post( $post_id ) {
	$post_id = (int) $post_id;
	$stored = get_transient( fw_si_query_cache_page_tokens_key( $post_id ) );
	if ( is_array( $stored ) && ! empty( $stored ) ) {
		return $stored;
	}
	$post = get_post( $post_id );
	if ( ! $post ) {
		return [];
	}
	return fw_si_query_cache_tokens_for_items( [ [
		'title'     => (string) $post->post_title,
		'excerpt'   => (string) $post->post_excerpt,
		'raw_zones' => [ str_replace( '-', ' ', (string) $post->post_name ), wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ],
		'meta'      => [ 'sku' => (string) get_post_meta( $post_id, '_sku', true ) ],
	] ] );
}

/**
 * Clear cached searches a new, returning or changed page can now appear in.
 * A search matches when any of its words (stop words skipped, synonyms expanded) is one of the page's words.
 * Searches cached while the page was missing have no doc ID to find them by.
 * Runs from cron/admin only. Above the cap every cached search is cleared instead.
 *
 * @param array $page_tokens From fw_si_query_cache_tokens_for_items() or fw_si_query_cache_tokens_for_post().
 * @return int Cached searches cleared.
 */
function fw_si_query_cache_invalidate_for_page_tokens( array $page_tokens ) {
	if ( empty( $page_tokens ) || ! function_exists( 'fw_si_tokenize' ) ) {
		return 0;
	}
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) || empty( $map ) ) {
		return 0;
	}
	$max = (int) apply_filters( 'fw_si_query_cache_page_match_max', 2000 );
	if ( $max > 0 && count( $map ) > $max && function_exists( 'fw_si_clear_api_query_cache' ) ) {
		if ( function_exists( 'fw_si_plugin_diagnostic_log' ) ) {
			fw_si_plugin_diagnostic_log( '[FW_SI] Query cache: ' . count( $map ) . ' cached searches is over ' . $max . ', cleared all after a page was indexed.' );
		}
		fw_si_clear_api_query_cache();
		return count( $map );
	}
	$page_set  = array_flip( array_map( 'strval', $page_tokens ) );
	$stop      = function_exists( 'fw_si_live_stop_words' ) ? array_flip( fw_si_live_stop_words() ) : [];
	$expansion = function_exists( 'fw_si_build_synonym_expansion_map' ) ? fw_si_build_synonym_expansion_map() : [];
	$key_to_docs = fw_si_query_cache_key_to_docs();
	$cleared = 0;
	$cleared_keys = [];
	foreach ( $map as $cache_key => $query ) {
		$match = false;
		foreach ( fw_si_tokenize( (string) $query ) as $t ) {
			$t = (string) $t;
			if ( isset( $stop[ $t ] ) ) {
				continue;
			}
			$forms = isset( $expansion[ $t ] ) && is_array( $expansion[ $t ] ) ? $expansion[ $t ] : [];
			$forms[] = $t;
			foreach ( $forms as $f ) {
				if ( isset( $page_set[ (string) $f ] ) ) {
					$match = true;
					break 2;
				}
			}
		}
		if ( ! $match ) {
			continue;
		}
		delete_transient( $cache_key );
		unset( $map[ $cache_key ], $key_to_docs[ $cache_key ] );
		$cleared++;
		$cleared_keys[] = $cache_key;
	}
	if ( $cleared > 0 ) {
		update_option( FW_SI_OPTION_QUERY_CACHE_MAP, $map, false );
		fw_si_query_cache_key_to_docs_save( $key_to_docs );
		fw_si_query_cache_mark_refresh( $cleared_keys );
	}
	return $cleared;
}

/**
 * The API confirmed a sent page: clear the cached searches it matches, then drop its kept words.
 *
 * @return int Cached searches cleared.
 */
function fw_si_query_cache_invalidate_for_post( $post_id ) {
	$cleared = fw_si_query_cache_invalidate_for_page_tokens( fw_si_query_cache_tokens_for_post( $post_id ) );
	delete_transient( fw_si_query_cache_page_tokens_key( $post_id ) );
	return $cleared;
}

/**
 * Get all tokens mentioned in the synonym config (for selective invalidation on synonym save).
 *
 * @return array List of token strings (from phrases and canonicals, tokenized).
 */
function fw_si_query_cache_tokens_from_synonyms() {
	$tokens = [];
	if ( ! function_exists( 'fw_si_get_synonym_map' ) || ! function_exists( 'fw_si_tokenize' ) ) {
		return $tokens;
	}
	$map = fw_si_get_synonym_map();
	if ( ! is_array( $map ) ) {
		return $tokens;
	}
	foreach ( $map as $canonical => $phrases ) {
		$tokens[] = $canonical;
		foreach ( (array) $phrases as $phrase ) {
			$phrase_tokens = fw_si_tokenize( $phrase );
			if ( is_array( $phrase_tokens ) ) {
				$tokens = array_merge( $tokens, $phrase_tokens );
			}
		}
	}
	return array_values( array_unique( array_filter( $tokens ) ) );
}

/**
 * Find cached queries whose tokens overlap the given set. Returns list of query strings.
 *
 * @param array $tokens Set of tokens (e.g. from a post or synonym config).
 * @return array Query strings that should be invalidated.
 */
function fw_si_query_cache_queries_overlapping_tokens( array $tokens ) {
	if ( empty( $tokens ) ) {
		return [];
	}
	$token_set = array_flip( array_map( 'strtolower', $tokens ) );
	$map = get_option( FW_SI_OPTION_QUERY_CACHE_MAP, [] );
	if ( ! is_array( $map ) || empty( $map ) ) {
		return [];
	}
	// Index is on API; no stored index for token resolution.
	$index = [];
	$to_invalidate = [];
	foreach ( $map as $cache_key => $query ) {
		$query_tokens = fw_si_query_cache_tokens_for_query( $query, $index );
		foreach ( $query_tokens as $t ) {
			if ( isset( $token_set[ strtolower( $t ) ] ) ) {
				$to_invalidate[] = $query;
				break;
			}
		}
	}
	return array_values( array_unique( $to_invalidate ) );
}

/**
 * Invalidate and refresh cache entries for queries that overlap the given tokens.
 * Deletes their transients, removes from map, then calls API for each to repopulate.
 *
 * @param array $tokens Tokens that define "related" (e.g. post's tokens or synonym config tokens).
 */
function fw_si_query_cache_invalidate_and_refresh_for_tokens( array $tokens ) {
	$queries = fw_si_query_cache_queries_overlapping_tokens( $tokens );
	if ( empty( $queries ) ) {
		return;
	}
	if ( ! function_exists( 'fw_si_query_api' ) ) {
		return;
	}
	foreach ( $queries as $query ) {
		$key = fw_si_get_query_cache_key( $query );
		if ( $key === '' ) {
			continue;
		}
		delete_transient( $key );
		fw_si_query_cache_unregister( $key );
		fw_si_query_api( $query, [ 'skip_log' => true ] );
	}
}

/**
 * On synonym save: selectively invalidate and refresh cache for queries overlapping synonym tokens.
 */
function fw_si_query_cache_refresh_after_synonyms_save() {
	$tokens = fw_si_query_cache_tokens_from_synonyms();
	if ( ! empty( $tokens ) ) {
		fw_si_query_cache_invalidate_and_refresh_for_tokens( $tokens );
	}
}
add_action( 'update_option_fw_si_intent_synonyms_raw', 'fw_si_query_cache_refresh_after_synonyms_save', 20, 0 );
add_action( 'add_option_fw_si_intent_synonyms_raw', 'fw_si_query_cache_refresh_after_synonyms_save', 20, 0 );
