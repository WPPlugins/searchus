<?php
/**
 * SERP color theme: CSS custom properties on .fw-si-serp-main, admin UI, sanitize, cache hooks.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ordered keys for admin grid (row-major 2×5) and storage.
 *
 * @return string[]
 */
function fw_si_serp_theme_color_keys(): array {
	return [ 'bg', 'primary', 'secondary', 'link', 'accent', 'surface', 'border', 'btn_text', 'btn_muted', 'synonym' ];
}

/**
 * Factory hex values matching shipped fw-si-serp.css fallbacks (omit from DB when unchanged).
 * Default SERP bg is solid white; theme show-through is `serp_theme_bg_transparent` (separate).
 *
 * @return array<string, string|null>
 */
function fw_si_serp_theme_factory_hexes(): array {
	return [
		'bg'        => '#FFFFFF',
		'primary'   => '#202124',
		'secondary' => '#5f6368',
		'link'      => '#1a0dab',
		'accent'    => '#1a73e8',
		'surface'   => '#ffffff',
		'border'    => '#dadce0',
		'btn_text'  => '#ffffff',
		'btn_muted' => '#f1f3f4',
		'synonym'   => '#5f6368',
	];
}

/**
 * When true, SERP paint is transparent so the WordPress theme background shows through.
 * Default false → solid SERP background (factory white unless a custom bg hex is saved).
 */
function fw_si_serp_theme_bg_is_transparent(): bool {
	return (bool) fw_si_config( 'serp_theme_bg_transparent', false );
}

/** Minimum SERP frame width in px (matches .fw-si-serp-inner content column). */
function fw_si_serp_frame_width_min_px(): int {
	return 800;
}

/** Minimum SERP frame width when unit is %. */
function fw_si_serp_frame_width_min_pct(): float {
	return 50.0;
}

/**
 * Viewport max-width (px) at/below which a set SERP frame is always cleared
 * (full width of parent) — aligned with existing SERP mobile layout rules.
 */
function fw_si_serp_frame_width_mobile_bp(): int {
	return 639;
}

/**
 * Allowed SERP frame width modes.
 *
 * @return list<string>
 */
function fw_si_serp_frame_width_modes(): array {
	return [ 'full', 'auto', 'custom' ];
}

/**
 * Effective SERP frame mode (full | auto | custom).
 * Legacy: if mode was never saved and width > 0 → custom (do not use defaults merge).
 */
function fw_si_serp_frame_width_mode(): string {
	$opts = get_option( 'fw_si_config', [] );
	if ( ! is_array( $opts ) ) {
		$opts = [];
	}
	// Only trust an explicitly stored mode — defaults would hide legacy width>0 sites.
	if ( array_key_exists( 'serp_frame_width_mode', $opts ) ) {
		$raw = strtolower( trim( (string) $opts['serp_frame_width_mode'] ) );
		if ( in_array( $raw, fw_si_serp_frame_width_modes(), true ) ) {
			return $raw;
		}
	}
	$width = isset( $opts['serp_frame_width'] ) ? (float) $opts['serp_frame_width'] : 0.0;
	return ( $width > 0 ) ? 'custom' : 'full';
}

/**
 * Normalized SERP frame width for .fw-si-serp-main (centered max-width).
 * Only applies when mode is custom. Width 0 with custom is treated as unset (no CSS).
 * Non-zero values are floored to unit mins (800px / 50%).
 *
 * @return array{mode: string, width: float, unit: string} unit is 'px' or '%'.
 */
