<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Smart 404 handler.
 *
 * When Smart 404 is enabled and a 404 occurs, derives a search query from the
 * URL path and renders the payload-driven SERP with copy like "Page not found;
 * here are similar results."
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Trace 404 requests for debugging (runs at wp@0 before Smart 404 handler).
 * Stores snapshot so admin Debug panel shows what WP/Rank Math state was.
 * fw_si_debug_plugin_log_enabled() + error_log for server log (Ship-001).
 */
add_action( 'wp', function (): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( ! is_404() ) {
		return;
	}
	$debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
	if ( ! $debug ) {
		return;
	}
	$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	global $wp_query;
	$wpq   = $wp_query instanceof WP_Query ? $wp_query : null;
	$trace = [
		'hook'           => 'wp',
		'priority'       => 0,
		'request_uri'    => $req_uri,
		'is_404'         => $wpq && isset( $wpq->is_404 ) ? (bool) $wpq->is_404 : null,
		'smart404_on'    => (bool) get_option( 'fw_si_smart_404_enabled', true ),
		'derived_query'  => fw_si_derive_query_from_404_url(),
		'time'           => time(),
	];
	if ( class_exists( 'RankMath\Helper' ) ) {
		$trace['rank_math_redirections_fallback'] = \RankMath\Helper::get_settings( 'general.redirections_fallback' );
	}
	if ( $debug ) {
		fw_si_plugin_diagnostic_log( '[FW-Smart404 trace wp@0] ' . wp_json_encode( $trace ) );
	}
	set_transient( 'fw_si_smart404_debug', array_merge( $trace, [ 'stage' => 'trace_before_handler' ] ), 60 );
}, 0 );

/**
 * Update Smart 404 debug transient when handler bails (for debugging).
 *
 * @param string $reason Bail reason: smart404_disabled, derived_query_empty, template_missing.
 */
function fw_si_smart404_debug_bail( string $reason ): void {
	$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$snap = [
		'hook'         => 'wp',
		'priority'     => 1,
		'stage'        => 'bail',
		'bail_reason'  => $reason,
		'request_uri'  => $req_uri,
		'derived_query'=> fw_si_derive_query_from_404_url(),
		'time'         => time(),
	];
	if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
		fw_si_plugin_diagnostic_log( '[FW-Smart404 wp@1] bail: ' . $reason . ' request_uri=' . $req_uri );
	}
	set_transient( 'fw_si_smart404_debug', $snap, 60 );
}

/**
 * True when the missing URL ends in an image, style, script, font or media file extension.
 *
 * @return bool
 */
function fw_si_smart404_path_is_static_file(): bool {
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	return (bool) preg_match( '/\.(?:jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|css|js|mjs|map|json|xml|txt|woff2?|ttf|otf|eot|mp4|webm|mov|mp3|wav|ogg|zip|gz)$/i', $path );
}

/**
 * True when the missing URL is being opened as a page by a visitor's browser or a search engine or AI crawler.
 * Those crawlers see the recovery page with similar results and the attribution. Other crawlers and scripts,
 * and missing images or scripts, get the theme's 404.
 *
 * @return bool
 */
function fw_si_smart404_request_wants_page(): bool {
	if ( function_exists( 'fw_si_is_bot_request' ) && fw_si_is_bot_request() ) {
		// Crawlers often send Accept: */*, so file type comes from the URL.
		return function_exists( 'fw_si_search_crawler_name' ) && fw_si_search_crawler_name() !== '' && ! fw_si_smart404_path_is_static_file();
	}
	$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) ) : '';
	if ( $dest !== '' ) {
		return in_array( $dest, array( 'document', 'iframe', 'frame' ), true );
	}
	// Browsers without Sec-Fetch-Dest still list text/html when opening a page.
	$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_ACCEPT'] ) ) ) : '';
	return strpos( $accept, 'text/html' ) !== false;
}

/**
 * Derive a search query from the 404 URL.
 *
 * Priority: 1) Use ?s= parameter if present, 2) derive from path segments.
 * e.g. /old-page-name/ → "old page name", or ?s=revenue → "revenue".
 *
 * @return string Non-empty query suitable for search, or empty string if none derivable.
 */
