<?php
/**
 * Sec-7: HMAC request signing for API authentication.
 *
 * Every request to the FunnelWon API includes:
 *   X-FW-SI-Timestamp  — Unix epoch seconds
 *   X-FW-SI-Signature  — HMAC-SHA256 of canonical string
 *
 * Canonical string: METHOD\nPATH\nTIMESTAMP\nSHA256(body)
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FW_SI_OPTION_SIGNING_SECRET', 'fw_si_signing_secret' );
define( 'FW_SI_OPTION_SIGNING_SECRET_DOMAIN', 'fw_si_signing_secret_domain' );

/**
 * Store signing secret from activation response.
 * Uses direct DB write (like license key) to avoid object cache staleness.
 * Also records the domain the secret was issued for so we can detect env migrations.
 *
 * @param string $secret Hex-encoded signing secret.
 */
function fw_si_persist_signing_secret( $secret ) {
	$secret = is_string( $secret ) ? trim( $secret ) : '';
	global $wpdb;
	$opt_key = FW_SI_OPTION_SIGNING_SECRET;
	if ( $secret === '' ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct options row delete for signing secret.
		$wpdb->delete( $wpdb->options, array( 'option_name' => $opt_key ), array( '%s' ) );
		delete_option( FW_SI_OPTION_SIGNING_SECRET_DOMAIN );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bypass cache for signing secret persistence.
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => $opt_key,
				'option_value' => $secret,
				'autoload'     => 'no',
			),
			array( '%s', '%s', '%s' )
		);
		$current_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( is_string( $current_host ) && $current_host !== '' ) {
			update_option( FW_SI_OPTION_SIGNING_SECRET_DOMAIN, $current_host, false );
		}
	}
	wp_cache_delete( $opt_key, 'options' );
}

/**
 * Read signing secret directly from DB (bypasses object cache).
 *
 * @return string
 */
function fw_si_get_signing_secret() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read secret bypassing object cache.
	$value = $wpdb->get_var( $wpdb->prepare(
		"SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1",
		FW_SI_OPTION_SIGNING_SECRET
	) );
	return is_string( $value ) ? trim( $value ) : '';
}

/**
 * Compute HMAC signature headers for an API request.
 *
 * @param string $method  HTTP method (GET, POST).
 * @param string $url     Full URL (path is extracted).
 * @param string $body    Request body string (empty string for GET).
 * @return array Associative array with X-FW-SI-Timestamp and X-FW-SI-Signature, or empty if no secret.
 */
function fw_si_compute_api_signature( $method, $url, $body = '' ) {
	$secret = fw_si_get_signing_secret();
	if ( $secret === '' ) {
		return array();
	}

	$method    = strtoupper( is_string( $method ) ? trim( $method ) : 'GET' );
	$body      = is_string( $body ) ? $body : '';
	$timestamp = (string) time();

	$parsed = wp_parse_url( $url );
	$path   = isset( $parsed['path'] ) ? $parsed['path'] : '/';

	$body_hash = hash( 'sha256', $body );
	$canonical = $method . "\n" . $path . "\n" . $timestamp . "\n" . $body_hash;
	$signature = hash_hmac( 'sha256', $canonical, $secret );

	return array(
		'X-FW-SI-Timestamp' => $timestamp,
		'X-FW-SI-Signature' => $signature,
	);
}

/**
 * Merge HMAC signature headers into an existing headers array for wp_remote_*.
 *
 * @param array  $headers Existing headers array.
 * @param string $method  HTTP method.
 * @param string $url     Full URL.
 * @param string $body    Request body.
 * @return array Headers with HMAC headers merged in.
 */
function fw_si_merge_hmac_headers( $headers, $method, $url, $body = '' ) {
	// The service supports plugin versions from a minimum; it needs to know which one is calling.
	$headers['X-Plugin-Version'] = FW_SI_VERSION;
	$sig_headers = fw_si_compute_api_signature( $method, $url, $body );
	if ( ! empty( $sig_headers ) ) {
		$headers = array_merge( $headers, $sig_headers );
	}
	return $headers;
}

