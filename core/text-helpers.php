<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Single decode helper for all extracted text (titles, meta, H1, body, excerpts).
 * Use before storage and before SERP display so entities (e.g. &#8217;, &amp;, &copy;) render as characters.
 *
 * @param string $text Raw text that may contain HTML entities.
 * @return string Decoded UTF-8 text.
 */
function fw_si_decode_extracted_text( string $text ): string {
  if ( $text === '' ) {
    return '';
  }
  return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * True when URL host looks like local dev (DevKinsta, .test, localhost).
 *
 * @param string $url Full URL or site home URL.
 */
function fw_si_is_local_development_url( string $url ): bool {
  $host = wp_parse_url( $url, PHP_URL_HOST );
  if ( ! is_string( $host ) || $host === '' ) {
    return false;
  }
  $host = strtolower( $host );
  return $host === 'localhost' || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.test' );
}