function fw_si_derive_query_from_404_url(): string {
	$s_param = sanitize_text_field( fw_si_public_query_string( 's', '' ) );
	$s_param = preg_replace( '/\s+/', ' ', trim( $s_param ) );
	if ( $s_param !== '' ) {
		return substr( $s_param, 0, 200 );
	}

	// Fall back to deriving from URL path
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	if ( $request_uri === '' ) {
		return '';
	}
	$path = strtok( $request_uri, '?' );
	$path = $path !== false ? trim( $path, '/' ) : '';
	if ( $path === '' ) {
		return '';
	}
	$segments = array_filter( explode( '/', $path ) );
	if ( empty( $segments ) ) {
		return '';
	}

	// For media URLs, derive from filename only (ignore WordPress path segments).
	$path_lower = strtolower( $path );
	if ( str_contains( $path_lower, 'wp-content/uploads/' ) ) {
		$last_segment = end( $segments );
		if ( is_string( $last_segment ) && $last_segment !== '' ) {
			$filename = rawurldecode( $last_segment );
			$filename = preg_replace( '/\.[a-z0-9]{2,6}$/i', '', $filename );
			$filename = str_replace( [ '-', '_' ], ' ', $filename );
			$filename = preg_replace( '/\s+/', ' ', trim( $filename ) );
			if ( $filename !== '' ) {
				return substr( $filename, 0, 200 );
			}
		}
	}

	$words = [];
	foreach ( $segments as $seg ) {
		$seg = str_replace( '-', ' ', $seg );
		$seg = preg_replace( '/\s+/', ' ', trim( $seg ) );
		if ( $seg !== '' ) {
			$words[] = $seg;
		}
	}
	$query = implode( ' ', $words );
	$query = preg_replace( '/\s+/', ' ', trim( $query ) );
	$query = substr( $query, 0, 200 );
	return $query !== '' ? $query : '';
}

/**
 * Build a Smart 404 H1 using only URL tokens and result title vocabulary.
 *
 * Rules:
 * - Prefer URL tokens that are also present in result titles.
 * - Ignore obvious noise tokens.
 * - If no intersections, derive a short readable phrase from top result title.
 *
 * @param string $derived_query Query derived from URL.
 * @param array  $payload       Search payload from fw_si_get_search_results().
 * @return string
 */
