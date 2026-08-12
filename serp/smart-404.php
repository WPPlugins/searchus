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
	if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
		return;
	}
	$serving_recovery = ! empty( $GLOBALS['fw_si_serving_404_recovery'] );
	$is_404_recovery = $serving_recovery || ( is_404() && (bool) get_option( 'fw_si_smart_404_enabled', true ) && fw_si_derive_query_from_404_url() !== '' );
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
	if ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) {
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
	$wp_query->is_404 = false;
	if ( $wp_query->have_posts() ) {
		$wp_query->the_post();
	}
	$GLOBALS['fw_si_serving_404_recovery'] = true;

	$debug = function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled();
	if ( $debug ) {
		$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		fw_si_plugin_diagnostic_log( '[FW-Smart404 wp@1] replaced query with page ' . $page_id . ' (is_404=false): ' . $req_uri );
		set_transient( 'fw_si_smart404_debug', [ 'stage' => 'query_replaced', 'request_uri' => $req_uri, 'time' => time() ], 60 );
	}
}, 1 );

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
		status_header( 404 );
		nocache_headers();
		return $recovery_template;
	}
	return $template;
}, 5 );
