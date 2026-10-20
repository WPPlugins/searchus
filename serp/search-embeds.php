<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Search Embeds: named shortcodes that scope search to selected content types,
 * media types (crawl-granular), and product categories.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option key for saved embed definitions. */
const FW_SI_OPTION_SEARCH_EMBEDS = 'fw_si_search_embeds';

/**
 * Media type slugs offered on embeds (aligned with crawl media types; pdf ≠ document).
 *
 * @return string[]
 */
function fw_si_search_embed_media_type_slugs(): array {
	return [ 'image', 'pdf', 'document', 'video', 'audio', 'embed' ];
}

/**
 * Labels for embed media types (admin + summaries).
 *
 * @return array<string,string>
 */
function fw_si_search_embed_media_type_labels(): array {
	return [
		'image'    => __( 'Images', 'searchus' ),
		'pdf'      => __( 'PDFs', 'searchus' ),
		'document' => __( 'Documents', 'searchus' ),
		'video'    => __( 'Video files', 'searchus' ),
		'audio'    => __( 'Audio', 'searchus' ),
		'embed'    => __( 'Video embeds', 'searchus' ),
	];
}

/**
 * Media types currently enabled for crawl/indexing (intersection with embed slugs).
 *
 * @return string[]
 */
function fw_si_search_embed_crawl_enabled_media_types(): array {
	$enabled_media = (bool) get_option( 'fw_si_enable_media', true );
	if ( ! $enabled_media ) {
		return [];
	}
	$allowed = get_option( 'fw_si_enabled_media_types', [] );
	if ( ! is_array( $allowed ) || empty( $allowed ) ) {
		$allowed = function_exists( 'fw_si_media_types' ) ? fw_si_media_types() : fw_si_search_embed_media_type_slugs();
	}
	$slugs = fw_si_search_embed_media_type_slugs();
	$out   = [];
	foreach ( $allowed as $t ) {
		$t = sanitize_key( (string) $t );
		if ( $t !== '' && in_array( $t, $slugs, true ) ) {
			$out[] = $t;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Default empty embed shape.
 *
 * @return array<string,mixed>
 */
function fw_si_search_embed_defaults(): array {
	return [
		'id'              => '',
		'label'           => '',
		'include_all'     => true,
		'include_pages'   => false,
		'include_posts'   => false,
		'include_products'=> false,
		'include_media'   => false,
		'media_types'     => [],
		'product_cat_ids' => [],
		'scenario'        => '',
		'post_types'      => [],
		'include_media_parents' => false,
		'placeholder'     => '',
		'button_label'    => '',
		// Missing on embeds saved before levels existed, which always had full Predictive Search.
		// The admin builder saves an explicit level and starts new embeds at 'off'.
		'live'            => 'full',
	];
}

/**
 * Predictive Search level for an embed: off | words | full.
 * Legacy values: 'on' (and anything unrecognised, including a missing value) meant full.
 *
 * @param mixed $value Saved or shortcode value.
 */
function fw_si_search_embed_live_level( $value ): string {
	$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
	if ( in_array( $value, [ 'off', '0', 'no', 'false' ], true ) ) {
		return 'off';
	}
	if ( $value === 'words' ) {
		return 'words';
	}
	return 'full';
}

/**
 * @return array<int,array<string,mixed>>
 */
function fw_si_get_search_embeds(): array {
	$raw = get_option( FW_SI_OPTION_SEARCH_EMBEDS, [] );
	if ( is_string( $raw ) && $raw !== '' ) {
		$decoded = json_decode( $raw, true );
		$raw     = is_array( $decoded ) ? $decoded : [];
	}
	if ( ! is_array( $raw ) ) {
		return [];
	}
	$out = [];
	foreach ( $raw as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$clean = fw_si_sanitize_search_embed_row( $row );
		if ( $clean['id'] !== '' ) {
			$out[] = $clean;
		}
	}
	return $out;
}

/**
 * @param string $id Embed scope id.
 * @return array<string,mixed>|null
 */
function fw_si_get_search_embed( string $id ): ?array {
	$id = sanitize_key( $id );
	if ( $id === '' ) {
		return null;
	}
	foreach ( fw_si_get_search_embeds() as $embed ) {
		if ( isset( $embed['id'] ) && (string) $embed['id'] === $id ) {
			return $embed;
		}
	}
	return null;
}

/**
 * Active embed for the current request (query arg fw_scope).
 *
 * @return array<string,mixed>|null
 */
function fw_si_get_active_search_embed(): ?array {
	$scope = '';
	if ( function_exists( 'fw_si_public_query_string' ) ) {
		$scope = fw_si_public_query_string( 'fw_scope', '' );
	} else {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$scope = isset( $_GET['fw_scope'] ) ? sanitize_key( wp_unslash( (string) $_GET['fw_scope'] ) ) : '';
	}
	if ( $scope === '' ) {
		return null;
	}
	return fw_si_get_search_embed( $scope );
}

/**
 * Sanitize one embed definition.
 *
 * @param array<string,mixed> $row Raw row.
 * @return array<string,mixed>
 */
function fw_si_sanitize_search_embed_row( array $row ): array {
	$d     = fw_si_search_embed_defaults();
	$label = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
	$id    = isset( $row['id'] ) ? sanitize_key( (string) $row['id'] ) : '';
	if ( $id === '' && $label !== '' ) {
		$id = sanitize_key( sanitize_title( $label ) );
	}
	if ( $id === '' ) {
		$id = 'embed-' . substr( md5( wp_json_encode( $row ) . microtime( true ) ), 0, 8 );
	}
	// Keep id short and URL-safe.
	$id = substr( preg_replace( '/[^a-z0-9\-_]/', '', $id ), 0, 64 );
	if ( $id === '' ) {
		$id = 'embed';
	}

	$include_all      = ! empty( $row['include_all'] );
	$include_pages    = ! empty( $row['include_pages'] );
	$include_posts    = ! empty( $row['include_posts'] );
	$include_products = ! empty( $row['include_products'] );
	$include_media    = ! empty( $row['include_media'] );

	if ( $include_all ) {
		$include_pages    = false;
		$include_posts    = false;
		$include_products = false;
		$include_media    = false;
	} elseif ( ! $include_pages && ! $include_posts && ! $include_products && ! $include_media ) {
		// Nothing selected → treat as all (avoid empty shortcodes).
		$include_all = true;
	}

	$media_types = [];
	if ( $include_media && ! $include_all ) {
		$allowed = fw_si_search_embed_crawl_enabled_media_types();
		$raw_mt  = isset( $row['media_types'] ) && is_array( $row['media_types'] ) ? $row['media_types'] : [];
		foreach ( $raw_mt as $mt ) {
			$mt = sanitize_key( (string) $mt );
			if ( $mt !== '' && in_array( $mt, $allowed, true ) ) {
				$media_types[] = $mt;
			}
		}
		$media_types = array_values( array_unique( $media_types ) );
		// Media on but no subtypes → all crawl-enabled media.
		if ( empty( $media_types ) ) {
			$media_types = $allowed;
		}
	}

	$cat_ids = [];
	if ( $include_products && ! $include_all ) {
		$raw_cats = isset( $row['product_cat_ids'] ) && is_array( $row['product_cat_ids'] ) ? $row['product_cat_ids'] : [];
		foreach ( $raw_cats as $cid ) {
			$cid = (int) $cid;
			if ( $cid > 0 ) {
				$cat_ids[] = $cid;
			}
		}
		$cat_ids = array_values( array_unique( $cat_ids ) );
	}

	$placeholder  = isset( $row['placeholder'] ) ? sanitize_text_field( (string) $row['placeholder'] ) : '';
	$button_label = isset( $row['button_label'] ) ? sanitize_text_field( (string) $row['button_label'] ) : '';
	$scenario     = isset( $row['scenario'] ) ? sanitize_title( (string) $row['scenario'] ) : '';
	$post_types   = [];
	if ( isset( $row['post_types'] ) && is_array( $row['post_types'] ) ) {
		foreach ( $row['post_types'] as $post_type ) {
			$post_type = sanitize_key( (string) $post_type );
			if ( $post_type !== '' ) {
				$post_types[] = $post_type;
			}
		}
		$post_types = array_values( array_unique( $post_types ) );
	}
	if ( $label === '' ) {
		$label = $id;
	}

	return [
		'id'               => $id,
		'label'            => $label,
		'include_all'      => (bool) $include_all,
		'include_pages'    => (bool) $include_pages,
		'include_posts'    => (bool) $include_posts,
		'include_products' => (bool) $include_products,
		'include_media'    => (bool) $include_media,
		'media_types'      => $media_types,
		'product_cat_ids'  => $cat_ids,
		'scenario'         => $scenario,
		'post_types'       => $post_types,
		'include_media_parents' => ! empty( $row['include_media_parents'] ),
		'placeholder'      => $placeholder,
		'button_label'     => $button_label,
		// Predictive Search in this box (when on under SERP > Predictive Search): off = plain search form.
		'live'             => fw_si_search_embed_live_level( $row['live'] ?? $d['live'] ),
	];
}

/**
 * Build the API-side filter contract for an embed.
 *
 * These filters are applied before candidate and SERP caps. The existing PHP
 * payload filter remains as a defensive compatibility fallback for older APIs.
 *
 * @param array<string,mixed>|null $embed Embed definition.
 * @return array<string,mixed>
 */
function fw_si_search_embed_api_filters( ?array $embed ): array {
	if ( $embed === null || ! empty( $embed['include_all'] ) ) {
		return [];
	}

	$post_types = isset( $embed['post_types'] ) && is_array( $embed['post_types'] )
		? $embed['post_types']
		: [];
	if ( empty( $post_types ) ) {
		if ( ! empty( $embed['include_pages'] ) ) {
			$post_types[] = 'page';
		}
		if ( ! empty( $embed['include_posts'] ) ) {
			$post_types[] = 'post';
		}
		if ( ! empty( $embed['include_products'] ) ) {
			$post_types[] = 'product';
		}
	}

	$filters = [];
	if ( ! empty( $post_types ) ) {
		$filters['post_types'] = array_values( array_unique( array_map( 'sanitize_key', $post_types ) ) );
	}
	if ( ! empty( $embed['include_media'] ) ) {
		$filters['media_types'] = isset( $embed['media_types'] ) && is_array( $embed['media_types'] )
			? array_values( array_unique( array_map( 'sanitize_key', $embed['media_types'] ) ) )
			: [];
	}
	if ( ! empty( $embed['scenario'] ) ) {
		$filters['scenario'] = sanitize_title( (string) $embed['scenario'] );
	}
	if ( ! empty( $embed['include_media_parents'] ) ) {
		$filters['include_media_parents'] = true;
	}
	return $filters;
}

/**
 * Previous embeds option as a JSON string (for keep-on-bad-input).
 *
 * @return string
 */
function fw_si_search_embeds_previous_json(): string {
	$prev = get_option( FW_SI_OPTION_SEARCH_EMBEDS, [] );
	if ( is_string( $prev ) ) {
		return $prev !== '' ? $prev : '[]';
	}
	if ( is_array( $prev ) && $prev !== [] ) {
		$enc = wp_json_encode( $prev );
		return is_string( $enc ) ? $enc : '[]';
	}
	return '[]';
}

/**
 * How many embeds are stored in a raw or decoded option value.
 *
 * @param mixed $raw Option or sanitized payload.
 * @return int
 */
function fw_si_search_embeds_count_raw( $raw ): int {
	if ( is_string( $raw ) && $raw !== '' ) {
		$decoded = json_decode( $raw, true );
		$raw     = is_array( $decoded ) ? $decoded : [];
	}
	if ( ! is_array( $raw ) ) {
		return 0;
	}
	$n = 0;
	foreach ( $raw as $row ) {
		if ( is_array( $row ) && ! empty( $row['id'] ) ) {
			++$n;
		}
	}
	return $n;
}

/**
 * Sanitize embeds option (array or JSON string from admin form).
 * Returns a JSON string so register_setting type "string" + options.php stay aligned.
 *
 * @param mixed $value Raw option.
 * @return string JSON array of embeds.
 */
function fw_si_sanitize_search_embeds( $value ): string {
	// When the field is omitted from a large POST (max_input_vars / locked UI), keep previous list.
	if ( function_exists( 'fw_si_settings_post_has' ) && function_exists( 'fw_si_settings_option_page' )
		&& fw_si_settings_option_page() === 'fw_si_settings'
		&& ! fw_si_settings_post_has( FW_SI_OPTION_SEARCH_EMBEDS ) ) {
		return fw_si_search_embeds_previous_json();
	}

	if ( is_string( $value ) ) {
		$value = trim( wp_unslash( $value ) );
		if ( $value === '' ) {
			// Empty string is almost always truncation / form glitch — never wipe a non-empty list.
			$prev_json = fw_si_search_embeds_previous_json();
			return fw_si_search_embeds_count_raw( $prev_json ) > 0 ? $prev_json : '[]';
		}
		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) ) {
			// Corrupt / truncated JSON must not replace a good list with [].
			return fw_si_search_embeds_previous_json();
		}
		$value = $decoded;
	}
	if ( ! is_array( $value ) ) {
		return fw_si_search_embeds_previous_json();
	}

	$out  = [];
	$seen = [];
	foreach ( $value as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$clean = fw_si_sanitize_search_embed_row( $row );
		$id    = $clean['id'];
		// Deduplicate ids.
		$base = $id;
		$n    = 2;
		while ( isset( $seen[ $id ] ) ) {
			$id = substr( $base, 0, 56 ) . '-' . $n;
			$n++;
		}
		$clean['id'] = $id;
		$seen[ $id ] = true;
		$out[]       = $clean;
		if ( count( $out ) >= 50 ) {
			break;
		}
	}

	// Intentionally empty list only allowed when POST proves the field was sent as [].
	// If previously non-empty and new is empty, keep previous unless an explicit wipe flag is set
	// (admin list delete-all then Save posts [] intentionally — allow that when count matches client intent).
	// Default: refuse accidental empty overwrite of a non-empty store.
	if ( $out === [] && fw_si_search_embeds_count_raw( get_option( FW_SI_OPTION_SEARCH_EMBEDS, [] ) ) > 0 ) {
		// Allow wipe only with explicit admin flag (Search Embeds → remove every row + Save posts []).
		$settings_nonce = isset( $_POST['_wpnonce'] )
			? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) )
			: '';
		if ( ! wp_verify_nonce( $settings_nonce, 'fw_si_settings-options' ) ) {
			return fw_si_search_embeds_previous_json();
		}
		$allow_empty = isset( $_POST['fw_si_search_embeds_allow_empty'] )
			&& sanitize_text_field( wp_unslash( $_POST['fw_si_search_embeds_allow_empty'] ) ) === '1';
		if ( ! $allow_empty ) {
			return fw_si_search_embeds_previous_json();
		}
	}

	$enc = wp_json_encode( $out );
	return is_string( $enc ) ? $enc : '[]';
}

