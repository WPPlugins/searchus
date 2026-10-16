<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Fetch live page and extract title, meta description, and body excerpt.
 * Used for pages where post_content is empty (e.g. page builders).
 * Results are cached per request to avoid duplicate fetches during reindex.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build head data from post meta + rendered content (no HTTP round-trip).
 * Returns the same shape as fw_si_get_frontend_head_data() so callers don't
 * need branching logic. Used during bulk reindex to avoid ~300ms/post HTTP overhead.
 *
 * @param int          $post_id          Post ID.
 * @param WP_Post|null $post             Pre-fetched post object (avoids duplicate get_post).
 * @param string|null  $rendered_content Pre-rendered HTML from apply_filters('the_content'). Null = render internally.
 * @return array Same keys as fw_si_get_frontend_head_data().
 */
function fw_si_build_head_data_local( $post_id, $post = null, $rendered_content = null ) {
  static $cache = [];
  $pid = (int) $post_id;
  if ( isset( $cache[ $pid ] ) ) {
    return $cache[ $pid ];
  }

  if ( $post === null ) {
    $post = get_post( $post_id );
  }

  $title       = get_the_title( $post_id );
  $og_title    = '';
  $description = '';

  $seo_title = function_exists( 'fw_si_get_seo_meta_title' ) ? fw_si_get_seo_meta_title( $post_id ) : '';
  if ( $seo_title !== '' && ! preg_match( '/%[a-z_]{2,}%/', $seo_title ) ) {
    $title = $seo_title;
  }

  $active = get_option( 'active_plugins', [] );
  if ( ! is_array( $active ) ) {
    $active = [];
  }
  $og_keys = [];
  foreach ( $active as $path ) {
    if ( strpos( (string) $path, 'rank-math' ) !== false ) {
      $og_keys[] = 'rank_math_facebook_title';
    }
    if ( strpos( (string) $path, 'wordpress-seo' ) !== false ) {
      $og_keys[] = '_yoast_wpseo_opengraph-title';
    }
  }
  foreach ( $og_keys as $key ) {
    $val = get_post_meta( $post_id, $key, true );
    if ( is_string( $val ) && trim( $val ) !== '' && ! preg_match( '/%[a-z_]{2,}%/', $val ) ) {
      $og_title = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $val ) ) );
      break;
    }
  }

  if ( function_exists( 'fw_si_get_seo_meta_description_keys_order' ) ) {
    foreach ( fw_si_get_seo_meta_description_keys_order() as $key ) {
      $meta = get_post_meta( $post_id, $key, true );
      if ( is_string( $meta ) && trim( $meta ) !== '' ) {
        $description = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $meta ) ) );
        break;
      }
    }
  }

  $rendered = $rendered_content;
  if ( $rendered === null && $post && $post->post_content !== '' ) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter name.
    $rendered = (string) apply_filters( 'the_content', $post->post_content );
  }
  if ( ! is_string( $rendered ) ) {
    $rendered = '';
  }

  $h1       = '';
  $first_h2 = '';
  if ( $rendered !== '' ) {
    if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $rendered, $m ) ) {
      $h1 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
    }
    if ( preg_match( '/<h2[^>]*>(.*?)<\/h2>/is', $rendered, $m ) ) {
      $first_h2 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
    }
  }

  $content_block = '';
  $body_excerpt  = '';
  if ( $rendered !== '' && function_exists( 'fw_si_extract_main_content_block' ) ) {
    $content_block = fw_si_extract_main_content_block( $rendered );
  }
  if ( $content_block !== '' && function_exists( 'fw_si_extract_body_excerpt_from_html' ) ) {
    if ( function_exists( 'fw_si_strip_headings_and_links_from_html' ) ) {
      $body_excerpt = fw_si_extract_body_excerpt_from_html( fw_si_strip_headings_and_links_from_html( $content_block ) );
    } else {
      $body_excerpt = fw_si_extract_body_excerpt_from_html( $content_block );
    }
  }

  $result = [
    'title'         => $title,
    'og_title'      => $og_title,
    'h1'            => $h1,
    'first_h2'      => $first_h2,
    'description'   => $description,
    'body_excerpt'  => $body_excerpt,
    'content_block' => $content_block,
  ];
  $cache[ $pid ] = $result;
  return $result;
}

