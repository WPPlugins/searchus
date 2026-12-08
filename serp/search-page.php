<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Search page: create, redirect, template.
 *
 * Loaded by the main plugin only if this file exists (see fw-search-indexer.php).
 * - Auto-create Search page (slug searchus, fw-search, site-search, etc.), assign FunnelWon Search template.
 * - Redirect ?s=... to Search page when not already on it.
 * - Load our page template when viewing the Search page.
 * - Prevent WordPress redirect_canonical from sending /search/?s=... back to /?s=...
 *
 * SEO/redirect plugins (e.g. Rank Math "redirect 404 to homepage"): We keep the main query as the
 * page on /searchus/?s=... (see search-integration.php pre_get_posts) so the request is not treated
 * as 404. If a redirect plugin still redirects, exclude our search page path from its 404 redirect
 * rules or document for users.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Template file slug stored in post meta and registered in theme_page_templates. */
define( 'FW_SI_SEARCH_PAGE_TEMPLATE', 'fw-si-search.php' );

/** Option key for the Search page post ID. */
define( 'FW_SI_OPTION_SEARCH_PAGE_ID', 'fw_si_search_page_id' );

/** Option key for the Search page slug (used for redirect URL and path checks). */
define( 'FW_SI_OPTION_SEARCH_PAGE_SLUG', 'fw_si_search_page_slug' );

/**
 * Get the Search page post ID (0 if not set or deleted).
 * We identify the page by option only — do NOT require _wp_page_template so the editor
 * never loads our template and theme/page builders don't crash (see Docs/TROUBLESHOOTING.md).
 *
 * @return int
 */
function fw_si_get_search_page_id(): int {
	$id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
	if ( $id <= 0 ) {
		return 0;
	}
	$post = get_post( $id );
	if ( ! $post || $post->post_status !== 'publish' || $post->post_type !== 'page' ) {
		return 0;
	}
	// Never use slug "search" for our SERP — reserve it for the site's own content page.
	if ( isset( $post->post_name ) && $post->post_name === 'search' ) {
		return 0;
	}
	return $id;
}

/**
 * Get the Search page URL (empty string if page not set).
 *
 * @return string
 */
function fw_si_get_search_page_url(): string {
	$id = fw_si_get_search_page_id();
	if ( $id <= 0 ) {
		return '';
	}
	$url = get_permalink( $id );
	return is_string( $url ) ? $url : '';
}

/**
 * Create or ensure the Search page exists. Save options; do NOT set _wp_page_template.
 * Template is applied at runtime via template_include so the editor never loads our template
 * (avoids theme/page builder crashes). Called on init (lazy), activation, and before redirect.
 */
