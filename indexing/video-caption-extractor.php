<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Extract caption/subtitle text for video attachments for indexing.
 * Prefers closed captions (kind="captions") over subtitles (kind="subtitles") when both exist.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Maximum characters of caption text to use for indexing.
 */
define( 'FW_SI_VIDEO_CAPTION_MAX_CHARS', 100000 );

/** Max number of candidate pages to fetch when discovering video+track in theme/template (home + pages). */
define( 'FW_SI_VIDEO_CAPTION_FETCH_PAGE_LIMIT', 6 );

/** Max number of videos per reindex that may trigger the "fetch 6 pages" HTTP fallback (avoids N videos × 6 requests). */
define( 'FW_SI_VIDEO_CAPTION_HTTP_FALLBACK_CAP', 3 );

/**
 * Max distinct parent-page HTTP fetches during media extraction to populate the video+track map
 * when local post HTML had no <video> (one fetch per unique parent URL, deduped).
 */
define( 'FW_SI_CC_PARENT_PAGE_FETCH_CAP', 30 );

/**
 * Optional wp-config.php constant: when set to a post/page ID and WP_DEBUG is true, each reindex content
 * pass for that post logs one JSON line `[FW_SI_CC_STORE]` describing how video markup is stored
 * (literal HTML vs WPBakery `[vc_raw_html]` / base64). Example:
 * `define( 'FW_SI_CC_STORED_CONTENT_DEBUG_POST_ID', 14732 );`
 */

/**
 * Structured pipeline log for closed-caption indexing (only when WP_DEBUG).
 *
 * @param string $event Short snake_case event name.
 * @param array  $ctx   Scalar-friendly context.
 */
function fw_si_cc_pipeline_log( string $event, array $ctx = [] ): void {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}
	$ctx['event'] = $event;
	fw_si_plugin_diagnostic_log( '[FW_SI_CC_PIPE] ' . wp_json_encode( $ctx ) );
}

/**
 * Whether cheap-path CC diagnostic logging runs (same gate as other FW_SI debug: WP_DEBUG).
 * Emits [FW_SI_CC_CHEAP] JSON lines during reindex when true.
 */
function fw_si_cc_cheap_debug_enabled(): bool {
	return defined( 'WP_DEBUG' ) && WP_DEBUG;
}

/**
 * In-request registry: video path_key => rows seen during stored-content scan (for media-pass comparison logging).
 *
 * @return array{paths: array<string, array<int, array<string, mixed>>>, seq: int}
 */
function &fw_si_cc_cheap_path_registry(): array {
	static $state = [
		'paths' => [],
		'seq'   => 0,
	];
	return $state;
}

/**
 * Reset cheap debug registry (call at start of full reindex and from cache bust).
 */
function fw_si_cc_cheap_path_registry_reset(): void {
	$r       = &fw_si_cc_cheap_path_registry();
	$r['paths'] = [];
	$r['seq']   = 0;
}

/**
 * Path identity for URL matching: strip query/fragment, take URL path from authority through filename, rawurldecode.
 * Relative URLs resolve against $resolve_base (e.g. trailingslashit( home_url() ) ).
 *
 * @param string $url          Video or track src from HTML or wp_get_attachment_url().
 * @param string $resolve_base Base for relative src (permalink or home).
 * @return string Leading slash path or ''.
 */
function fw_si_cc_url_to_path_key( string $url, string $resolve_base = '' ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	$cut = strcspn( $url, '?#' );
	if ( $cut < strlen( $url ) ) {
		$url = substr( $url, 0, $cut );
	}
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	// Path-only (single leading slash, not protocol-relative).
	if ( isset( $url[0] ) && $url[0] === '/' && strncmp( $url, '//', 2 ) !== 0 ) {
		$path = rawurldecode( $url );
		return $path;
	}
	// Protocol-relative.
	if ( strncmp( $url, '//', 2 ) === 0 ) {
		$p = wp_parse_url( 'https:' . $url );
		if ( is_array( $p ) && ! empty( $p['path'] ) ) {
			return rawurldecode( (string) $p['path'] );
		}
		return '';
	}
	// Absolute http(s).
	if ( preg_match( '#^https?://#i', $url ) ) {
		$p = wp_parse_url( $url );
		if ( is_array( $p ) && ! empty( $p['path'] ) ) {
			return rawurldecode( (string) $p['path'] );
		}
		return '';
	}
	if ( $resolve_base !== '' ) {
		$joined = rtrim( $resolve_base, '/' ) . '/' . ltrim( $url, '/' );

		return fw_si_cc_url_to_path_key( $joined, '' );
	}
	return '';
}

/**
 * Register a cheap-scan row under each video path key (for later media URL comparison).
 *
 * @param string[] $video_path_keys Distinct path keys for this block.
 * @param array    $row             Scalar-friendly metadata.
 */
function fw_si_cc_cheap_path_registry_add( array $video_path_keys, array $row ): void {
	$r = &fw_si_cc_cheap_path_registry();
	foreach ( $video_path_keys as $pk ) {
		$pk = (string) $pk;
		if ( $pk === '' ) {
			continue;
		}
		if ( ! isset( $r['paths'][ $pk ] ) ) {
			$r['paths'][ $pk ] = [];
		}
		$r['paths'][ $pk ][] = $row;
	}
}

/**
 * Log one stored-content video+track block (cheap pass).
 *
 * @param string[] $resolve_bases Base URLs for relative src (e.g. home + permalink); path keys are unioned, one log line per block.
 * @return int Number of blocks logged.
 */
function fw_si_cc_cheap_scan_html_chunk( int $post_id, string $html, string $source, array $resolve_bases ): int {
	if ( ! fw_si_cc_cheap_debug_enabled() || $html === '' ) {
		return 0;
	}
	if ( empty( $resolve_bases ) ) {
		$resolve_bases = [ trailingslashit( home_url( '/' ) ) ];
	}
	if ( stripos( $html, '<video' ) === false || stripos( $html, '<track' ) === false ) {
		return 0;
	}
	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		return 0;
	}
	$logged = 0;
	$r      = &fw_si_cc_cheap_path_registry();
	foreach ( $videos[0] as $block ) {
		if ( ! preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			continue;
		}
		$video_urls = [];
		if ( preg_match( '#\bsrc=[\'"]([^\'"]+)[\'"]#i', $block, $m ) ) {
			$video_urls[] = $m[1];
		}
		if ( preg_match_all( '#<source[^>]+src=[\'"]([^\'"]+)[\'"]#i', $block, $sm ) ) {
			foreach ( $sm[1] as $su ) {
				$video_urls[] = $su;
			}
		}
		if ( empty( $video_urls ) ) {
			continue;
		}
		$tracks = [];
		foreach ( $track_tags[0] as $tag ) {
			$attrs = fw_si_parse_track_tag_attrs( $tag );
			if ( $attrs !== null ) {
				$tracks[] = $attrs;
			}
		}
		if ( empty( $tracks ) ) {
			continue;
		}
		$tracks_norm = fw_si_normalize_track_urls( $tracks );
		$video_path_keys = [];
		foreach ( $video_urls as $vraw ) {
			foreach ( $resolve_bases as $rb ) {
				$rb = (string) $rb;
				if ( $rb === '' ) {
					continue;
				}
				$pk = fw_si_cc_url_to_path_key( (string) $vraw, $rb );
				if ( $pk !== '' ) {
					$video_path_keys[] = $pk;
				}
			}
		}
		$video_path_keys = array_values( array_unique( $video_path_keys ) );
		$track_rows      = [];
		foreach ( $tracks as $ti => $t0 ) {
			$t1       = isset( $tracks_norm[ $ti ] ) ? $tracks_norm[ $ti ] : $t0;
			$t_src    = isset( $t1['url'] ) ? (string) $t1['url'] : '';
			$track_rows[] = [
				'src_raw'  => isset( $t0['url'] ) ? (string) $t0['url'] : '',
				'src_abs'  => $t_src,
				'path_key' => fw_si_cc_url_to_path_key( $t_src, '' ),
				'kind'     => isset( $t1['kind'] ) ? (string) $t1['kind'] : '',
				'srclang'  => isset( $t1['srclang'] ) ? (string) $t1['srclang'] : '',
				'label'    => isset( $t1['label'] ) ? (string) $t1['label'] : '',
			];
		}
		++$r['seq'];
		$block_seq = (int) $r['seq'];
		$row       = [
			'block_seq' => $block_seq,
			'post_id'   => $post_id,
			'source'    => $source,
			'video_src_raw' => array_values( $video_urls ),
			'video_path_keys' => $video_path_keys,
			'tracks'    => $track_rows,
		];
		fw_si_plugin_diagnostic_log( '[FW_SI_CC_CHEAP] ' . wp_json_encode( array_merge( [ 'phase' => 'stored_scan' ], $row ) ) );
		fw_si_cc_cheap_path_registry_add( $video_path_keys, $row );
		++$logged;
	}
	return $logged;
}

/**
 * Short safe snippet for debug logs (strip controls, trim length).
 */
function fw_si_cc_debug_snippet( string $s, int $max_len = 200 ): string {
	$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s );
	if ( strlen( $s ) > $max_len ) {
		$s = substr( $s, 0, $max_len ) . '…';
	}
	return $s;
}

/**
 * Sample video-related src URLs from markup (debug only).
 *
 * @return array{video_src_attr: string[], source_src: string[], track_src: string[]}
 */
function fw_si_cc_debug_sample_media_urls( string $html ): array {
	$out = [
		'video_src_attr' => [],
		'source_src'     => [],
		'track_src'      => [],
	];
	if ( $html === '' ) {
		return $out;
	}
	if ( preg_match_all( '#<video[^>]+src\s*=\s*["\']([^"\']+)#i', $html, $mv ) ) {
		$out['video_src_attr'] = array_values( array_slice( array_map( 'strval', $mv[1] ), 0, 4 ) );
	}
	if ( preg_match_all( '#<source[^>]+src\s*=\s*["\']([^"\']+)#i', $html, $ms ) ) {
		$out['source_src'] = array_values( array_slice( array_map( 'strval', $ms[1] ), 0, 6 ) );
	}
	if ( preg_match_all( '#<track[^>]+src\s*=\s*["\']([^"\']+)#i', $html, $mt ) ) {
		$out['track_src'] = array_values( array_slice( array_map( 'strval', $mt[1] ), 0, 6 ) );
	}
	return $out;
}

/**
 * Undo percent-encoding layers often wrapped inside WPBakery base64 blobs (%3Cvideo → <video).
 * Cheap: small string scans + rawurldecode; negligible vs HTTP fallbacks (microseconds per KB).
 *
 * @return array{markup: string, percent_decode_used: bool, percent_decode_passes: int}
 */
