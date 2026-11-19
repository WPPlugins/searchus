<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Single bootstrap for WordPress core getID3 (frontend-safe video probe).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load WordPress bundled getID3 library once per request.
 *
 * @return bool True when getID3 class is available.
 */
function fw_si_load_getid3_library(): bool {
	static $loaded = null;
	if ( $loaded !== null ) {
		return $loaded;
	}
	if ( ! defined( 'ABSPATH' ) || ! defined( 'WPINC' ) ) {
		$loaded = false;
		return false;
	}
	$gid3_php = path_join( ABSPATH, WPINC . '/ID3/getid3.php' );
	if ( ! is_readable( $gid3_php ) ) {
		$loaded = false;
		return false;
	}
	if ( ! defined( 'GETID3_TEMP_DIR' ) && function_exists( 'get_temp_dir' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- getID3 library requires this constant name.
		define( 'GETID3_TEMP_DIR', get_temp_dir() );
	}
	if ( ! class_exists( 'getID3', false ) ) {
		require_once $gid3_php; // required-files: dynamic -- WordPress core's getID3, not a plugin file.
	}
	$loaded = class_exists( 'getID3', false );
	return $loaded;
}

/**
 * New getID3 analyzer with SearchUs defaults, or null when unavailable.
 *
 * @return object|null getID3 instance.
 */
function fw_si_get_getid3_analyzer() {
	if ( ! fw_si_load_getid3_library() ) {
		return null;
	}
	$id3 = new getID3();
	$id3->options_audiovideo_quicktime_ReturnAtomData = true;
	return $id3;
}
