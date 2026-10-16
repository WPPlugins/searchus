<?php
/**
 * Result control: reorder organic results + paid inserts (Pr.1).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FW_SI_OPTION_RESULT_CONTROL_PINS', 'fw_si_result_control_pins' );
define( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS', 'fw_si_result_control_inserts' );
define( 'FW_SI_RESULT_CONTROL_MAX_RULES', 25 );
define( 'FW_SI_RESULT_CONTROL_MAX_INSERTS', 25 );
define( 'FW_SI_RESULT_CONTROL_INSERT_PREFIX', 'fw_si_inject:' );
define( 'FW_SI_OPTION_INJECTION_ID_SEQ', 'fw_si_injection_id_seq' );
define( 'FW_SI_OPTION_INJECTION_URL_REGISTRY', 'fw_si_injection_url_registry' );
/** Minimum UTF-8 character length for saved injection excerpts (admin + server). */
define( 'FW_SI_INJECTION_EXCERPT_MIN_CHARS', 120 );

/**
 * Whether merge (reorder + inserts) should run for this request.
 *
 * @param array $options Optional keys: apply_result_control (bool), context (string).
 */
function fw_si_result_control_should_apply_merge( array $options ): bool {
	if ( array_key_exists( 'apply_result_control', $options ) ) {
		return (bool) $options['apply_result_control'];
	}
	$ctx = isset( $options['context'] ) ? (string) $options['context'] : '';
	if ( $ctx === 'smart404' || $ctx === 'funnelwon_serp' ) {
		return true;
	}
	return false;
}

/**
 * Options for SERP block / 404 recovery.
 *
 * @param bool $is_404_recovery From render context.
 * @return array
 */
function fw_si_result_control_search_options_for_block( bool $is_404_recovery ): array {
	if ( $is_404_recovery ) {
		return [ 'apply_result_control' => true, 'context' => 'smart404' ];
	}
	$funnelwon = function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template();
	return [
		'apply_result_control' => $funnelwon,
		'context'              => $funnelwon ? 'funnelwon_serp' : 'theme_block',
	];
}

/**
 * Admin UI for Reordering + Inserts only when FunnelWon SERP template (Pr.2).
 */
function fw_si_result_control_admin_enabled(): bool {
	return function_exists( 'fw_si_use_funnelwon_serp_template' ) && fw_si_use_funnelwon_serp_template();
}

/**
 * Normalize query string for rule key (single site-wide rule per normalized key).
 */
function fw_si_result_control_normalize_query_key( string $query ): string {
	$q = preg_replace( '/\s+/', ' ', trim( $query ) );
	return strtolower( $q );
}

/**
 * Intent synonym groups as token sequences (canonical + each phrase), built once per request.
 *
 * @return array{groups:array<int,list<list<string>>>,single:array<string,list<int>>}
 */
function fw_si_result_control_synonym_groups(): array {
	static $cache = null;
	if ( $cache !== null ) {
		return $cache;
	}
	$cache = [ 'groups' => [], 'single' => [] ];
	if ( ! function_exists( 'fw_si_get_synonym_map' ) || ! function_exists( 'fw_si_tokenize' ) ) {
		return $cache;
	}
	$gid = 0;
	foreach ( fw_si_get_synonym_map() as $canonical => $phrases ) {
		$members = [];
		foreach ( array_merge( [ (string) $canonical ], (array) $phrases ) as $phrase ) {
			$seq = fw_si_tokenize( (string) $phrase );
			if ( ! empty( $seq ) ) {
				$members[ implode( ' ', $seq ) ] = $seq;
			}
		}
		if ( empty( $members ) ) {
			continue;
		}
		$cache['groups'][ $gid ] = array_values( $members );
		foreach ( $members as $seq ) {
			if ( count( $seq ) === 1 ) {
				$cache['single'][ $seq[0] ][] = $gid;
			}
		}
		++$gid;
	}
	return $cache;
}

/**
 * Start positions where $seq appears contiguously in $tokens.
 *
 * @return list<int>
 */
function fw_si_result_control_seq_positions( array $tokens, array $seq ): array {
	$out = [];
	$n   = count( $seq );
	$max = count( $tokens ) - $n;
	for ( $i = 0; $i <= $max; $i++ ) {
		if ( array_slice( $tokens, $i, $n ) === $seq ) {
			$out[] = $i;
		}
	}
	return $out;
}

/**
 * Visitor search as words plus the synonym groups it fully types (a multi-word synonym only counts when every word is typed, in order).
 *
 * @return array{words:array<string,bool>,groups:array<int,bool>}
 */
function fw_si_result_control_query_units( string $visitor_query ): array {
	$tokens = function_exists( 'fw_si_tokenize' ) ? fw_si_tokenize( $visitor_query ) : [];
	$units  = [ 'words' => array_fill_keys( $tokens, true ), 'groups' => [] ];
	if ( empty( $tokens ) ) {
		return $units;
	}
	foreach ( fw_si_result_control_synonym_groups()['groups'] as $gid => $members ) {
		foreach ( $members as $seq ) {
			if ( fw_si_result_control_seq_positions( $tokens, $seq ) ) {
				$units['groups'][ $gid ] = true;
				break;
			}
		}
	}
	return $units;
}

/**
 * Words a rule phrase requires. A multi-word synonym inside the phrase becomes one requirement for its group.
 *
 * @return list<array{0:string,1:string|int}> ['word', token] or ['group', gid]
 */
