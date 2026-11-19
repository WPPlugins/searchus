<?php
/**
 * Result control (Pr.1): admin UI — Results → Reordering + Results → Injections.
 *
 * @package FunnelWon_Search_Engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are normalized with sanitize_* / esc_* / preg_replace immediately after wp_unslash in this module.

/**
 * Same edit gate as the main settings page (must match $can_edit / fw_si_settings_page_can_edit(), not fw_si_is_mutable()).
 */
function fw_si_result_control_admin_can_save(): bool {
	$enabled = function_exists( 'fw_si_result_control_admin_enabled' ) && fw_si_result_control_admin_enabled();
	if ( ! $enabled ) {
		return false;
	}
	if ( ! function_exists( 'fw_si_settings_page_can_edit' ) ) {
		return false;
	}
	return fw_si_settings_page_can_edit();
}

/**
 * @return array{enabled:bool,can_edit:bool}
 */
function fw_si_result_control_admin_context(): array {
	$enabled  = function_exists( 'fw_si_result_control_admin_enabled' ) && fw_si_result_control_admin_enabled();
	$can_edit = $enabled && fw_si_result_control_admin_can_save();
	return [
		'enabled'  => $enabled,
		'can_edit' => $can_edit,
	];
}

/**
 * Read YouTube embed UI flags from POST (paired hidden 0 + checkbox 1 per flag).
 *
 * @return array<string,string>
 */
function fw_si_result_control_youtube_embed_ui_from_post(): array {
	$pick = static function ( string $post_key ): string {
		if ( ! fw_si_settings_post_has( $post_key ) ) {
			return '0';
		}
		$v = fw_si_settings_post_string( $post_key, '0' );
		return $v === '1' ? '1' : '0';
	};
	return [
		'rel'            => $pick( 'fw_si_rc_ins_yt_rel' ),
		'modestbranding' => $pick( 'fw_si_rc_ins_yt_modest' ),
		'controls_hide'  => $pick( 'fw_si_rc_ins_yt_controls' ),
		'autoplay'       => $pick( 'fw_si_rc_ins_yt_autoplay' ),
		'muted'          => $pick( 'fw_si_rc_ins_yt_muted' ),
		'loop'           => $pick( 'fw_si_rc_ins_yt_loop' ),
		'start'          => trim( fw_si_settings_post_string( 'fw_si_rc_ins_yt_start', '' ) ),
	];
}

/**
 * Shared notices for Reordering / Injections panels.
 *
 * @param array{enabled:bool,can_edit:bool} $ctx From fw_si_result_control_admin_context().
 */
function fw_si_render_result_control_admin_notices( array $ctx ): void {
	$enabled  = ! empty( $ctx['enabled'] );
	$can_edit = ! empty( $ctx['can_edit'] );
	if ( ! $enabled ) {
		?>
		<p class="description"><?php esc_html_e( 'Reordering and injections run only when the SearchUS SERP template is selected (not with your theme’s search template). Under Layout, choose the SearchUS SERP template, then return here.', 'searchus' ); ?></p>
		<?php
		return;
	}
	if ( ! $can_edit ) {
		?>
		<p class="description"><?php esc_html_e( 'Unlock settings (and claim the edit session if multi-user mode is on) to edit these options.', 'searchus' ); ?></p>
		<?php
	}
}

/**
 * Max rows shown in Reordering preview (matches task: top 25 like SERP).
 */
function fw_si_reorder_admin_preview_max(): int {
	return 25;
}

/**
 * Normalize raw ids from JSON/csv into stored pin order format.
 *
 * @param array<int,mixed> $raw
 * @return list<int|string>
 */
function fw_si_result_control_normalize_order_ids( array $raw ): array {
	$order = [];
	foreach ( $raw as $p ) {
		if ( is_int( $p ) || ( is_string( $p ) && is_numeric( $p ) && (string) (int) $p === (string) $p ) ) {
			$order[] = (int) $p;
		} elseif ( is_string( $p ) && preg_match( '/^media:attachment:\d+$/', $p ) ) {
			$order[] = $p;
		} elseif ( is_string( $p ) && function_exists( 'fw_si_result_control_is_synthetic_result_id' ) && fw_si_result_control_is_synthetic_result_id( $p ) ) {
			$order[] = $p;
		}
	}
	return $order;
}

/**
 * Parse and sanitize reorder order_json from AJAX POST (list of post ids / media / injection keys).
 *
 * @param string $order_json JSON array string from admin UI.
 * @return list<int|string>
 */
function fw_si_result_control_parse_order_json( string $order_json ): array {
	$order_json = trim( $order_json );
	if ( $order_json === '' ) {
		return [];
	}
	if ( strlen( $order_json ) > 65536 ) {
		return [];
	}
	$decoded = json_decode( $order_json, true, 512 );
	if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
		return [];
	}
	return fw_si_result_control_normalize_order_ids( $decoded );
}

/**
 * Build preview rows for Reordering UI (organic search + injections; merge off for API; pin order matches live merge).
 *
 * @return array{ok:bool,message?:string,items?:list<array{id:int|string,title:string,url:string,organic_rank:int,is_injection?:bool}>}
 */
function fw_si_reorder_doc_id_key( $id ): string {
	if ( is_int( $id ) ) {
		return (string) $id;
	}
	if ( is_string( $id ) && preg_match( '/^\d+$/', $id ) ) {
		return (string) (int) $id;
	}
	return (string) $id;
}

