<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SERP description extraction — stored at index time, used at query time.
 *
 * Fallback order: body content (live fetch or post_content) → manual excerpt
 * → live fetch meta → post meta (SEO plugins) → sentence extraction → title fallback.
 * Post-meta order is active-plugin aware: we prefer the active SEO plugin's key so stale
 * data from an uninstalled plugin (e.g. old Yoast after switching to Rank Math) is not used.
 * When both Yoast and Rank Math are active, Yoast is preferred (larger install base).
 * When using post meta we use the full meta as-is (up to 600 chars). Only when meta is short
 * (< 250 chars) do we append 1–2 sentences from body extraction. If the first sentence of the
 * body is too similar to the meta (normalized similarity >= 80%), we strip it to avoid duplicate lines.
 * All descriptions are sanitized to strip shortcode/page-builder junk (e.g. [vc_row...]) from output.
 */

/**
 * Return ordered list of post meta keys for SEO description, based on active plugins.
 * Prefer the active plugin's key to avoid using stale data from an uninstalled plugin.
 *
 * @return array Meta keys in order to try (e.g. ['rank_math_description', '_yoast_wpseo_metadesc', ...]).
 */
function fw_si_get_seo_meta_description_keys_order(): array {
  static $order = null;
  if ( $order !== null ) {
    return $order;
  }
  $active = get_option( 'active_plugins', [] );
  if ( ! is_array( $active ) ) {
    $active = [];
  }
  $has_rank_math = false;
  $has_yoast     = false;
  $has_aioseo    = false;
  foreach ( $active as $path ) {
    if ( strpos( (string) $path, 'rank-math' ) !== false ) {
      $has_rank_math = true;
    }
    if ( strpos( (string) $path, 'wordpress-seo' ) !== false ) {
      $has_yoast = true;
    }
    if ( strpos( (string) $path, 'all-in-one-seo' ) !== false ) {
      $has_aioseo = true;
    }
  }
  // Only include meta keys for SEO plugins that are actually active.
  // Stale meta from uninstalled plugins (e.g. old Yoast data) must be ignored.
  $order = [];
  if ( $has_yoast ) {
    $order[] = '_yoast_wpseo_metadesc';
  }
  if ( $has_rank_math ) {
    $order[] = 'rank_math_description';
  }
  if ( $has_aioseo ) {
    $order[] = '_aioseo_description';
  }
  return $order;
}

/**
 * Get the first sentence of a string (split on ". ", cap length).
 *
 * @param string $text       Raw text.
 * @param int    $max_chars  Max length for the first sentence (default 160).
 * @return string First sentence, with period, or ellipsis if truncated.
 */
function fw_si_serp_first_sentence( string $text, int $max_chars = 160 ): string {
  $text = fw_si_decode_extracted_text( $text );
  $text = wp_strip_all_tags( $text );
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );
  if ( $text === '' ) {
    return '';
  }
  $parts = preg_split( '/\.\s+/', $text, 2, PREG_SPLIT_NO_EMPTY );
  $first = trim( $parts[0] ?? '' );
  if ( $first === '' ) {
    return '';
  }
  if ( ! str_ends_with( $first, '.' ) ) {
    $first .= '.';
  }
  if ( function_exists( 'mb_strlen' ) && mb_strlen( $first ) > $max_chars ) {
    $first = mb_substr( $first, 0, $max_chars - 3 ) . '...';
  } elseif ( strlen( $first ) > $max_chars ) {
    $first = substr( $first, 0, $max_chars - 3 ) . '...';
  }
  return $first;
}

/**
 * Normalize text for similarity comparison (lowercase, strip punctuation, collapse spaces).
 *
 * @param string $text Raw text.
 * @return string Normalized string.
 */
function fw_si_serp_normalize_for_compare( string $text ): string {
  $text = fw_si_decode_extracted_text( $text );
  $text = wp_strip_all_tags( $text );
  $text = preg_replace( '/[^a-zA-Z0-9\s]/', '', $text );
  $text = preg_replace( '/\s+/', ' ', trim( strtolower( $text ) ) );
  return $text;
}

/**
 * Whether two strings are too similar for use as distinct sentences (avoids duplicate first line).
 *
 * @param string $a         First sentence.
 * @param string $b         Second sentence.
 * @param float  $threshold Similarity percentage (0-100). Default 80.
 * @return bool True if normalized similarity >= threshold.
 */
