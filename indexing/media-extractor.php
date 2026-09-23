<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Extract media search objects from a post
 *
 * @param int $post_id
 * @return array[] List of media index entries
 */
function fw_si_extract_media_from_post( int $post_id ): array {
	
  // =====================================================
  // MEDIA TYPE / GLOBAL MEDIA GUARDS (EARLY EXIT)
  // =====================================================

  // Global media toggle (future-proofing)
  if ( ! get_option( 'fw_si_enable_media', true ) ) {
    return [];
  }

  // Per-media-type toggle
  $allowed = get_option(
    'fw_si_enabled_media_types',
    fw_si_media_types() // default = all enabled
  );

  if ( ! in_array( 'image', $allowed, true ) ) {
    return [];
  }

  // =====================================================
  // CONTINUE ONLY IF IMAGES ARE ENABLED
  // =====================================================

  $post = get_post( $post_id );
  if ( ! $post || empty( $post->post_content ) ) {
    return [];
  }

  $media = [];

  // Load post HTML safely
  libxml_use_internal_errors(true);
  $dom = new DOMDocument();
  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
  $html = apply_filters( 'the_content', $post->post_content );

	$dom->loadHTML(
	  '<?xml encoding="utf-8" ?><body>' . $html . '</body>'
	);
  libxml_clear_errors();

  $images = $dom->getElementsByTagName('img');
  $i = 0;
  $taxonomies = function_exists( 'fw_si_indexed_post_taxonomies' )
    ? fw_si_indexed_post_taxonomies( (int) $post_id, $post )
    : [];

foreach ( $images as $img ) {

  $src = $img->getAttribute('src');
  if ( empty( $src ) ) continue;

  $alt = trim( $img->getAttribute('alt') );

  // Build media keywords from alt text
  $tokens   = fw_si_tokenize( $alt );
  $keywords = [];

  foreach ( $tokens as $t ) {
    $keywords[ $t ] = 1.0;
  }

  // Skip images with no meaningful text
  if ( empty( $keywords ) ) continue;

  $media[] = [
    'id'         => "media:inline:image:{$post_id}:{$i}", // STRING ID
    'type'       => 'image',
    'media_type' => 'image',
    'parent'     => $post_id,
    'vertical'   => 'media',
    'title'      => $alt ?: get_the_title( $post_id ),
    'keywords'   => $keywords,
    'meta'       => [
      'url'   => $src,
      'image' => $src,
      'alt'   => $alt,
      'taxonomies' => $taxonomies,
    ],
  ];

  $i++;
}

  return $media;
}