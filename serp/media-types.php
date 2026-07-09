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
 * - whether they appear in All view
 * - which tab they belong to
 */
function fw_si_media_type_config(): array {
  return [
    'image' => [
      'enabled'        => true,   // indexed
      'allow_in_all'   => false,  // OFF by default
      'default_tab'    => 'images',
    ],
    'document' => [
      'enabled'        => true,
      'allow_in_all'   => true,
      'default_tab'    => 'media',
    ],
    'pdf' => [
      'enabled'        => true,
      'allow_in_all'   => true,
      'default_tab'    => 'media',
    ],
    'video' => [
      'enabled'        => true,
      'allow_in_all'   => true,
      'default_tab'    => 'media',
    ],
    'embed' => [
      'enabled'        => false,
      'allow_in_all'   => false,
      'default_tab'    => 'media',
    ],
    'audio' => [
      'enabled'        => true,
      'allow_in_all'   => false,  // usually noisy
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

function fw_si_media_type_allowed_in_all( string $type ): bool {
  $config = fw_si_media_type_config();
  return $config[$type]['allow_in_all'] ?? false;
}

function fw_si_media_types(): array {
  return array_keys( fw_si_media_type_config() );
}