/**
 * Expand product_cat IDs to include descendants.
 *
 * @param int[] $ids Term IDs.
 * @return int[]
 */
function fw_si_search_embed_expand_product_cat_ids( array $ids ): array {
	$out = [];
	foreach ( $ids as $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			continue;
		}
		$out[] = $id;
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			continue;
		}
		$children = get_term_children( $id, 'product_cat' );
		if ( ! is_wp_error( $children ) && is_array( $children ) ) {
			foreach ( $children as $cid ) {
				$out[] = (int) $cid;
			}
		}
	}
	return array_values( array_unique( array_filter( $out ) ) );
}

/**
 * Whether payload list contains id (int/string tolerant).
 *
 * @param array $list Payload id list.
 * @param mixed $id   Result id.
 */
function fw_si_search_embed_id_in_list( array $list, $id ): bool {
	foreach ( $list as $item ) {
		if ( $item === $id || (string) $item === (string) $id ) {
			return true;
		}
	}
	return false;
}

/**
 * Resolve media subtype for a result id from payload buckets + result_meta.
 *
 * @param mixed $id      Result id.
 * @param array $payload Search payload.
 * @return string One of image|pdf|document|video|audio|embed|''
 */
function fw_si_search_embed_media_type_for_id( $id, array $payload ): string {
	$meta_map = isset( $payload['result_meta'] ) && is_array( $payload['result_meta'] ) ? $payload['result_meta'] : [];
	$meta     = null;
	if ( isset( $meta_map[ $id ] ) && is_array( $meta_map[ $id ] ) ) {
		$meta = $meta_map[ $id ];
	} elseif ( isset( $meta_map[ (string) $id ] ) && is_array( $meta_map[ (string) $id ] ) ) {
		$meta = $meta_map[ (string) $id ];
	} elseif ( is_numeric( $id ) && isset( $meta_map[ (int) $id ] ) && is_array( $meta_map[ (int) $id ] ) ) {
		$meta = $meta_map[ (int) $id ];
	}
	if ( is_array( $meta ) ) {
		$mt = (string) ( $meta['media_type'] ?? $meta['type'] ?? '' );
		if ( $mt === '' && isset( $meta['meta'] ) && is_array( $meta['meta'] ) ) {
			$mt = (string) ( $meta['meta']['media_type'] ?? $meta['meta']['type'] ?? '' );
		}
		$mt = sanitize_key( $mt );
		if ( in_array( $mt, fw_si_search_embed_media_type_slugs(), true ) ) {
			return $mt;
		}
	}

	$images    = isset( $payload['images'] ) && is_array( $payload['images'] ) ? $payload['images'] : [];
	$videos    = isset( $payload['videos'] ) && is_array( $payload['videos'] ) ? $payload['videos'] : [];
	$documents = isset( $payload['documents'] ) && is_array( $payload['documents'] ) ? $payload['documents'] : [];
	$audio     = isset( $payload['audio'] ) && is_array( $payload['audio'] ) ? $payload['audio'] : [];

	if ( fw_si_search_embed_id_in_list( $images, $id ) ) {
		return 'image';
	}
	if ( fw_si_search_embed_id_in_list( $videos, $id ) ) {
		return 'video';
	}
	if ( fw_si_search_embed_id_in_list( $audio, $id ) ) {
		return 'audio';
	}
	if ( fw_si_search_embed_id_in_list( $documents, $id ) ) {
		return 'document'; // unknown pdf vs document: prefer document; refine via meta when present
	}
	return '';
}