function fw_si_serp_frame_width_settings(): array {
	$mode  = fw_si_serp_frame_width_mode();
	$width = function_exists( 'fw_si_config' ) ? (float) fw_si_config( 'serp_frame_width', 0 ) : 0.0;
	$unit  = function_exists( 'fw_si_config' ) ? (string) fw_si_config( 'serp_frame_width_unit', 'px' ) : 'px';
	if ( $unit !== '%' ) {
		$unit = 'px';
	}
	if ( $width < 0 ) {
		$width = 0.0;
	}
	if ( $mode !== 'custom' ) {
		$width = 0.0;
	} elseif ( $width > 0 ) {
		if ( $unit === '%' ) {
			if ( $width < fw_si_serp_frame_width_min_pct() ) {
				$width = fw_si_serp_frame_width_min_pct();
			}
			if ( $width > 100 ) {
				$width = 100.0;
			}
		} else {
			if ( $width < (float) fw_si_serp_frame_width_min_px() ) {
				$width = (float) fw_si_serp_frame_width_min_px();
			}
			if ( $width > 5000 ) {
				$width = 5000.0;
			}
		}
	}
	return [
		'mode'  => $mode,
		'width' => $width,
		'unit'  => $unit,
	];
}

/**
 * CSS max-width for the SERP frame, or '' when unconstrained / auto (JS).
 * % uses max(N%, 800px) so the frame never paints narrower than the content column
 * until responsive rules clear it to full width of the parent.
 */
function fw_si_serp_frame_width_css_value(): string {
	$s = fw_si_serp_frame_width_settings();
	if ( $s['mode'] !== 'custom' || $s['width'] <= 0 ) {
		return '';
	}
	$min_px = (int) fw_si_serp_frame_width_min_px();
	if ( $s['unit'] === '%' ) {
		$n = ( fmod( $s['width'], 1.0 ) === 0.0 ) ? (string) (int) $s['width'] : rtrim( rtrim( sprintf( '%.2F', $s['width'] ), '0' ), '.' );
		return 'max(' . $n . '%, ' . $min_px . 'px)';
	}
	return (string) (int) round( $s['width'] ) . 'px';
}

/**
 * Extra CSS to clear the SERP frame below breakpoints (safe literals only).
 * Below the clear point the SERP is 100% of its parent (functional on small screens).
 */
function fw_si_serp_frame_width_responsive_css(): string {
	$s = fw_si_serp_frame_width_settings();
	if ( $s['mode'] !== 'custom' || $s['width'] <= 0 ) {
		return '';
	}
	$clear  = '.fw-si-serp-main{max-width:none;margin-left:0;margin-right:0;}';
	$out    = '';
	$min_px = (int) fw_si_serp_frame_width_min_px();
	// px: clear when viewport ≤ chosen frame width.
	if ( $s['unit'] === 'px' ) {
		$bp = (int) round( $s['width'] );
		if ( $bp > 0 ) {
			$out .= '@media (max-width: ' . $bp . 'px){' . $clear . '}';
		}
	} else {
		// %: clear when viewport ≤ 800px so max(N%, 800px) never forces overflow.
		$out .= '@media (max-width: ' . $min_px . 'px){' . $clear . '}';
	}
	// Always hard-clear at the SERP mobile breakpoint (639px).
	$mobile = fw_si_serp_frame_width_mobile_bp();
	$out   .= '@media (max-width: ' . (int) $mobile . 'px){' . $clear . '}';
	return $out;
}

/**
 * Sanitize SERP frame width keys on fw_si_config.
 * Mode: full (default) | auto | custom. Custom clamps px/% floors; empty custom width → 0 (no CSS).
 *
 * @param array<string, mixed> $config Config being sanitized.
 * @return array<string, mixed>
 */
