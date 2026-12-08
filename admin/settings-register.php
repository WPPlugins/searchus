<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Settings API sanitize/register callbacks run after core verifies the options form nonce.

add_action( 'admin_init', function () {

  // =========================
  // BASE SETTINGS
  // =========================

  register_setting( 'fw_si_settings', FW_SI_OPTION_SITEMAP, [
    'type'              => 'string',
    'sanitize_callback' => function ( $v ) {
      $key = FW_SI_OPTION_SITEMAP;
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '' );
        return is_string( $existing ) ? $existing : '';
      }
      $v = is_string( $v ) ? trim( str_replace( "\0", '', $v ) ) : '';
      if ( $v === '' ) {
        return '';
      }
      if ( preg_match( '#^https?://#i', $v ) ) {
        return esc_url_raw( $v );
      }
      return sanitize_text_field( $v );
    },
    'default' => '',
  ] );
  register_setting( 'fw_si_settings', FW_SI_OPTION_EXCLUDE_URLS, [
    'type'              => 'string',
    'sanitize_callback' => function ( $v ) {
      $key = FW_SI_OPTION_EXCLUDE_URLS;
      // options.php omits disabled fields (e.g. textarea when Settings Lock is on). Do not coerce to '' — that wiped "/" on every save while locked.
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '/' );
        return is_string( $existing ) ? $existing : '/';
      }
      $raw = is_string( $v ) ? $v : '';
      if ( function_exists( 'fw_si_sanitize_exclude_urls_raw_for_storage' ) ) {
        return fw_si_sanitize_exclude_urls_raw_for_storage( $raw );
      }
      $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
      $raw = str_replace( "\0", '', $raw );
      $lines = array_map( 'trim', explode( "\n", $raw ) );
      $lines = array_values( array_filter( $lines, function ( $line ) {
        return $line !== '';
      } ) );
      $lines = array_slice( array_unique( $lines ), 0, 2000 );
      return implode( "\n", $lines );
    },
    'default' => '/',
  ] );
  register_setting( 'fw_si_settings', FW_SI_OPTION_EXCLUDE_CLASSES, [
    'type'              => 'string',
    'sanitize_callback' => function ( $v ) {
      $key = FW_SI_OPTION_EXCLUDE_CLASSES;
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '' );
        return is_string( $existing ) ? $existing : '';
      }
      $raw = is_string( $v ) ? $v : '';
      $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
      $raw = str_replace( "\0", '', $raw );
      $lines = array_map( 'trim', explode( "\n", $raw ) );
      $lines = array_values( array_filter( $lines, function ( $line ) {
        return $line !== '';
      } ) );
      $lines = array_map( 'sanitize_text_field', $lines );
      $lines = array_slice( array_unique( $lines ), 0, 500 );
      return implode( "\n", $lines );
    },
    'default' => '',
  ] );
  register_setting( 'fw_si_settings', FW_SI_OPTION_EXCLUDE_IDS, [
    'type'              => 'string',
    'sanitize_callback' => function ( $v ) {
      $key = FW_SI_OPTION_EXCLUDE_IDS;
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '' );
        return is_string( $existing ) ? $existing : '';
      }
      $raw = is_string( $v ) ? $v : '';
      $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
      $raw = str_replace( "\0", '', $raw );
      $lines = array_map( 'trim', explode( "\n", $raw ) );
      $lines = array_values( array_filter( $lines, function ( $line ) {
        return $line !== '';
      } ) );
      $lines = array_map( 'sanitize_text_field', $lines );
      $lines = array_slice( array_unique( $lines ), 0, 500 );
      return implode( "\n", $lines );
    },
    'default' => '',
  ] );
  register_setting( 'fw_si_settings', FW_SI_OPTION_STOP_WORDS, [
    'type'              => 'string',
    'sanitize_callback' => function ( $v ) {
      $key = FW_SI_OPTION_STOP_WORDS;
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ? FW_SI_DEFAULT_STOP_WORDS : '' );
        return is_string( $existing ) ? $existing : '';
      }
      $raw = is_string( $v ) ? $v : '';
      $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
      $raw = str_replace( "\0", '', $raw );
      $lines = array_map( 'trim', explode( "\n", $raw ) );
      $lines = array_values( array_filter( $lines, function ( $line ) {
        return $line !== '';
      } ) );
      $lines = array_map( function ( $line ) {
        return strtolower( sanitize_text_field( $line ) );
      }, $lines );
      $lines = array_slice( array_unique( $lines ), 0, 500 );
      return implode( "\n", $lines );
    },
    'default' => ( defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ? FW_SI_DEFAULT_STOP_WORDS : '' ),
  ] );

  // Multi-User Mode (takeover detection & tab sync).
  register_setting( 'fw_si_settings', 'fw_si_multi_user_mode', [
    'type'              => 'boolean',
    'sanitize_callback' => function ( $v ) {
      return (bool) $v;
    },
    'default' => false,
  ] );

  /**
   * Raw synonym source of truth (textarea or bulk upload overwrite).
   * Parsed at runtime by intent/synonyms.php; sanitized on save via fw_si_sanitize_intent_synonyms_raw_option().
   */
  register_setting( 'fw_si_settings', 'fw_si_intent_synonyms_raw', [
    'type'              => 'string',
    'sanitize_callback' => 'fw_si_sanitize_intent_synonyms_raw_option',
    'default'           => '',
  ] );

  /**
   * WooCommerce variant option aliases (SERP preselect). Same format as intent synonyms.
   */
  register_setting( 'fw_si_settings', 'fw_si_wc_variant_aliases_raw', [
    'type'              => 'string',
    'sanitize_callback' => 'fw_si_sanitize_wc_variant_aliases_raw_option',
    'default'           => '',
  ] );

  /**
   * Intent → Words: short words keep / ignore (one word per line).
   */
  register_setting( 'fw_si_settings', 'fw_si_short_words_keep_raw', [
    'type'              => 'string',
    'sanitize_callback' => static function ( $v ) {
      $key = 'fw_si_short_words_keep_raw';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '' );
        return is_string( $existing ) ? $existing : '';
      }
      return function_exists( 'fw_si_sanitize_short_words_raw_option' )
        ? fw_si_sanitize_short_words_raw_option( $v )
        : '';
    },
    'default'           => '',
  ] );
  register_setting( 'fw_si_settings', 'fw_si_short_words_ignore_raw', [
    'type'              => 'string',
    'sanitize_callback' => static function ( $v ) {
      $key = 'fw_si_short_words_ignore_raw';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST[ $key ] ) ) {
        $existing = get_option( $key, '' );
        return is_string( $existing ) ? $existing : '';
      }
      return function_exists( 'fw_si_sanitize_short_words_raw_option' )
        ? fw_si_sanitize_short_words_raw_option( $v )
        : '';
    },
    'default'           => '',
  ] );

  register_setting( 'fw_si_settings', 'fw_si_config', [
    'type' => 'array',
    'sanitize_callback' => function ( $config ) {

      $config = is_array( $config ) ? $config : [];

		// WordPress default search: FunnelWon-only controls are disabled client-side and omitted from POST.
		// Merge previous fw_si_config so one save does not strip keys that were not submitted.
		$posted_search_src = isset( $_POST['fw_si_search_result_source'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['fw_si_search_result_source'] ) )
			: '';
		if ( $posted_search_src === '' || ! in_array( $posted_search_src, [ 'wp_default', 'funnelwon' ], true ) ) {
			$posted_search_src = (string) get_option( 'fw_si_search_result_source', 'funnelwon' );
		}
		if ( $posted_search_src === 'wp_default' ) {
			$prev_cfg = get_option( 'fw_si_config', [] );
			if ( is_array( $prev_cfg ) && $prev_cfg !== [] ) {
				$config = array_merge( $prev_cfg, $config );
			}
		}

		// FunnelWon search + WordPress/theme SERP: layout fields are disabled client-side and omitted from POST.
		// Merge previous fw_si_config so one save does not revert SERP layout keys to code fallbacks.
		if ( $posted_search_src === 'funnelwon' ) {
			$posted_serp_tpl = isset( $_POST['fw_si_serp_template'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['fw_si_serp_template'] ) )
				: '';
			if ( $posted_serp_tpl === '' || ! in_array( $posted_serp_tpl, [ 'theme', 'funnelwon' ], true ) ) {
				$posted_serp_tpl = (string) get_option( 'fw_si_serp_template', 'funnelwon' );
			}
			if ( $posted_serp_tpl === 'theme' ) {
				$prev_cfg = get_option( 'fw_si_config', [] );
				if ( is_array( $prev_cfg ) && $prev_cfg !== [] ) {
					$config = array_merge( $prev_cfg, $config );
				}
			}
		}

		// -------------------------
		// Canonicalized Ranking Weights (read from POST during save, fallback to DB)
		// -------------------------

		$def = fw_si_config_defaults();
		$config['title_weight']    = isset( $_POST['fw_si_rank_title'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_title'] ) )
			: (float) get_option( 'fw_si_rank_title', $def['title_weight'] );

		$config['body_weight']     = isset( $_POST['fw_si_rank_body'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_body'] ) )
			: (float) get_option( 'fw_si_rank_body', $def['body_weight'] );

		$config['media_weight']    = isset( $_POST['fw_si_rank_media'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_media'] ) )
			: (float) get_option( 'fw_si_rank_media', 1 );

		// -------------------------
		// Extended Heading & Body Weights (fallback-safe)
		// -------------------------

		$config['h1_weight']      = isset( $_POST['fw_si_rank_h1'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_h1'] ) )
			: (float) get_option( 'fw_si_rank_h1', $def['h1_weight'] );

		$config['h2_weight']      = isset( $_POST['fw_si_rank_h2'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_h2'] ) )
			: (float) get_option( 'fw_si_rank_h2', $def['h2_weight'] );

		$config['h3plus_weight']  = isset( $_POST['fw_si_rank_h3plus'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_h3plus'] ) )
			: (float) get_option( 'fw_si_rank_h3plus', $def['h3plus_weight'] );

		$config['emphasis_weight'] = isset( $_POST['fw_si_rank_emphasis'] )
			? (float) sanitize_text_field( wp_unslash( $_POST['fw_si_rank_emphasis'] ) )
			: (float) get_option( 'fw_si_rank_emphasis', $def['emphasis_weight'] );

		// -------------------------
		// Body tag bucket (sanitized)
		// -------------------------

		if ( isset( $config['body_tags'] ) ) {

		  // Accept both legacy array shape and normal comma-separated text input.
		  $raw_input = $config['body_tags'];
		  if ( is_array( $raw_input ) ) {
			$raw_input = implode( ',', array_map( 'strval', $raw_input ) );
		  }
		  $raw  = strtolower( (string) $raw_input );
		  $tags = array_filter( array_map( 'trim', explode( ',', $raw ) ) );

		  $blacklist = [
			'html','head','body','title',
			'h1','h2','h3','h4','h5','h6',

			// ⬇️ ADDED — emphasis tags must never be body tags
			'strong','em','i',

			'script','style','link','meta','noscript'
		  ];

		  $tags = array_filter( $tags, function ( $tag ) use ( $blacklist ) {
			if ( in_array( $tag, $blacklist, true ) ) return false;
			return preg_match( '/^[a-z][a-z0-9]*$/', $tag );
		  });

		  $config['body_tags'] = array_values( array_unique( $tags ) );
		}

		if ( isset( $config['blog_multiplier'] ) ) {
		  $config['blog_multiplier'] = (float) $config['blog_multiplier'];
		}

		if ( isset( $config['page_multiplier'] ) ) {
		  $config['page_multiplier'] = (float) $config['page_multiplier'];
		}

		if ( isset( $config['product_multiplier'] ) ) {
		  $config['product_multiplier'] = (float) $config['product_multiplier'];
		}

		if ( isset( $config['homepage_boost'] ) ) {
		  $config['homepage_boost'] = (float) $config['homepage_boost'];
		}

		// URL depth: On/Off (hardcoded curve for depth 1+ when On)
		if ( isset( $config['url_depth_enabled'] ) ) {
		  $config['url_depth_enabled'] = ( $config['url_depth_enabled'] === '1' || $config['url_depth_enabled'] === true );
		}

		if ( isset( $config['serp_fallback_text'] ) ) {
		  $config['serp_fallback_text'] = is_string( $config['serp_fallback_text'] )
		    ? trim( wp_kses_post( wp_unslash( $config['serp_fallback_text'] ) ) )
		    : '';
		}

		// All Tab Results panel. Absent (panel not posted) = keep the saved value.
		if ( isset( $config['serp_all'] ) && is_array( $config['serp_all'] ) ) {
			$config['serp_all'] = fw_si_all_tab_clean( $config['serp_all'] );
		} else {
			$prev_all = get_option( 'fw_si_config', [] );
			$config['serp_all'] = fw_si_all_tab_clean( is_array( $prev_all ) && isset( $prev_all['serp_all'] ) ? $prev_all['serp_all'] : $def['serp_all'] );
		}
		// Replaced by the All Tab Results panel.
		unset( $config['serp_group_results'], $config['allow_images_in_all'] );

		$text_dir = isset( $config['serp_text_direction'] ) ? sanitize_key( (string) $config['serp_text_direction'] ) : 'auto';
		$config['serp_text_direction'] = in_array( $text_dir, [ 'auto', 'ltr', 'rtl' ], true ) ? $text_dir : 'auto';

		$locale_codes = function_exists( 'fw_si_get_search_locale_choice_codes' ) ? fw_si_get_search_locale_choice_codes() : [ 'en' ];
		if ( empty( $locale_codes ) ) {
			$locale_codes = [ 'en' ];
		}
		$raw_loc = isset( $config['search_content_locale'] ) ? sanitize_key( (string) $config['search_content_locale'] ) : 'en';
		$config['search_content_locale'] = in_array( $raw_loc, $locale_codes, true ) ? $raw_loc : 'en';

		$pagination_mode = isset( $config['serp_pagination_mode'] ) ? sanitize_key( (string) $config['serp_pagination_mode'] ) : 'regular';
		$config['serp_pagination_mode'] = in_array( $pagination_mode, [ 'regular', 'continuous' ], true ) ? $pagination_mode : 'regular';

		$list_allowed = [ 10, 25, 50, 100 ];
		$tile_allowed = [ 6, 12, 18, 30 ];
		$list_value = isset( $config['serp_per_page_list'] ) ? (int) $config['serp_per_page_list'] : 10;
		$tile_value = isset( $config['serp_per_page_tile'] ) ? (int) $config['serp_per_page_tile'] : 6;
		$config['serp_per_page_list'] = in_array( $list_value, $list_allowed, true ) ? $list_value : 10;
		$config['serp_per_page_tile'] = in_array( $tile_value, $tile_allowed, true ) ? $tile_value : 6;

		$buy_now_dest = isset( $config['serp_wc_buy_now_destination'] ) ? sanitize_key( (string) $config['serp_wc_buy_now_destination'] ) : 'checkout';
		$config['serp_wc_buy_now_destination'] = in_array( $buy_now_dest, [ 'checkout', 'cart', 'off' ], true ) ? $buy_now_dest : 'checkout';

		// Remove internal/noisy post types from index scope even if previously selected.
		$blocked_index_post_types = [ 'portfolio', 'portfolio-item', 'gutenberg-attr', 'gutenberg_attr', 'wp_block' ];
		if ( isset( $config['index_post_types'] ) && is_array( $config['index_post_types'] ) ) {
		  $clean_types = array_map( 'sanitize_key', $config['index_post_types'] );
		  $clean_types = array_values( array_filter( $clean_types, function ( $post_type ) use ( $blocked_index_post_types ) {
		    return $post_type !== '' && ! in_array( $post_type, $blocked_index_post_types, true );
		  } ) );
		  $config['index_post_types'] = array_values( array_unique( $clean_types ) );
		}

		// Media type multipliers (validated and merged with defaults)
		$default_multipliers = fw_si_config_defaults()['media_type_multipliers'];
		$raw = $config['media_type_multipliers'] ?? [];
		$config['media_type_multipliers'] = [];
		foreach ( $default_multipliers as $type => $default_multiplier ) {
			$v = isset( $raw[ $type ] ) ? (float) $raw[ $type ] : $default_multiplier;
			$config['media_type_multipliers'][ $type ] = max( 0, min( 2, $v ) );
		}

		// All tab maximums (SERP > Layout > All Tab Results). 0 = Unlimited; allowed 1, 2, 4, 6, 10. Absent = keep saved.
		if ( isset( $config['serp_result_caps'] ) && is_array( $config['serp_result_caps'] ) ) {
		  $config['serp_result_caps'] = fw_si_all_tab_caps_clean( $config['serp_result_caps'] );
		} else {
		  $prev_caps = get_option( 'fw_si_config', [] );
		  $config['serp_result_caps'] = fw_si_all_tab_caps_clean( is_array( $prev_caps ) && isset( $prev_caps['serp_result_caps'] ) ? $prev_caps['serp_result_caps'] : $def['serp_result_caps'] );
		}

		if ( function_exists( 'fw_si_sanitize_serp_theme_config' ) ) {
			$config = fw_si_sanitize_serp_theme_config( $config );
		}
		if ( function_exists( 'fw_si_sanitize_serp_frame_width_config' ) ) {
			$config = fw_si_sanitize_serp_frame_width_config( $config );
		}

		return $config;
    },
  ] );

  // =========================
  // INDEX SCOPE – INCLUSION
  // =========================

  add_settings_section(
    'fw_si_index_inclusion',
    '', //Inclusion
    '__return_false',
    'searchus'
  );

  // =========================
  // INDEX SCOPE – EXCLUSION
  // =========================

  add_settings_section(
    'fw_si_index_exclusion',
    '', //Exclusion
    '__return_false',
    'searchus'
  );

  add_settings_field(
    FW_SI_OPTION_SITEMAP,
    '',
    'fw_si_render_sitemap',
    'searchus',
    'fw_si_index_inclusion'
  );

  add_settings_field(
    FW_SI_OPTION_EXCLUDE_URLS,
    __( 'Exclude URLs / Paths', 'searchus' ),
    'fw_si_render_exclude_urls',
    'searchus',
    'fw_si_index_exclusion'
  );

  add_settings_field(
    FW_SI_OPTION_EXCLUDE_CLASSES,
    __( 'Exclude CSS Classes', 'searchus' ),
    'fw_si_render_exclude_classes',
    'searchus',
    'fw_si_index_exclusion'
  );

  add_settings_field(
    FW_SI_OPTION_EXCLUDE_IDS,
    __( 'Exclude Element IDs', 'searchus' ),
    'fw_si_render_exclude_ids',
    'searchus',
    'fw_si_index_exclusion'
  );

  add_settings_field(
    'fw_si_index_post_types',
    __( 'Content Types', 'searchus' ),
    'fw_si_render_index_post_types',
    'searchus',
    'fw_si_index_inclusion'
  );

  add_settings_field(
    'fw_si_enabled_media_types',
    __( 'Media Asset Types', 'searchus' ),
    'fw_si_render_media_types',
    'searchus',
    'fw_si_index_inclusion'
  );

  add_settings_field(
    'fw_si_media_per_parent_cap',
    __( 'Media Per Page', 'searchus' ),
    'fw_si_render_media_per_parent_cap',
    'searchus',
    'fw_si_index_inclusion'
  );

  register_setting( 'fw_si_settings', 'fw_si_enable_media', [
    'type'              => 'boolean',
    'sanitize_callback' => 'fw_si_sanitize_enable_media_option',
    'default'           => true,
  ] );

  register_setting( 'fw_si_settings', 'fw_si_include_logo_icon_placeholder_named_media', [
    'type'              => 'boolean',
    'sanitize_callback' => function ( $v ) {
      $pk       = 'fw_si_include_logo_icon_placeholder_named_media';
      $sent_key = 'fw_si_include_logo_icon_placeholder_named_media_sent';
      // Hidden _sent always submits with the logo row; absent => this option was not part of the POST (preserve).
      if ( ! fw_si_settings_post_has( $sent_key ) ) {
        $out = function_exists( 'fw_si_get_include_logo_icon_placeholder_named_media' )
          ? fw_si_get_include_logo_icon_placeholder_named_media()
          : ( function_exists( 'fw_si_sanitize_include_logo_icon_placeholder_named_media_value' )
            ? fw_si_sanitize_include_logo_icon_placeholder_named_media_value( get_option( $pk, false ) )
            : (bool) get_option( $pk, false ) );
      } else {
        $raw = fw_si_settings_post_has( $pk ) ? fw_si_settings_post_scalar_string( $pk, '0' ) : null;
        $out = function_exists( 'fw_si_sanitize_include_logo_icon_placeholder_named_media_value' )
          ? fw_si_sanitize_include_logo_icon_placeholder_named_media_value( $raw )
          : fw_si_sanitize_settings_checkbox_bool( $raw );
      }
      if ( function_exists( 'fw_si_debug_plugin_log_enabled' ) && fw_si_debug_plugin_log_enabled() ) {
        $fw_si_logo_dbg_in  = wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
        $fw_si_logo_dbg_out = wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
        fw_si_plugin_diagnostic_log(
          '[FW_SI logo save] sanitize_in=' . ( is_string( $fw_si_logo_dbg_in ) ? $fw_si_logo_dbg_in : '{}' ) .
          ' out=' . ( is_string( $fw_si_logo_dbg_out ) ? $fw_si_logo_dbg_out : '{}' ) .
          ' sent=' . ( fw_si_settings_post_has( $sent_key ) ? '1' : '0' ) .
          ' checked=' . ( $out ? '1' : '0' )
        );
      }
      return $out;
    },
    'default'           => false,
  ] );

  register_setting( 'fw_si_settings', 'fw_si_enabled_media_types', [
    'type' => 'array',
    'sanitize_callback' => fn( $v ) =>
      array_values( array_unique( array_map( 'sanitize_text_field', (array) $v ) ) ),
    'default' => [ 'image' ],
  ] );

  register_setting( 'fw_si_settings', 'fw_si_include_video_closed_captions', [
    'type'              => 'boolean',
    'sanitize_callback' => function( $v ) {
      return ! empty( $v );
    },
    'default' => false,
  ] );

  register_setting( 'fw_si_settings', 'fw_si_include_pdf_body', [
    'type'              => 'boolean',
    'sanitize_callback' => function( $v ) {
      return ! empty( $v );
    },
    'default'           => true,
  ] );

  register_setting( 'fw_si_settings', 'fw_si_include_document_body', [
    'type'              => 'boolean',
    'sanitize_callback' => function( $v ) {
      return ! empty( $v );
    },
    'default'           => true,
  ] );

  $media_per_parent_allowed = [ 0, 1, 2, 4, 6, 10 ];
  register_setting( 'fw_si_settings', 'fw_si_media_per_parent_cap', [
    'type'              => 'integer',
    'sanitize_callback' => function( $v ) use ( $media_per_parent_allowed ) {
      $v = (int) $v;
      return in_array( $v, $media_per_parent_allowed, true ) ? $v : 4;
    },
    'default' => 4,
  ] );

  // =========================
  // RANKING
  // =========================

  add_settings_section(
    'fw_si_ranking',
    '', //Ranking Weights
    '__return_false',
    'searchus'
  );

	$def = fw_si_config_defaults();
    register_setting( 'fw_si_settings', 'fw_si_rank_title', [
      'type'              => 'number',
      'default'           => $def['title_weight'],
      'sanitize_callback' => 'fw_si_sanitize_rank_title_option',
    ] );
	register_setting( 'fw_si_settings', 'fw_si_rank_body', [
	  'type'              => 'number',
	  'default'           => $def['body_weight'],
	  'sanitize_callback' => 'fw_si_sanitize_rank_body_option',
	] );
	register_setting( 'fw_si_settings', 'fw_si_rank_media', [
	  'type'              => 'number',
	  'default'           => 1,
	  'sanitize_callback' => 'fw_si_sanitize_rank_media_option',
	] );

  register_setting( 'fw_si_settings', 'fw_si_rank_h1', [
    'type'              => 'number',
    'default'           => $def['h1_weight'],
    'sanitize_callback' => 'fw_si_sanitize_rank_h1_option',
  ] );

  register_setting( 'fw_si_settings', 'fw_si_rank_h2', [
    'type'              => 'number',
    'default'           => $def['h2_weight'],
    'sanitize_callback' => 'fw_si_sanitize_rank_h2_option',
  ] );

  register_setting( 'fw_si_settings', 'fw_si_rank_h3plus', [
    'type'              => 'number',
    'default'           => $def['h3plus_weight'],
    'sanitize_callback' => 'fw_si_sanitize_rank_h3plus_option',
  ] );

  register_setting( 'fw_si_settings', 'fw_si_rank_emphasis', [
    'type'              => 'number',
    'default'           => $def['emphasis_weight'],
    'sanitize_callback' => 'fw_si_sanitize_rank_emphasis_option',
  ] );

  register_setting( 'fw_si_settings', 'fw_si_inbound_links', [
    'type'              => 'boolean',
    'default'           => true,
    'sanitize_callback' => function ( $value ) {
      // A locked form omits this field. Keep whatever was already stored.
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST['fw_si_inbound_links'] ) ) {
        return (bool) get_option( 'fw_si_inbound_links', true ) ? 1 : 0;
      }
      return ( $value === '1' || $value === 1 || $value === true ) ? 1 : 0;
    },
  ] );

  add_settings_field(
    'fw_si_rank_title',
    __( 'Title Weight', 'searchus' ),
    'fw_si_render_rank_title',
    'searchus',
    'fw_si_ranking'
  );
	
    add_settings_field(
	  'fw_si_rank_h1',
	  __( 'H1 Weight', 'searchus' ),
	  'fw_si_render_rank_h1',
	  'searchus',
	  'fw_si_ranking'
	);

	add_settings_field(
	  'fw_si_rank_h2',
	  __( 'H2 Weight', 'searchus' ),
	  'fw_si_render_rank_h2',
	  'searchus',
	  'fw_si_ranking'
	);

	add_settings_field(
	  'fw_si_rank_h3plus',
	  __( 'H3+ Weight', 'searchus' ),
	  'fw_si_render_rank_h3plus',
	  'searchus',
	  'fw_si_ranking'
	);

  add_settings_field(
    'fw_si_rank_body',
    __( 'Body Content Weight', 'searchus' ),
    'fw_si_render_rank_body',
    'searchus',
    'fw_si_ranking'
  );
	
  add_settings_field(
	  'fw_si_rank_emphasis',
	  __( 'Emphasis Weight', 'searchus' ),
	  'fw_si_render_rank_emphasis',
	  'searchus',
	  'fw_si_ranking'
	);

  add_settings_field(
    'fw_si_inbound_links',
    __( 'Internal Backlink Text', 'searchus' ),
    'fw_si_render_inbound_links',
    'searchus',
    'fw_si_ranking'
  );

  // =========================
  // RANKING AI (shown in Ranking > AI tab)
  // =========================
  add_settings_section(
    'fw_si_ranking_ai',
    '',
    '__return_false',
    'searchus'
  );

  register_setting( 'fw_si_settings', 'fw_si_ai_ranking', [
    'type'              => 'boolean',
    'default'           => false,
    'sanitize_callback' => function ( $value ) {
      // A locked form omits this field. Keep whatever was already stored.
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sanitize runs after options.php verifies the form nonce.
      $opt_page = isset( $_POST['option_page'] ) ? sanitize_key( (string) wp_unslash( (string) $_POST['option_page'] ) ) : '';
      // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same options.php POST as previous line.
      if ( $opt_page === 'fw_si_settings' && ! isset( $_POST['fw_si_ai_ranking'] ) ) {
        return ( function_exists( 'fw_si_ai_ranking_enabled' ) && fw_si_ai_ranking_enabled() ) ? 1 : 0;
      }
      return ( $value === '1' || $value === 1 || $value === true ) ? 1 : 0;
    },
  ] );

  add_settings_field(
    'fw_si_ai_ranking',
    __( 'AI ranking', 'searchus' ),
    'fw_si_render_ai_ranking',
    'searchus',
    'fw_si_ranking_ai'
  );

  // =========================
  // RANKING MULTIPLIERS (shown in Ranking > Multipliers tab)
  // =========================
  add_settings_section(
    'fw_si_ranking_multipliers',
    '',
    '__return_false',
    'searchus'
  );

  add_settings_field(
    'fw_si_rank_homepage_boost',
    __( 'Homepage Multiplier', 'searchus' ),
    'fw_si_render_rank_homepage_boost',
    'searchus',
    'fw_si_ranking_multipliers'
  );

  add_settings_field(
    'fw_si_config_blog_multiplier',
    __( 'Blog Post Multiplier', 'searchus' ),
    'fw_si_render_rank_blog_multiplier',
    'searchus',
    'fw_si_ranking_multipliers'
  );

  add_settings_field(
    'fw_si_config_page_multiplier',
    __( 'Page Multiplier', 'searchus' ),
    'fw_si_render_rank_page_multiplier',
    'searchus',
    'fw_si_ranking_multipliers'
  );

  add_settings_field(
    'fw_si_config_product_multiplier',
    __( 'Product Multiplier', 'searchus' ),
    'fw_si_render_rank_product_multiplier',
    'searchus',
    'fw_si_ranking_multipliers'
  );

  // =========================
  // INTENT
  // =========================

  add_settings_section(
    'fw_si_intent',
    '', //Intent Matching
    '__return_false',
    'searchus'
  );
	
	add_settings_field(
	  'fw_si_intent_expansion_ui',
	  __( 'Intent Expansion', 'searchus' ),
	  'fw_si_render_intent_expansion_ui',
	  'searchus',
	  'fw_si_intent'
	);

	add_settings_field(
	  'fw_si_intent_strictness_ui',
	  __( 'Intent Strictness', 'searchus' ),
	  'fw_si_render_intent_strictness_ui',
	  'searchus',
	  'fw_si_intent'
	);

	add_settings_field(
	  'fw_si_intent_fallback_ui',
	  __( 'Fallback Behavior', 'searchus' ),
	  'fw_si_render_intent_fallback_ui',
	  'searchus',
	  'fw_si_intent'
	);

    // =========================
	// SERP
	// =========================

	add_settings_section(
	  'fw_si_serp_layout',
	  '', // no section title
	  '__return_false',
	  'searchus'
	);
	
	add_settings_section(
	  'fw_si_serp_template',
	  '',
	  '__return_false',
	  'searchus'
	);

	/**
	 * Level 1: Which search results (which index)
	 */
	add_settings_field(
	  'fw_si_search_result_source',
	  __( 'Search Results', 'searchus' ),
	  'fw_si_render_search_result_source',
	  'searchus',
	  'fw_si_serp_template'
	);

	register_setting( 'fw_si_settings', 'fw_si_search_result_source', [
	  'type' => 'string',
	  'default' => 'funnelwon',
	  'sanitize_callback' => function ( $v ) {
	    $value = in_array( $v, [ 'wp_default', 'funnelwon' ], true ) ? $v : 'funnelwon';
	    $previous_value = get_option( 'fw_si_search_result_source', 'funnelwon' );
	    // Only set template defaults when switching modes.
	    // Do not overwrite manual template choices on normal saves.
	    if ( $value !== $previous_value ) {
	      if ( $value === 'wp_default' ) {
	        update_option( 'fw_si_serp_template', 'theme' );
	      } else {
	        update_option( 'fw_si_serp_template', 'funnelwon' );
	      }
	    }
	    return $value;
	  },
	] );

	/**
	 * Level 2: How FunnelWon results are presented (only when FunnelWon results selected)
	 */
	add_settings_field(
	  'fw_si_serp_template',
	  __( 'SERP Template', 'searchus' ),
	  'fw_si_render_serp_template_selector',
	  'searchus',
	  'fw_si_serp_template'
	);

	register_setting( 'fw_si_settings', 'fw_si_serp_template', [
	  'type' => 'string',
	  'default' => 'funnelwon',
	  'sanitize_callback' => function ( $v ) {
	    return in_array( $v, [ 'theme', 'funnelwon' ], true ) ? $v : 'funnelwon';
	  },
	] );

	// JSON string from admin hidden field (not a multi-value array POST).
	register_setting( 'fw_si_settings', 'fw_si_search_embeds', [
	  'type'              => 'string',
	  'default'           => '[]',
	  'sanitize_callback' => 'fw_si_sanitize_search_embeds',
	] );

	register_setting( 'fw_si_settings', 'fw_si_live_search', [
	  'type'              => 'array',
	  'default'           => [],
	  'sanitize_callback' => 'fw_si_sanitize_live_search',
	] );

	register_setting( 'fw_si_settings', 'fw_si_term_highlight', [
	  'type'              => 'array',
	  'default'           => [],
	  'sanitize_callback' => 'fw_si_sanitize_term_highlight_option',
	] );

	add_settings_field(
	  'fw_si_serp_theme_colors',
	  __( 'SERP Colors', 'searchus' ),
	  'fw_si_render_serp_theme_colors',
	  'searchus',
	  'fw_si_serp_template',
	  array(
		  'class' => 'fw-si-serp-theme-colors-field',
	  )
	);

	/**
	 * Display Mode
	 */
	add_settings_field(
	  'fw_si_serp_frame_width',
	  __( 'SERP Frame Width', 'searchus' ),
	  'fw_si_render_serp_frame_width',
	  'searchus',
	  'fw_si_serp_layout',
	  array(
		  'class' => 'fw-si-serp-frame-width-field',
	  )
	);

	add_settings_field(
	  'fw_si_serp_display_mode',
	  __( 'Result Display Mode', 'searchus' ),
	  'fw_si_render_serp_display_mode',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_serp_pagination_mode',
	  __( 'Pagination Type', 'searchus' ),
	  'fw_si_render_serp_pagination_mode',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_serp_per_page_list',
	  __( 'List Results Per Page', 'searchus' ),
	  'fw_si_render_serp_per_page_list',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_serp_per_page_tile',
	  __( 'Tile Results Per Page', 'searchus' ),
	  'fw_si_render_serp_per_page_tile',
	  'searchus',
	  'fw_si_serp_layout'
	);

	/**
	 * Excerpt Length
	 */
	add_settings_field(
	  'fw_si_serp_excerpt_length',
	  __( 'Excerpt Length', 'searchus' ),
	  'fw_si_render_serp_excerpt_length',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_serp_fallback_text',
	  __( 'Excerpt Fallback Text', 'searchus' ),
	  'fw_si_render_serp_fallback_text',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_serp_all_tab',
	  __( 'All Tab Results', 'searchus' ),
	  'fw_si_render_serp_all_tab',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_field(
	  'fw_si_search_content_locale',
	  __( 'Content Language', 'searchus' ),
	  'fw_si_render_search_content_locale',
	  'searchus',
	  'fw_si_serp_layout',
	  [
		  'layout_description' => true,
	  ]
	);

	add_settings_field(
	  'fw_si_serp_text_direction',
	  __( 'Text Direction', 'searchus' ),
	  'fw_si_render_serp_text_direction',
	  'searchus',
	  'fw_si_serp_layout'
	);

	add_settings_section(
	  'fw_si_serp_ecommerce',
	  '',
	  '__return_false',
	  'searchus'
	);

	add_settings_field(
	  'fw_si_serp_wc_buy_now_destination',
	  __( 'Buy Now Button', 'searchus' ),
	  'fw_si_render_serp_wc_buy_now_destination',
	  'searchus',
	  'fw_si_serp_ecommerce'
	);

	add_settings_section(
	  'fw_si_serp_media_ranking',
	  '',
	  '__return_false',
	  'searchus'
	);

	$media_types = [ 'image', 'pdf', 'document', 'video', 'audio' ];
	$media_labels = [
	  'image'    => __( 'Image Multiplier', 'searchus' ),
	  'pdf'      => __( 'PDF Multiplier', 'searchus' ),
	  'document' => __( 'Document Multiplier', 'searchus' ),
	  'video'    => __( 'Video Multiplier', 'searchus' ),
	  'audio'    => __( 'Audio Multiplier', 'searchus' ),
	];
	foreach ( $media_types as $type ) {
	  add_settings_field(
	    'fw_si_media_mult_' . $type,
	    isset( $media_labels[ $type ] ) ? $media_labels[ $type ] : ucfirst( $type ),
	    'fw_si_render_media_mult_' . $type,
	    'searchus',
	    'fw_si_serp_media_ranking'
	  );
	}

	add_settings_field(
	  'fw_si_rank_url_depth',
	  __( 'URL Depth Multiplier', 'searchus' ),
	  'fw_si_render_rank_url_depth',
	  'searchus',
	  'fw_si_serp_media_ranking'
	);

   /* add_settings_field(
	  'fw_si_serp_template_ui',
	  '', //Templates & CSS
	  'fw_si_render_serp_template_ui',
	  'searchus',
	  'fw_si_serp_templates'
	);

    add_settings_field(
	  'fw_si_serp_pinning_ui',
	  '', //Pinned Results
	  'fw_si_render_serp_pinning_ui',
	  'searchus',
	  'fw_si_serp_pinning'
	);

    add_settings_field(
	  'fw_si_serp_smart_404_ui',
	  '', //Smart 404s
	  'fw_si_render_serp_smart_404_ui',
	  'searchus',
	  'fw_si_serp_404'
	);
	*/
	
  // =========================
  // SMART 404s
  // =========================
	add_settings_section(
	  'fw_si_smart_404',
	  __( 'Smart 404s', 'searchus' ),
	  '__return_false',
	  'searchus'
	);
	
	add_settings_field(
	  'fw_si_smart_404_enabled',
	  __( 'Enable Smart 404 Recovery', 'searchus' ),
	  'fw_si_render_smart_404_toggle',
	  'searchus',
	  'fw_si_smart_404'
	);

	register_setting( 'fw_si_settings', 'fw_si_smart_404_enabled', [
	  'type'              => 'boolean',
	  'sanitize_callback' => 'fw_si_sanitize_smart_404_enabled_option',
	  'default'           => true,
	] );

	register_setting( 'fw_si_settings', 'fw_si_smart404_analytics_enabled', [
	  'type'              => 'boolean',
	  'default'           => false,
	  'sanitize_callback' => 'fw_si_sanitize_smart404_analytics_enabled_option',
	] );

	if ( defined( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS' ) && function_exists( 'fw_si_sanitize_option_result_control_inserts' ) ) {
		register_setting(
			'fw_si_settings',
			FW_SI_OPTION_RESULT_CONTROL_INSERTS,
			[
				'sanitize_callback' => 'fw_si_sanitize_option_result_control_inserts',
				'default'           => [ 'rows' => [] ],
			]
		);
	}

  // =========================
  // ADVANCED
  // =========================

  add_settings_section(
    'fw_si_advanced',
    '', //Advanced
    '__return_false',
    'searchus'
  );

});


add_action( 'admin_post_fw_si_toggle_lock', function () {

  check_admin_referer( 'fw_si_lock_toggle', 'nonce' );

  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'Unauthorized', 'searchus' ) );
  }

  $locked = (bool) get_option( 'fw_si_settings_locked', true );
  $new    = ! $locked;

  update_option( 'fw_si_settings_locked', $new );

  // FORCE cache refresh (Kinsta / persistent object cache safe)
  wp_cache_delete( 'fw_si_settings_locked', 'options' );
  wp_cache_flush();

  wp_safe_redirect(
      add_query_arg(
        'fw_notice',
        $new ? 'locked' : 'unlocked',
        admin_url( 'admin.php?page=searchus' )
      )
    );
    exit;
    
});

/**
 * P.1: Set reindex required flag when synonyms change.
 * The precomputed synonym expansion map in the index becomes stale.
 */
add_action( 'update_option_fw_si_intent_synonyms_raw', function ( $old_value, $new_value ) {
  if ( $old_value !== $new_value ) {
    update_option( 'fw_si_reindex_required', 'synonyms_changed', false );
  }
}, 10, 2 );
add_action( 'add_option_fw_si_intent_synonyms_raw', function ( $option, $value ) {
  if ( (string) $value !== '' ) {
    update_option( 'fw_si_reindex_required', 'synonyms_changed', false );
  }
}, 10, 2 );

add_action( 'update_option_fw_si_short_words_keep_raw', function ( $old_value, $new_value ) {
  if ( $old_value !== $new_value ) {
    update_option( 'fw_si_reindex_required', 'short_words_changed', false );
  }
}, 10, 2 );
add_action( 'update_option_fw_si_short_words_ignore_raw', function ( $old_value, $new_value ) {
  if ( $old_value !== $new_value ) {
    update_option( 'fw_si_reindex_required', 'short_words_changed', false );
  }
}, 10, 2 );
add_action( 'add_option_fw_si_short_words_keep_raw', function ( $option, $value ) {
  if ( (string) $value !== '' ) {
    update_option( 'fw_si_reindex_required', 'short_words_changed', false );
  }
}, 10, 2 );
add_action( 'add_option_fw_si_short_words_ignore_raw', function ( $option, $value ) {
  if ( (string) $value !== '' ) {
    update_option( 'fw_si_reindex_required', 'short_words_changed', false );
  }
}, 10, 2 );

// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended