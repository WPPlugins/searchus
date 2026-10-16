<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * Media type configuration + defaults
 *
 * This is the single source of truth for:
 * - what media types exist
 * - whether they are indexed
 * - which tab they belong to
 *
 * Whether a type appears in the All tab is set under SERP > Layout > All Tab Results.
 */
function fw_si_media_type_config(): array {
  return [
    'image' => [
      'enabled'        => true,   // indexed
      'default_tab'    => 'images',
    ],
    'document' => [
      'enabled'        => true,
      'default_tab'    => 'media',
    ],
    'pdf' => [
      'enabled'        => true,
      'default_tab'    => 'media',
    ],
    'video' => [
      'enabled'        => true,
      'default_tab'    => 'media',
    ],
    'embed' => [
      'enabled'        => false,
      'default_tab'    => 'media',
    ],
    'audio' => [
      'enabled'        => true,
      'default_tab'    => 'media',
    ],
  ];
}

/**
 * Helpers used by query engine
 */
function fw_si_media_type_enabled( string $type ): bool {
  $config = fw_si_media_type_config();
  return $config[$type]['enabled'] ?? false;
}

function fw_si_media_types(): array {
  return array_keys( fw_si_media_type_config() );
}
