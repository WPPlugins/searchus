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

  if ( $view === '' ) {
    $view = 'all';
  }

  return in_array( $view, $allowed, true ) ? $view : 'all';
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