function fw_si_result_control_phrase_requirements( string $phrase ): array {
	static $cache = [];
	static $multi = null;
	if ( isset( $cache[ $phrase ] ) ) {
		return $cache[ $phrase ];
	}
	$tokens = function_exists( 'fw_si_tokenize' ) ? fw_si_tokenize( $phrase ) : [];
	if ( empty( $tokens ) ) {
		$cache[ $phrase ] = [];
		return [];
	}
	if ( $multi === null ) {
		$multi = [];
		foreach ( fw_si_result_control_synonym_groups()['groups'] as $gid => $members ) {
			foreach ( $members as $seq ) {
				if ( count( $seq ) > 1 ) {
					$multi[] = [ $gid, $seq ];
				}
			}
		}
		usort(
			$multi,
			static function ( $a, $b ) {
				return count( $b[1] ) <=> count( $a[1] );
			}
		);
	}
	$used = array_fill( 0, count( $tokens ), false );
	$reqs = [];
	foreach ( $multi as $m ) {
		$len = count( $m[1] );
		foreach ( fw_si_result_control_seq_positions( $tokens, $m[1] ) as $start ) {
			if ( in_array( true, array_slice( $used, $start, $len ), true ) ) {
				continue;
			}
			for ( $i = $start; $i < $start + $len; $i++ ) {
				$used[ $i ] = true;
			}
			$reqs[ 'g:' . $m[0] ] = [ 'group', $m[0] ];
		}
	}
	foreach ( $tokens as $i => $t ) {
		if ( ! $used[ $i ] ) {
			$reqs[ 'w:' . $t ] = [ 'word', $t ];
		}
	}
	$cache[ $phrase ] = array_values( $reqs );
	return $cache[ $phrase ];
}

/**
 * How many words of the phrase the visitor search covers when it covers all of them; 0 when any word is missing.
 * A word is covered by the same word or by a typed single-word synonym of it.
 *
 * @param array{words:array<string,bool>,groups:array<int,bool>} $units From fw_si_result_control_query_units().
 */
function fw_si_result_control_phrase_match_size( string $phrase, array $units ): int {
	$reqs = fw_si_result_control_phrase_requirements( $phrase );
	if ( empty( $reqs ) || empty( $units['words'] ) ) {
		return 0;
	}
	$single = fw_si_result_control_synonym_groups()['single'];
	foreach ( $reqs as $req ) {
		if ( $req[0] === 'group' ) {
			if ( empty( $units['groups'][ $req[1] ] ) ) {
				return 0;
			}
			continue;
		}
		if ( ! empty( $units['words'][ $req[1] ] ) ) {
			continue;
		}
		$covered = false;
		foreach ( $single[ $req[1] ] ?? [] as $gid ) {
			if ( ! empty( $units['groups'][ $gid ] ) ) {
				$covered = true;
				break;
			}
		}
		if ( ! $covered ) {
			return 0;
		}
	}
	return count( $reqs );
}

/**
 * Largest match size among comma-separated phrases (comma = OR); 0 when none match.
 */
function fw_si_result_control_phrases_match_size( string $phrases_csv, string $visitor_query ): int {
	$units = fw_si_result_control_query_units( $visitor_query );
	if ( empty( $units['words'] ) ) {
		return 0;
	}
	$best = 0;
	foreach ( array_map( 'trim', explode( ',', $phrases_csv ) ) as $phrase ) {
		if ( $phrase !== '' ) {
			$best = max( $best, fw_si_result_control_phrase_match_size( $phrase, $units ) );
		}
	}
	return $best;
}

/**
 * Visitor query matches comma-separated phrases (OR); each phrase needs all of its words in the search. Locked #4.
 */
function fw_si_result_control_matches_phrases_or( string $phrases_csv, string $visitor_query ): bool {
	return fw_si_result_control_phrases_match_size( $phrases_csv, $visitor_query ) > 0;
}

/**
 * Reordering tab: single saved query string vs visitor query (same all-words rule as one phrase).
 */
function fw_si_result_control_matches_saved_pin_query( string $saved_query, string $visitor_query ): bool {
	return fw_si_result_control_matches_phrases_or( $saved_query, $visitor_query );
}

/**
 * @return array{rules:array<string,array>}
 */
function fw_si_result_control_get_pins_raw(): array {
	$raw = get_option( FW_SI_OPTION_RESULT_CONTROL_PINS, [] );
	if ( ! is_array( $raw ) ) {
		return [ 'rules' => [] ];
	}
	$rules = isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : [];
	return [ 'rules' => $rules ];
}

/**
 * @return list<array<string,mixed>>
 */
function fw_si_result_control_get_inserts_raw(): array {
	$raw = get_option( FW_SI_OPTION_RESULT_CONTROL_INSERTS, [] );
	if ( ! is_array( $raw ) ) {
		return [];
	}
	$rows = isset( $raw['rows'] ) && is_array( $raw['rows'] ) ? $raw['rows'] : [];
	$out  = [];
	foreach ( $rows as $row ) {
		if ( is_array( $row ) ) {
			$out[] = $row;
		}
	}
	return $out;
}

/**
 * Allowed injection content_type values (SERP type class family).
 *
 * @return list<string>
 */
function fw_si_injection_allowed_content_types(): array {
	return [ 'post', 'page', 'product', 'image', 'document', 'pdf', 'video', 'audio' ];
}

/**
 * @param string $raw Raw content_type from client.
 */
function fw_si_injection_sanitize_content_type( string $raw ): string {
	$c = sanitize_key( $raw );
	return in_array( $c, fw_si_injection_allowed_content_types(), true ) ? $c : 'post';
}

/**
 * Map stored content_type to SERP CSS modifier (matches organic fw-si-serp-result--type-*).
 */
function fw_si_injection_content_type_to_serp_class( string $ctype ): string {
	$ctype = sanitize_key( $ctype );
	$map   = [
		'document'    => 'doc',
		'video_embed' => 'video',
	];
	$slug = isset( $map[ $ctype ] ) ? $map[ $ctype ] : $ctype;
	if ( ! preg_match( '/^[a-z0-9_\-]{1,32}$/', $slug ) ) {
		return 'post';
	}
	return $slug;
}

/**
 * Map injection content_type to fw-si-media-modal data-media-modal value (empty = not a file preview card).
 *
 * @param string $ctype Stored content_type (e.g. pdf, video).
 * @return string pdf|video|video_embed|audio|document or ''.
 */
function fw_si_injection_content_type_to_media_modal_kind( string $ctype ): string {
	$ctype = sanitize_key( $ctype );
	$map   = [
		'pdf'         => 'pdf',
		'video'       => 'video',
		'video_embed' => 'video_embed',
		'audio'       => 'audio',
		'document'    => 'document',
	];
	return isset( $map[ $ctype ] ) ? $map[ $ctype ] : '';
}

/**
 * Whether URL host is allowed for iframe video embeds (https only).
 *
 * @param string $url Full URL.
 * @return bool
 */
