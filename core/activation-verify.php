<?php
/**
 * Domain proof (3.1.0). When the API answers an activation with status pending_verification, the plugin
 * serves the token it returned at /.well-known/searchus-verify.txt, at /?searchus_verify=1, and in a meta
 * tag on the home page, then asks the API to look for it (POST /v1/license/verify-domain).
 *
 * Also removes verification pages left by versions before 3.1.0 (/fw-si-v-{token}/).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option: { token, at } served while a domain verification is pending. Autoloaded (read on front requests). */
define( 'FW_SI_OPTION_DOMAIN_PROOF_TOKEN', 'fw_si_domain_proof_token' );

/** Stop serving a token after this long; the API forgets a pending verification after 7 days. */
define( 'FW_SI_DOMAIN_PROOF_TOKEN_TTL_SEC', 7 * DAY_IN_SECONDS );

/** Path the API checks first; must match the API (app/domain_proof.py). */
define( 'FW_SI_DOMAIN_PROOF_FILE_PATH', '/.well-known/searchus-verify.txt' );

/** Legacy (before 3.1.0): verification page options and marker, kept only to clean up leftovers. */
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN', 'fw_si_activation_verify_token' );
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_POST_ID', 'fw_si_activation_verify_post_id' );
define( 'FW_SI_OPTION_ACTIVATION_VERIFY_CREATED_AT', 'fw_si_activation_verify_created_at' );
define( 'FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC', 600 );
define( 'FW_SI_META_ACTIVATION_VERIFY', '_fw_si_activation_verify' );
define( 'FW_SI_ACTIVATION_VERIFY_SLUG_PREFIX', 'fw-si-v-' );

/**
 * Fields every activation request sends so the API knows this plugin can complete domain proof.
 *
 * @param array $body Activation body (license_key, domain, ...).
 * @return array
 */
function fw_si_domain_proof_activate_fields( array $body ): array {
	$body['domain_proof']   = true;
	$body['plugin_version'] = defined( 'FW_SI_VERSION' ) ? FW_SI_VERSION : '';
	return $body;
}

/**
 * @return string Token being served, or empty (none, or older than FW_SI_DOMAIN_PROOF_TOKEN_TTL_SEC).
 */
function fw_si_domain_proof_get_token(): string {
	$v = get_option( FW_SI_OPTION_DOMAIN_PROOF_TOKEN, array() );
	if ( ! is_array( $v ) || empty( $v['token'] ) || ! is_string( $v['token'] ) ) {
		return '';
	}
	if ( time() - (int) ( $v['at'] ?? 0 ) > FW_SI_DOMAIN_PROOF_TOKEN_TTL_SEC ) {
		return '';
	}
	return $v['token'];
}

/**
 * Start serving a token (kept between Activate attempts so a retry or a manually uploaded file still matches).
 *
 * @param string $token Token from the API.
 * @return void
 */
function fw_si_domain_proof_save_token( $token ): void {
	update_option( FW_SI_OPTION_DOMAIN_PROOF_TOKEN, array( 'token' => $token, 'at' => time() ), true );
	wp_cache_delete( FW_SI_OPTION_DOMAIN_PROOF_TOKEN, 'options' );
}

/**
 * Stop serving the token.
 *
 * @return void
 */
function fw_si_domain_proof_clear(): void {
	delete_option( FW_SI_OPTION_DOMAIN_PROOF_TOKEN );
	wp_cache_delete( FW_SI_OPTION_DOMAIN_PROOF_TOKEN, 'options' );
}

/**
 * Message from an API error body (detail string or validation list).
 *
 * @param mixed  $data     Decoded JSON.
 * @param string $fallback Used when the body has no message.
 * @return string
 */
function fw_si_domain_proof_api_message( $data, $fallback ): string {
	if ( is_array( $data ) ) {
		if ( ! empty( $data['verification_error'] ) && is_string( $data['verification_error'] ) ) {
			return $data['verification_error'];
		}
		if ( ! empty( $data['detail'] ) && is_string( $data['detail'] ) ) {
			return $data['detail'];
		}
	}
	return $fallback;
}

/**
 * After an activation response with status pending_verification: store and serve the token, then ask
 * the API to look for it.
 *
 * @param string $license_key   API key being activated.
 * @param string $domain        Site ID sent to the API.
 * @param array  $activate_data Decoded activation response.
 * @return array { state: 'verified'|'pending', data?: array (activation response when verified), message?: string }
 */
