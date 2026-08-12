<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fw_si_normalize_plural( string $word ): string {

  static $block = [
    'business','success','process','analysis',
    'glass','class','access','status',
    'news','series','species'
  ];

  if ( in_array( $word, $block, true ) ) {
    return $word;
  }

  $len = strlen( $word );
  if ( $len < 4 ) {
    return $word;
  }

  // policies → policy, cities → city (classic -y plurals).
  // Product-type singulars like hoodie ↔ hoodies belong in Intent → Synonyms, not dual stems.
  if ( str_ends_with( $word, 'ies' ) ) {
    return substr( $word, 0, -3 ) . 'y';
  }

  // glasses → glass
  if ( str_ends_with( $word, 'sses' ) ) {
    return substr( $word, 0, -2 );
  }

  // boxes / churches / brushes → box / church / brush
  if ( preg_match( '/(xes|ches|shes)$/', $word ) ) {
    return substr( $word, 0, -2 );
  }

  // products → product, graphics → graphic
  if (
    str_ends_with( $word, 's' ) &&
    ! str_ends_with( $word, 'ss' ) &&
    ! str_ends_with( $word, 'us' ) &&
    ! str_ends_with( $word, 'is' )
  ) {
    return substr( $word, 0, -1 );
  }

  return $word;
}

function fw_si_is_ascii( string $str ): bool {
  return preg_match( '/[^\x00-\x7F]/', $str ) === 0;
}

function fw_si_tokenize( $text ) {

  $text = preg_replace( '/<[^>]+>/', ' ', $text );

  $stop = [
    'the','and','with','for','that','this','from','into','your','are','was','were',
    'has','have','had','not','but','you','they','their','its','our','all','can','will'
  ];

  $text = mb_strtolower( fw_si_decode_extracted_text( $text ), 'UTF-8' );
  $text = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text );
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );

  $tokens = [];

  foreach ( explode( ' ', $text ) as $w ) {
    if ( $w === '' ) {
      continue;
    }

    $is_alpha = preg_match( '/^\p{L}+$/u', $w );

    if ( $is_alpha ) {
      if ( mb_strlen( $w, 'UTF-8' ) < 3 || in_array( $w, $stop, true ) ) {
        continue;
      }
      $tokens[] = fw_si_is_ascii( $w ) ? fw_si_normalize_plural( $w ) : $w;
    } elseif (
      mb_strlen( $w, 'UTF-8' ) >= 2
      && preg_match( '/^[\p{L}\p{N}]+$/u', $w )
      && preg_match( '/\p{L}/u', $w )
      && ! in_array( $w, $stop, true )
    ) {
      $tokens[] = $w;
    }
  }

  return array_values( $tokens );
}