/**
 * Whether result id should be kept under embed scope.
 *
 * @param mixed               $id      Result id.
 * @param array               $payload Full payload (for media typing).
 * @param array<string,mixed> $embed   Embed definition.
 */
function fw_si_search_embed_id_allowed( $id, array $payload, array $embed ): bool {
	if ( ! empty( $embed['include_all'] ) ) {
		return true;
	}

	$products = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : [];
	$content  = isset( $payload['content'] ) && is_array( $payload['content'] ) ? $payload['content'] : [];
	$images   = isset( $payload['images'] ) && is_array( $payload['images'] ) ? $payload['images'] : [];
	$videos   = isset( $payload['videos'] ) && is_array( $payload['videos'] ) ? $payload['videos'] : [];
	$docs     = isset( $payload['documents'] ) && is_array( $payload['documents'] ) ? $payload['documents'] : [];
	$audio    = isset( $payload['audio'] ) && is_array( $payload['audio'] ) ? $payload['audio'] : [];
	$media    = isset( $payload['media'] ) && is_array( $payload['media'] ) ? $payload['media'] : [];

	$is_product = fw_si_search_embed_id_in_list( $products, $id );
	$is_media   = fw_si_search_embed_id_in_list( $media, $id )
		|| fw_si_search_embed_id_in_list( $images, $id )
		|| fw_si_search_embed_id_in_list( $videos, $id )
		|| fw_si_search_embed_id_in_list( $docs, $id )
		|| fw_si_search_embed_id_in_list( $audio, $id );
	$is_content = fw_si_search_embed_id_in_list( $content, $id );

	if ( $is_product ) {
		if ( empty( $embed['include_products'] ) ) {
			return false;
		}
		$cats = isset( $embed['product_cat_ids'] ) && is_array( $embed['product_cat_ids'] ) ? $embed['product_cat_ids'] : [];
		if ( empty( $cats ) ) {
			return true;
		}
		$post_id = function_exists( 'fw_si_resolve_post_id' ) ? fw_si_resolve_post_id( $id ) : ( is_numeric( $id ) ? (int) $id : 0 );
		if ( ! $post_id ) {
			return false;
		}
		$expanded = fw_si_search_embed_expand_product_cat_ids( $cats );
		return has_term( $expanded, 'product_cat', $post_id );
	}

	if ( $is_media ) {
		if ( empty( $embed['include_media'] ) ) {
			return false;
		}
		$allowed_mt = isset( $embed['media_types'] ) && is_array( $embed['media_types'] ) ? $embed['media_types'] : [];
		if ( empty( $allowed_mt ) ) {
			return true;
		}
		$mt = fw_si_search_embed_media_type_for_id( $id, $payload );
		if ( $mt === '' ) {
			// Unknown media subtype: keep if any media subtype allowed.
			return ! empty( $allowed_mt );
		}
		if ( $mt === 'embed' && in_array( 'video', $allowed_mt, true ) && ! in_array( 'embed', $allowed_mt, true ) ) {
			// Embeds often live in videos tab; only include if embed explicitly allowed or left out of crawl list.
			return false;
		}
		return in_array( $mt, $allowed_mt, true );
	}

	if ( $is_content ) {
		$post_id = function_exists( 'fw_si_resolve_post_id' ) ? fw_si_resolve_post_id( $id ) : ( is_numeric( $id ) ? (int) $id : 0 );
		$pt      = $post_id ? get_post_type( $post_id ) : '';
		if ( $pt === 'page' ) {
			return ! empty( $embed['include_pages'] );
		}
		if ( $pt === 'post' ) {
			return ! empty( $embed['include_posts'] );
		}
		// Other content CPTs: allow if pages or posts selected (generous).
		return ! empty( $embed['include_pages'] ) || ! empty( $embed['include_posts'] );
	}

	return false;
}