/**
 * Last successful full HTML body from fw_si_get_frontend_head_data() for this request, keyed by post ID.
 * Used for video+track discovery when main content_block omits a hero &lt;video&gt; (outside main/article).
 *
 * @param int $post_id Post ID.
 * @return string Raw HTML or ''.
 */
function fw_si_get_frontend_fetched_raw_html( int $post_id ): string {
	$map = isset( $GLOBALS['fw_si_frontend_fetch_raw_html'] ) && is_array( $GLOBALS['fw_si_frontend_fetch_raw_html'] )
		? $GLOBALS['fw_si_frontend_fetch_raw_html']
		: [];
	$key = (int) $post_id;
	return isset( $map[ $key ] ) && is_string( $map[ $key ] ) ? $map[ $key ] : '';
}

/**
 * @param int    $post_id Post ID.
 * @param string $html    Full page HTML from wp_remote_get.
 */
function fw_si_store_frontend_fetched_raw_html( int $post_id, string $html ): void {
	if ( $post_id <= 0 || $html === '' ) {
		return;
	}
	if ( ! isset( $GLOBALS['fw_si_frontend_fetch_raw_html'] ) || ! is_array( $GLOBALS['fw_si_frontend_fetch_raw_html'] ) ) {
		$GLOBALS['fw_si_frontend_fetch_raw_html'] = [];
	}
	$GLOBALS['fw_si_frontend_fetch_raw_html'][ (int) $post_id ] = $html;
}

