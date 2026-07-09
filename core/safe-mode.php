<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function fw_si_is_safe_mode() {
  return (bool) get_option( FW_SI_OPTION_SAFE_MODE, true );
}