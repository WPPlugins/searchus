<?php
/**
 * Internal backlink text for the page a link opens. On by default.
 *
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether this site should send link text on the next index.
 */
function fw_si_inbound_links_enabled(): bool {
	return (bool) get_option( 'fw_si_inbound_links', true );
}

/**
 * Read outbound links from the content DOM without changing the DOM.
 * Always available for AI linked_products even when inbound scoring is off.
 *
 * @param DOMDocument $dom Prepared content DOM. Not modified.
 * @return array<int, array{text:string,url:string,before:string,after:string,place:string}>
 */
function fw_si_inbound_collect( DOMDocument $dom ): array {
	$anchors = [];
	foreach ( $dom->getElementsByTagName( 'a' ) as $node ) {
		if ( $node instanceof DOMElement ) {
			$anchors[] = $node;
		}
	}
	$links = [];
	foreach ( $anchors as $anchor ) {
		$link = fw_si_inbound_link_from_anchor( $anchor );
		if ( $link !== null ) {
			$links[] = $link;
		}
	}
	return $links;
}

/**
 * Read links from the content DOM and remove their words from that DOM.
 * The words around each link stay. Menu labels are added separately.
 *
 * @param DOMDocument $dom Prepared content DOM. Modified when a link is removed.
 * @return array<int, array{text:string,url:string,before:string,after:string,place:string}>
 */
function fw_si_inbound_collect_and_strip( DOMDocument $dom ): array {
	$anchors = [];
	foreach ( $dom->getElementsByTagName( 'a' ) as $node ) {
		if ( $node instanceof DOMElement ) {
			$anchors[] = $node;
		}
	}
	$links = [];
	foreach ( $anchors as $anchor ) {
		$link = fw_si_inbound_link_from_anchor( $anchor );
		while ( $anchor->firstChild ) {
			$anchor->removeChild( $anchor->firstChild );
		}
		if ( $link !== null ) {
			$links[] = $link;
		}
	}
	return $links;
}

/**
 * @return array{text:string,url:string,before:string,after:string,place:string}|null
 */
function fw_si_inbound_link_from_anchor( DOMElement $anchor ): ?array {
	$url = trim( (string) $anchor->getAttribute( 'href' ) );
	if ( ! fw_si_inbound_url_allowed( $url ) ) {
		return null;
	}
	$text = trim( preg_replace( '/\s+/u', ' ', (string) $anchor->textContent ) );
	if ( $text === '' ) {
		$imgs = $anchor->getElementsByTagName( 'img' );
		if ( $imgs->length > 0 && $imgs->item( 0 ) instanceof DOMElement ) {
			$text = trim( (string) $imgs->item( 0 )->getAttribute( 'alt' ) );
		}
		if ( $text === '' ) {
			$text = trim( (string) $anchor->getAttribute( 'title' ) );
		}
	}
	$parts = fw_si_inbound_sentence_parts( $anchor, $text );
	return [
		'text'   => $text,
		'url'    => $url,
		'before' => $parts[0],
		'after'  => $parts[1],
		'place'  => fw_si_inbound_place( $anchor, $url ),
	];
}

/**
 * Menu and footer labels from the menus WordPress stores. No extra page fetch.
 * Sent with the index only while the option is on. The API counts them once.
 *
 * @return array<int, array{text:string,url:string,before:string,after:string,place:string}>
 */
function fw_si_inbound_nav_menu_links(): array {
	static $cached = null;
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$cached = [];
	if ( ! function_exists( 'wp_get_nav_menus' ) || ! function_exists( 'wp_get_nav_menu_items' ) ) {
		return $cached;
	}
	$locations = function_exists( 'get_nav_menu_locations' ) ? get_nav_menu_locations() : [];
	$footer_ids = [];
	if ( is_array( $locations ) ) {
		foreach ( $locations as $location => $menu_id ) {
			if ( is_string( $location ) && stripos( $location, 'footer' ) !== false ) {
				$footer_ids[ (int) $menu_id ] = true;
			}
		}
	}
	$menus = wp_get_nav_menus();
	if ( ! is_array( $menus ) ) {
		return $cached;
	}
	foreach ( $menus as $menu ) {
		if ( ! isset( $menu->term_id ) ) {
			continue;
		}
		$place = isset( $footer_ids[ (int) $menu->term_id ] ) ? 'footer' : 'menu';
		$items = wp_get_nav_menu_items( (int) $menu->term_id );
		if ( ! is_array( $items ) ) {
			continue;
		}
		foreach ( $items as $item ) {
			$url  = isset( $item->url ) ? (string) $item->url : '';
			$text = isset( $item->title ) ? trim( (string) $item->title ) : '';
			if ( $text === '' || ! fw_si_inbound_url_allowed( $url ) ) {
				continue;
			}
			$cached[] = [
				'text'   => $text,
				'url'    => $url,
				'before' => '',
				'after'  => '',
				'place'  => fw_si_inbound_place_for_url( $url, $place ),
			];
		}
	}
	return $cached;
}