function fw_si_get_frontend_head_data( $post_id ) {

  static $cache = [];

  $pid = (int) $post_id;
  if ( isset( $cache[ $pid ] ) ) {
    return $cache[ $pid ];
  }

  $url = get_permalink( $post_id );
  if ( ! $url ) {
    $empty = [ 'title' => '', 'og_title' => '', 'h1' => '', 'first_h2' => '', 'description' => '', 'body_excerpt' => '', 'content_block' => '' ];
    $cache[ $pid ] = $empty;
    return $empty;
  }

  $parsed = wp_parse_url( $url );
  if ( ! is_array( $parsed ) ) {
    $parsed = [];
  }
  $host     = $parsed['host'] ?? '';
  $is_local = $host && ( $host === 'localhost' || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.test' ) );

  $args = [
    'timeout' => 10,
    'headers' => [
      'User-Agent' => 'FW-Search-Indexer'
    ]
  ];

  if ( $is_local ) {
    $args['sslverify']          = false;
    $args['reject_unsafe_urls'] = false;
    // First try the permalink URL as-is (same hostname the browser uses). Works when the site is reachable at that host (e.g. via hosts + standard port).
    $response = wp_remote_get( $url, $args );
    $ok = ! is_wp_error( $response )
      && ( (int) wp_remote_retrieve_response_code( $response ) >= 200 && (int) wp_remote_retrieve_response_code( $response ) < 300 )
      && wp_remote_retrieve_body( $response ) !== '';
    if ( $ok ) {
      $html = wp_remote_retrieve_body( $response );
      fw_si_store_frontend_fetched_raw_html( $pid, is_string( $html ) ? $html : '' );
      $title = '';
      $og_title = '';
      $h1 = '';
      $first_h2 = '';
      $description = '';
      if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
        $title = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      }
      if ( preg_match( '/<meta\s+property=["\']og:title["\']\s+content=["\'](.*?)["\']/is', $html, $m ) ) {
        $og_title = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      }
      if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $html, $m ) ) {
        $h1 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      }
      if ( preg_match( '/<h2[^>]*>(.*?)<\/h2>/is', $html, $m ) ) {
        $first_h2 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      }
      if ( preg_match( '/<meta\s+name=["\']description["\']\s+content=["\'](.*?)["\']/is', $html, $m ) ) {
        $description = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
      }
      $body_excerpt = function_exists( 'fw_si_extract_body_excerpt_from_html' ) ? fw_si_extract_body_excerpt_from_html( $html ) : '';
      $content_block = function_exists( 'fw_si_extract_main_content_block' ) ? fw_si_extract_main_content_block( $html ) : '';
      $result = [
        'title'         => $title,
        'og_title'      => $og_title,
        'h1'            => $h1,
        'first_h2'      => $first_h2,
        'description'   => $description,
        'body_excerpt'  => $body_excerpt,
        'content_block' => $content_block,
      ];
      $cache[ $pid ] = $result;
      return $result;
    }
    // Fallback: rewrite to 127.0.0.1 with port so we hit the same server (e.g. DevKinsta). Use optional configured port if set.
    $path   = $parsed['path'] ?? '/';
    $query  = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';
    $scheme = ( $parsed['scheme'] ?? 'https' ) === 'https' ? 'https' : 'http';
    $port   = $parsed['port'] ?? null;
    $configured = get_option( 'fw_si_local_fetch_port', '' );
    if ( $configured !== '' && (int) $configured > 0 && (int) $configured < 65536 ) {
      $port = (int) $configured;
    }
    if ( $port === null || $port === '' ) {
      $home_parsed = wp_parse_url( home_url() );
      if ( is_array( $home_parsed ) && ! empty( $home_parsed['port'] ) && (int) $home_parsed['port'] > 0 ) {
        $port = (int) $home_parsed['port'];
      }
      $http_host = '';
      if ( isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ) {
        $http_host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
      }
      if ( ( $port === null || $port === '' ) && $http_host !== '' && strpos( $http_host, ':' ) !== false ) {
        $parts = explode( ':', $http_host );
        $maybe_port = (int) array_pop( $parts );
        if ( $maybe_port > 0 && $maybe_port < 65536 ) {
          $port = $maybe_port;
        }
      }
      if ( ( $port === null || $port === '' ) && $scheme === 'https' ) {
        $port = 8443;
      }
    }
    $port_s = ( $port && $port !== 80 && $port !== 443 ) ? ':' . $port : '';
    $url    = $scheme . '://127.0.0.1' . $port_s . $path . $query;
    $args['headers']['Host'] = $host;
  }

  $response = wp_remote_get( $url, $args );

  if ( is_wp_error( $response ) ) {
    fw_si_plugin_diagnostic_log( '[FW-SI frontend fetch] post_id=' . $pid . ' url=' . $url . ' error=' . $response->get_error_message() );
    $empty = [ 'title' => '', 'og_title' => '', 'h1' => '', 'first_h2' => '', 'description' => '', 'body_excerpt' => '', 'content_block' => '' ];
    $cache[ $pid ] = $empty;
    return $empty;
  }

  $code = (int) wp_remote_retrieve_response_code( $response );
  if ( $code < 200 || $code >= 300 ) {
    fw_si_plugin_diagnostic_log( '[FW-SI frontend fetch] post_id=' . $pid . ' url=' . $url . ' http_code=' . $code );
    $empty = [ 'title' => '', 'og_title' => '', 'h1' => '', 'first_h2' => '', 'description' => '', 'body_excerpt' => '', 'content_block' => '' ];
    $cache[ $pid ] = $empty;
    return $empty;
  }

  $html = wp_remote_retrieve_body( $response );
  if ( empty( $html ) ) {
    fw_si_plugin_diagnostic_log( '[FW-SI frontend fetch] post_id=' . $pid . ' url=' . $url . ' body_empty=1' );
    $empty = [ 'title' => '', 'og_title' => '', 'h1' => '', 'first_h2' => '', 'description' => '', 'body_excerpt' => '', 'content_block' => '' ];
    $cache[ $pid ] = $empty;
    return $empty;
  }

  fw_si_store_frontend_fetched_raw_html( $pid, $html );

  $title = '';
  $og_title = '';
  $h1 = '';
  $first_h2 = '';
  $description = '';

  // Extract <title>
  if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
    $title = trim(
      wp_strip_all_tags(
        fw_si_decode_extracted_text( $m[1] )
      )
    );
  }

  // Extract og:title (fallback when <title> empty)
  if ( preg_match( '/<meta\s+property=["\']og:title["\']\s+content=["\'](.*?)["\']/is', $html, $m ) ) {
    $og_title = trim(
      wp_strip_all_tags(
        fw_si_decode_extracted_text( $m[1] )
      )
    );
  }

  // Extract first H1 from rendered page (works for page builders)
  if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', $html, $m ) ) {
    $h1 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
  }

  // Extract first H2 (for H1 fallback chain when no H1)
  if ( preg_match( '/<h2[^>]*>(.*?)<\/h2>/is', $html, $m ) ) {
    $first_h2 = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $m[1] ) ) );
  }

  // Extract <meta name="description">
  if (
    preg_match(
      '/<meta\s+name=["\']description["\']\s+content=["\'](.*?)["\']/is',
      $html,
      $m
    )
  ) {
    $description = trim(
      wp_strip_all_tags(
        fw_si_decode_extracted_text( $m[1] )
      )
    );
  }

  // Extract body excerpt and content block for token extraction (single source of truth)
  $body_excerpt = fw_si_extract_body_excerpt_from_html( $html );
  $content_block = function_exists( 'fw_si_extract_main_content_block' )
    ? fw_si_extract_main_content_block( $html )
    : '';

  $result = [
    'title'         => $title,
    'og_title'      => $og_title,
    'h1'            => $h1,
    'first_h2'      => $first_h2,
    'description'   => $description,
    'body_excerpt'  => $body_excerpt,
    'content_block' => $content_block,
  ];
  $cache[ $pid ] = $result;
  return $result;
}

