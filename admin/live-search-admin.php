<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Admin: SERP > Live Search panel.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render SERP > Live Search panel (fields post with the main settings form).
 */
function fw_si_render_serp_live_search_panel(): void {
	$settings = function_exists( 'fw_si_live_search_settings' ) ? fw_si_live_search_settings() : [];
	$can_edit = function_exists( 'fw_si_settings_page_can_edit' ) && fw_si_settings_page_can_edit();
	$disabled = $can_edit ? '' : ' disabled';
	$vocab    = function_exists( 'fw_si_live_get_vocab' ) ? fw_si_live_get_vocab() : [];
	$opt      = 'fw_si_live_search';
	$dep_style = empty( $settings['enabled'] ) ? 'display:none' : '';
	$refresh  = wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_live_refresh_vocab' ), 'fw_si_live_refresh_vocab' );
	?>
	<div class="fw-si-live-search-admin" id="fw-si-live-search-panel">
		<h3><?php esc_html_e( 'Predictive Search', 'searchus' ); ?></h3>
		<p class="description">
			<?php esc_html_e( 'Shows suggestions and top results while visitors type in your header search, and wherever else you choose below. Pressing Enter still opens the full results page.', 'searchus' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Word suggestions come from your own index and never count as searches. Result previews count as one search per typing session, even if the visitor pauses several times. A session covers up to 4 previews within 30 seconds; typing past that starts a new counted search. Going on to the results page from the session is not counted again.', 'searchus' ); ?>
		</p>
		<?php if ( ! $can_edit ) : ?>
			<p class="description"><?php esc_html_e( 'Unlock settings to change Predictive Search.', 'searchus' ); ?></p>
		<?php endif; ?>
		<?php $conflicts = function_exists( 'fw_si_live_search_conflicts' ) ? fw_si_live_search_conflicts() : []; ?>
		<?php if ( ! empty( $conflicts ) ) : ?>
			<div class="notice notice-warning inline fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<p>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: comma-separated plugin or theme names */
							esc_html__( 'Possible conflict: %s can show its own search-as-you-type dropdown. If visitors see two dropdowns, turn off that feature in the plugin or theme, or set “Header search” and “Body search boxes” below to Off so SearchUs Predictive Search only runs in Search Embeds and on the results page.', 'searchus' ),
							'<strong>' . esc_html( implode( ', ', $conflicts ) ) . '</strong>'
						),
						[ 'strong' => [] ]
					);
					?>
				</p>
			</div>
		<?php endif; ?>
		<?php
		$live_embeds = 0;
		if ( function_exists( 'fw_si_get_search_embeds' ) ) {
			foreach ( fw_si_get_search_embeds() as $embed ) {
				if ( ( $embed['live'] ?? 'on' ) !== 'off' ) {
					$live_embeds++;
				}
			}
		}
		?>
		<?php if ( ! empty( $settings['enabled'] ) && ( $settings['header_level'] ?? 'full' ) === 'off' && ( $settings['body_level'] ?? 'words' ) === 'off' && 0 === $live_embeds ) : ?>
			<div class="notice notice-warning inline fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<p><?php esc_html_e( 'Predictive Search is on, but visitors will only see it in the search box on the results page. To show it in your header search, set “Header search” below to Full or Word suggestions only, or turn Predictive Search on for a Search Embed.', 'searchus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
		$level_labels = [
			'off'   => __( 'Off', 'searchus' ),
			'words' => __( 'Word Suggestions Only', 'searchus' ),
			'full'  => __( 'Full (Suggestions and Result Previews)', 'searchus' ),
		];
		?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Predictive Search', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[enabled]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<label>
						<input type="checkbox" id="fw-si-live-enabled" name="<?php echo esc_attr( $opt ); ?>[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
						<?php esc_html_e( 'Show suggestions and results while visitors type', 'searchus' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'If your theme has its own search-as-you-type dropdown, turn that off to avoid two dropdowns.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-header-level"><?php esc_html_e( 'Header Search', 'searchus' ); ?></label></th>
				<td>
					<select id="fw-si-live-header-level" name="<?php echo esc_attr( $opt ); ?>[header_level]"<?php echo esc_attr( $disabled ); ?>>
						<?php foreach ( $level_labels as $level => $label ) : ?>
							<option value="<?php echo esc_attr( $level ); ?>" <?php selected( $settings['header_level'] ?? 'full', $level ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">
						<?php esc_html_e( 'Your theme’s search in the header, navigation and mobile menu, including the search box that opens when visitors click a header search icon. Full is recommended. Set it to Off if your header search stops working or another plugin already adds a dropdown there; the box then simply opens the results page.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-body-level"><?php esc_html_e( 'Body Search Boxes', 'searchus' ); ?></label></th>
				<td>
					<select id="fw-si-live-body-level" name="<?php echo esc_attr( $opt ); ?>[body_level]"<?php echo esc_attr( $disabled ); ?>>
						<?php foreach ( $level_labels as $level => $label ) : ?>
							<option value="<?php echo esc_attr( $level ); ?>" <?php selected( $settings['body_level'] ?? 'words', $level ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">
						<?php esc_html_e( 'Your theme’s other search boxes: in page content, sidebars and footer widgets. Word suggestions only by default, which never counts as a search. Choose Full only if visitors search from those boxes often, since it counts one search per typing session there too. Set it to Off if those boxes should stay plain boxes that open the results page. Search Embeds have their own setting under SERP → Search Embeds, and the results page uses “On the results page” below.', 'searchus' ); ?>
					</p>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-preview-count"><?php esc_html_e( 'Results Shown', 'searchus' ); ?></label></th>
				<td>
					<select id="fw-si-live-preview-count" name="<?php echo esc_attr( $opt ); ?>[preview_count]"<?php echo esc_attr( $disabled ); ?>>
						<?php for ( $n = 3; $n <= 8; $n++ ) : ?>
							<option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( (int) ( $settings['preview_count'] ?? 5 ), $n ); ?>><?php echo esc_html( (string) $n ); ?></option>
						<?php endfor; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Products and pages/posts each show up to this many. More than 5 can push results below the fold on phones.', 'searchus' ); ?></p>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'All Tab', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[all_same]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<label>
						<input type="checkbox" id="fw-si-live-all-same" name="<?php echo esc_attr( $opt ); ?>[all_same]" value="1" <?php checked( ! empty( $settings['all_same'] ) ); ?><?php echo esc_attr( $disabled ); ?> aria-controls="fw-si-live-all-panel" />
						<?php esc_html_e( 'Same as results page', 'searchus' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'When ticked, the dropdown’s All tab shows the same types, order and maximums as SERP → Layout → All Tab Results. Untick to choose them for the dropdown only.', 'searchus' ); ?></p>
					<div id="fw-si-live-all-panel" class="fw-si-live-all-panel"<?php echo empty( $settings['all_same'] ) ? '' : ' hidden'; ?>>
						<?php
						if ( function_exists( 'fw_si_render_all_tab_panel' ) ) {
							fw_si_render_all_tab_panel(
								[
									'name_all'  => $opt . '[all]',
									'name_caps' => $opt . '[all_caps]',
									'panel'     => $settings['all'] ?? [],
									'caps'      => $settings['all_caps'] ?? [],
									'id_prefix' => 'fw-si-live-all',
									'context'   => 'live',
									'disabled'  => ! $can_edit,
								]
							);
						}
						?>
					</div>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-suggestion-count"><?php esc_html_e( 'Words Suggested', 'searchus' ); ?></label></th>
				<td>
					<select id="fw-si-live-suggestion-count" name="<?php echo esc_attr( $opt ); ?>[suggestion_count]"<?php echo esc_attr( $disabled ); ?>>
						<?php for ( $n = 1; $n <= 8; $n++ ) : ?>
							<option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( (int) ( $settings['suggestion_count'] ?? 4 ), $n ); ?>><?php echo esc_html( (string) $n ); ?></option>
						<?php endfor; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How many word suggestions appear above the results, including popular searches. Suggesting words never counts as a search.', 'searchus' ); ?></p>
				</td>
			</tr>
			<?php if ( class_exists( 'WooCommerce' ) ) : ?>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'Buy Now Button', 'searchus' ); ?></th>
				<td>
					<?php fw_si_render_wc_buy_now_destination_radios( $opt . '[buy_now_destination]', (string) ( $settings['buy_now_destination'] ?? 'checkout' ), $disabled ); ?>
					<p class="description"><?php esc_html_e( 'Same choices as Ecommerce → Buy Now button, saved separately so the dropdown and the results page can differ. Out-of-stock products never get a button; they show an “Out of stock” note and link to the product page.', 'searchus' ); ?></p>
				</td>
			</tr>
			<?php else : ?>
				<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[buy_now_destination]" value="<?php echo esc_attr( (string) ( $settings['buy_now_destination'] ?? 'checkout' ) ); ?>"<?php echo esc_attr( $disabled ); ?> />
			<?php endif; ?>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'Popular Searches', 'searchus' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[popular_searches]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[popular_searches]" value="1" <?php checked( ! empty( $settings['popular_searches'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
						<?php esc_html_e( 'Suggest searches other visitors have made', 'searchus' ); ?>
					</label>
					<p class="description">
						<?php
						printf(
							/* translators: %d: minimum number of different days a search was made */
							esc_html__( 'Chosen from Analytics: searches made on at least %d different days in the last 90, where a visitor clicked a result and the latest search still found results. They are suggested first, before words from your site. Searches need at least 4 letters; email addresses, web addresses and long numbers are never suggested. Visitors can see what others typed, so remove anything unwanted with × below. Suggested text for your privacy policy is in Settings → Privacy.', 'searchus' ),
							(int) FW_SI_LIVE_PAST_QUERY_MIN
						);
						?>
					</p>
					<?php
					$past_on   = function_exists( 'fw_si_live_analytics_on' ) && fw_si_live_analytics_on();
					$past_list = ( $past_on && function_exists( 'fw_si_live_past_queries_unfiltered_by_setting' ) ) ? fw_si_live_past_queries_unfiltered_by_setting() : [];
					?>
					<?php if ( ! $past_on ) : ?>
						<p class="description"><strong><?php esc_html_e( 'Analytics is off, so no popular searches are suggested. Word suggestions from your site still work. Turn on Analytics in the Analytics tab to suggest popular searches too.', 'searchus' ); ?></strong></p>
					<?php else : ?>
						<div class="fw-si-live-past-list">
							<p>
								<strong>
									<?php
									printf(
										/* translators: %d: number of searches */
										empty( $settings['popular_searches'] ) ? esc_html__( 'Would Be Suggested (%d)', 'searchus' ) : esc_html__( 'Currently Suggested (%d)', 'searchus' ),
										count( $past_list )
									);
									?>
								</strong>
							</p>
							<?php if ( ! $past_list ) : ?>
								<p class="description"><?php esc_html_e( 'None yet. Searches appear here once they meet the rules above. The list updates twice a day.', 'searchus' ); ?></p>
							<?php else : ?>
								<p class="fw-si-live-past-chips">
									<?php foreach ( $past_list as $pq ) : ?>
										<span class="fw-si-live-past-chip"><?php echo esc_html( $pq[0] ); ?><button type="button" class="fw-si-live-past-block" data-q="<?php echo esc_attr( $pq[0] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a past search */ __( 'Block “%s”', 'searchus' ), $pq[0] ) ); ?>" title="<?php esc_attr_e( 'Add to Blocked words', 'searchus' ); ?>"<?php echo esc_attr( $disabled ); ?>>&times;</button></span>
									<?php endforeach; ?>
								</p>
								<p class="description"><?php esc_html_e( 'Most-searched first. × adds the search to Blocked words below. The list updates twice a day.', 'searchus' ); ?></p>
								<p class="description" id="fw-si-live-past-save-note" hidden><strong><?php esc_html_e( 'Save settings to stop suggesting the searches you removed.', 'searchus' ); ?></strong></p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-blocked"><?php esc_html_e( 'Blocked Words', 'searchus' ); ?></label></th>
				<td>
					<textarea id="fw-si-live-blocked" name="<?php echo esc_attr( $opt ); ?>[blocked_words]" rows="4" cols="40" class="large-text code"<?php echo esc_attr( $disabled ); ?>><?php echo esc_textarea( (string) ( $settings['blocked_words'] ?? '' ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Your own words, one word or phrase per line. Suggestions containing them are never shown, whether they come from popular searches or your site’s words. Visitors can still search for them and see results.', 'searchus' ); ?></p>
					<?php
					$builtin = function_exists( 'fw_si_live_offensive_words' ) ? fw_si_live_offensive_words() : [];
					$allowed = [];
					foreach ( explode( "\n", (string) ( $settings['allowed_words'] ?? '' ) ) as $a ) {
						$a = trim( $a );
						if ( $a !== '' ) {
							$allowed[ $a ] = true;
						}
					}
					$removed = count( array_intersect( $builtin, array_keys( $allowed ) ) );
					?>
					<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[filter_offensive]" value="0"<?php echo esc_attr( $disabled ); ?> />
					<p>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[filter_offensive]" value="1" <?php checked( ! empty( $settings['filter_offensive'] ) ); ?><?php echo esc_attr( $disabled ); ?> />
							<?php
							printf(
								/* translators: %d: number of words in the built-in list */
								esc_html__( 'Also block the built-in offensive words (%d)', 'searchus' ),
								count( $builtin )
							);
							?>
						</label>
					</p>
					<p class="description"><?php esc_html_e( 'An English list of profanity, sexual terms and slurs that SearchUs keeps up to date, matched as whole words. Only untick this if your site is adult related and those words should be suggested. Search results are never filtered.', 'searchus' ); ?></p>
					<?php if ( $builtin ) : ?>
						<textarea id="fw-si-live-allowed" name="<?php echo esc_attr( $opt ); ?>[allowed_words]" hidden<?php echo esc_attr( $disabled ); ?>><?php echo esc_textarea( implode( "\n", array_keys( $allowed ) ) ); ?></textarea>
						<details class="fw-si-live-offensive-list">
							<summary>
								<?php
								printf(
									/* translators: %d: number of words in the built-in list */
									esc_html__( 'View built-in list (%d words) - Warning: contains offensive language', 'searchus' ),
									count( $builtin )
								);
								?>
							</summary>
							<p class="fw-si-live-past-chips">
								<?php foreach ( $builtin as $w ) : ?>
									<?php $is_removed = isset( $allowed[ $w ] ); ?>
									<span class="fw-si-live-past-chip fw-si-live-builtin-chip<?php echo $is_removed ? ' is-blocked' : ''; ?>"><?php echo esc_html( $w ); ?><button type="button" class="fw-si-live-builtin-toggle" data-word="<?php echo esc_attr( $w ); ?>" data-remove-label="<?php echo esc_attr( sprintf( /* translators: %s: a built-in blocked word */ __( 'Allow “%s” in suggestions', 'searchus' ), $w ) ); ?>" data-restore-label="<?php echo esc_attr( sprintf( /* translators: %s: a built-in blocked word */ __( 'Block “%s” again', 'searchus' ), $w ) ); ?>" aria-label="<?php echo esc_attr( sprintf( $is_removed ? __( 'Block “%s” again', 'searchus' ) : __( 'Allow “%s” in suggestions', 'searchus' ), $w ) ); ?>"<?php echo esc_attr( $disabled ); ?>><?php echo $is_removed ? '&#8634;' : '&times;'; ?></button></span>
								<?php endforeach; ?>
							</p>
							<p class="description"><?php esc_html_e( '× allows a word your products need, for example “bitch” for a dog breeder or “xxx” as a clothing size. ↺ blocks it again. Save settings to apply.', 'searchus' ); ?></p>
						</details>
						<p class="description" id="fw-si-live-builtin-removed"<?php echo $removed ? '' : ' hidden'; ?>>
							<?php
							printf(
								/* translators: %s: number of built-in words the merchant allowed */
								esc_html__( 'Allowed from the built-in list: %s. Open the list to block them again.', 'searchus' ),
								'<span class="fw-si-live-builtin-count">' . (int) $removed . '</span>'
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><label for="fw-si-live-serp-mode"><?php esc_html_e( 'On the Results Page', 'searchus' ); ?></label></th>
				<td>
					<?php $serp_mode = $settings['serp_mode'] ?? 'instant'; ?>
					<select id="fw-si-live-serp-mode" name="<?php echo esc_attr( $opt ); ?>[serp_mode]"<?php echo esc_attr( $disabled ); ?>>
						<option value="instant" <?php selected( $serp_mode, 'instant' ); ?>><?php esc_html_e( 'Update Results as You Type (Recommended)', 'searchus' ); ?></option>
						<option value="words" <?php selected( $serp_mode, 'words' ); ?>><?php esc_html_e( 'Word Suggestions Only', 'searchus' ); ?></option>
						<option value="full" <?php selected( $serp_mode, 'full' ); ?>><?php esc_html_e( 'Suggestions and Result Previews', 'searchus' ); ?></option>
						<option value="off" <?php selected( $serp_mode, 'off' ); ?>><?php esc_html_e( 'Off', 'searchus' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Applies to the search box on the results page only. Your header search follows “Header search” above on every page.', 'searchus' ); ?></p>
					<p class="description"><?php esc_html_e( 'Update Results as You Type: word suggestions while typing, then the results on the page update by themselves once the visitor pauses on a finished word, with no dropdown covering them. On phones the keyboard then closes so the new results show. Each update counts as one search, the same as pressing Enter. Product filters reset when the search changes, as they do when pressing Enter. The Smart 404 recovery page always uses word suggestions only.', 'searchus' ); ?></p>
					<p class="description"><?php esc_html_e( 'Word Suggestions Only: nothing counts until the visitor presses Enter. Suggestions and Result Previews: a dropdown of top results over the page; counts one search per typing session. Every dropdown starts with “Search for …” so visitors always see how to run what they typed.', 'searchus' ); ?></p>
				</td>
			</tr>
			<tr class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>">
				<th scope="row"><?php esc_html_e( 'Word List', 'searchus' ); ?></th>
				<td>
					<?php if ( ! empty( $vocab['version'] ) ) : ?>
						<p>
							<?php
							printf(
								/* translators: 1: number of words, 2: time since refresh */
								esc_html__( '%1$s words, refreshed %2$s ago.', 'searchus' ),
								esc_html( number_format_i18n( (int) ( $vocab['total_words'] ?? 0 ) ) ),
								esc_html( human_time_diff( (int) ( $vocab['fetched_at'] ?? time() ) ) )
							);
							?>
						</p>
					<?php else : ?>
						<p><?php esc_html_e( 'Not downloaded yet. It downloads when Predictive Search is turned on and after each index update.', 'searchus' ); ?></p>
					<?php endif; ?>
					<p><a href="<?php echo esc_url( $refresh ); ?>" class="button button-secondary"><?php esc_html_e( 'Refresh Word List Now', 'searchus' ); ?></a></p>
					<p class="description"><?php esc_html_e( 'Refreshes automatically after every reindex and page update. Use this only if suggestions look out of date.', 'searchus' ); ?></p>
				</td>
			</tr>
		</table>
		<h4 class="fw-si-live-dependent" style="<?php echo esc_attr( $dep_style ); ?>"><?php esc_html_e( 'Advanced', 'searchus' ); ?></h4>
		<table class="form-table fw-si-live-dependent" role="presentation" style="<?php echo esc_attr( $dep_style ); ?>">
			<tr>
				<th scope="row"><label for="fw-si-live-header-selector"><?php esc_html_e( 'Header Search CSS Selector', 'searchus' ); ?></label></th>
				<td>
					<input type="text" id="fw-si-live-header-selector" class="large-text code" maxlength="<?php echo esc_attr( (string) FW_SI_LIVE_HEADER_SELECTOR_MAX ); ?>" name="<?php echo esc_attr( $opt ); ?>[header_selector]" value="<?php echo esc_attr( (string) ( $settings['header_selector'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( '.my-header-search, #search-popup' ); ?>"<?php echo esc_attr( $disabled ); ?> />
					<p class="description"><?php esc_html_e( 'Optional. Most themes need nothing here: search boxes in the header, navigation and mobile menu are found automatically. If your theme opens its search somewhere SearchUs does not recognise and it gets the body setting instead of the header setting, enter CSS selectors for that box or its container, separated by commas. Boxes matching them, or inside matching elements, use the Header search setting. A selector the browser cannot read is ignored.', 'searchus' ); ?></p>
				</td>
			</tr>
		</table>
	</div>
	<?php
}

/**
 * One-time notice after Popular searches was switched on for an existing install.
 */
add_action( 'admin_notices', function (): void {
	if ( get_option( 'fw_si_live_popular_on_notice', '' ) !== '1' || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check for where the notice shows.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( $page !== 'searchus' ) {
		return;
	}
	$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_dismiss_popular_on_notice' ), 'fw_si_dismiss_popular_on_notice' );
	echo '<div class="notice notice-info"><p>';
	esc_html_e( 'Predictive Search now suggests popular searches: ones made on several different days, where a visitor clicked a result. See the list and remove any under SERP → Predictive Search → Popular searches, or turn it off there.', 'searchus' );
	echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'searchus' ) . '</a>';
	echo '</p></div>';
} );

/**
 * One-time notice after the results page was switched to "Update results as you type".
 */
add_action( 'admin_notices', function (): void {
	if ( get_option( 'fw_si_live_serp_instant_notice', '' ) !== '1' || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check for where the notice shows.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( $page !== 'searchus' ) {
		return;
	}
	$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_dismiss_serp_instant_notice' ), 'fw_si_dismiss_serp_instant_notice' );
	echo '<div class="notice notice-info"><p>';
	esc_html_e( 'The search box on your results page now updates the results as visitors type: when they pause after a finished word, the results refresh without a reload. Each update counts as one search, the same as pressing Enter. To go back to word suggestions only, change SERP → Predictive Search → On the Results Page.', 'searchus' );
	echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'searchus' ) . '</a>';
	echo '</p></div>';
} );

add_action(
	'admin_post_fw_si_dismiss_serp_instant_notice',
	function (): void {
		check_admin_referer( 'fw_si_dismiss_serp_instant_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'searchus' ) );
		}
		delete_option( 'fw_si_live_serp_instant_notice' );
		$ref = wp_get_referer();
		wp_safe_redirect( $ref ? $ref : admin_url( 'admin.php?page=searchus' ) );
		exit;
	}
);

add_action(
	'admin_post_fw_si_dismiss_popular_on_notice',
	function (): void {
		check_admin_referer( 'fw_si_dismiss_popular_on_notice' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'searchus' ) );
		}
		delete_option( 'fw_si_live_popular_on_notice' );
		$ref = wp_get_referer();
		wp_safe_redirect( $ref ? $ref : admin_url( 'admin.php?page=searchus' ) );
		exit;
	}
);

/**
 * Suggested privacy policy text (Settings → Privacy → Policy Guide).
 */
function fw_si_live_privacy_policy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for sites using SearchUs. Edit it to match the features you have turned on.', 'searchus' ) . '</p>'
		. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'searchus' ) . ' </strong>'
		. esc_html__( 'Our site search is provided by SearchUs (searchus.io). When you search, or type in a search box that shows suggestions as you type, the words you type are sent to SearchUs to find matching results. Your name, email address, IP address and cookies are not sent with them. We keep a count of searches that return results to understand what visitors look for; these counts are not linked to you.', 'searchus' )
		. '</p><p>'
		. esc_html__( 'If popular search suggestions are turned on, searches made on several different days on this site may be suggested to other visitors as they type. Words we have blocked are never suggested.', 'searchus' )
		. '</p><p>'
		. esc_html__( 'Predictive search gives each typing session a random ID so it counts as one search. The ID is kept only in the open page, is not stored in a cookie and is not linked to you.', 'searchus' )
		. '</p><p>'
		. esc_html__( 'To show word suggestions without extra requests, predictive search may keep a list of words from this site in your browser’s local storage. The list contains no information about you.', 'searchus' )
		. '</p>';
	wp_add_privacy_policy_content( 'SearchUs', wp_kses_post( $content ) );
}
add_action( 'admin_init', 'fw_si_live_privacy_policy_content' );

/**
 * admin-post: refresh the word list now, then return to settings.
 */
function fw_si_admin_live_refresh_vocab(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.', 'searchus' ) );
	}
	check_admin_referer( 'fw_si_live_refresh_vocab' );
	$ok = function_exists( 'fw_si_live_fetch_vocabulary' ) && fw_si_live_fetch_vocabulary( true );
	$back = wp_get_referer();
	if ( ! $back ) {
		$back = admin_url( 'admin.php?page=searchus' );
	}
	wp_safe_redirect( add_query_arg( 'fw_si_live_vocab', $ok ? 'ok' : 'fail', $back ) );
	exit;
}
add_action( 'admin_post_fw_si_live_refresh_vocab', 'fw_si_admin_live_refresh_vocab' );
