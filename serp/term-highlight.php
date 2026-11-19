<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Highlight search terms on SERP / Predictive / Search Embeds, and optionally on the opened page.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Default highlight color (yellow). */
define( 'FW_SI_TERM_HIGHLIGHT_DEFAULT_COLOR', '#FFE58A' );

/**
 * @return array{results_enabled:int,page_enabled:int,match_query:int,match_synonyms:int,color:string}
 */
function fw_si_term_highlight_defaults(): array {
	return [
		'results_enabled' => 0,
		'page_enabled'    => 0,
		'match_query'     => 1,
		'match_synonyms'  => 0,
		'color'           => FW_SI_TERM_HIGHLIGHT_DEFAULT_COLOR,
	];
}

/**
 * @return array{results_enabled:int,page_enabled:int,match_query:int,match_synonyms:int,color:string}
 */
function fw_si_term_highlight_settings(): array {
	$raw = get_option( 'fw_si_term_highlight', [] );
	return fw_si_sanitize_term_highlight( is_array( $raw ) ? $raw : [] );
}

/**
 * @param mixed $raw Raw option.
 * @return array{results_enabled:int,page_enabled:int,match_query:int,match_synonyms:int,color:string}
 */
function fw_si_sanitize_term_highlight( $raw ): array {
	$out = fw_si_term_highlight_defaults();
	if ( ! is_array( $raw ) ) {
		return $out;
	}
	$out['results_enabled'] = empty( $raw['results_enabled'] ) ? 0 : 1;
	$out['page_enabled']    = empty( $raw['page_enabled'] ) ? 0 : 1;
	// Absent keys (older saves): keep defaults (query on, synonyms off).
	if ( array_key_exists( 'match_query', $raw ) ) {
		$out['match_query'] = empty( $raw['match_query'] ) ? 0 : 1;
	}
	if ( array_key_exists( 'match_synonyms', $raw ) ) {
		$out['match_synonyms'] = empty( $raw['match_synonyms'] ) ? 0 : 1;
	}
	if ( empty( $out['results_enabled'] ) ) {
		$out['page_enabled'] = 0;
	}
	// Need at least one match source while highlighting is on.
	if ( ! empty( $out['results_enabled'] ) && empty( $out['match_query'] ) && empty( $out['match_synonyms'] ) ) {
		$out['match_query'] = 1;
	}
	$color = isset( $raw['color'] ) ? (string) $raw['color'] : '';
	if ( function_exists( 'fw_si_sanitize_serp_theme_hex' ) ) {
		$hex = fw_si_sanitize_serp_theme_hex( $color );
		$out['color'] = $hex !== '' ? strtoupper( $hex ) : FW_SI_TERM_HIGHLIGHT_DEFAULT_COLOR;
	} elseif ( preg_match( '/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/', trim( $color ) ) ) {
		$out['color'] = strtoupper( trim( $color ) );
	}
	return $out;
}

/**
 * Settings API callback — preserve value when the locked form omits the field.
 *
 * @param mixed $v Raw POST.
 * @return array{results_enabled:int,page_enabled:int,match_query:int,match_synonyms:int,color:string}
 */
function fw_si_sanitize_term_highlight_option( $v ) {
	$key = 'fw_si_term_highlight';
	if ( function_exists( 'fw_si_settings_option_page' ) && function_exists( 'fw_si_settings_post_has' )
		&& fw_si_settings_option_page() === 'fw_si_settings' && ! fw_si_settings_post_has( $key ) ) {
		$existing = get_option( $key, [] );
		return fw_si_sanitize_term_highlight( is_array( $existing ) ? $existing : [] );
	}
	return fw_si_sanitize_term_highlight( $v );
}

/**
 * Surface + stem + simple English plural guesses for one word.
 *
 * @param string $word Word.
 * @return list<string>
 */
function fw_si_term_highlight_word_forms( string $word ): array {
	$word = strtolower( trim( $word ) );
	if ( $word === '' ) {
		return [];
	}
	$forms = [ $word ];
	if ( function_exists( 'fw_si_normalize_plural' ) && function_exists( 'fw_si_is_ascii' ) && fw_si_is_ascii( $word ) ) {
		$stem = fw_si_normalize_plural( $word );
		if ( $stem !== '' && $stem !== $word ) {
			$forms[] = $stem;
		}
		$base = $stem !== '' ? $stem : $word;
		if ( strlen( $base ) >= 3 ) {
			if ( str_ends_with( $base, 'y' ) && strlen( $base ) > 3 && ! preg_match( '/[aeiou]y$/', $base ) ) {
				$forms[] = substr( $base, 0, -1 ) . 'ies';
			} elseif ( preg_match( '/(s|x|z|ch|sh)$/', $base ) ) {
				$forms[] = $base . 'es';
			} else {
				$forms[] = $base . 's';
			}
		}
	}
	return array_values( array_unique( $forms ) );
}

/**
 * Build highlight tokens for an applied search string (spelling already applied).
 *
 * @param string $applied_query Query visitors' results are for.
 * @return list<string> Longer tokens first.
 */
