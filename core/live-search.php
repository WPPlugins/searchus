<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Live search (B.20): search-as-you-type overlay on theme search boxes and Search Embeds.
 *
 * - Word suggestions come from the site word list (GET /v1/vocabulary), stored locally and
 *   refreshed after every index push. Suggesting words never counts as a search.
 * - Result previews go through the normal search pipeline (local cache first, then the API).
 *   One typing session counts as one search, shared with the results page it leads to.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FW_SI_OPTION_LIVE_SEARCH' ) ) {
	define( 'FW_SI_OPTION_LIVE_SEARCH', 'fw_si_live_search' );
}
if ( ! defined( 'FW_SI_OPTION_LIVE_VOCAB' ) ) {
	define( 'FW_SI_OPTION_LIVE_VOCAB', 'fw_si_live_vocab' );
}
if ( ! defined( 'FW_SI_OPTION_LIVE_VOCAB_VERSION' ) ) {
	define( 'FW_SI_OPTION_LIVE_VOCAB_VERSION', 'fw_si_live_vocab_version' );
}
/** Limits the stored word list was downloaded with, kept apart so pages can compare it without loading the list. */
if ( ! defined( 'FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG' ) ) {
	define( 'FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG', 'fw_si_live_vocab_scope_sig' );
}
/** Words sent to the visitor's browser; larger lists send the most common words and ask the server for the rest. */
if ( ! defined( 'FW_SI_LIVE_BROWSER_WORD_MAX' ) ) {
	define( 'FW_SI_LIVE_BROWSER_WORD_MAX', 5000 );
}
/**
 * Distinct sets of Search Embed limits that get their own word counts (same cap as the API).
 * Boxes beyond the cap get no word or past-search suggestions (never unlimited ones).
 */
if ( ! defined( 'FW_SI_LIVE_VOCAB_SCOPE_MAX' ) ) {
	define( 'FW_SI_LIVE_VOCAB_SCOPE_MAX', 20 );
}
/** Transient holding the built visitor word list. */
if ( ! defined( 'FW_SI_LIVE_WORDS_CACHE' ) ) {
	define( 'FW_SI_LIVE_WORDS_CACHE', 'fw_si_live_words_out' );
}
/**
 * New counted preview sessions one IP address may start per minute. Typing inside a session is free.
 * Generous on purpose: visitors behind one proxy or office network share an address.
 */
if ( ! defined( 'FW_SI_LIVE_IP_SESSIONS_PER_MIN' ) ) {
	define( 'FW_SI_LIVE_IP_SESSIONS_PER_MIN', 20 );
}
/** Past searches suggested only after this many logged searches. */
if ( ! defined( 'FW_SI_LIVE_PAST_QUERY_MIN' ) ) {
	define( 'FW_SI_LIVE_PAST_QUERY_MIN', 3 );
}

/* =========================================================
   SETTINGS
========================================================= */

/** Longest saved "Header search CSS selector" value. */
if ( ! defined( 'FW_SI_LIVE_HEADER_SELECTOR_MAX' ) ) {
	define( 'FW_SI_LIVE_HEADER_SELECTOR_MAX', 500 );
}

/**
 * Predictive Search levels shared by header search, body search boxes and Search Embeds.
 *
 * @return string[] off = plain box, words = word suggestions only, full = suggestions and result previews.
 */
function fw_si_live_levels(): array {
	return [ 'off', 'words', 'full' ];
}

/**
 * "On the results page" choices: instant = word suggestions, and the results below update in place after typing pauses.
 *
 * @return string[]
 */
function fw_si_live_serp_modes(): array {
	return [ 'instant', 'words', 'full', 'off' ];
}

/**
 * True when this results page was fetched in the background by "Update results as you type"
 * (fw_typed=1), so Analytics can tell it apart from pressing Enter.
 */
function fw_si_live_serp_typed_request(): bool {
	if ( ! function_exists( 'fw_si_public_query_string' ) || fw_si_public_query_string( 'fw_typed', '' ) !== '1' ) {
		return false;
	}
	return fw_si_live_search_enabled() && fw_si_live_search_settings()['serp_mode'] === 'instant';
}

/**
 * @return array{enabled:int,preview_count:int,serp_mode:string,header_level:string,body_level:string,header_selector:string,buy_now_destination:string}
 */
function fw_si_live_search_defaults(): array {
	return [
		'enabled'             => 0,
		'preview_count'       => 5,
		'suggestion_count'    => 4,
		'serp_mode'           => 'instant',
		// Theme search boxes in the header / navigation (and boxes opened by a header search icon).
		'header_level'        => 'full',
		// Theme search boxes anywhere else (content, sidebars, footer). Word suggestions never count as searches.
		'body_level'          => 'words',
		// Extra CSS selectors whose boxes count as header search.
		'header_selector'     => '',
		// Until saved here, live search uses the results-page choice from Ecommerce.
		'buy_now_destination' => function_exists( 'fw_si_wc_get_serp_buy_now_destination' ) ? fw_si_wc_get_serp_buy_now_destination() : 'checkout',
		// On by default: only searches made on several days, clicked, and still finding results are suggested.
		'popular_searches'    => 1,
		'blocked_words'       => '',
		// Words taken back out of the built-in offensive list (e.g. "bitch" for a dog breeder).
		'allowed_words'       => '',
		// On by default; adult-related sites may turn it off.
		'filter_offensive'    => 1,
		// All tab: follow SERP > Layout > All Tab Results unless unticked; then `all` / `all_caps` apply to the dropdown only.
		'all_same'            => 1,
		'all'                 => function_exists( 'fw_si_config_defaults' ) ? fw_si_config_defaults()['serp_all'] : [],
		'all_caps'            => function_exists( 'fw_si_all_tab_caps_clean' ) ? fw_si_all_tab_caps_clean( [] ) : [],
	];
}

/**
 * @return array{enabled:int,preview_count:int,serp_mode:string,header_level:string,body_level:string,header_selector:string}
 */
function fw_si_live_search_settings(): array {
	$saved = get_option( FW_SI_OPTION_LIVE_SEARCH, [] );
	return fw_si_live_search_clean( is_array( $saved ) ? $saved : [] );
}

/**
 * "Header search CSS selector": plain text, one line, comma-separated selectors.
 *
 * @param mixed $value Raw value.
 */
function fw_si_live_clean_header_selector( $value ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = wp_strip_all_tags( $value );
	// Selectors never need braces, semicolons or control characters.
	$value = preg_replace( '/[{};\x00-\x1F\x7F]+/', ' ', $value );
	$value = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
	$value = trim( $value, ', ' );
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $value, 0, FW_SI_LIVE_HEADER_SELECTOR_MAX );
	}
	return substr( $value, 0, FW_SI_LIVE_HEADER_SELECTOR_MAX );
}

/**
 * @param array<string,mixed> $raw Raw settings.
 * @return array{enabled:int,preview_count:int,serp_mode:string,header_level:string,body_level:string,header_selector:string}
 */
function fw_si_live_search_clean( array $raw ): array {
	$out   = fw_si_live_search_defaults();
	$out['enabled'] = ! empty( $raw['enabled'] ) ? 1 : 0;
	// Before header/body levels existed, unticking "Theme search boxes" (attach_theme = 0) kept
	// Predictive Search off every theme box and search icon; keep that until the levels are saved.
	$legacy_theme_off = array_key_exists( 'attach_theme', $raw ) && empty( $raw['attach_theme'] );
	if ( isset( $raw['header_level'] ) && in_array( $raw['header_level'], fw_si_live_levels(), true ) ) {
		$out['header_level'] = $raw['header_level'];
	} elseif ( $legacy_theme_off ) {
		$out['header_level'] = 'off';
	}
	if ( isset( $raw['body_level'] ) && in_array( $raw['body_level'], fw_si_live_levels(), true ) ) {
		$out['body_level'] = $raw['body_level'];
	} elseif ( $legacy_theme_off ) {
		$out['body_level'] = 'off';
	}
	if ( isset( $raw['header_selector'] ) ) {
		$out['header_selector'] = fw_si_live_clean_header_selector( $raw['header_selector'] );
	}
	if ( isset( $raw['buy_now_destination'] ) && in_array( $raw['buy_now_destination'], [ 'checkout', 'cart', 'off' ], true ) ) {
		$out['buy_now_destination'] = $raw['buy_now_destination'];
	}
	if ( array_key_exists( 'popular_searches', $raw ) ) {
		$out['popular_searches'] = ! empty( $raw['popular_searches'] ) ? 1 : 0;
	}
	if ( array_key_exists( 'filter_offensive', $raw ) ) {
		$out['filter_offensive'] = ! empty( $raw['filter_offensive'] ) ? 1 : 0;
	}
	foreach ( [ 'blocked_words', 'allowed_words' ] as $key ) {
		if ( ! isset( $raw[ $key ] ) || ! is_string( $raw[ $key ] ) ) {
			continue;
		}
		$lines = [];
		foreach ( explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $raw[ $key ] ) ) as $line ) {
			$line = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $line ) ) );
			if ( $line !== '' ) {
				$lines[ function_exists( 'mb_strtolower' ) ? mb_strtolower( $line ) : strtolower( $line ) ] = true;
			}
			if ( count( $lines ) >= 500 ) {
				break;
			}
		}
		$out[ $key ] = implode( "\n", array_keys( $lines ) );
	}
	if ( isset( $raw['preview_count'] ) ) {
		$out['preview_count'] = max( 3, min( 8, (int) $raw['preview_count'] ) );
	}
	if ( isset( $raw['suggestion_count'] ) ) {
		$out['suggestion_count'] = max( 1, min( 8, (int) $raw['suggestion_count'] ) );
	}
	if ( isset( $raw['serp_mode'] ) && in_array( $raw['serp_mode'], fw_si_live_serp_modes(), true ) ) {
		$out['serp_mode'] = $raw['serp_mode'];
	}
	if ( array_key_exists( 'all_same', $raw ) ) {
		$out['all_same'] = ! empty( $raw['all_same'] ) ? 1 : 0;
	}
	if ( isset( $raw['all'] ) && is_array( $raw['all'] ) && function_exists( 'fw_si_all_tab_clean' ) ) {
		$out['all'] = fw_si_all_tab_clean( $raw['all'] );
	}
	if ( isset( $raw['all_caps'] ) && is_array( $raw['all_caps'] ) && function_exists( 'fw_si_all_tab_caps_clean' ) ) {
		$out['all_caps'] = fw_si_all_tab_caps_clean( $raw['all_caps'] );
	}
	return $out;
}

/**
 * One-time switch for installs from when Popular searches shipped off: turn it on, with a notice when Predictive Search is on.
 * A saved "off" cannot be told apart from the old default, so every install that saved it off is switched.
 */
function fw_si_live_popular_default_on_migrate(): void {
	if ( get_option( 'fw_si_live_popular_default_on_v1', '' ) === '1' ) {
		return;
	}
	// Settings Lock blocks fw_si_* writes; this plugin upgrade step uses the same pass as activation.
	$was = ! empty( $GLOBALS['fw_si_plugin_activation'] );
	$GLOBALS['fw_si_plugin_activation'] = true;
	$saved = get_option( FW_SI_OPTION_LIVE_SEARCH, null );
	if ( is_array( $saved ) && array_key_exists( 'popular_searches', $saved ) && empty( $saved['popular_searches'] ) ) {
		$saved['popular_searches'] = 1;
		update_option( FW_SI_OPTION_LIVE_SEARCH, $saved );
		if ( ! empty( $saved['enabled'] ) ) {
			update_option( 'fw_si_live_popular_on_notice', '1', false );
		}
	}
	update_option( 'fw_si_live_popular_default_on_v1', '1', true );
	if ( ! $was ) {
		unset( $GLOBALS['fw_si_plugin_activation'] );
	}
}

/**
 * One-time switch to "Update results as you type" on the results page for installs still on the old
 * default (word suggestions only). Previews and Off were deliberate choices and are kept.
 */
function fw_si_live_serp_instant_default_migrate(): void {
	if ( get_option( 'fw_si_live_serp_instant_default_v1', '' ) === '1' ) {
		return;
	}
	// Settings Lock blocks fw_si_* writes; this plugin upgrade step uses the same pass as activation.
	$was = ! empty( $GLOBALS['fw_si_plugin_activation'] );
	$GLOBALS['fw_si_plugin_activation'] = true;
	$saved = get_option( FW_SI_OPTION_LIVE_SEARCH, null );
	if ( is_array( $saved ) && ( $saved['serp_mode'] ?? '' ) === 'words' ) {
		$saved['serp_mode'] = 'instant';
		update_option( FW_SI_OPTION_LIVE_SEARCH, $saved );
	}
	update_option( 'fw_si_live_serp_instant_default_v1', '1', true );
	if ( ! $was ) {
		unset( $GLOBALS['fw_si_plugin_activation'] );
	}
}