function fw_si_injection_is_allowed_video_embed_src( string $url ): bool {
	$p = wp_parse_url( $url );
	if ( ! is_array( $p ) || empty( $p['scheme'] ) || strtolower( (string) $p['scheme'] ) !== 'https' ) {
		return false;
	}
	if ( empty( $p['host'] ) ) {
		return false;
	}
	$host = strtolower( (string) $p['host'] );
	$host = preg_replace( '/^www\./', '', $host );
	$allowed_roots = [
		'youtube.com',
		'youtube-nocookie.com',
		'youtu.be',
		'm.youtube.com',
		'player.vimeo.com',
		'vimeo.com',
		'player.cloudinary.com',
		'loom.com',
	];
	foreach ( $allowed_roots as $root ) {
		if ( $host === $root ) {
			return true;
		}
		if ( strlen( $host ) > strlen( $root ) && substr( $host, -( strlen( $root ) + 1 ) ) === '.' . $root ) {
			return true;
		}
	}
	return false;
}

/**
 * Normalize YouTube/Vimeo-style links to an iframe-ready embed URL.
 *
 * @param string $url Sanitized https URL.
 * @return string
 */
function fw_si_injection_normalize_known_video_embed_providers( string $url ): string {
	$p = wp_parse_url( $url );
	if ( ! is_array( $p ) || empty( $p['host'] ) ) {
		return $url;
	}
	$host = strtolower( preg_replace( '/^www\./', '', (string) $p['host'] ) );
	$path = isset( $p['path'] ) ? (string) $p['path'] : '';

	if ( ( $host === 'youtube.com' || $host === 'youtube-nocookie.com' || $host === 'm.youtube.com' ) && strpos( $path, '/watch' ) !== false && ! empty( $p['query'] ) ) {
		parse_str( (string) $p['query'], $q );
		if ( ! empty( $q['v'] ) && preg_match( '/^[a-zA-Z0-9_-]{6,}$/', (string) $q['v'] ) ) {
			return 'https://www.youtube.com/embed/' . preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $q['v'] );
		}
	}

	if ( $host === 'youtu.be' && $path !== '' && $path !== '/' ) {
		$id = trim( $path, '/' );
		if ( preg_match( '/^[a-zA-Z0-9_-]{6,}$/', $id ) ) {
			return 'https://www.youtube.com/embed/' . $id;
		}
	}

	if ( ( $host === 'vimeo.com' || $host === 'www.vimeo.com' ) && preg_match( '#^/(\d{6,})(?:/|$)#', $path, $vm ) ) {
		return 'https://player.vimeo.com/video/' . (int) $vm[1];
	}

	return $url;
}

/**
 * Normalize injection URL for content_type video_embed: plain https URL, or iframe embed code with src=.
 *
 * @param string $raw User input.
 * @return string Empty if invalid.
 */
function fw_si_injection_normalize_video_embed_url( string $raw ): string {
	$raw = trim( (string) $raw );
	if ( $raw === '' ) {
		return '';
	}
	$candidate = $raw;
	if ( stripos( $raw, '<iframe' ) !== false || preg_match( '/\bsrc\s*=\s*["\']/', $raw ) ) {
		if ( preg_match( '/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $raw, $m ) ) {
			$candidate = html_entity_decode( trim( (string) $m[1] ), ENT_QUOTES, 'UTF-8' );
		} else {
			return '';
		}
	}
	$url = esc_url_raw( $candidate );
	if ( $url === '' ) {
		return '';
	}
	$url = fw_si_injection_normalize_known_video_embed_providers( $url );
	$url = esc_url_raw( $url );
	if ( $url === '' || ! fw_si_injection_is_allowed_video_embed_src( $url ) ) {
		return '';
	}
	return $url;
}

/**
 * True if URL is a YouTube iframe embed (youtube.com/embed/… or youtube-nocookie).
 *
 * @param string $url Full URL.
 * @return bool
 */
function fw_si_injection_is_youtube_embed_url( string $url ): bool {
	$p = wp_parse_url( $url );
	if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['path'] ) ) {
		return false;
	}
	$host = strtolower( preg_replace( '/^www\./', '', (string) $p['host'] ) );
	if ( $host !== 'youtube.com' && $host !== 'youtube-nocookie.com' && $host !== 'm.youtube.com' ) {
		return false;
	}
	return strpos( (string) $p['path'], '/embed/' ) === 0;
}

/**
 * Video id from /embed/VIDEO_ID path.
 *
 * @param string $url Full URL.
 * @return string
 */
function fw_si_injection_youtube_embed_video_id( string $url ): string {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( $path === '' ) {
		return '';
	}
	if ( preg_match( '#/embed/([a-zA-Z0-9_-]{6,})#', $path, $m ) ) {
		return (string) $m[1];
	}
	return '';
}

/**
 * Read YouTube query flags from a saved embed URL (for admin edit form).
 *
 * @param string $url Full URL.
 * @return array{rel:bool,modestbranding:bool,controls_hide:bool,autoplay:bool,muted:bool,loop:bool,start:string}
 */
function fw_si_injection_parse_youtube_embed_options_from_url( string $url ): array {
	$out = [
		'rel'            => false,
		'modestbranding' => false,
		'controls_hide'  => false,
		'autoplay'       => false,
		'muted'          => false,
		'loop'           => false,
		'start'          => '',
	];
	if ( ! fw_si_injection_is_youtube_embed_url( $url ) ) {
		return $out;
	}
	$qraw = (string) wp_parse_url( $url, PHP_URL_QUERY );
	parse_str( $qraw, $q );
	if ( ! is_array( $q ) ) {
		return $out;
	}
	$out['rel']            = isset( $q['rel'] ) && (string) $q['rel'] === '0';
	$out['modestbranding'] = isset( $q['modestbranding'] ) && in_array( (string) $q['modestbranding'], [ '1', 'true' ], true );
	$out['controls_hide']  = isset( $q['controls'] ) && (string) $q['controls'] === '0';
	$out['autoplay']       = isset( $q['autoplay'] ) && in_array( (string) $q['autoplay'], [ '1', 'true' ], true );
	$out['muted']          = isset( $q['muted'] ) && in_array( (string) $q['muted'], [ '1', 'true' ], true );
	$out['loop']           = isset( $q['loop'] ) && in_array( (string) $q['loop'], [ '1', 'true' ], true );
	if ( isset( $q['start'] ) && (string) $q['start'] !== '' && ctype_digit( (string) $q['start'] ) ) {
		$out['start'] = (string) (int) $q['start'];
	}
	return $out;
}

