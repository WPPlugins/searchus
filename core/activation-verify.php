<?php
/**
 * License activation: ephemeral HTTPS page for domain proof on public hostnames (cache-bypassing URL).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option: hex token; must appear in verify page HTML for API check. */
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN', 'fw_si_activation_verify_token' );

/** Option: post ID of the ephemeral verification page. */
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID', 'fw_si_activation_verify_post_id' );

/** Option: Unix time when verify page was created (orphan TTL). */
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT', 'fw_si_activation_verify_created_at' );

/**
 * Orphan cleanup: delete verify page + options if activation never finishes (abandoned click, crash).
 * Intended “live” window during a normal activate is seconds; this TTL only covers leftovers.
 */
define( 'FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC', 600 );

/** Post meta: marks plugin-owned verification page. */
define( 'FW_SI_META_ACTIVATION_VERIFY', '_fw_si_activation_verify' );

/** URL slug prefix; must match API path validation (activation_domain_verify.py). */
define( 'FW_SI_ACTIVATION_VERIFY_SLUG_PREFIX', 'fw-si-v-' );

/**
 * Host portion of site_id for proof rules: strip trailing -{16hex} install binding suffix.
 *
 * @param string $site_id Effective API site id (may be host or host-binding).
 * @return string Lowercase host fragment for ambiguous checks.
 */
function fw_si_activation_hostname_for_proof_rules( $site_id ) {
	$s = is_string( $site_id ) ? strtolower( trim( $site_id ) ) : '';
	if ( $s === '' ) {
		return '';
	}
	if ( preg_match( '/^(.+)-([a-f0-9]{16})$/', $s, $m ) ) {
		return $m[1];
	}
	return $s;
}

/**
 * Whether HTTP domain proof is skipped (localhost, .local, private IP, composite binding id, etc.).
 *
 * @param string $domain_site_id Value sent as domain to POST /license/activate.
 * @return bool True when ambiguous / non-public proof surface.
 */
function fw_si_activation_domain_is_ambiguous( $domain_site_id ) {
	$host = fw_si_activation_hostname_for_proof_rules( $domain_site_id );
	if ( $host === '' ) {
		return true;
	}
	if ( function_exists( 'fw_si_is_ambiguous_api_hostname' ) ) {
		return fw_si_is_ambiguous_api_hostname( $host );
	}
	return true;
}

/**
 * Whether the current front request is serving an ephemeral activation-verify page.
 *
 * @return bool
 */
function fw_si_is_activation_verify_request(): bool {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return false;
	}
	if ( ! is_singular( 'page' ) ) {
		return false;
	}
	$pid = get_queried_object_id();
	if ( $pid <= 0 ) {
		return false;
	}
	return get_post_meta( $pid, FW_SI_META_ACTIVATION_VERIFY, true ) === '1';
}

/**
 * Delete pages marked as activation verification (meta query).
 *
 * @param int|null $older_than_sec If set, only delete posts older than this many seconds. If null, delete all marked pages.
 * @return void
 */
function fw_si_activation_verify_delete_pages_by_meta_query( $older_than_sec = null ): void {
	// No suppress_filters — VIP/hosting rules prohibit it; meta query is bounded (50) and runs only during activation cleanup.
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded cleanup query; raw SQL would bypass APIs without benefit here.
	$ids = get_posts(
		array(
			'post_type'      => 'page',
			'post_status'    => 'any',
			'meta_key'       => FW_SI_META_ACTIVATION_VERIFY,
			'meta_value'     => '1',
			'fields'         => 'ids',
			'posts_per_page' => 50,
		)
	);
	// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	if ( empty( $ids ) ) {
		return;
	}
	$now = time();
	foreach ( $ids as $pid ) {
		$pid = (int) $pid;
		if ( $pid <= 0 ) {
			continue;
		}
		if ( $older_than_sec !== null ) {
			$ts = (int) get_post_time( 'U', true, $pid );
			if ( $ts <= 0 ) {
				$ts = (int) get_post_time( 'U', false, $pid );
			}
			if ( $ts <= 0 || ( $now - $ts ) <= (int) $older_than_sec ) {
				continue;
			}
		}
		wp_delete_post( $pid, true );
	}
}

/**
 * Delete ephemeral page and post options (not the token option — use clear all).
 * Uses stored post ID first, then the same meta query as TTL so success-path cleanup matches orphan GC.
 *
 * @return void
 */