/**
 * Settings form sanitizer. Keeps saved values when the panel was not posted (locked UI / other forms).
 *
 * @param mixed $value Posted value.
 * @return array
 */
function fw_si_sanitize_live_search( $value ): array {
	if ( function_exists( 'fw_si_settings_post_has' ) && function_exists( 'fw_si_settings_option_page' )
		&& fw_si_settings_option_page() === 'fw_si_settings'
		&& ! fw_si_settings_post_has( FW_SI_OPTION_LIVE_SEARCH ) ) {
		return fw_si_live_search_settings();
	}
	return fw_si_live_search_clean( is_array( $value ) ? $value : [] );
}

/**
 * Active plugins or parent theme known to ship their own live search dropdown.
 * Detection is by plugin folder / theme slug only; their own live search may already be off.
 *
 * @return string[] Display names.
 */
function fw_si_live_search_conflicts(): array {
	$known_plugins = [
		'ajax-search-for-woocommerce'          => 'FiboSearch',
		'ajax-search-for-woocommerce-premium'  => 'FiboSearch Pro',
		'searchwp-live-ajax-search'            => 'SearchWP Live Ajax Search',
		'relevanssi-live-ajax-search'          => 'Relevanssi Live Ajax Search',
		'ajax-search-lite'                     => 'Ajax Search Lite',
		'ajax-search-pro'                      => 'Ajax Search Pro',
		'add-search-to-menu'                   => 'Ivory Search',
		'yith-woocommerce-ajax-search'         => 'YITH WooCommerce Ajax Search',
		'yith-woocommerce-ajax-search-premium' => 'YITH WooCommerce Ajax Search Premium',
		'advanced-woo-search'                  => 'Advanced Woo Search',
		'advanced-woo-search-pro'              => 'Advanced Woo Search Pro',
		'smart-woocommerce-search'             => 'Smart WooCommerce Search',
	];
	$known_themes = [
		'flatsome' => 'Flatsome',
		'woodmart' => 'WoodMart',
		'xstore'   => 'XStore',
		'porto'    => 'Porto',
	];

	$active = (array) get_option( 'active_plugins', [] );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
	}
	$found = [];
	foreach ( $active as $path ) {
		$slug = strtok( (string) $path, '/' );
		if ( isset( $known_plugins[ $slug ] ) ) {
			$found[ $slug ] = $known_plugins[ $slug ];
		}
	}
	$theme = get_template();
	if ( isset( $known_themes[ $theme ] ) ) {
		/* translators: %s: theme name, e.g. "Flatsome" */
		$found[ 'theme:' . $theme ] = sprintf( __( '%s theme', 'searchus' ), $known_themes[ $theme ] );
	}
	return array_values( $found );
}

function fw_si_live_search_enabled(): bool {
	if ( function_exists( 'fw_si_serve_wp_search' ) && fw_si_serve_wp_search() ) {
		return false;
	}
	$settings = fw_si_live_search_settings();
	return ! empty( $settings['enabled'] );
}

/* =========================================================
   WORD LIST (GET /v1/vocabulary)
========================================================= */

/**
 * Stored word list: version, fields, words (rows), total_words, truncated, fetched_at.
 *
 * @return array<string,mixed>
 */
function fw_si_live_get_vocab(): array {
	$vocab = get_option( FW_SI_OPTION_LIVE_VOCAB, [] );
	return is_array( $vocab ) ? $vocab : [];
}

/**
 * Download the word list when it changed since the stored version.
 *
 * @param bool $force Ignore the stored version.
 * @return bool True when the stored list is current.
 */
function fw_si_live_fetch_vocabulary( bool $force = false ): bool {
	$site_id = function_exists( 'fw_si_get_site_id' ) ? fw_si_get_site_id() : '';
	$base    = function_exists( 'fw_si_get_api_base_url' ) ? fw_si_get_api_base_url() : '';
	if ( $site_id === '' || $base === '' ) {
		return false;
	}
	$stored  = fw_si_live_get_vocab();
	$since   = ( ! $force && ! empty( $stored['version'] ) ) ? (string) $stored['version'] : '';
	$scopes  = fw_si_live_vocab_scopes();
	$args    = [];
	if ( $since !== '' ) {
		$args['since'] = $since;
	}
	if ( $scopes['json'] !== '' ) {
		$args['scopes'] = $scopes['json'];
	}
	$url     = $base . '/v1/vocabulary' . ( $args ? '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) : '' );
	$headers = [ 'X-Site-ID' => $site_id ];
	if ( function_exists( 'fw_si_merge_hmac_headers' ) ) {
		$headers = fw_si_merge_hmac_headers( $headers, 'GET', $url );
	}
	$response = wp_remote_get(
		$url,
		[
			'timeout' => 20,
			'headers' => $headers,
		]
	);
	if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
		if ( function_exists( 'fw_si_plugin_diagnostic_log' ) ) {
			$detail = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
			fw_si_plugin_diagnostic_log( '[FW_SI_LIVE] vocabulary fetch failed: ' . $detail );
		}
		return false;
	}
	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
	$payload = is_array( $decoded ) && isset( $decoded['payload'] ) && is_array( $decoded['payload'] ) ? $decoded['payload'] : null;
	if ( $payload === null || empty( $payload['version'] ) ) {
		return false;
	}
	if ( function_exists( 'fw_si_service_attribution_store' ) ) {
		fw_si_service_attribution_store( $payload );
	}
	if ( ! empty( $payload['unchanged'] ) ) {
		$stored['fetched_at'] = time();
		$stored['scope_sig']  = $scopes['sig'];
		update_option( FW_SI_OPTION_LIVE_VOCAB, $stored, false );
		update_option( FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG, $scopes['sig'], true );
		return true;
	}
	$vocab = [
		'version'     => sanitize_key( (string) $payload['version'] ),
		'fields'      => isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? array_map( 'sanitize_key', $payload['fields'] ) : [],
		'words'       => isset( $payload['words'] ) && is_array( $payload['words'] ) ? $payload['words'] : [],
		'total_words' => isset( $payload['total_words'] ) ? (int) $payload['total_words'] : 0,
		'truncated'   => ! empty( $payload['truncated'] ),
		'fetched_at'  => time(),
		// Limits sent with this download; a service without scope columns leaves `scopes` out.
		'scope_sig'   => $scopes['sig'],
	];
	if ( isset( $payload['scopes'] ) && is_array( $payload['scopes'] ) ) {
		$vocab['scopes'] = array_values( array_map( 'sanitize_key', $payload['scopes'] ) );
	}
	update_option( FW_SI_OPTION_LIVE_VOCAB, $vocab, false );
	update_option( FW_SI_OPTION_LIVE_VOCAB_VERSION, $vocab['version'], true );
	update_option( FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG, $vocab['scope_sig'], true );
	return true;
}

/**
 * Refresh the word list shortly after an index change (batches bursts of page updates).
 *
 * @param int $delay Seconds from now.
 */
function fw_si_live_schedule_vocab_refresh( int $delay = 20 ): void {
	if ( ! fw_si_live_search_enabled() ) {
		return;
	}
	if ( ! wp_next_scheduled( 'fw_si_live_refresh_vocab' ) ) {
		wp_schedule_single_event( time() + max( 1, $delay ), 'fw_si_live_refresh_vocab' );
	}
}

add_action(
	'fw_si_live_refresh_vocab',
	static function (): void {
		fw_si_live_fetch_vocabulary();
	}
);
add_action(
	'fw_si_reindex_completed',
	static function (): void {
		fw_si_live_schedule_vocab_refresh( 5 );
	},
	20,
	0
);
add_action(
	'fw_si_index_delta_committed',
	static function (): void {
		fw_si_live_schedule_vocab_refresh( 20 );
	}
);
// Turning live search on downloads the word list right away.
add_action(
	'update_option_' . FW_SI_OPTION_LIVE_SEARCH,
	static function ( $old, $new ): void {
		if ( is_array( $new ) && ! empty( $new['enabled'] ) && ( ! is_array( $old ) || empty( $old['enabled'] ) ) ) {
			fw_si_live_fetch_vocabulary( true );
		}
	},
	10,
	2
);
add_action(
	'add_option_' . FW_SI_OPTION_LIVE_SEARCH,
	static function ( $option, $value ): void {
		if ( is_array( $value ) && ! empty( $value['enabled'] ) ) {
			fw_si_live_fetch_vocabulary( true );
		}
	},
	10,
	2
);

/**
 * Word-list columns allowed for an embed scope (empty = all content).
 *
 * @param string $scope Embed id.
 * @return string[] Subset of page, post, product, media, other.
 */
function fw_si_live_scope_columns( string $scope ): array {
	if ( $scope === '' || ! function_exists( 'fw_si_get_search_embed' ) ) {
		return [];
	}
	$embed = fw_si_get_search_embed( $scope );
	if ( ! is_array( $embed ) || ! empty( $embed['include_all'] ) ) {
		return [];
	}
	$cols = [];
	if ( ! empty( $embed['include_pages'] ) ) {
		$cols[] = 'page';
	}
	if ( ! empty( $embed['include_posts'] ) ) {
		$cols[] = 'post';
	}
	if ( ! empty( $embed['include_products'] ) ) {
		$cols[] = 'product';
	}
	if ( ! empty( $embed['include_media'] ) ) {
		$cols[] = 'media';
	}
	return $cols;
}

/**
 * Limits of one Search Embed as the service counts them for its word-list column: the same filters
 * sent with its searches, plus the kinds and product categories the results page keeps
 * (fw_si_search_embed_id_allowed).
 *
 * @param array<string,mixed> $embed Embed.
 * @return array<string,mixed>|null Null when the box searches all content.
 */
function fw_si_live_embed_vocab_scope( array $embed ): ?array {
	if ( ! empty( $embed['include_all'] ) || ! function_exists( 'fw_si_search_embed_api_filters' ) ) {
		return null;
	}
	$kinds = [];
	foreach ( [ 'page' => 'include_pages', 'post' => 'include_posts', 'product' => 'include_products', 'media' => 'include_media' ] as $kind => $flag ) {
		if ( ! empty( $embed[ $flag ] ) ) {
			$kinds[] = $kind;
		}
	}
	// Other content types are kept when pages or posts are.
	if ( ! empty( $embed['include_pages'] ) || ! empty( $embed['include_posts'] ) ) {
		$kinds[] = 'other';
	}
	$cats = [];
	$ids  = ! empty( $embed['include_products'] ) && ! empty( $embed['product_cat_ids'] ) && is_array( $embed['product_cat_ids'] ) ? $embed['product_cat_ids'] : [];
	if ( $ids ) {
		$expanded = function_exists( 'fw_si_search_embed_expand_product_cat_ids' ) ? fw_si_search_embed_expand_product_cat_ids( $ids ) : array_map( 'intval', $ids );
		foreach ( $expanded as $term_id ) {
			$term = get_term( (int) $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$cats[] = (string) $term->slug;
			}
		}
		sort( $cats );
		// Chosen categories that no longer exist match no products (as on the results page).
		if ( ! $cats ) {
			$cats = [ '__none__' ];
		}
	}
	$filters = fw_si_search_embed_api_filters( $embed );
	ksort( $filters );
	return [
		'filters'      => (object) $filters,
		'kinds'        => $kinds,
		'product_cats' => array_values( array_unique( $cats ) ),
	];
}

/**
 * Word-list scopes for all Search Embeds with limits. Boxes with identical limits share one column.
 *
 * @return array{list:array<int,array<string,mixed>>,embeds:array<string,string>,json:string,sig:string}
 *   list: scopes sent to the service (capped), embeds: embed id => scope key (also beyond the cap).
 */
function fw_si_live_vocab_scopes(): array {
	$list   = [];
	$embeds = [];
	foreach ( function_exists( 'fw_si_get_search_embeds' ) ? fw_si_get_search_embeds() : [] as $embed ) {
		if ( ! is_array( $embed ) || empty( $embed['id'] ) ) {
			continue;
		}
		$scope = fw_si_live_embed_vocab_scope( $embed );
		if ( $scope === null ) {
			continue;
		}
		$key                                = substr( md5( (string) wp_json_encode( $scope ) ), 0, 10 );
		$embeds[ (string) $embed['id'] ]    = $key;
		if ( ! isset( $list[ $key ] ) && count( $list ) < FW_SI_LIVE_VOCAB_SCOPE_MAX ) {
			$list[ $key ] = [ 'key' => $key ] + $scope;
		}
	}
	$json = $list ? (string) wp_json_encode( array_values( $list ) ) : '';
	return [
		'list'   => array_values( $list ),
		'embeds' => $embeds,
		'json'   => $json,
		'sig'    => $json !== '' ? md5( $json ) : '',
	];
}

/**
 * How word suggestions are limited in a box.
 *
 * @param string $scope Embed id.
 * @return array{mode:string,cols:string[],col:int}
 *   mode all = no limits; types = type columns (service without scope columns); column = its own
 *   column (col = index among scope columns); none = limited box without a column (no suggestions).
 */