function fw_si_sanitize_serp_frame_width_config( array $config ): array {
	$mode = isset( $config['serp_frame_width_mode'] ) ? strtolower( trim( (string) $config['serp_frame_width_mode'] ) ) : '';
	if ( ! in_array( $mode, fw_si_serp_frame_width_modes(), true ) ) {
		// Legacy posts without mode: infer from width.
		$probe = isset( $config['serp_frame_width'] ) ? $config['serp_frame_width'] : 0;
		if ( is_string( $probe ) ) {
			$probe = trim( $probe );
		}
		$mode = ( $probe !== '' && $probe !== null && (float) $probe > 0 ) ? 'custom' : 'full';
	}
	$config['serp_frame_width_mode'] = $mode;

	// Do not use sanitize_key() — it strips "%".
	$unit = isset( $config['serp_frame_width_unit'] ) ? trim( (string) $config['serp_frame_width_unit'] ) : 'px';
	$config['serp_frame_width_unit'] = ( $unit === '%' ) ? '%' : 'px';

	// Keep Custom px/% in the DB even when mode is full/auto so toggling back restores them.
	$raw = isset( $config['serp_frame_width'] ) ? $config['serp_frame_width'] : 0;
	if ( is_string( $raw ) ) {
		$raw = trim( $raw );
	}
	if ( $raw === '' || $raw === null ) {
		$config['serp_frame_width'] = 0;
		return $config;
	}
	$width = (float) $raw;
	if ( $width <= 0 ) {
		$config['serp_frame_width'] = 0;
		return $config;
	}
	if ( $config['serp_frame_width_unit'] === '%' ) {
		$min = fw_si_serp_frame_width_min_pct();
		if ( $width < $min ) {
			$width = $min;
		}
		if ( $width > 100 ) {
			$width = 100.0;
		}
		$config['serp_frame_width'] = ( fmod( $width, 1.0 ) === 0.0 ) ? (int) $width : round( $width, 1 );
	} else {
		$min = (float) fw_si_serp_frame_width_min_px();
		if ( $width < $min ) {
			$width = $min;
		}
		if ( $width > 5000 ) {
			$width = 5000.0;
		}
		$config['serp_frame_width'] = (int) round( $width );
	}
	return $config;
}

/**
 * Enqueue Auto Width script on the SearchUs SERP when mode is auto.
 */
function fw_si_enqueue_serp_frame_auto_script(): void {
	if ( fw_si_serp_frame_width_mode() !== 'auto' ) {
		return;
	}
	if ( ! function_exists( 'fw_si_should_enqueue_serp_frontend_assets' ) || ! fw_si_should_enqueue_serp_frontend_assets() ) {
		return;
	}
	$path = FW_SI_PLUGIN_DIR . '/serp/js/fw-si-serp-frame.js';
	if ( ! file_exists( $path ) ) {
		return;
	}
	wp_enqueue_script(
		'fw-si-serp-frame',
		plugin_dir_url( FW_SI_PLUGIN_DIR . '/serp/serp-theme.php' ) . 'js/fw-si-serp-frame.js',
		[],
		(string) filemtime( $path ),
		true
	);
	wp_localize_script(
		'fw-si-serp-frame',
		'fwSiSerpFrame',
		[
			'mode'     => 'auto',
			'minPx'    => (int) fw_si_serp_frame_width_min_px(),
			'mobileBp' => (int) fw_si_serp_frame_width_mobile_bp(),
		]
	);
}
add_action( 'wp_enqueue_scripts', 'fw_si_enqueue_serp_frame_auto_script', 100 );

/**
 * Human labels for admin (same order as fw_si_serp_theme_color_keys()).
 *
 * @return array<string, string>
 */
function fw_si_serp_theme_field_labels(): array {
	return [
		'bg'        => __( 'SERP Background', 'searchus' ),
		'primary'   => __( 'Primary Text', 'searchus' ),
		'secondary' => __( 'Secondary Text', 'searchus' ),
		'link'      => __( 'Links', 'searchus' ),
		'accent'    => __( 'Accents', 'searchus' ),
		'surface'   => __( 'Search Box / Tiles', 'searchus' ),
		'border'    => __( 'Borders & Dividers', 'searchus' ),
		'btn_text'  => __( 'Primary Button Text', 'searchus' ),
		'btn_muted' => __( 'Subtle Button background', 'searchus' ),
		'synonym'   => __( 'Synonym / Italic Headings', 'searchus' ),
	];
}

/**
 * Normalize #rgb or #rrggbb to #RRGGBB; invalid returns ''.
 *
 * @param mixed $value Raw input.
 * @return string '' or #RRGGBB uppercase
 */
function fw_si_sanitize_serp_theme_hex( $value ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$s = trim( $value );
	if ( $s === '' ) {
		return '';
	}
	if ( $s[0] !== '#' ) {
		$s = '#' . $s;
	}
	if ( ! preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $s ) ) {
		return '';
	}
	if ( strlen( $s ) === 4 ) {
		$r = $s[1];
		$g = $s[2];
		$b = $s[3];
		$s = '#' . $r . $r . $g . $g . $b . $b;
	}
	return strtoupper( $s );
}