function fw_si_build_smart404_h1( string $derived_query, array $payload ): string {
	$normalize_h1_case = function ( string $text ): string {
		$text = trim( $text );
		if ( $text === '' ) {
			return '';
		}
		if ( function_exists( 'fw_si_serp_title_case_preserve_acronyms' ) ) {
			return fw_si_serp_title_case_preserve_acronyms( $text );
		}
		return ucwords( strtolower( $text ) );
	};

	$is_noise_token = function ( string $token ): bool {
		if ( $token === '' || strlen( $token ) < 2 ) {
			return true;
		}
		$noise = [
			'404', 'www', 'http', 'https', 'html', 'php', 'com', 'net', 'org',
			'bad', 'url', 'page', 'post', 'search', 'fw', 'funnelwon',
		];
		return in_array( $token, $noise, true );
	};

	$tokenize = function ( string $text ) use ( $is_noise_token ): array {
		$text = strtolower( trim( $text ) );
		if ( $text === '' ) {
			return [];
		}
		$parts = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return [];
		}
		$out = [];
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( $part === '' || $is_noise_token( $part ) ) {
				continue;
			}
			if ( ! in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return $out;
	};

	$url_tokens = $tokenize( $derived_query );

	$title_ids = $payload['all'] ?? [];
	$title_ids = is_array( $title_ids ) ? array_slice( $title_ids, 0, 8 ) : [];
	$titles_map = is_array( $payload['titles'] ?? null ) ? $payload['titles'] : [];

	$title_token_set = [];
	$title_display_token_map = [];
	$title_token_rank = [];
	$top_title = '';

	foreach ( $title_ids as $rid ) {
		$title = (string) ( $titles_map[ $rid ] ?? '' );
		if ( $title === '' && is_string( $rid ) && isset( $titles_map[ (int) str_replace( 'media:attachment:', '', $rid ) ] ) ) {
			$title = (string) $titles_map[ (int) str_replace( 'media:attachment:', '', $rid ) ];
		}
		if ( $title === '' ) {
			continue;
		}
		if ( $top_title === '' ) {
			$top_title = $title;
		}

		$words = preg_split( '/[^A-Za-z0-9]+/', $title, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) ) {
			continue;
		}
		foreach ( $words as $word ) {
			$word = trim( (string) $word );
			if ( $word === '' ) {
				continue;
			}
			$token = strtolower( $word );
			if ( $is_noise_token( $token ) ) {
				continue;
			}
			$title_token_set[ $token ] = true;
			if ( ! isset( $title_display_token_map[ $token ] ) ) {
				$title_display_token_map[ $token ] = $word;
			}
			if ( ! isset( $title_token_rank[ $token ] ) ) {
				$title_token_rank[ $token ] = count( $title_token_rank );
			}
		}
	}

	$matched = [];
	$url_token_rank = [];
	foreach ( $url_tokens as $token ) {
		if ( ! isset( $url_token_rank[ $token ] ) ) {
			$url_token_rank[ $token ] = count( $url_token_rank );
		}
		if ( isset( $title_token_set[ $token ] ) ) {
			$matched[] = $token;
		}
	}

	if ( ! empty( $matched ) ) {
		$matched = array_values( array_unique( $matched ) );
		usort( $matched, function ( string $a, string $b ) use ( $title_token_rank, $url_token_rank ): int {
			$ra = $title_token_rank[ $a ] ?? PHP_INT_MAX;
			$rb = $title_token_rank[ $b ] ?? PHP_INT_MAX;
			if ( $ra === $rb ) {
				$ua = $url_token_rank[ $a ] ?? PHP_INT_MAX;
				$ub = $url_token_rank[ $b ] ?? PHP_INT_MAX;
				return $ua <=> $ub;
			}
			return $ra <=> $rb;
		} );
		$matched = array_slice( $matched, 0, 4 );
		$parts = [];
		foreach ( $matched as $token ) {
			$parts[] = $title_display_token_map[ $token ] ?? ucfirst( $token );
		}
		$h1 = trim( implode( ' ', $parts ) );
		if ( $h1 !== '' ) {
			return $normalize_h1_case( $h1 );
		}
	}

	if ( $top_title !== '' ) {
		$words = preg_split( '/[^A-Za-z0-9]+/', $top_title, -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $words ) && ! empty( $words ) ) {
			$parts = [];
			foreach ( $words as $word ) {
				$token = strtolower( trim( (string) $word ) );
				if ( $token === '' || $is_noise_token( $token ) ) {
					continue;
				}
				$parts[] = trim( (string) $word );
				if ( count( $parts ) >= 4 ) {
					break;
				}
			}
			$h1 = trim( implode( ' ', $parts ) );
			if ( $h1 !== '' ) {
				return $normalize_h1_case( $h1 );
			}
		}
	}

	return '';
}

/**
 * wp_enqueue_scripts: Enqueue SERP assets when showing 404 recovery.
 */
add_action( 'wp_enqueue_scripts', function (): void {
	if ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) {
		return;
	}
	$serving_recovery = ! empty( $GLOBALS['fw_si_serving_404_recovery'] );
	$is_404_recovery = $serving_recovery || ( is_404() && (bool) get_option( 'fw_si_smart_404_enabled', true ) && fw_si_smart404_request_wants_page() && fw_si_derive_query_from_404_url() !== '' );
	if ( ! $is_404_recovery ) {
		return;
	}
	$css_path = FW_SI_PLUGIN_DIR . '/serp/css/fw-si-serp.css';
	if ( file_exists( $css_path ) ) {
		wp_enqueue_style(
			'fw-si-serp',
			plugin_dir_url( __FILE__ ) . 'css/fw-si-serp.css',
			array(),
			filemtime( $css_path )
		);
	}
	$js_path = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-excerpt-clamp.js';
	if ( file_exists( $js_path ) ) {
		wp_enqueue_script(
			'fw-si-excerpt-clamp',
			plugin_dir_url( __FILE__ ) . 'js/fw-si-excerpt-clamp.js',
			array(),
			filemtime( $js_path ),
			true
		);
	}
	$search_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-serp-search.js';
	if ( file_exists( $search_js ) ) {
		wp_enqueue_script(
			'fw-si-serp-search',
			plugin_dir_url( __FILE__ ) . 'js/fw-si-serp-search.js',
			array(),
			filemtime( $search_js ),
			true
		);
	}
	$media_modal_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-media-modal.js';
	if ( file_exists( $media_modal_js ) ) {
		wp_enqueue_script(
			'fw-si-media-modal',
			plugin_dir_url( __FILE__ ) . 'js/fw-si-media-modal.js',
			array(),
			filemtime( $media_modal_js ),
			true
		);
		if ( function_exists( 'fw_si_localize_media_modal_script' ) ) {
			fw_si_localize_media_modal_script();
		}
	}
	if ( function_exists( 'fw_si_enqueue_serp_layout_script' ) ) {
		fw_si_enqueue_serp_layout_script();
	}
	if ( function_exists( 'fw_si_enqueue_serp_variable_product_script' ) ) {
		fw_si_enqueue_serp_variable_product_script();
	}
}, 50 );