/**
 * Apply admin YouTube UI (checkboxes + start) to embed URL. Checkbox "1" sets param; "0" removes it. Avoids duplicate keys.
 *
 * @param string $url Normalized embed URL.
 * @param array  $ui  Keys: rel, modestbranding, controls_hide, autoplay, muted, loop as '0'|'1'; optional start (digits only to set).
 * @return string
 */
function fw_si_injection_apply_youtube_embed_ui_to_url( string $url, array $ui ): string {
	if ( ! fw_si_injection_is_youtube_embed_url( $url ) ) {
		return $url;
	}
	$p = wp_parse_url( $url );
	if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['path'] ) ) {
		return $url;
	}
	parse_str( isset( $p['query'] ) ? (string) $p['query'] : '', $q );
	if ( ! is_array( $q ) ) {
		$q = [];
	}
	$map = [
		'rel'            => [ 'param' => 'rel', 'on' => '0' ],
		'modestbranding' => [ 'param' => 'modestbranding', 'on' => '1' ],
		'controls_hide'  => [ 'param' => 'controls', 'on' => '0' ],
		'autoplay'       => [ 'param' => 'autoplay', 'on' => '1' ],
		'muted'          => [ 'param' => 'muted', 'on' => '1' ],
		'loop'           => [ 'param' => 'loop', 'on' => '1' ],
	];
	foreach ( $map as $ui_key => $cfg ) {
		if ( ! isset( $ui[ $ui_key ] ) ) {
			continue;
		}
		$v = (string) $ui[ $ui_key ];
		if ( $v === '1' ) {
			$q[ $cfg['param'] ] = $cfg['on'];
		} elseif ( $v === '0' ) {
			unset( $q[ $cfg['param'] ] );
		}
	}
	if ( isset( $ui['loop'] ) && (string) $ui['loop'] === '1' ) {
		$vid = fw_si_injection_youtube_embed_video_id( $url );
		if ( $vid !== '' ) {
			$q['playlist'] = $vid;
		}
	} elseif ( isset( $ui['loop'] ) && (string) $ui['loop'] === '0' ) {
		unset( $q['loop'] );
		$vid = fw_si_injection_youtube_embed_video_id( $url );
		if ( $vid !== '' && isset( $q['playlist'] ) && (string) $q['playlist'] === $vid ) {
			unset( $q['playlist'] );
		}
	}
	if ( isset( $ui['start'] ) ) {
		$st = trim( (string) $ui['start'] );
		if ( $st !== '' && ctype_digit( $st ) ) {
			$n = (int) $st;
			if ( $n >= 0 && $n <= 86400 ) {
				$q['start'] = (string) $n;
			}
		}
	}
	ksort( $q );
	$new_q = http_build_query( $q, '', '&', PHP_QUERY_RFC3986 );
	$scheme = ! empty( $p['scheme'] ) ? (string) $p['scheme'] : 'https';
	$host   = (string) $p['host'];
	$port   = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
	$path   = (string) $p['path'];
	$frag   = isset( $p['fragment'] ) ? '#' . (string) $p['fragment'] : '';
	$built  = $scheme . '://' . $host . $port . $path . ( $new_q !== '' ? '?' . $new_q : '' ) . $frag;
	$saved  = esc_url_raw( $built );
	return $saved !== '' ? $saved : $url;
}

/**
 * Stable key for “same embed” when query string holds player flags (YouTube rel=, etc.).
 * Compare scheme + host + port + path only (no query/fragment).
 *
 * @param string $url Full URL.
 * @return string
 */
function fw_si_injection_video_embed_url_identity( string $url ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	$p = wp_parse_url( $url );
	if ( ! is_array( $p ) || empty( $p['host'] ) ) {
		return strtolower( $url );
	}
	$scheme = ! empty( $p['scheme'] ) ? strtolower( (string) $p['scheme'] ) : 'https';
	$host   = strtolower( (string) $p['host'] );
	$port   = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
	$path   = isset( $p['path'] ) ? (string) $p['path'] : '/';
	return $scheme . '://' . $host . $port . $path;
}

/**
 * UTF-8-safe excerpt length for validation (trimmed).
 */
function fw_si_injection_excerpt_char_length( string $text ): int {
	$t = trim( $text );
	if ( function_exists( 'mb_strlen' ) ) {
		return (int) mb_strlen( $t, 'UTF-8' );
	}
	return strlen( $t );
}

/**
 * @return array<string,string>
 */
function fw_si_injection_registry_get(): array {
	$r = get_option( FW_SI_OPTION_INJECTION_URL_REGISTRY, [] );
	return is_array( $r ) ? $r : [];
}

/**
 * @param array<string,string> $reg
 */
function fw_si_injection_registry_save( array $reg ): void {
	update_option( FW_SI_OPTION_INJECTION_URL_REGISTRY, $reg, false );
}

/**
 * Keep monotonic seq >= highest INJ-n seen.
 */
function fw_si_injection_bump_seq_if_needed( string $iid ): void {
	if ( preg_match( '/^INJ-(\d+)$/i', $iid, $m ) ) {
		$n   = (int) $m[1];
		$cur = (int) get_option( FW_SI_OPTION_INJECTION_ID_SEQ, 0 );
		if ( $n > $cur ) {
			update_option( FW_SI_OPTION_INJECTION_ID_SEQ, $n, false );
		}
	}
}

function fw_si_injection_normalize_registry_key( string $url ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	$raw = esc_url_raw( $url );
	// Same third-party embed path: keep one registry slot when only query (player flags) changes.
	if ( $raw !== '' && function_exists( 'fw_si_injection_is_allowed_video_embed_src' ) && fw_si_injection_is_allowed_video_embed_src( $raw )
		&& function_exists( 'fw_si_injection_video_embed_url_identity' ) ) {
		return strtolower( fw_si_injection_video_embed_url_identity( $raw ) );
	}
	return strtolower( $url );
}