function fw_si_cc_expand_percent_encoded_markup_core( string $s ): array {
	$cur     = $s;
	$changed = false;
	$passes  = 0;
	$looks_pct = static function ( string $x ): bool {
		return strpos( $x, '%' ) !== false && (bool) preg_match( '/%[0-9A-Fa-f]{2}/', $x );
	};
	while ( $passes < 4 && $looks_pct( $cur ) && stripos( $cur, '<video' ) === false && stripos( $cur, '<track' ) === false ) {
		$next = rawurldecode( $cur );
		if ( $next === $cur ) {
			break;
		}
		$cur     = $next;
		$changed = true;
		++$passes;
	}
	if ( $looks_pct( $cur ) && ( stripos( $cur, '<video' ) !== false || stripos( $cur, '<track' ) !== false ) ) {
		$next = rawurldecode( $cur );
		if ( $next !== $cur ) {
			$cur     = $next;
			$changed = true;
		}
	}
	if ( stripos( $cur, '<video' ) === false && stripos( $cur, '<track' ) === false && strpos( $cur, '%' ) !== false ) {
		$next = urldecode( $cur );
		if ( $next !== $cur ) {
			$cur     = $next;
			$changed = true;
		}
	}
	return [
		'markup'                => $cur,
		'percent_decode_used'   => $changed,
		'percent_decode_passes' => $passes,
	];
}

/**
 * WPBakery often stores base64(inner) where inner is still percent-encoded HTML (%3Cvideo …).
 * Debug JSON omits full `markup` to keep logs small; use {@see fw_si_cc_expand_percent_encoded_markup_core()} for the string.
 *
 * @return array<string, mixed>
 */
function fw_si_cc_debug_expand_percent_encoded_markup( string $s ): array {
	$core = fw_si_cc_expand_percent_encoded_markup_core( $s );
	$cur  = $core['markup'];
	unset( $core['markup'] );
	$samples = fw_si_cc_debug_sample_media_urls( $cur );
	return array_merge(
		$core,
		[
			'final_len'          => strlen( $cur ),
			'final_has_lt_video' => stripos( $cur, '<video' ) !== false,
			'final_has_lt_track' => stripos( $cur, '<track' ) !== false,
			'final_snippet'      => fw_si_cc_debug_snippet( $cur, 360 ),
			'media_src_samples'  => $samples,
		]
	);
}

/**
 * Decode one WPBakery [vc_raw_html] inner payload to expanded HTML (base64 + percent layers).
 */
function fw_si_cc_wpbakery_vc_raw_inner_to_markup( string $inner ): string {
	if ( stripos( $inner, '<video' ) !== false || stripos( $inner, '<track' ) !== false ) {
		return fw_si_cc_expand_percent_encoded_markup_core( $inner )['markup'];
	}
	$candidates = array_filter(
		array_unique(
			[
				$inner,
				preg_replace( '/\s+/', '', $inner ),
			]
		)
	);
	foreach ( $candidates as $try ) {
		if ( ! is_string( $try ) || strlen( $try ) < 16 ) {
			continue;
		}
		$decoded = base64_decode( $try, true );
		if ( $decoded === false || $decoded === '' ) {
			continue;
		}
		if ( stripos( $decoded, '<' ) === false && strlen( $decoded ) < 40 ) {
			continue;
		}
		return fw_si_cc_expand_percent_encoded_markup_core( $decoded )['markup'];
	}
	return '';
}

/**
 * Expanded HTML fragments from WPBakery Raw HTML shortcodes (for stored post_content).
 *
 * @return string[]
 */
function fw_si_cc_wpbakery_vc_raw_html_markup_chunks( string $post_content ): array {
	$chunks = [];
	if ( strpos( $post_content, '[vc_raw_html' ) === false ) {
		return $chunks;
	}
	if ( ! preg_match_all( '/\[vc_raw_html[^\]]*\]\s*(.*?)\s*\[\/vc_raw_html\]/is', $post_content, $matches, PREG_SET_ORDER ) ) {
		return $chunks;
	}
	foreach ( $matches as $m ) {
		$inner = isset( $m[1] ) ? (string) $m[1] : '';
		$html  = fw_si_cc_wpbakery_vc_raw_inner_to_markup( $inner );
		if ( $html !== '' ) {
			$chunks[] = $html;
		}
	}
	return $chunks;
}

/**
 * During reindex content/product pass: fill in-request video→track map from stored/rendered HTML (no HTTP).
 * - apply_filters( 'the_content' ) output when it contains real <video> (many builders).
 * - Literal post_content / Elementor JSON when tags are stored raw.
 * - WPBakery [vc_raw_html]: base64 + percent-decode (admin reindex often does not run frontend shortcodes).
 */
function fw_si_cc_collect_video_tracks_for_indexed_post( int $post_id, WP_Post $post, ?string $rendered_content ): void {
	if ( $post_id <= 0 || ! function_exists( 'fw_si_collect_video_track_associations' ) ) {
		return;
	}
	$rc = ( $rendered_content !== null && $rendered_content !== '' ) ? $rendered_content : '';
	if ( $rc !== '' && stripos( $rc, '<video' ) !== false ) {
		fw_si_collect_video_track_associations( $rc, $post_id, true );
	}
	$raw = is_string( $post->post_content ) ? $post->post_content : '';
	if ( $raw !== '' && stripos( $raw, '<video' ) !== false ) {
		fw_si_collect_video_track_associations( $raw, $post_id, true );
	}
	$el = get_post_meta( $post_id, '_elementor_data', true );
	if ( is_string( $el ) && $el !== '' && stripos( $el, '<video' ) !== false ) {
		fw_si_collect_video_track_associations( $el, $post_id, true );
	}
	if ( $raw !== '' && strpos( $raw, '[vc_raw_html' ) !== false ) {
		foreach ( fw_si_cc_wpbakery_vc_raw_html_markup_chunks( $raw ) as $chunk ) {
			if ( stripos( $chunk, '<video' ) !== false ) {
				fw_si_collect_video_track_associations( $chunk, $post_id, true );
			}
		}
	}
}

/**
 * @return array<string, int>
 */
function fw_si_cc_count_vc_shortcode_tags( string $content ): array {
	if ( $content === '' || strpos( $content, '[vc_' ) === false ) {
		return [];
	}
	if ( ! preg_match_all( '/\[vc_([a-zA-Z0-9_]+)/', $content, $m ) ) {
		return [];
	}
	$counts = array_count_values( $m[1] );
	arsort( $counts, SORT_NUMERIC );
	return array_slice( $counts, 0, 25, true );
}

/**
 * Inspect inner payload of a WPBakery vc_raw_html shortcode (literal HTML vs base64-wrapped).
 *
 * @return array<string, mixed>
 */
function fw_si_cc_try_decode_wpbakery_inner( string $inner ): array {
	$result = [
		'raw_len'              => strlen( $inner ),
		'encoding_detected'    => 'unknown',
		'decoded_len'          => 0,
		'decoded_ok'           => false,
		'raw_has_lt_video'     => stripos( $inner, '<video' ) !== false,
		'raw_has_lt_track'     => stripos( $inner, '<track' ) !== false,
		'decoded_has_lt_video' => false,
		'decoded_has_lt_track' => false,
	];
	if ( $result['raw_has_lt_video'] || $result['raw_has_lt_track'] ) {
		$result['encoding_detected'] = 'literal_markup_in_shortcode';
		$result['inner_snippet']    = fw_si_cc_debug_snippet( $inner, 220 );
		$expanded                  = fw_si_cc_debug_expand_percent_encoded_markup( $inner );
		return array_merge( $result, $expanded );
	}
	$candidates = array_filter(
		array_unique(
			[
				$inner,
				preg_replace( '/\s+/', '', $inner ),
			]
		)
	);
	foreach ( $candidates as $try ) {
		if ( ! is_string( $try ) || strlen( $try ) < 16 ) {
			continue;
		}
		$decoded = base64_decode( $try, true );
		if ( $decoded === false || $decoded === '' ) {
			continue;
		}
		if ( stripos( $decoded, '<' ) === false && strlen( $decoded ) < 40 ) {
			continue;
		}
		$result['decoded_ok']           = true;
		$result['decoded_len']          = strlen( $decoded );
		$result['encoding_detected']    = 'base64';
		$result['decoded_has_lt_video'] = stripos( $decoded, '<video' ) !== false;
		$result['decoded_has_lt_track'] = stripos( $decoded, '<track' ) !== false;
		$result['decoded_snippet']      = fw_si_cc_debug_snippet( $decoded, 260 );
		$result['after_base64_looks_percent_encoded'] = strpos( $decoded, '%' ) !== false
			&& (bool) preg_match( '/%[0-9A-Fa-f]{2}/', $decoded );
		$expanded = fw_si_cc_debug_expand_percent_encoded_markup( $decoded );
		return array_merge( $result, $expanded );
	}
	$result['encoding_detected'] = 'non_base64_or_failed_decode';
	$result['inner_snippet']     = fw_si_cc_debug_snippet( $inner, 220 );
	return $result;
}

/**
 * @return array<int, array<string, mixed>>
 */
function fw_si_cc_extract_vc_raw_html_debug( string $content ): array {
	$out = [];
	if ( ! preg_match_all( '/\[vc_raw_html[^\]]*\]\s*(.*?)\s*\[\/vc_raw_html\]/is', $content, $matches, PREG_SET_ORDER ) ) {
		return $out;
	}
	$idx = 0;
	foreach ( $matches as $m ) {
		++$idx;
		$inner = isset( $m[1] ) ? (string) $m[1] : '';
		$row   = fw_si_cc_try_decode_wpbakery_inner( $inner );
		$row['block_index'] = $idx;
		$out[]              = $row;
	}
	return $out;
}

/**
 * One structured log line for a single post: what is actually stored in DB (for WPBakery / shortcode analysis).
 *
 * Enable: WP_DEBUG + define( 'FW_SI_CC_STORED_CONTENT_DEBUG_POST_ID', {id} ); in wp-config.php
 */
