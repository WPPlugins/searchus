<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Sanitized reads of $_GET / $_POST for Plugin Check (nonce context documented per helper).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the current request is saving fw_si_settings via options.php (verified nonce).
 *
 * @return bool
 */
function fw_si_settings_options_form_nonce_verified(): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- options.php verifies this nonce before register_setting sanitize_callbacks run.
	if ( ! isset( $_POST['_wpnonce'] ) ) {
		return false;
	}
	$verified = (bool) wp_verify_nonce(
		sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ),
		'fw_si_settings-options'
	);
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	return $verified;
}

/**
 * Raw POST string during a settings form save (caller must gate on fw_si_settings_options_form_nonce_verified() when mutating).
 *
 * @param string $key     POST key.
 * @param string $default Fallback when absent.
 * @return string
 */
function fw_si_settings_post_string( string $key, string $default = '' ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- options.php verifies fw_si_settings-options nonce before sanitize_callbacks; callers sanitize by field type.
	if ( ! isset( $_POST[ $key ] ) ) {
		return $default;
	}
	$raw = wp_unslash( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	return is_scalar( $raw ) ? (string) $raw : $default;
}

/**
 * POST scalar string when the key may repeat in POST (e.g. hidden + checkbox share a name).
 *
 * @param string $key     POST key.
 * @param string $default Fallback when absent.
 * @return string
 */
function fw_si_settings_post_scalar_string( string $key, string $default = '' ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- options.php verifies nonce before sanitize_callbacks; scalar coercion only.
	if ( ! isset( $_POST[ $key ] ) ) {
		return $default;
	}
	$val = wp_unslash( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( is_array( $val ) ) {
		$val = end( $val );
	}
	return is_scalar( $val ) ? (string) $val : $default;
}

/**
 * @param string $key POST key.
 * @return bool
 */
function fw_si_settings_post_has( string $key ): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- options.php verifies nonce before sanitize_callbacks.
	$has = isset( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	return $has;
}

/**
 * Sanitized option_page from a settings form POST.
 *
 * @return string
 */
function fw_si_settings_option_page(): string {
	return sanitize_key( fw_si_settings_post_string( 'option_page', '' ) );
}

/**
 * POST string after wp_ajax_* handler verified its nonce (check_ajax_referer).
 *
 * @param string $key     POST key.
 * @param string $default Fallback when absent.
 * @return string
 */
function fw_si_ajax_post_string( string $key, string $default = '' ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller must call check_ajax_referer() before read; caller sanitizes by field type.
	if ( ! isset( $_POST[ $key ] ) ) {
		return $default;
	}
	$raw = wp_unslash( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	return is_scalar( $raw ) ? (string) $raw : $default;
}

/**
 * @param string $key POST key.
 * @return bool
 */
function fw_si_ajax_post_has( string $key ): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Caller must call check_ajax_referer() before reading POST.
	$has = isset( $_POST[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	return $has;
}

/**
 * Public GET query arg (read-only SERP / search URLs — not a mutating admin request).
 *
 * @param string $key     GET key.
 * @param string $default Fallback when absent.
 * @return string
 */
function fw_si_public_query_string( string $key, string $default = '' ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public read-only query args; callers use sanitize_* on return value.
	if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
		return $default;
	}
	$raw = wp_unslash( $_GET[ $key ] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	return is_scalar( $raw ) ? (string) $raw : $default;
}

/** Longest typed search sent to the service (results page, live preview, word suggestions). */
if ( ! defined( 'FW_SI_MAX_SEARCH_CHARS' ) ) {
	define( 'FW_SI_MAX_SEARCH_CHARS', 100 );
}

/**
 * Typed search cut to FW_SI_MAX_SEARCH_CHARS characters.
 *
 * @param string $q Search text.
 * @return string
 */
function fw_si_cap_search_query( string $q ): string {
	return function_exists( 'mb_substr' ) ? mb_substr( $q, 0, FW_SI_MAX_SEARCH_CHARS ) : substr( $q, 0, FW_SI_MAX_SEARCH_CHARS );
}

/**
 * Hidden inputs for the query arguments already in a GET form's action URL. Browsers drop the action's
 * query string when a GET form is submitted, so arguments such as ?lang=fr would otherwise be lost.
 *
 * @param string   $action Form action URL (unescaped).
 * @param string[] $skip   Field names the form already outputs.
 */
function fw_si_echo_action_query_hidden_inputs( string $action, array $skip = array() ): void {
	$query = (string) wp_parse_url( $action, PHP_URL_QUERY );
	if ( $query === '' ) {
		return;
	}
	parse_str( $query, $args );
	foreach ( $args as $name => $value ) {
		if ( ! is_scalar( $value ) || in_array( (string) $name, $skip, true ) ) {
			continue;
		}
		echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
	}
}

/**
 * Admin screen slug from ?page= (routing only; capability checked by caller).
 *
 * @return string
 */
function fw_si_admin_get_page_slug(): string {
	$page = fw_si_public_query_string( 'page', '' );
	if ( $page === '' ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Routing only; handlers verify nonces before mutations.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via sanitize_key() below.
		if ( isset( $_POST['page'] ) && is_scalar( $_POST['page'] ) ) {
			$page = (string) wp_unslash( $_POST['page'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	return sanitize_key( $page );
}