function fw_si_live_scope_state( string $scope ): array {
	$out = [ 'mode' => 'all', 'cols' => [], 'col' => -1 ];
	$cols = fw_si_live_scope_columns( $scope );
	if ( ! $cols ) {
		return $out;
	}
	$vocab = fw_si_live_get_vocab();
	if ( ! isset( $vocab['scopes'] ) || ! is_array( $vocab['scopes'] ) ) {
		return [ 'mode' => 'types', 'cols' => $cols, 'col' => -1 ];
	}
	$map = fw_si_live_vocab_scopes()['embeds'];
	$key = isset( $map[ $scope ] ) ? $map[ $scope ] : '';
	$col = $key !== '' ? array_search( $key, $vocab['scopes'], true ) : false;
	return $col === false ? [ 'mode' => 'none', 'cols' => $cols, 'col' => -1 ] : [ 'mode' => 'column', 'cols' => $cols, 'col' => (int) $col ];
}

/**
 * Words of a past search as the word list stores them (folded, plural-normalized, no stop words).
 *
 * @param string $phrase Past search.
 * @return string[]
 */
function fw_si_live_phrase_tokens( string $phrase ): array {
	$tokens = function_exists( 'fw_si_tokenize' ) ? fw_si_tokenize( $phrase ) : explode( ' ', $phrase );
	$stop   = array_flip( fw_si_live_stop_words() );
	$out    = [];
	foreach ( $tokens as $t ) {
		$t = fw_si_live_fold( (string) $t );
		if ( $t !== '' && ! isset( $stop[ $t ] ) ) {
			$out[ $t ] = true;
		}
	}
	return array_map( 'strval', array_keys( $out ) );
}

/**
 * Scope columns (indexes) in which every word of a past search exists.
 *
 * @param string                         $phrase   Past search.
 * @param array<string,array<int,mixed>> $word_map Word => browser row.
 * @param int                            $n        Number of scope columns.
 * @return int[]
 */
function fw_si_live_phrase_scope_cols( string $phrase, array $word_map, int $n ): array {
	$tokens = fw_si_live_phrase_tokens( $phrase );
	if ( ! $tokens || $n <= 0 ) {
		return [];
	}
	$out = [];
	for ( $i = 0; $i < $n; $i++ ) {
		$ok = true;
		foreach ( $tokens as $t ) {
			if ( ! isset( $word_map[ $t ] ) || empty( $word_map[ $t ][ 7 + $i ] ) ) {
				$ok = false;
				break;
			}
		}
		if ( $ok ) {
			$out[] = $i;
		}
	}
	return $out;
}

/**
 * Browser rows keyed by word (for past-search checks).
 *
 * @return array<string,array<int,mixed>>
 */
function fw_si_live_word_map(): array {
	static $map = null;
	if ( $map === null ) {
		$map = [];
		foreach ( fw_si_live_browser_rows() as $row ) {
			$map[ $row[0] ] = $row;
		}
	}
	return $map;
}

// Saving Search Embeds (limits changed, boxes added or removed) re-downloads the word list; no reindex.
add_action(
	'update_option_' . FW_SI_OPTION_SEARCH_EMBEDS,
	static function (): void {
		if ( fw_si_live_search_enabled() ) {
			fw_si_live_fetch_vocabulary();
		}
	},
	10,
	0
);
add_action(
	'add_option_' . FW_SI_OPTION_SEARCH_EMBEDS,
	static function (): void {
		if ( fw_si_live_search_enabled() ) {
			fw_si_live_fetch_vocabulary();
		}
	},
	10,
	0
);

/**
 * Whether Analytics is recording (popular searches are chosen from its counts).
 */
function fw_si_live_analytics_on(): bool {
	return defined( 'FW_SI_OPTION_ANALYTICS_ENABLED' ) && function_exists( 'fw_si_analytics_opt_in_enabled' )
		&& fw_si_analytics_opt_in_enabled( get_option( FW_SI_OPTION_ANALYTICS_ENABLED, '0' ) );
}

/**
 * Whether a past search is fit to show other visitors, before Blocked words are applied.
 *
 * @param string $q Lowercased search.
 */
function fw_si_live_past_query_eligible( string $q ): bool {
	if ( $q === '' || $q === '*' || strlen( $q ) > 60 ) {
		return false;
	}
	// At least 4 letters, so "ab", "x1" or a number alone never become suggestions.
	if ( preg_match_all( '/\p{L}/u', $q ) < 4 ) {
		return false;
	}
	if ( count( preg_split( '/\s+/u', $q ) ) > 6 ) {
		return false;
	}
	// Email addresses, web addresses, and long digit runs (phone or order numbers).
	if ( strpos( $q, '@' ) !== false || preg_match( '#://|www\.|\d{7,}#i', $q ) ) {
		return false;
	}
	// Browsers and bots requesting icons, sitemaps or scripts get logged as searches; never suggest those.
	if ( preg_match( '/\.(png|jpe?g|gif|ico|svg|webp|php|xml|txt|js|css|json|map|html?|aspx?|env|bak|sql|zip|gz)$/i', $q ) ) {
		return false;
	}
	return ! ( function_exists( 'fw_si_is_junk_query' ) && fw_si_is_junk_query( $q ) );
}

/**
 * Past-search candidates from Analytics, rebuilt at most twice a day: searched on at least
 * FW_SI_LIVE_PAST_QUERY_MIN different days in the last 90, clicked at least once, and the
 * most recent day it was searched it returned results. Most days first.
 *
 * @return array{built:int,rows:array<int,array{0:string,1:int}>}
 */
function fw_si_live_past_query_candidates(): array {
	static $memo = null;
	if ( $memo !== null ) {
		return $memo;
	}
	$built = (int) get_option( 'fw_si_live_past_built', 0 );
	$rows  = get_option( 'fw_si_live_past_rows', [] );
	if ( $built > time() - DAY_IN_SECONDS / 2 && is_array( $rows ) ) {
		$memo = [ 'built' => $built, 'rows' => $rows ];
		return $memo;
	}
	$rows = [];
	if ( defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS' ) && defined( 'FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY' ) && function_exists( 'fw_si_analytics_table_exists' ) && fw_si_analytics_table_exists() ) {
		global $wpdb;
		$daily = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS;
		$hour  = $wpdb->prefix . FW_SI_ANALYTICS_TABLE_QUERY_STATS_HOURLY;
		$since = gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS );
		// Days with only a late click (no search that day) do not count as a day searched.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics table names are $wpdb->prefix + plugin constants; cached in options below.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT query, COUNT(DISTINCT CASE WHEN s > 0 THEN d END) AS days, SUM(c) AS clicks,
					MAX(CASE WHEN s > 0 THEN d END) AS last_day, MAX(CASE WHEN s > z THEN d END) AS last_ok
				FROM (
					SELECT query, stat_date AS d, SUM(search_count) AS s, SUM(click_count) AS c, SUM(zero_results_count) AS z
					FROM `{$daily}` WHERE stat_date >= %s AND source IN ('search','live') AND broken_path = ''
					GROUP BY query, stat_date
					UNION ALL
					SELECT query, stat_local_date AS d, SUM(search_count) AS s, SUM(click_count) AS c, SUM(zero_results_count) AS z
					FROM `{$hour}` WHERE stat_local_date >= %s AND source IN ('search','live') AND broken_path = ''
					GROUP BY query, stat_local_date
				) t
				GROUP BY query
				HAVING days >= %d AND clicks >= 1 AND last_ok = last_day
				ORDER BY days DESC, clicks DESC
				LIMIT 600",
				$since,
				$since,
				FW_SI_LIVE_PAST_QUERY_MIN
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$seen = [];
		foreach ( is_array( $found ) ? $found : [] as $r ) {
			$q = trim( preg_replace( '/\s+/u', ' ', (string) $r['query'] ) );
			$q = function_exists( 'mb_strtolower' ) ? mb_strtolower( $q ) : strtolower( $q );
			if ( isset( $seen[ $q ] ) || ! fw_si_live_past_query_eligible( $q ) ) {
				continue;
			}
			$seen[ $q ] = true;
			$rows[]     = [ $q, (int) $r['days'] ];
			if ( count( $rows ) >= 400 ) {
				break;
			}
		}
	}
	$built = time();
	update_option( 'fw_si_live_past_rows', $rows, false );
	update_option( 'fw_si_live_past_built', $built, true );
	$memo = [ 'built' => $built, 'rows' => $rows ];
	return $memo;
}

/**
 * When the past-search list was last built; rebuilds it when stale. Reads only the small autoloaded option otherwise.
 */
function fw_si_live_past_built(): int {
	$built = (int) get_option( 'fw_si_live_past_built', 0 );
	if ( $built > time() - DAY_IN_SECONDS / 2 ) {
		return $built;
	}
	return fw_si_live_past_query_candidates()['built'];
}

/**
 * Past searches worth suggesting (see fw_si_live_past_query_candidates), minus Blocked words. Max 200.
 * None when Popular searches or Analytics is off.
 *
 * @return array<int,array{0:string,1:int}>
 */
function fw_si_live_past_queries(): array {
	if ( empty( fw_si_live_search_settings()['popular_searches'] ) || ! fw_si_live_analytics_on() ) {
		return [];
	}
	return fw_si_live_past_queries_unfiltered_by_setting();
}

/**
 * Same list regardless of the Popular searches checkbox (for the admin preview).
 *
 * @return array<int,array{0:string,1:int}>
 */
function fw_si_live_past_queries_unfiltered_by_setting(): array {
	static $memo = null;
	if ( $memo !== null ) {
		return $memo;
	}
	$blocked = fw_si_live_blocked_terms();
	$memo    = [];
	foreach ( fw_si_live_past_query_candidates()['rows'] as $row ) {
		if ( ! is_array( $row ) || ! isset( $row[0] ) || fw_si_live_is_blocked( (string) $row[0], $blocked ) ) {
			continue;
		}
		$memo[] = [ (string) $row[0], (int) $row[1] ];
		if ( count( $memo ) >= 200 ) {
			break;
		}
	}
	return $memo;
}

/**
 * Blocked words from SERP > Live Search plus the built-in offensive words (when on), folded like the word list.
 * "Always allow" only takes words out of the built-in list; the merchant's own Blocked words always apply.
 *
 * @return string[]
 */
function fw_si_live_blocked_terms(): array {
	$settings = fw_si_live_search_settings();
	$lines    = explode( "\n", (string) $settings['blocked_words'] );
	if ( ! empty( $settings['filter_offensive'] ) && function_exists( 'fw_si_live_offensive_words' ) ) {
		$allowed = [];
		foreach ( explode( "\n", (string) $settings['allowed_words'] ) as $a ) {
			$allowed[ fw_si_live_fold( trim( $a ) ) ] = true;
		}
		foreach ( fw_si_live_offensive_words() as $w ) {
			if ( ! isset( $allowed[ fw_si_live_fold( $w ) ] ) ) {
				$lines[] = $w;
			}
		}
	}
	$out = [];
	foreach ( $lines as $line ) {
		$line = fw_si_live_fold( trim( $line ) );
		if ( $line !== '' ) {
			$out[ $line ] = true;
		}
	}
	return array_keys( $out );
}

/**
 * Whether a suggestion contains a blocked word or phrase (whole words only).
 *
 * @param string   $text    Suggestion.
 * @param string[] $blocked From fw_si_live_blocked_terms().
 */
function fw_si_live_is_blocked( string $text, array $blocked ): bool {
	if ( ! $blocked ) {
		return false;
	}
	$hay = ' ' . trim( preg_replace( '/\s+/u', ' ', fw_si_live_fold( $text ) ) ) . ' ';
	foreach ( $blocked as $term ) {
		if ( strpos( $hay, ' ' . $term . ' ' ) !== false ) {
			return true;
		}
	}
	return false;
}

/**
 * Most words the visitor's browser receives. Filterable so the large-site path can be tested on a small site.
 */
function fw_si_live_browser_word_max(): int {
	return max( 1, (int) apply_filters( 'fw_si_live_browser_word_max', FW_SI_LIVE_BROWSER_WORD_MAX ) );
}

/**
 * Cache key for the visitor word list: index version plus the settings that filter it.
 */
function fw_si_live_words_version(): string {
	$settings = fw_si_live_search_settings();
	$ver      = (string) get_option( FW_SI_OPTION_LIVE_VOCAB_VERSION, '' );
	// Popular searches are rebuilt twice a day; the build time changes the version so browsers pick up the new list.
	$past = '0';
	if ( ! empty( $settings['popular_searches'] ) && fw_si_live_analytics_on() ) {
		$past = (string) fw_si_live_past_built();
	}
	return ( $ver !== '' ? $ver : '0' ) . '-' . substr( md5( (int) $settings['popular_searches'] . "\n" . (int) $settings['filter_offensive'] . "\n" . $settings['blocked_words'] . "\n" . $settings['allowed_words'] . "\n" . fw_si_live_browser_word_max() . "\n" . $past ), 0, 6 );
}