/**
 * Filter a payload list of ids by embed scope.
 *
 * @param array               $ids     Id list.
 * @param array               $payload Full payload.
 * @param array<string,mixed> $embed   Embed.
 * @return array
 */
function fw_si_search_embed_filter_id_list( array $ids, array $payload, array $embed ): array {
	$out = [];
	foreach ( $ids as $id ) {
		if ( fw_si_search_embed_id_allowed( $id, $payload, $embed ) ) {
			$out[] = $id;
		}
	}
	return $out;
}

/**
 * Whether embed is scoped to products only (no pages/posts/media).
 *
 * @param array<string,mixed> $embed Embed.
 * @return bool
 */
function fw_si_search_embed_is_products_only( array $embed ): bool {
	if ( ! empty( $embed['include_all'] ) ) {
		return false;
	}
	return ! empty( $embed['include_products'] )
		&& empty( $embed['include_pages'] )
		&& empty( $embed['include_posts'] )
		&& empty( $embed['include_media'] );
}

/**
 * Preferred default SERP view for an active embed.
 *
 * @param array<string,mixed> $embed Embed.
 * @return string View slug.
 */
function fw_si_search_embed_default_view( array $embed ): string {
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		return 'products';
	}
	if ( empty( $embed['include_all'] ) && ! empty( $embed['include_media'] )
		&& empty( $embed['include_pages'] ) && empty( $embed['include_posts'] ) && empty( $embed['include_products'] ) ) {
		$mts = isset( $embed['media_types'] ) && is_array( $embed['media_types'] ) ? $embed['media_types'] : [];
		if ( count( $mts ) === 1 ) {
			$map = [
				'image'    => 'images',
				'video'    => 'videos',
				'embed'    => 'videos',
				'pdf'      => 'documents',
				'document' => 'documents',
				'audio'    => 'audio',
			];
			$one = (string) $mts[0];
			if ( isset( $map[ $one ] ) ) {
				return $map[ $one ];
			}
		}
		return 'images';
	}
	return 'all';
}