function fw_si_maybe_create_search_page(): void {
	$existing_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
	if ( $existing_id > 0 ) {
		$post = get_post( $existing_id );
		if ( $post && $post->post_status === 'publish' && $post->post_type === 'page' ) {
			if ( isset( $post->post_name ) && $post->post_name !== 'search' ) {
				// Clear template so editor doesn't load our template file (fixes critical error when editing).
				if ( get_post_meta( $existing_id, '_wp_page_template', true ) === FW_SI_SEARCH_PAGE_TEMPLATE ) {
					update_post_meta( $existing_id, '_wp_page_template', 'default' );
				}
			if ( ! get_post_meta( $existing_id, '_fw_si_search_page', true ) ) {
				update_post_meta( $existing_id, '_fw_si_search_page', '1' );
			}
			if ( ! get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, '' ) ) {
				update_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, $post->post_name, false );
			}
			if ( trim( $post->post_title ) === '' || $post->post_title === _x( 'Search', 'Search page title', 'searchus' ) ) {
					wp_update_post( array(
						'ID'         => $existing_id,
						'post_title' => _x( 'FW-Search', 'Search page title in admin', 'searchus' ),
					) );
				}
				return;
			}
		}
		delete_option( FW_SI_OPTION_SEARCH_PAGE_ID );
		delete_option( FW_SI_OPTION_SEARCH_PAGE_SLUG );
	}

	// Adopt existing page by slug (searchus, fw-search, or site-search), never "search".
	foreach ( array( 'searchus', 'fw-search', 'site-search' ) as $try_slug ) {
		$existing_page = get_page_by_path( $try_slug, OBJECT, 'page' );
		if ( ! $existing_page ) {
			continue;
		}
		update_post_meta( $existing_page->ID, '_fw_si_search_page', '1' );
		update_option( FW_SI_OPTION_SEARCH_PAGE_ID, $existing_page->ID, false );
		update_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, $existing_page->post_name, false );
		if ( get_post_meta( $existing_page->ID, '_wp_page_template', true ) === FW_SI_SEARCH_PAGE_TEMPLATE ) {
			update_post_meta( $existing_page->ID, '_wp_page_template', 'default' );
		}
		return;
	}

	$candidates = array( 'searchus', 'fw-search', 'site-search', 'find', 'fws', 'search' );
	$slug       = null;
	foreach ( $candidates as $candidate ) {
		if ( ! get_page_by_path( $candidate, OBJECT, 'page' ) ) {
			$slug = $candidate;
			break;
		}
	}
	if ( $slug === null ) {
		return;
	}

	// Flag set BEFORE wp_insert_post so hooks fired during the insert (transition_post_status,
	// save_post) can detect we're creating the search page and skip crawl-queueing.
	$GLOBALS['fw_si_creating_search_page'] = true;

	$page_id = wp_insert_post(
		array(
			'post_title'   => _x( 'FW-Search', 'Search page title in admin', 'searchus' ),
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_author'  => 1,
			'post_content' => '',
		),
		true
	);

	unset( $GLOBALS['fw_si_creating_search_page'] );

	if ( is_wp_error( $page_id ) || $page_id <= 0 ) {
		return;
	}

	// Do NOT set _wp_page_template — we serve our template via template_include only.
	update_post_meta( $page_id, '_fw_si_search_page', '1' );
	update_option( FW_SI_OPTION_SEARCH_PAGE_ID, $page_id, false );
	update_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, $slug, false );

	// wp_insert_post fires transition_post_status synchronously BEFORE we reach this
	// line, so the page may have been queued for auto-crawl while the option was unset.
	// Remove it now that we know the ID.
	if ( function_exists( 'fw_si_get_crawl_queue' ) ) {
		$queue = fw_si_get_crawl_queue();
		$filtered = array_values( array_filter( $queue, function ( $id ) use ( $page_id ) {
			return (int) $id !== (int) $page_id;
		} ) );
		if ( count( $filtered ) !== count( $queue ) ) {
			update_option( FW_SI_CRAWL_QUEUE_OPTION, $filtered, false );
		}
	}
}

/**
 * Normalize URL for comparison (scheme + host + path + sorted query).
 */
function fw_si_normalize_url_for_compare( string $url ): string {
	$parsed = wp_parse_url( $url );
	if ( ! is_array( $parsed ) ) {
		return $url;
	}
	$scheme = isset( $parsed['scheme'] ) ? $parsed['scheme'] . '://' : '';
	$host   = isset( $parsed['host'] ) ? $parsed['host'] : '';
	$path   = isset( $parsed['path'] ) && $parsed['path'] !== '' ? $parsed['path'] : '/';
	$query  = '';
	if ( ! empty( $parsed['query'] ) ) {
		parse_str( $parsed['query'], $q );
		ksort( $q );
		$query = '?' . http_build_query( $q, '', '&', PHP_QUERY_RFC3986 );
	}
	return $scheme . $host . $path . $query;
}

/**
 * Redirect native WordPress search to our Search page when not already on it.
 * Only runs when user chose "FunnelWon Search Results" + "FunnelWon Template".
 * Guard: never run in admin, AJAX, or REST (prevents editor/API issues).
 */