function fw_si_cc_maybe_log_stored_content_debug( WP_Post $post ): void {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}
	if ( ! defined( 'FW_SI_CC_STORED_CONTENT_DEBUG_POST_ID' ) ) {
		return;
	}
	$want = (int) FW_SI_CC_STORED_CONTENT_DEBUG_POST_ID;
	if ( $want <= 0 || (int) $post->ID !== $want ) {
		return;
	}
	$content = is_string( $post->post_content ) ? $post->post_content : '';
	$vc_blocks = fw_si_cc_extract_vc_raw_html_debug( $content );
	$vc_sum    = [
		'blocks_total'      => count( $vc_blocks ),
		'with_final_video'  => 0,
		'with_final_track'  => 0,
		'with_media_src'    => 0,
	];
	foreach ( $vc_blocks as $b ) {
		if ( ! empty( $b['final_has_lt_video'] ) ) {
			++$vc_sum['with_final_video'];
		}
		if ( ! empty( $b['final_has_lt_track'] ) ) {
			++$vc_sum['with_final_track'];
		}
		$samples = isset( $b['media_src_samples'] ) && is_array( $b['media_src_samples'] ) ? $b['media_src_samples'] : [];
		$has_src = ! empty( $samples['source_src'] ) || ! empty( $samples['track_src'] ) || ! empty( $samples['video_src_attr'] );
		if ( $has_src ) {
			++$vc_sum['with_media_src'];
		}
	}
	$payload = [
		'phase'          => 'stored_content_debug',
		'post_id'        => (int) $post->ID,
		'post_type'      => $post->post_type,
		'title'          => wp_specialchars_decode( (string) $post->post_title, ENT_QUOTES ),
		'post_content'   => [
			'len'                 => strlen( $content ),
			'has_substr_video'    => stripos( $content, '<video' ) !== false,
			'has_substr_track'    => stripos( $content, '<track' ) !== false,
			'has_vc_prefix'       => strpos( $content, '[vc_' ) !== false,
			'vc_shortcodes_top'   => fw_si_cc_count_vc_shortcode_tags( $content ),
			'vc_raw_html_summary' => $vc_sum,
			'vc_raw_html_blocks'  => $vc_blocks,
		],
	];
	$el = get_post_meta( (int) $post->ID, '_elementor_data', true );
	if ( is_string( $el ) && $el !== '' ) {
		$payload['_elementor_data'] = [
			'len'              => strlen( $el ),
			'has_substr_video' => stripos( $el, '<video' ) !== false,
			'has_substr_track' => stripos( $el, '<track' ) !== false,
		];
	}
	fw_si_plugin_diagnostic_log( '[FW_SI_CC_STORE] ' . wp_json_encode( $payload ) );
}

/**
 * Scan post_content and Elementor meta during indexing (cheap, no HTTP).
 *
 * @param WP_Post $post Published post.
 */
function fw_si_cc_cheap_scan_stored_post_for_debug( $post ): void {
	if ( ! fw_si_cc_cheap_debug_enabled() || ! $post instanceof WP_Post ) {
		return;
	}
	$pid = (int) $post->ID;
	if ( $pid <= 0 ) {
		return;
	}
	fw_si_cc_maybe_log_stored_content_debug( $post );
	$base_home = trailingslashit( home_url( '/' ) );
	$base_post = get_permalink( $pid );
	$base_post = is_string( $base_post ) && $base_post !== '' ? trailingslashit( $base_post ) : $base_home;

	$bases = array_values( array_unique( [ $base_home, $base_post ] ) );
	if ( is_string( $post->post_content ) && $post->post_content !== '' ) {
		fw_si_cc_cheap_scan_html_chunk( $pid, $post->post_content, 'post_content', $bases );
	}
	$el = get_post_meta( $pid, '_elementor_data', true );
	if ( is_string( $el ) && $el !== '' ) {
		fw_si_cc_cheap_scan_html_chunk( $pid, $el, '_elementor_data', $bases );
	}
}

/**
 * After content loop: summary counts for cheap registry.
 */
function fw_si_cc_cheap_debug_content_pass_summary(): void {
	if ( ! fw_si_cc_cheap_debug_enabled() ) {
		return;
	}
	$r           = &fw_si_cc_cheap_path_registry();
	$path_keys   = isset( $r['paths'] ) && is_array( $r['paths'] ) ? $r['paths'] : [];
	$total_paths = count( $path_keys );
	$total_rows  = 0;
	foreach ( $path_keys as $rows ) {
		if ( is_array( $rows ) ) {
			$total_rows += count( $rows );
		}
	}
	fw_si_plugin_diagnostic_log( '[FW_SI_CC_CHEAP] ' . wp_json_encode( [
		'phase'        => 'content_pass_summary',
		'path_keys'    => $total_paths,
		'block_rows'   => $total_rows,
		'block_seq_max'=> isset( $r['seq'] ) ? (int) $r['seq'] : 0,
	] ) );
}

/**
 * Media extract: log attachment video URL path key and any cheap-scan registry hits.
 *
 * @param int    $aid             Attachment ID.
 * @param string $attachment_url wp_get_attachment_url.
 */
function fw_si_cc_cheap_debug_media_video_row( int $aid, string $attachment_url ): void {
	if ( ! fw_si_cc_cheap_debug_enabled() ) {
		return;
	}
	$pk    = fw_si_cc_url_to_path_key( $attachment_url, '' );
	$r     = &fw_si_cc_cheap_path_registry();
	$hits  = ( $pk !== '' && isset( $r['paths'][ $pk ] ) && is_array( $r['paths'][ $pk ] ) ) ? $r['paths'][ $pk ] : [];
	$hit_n = count( $hits );
	$sample = [];
	foreach ( array_slice( $hits, 0, 3 ) as $h ) {
		if ( is_array( $h ) ) {
			$sample[] = [
				'block_seq' => $h['block_seq'] ?? 0,
				'post_id'   => $h['post_id'] ?? 0,
				'source'    => isset( $h['source'] ) ? (string) $h['source'] : '',
				'video_src_raw' => isset( $h['video_src_raw'] ) && is_array( $h['video_src_raw'] ) ? $h['video_src_raw'] : [],
				'track_path_keys' => array_values( array_filter( array_map( static function ( $t ) {
					return is_array( $t ) && isset( $t['path_key'] ) ? (string) $t['path_key'] : '';
				}, isset( $h['tracks'] ) && is_array( $h['tracks'] ) ? $h['tracks'] : [] ) ) ),
			];
		}
	}
	fw_si_plugin_diagnostic_log( '[FW_SI_CC_CHEAP] ' . wp_json_encode( [
		'phase'              => 'media_video',
		'aid'                => $aid,
		'attachment_url'     => $attachment_url,
		'attachment_path_key'=> $pk,
		'cheap_registry_hits'=> $hit_n,
		'cheap_hit_sample'   => $sample,
	] ) );
}

/**
 * Per-request merge-fetch dedupe state (resettable for tests).
 *
 * @return array{fetched_ok: array<string,bool>, fetch_failed: array<string,bool>, fetch_count: int}
 */
function &fw_si_cc_parent_merge_request_state(): array {
	static $state = [
		'fetched_ok'   => [],
		'fetch_failed' => [],
		'fetch_count'  => 0,
	];
	return $state;
}

/**
 * Reset merge-fetch dedupe for this PHP request. Used by fw_si_cc_debug_bust_indexing_extract_caches().
 */
function fw_si_cc_parent_merge_reset_request_state(): void {
	$r = &fw_si_cc_parent_merge_request_state();
	$r['fetched_ok']   = [];
	$r['fetch_failed'] = [];
	$r['fetch_count']  = 0;
}

/**
 * Shared in-request caches for legacy caption functions (resettable).
 *
 * @return array{text_rendered: array<int,string>, urls_rendered: array<int,string>, text_http_fallback_used: int, urls_http_fallback_used: int}
 */
function &fw_si_video_caption_legacy_request_state(): array {
	static $state = [
		'text_rendered'           => [],
		'urls_rendered'           => [],
		'text_http_fallback_used' => 0,
		'urls_http_fallback_used' => 0,
	];
	return $state;
}

/**
 * Clear legacy the_content render caches and HTTP fallback counter for this request.
 */
function fw_si_video_caption_legacy_request_state_reset(): void {
	$r = &fw_si_video_caption_legacy_request_state();
	$r['text_rendered']            = [];
	$r['urls_rendered']            = [];
	$r['text_http_fallback_used']  = 0;
	$r['urls_http_fallback_used']  = 0;
}

/**
 * Clear transients/static caches that affect media extract + CC so the next extract runs cold.
 * Example: wp eval 'print_r(fw_si_cc_debug_bust_indexing_extract_caches());'
 *
 * @return string[] What was cleared.
 */
function fw_si_cc_debug_bust_indexing_extract_caches(): array {
	$done = [];
	if ( function_exists( 'fw_si_invalidate_eligible_url_count_cache' ) ) {
		fw_si_invalidate_eligible_url_count_cache();
		$done[] = 'eligible_url_count_transient';
	}
	if ( function_exists( 'fw_si_extract_media_attachments' ) ) {
		fw_si_extract_media_attachments( true );
		$done[] = 'media_extract_static_cache';
	}
	if ( function_exists( 'fw_si_video_track_map_set' ) ) {
		fw_si_video_track_map_set( '', null, true );
		$done[] = 'video_track_url_map';
	}
	fw_si_cc_parent_merge_reset_request_state();
	$done[] = 'merge_fetch_dedupe';
	fw_si_video_caption_legacy_request_state_reset();
	$done[] = 'legacy_caption_the_content_cache';
	if ( function_exists( 'fw_si_cc_cheap_path_registry_reset' ) ) {
		fw_si_cc_cheap_path_registry_reset();
		$done[] = 'cc_cheap_path_registry';
	}
	fw_si_cc_pipeline_log( 'cache_bust', [ 'cleared' => $done ] );
	return $done;
}

/**
 * True after the reindex content pass stored at least one &lt;video&gt;+&lt;track&gt; association (no HTTP). Cleared with the in-request map.
 * When true, the media pass skips parent-page merge and legacy caption discovery for videos that still have no CC after map lookup + sidecar.
 *
 * @param bool|null $write Pass true to set, false to reset, null to read only.
 */
function fw_si_cc_stored_content_video_map_proven( ?bool $write = null ): bool {
	static $proven = false;
	if ( $write === true ) {
		$proven = true;
	} elseif ( $write === false ) {
		$proven = false;
	}
	return $proven;
}

/**
 * Scan HTML for <video> blocks with <track> elements and merge into the in-request URL map.
 * Called during reindex from {@see fw_si_cc_collect_video_tracks_for_indexed_post()} (rendered/stored/WPBakery-expanded HTML, no HTTP)
 * and when page HTML was fetched (e.g. fw_si_cc_merge_map_from_attachment_parent_fetch).
 *
 * **Captured values**
 * - **Video src:** from each `<video … src="…">` and each `<source src="…">` inside that `<video>…</video>` block (literal attribute strings from HTML).
 * - **Track src:** from each `<track … src="…">` in the same block; also **kind**, **srclang**, **label** (see fw_si_parse_track_tag_attrs). Track URLs may be normalized to absolute via fw_si_normalize_track_urls().
 * - **Map:** for each video URL string, we store an array of track rows `[ { url, kind, srclang, label }, … ]`. Alias keys (path-only, uploads-relative) are added by fw_si_cc_video_track_map_set_with_aliases().
 *
 * **Media pass:** attachment-media-extractor.php looks up wp_get_attachment_url( id ) via fw_si_video_track_map_lookup(), optional HTTP merge, sidecar files, then legacy discovery.
 * When {@see fw_si_cc_stored_content_video_map_proven()} is true (this pass stored ≥1 video+track from stored/rendered content), merge + legacy are skipped for attachments that still have no CC after map lookup + sidecar.
 *
 * @param string $html                    HTML chunk (content block or full page).
 * @param int    $post_id                 Post ID for WP_DEBUG diagnostics only (0 = unknown).
 * @param bool   $from_stored_post_content When true, marks cheap-path proven if any video+track block is stored (cleared with the in-request map).
 */
