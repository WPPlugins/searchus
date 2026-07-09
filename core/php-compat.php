<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * PHP 7.4 compatibility: polyfill str_contains, str_starts_with, str_ends_with (PHP 8.0+).
 * Loaded early so the rest of the plugin can use them on PHP 7.4.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'str_contains' ) ) {
	/**
	 * Polyfill for str_contains (PHP 8.0+).
	 *
	 * @param string $haystack
	 * @param string $needle
	 * @return bool
	 */
	function str_contains( $haystack, $needle ) {
		return $needle === '' || strpos( $haystack, $needle ) !== false;
	}
}

if ( ! function_exists( 'str_starts_with' ) ) {
	/**
	 * Polyfill for str_starts_with (PHP 8.0+).
	 *
	 * @param string $haystack
	 * @param string $needle
	 * @return bool
	 */
	function str_starts_with( $haystack, $needle ) {
		return $needle === '' || strpos( $haystack, $needle ) === 0;
	}
}

if ( ! function_exists( 'str_ends_with' ) ) {
	/**
	 * Polyfill for str_ends_with (PHP 8.0+).
	 *
	 * @param string $haystack
	 * @param string $needle
	 * @return bool
	 */
	function str_ends_with( $haystack, $needle ) {
		return $needle === '' || ( strlen( $haystack ) >= strlen( $needle ) && substr( $haystack, -strlen( $needle ) ) === $needle );
	}
}