function fw_si_activation_verify_delete_ephemeral_page(): void {
	$pid = (int) get_option( FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID, 0 );
	if ( $pid > 0 ) {
		$p = get_post( $pid );
		if ( $p && $p->post_type === 'page' ) {
			$slug_ok = is_string( $p->post_name ) && strpos( strtolower( $p->post_name ), FW_SI_ACTIVATION_VERIFY_SLUG_PREFIX ) === 0;
			$meta_ok = get_post_meta( $pid, FW_SI_META_ACTIVATION_VERIFY, true ) === '1';
			if ( $meta_ok || $slug_ok ) {
				wp_delete_post( $pid, true );
			}
		}
	}
	fw_si_activation_verify_delete_pages_by_meta_query( null );

	delete_option( FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID );
	delete_option( FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT );
	wp_cache_delete( FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID, 'options' );
	wp_cache_delete( FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT, 'options' );
}

/**
 * @return string Non-empty hex token (stored in option).
 */
function fw_si_generate_activation_verify_token() {
	try {
		$val = bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		$val = substr( md5( (string) wp_rand() . microtime( true ) . ( function_exists( 'wp_nonce_tick' ) ? (string) wp_nonce_tick() : '' ) ), 0, 32 );
	}
	$opt = FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN;
	update_option( $opt, $val, false );
	wp_cache_delete( $opt, 'options' );
	return $val;
}

/**
 * @return string Current token or empty.
 */
function fw_si_get_activation_verify_token() {
	$v = get_option( FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN, '' );
	return is_string( $v ) ? $v : '';
}

/**
 * Remove token option only (rare internal use).
 *
 * @return void
 */
function fw_si_clear_activation_verify_token_option_only(): void {
	$opt = FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN;
	delete_option( $opt );
	wp_cache_delete( $opt, 'options' );
}

/**
 * Delete ephemeral page, timestamps, and token. Call after successful/failed activation handling.
 *
 * @return void
 */
function fw_si_clear_activation_verify() {
	fw_si_activation_verify_delete_ephemeral_page();
	fw_si_clear_activation_verify_token_option_only();
}

/**
 * @deprecated Use fw_si_clear_activation_verify().
 */
function fw_si_clear_activation_verify_token() {
	fw_si_clear_activation_verify();
}

/**
 * Orphan verify pages older than FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC.
 *
 * @return void
 */
function fw_si_activation_verify_gc_orphans(): void {
	$created = (int) get_option( FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT, 0 );
	if ( $created > 0 && ( time() - $created ) > FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC ) {
		fw_si_clear_activation_verify();
	}
	fw_si_activation_verify_gc_stale_meta_pages();
}

/**
 * Remove verification pages left behind when options were cleared but wp_delete_post did not run
 * (e.g. meta check failed). Same meta query as success cleanup, but age-gated so background init
 * does not delete a page from an activation still in progress.
 *
 * @return void
 */
function fw_si_activation_verify_gc_stale_meta_pages(): void {
	fw_si_activation_verify_delete_pages_by_meta_query( FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC );
}

/**
 * Create published page at /fw-si-v-{token}/ with token in HTML (unique URL avoids full-page cache collisions).
 *
 * @param string $token 32-char hex.
 * @return int|WP_Error Post ID or error.
 */
function fw_si_create_activation_verify_page( $token ) {
	if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
		return new WP_Error( 'fw_si_verify_token', __( 'Could not create verification page.', 'searchus' ) );
	}
	$base_slug = FW_SI_ACTIVATION_VERIFY_SLUG_PREFIX . $token;
	$slug      = $base_slug;
	$existing  = get_page_by_path( $slug, OBJECT, 'page' );
	if ( $existing ) {
		if ( get_post_meta( $existing->ID, FW_SI_META_ACTIVATION_VERIFY, true ) === '1' ) {
			wp_delete_post( $existing->ID, true );
		} else {
			try {
				$suffix = bin2hex( random_bytes( 4 ) );
			} catch ( Exception $e ) {
				$suffix = substr( md5( (string) wp_rand() ), 0, 8 );
			}
			$slug = $base_slug . '-' . $suffix;
		}
	}

	$content = '<!--fw-si-verify:' . $token . '-->';

	$post_id = wp_insert_post(
		array(
			'post_title'   => __( 'License verification', 'searchus' ),
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_content' => $content,
			'post_author'  => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
		),
		true
	);

	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	if ( $post_id <= 0 ) {
		return new WP_Error( 'fw_si_verify_insert', __( 'Could not create verification page.', 'searchus' ) );
	}

	update_post_meta( $post_id, FW_SI_META_ACTIVATION_VERIFY, '1' );

	return (int) $post_id;
}

