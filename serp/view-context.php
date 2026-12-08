<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Determine active SERP view
 * Supported views:
 * - all
 * - content
 * - media
 * - images
 * - products (future)
 * - videos
 * - documents
 * - audio
 */
function fw_si_get_serp_view(): string {
  // Empty view defaults later; allow products-only embeds to pick Shopping without ?view=.
  $raw_view = fw_si_public_query_string( 'view', '' );
  $view     = sanitize_key( is_string( $raw_view ) ? $raw_view : '' );

  $allowed = [
    'all',
    'content',
    'media',
    'images',
    'products',
    'videos',
    'documents',
    'audio',
  ];

  if ( $view !== '' && ! in_array( $view, $allowed, true ) ) {
    $view = 'all';
  }

  // Scoped embeds: default view (e.g. products-only → products). Also rewrite bare "all"
  // so All/Shopping are not duplicative for products-only.
  if ( function_exists( 'fw_si_get_active_search_embed' ) && function_exists( 'fw_si_search_embed_default_view' ) ) {
    $embed = fw_si_get_active_search_embed();
    if ( is_array( $embed ) && empty( $embed['include_all'] ) ) {
      $def = fw_si_search_embed_default_view( $embed );
      if ( $view === '' || ( $view === 'all' && $def !== 'all' && function_exists( 'fw_si_search_embed_is_products_only' ) && fw_si_search_embed_is_products_only( $embed ) ) ) {
        $view = $def;
      }
    }
  }

  // C slice 2.2: WP native redirect / form carry-forward often bakes view=all.
  // Treat empty + bare all as overridable for cheapest/price-asc named rule unless the
  // shopper explicitly picked a tab this navigation (fw_view_pick=1).
  $view_pick = function_exists( 'fw_si_public_query_string' )
    ? sanitize_key( (string) fw_si_public_query_string( 'fw_view_pick', '' ) )
    : '';
  $c2_may_override_all = ( $view === '' || $view === 'all' ) && $view_pick !== '1';

  if ( $view === '' || $c2_may_override_all ) {
    // Buying-intent price browse on a store → Shopping (POOL-21). Explicit ?view= stays
    // except WP-default / sticky view=all for C2 named rule (see above).
    // C slice 2: cheapest X / clear cheap+object → Shopping (sort defaults separately).
    if ( function_exists( 'fw_si_should_default_serp_to_products' ) && fw_si_should_default_serp_to_products() ) {
      $view = 'products';
    } elseif ( $view === '' ) {
      $view = 'all';
    }
  }

  return in_array( $view, $allowed, true ) ? $view : 'all';
}

/**
 * Public SERP search string (shared by view defaults + sort defaults).
 *
 * @return string
 */
