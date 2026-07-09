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
  $view = sanitize_key( fw_si_public_query_string( 'view', 'all' ) );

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