/**
 * SERP page title for a scoped embed.
 *
 * Prefer the embed display name (e.g. "Products Search"); fall back by type.
 *
 * @param array<string,mixed> $embed Embed.
 * @return string
 */
function fw_si_search_embed_serp_title( array $embed ): string {
	$label = isset( $embed['label'] ) ? trim( (string) $embed['label'] ) : '';
	if ( $label !== '' ) {
		return $label;
	}
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		return __( 'Products Search', 'searchus' );
	}
	return __( 'Scoped search', 'searchus' );
}

/**
 * Short scope summary for SERP context line / chip (e.g. Products).
 *
 * @param array<string,mixed> $embed Embed.
 * @return string
 */
function fw_si_search_embed_serp_scope_phrase( array $embed ): string {
	if ( ! empty( $embed['include_all'] ) ) {
		return __( 'All content', 'searchus' );
	}
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		return __( 'Products', 'searchus' );
	}
	if ( function_exists( 'fw_si_search_embed_scope_summary' ) ) {
		$sum = fw_si_search_embed_scope_summary( $embed );
		if ( is_string( $sum ) && $sum !== '' ) {
			return $sum;
		}
	}
	return __( 'Limited results', 'searchus' );
}

/**
 * One-line limitation copy for SERP (under H1).
 *
 * @param array<string,mixed> $embed Embed.
 * @return string
 */