function fw_si_redirect_search_to_page(): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
		return;
	}
	// Outage/refusal fallback JS lands on /?s=…&fw_si_native=1 — stay on WP search (no loop).
	if ( function_exists( 'fw_si_request_wants_native_wp_search' ) && fw_si_request_wants_native_wp_search() ) {
		return;
	}
	if ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) {
		return;
	}
	if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) {
		return;
	}

	fw_si_maybe_create_search_page();
	$page_id = fw_si_get_search_page_id();
	if ( $page_id <= 0 ) {
		return;
	}
	// Only redirect when this is a native search request and we're not already on our page.
	if ( ! is_search() || is_page( $page_id ) ) {
		return;
	}

	$url = fw_si_get_search_page_url();
	if ( $url === '' ) {
		return;
	}
	$search_page_path_raw = wp_parse_url( $url, PHP_URL_PATH );
	$search_page_path     = is_string( $search_page_path_raw ) ? $search_page_path_raw : '';
	if ( $search_page_path === '' ) {
		$search_page_path = '/' . get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	}
	$search_page_path = rtrim( $search_page_path, '/' ) ?: '/';

	$s = get_search_query();
	// Only forward an explicit ?view= from the request. Baking view=all (WP default) blocked
	// C2 cheapest → Shopping soft defaults. Omit view so the SERP can soft-default.
	$view_raw = function_exists( 'fw_si_public_query_string' ) ? fw_si_public_query_string( 'view', '' ) : '';
	if ( $view_raw === '' && isset( $_GET['view'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view_raw = sanitize_key( wp_unslash( (string) $_GET['view'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	$view    = sanitize_key( is_string( $view_raw ) ? $view_raw : '' );
	$allowed = array( 'all', 'content', 'media', 'images', 'videos', 'documents', 'audio', 'products' );
	if ( $view !== '' && ! in_array( $view, $allowed, true ) ) {
		$view = '';
	}

	$request_scheme = ( is_ssl() || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https' ) ) ? 'https' : 'http';
	$request_host   = '';
	if ( isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ) {
		$request_host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
	}
	$redirect = $request_scheme . '://' . $request_host . $search_page_path;
	$redir_args = array( 's' => $s );
	if ( $view !== '' ) {
		$redir_args['view'] = $view;
	}
	$redirect = add_query_arg( $redir_args, $redirect );
	$live_session   = function_exists( 'fw_si_public_query_string' ) ? fw_si_public_query_string( 'fw_ls', '' ) : '';
	if ( preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $live_session ) ) {
		$redirect = add_query_arg( 'fw_ls', $live_session, $redirect );
	}

	wp_safe_redirect( $redirect, 302 );
	exit;
}

/* =========================================================
   HOOKS
========================================================= */

/**
 * One-time migration: rename the SERP page slug from fw-search to searchus.
 * Runs once on init; sets a flag option so it never repeats.
 */
add_action( 'init', function (): void {
	if ( get_option( 'fw_si_slug_migrated_to_searchus' ) ) {
		return;
	}

	$current_slug = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, '' );
	if ( $current_slug === 'fw-search' ) {
		$page_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
		if ( $page_id > 0 ) {
			$post = get_post( $page_id );
			if ( $post && $post->post_status === 'publish' && $post->post_type === 'page' && $post->post_name === 'fw-search' ) {
				// Only rename if 'searchus' slug is not already taken by another page.
				$conflict = get_page_by_path( 'searchus', OBJECT, 'page' );
				if ( ! $conflict || (int) $conflict->ID === $page_id ) {
					wp_update_post( array(
						'ID'        => $page_id,
						'post_name' => 'searchus',
					) );
					update_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus', false );
				}
			}
		}
	}

	update_option( 'fw_si_slug_migrated_to_searchus', '1', false );
}, 4 );

add_action( 'init', function (): void {
	// Always run: creates page if missing, or clears _wp_page_template on existing page (one-time migration).
	fw_si_maybe_create_search_page();
}, 5 );

/**
 * Whether the current front request is the main SearchUs SERP page (published FW-Search page).
 *
 * @return bool
 */
function fw_si_is_main_search_serp_request(): bool {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return false;
	}
	$page_id = fw_si_get_search_page_id();
	return $page_id > 0 && is_page( $page_id );
}

/**
 * Tell browsers, reverse proxies, and common CDNs not to cache the SearchUs SERP HTML.
 * Headers are best-effort: a misconfigured edge may still cache; meta tags are a secondary hint.
 */
add_action( 'send_headers', function (): void {
	if ( ! fw_si_is_main_search_serp_request() ) {
		return;
	}
	if ( headers_sent() ) {
		return;
	}
	header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
	header( 'Pragma: no-cache' );
	header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
	// Fastly / some surrogates; harmless for others.
	header( 'Surrogate-Control: no-store' );
}, 1 );

add_action( 'wp_head', function (): void {
	if ( ! fw_si_is_main_search_serp_request() ) {
		return;
	}
	echo '<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0" />' . "\n";
	echo '<meta http-equiv="Pragma" content="no-cache" />' . "\n";
}, 0 );

/**
 * Safety net: ensure FW-Search page is never treated as 404 once the main query is built.
 * Runs on `wp` after WordPress has parsed the request and set query flags.
 */
add_action( 'wp', function (): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}

	$page_id = fw_si_get_search_page_id();
	$slug    = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

	// Debug: log query state when request looks like our search page (remove after troubleshooting).
	global $wp_query;
	if ( ! $wp_query instanceof WP_Query ) {
		return;
	}

	// Debug: log query state when request looks like our search page (remove after troubleshooting).
	if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() && $req_uri !== '' && ( strpos( $req_uri, $slug ) !== false ) ) {
		$is_page = $page_id > 0 ? is_page( $page_id ) : false;
		fw_si_plugin_diagnostic_log( '[FW-Search wp hook] request_uri=' . $req_uri . ' page_id=' . $page_id . ' is_page=' . ( $is_page ? '1' : '0' ) . ' is_404=' . ( isset( $wp_query->is_404 ) && $wp_query->is_404 ? '1' : '0' ) . ' queried_object_id=' . ( isset( $wp_query->queried_object_id ) ? (int) $wp_query->queried_object_id : 'n/a' ) . ' found_posts=' . ( isset( $wp_query->found_posts ) ? (int) $wp_query->found_posts : 'n/a' ) . ' post_count=' . ( isset( $wp_query->post_count ) ? (int) $wp_query->post_count : 'n/a' ) );
	}

	// Run fix when WordPress resolved this request to our page (by is_page or by queried_object_id).
	// queried_object_id can be set even when the main query was emptied (found_posts=0), so we must check both.
	$is_our_page = $page_id > 0 && ( is_page( $page_id ) || ( (int) $wp_query->queried_object_id === (int) $page_id ) );
	if ( ! $is_our_page ) {
		return;
	}

	// Force this request to be treated as a valid page, not 404.
	$wp_query->is_404 = false;
	status_header( 200 );

	// If something emptied the query, give WP a sane non-zero count so themes/plugins don't misread it.
	if ( (int) $wp_query->found_posts <= 0 ) {
		$wp_query->found_posts = 1;
	}
	if ( (int) $wp_query->post_count <= 0 ) {
		$wp_query->post_count = 1;
	}

	if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() && $req_uri !== '' && ( strpos( $req_uri, $slug ) !== false ) ) {
		fw_si_plugin_diagnostic_log( '[FW-Search wp hook] after fix: is_404=0 status=200 found_posts=' . (int) $wp_query->found_posts . ' post_count=' . (int) $wp_query->post_count );
	}
}, 10 );

