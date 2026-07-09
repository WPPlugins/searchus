<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Spell suggestion for "Did you mean X?" when search returns no results.
 * Index is on API; returns null until API provides spell suggestion.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Suggest a corrected search query when the original returns no results.
 * Index is on API; no token_map in plugin. Returns null until API provides spell suggestion.
 *
 * @param string $query Original search query.
 * @return string|null Suggested query, or null if no good suggestion.
 */
function fw_si_suggest_spelling_correction( string $query ): ?string {
	$query = trim( $query );
	if ( $query === '' ) {
		return null;
	}
	// No stored index; spell suggestion would need API support.
	return null;
}
