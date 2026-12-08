<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Service status for this site. The SearchUs service can stop serving search for a site: the free plan
 * attribution check suspended it, or this plugin version is no longer supported. Visitors then get
 * WordPress's built-in search; the saved search setting is never changed, and indexing keeps running.
 * Admins see why (SearchUs settings, Dashboard, Plugins) and can ask the service to check again.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const FW_SI_OPTION_SEARCH_FALLBACK   = 'fw_si_search_fallback';
const FW_SI_OPTION_ATTRIBUTION_CHECK = 'fw_si_attribution_check';
const FW_SI_REFUSAL_SUSPENDED        = 'attribution_suspended';
const FW_SI_REFUSAL_UPDATE           = 'plugin_update_required';

/**
 * @return array{code?:string,since?:int,version?:string}
 */
function fw_si_search_fallback(): array {
	$v = get_option( FW_SI_OPTION_SEARCH_FALLBACK, [] );
	return is_array( $v ) ? $v : [];
}

/**
 * True while visitors should get WordPress's built-in search because the service refused this site.
 */
function fw_si_search_fallback_active(): bool {
	$f    = fw_si_search_fallback();
	$code = isset( $f['code'] ) ? (string) $f['code'] : '';
	if ( $code === '' ) {
		return false;
	}
	// "Update required" ends with an update, or after a day (the next search asks the service again).
	if ( $code === FW_SI_REFUSAL_UPDATE
		&& ( ( $f['version'] ?? '' ) !== FW_SI_VERSION || (int) ( $f['since'] ?? 0 ) < time() - DAY_IN_SECONDS ) ) {
		fw_si_search_fallback_clear();
		return false;
	}
	return true;
}

/**
 * True when this request asked for WordPress built-in search (outage fallback continue URL).
 * Prevents SearchUs ↔ /?s= redirect loops when _fw_wp_fallback JS sends visitors to native search.
 */