/**
 * Public HTTPS URL for the ephemeral verify page (/fw-si-v-{token}/).
 *
 * Plain permalinks return ?page_id= from get_permalink(), which fails API path validation.
 * Register a top-level rewrite rule so the path URL resolves without changing site permalinks.
 *
 * @param int    $post_id Page ID.
 * @param string $slug    Page slug (fw-si-v-…).
 * @return string
 */
function fw_si_activation_verify_public_url( $post_id, $slug ) {
	$post_id = (int) $post_id;
	$slug    = is_string( $slug ) ? trim( $slug, '/' ) : '';
	if ( $post_id <= 0 || $slug === '' ) {
		return '';
	}

	add_rewrite_rule(
		'^' . preg_quote( $slug, '/' ) . '/?$',
		'index.php?page_id=' . $post_id,
		'top'
	);
	flush_rewrite_rules( false );

	$url = home_url( user_trailingslashit( $slug ) );
	$home_scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
	if ( is_ssl() || $home_scheme === 'https' ) {
		$url = set_url_scheme( $url, 'https' );
	}
	return is_string( $url ) ? $url : '';
}

/**
 * For verifiable domains: ephemeral page + activation_verify_token + activation_verify_url on body.
 *
 * @param array  $activate_body Reference; must already include license_key and domain.
 * @param string $domain        Same domain string sent in body.domain.
 * @return array { ok: bool, message?: string }
 */
function fw_si_license_activate_attach_domain_proof( array &$activate_body, $domain ) {
	if ( ! is_string( $domain ) || $domain === '' ) {
		return array( 'ok' => true );
	}
	if ( fw_si_activation_domain_is_ambiguous( $domain ) ) {
		return array( 'ok' => true );
	}

	fw_si_activation_verify_delete_ephemeral_page();

	$token = fw_si_generate_activation_verify_token();
	$post  = fw_si_create_activation_verify_page( $token );
	if ( is_wp_error( $post ) ) {
		fw_si_clear_activation_verify_token_option_only();
		return array(
			'ok'      => false,
			'message' => $post->get_error_message(),
		);
	}

	$url = fw_si_activation_verify_public_url(
		(int) $post,
		get_post_field( 'post_name', $post ) ?: ( FW_SI_ACTIVATION_VERIFY_SLUG_PREFIX . $token )
	);
	if ( $url === '' || ! preg_match( '#/fw-si-v-[a-f0-9]{32}#i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
		wp_delete_post( $post, true );
		fw_si_clear_activation_verify_token_option_only();
		return array(
			'ok'      => false,
			'message' => __( 'Could not resolve verification page URL.', 'searchus' ),
		);
	}

	update_option( FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID, $post, false );
	update_option( FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT, time(), false );
	wp_cache_delete( FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID, 'options' );
	wp_cache_delete( FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT, 'options' );

	$activate_body['activation_verify_token'] = $token;
	$activate_body['activation_verify_url']   = $url;

	return array( 'ok' => true );
}

/**
 * Best-effort loopback GET to the verify URL (optional cache warm).
 *
 * @param string $url   Full HTTPS URL.
 * @param string $token Expected token substring in HTML.
 * @return array { ok: bool, soft?: bool, message?: string }
 */
function fw_si_activation_loopback_probe_verify_url( $url, $token ) {
	if ( ! is_string( $url ) || $url === '' || ! is_string( $token ) || $token === '' ) {
		return array( 'ok' => true );
	}
	$res = wp_remote_get(
		$url,
		array(
			'timeout'     => 15,
			'sslverify'   => true,
			'redirection' => 5,
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		)
	);
	if ( is_wp_error( $res ) ) {
		return array(
			'ok'      => false,
			'soft'    => true,
			'message' => $res->get_error_message(),
		);
	}
	$html = wp_remote_retrieve_body( $res );
	if ( ! is_string( $html ) || strpos( $html, $token ) === false ) {
		return array( 'ok' => false, 'soft' => true );
	}
	return array( 'ok' => true );
}

add_action( 'init', 'fw_si_activation_verify_gc_orphans', 30 );

add_action(
	'send_headers',
	function (): void {
		if ( ! fw_si_is_activation_verify_request() ) {
			return;
		}
		if ( headers_sent() ) {
			return;
		}
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
		header( 'Surrogate-Control: no-store' );
	},
	1
);

add_filter(
	'wp_robots',
	function ( array $robots ): array {
		if ( ! fw_si_is_activation_verify_request() ) {
			return $robots;
		}
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		return $robots;
	},
	99
);