function fw_si_serp_sentences_too_similar( string $a, string $b, float $threshold = 80.0 ): bool {
  $a = fw_si_serp_normalize_for_compare( $a );
  $b = fw_si_serp_normalize_for_compare( $b );
  if ( $a === '' || $b === '' ) {
    return false;
  }
  similar_text( $a, $b, $pct );
  return $pct >= $threshold;
}

/**
 * Remove the first sentence from a string (return the rest).
 *
 * @param string $text Text that may contain multiple sentences.
 * @return string Remaining sentences or empty if only one sentence.
 */
function fw_si_serp_strip_first_sentence( string $text ): string {
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );
  if ( $text === '' ) {
    return '';
  }
  $parts = preg_split( '/\.\s+/', $text, 2, PREG_SPLIT_NO_EMPTY );
  if ( count( $parts ) < 2 ) {
    return '';
  }
  $rest = trim( $parts[1] );
  if ( $rest !== '' && ! str_ends_with( $rest, '.' ) ) {
    $rest .= '.';
  }
  return $rest;
}

/**
 * Extract a short SERP description for a post.
 * Stored length ~600 chars; CSS line-clamp truncates to 2 lines by viewport.
 *
 * @param int             $post_id          Post ID.
 * @param array|null      $head             Optional. Pre-fetched head data; avoids re-fetch.
 * @param \WP_Post|null   $post             Optional. Pre-loaded post object (avoids redundant get_post).
 * @param string|null     $rendered_content Optional. Pre-rendered HTML from apply_filters('the_content').
 * @return string Clean text, max ~600 chars.
 */
function fw_si_extract_serp_description( int $post_id, $head = null, $post = null, $rendered_content = null ): string {
  $max_chars = 600;
  if ( $post === null ) {
    $post = get_post( $post_id );
  }
  if ( ! $post ) {
    return fw_si_serp_description_fallback( $post_id );
  }

  if ( ! is_array( $head ) && function_exists( 'fw_si_get_frontend_head_data' ) ) {
    $head = fw_si_get_frontend_head_data( $post_id );
  }
  $head = is_array( $head ) ? $head : [];

  // 1. Meta description (from head / live fetch)
  if ( ! empty( $head['description'] ) ) {
    return fw_si_trim_serp_description( $head['description'], $max_chars );
  }

  // 2. Post meta (SEO plugin). Use full meta as-is; only append body sentences when meta is short.
  $meta_append_threshold = 250;
  $meta_keys = fw_si_get_seo_meta_description_keys_order();
  foreach ( $meta_keys as $key ) {
    $meta = get_post_meta( $post_id, $key, true );
    if ( $meta === '' || ! is_string( $meta ) ) {
      continue;
    }
    $meta_trimmed = fw_si_trim_serp_description( $meta, $max_chars );
    $meta_len = function_exists( 'mb_strlen' ) ? mb_strlen( $meta_trimmed ) : strlen( $meta_trimmed );
    if ( $meta_len >= $meta_append_threshold ) {
      return $meta_trimmed;
    }
    $content_sentences = function_exists( 'fw_si_extract_description_from_content' ) ? fw_si_extract_description_from_content( $post_id, 400, $post, $rendered_content ) : '';
    if ( $content_sentences === '' ) {
      return $meta_trimmed;
    }
    $meta_first = fw_si_serp_first_sentence( $meta, 160 );
    $content_first = fw_si_serp_first_sentence( $content_sentences, 200 );
    if ( $content_first !== '' && fw_si_serp_sentences_too_similar( $meta_first, $content_first, 80.0 ) ) {
      $content_sentences = fw_si_serp_strip_first_sentence( $content_sentences );
    }
    if ( $content_sentences === '' ) {
      return $meta_trimmed;
    }
    $combined = trim( $meta_trimmed . ' ' . $content_sentences );
    return fw_si_trim_serp_description( $combined, $max_chars );
  }

  // 3. Manual excerpt (user-set)
  if ( $post->post_excerpt !== '' ) {
    return fw_si_trim_serp_description( $post->post_excerpt, $max_chars );
  }

  // 4. Sentence-based extraction from post_content
  $from_content = fw_si_extract_description_from_content( $post_id, $max_chars, $post, $rendered_content );
  if ( $from_content !== '' ) {
    return $from_content;
  }

  // 5. Body from rendered content — use pre-rendered HTML when available
  if ( function_exists( 'fw_si_extract_body_excerpt_from_html' ) ) {
    $html_for_body = ( is_string( $rendered_content ) && $rendered_content !== '' )
      ? $rendered_content
      : fw_si_get_rendered_post_content( $post_id );
    if ( $html_for_body !== '' ) {
      $html_for_body = fw_si_strip_headings_and_links_from_html( $html_for_body );
      $from_content = fw_si_extract_body_excerpt_from_html( $html_for_body, $max_chars );
      if ( $from_content !== '' && fw_si_is_valid_serp_excerpt( $from_content ) ) {
        return fw_si_trim_serp_description( $from_content, $max_chars );
      }
    }
  }

  // 6. Body excerpt (from live fetch; $head already resolved above)
  if ( ! empty( $head['body_excerpt'] ) && fw_si_is_valid_serp_excerpt( $head['body_excerpt'] ) ) {
    return fw_si_trim_serp_description( $head['body_excerpt'], $max_chars );
  }

  // 7. Last resort — description fallback (e.g. "Learn more about [title].")
  return fw_si_serp_description_fallback( $post_id );
}