/**
 * Saved theme colors from fw_si_config (only valid hex values).
 *
 * @return array<string, string>
 */
function fw_si_get_serp_theme_colors_saved(): array {
	$config = get_option( 'fw_si_config', [] );
	$raw    = ( is_array( $config ) && isset( $config['serp_theme_colors'] ) && is_array( $config['serp_theme_colors'] ) )
		? $config['serp_theme_colors']
		: [];
	$out    = [];
	foreach ( fw_si_serp_theme_color_keys() as $key ) {
		if ( ! isset( $raw[ $key ] ) ) {
			continue;
		}
		$hex = fw_si_sanitize_serp_theme_hex( $raw[ $key ] );
		if ( $hex !== '' ) {
			$out[ $key ] = $hex;
		}
	}
	return $out;
}

/**
 * Effective color for admin display: saved or factory.
 *
 * @param string $key Config key.
 * @return string Hex for color input (bg factory #FFFFFF = painted white, unless transparent option is on).
 */
function fw_si_serp_theme_effective_hex_for_ui( string $key ): string {
	$saved   = fw_si_get_serp_theme_colors_saved();
	$factory = fw_si_serp_theme_factory_hexes();
	if ( isset( $saved[ $key ] ) ) {
		return $saved[ $key ];
	}
	$fac = $factory[ $key ] ?? null;
	return is_string( $fac ) ? $fac : '#FFFFFF';
}

/**
 * CSS value for --fw-si-serp-bg: transparent or a #RRGGBB paint.
 */
function fw_si_serp_theme_bg_css_value(): string {
	if ( fw_si_serp_theme_bg_is_transparent() ) {
		return 'transparent';
	}
	return fw_si_serp_theme_effective_hex_for_ui( 'bg' );
}

/**
 * Parse sanitized hex to 0–255 RGB components.
 *
 * @return array{r:int,g:int,b:int}|null
 */
function fw_si_serp_hex_to_rgb( string $hex ): ?array {
	$hex = fw_si_sanitize_serp_theme_hex( $hex );
	if ( $hex === '' ) {
		return null;
	}
	$h = ltrim( $hex, '#' );
	return [
		'r' => hexdec( substr( $h, 0, 2 ) ),
		'g' => hexdec( substr( $h, 2, 2 ) ),
		'b' => hexdec( substr( $h, 4, 2 ) ),
	];
}

/**
 * WCAG 2.x relative luminance for sRGB hex (0–1).
 */