function fw_si_term_highlight_tokens_for_query( string $applied_query ): array {
	$applied_query = trim( $applied_query );
	if ( $applied_query === '' ) {
		return [];
	}

	$settings       = fw_si_term_highlight_settings();
	$match_query    = ! empty( $settings['match_query'] );
	$match_synonyms = ! empty( $settings['match_synonyms'] );
	if ( ! $match_query && ! $match_synonyms ) {
		$match_query = true;
	}

	$stop = [];
	if ( function_exists( 'fw_si_live_stop_words' ) ) {
		foreach ( fw_si_live_stop_words() as $sw ) {
			$stop[ strtolower( (string) $sw ) ] = true;
		}
	}

	$surface = preg_split( '/\s+/u', mb_strtolower( $applied_query, 'UTF-8' ) ) ?: [];
	$tokens  = [];
	$add     = static function ( string $t, bool $allow_short = false ) use ( &$tokens ): void {
		$t = trim( $t );
		if ( $t === '' || isset( $tokens[ $t ] ) ) {
			return;
		}
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $t, 'UTF-8' ) : strlen( $t );
		// Query surface may be short (IT); synonym expansions need length 4+ to avoid painting "web"/"dev" everywhere.
		if ( $len < 2 || ( ! $allow_short && $len < 4 ) ) {
			return;
		}
		$tokens[ $t ] = true;
	};

	$expansion = ( $match_synonyms && function_exists( 'fw_si_build_synonym_expansion_map' ) )
		? fw_si_build_synonym_expansion_map()
		: [];

	foreach ( $surface as $w ) {
		$w = preg_replace( '/[^\p{L}\p{N}]+/u', '', (string) $w );
		$w = is_string( $w ) ? $w : '';
		if ( $w === '' || isset( $stop[ $w ] ) ) {
			continue;
		}
		foreach ( fw_si_term_highlight_word_forms( $w ) as $form ) {
			if ( $match_query ) {
				$add( $form, true );
			}
			if ( $match_synonyms && isset( $expansion[ $form ] ) && is_array( $expansion[ $form ] ) ) {
				foreach ( $expansion[ $form ] as $ex ) {
					$ex = strtolower( trim( (string) $ex ) );
					if ( $ex === '' ) {
						continue;
					}
					// Multi-word synonym phrases stay as phrases; single words get plural forms.
					if ( str_contains( $ex, ' ' ) ) {
						$add( preg_replace( '/\s+/', ' ', $ex ), false );
					} else {
						foreach ( fw_si_term_highlight_word_forms( $ex ) as $ex_form ) {
							$add( $ex_form, false );
						}
					}
				}
			}
		}
	}

	$list = array_keys( $tokens );
	usort(
		$list,
		static function ( $a, $b ) {
			return mb_strlen( (string) $b, 'UTF-8' ) <=> mb_strlen( (string) $a, 'UTF-8' );
		}
	);
	return $list;
}

/**
 * Compact synonym expansion for the JS token builder (token => related tokens).
 *
 * @return array<string, list<string>>
 */
function fw_si_term_highlight_expansion_for_js(): array {
	$map = function_exists( 'fw_si_build_synonym_expansion_map' ) ? fw_si_build_synonym_expansion_map() : [];
	if ( $map === [] ) {
		return [];
	}
	$out = [];
	foreach ( $map as $token => $group ) {
		$token = strtolower( (string) $token );
		if ( $token === '' || ! is_array( $group ) ) {
			continue;
		}
		$clean = [];
		foreach ( $group as $g ) {
			$g = strtolower( trim( (string) $g ) );
			if ( $g !== '' && $g !== $token && ! in_array( $g, $clean, true ) ) {
				$clean[] = $g;
			}
		}
		if ( $clean !== [] ) {
			$out[ $token ] = $clean;
		}
	}
	return $out;
}

/**
 * Frontend config object for wp_localize_script.
 *
 * @param string $applied_query Optional applied query for this page (SERP).
 * @return array<string,mixed>|null Null when results highlighting is off.
 */
function fw_si_term_highlight_js_config( string $applied_query = '' ): ?array {
	$settings = fw_si_term_highlight_settings();
	if ( empty( $settings['results_enabled'] ) ) {
		return null;
	}
	$is_404 = ! empty( $GLOBALS['fw_si_serving_404_recovery'] );
	$match_synonyms = ! empty( $settings['match_synonyms'] ) ? 1 : 0;
	return [
		'resultsEnabled' => 1,
		'pageEnabled'    => ( ! $is_404 && ! empty( $settings['page_enabled'] ) ) ? 1 : 0,
		'matchQuery'     => ! empty( $settings['match_query'] ) ? 1 : 0,
		'matchSynonyms'  => $match_synonyms,
		'color'          => (string) $settings['color'],
		'tokens'         => $applied_query !== '' ? fw_si_term_highlight_tokens_for_query( $applied_query ) : [],
		'stopWords'      => function_exists( 'fw_si_live_stop_words' ) ? array_values( fw_si_live_stop_words() ) : [],
		'expansion'      => $match_synonyms ? fw_si_term_highlight_expansion_for_js() : [],
		'storageKey'     => 'fw_si_term_hl',
		'onSerp'         => ( function_exists( 'fw_si_should_enqueue_serp_frontend_assets' ) && fw_si_should_enqueue_serp_frontend_assets() ) ? 1 : 0,
		'on404'          => $is_404 ? 1 : 0,
	];
}