/**
 * The browser's share of a large word list: the most common words, plus words people have searched for.
 *
 * @param array<int,array<int,mixed>> $rows Browser rows, most common first.
 * @param int                         $max  Rows to keep.
 * @return array<int,array<int,mixed>>
 */
function fw_si_live_top_rows( array $rows, int $max ): array {
	$searched = [];
	foreach ( fw_si_live_past_queries() as $pq ) {
		foreach ( fw_si_live_phrase_tokens( (string) $pq[0] ) as $t ) {
			$searched[ $t ] = true;
		}
	}
	$extra = [];
	foreach ( array_slice( $rows, $max ) as $row ) {
		if ( isset( $searched[ $row[0] ] ) ) {
			$extra[] = $row;
		}
	}
	$extra = array_slice( $extra, 0, $max );
	return array_merge( array_slice( $rows, 0, $max - count( $extra ) ), $extra );
}

/**
 * Stop words from Crawl > Exclusion (same list the API drops when indexing and searching).
 *
 * @return string[]
 */
function fw_si_live_stop_words(): array {
	$raw = get_option( defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw', '' );
	$raw = is_string( $raw ) ? $raw : '';
	if ( $raw === '' && defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ) {
		$raw = FW_SI_DEFAULT_STOP_WORDS;
	}
	$out = [];
	foreach ( explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $raw ) ) as $w ) {
		$w = strtolower( trim( sanitize_text_field( $w ) ) );
		if ( $w !== '' ) {
			$out[ $w ] = true;
		}
	}
	return array_keys( $out );
}

/**
 * Compact rows for the browser: [word, display, page, post, product, media, other, scope counts…].
 * Scope counts follow the stored `scopes` order; trailing zeros are left off (missing = 0).
 *
 * @return array<int,array<int,mixed>>
 */
function fw_si_live_browser_rows(): array {
	$vocab  = fw_si_live_get_vocab();
	$fields = isset( $vocab['fields'] ) && is_array( $vocab['fields'] ) ? $vocab['fields'] : [];
	$words  = isset( $vocab['words'] ) && is_array( $vocab['words'] ) ? $vocab['words'] : [];
	$idx    = array_flip( $fields );
	if ( ! isset( $idx['word'] ) ) {
		return [];
	}
	$scope_idx = [];
	foreach ( isset( $vocab['scopes'] ) && is_array( $vocab['scopes'] ) ? $vocab['scopes'] : [] as $key ) {
		$scope_idx[] = isset( $idx[ 'scope_' . $key ] ) ? $idx[ 'scope_' . $key ] : -1;
	}
	// Word-list entries are single words already folded by the API.
	$blocked = array_flip( fw_si_live_blocked_terms() );
	$out     = [];
	foreach ( $words as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$item = [ (string) $row[ $idx['word'] ], isset( $idx['display'], $row[ $idx['display'] ] ) ? (string) $row[ $idx['display'] ] : '' ];
		if ( isset( $blocked[ $item[0] ] ) ) {
			continue;
		}
		foreach ( [ 'page', 'post', 'product', 'media', 'other' ] as $col ) {
			$item[] = isset( $idx[ $col ], $row[ $idx[ $col ] ] ) ? (int) $row[ $idx[ $col ] ] : 0;
		}
		if ( $scope_idx ) {
			$counts = [];
			foreach ( $scope_idx as $i ) {
				$counts[] = ( $i >= 0 && isset( $row[ $i ] ) ) ? (int) $row[ $i ] : 0;
			}
			while ( $counts && end( $counts ) === 0 ) {
				array_pop( $counts );
			}
			$item = array_merge( $item, $counts );
		}
		$out[] = $item;
	}
	return $out;
}

/**
 * Server-side word matching for large word lists (and as the reference for the browser matcher).
 *
 * @param string $typed Visitor text.
 * @param string $scope Embed id.
 * @param int    $limit Max suggestions.
 * @return string[] Full suggested queries (earlier words kept, last word completed).
 */
function fw_si_live_match_words( string $typed, string $scope = '', int $limit = 4 ): array {
	$typed = trim( preg_replace( '/\s+/u', ' ', $typed ) );
	if ( $typed === '' ) {
		return [];
	}
	$lower  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $typed ) : strtolower( $typed );
	$parts  = explode( ' ', $lower );
	$last   = (string) array_pop( $parts );
	$lead   = $parts ? implode( ' ', $parts ) . ' ' : '';
	$folded = fw_si_live_fold( $last );
	$len    = function_exists( 'mb_strlen' ) ? mb_strlen( $folded ) : strlen( $folded );
	// Same as the browser: 3 letters, or 2 when it is a later word.
	if ( $len < 3 && ! ( $lead !== '' && $len >= 2 ) ) {
		return [];
	}
	$state = fw_si_live_scope_state( $scope );
	if ( $state['mode'] === 'none' ) {
		return [];
	}
	$cols  = $state['mode'] === 'types' ? $state['cols'] : [];
	$col_i = [ 'page' => 2, 'post' => 3, 'product' => 4, 'media' => 5, 'other' => 6 ];
	$out   = [];
	foreach ( fw_si_live_past_queries() as $pq ) {
		if ( strpos( $pq[0], $lower ) === 0 && $pq[0] !== $lower ) {
			// Limited box: every word of the past search must exist inside its limits.
			if ( $state['mode'] === 'column' && ! in_array( $state['col'], fw_si_live_phrase_scope_cols( $pq[0], fw_si_live_word_map(), $state['col'] + 1 ), true ) ) {
				continue;
			}
			$out[ $pq[0] ] = true;
			if ( count( $out ) >= $limit ) {
				return array_map( 'strval', array_keys( $out ) );
			}
		}
	}
	// Short numbers ("size 10") are never index words; only 3+ digits may be a SKU being typed.
	if ( preg_match( '/^\d{1,2}$/', $folded ) ) {
		return array_map( 'strval', array_keys( $out ) );
	}
	foreach ( fw_si_live_browser_rows() as $row ) {
		if ( strpos( $row[0], $folded ) !== 0 || $row[0] === $folded ) {
			continue;
		}
		if ( $state['mode'] === 'column' && empty( $row[ 7 + $state['col'] ] ) ) {
			continue;
		}
		if ( $cols ) {
			$n = 0;
			foreach ( $cols as $c ) {
				$n += $row[ $col_i[ $c ] ];
			}
			if ( $n <= 0 ) {
				continue;
			}
		}
		$out[ $lead . ( $row[1] !== '' ? $row[1] : $row[0] ) ] = true;
		if ( count( $out ) >= $limit ) {
			break;
		}
	}
	// Numeric keys ("8675309") turn into integers in PHP arrays; suggestions are always text.
	return array_map( 'strval', array_keys( $out ) );
}

/**
 * Suggestions from the API's ranked completions (best match with the earlier words first),
 * kept to words the browser list would offer in this box.
 *
 * @param string   $typed Visitor text.
 * @param string[] $words Index words, best first.
 * @param string   $scope Embed id.
 * @return string[] Full suggested queries.
 */
function fw_si_live_ranked_suggestions( string $typed, array $words, string $scope = '' ): array {
	$typed = trim( preg_replace( '/\s+/u', ' ', $typed ) );
	if ( $typed === '' || ! $words ) {
		return [];
	}
	$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $typed ) : strtolower( $typed );
	$parts = explode( ' ', $lower );
	array_pop( $parts );
	$lead  = $parts ? implode( ' ', $parts ) . ' ' : '';
	$state = fw_si_live_scope_state( $scope );
	if ( $state['mode'] === 'none' ) {
		return [];
	}
	$cols  = $state['mode'] === 'types' ? $state['cols'] : [];
	$col_i = [ 'page' => 2, 'post' => 3, 'product' => 4, 'media' => 5, 'other' => 6 ];
	$map   = fw_si_live_word_map();
	$out   = [];
	foreach ( $words as $word ) {
		$word = (string) $word;
		if ( ! isset( $map[ $word ] ) ) {
			continue;
		}
		$row = $map[ $word ];
		if ( $state['mode'] === 'column' && empty( $row[ 7 + $state['col'] ] ) ) {
			continue;
		}
		if ( $cols ) {
			$n = 0;
			foreach ( $cols as $c ) {
				$n += $row[ $col_i[ $c ] ];
			}
			if ( $n <= 0 ) {
				continue;
			}
		}
		$out[ $lead . ( $row[1] !== '' ? $row[1] : $row[0] ) ] = true;
	}
	return array_map( 'strval', array_keys( $out ) );
}

/**
 * Lowercase and strip accents from Latin/Greek/Cyrillic letters (matches the API word list).
 *
 * @param string $word Word.
 * @return string
 */
function fw_si_live_fold( string $word ): string {
	$word = function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );
	if ( class_exists( 'Normalizer' ) ) {
		$nfd = Normalizer::normalize( $word, Normalizer::FORM_D );
		if ( is_string( $nfd ) ) {
			$stripped = preg_replace( '/(?<=[\p{Latin}\p{Greek}\p{Cyrillic}])\p{Mn}+/u', '', $nfd );
			$word     = is_string( $stripped ) ? (string) Normalizer::normalize( $stripped, Normalizer::FORM_C ) : $word;
		}
	}
	return str_replace( 'ς', 'σ', $word );
}

/* =========================================================
   VISITOR ENDPOINTS (admin-ajax, read-only like ?s= search)
========================================================= */

/**
 * GET ?action=fw_si_live_words[&q=…&scope=…]
 * Without q: the full word list for in-browser matching (or mode=server when too large).
 * With q: server-side suggestions.
 */
function fw_si_ajax_live_words(): void {
	if ( ! fw_si_live_search_enabled() ) {
		wp_send_json_error( [ 'disabled' => true ], 404 );
	}
	// GET only: the script never posts here, and POST answers skip browser and CDN caches.
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( $method !== 'GET' && $method !== 'HEAD' ) {
		header( 'Allow: GET' );
		wp_send_json_error( [ 'method' => 'GET' ], 405 );
	}
	$q     = function_exists( 'fw_si_public_query_string' ) ? fw_si_public_query_string( 'q', '' ) : '';
	$scope = sanitize_key( function_exists( 'fw_si_public_query_string' ) ? fw_si_public_query_string( 'scope', '' ) : '' );
	if ( $q !== '' ) {
		nocache_headers();
		$suggestions = fw_si_live_match_words( fw_si_cap_search_query( sanitize_text_field( $q ) ), $scope, (int) fw_si_live_search_settings()['suggestion_count'] );
		// Past searches come first in the list; the browser keeps them ahead of re-ranked word completions.
		$past    = array_flip( array_map( static function ( $pq ) { return (string) $pq[0]; }, fw_si_live_past_queries() ) );
		$phrases = 0;
		foreach ( $suggestions as $s ) {
			if ( ! isset( $past[ $s ] ) ) {
				break;
			}
			++$phrases;
		}
		wp_send_json_success( [ 'suggestions' => $suggestions, 'phrase_count' => $phrases ] );
	}
	// Long cache: the script requests ?v=<version>, so a new index means a new URL.
	header( 'Cache-Control: public, max-age=86400' );
	// Built list kept for its version; a new word download clears it (see fw_si_live_words_cache_clear).
	$version = fw_si_live_words_version();
	$cached  = get_transient( FW_SI_LIVE_WORDS_CACHE );
	if ( is_array( $cached ) && isset( $cached['v'], $cached['out'] ) && $cached['v'] === $version ) {
		wp_send_json_success( $cached['out'] );
	}
	$vocab = fw_si_live_get_vocab();
	$rows  = fw_si_live_browser_rows();
	// Large lists: the browser gets the most common words and asks the server when none of them match.
	$max     = fw_si_live_browser_word_max();
	$partial = count( $rows ) > $max || ! empty( $vocab['truncated'] );
	if ( count( $rows ) > $max ) {
		$rows = fw_si_live_top_rows( $rows, $max );
	}
	$phrases = fw_si_live_past_queries();
	$out     = [
		'mode'    => 'local',
		'version' => isset( $vocab['version'] ) ? (string) $vocab['version'] : '',
		'words'   => $rows,
		'partial' => $partial,
	];
	// Limited boxes: `scopes` names the extra row columns; each past search lists the columns it may be suggested in.
	if ( isset( $vocab['scopes'] ) && is_array( $vocab['scopes'] ) ) {
		$out['scopes'] = array_values( $vocab['scopes'] );
		$n             = count( $vocab['scopes'] );
		if ( $phrases && $n ) {
			$map = [];
			foreach ( $rows as $row ) {
				$map[ $row[0] ] = $row;
			}
			foreach ( $phrases as $i => $pq ) {
				$phrases[ $i ][] = fw_si_live_phrase_scope_cols( $pq[0], $map, $n );
			}
		}
	}
	$out['phrases'] = $phrases;
	set_transient( FW_SI_LIVE_WORDS_CACHE, [ 'v' => $version, 'out' => $out ], DAY_IN_SECONDS );
	wp_send_json_success( $out );
}
add_action( 'wp_ajax_fw_si_live_words', 'fw_si_ajax_live_words' );