function fw_si_search_embed_serp_limit_copy( array $embed ): string {
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		return __( 'Search is limited to products', 'searchus' );
	}
	$phrase = fw_si_search_embed_serp_scope_phrase( $embed );
	/* translators: %s: scope phrase e.g. Pages · Posts */
	return sprintf( __( 'Search is limited to %s', 'searchus' ), $phrase );
}

/**
 * Search input placeholder for a scoped embed.
 *
 * @param array<string,mixed> $embed Embed.
 * @return string
 */
function fw_si_search_embed_serp_placeholder( array $embed ): string {
	if ( ! empty( $embed['placeholder'] ) ) {
		return (string) $embed['placeholder'];
	}
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		return __( 'Search products…', 'searchus' );
	}
	return __( 'Search…', 'searchus' );
}

/**
 * Apply embed scope to a SearchUs query payload (in-plugin filter).
 *
 * @param array                    $payload Payload from API.
 * @param array<string,mixed>|null $embed   Embed or null (no-op).
 * @return array
 */
function fw_si_apply_search_embed_scope( array $payload, ?array $embed ): array {
	if ( $embed === null || ! empty( $embed['include_all'] ) ) {
		return $payload;
	}

	$lists = [ 'all', 'content', 'media', 'images', 'videos', 'documents', 'audio', 'products' ];
	foreach ( $lists as $key ) {
		if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
			$payload[ $key ] = fw_si_search_embed_filter_id_list( $payload[ $key ], $payload, $embed );
		}
	}

	// Documents tab may mix pdf + document; re-filter by media_type for precision.
	if ( isset( $payload['documents'] ) && is_array( $payload['documents'] ) && ! empty( $embed['include_media'] ) ) {
		$allowed_mt = isset( $embed['media_types'] ) && is_array( $embed['media_types'] ) ? $embed['media_types'] : [];
		if ( ! empty( $allowed_mt ) ) {
			$docs_out = [];
			foreach ( $payload['documents'] as $id ) {
				$mt = fw_si_search_embed_media_type_for_id( $id, $payload );
				if ( $mt === '' || in_array( $mt, $allowed_mt, true ) ) {
					// Keep unknown only if both pdf and document allowed.
					if ( $mt === '' && ( in_array( 'pdf', $allowed_mt, true ) || in_array( 'document', $allowed_mt, true ) ) ) {
						$docs_out[] = $id;
					} elseif ( $mt !== '' ) {
						$docs_out[] = $id;
					}
				}
			}
			$payload['documents'] = $docs_out;
		}
	}

	$all = isset( $payload['all'] ) && is_array( $payload['all'] ) ? $payload['all'] : [];
	$payload['result_count'] = count( $all );

	$allow_pages    = ! empty( $embed['include_pages'] );
	$allow_posts    = ! empty( $embed['include_posts'] );
	$allow_products = ! empty( $embed['include_products'] );
	$allow_media    = ! empty( $embed['include_media'] );
	$allow_content  = $allow_pages || $allow_posts;

	$mts = [];
	if ( $allow_media ) {
		$mts = isset( $embed['media_types'] ) && is_array( $embed['media_types'] ) ? $embed['media_types'] : [];
		if ( empty( $mts ) ) {
			$mts = function_exists( 'fw_si_search_embed_crawl_enabled_media_types' )
				? fw_si_search_embed_crawl_enabled_media_types()
				: [ 'image', 'pdf', 'document', 'video', 'audio', 'embed' ];
		}
	}
	$allow_images = $allow_media && ( in_array( 'image', $mts, true ) );
	$allow_videos = $allow_media && ( in_array( 'video', $mts, true ) || in_array( 'embed', $mts, true ) );
	$allow_docs   = $allow_media && ( in_array( 'pdf', $mts, true ) || in_array( 'document', $mts, true ) );
	$allow_audio  = $allow_media && in_array( 'audio', $mts, true );

	// Products-only (or any single type group): do not show a redundant "All" tab.
	$group_count = ( $allow_content ? 1 : 0 ) + ( $allow_products ? 1 : 0 ) + ( $allow_media ? 1 : 0 );
	$vis         = [
		// Show All when mixed types, or content pages/posts (All is the content list).
		'all'       => $group_count > 1 || ( $allow_content && ! $allow_products && ! $allow_media ),
		// When in scope, keep the tab visible even with zero hits so the SERP stays self-explanatory.
		'products'  => $allow_products,
		'images'    => $allow_images,
		'media'     => false,
		'videos'    => $allow_videos,
		'documents' => $allow_docs,
		'audio'     => $allow_audio,
	];
	// If products-only, All is always off; only Shopping remains (bar may be hidden when single tab).
	if ( fw_si_search_embed_is_products_only( $embed ) ) {
		$vis['all']       = false;
		$vis['images']    = false;
		$vis['videos']    = false;
		$vis['documents'] = false;
		$vis['audio']     = false;
		$vis['products']  = true;
	}

	$payload['tab_visibility'] = $vis;
	$payload['fw_scope']       = isset( $embed['id'] ) ? (string) $embed['id'] : '';
	$payload['fw_scope_label'] = isset( $embed['label'] ) ? (string) $embed['label'] : '';

	return $payload;
}