/**
 * wp (priority 1): Same pattern as searchus — make request NOT a 404 before any plugin runs.
 * Replace 404 query with our Search page so is_404() is false. No plugin-specific filters.
 * SEO/redirect plugins (Rank Math, Yoast, etc.) check is_404; they won't redirect.
 */
add_action( 'wp', function (): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( ! is_404() ) {
		return;
	}
	if ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) {
		return;
	}
	if ( function_exists( 'fw_si_is_request_on_search_page_path' ) && fw_si_is_request_on_search_page_path() ) {
		return;
	}
	if ( ! (bool) get_option( 'fw_si_smart_404_enabled', true ) ) {
		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
		if ( $debug ) {
			fw_si_smart404_debug_bail( 'smart404_disabled' );
		}
		return;
	}
	if ( ! fw_si_smart404_request_wants_page() ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			fw_si_smart404_debug_bail( 'not_a_visitor_page_request' );
		}
		return;
	}
	$query = fw_si_derive_query_from_404_url();
	if ( $query === '' ) {
		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
		if ( $debug ) {
			fw_si_smart404_debug_bail( 'derived_query_empty' );
		}
		return;
	}
	if ( ! function_exists( 'fw_si_get_search_page_id' ) ) {
		return;
	}
	$page_id = fw_si_get_search_page_id();
	if ( $page_id <= 0 ) {
		return;
	}
	$recovery_template = FW_SI_PLUGIN_DIR . '/serp/page-template-404-recovery.php';
	if ( ! file_exists( $recovery_template ) ) {
		$debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
		if ( $debug ) {
			fw_si_smart404_debug_bail( 'template_missing' );
		}
		return;
	}

	global $wp_query;
	$wp_query = new WP_Query( array( 'page_id' => $page_id, 'post_type' => 'page' ) );
	$GLOBALS['wp_query'] = $wp_query;
	// SEO plugins read the main query: point it at the page being shown, not the original 404.
	$GLOBALS['wp_the_query'] = $wp_query;
	$wp_query->is_404 = false;
	if ( $wp_query->have_posts() ) {
		$wp_query->the_post();
	}
	$GLOBALS['fw_si_serving_404_recovery'] = true;
	// Yoast SEO may have worked out the page's details (as a 404) earlier on this hook.
	if ( function_exists( 'YoastSEO' ) && class_exists( '\Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer' ) ) {
		$fw_si_yoast_context = YoastSEO()->classes->get( \Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer::class );
		if ( is_object( $fw_si_yoast_context ) && method_exists( $fw_si_yoast_context, 'clear_for_current_page' ) ) {
			$fw_si_yoast_context->clear_for_current_page();
		}
	}

	$debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
	if ( $debug ) {
		$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		fw_si_plugin_diagnostic_log( '[FW-Smart404 wp@1] replaced query with page ' . $page_id . ' (is_404=false): ' . $req_uri );
		set_transient( 'fw_si_smart404_debug', [ 'stage' => 'query_replaced', 'request_uri' => $req_uri, 'time' => time() ], 60 );
	}
}, 1 );

/**
 * Search, payload and heading for this request's Smart 404 page. The search runs once, before the page
 * header is sent, so the HTTP status can say whether similar results were found.
 *
 * @return array{query:string,payload:array,h1:string,found:bool}
 */
function fw_si_smart404_recovery(): array {
	static $recovery = null;
	if ( $recovery !== null ) {
		return $recovery;
	}
	$query   = fw_si_derive_query_from_404_url();
	$payload = ( $query !== '' && function_exists( 'fw_si_get_search_results' ) )
		? fw_si_get_search_results(
			$query,
			[
				'apply_result_control' => true,
				'context'              => 'smart404',
			]
		)
		: [];
	$payload  = is_array( $payload ) ? $payload : [];
	$recovery = [
		'query'   => $query,
		'payload' => $payload,
		'h1'      => $payload ? fw_si_build_smart404_h1( $query, $payload ) : '',
		// Similar means a word from the missing URL is in the shown results' titles, not just any fuzzy match.
		'found'   => fw_si_smart404_url_words_in_titles( $query, $payload ) && fw_si_smart404_payload_has_results( $payload ),
	];
	return $recovery;
}