/**
 * Remove copyright and footer address lines from body excerpt text.
 * Keeps valid body copy (e.g. "Logos represent...") and strips "Copyright © ..." and trailing address lines.
 *
 * @param string $text Body excerpt or similar prose string.
 * @return string Text with copyright/address segments removed, trimmed.
 */
function fw_si_strip_copyright_and_footer_from_excerpt( string $text ): string {
  $text = trim( $text );
  if ( $text === '' ) {
    return '';
  }
  // Remove "Copyright © ..." or "Copyright &copy; ..." and everything after (footer copyright line).
  $text = preg_replace( '/\s*Copyright\s*(?:©|&copy;)\s*.*$/us', '', $text );
  // Remove trailing address-only line (e.g. "9201 W. State St., Suite 130, Boise, Idaho").
  $text = preg_replace( '/\s*\d{4,5}\s+[A-Z]\.?\s+State\s+St\.,?\s+Suite\s+\d+.+$/u', '', $text );
  return preg_replace( '/\s+/', ' ', trim( $text ) );
}

/**
 * Check if an element (or any ancestor) has inline style font-size below min_px (e.g. legal disclaimer at 11px).
 *
 * @param DOMNode $el Element to check (walk up to root).
 * @param int     $min_px Minimum font-size in px; below this is considered "small" and excluded from excerpt.
 * @return bool True if this element or an ancestor has style font-size: Npx with N < min_px.
 */
function fw_si_ancestor_has_font_size_below( DOMNode $el, int $min_px = 12 ): bool {
  $node = $el;
  while ( $node && $node->nodeType === XML_ELEMENT_NODE ) {
    if ( $node->hasAttribute( 'style' ) ) {
      $style = $node->getAttribute( 'style' );
      if ( preg_match( '/font-size\s*:\s*(\d+)\s*px/i', $style, $m ) && (int) $m[1] < $min_px ) {
        return true;
      }
    }
    $node = $node->parentNode;
  }
  return false;
}

/**
 * Get plain text from HTML excluding text inside elements with inline font-size below min_px (e.g. 11px disclaimers).
 * Strips script, style, noscript; then walks DOM and collects text only from nodes not under small font.
 *
 * @param string $html HTML fragment (e.g. content block).
 * @param int    $min_px Minimum font-size in px; text under smaller inline font is excluded.
 * @return string Concatenated text in document order, space-normalized.
 */
function fw_si_get_plain_text_excluding_small_font( string $html, int $min_px = 12 ): string {
  if ( $html === '' ) {
    return '';
  }
  libxml_use_internal_errors( true );
  $dom = new DOMDocument();
  $loaded = @$dom->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
  libxml_clear_errors();
  if ( ! $loaded ) {
    return preg_replace( '/\s+/', ' ', trim( wp_strip_all_tags( $html ) ) );
  }
  foreach ( array( 'script', 'style', 'noscript' ) as $tag ) {
    foreach ( $dom->getElementsByTagName( $tag ) as $node ) {
      if ( $node->parentNode ) {
        $node->parentNode->removeChild( $node );
      }
    }
  }
  $parts = array();
  $body = $dom->getElementsByTagName( 'body' )->item( 0 );
  if ( ! $body ) {
    return '';
  }
  $collect_text = function ( DOMNode $node ) use ( &$collect_text, $min_px, &$parts ) {
    if ( $node->nodeType === XML_TEXT_NODE ) {
      $text = trim( $node->textContent );
      if ( $text !== '' ) {
        $parent = $node->parentNode;
        if ( $parent && ! fw_si_ancestor_has_font_size_below( $parent, $min_px ) ) {
          $parts[] = $text;
        }
      }
      return;
    }
    if ( $node->nodeType !== XML_ELEMENT_NODE || ! $node->hasChildNodes() ) {
      return;
    }
    foreach ( $node->childNodes as $child ) {
      $collect_text( $child );
    }
  };
  $collect_text( $body );
  $out = implode( ' ', $parts );
  $out = (string) fw_si_decode_extracted_text( $out );
  return preg_replace( '/\s+/', ' ', trim( $out ) );
}