function fw_si_collect_video_track_associations( string $html, int $post_id = 0, bool $from_stored_post_content = false ): void {
	$dbg = defined( 'WP_DEBUG' ) && WP_DEBUG;
	$pid = (int) $post_id;
	$len = strlen( $html );

	if ( $html === '' ) {
		if ( $dbg && $pid > 0 ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] collect post_id=' . $pid . ' reason=empty_html' );
		}
		return;
	}

	$has_video_sub = stripos( $html, '<video' ) !== false;
	$has_track_sub = stripos( $html, '<track' ) !== false;

	if ( ! $has_video_sub ) {
		if ( $dbg && $pid > 0 ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] collect post_id=' . $pid . ' len=' . $len . ' has_track_substr=' . ( $has_track_sub ? '1' : '0' ) . ' reason=no_video_substring' );
		}
		return;
	}

	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		if ( $dbg && $pid > 0 ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] collect post_id=' . $pid . ' len=' . $len . ' has_track_substr=' . ( $has_track_sub ? '1' : '0' ) . ' reason=video_block_regex_no_match' );
		}
		return;
	}

	$n_blocks      = count( $videos[0] );
	$with_tracks   = 0;
	$skipped_track = 0;
	$skipped_nosrc = 0;

	foreach ( $videos[0] as $block ) {
		if ( ! preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			++$skipped_track;
			continue;
		}
		$video_urls = [];
		if ( preg_match( '#\bsrc=[\'"]([^\'"]+)[\'"]#i', $block, $m ) ) {
			$video_urls[] = $m[1];
		}
		if ( preg_match_all( '#<source[^>]+src=[\'"]([^\'"]+)[\'"]#i', $block, $sm ) ) {
			foreach ( $sm[1] as $su ) {
				$video_urls[] = $su;
			}
		}
		if ( empty( $video_urls ) ) {
			++$skipped_nosrc;
			continue;
		}
		$tracks = [];
		foreach ( $track_tags[0] as $tag ) {
			$attrs = fw_si_parse_track_tag_attrs( $tag );
			if ( $attrs !== null ) {
				$tracks[] = $attrs;
			}
		}
		if ( empty( $tracks ) ) {
			++$skipped_track;
			continue;
		}
		$tracks = fw_si_normalize_track_urls( $tracks );
		foreach ( $video_urls as $vurl ) {
			fw_si_cc_video_track_map_set_with_aliases( $vurl, $tracks );
		}
		if ( $from_stored_post_content ) {
			fw_si_cc_stored_content_video_map_proven( true );
		}
		++$with_tracks;
		if ( $dbg && $pid > 0 ) {
			$t0 = isset( $tracks[0]['url'] ) ? $tracks[0]['url'] : '';
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] collect post_id=' . $pid . ' STORED video_srcs=' . wp_json_encode( $video_urls ) . ' track0=' . $t0 . ' n_tracks=' . count( $tracks ) );
		}
		if ( $dbg && $pid > 0 ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_CAPTURE] HTML post_id=' . $pid . ' video_srcs=' . wp_json_encode( $video_urls ) . ' tracks=' . wp_json_encode( $tracks ) );
		}
	}

	if ( $dbg && $pid > 0 ) {
		$map_n = count( fw_si_video_track_map_set() );
		fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] collect post_id=' . $pid . ' summary video_blocks=' . $n_blocks . ' blocks_with_tracks=' . $with_tracks . ' skipped_no_track=' . $skipped_track . ' skipped_no_video_src=' . $skipped_nosrc . ' map_total_keys=' . $map_n );
	}
}

/**
 * True when a candidate embedding post’s stored text (post_content + Elementor JSON) contains both
 * a URL/path needle for this file and a literal &lt;track tag. Used to skip fw_si_cc_merge_map_from_attachment_parent_fetch
 * when nothing in the DB suggests HTML tracks exist (avoids HTTP for videos that only use sidecars or have no CC).
 *
 * False negatives: tracks added only by the theme/template with no &lt;track in post meta — merge is skipped; legacy may still find them.
 *
 * @param int    $attachment_id  Video attachment ID.
 * @param string $attachment_url wp_get_attachment_url.
 * @return bool
 */
function fw_si_cc_stored_content_suggests_html_track_for_attachment( int $attachment_id, string $attachment_url ): bool {
	if ( $attachment_id <= 0 || $attachment_url === '' ) {
		return false;
	}
	$candidates = fw_si_cc_candidate_posts_for_video_track_map( $attachment_id, $attachment_url );
	if ( empty( $candidates ) ) {
		return false;
	}
	$needles = fw_si_cc_attachment_embedding_needles( $attachment_id, $attachment_url );
	foreach ( $candidates as $pid ) {
		$post = get_post( (int) $pid );
		if ( ! $post || $post->post_status !== 'publish' ) {
			continue;
		}
		$blobs = [ (string) $post->post_content ];
		$el    = get_post_meta( (int) $pid, '_elementor_data', true );
		if ( is_string( $el ) && $el !== '' ) {
			$blobs[] = $el;
		}
		foreach ( $blobs as $blob ) {
			if ( $blob === '' || stripos( $blob, '<track' ) === false ) {
				continue;
			}
			foreach ( $needles as $n ) {
				if ( ! is_string( $n ) || strlen( $n ) < 8 ) {
					continue;
				}
				if ( stripos( $blob, $n ) !== false ) {
					return true;
				}
			}
		}
	}
	return false;
}

/**
 * Populate the video+track map from live page HTML (same fetch path as H1: fw_si_get_frontend_head_data).
 * Tries, in order: published parent post, then posts whose content references this attachment URL or ID
 * (covers post_parent = 0). Each distinct permalink is fetched at most once per request (deduped); cap applies.
 *
 * @param int          $attachment_id  Video attachment ID.
 * @param string       $attachment_url Video URL to match after collect (same as media loop; path-normalized lookup supported).
 * @param array|null   $stats          Optional. Increments cc_parent_http on each first attempt for a permalink URL (deduped).
 * @return bool True if the static map now has a non-empty track list for this attachment URL.
 */
function fw_si_cc_merge_map_from_attachment_parent_fetch( int $attachment_id, string $attachment_url, ?array &$stats = null ): bool {
	if ( $attachment_id <= 0 || $attachment_url === '' ) {
		return false;
	}

	$s            = &fw_si_cc_parent_merge_request_state();
	$fetched_ok   = &$s['fetched_ok'];
	$fetch_failed = &$s['fetch_failed'];
	$fetch_count  = &$s['fetch_count'];
	$cap          = defined( 'FW_SI_CC_PARENT_PAGE_FETCH_CAP' ) ? (int) FW_SI_CC_PARENT_PAGE_FETCH_CAP : 30;

	$candidates = fw_si_cc_candidate_posts_for_video_track_map( $attachment_id, $attachment_url );
	if ( empty( $candidates ) ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$needles = fw_si_cc_attachment_embedding_needles( $attachment_id, $attachment_url );
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch no_candidates attachment_id=' . $attachment_id . ' needles=' . wp_json_encode( $needles ) );
		}
		return false;
	}

	foreach ( $candidates as $post_id ) {
		$page_url = get_permalink( $post_id );
		if ( ! is_string( $page_url ) || $page_url === '' ) {
			continue;
		}

		if ( isset( $fetched_ok[ $page_url ] ) ) {
			$t = function_exists( 'fw_si_video_track_map_lookup' ) ? fw_si_video_track_map_lookup( $attachment_url ) : fw_si_video_track_map_set( $attachment_url );
			if ( $t !== null && ! empty( $t ) ) {
				return true;
			}
			continue;
		}
		if ( isset( $fetch_failed[ $page_url ] ) ) {
			continue;
		}
		if ( $fetch_count >= $cap ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch SKIP cap attachment_id=' . $attachment_id . ' post_id=' . $post_id );
			}
			break;
		}

		++$fetch_count;
		if ( is_array( $stats ) ) {
			$stats['cc_parent_http'] = (int) ( $stats['cc_parent_http'] ?? 0 ) + 1;
		}

		$block = '';
		if ( function_exists( 'fw_si_get_frontend_head_data' ) ) {
			$head = fw_si_get_frontend_head_data( $post_id );
			$block = isset( $head['content_block'] ) ? (string) $head['content_block'] : '';
		} else {
			$response = wp_remote_get( $page_url, array( 'timeout' => 15, 'sslverify' => false ) );
			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
				$fetch_failed[ $page_url ] = true;
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					$detail = is_wp_error( $response ) ? $response->get_error_message() : (string) wp_remote_retrieve_response_code( $response );
					fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch FAIL attachment_id=' . $attachment_id . ' post_id=' . $post_id . ' detail=' . $detail );
				}
				continue;
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || $body === '' ) {
				$fetch_failed[ $page_url ] = true;
				continue;
			}
			$block = function_exists( 'fw_si_extract_main_content_block' ) ? fw_si_extract_main_content_block( $body ) : $body;
		}

		$raw_full = function_exists( 'fw_si_get_frontend_fetched_raw_html' ) ? fw_si_get_frontend_fetched_raw_html( $post_id ) : '';
		$chunks   = [];
		if ( $block !== '' && stripos( $block, '<video' ) !== false ) {
			$chunks[] = $block;
		}
		if ( is_string( $raw_full ) && $raw_full !== '' && stripos( $raw_full, '<video' ) !== false && $raw_full !== $block ) {
			$chunks[] = $raw_full;
		}
		if ( empty( $chunks ) ) {
			if ( $block !== '' ) {
				$chunks[] = $block;
			} elseif ( $raw_full !== '' ) {
				$chunks[] = $raw_full;
			}
		}
		$had_video_scan = false;
		foreach ( array_unique( $chunks ) as $chunk ) {
			if ( $chunk === '' ) {
				continue;
			}
			if ( stripos( $chunk, '<video' ) !== false ) {
				$had_video_scan = true;
			}
			fw_si_collect_video_track_associations( $chunk, $post_id );
		}
		if ( ! $had_video_scan ) {
			$fetch_failed[ $page_url ] = true;
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch no_video_in_block attachment_id=' . $attachment_id . ' post_id=' . $post_id . ' block_len=' . strlen( $block ) . ' raw_len=' . strlen( (string) $raw_full ) );
			}
			continue;
		}

		$fetched_ok[ $page_url ] = true;

		$t  = function_exists( 'fw_si_video_track_map_lookup' ) ? fw_si_video_track_map_lookup( $attachment_url ) : fw_si_video_track_map_set( $attachment_url );
		$ok = $t !== null && ! empty( $t );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			if ( ! $ok ) {
				$mk  = fw_si_video_track_map_set();
				$kys = array_keys( $mk );
				$sample_paths = [];
				foreach ( array_slice( $kys, 0, 8 ) as $k ) {
					$sample_paths[] = fw_si_cc_video_url_path_key( (string) $k );
				}
				fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch MISS attachment_id=' . $attachment_id . ' attachment_url=' . $attachment_url . ' want_path=' . fw_si_cc_video_url_path_key( $attachment_url ) . ' sample_map_paths=' . wp_json_encode( $sample_paths ) );
			}
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_MAP] page_fetch attachment_id=' . $attachment_id . ' post_id=' . $post_id . ' map_hit=' . ( $ok ? '1' : '0' ) );
		}
		if ( $ok ) {
			return true;
		}
	}

	return false;
}

