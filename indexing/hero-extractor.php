<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shared hero/background image extractor (P.9).
 * Single implementation for reindex (index-time meta) and SERP fallback.
 * URL normalization + media-type filtering + Elementor/WPBakery/background-image parsing.
 *
 * @package FunnelWon_Search_Engine
 */

/**
 * Normalize candidate media URL from HTML/JSON snippets.
 *
 * @param string $url Raw URL.
 * @return string
 */
function fw_si_hero_normalize_media_url( string $url ): string {
  $url = trim( function_exists( 'fw_si_decode_extracted_text' ) ? fw_si_decode_extracted_text( $url ) : $url );
  $url = str_replace( '\/', '/', $url );
  return trim( stripslashes( $url ) );
}

/**
 * Whether a candidate URL is image-like (not video/embed).
 *
 * @param string $url Candidate URL.
 * @return bool
 */
function fw_si_hero_is_image_like_url( string $url ): bool {
  $url = fw_si_hero_normalize_media_url( $url );
  if ( $url === '' ) {
    return false;
  }
  if ( stripos( $url, 'data:image/' ) === 0 ) {
    return true;
  }
  if ( stripos( $url, 'data:' ) === 0 ) {
    return false;
  }
  if ( preg_match( '/(?:youtube\.com|youtu\.be|vimeo\.com|\.mp4(?:$|\?)|\.webm(?:$|\?)|\.ogv(?:$|\?)|\.m3u8(?:$|\?)|background_video|video_link)/i', $url ) ) {
    return false;
  }
  $path_raw = wp_parse_url( $url, PHP_URL_PATH );
  $path     = is_string( $path_raw ) ? $path_raw : '';
  $ext      = $path !== '' ? strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) : '';
  if ( $ext !== '' ) {
    $image_ext = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'tif', 'tiff' ];
    return in_array( $ext, $image_ext, true );
  }
  return true;
}

/**
 * Extract first CSS background image URL from HTML/content.
 * Elementor, WPBakery, inline CSS, data attributes.
 *
 * @param string $html HTML or shortcode or JSON content.
 * @return string
 */
function fw_si_hero_extract_first_background_image_url( string $html ): string {
  if ( $html === '' ) {
    return '';
  }
  $decoded = function_exists( 'fw_si_decode_extracted_text' ) ? fw_si_decode_extracted_text( $html ) : $html;

  // Video hero: use poster first so SERP shows poster instead of logo/placeholder (try before background-image).
  if ( preg_match( '/<video\s[^>]*\bposter\s*=\s*["\']([^"\']+)["\']/i', $decoded, $m ) ) {
    $raw = trim( $m[1] );
    if ( is_numeric( $raw ) ) {
      $aid = (int) $raw;
      if ( $aid > 0 ) {
        $url = wp_get_attachment_image_url( $aid, 'large' );
        if ( ! $url ) {
          $url = wp_get_attachment_url( $aid );
        }
        if ( is_string( $url ) && $url !== '' ) {
          return trim( $url );
        }
      }
    } else {
      $url = fw_si_hero_normalize_media_url( $raw );
      if ( $url !== '' ) {
        if ( strpos( $url, 'http' ) !== 0 ) {
          $base = rtrim( home_url(), '/' );
          $path = str_starts_with( $url, '/' ) ? $url : '/' . ltrim( $url, '/' );
          $url = $base . $path;
        }
        if ( fw_si_hero_is_image_like_url( $url ) ) {
          return $url;
        }
      }
    }
  }

  if ( preg_match( '/background-image\s*:\s*url\(\s*(["\']?)([^)\'"]+)\1\s*\)/i', $decoded, $m ) ) {
    $url = fw_si_hero_normalize_media_url( $m[2] );
    if ( fw_si_hero_is_image_like_url( $url ) ) {
      return $url;
    }
  }
  if ( preg_match( '/\bdata-(?:background-image|bg)\s*=\s*["\']([^"\']+)["\']/i', $decoded, $m ) ) {
    $url = fw_si_hero_normalize_media_url( $m[1] );
    if ( fw_si_hero_is_image_like_url( $url ) ) {
      return $url;
    }
  }
  if ( preg_match( '/background_image\s*=\s*"(\d+)"/i', $decoded, $m ) ) {
    $attachment_id = (int) $m[1];
    if ( $attachment_id > 0 ) {
      $url = wp_get_attachment_image_url( $attachment_id, 'medium' );
      if ( ! $url ) {
        $url = wp_get_attachment_url( $attachment_id );
      }
      return is_string( $url ) ? trim( $url ) : '';
    }
  }
  if ( preg_match( '/background_image\s*=\s*"([^"]+)"/i', $decoded, $m ) ) {
    $value = fw_si_hero_normalize_media_url( $m[1] );
    if ( $value !== '' && strpos( $value, 'http' ) === 0 && fw_si_hero_is_image_like_url( $value ) ) {
      return $value;
    }
  }
  if ( preg_match( '/"background_image"\s*:\s*\{[^{}]*"url"\s*:\s*"([^"]+)"/i', $decoded, $m ) ) {
    $url = fw_si_hero_normalize_media_url( $m[1] );
    if ( fw_si_hero_is_image_like_url( $url ) ) {
      return $url;
    }
  }
  if ( preg_match( '/"background_image"\s*:\s*\{[^{}]*"id"\s*:\s*(\d+)/i', $decoded, $m ) ) {
    $attachment_id = (int) $m[1];
    if ( $attachment_id > 0 ) {
      $url = wp_get_attachment_image_url( $attachment_id, 'large' );
      if ( ! $url ) {
        $url = wp_get_attachment_url( $attachment_id );
      }
      if ( is_string( $url ) && $url !== '' ) {
        return trim( $url );
      }
    }
  }
  return '';
}

