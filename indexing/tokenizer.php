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

  // Merchant stop-word list (Intent → Words) when set; else built-in above.
  $opt_key = defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw';
  $raw     = get_option( $opt_key, false );
  if ( $raw === false && defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ) {
    $raw = FW_SI_DEFAULT_STOP_WORDS;
  }
  if ( is_string( $raw ) && trim( $raw ) !== '' ) {
    $custom = [];
    foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: [] as $line ) {
      $sw = strtolower( trim( (string) $line ) );
      if ( $sw !== '' ) {
        $custom[] = $sw;
      }
    }
    if ( $custom !== [] ) {
      $stop = $custom;
    }
  }

  $short_keep = function_exists( 'fw_si_short_words_keep_map' ) ? fw_si_short_words_keep_map() : [];

  $decoded = fw_si_decode_extracted_text( $text );
  if ( function_exists( 'fw_si_fold_typography' ) ) {
    $decoded = fw_si_fold_typography( $decoded );
  }
  $text = mb_strtolower( $decoded, 'UTF-8' );
  $text = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text );
  $text = preg_replace( '/\s+/', ' ', trim( $text ) );

  $tokens = [];

  foreach ( explode( ' ', $text ) as $w ) {
    if ( $w === '' ) {
      continue;
    }

    $is_alpha = preg_match( '/^\p{L}+$/u', $w );

    if ( $is_alpha ) {
      $len = mb_strlen( $w, 'UTF-8' );
      // Intent → Words: listed shorts beat the stop list (so Keep “it” for IT support works).
      if ( $len === 2 && isset( $short_keep[ $w ] ) ) {
        $tokens[] = $w;
        continue;
      }
      if ( $len === 3 && str_ends_with( $w, 's' ) && isset( $short_keep[ substr( $w, 0, 2 ) ] ) ) {
        $tokens[] = substr( $w, 0, 2 );
        continue;
      }
      if ( in_array( $w, $stop, true ) ) {
        continue;
      }
      if ( $len < 3 ) {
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