/**
 * Human summary of embed scope for admin list.
 *
 * @param array<string,mixed> $embed Embed.
 * @return string
 */
function fw_si_search_embed_scope_summary( array $embed ): string {
	if ( ! empty( $embed['include_all'] ) ) {
		return __( 'All indexed content', 'searchus' );
	}
	$parts = [];
	if ( ! empty( $embed['include_pages'] ) ) {
		$parts[] = __( 'Pages', 'searchus' );
	}
	if ( ! empty( $embed['include_posts'] ) ) {
		$parts[] = __( 'Posts', 'searchus' );
	}
	if ( ! empty( $embed['include_products'] ) ) {
		$cats = isset( $embed['product_cat_ids'] ) && is_array( $embed['product_cat_ids'] ) ? $embed['product_cat_ids'] : [];
		if ( empty( $cats ) ) {
			$parts[] = __( 'Products (all)', 'searchus' );
		} else {
			/* translators: %d: number of product categories. */
			$parts[] = sprintf( _n( 'Products (%d category)', 'Products (%d categories)', count( $cats ), 'searchus' ), count( $cats ) );
		}
	}
	if ( ! empty( $embed['include_media'] ) ) {
		$mts    = isset( $embed['media_types'] ) && is_array( $embed['media_types'] ) ? $embed['media_types'] : [];
		$labels = fw_si_search_embed_media_type_labels();
		$crawl  = fw_si_search_embed_crawl_enabled_media_types();
		if ( empty( $mts ) || ( count( $mts ) === count( $crawl ) && empty( array_diff( $crawl, $mts ) ) ) ) {
			$parts[] = __( 'All media', 'searchus' );
		} else {
			$bits = [];
			foreach ( $mts as $mt ) {
				$bits[] = isset( $labels[ $mt ] ) ? $labels[ $mt ] : $mt;
			}
			$parts[] = implode( ', ', $bits );
		}
	}
	return $parts ? implode( ' · ', $parts ) : __( 'All indexed content', 'searchus' );
}

/**
 * Shortcode: [searchus_search scope="my-id"] optional placeholder / button / live="off|words|full" ("on" = full).
 *
 * @param array|string $atts Shortcode attributes.
 * @return string
 */
