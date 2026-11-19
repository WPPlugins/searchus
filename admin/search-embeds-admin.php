<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Admin: Results → Search Embeds panel.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product categories for multi-select (hierarchical, from WooCommerce product_cat).
 *
 * @return array<int,array{id:int,name:string,parent:int,depth:int}>
 */
function fw_si_search_embeds_product_cat_options(): array {
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		return [];
	}
	$terms = get_terms(
		[
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'number'     => 0,
		]
	);
	if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
		return [];
	}

	$by_parent = [];
	foreach ( $terms as $t ) {
		if ( ! $t instanceof WP_Term ) {
			continue;
		}
		$p = (int) $t->parent;
		if ( ! isset( $by_parent[ $p ] ) ) {
			$by_parent[ $p ] = [];
		}
		$by_parent[ $p ][] = $t;
	}
	foreach ( $by_parent as $p => $list ) {
		usort(
			$list,
			static function ( $a, $b ) {
				return strcasecmp( $a->name, $b->name );
			}
		);
		$by_parent[ $p ] = $list;
	}

	$out = [];
	$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $by_parent ) {
		if ( empty( $by_parent[ $parent ] ) ) {
			return;
		}
		foreach ( $by_parent[ $parent ] as $t ) {
			$out[] = [
				'id'     => (int) $t->term_id,
				'name'   => (string) $t->name,
				'parent' => (int) $t->parent,
				'depth'  => $depth,
			];
			$walk( (int) $t->term_id, $depth + 1 );
		}
	};
	$walk( 0, 0 );
	return $out;
}

/**
 * Render Results → Search Embeds panel.
 */