/**
 * Store tracks for a video src plus alternate keys (path-only, uploads-relative) so media URL lookup matches front-end markup.
 *
 * @param string $vurl   Video src as in HTML.
 * @param array  $tracks Normalized track list.
 */
function fw_si_cc_video_track_map_set_with_aliases( string $vurl, array $tracks ): void {
	if ( $vurl === '' || empty( $tracks ) ) {
		return;
	}
	fw_si_video_track_map_set( $vurl, $tracks );
	$parsed = wp_parse_url( $vurl );
	if ( is_array( $parsed ) && ! empty( $parsed['path'] ) && $parsed['path'] !== '/' ) {
		$path_only = $parsed['path'];
		fw_si_video_track_map_set( $path_only, $tracks );
		if ( preg_match( '#(/wp-content/uploads/.+)#i', $path_only, $m ) ) {
			fw_si_video_track_map_set( $m[1], $tracks );
			fw_si_video_track_map_set( ltrim( $m[1], '/' ), $tracks );
		}
	}
	if ( preg_match( '#^(https?:)?//#i', $vurl ) && is_array( $parsed ) && ! empty( $parsed['path'] ) ) {
		$schemeless = '//' . ( $parsed['host'] ?? '' ) . ( $parsed['path'] ?? '' );
		if ( strlen( $schemeless ) > 6 ) {
			fw_si_video_track_map_set( $schemeless, $tracks );
		}
	}
}

/**
 * Strings to search in post_content / builder meta so we find pages that embed this file (URL variants).
 *
 * @param int    $attachment_id Attachment ID.
 * @param string $primary_url   wp_get_attachment_url.
 * @return string[] Distinct non-empty needles (longer strings first for meta queries).
 */
function fw_si_cc_attachment_embedding_needles( int $attachment_id, string $primary_url ): array {
	$out = [];
	if ( $primary_url !== '' ) {
		$out[] = $primary_url;
		if ( preg_match( '#^https?://#i', $primary_url ) ) {
			$out[] = (string) preg_replace( '#^https?://#i', '//', $primary_url );
		}
		$p = wp_parse_url( $primary_url );
		if ( is_array( $p ) && ! empty( $p['path'] ) && $p['path'] !== '/' ) {
			$out[] = $p['path'];
		}
	}
	$file = get_attached_file( $attachment_id );
	$ud   = wp_get_upload_dir();
	if ( is_string( $file ) && $file !== '' && ! empty( $ud['basedir'] ) && is_string( $ud['basedir'] )
		&& strpos( $file, $ud['basedir'] ) === 0 ) {
		$sub = ltrim( str_replace( '\\', '/', substr( $file, strlen( $ud['basedir'] ) ) ), '/' );
		if ( $sub !== '' ) {
			$out[] = $sub;
			$out[] = 'wp-content/uploads/' . $sub;
		}
	}
	$bn = is_string( $file ) && $file !== '' ? basename( $file ) : '';
	if ( is_string( $bn ) && strlen( $bn ) >= 10 ) {
		$out[] = $bn;
	}
	$out = array_unique( array_filter( array_map( 'strval', $out ) ) );
	usort(
		$out,
		static function ( $a, $b ) {
			return strlen( (string) $b ) <=> strlen( (string) $a );
		}
	);
	return array_values( $out );
}

/**
 * Post IDs (publish) whose post_content contains any needle.
 *
 * @param string[] $needles Substrings from fw_si_cc_attachment_embedding_needles().
 * @return int[]
 */
function fw_si_cc_get_posts_by_needles_in_content( array $needles ): array {
	if ( empty( $needles ) ) {
		return [];
	}
	global $wpdb;
	$type_in = fw_si_caption_post_type_sql_in();
	if ( $type_in === "''" ) {
		return [];
	}
	$ids     = [];
	foreach ( $needles as $needle ) {
		if ( ! is_string( $needle ) || strlen( $needle ) < 6 ) {
			continue;
		}
		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_in from fw_si_caption_post_type_sql_in(); core table names from $wpdb.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$type_in}) AND post_content LIKE %s",
				$like
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $found as $fid ) {
			$ids[] = (int) $fid;
		}
	}
	return array_values( array_unique( $ids ) );
}

/**
 * Post IDs whose Elementor JSON references this file path (video often lives in meta, not post_content).
 *
 * @param string[] $needles Prefer longer paths (uploads subpath).
 * @return int[]
 */
function fw_si_cc_get_posts_by_needles_in_elementor_meta( array $needles ): array {
	if ( empty( $needles ) ) {
		return [];
	}
	global $wpdb;
	$type_in = fw_si_caption_post_type_sql_in();
	if ( $type_in === "''" ) {
		return [];
	}
	$ids     = [];
	foreach ( $needles as $needle ) {
		if ( ! is_string( $needle ) || strlen( $needle ) < 14 ) {
			continue;
		}
		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_in from fw_si_caption_post_type_sql_in(); core table names from $wpdb.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_status = 'publish' AND p.post_type IN ({$type_in})
				WHERE pm.meta_key = '_elementor_data' AND pm.meta_value LIKE %s",
				$like
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $found as $fid ) {
			$ids[] = (int) $fid;
		}
	}
	return array_values( array_unique( $ids ) );
}

/**
 * Store/retrieve video-to-track associations for the current PHP request (filled by HTML parse during merge fetch).
 *
 * @param string|null $video_url Video src URL to look up or set. Empty string returns the full map.
 * @param array|null  $tracks    When non-null, stores tracks for this URL.
 * @param bool        $clear_map When true (with empty url and null tracks), clears the entire in-request map and returns [].
 * @return array|null Tracks for the URL, or full map, or null if not found.
 */
function fw_si_video_track_map_set( string $video_url = '', ?array $tracks = null, bool $clear_map = false ) {
	static $map = [];
	if ( $clear_map ) {
		$map = [];
		fw_si_cc_stored_content_video_map_proven( false );
		return [];
	}
	if ( $tracks !== null && $video_url !== '' ) {
		$map[ $video_url ] = $tracks;
		return $tracks;
	}
	if ( $video_url === '' ) {
		return $map;
	}
	return isset( $map[ $video_url ] ) ? $map[ $video_url ] : null;
}

/**
 * Normalized URL path for matching HTML video src to wp_get_attachment_url() when strings differ slightly.
 *
 * @param string $url Absolute or relative URL.
 * @return string Lowercased path (rawurldecoded), or ''.
 */
function fw_si_cc_video_url_path_key( string $url ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	$parsed = wp_parse_url( $url );
	if ( ! is_array( $parsed ) ) {
		return '';
	}
	$path = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';
	if ( $path === '' && $url[0] === '/' ) {
		$path = $url;
	}
	$path = rawurldecode( $path );
	return strtolower( $path );
}

/**
 * Look up tracks for an attachment URL: exact map key first, then same path (any host/scheme).
 *
 * @param string $attachment_url Video file URL from the attachment row.
 * @return array|null Non-empty track list or null.
 */
function fw_si_video_track_map_lookup( string $attachment_url ): ?array {
	if ( $attachment_url === '' ) {
		return null;
	}
	$hit = fw_si_video_track_map_set( $attachment_url );
	if ( $hit !== null && ! empty( $hit ) ) {
		return $hit;
	}
	$want = fw_si_cc_video_url_path_key( $attachment_url );
	if ( $want === '' ) {
		return null;
	}
	$map = fw_si_video_track_map_set();
	foreach ( $map as $key => $tracks ) {
		if ( ! is_array( $tracks ) || empty( $tracks ) ) {
			continue;
		}
		if ( fw_si_cc_video_url_path_key( (string) $key ) === $want ) {
			return $tracks;
		}
	}
	$want_base = strtolower( basename( $want ) );
	if ( $want_base !== '' && strlen( $want_base ) >= 8 ) {
		$basename_hits = [];
		foreach ( $map as $key => $tracks ) {
			if ( ! is_array( $tracks ) || empty( $tracks ) ) {
				continue;
			}
			$kp = fw_si_cc_video_url_path_key( (string) $key );
			if ( $kp === '' ) {
				continue;
			}
			if ( strtolower( basename( $kp ) ) === $want_base ) {
				$basename_hits[] = $tracks;
			}
		}
		if ( count( $basename_hits ) === 1 ) {
			return $basename_hits[0];
		}
		if ( count( $basename_hits ) > 1 ) {
			$sig      = wp_json_encode( $basename_hits[0] );
			$all_same = true;
			foreach ( $basename_hits as $h ) {
				if ( wp_json_encode( $h ) !== $sig ) {
					$all_same = false;
					break;
				}
			}
			if ( $all_same ) {
				return $basename_hits[0];
			}
		}
	}
	return null;
}

/**
 * Published posts to scan for &lt;video&gt;+&lt;track&gt;: parent first, then posts that embed this file.
 *
 * @param int    $attachment_id  Attachment ID.
 * @param string $attachment_url Attachment URL for LIKE search.
 * @return int[] Distinct post IDs (publish only).
 */
function fw_si_cc_candidate_posts_for_video_track_map( int $attachment_id, string $attachment_url ): array {
	$out   = [];
	$seen  = [];

	$add = static function ( int $id ) use ( &$out, &$seen ): void {
		if ( $id <= 0 || isset( $seen[ $id ] ) ) {
			return;
		}
		if ( get_post_status( $id ) !== 'publish' ) {
			return;
		}
		$seen[ $id ] = true;
		$out[]       = $id;
	};

	$parent_id = (int) get_post_field( 'post_parent', $attachment_id );
	if ( $parent_id > 0 ) {
		$add( $parent_id );
	}

	$needles = fw_si_cc_attachment_embedding_needles( $attachment_id, $attachment_url );
	foreach ( fw_si_cc_get_posts_by_needles_in_content( $needles ) as $pid ) {
		$add( (int) $pid );
	}
	foreach ( fw_si_cc_get_posts_by_needles_in_elementor_meta( $needles ) as $pid ) {
		$add( (int) $pid );
	}
	foreach ( fw_si_get_posts_containing_video_attachment_id( $attachment_id ) as $pid ) {
		$add( (int) $pid );
	}

	return $out;
}