/**
 * Drop the built visitor word list. Search Embed limits can change the words without changing the version.
 */
function fw_si_live_words_cache_clear(): void {
	delete_transient( FW_SI_LIVE_WORDS_CACHE );
}
add_action( 'update_option_' . FW_SI_OPTION_LIVE_VOCAB, 'fw_si_live_words_cache_clear' );
add_action( 'add_option_' . FW_SI_OPTION_LIVE_VOCAB, 'fw_si_live_words_cache_clear' );
add_action( 'delete_option_' . FW_SI_OPTION_LIVE_VOCAB, 'fw_si_live_words_cache_clear' );
add_action( 'wp_ajax_nopriv_fw_si_live_words', 'fw_si_ajax_live_words' );

/**
 * GET ?action=fw_si_live_preview&q=…&session=…[&scope=…]
 * Top results for the overlay. Local cache first, then the API (counted once per session).
 */
function fw_si_ajax_live_preview(): void {
	nocache_headers();
	if ( ! fw_si_live_search_enabled() ) {
		wp_send_json_error( [ 'disabled' => true ], 404 );
	}
	$get     = function_exists( 'fw_si_public_query_string' ) ? 'fw_si_public_query_string' : null;
	$q       = $get ? sanitize_text_field( $get( 'q', '' ) ) : '';
	$session = $get ? (string) $get( 'session', '' ) : '';
	$scope   = sanitize_key( $get ? $get( 'scope', '' ) : '' );
	if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $session ) ) {
		$session = '';
	}
	$q = trim( fw_si_cap_search_query( $q ) );
	if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $q ) : strlen( $q ) ) < 2 ) {
		wp_send_json_success( fw_si_live_empty_preview( $q ) );
	}
	// Only too-common words that no site word continues ("and" with no "android"): nothing can match, so don't bill it.
	if ( function_exists( 'fw_si_is_stop_words_only_query' ) && fw_si_is_stop_words_only_query( $q ) && ! empty( fw_si_live_get_vocab()['words'] )
		&& ! fw_si_live_match_words( $q, $scope, 1 ) ) {
		wp_send_json_success( fw_si_live_empty_preview( $q ) );
	}
	// Too many new sessions from this address: the overlay shows "Predictive results are paused. Press Enter to search."
	if ( ! fw_si_live_ip_allows_session( $session ) ) {
		$out                  = fw_si_live_empty_preview( $q );
		$out['limit_reached'] = true;
		wp_send_json_success( $out );
	}
	$settings = fw_si_live_search_settings();
	$limit    = (int) $settings['preview_count'];
	// Fetch at the API live max (8) for non-product lists. API keeps products[] at 24 for Shopping
	// hard-tier; the overlay still shows only $limit after tier sort.
	$fetch_limit = max( $limit, 8 );
	$options     = [
		'apply_result_control' => true,
		'live_preview'         => $fetch_limit,
		'live_session'         => $session,
	];
	if ( $scope !== '' ) {
		$options['fw_scope'] = $scope;
	}
	$payload = function_exists( 'fw_si_get_search_results' ) ? fw_si_get_search_results( $q, $options ) : [];
	// A failed API call is not "no results": the browser keeps what it shows and does not remember the miss.
	if ( ! is_array( $payload ) || ! empty( $payload['_fw_error'] ) ) {
		wp_send_json_error( [ 'unavailable' => true ], 503 );
	}
	$preview = fw_si_live_build_preview( $q, $payload, $limit, $scope, $session );
	if ( $session !== '' && empty( $preview['limit_reached'] ) ) {
		$counts = isset( $payload['live']['counts'] ) && is_array( $payload['live']['counts'] ) ? $payload['live']['counts'] : [];
		fw_si_live_note_session( $session, (string) $preview['search_q'], isset( $counts['all'] ) ? (int) $counts['all'] : (int) $preview['total'], ! empty( $payload['_fw_usage_counted'] ) );
	}
	wp_send_json_success( $preview );
}
add_action( 'wp_ajax_fw_si_live_preview', 'fw_si_ajax_live_preview' );
add_action( 'wp_ajax_nopriv_fw_si_live_preview', 'fw_si_ajax_live_preview' );

/**
 * Whether this IP address may run a preview for this session. Sessions already seen this minute are free;
 * a new session (or a request without one, which the service counts every time) uses one of
 * FW_SI_LIVE_IP_SESSIONS_PER_MIN. Uses REMOTE_ADDR only: forwarded-for headers are set by the visitor.
 *
 * @param string $session Validated session id, or ''.
 */
function fw_si_live_ip_allows_session( string $session ): bool {
	$max = (int) apply_filters( 'fw_si_live_ip_sessions_per_min', FW_SI_LIVE_IP_SESSIONS_PER_MIN );
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( $max <= 0 || $ip === '' ) {
		return true;
	}
	$key  = 'fw_si_lsip_' . md5( $ip );
	$now  = time();
	$seen = get_transient( $key );
	if ( ! is_array( $seen ) || ! isset( $seen['t'], $seen['n'], $seen['s'] ) || ! is_array( $seen['s'] ) || $now - (int) $seen['t'] >= MINUTE_IN_SECONDS ) {
		$seen = [ 't' => $now, 'n' => 0, 's' => [] ];
	}
	if ( $session !== '' && isset( $seen['s'][ $session ] ) ) {
		return true;
	}
	if ( $seen['n'] >= $max ) {
		return false;
	}
	++$seen['n'];
	if ( $session !== '' ) {
		$seen['s'][ $session ] = 1;
	}
	set_transient( $key, $seen, 2 * MINUTE_IN_SECONDS );
	return true;
}

/* =========================================================
   ANALYTICS: one row per typing session (source "live")
========================================================= */

/**
 * Transient key for a live session's analytics note.
 */
function fw_si_live_session_key( string $session ): string {
	return 'fw_si_lsess_' . md5( $session );
}

/**
 * Remember the latest previewed search of a session, so the session-end request carries only
 * the session id and outcome (visitors cannot write arbitrary search terms into Analytics).
 *
 * @param string $session Session id.
 * @param string $query   Search the previews were for.
 * @param int    $total   Result count.
 * @param bool   $counted This request counted the session toward the plan.
 */
function fw_si_live_note_session( string $session, string $query, int $total, bool $counted ): void {
	if ( ! function_exists( 'fw_si_analytics_click_recording_allowed' ) || ! fw_si_analytics_click_recording_allowed( 'live' ) ) {
		return;
	}
	$key  = fw_si_live_session_key( $session );
	$prev = get_transient( $key );
	set_transient(
		$key,
		[
			'q'       => $query,
			'total'   => $total,
			'counted' => $counted || ( is_array( $prev ) && ! empty( $prev['counted'] ) ),
			'carts'   => is_array( $prev ) && isset( $prev['carts'] ) && is_array( $prev['carts'] ) ? $prev['carts'] : [],
		],
		15 * MINUTE_IN_SECONDS
	);
}

/**
 * Session note when the session counted toward the plan; null otherwise (word-only sessions never count).
 *
 * @return array{q:string,total:int,counted:bool,carts:array}|null
 */
function fw_si_live_get_session_note( string $session ): ?array {
	if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $session ) ) {
		return null;
	}
	$note = get_transient( fw_si_live_session_key( $session ) );
	return ( is_array( $note ) && ! empty( $note['counted'] ) && isset( $note['q'] ) && $note['q'] !== '' ) ? $note : null;
}

/**
 * Results page reached from live search (Enter, See all, media result): record the search there as a
 * normal results-page search, plus a "went to results page" marker on the live side. Once per session.
 *
 * @param string $query Search shown on the results page.
 * @return bool True when this request continued a counted live session.
 */
function fw_si_live_claim_serp_session( string $query ): bool {
	static $claimed = null;
	if ( $claimed !== null ) {
		return $claimed;
	}
	$claimed = false;
	$session = function_exists( 'fw_si_public_query_string' ) ? (string) fw_si_public_query_string( 'fw_ls', '' ) : '';
	$note    = fw_si_live_get_session_note( $session );
	if ( ! $note ) {
		return false;
	}
	delete_transient( fw_si_live_session_key( $session ) );
	// Results page skipped a stop-word-only search: keep the live session as a dropdown session instead.
	if ( function_exists( 'fw_si_is_stop_words_only_query' ) && fw_si_is_stop_words_only_query( $query ) ) {
		if ( function_exists( 'fw_si_analytics_record_search' ) ) {
			fw_si_analytics_record_search( (string) $note['q'], 'live', (int) $note['total'], '', true );
		}
		return false;
	}
	$base = function_exists( 'fw_si_get_search_page_url' ) ? fw_si_get_search_page_url() : '';
	if ( $base === '' ) {
		$base = home_url( '/' );
	}
	if ( function_exists( 'fw_si_analytics_record_marker' ) ) {
		fw_si_analytics_record_marker( $query !== '' ? $query : (string) $note['q'], 'live', $base . FW_SI_ANALYTICS_MARKER_RESULTS_PAGE );
	}
	$claimed = true;
	return true;
}

/**
 * POST action=fw_si_live_end&session=…&outcome=click|abandon|cart[&url=…][&product=…]
 * Sent by the browser when a session ends in the dropdown (or a product is added to the cart).
 * Sessions that continue to the results page are recorded there instead.
 */
function fw_si_ajax_live_end(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public beacon like result-click tracking; data comes from the server-side session note, the request only names the outcome.
	$session = isset( $_POST['session'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['session'] ) ) : '';
	$outcome = isset( $_POST['outcome'] ) ? sanitize_key( wp_unslash( (string) $_POST['outcome'] ) ) : '';
	$url     = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['url'] ) ) : '';
	$product = isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$note = fw_si_live_get_session_note( $session );
	if ( ! $note || ! function_exists( 'fw_si_analytics_record_search' ) ) {
		wp_send_json_success();
	}
	$query = (string) $note['q'];
	$key   = fw_si_live_session_key( $session );

	if ( $outcome === 'cart' ) {
		// Adding to the cart keeps the session open; count each product once per session.
		$carts = isset( $note['carts'] ) && is_array( $note['carts'] ) ? $note['carts'] : [];
		if ( $product > 0 && ! in_array( $product, $carts, true ) && function_exists( 'fw_si_analytics_record_add_to_cart' ) ) {
			fw_si_analytics_record_add_to_cart( $query, 'live', $product );
			$carts[]       = $product;
			$note['carts'] = $carts;
			set_transient( $key, $note, 15 * MINUTE_IN_SECONDS );
		}
		wp_send_json_success();
	}
	if ( ! in_array( $outcome, [ 'click', 'abandon', 'cartend' ], true ) ) {
		wp_send_json_success();
	}
	delete_transient( $key );
	// Added to cart and WooCommerce sent the visitor to the cart: count the add, then close the session.
	if ( $outcome === 'cartend' && $product > 0 && ! in_array( $product, isset( $note['carts'] ) && is_array( $note['carts'] ) ? $note['carts'] : [], true ) && function_exists( 'fw_si_analytics_record_add_to_cart' ) ) {
		fw_si_analytics_record_add_to_cart( $query, 'live', $product );
	}
	fw_si_analytics_record_search( $query, 'live', (int) $note['total'], '', true );
	if ( $outcome === 'click' && $url !== '' && function_exists( 'fw_si_analytics_record_click' ) ) {
		$cart_id = function_exists( 'fw_si_analytics_add_to_cart_id_from_url' ) ? fw_si_analytics_add_to_cart_id_from_url( $url ) : 0;
		if ( $cart_id > 0 && in_array( $cart_id, isset( $note['carts'] ) && is_array( $note['carts'] ) ? $note['carts'] : [], true ) ) {
			// Already counted as added to cart in this session; still a result click.
			$url = remove_query_arg( 'add-to-cart', $url );
		}
		fw_si_analytics_record_click( $query, 'live', $url );
	}
	wp_send_json_success();
}
add_action( 'wp_ajax_fw_si_live_end', 'fw_si_ajax_live_end' );
add_action( 'wp_ajax_nopriv_fw_si_live_end', 'fw_si_ajax_live_end' );

/**
 * @param string $q Query.
 * @return array<string,mixed>
 */
function fw_si_live_empty_preview( string $q ): array {
	return [
		'q'             => $q,
		'completed'     => null,
		'total'         => 0,
		'tabs'          => [],
		'see_all_url'   => '',
		'limit_reached' => false,
		'words'         => [],
		'words_checked' => false,
		'hold'          => false,
	];
}

/**
 * Results-page URL for a query (keeps embed scope and the live session).
 *
 * @param string $q       Query.
 * @param string $scope   Embed id.
 * @param string $session Live session id.
 * @return string
 */