/**
 * Single entry point for plugin activation (F1.1d0).
 * Runs when the plugin is activated: create search page, flush rewrites, set first_activated_at.
 * Add any future on-activate behavior here (e.g. welcome flow, license check) to avoid rework.
 */
function fw_si_on_plugin_activation(): void {
	fw_si_maybe_create_search_page();
	flush_rewrite_rules();
	// Store first activation time once (synced from API usage when available; Dev Tools uses it for diagnostics).
	if ( get_option( FW_SI_OPTION_FIRST_ACTIVATED_AT, 0 ) <= 0 ) {
		update_option( FW_SI_OPTION_FIRST_ACTIVATED_AT, time(), false );
	}
}

// Activation is handled in fw-search-indexer.php (single hook sets $GLOBALS['fw_si_plugin_activation'] then calls this).

/** Register 'view' query var so WordPress doesn't strip it from URLs (prevents 404/weird behavior). */
add_filter( 'query_vars', function ( array $vars ): array {
	$vars[] = 'view';
	return $vars;
}, 10 );

/** We no longer assign _wp_page_template to our page; template is applied at runtime only. Keep dropdown entry for backwards compat. */
add_filter( 'theme_page_templates', function ( array $templates ): array {
	$templates[ FW_SI_SEARCH_PAGE_TEMPLATE ] = _x( 'SearchUs Search', 'Page template name in dropdown', 'searchus' );
	return $templates;
}, 10 );

/** Serve our SERP template when viewing our page. Never run in admin (template_include is front-only but guard anyway). */
add_filter( 'template_include', function ( string $template ): string {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $template;
	}
	if ( ! empty( $GLOBALS['fw_si_serving_404_recovery'] ) ) {
		return $template;
	}
	$page_id = fw_si_get_search_page_id();
	if ( $page_id > 0 && is_page( $page_id ) ) {
		$our_template = FW_SI_PLUGIN_DIR . '/serp/page-template-search.php';
		if ( file_exists( $our_template ) ) {
			return $our_template;
		}
	}
	return $template;
}, 25 );