function fw_si_domain_proof_complete( $license_key, $domain, array $activate_data ): array {
	$token = isset( $activate_data['verification_token'] ) && is_string( $activate_data['verification_token'] )
		? trim( $activate_data['verification_token'] )
		: '';
	if ( ! preg_match( '/^[A-Za-z0-9_\-]{16,128}$/', $token ) ) {
		return array(
			'state'   => 'pending',
			'message' => __( 'SearchUs did not return a valid verification token. Click Activate again.', 'searchus' ),
		);
	}
	fw_si_domain_proof_save_token( $token );

	$base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
	$res  = wp_remote_post(
		rtrim( $base, '/' ) . '/v1/license/verify-domain',
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'license_key'    => $license_key,
					'domain'         => $domain,
					'plugin_version' => defined( 'FW_SI_VERSION' ) ? FW_SI_VERSION : '',
				)
			),
		)
	);
	if ( is_wp_error( $res ) ) {
		return array( 'state' => 'pending', 'message' => fw_si_domain_proof_with_manual_hint( $res->get_error_message(), $token ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( $code >= 200 && $code < 300 && is_array( $data ) && isset( $data['status'] ) && $data['status'] === 'ok' ) {
		fw_si_domain_proof_clear();
		return array( 'state' => 'verified', 'data' => $data );
	}
	$msg = fw_si_domain_proof_api_message(
		$data,
		sprintf(
			/* translators: %d: HTTP status code from the verification request. */
			__( 'Domain verification failed (HTTP %d).', 'searchus' ),
			$code
		)
	);
	return array( 'state' => 'pending', 'message' => fw_si_domain_proof_with_manual_hint( $msg, $token ) );
}

/**
 * Add the do-it-yourself option: plain files often still load when WordPress itself is blocked.
 *
 * @param string $message Reason from the API.
 * @param string $token   Token being served.
 * @return string
 */
function fw_si_domain_proof_with_manual_hint( $message, $token ): string {
	return trim( $message ) . ' ' . sprintf(
		/* translators: %s: verification code. */
		__( 'You can also upload a plain-text file to /.well-known/searchus-verify.txt in your site’s root folder containing only: %s', 'searchus' ),
		$token
	);
}

/**
 * Answer /.well-known/searchus-verify.txt and ?searchus_verify=1 with the token, before themes and most
 * plugins (maintenance mode, redirects) run. Reads the request path directly so it works without rewrite
 * rules or pretty permalinks.
 *
 * @return void
 */
function fw_si_domain_proof_maybe_serve(): void {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}
	$uri       = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path      = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	$is_file   = in_array( $path, array( FW_SI_DOMAIN_PROOF_FILE_PATH, $home_path . FW_SI_DOMAIN_PROOF_FILE_PATH ), true );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only answer; no state change.
	$is_query = isset( $_GET['searchus_verify'] ) && sanitize_text_field( wp_unslash( $_GET['searchus_verify'] ) ) === '1';
	if ( ! $is_file && ! $is_query ) {
		return;
	}
	$token = fw_si_domain_proof_get_token();
	if ( $token === '' ) {
		if ( $is_file ) {
			status_header( 404 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			exit;
		}
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared constant read by page cache plugins.
		define( 'DONOTCACHEPAGE', true );
	}
	status_header( 200 );
	nocache_headers();
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	echo esc_html( $token );
	exit;
}
add_action( 'plugins_loaded', 'fw_si_domain_proof_maybe_serve', 1 );

add_action(
	'wp_head',
	function (): void {
		if ( ! ( is_front_page() || is_home() ) ) {
			return;
		}
		$token = fw_si_domain_proof_get_token();
		if ( $token === '' ) {
			return;
		}
		echo '<meta name="searchus-verify" content="' . esc_attr( $token ) . '" />' . "\n";
	},
	1
);

/* ---------------------------------------------------------------------------------------------
 * Legacy cleanup: verification pages created by versions before 3.1.0.
 * ------------------------------------------------------------------------------------------- */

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
 * Delete a leftover verification page and its options (not the token option — use clear all).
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
 * Remove the legacy token option only.
 *
 * @return void
 */
function fw_si_clear_activation_verify_token_option_only(): void {
	$opt = FW_SI_OPTION_ACTIVATION_VERIFY_TOKEN;
	delete_option( $opt );
	wp_cache_delete( $opt, 'options' );
}

/**
 * Delete any leftover verification page, timestamps, and legacy token. Called after activation.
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
 * Leftover verification pages older than FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC.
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
 * Remove verification pages left behind when options were cleared but wp_delete_post did not run.
 *
 * @return void
 */
function fw_si_activation_verify_gc_stale_meta_pages(): void {
	fw_si_activation_verify_delete_pages_by_meta_query( FW_SI_ACTIVATION_VERIFY_ORPHAN_TTL_SEC );
}

add_action( 'init', 'fw_si_activation_verify_gc_orphans', 30 );