/**
 * Extract first 4+ paragraphs from page body for SERP description.
 * Option 1: collect from whole content block, take first N substantial chunks; exclude text with inline font-size < 12px (e.g. legal disclaimers).
 *
 * @param string $html Page HTML.
 * @param int    $max_chars Max characters (~600 to allow 4 paragraphs).
 * @return string Extracted text or empty.
 */
function fw_si_extract_body_excerpt_from_html( string $html, int $max_chars = 600 ): string {
  if ( function_exists( 'fw_si_strip_headings_and_links_from_html' ) ) {
    $html = fw_si_strip_headings_and_links_from_html( $html );
  }
  $content_block = fw_si_extract_main_content_block( $html );
  if ( $content_block === '' ) {
    return '';
  }

  $content_block = preg_replace(
    '/<p[^>]*class=["\'][^"\']*(?:post-excerpt|entry-excerpt)[^"\']*["\'][^>]*>.*?<\/p>/is',
    '',
    $content_block
  );

  // Option 1: one pass over full block; exclude text under inline font-size < 12px (disclaimers, etc.).
  $plain = fw_si_get_plain_text_excluding_small_font( $content_block, 12 );
  if ( $plain === '' ) {
    return '';
  }

  $strlen_fn = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
  $min_substantial = 40;
  $chunks = preg_split( '/(?<=[.!?])\s+(?=[A-Z])|\s{2,}/', $plain );
  $substantial = array();
  foreach ( $chunks as $c ) {
    $c = trim( $c );
    if ( $c !== '' && call_user_func( $strlen_fn, $c ) >= $min_substantial ) {
      $substantial[] = $c;
    }
  }
  $take = min( 4, count( $substantial ) ?: 1 );
  if ( $take > 0 && ! empty( $substantial ) ) {
    $built = implode( ' ', array_slice( $substantial, 0, $take ) );
  } else {
    $len = call_user_func( $strlen_fn, $plain );
    $built = $len <= 500 ? $plain : ( function_exists( 'mb_substr' ) ? mb_substr( $plain, 0, 497 ) : substr( $plain, 0, 497 ) ) . '...';
  }
  $built = preg_replace( '/\s+/', ' ', trim( $built ) );
  if ( $built === '' ) {
    return '';
  }
  $built = fw_si_strip_copyright_and_footer_from_excerpt( $built );
  if ( $built === '' ) {
    return '';
  }
  if ( function_exists( 'mb_strlen' ) ) {
    if ( mb_strlen( $built ) <= $max_chars ) {
      return $built;
    }
    return mb_substr( $built, 0, $max_chars - 3 ) . '...';
  }
  if ( strlen( $built ) <= $max_chars ) {
    return $built;
  }
  return substr( $built, 0, $max_chars - 3 ) . '...';
}

/**
 * Skip short hero paragraphs when more substantial body content exists.
 * When we have multiple substantial paragraphs, prefer the longest (body over hero).
 *
 * @param array $paragraphs Paragraph texts in order.
 * @param int   $min_substantial Min chars to count as substantial.
 * @return array Filtered paragraphs.
 */
function fw_si_skip_hero_paragraphs( array $paragraphs, int $min_substantial = 40 ): array {
  if ( count( $paragraphs ) < 2 ) {
    return $paragraphs;
  }
  $strlen_fn = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
  $short     = [];
  $long      = [];
  foreach ( $paragraphs as $p ) {
    if ( call_user_func( $strlen_fn, $p ) >= $min_substantial ) {
      $long[] = $p;
    } else {
      $short[] = $p;
    }
  }
  if ( count( $long ) >= 2 ) {
    // Hero is often 80–140 chars; body paragraphs are 100–200+. Prefer longer.
    $hero_max = 150;
    $longer = array_filter( $long, function ( $p ) use ( $strlen_fn, $hero_max ) {
      return call_user_func( $strlen_fn, $p ) > $hero_max;
    } );
    if ( count( $longer ) >= 1 ) {
      return array_values( $longer );
    }
    return $long;
  }
  if ( count( $long ) >= 1 ) {
    return $long;
  }
  return $paragraphs;
}

