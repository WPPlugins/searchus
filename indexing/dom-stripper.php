<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Whether a string looks like code (JSON, JS, CSS, etc.) rather than prose. Used to strip code blobs from extracted body text (6.4.8).
 *
 * @param string $text Raw text content.
 * @return bool True if content appears to be code.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fw_si_text_looks_like_code( string $text ): bool {
  $t = trim( $text );
  // Short JS global assignment (e.g. WPBakery wpb-modifications) — check before length gate.
  if ( preg_match( '/^\s*window\.\w+\s*=\s*\d+\s*;?\s*$/i', $t ) ) {
    return true;
  }
  if ( strlen( $t ) < 50 ) {
    return false;
  }
  if ( preg_match( '/^\s*[\{\[]/', $t ) ) {
    return true;
  }
  if ( preg_match( '/^\s*(\/\*|\/\/|var\s+|let\s+|const\s+|function\s*\()/', $t ) ) {
    return true;
  }
  if ( preg_match( '/^\s*@(media|import|keyframes|charset)/', $t ) ) {
    return true;
  }
  if ( preg_match( '/^\s*<\?php/', $t ) ) {
    return true;
  }
  // IIFE (e.g. WooCommerce class swap, theme inline scripts) that can leak when script content appears in non-script nodes.
  if ( preg_match( '/^\s*\(\s*function\s*\(/', $t ) ) {
    return true;
  }
  // gtag / dataLayer snippet (often in theme "after" inline script).
  if ( strpos( $t, 'window.dataLayer' ) !== false && ( strpos( $t, 'gtag(' ) !== false || strpos( $t, 'dataLayer.push' ) !== false ) ) {
    return true;
  }
  return false;
}

/**
 * Whether one line from Crawl > Exclude CSS Classes matches an element's class attribute.
 *
 * - Class names are split on whitespace only (HTML/BEM: "site-footer" is one name).
 * - Match if any name equals the exclude line exactly, or any hyphen-separated segment of a name equals the line
 *   (e.g. "footer" matches "site-footer", "bottom-footer", and a lone class "footer").
 *
 * @param string $exclude_line Trimmed exclude list entry.
 * @param string $class_attr    Raw class attribute value.
 */
function fw_si_dom_class_excludes_matches_line( string $exclude_line, string $class_attr ): bool {
  $exclude_line = trim( $exclude_line );
  if ( $exclude_line === '' ) {
    return false;
  }
  $class = trim( preg_replace( '/\s+/', ' ', $class_attr ) );
  if ( $class === '' ) {
    return false;
  }
  $names = preg_split( '/\s+/', $class, -1, PREG_SPLIT_NO_EMPTY );
  foreach ( $names as $name ) {
    if ( $name === $exclude_line ) {
      return true;
    }
    $segments = explode( '-', $name );
    foreach ( $segments as $seg ) {
      if ( $seg !== '' && $seg === $exclude_line ) {
        return true;
      }
    }
  }
  return false;
}

/**
 * Remove WooCommerce related / upsell / cross-sell blocks from a content DOM.
 * Prevents neighbor product titles (e.g. HP on a Chromebook page) from entering keyword zones.
 *
 * @param DOMDocument $dom Content DOM.
 */
function fw_si_dom_strip_woo_related_blocks( DOMDocument $dom ): void {
  $xpath = new DOMXPath( $dom );
  $queries = [
    "//*[contains(concat(' ', normalize-space(@class), ' '), ' related ')]",
    "//*[contains(concat(' ', normalize-space(@class), ' '), ' upsells ')]",
    "//*[contains(concat(' ', normalize-space(@class), ' '), ' up-sells ')]",
    "//*[contains(concat(' ', normalize-space(@class), ' '), ' cross-sells ')]",
    "//*[contains(concat(' ', normalize-space(@class), ' '), ' crosssells ')]",
  ];
  $to_remove = [];
  foreach ( $queries as $q ) {
    foreach ( $xpath->query( $q ) as $el ) {
      $to_remove[] = $el;
    }
  }
  foreach ( $to_remove as $n ) {
    if ( $n->parentNode ) {
      $n->parentNode->removeChild( $n );
    }
  }
}