/**
 * @param string $url Absolute or relative address.
 */
function fw_si_inbound_url_allowed( string $url ): bool {
	$url = trim( $url );
	if ( $url === '' || str_starts_with( $url, '#' ) || str_starts_with( strtolower( $url ), 'mailto:' ) || str_starts_with( strtolower( $url ), 'tel:' ) || str_starts_with( strtolower( $url ), 'javascript:' ) ) {
		return false;
	}
	$path = fw_si_inbound_url_path( $url );
	if ( $path === '/' || $path === '' ) {
		return false;
	}
	$leaf = strtolower( (string) substr( strrchr( $path, '/' ) ?: $path, 1 ) );
	if ( in_array( $leaf, [ 'cart', 'checkout', 'basket' ], true ) ) {
		return false;
	}
	$home = wp_parse_url( home_url() );
	$link = wp_parse_url( $url );
	if ( is_array( $link ) && ! empty( $link['host'] ) && is_array( $home ) && ! empty( $home['host'] ) ) {
		if ( strtolower( (string) $link['host'] ) !== strtolower( (string) $home['host'] ) ) {
			return false;
		}
	}
	return true;
}

function fw_si_inbound_url_path( string $url ): string {
	$parsed = wp_parse_url( $url );
	$path   = is_array( $parsed ) && isset( $parsed['path'] ) ? (string) $parsed['path'] : $url;
	$path   = (string) strtok( $path, '?#' );
	if ( $path !== '/' ) {
		$path = rtrim( $path, '/' );
	}
	return $path === '' ? '/' : $path;
}

function fw_si_inbound_place_for_url( string $url, string $place ): string {
	$path = strtolower( fw_si_inbound_url_path( $url ) );
	$leaf = (string) substr( strrchr( $path, '/' ) ?: $path, 1 );
	if ( in_array( $leaf, [ 'my-account', 'account', 'login', 'wp-login.php' ], true ) || str_contains( $path, '/my-account' ) ) {
		return 'menu';
	}
	return $place;
}

function fw_si_inbound_place( DOMElement $anchor, string $url ): string {
	$place = 'body';
	for ( $node = $anchor->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
		$tag = strtolower( $node->nodeName );
		$mark = strtolower( $node->getAttribute( 'class' ) . ' ' . $node->getAttribute( 'id' ) );
		if ( $tag === 'footer' || preg_match( '/(^|[^a-z])(footer|site-footer)([^a-z]|$)/', $mark ) ) {
			$place = 'footer';
			break;
		}
		if ( $tag === 'header' || $tag === 'nav' || preg_match( '/(^|[^a-z])(header|nav|navigation|site-header|menu)([^a-z]|$)/', $mark ) ) {
			$place = 'menu';
			break;
		}
	}
	return fw_si_inbound_place_for_url( $url, $place );
}

/**
 * @return array{0:string,1:string}
 */
function fw_si_inbound_sentence_parts( DOMElement $anchor, string $text ): array {
	$parent = $anchor->parentNode;
	$block  = $parent instanceof DOMNode ? trim( preg_replace( '/\s+/u', ' ', (string) $parent->textContent ) ) : '';
	if ( $text === '' || $block === '' ) {
		return [ '', '' ];
	}
	$pos = mb_stripos( $block, $text );
	if ( $pos === false ) {
		return [ '', '' ];
	}
	$before = mb_substr( $block, 0, $pos );
	$after  = mb_substr( $block, $pos + mb_strlen( $text ) );
	$before_bits = preg_split( '/[.!?]/u', $before );
	$after_bits  = preg_split( '/[.!?]/u', $after );
	$before_sentence = is_array( $before_bits ) ? (string) end( $before_bits ) : '';
	$after_sentence  = is_array( $after_bits ) ? (string) ( $after_bits[0] ?? '' ) : '';
	return [ trim( $before_sentence ), trim( $after_sentence ) ];
}