/**
 * True when a word from the missing URL (plural or not) appears in a title of the first 12 results.
 *
 * @param string $query   Query derived from the URL.
 * @param array  $payload Search payload.
 * @return bool
 */
function fw_si_smart404_url_words_in_titles( string $query, array $payload ): bool {
	// Singular forms a word may stand for: "hoodies" → hoodie, "boxes" → box, "berries" → berry.
	$forms = static function ( string $word ): array {
		$out = [ $word ];
		$len = strlen( $word );
		if ( $len > 3 && substr( $word, -1 ) === 's' ) {
			$out[] = substr( $word, 0, -1 );
		}
		if ( $len > 4 && substr( $word, -2 ) === 'es' ) {
			$out[] = substr( $word, 0, -2 );
		}
		if ( $len > 4 && substr( $word, -3 ) === 'ies' ) {
			$out[] = substr( $word, 0, -3 ) . 'y';
		}
		return $out;
	};
	$filler    = array_flip( array( '404', 'www', 'http', 'https', 'html', 'htm', 'php', 'com', 'net', 'org', 'bad', 'url', 'page', 'post', 'search', 'old', 'new', 'the', 'and', 'for', 'with' ) );
	$url_words = [];
	foreach ( preg_split( '/[^a-z0-9]+/', strtolower( $query ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
		if ( strlen( $word ) >= 2 && ! isset( $filler[ $word ] ) ) {
			foreach ( $forms( $word ) as $form ) {
				$url_words[ $form ] = true;
			}
		}
	}
	if ( ! $url_words || empty( $payload['all'] ) || ! is_array( $payload['all'] ) ) {
		return false;
	}
	$titles = isset( $payload['titles'] ) && is_array( $payload['titles'] ) ? $payload['titles'] : [];
	foreach ( array_slice( $payload['all'], 0, 12 ) as $rid ) {
		$title = isset( $titles[ $rid ] ) ? (string) $titles[ $rid ] : '';
		if ( $title === '' && function_exists( 'fw_si_resolve_post_id' ) && ( is_int( $rid ) || is_string( $rid ) ) ) {
			$post_id = fw_si_resolve_post_id( $rid );
			$title   = $post_id ? (string) get_the_title( $post_id ) : '';
		}
		foreach ( preg_split( '/[^a-z0-9]+/', strtolower( $title ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $word ) {
			foreach ( $forms( $word ) as $form ) {
				if ( isset( $url_words[ $form ] ) ) {
					return true;
				}
			}
		}
	}
	return false;
}

/**
 * True when the payload has at least one result the Smart 404 page shows.
 *
 * @param array $payload Search payload.
 * @return bool
 */
function fw_si_smart404_payload_has_results( array $payload ): bool {
	if ( ! empty( $payload['_fw_error'] ) || empty( $payload['all'] ) || ! is_array( $payload['all'] ) ) {
		return false;
	}
	foreach ( array_slice( $payload['all'], 0, 50 ) as $rid ) {
		if ( function_exists( 'fw_si_result_control_is_synthetic_result_id' ) && fw_si_result_control_is_synthetic_result_id( $rid ) ) {
			return true;
		}
		$post_id = ( function_exists( 'fw_si_resolve_post_id' ) && ( is_int( $rid ) || is_string( $rid ) ) ) ? fw_si_resolve_post_id( $rid ) : null;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( $post instanceof WP_Post && ( ! function_exists( 'fw_si_serp_post_allowed_for_404_recovery' ) || fw_si_serp_post_allowed_for_404_recovery( $post ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * This request's URL (no query string), the Smart 404 page's own address.
 *
 * @return string
 */
function fw_si_smart404_page_url(): string {
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $home ) || empty( $home['host'] ) ) {
		return '';
	}
	$port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
	return esc_url_raw( ( $home['scheme'] ?? 'https' ) . '://' . $home['host'] . $port . ( $path !== '' ? $path : '/' ) );
}

/**
 * Head tags for the Smart 404 page. The page is built on the results page with the home page's header, so
 * WordPress and SEO plugins would otherwise name the home page as canonical and use the site name as title.
 * With results: canonical is the page's own URL, so search engines can index it. Without: no canonical.
 *
 * @param array $recovery fw_si_smart404_recovery().
 */
function fw_si_smart404_page_head( array $recovery ): void {
	remove_action( 'wp_head', 'rel_canonical' );
	remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
	$canonical = ! empty( $recovery['found'] ) ? fw_si_smart404_page_url() : '';
	$canonical_filter = static function () use ( $canonical ) {
		return $canonical !== '' ? $canonical : false;
	};
	add_filter( 'wpseo_canonical', $canonical_filter, 999 );
	add_filter( 'rank_math/frontend/canonical', $canonical_filter, 999 );
	if ( $canonical !== '' && ! defined( 'WPSEO_VERSION' ) && ! defined( 'RANK_MATH_VERSION' ) ) {
		add_action(
			'wp_head',
			static function () use ( $canonical ) {
				echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
			},
			10
		);
	}
	$heading = ! empty( $recovery['found'] ) && isset( $recovery['h1'] ) ? trim( (string) $recovery['h1'] ) : '';
	$title   = ( $heading !== '' ? $heading : __( 'Page not found', 'searchus' ) ) . ' | ' . get_bloginfo( 'name', 'display' );
	$title_filter = static function () use ( $title ) {
		return esc_html( $title );
	};
	add_filter( 'pre_get_document_title', $title_filter, 999 );
	add_filter( 'wpseo_title', $title_filter, 999 );
	add_filter( 'rank_math/frontend/title', $title_filter, 999 );
	add_filter( 'wpseo_opengraph_title', $title_filter, 999 );
	add_filter( 'rank_math/opengraph/facebook/og_title', $title_filter, 999 );
	$page_url_filter = static function () {
		return fw_si_smart404_page_url();
	};
	add_filter( 'wpseo_opengraph_url', $page_url_filter, 999 );
	add_filter( 'rank_math/opengraph/url', $page_url_filter, 999 );
	add_filter(
		'wpseo_schema_webpage',
		static function ( $piece ) use ( $title ) {
			if ( is_array( $piece ) ) {
				$piece['url']  = fw_si_smart404_page_url();
				$piece['name'] = $title;
			}
			return $piece;
		},
		999
	);

	// A page with similar results may be indexed; one with none is still a 404. While the site asks search
	// engines to stay away (Settings > Reading), that choice is left alone.
	if ( ! get_option( 'blog_public' ) ) {
		return;
	}
	$found = ! empty( $recovery['found'] );
	add_filter(
		'wp_robots',
		static function ( $robots ) use ( $found ) {
			if ( ! is_array( $robots ) ) {
				return $robots;
			}
			if ( $found ) {
				unset( $robots['noindex'] );
			} else {
				$robots['noindex'] = true;
			}
			return $robots;
		},
		999
	);
	$seo_robots_filter = static function ( $robots ) use ( $found ) {
		if ( is_array( $robots ) ) {
			$robots['index'] = $found ? 'index' : 'noindex';
		}
		return $robots;
	};
	add_filter( 'wpseo_robots_array', $seo_robots_filter, 999 );
	add_filter( 'rank_math/frontend/robots', $seo_robots_filter, 999 );
}

/**
 * template_include: Serve recovery template when we replaced 404 with Search page (theme header renders).
 * Runs at 5 so we override before search-page.php (25) when serving Smart 404.
 */
add_filter( 'template_include', function ( string $template ): string {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $template;
	}
	if ( empty( $GLOBALS['fw_si_serving_404_recovery'] ) ) {
		return $template;
	}
	if ( ! function_exists( 'fw_si_get_search_page_id' ) ) {
		return $template;
	}
	$page_id = fw_si_get_search_page_id();
	if ( $page_id <= 0 || ! is_page( $page_id ) ) {
		return $template;
	}
	$recovery_template = FW_SI_PLUGIN_DIR . '/serp/page-template-404-recovery.php';
	if ( file_exists( $recovery_template ) ) {
		// A page of similar results is content search engines may index; a page with none is still a 404.
		$recovery = fw_si_smart404_recovery();
		status_header( $recovery['found'] ? 200 : 404 );
		nocache_headers();
		fw_si_smart404_page_head( $recovery );
		return $recovery_template;
	}
	return $template;
}, 5 );