function fw_si_serp_hex_relative_luminance( string $hex ): float {
	$rgb = fw_si_serp_hex_to_rgb( $hex );
	if ( ! $rgb ) {
		return 0.5;
	}
	$lin = [];
	foreach ( [ 'r', 'g', 'b' ] as $ch ) {
		$c     = $rgb[ $ch ] / 255.0;
		$lin[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
	}
	return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
}

/**
 * Linear mix between two sRGB hex colors. $t = 0 → $from_hex, $t = 1 → $to_hex.
 */
function fw_si_serp_mix_hex( string $from_hex, string $to_hex, float $t ): string {
	$a = fw_si_serp_hex_to_rgb( $from_hex );
	$b = fw_si_serp_hex_to_rgb( $to_hex );
	if ( ! $a || ! $b ) {
		return '#5F6368';
	}
	$t = max( 0.0, min( 1.0, $t ) );
	$r = (int) round( $a['r'] + ( $b['r'] - $a['r'] ) * $t );
	$g = (int) round( $a['g'] + ( $b['g'] - $a['g'] ) * $t );
	$v = (int) round( $a['b'] + ( $b['b'] - $a['b'] ) * $t );
	return sprintf( '#%02X%02X%02X', $r, $g, $v );
}

/**
 * WCAG 2.x contrast ratio between two hex colors (1–21).
 */
function fw_si_serp_contrast_ratio( string $hex_a, string $hex_b ): float {
	$la      = fw_si_serp_hex_relative_luminance( $hex_a );
	$lb      = fw_si_serp_hex_relative_luminance( $hex_b );
	$lighter = max( $la, $lb );
	$darker  = min( $la, $lb );
	return ( $lighter + 0.05 ) / ( $darker + 0.05 );
}

/**
 * Nudge $fg_hex toward black or white until it has at least $min_ratio contrast with $bg_hex.
 * Returns the original color when contrast is already sufficient.
 *
 * @return string #RRGGBB uppercase
 */
function fw_si_serp_ensure_contrast( string $fg_hex, string $bg_hex, float $min_ratio = 3.0 ): string {
	$fg_hex = fw_si_sanitize_serp_theme_hex( $fg_hex );
	$bg_hex = fw_si_sanitize_serp_theme_hex( $bg_hex );
	if ( $fg_hex === '' ) {
		$fg_hex = '#5F6368';
	}
	if ( $bg_hex === '' ) {
		$bg_hex = '#FFFFFF';
	}
	if ( fw_si_serp_contrast_ratio( $fg_hex, $bg_hex ) >= $min_ratio ) {
		return strtoupper( $fg_hex );
	}
	$bg_lum = fw_si_serp_hex_relative_luminance( $bg_hex );
	$pole   = $bg_lum >= 0.5 ? '#000000' : '#FFFFFF';
	$lo     = 0.0;
	$hi     = 1.0;
	for ( $i = 0; $i < 16; $i++ ) {
		$mid = ( $lo + $hi ) / 2.0;
		$try = fw_si_serp_mix_hex( $fg_hex, $pole, $mid );
		if ( fw_si_serp_contrast_ratio( $try, $bg_hex ) >= $min_ratio ) {
			$hi = $mid;
		} else {
			$lo = $mid;
		}
	}
	return strtoupper( fw_si_serp_mix_hex( $fg_hex, $pole, $hi ) );
}

/**
 * Clear + submit icon colors inside the search box, derived from the search box fill (surface).
 * Light surfaces: mix 40% toward black; dark surfaces: mix 40% toward white (WCAG luminance ≥ 0.5 = "light").
 *
 * @return array{default:string,hover:string} #RRGGBB uppercase
 */
function fw_si_serp_search_box_icon_hexes( string $surface_hex ): array {
	$surface = fw_si_sanitize_serp_theme_hex( $surface_hex );
	if ( $surface === '' ) {
		$surface = '#FFFFFF';
	}
	$lum = fw_si_serp_hex_relative_luminance( $surface );
	if ( $lum >= 0.5 ) {
		$default = fw_si_serp_mix_hex( $surface, '#000000', 0.4 );
		$hover   = fw_si_serp_mix_hex( $surface, '#000000', 0.58 );
	} else {
		$default = fw_si_serp_mix_hex( $surface, '#FFFFFF', 0.4 );
		$hover   = fw_si_serp_mix_hex( $surface, '#FFFFFF', 0.58 );
	}
	return [
		'default' => strtoupper( $default ),
		'hover'   => strtoupper( $hover ),
	];
}

/**
 * Build inline CSS for .fw-si-serp-main custom properties (main is full width; .fw-si-serp-inner is the 800px column).
 *
 * @return string Safe CSS (hex colors and transparent for bg only — no raw user CSS).
 */
function fw_si_get_serp_theme_inline_css(): string {
	$colors = fw_si_get_serp_theme_colors_saved();
	$lines  = [];
	foreach ( $colors as $key => $hex ) {
		if ( $hex === '' || $key === 'bg' ) {
			// bg is always emitted below (solid paint or transparent) so factory white is not "no override".
			continue;
		}
		$var     = 'fw-si-serp-' . str_replace( '_', '-', $key );
		$lines[] = '--' . $var . ': ' . $hex . ';';
	}
	// Always set bg explicitly: default paints white; optional transparent matches theme.
	$bg_css  = fw_si_serp_theme_bg_css_value();
	$lines[] = '--fw-si-serp-bg: ' . $bg_css . ';';

	$surface_effective = fw_si_serp_theme_effective_hex_for_ui( 'surface' );
	$icons             = fw_si_serp_search_box_icon_hexes( $surface_effective );
	$lines[]           = '--fw-si-serp-search-box-icon: ' . $icons['default'] . ';';
	$lines[]           = '--fw-si-serp-search-box-icon-hover: ' . $icons['hover'] . ';';

	// Contrast basis: solid paint hex, or white when bg is transparent (theme may vary).
	$bg_for_contrast = ( $bg_css === 'transparent' ) ? '#FFFFFF' : $bg_css;
	$sec_effective   = fw_si_serp_theme_effective_hex_for_ui( 'secondary' );
	$api0_color      = fw_si_serp_ensure_contrast( $sec_effective, $bg_for_contrast, 3.0 );
	$lines[]         = '--fw-si-serp-api-0-color: ' . $api0_color . ';';

	// Optional centered frame so theme page gutters (e.g. blue sides) show beside the SERP.
	$frame = fw_si_serp_frame_width_css_value();
	if ( $frame !== '' ) {
		$lines[] = 'max-width: ' . $frame . ';';
		$lines[] = 'width: 100%;';
		$lines[] = 'margin-left: auto;';
		$lines[] = 'margin-right: auto;';
	}

	$css = '.fw-si-serp-main{' . implode( '', $lines ) . '}';
	if ( $frame !== '' ) {
		$css .= fw_si_serp_frame_width_responsive_css();
	}
	return $css;
}

/**
 * Sanitize serp_theme_colors from posted fw_si_config fragment; merge into full $config.
 *
 * @param array<string, mixed> $config Config array being sanitized.
 * @return array<string, mixed>
 */
function fw_si_sanitize_serp_theme_config( array $config ): array {
	$factory = fw_si_serp_theme_factory_hexes();
	$posted  = ( isset( $config['serp_theme_colors'] ) && is_array( $config['serp_theme_colors'] ) )
		? $config['serp_theme_colors']
		: null;

	// Legacy flag (pre transparent option) — never store.
	unset( $config['serp_theme_use_bg'] );

	// Checkbox: absent when unchecked (or omitted + pre-merged from previous config).
	$config['serp_theme_bg_transparent'] = ! empty( $config['serp_theme_bg_transparent'] );

	// Start from last saved colors so disabled/omitted inputs (e.g. bg when transparent) are not wiped.
	$prev_raw = get_option( 'fw_si_config', [] );
	$clean    = [];
	if ( is_array( $prev_raw ) && isset( $prev_raw['serp_theme_colors'] ) && is_array( $prev_raw['serp_theme_colors'] ) ) {
		foreach ( fw_si_serp_theme_color_keys() as $key ) {
			if ( ! isset( $prev_raw['serp_theme_colors'][ $key ] ) ) {
				continue;
			}
			$hex = fw_si_sanitize_serp_theme_hex( $prev_raw['serp_theme_colors'][ $key ] );
			if ( $hex === '' ) {
				continue;
			}
			$fac = $factory[ $key ] ?? null;
			if ( is_string( $fac ) && strtoupper( $fac ) === $hex ) {
				continue;
			}
			$clean[ $key ] = $hex;
		}
	}

	if ( is_array( $posted ) ) {
		foreach ( fw_si_serp_theme_color_keys() as $key ) {
			if ( ! array_key_exists( $key, $posted ) ) {
				// Field not submitted (e.g. bg disabled while “transparent” is on) — keep previous.
				continue;
			}
			$hex = fw_si_sanitize_serp_theme_hex( $posted[ $key ] );
			if ( $hex === '' ) {
				unset( $clean[ $key ] );
				continue;
			}
			$fac = $factory[ $key ] ?? null;
			if ( is_string( $fac ) && strtoupper( $fac ) === $hex ) {
				unset( $clean[ $key ] );
				continue;
			}
			$clean[ $key ] = $hex;
		}
	}

	if ( empty( $clean ) ) {
		unset( $config['serp_theme_colors'] );
	} else {
		$config['serp_theme_colors'] = $clean;
	}

	return $config;
}

/**
 * After options save: purge caches if SERP theme keys changed.
 *
 * @param mixed $old_value Previous option value.
 * @param mixed $value     New value.
 */
function fw_si_serp_theme_on_config_update( $old_value, $value ): void {
	$old = is_array( $old_value ) ? $old_value : [];
	$new = is_array( $value ) ? $value : [];
	$a   = isset( $old['serp_theme_colors'] ) && is_array( $old['serp_theme_colors'] ) ? $old['serp_theme_colors'] : [];
	$b   = isset( $new['serp_theme_colors'] ) && is_array( $new['serp_theme_colors'] ) ? $new['serp_theme_colors'] : [];
	$old_t = ! empty( $old['serp_theme_bg_transparent'] );
	$new_t = ! empty( $new['serp_theme_bg_transparent'] );
	if ( $a === $b && $old_t === $new_t ) {
		return;
	}
	fw_si_serp_theme_run_cache_invalidation();
}

/**
 * Fire hooks and best-effort page cache purges (11b).
 */
function fw_si_serp_theme_run_cache_invalidation(): void {
	/**
	 * Fires after SERP theme colors were saved or reset.
	 */
	do_action( 'fw_si_serp_theme_saved' );

	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	if ( function_exists( 'litespeed_purge_all' ) ) {
		litespeed_purge_all();
	}
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	if ( function_exists( 'wpfc_clear_all_cache' ) ) {
		wpfc_clear_all_cache( true );
	}
	if ( function_exists( 'ce_clear_cache' ) ) {
		ce_clear_cache();
	}

	if ( apply_filters( 'fw_si_serp_theme_flush_object_cache', false ) ) {
		wp_cache_flush();
	}
}

/**
 * Enqueue inline SERP theme CSS when main stylesheet is loaded.
 */
function fw_si_enqueue_serp_theme_inline_style(): void {
	if ( ! wp_style_is( 'fw-si-serp', 'enqueued' ) ) {
		return;
	}
	$css = fw_si_get_serp_theme_inline_css();
	if ( $css !== '' ) {
		wp_add_inline_style( 'fw-si-serp', $css );
	}
}

add_action( 'wp_enqueue_scripts', 'fw_si_enqueue_serp_theme_inline_style', 99 );

add_action( 'update_option_fw_si_config', 'fw_si_serp_theme_on_config_update', 10, 2 );

/**
 * Reset SERP theme to defaults (fresh install: no overrides).
 */
function fw_si_handle_admin_reset_serp_theme(): void {
	check_admin_referer( 'fw_si_reset_serp_theme' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'searchus' ) );
	}
	if ( ! function_exists( 'fw_si_settings_page_can_edit' ) || ! fw_si_settings_page_can_edit() ) {
		wp_safe_redirect(
			add_query_arg(
				[
					'page'                    => 'searchus',
					'fw_si_serp_reset_denied' => '1',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
	$config = get_option( 'fw_si_config', [] );
	if ( ! is_array( $config ) ) {
		$config = [];
	}
	unset( $config['serp_theme_colors'], $config['serp_theme_bg_transparent'] );
	update_option( 'fw_si_config', $config );
	fw_si_serp_theme_run_cache_invalidation();
	set_transient( 'fw_si_serp_theme_reset_notice', '1', 60 );
	// Clean URL only — no fw_serp_theme_reset query arg. Otherwise options.php redirects
	// back to wp_get_referer() after Save and the arg sticks forever in _wp_http_referer.
	wp_safe_redirect( admin_url( 'admin.php?page=searchus' ) );
	exit;
}

add_action( 'admin_post_fw_si_reset_serp_theme', 'fw_si_handle_admin_reset_serp_theme' );

/**
 * Drop legacy ?fw_serp_theme_reset=1 from the address bar (bookmarks / old redirects).
 */
add_action(
	'load-toplevel_page_searchus',
	function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin-only legacy query arg cleanup.
		if ( ! isset( $_GET['fw_serp_theme_reset'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( sanitize_text_field( wp_unslash( (string) $_GET['fw_serp_theme_reset'] ) ) !== '1' ) {
			return;
		}
		wp_safe_redirect( remove_query_arg( 'fw_serp_theme_reset' ) );
		exit;
	}
);