/**
 * Get rendered post content as HTML (for body-excerpt extraction when live fetch fails).
 * Uses setup_postdata so page builder shortcodes (WPBakery, etc.) render correctly.
 *
 * @param int $post_id Post ID.
 * @return string Rendered HTML or empty.
 */
function fw_si_get_rendered_post_content( int $post_id ): string {
  $p = get_post( $post_id );
  if ( ! $p || $p->post_content === '' ) {
    return '';
  }
  global $wp_query, $post;
  $prev_query = $wp_query;
  $prev_post  = $post;
  $wp_query   = new \WP_Query( [ 'p' => $post_id, 'post_type' => 'any', 'posts_per_page' => 1 ] );
  if ( ! $wp_query->have_posts() ) {
    $wp_query = $prev_query;
    $post    = $prev_post;
    return '';
  }
  $wp_query->the_post();
  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
  $content = (string) apply_filters( 'the_content', $post->post_content );
  wp_reset_postdata();
  $wp_query = $prev_query;
  $post    = $prev_post;
  return $content;
}

/**
 * Strip all headings (h1–h6) and link/button content from HTML so body extraction excludes them.
 * SERP descriptions must not use any H tags or text inside buttons or hyperlinks.
 *
 * @param string $html Raw HTML.
 * @return string HTML with those elements removed (replaced with space).
 */
function fw_si_strip_headings_and_links_from_html( string $html ): string {
  $html = preg_replace( '/<h([1-6])[^>]*>[\s\S]*?<\/h\1>/i', ' ', $html );
  $html = preg_replace( '/<button[^>]*>[\s\S]*?<\/button>/i', ' ', $html );
  for ( $i = 0; $i < 5; $i++ ) {
    $prev = $html;
    $html = preg_replace( '/<a\s[^>]*>[\s\S]*?<\/a>/i', ' ', $html );
    if ( $html === $prev ) {
      break;
    }
  }
  return $html;
}

/**
 * Extract 2–3 sentences from post body when no meta/excerpt exists.
 *
 * Excludes H1/H2/H3 and text inside buttons or hyperlinks. Skips the hero area
 * (first 2 sentences or first 250 chars) then takes 2–3 substantial sentences.
 *
 * @param int           $post_id          Post ID.
 * @param int           $max_chars        Max characters (~120 for SERP display).
 * @param \WP_Post|null $post             Optional. Pre-loaded post object.
 * @param string|null   $rendered_content Optional. Pre-rendered HTML from apply_filters('the_content').
 * @return string Extracted text or empty if none suitable.
 */