function fw_si_live_results_url( string $q, string $scope, string $session, string $view = '' ): string {
	$base = function_exists( 'fw_si_get_search_page_url' ) ? fw_si_get_search_page_url() : '';
	if ( $base === '' ) {
		$base = home_url( '/' );
	}
	$args = [ 's' => $q ];
	if ( $scope !== '' ) {
		$args['fw_scope'] = $scope;
	}
	if ( $view !== '' && $view !== 'all' ) {
		$args['view'] = $view;
	}
	if ( $session !== '' ) {
		$args['fw_ls'] = $session;
	}
	return add_query_arg( array_map( 'rawurlencode', $args ), $base );
}

/**
 * Whether normalized product text contains a variant option slug (word / numeric boundary).
 */
function fw_si_live_text_has_option_slug( string $haystack_norm, string $slug ): bool {
	$slug = strtolower( trim( $slug ) );
	if ( $slug === '' || $haystack_norm === '' ) {
		return false;
	}
	if ( preg_match( '/^[0-9]+(?:\.[05])?$/', $slug ) ) {
		return (bool) preg_match( '/(?:^|[^0-9.])' . preg_quote( $slug, '/' ) . '(?:[^0-9.]|$)/', $haystack_norm );
	}
	$slug_n = function_exists( 'fw_si_wc_normalize_alias_phrase' ) ? fw_si_wc_normalize_alias_phrase( $slug ) : $slug;
	if ( $slug_n === '' ) {
		return false;
	}
	return (bool) preg_match( '/(?:^| )' . preg_quote( $slug_n, '/' ) . '(?: |$)/', $haystack_norm );
}

/**
 * Hard tier for live Shopping: 0 = full attr match, 1 = partial, 2 = none.
 * Variable: in-stock variation covers every product attribute the search preselected (Buy Now ready).
 * Simple (eBay-style): every option slug named in the query appears in title / short description.
 * Within a tier, original engine score order is kept (a #2 simple full stays above a #6 variable full;
 * either may rise above a #1 partial). Goal: make the buyable match easiest to purchase.
 *
 * @param array<string,mixed> $row Preview product row.
 * @param string              $query Search text used for variation matching.
 */
function fw_si_live_product_attr_tier( array $row, string $query ): int {
	if ( ( $row['kind'] ?? '' ) !== 'product' ) {
		return 2;
	}
	if ( ( $row['cta'] ?? '' ) === 'out_of_stock' || empty( $row['in_stock'] ) ) {
		return 2;
	}
	$wanted = function_exists( 'fw_si_wc_query_variant_option_slugs' )
		? fw_si_wc_query_variant_option_slugs( $query )
		: [];
	if ( ! is_array( $wanted ) || $wanted === [] ) {
		return 2;
	}

	$matrix = isset( $row['var_matrix'] ) && is_array( $row['var_matrix'] ) ? $row['var_matrix'] : null;
	if ( $matrix ) {
		$attrs = isset( $matrix['attributes'] ) && is_array( $matrix['attributes'] ) ? $matrix['attributes'] : [];
		$pre   = isset( $matrix['preselect'] ) && is_array( $matrix['preselect'] ) ? $matrix['preselect'] : [];
		$vars  = isset( $matrix['variations'] ) && is_array( $matrix['variations'] ) ? $matrix['variations'] : [];
		if ( $attrs === [] || $vars === [] ) {
			return 2;
		}
		if ( $pre !== [] && count( $pre ) === count( $attrs ) ) {
			foreach ( $vars as $v ) {
				if ( ! is_array( $v ) || empty( $v['attrs'] ) || ! is_array( $v['attrs'] ) ) {
					continue;
				}
				if ( array_diff_assoc( $pre, $v['attrs'] ) === [] ) {
					return 0;
				}
			}
		}
		if ( $pre !== [] ) {
			return 1;
		}
		return 2;
	}

	// Simple: option tokens from the query must appear in product copy (same purchase-intent tier as variables).
	$hay = (string) ( $row['title'] ?? '' );
	$pid = isset( $row['id'] ) ? (int) $row['id'] : 0;
	if ( $pid > 0 && function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $pid );
		if ( $product && is_callable( [ $product, 'get_short_description' ] ) ) {
			$hay .= ' ' . (string) $product->get_short_description();
		}
	}
	$hay_n = function_exists( 'fw_si_wc_normalize_alias_phrase' )
		? fw_si_wc_normalize_alias_phrase( wp_strip_all_tags( $hay ) )
		: strtolower( wp_strip_all_tags( $hay ) );
	$matched = 0;
	foreach ( $wanted as $slug => $_true ) {
		if ( fw_si_live_text_has_option_slug( $hay_n, (string) $slug ) ) {
			++$matched;
		}
	}
	$need = count( $wanted );
	if ( $matched >= $need && $need > 0 ) {
		return 0;
	}
	if ( $matched > 0 ) {
		return 1;
	}
	return 2;
}

/**
 * Live Shopping reorder: hard tiers full → partial → none, then original score order inside each tier.
 *
 * @param array<int,array<string,mixed>> $items Preview rows (engine score order).
 * @param string                         $query Search text.
 * @return array<int,array<string,mixed>>
 */
function fw_si_live_sort_products_by_attr_tier( array $items, string $query ): array {
	if ( count( $items ) < 2 ) {
		return $items;
	}
	$decorated = [];
	foreach ( $items as $i => $row ) {
		$decorated[] = [
			'tier' => fw_si_live_product_attr_tier( is_array( $row ) ? $row : [], $query ),
			'i'    => $i,
			'row'  => $row,
		];
	}
	usort(
		$decorated,
		static function ( $a, $b ) {
			if ( $a['tier'] === $b['tier'] ) {
				return $a['i'] <=> $b['i'];
			}
			return $a['tier'] <=> $b['tier'];
		}
	);
	$out = [];
	foreach ( $decorated as $d ) {
		$out[] = $d['row'];
	}
	return $out;
}

/**
 * Results-page All tab: same attr-tier promote as Predictive All (e.g. "red shoe size 8").
 * Looks at the first engine hits plus top Shopping products, floats full color/size matches
 * to the front of payload['all'], then keeps the rest in engine order. Skipped when the query
 * names no option slugs. Live preview does its own slice sort and must not call this.
 *
 * @param array<string,mixed> $payload Search payload.
 * @param string              $query   Keyword query used for variation matching.
 * @return array<string,mixed>
 */
function fw_si_serp_promote_attr_matched_in_all( array $payload, string $query ): array {
	$query = trim( $query );
	if ( $query === '' || ! function_exists( 'fw_si_live_product_attr_tier' ) ) {
		return $payload;
	}
	$wanted = function_exists( 'fw_si_wc_query_variant_option_slugs' )
		? fw_si_wc_query_variant_option_slugs( $query )
		: [];
	if ( ! is_array( $wanted ) || $wanted === [] ) {
		return $payload;
	}
	$all = isset( $payload['all'] ) && is_array( $payload['all'] ) ? array_values( $payload['all'] ) : [];
	if ( count( $all ) < 2 ) {
		return $payload;
	}
	$product_list = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : [];
	$seen         = [];
	$candidates   = [];
	foreach ( array_slice( $all, 0, 24 ) as $pid ) {
		$k = (string) $pid;
		if ( isset( $seen[ $k ] ) ) {
			continue;
		}
		$seen[ $k ]   = true;
		$candidates[] = $pid;
	}
	foreach ( array_slice( $product_list, 0, 24 ) as $pid ) {
		$k = (string) $pid;
		if ( isset( $seen[ $k ] ) ) {
			continue;
		}
		$seen[ $k ]   = true;
		$candidates[] = $pid;
	}
	if ( count( $candidates ) < 2 ) {
		return $payload;
	}
	$decorated = [];
	foreach ( $candidates as $i => $pid ) {
		$row = fw_si_live_preview_row( $pid, $payload, $query );
		$decorated[] = [
			'tier' => $row ? fw_si_live_product_attr_tier( $row, $query ) : 2,
			'i'    => $i,
			'pid'  => $pid,
		];
	}
	usort(
		$decorated,
		static function ( $a, $b ) {
			if ( $a['tier'] === $b['tier'] ) {
				return $a['i'] <=> $b['i'];
			}
			return $a['tier'] <=> $b['tier'];
		}
	);
	// Only rewrite All when a stronger match moves ahead of engine order.
	$promoted = [];
	$moved    = false;
	foreach ( $decorated as $j => $d ) {
		$promoted[] = $d['pid'];
		if ( (string) $d['pid'] !== (string) $candidates[ $j ] ) {
			$moved = true;
		}
	}
	if ( ! $moved ) {
		return $payload;
	}
	$front_keys = [];
	foreach ( $promoted as $pid ) {
		$front_keys[ (string) $pid ] = true;
	}
	$rest = [];
	foreach ( $all as $pid ) {
		if ( ! isset( $front_keys[ (string) $pid ] ) ) {
			$rest[] = $pid;
		}
	}
	$payload['all'] = array_merge( $promoted, $rest );
	return $payload;
}

/**
 * Overlay rows from a search payload: products and pages/posts, top $limit each.
 *
 * @param string $q       Query typed.
 * @param array  $payload fw_si_get_search_results() payload.
 * @param int    $limit   Rows per section.
 * @param string $scope   Embed id.
 * @param string $session Live session id.
 * @return array<string,mixed>
 */
