<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', function () {
  add_menu_page(
    __( 'SearchUs – Site Search for WordPress and WooCommerce', 'searchus' ),
    __( 'SearchUs', 'searchus' ),
    'manage_options',
    'searchus',
    'fw_si_settings_page',
    'dashicons-search',
    30
  );
});