function fw_si_reorder_admin_build_preview( string $query ): array {
	$query = trim( $query );
	if ( $query === '' ) {
		return [ 'ok' => false, 'message' => __( 'Enter a search query.', 'searchus' ) ];
	}
	if ( ! function_exists( 'fw_si_get_search_results' ) ) {
		return [ 'ok' => false, 'message' => __( 'Search is not available.', 'searchus' ) ];
	}
	$payload = fw_si_get_search_results(
		$query,
		[
			'apply_result_control' => false,
			'context'              => 'admin_reorder_preview',
		]
	);
	$all = isset( $payload['all'] ) && is_array( $payload['all'] ) ? array_values( $payload['all'] ) : [];
	$organic = [];
	foreach ( $all as $id ) {
		if ( function_exists( 'fw_si_result_control_is_synthetic_result_id' ) && fw_si_result_control_is_synthetic_result_id( $id ) ) {
			continue;
		}
		$organic[] = $id;
	}
	$organic = array_slice( $organic, 0, 100 );
	$natural_rank = [];
	foreach ( $organic as $idx => $rid ) {
		$natural_rank[ fw_si_reorder_doc_id_key( $rid ) ] = $idx + 1;
	}
	$rule = function_exists( 'fw_si_result_control_find_matching_pin_rule' ) ? fw_si_result_control_find_matching_pin_rule( $query ) : null;
	$max  = fw_si_reorder_admin_preview_max();

	$inject_items = [];
	if ( function_exists( 'fw_si_result_control_matching_inserts_sorted' )
		&& function_exists( 'fw_si_result_control_synthetic_row_data' ) ) {
		$insert_rows = fw_si_result_control_matching_inserts_sorted( $query );
		foreach ( $insert_rows as $ins_row ) {
			if ( ! is_array( $ins_row ) ) {
				continue;
			}
			$built = fw_si_result_control_synthetic_row_data( $ins_row, $payload );
			if ( $built === null ) {
				continue;
			}
			$slot = isset( $ins_row['slot'] ) ? max( 1, min( 5, (int) $ins_row['slot'] ) ) : 1;
			$inject_items[] = [
				'id'             => $built['synthetic_key'],
				'title'          => $built['title'],
				'url'            => $built['url'],
				'organic_rank'   => -1000 + $slot,
				'is_injection'   => true,
			];
		}
	}

	$n_inj       = count( $inject_items );
	$organic_cap = max( 0, $max - $n_inj );
	$synthetic_keys = [];
	$inject_by_id   = [];
	foreach ( $inject_items as $inj_one ) {
		$synthetic_keys[] = $inj_one['id'];
		$inject_by_id[ (string) $inj_one['id'] ] = $inj_one;
	}

	$rule_order   = ( $rule && ! empty( $rule['order'] ) && function_exists( 'fw_si_result_control_reorder_ids' ) ) ? array_values( $rule['order'] ) : [];
	$rule_has_syn = false;
	foreach ( $rule_order as $rw ) {
		if ( function_exists( 'fw_si_result_control_is_synthetic_result_id' ) && fw_si_result_control_is_synthetic_result_id( $rw ) ) {
			$rule_has_syn = true;
			break;
		}
	}

	if ( ! empty( $rule_order ) && $rule_has_syn ) {
		$combined  = array_merge( $synthetic_keys, $organic );
		$final_ids = fw_si_result_control_reorder_ids( $combined, $rule_order );
		$final_ids = array_slice( $final_ids, 0, $max );
	} elseif ( ! empty( $rule_order ) ) {
		$organic_ordered = fw_si_result_control_reorder_ids( $organic, $rule_order );
		$final_ids       = array_merge( $synthetic_keys, array_slice( $organic_ordered, 0, $organic_cap ) );
	} else {
		$final_ids = array_merge( $synthetic_keys, array_slice( $organic, 0, $organic_cap ) );
	}

	$titles = isset( $payload['titles'] ) && is_array( $payload['titles'] ) ? $payload['titles'] : [];
	$urls   = isset( $payload['urls'] ) && is_array( $payload['urls'] ) ? $payload['urls'] : [];
	$items  = [];
	foreach ( $final_ids as $fi => $id ) {
		$ids = (string) $id;
		if ( isset( $inject_by_id[ $ids ] ) ) {
			$items[] = $inject_by_id[ $ids ];
			continue;
		}
		$t = function_exists( 'fw_si_result_control_map_get' ) ? fw_si_result_control_map_get( $titles, $id ) : null;
		$u = function_exists( 'fw_si_result_control_map_get' ) ? fw_si_result_control_map_get( $urls, $id ) : null;
		$k  = fw_si_reorder_doc_id_key( $id );
		$or = isset( $natural_rank[ $k ] ) ? (int) $natural_rank[ $k ] : ( $fi + 1 );
		$items[] = [
			'id'           => is_int( $id ) ? $id : (string) $id,
			'title'        => is_string( $t ) ? $t : '',
			'url'          => is_string( $u ) ? $u : '',
			'organic_rank' => $or > 0 ? $or : 1,
		];
	}
	return [ 'ok' => true, 'items' => $items ];
}

/**
 * Results → Reordering (organic order rules for “All”).
 */
function fw_si_render_serp_reordering_panel(): void {
	$ctx         = fw_si_result_control_admin_context();
	$enabled     = ! empty( $ctx['enabled'] );
	$can_edit    = $ctx['can_edit'];
	$pins        = function_exists( 'fw_si_result_control_get_pins_raw' ) ? fw_si_result_control_get_pins_raw() : [ 'rules' => [] ];
	$rules       = isset( $pins['rules'] ) && is_array( $pins['rules'] ) ? $pins['rules'] : [];
	$max_rules   = defined( 'FW_SI_RESULT_CONTROL_MAX_RULES' ) ? (int) FW_SI_RESULT_CONTROL_MAX_RULES : 25;
	$preview_max = fw_si_reorder_admin_preview_max();
	?>
	<div class="fw-si-result-control fw-si-result-control--reordering" data-can-edit="<?php echo $can_edit ? '1' : '0'; ?>">
		<h3><?php esc_html_e( 'Reordering', 'searchus' ); ?></h3>
		<?php if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) : ?>
			<div class="notice notice-warning inline" style="margin:12px 0;">
				<p><?php esc_html_e( 'Reordering and injections run only when the SearchUs SERP template is selected (not with your theme\'s search template). Under Layout, choose the SearchUs SERP template, then return here.', 'searchus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php fw_si_render_result_control_admin_notices( $ctx ); ?>
		<div id="fw-si-rc-reorder-root" class="fw-si-rc-reorder-root" data-can-save="<?php echo $enabled ? '1' : '0'; ?>">
			<p class="description"><?php printf(
				/* translators: %d: max results (e.g. 25) */
				esc_html__( 'Enter a query like visitors would on your live SERP. We load up to %d rows: matching injections and organic results use the same merge as the live SERP. Use the dropdown on each row to set position (Result 1 = top). Saving stores the full order, including injection keys (fw_si_inject:…) when you move promoted rows—re-save a rule after this update if the “Order (IDs)” column was missing injections. Use the fixed Save button on the right. A rule applies when the visitor’s search contains every word of its query (other words may be added; synonyms count), so a rule for “search ads” applies to “google search ads” but not to “search”. When several rules apply, the one matching the most words wins.', 'searchus' ),
				(int) $preview_max
			); ?></p>
			<div class="fw-si-rc-preview-search-bar">
				<label for="fw-si-rc-preview-query" class="screen-reader-text"><?php esc_html_e( 'Search query', 'searchus' ); ?></label>
				<input type="search" id="fw-si-rc-preview-query" class="regular-text" style="max-width:28em;" placeholder="<?php esc_attr_e( 'Search…', 'searchus' ); ?>" <?php echo $can_edit ? '' : 'disabled '; ?>/>
				<button type="button" class="button button-primary" id="fw-si-rc-preview-load" <?php echo $can_edit ? '' : 'disabled '; ?>><?php esc_html_e( 'Show Results', 'searchus' ); ?></button>
				<span class="fw-si-rc-status" id="fw-si-rc-preview-status" aria-live="polite"></span>
			</div>
			<p id="fw-si-rc-preview-loading" class="description" style="display:none;"><?php esc_html_e( 'Loading results…', 'searchus' ); ?></p>
			<div id="fw-si-rc-preview-list" class="fw-si-rc-preview-list" role="region" aria-label="<?php esc_attr_e( 'Preview results', 'searchus' ); ?>"></div>
			<?php if ( $enabled ) : ?>
			<p class="description" style="margin-top:0.75em;"><span class="fw-si-rc-status" id="fw-si-rc-rules-status" aria-live="polite"></span></p>
			<?php endif; ?>
		</div>

		<h4 style="margin-top:2em;"><?php esc_html_e( 'Saved Rules', 'searchus' ); ?></h4>
		<p class="description"><?php
		printf(
			/* translators: %d: Maximum number of saved query rules allowed. */
			esc_html__( 'Up to %d saved query rules. Remove a rule to fall back to organic order for that query.', 'searchus' ),
			(int) $max_rules
		);
		?></p>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Query Phrase', 'searchus' ); ?></th><th><?php esc_html_e( 'Order (IDs)', 'searchus' ); ?></th><?php if ( $enabled ) : ?><th><?php esc_html_e( 'Action', 'searchus' ); ?></th><?php endif; ?></tr></thead>
			<tbody id="fw-si-rc-rules-tbody">
			<?php foreach ( $rules as $rk => $rule ) : ?>
				<?php
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$qs    = isset( $rule['query_saved'] ) ? (string) $rule['query_saved'] : '';
				$order = isset( $rule['order'] ) && is_array( $rule['order'] ) ? implode( ', ', array_map( 'strval', $rule['order'] ) ) : '';
				if ( $qs === '' ) {
					continue;
				}
				?>
				<tr data-rule-key="<?php echo esc_attr( (string) $rk ); ?>">
					<td><?php echo esc_html( $qs ); ?></td>
					<td><code><?php echo esc_html( $order ); ?></code></td>
					<?php if ( $enabled ) : ?>
					<td>
						<button type="button" class="button fw-si-rc-view-edit-rule" data-saved-query="<?php echo esc_attr( $qs ); ?>"<?php echo $can_edit ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'View/Edit', 'searchus' ); ?></button>
						<button type="button" class="button fw-si-rc-delete-rule" data-rule-key="<?php echo esc_attr( (string) $rk ); ?>"<?php echo $can_edit ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Remove', 'searchus' ); ?></button>
					</td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}