function fw_si_live_build_preview( string $q, array $payload, int $limit, string $scope, string $session ): array {
	$out = fw_si_live_empty_preview( $q );
	if ( ! empty( $payload['domain_limit_reached'] ) || ! empty( $payload['live']['limit_reached'] ) ) {
		$out['limit_reached'] = true;
		return $out;
	}
	$completed = isset( $payload['live']['completed'] ) && is_array( $payload['live']['completed'] ) ? $payload['live']['completed'] : null;
	$search_q  = $completed && ! empty( $completed['query'] ) ? (string) $completed['query'] : $q;
	// Same as the results page (see fw_si_render_serp_content_block): after a spelling fix ("spelling") or a fixed
	// word that fits the other words ("partial") the overlay shows the fixed words; "dropped" / "suggest" show what
	// was typed with the words that match nothing crossed out, and "suggest" offers a close fix. Joined words keep
	// what was typed. The session, Analytics and "See all" keep what was typed.
	$out['spell']   = null;
	$match_q        = $search_q;
	$spell_kind     = (string) ( $payload['spell_kind'] ?? '' );
	$spell_fix      = isset( $payload['spell_suggestion'] ) && is_string( $payload['spell_suggestion'] ) ? trim( $payload['spell_suggestion'] ) : '';
	$spell_original = isset( $payload['spell_original'] ) && is_string( $payload['spell_original'] ) && $payload['spell_original'] !== '' ? $payload['spell_original'] : $search_q;
	$fixed          = in_array( $spell_kind, [ 'spelling', 'partial' ], true ) && $spell_fix !== '' && strtolower( $spell_original ) !== strtolower( $spell_fix );
	$left_out       = in_array( $spell_kind, [ 'dropped', 'suggest' ], true ) && ! empty( $payload['spell_dropped'] ) && is_array( $payload['spell_dropped'] );
	if ( $fixed || $left_out ) {
		$words = is_array( $payload['spell_alternatives'] ?? null ) ? $payload['spell_alternatives'] : [];
		if ( $spell_kind === 'suggest' && $spell_fix !== '' ) {
			array_unshift( $words, $spell_fix );
		}
		$alternatives = [];
		foreach ( $words as $alt ) {
			if ( is_string( $alt ) && trim( $alt ) !== '' && count( $alternatives ) < 3 ) {
				$alternatives[] = [
					'word' => $alt,
					'url'  => fw_si_live_results_url( $alt, $scope, '' ),
				];
			}
		}
		// Include spell_dropped for spelling/partial too (~~pink~~ on "pink shot"), not only dropped/suggest.
		// Cue words (cheapest → price_asc; best → buyer_research) stay active — same as results-page heading.
		$spell_keep = function_exists( 'fw_si_cue_intent_keep_words' )
			? fw_si_cue_intent_keep_words( $q, is_array( $payload ) ? $payload : [] )
			: ( function_exists( 'fw_si_sort_intent_keep_words' )
				? fw_si_sort_intent_keep_words( $q, is_array( $payload ) ? $payload : [] )
				: [] );
		$spell_dropped_words = [];
		if ( ! empty( $payload['spell_dropped'] ) && is_array( $payload['spell_dropped'] ) ) {
			foreach ( $payload['spell_dropped'] as $dropped_word ) {
				if ( is_string( $dropped_word ) && $dropped_word !== '' && empty( $spell_keep[ strtolower( $dropped_word ) ] ) ) {
					$spell_dropped_words[] = $dropped_word;
				}
			}
		}
		$out['spell'] = [
			'kind'         => $spell_kind,
			'suggestion'   => $fixed ? $spell_fix : '',
			'original'     => $spell_original,
			'dropped'      => $spell_dropped_words,
			'alternatives' => $alternatives,
		];
		if ( $fixed ) {
			$match_q = $spell_fix;
		}
	}

	// Same tabs, order and visibility rules as the results page; each tab keeps the engine's ranking.
	$tab_labels = [
		'all'       => __( 'All', 'searchus' ),
		'images'    => __( 'Images', 'searchus' ),
		'videos'    => __( 'Videos', 'searchus' ),
		'documents' => __( 'Documents', 'searchus' ),
		'audio'     => __( 'Audio', 'searchus' ),
		'products'  => __( 'Shopping', 'searchus' ),
	];
	$visibility = isset( $payload['tab_visibility'] ) && is_array( $payload['tab_visibility'] ) ? $payload['tab_visibility'] : [];
	$counts     = isset( $payload['live']['counts'] ) && is_array( $payload['live']['counts'] ) ? $payload['live']['counts'] : [];
	$rows_cache = [];
	foreach ( $tab_labels as $tab_id => $label ) {
		$list = isset( $payload[ $tab_id ] ) && is_array( $payload[ $tab_id ] ) ? $payload[ $tab_id ] : [];
		if ( isset( $visibility[ $tab_id ] ) && ! $visibility[ $tab_id ] ) {
			continue;
		}
		if ( $list === [] ) {
			continue;
		}
		$items = [];
		// Shopping + All: look deeper so a full attr match (e.g. "red shoe size 8") outside the
		// first few engine hits can float up. All also pulls Shopping candidates — those matches
		// often rank mid-list on All while they are already near the top of products.
		$look_deeper = ( $tab_id === 'products' || $tab_id === 'all' );
		$slice_n     = $look_deeper ? min( count( $list ), 24 ) : $limit;
		$pids        = array_slice( $list, 0, $slice_n );
		if ( $tab_id === 'all' ) {
			$product_list = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : [];
			$seen         = [];
			foreach ( $pids as $pid ) {
				$seen[ (string) $pid ] = true;
			}
			foreach ( array_slice( $product_list, 0, 24 ) as $pid ) {
				$k = (string) $pid;
				if ( isset( $seen[ $k ] ) ) {
					continue;
				}
				$seen[ $k ] = true;
				$pids[]     = $pid;
			}
		}
		foreach ( $pids as $pid ) {
			$key = (string) $pid;
			if ( ! array_key_exists( $key, $rows_cache ) ) {
				$rows_cache[ $key ] = fw_si_live_preview_row( $pid, $payload, $match_q );
			}
			if ( $rows_cache[ $key ] ) {
				$items[] = $rows_cache[ $key ];
			}
		}
		if ( $items === [] ) {
			continue;
		}
		// Live: hard-tier attr match on Shopping and All (size/color Buy Now ready first).
		if ( $look_deeper ) {
			$items = array_slice( fw_si_live_sort_products_by_attr_tier( $items, $match_q ), 0, $limit );
		}
		$out['tabs'][] = [
			'id'          => $tab_id,
			'label'       => $label,
			'count'       => isset( $counts[ $tab_id ] ) ? (int) $counts[ $tab_id ] : count( $list ),
			'items'       => $items,
			'see_all_url' => fw_si_live_results_url( $search_q, $scope, $session, $tab_id ),
		];
	}

	$ranked       = isset( $payload['live']['words'] ) && is_array( $payload['live']['words'] ) ? $payload['live']['words'] : [];
	$out['words'] = fw_si_live_ranked_suggestions( $q, $ranked, $scope );
	// The service checked which longer words fit the earlier words; an empty list then means none do.
	$out['words_checked'] = ! empty( $payload['live']['words_checked'] );
	$out['hold']  = ! empty( $payload['live']['hold'] );
	$out['completed']   = $completed ? [ 'typed' => (string) $completed['typed'], 'word' => (string) $completed['word'] ] : null;
	$out['total']       = isset( $payload['result_count'] ) ? (int) $payload['result_count'] : 0;
	$out['see_all_url'] = fw_si_live_results_url( $search_q, $scope, $session );
	$out['search_q']    = $search_q;
	return $out;
}

/**
 * Trim a SERP variation matrix for the Predictive Search overlay (ids, attrs, labels, price, image, buy URL).
 *
 * @param array<string,mixed> $matrix From fw_si_wc_build_serp_variation_matrix().
 * @param string              $dest   checkout|cart (Buy Now destination for this overlay).
 * @return array<string,mixed>
 */
function fw_si_live_compact_var_matrix( array $matrix, string $dest ): array {
	$vars = [];
	foreach ( isset( $matrix['variations'] ) && is_array( $matrix['variations'] ) ? $matrix['variations'] : [] as $v ) {
		if ( ! is_array( $v ) || empty( $v['id'] ) || empty( $v['attrs'] ) || ! is_array( $v['attrs'] ) ) {
			continue;
		}
		$price_num = null;
		if ( isset( $v['price'] ) && is_numeric( $v['price'] ) ) {
			$price_num = (float) $v['price'];
		}
		$vars[] = [
			'id'         => (int) $v['id'],
			'attrs'      => $v['attrs'],
			'labels'     => isset( $v['labels'] ) && is_array( $v['labels'] ) ? $v['labels'] : [],
			'price'      => $price_num,
			'price_text' => isset( $v['price_text'] ) ? (string) $v['price_text'] : '',
			'image'      => isset( $v['image'] ) ? esc_url_raw( (string) $v['image'] ) : '',
			'buy_url'    => isset( $v['buy_url'] ) ? esc_url_raw( (string) $v['buy_url'] ) : '',
		];
	}
	$attrs = [];
	foreach ( isset( $matrix['attributes'] ) && is_array( $matrix['attributes'] ) ? $matrix['attributes'] : [] as $adef ) {
		if ( ! is_array( $adef ) || empty( $adef['key'] ) ) {
			continue;
		}
		$attrs[] = [
			'key'   => (string) $adef['key'],
			'label' => isset( $adef['label'] ) ? (string) $adef['label'] : (string) $adef['key'],
		];
	}
	return [
		'product_id'   => isset( $matrix['product_id'] ) ? (int) $matrix['product_id'] : 0,
		'attributes'   => $attrs,
		'variations'   => $vars,
		'preselect'    => isset( $matrix['preselect'] ) && is_array( $matrix['preselect'] ) ? $matrix['preselect'] : [],
		'buy_label'    => isset( $matrix['buy_label'] ) ? (string) $matrix['buy_label'] : __( 'Buy Now', 'searchus' ),
		'choose_label' => isset( $matrix['choose_label'] ) ? (string) $matrix['choose_label'] : __( 'Select Options', 'searchus' ),
		'dest'         => $dest === 'cart' ? 'cart' : 'checkout',
	];
}

/**
 * The one product button for an overlay row, following Ecommerce → WooCommerce:
 * Checkout = Buy Now, Cart = Add to Cart, Off = none. Variable products: when the search names every
 * option (e.g. "red shoes size 7") and that in-stock variation exists, Buy Now / Add to Cart for it,
 * same matching as the results page; otherwise Select Options to the product page with the options
 * the search did name pre-selected (WooCommerce reads attribute_* from the URL).
 *
 * @param WC_Product $product WooCommerce product.
 * @param int        $post_id Product id.
 * @param string     $url     Product page URL.
 * @param string     $query   Search text (variation matching).
 * @return array<string,mixed> cta (buy|cart|options|external|view|out_of_stock), add_id, buy_url, cta_url, cta_label;
 *                             variations may also return url, price, image, var_matrix.
 */
function fw_si_live_product_actions( $product, int $post_id, string $url, string $query = '' ): array {
	$out = [
		'cta'       => 'view',
		'add_id'    => 0,
		'buy_url'   => '',
		'cta_url'   => $url,
		'cta_label' => '',
	];
	$type = (string) $product->get_type();
	// WooCommerce never reports external products as purchasable; only stock gates them.
	if ( ! $product->is_in_stock() || ( ! $product->is_purchasable() && $type !== 'external' ) ) {
		$out['cta'] = 'out_of_stock';
		return $out;
	}
	$dest = (string) fw_si_live_search_settings()['buy_now_destination'];
	if ( $type === 'simple' && $dest === 'checkout' ) {
		$buy_url = function_exists( 'fw_si_wc_get_buy_now_url' ) ? fw_si_wc_get_buy_now_url( $post_id, $product, $dest ) : '';
		if ( $buy_url !== '' ) {
			$out['cta']     = 'buy';
			$out['buy_url'] = $buy_url;
		}
	} elseif ( $type === 'simple' && $dest === 'cart' ) {
		$out['cta']    = 'cart';
		$out['add_id'] = $post_id;
	} elseif ( $type === 'variable' && $dest !== 'off' ) {
		$out['cta'] = 'options';
		$matrix     = function_exists( 'fw_si_wc_build_serp_variation_matrix' )
			? fw_si_wc_build_serp_variation_matrix( $product, $post_id, $query )
			: null;
		$pre        = is_array( $matrix ) && ! empty( $matrix['preselect'] ) ? (array) $matrix['preselect'] : [];
		if ( is_array( $matrix ) ) {
			// Compact matrix for overlay dropdowns (same resolve rules as the results page).
			$out['var_matrix'] = fw_si_live_compact_var_matrix( $matrix, $dest );
		}
		if ( $pre !== [] ) {
			$args = [];
			foreach ( $pre as $key => $slug ) {
				$args[ 'attribute_' . sanitize_title( (string) $key ) ] = (string) $slug;
			}
			$out['url']     = esc_url_raw( add_query_arg( $args, $url ) );
			$out['cta_url'] = $out['url'];
			$match          = null;
			if ( count( $pre ) === count( (array) $matrix['attributes'] ) ) {
				foreach ( (array) $matrix['variations'] as $v ) {
					if ( isset( $v['attrs'] ) && is_array( $v['attrs'] ) && array_diff_assoc( $pre, $v['attrs'] ) === [] ) {
						$match = $v;
						break;
					}
				}
			}
			if ( $match ) {
				$vid = (int) $match['id'];
				if ( $dest === 'checkout' ) {
					$buy_url = function_exists( 'fw_si_wc_get_buy_now_url' ) ? fw_si_wc_get_buy_now_url( $vid, wc_get_product( $vid ), $dest ) : '';
					if ( $buy_url !== '' ) {
						$out['cta']     = 'buy';
						$out['buy_url'] = $buy_url;
					}
				} else {
					$out['cta']    = 'cart';
					$out['add_id'] = $vid;
				}
				if ( $out['cta'] !== 'options' ) {
					if ( ! empty( $match['price_text'] ) ) {
						$out['price'] = html_entity_decode( (string) $match['price_text'], ENT_QUOTES, 'UTF-8' );
					}
					if ( ! empty( $match['image'] ) ) {
						$out['image'] = esc_url_raw( (string) $match['image'] );
					}
				}
			}
		}
	} elseif ( $type === 'external' && method_exists( $product, 'get_product_url' ) && $product->get_product_url() !== '' ) {
		$out['cta']       = 'external';
		$out['cta_url']   = esc_url_raw( (string) $product->get_product_url() );
		$out['cta_label'] = html_entity_decode( wp_strip_all_tags( (string) $product->single_add_to_cart_text() ), ENT_QUOTES, 'UTF-8' );
	}
	return $out;
}

/**
 * One overlay row for a result id (page/post, product or media attachment).
 *
 * @param string|int $pid     Result id from the payload (post id or "media:attachment:ID").
 * @param array      $payload Search payload (titles, urls, hero_images).
 * @param string     $query   Search text (variable products: match the named options).
 * @return array<string,mixed>|null
 */
