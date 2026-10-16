<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Admin query test: /wp-admin/?fw_si_search_test=...&_wpnonce=...
 * Nonce action: fw_si_query_test (use wp_nonce_url on admin_url + query args).
 * Requires SearchUs Dev Tools companion plugin (FW_SEARCHUS_DEV_TOOLS_LOADED).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', function () {
  if ( ! is_admin() ) {
    return;
  }
  if ( ! current_user_can( 'manage_options' ) ) {
    return;
  }
  if ( ! isset( $_GET['fw_si_search_test'] ) ) {
    return;
  }

  if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ), 'fw_si_query_test' ) ) {
    header( 'Content-Type: text/plain; charset=utf-8' );
    status_header( 403 );
    echo "Invalid or missing _wpnonce. Use wp_nonce_url( add_query_arg( 'fw_si_search_test', 'your-query', admin_url() ), 'fw_si_query_test' ) or the Dev Tools \"Test search\" link.\n";
    exit;
  }

  $raw_query = sanitize_text_field( wp_unslash( $_GET['fw_si_search_test'] ) );
  if ( $raw_query === '' ) {
    return;
  }

  if ( ! function_exists( 'fw_si_dev_tools_plugin_loaded' ) || ! fw_si_dev_tools_plugin_loaded() ) {
    header( 'Content-Type: text/plain; charset=utf-8' );
    status_header( 403 );
    echo "SearchUs query test requires the SearchUs Dev Tools companion plugin to be installed and activated.\n";
    exit;
  }

  // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Nonce verified above for fw_si_query_test; additional flags are same request.
  header('Content-Type: text/plain; charset=utf-8');
  $show_all  = ( $raw_query === '*' || $raw_query === '__all__' );
  $query     = $show_all ? '*' : $raw_query;

  $tier = function_exists( 'fw_si_tier' ) ? fw_si_tier() : 'free';
  echo esc_html( "BACKEND: API (index and search run on search service)\n" );
  echo esc_html( 'TIER: ' . strtoupper( (string) $tier ) . "\n" );
  echo "---------------------------------\n";

  $expansion_mode = function_exists( 'fw_si_config' ) ? fw_si_config( 'intent_expansion_mode', 'balanced' ) : 'balanced';
  $force_fallback = isset( $_GET['fallback'] ) && sanitize_key( wp_unslash( $_GET['fallback'] ) ) === '1';

  if ( $force_fallback ) {
    add_filter( 'fw_si_force_synonym_fallback', '__return_true' );
    echo "SYNONYM MAP: FORCED FALLBACK (live resolution via ?fallback=1)\n";
  } else {
    echo "SYNONYM MAP: FALLBACK (live resolution)\n";
  }
  echo esc_html( 'EXPANSION MODE: ' . strtoupper( (string) $expansion_mode ) . "\n" );
  echo "---------------------------------\n";

  $trace_hero = isset( $_GET['trace_hero'] ) && sanitize_key( wp_unslash( $_GET['trace_hero'] ) ) === '1';
  $payload_options = $trace_hero ? [ 'trace_hero' => true ] : [];
  $want_debug = isset( $_GET['debug'] ) && sanitize_key( wp_unslash( $_GET['debug'] ) ) === '1';

  if ( ! function_exists( 'fw_si_get_search_results' ) ) {
    echo "Search API not available (fw_si_get_search_results missing).\n";
    exit;
  }

  if ( $want_debug ) {
    if ( function_exists( 'fw_si_query_api' ) ) {
      echo "DEBUG MODE: ?debug=1 — POST /v1/debug/query (matches, score, score_original, boosts, display)\n";
      echo "---------------------------------\n\n";
      $debug_payload = fw_si_query_api( $query, [ 'debug' => true ] );
      if ( is_array( $debug_payload ) && ! empty( $debug_payload['_error'] ) ) {
        echo "DEBUG QUERY ERROR:\n";
        echo wp_json_encode( $debug_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
      } else {
        echo wp_json_encode( $debug_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
      }
      echo "\n---------------------------------\n\n";
    } else {
      echo "?debug=1 requested but fw_si_query_api is not available.\n\n---------------------------------\n\n";
    }
  }

  $payload = fw_si_get_search_results( $query, $payload_options );
  if ( $trace_hero && ( ! is_array( $payload['all'] ?? null ) || empty( $payload['all'] ) ) ) {
    $payload = fw_si_get_search_results( '*', $payload_options );
  }

  $all_tab = function_exists( 'fw_si_get_all_tab_settings' ) ? fw_si_get_all_tab_settings( 'serp' ) : [ 'mode' => 'score', 'types' => [] ];
  echo esc_html( 'Query: ' . $query . "\n" );
  echo esc_html( 'ALL TAB: ' . ( $all_tab['mode'] === 'group' ? 'By group' : 'By score' ) . ' (types: ' . implode( ', ', $all_tab['types'] ) . ")\n" );
  echo "---------------------------------\n\n";
  echo "API OUTPUT (SERP payload — POST /v1/query + plugin enrichments — what the SERP uses):\n\n";
  echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";

  if ( $trace_hero ) {
    echo "\n---------------------------------\n";
    echo "HERO TRACE (?trace_hero=1):\n";
    $content_ids  = is_array( $payload['content'] ?? null ) ? $payload['content'] : [];
    $product_ids = is_array( $payload['products'] ?? null ) ? $payload['products'] : [];
    $trace_ids   = array_values( array_unique( array_merge( $content_ids, $product_ids ) ) );
    $hero_images = is_array( $payload['hero_images'] ?? null ) ? $payload['hero_images'] : [];
    foreach ( $trace_ids as $pid ) {
      $pid_key     = (string) $pid;
      $resolved_id = function_exists( 'fw_si_resolve_post_id' ) ? fw_si_resolve_post_id( $pid ) : ( is_numeric( $pid ) ? (int) $pid : null );
      $indexed_hero = $hero_images[ $pid_key ] ?? '';
      $featured_url = '';
      if ( $resolved_id !== null && $resolved_id > 0 ) {
        $thumb_id     = get_post_thumbnail_id( $resolved_id );
        $featured_url = $thumb_id ? (string) wp_get_attachment_image_url( $thumb_id, 'medium' ) : '';
      }
      $source = $indexed_hero !== '' ? 'indexed_hero_image' : ( $featured_url !== '' ? 'featured_image_fallback' : 'runtime_fallback_chain' );
      echo esc_html(
        sprintf(
          'ID: %1$s resolved_post_id: %2$s hero_source: %3$s hero_images[id]: %4$s featured: %5$s',
          $pid_key,
          $resolved_id === null ? 'n/a' : (string) $resolved_id,
          $source,
          $indexed_hero !== '' ? $indexed_hero : '[empty]',
          $featured_url !== '' ? $featured_url : '[empty]'
        )
      ) . "\n";
    }
  }

  // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended
  exit;
}, 1 );