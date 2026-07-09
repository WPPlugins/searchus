<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * FunnelWon SERP template — Google-style (All, Images, Videos, Shopping).
 *
 * Loaded when fw_si_serp_template === 'funnelwon' and not in fallback.
 * Thin wrapper: header, payload-driven SERP content block, footer.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) exit;

get_header();

if ( function_exists( 'fw_si_render_serp_content_block' ) ) {
  fw_si_render_serp_content_block();
}

get_footer();