/**
 * Check if the current domain differs from the domain the signing secret was issued for.
 * Returns false if no secret is stored or domain matches; returns the stored domain on mismatch.
 *
 * @return string|false Stored (stale) domain on mismatch, false if OK.
 */
function fw_si_detect_signing_domain_mismatch() {
	$secret = fw_si_get_signing_secret();
	if ( $secret === '' ) {
		return false;
	}
	$stored_domain = get_option( FW_SI_OPTION_SIGNING_SECRET_DOMAIN, '' );
	if ( $stored_domain === '' ) {
		return false;
	}
	$current_host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( ! is_string( $current_host ) || $current_host === '' ) {
		return false;
	}
	if ( strcasecmp( $stored_domain, $current_host ) === 0 ) {
		return false;
	}
	return $stored_domain;
}

/**
 * Show admin notice when the site domain has changed since the signing secret was issued.
 * Includes a one-click re-activate button that calls the activation API with the stored license key.
 */
function fw_si_admin_notice_domain_mismatch() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$stale_domain = fw_si_detect_signing_domain_mismatch();
	if ( $stale_domain === false ) {
		return;
	}
	$current_host = wp_parse_url( home_url(), PHP_URL_HOST );
	$has_key = function_exists( 'fw_si_get_license_key_from_db' ) && fw_si_get_license_key_from_db() !== '';
	$nonce = wp_create_nonce( 'fw_si_reactivate_domain' );
	$ajax_url = admin_url( 'admin-ajax.php' );
	?>
	<div class="notice notice-error" id="fw-si-domain-mismatch-notice" style="border-left-color:#dc3232;">
		<p>
			<strong><?php esc_html_e( 'FunnelWon Search — Domain Change Detected', 'searchus' ); ?></strong>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: old domain, 2: current domain */
				esc_html__( 'Your site domain has changed from %1$s to %2$s. Search is paused because the signing secret was issued for the previous domain.', 'searchus' ),
				'<code>' . esc_html( $stale_domain ) . '</code>',
				'<code>' . esc_html( $current_host ) . '</code>'
			);
			?>
		</p>
		<p>
			<?php if ( $has_key ) : ?>
				<button type="button" id="fw-si-reactivate-domain-btn" class="button button-primary">
					<?php esc_html_e( 'Re-Activate for This Domain', 'searchus' ); ?>
				</button>
				<span id="fw-si-reactivate-domain-msg" style="margin-left:10px;"></span>
			<?php else : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=searchus' ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Go to FunnelWon Settings to Activate', 'searchus' ); ?>
				</a>
			<?php endif; ?>
		</p>
	</div>
	<?php
	if ( $has_key ) {
		$fw_si_reactivate_js = '(function(){var btn=document.getElementById("fw-si-reactivate-domain-btn");var msg=document.getElementById("fw-si-reactivate-domain-msg");if(!btn)return;btn.addEventListener("click",function(){btn.disabled=true;btn.textContent=' . wp_json_encode( __( 'Re-activating...', 'searchus' ) ) . ';msg.textContent="";var data=new FormData();data.append("action","fw_si_reactivate_domain");data.append("nonce",' . wp_json_encode( $nonce ) . ');fetch(' . wp_json_encode( $ajax_url ) . ',{method:"POST",credentials:"same-origin",body:data}).then(function(r){return r.json();}).then(function(res){if(res.success){msg.style.color="#00a32a";msg.textContent=' . wp_json_encode( __( 'Success! Reloading...', 'searchus' ) ) . ';setTimeout(function(){location.reload();},1000);}else{btn.disabled=false;btn.textContent=' . wp_json_encode( __( 'Re-Activate for This Domain', 'searchus' ) ) . ';msg.style.color="#dc3232";msg.textContent=res.data&&res.data.message?res.data.message:' . wp_json_encode( __( 'Re-activation failed. Please try again.', 'searchus' ) ) . ';}}).catch(function(){btn.disabled=false;btn.textContent=' . wp_json_encode( __( 'Re-Activate for This Domain', 'searchus' ) ) . ';msg.style.color="#dc3232";msg.textContent=' . wp_json_encode( __( 'Network error. Please try again.', 'searchus' ) ) . ';});});})();';
		add_action(
			'admin_print_footer_scripts',
			static function () use ( $fw_si_reactivate_js ) {
				$handle = 'fw-si-domain-reactivate';
				wp_register_script( $handle, false, array(), FW_SI_VERSION, true );
				wp_enqueue_script( $handle );
				wp_add_inline_script( $handle, $fw_si_reactivate_js, 'after' );
			},
			1
		);
	}
}
add_action( 'admin_notices', 'fw_si_admin_notice_domain_mismatch' );