function fw_si_serp_request_query(): string {
  $q = '';
  if ( function_exists( 'fw_si_public_query_string' ) ) {
    $q = trim( (string) fw_si_public_query_string( 's', '' ) );
  }
  if ( $q === '' && isset( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $q = trim( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
  }
  return $q;
}

/**
 * True when the site can show a Shopping / products tab.
 *
 * @return bool
 */
function fw_si_serp_has_published_products(): bool {
  if ( ! in_array( 'product', (array) fw_si_config( 'index_post_types', [ 'post', 'page', 'product' ] ), true ) ) {
    return false;
  }
  if ( ! class_exists( 'WooCommerce', false ) ) {
    return false;
  }
  $counts = wp_count_posts( 'product' );
  $published = ( is_object( $counts ) && isset( $counts->publish ) ) ? (int) $counts->publish : 0;
  return $published >= 1;
}

/**
 * Phase C slice 2: clear cheap + object (“cheapest waterproof boots”).
 * Bare “cheapest” / “cheap” with no object noun does not match.
 *
 * @param string $query Search query.
 * @return string Matched cue phrase (e.g. "cheapest"), or '' when the rule does not fire.
 */
function fw_si_cheapest_shop_intent_token( string $query ): string {
  $q = strtolower( trim( preg_replace( '/\s+/', ' ', $query ) ) );
  if ( $q === '' ) {
    return '';
  }
  $phrases = [
    'least expensive',
    'most affordable',
    'lowest priced',
    'lowest price',
    'lowest cost',
    'best priced',
    'inexpensive',
    'cheapest',
  ];
  $hit = '';
  foreach ( $phrases as $phrase ) {
    if ( preg_match( '/\b' . preg_quote( $phrase, '/' ) . '\b/', $q ) ) {
      $hit = $phrase;
      break;
    }
  }
  if ( $hit === '' && preg_match( '/\bcheap\b/', $q ) ) {
    $hit = 'cheap';
  }
  if ( $hit === '' ) {
    return '';
  }
  // Strip the cheap cue + light stopwords; require a leftover object noun.
  $rest = trim( preg_replace( '/\b' . preg_quote( $hit, '/' ) . '\b/', ' ', $q ) );
  $rest = trim( preg_replace( '/\b(a|an|the|for|of|and|or|in|on|at|with|from|to|my|our|your)\b/', ' ', $rest ) );
  $rest = trim( preg_replace( '/\s+/', ' ', $rest ) );
  if ( $rest === '' ) {
    return '';
  }
  $parts = preg_split( '/\s+/', $rest );
  $parts = is_array( $parts ) ? array_values( array_filter( $parts, 'strlen' ) ) : [];
  if ( count( $parts ) < 1 ) {
    return '';
  }
  if ( count( $parts ) === 1 && in_array( $parts[0], [ 'thing', 'stuff', 'item', 'one', 'something' ], true ) ) {
    return '';
  }
  return $hit;
}

/**
 * Phase C slice 2: clear cheap + object (“cheapest waterproof boots”).
 *
 * @param string $query Search query.
 * @return bool
 */
function fw_si_is_cheapest_shop_intent( string $query ): bool {
  return fw_si_cheapest_shop_intent_token( $query ) !== '';
}

/**
 * Words from a successful cheapest → price_asc cue that must stay active (not crossed out).
 *
 * Prefer the API price_asc_token / suggested_sort when present; otherwise the local named rule.
 *
 * @param string               $query   Search as typed.
 * @param array<string,mixed>  $payload Query API payload (may be empty).
 * @return array<string,true> Lowercase word keys to keep.
 */
function fw_si_sort_intent_keep_words( string $query, array $payload = [] ): array {
  $phrase = '';
  $ai = ( isset( $payload['ai_debug'] ) && is_array( $payload['ai_debug'] ) ) ? $payload['ai_debug'] : [];
  if ( ! empty( $ai['price_asc_token'] ) && is_string( $ai['price_asc_token'] ) ) {
    $phrase = strtolower( trim( (string) $ai['price_asc_token'] ) );
  }
  $has_sort_hint = ( ! empty( $payload['suggested_sort'] ) && is_string( $payload['suggested_sort'] ) )
    || ( ! empty( $ai['suggested_sort'] ) && is_string( $ai['suggested_sort'] ) )
    || ( ! empty( $ai['price_asc_named_rule'] ) );
  if ( $phrase === '' && $has_sort_hint && function_exists( 'fw_si_cheapest_shop_intent_token' ) ) {
    $phrase = fw_si_cheapest_shop_intent_token( $query );
  }
  if ( $phrase === '' && function_exists( 'fw_si_cheapest_shop_intent_token' ) ) {
    // Local named rule (plugin defaults Shopping + price_asc before / without AI hints).
    $phrase = fw_si_cheapest_shop_intent_token( $query );
  }
  if ( $phrase === '' ) {
    return [];
  }
  $out = [];
  foreach ( preg_split( '/\s+/', $phrase ) as $word ) {
    if ( $word !== '' ) {
      $out[ $word ] = true;
    }
  }
  return $out;
}

/**
 * Phase C slice 3: named buyer-research cue + object (“best hiking boots”).
 * Bare “best” / “guide” with no object noun does not match.
 *
 * @param string $query Search query.
 * @return string Matched cue token (e.g. "best"), or '' when the rule does not fire.
 */
function fw_si_buyer_research_intent_token( string $query ): string {
  $q = strtolower( trim( preg_replace( '/\s+/', ' ', $query ) ) );
  if ( $q === '' ) {
    return '';
  }
  // C2 owns “best priced” — never treat as buyer-guide “best”.
  if ( function_exists( 'fw_si_cheapest_shop_intent_token' ) && fw_si_cheapest_shop_intent_token( $query ) !== '' ) {
    return '';
  }
  $tokens = [ 'best', 'guide', 'roundup', 'review', 'reviews', 'vs', 'compare', 'recommend', 'alternatives' ];
  $hit = '';
  foreach ( $tokens as $tok ) {
    if ( preg_match( '/\b' . preg_quote( $tok, '/' ) . '\b/', $q ) ) {
      $hit = $tok;
      break;
    }
  }
  if ( $hit === '' ) {
    return '';
  }
  $rest = trim( preg_replace( '/\b' . preg_quote( $hit, '/' ) . '\b/', ' ', $q ) );
  $rest = trim( preg_replace( '/\b(a|an|the|for|of|and|or|in|on|at|with|from|to|my|our|your)\b/', ' ', $rest ) );
  $rest = trim( preg_replace( '/\s+/', ' ', $rest ) );
  if ( $rest === '' ) {
    return '';
  }
  $parts = preg_split( '/\s+/', $rest );
  $parts = is_array( $parts ) ? array_values( array_filter( $parts, 'strlen' ) ) : [];
  if ( count( $parts ) < 1 ) {
    return '';
  }
  if ( count( $parts ) === 1 && in_array( $parts[0], [ 'thing', 'stuff', 'item', 'one', 'something' ], true ) ) {
    return '';
  }
  return $hit;
}

/**
 * Words from a successful C3 buyer_research cue that must stay active (not crossed out).
 * Facets may chip the object (“hiking boots” → category) and leave “best” as leftover.
 *
 * @param string               $query   Search as typed.
 * @param array<string,mixed>  $payload Query API payload (may be empty).
 * @return array<string,true> Lowercase word keys to keep.
 */
function fw_si_buyer_research_keep_words( string $query, array $payload = [] ): array {
  $ai = ( isset( $payload['ai_debug'] ) && is_array( $payload['ai_debug'] ) ) ? $payload['ai_debug'] : [];
  $phrase = '';
  if ( ! empty( $ai['buyer_guide_token'] ) && is_string( $ai['buyer_guide_token'] ) ) {
    $tok = strtolower( trim( (string) $ai['buyer_guide_token'] ) );
    if ( $tok !== '' && $tok !== 'buyer_research' ) {
      $phrase = $tok;
    }
  }
  // Prefer API token; else local named rule (best+object). Same pattern as cheapest keep.
  if ( $phrase === '' ) {
    $has_shape = ! empty( $ai['buyer_guide_shape'] )
      || ( isset( $ai['intent'] ) && (string) $ai['intent'] === 'buyer_research' && ! empty( $ai['allow_merge'] ) );
    // Named best+object always keeps the cue; shape stamp is optional (API may lag).
    if ( $has_shape || fw_si_buyer_research_intent_token( $query ) !== '' ) {
      $phrase = fw_si_buyer_research_intent_token( $query );
    }
  }
  if ( $phrase === '' ) {
    return [];
  }
  $out = [];
  foreach ( preg_split( '/\s+/', $phrase ) as $word ) {
    if ( $word !== '' ) {
      $out[ $word ] = true;
    }
  }
  return $out;
}

/**
 * Cue words that must stay active in headings / predictive overlays (sort + buyer-research).
 *
 * @param string               $query   Search as typed.
 * @param array<string,mixed>  $payload Query API payload (may be empty).
 * @return array<string,true> Lowercase word keys to keep.
 */
function fw_si_cue_intent_keep_words( string $query, array $payload = [] ): array {
  $out = [];
  if ( function_exists( 'fw_si_sort_intent_keep_words' ) ) {
    foreach ( fw_si_sort_intent_keep_words( $query, $payload ) as $word => $_keep ) {
      $out[ $word ] = true;
    }
  }
  if ( function_exists( 'fw_si_buyer_research_keep_words' ) ) {
    foreach ( fw_si_buyer_research_keep_words( $query, $payload ) as $word => $_keep ) {
      $out[ $word ] = true;
    }
  }
  return $out;
}

/**
 * Bare / filler money browse ("under $100", "everything under $100") on a site that sells products,
 * or C2 cheapest+object shop intent. Default the SERP to Shopping; All / other tabs stay available.
 *
 * @return bool
 */
function fw_si_should_default_serp_to_products(): bool {
  if ( ! fw_si_serp_has_published_products() ) {
    return false;
  }
  $q = fw_si_serp_request_query();
  if ( $q === '' ) {
    return false;
  }
  if ( function_exists( 'fw_si_is_cheapest_shop_intent' ) && fw_si_is_cheapest_shop_intent( $q ) ) {
    return true;
  }
  if ( ! function_exists( 'fw_si_parse_query_price_constraints' ) || ! function_exists( 'fw_si_is_price_browse_leftover' ) ) {
    return false;
  }
  $pc = fw_si_parse_query_price_constraints( $q );
  if ( ! function_exists( 'fw_si_price_constraints_active' ) || ! fw_si_price_constraints_active( $pc ) ) {
    return false;
  }
  $leftover = isset( $pc['search_query'] ) ? (string) $pc['search_query'] : '';
  return fw_si_is_price_browse_leftover( $leftover );
}

/**
 * Allowed Shopping sort keys (query param fw_sort).
 *
 * @return string[]
 */
function fw_si_serp_allowed_sorts(): array {
  return [ 'relevance', 'price_asc', 'price_desc', 'newest' ];
}

/**
 * Active Shopping sort from ?fw_sort= or cheapest-intent default.
 * Empty string means Best match / pipeline ranking (omit from API).
 *
 * @return string One of fw_si_serp_allowed_sorts().
 */
function fw_si_get_serp_sort(): string {
  $raw = '';
  if ( function_exists( 'fw_si_public_query_string' ) ) {
    $raw = sanitize_key( (string) fw_si_public_query_string( 'fw_sort', '' ) );
  }
  $allowed = fw_si_serp_allowed_sorts();
  if ( $raw !== '' && in_array( $raw, $allowed, true ) ) {
    return $raw;
  }
  // Explicit empty / missing: cheapest X defaults to price ascending until the shopper changes it.
  if ( $raw === '' && function_exists( 'fw_si_is_cheapest_shop_intent' ) && fw_si_is_cheapest_shop_intent( fw_si_serp_request_query() ) ) {
    return 'price_asc';
  }
  return 'relevance';
}

/**
 * View helpers (compatibility layer)
 */

function fw_si_is_all_view(): bool {
  return fw_si_get_serp_view() === 'all';
}

function fw_si_is_media_view(): bool {
  return fw_si_get_serp_view() === 'media';
}

function fw_si_is_images_view(): bool {
  return fw_si_get_serp_view() === 'images';
}

function fw_si_is_content_view(): bool {
  return fw_si_get_serp_view() === 'content';
}

function fw_si_is_videos_view(): bool {
  return fw_si_get_serp_view() === 'videos';
}

function fw_si_is_documents_view(): bool {
  return fw_si_get_serp_view() === 'documents';
}

function fw_si_is_audio_view(): bool {
  return fw_si_get_serp_view() === 'audio';
}