/** Use classic editor for FW-Search page to avoid block editor / page builder crashes. */
add_filter( 'use_block_editor_for_post', function ( bool $use, \WP_Post $post ): bool {
	if ( $post->post_type !== 'page' ) {
		return $use;
	}
	$search_page_id = fw_si_get_search_page_id();
	if ( $search_page_id > 0 && (int) $post->ID === $search_page_id ) {
		return false;
	}
	return $use;
}, 10, 2 );

add_action( 'template_redirect', 'fw_si_redirect_search_to_page', 5 );

/**
 * Prevent WordPress redirect_canonical from redirecting /searchus/?s=... to /?s=...
 * Run at priority 1. Never run in admin/ajax/REST.
 */
add_filter( 'redirect_canonical', function ( $redirect_url, $requested_url ) {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $redirect_url;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search query ?s=; read-only with sanitization for canonical redirect.
	$s = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( $s === '' ) {
		return $redirect_url;
	}
	$page_id = fw_si_get_search_page_id();
	if ( $page_id <= 0 ) {
		return $redirect_url;
	}
	$url = fw_si_get_search_page_url();
	if ( $url === '' ) {
		return $redirect_url;
	}
	$search_page_path_raw = wp_parse_url( $url, PHP_URL_PATH );
	$search_page_path     = is_string( $search_page_path_raw ) ? $search_page_path_raw : '';
	if ( $search_page_path === '' ) {
		$search_page_path = '/' . get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	}
	$search_page_path = rtrim( $search_page_path, '/' ) ?: '/';

	$requested_path_raw = wp_parse_url( $requested_url, PHP_URL_PATH );
	$requested_path     = is_string( $requested_path_raw ) ? $requested_path_raw : '';
	if ( $requested_path !== '' ) {
		$requested_path = rtrim( $requested_path, '/' ) ?: '/';
		if ( $requested_path === $search_page_path || strpos( $requested_path . '/', $search_page_path . '/' ) === 0 ) {
			return false;
		}
	}
	$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$req_path = $req_uri !== '' ? strtok( $req_uri, '?' ) : '/';
	$req_path = ( $req_path === '' ? '/' : $req_path );
	$req_path = rtrim( $req_path, '/' ) ?: '/';
	if ( $req_path === $search_page_path || strpos( $req_path . '/', $search_page_path . '/' ) === 0 ) {
		return false;
	}
	return $redirect_url;
}, 1, 2 );

/**
 * Document title for /search/?s=... (1.7): "Search results for {query} | Site Name".
 * pre_get_document_title runs first; returning non-empty short-circuits WordPress (and Rank Math 404 title).
 */
add_filter( 'pre_get_document_title', function ( $title ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search query ?s=; read-only for document title.
	$s = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( $s === '' ) {
		return $title;
	}
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path        = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
	$path        = ( $path === '' ? '/' : $path );
	$path        = rtrim( $path, '/' ) ?: '/';
	$slug        = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	$search_path = '/' . $slug;
	if ( $path !== $search_path && strpos( $path . '/', $search_path . '/' ) !== 0 ) {
		return $title;
	}
	$part = sprintf(
		/* translators: %s: search query */
		__( 'Search results for %s', 'searchus' ),
		$s
	);
	$site = get_bloginfo( 'name', 'display' );
	if ( $site !== '' ) {
		return $part . ' | ' . $site;
	}
	return $part;
}, -999 );

add_filter( 'document_title_parts', function ( array $title ): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search query ?s=; read-only for document title.
	$s = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( $s === '' ) {
		return $title;
	}
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path        = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
	if ( $path === '' ) {
		$path = '/';
	}
	$path = rtrim( $path, '/' ) ?: '/';
	$slug = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	$search_path = '/' . $slug;
	if ( $path !== $search_path && strpos( $path . '/', $search_path . '/' ) !== 0 ) {
		return $title;
	}
	$title['title'] = sprintf(
		/* translators: %s: search query */
		__( 'Search results for %s', 'searchus' ),
		$s
	);
	return $title;
}, 99 );

/**
 * Force final document title for /search/?s=... when theme/plugins (e.g. Rank Math) set "Page Not Found" after our parts filter.
 * Runs last so we override any 404 title.
 * Signature: accept 1–3 args so Customizer (which may pass only $title) does not cause a fatal.
 */
