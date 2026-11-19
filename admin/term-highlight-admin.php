<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Admin: Results → Design & UX → Highlight panel.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render Results → Design & UX → Highlight settings panel.
 */
function fw_si_render_serp_term_highlight_panel(): void {
	$settings = function_exists( 'fw_si_term_highlight_settings' ) ? fw_si_term_highlight_settings() : [
		'results_enabled' => 0,
		'page_enabled'    => 0,
		'color'           => defined( 'FW_SI_TERM_HIGHLIGHT_DEFAULT_COLOR' ) ? FW_SI_TERM_HIGHLIGHT_DEFAULT_COLOR : '#FFE58A',
	];
	$can_edit  = function_exists( 'fw_si_settings_page_can_edit' ) && fw_si_settings_page_can_edit();
	$disabled  = $can_edit ? '' : ' disabled';
	$opt       = 'fw_si_term_highlight';
	$dep_style = empty( $settings['results_enabled'] ) ? 'display:none' : '';
	$color     = (string) ( $settings['color'] ?? '#FFE58A' );
	$hex_norm  = function_exists( 'fw_si_sanitize_serp_theme_hex' ) ? fw_si_sanitize_serp_theme_hex( $color ) : $color;
	if ( $hex_norm === '' ) {
		$hex_norm = '#FFE58A';
	}
	$color_val = strtolower( $hex_norm );
	$fid       = 'fw_si_term_highlight_color';
	$cid       = $fid . '_picker';
	?>
	<div class="fw-si-term-highlight-admin" id="fw-si-term-highlight-panel">
		<h3><?php esc_html_e( 'Highlight Search Terms', 'searchus' ); ?></h3>
		<p class="description">
			<?php esc_html_e( 'Yellow marks on matching words in search results (results page, Predictive Search, and Search Embeds). Optionally continue the highlight on the page a visitor opens from those results — same browser tab only, and only on that one page. Requires the SearchUs Search Engine Results Page (SERP) Template above; button labels are not highlighted.', 'searchus' ); ?>
		</p>
		<?php if ( ! $can_edit ) : ?>
			<p class="description"><?php esc_html_e( 'Unlock settings to change Highlight Search Terms.', 'searchus' ); ?></p>
		<?php endif; ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Highlight on Results', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[results_enabled]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<label>
						<input type="checkbox" id="fw-si-term-hl-results" name="<?php echo esc_attr( $opt ); ?>[results_enabled]" value="1" <?php checked( ! empty( $settings['results_enabled'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
						<?php esc_html_e( 'Highlight matching words in result titles and excerpts', 'searchus' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Marks matching words in result titles and excerpts (results page, Predictive Search, and Search Embeds). Does not apply on Smart 404 pages. Choose which words to mark below.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-term-hl-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'Words to Highlight', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[match_query]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[match_synonyms]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<fieldset>
						<label style="display:block;margin-bottom:6px;">
							<input type="checkbox" id="fw-si-term-hl-match-query" name="<?php echo esc_attr( $opt ); ?>[match_query]" value="1" <?php checked( ! empty( $settings['match_query'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
							<?php esc_html_e( 'Search words', 'searchus' ); ?>
						</label>
						<label style="display:block;">
							<input type="checkbox" id="fw-si-term-hl-match-synonyms" name="<?php echo esc_attr( $opt ); ?>[match_synonyms]" value="1" <?php checked( ! empty( $settings['match_synonyms'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
							<?php esc_html_e( 'Synonym forms', 'searchus' ); ?>
						</label>
					</fieldset>
					<p class="description">
						<?php esc_html_e( 'Search words are what SearchUs searched with after spelling help (including simple singular/plural forms), skipping stop words. Synonym forms come from Intent → Synonyms. Check one or both.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-term-hl-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'Highlight on Opened Page', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[page_enabled]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<label>
						<input type="checkbox" id="fw-si-term-hl-page" name="<?php echo esc_attr( $opt ); ?>[page_enabled]" value="1" <?php checked( ! empty( $settings['page_enabled'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
						<?php esc_html_e( 'Also highlight on the page opened from a result (same tab)', 'searchus' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Marks words in the main article body only. Cleared when the visitor goes to a different page. Results that open in a new tab (including injected results set to open in a new tab) are not highlighted on the destination page.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-term-hl-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="<?php echo esc_attr( $fid ); ?>"><?php esc_html_e( 'Highlight Color', 'searchus' ); ?></label></th>
				<td>
					<div class="fw-si-serp-theme-col fw-si-term-hl-color" data-fw-si-term-hl-color="1">
						<div class="fw-si-serp-theme-swatch-cell">
							<input
								type="color"
								class="fw-si-serp-theme-color"
								id="<?php echo esc_attr( $cid ); ?>"
								value="<?php echo esc_attr( $color_val ); ?>"
								data-fw-si-serp-hex-target="<?php echo esc_attr( $fid ); ?>"
								aria-label="<?php esc_attr_e( 'Color picker: Highlight Color', 'searchus' ); ?>"
								title="<?php esc_attr_e( 'Color picker: Highlight Color', 'searchus' ); ?>"
								<?php echo esc_attr( $disabled ); ?>
							/>
						</div>
						<div class="fw-si-serp-theme-hex-cell">
							<input
								type="text"
								class="fw-si-serp-theme-hex"
								id="<?php echo esc_attr( $fid ); ?>"
								name="<?php echo esc_attr( $opt ); ?>[color]"
								value="<?php echo esc_attr( $hex_norm ); ?>"
								pattern="#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})"
								placeholder="#RRGGBB"
								spellcheck="false"
								autocomplete="off"
								<?php echo esc_attr( $disabled ); ?>
							/>
						</div>
					</div>
					<p class="description">
						<?php esc_html_e( 'Default is yellow. Click the swatch for the browser color picker, or type #rgb / #rrggbb.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
		</table>
	</div>
	<?php
}