/**
 * Get caption or subtitle text for a video attachment.
 * Finds posts that embed this video, parses <video><track> (prefer kind="captions"), parses VTT/SRT.
 *
 * Performance: the_content is expensive (shortcodes, blocks). We cache rendered content per post_id
 * for the request so when many videos share the same post we only run the_content once per post.
 *
 * @param int    $attachment_id Video attachment ID.
 * @param string $attachment_url Attachment URL (for finding embeds in post content).
 * @return string Concatenated cue text (empty if none).
 */
function fw_si_get_video_caption_text( int $attachment_id, string $attachment_url ): string {
	if ( $attachment_id <= 0 || $attachment_url === '' ) {
		return '';
	}

	$legacy_st              = &fw_si_video_caption_legacy_request_state();
	$rendered_content_cache = &$legacy_st['text_rendered'];

	// Find posts that embed this video: by URL, by attachment ID (block editor), or by attachment parent (page the media is attached to).
	$by_url   = fw_si_get_posts_containing_attachment_url( $attachment_url );
	$by_id    = fw_si_get_posts_containing_video_attachment_id( $attachment_id );
	$parent_id = (int) get_post_field( 'post_parent', $attachment_id );
	$posts    = array_values( array_unique( array_merge( $by_url, $by_id, $parent_id > 0 ? [ $parent_id ] : [] ) ) );
	$all_text = [];

	foreach ( $posts as $post_id ) {
		if ( ! isset( $rendered_content_cache[ $post_id ] ) ) {
			$raw = get_post_field( 'post_content', $post_id );
			if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
				$rendered_content_cache[ $post_id ] = '';
				continue;
			}
			// Rendered content so shortcodes (e.g. [video]) are expanded to <video> + <track>.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
			$rendered_content_cache[ $post_id ] = apply_filters( 'the_content', $raw );
		}
		$content = $rendered_content_cache[ $post_id ];
		if ( $content === '' ) {
			continue;
		}
		$tracks  = fw_si_find_video_tracks_for_src( $content, $attachment_url );
		// If no track found by URL match (e.g. block outputs different URL), use first video block with track when post was found by ID.
		if ( empty( $tracks ) && in_array( $post_id, $by_id, true ) ) {
			$tracks = fw_si_find_first_video_tracks_in_html( $content );
		}
		foreach ( $tracks as $track_src ) {
			$text = fw_si_parse_caption_file_to_text( $track_src );
			if ( $text !== '' ) {
				$all_text[] = $text;
				// Use first successful track only (we already prefer captions over subtitles in find).
				break;
			}
		}
		if ( ! empty( $all_text ) ) {
			break;
		}
	}

	// Fallback: video + track may be in theme/template (not in post_content). Fetch the rendered page HTML and find <video> containing this video URL with a <track> in the same tag — correct association from the actual page.
	if ( empty( $all_text ) && $parent_id > 0 ) {
		$parent = get_post( $parent_id );
		if ( $parent && in_array( $parent->post_type, [ 'post', 'page' ], true ) && $parent->post_status === 'publish' ) {
			$page_url = get_permalink( $parent_id );
			if ( is_string( $page_url ) && $page_url !== '' ) {
				$response = wp_remote_get( $page_url, array( 'timeout' => 15, 'sslverify' => false ) );
				if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
					$body = wp_remote_retrieve_body( $response );
					if ( is_string( $body ) && $body !== '' ) {
						$tracks = fw_si_find_video_tracks_for_src( $body, $attachment_url );
						foreach ( $tracks as $track_src ) {
							$text = fw_si_parse_caption_file_to_text( $track_src );
							if ( $text !== '' ) {
								$all_text[] = $text;
								break;
							}
						}
					}
				}
			}
		}
	}

	// Discover from rendered HTML: video may be in theme/template (header, hero) so no post_content has it. Fetch home + a few pages and find <video> containing this video URL with <track> in the same tag — association comes from the HTML.
	// Cap how many videos per reindex can trigger this (each does up to 6 HTTP requests) to avoid long reindex when many videos have no caption in posts.
	$fallback_cap = defined( 'FW_SI_VIDEO_CAPTION_HTTP_FALLBACK_CAP' ) ? (int) FW_SI_VIDEO_CAPTION_HTTP_FALLBACK_CAP : 3;
	if ( empty( $all_text ) && $legacy_st['text_http_fallback_used'] < $fallback_cap ) {
		++$legacy_st['text_http_fallback_used'];
		$candidate_urls = array( home_url( '/' ) );
		$pages = get_posts( array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => FW_SI_VIDEO_CAPTION_FETCH_PAGE_LIMIT - 1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		) );
		if ( is_array( $pages ) ) {
			foreach ( $pages as $pid ) {
				$url = get_permalink( $pid );
				if ( is_string( $url ) && $url !== '' && ! in_array( $url, $candidate_urls, true ) ) {
					$candidate_urls[] = $url;
				}
			}
		}
		$fetch_args = array( 'timeout' => 15, 'sslverify' => false );
		foreach ( $candidate_urls as $page_url ) {
			if ( count( $all_text ) > 0 ) {
				break;
			}
			$response = wp_remote_get( $page_url, $fetch_args );
			if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
				continue;
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || $body === '' ) {
				continue;
			}
			$tracks = fw_si_find_video_tracks_for_src( $body, $attachment_url );
			foreach ( $tracks as $track_src ) {
				$text = fw_si_parse_caption_file_to_text( $track_src );
				if ( $text !== '' ) {
					$all_text[] = $text;
					break 2;
				}
			}
		}
	}

	// Last fallback: caption file next to video. Prefer same base name (video.vtt); then captions.vtt/captions.srt only when this directory has exactly one video (so we don't apply one file to all videos in the same folder).
	if ( empty( $all_text ) ) {
		$video_path = get_attached_file( $attachment_id );
		if ( is_string( $video_path ) && $video_path !== '' && is_file( $video_path ) ) {
			$dir   = dirname( $video_path );
			$base  = pathinfo( $video_path, PATHINFO_FILENAME );
			$try   = [
				$dir . '/' . $base . '.vtt',
				$dir . '/' . $base . '.srt',
				$dir . '/captions.vtt',
				$dir . '/captions.srt',
			];
			$single_video_in_dir = fw_si_count_video_attachments_in_directory( $dir ) === 1;
			foreach ( $try as $path ) {
				if ( ! is_file( $path ) || ! is_readable( $path ) ) {
					continue;
				}
				$basename = basename( $path );
				// Use generic captions.vtt/srt only when this dir has exactly one video (unambiguous).
				if ( ( $basename === 'captions.vtt' || $basename === 'captions.srt' ) && ! $single_video_in_dir ) {
					continue;
				}
				$raw = @file_get_contents( $path );
				if ( $raw === false || $raw === '' ) {
					continue;
				}
				$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( $ext === 'vtt' ) {
					$text = fw_si_parse_vtt_to_text( $raw );
				} elseif ( $ext === 'srt' ) {
					$text = fw_si_parse_srt_to_text( $raw );
				} else {
					$text = '';
				}
				if ( $text !== '' ) {
					$all_text[] = $text;
					break;
				}
			}
		}
	}

	$combined = trim( implode( ' ', $all_text ) );
	if ( strlen( $combined ) > FW_SI_VIDEO_CAPTION_MAX_CHARS ) {
		$combined = substr( $combined, 0, FW_SI_VIDEO_CAPTION_MAX_CHARS );
	}
	return $combined;
}

/**
 * Get caption/subtitle track URLs (with metadata) for a video attachment.
 * Used to embed <track> elements in the SERP video modal player.
 * Reuses the same post-finding and content-rendering logic as fw_si_get_video_caption_text().
 *
 * @param int    $attachment_id Video attachment ID.
 * @param string $attachment_url Attachment URL (for finding embeds in post content).
 * @return array[] Each element: [ 'url' => '...', 'kind' => 'captions'|'subtitles', 'srclang' => 'en', 'label' => 'English' ].
 */