function fw_si_request_wants_native_wp_search(): bool {
	if ( function_exists( 'fw_si_public_query_string' ) ) {
		$flag = sanitize_key( (string) fw_si_public_query_string( 'fw_si_native', '' ) );
		if ( $flag === '1' || $flag === 'true' ) {
			return true;
		}
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public search flag, read only.
	if ( isset( $_GET['fw_si_native'] ) ) {
		$raw = sanitize_key( wp_unslash( (string) $_GET['fw_si_native'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return ( $raw === '1' || $raw === 'true' );
	}
	return false;
}

/**
 * Front-end search decisions: the "default WordPress results" setting, or a service refusal.
 */
function fw_si_serve_wp_search(): bool {
	if ( fw_si_request_wants_native_wp_search() ) {
		return true;
	}
	return ( function_exists( 'fw_si_use_wp_default_search' ) && fw_si_use_wp_default_search() ) || fw_si_search_fallback_active();
}

function fw_si_search_fallback_set( string $code ): void {
	$cur = fw_si_search_fallback();
	if ( ( $cur['code'] ?? '' ) === $code && ( $cur['version'] ?? '' ) === FW_SI_VERSION ) {
		return;
	}
	update_option( FW_SI_OPTION_SEARCH_FALLBACK, [ 'code' => $code, 'since' => time(), 'version' => FW_SI_VERSION ], true );
	if ( $code === FW_SI_REFUSAL_SUSPENDED && ! wp_next_scheduled( 'fw_si_search_fallback_probe' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'fw_si_search_fallback_probe' );
	}
}

function fw_si_search_fallback_clear(): void {
	if ( get_option( FW_SI_OPTION_SEARCH_FALLBACK, null ) !== null ) {
		delete_option( FW_SI_OPTION_SEARCH_FALLBACK );
	}
	wp_clear_scheduled_hook( 'fw_si_search_fallback_probe' );
}

/**
 * While falling back, a search on the SearchUs results page goes to WordPress's built-in search.
 */
add_action( 'template_redirect', function () {
	if ( is_admin() || ! fw_si_search_fallback_active() || ! function_exists( 'fw_si_is_request_on_search_page_path' ) ) {
		return;
	}
	// A ?s= request on the page is parsed as a search, so is_page() is false there: match the path instead.
	if ( ! fw_si_is_request_on_search_page_path() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public search query, read only.
	$q = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
	if ( $q === '' ) {
		return;
	}
	wp_safe_redirect( add_query_arg( 's', rawurlencode( $q ), home_url( '/' ) ), 302 );
	exit;
}, 1 );

/**
 * Refusal code in an API error response, or '' when the error is anything else.
 */
function fw_si_service_refusal_code( int $http_code, string $detail ): string {
	if ( $http_code !== 403 ) {
		return '';
	}
	foreach ( [ FW_SI_REFUSAL_SUSPENDED, FW_SI_REFUSAL_UPDATE ] as $code ) {
		if ( strpos( $detail, $code ) === 0 ) {
			return $code;
		}
	}
	return '';
}

/**
 * True when this request should use WordPress search because the service is unreachable or overloaded (F1).
 * Unlike a 403 refusal, this is per-request — the next search tries SearchUs again.
 *
 * @param int    $http_code Error code from the API client (0 = transport / timeout).
 * @param string $detail    Error detail string.
 */
function fw_si_api_outage_should_fallback( int $http_code, string $detail = '' ): bool {
	if ( $http_code === 0 ) {
		return true;
	}
	if ( $http_code === 429 || $http_code >= 500 ) {
		return true;
	}
	// Backoff message while searches are paused after the service was busy/unreachable.
	if ( $detail !== '' && strpos( $detail, 'Searches paused' ) === 0 ) {
		return true;
	}
	return false;
}

/**
 * Hourly while suspended: GET /usage carries the check status, so a restored site goes back to SearchUs
 * search without waiting for a visitor.
 */
add_action( 'fw_si_search_fallback_probe', function () {
	if ( ! fw_si_search_fallback_active() ) {
		fw_si_search_fallback_clear();
		return;
	}
	if ( function_exists( 'fw_si_fetch_usage_from_api' ) ) {
		fw_si_fetch_usage_from_api( true );
	}
} );

/**
 * Every GET /usage response: keep the attribution check status for the notices, and follow a suspension
 * or a restore before any visitor's search is refused.
 *
 * @param array $usage Decoded usage response.
 */
function fw_si_attribution_check_sync( array $usage ): void {
	if ( ! array_key_exists( 'attribution_check_status', $usage ) ) {
		return;
	}
	$status = sanitize_key( (string) $usage['attribution_check_status'] );
	$new    = [
		'status'   => in_array( $status, [ 'warned', 'suspended' ], true ) ? $status : 'ok',
		'deadline' => isset( $usage['attribution_check_deadline'] ) && is_string( $usage['attribution_check_deadline'] ) ? $usage['attribution_check_deadline'] : '',
		'reason'   => isset( $usage['attribution_check_reason'] ) && is_string( $usage['attribution_check_reason'] ) ? $usage['attribution_check_reason'] : '',
		'notice'   => isset( $usage['attribution_check_notice'] ) && is_string( $usage['attribution_check_notice'] ) ? $usage['attribution_check_notice'] : '',
	];
	$prev = get_option( FW_SI_OPTION_ATTRIBUTION_CHECK, [] );
	$prev = is_array( $prev ) ? $prev : [];
	if ( $new !== $prev ) {
		if ( in_array( $prev['status'] ?? 'ok', [ 'warned', 'suspended' ], true ) && $new['status'] === 'ok' ) {
			set_transient( 'fw_si_attribution_all_clear', 1, WEEK_IN_SECONDS );
		}
		update_option( FW_SI_OPTION_ATTRIBUTION_CHECK, $new, false );
	}
	$fallback = fw_si_search_fallback();
	if ( $new['status'] === 'suspended' ) {
		fw_si_search_fallback_set( FW_SI_REFUSAL_SUSPENDED );
	} elseif ( ( $fallback['code'] ?? '' ) === FW_SI_REFUSAL_SUSPENDED ) {
		fw_si_search_fallback_clear();
	}
}

/**
 * The service sends its check reason in English; show the translated sentence when it's one we know.
 */
function fw_si_attribution_check_reason_text( string $reason ): string {
	$known = [
		'The attribution was missing from your search results page.' => __( 'The attribution was missing from your search results page.', 'searchus' ),
		'The attribution was on the page but hidden.'                 => __( 'The attribution was on the page but hidden.', 'searchus' ),
		'A required SearchUs script was missing from the page.'       => __( 'A required SearchUs script was missing from the page.', 'searchus' ),
		'The Predictive Search attribution was missing.'              => __( 'The Predictive Search attribution was missing.', 'searchus' ),
		'The attribution link was marked nofollow, sponsored or ugc.' => __( 'The attribution link was marked nofollow, sponsored or ugc.', 'searchus' ),
	];
	return $known[ $reason ] ?? $reason;
}

/**
 * SearchUs settings, Free plan: tell the owner when search engines are asked not to follow links on SearchUs
 * pages. This is never a failed check; search keeps working.
 *
 * @param string $service_notice The attribution check's notice from the service, in English.
 */
function fw_si_attribution_follow_notice( string $service_notice ): void {
	if ( ! function_exists( 'fw_si_tier' ) || fw_si_tier() !== 'free' ) {
		return;
	}
	$env = (string) get_option( 'fw_si_site_env_type', '' );
	if ( ! get_option( 'blog_public' ) && ( $env === '' || $env === 'primary' ) ) {
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Search engines are asked not to follow links on your site', 'searchus' ) . '</strong></p><p>'
			. esc_html__( 'Settings > Reading > "Discourage search engines from indexing this site" is on, so search engines don\'t follow links on your SearchUs pages, including the SearchUs attribution link the Free plan includes. Search keeps working. Turn the setting off when your site is ready for search engines.', 'searchus' )
			. '</p><p><a class="button" href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">' . esc_html__( 'Open Reading settings', 'searchus' ) . '</a></p></div>';
		return;
	}
	if ( $service_notice === '' ) {
		return;
	}
	$known = [
		'Your search pages tell search engines not to follow links, so the SearchUs attribution link isn\'t followed. This usually comes from Settings > Reading > "Discourage search engines", a site-wide SEO plugin setting, or a header added by your host or CDN.'
			=> __( 'Your search pages tell search engines not to follow links, so the SearchUs attribution link isn\'t followed. This usually comes from Settings > Reading > "Discourage search engines", a site-wide SEO plugin setting, or a header added by your host or CDN.', 'searchus' ),
	];
	echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Search engines are asked not to follow links on your search pages', 'searchus' ) . '</strong></p><p>'
		. esc_html( $known[ $service_notice ] ?? $service_notice ) . ' ' . esc_html__( 'Search keeps working.', 'searchus' ) . '</p></div>';
}

/**
 * Deadline from the service (ISO, UTC) as "October 30, 2026 at 3:00 PM UTC".
 */
function fw_si_attribution_check_deadline_text( string $iso ): string {
	$ts = $iso !== '' ? strtotime( $iso ) : false;
	if ( ! $ts ) {
		return '';
	}
	/* translators: Date format for the attribution check deadline (PHP date format; time is in UTC). */
	return wp_date( __( 'F j, Y \a\t g:i A \U\T\C', 'searchus' ), $ts, new DateTimeZone( 'UTC' ) );
}

/**
 * "Check again": ask the service to check this site now (it allows a few a day).
 */
add_action( 'wp_ajax_fw_si_attribution_recheck', function () {
	check_ajax_referer( 'fw_si_attribution_recheck' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'You do not have permission to do that.', 'searchus' ) ], 403 );
	}
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	$base    = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	$failed  = __( 'SearchUs could not be reached. Try again in a few minutes.', 'searchus' );
	if ( $site_id === '' || $base === '' ) {
		wp_send_json_error( [ 'message' => $failed ] );
	}
	$url     = $base . '/v1/attribution/recheck';
	$body    = '{}';
	$headers = [
		'Content-Type' => 'application/json',
		'X-Site-ID'    => $site_id,
	];
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'POST', $url, $body );
	}
	$response = wp_remote_post( $url, [ 'timeout' => 10, 'headers' => $headers, 'body' => $body ] );
	if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
		wp_send_json_error( [ 'message' => $failed ] );
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( is_array( $decoded ) && ! empty( $decoded['started'] ) ) {
		wp_send_json_success( [ 'message' => __( 'Checking now. Refresh this page in about a minute to see the result.', 'searchus' ) ] );
	}
	wp_send_json_success( [ 'message' => __( "You've checked again 5 times today. The next automatic check will run within a few hours.", 'searchus' ) ] );
} );