function fw_si_live_preview_row( $pid, array $payload, string $query = '' ): ?array {
	$titles  = isset( $payload['titles'] ) && is_array( $payload['titles'] ) ? $payload['titles'] : [];
	$urls    = isset( $payload['urls'] ) && is_array( $payload['urls'] ) ? $payload['urls'] : [];
	$heroes  = isset( $payload['hero_images'] ) && is_array( $payload['hero_images'] ) ? $payload['hero_images'] : [];
	$post_id = function_exists( 'fw_si_resolve_post_id' ) ? (int) fw_si_resolve_post_id( $pid ) : (int) $pid;
	if ( $post_id <= 0 ) {
		return null;
	}
	$type  = (string) get_post_type( $post_id );
	$title = isset( $titles[ $pid ] ) && $titles[ $pid ] !== '' ? (string) $titles[ $pid ] : get_the_title( $post_id );
	$url   = isset( $urls[ $pid ] ) && $urls[ $pid ] !== '' ? esc_url_raw( (string) $urls[ $pid ] ) : (string) get_permalink( $post_id );
	$hero  = isset( $heroes[ $pid ] ) ? esc_url_raw( (string) $heroes[ $pid ] ) : '';
	$row   = [
		'id'    => $post_id,
		'kind'  => 'content',
		// Plain text: the browser escapes it, so WordPress entities (&#8211;) would show literally.
		'title' => html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ),
		'url'   => $url,
		'image' => $hero,
		'type'  => '',
	];

	if ( $type === 'product' && function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $post_id );
		if ( $product ) {
			$image_id        = $product->get_image_id();
			$image           = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
			$row['kind']     = 'product';
			$row['image']    = $image ? $image : $hero;
			// Current price only, as on results-page buttons (no crossed-out regular price).
			$row['price']    = $product->get_price() !== '' && function_exists( 'wc_get_price_to_display' )
				? html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) ), ENT_QUOTES, 'UTF-8' )
				: '';
			$row['in_stock'] = $product->is_in_stock();
			return array_merge( $row, fw_si_live_product_actions( $product, $post_id, $url, $query ) );
		}
	}

	if ( $type === 'attachment' ) {
		$mime        = (string) get_post_mime_type( $post_id );
		$row['kind'] = 'media';
		// view = results-page tab whose media viewer opens this file (see fw_media in fw-si-media-modal.js).
		if ( strpos( $mime, 'image/' ) === 0 ) {
			$thumb        = wp_get_attachment_image_url( $post_id, 'thumbnail' );
			$row['image'] = $thumb ? $thumb : $hero;
			$row['type']  = __( 'Image', 'searchus' );
			$row['view']  = 'images';
		} elseif ( strpos( $mime, 'video/' ) === 0 ) {
			$row['type'] = __( 'Video', 'searchus' );
			$row['view'] = 'videos';
		} elseif ( strpos( $mime, 'audio/' ) === 0 ) {
			$row['type'] = __( 'Audio', 'searchus' );
			$row['view'] = 'audio';
		} else {
			$row['type'] = __( 'Document', 'searchus' );
			$row['view'] = 'documents';
		}
		return $row;
	}

	$type_o      = $type !== '' ? get_post_type_object( $type ) : null;
	$row['type'] = $type_o && isset( $type_o->labels->singular_name ) ? (string) $type_o->labels->singular_name : '';
	return $row;
}

/* =========================================================
   FRONT END
========================================================= */

/**
 * Live search colors from SERP > Theme colors, as custom properties on .fw-si-live.
 * The dropdown always needs a solid fill, so it paints with "Search Box / Tiles" (surface),
 * never the SERP background (which may be transparent).
 *
 * @return string Safe CSS (hex values only) or '' when the SERP theme helpers are missing.
 */
function fw_si_live_theme_inline_css(): string {
	if ( ! function_exists( 'fw_si_serp_theme_effective_hex_for_ui' ) || ! function_exists( 'fw_si_serp_mix_hex' )
		|| ! function_exists( 'fw_si_serp_ensure_contrast' ) ) {
		return '';
	}
	$hex = function ( string $key ): string {
		return fw_si_serp_theme_effective_hex_for_ui( $key );
	};
	$surface = $hex( 'surface' );
	$accent  = $hex( 'accent' );
	$link    = fw_si_serp_ensure_contrast( $hex( 'link' ), $surface, 4.5 );
	$vars    = [
		'text'         => fw_si_serp_ensure_contrast( $hex( 'primary' ), $surface, 4.5 ),
		'muted'        => fw_si_serp_ensure_contrast( $hex( 'secondary' ), $surface, 3.0 ),
		'link'         => $link,
		'accent'       => $accent,
		'accent-hover' => fw_si_serp_mix_hex( $accent, '#000000', 0.15 ),
		'highlight'    => fw_si_serp_mix_hex( $accent, $surface, 0.9 ),
		'surface'      => $surface,
		'border'       => $hex( 'border' ),
		'btn-text'     => $hex( 'btn_text' ),
		'btn-muted'    => $hex( 'btn_muted' ),
		'synonym'      => fw_si_serp_ensure_contrast( $hex( 'synonym' ), $surface, 3.0 ),
	];
	$lines = '';
	foreach ( $vars as $name => $value ) {
		$value = fw_si_sanitize_serp_theme_hex( $value );
		if ( $value !== '' ) {
			$lines .= '--fw-si-live-' . $name . ':' . $value . ';';
		}
	}
	return $lines !== '' ? '.fw-si-live,.fw-si-live-overlay{' . $lines . '}' : '';
}

/**
 * Enqueue the overlay on every front-end page when live search is on.
 */
function fw_si_live_enqueue_assets(): void {
	if ( is_admin() || ! fw_si_live_search_enabled() ) {
		return;
	}
	$dir = defined( 'FW_SI_PLUGIN_DIR' ) ? FW_SI_PLUGIN_DIR : dirname( __DIR__ );
	$js  = '/serp/js/fw-si-live-search.js';
	$css = '/serp/css/fw-si-live-search.css';
	if ( ! file_exists( $dir . $js ) ) {
		return;
	}
	$base_url = plugins_url( '', $dir . '/fw-search-indexer.php' );
	wp_enqueue_style( 'fw-si-live-search', $base_url . $css, [], (string) filemtime( $dir . $css ) );
	$theme_css = fw_si_live_theme_inline_css();
	if ( $theme_css !== '' ) {
		wp_add_inline_style( 'fw-si-live-search', $theme_css );
	}
	wp_enqueue_script( 'fw-si-live-search', $base_url . $js, [], (string) filemtime( $dir . $js ), true );

	$settings  = fw_si_live_search_settings();
	$on_serp   = false;
	if ( function_exists( 'fw_si_get_search_page_id' ) ) {
		$page_id = (int) fw_si_get_search_page_id();
		// With ?s= the results page is not is_page() (the search is kept out of the main query), but it stays the queried object.
		$on_serp = ( $page_id > 0 && ( is_page( $page_id ) || get_queried_object_id() === $page_id ) ) || is_search()
			|| ! empty( $GLOBALS['fw_si_serving_404_recovery'] );
	}
	// Attribution comes from the service (stored from its last response); the plugin adds none of its own.
	$branding       = '';
	$branding_place = 'footer';
	if ( function_exists( 'fw_si_service_attribution_ensure' ) ) {
		$attrib         = fw_si_service_attribution_ensure();
		$branding       = function_exists( 'fw_si_serp_api0_link_kses' ) ? wp_kses( $attrib['live'], fw_si_serp_api0_link_kses() ) : wp_kses_post( $attrib['live'] );
		$branding_place = $attrib['live_place'];
	}
	$scopes = [];
	foreach ( function_exists( 'fw_si_get_search_embeds' ) ? fw_si_get_search_embeds() : [] as $embed ) {
		if ( is_array( $embed ) && ! empty( $embed['id'] ) ) {
			$scopes[ (string) $embed['id'] ] = fw_si_live_scope_columns( (string) $embed['id'] );
		}
	}
	$vocab_scopes = fw_si_live_vocab_scopes();
	// Word list downloaded for other limits (plugin update, category tree changed): download it again.
	if ( (string) get_option( FW_SI_OPTION_LIVE_VOCAB_VERSION, '' ) !== '' ) {
		$stored_sig = get_option( FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG, null );
		if ( $stored_sig === null ) {
			// Word list stored before its limits were kept separately: read them from the list once.
			$stored_vocab = fw_si_live_get_vocab();
			$stored_sig   = (string) ( $stored_vocab['scope_sig'] ?? '' );
			update_option( FW_SI_OPTION_LIVE_VOCAB_SCOPE_SIG, $stored_sig, true );
		}
		if ( (string) $stored_sig !== $vocab_scopes['sig'] ) {
			fw_si_live_schedule_vocab_refresh( 5 );
		}
	}
	wp_localize_script(
		'fw-si-live-search',
		'fwSiLive',
		[
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'wordsUrl'     => add_query_arg(
				[
					'action' => 'fw_si_live_words',
					'v'      => fw_si_live_words_version(),
				],
				admin_url( 'admin-ajax.php' )
			),
			'resultsUrl'   => function_exists( 'fw_si_get_search_page_url' ) && fw_si_get_search_page_url() !== '' ? fw_si_get_search_page_url() : home_url( '/' ),
			'previewCount' => (int) $settings['preview_count'],
			// Busts in-tab visitCache + browser GET cache when the index/word list changes.
			'previewVersion' => fw_si_live_words_version(),
			'suggestCount' => (int) $settings['suggestion_count'],
			'serpMode'     => (string) $settings['serp_mode'],
			'onSerp'       => $on_serp ? 1 : 0,
			// This page's search: themes put it back in their search boxes, and it isn't something the visitor typed.
			'currentQuery' => (string) get_search_query( false ),
			// Smart 404 recovery reuses the results template but never updates as the visitor types.
			'serpRecovery' => ! empty( $GLOBALS['fw_si_serving_404_recovery'] ) ? 1 : 0,
			'siteName'     => (string) get_bloginfo( 'name', 'display' ),
			'headerLevel'  => (string) $settings['header_level'],
			'bodyLevel'    => (string) $settings['body_level'],
			'headerSelector' => (string) $settings['header_selector'],
			'analytics'    => function_exists( 'fw_si_analytics_click_recording_allowed' ) && fw_si_analytics_click_recording_allowed( 'live' ) ? 1 : 0,
			'browserMax'   => fw_si_live_browser_word_max(),
			'scopes'       => (object) $scopes,
			'scopeKeys'    => (object) $vocab_scopes['embeds'],
			'stopWords'    => fw_si_live_stop_words(),
			'wc'           => class_exists( 'WC_AJAX' ) ? [
				'addUrl'        => WC_AJAX::get_endpoint( 'add_to_cart' ),
				'cartUrl'       => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
				'redirectToCart' => get_option( 'woocommerce_cart_redirect_after_add' ) === 'yes' ? 1 : 0,
			] : null,
			'branding'     => $branding,
			'brandingPlace' => $branding_place,
			'i18n'         => [
				'placeholder' => __( 'Search…', 'searchus' ),
				'tabs'        => __( 'Result types', 'searchus' ),
				'suggestedWords' => __( 'Suggested Words:', 'searchus' ),
				'otherSuggestedWords' => __( 'Other Suggested Words:', 'searchus' ),
				/* translators: %s: number of results */
				'seeAll'      => __( 'See all %s results', 'searchus' ),
				'seeAllNone'  => __( 'Search for this', 'searchus' ),
				/* translators: %s: what the visitor typed */
				'noResults'   => __( 'No results for “%s”.', 'searchus' ),
				/* translators: %s: what the visitor typed, e.g. "and" */
				'tooCommon'   => __( '“%s” is too common to search on its own. Keep typing.', 'searchus' ),
				'keepTyping'  => __( 'Keep typing, or pick a suggested word.', 'searchus' ),
				'keepTypingLetter' => __( 'Keep typing…', 'searchus' ),
				'outOfStock'  => __( 'Out of stock', 'searchus' ),
				'addToCart'   => __( 'Add to Cart', 'searchus' ),
				'adding'      => __( 'Adding…', 'searchus' ),
				'added'       => __( 'Added', 'searchus' ),
				'viewCart'    => __( 'View cart', 'searchus' ),
				'buyNow'      => __( 'Buy Now', 'searchus' ),
				'options'     => __( 'Select Options', 'searchus' ),
				/* translators: %s: attribute name (Color, Size) */
				'selectAttr'  => __( 'Select %s', 'searchus' ),
				'close'       => __( 'Close search', 'searchus' ),
				'clear'       => __( 'Clear', 'searchus' ),
				'clearSearch' => __( 'Clear search', 'searchus' ),
				'search'      => __( 'Search', 'searchus' ),
				'limit'       => __( 'Predictive results are paused. Press Enter to search.', 'searchus' ),
				'showingFor'  => __( 'Showing Results For:', 'searchus' ),
				/* translators: %s: search term the visitor typed, which found nothing (the results shown are for a corrected spelling) */
				'noResultsFor' => __( 'No results for %s.', 'searchus' ),
				'noResultsWord' => __( '(no results)', 'searchus' ),
				/* translators: %s: one to three other search words the visitor may have meant (links) */
				'didYouMean'   => __( 'Did you mean %s?', 'searchus' ),
				/* translators: 1, 2: other search words the visitor may have meant (links) */
				'orTwo'        => __( '%1$s or %2$s', 'searchus' ),
				/* translators: 1, 2, 3: other search words the visitor may have meant (links) */
				'orThree'      => __( '%1$s, %2$s or %3$s', 'searchus' ),
				/* translators: %s: what the visitor typed */
				'searchFor'   => __( 'Search for “%s”', 'searchus' ),
				'updating'    => __( 'Updating results…', 'searchus' ),
				/* translators: %s: the search the results now show */
				'updated'     => __( 'Results updated for “%s”.', 'searchus' ),
				'updateFailed' => __( 'Couldn’t update the results. Press Enter to search.', 'searchus' ),
				/* translators: %s: search query */
				'serpTitle'   => __( 'Search results for %s', 'searchus' ),
			],
		]
	);
}
add_action( 'wp_enqueue_scripts', 'fw_si_live_enqueue_assets', 30 );
