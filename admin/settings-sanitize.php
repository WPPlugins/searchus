<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Named sanitize callbacks for register_setting() (WordPress.org Plugin Check).
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitize a checkbox / boolean settings value to bool.
 *
 * @param mixed $value Raw value from options.php.
 * @return bool
 */
function fw_si_sanitize_settings_checkbox_bool( $value ) {
	if ( is_array( $value ) ) {
		$value = end( $value );
	}
	if ( is_scalar( $value ) ) {
		$value = sanitize_text_field( (string) $value );
		return $value === '1' || $value === 'true' || $value === 'on';
	}
	return ! empty( $value );
}

/**
 * Checkbox bool sanitizer that preserves the stored option when the key is absent from POST
 * (disabled inputs, other-tab saves, settings lock).
 *
 * @param mixed  $value        Raw value from options.php.
 * @param string $option_name  Option key in $_POST and wp_options.
 * @param bool   $default      Default when option has never been saved.
 * @return bool
 */
function fw_si_sanitize_settings_checkbox_bool_preserve_post( $value, $option_name, $default ) {
	if ( fw_si_settings_option_page() === 'fw_si_settings' && ! fw_si_settings_post_has( $option_name ) ) {
		return (bool) get_option( $option_name, $default );
	}
	return fw_si_sanitize_settings_checkbox_bool( $value );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return bool
 */
function fw_si_sanitize_enable_media_option( $value ) {
	return fw_si_sanitize_settings_checkbox_bool_preserve_post( $value, 'fw_si_enable_media', true );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return bool
 */
function fw_si_sanitize_smart_404_enabled_option( $value ) {
	return fw_si_sanitize_settings_checkbox_bool_preserve_post( $value, 'fw_si_smart_404_enabled', true );
}

/**
 * Smart404 analytics toggle (preserve when omitted from POST; hidden 0 + checkbox 1 in form).
 *
 * @param mixed $value Raw value from options.php.
 * @return bool
 */
function fw_si_sanitize_smart404_analytics_enabled_option( $value ) {
	if ( fw_si_settings_option_page() === 'fw_si_settings' ) {
		if ( ! fw_si_settings_post_has( 'fw_si_smart404_analytics_enabled' ) ) {
			return (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
		}
		return fw_si_sanitize_settings_checkbox_bool( fw_si_settings_post_string( 'fw_si_smart404_analytics_enabled', '0' ) );
	}
	return (bool) $value;
}

/**
 * @param mixed $value        Raw value from options.php.
 * @param string $option_name Stored option name.
 * @param float  $default     Fallback when value is empty or non-numeric.
 * @return float
 */
function fw_si_sanitize_rank_weight_option_value( $value, $option_name, $default ) {
	if ( $value === null || $value === '' || ! is_numeric( $value ) ) {
		return (float) get_option( $option_name, $default );
	}
	return (float) $value;
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_title_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_title', $def['title_weight'] );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_body_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_body', $def['body_weight'] );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_media_option( $value ) {
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_media', 1 );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_h1_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_h1', $def['h1_weight'] );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_h2_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_h2', $def['h2_weight'] );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_h3plus_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_h3plus', $def['h3plus_weight'] );
}

/**
 * @param mixed $value Raw value from options.php.
 * @return float
 */
function fw_si_sanitize_rank_emphasis_option( $value ) {
	$def = fw_si_config_defaults();
	return fw_si_sanitize_rank_weight_option_value( $value, 'fw_si_rank_emphasis', $def['emphasis_weight'] );
}
