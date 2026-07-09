<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Resolve SERP vertical for indexed content
 * STRICT type-based resolution only
 *
 * @param int         $post_id Post ID.
 * @param WP_Post|null $post   Optional. Pre-fetched post (avoids get_post when caller already has it).
 */
function fw_si_resolve_vertical( int $post_id, $post = null ): string {

  if ( $post === null ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    return 'content';
  }

  // Images vertical = images only (for now)
  if ( $post->post_type === 'attachment' ) {
    return 'images';
  }

  // Product vertical (future-ready)
  if ( $post->post_type === 'product' ) {
    return 'product';
  }

  // Everything else is editorial content
  return 'content';
}