function fw_si_render_serp_search_embeds_panel(): void {
	$embeds       = function_exists( 'fw_si_get_search_embeds' ) ? fw_si_get_search_embeds() : [];
	$can_edit     = function_exists( 'fw_si_settings_page_can_edit' ) && fw_si_settings_page_can_edit();
	$media_crawl  = function_exists( 'fw_si_search_embed_crawl_enabled_media_types' ) ? fw_si_search_embed_crawl_enabled_media_types() : [];
	$media_labels = function_exists( 'fw_si_search_embed_media_type_labels' ) ? fw_si_search_embed_media_type_labels() : [];
	$product_cats = fw_si_search_embeds_product_cat_options();
	$woo_ok       = class_exists( 'WooCommerce' ) || post_type_exists( 'product' );
	$embeds_json  = wp_json_encode( $embeds );
	if ( ! is_string( $embeds_json ) ) {
		$embeds_json = '[]';
	}
	?>
	<div class="fw-si-search-embeds" id="fw-si-search-embeds-panel" data-can-edit="<?php echo $can_edit ? '1' : '0'; ?>">
		<h3><?php esc_html_e( 'Search Embeds', 'searchus' ); ?></h3>
		<p class="description">
			<?php esc_html_e( 'Create search boxes that return only the content types (and product categories) you choose. Paste the shortcode into pages, posts, or a page builder.', 'searchus' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Content must also be indexed under Crawl → Inclusion. Media choices mirror types enabled for crawl (PDFs and Documents are separate).', 'searchus' ); ?>
		</p>

		<?php if ( ! $can_edit ) : ?>
			<p class="description"><?php esc_html_e( 'Unlock settings to add or edit search embeds.', 'searchus' ); ?></p>
		<?php endif; ?>

		<input type="hidden" name="fw_si_search_embeds" id="fw-si-search-embeds-json" value="<?php echo esc_attr( $embeds_json ); ?>" />
		<?php // Set to 1 by admin JS only when the in-memory list is intentionally empty (user removed all rows). ?>
		<input type="hidden" name="fw_si_search_embeds_allow_empty" id="fw-si-search-embeds-allow-empty" value="0" />

		<div class="fw-si-search-embeds-layout">
			<div class="fw-si-search-embeds-list-wrap">
				<h4><?php esc_html_e( 'Saved Embeds', 'searchus' ); ?></h4>
				<div id="fw-si-search-embeds-list" class="fw-si-search-embeds-list" aria-live="polite"></div>
				<p id="fw-si-search-embeds-status" class="description fw-si-embed-status" style="display:none;" role="status"></p>
				<p id="fw-si-search-embeds-empty" class="description" style="display:none;">
					<?php esc_html_e( 'No embeds yet. Create one with the form.', 'searchus' ); ?>
				</p>
			</div>

			<div class="fw-si-search-embeds-builder<?php echo $can_edit ? '' : ' is-disabled'; ?>">
				<h4 id="fw-si-embed-builder-title"><?php esc_html_e( 'Create Embed', 'searchus' ); ?></h4>
				<input type="hidden" id="fw-si-embed-edit-id" value="" />

				<p>
					<label for="fw-si-embed-label"><strong><?php esc_html_e( 'Name', 'searchus' ); ?></strong></label><br />
					<input type="text" class="regular-text" id="fw-si-embed-label" maxlength="80" placeholder="<?php echo esc_attr__( 'e.g. Shop products only', 'searchus' ); ?>" <?php disabled( ! $can_edit ); ?> />
				</p>
				<p>
					<label for="fw-si-embed-slug"><strong><?php esc_html_e( 'Shortcode ID', 'searchus' ); ?></strong></label><br />
					<input type="text" class="regular-text" id="fw-si-embed-slug" maxlength="64" placeholder="<?php echo esc_attr__( 'auto-from-name', 'searchus' ); ?>" <?php disabled( ! $can_edit ); ?> />
					<span class="description"><?php esc_html_e( 'Letters, numbers, hyphens. Used as scope="…".', 'searchus' ); ?></span>
				</p>

				<fieldset class="fw-si-embed-types">
					<legend><strong><?php esc_html_e( 'Content to Include', 'searchus' ); ?></strong></legend>
					<label class="fw-si-checkbox fw-si-embed-type-row">
						<input type="checkbox" id="fw-si-embed-all" value="1" <?php disabled( ! $can_edit ); ?> />
						<?php esc_html_e( 'All indexed content', 'searchus' ); ?>
					</label>
					<label class="fw-si-checkbox fw-si-embed-type-row fw-si-embed-type-part">
						<input type="checkbox" id="fw-si-embed-pages" class="fw-si-embed-part" value="page" <?php disabled( ! $can_edit ); ?> />
						<?php esc_html_e( 'Pages', 'searchus' ); ?>
					</label>
					<label class="fw-si-checkbox fw-si-embed-type-row fw-si-embed-type-part">
						<input type="checkbox" id="fw-si-embed-posts" class="fw-si-embed-part" value="post" <?php disabled( ! $can_edit ); ?> />
						<?php esc_html_e( 'Posts', 'searchus' ); ?>
					</label>
					<?php if ( $woo_ok ) : ?>
					<label class="fw-si-checkbox fw-si-embed-type-row fw-si-embed-type-part">
						<input type="checkbox" id="fw-si-embed-products" class="fw-si-embed-part" value="product" <?php disabled( ! $can_edit ); ?> />
						<?php esc_html_e( 'Products', 'searchus' ); ?>
					</label>
					<?php endif; ?>
					<label class="fw-si-checkbox fw-si-embed-type-row fw-si-embed-type-part">
						<input type="checkbox" id="fw-si-embed-media" class="fw-si-embed-part" value="media" <?php disabled( ! $can_edit || empty( $media_crawl ) ); ?> />
						<?php esc_html_e( 'Media', 'searchus' ); ?>
						<?php if ( empty( $media_crawl ) ) : ?>
							<span class="description"> — <?php esc_html_e( 'enable media under Crawl → Inclusion', 'searchus' ); ?></span>
						<?php endif; ?>
					</label>
				</fieldset>

				<div id="fw-si-embed-media-panel" class="fw-si-embed-subpanel" style="display:none;">
					<p><strong><?php esc_html_e( 'Media Types', 'searchus' ); ?></strong></p>
					<p class="description"><?php esc_html_e( 'Same granularity as crawl. PDFs and Documents are separate.', 'searchus' ); ?></p>
					<label class="fw-si-checkbox fw-si-embed-type-row">
						<input type="checkbox" id="fw-si-embed-media-all" value="1" <?php disabled( ! $can_edit ); ?> />
						<?php esc_html_e( 'All crawl-enabled media', 'searchus' ); ?>
					</label>
					<?php foreach ( $media_crawl as $mt ) : ?>
						<?php
						$mlabel = isset( $media_labels[ $mt ] ) ? $media_labels[ $mt ] : $mt;
						?>
						<label class="fw-si-checkbox fw-si-embed-type-row fw-si-embed-media-type">
							<input type="checkbox" class="fw-si-embed-media-type-cb" value="<?php echo esc_attr( $mt ); ?>" <?php disabled( ! $can_edit ); ?> />
							<?php echo esc_html( $mlabel ); ?>
						</label>
					<?php endforeach; ?>
				</div>

				<?php if ( $woo_ok ) : ?>
				<div id="fw-si-embed-products-panel" class="fw-si-embed-subpanel" style="display:none;">
					<p><strong><?php esc_html_e( 'Product Categories', 'searchus' ); ?></strong></p>
					<p class="description">
						<?php esc_html_e( 'From your WooCommerce product categories. Choose All, or specific categories. Checking a parent also selects its children; server expand includes descendants if only a parent is saved.', 'searchus' ); ?>
					</p>
					<?php if ( empty( $product_cats ) ) : ?>
						<p class="description"><?php esc_html_e( 'No product categories found.', 'searchus' ); ?></p>
					<?php else : ?>
						<label class="fw-si-checkbox fw-si-embed-type-row">
							<input type="checkbox" id="fw-si-embed-cats-all" value="1" <?php disabled( ! $can_edit ); ?> />
							<?php esc_html_e( 'All product categories', 'searchus' ); ?>
						</label>
						<input type="search" id="fw-si-embed-cat-filter" class="regular-text fw-si-embed-cat-filter" placeholder="<?php echo esc_attr__( 'Filter categories…', 'searchus' ); ?>" autocomplete="off" <?php disabled( ! $can_edit ); ?> />
						<div class="fw-si-embed-cat-list" id="fw-si-embed-cat-list" role="group" aria-label="<?php echo esc_attr__( 'Product Categories', 'searchus' ); ?>">
							<?php foreach ( $product_cats as $cat ) : ?>
								<?php
								$depth = max( 0, (int) $cat['depth'] );
								$pid   = (int) $cat['parent'];
								?>
								<label
									class="fw-si-checkbox fw-si-embed-cat-row"
									data-name="<?php echo esc_attr( strtolower( (string) $cat['name'] ) ); ?>"
									data-id="<?php echo esc_attr( (string) (int) $cat['id'] ); ?>"
									style="padding-left:<?php echo esc_attr( (string) ( 8 + $depth * 16 ) ); ?>px;"
								>
									<input
										type="checkbox"
										class="fw-si-embed-cat-cb"
										value="<?php echo esc_attr( (string) (int) $cat['id'] ); ?>"
										data-parent="<?php echo esc_attr( (string) $pid ); ?>"
										data-depth="<?php echo esc_attr( (string) $depth ); ?>"
										<?php disabled( ! $can_edit ); ?>
									/>
									<?php echo esc_html( (string) $cat['name'] ); ?>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="description fw-si-embed-cat-filter-empty" id="fw-si-embed-cat-filter-empty" style="display:none;">
							<?php esc_html_e( 'No categories match that filter.', 'searchus' ); ?>
						</p>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<p>
					<label for="fw-si-embed-placeholder"><strong><?php esc_html_e( 'Placeholder', 'searchus' ); ?></strong></label><br />
					<input type="text" class="regular-text" id="fw-si-embed-placeholder" maxlength="120" placeholder="<?php echo esc_attr__( 'Search…', 'searchus' ); ?>" <?php disabled( ! $can_edit ); ?> />
				</p>
				<p>
					<label for="fw-si-embed-button"><strong><?php esc_html_e( 'Button Label', 'searchus' ); ?></strong></label><br />
					<input type="text" class="regular-text" id="fw-si-embed-button" maxlength="40" placeholder="<?php echo esc_attr__( 'Search', 'searchus' ); ?>" <?php disabled( ! $can_edit ); ?> />
				</p>
				<p>
					<label for="fw-si-embed-live"><strong><?php esc_html_e( 'Predictive Search in This Box', 'searchus' ); ?></strong></label><br />
					<select id="fw-si-embed-live" <?php disabled( ! $can_edit ); ?>>
						<option value="off" selected><?php esc_html_e( 'Off', 'searchus' ); ?></option>
						<option value="words"><?php esc_html_e( 'Word Suggestions Only', 'searchus' ); ?></option>
						<option value="full"><?php esc_html_e( 'Full (Suggestions and Result Previews)', 'searchus' ); ?></option>
					</select><br />
					<span class="description"><?php esc_html_e( 'Only applies when Predictive Search is turned on under Results → Predictive Search. Off keeps this box a plain search form that opens the results page. Word suggestions only never counts as a search. Full also previews top results, which counts as one search per typing session; avoid it on boxes that sit next to results that are already showing. The shortcode can override this with live="off", live="words" or live="full".', 'searchus' ); ?></span>
				</p>

				<p class="fw-si-embed-shortcode-preview">
					<strong><?php esc_html_e( 'Shortcode', 'searchus' ); ?></strong><br />
					<code id="fw-si-embed-shortcode-preview">[searchus_search scope="…"]</code>
					<button type="button" class="button button-small" id="fw-si-embed-copy-preview" <?php disabled( ! $can_edit ); ?>><?php esc_html_e( 'Copy', 'searchus' ); ?></button>
				</p>

				<p class="fw-si-embed-actions">
					<button type="button" class="button button-primary" id="fw-si-embed-save-btn" <?php disabled( ! $can_edit ); ?>><?php esc_html_e( 'Add to List', 'searchus' ); ?></button>
					<button type="button" class="button" id="fw-si-embed-reset-btn" <?php disabled( ! $can_edit ); ?>><?php esc_html_e( 'Clear Form', 'searchus' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Add embeds to the list, then click “Save Changes” (floating button) to persist them. Save Changes also picks up a filled form that was not yet added to the list.', 'searchus' ); ?></p>
			</div>
		</div>
	</div>
	<?php
	// Pass data for admin JS (also embed JSON in page for reliable boot if inline queue races).
	$js_data = [
		'embeds'      => $embeds,
		'canEdit'     => $can_edit,
		'mediaCrawl'  => $media_crawl,
		'mediaLabels' => $media_labels,
		'hasWoo'      => $woo_ok,
		'productCats' => $product_cats,
		'i18n'        => [
			'edit'          => __( 'Edit', 'searchus' ),
			'delete'        => __( 'Delete', 'searchus' ),
			'copy'          => __( 'Copy Shortcode', 'searchus' ),
			'copied'        => __( 'Copied', 'searchus' ),
			'createTitle'   => __( 'Create Embed', 'searchus' ),
			'editTitle'     => __( 'Edit Embed', 'searchus' ),
			'addBtn'        => __( 'Add to List', 'searchus' ),
			'updateBtn'     => __( 'Update Embed', 'searchus' ),
			'needName'      => __( 'Enter a name for this embed.', 'searchus' ),
			'needScope'     => __( 'Select All, or at least one content type.', 'searchus' ),
			'unlockFirst'   => __( 'Unlock settings to add or edit search embeds.', 'searchus' ),
			'added'         => __( 'Added to the list. Click “Save Changes” to persist permanently.', 'searchus' ),
			'updated'       => __( 'Updated in the list. Click “Save Changes” to persist permanently.', 'searchus' ),
			'confirmDelete' => __( 'Remove this search embed?', 'searchus' ),
			'empty'         => __( 'No embeds yet. Create one with the form.', 'searchus' ),
			'liveOff'       => __( 'Predictive Search Off', 'searchus' ),
			'liveWords'     => __( 'Predictive Search: Word Suggestions Only', 'searchus' ),
			'liveFull'      => __( 'Predictive Search: Full', 'searchus' ),
		],
	];
	$js_json = wp_json_encode( $js_data );
	if ( ! is_string( $js_json ) ) {
		$js_json = '{}';
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON payload for JS boot.
	echo '<script type="application/json" id="fw-si-search-embeds-boot">' . $js_json . '</script>';
	if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
		fw_si_wp_add_inline_script_if_enqueued(
			'fw-si-admin-js',
			'window.fwSiSearchEmbedsData = ' . $js_json . ';'
		);
	} else {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<script>window.fwSiSearchEmbedsData = ' . $js_json . ';</script>';
	}
}