/**
 * Results → Injections (synthetic promoted rows).
 */
function fw_si_render_serp_injections_panel(): void {
	$ctx       = fw_si_result_control_admin_context();
	$enabled   = ! empty( $ctx['enabled'] );
	$can_edit  = $ctx['can_edit'];
	$inserts   = function_exists( 'fw_si_result_control_get_inserts_raw' ) ? fw_si_result_control_get_inserts_raw() : [];
	?>
	<div class="fw-si-result-control fw-si-result-control--injections" data-can-edit="<?php echo $can_edit ? '1' : '0'; ?>">
		<h3><?php esc_html_e( 'Injections', 'searchus' ); ?></h3>
		<?php if ( function_exists( 'fw_si_use_funnelwon_serp_template' ) && ! fw_si_use_funnelwon_serp_template() ) : ?>
			<div class="notice notice-warning inline" style="margin:12px 0;">
				<p><?php esc_html_e( 'Reordering and injections run only when the SearchUs SERP template is selected (not with your theme\'s search template). Under Layout, choose the SearchUs SERP template, then return here.', 'searchus' ); ?></p>
			</div>
		<?php endif; ?>
		<?php fw_si_render_result_control_admin_notices( $ctx ); ?>
			<?php
			$ins_excerpt_min = defined( 'FW_SI_INJECTION_EXCERPT_MIN_CHARS' ) ? (int) FW_SI_INJECTION_EXCERPT_MIN_CHARS : 120;
			$ins_types       = function_exists( 'fw_si_injection_allowed_content_types' ) ? fw_si_injection_allowed_content_types() : [ 'post', 'page', 'product', 'image', 'document', 'pdf', 'video', 'audio' ];
			$ins_type_labels = [
				'post'        => __( 'Posts', 'searchus' ),
				'page'        => __( 'Pages', 'searchus' ),
				'product'     => __( 'Products', 'searchus' ),
				'image'       => __( 'Image Files', 'searchus' ),
				'document'    => __( 'Document Files', 'searchus' ),
				'pdf'         => __( 'PDF Files', 'searchus' ),
				'video'       => __( 'Video Files', 'searchus' ),
				'audio'       => __( 'Audio Files', 'searchus' ),
			];
			?>
			<p class="description"><?php esc_html_e( 'Matching queries (comma = OR) prepend a promoted row at result # 1–5. Each query matches when the visitor’s search contains all of its words (synonyms count). Result # and Results → Reordering stay aligned when you save either tab (per-query rules that include this injection are updated). Duplicate URLs already in organic results are skipped. IDs are assigned as INJ-1, INJ-2, …; the same ID is reused if you remove an injection and add the same URL again (analytics continuity).', 'searchus' ); ?></p>
			<?php if ( $enabled && defined( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS' ) ) : ?>
			<h4><?php esc_html_e( 'Add or Edit Injection', 'searchus' ); ?></h4>
			<p class="description"><?php esc_html_e( 'Choose a content type first; the form matches how that type appears on the live SERP. Use Save Changes (floating bar) to save. After a successful save, this form resets so you can add another.', 'searchus' ); ?></p>
			<input type="hidden" name="<?php echo esc_attr( FW_SI_OPTION_RESULT_CONTROL_INSERTS ); ?>" value="1" />
			<input type="hidden" name="fw_si_rc_ins_delete_ids" id="fw-si-rc-ins-delete-ids" value="" />
			<input type="hidden" name="fw_si_rc_ins_injection_id" id="fw-si-rc-ins-id" value="" />
			<input type="hidden" name="fw_si_rc_ins_slot_dirty" id="fw-si-rc-ins-slot-dirty" value="0" />
			<table class="form-table" role="presentation">
				<tbody id="fw-si-rc-ins-type-only">
				<tr>
					<th><label for="fw-si-rc-ins-type"><?php esc_html_e( 'Content Type', 'searchus' ); ?></label></th>
					<td>
						<select id="fw-si-rc-ins-type" name="fw_si_rc_ins_content_type"<?php disabled( ! $can_edit ); ?>>
							<option value=""><?php esc_html_e( 'Please Make a Selection', 'searchus' ); ?></option>
							<?php foreach ( $ins_types as $t ) : ?>
								<option value="<?php echo esc_attr( $t ); ?>"><?php echo esc_html( isset( $ins_type_labels[ $t ] ) ? $ins_type_labels[ $t ] : $t ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Used for SERP layout and styling (same families as organic results). When editing an existing injection, content type is locked (same as the URL or embed field) so the SERP layout matches the saved media.', 'searchus' ); ?></p>
					</td>
				</tr>
				</tbody>
				<tbody id="fw-si-rc-ins-detail" style="display:none;">
				<tr id="fw-si-rc-ins-id-row" style="display:none;">
					<th><?php esc_html_e( 'Injection ID', 'searchus' ); ?></th>
					<td><input type="text" class="regular-text" id="fw-si-rc-ins-id-display" readonly="readonly"<?php disabled( ! $can_edit ); ?> /></td>
				</tr>
				<tr><th><label for="fw-si-rc-ins-queries"><?php esc_html_e( 'Queries (comma = OR)', 'searchus' ); ?></label></th><td><input type="text" class="large-text" id="fw-si-rc-ins-queries" name="fw_si_rc_ins_queries"<?php disabled( ! $can_edit ); ?> /></td></tr>
				<tr>
					<th><label for="fw-si-rc-ins-slot"><?php esc_html_e( 'Result # (1-5)', 'searchus' ); ?></label></th>
					<td>
						<select id="fw-si-rc-ins-slot" name="fw_si_rc_ins_slot" class="regular-text"<?php disabled( ! $can_edit ); ?>>
							<?php for ( $s_opt = 1; $s_opt <= 5; $s_opt++ ) : ?>
								<option value="<?php echo esc_attr( (string) $s_opt ); ?>" <?php selected( $s_opt, 1 ); ?>><?php echo esc_html( sprintf( /* translators: %d: promoted result position, 1-5. */ __( 'Injected %d', 'searchus' ), $s_opt ) ); ?></option>
							<?php endfor; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label id="fw-si-rc-ins-url-label" for="fw-si-rc-ins-url" data-fw-si-default-label="<?php echo esc_attr__( 'URL', 'searchus' ); ?>" data-fw-si-embed-label="<?php echo esc_attr__( 'Embed URL or code', 'searchus' ); ?>"><?php esc_html_e( 'URL', 'searchus' ); ?></label>
					</th>
					<td>
						<input type="url" class="large-text" id="fw-si-rc-ins-url" name="fw_si_rc_ins_url"<?php disabled( ! $can_edit ); ?> />
						<textarea id="fw-si-rc-ins-url-embed" class="large-text code" rows="8" style="display:none;width:100%;max-width:100%;box-sizing:border-box;" spellcheck="false" placeholder="<?php echo esc_attr__( 'https://www.youtube.com/embed/… or paste the full &lt;iframe&gt;…&lt;/iframe&gt; block from the host’s share dialog', 'searchus' ); ?>"<?php disabled( ! $can_edit ); ?>></textarea>
						<p class="description" id="fw-si-rc-ins-url-note" data-fw-si-default-note="<?php echo esc_attr( __( 'Primary link (title and green URL line). For products this is the product page. External URLs are allowed. After the first save, this URL cannot be changed.', 'searchus' ) ); ?>"><?php esc_html_e( 'Primary link (title and green URL line). For products this is the product page. External URLs are allowed. After the first save, this URL cannot be changed.', 'searchus' ); ?></p>
					</td>
				</tr>
				<tr id="fw-si-rc-ins-youtube-opts" class="fw-si-rc-ins-video-embed-only" style="display:none;">
					<th scope="row"><?php esc_html_e( 'YouTube Options', 'searchus' ); ?></th>
					<td>
						<p class="description"><?php esc_html_e( 'Only applies when the saved embed URL is YouTube (youtube.com/embed/…). Options below merge into the query string (no duplicate keys): checked = add/force that parameter; unchecked = remove it from the URL. If you already put the same parameter in the embed field, these controls overwrite it when checked.', 'searchus' ); ?></p>
						<ul class="ul-disc" style="margin-left:1.25em;max-width:52em;">
							<li><code>rel=0</code> — <?php esc_html_e( 'Limit related videos shown at the end (YouTube may still show channel content).', 'searchus' ); ?></li>
							<li><code>modestbranding=1</code> — <?php esc_html_e( 'Less prominent YouTube player chrome (official embed parameter).', 'searchus' ); ?></li>
							<li><code>controls=0</code> — <?php esc_html_e( 'Hide the default player controls (use sparingly; hurts accessibility).', 'searchus' ); ?></li>
							<li><code>autoplay=1</code> — <?php esc_html_e( 'Start playback automatically (browsers often require the video to be muted — use Muted below).', 'searchus' ); ?></li>
							<li><code>muted=1</code> — <?php esc_html_e( 'Start muted; improves chances autoplay works.', 'searchus' ); ?></li>
							<li><code>loop=1</code> — <?php esc_html_e( 'Replay when finished (we add playlist=id for single-video loops).', 'searchus' ); ?></li>
							<li><code>start</code> — <?php esc_html_e( 'Start time in seconds (only applied when the field below has a number).', 'searchus' ); ?></li>
						</ul>
						<fieldset class="fw-si-rc-ins-yt-fieldset">
							<legend class="screen-reader-text"><?php esc_html_e( 'YouTube Embed Parameters', 'searchus' ); ?></legend>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_rel" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-rel" name="fw_si_rc_ins_yt_rel" value="1"<?php disabled( ! $can_edit ); ?> /> <code>rel=0</code></label>
							</p>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_modest" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-modest" name="fw_si_rc_ins_yt_modest" value="1"<?php disabled( ! $can_edit ); ?> /> <code>modestbranding=1</code></label>
							</p>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_controls" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-controls" name="fw_si_rc_ins_yt_controls" value="1"<?php disabled( ! $can_edit ); ?> /> <code>controls=0</code> <?php esc_html_e( '(hide controls)', 'searchus' ); ?></label>
							</p>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_autoplay" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-autoplay" name="fw_si_rc_ins_yt_autoplay" value="1"<?php disabled( ! $can_edit ); ?> /> <code>autoplay=1</code></label>
							</p>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_muted" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-muted" name="fw_si_rc_ins_yt_muted" value="1" /> <code>muted=1</code></label>
							</p>
							<p>
								<input type="hidden" name="fw_si_rc_ins_yt_loop" value="0" />
								<label><input type="checkbox" id="fw-si-rc-ins-yt-loop" name="fw_si_rc_ins_yt_loop" value="1"<?php disabled( ! $can_edit ); ?> /> <code>loop=1</code></label>
							</p>
							<p>
								<label for="fw-si-rc-ins-yt-start"><?php esc_html_e( 'Start at (seconds)', 'searchus' ); ?></label>
								<input type="number" name="fw_si_rc_ins_yt_start" id="fw-si-rc-ins-yt-start" class="small-text" min="0" max="86400" step="1" placeholder="<?php esc_attr_e( 'Optional', 'searchus' ); ?>"<?php disabled( ! $can_edit ); ?> />
							</p>
						</fieldset>
					</td>
				</tr>
				<tr class="fw-si-rc-ins-product-only" style="display:none;"><th><label for="fw-si-rc-ins-product-price"><?php esc_html_e( 'Price', 'searchus' ); ?></label></th><td><input type="text" class="regular-text" id="fw-si-rc-ins-product-price" name="fw_si_rc_ins_product_price" placeholder="<?php echo esc_attr__( 'e.g. $25.00', 'searchus' ); ?>"<?php disabled( ! $can_edit ); ?> /><p class="description"><?php esc_html_e( 'Shown on the SERP product card (plain text).', 'searchus' ); ?></p></td></tr>
				<tr class="fw-si-rc-ins-product-only" style="display:none;"><th><label for="fw-si-rc-ins-buy-now-url"><?php esc_html_e( 'Buy Now URL', 'searchus' ); ?></label></th><td><input type="url" class="large-text" id="fw-si-rc-ins-buy-now-url" name="fw_si_rc_ins_buy_now_url"<?php disabled( ! $can_edit ); ?> /><p class="description"><?php esc_html_e( 'Separate from the product URL above — used for the blue Buy Now button. Leave empty to hide the button; the product title still links to the product page.', 'searchus' ); ?></p></td></tr>
				<tr class="fw-si-rc-ins-product-only" style="display:none;"><th><label for="fw-si-rc-ins-product-image-url"><?php esc_html_e( 'Product Image URL', 'searchus' ); ?></label></th><td><input type="url" class="large-text" id="fw-si-rc-ins-product-image-url" name="fw_si_rc_ins_product_image_url"<?php disabled( ! $can_edit ); ?> /><p class="description"><?php esc_html_e( 'Optional. Use a direct image file URL (.jpg, .png, .webp, etc.) — a normal page URL will not show a thumbnail.', 'searchus' ); ?></p></td></tr>
				<tr><th><label for="fw-si-rc-ins-title"><?php esc_html_e( 'Title', 'searchus' ); ?></label></th><td><input type="text" class="large-text" id="fw-si-rc-ins-title" name="fw_si_rc_ins_title"<?php disabled( ! $can_edit ); ?> /></td></tr>
				<tr id="fw-si-rc-ins-excerpt-row">
					<th><label for="fw-si-rc-ins-excerpt"><?php esc_html_e( 'Description / Excerpt', 'searchus' ); ?></label></th>
					<td>
						<textarea class="large-text" id="fw-si-rc-ins-excerpt" name="fw_si_rc_ins_excerpt" rows="4"<?php disabled( ! $can_edit ); ?>></textarea>
						<p class="description" id="fw-si-rc-ins-excerpt-help"><?php
						echo esc_html(
							sprintf(
								/* translators: %d: Minimum excerpt length in characters (UTF-8). */
								__( 'Required for this type: at least %d characters (UTF-8). For products this is the short description under the price.', 'searchus' ),
								$ins_excerpt_min
							)
						);
						?></p>
					</td>
				</tr>
				</tbody>
			</table>
			<p id="fw-si-rc-clear-form-wrap" style="display:none;">
				<button type="button" class="button" id="fw-si-rc-reset-insert-form"<?php disabled( ! $can_edit ); ?>><?php esc_html_e( 'Clear Form', 'searchus' ); ?></button>
			</p>
			<?php endif; ?>
			<h4 style="margin-top:1.75em;"><?php esc_html_e( 'Saved Injections', 'searchus' ); ?></h4>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'searchus' ); ?></th>
						<th><?php esc_html_e( 'Type', 'searchus' ); ?></th>
						<th><?php esc_html_e( 'Title', 'searchus' ); ?></th>
						<th><?php esc_html_e( 'URL', 'searchus' ); ?></th>
						<th><?php esc_html_e( 'Queries', 'searchus' ); ?></th>
						<th><?php esc_html_e( 'Result #', 'searchus' ); ?></th>
						<?php if ( $enabled ) : ?><th></th><?php endif; ?>
					</tr>
				</thead>
				<tbody id="fw-si-rc-inserts-tbody">
				<?php foreach ( $inserts as $idx => $row ) : ?>
					<?php
					if ( ! is_array( $row ) ) {
						continue;
					}
					$iid = isset( $row['injection_id'] ) ? (string) $row['injection_id'] : '';
					if ( $iid === '' ) {
						continue;
					}
					$ctype = isset( $row['content_type'] ) ? sanitize_key( (string) $row['content_type'] ) : 'post';
					$yt_opts = [];
					if ( $ctype === 'video_embed' && function_exists( 'fw_si_injection_parse_youtube_embed_options_from_url' ) ) {
						$yt_opts = fw_si_injection_parse_youtube_embed_options_from_url( (string) ( $row['url'] ?? '' ) );
					}
					$ins_row_for_edit = wp_json_encode(
						[
							'injection_id'          => $iid,
							'queries'               => (string) ( $row['queries'] ?? '' ),
							'slot'                  => (int) ( $row['slot'] ?? 1 ),
							'url'                   => (string) ( $row['url'] ?? '' ),
							'title'                 => (string) ( $row['title'] ?? '' ),
							'excerpt'               => (string) ( $row['excerpt'] ?? '' ),
							'content_type'          => $ctype,
							'product_price'         => (string) ( $row['product_price'] ?? '' ),
							'product_buy_now_url'   => (string) ( $row['product_buy_now_url'] ?? '' ),
							'product_image_url'     => (string) ( $row['product_image_url'] ?? '' ),
							'yt_embed_options'      => $yt_opts,
						],
						JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
					);
					?>
					<tr data-injection-id="<?php echo esc_attr( $iid ); ?>">
						<td><code><?php echo esc_html( $iid ); ?></code></td>
						<td><code><?php echo esc_html( isset( $ins_type_labels[ $ctype ] ) ? $ins_type_labels[ $ctype ] : $ctype ); ?></code></td>
						<td><?php echo esc_html( wp_trim_words( (string) ( $row['title'] ?? '' ), 8, '…' ) ); ?></td>
						<td style="word-break:break-all;max-width:200px;"><?php echo esc_html( wp_trim_words( (string) ( $row['url'] ?? '' ), 10, '…' ) ); ?></td>
						<td><?php echo esc_html( wp_trim_words( (string) ( $row['queries'] ?? '' ), 8, '…' ) ); ?></td>
						<td><?php echo esc_html( (string) (int) ( $row['slot'] ?? 1 ) ); ?></td>
						<?php if ( $enabled ) : ?>
						<td>
							<button type="button" class="button fw-si-rc-edit-insert" data-row="<?php echo esc_attr( $ins_row_for_edit ); ?>"<?php echo $can_edit ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Edit', 'searchus' ); ?></button>
							<button type="button" class="button fw-si-rc-delete-insert" data-injection-id="<?php echo esc_attr( $iid ); ?>"<?php echo $can_edit ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Remove', 'searchus' ); ?></button>
						</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
	</div>
	<?php
}

/**
 * Build sanitized pins option from current option + one new/updated rule, or minus deleted key.
 *
 * @param string     $mode     'add'|'delete'.
 * @param string     $key      Normalized rule key for delete.
 * @param string     $query    Query phrase(s) for add.
 * @param string     $order_csv Comma-separated ids for add (if $order_from_json empty).
 * @param list<int|string> $order_from_json Optional ordered ids from visual UI.
 * @return array{ok:bool,message:string,data?:array}
 */
function fw_si_result_control_mutate_pins( string $mode, string $key, string $query, string $order_csv, array $order_from_json = [] ): array {
	$raw  = function_exists( 'fw_si_result_control_get_pins_raw' ) ? fw_si_result_control_get_pins_raw() : [ 'rules' => [] ];
	$rules = isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : [];
	$max   = defined( 'FW_SI_RESULT_CONTROL_MAX_RULES' ) ? (int) FW_SI_RESULT_CONTROL_MAX_RULES : 25;

	if ( $mode === 'delete' ) {
		$key = trim( $key );
		if ( $key !== '' ) {
			if ( isset( $rules[ $key ] ) ) {
				unset( $rules[ $key ] );
			} else {
				$nk = function_exists( 'fw_si_result_control_normalize_query_key' ) ? fw_si_result_control_normalize_query_key( $key ) : strtolower( $key );
				if ( $nk !== '' && isset( $rules[ $nk ] ) ) {
					unset( $rules[ $nk ] );
				}
			}
		}
		return [ 'ok' => true, 'message' => '', 'data' => [ 'rules' => $rules ] ];
	}

	$query = trim( $query );
	if ( $query === '' ) {
		return [ 'ok' => false, 'message' => __( 'Query is required.', 'searchus' ) ];
	}
	$nkey = function_exists( 'fw_si_result_control_normalize_query_key' ) ? fw_si_result_control_normalize_query_key( $query ) : strtolower( preg_replace( '/\s+/', ' ', $query ) );
	if ( $nkey === '' ) {
		return [ 'ok' => false, 'message' => __( 'Invalid query.', 'searchus' ) ];
	}
	if ( ! empty( $order_from_json ) ) {
		$order = fw_si_result_control_normalize_order_ids( $order_from_json );
	} else {
		$parts = array_map( 'trim', explode( ',', $order_csv ) );
		$order = [];
		foreach ( $parts as $p ) {
			if ( $p === '' ) {
				continue;
			}
			if ( preg_match( '/^media:attachment:\d+$/', $p ) ) {
				$order[] = $p;
			} elseif ( defined( 'FW_SI_RESULT_CONTROL_INSERT_PREFIX' ) && str_starts_with( $p, FW_SI_RESULT_CONTROL_INSERT_PREFIX ) ) {
				$order[] = $p;
			} elseif ( is_numeric( $p ) ) {
				$order[] = (int) $p;
			}
		}
	}
	if ( empty( $order ) ) {
		return [ 'ok' => false, 'message' => __( 'No valid result order to save. Load results and set positions first.', 'searchus' ) ];
	}
	$rules[ $nkey ] = [
		'query_saved' => sanitize_text_field( $query ),
		'order'       => $order,
	];
	if ( count( $rules ) > $max ) {
		$rules = array_slice( $rules, count( $rules ) - $max, null, true );
	}
	return [ 'ok' => true, 'message' => '', 'data' => [ 'rules' => $rules ] ];
}

/**
 * When a pin rule is saved, align each injection’s stored Slot (Injections tab) with its 1-based
 * position in the saved order for that query, so Reordering and Injections stay consistent.
 *
 * @param list<int|string> $order Normalized pin order (may include fw_si_inject:… keys).
 */
function fw_si_result_control_sync_insert_slots_from_pin_order( array $order ): void {
	if ( ! defined( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS' ) || ! defined( 'FW_SI_RESULT_CONTROL_INSERT_PREFIX' ) ) {
		return;
	}
	if ( empty( $order ) || ! function_exists( 'fw_si_result_control_is_synthetic_result_id' ) ) {
		return;
	}
	$positions = [];
	$idx       = 0;
	foreach ( $order as $entry ) {
		++$idx;
		if ( ! is_string( $entry ) || ! fw_si_result_control_is_synthetic_result_id( $entry ) ) {
			continue;
		}
		$iid = substr( $entry, strlen( FW_SI_RESULT_CONTROL_INSERT_PREFIX ) );
		$iid = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $iid );
		if ( $iid === '' ) {
			continue;
		}
		$positions[ $iid ] = $idx;
	}
	if ( empty( $positions ) ) {
		return;
	}
	$rows_pack = fw_si_get_result_control_inserts_option_normalized();
	$rows      = $rows_pack['rows'];
	$changed   = false;
	foreach ( $rows as $ridx => $r ) {
		if ( ! is_array( $r ) ) {
			continue;
		}
		$rid = isset( $r['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $r['injection_id'] ) : '';
		if ( $rid === '' || ! isset( $positions[ $rid ] ) ) {
			continue;
		}
		$new_slot = (int) $positions[ $rid ];
		if ( $new_slot < 1 ) {
			$new_slot = 1;
		}
		if ( $new_slot > 5 ) {
			$new_slot = 5;
		}
		$old_slot = isset( $r['slot'] ) ? (int) $r['slot'] : 1;
		if ( $old_slot !== $new_slot ) {
			$rows[ $ridx ]['slot'] = $new_slot;
			$changed               = true;
		}
	}
	if ( $changed ) {
		update_option( FW_SI_OPTION_RESULT_CONTROL_INSERTS, [ 'rows' => array_values( $rows ) ], false );
	}
}

/**
 * @param list<array<string,mixed>>|null $rows_base When non-null, use this row list instead of reading the option (avoids update_option → sanitize_option recursion when saving via register_setting).
 * @return array{ok:bool,message:string,data?:array}
 */
function fw_si_result_control_mutate_inserts( string $mode, string $injection_id, array $row = [], ?array $rows_base = null ): array {
	$existing_row = null;
	if ( is_array( $rows_base ) ) {
		$rows = $rows_base;
	} else {
		$rows = function_exists( 'fw_si_result_control_get_inserts_raw' ) ? fw_si_result_control_get_inserts_raw() : [];
	}
	$max  = defined( 'FW_SI_RESULT_CONTROL_MAX_INSERTS' ) ? (int) FW_SI_RESULT_CONTROL_MAX_INSERTS : 25;
	$min_ex = defined( 'FW_SI_INJECTION_EXCERPT_MIN_CHARS' ) ? (int) FW_SI_INJECTION_EXCERPT_MIN_CHARS : 120;

	if ( $mode === 'delete' ) {
		$iid = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $injection_id );
		$out = [];
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$rid = isset( $r['injection_id'] ) ? (string) $r['injection_id'] : '';
			$rid = preg_replace( '/[^a-zA-Z0-9_\-]/', '', $rid );
			if ( $rid === $iid ) {
				continue;
			}
			$out[] = $r;
		}
		return [ 'ok' => true, 'message' => '', 'data' => [ 'rows' => $out ] ];
	}

	$queries = isset( $row['queries'] ) ? sanitize_text_field( (string) $row['queries'] ) : '';
	if ( $queries === '' ) {
		return [ 'ok' => false, 'message' => __( 'Queries are required.', 'searchus' ) ];
	}
	$slot = isset( $row['slot'] ) ? (int) $row['slot'] : 1;
	if ( $slot < 1 ) {
		$slot = 1;
	}
	if ( $slot > 5 ) {
		$slot = 5;
	}
	$excerpt_save = isset( $row['excerpt'] ) ? sanitize_textarea_field( trim( (string) $row['excerpt'] ) ) : '';
	$allowed_ct   = function_exists( 'fw_si_injection_allowed_content_types' ) ? fw_si_injection_allowed_content_types() : [ 'post', 'page', 'product', 'image' ];
	$raw_ct       = isset( $row['content_type'] ) ? trim( (string) $row['content_type'] ) : '';
	if ( $raw_ct === '' || ! in_array( $raw_ct, $allowed_ct, true ) ) {
		return [ 'ok' => false, 'message' => __( 'Please select a content type.', 'searchus' ) ];
	}
	$ctype = $raw_ct;

	$no_excerpt_ctypes = [ 'image', 'pdf', 'video', 'video_embed', 'audio', 'document' ];
	if ( in_array( $ctype, $no_excerpt_ctypes, true ) ) {
		$excerpt_save = '';
	} else {
		if ( function_exists( 'fw_si_injection_excerpt_char_length' ) ) {
			$ex_len = fw_si_injection_excerpt_char_length( $excerpt_save );
		} else {
			$ex_len = strlen( trim( $excerpt_save ) );
		}
		if ( $ex_len < $min_ex ) {
			return [
				'ok'      => false,
				'message' => sprintf(
					/* translators: 1: minimum characters, 2: current count */
					__( 'Excerpt must be at least %1$d characters (%2$d entered).', 'searchus' ),
					$min_ex,
					$ex_len
				),
			];
		}
	}

	$prod_price = isset( $row['product_price'] ) ? sanitize_text_field( (string) $row['product_price'] ) : '';
	$prod_buy   = isset( $row['product_buy_now_url'] ) ? esc_url_raw( trim( (string) $row['product_buy_now_url'] ) ) : '';
	$prod_img   = isset( $row['product_image_url'] ) ? esc_url_raw( trim( (string) $row['product_image_url'] ) ) : '';
	if ( $ctype !== 'product' ) {
		$prod_price = '';
		$prod_buy   = '';
		$prod_img   = '';
	}

	$url_raw = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
	if ( $ctype === 'video_embed' && function_exists( 'fw_si_injection_normalize_video_embed_url' ) ) {
		$url_in = fw_si_injection_normalize_video_embed_url( $url_raw );
	} else {
		$url_in = esc_url_raw( $url_raw );
	}
	if ( $url_in === '' ) {
		$msg = $ctype === 'video_embed'
			? __( 'Enter a supported video embed URL (e.g. YouTube /embed/…, Vimeo player URL) or paste the iframe embed code. Watch-page-only links must be valid YouTube/Vimeo URLs so we can convert them.', 'searchus' )
			: __( 'Valid URL is required.', 'searchus' );
		return [ 'ok' => false, 'message' => $msg ];
	}

	if ( $ctype === 'video_embed' && function_exists( 'fw_si_injection_apply_youtube_embed_ui_to_url' ) && isset( $row['youtube_embed_ui'] ) && is_array( $row['youtube_embed_ui'] ) ) {
		$url_in = fw_si_injection_apply_youtube_embed_ui_to_url( $url_in, $row['youtube_embed_ui'] );
	}

	$reg = function_exists( 'fw_si_injection_registry_get' ) ? fw_si_injection_registry_get() : [];
	if ( function_exists( 'fw_si_injection_registry_backfill_from_rows' ) ) {
		$reg = fw_si_injection_registry_backfill_from_rows( $rows, $reg );
	}

	$client_iid = isset( $row['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $row['injection_id'] ) : '';

	if ( $client_iid !== '' ) {
		$existing_row = null;
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$rid = isset( $r['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $r['injection_id'] ) : '';
			if ( $rid === $client_iid ) {
				$existing_row = $r;
				break;
			}
		}
		if ( $existing_row === null ) {
			return [ 'ok' => false, 'message' => __( 'Injection not found.', 'searchus' ) ];
		}
		$old_url = isset( $existing_row['url'] ) ? esc_url_raw( trim( (string) $existing_row['url'] ) ) : '';
		$url_body_changed = true;
		if ( $ctype === 'video_embed' && function_exists( 'fw_si_injection_video_embed_url_identity' ) ) {
			$url_body_changed = fw_si_injection_video_embed_url_identity( $old_url ) !== fw_si_injection_video_embed_url_identity( $url_in );
		} else {
			$url_body_changed = ( $old_url !== $url_in );
		}
		if ( $url_body_changed ) {
			return [ 'ok' => false, 'message' => __( 'URL cannot be changed for an existing injection.', 'searchus' ) ];
		}
		$iid = $client_iid;
		$url = $url_in;
	} else {
		$url = $url_in;
		$url_key = function_exists( 'fw_si_injection_normalize_registry_key' ) ? fw_si_injection_normalize_registry_key( $url ) : strtolower( trim( $url ) );
		if ( isset( $reg[ $url_key ] ) && is_string( $reg[ $url_key ] ) && $reg[ $url_key ] !== '' ) {
			$iid = preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $reg[ $url_key ] );
		} elseif ( function_exists( 'fw_si_injection_allocate_new_id' ) ) {
			$iid = fw_si_injection_allocate_new_id( $url_key, $reg );
		} else {
			return [ 'ok' => false, 'message' => __( 'Could not assign injection ID.', 'searchus' ) ];
		}
		if ( function_exists( 'fw_si_injection_bump_seq_if_needed' ) ) {
			fw_si_injection_bump_seq_if_needed( $iid );
		}
	}

	$url_key_final = function_exists( 'fw_si_injection_normalize_registry_key' ) ? fw_si_injection_normalize_registry_key( $url ) : strtolower( trim( $url ) );
	if ( $url_key_final !== '' ) {
		$reg[ $url_key_final ] = $iid;
	}
	if ( function_exists( 'fw_si_injection_registry_save' ) ) {
		fw_si_injection_registry_save( $reg );
	}

	$image_probe_save = [];
	if ( $ctype === 'image' && function_exists( 'fw_si_injection_probe_image_url' ) ) {
		$image_probe_save = fw_si_injection_probe_image_url( $url );
		if ( ! is_array( $image_probe_save ) ) {
			$image_probe_save = [];
		}
	}

	$new = [
		'injection_id'        => $iid,
		'queries'             => $queries,
		'slot'                => $slot,
		'url'                 => $url,
		'title'               => isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '',
		'excerpt'             => $excerpt_save,
		'content_type'        => $ctype,
		'product_price'       => $prod_price,
		'product_buy_now_url' => $prod_buy,
		'product_image_url'   => $prod_img,
	];
	if ( $ctype === 'image' ) {
		$new['image_probe'] = $image_probe_save;
	}
	$out   = [];
	$found = false;
	foreach ( $rows as $r ) {
		if ( ! is_array( $r ) ) {
			continue;
		}
		$rid = isset( $r['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $r['injection_id'] ) : '';
		if ( $rid === $iid ) {
			$out[] = $new;
			$found = true;
		} else {
			$out[] = $r;
		}
	}
	if ( ! $found ) {
		$out[] = $new;
	}
	if ( count( $out ) > $max ) {
		$out = array_slice( $out, count( $out ) - $max );
	}
	if ( $client_iid !== '' && is_array( $existing_row ) && function_exists( 'fw_si_result_control_sync_pin_rules_injection_position' ) ) {
		$prev_slot = isset( $existing_row['slot'] ) ? max( 1, min( 5, (int) $existing_row['slot'] ) ) : 1;
		if ( $prev_slot !== $slot ) {
			fw_si_result_control_sync_pin_rules_injection_position( $client_iid, $slot );
		}
	}
	return [ 'ok' => true, 'message' => '', 'data' => [ 'rows' => $out ] ];
}

/**
 * Normal shape for FW_SI_OPTION_RESULT_CONTROL_INSERTS (options.php / get_option).
 *
 * @return array{rows:list<array<string,mixed>>}
 */
function fw_si_get_result_control_inserts_option_normalized(): array {
	if ( ! defined( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS' ) ) {
		return [ 'rows' => [] ];
	}
	$raw = get_option( FW_SI_OPTION_RESULT_CONTROL_INSERTS, [] );
	if ( ! is_array( $raw ) ) {
		return [ 'rows' => [] ];
	}
	$rows = isset( $raw['rows'] ) && is_array( $raw['rows'] ) ? $raw['rows'] : [];
	return [ 'rows' => $rows ];
}

/**
 * Persist injection deletes + draft row when saving main settings (floating Save Changes).
 *
 * Also receives programmatic `update_option()` values (e.g. reorder → slot sync). Those pass
 * `array{ rows: list<array> }` while `$_POST['option_page']` is absent — we must not discard them.
 *
 * @param mixed $value Posted scalar for this option (often `1`) or full rows array from code.
 * @return array{rows:list<array<string,mixed>>}
 */
function fw_si_sanitize_option_result_control_inserts( $value ): array {
	if ( ! defined( 'FW_SI_OPTION_RESULT_CONTROL_INSERTS' ) ) {
		return [ 'rows' => [] ];
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return fw_si_get_result_control_inserts_option_normalized();
	}
	$existing = fw_si_get_result_control_inserts_option_normalized();
	if ( ! function_exists( 'fw_si_result_control_admin_can_save' ) || ! fw_si_result_control_admin_can_save() ) {
		return $existing;
	}

	$is_settings_form = fw_si_settings_option_page() === 'fw_si_settings';

	// Reorder AJAX / internal updates: full shape, not the settings form (no option_page).
	$incoming_is_rows = is_array( $value ) && array_key_exists( 'rows', $value ) && is_array( $value['rows'] );
	if ( $incoming_is_rows && ! $is_settings_form ) {
		return [ 'rows' => array_values( $value['rows'] ) ];
	}

	$del_raw = sanitize_text_field( fw_si_settings_post_string( 'fw_si_rc_ins_delete_ids', '' ) );
	$del_ids = array_unique(
		array_filter(
			array_map(
				static function ( $s ) {
					$s = trim( (string) $s );
					return preg_replace( '/[^a-zA-Z0-9_\-]/', '', $s );
				},
				explode( ',', $del_raw )
			)
		)
	);

	$queries  = sanitize_text_field( fw_si_settings_post_string( 'fw_si_rc_ins_queries', '' ) );
	$excerpt  = fw_si_settings_post_string( 'fw_si_rc_ins_excerpt', '' );
	$iid      = preg_replace( '/[^a-zA-Z0-9_\-]/', '', fw_si_settings_post_string( 'fw_si_rc_ins_injection_id', '' ) );
	$raw_ct   = trim( fw_si_settings_post_string( 'fw_si_rc_ins_content_type', '' ) );
	$url_raw_post = trim( fw_si_settings_post_string( 'fw_si_rc_ins_url', '' ) );
	$ctype_key_post = sanitize_key( $raw_ct );
	if ( $ctype_key_post === 'video_embed' && function_exists( 'fw_si_injection_normalize_video_embed_url' ) ) {
		$url = fw_si_injection_normalize_video_embed_url( $url_raw_post );
	} else {
		$url = esc_url_raw( $url_raw_post );
	}
	$prod_pr  = sanitize_text_field( fw_si_settings_post_string( 'fw_si_rc_ins_product_price', '' ) );
	$prod_buy = trim( fw_si_settings_post_string( 'fw_si_rc_ins_buy_now_url', '' ) );
	$prod_img = trim( fw_si_settings_post_string( 'fw_si_rc_ins_product_image_url', '' ) );

	$has_draft = $queries !== '' || $url !== '' || trim( $excerpt ) !== '' || $iid !== '' || $raw_ct !== '' || $prod_pr !== '' || $prod_buy !== '' || $prod_img !== '';

	if ( empty( $del_ids ) && ! $has_draft ) {
		return $existing;
	}

	// Apply deletes + optional add in memory only. Never call update_option() for this option here —
	// it would re-enter sanitize_option_* and recurse until a fatal error.
	$working_rows = $existing['rows'];
	foreach ( $del_ids as $did ) {
		if ( $did === '' ) {
			continue;
		}
		$res_del = fw_si_result_control_mutate_inserts( 'delete', $did, [], $working_rows );
		if ( ! empty( $res_del['ok'] ) && isset( $res_del['data']['rows'] ) ) {
			$working_rows = $res_del['data']['rows'];
		}
	}

	if ( $has_draft ) {
		// Avoid overwriting slot after Reordering AJAX sync: POST slot stays stale unless user changed Result # (1-5).
		$slot_post   = max( 1, min( 5, (int) fw_si_settings_post_string( 'fw_si_rc_ins_slot', '1' ) ) );
		$slot_dirty  = fw_si_settings_post_string( 'fw_si_rc_ins_slot_dirty', '' ) === '1';
		$slot_mutate = $slot_post;
		if ( $iid !== '' && ! $slot_dirty ) {
			foreach ( $existing['rows'] as $er ) {
				if ( ! is_array( $er ) ) {
					continue;
				}
				$rid = isset( $er['injection_id'] ) ? preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $er['injection_id'] ) : '';
				if ( $rid === $iid ) {
					$slot_mutate = isset( $er['slot'] ) ? max( 1, min( 5, (int) $er['slot'] ) ) : 1;
					break;
				}
			}
		}
		$row_in = [
			'injection_id'          => $iid,
			'queries'               => $queries,
			'slot'                  => $slot_mutate,
			'url'                   => $url,
			'title'                 => sanitize_text_field( fw_si_settings_post_string( 'fw_si_rc_ins_title', '' ) ),
			'excerpt'               => $excerpt,
			'content_type'          => $raw_ct,
			'product_price'         => $prod_pr,
			'product_buy_now_url'   => $prod_buy,
			'product_image_url'     => $prod_img,
		];
		if ( sanitize_key( $raw_ct ) === 'video_embed' ) {
			$row_in['youtube_embed_ui'] = fw_si_result_control_youtube_embed_ui_from_post();
		}
		$res_add = fw_si_result_control_mutate_inserts(
			'add',
			'',
			$row_in,
			$working_rows
		);
		if ( empty( $res_add['ok'] ) ) {
			add_settings_error(
				'fw_si_settings',
				'fw_si_injection_save',
				(string) ( $res_add['message'] ?? '' ),
				'error'
			);
			return $existing;
		}
		if ( isset( $res_add['data']['rows'] ) ) {
			$working_rows = $res_add['data']['rows'];
		}
	}

	return [ 'rows' => $working_rows ];
}

add_action( 'wp_ajax_fw_si_check_injection_dup', function (): void {
	check_ajax_referer( 'fw_si_result_control_save', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Forbidden', 'searchus' ) ], 403 );
	}

	// Avoid blocking a concurrent options.php save on hosts that serialize admin PHP requests.
	if ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE ) {
		session_write_close();
	}

	$url     = esc_url_raw( trim( fw_si_ajax_post_string( 'url', '' ) ) );
	$queries = sanitize_text_field( fw_si_ajax_post_string( 'queries', '' ) );
	if ( $url === '' || $queries === '' ) {
		wp_send_json_success( [ 'is_dup' => false ] );
	}
	if ( ! function_exists( 'fw_si_query_api' ) || ! function_exists( 'fw_si_result_control_organic_has_url' ) ) {
		wp_send_json_success( [ 'is_dup' => false ] );
	}
	$phrases = array_values( array_filter( array_map( 'trim', explode( ',', $queries ) ) ) );
	$phrases = array_slice( $phrases, 0, 5 );
	$dup_for = [];
	$deadline = time() + 6;
	foreach ( $phrases as $qp ) {
		if ( time() >= $deadline ) {
			break;
		}
		$payload = fw_si_query_api( $qp, [ 'skip_log' => true ] );
		if ( is_array( $payload ) && fw_si_result_control_organic_has_url( $payload, $url ) ) {
			$dup_for[] = $qp;
		}
	}
	wp_send_json_success( [ 'is_dup' => ! empty( $dup_for ), 'dup_queries' => $dup_for ] );
} );

add_action( 'wp_ajax_fw_si_reorder_preview', function (): void {
	check_ajax_referer( 'fw_si_result_control_save', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Forbidden', 'searchus' ) ], 403 );
	}
	if ( ! function_exists( 'fw_si_result_control_admin_enabled' ) || ! fw_si_result_control_admin_enabled() ) {
		wp_send_json_error( [ 'message' => __( 'Choose the SearchUS SERP template under Layout first.', 'searchus' ) ], 400 );
	}
	$query = sanitize_text_field( fw_si_ajax_post_string( 'query', '' ) );
	$out   = fw_si_reorder_admin_build_preview( $query );
	if ( empty( $out['ok'] ) ) {
		wp_send_json_error( [ 'message' => (string) ( $out['message'] ?? '' ) ], 400 );
	}
	wp_send_json_success( [ 'items' => $out['items'] ?? [] ] );
} );

add_action( 'wp_ajax_fw_si_save_result_control_rule', function (): void {
	check_ajax_referer( 'fw_si_result_control_save', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Forbidden', 'searchus' ) ], 403 );
	}
	if ( ! fw_si_result_control_admin_can_save() ) {
		wp_send_json_error( [ 'message' => __( 'Settings are locked or editing is not available.', 'searchus' ) ], 400 );
	}
	$sub = sanitize_key( fw_si_ajax_post_string( 'subaction', '' ) );
	if ( ! defined( 'FW_SI_OPTION_RESULT_CONTROL_PINS' ) ) {
		wp_send_json_error( [ 'message' => __( 'Not available', 'searchus' ) ], 500 );
	}
	if ( $sub === 'delete' ) {
		$key = fw_si_ajax_post_string( 'rule_key', '' );
		$res = fw_si_result_control_mutate_pins( 'delete', $key, '', '', [] );
	} else {
		$query = fw_si_ajax_post_string( 'query', '' );
		$csv   = fw_si_ajax_post_string( 'order_csv', '' );
		$from_json = fw_si_result_control_parse_order_json( fw_si_ajax_post_string( 'order_json', '' ) );
		$res = fw_si_result_control_mutate_pins( 'add', '', $query, $csv, $from_json );
	}
	if ( ! $res['ok'] ) {
		wp_send_json_error( [ 'message' => $res['message'] ], 400 );
	}
	update_option( FW_SI_OPTION_RESULT_CONTROL_PINS, $res['data'], false );
	if ( $sub !== 'delete' && isset( $res['data']['rules'] ) && is_array( $res['data']['rules'] ) ) {
		$saved_query = trim( fw_si_ajax_post_string( 'query', '' ) );
		$nkey        = function_exists( 'fw_si_result_control_normalize_query_key' ) ? fw_si_result_control_normalize_query_key( $saved_query ) : '';
		if ( $nkey !== '' && isset( $res['data']['rules'][ $nkey ]['order'] ) && is_array( $res['data']['rules'][ $nkey ]['order'] ) ) {
			fw_si_result_control_sync_insert_slots_from_pin_order( $res['data']['rules'][ $nkey ]['order'] );
		}
	}
	wp_send_json_success( [ 'reload' => true ] );
} );

// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