/**
 * Extract hero-style image URL for a post (builder + Elementor + raw).
 * Call with optional cached content to avoid repeated the_content / get_post_meta during reindex.
 *
 * @param int   $post_id Post ID.
 * @param array $options Optional. 'rendered_content' => string, 'raw_content' => string, 'elementor_data' => string.
 * @return string Hero image URL or empty string.
 */
function fw_si_hero_extract_for_post( int $post_id, array $options = [] ): string {
  $rendered = $options['rendered_content'] ?? null;
  $raw      = $options['raw_content'] ?? null;
  $elementor = $options['elementor_data'] ?? null;

  if ( $rendered !== null && $rendered !== '' ) {
    $from_rendered = fw_si_hero_extract_first_background_image_url( (string) $rendered );
    if ( $from_rendered !== '' ) {
      return $from_rendered;
    }
  }

  if ( $elementor !== null && is_string( $elementor ) && $elementor !== '' ) {
    $from_elementor = fw_si_hero_extract_first_background_image_url( $elementor );
    if ( $from_elementor !== '' ) {
      return $from_elementor;
    }
  }

  if ( $raw !== null && $raw !== '' ) {
    $from_raw = fw_si_hero_extract_first_background_image_url( (string) $raw );
    if ( $from_raw !== '' ) {
      return $from_raw;
    }
  }

  // Fallback: fetch when not provided (SERP runtime fallback).
  if ( $rendered === null && $raw === null ) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $rendered = apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
    $from_rendered = fw_si_hero_extract_first_background_image_url( (string) $rendered );
    if ( $from_rendered !== '' ) {
      return $from_rendered;
    }
    if ( $elementor === null ) {
      $elementor = get_post_meta( $post_id, '_elementor_data', true );
    }
    if ( is_string( $elementor ) && $elementor !== '' ) {
      $from_elementor = fw_si_hero_extract_first_background_image_url( $elementor );
      if ( $from_elementor !== '' ) {
        return $from_elementor;
      }
    }
    $raw = get_post_field( 'post_content', $post_id );
    if ( is_string( $raw ) && $raw !== '' ) {
      return fw_si_hero_extract_first_background_image_url( $raw );
    }
  }

  return '';
}