/**
 * Enqueue highlight assets when needed.
 */
function fw_si_term_highlight_enqueue(): void {
	$settings = fw_si_term_highlight_settings();
	if ( empty( $settings['results_enabled'] ) ) {
		return;
	}
	// Highlight only when the SearchUs SERP template is active (not theme template / WP default).
	if ( ! function_exists( 'fw_si_use_funnelwon_serp_template' ) || ! fw_si_use_funnelwon_serp_template() ) {
		return;
	}

	$on_serp = function_exists( 'fw_si_should_enqueue_serp_frontend_assets' ) && fw_si_should_enqueue_serp_frontend_assets();
	$is_404  = ! empty( $GLOBALS['fw_si_serving_404_recovery'] );
	// Smart 404: do not highlight. Still allow opened-page script on normal content when page_enabled.
	if ( $is_404 ) {
		return;
	}

	$need_page = ! empty( $settings['page_enabled'] );
	$need_live = function_exists( 'fw_si_live_search_settings' ) && ! empty( fw_si_live_search_settings()['enabled'] );
	if ( ! $on_serp && ! $need_page && ! $need_live ) {
		return;
	}

	$dir = FW_SI_PLUGIN_DIR;
	$url = plugin_dir_url( FW_SI_PLUGIN_DIR . '/serp/term-highlight.php' );
	$css = $dir . '/serp/css/fw-si-term-highlight.css';
	$js  = $dir . '/serp/js/fw-si-term-highlight.js';
	if ( ! file_exists( $js ) ) {
		return;
	}

	if ( file_exists( $css ) ) {
		wp_enqueue_style(
			'fw-si-term-highlight',
			$url . 'css/fw-si-term-highlight.css',
			[],
			(string) filemtime( $css )
		);
		$color = fw_si_sanitize_term_highlight( $settings )['color'];
		wp_add_inline_style(
			'fw-si-term-highlight',
			'mark.fw-si-term-hl{background-color:' . esc_attr( $color ) . ';color:inherit;padding:0;border-radius:2px;}'
		);
	}

	$deps = [];
	if ( wp_script_is( 'fw-si-live-search', 'enqueued' ) || wp_script_is( 'fw-si-live-search', 'registered' ) ) {
		$deps[] = 'fw-si-live-search';
	}

	wp_enqueue_script(
		'fw-si-term-highlight',
		$url . 'js/fw-si-term-highlight.js',
		$deps,
		(string) filemtime( $js ),
		true
	);

	$applied = '';
	if ( $on_serp ) {
		$applied = (string) get_search_query( false );
		// Prefer spelling-corrected query when the SERP block already resolved it.
		if ( ! empty( $GLOBALS['fw_si_term_highlight_applied_query'] ) && is_string( $GLOBALS['fw_si_term_highlight_applied_query'] ) ) {
			$applied = (string) $GLOBALS['fw_si_term_highlight_applied_query'];
		}
	}
	$cfg = fw_si_term_highlight_js_config( $applied );
	if ( $cfg !== null ) {
		wp_localize_script( 'fw-si-term-highlight', 'fwSiTermHighlight', $cfg );
	}
}
add_action( 'wp_enqueue_scripts', 'fw_si_term_highlight_enqueue', 60 );

/**
 * Remember applied SERP query for localize (set from the content block).
 *
 * @param string $query Applied query.
 */
function fw_si_term_highlight_set_applied_query( string $query ): void {
	$GLOBALS['fw_si_term_highlight_applied_query'] = $query;
}

/**
 * After the SERP resolves spelling, push applied tokens into the localized config.
 */
function fw_si_term_highlight_print_applied_query(): void {
	if ( ! wp_script_is( 'fw-si-term-highlight', 'enqueued' ) && ! wp_script_is( 'fw-si-term-highlight', 'done' ) ) {
		return;
	}
	$query = isset( $GLOBALS['fw_si_term_highlight_applied_query'] ) ? (string) $GLOBALS['fw_si_term_highlight_applied_query'] : '';
	if ( $query === '' ) {
		return;
	}
	$payload = [
		'appliedQuery' => $query,
		'tokens'       => fw_si_term_highlight_tokens_for_query( $query ),
	];
	$json = wp_json_encode( $payload );
	if ( ! is_string( $json ) ) {
		return;
	}
	wp_add_inline_script(
		'fw-si-term-highlight',
		'if(window.fwSiTermHighlight){Object.assign(window.fwSiTermHighlight,' . $json . ');}'
		. 'if(window.fwSiTermHighlightApi&&window.fwSiTermHighlight.appliedQuery){window.fwSiTermHighlightApi.refreshFromQuery(window.fwSiTermHighlight.appliedQuery);}',
		'after'
	);
}
add_action( 'wp_footer', 'fw_si_term_highlight_print_applied_query', 5 );