/**
 * Notices: SearchUs settings, the Dashboard and the Plugins screen, for admins.
 */
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'get_current_screen' ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( (string) $screen->id, [ 'dashboard', 'plugins', 'toplevel_page_searchus' ], true ) ) {
		return;
	}
	$fallback = fw_si_search_fallback_active() ? (string) ( fw_si_search_fallback()['code'] ?? '' ) : '';
	if ( $fallback === FW_SI_REFUSAL_UPDATE ) {
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Update SearchUs to keep search working', 'searchus' ) . '</strong></p><p>'
			. esc_html__( 'This version of SearchUs is no longer supported by the SearchUs service. Visitors get WordPress\'s built-in search until you update.', 'searchus' )
			. '</p><p><a class="button button-primary" href="' . esc_url( self_admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Update now', 'searchus' ) . '</a></p></div>';
		return;
	}
	$check  = get_option( FW_SI_OPTION_ATTRIBUTION_CHECK, [] );
	$check  = is_array( $check ) ? $check : [];
	$status = (string) ( $check['status'] ?? 'ok' );
	if ( $fallback === FW_SI_REFUSAL_SUSPENDED ) {
		$status = 'suspended';
	}
	if ( $status !== 'warned' && $status !== 'suspended' ) {
		if ( get_transient( 'fw_si_attribution_all_clear' ) ) {
			delete_transient( 'fw_si_attribution_all_clear' );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'All clear: the SearchUs attribution was found. Thanks!', 'searchus' ) . '</p></div>';
		}
		if ( (string) $screen->id === 'toplevel_page_searchus' ) {
			fw_si_attribution_follow_notice( (string) ( $check['notice'] ?? '' ) );
		}
		return;
	}
	$reason = fw_si_attribution_check_reason_text( (string) ( $check['reason'] ?? '' ) );
	echo '<div class="notice notice-error fw-si-attribution-notice">';
	if ( $status === 'suspended' ) {
		echo '<p><strong>' . esc_html__( 'SearchUs search is suspended on this site', 'searchus' ) . '</strong></p><p>'
			. esc_html__( 'The SearchUs attribution is still missing, so visitors are getting WordPress\'s built-in search instead of SearchUs.', 'searchus' );
		if ( $reason !== '' ) {
			/* translators: %s: what the attribution check found, e.g. "The attribution was on the page but hidden." */
			echo ' ' . esc_html( sprintf( __( 'What we found: %s', 'searchus' ), $reason ) );
		}
		echo '</p><p>' . esc_html__( 'Search comes back as soon as a check passes.', 'searchus' ) . '</p>';
	} else {
		echo '<p><strong>' . esc_html__( 'SearchUs attribution is missing on your search results', 'searchus' ) . '</strong></p><p>'
			. esc_html__( 'Our checks couldn\'t find the "Site Search by SearchUs.io" attribution that the Free plan requires.', 'searchus' );
		if ( $reason !== '' ) {
			/* translators: %s: what the attribution check found, e.g. "The attribution was on the page but hidden." */
			echo ' ' . esc_html( sprintf( __( 'What we found: %s', 'searchus' ), $reason ) );
		}
		echo '</p>';
		$deadline = fw_si_attribution_check_deadline_text( (string) ( $check['deadline'] ?? '' ) );
		if ( $deadline !== '' ) {
			echo '<p>' . wp_kses(
				/* translators: %s: deadline, e.g. "October 30, 2026 at 3:00 PM UTC". */
				sprintf( __( 'SearchUs search on this site will be suspended on %s unless it\'s restored.', 'searchus' ), '<strong>' . esc_html( $deadline ) . '</strong>' ),
				[ 'strong' => [] ]
			) . '</p>';
		}
	}
	echo '<p><strong>' . esc_html__( 'How to fix it:', 'searchus' ) . '</strong></p><ol>'
		. '<li>' . esc_html__( 'Reinstall a clean copy of SearchUs from WordPress.org: deactivate, delete, then install and activate.', 'searchus' ) . '</li>'
		. '<li>' . esc_html__( 'Remove any custom code that hides or removes the attribution (theme functions.php, must-use plugins, custom CSS or scripts, CDN rules).', 'searchus' ) . '</li>'
		. '<li>' . esc_html__( 'Click Check again.', 'searchus' ) . '</li></ol>';
	echo '<p><button type="button" class="button button-primary fw-si-attribution-recheck" data-nonce="' . esc_attr( wp_create_nonce( 'fw_si_attribution_recheck' ) ) . '">'
		. esc_html__( 'Check again', 'searchus' ) . '</button> <a class="button" href="https://searchus.io/account?tab=billing" target="_blank" rel="noopener">'
		. esc_html__( 'Upgrade to remove attribution', 'searchus' ) . '</a> <span class="fw-si-attribution-recheck-msg" role="status"></span></p></div>';
	?>
	<script>
	(function () {
		var btn = document.querySelector('.fw-si-attribution-recheck');
		if (!btn || !window.ajaxurl) { return; }
		var msg = btn.parentNode.querySelector('.fw-si-attribution-recheck-msg');
		btn.addEventListener('click', function () {
			btn.disabled = true;
			var xhr = new XMLHttpRequest();
			xhr.open('POST', window.ajaxurl);
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
			xhr.onload = function () {
				var out = null;
				try { out = JSON.parse(xhr.responseText); } catch (e) {}
				msg.textContent = out && out.data && out.data.message ? out.data.message : '';
				btn.disabled = false;
			};
			xhr.onerror = function () { btn.disabled = false; };
			xhr.send('action=fw_si_attribution_recheck&_ajax_nonce=' + encodeURIComponent(btn.getAttribute('data-nonce')));
		});
	})();
	</script>
	<?php
} );