function fw_si_strip_excluded_nodes( DOMDocument $dom ) {
  $xpath = new DOMXPath($dom);
    
  // Remove non-content nodes that leak technical tokens. Collect first to avoid live-node-list iteration issues (all script/style/noscript removed including type="text/html").
  foreach ( [ 'script', 'style', 'noscript' ] as $tag ) {
    $list = $dom->getElementsByTagName( $tag );
    $to_remove = [];
    foreach ( $list as $node ) {
      $to_remove[] = $node;
    }
    foreach ( $to_remove as $node ) {
      if ( $node->parentNode ) {
        $node->parentNode->removeChild( $node );
      }
    }
  }

  // 6.4.8: Remove elements that are known code wrappers (wpb_raw_code, vc_raw_html, etc.) so CSS/JS/JSON don't leak into content_block_text/tokens.
  $code_wrapper_classes = array( 'wpb_raw_code', 'wpb_raw_html', 'vc_raw_html', 'vc_raw_code', 'elementor-widget-raw-html' );
  $to_remove = array();
  foreach ( $xpath->query( '//*[@class]' ) as $el ) {
    $class = trim( preg_replace( '/\s+/', ' ', (string) $el->getAttribute( 'class' ) ) );
    if ( $class === '' ) continue;
    $tokens = preg_split( '/\s+/', $class, -1, PREG_SPLIT_NO_EMPTY );
    $matched = false;
    foreach ( $code_wrapper_classes as $cw ) {
      if ( in_array( $cw, $tokens, true ) || strpos( $class, $cw ) !== false ) {
        $matched = true;
        break;
      }
    }
    if ( $matched ) {
      $to_remove[] = $el;
    }
  }
  $depth_fn = function ( $node ) {
    $d = 0;
    while ( $node ) {
      $d++;
      $node = $node->parentNode;
    }
    return $d;
  };
  if ( ! empty( $to_remove ) ) {
    usort( $to_remove, function ( $a, $b ) use ( $depth_fn ) {
      return $depth_fn( $b ) - $depth_fn( $a );
    } );
    foreach ( $to_remove as $n ) {
      if ( $n->parentNode ) {
        $n->parentNode->removeChild( $n );
      }
    }
  }

  // 6.4.8: Remove elements that have no child elements and whose text looks like code (JSON/CSS/JS blobs in divs etc.).
  $code_like = array();
  foreach ( $xpath->query( '//*[not(child::*)]' ) as $el ) {
    $raw = trim( (string) $el->textContent );
    if ( $raw !== '' && function_exists( 'fw_si_text_looks_like_code' ) && fw_si_text_looks_like_code( $raw ) ) {
      $code_like[] = $el;
    }
  }
  if ( ! empty( $code_like ) ) {
    usort( $code_like, function ( $a, $b ) use ( $depth_fn ) {
      return $depth_fn( $b ) - $depth_fn( $a );
    } );
    foreach ( $code_like as $n ) {
      if ( $n->parentNode ) {
        $n->parentNode->removeChild( $n );
      }
    }
  }

  // Always drop Woo related / upsell / cross-sell blocks from searchable HTML (ST-016).
  // Stored related IDs live on meta.filters.related_products — never as keyword text.
  if ( function_exists( 'fw_si_dom_strip_woo_related_blocks' ) ) {
    fw_si_dom_strip_woo_related_blocks( $dom );
  }

  // Exclude by class: whitespace-separated class names; exact match or hyphen-segment match (see fw_si_dom_class_excludes_matches_line).
  $classes_str = get_option( FW_SI_OPTION_EXCLUDE_CLASSES, '' );
  if ( $classes_str === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_CLASSES' ) ) {
    $classes_str = FW_SI_DEFAULT_EXCLUDE_CLASSES;
  }
  $to_remove = [];
  foreach ( preg_split( '/\r?\n/', $classes_str ) as $c ) {
    $c = trim( $c );
    if ( $c === '' ) {
      continue;
    }
    foreach ( $xpath->query( '//*[@class]' ) as $el ) {
      $class = trim( preg_replace( '/\s+/', ' ', (string) $el->getAttribute( 'class' ) ) );
      if ( $class === '' ) {
        continue;
      }
      if ( fw_si_dom_class_excludes_matches_line( $c, $class ) ) {
        $to_remove[] = $el;
      }
    }
  }
  // Remove deepest first so child nodes are removed before their matching parents.
  if ( ! empty( $to_remove ) ) {
    $depth = function ( $node ) {
      $d = 0;
      while ( $node ) {
        $d++;
        $node = $node->parentNode;
      }
      return $d;
    };
    usort( $to_remove, function ( $a, $b ) use ( $depth ) {
      return $depth( $b ) - $depth( $a );
    } );
    foreach ( $to_remove as $n ) {
      if ( $n->parentNode ) {
        $n->parentNode->removeChild( $n );
      }
    }
  }

  $ids_str = get_option( FW_SI_OPTION_EXCLUDE_IDS, '' );
  if ( $ids_str === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_IDS' ) ) {
    $ids_str = FW_SI_DEFAULT_EXCLUDE_IDS;
  }
  foreach ( preg_split( '/\r?\n/', $ids_str ) as $id ) {
    $id = trim( $id );
    if ( $id === '' ) continue;
    $id_esc = str_replace( "'", "''", $id );
    foreach ( $xpath->query( "//*[@id='{$id_esc}']" ) as $n ) {
      if ( $n->parentNode ) {
        $n->parentNode->removeChild( $n );
      }
    }
  }
}