function fw_si_search_embed_shortcode( $atts ): string {
	$atts = shortcode_atts(
		[
			'scope'       => '',
			'placeholder' => '',
			'button'      => '',
			'class'       => '',
			'live'        => '',
		],
		is_array( $atts ) ? $atts : [],
		'searchus_search'
	);

	$scope = sanitize_key( (string) $atts['scope'] );
	$embed = $scope !== '' ? fw_si_get_search_embed( $scope ) : null;
	// Built-in products-only scope: render form even if the saved embed row was wiped.
	if ( $embed === null && $scope === 'products-search' ) {
		$embed = fw_si_sanitize_search_embed_row(
			[
				'id'               => 'products-search',
				'label'            => __( 'Products Search', 'searchus' ),
				'include_all'      => false,
				'include_pages'    => false,
				'include_posts'    => false,
				'include_products' => true,
				'include_media'    => false,
				'media_types'      => [],
				'product_cat_ids'  => [],
				'placeholder'      => __( 'Try "red shoes size 7", "red hoodie 2xl"…', 'searchus' ),
				'button_label'     => __( 'Search Products', 'searchus' ),
			]
		);
	} elseif ( $embed === null && $scope !== '' ) {
		return '<!-- searchus_search: unknown scope ' . esc_html( $scope ) . ' -->';
	}

	$action = function_exists( 'fw_si_get_search_page_url' ) ? fw_si_get_search_page_url() : '';
	if ( $action === '' ) {
		$action = home_url( '/' );
	}

	$placeholder = trim( (string) $atts['placeholder'] );
	if ( $placeholder === '' && is_array( $embed ) && ! empty( $embed['placeholder'] ) ) {
		$placeholder = (string) $embed['placeholder'];
	}
	if ( $placeholder === '' ) {
		$placeholder = __( 'Search…', 'searchus' );
	}

	$button = trim( (string) $atts['button'] );
	if ( $button === '' && is_array( $embed ) && ! empty( $embed['button_label'] ) ) {
		$button = (string) $embed['button_label'];
	}
	if ( $button === '' ) {
		$button = __( 'Search', 'searchus' );
	}

	// The shortcode attribute wins over the saved embed setting; live="on" is the older spelling of full.
	$live_att   = trim( (string) $atts['live'] );
	$live_level = $live_att !== ''
		? fw_si_search_embed_live_level( $live_att )
		: ( is_array( $embed ) ? fw_si_search_embed_live_level( $embed['live'] ?? null ) : 'full' );

	$uid   = 'fw-si-embed-' . ( $scope !== '' ? $scope : 'global' ) . '-' . wp_unique_id();
	$class = 'fw-si-search-embed';
	if ( $atts['class'] !== '' ) {
		$class .= ' ' . sanitize_html_class( $atts['class'] );
	}
	$value = get_search_query();
	// Keep current scope value when already on SERP for that embed.
	if ( $scope === '' && function_exists( 'fw_si_public_query_string' ) ) {
		$scope = fw_si_public_query_string( 'fw_scope', '' );
	}

	ob_start();
	?>
	<form role="search" method="get" class="<?php echo esc_attr( $class ); ?>" action="<?php echo esc_url( $action ); ?>">
		<?php if ( $scope !== '' ) : ?>
			<input type="hidden" name="fw_scope" value="<?php echo esc_attr( $scope ); ?>" />
		<?php endif; ?>
		<?php fw_si_echo_action_query_hidden_inputs( $action, [ 's', 'fw_scope' ] ); ?>
		<label class="screen-reader-text" for="<?php echo esc_attr( $uid ); ?>"><?php echo esc_html( $button ); ?></label>
		<div class="fw-si-search-embed__row">
			<input
				type="search"
				id="<?php echo esc_attr( $uid ); ?>"
				class="fw-si-search-embed__input"
				name="s"
				value="<?php echo esc_attr( $value ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				autocomplete="off"
				<?php if ( $live_level === 'off' ) : ?>data-fw-si-live="off"<?php else : ?>data-fw-si-live-level="<?php echo esc_attr( $live_level ); ?>"<?php endif; ?>
			/>
			<button type="submit" class="fw-si-search-embed__submit"><?php echo esc_html( $button ); ?></button>
		</div>
	</form>
	<?php
	return (string) ob_get_clean();
}
add_shortcode( 'searchus_search', 'fw_si_search_embed_shortcode' );

/**
 * Front-end styles for embed form (minimal, theme-friendly).
 */
function fw_si_search_embed_enqueue_public_styles(): void {
	if ( is_admin() ) {
		return;
	}
	$css = '
.fw-si-search-embed { margin: 0.5rem 0 1rem; max-width: 36rem; }
.fw-si-search-embed__row { display: flex; align-items: stretch; gap: 0; border: 2px solid #09b1c5; border-radius: 4px; overflow: hidden; background: #fff; }
.fw-si-search-embed__input { flex: 1 1 auto; min-width: 0; border: none !important; box-shadow: none !important; padding: 0.65rem 0.85rem !important; font-size: 1rem !important; margin: 0 !important; border-radius: 0 !important; }
.fw-si-search-embed__submit { flex: 0 0 auto; border: none; margin: 0; padding: 0.65rem 1.1rem; background: #09b1c5; color: #fff; font-weight: 600; cursor: pointer; text-transform: uppercase; letter-spacing: 0.03em; font-size: 0.9rem; }
.fw-si-search-embed__submit:hover { background: #078a9a; color: #fff; }
';
	wp_register_style( 'fw-si-search-embed', false, [], defined( 'FW_SI_VERSION' ) ? FW_SI_VERSION : '1.0' );
	wp_enqueue_style( 'fw-si-search-embed' );
	wp_add_inline_style( 'fw-si-search-embed', $css );
}
add_action( 'wp_enqueue_scripts', 'fw_si_search_embed_enqueue_public_styles', 20 );

/**
 * Preserve fw_scope on SERP pagination / secondary forms when present.
 *
 * @param string $form_action Base action.
 * @return string
 */
function fw_si_search_embed_form_action_with_scope( string $form_action ): string {
	$embed = fw_si_get_active_search_embed();
	if ( $embed === null || empty( $embed['id'] ) ) {
		return $form_action;
	}
	return add_query_arg( 'fw_scope', $embed['id'], $form_action );
}