function fw_si_get_video_caption_urls( int $attachment_id, string $attachment_url ): array {
	if ( $attachment_id <= 0 || $attachment_url === '' ) {
		return [];
	}

	$legacy_st              = &fw_si_video_caption_legacy_request_state();
	$rendered_content_cache = &$legacy_st['urls_rendered'];

	$by_url   = fw_si_get_posts_containing_attachment_url( $attachment_url );
	$by_id    = fw_si_get_posts_containing_video_attachment_id( $attachment_id );
	$parent_id = (int) get_post_field( 'post_parent', $attachment_id );
	$posts    = array_values( array_unique( array_merge( $by_url, $by_id, $parent_id > 0 ? [ $parent_id ] : [] ) ) );

	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] aid=' . $attachment_id . ' url=' . $attachment_url . ' by_url=' . implode( ',', $by_url ) . ' by_id=' . implode( ',', $by_id ) . ' parent=' . $parent_id . ' posts=' . implode( ',', $posts ) );
	}

	foreach ( $posts as $post_id ) {
		if ( ! isset( $rendered_content_cache[ $post_id ] ) ) {
			$raw = get_post_field( 'post_content', $post_id );
			if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
				$rendered_content_cache[ $post_id ] = '';
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
			$rendered_content_cache[ $post_id ] = apply_filters( 'the_content', $raw );
		}
		$content = $rendered_content_cache[ $post_id ];
		if ( $content === '' ) {
			continue;
		}
		$tracks = fw_si_find_video_track_attrs_for_src( $content, $attachment_url );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] post_id=' . $post_id . ' tracks_by_src=' . count( $tracks ) . ' content_len=' . strlen( $content ) );
		}
		if ( empty( $tracks ) && in_array( $post_id, $by_id, true ) ) {
			$tracks = fw_si_find_first_video_track_attrs_in_html( $content );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] post_id=' . $post_id . ' tracks_first_fallback=' . count( $tracks ) );
			}
		}
		if ( ! empty( $tracks ) ) {
			$normalized = fw_si_normalize_track_urls( $tracks );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] FOUND tracks=' . wp_json_encode( $normalized ) );
			}
			return $normalized;
		}
	}

	// Fallback: parent page HTTP fetch (handles page builders that base64-encode content).
	if ( $parent_id > 0 ) {
		$parent = get_post( $parent_id );
		if ( $parent && $parent->post_status === 'publish' ) {
			$page_url = get_permalink( $parent_id );
			if ( is_string( $page_url ) && $page_url !== '' ) {
				$response = wp_remote_get( $page_url, array( 'timeout' => 15, 'sslverify' => false ) );
				if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
					$body = wp_remote_retrieve_body( $response );
					if ( is_string( $body ) && $body !== '' ) {
						$tracks = fw_si_find_video_track_attrs_for_src( $body, $attachment_url );
						if ( ! empty( $tracks ) ) {
							if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
								fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] FOUND via parent HTTP parent_id=' . $parent_id );
							}
							return fw_si_normalize_track_urls( $tracks );
						}
					}
				}
			}
		}
	}

	// Fallback: HTTP page discovery (home + recent pages). Handles WPBakery Raw HTML, theme templates, etc.
	$fallback_cap = defined( 'FW_SI_VIDEO_CAPTION_HTTP_FALLBACK_CAP' ) ? (int) FW_SI_VIDEO_CAPTION_HTTP_FALLBACK_CAP : 3;
	if ( $legacy_st['urls_http_fallback_used'] < $fallback_cap ) {
		++$legacy_st['urls_http_fallback_used'];
		$candidate_urls = array( home_url( '/' ) );
		$pages = get_posts( array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => FW_SI_VIDEO_CAPTION_FETCH_PAGE_LIMIT - 1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		) );
		if ( is_array( $pages ) ) {
			foreach ( $pages as $pid ) {
				$url = get_permalink( $pid );
				if ( is_string( $url ) && $url !== '' && ! in_array( $url, $candidate_urls, true ) ) {
					$candidate_urls[] = $url;
				}
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] HTTP fallback aid=' . $attachment_id . ' fetching ' . count( $candidate_urls ) . ' pages' );
		}
		$fetch_args = array( 'timeout' => 15, 'sslverify' => false );
		foreach ( $candidate_urls as $page_url ) {
			$response = wp_remote_get( $page_url, $fetch_args );
			if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
				continue;
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || $body === '' ) {
				continue;
			}
			$tracks = fw_si_find_video_track_attrs_for_src( $body, $attachment_url );
			if ( ! empty( $tracks ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] FOUND via HTTP fallback page=' . $page_url );
				}
				return fw_si_normalize_track_urls( $tracks );
			}
		}
	}

	// Fallback: sidecar caption file next to video on disk (video.vtt or captions.vtt when only one video in dir).
	$video_path = get_attached_file( $attachment_id );
	if ( is_string( $video_path ) && $video_path !== '' && is_file( $video_path ) ) {
		$dir  = dirname( $video_path );
		$base = pathinfo( $video_path, PATHINFO_FILENAME );
		$try  = [
			$dir . '/' . $base . '.vtt',
			$dir . '/' . $base . '.srt',
			$dir . '/captions.vtt',
			$dir . '/captions.srt',
		];
		$single_video_in_dir = fw_si_count_video_attachments_in_directory( $dir ) === 1;
		foreach ( $try as $path ) {
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			$basename = basename( $path );
			if ( ( $basename === 'captions.vtt' || $basename === 'captions.srt' ) && ! $single_video_in_dir ) {
				continue;
			}
			$upload_dir = wp_get_upload_dir();
			$base_dir   = isset( $upload_dir['basedir'] ) ? rtrim( $upload_dir['basedir'], '/' ) : '';
			$base_url   = isset( $upload_dir['baseurl'] ) ? rtrim( $upload_dir['baseurl'], '/' ) : '';
			if ( $base_dir !== '' && $base_url !== '' && strpos( $path, $base_dir ) === 0 ) {
				$relative = substr( $path, strlen( $base_dir ) );
				$track_url = $base_url . $relative;
				$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] FOUND via sidecar file=' . $path . ' url=' . $track_url );
				}
				return [ [
					'url'     => $track_url,
					'kind'    => 'captions',
					'srclang' => 'en',
					'label'   => '',
				] ];
			}
		}
	}

	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		fw_si_plugin_diagnostic_log( '[FW_SI_CC_URL] NO tracks found for aid=' . $attachment_id );
	}
	return [];
}

/**
 * From HTML containing <video>…<track>…</video>, extract all track tag attributes
 * for the video matching $video_src. Prefer kind="captions" over kind="subtitles".
 *
 * @param string $html Rendered post content.
 * @param string $video_src Video URL to match.
 * @return array[] Track attribute arrays.
 */
function fw_si_find_video_track_attrs_for_src( string $html, string $video_src ): array {
	$video_src_esc = preg_quote( $video_src, '#' );
	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		return [];
	}

	$tracks_captions  = [];
	$tracks_subtitles = [];

	foreach ( $videos[0] as $block ) {
		$has_our_src = (bool) preg_match( '#\b(?:src|href)=[\'"]([^\'"]*' . $video_src_esc . '[^\'"]*)[\'"]#i', $block )
			|| (bool) preg_match( '#<source[^>]+src=[\'"][^\'"]*' . $video_src_esc . '#i', $block );
		if ( ! $has_our_src ) {
			continue;
		}
		if ( preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			foreach ( $track_tags[0] as $tag ) {
				$attrs = fw_si_parse_track_tag_attrs( $tag );
				if ( $attrs === null ) {
					continue;
				}
				if ( $attrs['kind'] === 'captions' ) {
					$tracks_captions[] = $attrs;
				} else {
					$tracks_subtitles[] = $attrs;
				}
			}
		}
	}

	if ( ! empty( $tracks_captions ) ) {
		return $tracks_captions;
	}
	return $tracks_subtitles;
}

/**
 * Get track attributes from the first <video> block that has a <track>.
 *
 * @param string $html Rendered post content.
 * @return array[] Track attribute arrays.
 */
function fw_si_find_first_video_track_attrs_in_html( string $html ): array {
	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		return [];
	}
	foreach ( $videos[0] as $block ) {
		if ( ! preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			continue;
		}
		$tracks_captions  = [];
		$tracks_subtitles = [];
		foreach ( $track_tags[0] as $tag ) {
			$attrs = fw_si_parse_track_tag_attrs( $tag );
			if ( $attrs === null ) {
				continue;
			}
			if ( $attrs['kind'] === 'captions' ) {
				$tracks_captions[] = $attrs;
			} else {
				$tracks_subtitles[] = $attrs;
			}
		}
		if ( ! empty( $tracks_captions ) ) {
			return $tracks_captions;
		}
		if ( ! empty( $tracks_subtitles ) ) {
			return $tracks_subtitles;
		}
	}
	return [];
}

/**
 * Parse a single <track …> tag into an attributes array.
 *
 * @param string $tag Full <track …> tag HTML.
 * @return array|null Null when src is empty.
 */
function fw_si_parse_track_tag_attrs( string $tag ): ?array {
	$src     = '';
	$kind    = 'subtitles';
	$srclang = '';
	$label   = '';

	if ( preg_match( '#\bsrc=[\'"]([^\'"]+)[\'"]#i', $tag, $m ) ) {
		$src = trim( $m[1] );
	}
	if ( $src === '' ) {
		return null;
	}
	if ( preg_match( '#\bkind=[\'"]([^\'"]+)[\'"]#i', $tag, $m ) ) {
		$kind = strtolower( trim( $m[1] ) );
	}
	if ( preg_match( '#\bsrclang=[\'"]([^\'"]+)[\'"]#i', $tag, $m ) ) {
		$srclang = trim( $m[1] );
	}
	if ( preg_match( '#\blabel=[\'"]([^\'"]+)[\'"]#i', $tag, $m ) ) {
		$label = trim( $m[1] );
	}

	return [
		'url'     => $src,
		'kind'    => $kind,
		'srclang' => $srclang,
		'label'   => $label,
	];
}

/**
 * Normalize relative track URLs to absolute (browser-fetchable) URLs.
 *
 * @param array[] $tracks Track attribute arrays.
 * @return array[]
 */
function fw_si_normalize_track_urls( array $tracks ): array {
	$site = trailingslashit( home_url() );
	foreach ( $tracks as $i => $t ) {
		$url = $t['url'];
		if ( str_starts_with( $url, 'http' ) ) {
			continue;
		}
		if ( str_starts_with( $url, '/' ) ) {
			$parsed = wp_parse_url( $site );
			if ( ! is_array( $parsed ) ) {
				$parsed = [];
			}
			$origin = ( isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https' ) . '://' . ( isset( $parsed['host'] ) ? $parsed['host'] : '' );
			$tracks[ $i ]['url'] = $origin . $url;
		} else {
			$tracks[ $i ]['url'] = $site . $url;
		}
	}
	return $tracks;
}

/**
 * Count how many video attachments have their file in the given directory.
 * Used to allow captions.vtt only when the directory has exactly one video (unambiguous).
 *
 * @param string $dir Absolute directory path (e.g. from dirname( get_attached_file( $id ) )).
 * @return int
 */
function fw_si_count_video_attachments_in_directory( string $dir ): int {
	$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
	if ( $dir === '' ) {
		return 0;
	}
	$ids = get_posts( array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'post_mime_type' => 'video',
	) );
	if ( ! is_array( $ids ) ) {
		return 0;
	}
	$count = 0;
	foreach ( $ids as $aid ) {
		$path = get_attached_file( $aid );
		if ( ! is_string( $path ) || $path === '' ) {
			continue;
		}
		$att_dir = rtrim( str_replace( '\\', '/', dirname( $path ) ), '/' );
		if ( $att_dir === $dir ) {
			$count++;
		}
	}
	return $count;
}

/**
 * Post types to search for video embeds (post, page, public CPTs).
 *
 * @return string[]
 */
function fw_si_caption_post_type_list(): array {
	static $cached = null;
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$types = [ 'post', 'page' ];
	$public = get_post_types( [ 'public' => true ], 'names' );
	if ( is_array( $public ) ) {
		$types = array_merge( $types, array_values( $public ) );
	}
	$cached = array_values( array_unique( array_filter( $types, function ( $t ) {
		return is_string( $t ) && $t !== '' && $t !== 'attachment';
	} ) ) );
	return $cached;
}

/**
 * Safe SQL IN(...) fragment for fw_si_caption_post_type_list() (each value pre-prepared).
 *
 * @return string e.g. "'post','page'" for use inside IN (...).
 */
function fw_si_caption_post_type_sql_in(): string {
	static $cached = null;
	if ( is_string( $cached ) ) {
		return $cached;
	}
	$types = fw_si_caption_post_type_list();
	if ( empty( $types ) ) {
		$cached = "''";
		return $cached;
	}
	global $wpdb;
	$parts = [];
	foreach ( $types as $t ) {
		$parts[] = $wpdb->prepare( '%s', $t );
	}
	$cached = implode( ', ', $parts );
	return $cached;
}

/**
 * Find posts whose content contains the given attachment URL.
 *
 * @param string $url Attachment URL (e.g. full or relative).
 * @return int[] Post IDs.
 */
function fw_si_get_posts_containing_attachment_url( string $url ): array {
	if ( $url === '' ) {
		return [];
	}
	static $cache = [];
	if ( isset( $cache[ $url ] ) ) {
		return $cache[ $url ];
	}
	global $wpdb;
	$like    = '%' . $wpdb->esc_like( $url ) . '%';
	$type_in = fw_si_caption_post_type_sql_in();
	if ( $type_in === "''" ) {
		return [];
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_in from fw_si_caption_post_type_sql_in(); core table names from $wpdb.
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private','draft') AND post_type IN ({$type_in}) AND post_content LIKE %s",
		$like
	) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$cache[ $url ] = array_map( 'intval', (array) $ids );
	return $cache[ $url ];
}