/**
 * AJAX handler: re-activate license for the current domain using the stored license key.
 * Calls the same activation API endpoint, stores the new signing secret + domain.
 */
add_action( 'wp_ajax_fw_si_reactivate_domain', function () {
	check_ajax_referer( 'fw_si_reactivate_domain', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Unauthorized', 'searchus' ) ) );
	}

	$license_key = function_exists( 'fw_si_get_license_key_from_db' ) ? fw_si_get_license_key_from_db() : '';
	if ( $license_key === '' ) {
		wp_send_json_error( array( 'message' => __( 'No API key found. Please activate manually.', 'searchus' ) ) );
	}

	$domain = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	if ( $domain === '' ) {
		$raw = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $raw ) ) {
			$raw = wp_parse_url( get_site_url(), PHP_URL_HOST );
		}
		$domain = is_string( $raw ) ? trim( $raw ) : '';
	}

	$activate_body = array( 'license_key' => $license_key, 'domain' => $domain );
	if ( function_exists( 'fw_si_domain_proof_activate_fields' ) ) {
		$activate_body = fw_si_domain_proof_activate_fields( $activate_body );
	}

	$base = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : 'https://query.searchus.io';
	$url  = rtrim( $base, '/' ) . '/v1/license/activate';
	$res  = wp_remote_post(
		$url,
		array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $activate_body ),
		)
	);

	if ( is_wp_error( $res ) ) {
		wp_send_json_error( array( 'message' => $res->get_error_message() ) );
	}

	$code = wp_remote_retrieve_response_code( $res );
	$body = wp_remote_retrieve_body( $res );
	$data = is_string( $body ) && $body !== '' ? json_decode( $body, true ) : null;

	if ( $code < 200 || $code >= 300 ) {
		$err = is_array( $data ) && isset( $data['detail'] ) ? $data['detail'] : ( 'HTTP ' . $code );
		wp_send_json_error( array( 'message' => $err ) );
	}

	if ( is_array( $data ) && isset( $data['status'] ) && $data['status'] === 'pending_verification' ) {
		$proof = function_exists( 'fw_si_domain_proof_complete' )
			? fw_si_domain_proof_complete( $license_key, $domain, $data )
			: array( 'state' => 'pending', 'message' => __( 'Domain verification is required.', 'searchus' ) );
		if ( $proof['state'] !== 'verified' ) {
			wp_send_json_error( array( 'message' => isset( $proof['message'] ) ? $proof['message'] : '' ) );
		}
		$data = $proof['data'];
	}

	if ( isset( $data['signing_secret'] ) && is_string( $data['signing_secret'] ) && trim( $data['signing_secret'] ) !== '' ) {
		fw_si_persist_signing_secret( $data['signing_secret'] );
	}

	set_transient( 'fw_si_license_just_activated', '1', 120 );
	set_transient( 'fw_si_license_just_activated_key', $license_key, 120 );

	if ( function_exists( 'fw_si_clear_activation_verify' ) ) {
		fw_si_clear_activation_verify();
	}

	wp_send_json_success( array( 'message' => __( 'License re-activated for this domain.', 'searchus' ) ) );
} );