add_filter( 'document_title', function ( $title, $sep = '', $sep_location = '' ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search query ?s=; read-only for document title.
	$s = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( $s === '' ) {
		return $title;
	}
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path        = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
	$path        = ( $path === '' ? '/' : $path );
	$path        = rtrim( $path, '/' ) ?: '/';
	$slug        = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
	$search_path = '/' . $slug;
	if ( $path !== $search_path && strpos( $path . '/', $search_path . '/' ) !== 0 ) {
		return $title;
	}
	$part = sprintf(
		/* translators: %s: search query */
		__( 'Search results for %s', 'searchus' ),
		$s
	);
	$site = get_bloginfo( 'name', 'display' );
	if ( $site !== '' ) {
		return $part . ' ' . ( $sep ? $sep : '|' ) . ' ' . $site;
	}
	return $part;
}, 9999, 3 );

add_filter( 'body_class', function ( array $classes ): array {
	if ( fw_si_get_search_page_id() <= 0 ) {
		return $classes;
	}
	if ( ! is_page( fw_si_get_search_page_id() ) ) {
		return $classes;
	}
	$classes[] = 'fw-si-serp';
	return $classes;
}, 10 );

add_action( 'wp_enqueue_scripts', function (): void {
	$page_id = fw_si_get_search_page_id();
	if ( $page_id <= 0 ) {
		return;
	}
	$on_search_page = is_page( $page_id );
	if ( ! $on_search_page ) {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path        = $request_uri !== '' ? strtok( $request_uri, '?' ) : '/';
		$path        = rtrim( $path === '' ? '/' : $path, '/' ) ?: '/';
		$slug        = get_option( FW_SI_OPTION_SEARCH_PAGE_SLUG, 'searchus' );
		$on_search_page = ( $path === '/' . $slug || strpos( $path . '/', '/' . $slug . '/' ) === 0 );
	}
	if ( ! $on_search_page ) {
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
	$facets_js = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-product-facets.js';
	if ( file_exists( $facets_js ) ) {
		wp_enqueue_script(
			'fw-si-product-facets',
			plugin_dir_url( __FILE__ ) . 'js/fw-si-product-facets.js',
			array(),
			filemtime( $facets_js ),
			true
		);
	}
	// Override document title when theme/plugins (e.g. Rank Math) set "Page Not Found" on SERP.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search query ?s=; read-only for inline script title.
	$s = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( $s !== '' ) {
		$part = sprintf(
			/* translators: %s: search query */
			__( 'Search results for %s', 'searchus' ),
			$s
		);
		$site = get_bloginfo( 'name', 'display' );
		$doc_title = $site !== '' ? $part . ' | ' . $site : $part;
		// WordPress forbids <script> or </script> in inline script data; strip so we never trigger the notice.
		$doc_title = str_replace( array( '</script>', '<script' ), '', $doc_title );
		wp_add_inline_script(
			'fw-si-serp-search',
			'document.title = ' . wp_json_encode( $doc_title ) . ';',
			'after'
		);
	}
}, 50 );

/* =========================================================
   ADMIN: Warn about FW-Search page (no hard block — WP.org compliant)
========================================================= */

if ( is_admin() ) {

	add_action(
		'wp_ajax_fw_si_dismiss_search_page_notice',
		function (): void {
			check_ajax_referer( 'fw_si_dismiss_search_page_notice', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized', 'searchus' ) ), 403 );
			}
			update_user_meta( get_current_user_id(), 'fw_si_dismiss_search_page_list_notice', '1' );
			wp_send_json_success();
		}
	);

	add_action(
		'admin_enqueue_scripts',
		function ( string $hook ): void {
			if ( $hook !== 'edit.php' ) {
				return;
			}
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || $screen->id !== 'edit-page' || $screen->post_type !== 'page' ) {
				return;
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			if ( get_user_meta( get_current_user_id(), 'fw_si_dismiss_search_page_list_notice', true ) === '1' ) {
				return;
			}
			$search_page_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
			if ( $search_page_id <= 0 ) {
				return;
			}
			wp_register_script( 'fw-si-search-page-list', false, array( 'jquery' ), defined( 'FW_SI_VERSION' ) ? FW_SI_VERSION : '1.0.0', true );
			wp_enqueue_script( 'fw-si-search-page-list' );
			$nonce_js = wp_json_encode( wp_create_nonce( 'fw_si_dismiss_search_page_notice' ) );
			wp_add_inline_script(
				'fw-si-search-page-list',
				'jQuery(function($){$(document).on("click",".fw-si-searchus-pages-notice button.notice-dismiss",function(){$.post(ajaxurl,{action:"fw_si_dismiss_search_page_notice",nonce:' . $nonce_js . '});});});',
				'after'
			);
			$msg = __( 'This page is required by SearchUs as the results page. Deleting it will break your SearchUs site search. Continue?', 'searchus' );
			wp_add_inline_script(
				'fw-si-search-page-list',
				'(function(){var id=' . wp_json_encode( $search_page_id ) . ',msg=' . wp_json_encode( $msg ) . ';document.body.addEventListener("click",function(e){var a=e.target;if(!a||a.tagName!=="A")return;var href=a.getAttribute("href")||"";if(href.indexOf("post="+id)===-1)return;if(href.indexOf("action=trash")===-1&&href.indexOf("action=delete")===-1)return;if(!confirm(msg))e.preventDefault();},true);})();',
				'after'
			);
		},
		20
	);

	// When at URL cap, show notice on post/edit screen so admin knows new/updated content may not be indexed.
	add_action( 'edit_form_after_title', function ( $post ): void {
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$allowed = [ 'post', 'page', 'product' ];
		if ( ! in_array( $post->post_type, $allowed, true ) ) {
			return;
		}
		if ( ! function_exists( 'fw_si_get_url_cap' ) || ! function_exists( 'fw_si_get_indexed_url_count' ) ) {
			return;
		}
		$cap = fw_si_get_url_cap();
		if ( $cap <= 0 ) {
			return;
		}
		$used = fw_si_get_indexed_url_count();
		if ( $used < $cap ) {
			return;
		}
		$meta = get_option( 'fw_si_index_meta', [] );
		$meta = is_array( $meta ) ? $meta : [];
		$entry = $meta[ $post->ID ] ?? null;
		$is_in_index = $entry && is_array( $entry ) && ( empty( $entry['last_action'] ) || $entry['last_action'] !== 'removed' );
		if ( $is_in_index ) {
			return;
		}
		echo '<div class="notice notice-warning inline" style="margin:0 0 1em 0;"><p>';
		echo esc_html( sprintf(
			/* translators: %d: URL cap number */
			__( 'Index limit reached (%d URLs). This page is not in search. Run a full reindex or upgrade your plan to index more URLs.', 'searchus' ),
			$cap
		) );
		echo '</p></div>';
	}, 5, 1 );

	// Notice on edit screen for pages that are NOT the FW-Search page (avoid running any code when editing FW-Search to prevent critical errors with theme/page builders).
	add_action( 'load-post.php', function (): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core edit screen URL ?post=; capability checked before any output.
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$search_page_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
		if ( $post_id > 0 && $search_page_id > 0 && $post_id === $search_page_id ) {
			return;
		}
		add_action( 'edit_form_after_title', function ( $post ): void {
			if ( ! $post instanceof \WP_Post ) {
				return;
			}
			if ( $post->post_type !== 'page' ) {
				return;
			}
			$search_page_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
			if ( $search_page_id <= 0 || (int) $post->ID !== $search_page_id ) {
				return;
			}
			echo '<div class="notice notice-warning inline" style="margin:0 0 1em 0;"><p>';
			esc_html_e( 'This page is required by SearchUs as the results page. Do not change the template or slug. Deleting it will break your SearchUs site search.', 'searchus' );
			echo '</p></div>';
		}, 10, 1 );
	}, 10 );

	// On Pages list: show warning and confirm before Trash/Delete.
	add_action( 'admin_notices', function (): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || $screen->id !== 'edit-page' || $screen->post_type !== 'page' ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'fw_si_dismiss_search_page_list_notice', true ) === '1' ) {
			return;
		}
		$search_page_id = (int) get_option( FW_SI_OPTION_SEARCH_PAGE_ID, 0 );
		if ( $search_page_id <= 0 ) {
			return;
		}
		$post = get_post( $search_page_id );
		$name = $post && $post->post_type === 'page' ? $post->post_title : __( 'FW-Search', 'searchus' );
		echo '<div class="notice notice-info is-dismissible fw-si-searchus-pages-notice"><p>';
		echo esc_html( sprintf(
			/* translators: %s: page title (e.g. FW-Search) */
			__( 'The page “%s” is required by SearchUs as the results page. Deleting it will break your SearchUs site search.', 'searchus' ),
			$name
		) );
		echo '</p></div>';
	}, 10 );

}