/**
 * Collect first substantial <p> and <blockquote> texts from HTML in document order.
 * Also collects from <div> blocks (WPBakery, Elementor, etc. often use divs instead of p).
 *
 * @param string $html HTML fragment.
 * @return array Non-empty paragraph texts in document order.
 */
function fw_si_collect_paragraphs_from_html( string $html ): array {
  $paragraphs = [];
  $strlen_fn  = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';

  // 1. <p> and <blockquote> — standard semantic blocks.
  if ( preg_match_all( '/<(p|blockquote)[^>]*>(.*?)<\/\1>/is', $html, $m, PREG_SET_ORDER ) ) {
    foreach ( $m as $match ) {
      $text = trim( wp_strip_all_tags( fw_si_decode_extracted_text( $match[2] ) ) );
      $text = preg_replace( '/\s+/', ' ', $text );
      if ( $text !== '' && call_user_func( $strlen_fn, $text ) >= 30 ) {
        $paragraphs[] = $text;
      }
    }
  }

  // 2. Fallback: strip all tags and split by sentence or double newline (no theme-specific class targeting).
  $plain = '';
  if ( count( $paragraphs ) < 2 ) {
    $plain = wp_strip_all_tags( $html );
    $plain = fw_si_decode_extracted_text( $plain );
    $plain = preg_replace( '/\s+/', ' ', trim( $plain ) );
    $chunks = preg_split( '/(?<=[.!?])\s+(?=[A-Z])|\s{2,}/', $plain );
    foreach ( $chunks as $c ) {
      $c = trim( $c );
      if ( $c !== '' && call_user_func( $strlen_fn, $c ) >= 40 ) {
        $paragraphs[] = $c;
      }
    }
  }

  // 3. Final fallback: first substantial prose block (plain is tag-stripped).
  if ( count( $paragraphs ) < 2 && strlen( $plain ) > 80 ) {
    $min = 80;
    for ( $i = 0; $i < min( strlen( $plain ) - $min, 3000 ); $i += 80 ) {
      $tail = substr( $plain, $i, 600 );
      $end = strpos( $tail, '. ', 80 );
      if ( $end !== false ) {
        $chunk = substr( $tail, 0, $end + 1 );
        $chunk_clean = trim( $chunk );
        if ( call_user_func( $strlen_fn, $chunk_clean ) >= $min
          && ! preg_match( '/^(var |function |\/\*|<\?|<!--)/', $chunk_clean ) ) {
          $paragraphs[] = $chunk_clean;
          break;
        }
      }
    }
    if ( empty( $paragraphs ) && call_user_func( $strlen_fn, $plain ) >= $min ) {
      $first = substr( $plain, 0, 500 );
      if ( ! preg_match( '/^(var |function |\/\*|<\?)/', trim( $first ) ) ) {
        $paragraphs[] = $first;
      }
    }
  }

  return array_values( array_unique( $paragraphs ) );
}

/**
 * Extract the main content block from HTML.
 * Prefer the largest block (main/article/body) to avoid grabbing sidebar/widget content.
 *
 * @param string $html Full page HTML.
 * @return string Inner HTML of main content block, or full HTML if not found.
 */
function fw_si_extract_main_content_block( string $html ): string {
  $candidates = [];
  if ( preg_match_all( '/<main[^>]*>(.*?)<\/main>/is', $html, $m ) ) {
    foreach ( $m[1] as $inner ) {
      $candidates[] = $inner;
    }
  }
  if ( preg_match_all( '/<article[^>]*>(.*?)<\/article>/is', $html, $m ) ) {
    foreach ( $m[1] as $inner ) {
      $candidates[] = $inner;
    }
  }
  if ( preg_match_all( '/<body[^>]*>(.*?)<\/body>/is', $html, $m ) ) {
    foreach ( $m[1] as $inner ) {
      $candidates[] = $inner;
    }
  } elseif ( ! empty( $candidates ) ) {
    // A fragment (rendered the_content) has no <body>; its <article>s are usually cards from an
    // embedded post grid or carousel, not the page. Keep the whole fragment in the running.
    $candidates[] = $html;
  }
  if ( empty( $candidates ) ) {
    return $html;
  }
  $best = $candidates[0];
  $best_len = strlen( $best );
  foreach ( $candidates as $c ) {
    $len = strlen( $c );
    if ( $len > $best_len ) {
      $best = $c;
      $best_len = $len;
    }
  }
  return $best;
}