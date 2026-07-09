<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Safe filesystem path helpers (uploads-only local reads).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize a filesystem path when wp_normalize_path is available.
 *
 * @param string $path Raw path.
 * @return string
 */
function fw_si_path_normalize( string $path ): string {
	if ( $path === '' ) {
		return '';
	}
	return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : $path;
}

/**
 * True when $file resolves under $base_dir (both realpath-normalized).
 *
 * @param string $file      Candidate file path.
 * @param string $base_dir  Allowed directory root.
 * @return bool
 */
function fw_si_path_is_under_directory( string $file, string $base_dir ): bool {
	if ( $file === '' || $base_dir === '' ) {
		return false;
	}
	$file_real = realpath( $file );
	$base_real = realpath( $base_dir );
	if ( $file_real === false || $base_real === false ) {
		return false;
	}
	$file_real = fw_si_path_normalize( $file_real );
	$base_real = fw_si_path_normalize( untrailingslashit( $base_real ) );
	return str_starts_with( $file_real, $base_real . '/' ) || $file_real === $base_real;
}

/**
 * Map an uploads URL to a local path under wp_upload_dir()['basedir'].
 *
 * @param string $url Full URL.
 * @return string Absolute path or ''.
 */
function fw_si_uploads_fs_path_from_url( string $url ): string {
	$url = trim( $url );
	if ( $url === '' ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
		return '';
	}
	$url_path = (string) $parts['path'];
	$uploads  = wp_upload_dir();
	if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
		return '';
	}
	$bu = wp_parse_url( $uploads['baseurl'] );
	if ( ! is_array( $bu ) || empty( $bu['path'] ) ) {
		return '';
	}
	$base_path = untrailingslashit( (string) $bu['path'] );
	if ( $base_path === '' || strpos( $url_path, $base_path ) !== 0 ) {
		return '';
	}
	$rel = ltrim( substr( $url_path, strlen( $base_path ) ), '/' );
	if ( $rel === '' ) {
		return '';
	}
	$cand = path_join( $uploads['basedir'], $rel );
	$cand = fw_si_path_normalize( $cand );
	if ( $cand !== '' && is_file( $cand ) && fw_si_path_is_under_directory( $cand, $uploads['basedir'] ) ) {
		return $cand;
	}
	return '';
}

/**
 * Resolve uploads file from URL path using WP_CONTENT_DIR (host/path mismatch fallback).
 *
 * @param string $url Full URL.
 * @return string Absolute path or ''.
 */
function fw_si_uploads_path_via_wp_content_dir( string $url ): string {
	$url = trim( $url );
	if ( $url === '' || ! defined( 'WP_CONTENT_DIR' ) ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
		return '';
	}
	$url_path = (string) $parts['path'];
	$needle   = '/wp-content/uploads/';
	$pos      = strpos( $url_path, $needle );
	if ( $pos === false ) {
		return '';
	}
	$after = substr( $url_path, $pos + strlen( $needle ) );
	$after = ltrim( $after, '/' );
	if ( $after === '' ) {
		return '';
	}
	$base_uploads = path_join( WP_CONTENT_DIR, 'uploads' );
	$cand         = path_join( $base_uploads, $after );
	$cand         = fw_si_path_normalize( $cand );
	if ( $cand !== '' && is_file( $cand ) && fw_si_path_is_under_directory( $cand, $base_uploads ) ) {
		return $cand;
	}
	return '';
}

/**
 * Best local uploads path from a URL (no reads outside uploads).
 *
 * @param string $url Full URL.
 * @return string Absolute path or ''.
 */
function fw_si_uploads_local_path_from_url( string $url ): string {
	$u = fw_si_uploads_fs_path_from_url( $url );
	if ( $u !== '' ) {
		return $u;
	}
	return fw_si_uploads_path_via_wp_content_dir( $url );
}