/**
 * Find posts whose content references the given attachment ID in a video context
 * (block editor wp:video "id":123 or shortcode [video id="123"]).
 *
 * @param int $attachment_id Video attachment ID.
 * @return int[] Post IDs.
 */
function fw_si_get_posts_containing_video_attachment_id( int $attachment_id ): array {
	if ( $attachment_id <= 0 ) {
		return [];
	}
	static $cache = [];
	if ( isset( $cache[ $attachment_id ] ) ) {
		return $cache[ $attachment_id ];
	}
	global $wpdb;
	$id = (string) $attachment_id;
	$like_json1 = '%"id":' . $wpdb->esc_like( $id ) . '%';
	$like_json2 = '%"id": ' . $wpdb->esc_like( $id ) . '%';
	$like_shortcode1 = '%id="' . $wpdb->esc_like( $id ) . '"%';
	$like_shortcode2 = "%id='" . $wpdb->esc_like( $id ) . "'%";
	$type_in = fw_si_caption_post_type_sql_in();
	if ( $type_in === "''" ) {
		return [];
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_in from fw_si_caption_post_type_sql_in(); core table names from $wpdb.
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private','draft') AND post_type IN ({$type_in}) AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)",
		$like_json1,
		$like_json2,
		$like_shortcode1,
		$like_shortcode2
	) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$cache[ $attachment_id ] = array_map( 'intval', (array) $ids );
	return $cache[ $attachment_id ];
}

/**
 * From HTML that may contain <video src="..."> ... <track src="...">, find track src URLs
 * for the video that matches $video_src. Prefer kind="captions", then kind="subtitles".
 * Returns at most one track URL (the chosen one).
 *
 * @param string $html Post content (rendered).
 * @param string $video_src Video URL to match (attachment URL or same video).
 * @return string[] Track src URLs (local path or URL) — one element when found.
 */
function fw_si_find_video_tracks_for_src( string $html, string $video_src ): array {
	// Match <video ...>...</video> blocks that reference this video (by src or source).
	$video_src_esc = preg_quote( $video_src, '#' );
	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		return [];
	}

	$tracks_captions = [];
	$tracks_subtitles = [];

	foreach ( $videos[0] as $block ) {
		// This block is for our video if it contains the attachment URL in src or in <source src="...">
		$has_our_src = (bool) preg_match( '#\b(?:src|href)=[\'"]([^\'"]*' . $video_src_esc . '[^\'"]*)[\'"]#i', $block )
			|| (bool) preg_match( '#<source[^>]+src=[\'"][^\'"]*' . $video_src_esc . '#i', $block );
		if ( ! $has_our_src ) {
			continue;
		}
		// Collect <track> src; prefer kind="captions", then "subtitles". Attribute order may vary.
		if ( preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			foreach ( $track_tags[0] as $tag ) {
				$src  = '';
				$kind = 'subtitles';
				if ( preg_match( '#\bsrc=[\'"]([^\'"]+)[\'"]#i', $tag, $sm ) ) {
					$src = trim( $sm[1] );
				}
				if ( preg_match( '#\bkind=[\'"]([^\'"]+)[\'"]#i', $tag, $km ) ) {
					$kind = strtolower( trim( $km[1] ) );
				}
				if ( $src === '' ) {
					continue;
				}
				if ( $kind === 'captions' ) {
					$tracks_captions[] = $src;
				} else {
					$tracks_subtitles[] = $src;
				}
			}
		}
	}

	// Prefer captions, then subtitles; return first only to avoid duplicate text.
	if ( ! empty( $tracks_captions ) ) {
		return [ $tracks_captions[0] ];
	}
	if ( ! empty( $tracks_subtitles ) ) {
		return [ $tracks_subtitles[0] ];
	}
	return [];
}

/**
 * Get track src from the first <video> block that has a <track> (captions preferred).
 * Used when the post was found by attachment ID and URL match failed (e.g. block output differs).
 *
 * @param string $html Rendered post content.
 * @return string[] One track src or empty.
 */
function fw_si_find_first_video_tracks_in_html( string $html ): array {
	if ( ! preg_match_all( '#<video[^>]*>.*?</video>#is', $html, $videos ) ) {
		return [];
	}
	$tracks_captions = [];
	$tracks_subtitles = [];
	foreach ( $videos[0] as $block ) {
		if ( ! preg_match_all( '#<track\s[^>]+>#i', $block, $track_tags ) ) {
			continue;
		}
		foreach ( $track_tags[0] as $tag ) {
			$src  = '';
			$kind = 'subtitles';
			if ( preg_match( '#\bsrc=[\'"]([^\'"]+)[\'"]#i', $tag, $sm ) ) {
				$src = trim( $sm[1] );
			}
			if ( preg_match( '#\bkind=[\'"]([^\'"]+)[\'"]#i', $tag, $km ) ) {
				$kind = strtolower( trim( $km[1] ) );
			}
			if ( $src === '' ) {
				continue;
			}
			if ( $kind === 'captions' ) {
				$tracks_captions[] = $src;
			} else {
				$tracks_subtitles[] = $src;
			}
		}
		if ( ! empty( $tracks_captions ) || ! empty( $tracks_subtitles ) ) {
			if ( ! empty( $tracks_captions ) ) {
				return [ $tracks_captions[0] ];
			}
			return [ $tracks_subtitles[0] ];
		}
	}
	return [];
}

/**
 * Resolve track src (URL or path) to local file path and parse VTT/SRT to plain text.
 *
 * @param string $track_src URL or path from <track src="...">.
 * @return string Cue text or empty.
 */
function fw_si_parse_caption_file_to_text( string $track_src ): string {
	$path = fw_si_resolve_track_src_to_path( $track_src );
	if ( $path === '' || ! is_readable( $path ) ) {
		return '';
	}
	$raw = @file_get_contents( $path );
	if ( $raw === false || $raw === '' ) {
		return '';
	}
	$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	if ( $ext === 'vtt' ) {
		return fw_si_parse_vtt_to_text( $raw );
	}
	if ( $ext === 'srt' ) {
		return fw_si_parse_srt_to_text( $raw );
	}
	return '';
}

/**
 * Resolve track src to a local filesystem path (uploads only; no ABSPATH root reads).
 *
 * @param string $track_src URL or path.
 * @return string Absolute path or empty.
 */
function fw_si_resolve_track_src_to_path( string $track_src ): string {
	$track_src = trim( $track_src );
	if ( $track_src === '' ) {
		return '';
	}

	if ( str_starts_with( $track_src, 'http' ) ) {
		$path = function_exists( 'fw_si_uploads_local_path_from_url' )
			? fw_si_uploads_local_path_from_url( $track_src )
			: '';
		return ( $path !== '' && is_readable( $path ) ) ? $path : '';
	}

	$rel = ltrim( $track_src, '/' );
	if ( $rel === '' ) {
		return '';
	}

	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$needle = 'wp-content/uploads/';
		$pos      = strpos( $rel, $needle );
		if ( $pos !== false ) {
			$after = ltrim( substr( $rel, $pos + strlen( $needle ) ), '/' );
			if ( $after !== '' ) {
				$base_uploads = path_join( WP_CONTENT_DIR, 'uploads' );
				$cand         = path_join( $base_uploads, $after );
				$cand         = function_exists( 'fw_si_path_normalize' ) ? fw_si_path_normalize( $cand ) : $cand;
				if (
					$cand !== ''
					&& is_file( $cand )
					&& is_readable( $cand )
					&& function_exists( 'fw_si_path_is_under_directory' )
					&& fw_si_path_is_under_directory( $cand, $base_uploads )
				) {
					return $cand;
				}
			}
		}
	}

	$as_url = home_url( '/' . $rel );
	$path   = function_exists( 'fw_si_uploads_local_path_from_url' )
		? fw_si_uploads_local_path_from_url( $as_url )
		: '';
	return ( $path !== '' && is_readable( $path ) ) ? $path : '';
}

/**
 * Parse WebVTT content to plain text (cue text only).
 *
 * @param string $raw File content.
 * @return string Concatenated cue text.
 */
function fw_si_parse_vtt_to_text( string $raw ): string {
	$lines = preg_split( '/\r\n|\r|\n/', $raw );
	$text  = [];
	$in_cue = false;

	foreach ( $lines as $line ) {
		$line = trim( $line );
		if ( $line === '' ) {
			$in_cue = false;
			continue;
		}
		// Skip WEBVTT header and note lines
		if ( str_starts_with( $line, 'WEBVTT' ) || str_starts_with( $line, 'NOTE ' ) ) {
			continue;
		}
		// Timestamp line (optionally with cue text on same line: 00:00:00.000 --> 00:00:02.000 Text here)
		if ( preg_match( '/^\d{2}:\d{2}:\d{2}\.\d{3}\s*-->\s*\d{2}:\d{2}:\d{2}(?:\.\d{3})?\s*(.*)$/', $line, $same_line ) ) {
			$in_cue = true;
			if ( isset( $same_line[1] ) && trim( $same_line[1] ) !== '' ) {
				$line = preg_replace( '/<[^>]+>/', '', trim( $same_line[1] ) );
				if ( $line !== '' ) {
					$text[] = $line;
				}
			}
			continue;
		}
		if ( $in_cue && $line !== '' ) {
			$line = preg_replace( '/<[^>]+>/', '', $line );
			$text[] = $line;
		}
	}

	$out = fw_si_decode_extracted_text( implode( ' ', $text ) );
	return preg_replace( '/\s+/', ' ', trim( $out ) );
}

/**
 * Parse SRT content to plain text (subtitle text only).
 *
 * @param string $raw File content.
 * @return string Concatenated subtitle text.
 */
function fw_si_parse_srt_to_text( string $raw ): string {
	$lines = preg_split( '/\r\n|\r|\n/', $raw );
	$text  = [];
	$in_cue = false;

	foreach ( $lines as $line ) {
		$line = trim( $line );
		if ( $line === '' ) {
			$in_cue = false;
			continue;
		}
		// Numeric cue id
		if ( ctype_digit( $line ) ) {
			$in_cue = false;
			continue;
		}
		// Timestamp line (00:00:00,000 --> 00:00:02,000)
		if ( preg_match( '/^\d{2}:\d{2}:\d{2}[,.]\d{3}\s*-->\s*\d{2}:\d{2}:\d{2}/', $line ) ) {
			$in_cue = true;
			continue;
		}
		if ( $in_cue && $line !== '' ) {
			$line = preg_replace( '/<[^>]+>/', '', $line );
			$text[] = $line;
		}
	}

	$out = fw_si_decode_extracted_text( implode( ' ', $text ) );
	return preg_replace( '/\s+/', ' ', trim( $out ) );
}