function fw_si_extract_description_from_content( int $post_id, int $max_chars = 120, $post = null, $rendered_content = null ): string {
  if ( $post === null ) {
    $post = get_post( $post_id );
  }
  if ( ! $post || $post->post_content === '' ) {
    return '';
  }

  if ( is_string( $rendered_content ) && $rendered_content !== '' ) {
    $content = $rendered_content;
  } else {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $content = apply_filters( 'the_content', $post->post_content );
  }
  $content = fw_si_strip_headings_and_links_from_html( $content );
  $text    = wp_strip_all_tags( $content );
  $text    = preg_replace( '/\s+/', ' ', trim( $text ) );
  if ( $text === '' ) {
    return '';
  }

  $parts     = preg_split( '/\.\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
  $strlen_fn = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
  $skip_len  = 250;
  $skipped   = 0;
  $start_idx = 0;
  foreach ( $parts as $i => $p ) {
    $p = trim( $p );
    if ( $p === '' ) {
      continue;
    }
    $len = call_user_func( $strlen_fn, $p ) + 2;
    $skipped += $len;
    $start_idx = $i + 1;
    if ( $start_idx >= 2 && $skipped >= $skip_len ) {
      break;
    }
    if ( $start_idx >= 3 ) {
      break;
    }
  }

  $min_len = 60;
  $keep    = [];
  $total   = 0;
  for ( $j = $start_idx; $j < count( $parts ); $j++ ) {
    $p = trim( $parts[ $j ] ?? '' );
    if ( $p === '' ) {
      continue;
    }
    $len = call_user_func( $strlen_fn, $p );
    $keep[] = $p;
    $total += $len + 2;
    if ( count( $keep ) >= 2 && $total >= $min_len ) {
      break;
    }
    if ( count( $keep ) >= 3 ) {
      break;
    }
  }

  if ( empty( $keep ) ) {
    return '';
  }

  $built = implode( '. ', $keep );
  if ( $built !== '' && ! str_ends_with( $built, '.' ) ) {
    $built .= '.';
  }

  return fw_si_trim_serp_description( $built, $max_chars );
}

/**
 * Reject excerpts that contain shortcode markup or page-builder junk.
 *
 * @param string $text Extracted excerpt.
 * @return bool True if usable for SERP display.
 */
function fw_si_is_valid_serp_excerpt( string $text ): bool {
  $text = trim( $text );
  if ( $text === '' || strlen( $text ) < 40 ) {
    return false;
  }
  // Shortcode / page-builder patterns — treat as invalid.
  if ( preg_match( '/\[\/?vc_|\[\/?wpb_|\[vc_|css="|el_class="|JTNDc3R5b/', $text ) ) {
    return false;
  }
  return true;
}

/**
 * Trim to max chars, add ellipsis if truncated.
 * Normalizes smart quotes and dashes to ASCII for consistent display.
 *
 * @param string $text Raw text.
 * @param int    $max  Max characters.
 * @return string
 */
function fw_si_trim_serp_description( string $text, int $max = 600 ): string {
  $text = fw_si_decode_extracted_text( $text );
  $text = wp_strip_all_tags( $text );
  // Strip shortcode/page-builder junk so SERP never shows [vc_row...], [wpb_...], attr fragments, etc.
  $text = preg_replace( '/\[\/?vc_[^\]]*\]/i', '', $text );
  $text = preg_replace( '/\[\/?wpb_[^\]]*\]/i', '', $text );
  $text = preg_replace( '/\[\/?vc_[^\]]*$/i', '', $text );
  $text = preg_replace( '/\[\/?wpb_[^\]]*$/i', '', $text );
  $text = preg_replace( '/\s+content_width="[^"]*"|\s+content_aligment="[^"]*"|\s+css="[^"]*"|\s+el_class="[^"]*"/i', '', $text );
  // Strip base64/URL-encoded HTML (e.g. JTNDc3R5bGUlM0U... = <style>) that leaks from page builders.
  $text = preg_replace( '/JTND[A-Za-z0-9+\/=%]{10,}/', '', $text );
  $text = preg_replace( '/(?:%[0-9A-Fa-f]{2}){5,}/', '', $text );
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );
  // Normalize Unicode punctuation to ASCII for reliable display (avoids â/etc encoding issues).
  $text = str_replace(
    [ "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{2026}" ],
    [ "'", "'", '"', '"', '-', '-', '...' ],
    $text
  );
  // Fix mojibake: UTF-8 smart quote misinterpreted as Windows-1252 (e.g. "itâ€™s" -> "it's").
  $text = str_replace( "\xC3\xA2\xE2\x82\xAC\xE2\x84\xA2", "'", $text );

  if ( function_exists( 'mb_strlen' ) ) {
    if ( mb_strlen( $text ) <= $max ) {
      return $text;
    }
    return mb_substr( $text, 0, $max - 3 ) . '...';
  }

  if ( strlen( $text ) <= $max ) {
    return $text;
  }
  return substr( $text, 0, $max - 3 ) . '...';
}

/**
 * Last-resort fallback when no content found.
 *
 * @param int $post_id Post ID.
 * @return string
 */
function fw_si_serp_description_fallback( int $post_id ): string {
  $title = get_the_title( $post_id );
  if ( $title !== '' ) {
    $title = fw_si_decode_extracted_text( $title );
    return sprintf(
      /* translators: %s: post title */
      __( 'Learn more about %s.', 'searchus' ),
      $title
    );
  }
  return __( 'Learn more.', 'searchus' );
}
