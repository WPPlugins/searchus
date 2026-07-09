<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Canonical SERP vertical registry
 * Defines visible SERP tabs only
 */
function fw_si_get_serp_verticals(): array {
  return [

    'content' => [
      'label' => 'All',
      'icon'  => 'text',
      'order' => 10,
    ],

    'images' => [
      'label' => 'Images',
      'icon'  => 'image',
      'order' => 20,
    ],

    'media' => [
      'label' => 'Media',
      'icon'  => 'media',
      'order' => 21,
    ],

    'product' => [
      'label' => 'Shopping',
      'icon'  => 'cart',
      'order' => 40,
    ],

  ];
}