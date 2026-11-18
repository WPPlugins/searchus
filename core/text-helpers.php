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
 * Map typographic punctuation to ASCII for matching (index tokens, aliases, queries).
 * Display titles stay as stored; call this only on compare / tokenize paths.
 *
 * Curly quotes → ' / ", inch/foot primes → " / ', en/em dashes → -, odd spaces → space.
 *
 * @param string $text Raw or decoded text.
 * @return string Same letters with punctuation folded.
 */
function fw_si_fold_typography( string $text ): string {
	if ( $text === '' ) {
		return '';
	}
	$map = [
		"\u{2018}" => "'",
		"\u{2019}" => "'",
		"\u{201A}" => "'",
		"\u{201B}" => "'",
		"\u{2032}" => "'",
		"\u{00B4}" => "'",
		'`'        => "'",
		"\u{201C}" => '"',
		"\u{201D}" => '"',
		"\u{201E}" => '"',
		"\u{201F}" => '"',
		"\u{2033}" => '"',
		"\u{00AB}" => '"',
		"\u{00BB}" => '"',
		"\u{2010}" => '-',
		"\u{2011}" => '-',
		"\u{2012}" => '-',
		"\u{2013}" => '-',
		"\u{2014}" => '-',
		"\u{2212}" => '-',
		"\u{00A0}" => ' ',
		"\u{202F}" => ' ',
		"\u{2007}" => ' ',
		"\u{2009}" => ' ',
		"\u{2026}" => '...',
	];
	return strtr( $text, $map );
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