/**
 * Add url→id pairs from live rows when missing (does not remove keys — survives delete).
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,string>      $reg
 * @return array<string,string>
 */
function fw_si_injection_registry_backfill_from_rows( array $rows, array $reg ): array {
	$out = $reg;
	foreach ( $rows as $r ) {
		if ( ! is_array( $r ) ) {
			continue;
		}
		$u = isset( $r['url'] ) ? esc_url_raw( trim( (string) $r['url'] ) ) : '';
		if ( $u === '' ) {
			continue;
		}
		$k   = fw_si_injection_normalize_registry_key( $u );
		$rid = isset( $r['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $r['injection_id'] ) : '';
		if ( $k !== '' && $rid !== '' && ! isset( $out[ $k ] ) ) {
			$out[ $k ] = $rid;
		}
		fw_si_injection_bump_seq_if_needed( $rid );
	}
	return $out;
}

/**
 * Allocate new INJ-n and register URL (mutates $reg).
 */
function fw_si_injection_allocate_new_id( string $url_key, array &$reg ): string {
	$seq = (int) get_option( FW_SI_OPTION_INJECTION_ID_SEQ, 0 );
	$seq++;
	update_option( FW_SI_OPTION_INJECTION_ID_SEQ, $seq, false );
	$iid            = 'INJ-' . $seq;
	$reg[ $url_key ] = $iid;
	return $iid;
}

/**
 * First pin rule whose saved query matches visitor query (any rule key order).
 *
 * @return array{query_saved:string,order:array}|null
 */
function fw_si_result_control_find_matching_pin_rule( string $visitor_query ): ?array {
	$data = fw_si_result_control_get_pins_raw();
	$vn   = fw_si_result_control_normalize_query_key( $visitor_query );
	if ( $vn !== '' && isset( $data['rules'][ $vn ] ) && is_array( $data['rules'][ $vn ] ) ) {
		$rule = $data['rules'][ $vn ];
		$qs   = isset( $rule['query_saved'] ) ? (string) $rule['query_saved'] : '';
		$ord  = isset( $rule['order'] ) && is_array( $rule['order'] ) ? array_values( $rule['order'] ) : [];
		if ( $qs !== '' ) {
			return [ 'query_saved' => $qs, 'order' => $ord ];
		}
	}
	// Closest rule wins: most matched words, then saved order.
	$best      = null;
	$best_size = 0;
	foreach ( $data['rules'] as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$qs = isset( $rule['query_saved'] ) ? (string) $rule['query_saved'] : '';
		if ( $qs === '' ) {
			continue;
		}
		$size = fw_si_result_control_phrases_match_size( $qs, $visitor_query );
		if ( $size <= $best_size ) {
			continue;
		}
		$best_size = $size;
		$best      = [
			'query_saved' => $qs,
			'order'       => isset( $rule['order'] ) && is_array( $rule['order'] ) ? array_values( $rule['order'] ) : [],
		];
	}
	return $best;
}

/**
 * After Slot (1–5) changes on the Injections tab, update every saved reorder rule that lists this injection
 * so its 1-based position in that rule’s order matches $slot (same meaning as “Injected N” / reorder save).
 *
 * @param string $injection_id Sanitized INJ-* id (no prefix).
 * @param int    $slot         Target position 1–5.
 */
function fw_si_result_control_sync_pin_rules_injection_position( string $injection_id, int $slot ): void {
	if ( ! defined( 'FW_SI_OPTION_RESULT_CONTROL_PINS' ) || ! defined( 'FW_SI_RESULT_CONTROL_INSERT_PREFIX' ) ) {
		return;
	}
	$iid = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $injection_id );
	if ( $iid === '' ) {
		return;
	}
	$slot = max( 1, min( 5, (int) $slot ) );
	$key  = FW_SI_RESULT_CONTROL_INSERT_PREFIX . $iid;
	$data = get_option( FW_SI_OPTION_RESULT_CONTROL_PINS, [] );
	if ( ! is_array( $data ) || ! isset( $data['rules'] ) || ! is_array( $data['rules'] ) ) {
		return;
	}
	$rules   = $data['rules'];
	$changed = false;
	foreach ( $rules as $rk => $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$ord = isset( $rule['order'] ) && is_array( $rule['order'] ) ? array_values( $rule['order'] ) : [];
		$has = false;
		foreach ( $ord as $e ) {
			if ( (string) $e === $key ) {
				$has = true;
				break;
			}
		}
		if ( ! $has ) {
			continue;
		}
		$without = [];
		foreach ( $ord as $e ) {
			if ( (string) $e !== $key ) {
				$without[] = $e;
			}
		}
		$insert_at = min( max( 0, $slot - 1 ), count( $without ) );
		$new_ord   = $without;
		array_splice( $new_ord, $insert_at, 0, [ $key ] );
		if ( ! isset( $rules[ $rk ] ) || ! is_array( $rules[ $rk ] ) ) {
			continue;
		}
		$rules[ $rk ]['order'] = $new_ord;
		$changed                = true;
	}
	if ( $changed ) {
		update_option( FW_SI_OPTION_RESULT_CONTROL_PINS, [ 'rules' => $rules ], false );
	}
}

/**
 * Reorder $all_ids: ids listed in $pin_order first (that exist in $all_ids), then remainder in original order.
 *
 * @param array<int|string,mixed> $all_ids
 * @param array<int,mixed>        $pin_order
 * @return list<mixed>
 */
function fw_si_result_control_reorder_ids( array $all_ids, array $pin_order ): array {
	$all_ids    = array_values( $all_ids );
	$in_all     = [];
	$all_lookup = [];
	foreach ( $all_ids as $id ) {
		$in_all[] = $id;
		foreach ( fw_si_result_control_id_lookup_keys( $id ) as $lk ) {
			$all_lookup[ $lk ] = $id;
		}
	}
	$placed = [];
	$used   = [];
	foreach ( $pin_order as $want ) {
		$resolved = null;
		foreach ( fw_si_result_control_id_lookup_keys( $want ) as $lk ) {
			if ( isset( $all_lookup[ $lk ] ) ) {
				$resolved = $all_lookup[ $lk ];
				break;
			}
		}
		if ( $resolved === null ) {
			continue;
		}
		$uk = fw_si_result_control_canonical_id_key( $resolved );
		if ( isset( $used[ $uk ] ) ) {
			continue;
		}
		$used[ $uk ]  = true;
		$placed[]     = $resolved;
	}
	$rest = [];
	foreach ( $in_all as $id ) {
		$uk = fw_si_result_control_canonical_id_key( $id );
		if ( ! isset( $used[ $uk ] ) ) {
			$used[ $uk ] = true;
			$rest[]      = $id;
		}
	}
	return array_merge( $placed, $rest );
}

/**
 * @return list<string>
 */
function fw_si_result_control_id_lookup_keys( $id ): array {
	$keys = [];
	if ( is_int( $id ) || ( is_string( $id ) && is_numeric( $id ) && (string) (int) $id === (string) $id ) ) {
		$n = (int) $id;
		$keys[] = (string) $n;
		$keys[] = $n;
	} else {
		$s = (string) $id;
		if ( $s !== '' ) {
			$keys[] = $s;
		}
	}
	return array_unique( $keys, SORT_REGULAR );
}

function fw_si_result_control_canonical_id_key( $id ): string {
	if ( is_string( $id ) && str_starts_with( $id, FW_SI_RESULT_CONTROL_INSERT_PREFIX ) ) {
		return $id;
	}
	if ( is_int( $id ) || ( is_string( $id ) && is_numeric( $id ) ) ) {
		return 'n:' . (int) $id;
	}
	return 's:' . (string) $id;
}

function fw_si_result_control_is_synthetic_result_id( $id ): bool {
	return is_string( $id ) && str_starts_with( $id, FW_SI_RESULT_CONTROL_INSERT_PREFIX );
}

/**
 * Get value from id-keyed map trying int/string variants.
 *
 * @param array<string|int,mixed> $map
 * @return mixed|null
 */
function fw_si_result_control_map_get( array $map, $id ) {
	foreach ( fw_si_result_control_id_lookup_keys( $id ) as $k ) {
		if ( array_key_exists( $k, $map ) ) {
			return $map[ $k ];
		}
	}
	return null;
}

/**
 * Inserts matching visitor query, sorted by slot 1–5 then injection_id.
 *
 * @return list<array<string,mixed>>
 */
function fw_si_result_control_matching_inserts_sorted( string $visitor_query ): array {
	$rows = fw_si_result_control_get_inserts_raw();
	$hit  = [];
	foreach ( $rows as $row ) {
		$queries = isset( $row['queries'] ) ? (string) $row['queries'] : '';
		$iid     = isset( $row['injection_id'] ) ? (string) $row['injection_id'] : '';
		if ( $queries === '' || $iid === '' ) {
			continue;
		}
		if ( ! fw_si_result_control_matches_phrases_or( $queries, $visitor_query ) ) {
			continue;
		}
		$slot = isset( $row['slot'] ) ? (int) $row['slot'] : 1;
		if ( $slot < 1 ) {
			$slot = 1;
		}
		if ( $slot > 5 ) {
			$slot = 5;
		}
		$row['_slot'] = $slot;
		$hit[]      = $row;
	}
	usort(
		$hit,
		static function ( $a, $b ) {
			$sa = (int) ( $a['_slot'] ?? 1 );
			$sb = (int) ( $b['_slot'] ?? 1 );
			if ( $sa !== $sb ) {
				return $sa <=> $sb;
			}
			return strcmp( (string) ( $a['injection_id'] ?? '' ), (string) ( $b['injection_id'] ?? '' ) );
		}
	);
	return $hit;
}

/**
 * Skip insert when URL already present in organic results for this payload.
 */
function fw_si_result_control_organic_has_url( array $payload, string $url_norm ): bool {
	$url_norm = strtolower( trim( $url_norm ) );
	if ( $url_norm === '' ) {
		return false;
	}
	$urls = isset( $payload['urls'] ) && is_array( $payload['urls'] ) ? $payload['urls'] : [];
	foreach ( $urls as $u ) {
		if ( ! is_string( $u ) ) {
			continue;
		}
		if ( strtolower( trim( $u ) ) === $url_norm ) {
			return true;
		}
	}
	return false;
}

/**
 * Probe an image URL for SERP meta (dimensions, file size, MIME). Local attachments use WP metadata; remote uses HTTP (capped download).
 *
 * @return array{width:int,height:int,file_size_bytes:int,mime:string}
 */
function fw_si_injection_probe_image_url( string $url ): array {
	$out = [
		'width'           => 0,
		'height'          => 0,
		'file_size_bytes' => 0,
		'mime'            => '',
	];
	$url = esc_url_raw( trim( $url ) );
	if ( $url === '' ) {
		return $out;
	}
	// Strip ?query and #fragment so attachment lookup and HTTP fetch match the real file URL.
	$url_for_probe = preg_replace( '/[?#].*$/', '', $url );
	if ( $url_for_probe === '' ) {
		$url_for_probe = $url;
	}
	if ( function_exists( 'attachment_url_to_postid' ) ) {
		$aid = (int) attachment_url_to_postid( $url_for_probe );
		if ( $aid > 0 ) {
			$am = wp_get_attachment_metadata( $aid );
			if ( is_array( $am ) ) {
				$out['width']  = isset( $am['width'] ) ? (int) $am['width'] : 0;
				$out['height'] = isset( $am['height'] ) ? (int) $am['height'] : 0;
			}
			$file = get_attached_file( $aid );
			if ( is_string( $file ) && $file !== '' && is_readable( $file ) ) {
				$sz = @filesize( $file );
				if ( is_int( $sz ) && $sz > 0 ) {
					$out['file_size_bytes'] = $sz;
				}
			}
			$m = get_post_mime_type( $aid );
			if ( is_string( $m ) && $m !== '' ) {
				$out['mime'] = $m;
			}
			return $out;
		}
	}
	global $wp_version;
	$args = [
		'timeout'     => 8,
		'redirection' => 3,
		'headers'     => [
			'Accept' => 'image/*,*/*;q=0.8',
		],
	];
	if ( isset( $wp_version ) && version_compare( (string) $wp_version, '6.2', '>=' ) ) {
		$args['limit_response_size'] = 786432;
	}
	$response = wp_remote_get( $url_for_probe, $args );
	if ( is_wp_error( $response ) ) {
		return $out;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 400 ) {
		return $out;
	}
	$ctype = wp_remote_retrieve_header( $response, 'content-type' );
	if ( is_string( $ctype ) && $ctype !== '' ) {
		$out['mime'] = trim( (string) strtok( $ctype, ';' ) );
	}
	$cl = wp_remote_retrieve_header( $response, 'content-length' );
	if ( is_string( $cl ) && is_numeric( $cl ) ) {
		$out['file_size_bytes'] = (int) $cl;
	}
	$body = wp_remote_retrieve_body( $response );
	if ( $body !== '' && function_exists( 'getimagesizefromstring' ) ) {
		$info = @getimagesizefromstring( $body );
		if ( is_array( $info ) && isset( $info[0], $info[1] ) ) {
			$out['width']  = (int) $info[0];
			$out['height'] = (int) $info[1];
			if ( isset( $info['mime'] ) && is_string( $info['mime'] ) && $info['mime'] !== '' ) {
				$out['mime'] = $info['mime'];
			}
		}
		$blen = strlen( $body );
		if ( $out['file_size_bytes'] <= 0 && $blen > 0 ) {
			$out['file_size_bytes'] = $blen;
		}
	}
	return $out;
}

/**
 * Build synthetic row maps for one insert.
 *
 * @return array{synthetic_key:string,title:string,url:string,excerpt:string,meta:array,hero_image?:string}
 */
function fw_si_result_control_synthetic_row_data( array $row, array $payload_before_inserts ): ?array {
	$iid = isset( $row['injection_id'] ) ? (string) $row['injection_id'] : '';
	if ( $iid === '' ) {
		return null;
	}
	$url = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
	if ( $url === '' ) {
		return null;
	}
	$url = esc_url_raw( $url );
	if ( $url === '' ) {
		return null;
	}
	if ( fw_si_result_control_organic_has_url( $payload_before_inserts, $url ) ) {
		return null;
	}
	$title   = isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '';
	$excerpt = isset( $row['excerpt'] ) ? sanitize_textarea_field( (string) $row['excerpt'] ) : '';
	$ctype   = fw_si_injection_sanitize_content_type( isset( $row['content_type'] ) ? (string) $row['content_type'] : 'post' );
	$no_syn_excerpt_types = [ 'image', 'pdf', 'video', 'video_embed', 'audio', 'document' ];
	if ( in_array( $ctype, $no_syn_excerpt_types, true ) ) {
		$excerpt = '';
	}
	$key     = FW_SI_RESULT_CONTROL_INSERT_PREFIX . $iid;
	$meta    = [
		'type'          => $ctype,
		'injection_id'  => $iid,
		'fw_si_insert'  => true,
		'promoted'      => true,
		'url'           => $url,
	];
	$hero_image = '';
	if ( $ctype === 'product' ) {
		$prod_img = isset( $row['product_image_url'] ) ? esc_url_raw( trim( (string) $row['product_image_url'] ) ) : '';
		if ( $prod_img !== '' ) {
			$hero_image = $prod_img;
		}
		$prod_price = isset( $row['product_price'] ) ? sanitize_text_field( (string) $row['product_price'] ) : '';
		$prod_buy   = isset( $row['product_buy_now_url'] ) ? esc_url_raw( trim( (string) $row['product_buy_now_url'] ) ) : '';
		$meta['product_description']       = $excerpt;
		$meta['product_price_html']        = $prod_price;
		$meta['product_price_text']        = $prod_price;
		$meta['product_buy_now_url']       = $prod_buy;
		$meta['product_buy_now_enabled']   = ( $prod_buy !== '' );
		$meta['product_cta_url']           = $prod_buy;
		$meta['product_cta']               = ( $prod_buy !== '' ) ? 'buy_now' : 'view_product';
	}
	if ( $ctype === 'image' ) {
		$hero_image = $url;
		$probe_row  = isset( $row['image_probe'] ) && is_array( $row['image_probe'] ) ? $row['image_probe'] : [];
		if ( isset( $probe_row['width'] ) && (int) $probe_row['width'] > 0 ) {
			$meta['width'] = (int) $probe_row['width'];
		}
		if ( isset( $probe_row['height'] ) && (int) $probe_row['height'] > 0 ) {
			$meta['height'] = (int) $probe_row['height'];
		}
		if ( isset( $probe_row['file_size_bytes'] ) && (int) $probe_row['file_size_bytes'] > 0 ) {
			$meta['file_size_bytes'] = (int) $probe_row['file_size_bytes'];
		}
		if ( ! empty( $probe_row['mime'] ) && is_string( $probe_row['mime'] ) ) {
			$meta['mime'] = sanitize_text_field( (string) $probe_row['mime'] );
		}
	}
	$out = [
		'synthetic_key' => $key,
		'title'         => $title !== '' ? $title : $url,
		'url'           => $url,
		'excerpt'       => $excerpt,
		'meta'          => $meta,
	];
	if ( $hero_image !== '' ) {
		$out['hero_image'] = $hero_image;
	}
	return $out;
}

/**
 * Apply reorder + inserts to payload (organic only in cache; this runs after API).
 *
 * @param array  $payload API payload.
 * @param string $query   Visitor query.
 * @param array  $options Merge flags; see fw_si_result_control_should_apply_merge().
 * @return array
 */
function fw_si_apply_promotions_to_payload( array $payload, string $query, array $options = [] ): array {
	if ( ! fw_si_result_control_should_apply_merge( $options ) ) {
		return $payload;
	}
	$all = isset( $payload['all'] ) && is_array( $payload['all'] ) ? array_values( $payload['all'] ) : [];
	if ( empty( $all ) && empty( fw_si_result_control_matching_inserts_sorted( $query ) ) ) {
		return $payload;
	}

	$all_organic = [];
	foreach ( $all as $oid ) {
		if ( fw_si_result_control_is_synthetic_result_id( $oid ) ) {
			continue;
		}
		$all_organic[] = $oid;
	}

	$map_keys = [ 'titles', 'urls', 'excerpts', 'result_meta', 'hero_images', 'favicons', 'media_variants' ];
	$orig     = [];
	foreach ( $map_keys as $mk ) {
		$orig[ $mk ] = isset( $payload[ $mk ] ) && is_array( $payload[ $mk ] ) ? $payload[ $mk ] : [];
	}

	$rule        = fw_si_result_control_find_matching_pin_rule( $query );
	$rule_order  = ( $rule && ! empty( $rule['order'] ) ) ? array_values( $rule['order'] ) : [];
	$rule_has_syn = false;
	foreach ( $rule_order as $rw ) {
		if ( fw_si_result_control_is_synthetic_result_id( $rw ) ) {
			$rule_has_syn = true;
			break;
		}
	}

	$payload_snapshot = $payload;
	$payload_snapshot['all'] = $all_organic;
	$payload_snapshot['urls'] = $orig['urls'];
	$payload_snapshot['titles'] = $orig['titles'];

	$insert_rows = fw_si_result_control_matching_inserts_sorted( $query );
	$synthetics  = [];
	foreach ( $insert_rows as $row ) {
		$built = fw_si_result_control_synthetic_row_data( $row, $payload_snapshot );
		if ( $built === null ) {
			continue;
		}
		$synthetics[] = $built;
		$sk           = $built['synthetic_key'];
		$payload_snapshot['urls'][ $sk ]    = $built['url'];
		$payload_snapshot['titles'][ $sk ]  = $built['title'];
		$payload_snapshot['excerpts'][ $sk ] = $built['excerpt'];
		$payload_snapshot['result_meta'][ $sk ] = $built['meta'];
		if ( ! empty( $built['hero_image'] ) && is_string( $built['hero_image'] ) ) {
			$payload_snapshot['hero_images'][ $sk ] = $built['hero_image'];
		}
	}

	if ( ! empty( $rule_order ) && $rule_has_syn ) {
		$synthetic_keys = [];
		foreach ( $synthetics as $b ) {
			$synthetic_keys[] = $b['synthetic_key'];
		}
		$combined = array_merge( $synthetic_keys, $all_organic );
		$new_all  = fw_si_result_control_reorder_ids( $combined, $rule_order );
	} elseif ( ! empty( $rule_order ) ) {
		$synthetic_keys = [];
		foreach ( $synthetics as $b ) {
			$synthetic_keys[] = $b['synthetic_key'];
		}
		$organic_ordered = fw_si_result_control_reorder_ids( $all_organic, $rule_order );
		$new_all         = array_merge( $synthetic_keys, $organic_ordered );
	} else {
		$new_all = [];
		foreach ( $synthetics as $b ) {
			$new_all[] = $b['synthetic_key'];
		}
		foreach ( $all_organic as $id ) {
			$new_all[] = $id;
		}
	}

	$new_titles = [];
	$new_urls   = [];
	$new_excerpts = [];
	$new_meta   = [];
	$new_hero   = [];
	$new_fav    = [];
	$new_mv     = [];

	foreach ( $new_all as $rid ) {
		if ( fw_si_result_control_is_synthetic_result_id( $rid ) ) {
			$new_titles[ $rid ]    = $payload_snapshot['titles'][ $rid ] ?? '';
			$new_urls[ $rid ]      = $payload_snapshot['urls'][ $rid ] ?? '';
			$new_excerpts[ $rid ]  = $payload_snapshot['excerpts'][ $rid ] ?? '';
			$new_meta[ $rid ]      = $payload_snapshot['result_meta'][ $rid ] ?? [];
			$hero_snap             = isset( $payload_snapshot['hero_images'] ) && is_array( $payload_snapshot['hero_images'] ) ? $payload_snapshot['hero_images'] : [];
			$hv                    = fw_si_result_control_map_get( $hero_snap, $rid );
			if ( is_string( $hv ) && $hv !== '' ) {
				$new_hero[ $rid ] = $hv;
			}
			continue;
		}
		$v = fw_si_result_control_map_get( $orig['titles'], $rid );
		if ( $v !== null ) {
			$new_titles[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['urls'], $rid );
		if ( $v !== null ) {
			$new_urls[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['excerpts'], $rid );
		if ( $v !== null ) {
			$new_excerpts[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['result_meta'], $rid );
		if ( $v !== null ) {
			$new_meta[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['hero_images'], $rid );
		if ( $v !== null && $v !== '' ) {
			$new_hero[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['favicons'], $rid );
		if ( $v !== null && $v !== '' ) {
			$new_fav[ $rid ] = $v;
		}
		$v = fw_si_result_control_map_get( $orig['media_variants'], $rid );
		if ( $v !== null ) {
			$new_mv[ $rid ] = $v;
		}
	}

	$payload['all']          = $new_all;
	$payload['titles']       = $new_titles;
	$payload['urls']         = $new_urls;
	$payload['excerpts']     = $new_excerpts;
	$payload['result_meta']  = $new_meta;
	$payload['hero_images']  = $new_hero;
	$payload['favicons']     = $new_fav;
	$payload['media_variants'] = $new_mv;
	// Typed tabs follow the same saved order; a products-only Search Embed shows only the Shopping tab.
	if ( ! empty( $rule_order ) ) {
		foreach ( [ 'content', 'products', 'images', 'videos', 'documents', 'audio', 'media' ] as $tab_key ) {
			if ( ! empty( $payload[ $tab_key ] ) && is_array( $payload[ $tab_key ] ) ) {
				$payload[ $tab_key ] = fw_si_result_control_reorder_ids( array_values( $payload[ $tab_key ] ), $rule_order );
			}
		}
	}
	// API Option C: result_count can exceed count(all) when video/embed variants are grouped (deduped IDs but +delta in result_count). Do not replace with count($new_all) only — that reintroduced "98 Results" vs 100 indexed.
	$api_result_count = isset( $payload['result_count'] ) ? (int) $payload['result_count'] : 0;
	$payload['result_count'] = max( $api_result_count, count( $new_all ) );

	return $payload;
}
