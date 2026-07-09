<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Get SEO meta title from post meta (Rank Math, Yoast, AIOSEO).
 * Used when frontend fetch fails or returns empty.
 *
 * @param int $post_id Post ID.
 * @return string SEO title or empty.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fw_si_get_seo_meta_title( $post_id ): string {
  // Only check meta keys for SEO plugins that are actually active.
  // Stale meta from uninstalled plugins (e.g. old Yoast data) must be ignored.
  $active = get_option( 'active_plugins', [] );
  if ( ! is_array( $active ) ) {
    $active = [];
  }
  $keys = [];
  foreach ( $active as $path ) {
    if ( strpos( (string) $path, 'rank-math' ) !== false ) {
      $keys[] = 'rank_math_title';
    }
    if ( strpos( (string) $path, 'wordpress-seo' ) !== false ) {
      $keys[] = '_yoast_wpseo_title';
    }
    if ( strpos( (string) $path, 'all-in-one-seo' ) !== false ) {
      $keys[] = '_aioseo_title';
    }
  }
  foreach ( $keys as $key ) {
    $custom = get_post_meta( $post_id, $key, true );
    if ( ! is_string( $custom ) || trim( $custom ) === '' ) {
      continue;
    }
    $clean = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $custom ) ) );
    if ( $clean === '' ) {
      continue;
    }
    // Skip unresolved SEO plugin template variables (e.g. %sep%, %title%, %search_query%).
    if ( preg_match( '/%[a-z_]{2,}%/', $clean ) ) {
      continue;
    }
    return $clean;
  }
  return '';
}

/**
 * Get best display title for a post: frontend title → og:title → fetched h1 → content h1 → SEO meta → post_title → site name.
 *
 * Frontend-fetched data is preferred because it reflects what the visitor sees
 * (SEO plugins customise <title>, og:title, and H1). The WordPress post title
 * is an internal backend name that may differ from the public-facing title.
 *
 * @param int        $post_id Post ID.
 * @param array|null $head    Optional. Pre-fetched head data; when provided (e.g. during indexing), avoids re-fetch.
 * @return string Display title.
 */
function fw_si_get_best_title( $post_id, $head = null ) {

  if ( ! is_array( $head ) && function_exists( 'fw_si_get_frontend_head_data' ) ) {
    $head = fw_si_get_frontend_head_data( $post_id );
  }
  if ( ! is_array( $head ) ) {
    $head = [];
  }

  $frontend_title = $head['title'] ?? '';
  $og_title      = $head['og_title'] ?? '';
  $h1            = $head['h1'] ?? '';

  // 1. Frontend <title> — but prefer H1 when title is WP default (post_title – sitename)
  if ( $frontend_title !== '' ) {
    $post = get_post( $post_id );
    if ( $post && $h1 !== '' ) {
      $sitename = get_bloginfo( 'name' );
      $default1 = $post->post_title . ' – ' . $sitename;
      $default2 = $post->post_title . ' | ' . $sitename;
      if ( $frontend_title === $default1 || $frontend_title === $default2 ) {
        return $h1;
      }
    }
    return $frontend_title;
  }

  // 2. og:title
  if ( $og_title !== '' ) {
    return $og_title;
  }

  // 3. H1 from fetch (live page H1)
  if ( $h1 !== '' ) {
    return $h1;
  }

  $post = get_post( $post_id );
  if ( ! $post ) {
    return get_bloginfo( 'name' );
  }

  // 4. H1 from raw post_content
  if ( ! empty( $post->post_content ) &&
       preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $post->post_content, $m ) ) {
    $h1 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
    if ( $h1 !== '' ) {
      return $h1;
    }
  }

  // 4b. H1 from rendered content (page builders e.g. WPBakery: shortcodes → HTML)
  if ( function_exists( 'fw_si_get_rendered_post_content' ) ) {
    $rendered = fw_si_get_rendered_post_content( $post_id );
    if ( $rendered !== '' && preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $rendered, $m ) ) {
      $h1 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      if ( $h1 !== '' ) {
        return $h1;
      }
    }
  }

  // 5. SEO meta (Rank Math, Yoast, AIOSEO) — stored in DB, survives fetch failure
  $seo_title = fw_si_get_seo_meta_title( $post_id );
  if ( $seo_title !== '' ) {
    return $seo_title;
  }

  // 6. WordPress post title (internal backend name — may not match public title)
  if ( ! empty( $post->post_title ) ) {
    return wp_strip_all_tags( fw_si_decode_extracted_text( $post->post_title ) );
  }

  // 7. Absolute fallback
  return get_bloginfo( 'name' );
}

/**
 * Extract normalized title tokens for a post
 *
 * @param int $post_id
 * @return array
 */
function fw_si_extract_title_tokens( int $post_id ): array {

  $title = fw_si_get_best_title( $post_id );
  if ( ! $title ) {
    return [];
  }

  return fw_si_tokenize( $title );
}