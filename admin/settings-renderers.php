<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * =========================================================
 * CRAWL - INCLUSION
 * =========================================================
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fw_si_render_sitemap() {
  $v = get_option( FW_SI_OPTION_SITEMAP, '/sitemap.xml' );
  ?>
  
  <div class="fw-si-field fw-si-field-wide">
    <label class="fw-si-label"><?php esc_html_e( 'Sitemap URL', 'searchus' ); ?></label>
    <div class="fw-si-sitemap-url-row" style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;">
      <input
        type="text"
        class="regular-text"
        id="fw-si-sitemap-url-input"
        name="<?php echo esc_attr( FW_SI_OPTION_SITEMAP ); ?>"
        value="<?php echo esc_attr( $v ); ?>"
      >
      <button
        type="button"
        class="button"
        id="fw-si-sitemap-grab-btn"
      ><?php echo esc_html__( 'Detect Sitemap', 'searchus' ); ?></button>
      <span id="fw-si-sitemap-status" style="font-size:12px;color:#666;"></span>
    </div>
    <p class="description">
      <?php esc_html_e( 'Used as a discovery source for URLs in addition to crawling. Click Detect to auto-discover from your active SEO plugin, WordPress core, or robots.txt.', 'searchus' ); ?>
    </p>
  </div>
  <?php
  ob_start();
  ?>
  document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('fw-si-sitemap-grab-btn');
    var inp = document.getElementById('fw-si-sitemap-url-input');
    var status = document.getElementById('fw-si-sitemap-status');
    if (!btn || !inp || !status || typeof fwSiData === 'undefined') return;

    btn.addEventListener('click', function () {
      if (btn.disabled) return;
      btn.disabled = true;
      btn.textContent = 'Detecting\u2026';
      status.textContent = '';
      status.style.color = '#666';

      var data = new FormData();
      data.append('action', 'fw_si_discover_sitemap');
      data.append('nonce', fwSiData.sitemapDiscoverNonce);

      fetch(fwSiData.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        body: data
      })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        btn.disabled = false;
        btn.textContent = 'Detect Sitemap';
        if (json.success && json.data && json.data.url) {
          inp.value = json.data.url;
          status.style.color = '#00a32a';
          status.textContent = 'Found (' + json.data.source + ')';
        } else {
          status.style.color = '#d63638';
          status.textContent = (json.data && json.data.message)
            ? json.data.message
            : 'No valid sitemap found.';
        }
      })
      .catch(function () {
        btn.disabled = false;
        btn.textContent = 'Detect Sitemap';
        status.style.color = '#d63638';
        status.textContent = 'Request failed. Please try again.';
      });
    });
  });
  <?php
  if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
    fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
  } else {
    ob_end_clean();
  }
  ?>

<?php }

function fw_si_render_exclude_urls() {
  $v = get_option( FW_SI_OPTION_EXCLUDE_URLS, '' );
  if ( $v === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_URLS' ) ) {
    $v = FW_SI_DEFAULT_EXCLUDE_URLS;
  }
  ?>
  <p style="margin:0 0 8px;">
    <strong><?php esc_html_e( 'Bulk Upload', 'searchus' ); ?></strong>
  </p>
  <input type="file" id="fw-si-exclude-url-file" accept=".txt,.yml,.yaml">
  <p class="description">
    <?php esc_html_e( 'Upload a newline-delimited TXT/YML/YAML list. Upload replaces the current list.', 'searchus' ); ?>
  </p>

  <textarea
    id="fw-si-exclude-url-textarea"
    name="<?php echo esc_attr( FW_SI_OPTION_EXCLUDE_URLS ); ?>"
    rows="16"
    class="large-text code"
    style="margin-top:10px;"
  ><?php echo esc_textarea( $v ); ?></textarea>
  <p class="description">
    <?php echo wp_kses_post( __( 'One rule per line. Use <code>/page/</code> for exact matches or <code>/directory/*</code> to exclude children only. To exclude the parent too, add <code>/directory/</code> on its own line.', 'searchus' ) ); ?>
  </p>
  <p class="description" style="margin-top:4px;">
    <?php esc_html_e( 'Full URLs are accepted and normalized to their path. Query strings and fragments are ignored for matching.', 'searchus' ); ?>
  </p>
  <p class="description" style="margin-top:4px;">
    <?php esc_html_e( 'The homepage "/" is excluded by default in search. Remove "/" if you want your homepage to show up in search results.', 'searchus' ); ?>
  </p>
  <p class="description" style="margin-top:4px;">
    <?php esc_html_e( 'Tip: Directory-based exclusions are safer and more maintainable than listing individual URLs.', 'searchus' ); ?>
  </p>
<?php }

function fw_si_render_stop_words() {
  $v = get_option( defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw', '' );
  if ( $v === '' && defined( 'FW_SI_DEFAULT_STOP_WORDS' ) ) {
    $v = FW_SI_DEFAULT_STOP_WORDS;
  }
  $opt = defined( 'FW_SI_OPTION_STOP_WORDS' ) ? FW_SI_OPTION_STOP_WORDS : 'fw_si_stop_words_raw';
  ?>
  <textarea id="fw-si-stop-words" class="large-text code" rows="8" name="<?php echo esc_attr( $opt ); ?>"><?php echo esc_textarea( $v ); ?></textarea>
  <p class="description" style="margin-top:6px;">
    <?php echo wp_kses_post( __( 'These words are excluded from indexing and from search matching (e.g. common words and code-like tokens such as <code>img</code> from URLs/filenames). One word per line; stored as lowercase. The list is sent to the search API and applied during tokenization. Edit or add words (e.g. <code>img</code>, <code>src</code>) to reduce noise in results.', 'searchus' ) ); ?>
  </p>
<?php }

function fw_si_render_exclude_classes() {
  $v = get_option( FW_SI_OPTION_EXCLUDE_CLASSES, '' );
  if ( $v === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_CLASSES' ) ) {
    $v = FW_SI_DEFAULT_EXCLUDE_CLASSES;
  }
  ?>
  <textarea class="large-text" rows="4"
    name="<?php echo esc_attr( FW_SI_OPTION_EXCLUDE_CLASSES ); ?>"><?php echo esc_textarea( $v ); ?></textarea>
  <p class="description" style="margin-top:6px;">
    <?php echo wp_kses_post( __( 'Elements with these CSS classes are excluded from indexing and from extracted body text (keywords and SERP excerpts). One class per line. Matching is by token: e.g. <code>footer</code> also matches <code>site-footer</code>, <code>mkd-page-footer</code>. Defaults above exclude common site chrome (footer, header, nav, site-header, site-footer, navigation) and WooCommerce related/upsell blocks (related, upsells, up-sells); add or remove classes to match your theme. Use browser DevTools to inspect your header/footer and copy the class names.', 'searchus' ) ); ?>
  </p>
<?php }

function fw_si_render_exclude_ids() {
  $v = get_option( FW_SI_OPTION_EXCLUDE_IDS, '' );
  if ( $v === '' && defined( 'FW_SI_DEFAULT_EXCLUDE_IDS' ) ) {
    $v = FW_SI_DEFAULT_EXCLUDE_IDS;
  }
  ?>
  <textarea class="large-text" rows="4"
    name="<?php echo esc_attr( FW_SI_OPTION_EXCLUDE_IDS ); ?>"><?php echo esc_textarea( $v ); ?></textarea>
  <p class="description" style="margin-top:6px;">
    <?php echo wp_kses_post( __( 'Elements with these IDs are excluded from indexing and from extracted body text (keywords and SERP excerpts). One ID per line. Use when your theme uses an ID (e.g. <code>site-footer</code>, <code>main-nav</code>) instead of or in addition to classes. Use browser DevTools to inspect your header/footer and copy the ID.', 'searchus' ) ); ?>
  </p>
<?php }

/**
 * =========================================================
 * CONTENT TYPES (Crawl > Inclusion)
 * =========================================================
 */

function fw_si_render_index_post_types() {

  $config   = get_option( 'fw_si_config', [] );
  $selected = $config['index_post_types'] ?? fw_si_config_defaults()['index_post_types'];
  $selected = is_array( $selected ) ? $selected : [];
  $hidden_post_type_names = [ 'attachment', 'portfolio', 'portfolio-item', 'gutenberg-attr', 'gutenberg_attr', 'wp_block' ];
  $hidden_post_type_labels = [ 'portfolio item', 'gutenberg attr' ];

  $post_types = get_post_types(
    ['public' => true],
    'objects'
  );

  $display_overrides = [
    'page' => __( 'Pages', 'searchus' ),
    'post' => __( 'Posts', 'searchus' ),
    'product' => __( 'Products', 'searchus' ),
  ];
  $preferred_order = [ 'page', 'post', 'product' ];

  $ordered = [];
  foreach ( $preferred_order as $slug ) {
    if ( isset( $post_types[ $slug ] ) ) {
      $ordered[ $slug ] = $post_types[ $slug ];
    }
  }
  foreach ( $post_types as $slug => $pt_obj ) {
    if ( ! isset( $ordered[ $slug ] ) ) {
      $ordered[ $slug ] = $pt_obj;
    }
  }
  ?>

  <div id="fw-si-content-types">
	<?php
	if ( function_exists( 'fw_si_wp_add_inline_style_if_enqueued' ) ) {
		fw_si_wp_add_inline_style_if_enqueued(
			'fw-si-admin-css',
			'#fw-si-content-types > .fw-si-checkbox-row { margin-bottom: 15px; }#fw-si-content-types > .fw-si-checkbox-row:last-child { margin-bottom: 10px; }'
		);
	}
	?>
	<?php
	// Unchecked boxes do not POST; empty value is stripped in sanitize so "none selected" persists as [].
	// Omit when WP handles search: merge-with-previous would treat this as an intentional clear on every save.
	if ( ! function_exists( 'fw_si_use_wp_default_search' ) || ! fw_si_use_wp_default_search() ) :
		?>
	<input type="hidden" name="fw_si_config[index_post_types][]" value="" />
		<?php
	endif;
	?>
  <?php foreach ( $ordered as $pt_name => $pt ) : ?>
    <?php
      $pt_label = isset( $pt->labels->singular_name ) ? strtolower( trim( (string) $pt->labels->singular_name ) ) : '';
      if ( in_array( $pt_name, $hidden_post_type_names, true ) || in_array( $pt_label, $hidden_post_type_labels, true ) ) {
        continue;
      }
      $display_label = isset( $display_overrides[ $pt_name ] ) ? $display_overrides[ $pt_name ] : (string) $pt->labels->singular_name;
    ?>
    <div class="fw-si-checkbox-row">
	  <label class="fw-si-checkbox">
		<input
		  type="checkbox"
		  name="fw_si_config[index_post_types][]"
		  value="<?php echo esc_attr( $pt_name ); ?>"
		  <?php checked( in_array( $pt_name, $selected, true ) ); ?>
		>
		<?php echo esc_html( $display_label ); ?>
	  </label>
	</div>
  <?php endforeach; ?>
  </div>
  <p class="description">
    <?php esc_html_e( 'Controls which WordPress content types are eligible to appear in search results.', 'searchus' ); ?>
  </p>
<?php }

/**
 * =========================================================
 * MEDIA INDEXING (EXISTING)
 * =========================================================
 */

function fw_si_render_media_types() {

  $types = fw_si_media_types();
  $media_enabled = get_option( 'fw_si_enable_media', true );
  $enabled = get_option( 'fw_si_enabled_media_types', $types );
  $type_labels = [
    'image'    => __( 'Image Files', 'searchus' ),
    'document' => __( 'Document Files', 'searchus' ),
    'pdf'      => __( 'PDF Files', 'searchus' ),
    'video'    => __( 'Video Files', 'searchus' ),
    'embed'    => __( 'Video Embeds', 'searchus' ),
    'audio'    => __( 'Audio Files', 'searchus' ),
  ];
  $include_captions = get_option( 'fw_si_include_video_closed_captions', false );
  $include_pdf_body = get_option( 'fw_si_include_pdf_body', true );
  $include_document_body = get_option( 'fw_si_include_document_body', true );
  ?>

	<div class="fw-si-checkbox-row">
	  <label class="fw-si-checkbox" style="font-weight:600;">
		<input type="hidden" name="fw_si_enable_media" value="0" />
		<input type="checkbox" id="fw-si-enable-media"
		  name="fw_si_enable_media" value="1" <?php checked( $media_enabled ); ?>>
		<?php esc_html_e( 'Index Media Assets', 'searchus' ); ?>
	  </label>
	</div>
	<?php
	if ( function_exists( 'fw_si_wp_add_inline_style_if_enqueued' ) ) {
		fw_si_wp_add_inline_style_if_enqueued(
			'fw-si-admin-css',
			'#fw-si-media-types > .fw-si-checkbox-row { margin-bottom: 15px; }#fw-si-media-types > .fw-si-checkbox-row:first-child { margin-top: 10px; }#fw-si-media-types > .fw-si-checkbox-row:last-child { margin-bottom: 10px; }'
		);
	}
	?>
  <div id="fw-si-media-types" style="margin-left:22px;opacity:<?php echo esc_attr( $media_enabled ? '1' : '0.45' ); ?>">
    <?php foreach ( $types as $type ) :
    if ( $type === 'embed' ) { continue; }
    ?>
		<div class="fw-si-checkbox-row<?php if ( in_array( $type, [ 'image', 'document', 'pdf', 'video' ], true ) ) echo ' fw-si-has-sub'; ?>">
		  <label class="fw-si-checkbox">
			<input type="checkbox"
			  name="fw_si_enabled_media_types[]"
			  value="<?php echo esc_attr( $type ); ?>"
			  <?php checked( in_array( $type, $enabled, true ) ); ?>>
			<?php echo esc_html( $type_labels[ $type ] ?? ucfirst( $type ) ); ?>
		  </label>
		  <?php if ( $type === 'image' ) : ?>
		  <div style="margin-left:26px;margin-top:6px;">
		  <input type="hidden" name="fw_si_include_logo_icon_placeholder_named_media_sent" value="1" />
		  <label class="fw-si-checkbox" for="fw-si-include-logo-icon-placeholder-media">
			<input type="checkbox"
			  id="fw-si-include-logo-icon-placeholder-media"
			  name="fw_si_include_logo_icon_placeholder_named_media"
			  value="1"
			  <?php checked( fw_si_get_include_logo_icon_placeholder_named_media() ); ?>>
			<?php esc_html_e( 'Include logo, icon, favicon, sprite, and placeholder image names in the search index', 'searchus' ); ?>
		  </label>
		  </div>
		  <?php endif; ?>
		  <?php if ( $type === 'document' ) : ?>
		  <div style="margin-left:26px;margin-top:6px;">
		  <label class="fw-si-checkbox" for="fw-si-include-document-body">
			<input type="checkbox"
			  id="fw-si-include-document-body"
			  name="fw_si_include_document_body"
			  value="1"
			  <?php checked( $include_document_body ); ?>>
			<?php esc_html_e( 'Include body content in index', 'searchus' ); ?>
		  </label>
		  </div>
		  <?php endif; ?>
		  <?php if ( $type === 'pdf' ) : ?>
		  <div style="margin-left:26px;margin-top:6px;">
		  <label class="fw-si-checkbox" for="fw-si-include-pdf-body">
			<input type="checkbox"
			  id="fw-si-include-pdf-body"
			  name="fw_si_include_pdf_body"
			  value="1"
			  <?php checked( $include_pdf_body ); ?>>
			<?php esc_html_e( 'Include body content in index', 'searchus' ); ?>
		  </label>
		  </div>
		  <?php endif; ?>
		  <?php if ( $type === 'video' ) : ?>
		  <div style="margin-left:26px;margin-top:6px;">
		  <label class="fw-si-checkbox" for="fw-si-include-video-captions">
			<input type="checkbox"
			  id="fw-si-include-video-captions"
			  name="fw_si_include_video_closed_captions"
			  value="1"
			  <?php checked( $include_captions ); ?>>
			<?php esc_html_e( 'Include Closed Captions in index', 'searchus' ); ?>
		  </label>
		  </div>
		  <?php endif; ?>
		</div>
    <?php endforeach; ?>
  </div>

  <p class="description">
    <?php esc_html_e( 'Media assets can appear as search results when relevant (images, PDFs, videos).', 'searchus' ); ?>
  </p>

	<?php
	ob_start();
	?>
	(function () {
	  var parent = document.getElementById('fw-si-enable-media');
	  var wrapper = document.getElementById('fw-si-media-types');

	  if (!parent || !wrapper) return;

	  var children = wrapper.querySelectorAll('input[type="checkbox"]');

	  function disableChildren() {
		children.forEach(function (cb) {
		  // Logo sub-option must never be disabled: disabled checkboxes are dropped from POST,
		  // so the option can never save true and every reload shows unchecked.
		  if (cb.id === 'fw-si-include-logo-icon-placeholder-media') {
		    cb.checked = false;
		    return;
		  }
		  cb.checked = false;
		  cb.disabled = true;
		});
		wrapper.style.opacity = '0.45';
	  }

	  function enableChildren(checkAll) {
		children.forEach(function (cb) {
		  cb.disabled = false;
		  if (checkAll && cb.name === 'fw_si_enabled_media_types[]') cb.checked = true;
		});
		wrapper.style.opacity = '1';
	  }

	  function hasCheckedChildren() {
		for (var i = 0; i < children.length; i++) {
		  if (children[i].checked) return true;
		}
		return false;
	  }

	  // Sub-option toggle: disable child checkbox when parent media type is unchecked.
	  var subMap = {
		image:    'fw_si_include_logo_icon_placeholder_named_media',
		document: 'fw_si_include_document_body',
		pdf:      'fw_si_include_pdf_body',
		video:    'fw_si_include_video_closed_captions'
	  };

	  function updateSubOption(parentCb) {
		var type = parentCb.value;
		if (!subMap[type]) return;
		var row = parentCb.closest('.fw-si-checkbox-row');
		if (!row) return;
		var subInput = row.querySelector('input[type="checkbox"][name="' + subMap[type] + '"]');
		if (!subInput) return;
		var subWrap = subInput.closest('div[style]');
		if (!subWrap) return;
		if (parentCb.checked) {
		  subInput.disabled = false;
		  subWrap.style.opacity = '1';
		  subWrap.style.pointerEvents = '';
		} else {
		  subInput.checked = false;
		  if (subInput.id !== 'fw-si-include-logo-icon-placeholder-media') {
		    subInput.disabled = true;
		  }
		  subWrap.style.opacity = '0.45';
		  subWrap.style.pointerEvents = 'none';
		}
	  }

	  var typeCbs = wrapper.querySelectorAll('input[name="fw_si_enabled_media_types[]"]');

	  // Initial load
	  if (!parent.checked) {
		disableChildren();
	  } else {
		enableChildren(false);
	  }

	  // Parent toggle
	  parent.addEventListener('change', function () {
		if (!this.checked) {
		  disableChildren();
		} else {
		  enableChildren(true);
		  // Re-sync nested rows: enableChildren() does not clear subWrap opacity/pointer-events left from before master was unchecked.
		  typeCbs.forEach(function (cb) {
		    updateSubOption(cb);
		  });
		}
	  });

	  children.forEach(function (cb) {
		cb.addEventListener('change', function () {
		  if (!hasCheckedChildren()) {
			parent.checked = false;
			disableChildren();
		  }
		});
	  });

	  typeCbs.forEach(function (cb) {
		updateSubOption(cb);
		cb.addEventListener('change', function () {
		  updateSubOption(this);
		});
	  });
	})();
	<?php
	if ( function_exists( 'fw_si_wp_add_inline_script_if_enqueued' ) ) {
		fw_si_wp_add_inline_script_if_enqueued( 'fw-si-admin-js', trim( (string) ob_get_clean() ) );
	} else {
		ob_end_clean();
	}
	?>

<?php }

/**
 * Media Per Page: max media results per parent (post/page) in SERP. 0 = unlimited.
 */
function fw_si_render_media_per_parent_cap() {
  $option_name = 'fw_si_media_per_parent_cap';
  $value       = (int) get_option( $option_name, 4 );
  $allowed     = [ 1 => '1', 2 => '2', 4 => '4', 6 => '6', 10 => '10', 0 => __( 'Unlimited', 'searchus' ) ];
  ?>
  <select name="<?php echo esc_attr( $option_name ); ?>" id="<?php echo esc_attr( $option_name ); ?>">
    <?php foreach ( $allowed as $val => $label ) : ?>
      <option value="<?php echo esc_attr( (string) $val ); ?>" <?php selected( $value, $val ); ?>><?php echo esc_html( $label ); ?></option>
    <?php endforeach; ?>
  </select>
  <p class="description"><?php esc_html_e( 'The most media results (images, videos, PDFs and so on) from the same page or post shown for one search, so a single gallery can’t fill the Images or Media results. This limits search results only, not indexing: every media file is still indexed and can be found. Unlimited shows every match.', 'searchus' ); ?></p>
  <?php
}

/**
 * =========================================================
 * RANKING WEIGHTS (BUILT)
 * =========================================================
 */

function fw_si_render_rank_slider( $option ) {
  $def   = fw_si_get_setting_default( $option );
  $value = get_option( $option, $def !== null ? $def : 0 );
  $def   = $def !== null ? (float) $def : 0;
  fw_si_render_slider_with_default_marker( 0, 5, 0.5, (float) $value, $def, $option );
}

function fw_si_render_inbound_links() {
  $on = (bool) get_option( 'fw_si_inbound_links', true );
  ?>
  <input type="hidden" name="fw_si_inbound_links" value="0" />
  <label>
    <input type="checkbox" name="fw_si_inbound_links" id="fw_si_inbound_links" value="1" <?php checked( $on ); ?> />
    <?php esc_html_e( 'Give link text context to the linked page.', 'searchus' ); ?>
  </label>
  <p class="description"><?php esc_html_e( 'The Internal Backlink Text provides context to your internal pages. For example a link with text "how to clean boots" will give context to the linked page "Care & Repair" and help it rank more for what the page is about. Generic anchor link text and labels such as “click here” are skipped.', 'searchus' ); ?></p>
  <?php
}

function fw_si_render_ai_ranking() {
  $on = function_exists( 'fw_si_ai_ranking_enabled' ) && fw_si_ai_ranking_enabled();
  ?>
  <input type="hidden" name="fw_si_ai_ranking" value="0" />
  <label>
    <input type="checkbox" name="fw_si_ai_ranking" id="fw_si_ai_ranking" value="1" <?php checked( $on ); ?> />
    <?php esc_html_e( 'Use AI ranking on search results', 'searchus' ); ?>
  </label>
  <p class="description"><?php esc_html_e( 'When on, SearchUs can reshape results after Index scoring when the query has a clear intent — for example care/how-to pages first for care questions, buyer guides for research queries like “best …”, products first for buy or gift intent, Shopping/price hints for cheapest-style searches, and lifting a matching page over products for clear questions. It does not rewrite spelling, filters, or Ranking weights. When off, results stay in Index order from your Ranking weights and multipliers. Predictive Search and the results page use the same setting. Default is off.', 'searchus' ); ?></p>
  <?php
}

function fw_si_render_rank_title() {
  fw_si_render_rank_slider( 'fw_si_rank_title' );
  echo '<p class="description">' . wp_kses_post( __( 'Controls how strongly the page <strong>HTML &lt;title&gt;</strong> influences keyword extraction.', 'searchus' ) ) . '</p>';
}

function fw_si_render_rank_h1() {
  fw_si_render_rank_slider( 'fw_si_rank_h1' );
  echo '<p class="description">' . wp_kses_post( __( 'Controls the weight applied to <strong>H1</strong> headings only.', 'searchus' ) ) . '</p>';
}

function fw_si_render_rank_h2() {
  fw_si_render_rank_slider( 'fw_si_rank_h2' );
  echo '<p class="description">' . wp_kses_post( __( 'Controls the weight applied to <strong>H2</strong> headings.', 'searchus' ) ) . '</p>';
}

function fw_si_render_rank_h3plus() {
  fw_si_render_rank_slider( 'fw_si_rank_h3plus' );
  echo '<p class="description">' . wp_kses_post( __( 'Controls the weight applied to <strong>H3–H6</strong> headings.', 'searchus' ) ) . '</p>';
}

function fw_si_render_rank_emphasis() {
  fw_si_render_rank_slider( 'fw_si_rank_emphasis' );
  echo '<p class="description">' . wp_kses_post( __( 'Weight applied to emphasized content (<code>strong</code>, <code>em</code>, <code>i</code>).', 'searchus' ) ) . '</p>';
}

function fw_si_render_rank_body() {
  fw_si_render_rank_slider( 'fw_si_rank_body' );

  $config  = get_option( 'fw_si_config', [] );
  $def_tags = fw_si_get_setting_default( 'body_tags' );
  $def_str  = is_array( $def_tags ) ? implode( ',', $def_tags ) : 'p,div,span,li';
  $tags    = isset( $config['body_tags'] ) ? $config['body_tags'] : $def_str;
  if ( is_array( $tags ) ) {
    $tags = implode( ',', $tags );
  }
  // Defensive fallback for legacy bad value persisted as literal "array".
  if ( is_string( $tags ) && strtolower( trim( $tags ) ) === 'array' ) {
    $tags = $def_str;
  }
  ?>
  <div style="margin-top:8px;max-width:420px;">
	<label class="fw-si-label">
	  <?php esc_html_e( 'Body Tags (comma-separated)', 'searchus' ); ?>
	</label>
    <input
      type="text"
      class="regular-text"
      name="fw_si_config[body_tags]"
      value="<?php echo esc_attr( $tags ); ?>"
      placeholder="p,div,span,li"
    >
    <p class="description">
	  <?php echo wp_kses_post( __( '<strong>Note:</strong> Emphasis tags (<code>strong</code>, <code>em</code>, <code>i</code>) are handled separately and should not be included here.', 'searchus' ) ); ?>
      <?php echo wp_kses_post( __( 'HTML tag names only (e.g. <code>p</code>, <code>div</code>, <code>span</code>).', 'searchus' ) ); ?><br>
      <?php echo wp_kses_post( __( 'Structural tags like <code>h1–h6</code>, <code>title</code>, <code>html</code>, <code>body</code>, and non-content tags (<code>script</code>, <code>style</code>) are ignored automatically.', 'searchus' ) ); ?>
      <?php esc_html_e( 'Classes, IDs, selectors, URLs, and markup are not supported.', 'searchus' ); ?>
    </p>
  </div>
<?php }

function fw_si_render_rank_media() {
  fw_si_render_rank_slider( 'fw_si_rank_media' );
  echo '<p class="description">' . wp_kses_post( __( 'Controls the weight applied to <strong>media-derived keywords</strong> during extraction.', 'searchus' ) ) . '</p>';
}

/**
 * =========================================================
 * INTENT TAB (PLANNED)
 * =========================================================
 */

function fw_si_render_intent_strictness_ui() {
  $config = get_option( 'fw_si_config', [] );
  $def    = (float) fw_si_config_defaults()['intent_match_floor'];
  $value  = isset( $config['intent_match_floor'] ) ? (float) $config['intent_match_floor'] : $def;
  fw_si_render_slider_with_default_marker( 0, 1, 0.05, $value, $def, 'fw_si_config[intent_match_floor]' );
  ?>
  <p class="description">
      <?php echo wp_kses_post( __( 'Intent Strictness controls how strictly <strong>longer or more complex queries</strong> must match intent.', 'searchus' ) ); ?><br>
  	  <?php esc_html_e( 'Short queries automatically allow partial matches to preserve relevance.', 'searchus' ); ?><br><br>
  </p>
<?php }

function fw_si_render_intent_expansion_ui() {

  $config = get_option('fw_si_config', []);
  $value  = $config['intent_expansion_mode'] ?? fw_si_config_defaults()['intent_expansion_mode'];
  ?>
  <fieldset>
    <label>
      <input type="radio"
        name="fw_si_config[intent_expansion_mode]"
        value="strict" <?php checked($value, 'strict'); ?>>
      <?php esc_html_e( 'Strict — Keeps the index literal (no synonym tokens added), while still using synonyms at search time for matching and scoring.', 'searchus' ); ?>
    </label><br>

    <label>
      <input type="radio"
        name="fw_si_config[intent_expansion_mode]"
        value="balanced" <?php checked($value, 'balanced'); ?>>
      <?php esc_html_e( 'Balanced (default) — Uses synonyms at search time only when a page doesn\'t already match the query directly, and when applied they receive full scoring weight and intent boosts.', 'searchus' ); ?>
    </label><br>

    <label>
      <input type="radio"
        name="fw_si_config[intent_expansion_mode]"
        value="aggressive" <?php checked($value, 'aggressive'); ?>>
      <?php esc_html_e( 'Aggressive — Applies synonyms during indexing and search, and synonym matches always receive full scoring weight and intent boosts.', 'searchus' ); ?>
    </label>
    <p class="description">
    <?php esc_html_e( 'Intent Expansion controls how related terms influence matching and scoring. Strict mode uses only exact query terms. Balanced mode expands with synonyms only when a page doesn\'t already match directly, while Aggressive mode always applies synonyms and gives them full scoring weight and intent boosts.', 'searchus' ); ?><br><br>
    </p>
  </fieldset>
<?php }

function fw_si_render_intent_fallback_ui() {

  $config = get_option('fw_si_config', []);
  $value  = $config['intent_fallback_mode'] ?? fw_si_config_defaults()['intent_fallback_mode'];
  ?>
  <fieldset>
    <label>
      <input type="radio"
        name="fw_si_config[intent_fallback_mode]"
        value="hide" <?php checked($value, 'hide'); ?>>
      <?php esc_html_e( 'Hide Result if Intent Does Not Match', 'searchus' ); ?>
    </label><br>

    <label>
      <input type="radio"
        name="fw_si_config[intent_fallback_mode]"
        value="penalize" <?php checked($value, 'penalize'); ?>>
      <?php esc_html_e( 'De-Rank Result (Default)', 'searchus' ); ?>
    </label><br>

    <label>
      <input type="radio"
        name="fw_si_config[intent_fallback_mode]"
        value="keyword" <?php checked($value, 'keyword'); ?>>
      <?php esc_html_e( 'Fallback to Keyword-Only Match', 'searchus' ); ?>
    </label>
    <p class="description">
    <?php esc_html_e( 'When a result\'s intent match is below the strictness threshold: hide it, de-rank it, or allow keyword-only match.', 'searchus' ); ?>
    </p>
  </fieldset>
<?php }

/** =========================================================
 * SERP – Layout (COMPOSED RENDERER)
 * =========================================================
 */

/**
 * Level 1: Which search results (which index) — WordPress Default vs SearchUs.
 */
function fw_si_render_search_result_source() {
  $source = get_option( 'fw_si_search_result_source', 'funnelwon' );
  $opt = defined( 'FW_SI_OPTION_SEARCH_RESULT_SOURCE' ) ? FW_SI_OPTION_SEARCH_RESULT_SOURCE : 'fw_si_search_result_source';
  ?>
  <div class="fw-si-checkbox-row">
    <label class="fw-si-checkbox">
      <input type="radio" name="<?php echo esc_attr( $opt ); ?>" value="funnelwon" <?php checked( $source, 'funnelwon' ); ?>>
      <strong><?php esc_html_e( 'SearchUs Search Results', 'searchus' ); ?></strong>
    </label>
  </div>
  <div class="fw-si-checkbox-row">
    <label class="fw-si-checkbox">
      <input type="radio" name="<?php echo esc_attr( $opt ); ?>" value="wp_default" <?php checked( $source, 'wp_default' ); ?>>
      <strong>
        <?php esc_html_e( 'WordPress Default Search Results', 'searchus' ); ?>
        <span style="color:#b32d2e;"><?php esc_html_e( '(Disables Plugin Completely)', 'searchus' ); ?></span>
      </strong>
    </label>
  </div>
  <?php
}

/**
 * Level 2: How SearchUs results are presented (only applies when "SearchUs Search Results" is selected).
 */
function fw_si_render_serp_template_selector() {
  $value   = get_option( 'fw_si_serp_template', 'funnelwon' );
  $source  = get_option( 'fw_si_search_result_source', 'funnelwon' );
  $is_fw   = ( $source === 'funnelwon' );
  ?>
  <div id="fw-si-search-presentation" class="fw-si-serp-presentation<?php echo $is_fw ? '' : ' fw-si-serp-presentation--disabled'; ?>">
    <div class="fw-si-checkbox-row">
      <label class="fw-si-checkbox">
        <input type="radio" name="fw_si_serp_template" value="funnelwon" <?php checked( $value, 'funnelwon' ); ?> <?php echo $is_fw ? '' : ' disabled'; ?>>
        <strong><?php esc_html_e( 'SearchUs Search Engine Results Page (SERP) Template', 'searchus' ); ?></strong>
      </label>
    </div>
    <div class="fw-si-checkbox-row">
      <label class="fw-si-checkbox">
        <input type="radio" name="fw_si_serp_template" value="theme" <?php checked( $value, 'theme' ); ?> <?php echo $is_fw ? '' : ' disabled'; ?>>
        <strong><?php esc_html_e( 'WordPress / Your Theme\'s SERP Template', 'searchus' ); ?> <span style="color:#b32d2e;"><?php esc_html_e( '(Can\'t guarantee presentation quality)', 'searchus' ); ?></span></strong>
      </label>
    </div>
    <?php if ( ! $is_fw ) : ?>
      <p class="description"><?php esc_html_e( 'Select “SearchUs Search Results” above to choose how results are presented.', 'searchus' ); ?></p>
    <?php endif; ?>
  </div>
  <?php
}

function fw_si_render_serp_text_direction() {
  $config = get_option( 'fw_si_config', [] );
  $dir    = isset( $config['serp_text_direction'] ) ? (string) $config['serp_text_direction'] : 'auto';
  if ( ! in_array( $dir, [ 'auto', 'ltr', 'rtl' ], true ) ) {
    $dir = 'auto';
  }
  ?>
  <select name="fw_si_config[serp_text_direction]">
    <option value="auto" <?php selected( $dir, 'auto' ); ?>><?php esc_html_e( 'Auto (Inherit from Site)', 'searchus' ); ?></option>
    <option value="ltr"  <?php selected( $dir, 'ltr' ); ?>><?php esc_html_e( 'LTR (Left-to-Right)', 'searchus' ); ?></option>
    <option value="rtl"  <?php selected( $dir, 'rtl' ); ?>><?php esc_html_e( 'RTL (Right-to-Left)', 'searchus' ); ?></option>
  </select>
  <p class="description">
    <?php esc_html_e( 'Auto inherits the text direction from your site language. Override to force LTR or RTL on the search results page.', 'searchus' ); ?>
  </p>
<?php }

/**
 * Search service content language (options come from API GET /v1/search-locales when available).
 *
 * @param array<string, mixed> $args Optional. When `layout_description` is true (SERP Layout section), outputs the SERP helper text below the dropdown.
 */
function fw_si_render_search_content_locale( $args = [] ) {
	$args = is_array( $args ) ? $args : [];
	$config = get_option( 'fw_si_config', [] );
	if ( ! is_array( $config ) ) {
		$config = [];
	}
	$value = isset( $config['search_content_locale'] ) ? sanitize_key( (string) $config['search_content_locale'] ) : 'en';
	$choices = function_exists( 'fw_si_get_search_locale_choices' ) ? fw_si_get_search_locale_choices() : fw_si_default_search_locales();
	?>
	<select name="fw_si_config[search_content_locale]" id="fw_si_search_content_locale">
	<?php foreach ( $choices as $row ) : ?>
		<?php
		if ( ! is_array( $row ) ) {
			continue;
		}
		$c = isset( $row['code'] ) ? sanitize_key( (string) $row['code'] ) : '';
		if ( $c === '' ) {
			continue;
		}
		$label = isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : $c;
		?>
		<option value="<?php echo esc_attr( $c ); ?>" <?php selected( $value, $c ); ?>><?php echo esc_html( $label ); ?></option>
	<?php endforeach; ?>
	</select>
	<?php
	if ( ! empty( $args['layout_description'] ) ) {
		?>
	<p class="description"><?php esc_html_e( 'Language the search service uses for indexing and matching your visitors\' queries. The list is provided by SearchUs; when more languages are enabled, they appear here automatically.', 'searchus' ); ?></p>
		<?php
	}
}

/**
 * Buy Now destination radios (Checkout / Cart / Off). Shared by Ecommerce and SERP → Live Search.
 *
 * @param string $name     Input name attribute.
 * @param string $dest     Current value: checkout|cart|off.
 * @param string $disabled ' disabled' when settings are locked, else ''.
 */
function fw_si_render_wc_buy_now_destination_radios( string $name, string $dest, string $disabled = '' ): void {
  $choices = [
    'checkout' => __( 'Checkout (Buy Now)', 'searchus' ),
    'cart'     => __( 'Cart (Add to Cart)', 'searchus' ),
    'off'      => __( 'Off (Product Title Only)', 'searchus' ),
  ];
  foreach ( $choices as $value => $label ) {
    ?>
    <div class="fw-si-checkbox-row">
      <label class="fw-si-checkbox">
        <input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $dest, $value ); ?><?php echo esc_attr( $disabled ); ?>>
        <strong><?php echo esc_html( $label ); ?></strong>
      </label>
    </div>
    <?php
  }
}

/**
 * Ecommerce → WooCommerce — Buy Now on product cards.
 */
function fw_si_render_serp_wc_buy_now_destination() {
  $config = get_option( 'fw_si_config', [] );
  if ( ! is_array( $config ) ) {
    $config = [];
  }
  $dest = isset( $config['serp_wc_buy_now_destination'] ) ? sanitize_key( (string) $config['serp_wc_buy_now_destination'] ) : 'checkout';
  if ( ! in_array( $dest, [ 'checkout', 'cart', 'off' ], true ) ) {
    $dest = 'checkout';
  }

  if ( ! function_exists( 'wc_get_product' ) ) {
    ?>
    <p class="description">
      <?php esc_html_e( 'WooCommerce is not active. Install and activate WooCommerce to show Buy Now and variation pickers on product search results.', 'searchus' ); ?>
    </p>
    <input type="hidden" name="fw_si_config[serp_wc_buy_now_destination]" value="<?php echo esc_attr( $dest ); ?>" />
    <?php
    return;
  }
  fw_si_render_wc_buy_now_destination_radios( 'fw_si_config[serp_wc_buy_now_destination]', $dest );
  ?>
  <p class="description">
    <?php
    esc_html_e( 'Applies to simple and variable products on the SearchUs results page. Variable products include option pickers so shoppers can choose a variation and Buy Now. Grouped products use the product title link; external products can use a vendor buy link.', 'searchus' );
    echo ' ';
    esc_html_e( 'Stock and price on the button are checked when results load.', 'searchus' );
    echo ' ';
    esc_html_e( 'Out-of-stock products never get a button; they show an “Out of stock” note and link to the product page. Predictive Search has its own Buy Now setting under Results → Predictive Search.', 'searchus' );
    ?>
  </p>
<?php }

function fw_si_render_serp_display_mode() {

  $config = get_option( 'fw_si_config', [] );
  $mode   = $config['serp_display_mode'] ?? 'list';
  ?>

  <div class="fw-si-checkbox-row">
    <label class="fw-si-checkbox">
      <input type="radio"
        name="fw_si_config[serp_display_mode]"
        value="list"
        <?php checked( $mode, 'list' ); ?>>
      <?php esc_html_e( 'List', 'searchus' ); ?>
    </label>
  </div>

  <div class="fw-si-checkbox-row">
    <label class="fw-si-checkbox">
      <input type="radio"
        name="fw_si_config[serp_display_mode]"
        value="grid"
        <?php checked( $mode, 'grid' ); ?>>
      <?php esc_html_e( 'Grid / Cards', 'searchus' ); ?>
    </label>
  </div>
  <p class="description">
    <?php esc_html_e( 'Controls the structural layout of results.', 'searchus' ); ?><br>
  </p>

<?php }

function fw_si_render_serp_pagination_mode() {
  $config = get_option( 'fw_si_config', [] );
  $mode   = isset( $config['serp_pagination_mode'] ) ? (string) $config['serp_pagination_mode'] : 'regular';
  if ( ! in_array( $mode, [ 'regular', 'continuous' ], true ) ) {
    $mode = 'regular';
  }
  ?>
  <select name="fw_si_config[serp_pagination_mode]">
    <option value="regular" <?php selected( $mode, 'regular' ); ?>><?php esc_html_e( 'Regular Pagination', 'searchus' ); ?></option>
    <option value="continuous" <?php selected( $mode, 'continuous' ); ?>><?php esc_html_e( 'Continuous Scroll', 'searchus' ); ?></option>
  </select>
  <p class="description">
    <?php esc_html_e( 'Regular mode uses page navigation. Continuous mode loads more results as visitors reach the bottom.', 'searchus' ); ?>
  </p>
<?php }

function fw_si_render_serp_per_page_list() {
  $config = get_option( 'fw_si_config', [] );
  $value  = isset( $config['serp_per_page_list'] ) ? (int) $config['serp_per_page_list'] : 10;
  $allowed = [ 10, 25, 50, 100 ];
  if ( ! in_array( $value, $allowed, true ) ) {
    $value = 10;
  }
  ?>
  <select name="fw_si_config[serp_per_page_list]">
    <?php foreach ( $allowed as $n ) : ?>
      <option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( $value, $n ); ?>>
        <?php echo esc_html( (string) $n ); ?>
      </option>
    <?php endforeach; ?>
  </select>
  <p class="description">
    <?php esc_html_e( 'Default page size when results render in list layout.', 'searchus' ); ?>
  </p>
<?php }

function fw_si_render_serp_per_page_tile() {
  $config = get_option( 'fw_si_config', [] );
  $value  = isset( $config['serp_per_page_tile'] ) ? (int) $config['serp_per_page_tile'] : 6;
  $allowed = [ 6, 12, 18, 30 ];
  if ( ! in_array( $value, $allowed, true ) ) {
    $value = 6;
  }
  ?>
  <select name="fw_si_config[serp_per_page_tile]">
    <?php foreach ( $allowed as $n ) : ?>
      <option value="<?php echo esc_attr( (string) $n ); ?>" <?php selected( $value, $n ); ?>>
        <?php echo esc_html( (string) $n ); ?>
      </option>
    <?php endforeach; ?>
  </select>
  <p class="description">
    <?php esc_html_e( 'Default page size when results render in tile/grid layout.', 'searchus' ); ?>
  </p>
<?php }

function fw_si_render_serp_excerpt_length() {

  $config  = get_option( 'fw_si_config', [] );
  $excerpt = $config['serp_excerpt_length'] ?? 'medium';
  ?>
<br>
  <select name="fw_si_config[serp_excerpt_length]">
    <option value="short"  <?php selected( $excerpt, 'short' ); ?>><?php esc_html_e( 'Short', 'searchus' ); ?></option>
    <option value="medium" <?php selected( $excerpt, 'medium' ); ?>><?php esc_html_e( 'Medium (Default)', 'searchus' ); ?></option>
    <option value="long"   <?php selected( $excerpt, 'long' ); ?>><?php esc_html_e( 'Long', 'searchus' ); ?></option>
  </select>
  <p class="description">
    <?php esc_html_e( 'Controls excerpt density per result (Short = 1 line target, Medium = 2, Long = 4).', 'searchus' ); ?><br>
  </p>

<?php }

function fw_si_render_serp_fallback_text() {
  $config = get_option( 'fw_si_config', [] );
  $value  = is_string( $config['serp_fallback_text'] ?? '' ) ? $config['serp_fallback_text'] : '';
  ?>
  <textarea
    name="fw_si_config[serp_fallback_text]"
    rows="6"
    style="width:100%;max-width:760px;"
    placeholder="<?php echo esc_attr__( 'Add 3-5 sentences about your business for low-content pages.', 'searchus' ); ?>"
  ><?php echo esc_textarea( $value ); ?></textarea>
  <p class="description">
    <?php esc_html_e( 'Used only when result content/meta is too thin. Add 3-5 high-quality sentences.', 'searchus' ); ?>
  </p>
  <?php
}

/**
 * SERP frame width: mode dropdown (Full / Auto / Custom) + Custom px|% to the right.
 */
function fw_si_render_serp_frame_width() {
	$config = get_option( 'fw_si_config', [] );
	if ( ! is_array( $config ) ) {
		$config = [];
	}
	$mode = function_exists( 'fw_si_serp_frame_width_mode' ) ? fw_si_serp_frame_width_mode() : 'full';
	if ( ! in_array( $mode, [ 'full', 'auto', 'custom' ], true ) ) {
		$mode = 'full';
	}
	$width = isset( $config['serp_frame_width'] ) ? $config['serp_frame_width'] : 0;
	$unit  = isset( $config['serp_frame_width_unit'] ) ? (string) $config['serp_frame_width_unit'] : 'px';
	if ( $unit !== '%' ) {
		$unit = 'px';
	}
	$width_attr = ( $width === '' || $width === null || (float) $width <= 0 ) ? '' : (string) $width;
	$can_edit   = function_exists( 'fw_si_settings_page_can_edit' ) && fw_si_settings_page_can_edit();
	$min_px     = function_exists( 'fw_si_serp_frame_width_min_px' ) ? (int) fw_si_serp_frame_width_min_px() : 800;
	$min_pct    = function_exists( 'fw_si_serp_frame_width_min_pct' ) ? (float) fw_si_serp_frame_width_min_pct() : 50.0;
	$min_attr   = ( $unit === '%' ) ? (string) $min_pct : (string) $min_px;
	$max_attr   = ( $unit === '%' ) ? '100' : '5000';
	$step_attr  = ( $unit === '%' ) ? '0.1' : '1';
	?>
	<div class="fw-si-serp-frame-width" id="fw-si-serp-frame-width" data-fw-si-frame-mode="<?php echo esc_attr( $mode ); ?>">
		<select
			name="fw_si_config[serp_frame_width_mode]"
			id="fw_si_serp_frame_width_mode"
			class="fw-si-serp-frame-width__mode"
			aria-label="<?php esc_attr_e( 'SERP frame width mode', 'searchus' ); ?>"
			<?php disabled( ! $can_edit ); ?>
		>
			<option value="full" <?php selected( $mode, 'full' ); ?>><?php esc_html_e( 'Full Width', 'searchus' ); ?></option>
			<option value="auto" <?php selected( $mode, 'auto' ); ?>><?php esc_html_e( 'Auto Width', 'searchus' ); ?></option>
			<option value="custom" <?php selected( $mode, 'custom' ); ?>><?php esc_html_e( 'Custom Width', 'searchus' ); ?></option>
		</select>
		<span class="fw-si-serp-frame-width__custom" id="fw-si-serp-frame-width-custom" <?php echo $mode === 'custom' ? '' : 'hidden'; ?>>
			<input
				type="number"
				name="fw_si_config[serp_frame_width]"
				id="fw_si_serp_frame_width"
				class="fw-si-serp-frame-width__input"
				value="<?php echo esc_attr( $width_attr ); ?>"
				min="<?php echo esc_attr( $min_attr ); ?>"
				max="<?php echo esc_attr( $max_attr ); ?>"
				step="<?php echo esc_attr( $step_attr ); ?>"
				placeholder="<?php echo esc_attr( (string) $min_px ); ?>"
				inputmode="decimal"
				data-fw-si-frame-min-px="<?php echo esc_attr( (string) $min_px ); ?>"
				data-fw-si-frame-min-pct="<?php echo esc_attr( (string) $min_pct ); ?>"
				<?php disabled( ! $can_edit ); ?>
			/>
			<select
				name="fw_si_config[serp_frame_width_unit]"
				id="fw_si_serp_frame_width_unit"
				class="fw-si-serp-frame-width__unit"
				aria-label="<?php esc_attr_e( 'SERP frame width unit', 'searchus' ); ?>"
				<?php disabled( ! $can_edit ); ?>
			>
				<option value="px" <?php selected( $unit, 'px' ); ?>><?php esc_html_e( 'px', 'searchus' ); ?></option>
				<option value="%" <?php selected( $unit, '%' ); ?>><?php esc_html_e( '%', 'searchus' ); ?></option>
			</select>
		</span>
	</div>
	<p class="description">
		<?php esc_html_e( 'Full Width fills the results area. Auto Width matches your theme’s header/footer content width (recommended when gutters look misaligned). Custom Width sets an exact px or %.', 'searchus' ); ?>
	</p>
	<?php
}

/**
 * SERP theme: 2×5 color matrix (labels row, swatches row, hex row per band) + reset (11b).
 */
function fw_si_render_serp_theme_colors() {
	if ( ! function_exists( 'fw_si_serp_theme_color_keys' ) || ! function_exists( 'fw_si_serp_theme_field_labels' ) || ! function_exists( 'fw_si_serp_theme_effective_hex_for_ui' ) || ! function_exists( 'fw_si_sanitize_serp_theme_hex' ) ) {
		echo '<p class="description">' . esc_html__( 'SERP theme controls are unavailable.', 'searchus' ) . '</p>';
		return;
	}

	$labels      = fw_si_serp_theme_field_labels();
	$chunks      = array_chunk( fw_si_serp_theme_color_keys(), 5 );
	$reset_url   = wp_nonce_url( admin_url( 'admin-post.php?action=fw_si_reset_serp_theme' ), 'fw_si_reset_serp_theme' );
	$can_save    = function_exists( 'fw_si_settings_page_can_edit' ) && fw_si_settings_page_can_edit();
	$src         = get_option( 'fw_si_search_result_source', 'funnelwon' );
	$tpl         = get_option( 'fw_si_serp_template', 'funnelwon' );
	$visible     = ( $src === 'funnelwon' && $tpl === 'funnelwon' );
	$bg_transparent = function_exists( 'fw_si_serp_theme_bg_is_transparent' )
		? fw_si_serp_theme_bg_is_transparent()
		: (bool) ( function_exists( 'fw_si_config' ) ? fw_si_config( 'serp_theme_bg_transparent', false ) : false );
	?>
	<div id="fw-si-serp-theme-root" class="fw-si-serp-theme-panel" data-fw-si-visible="<?php echo $visible ? '1' : '0'; ?>" data-fw-si-bg-transparent="<?php echo $bg_transparent ? '1' : '0'; ?>">
		<p class="description fw-si-serp-theme-colors-desc">
			<?php esc_html_e( 'Customize the SERP Template CSS variables to match your site. Default SERP Background is solid white. Enable Transparent / match theme if you want your theme’s page background to show through. Click a color swatch for the browser color picker, or type #rgb / #rrggbb below. Use Reset Colors to clear overrides (including transparent) back to defaults. Search box clear and search icons contrast automatically with Search Box / Tiles.', 'searchus' ); ?>
		</p>
		<div class="fw-si-serp-theme-bg-mode">
			<label class="fw-si-checkbox fw-si-serp-theme-bg-transparent-label">
				<input
					type="checkbox"
					name="fw_si_config[serp_theme_bg_transparent]"
					id="fw_si_serp_theme_bg_transparent"
					class="fw-si-serp-theme-bg-transparent"
					value="1"
					<?php checked( $bg_transparent ); ?>
				/>
				<?php esc_html_e( 'Transparent / match theme background', 'searchus' ); ?>
			</label>
			<p class="description fw-si-serp-theme-bg-transparent-desc">
				<?php esc_html_e( 'When on, the SERP area is transparent so your theme background shows through. When off, the SERP Background color is painted (default white).', 'searchus' ); ?>
			</p>
		</div>
		<div class="fw-si-serp-colors-picker-row">
			<div class="fw-si-serp-theme-reset-wrap">
				<a
					id="fw-si-reset-serp-theme-colors"
					class="button"
					href="<?php echo $can_save ? esc_url( $reset_url ) : '#'; ?>"
					data-fw-si-reset-serp-theme-url="<?php echo esc_url( $reset_url ); ?>"
					<?php echo $can_save ? '' : ' aria-disabled="true" tabindex="-1"'; ?>
				><?php esc_html_e( 'Reset Colors', 'searchus' ); ?></a>
			</div>
			<div class="fw-si-serp-theme-matrices">
	<?php
	foreach ( $chunks as $row_keys ) {
		?>
		<div class="fw-si-serp-theme-matrix">
		<?php
		foreach ( $row_keys as $key ) {
			$label    = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
			$hex      = fw_si_serp_theme_effective_hex_for_ui( $key );
			$fid      = 'fw_si_serp_theme_' . preg_replace( '/[^a-z0-9_-]/i', '', $key );
			$cid      = $fid . '_picker';
			$hex_norm = fw_si_sanitize_serp_theme_hex( $hex );
			if ( $hex_norm === '' ) {
				$hex_norm = '#FFFFFF';
			}
			$color_val  = strtolower( $hex_norm );
			$picker_lbl = sprintf(
				/* translators: %s: setting label */
				__( 'Color picker: %s', 'searchus' ),
				$label
			);
			$col_class = 'fw-si-serp-theme-col';
			if ( $key === 'bg' ) {
				$col_class .= ' fw-si-serp-theme-col--bg';
			}
			?>
			<div class="<?php echo esc_attr( $col_class ); ?>"<?php echo $key === 'bg' ? ' data-fw-si-serp-bg-controls="1"' : ''; ?>>
				<div class="fw-si-serp-theme-lbl">
					<label class="fw-si-serp-theme-label" for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $label ); ?></label>
				</div>
				<div class="fw-si-serp-theme-swatch-cell">
					<input
						type="color"
						class="fw-si-serp-theme-color"
						id="<?php echo esc_attr( $cid ); ?>"
						value="<?php echo esc_attr( $color_val ); ?>"
						data-fw-si-serp-hex-target="<?php echo esc_attr( $fid ); ?>"
						aria-label="<?php echo esc_attr( $picker_lbl ); ?>"
						title="<?php echo esc_attr( $picker_lbl ); ?>"
					/>
				</div>
				<div class="fw-si-serp-theme-hex-cell">
					<input
						type="text"
						class="fw-si-serp-theme-hex"
						id="<?php echo esc_attr( $fid ); ?>"
						name="fw_si_config[serp_theme_colors][<?php echo esc_attr( $key ); ?>]"
						value="<?php echo esc_attr( $hex ); ?>"
						pattern="#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})"
						placeholder="#RRGGBB"
						spellcheck="false"
						autocomplete="off"
					/>
				</div>
			</div>
			<?php
		}
		?>
		</div>
		<?php
	}
	?>
			</div>
		</div>
	</div>
	<?php
}

/**
 * SERP > Layout > All Tab Results: which types the All tab shows, their order and per-type maximums.
 * Also applies to Smart 404 and to your theme's search page. Predictive Search follows it unless overridden.
 */
function fw_si_render_serp_all_tab() {
  $panel = fw_si_all_tab_clean( fw_si_config( 'serp_all', fw_si_config_defaults()['serp_all'] ) );
  $caps  = fw_si_get_serp_result_caps()['caps'];
  fw_si_render_all_tab_panel(
    [
      'name_all'  => 'fw_si_config[serp_all]',
      'name_caps' => 'fw_si_config[serp_result_caps]',
      'panel'     => $panel,
      'caps'      => $caps,
      'id_prefix' => 'fw-si-serp-all',
      'context'   => 'serp',
    ]
  );
}

/**
 * Shared All tab panel markup (results page and the Predictive Search override).
 *
 * @param array $args name_all, name_caps, panel (fw_si_all_tab_clean), caps, id_prefix, context ('serp'|'live'), disabled (bool).
 */
function fw_si_render_all_tab_panel( array $args ) {
  $name_all  = (string) $args['name_all'];
  $name_caps = (string) $args['name_caps'];
  $panel     = fw_si_all_tab_clean( $args['panel'] ?? [] );
  $caps      = fw_si_all_tab_caps_clean( $args['caps'] ?? [] );
  $prefix    = sanitize_html_class( (string) ( $args['id_prefix'] ?? 'fw-si-all' ) );
  $is_live   = ( $args['context'] ?? 'serp' ) === 'live';
  $dis       = ! empty( $args['disabled'] ) ? ' disabled' : '';
  $indexed   = fw_si_all_tab_indexed_types();
  $options   = [ 0, 1, 2, 4, 6, 10 ];
  $labels    = [
    'pages'    => __( 'Pages', 'searchus' ),
    'posts'    => __( 'Posts', 'searchus' ),
    'products' => __( 'Products', 'searchus' ),
    'image'    => __( 'Images', 'searchus' ),
    'pdf'      => __( 'PDFs', 'searchus' ),
    'document' => __( 'Documents', 'searchus' ),
    'video'    => __( 'Videos', 'searchus' ),
    'audio'    => __( 'Audio', 'searchus' ),
  ];
  $count = count( $panel['order'] );
  ?>
  <div class="fw-si-all-tab" data-fw-si-all-tab="1" data-mode="<?php echo esc_attr( $panel['mode'] ); ?>" id="<?php echo esc_attr( $prefix ); ?>">
    <fieldset class="fw-si-all-tab__modes">
      <legend class="screen-reader-text"><?php esc_html_e( 'How the All Tab Orders Results', 'searchus' ); ?></legend>
      <label class="fw-si-all-tab__mode">
        <input type="radio" name="<?php echo esc_attr( $name_all ); ?>[mode]" value="score" <?php checked( $panel['mode'], 'score' ); ?><?php echo esc_attr( $dis ); ?> />
        <strong><?php esc_html_e( 'Display by Score', 'searchus' ); ?></strong>
        <span class="description">
          <?php esc_html_e( 'One list with the checked types mixed together, most relevant first.', 'searchus' ); ?>
          <?php
          echo wp_kses(
            sprintf(
              /* translators: %s: link to Ranking > Multipliers */
              __( 'To make a type rank higher or lower, change its multiplier under %s.', 'searchus' ),
              '<a href="#ranking-multipliers" class="fw-si-open-ranking-multipliers">' . esc_html__( 'Ranking → Multipliers', 'searchus' ) . '</a>'
            ),
            [ 'a' => [ 'href' => true, 'class' => true ] ]
          );
          ?>
        </span>
      </label>
      <label class="fw-si-all-tab__mode">
        <input type="radio" name="<?php echo esc_attr( $name_all ); ?>[mode]" value="group" <?php checked( $panel['mode'], 'group' ); ?><?php echo esc_attr( $dis ); ?> />
        <strong><?php esc_html_e( 'Display by Group', 'searchus' ); ?></strong>
        <span class="description"><?php esc_html_e( 'One block per type, in the order below, with each block sorted by relevance. Drag a row by its handle, or use the arrow buttons, to change the order.', 'searchus' ); ?></span>
      </label>
    </fieldset>
    <input type="hidden" name="<?php echo esc_attr( $name_all ); ?>[show][]" value="" />
    <table class="fw-si-all-tab__table widefat">
      <thead>
        <tr>
          <th scope="col" class="fw-si-all-tab__col-order"><?php esc_html_e( 'Order', 'searchus' ); ?></th>
          <th scope="col"><?php esc_html_e( 'Show in All', 'searchus' ); ?></th>
          <th scope="col"><?php esc_html_e( 'Max in All', 'searchus' ); ?></th>
        </tr>
      </thead>
      <tbody class="fw-si-all-tab__rows">
      <?php foreach ( $panel['order'] as $i => $type ) :
        $cb_id   = $prefix . '-show-' . $type;
        $cap_id  = $prefix . '-max-' . $type;
        $note_id = $prefix . '-note-' . $type;
        $is_idx  = ! empty( $indexed[ $type ] );
        ?>
        <tr class="fw-si-all-tab__row<?php echo $is_idx ? '' : ' is-unindexed'; ?>" data-type="<?php echo esc_attr( $type ); ?>" data-label="<?php echo esc_attr( $labels[ $type ] ); ?>">
          <td class="fw-si-all-tab__col-order">
            <span class="fw-si-all-tab__handle dashicons dashicons-menu" aria-hidden="true" title="<?php esc_attr_e( 'Drag to reorder', 'searchus' ); ?>"></span>
            <button type="button" class="button-link fw-si-all-tab__move" data-dir="up"<?php echo esc_attr( $dis ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: result type, e.g. Pages */ __( 'Move %s up', 'searchus' ), $labels[ $type ] ) ); ?>"><span aria-hidden="true">▲</span></button>
            <button type="button" class="button-link fw-si-all-tab__move" data-dir="down"<?php echo esc_attr( $dis ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: result type, e.g. Pages */ __( 'Move %s down', 'searchus' ), $labels[ $type ] ) ); ?>"><span aria-hidden="true">▼</span></button>
            <input type="hidden" name="<?php echo esc_attr( $name_all ); ?>[order][]" value="<?php echo esc_attr( $type ); ?>" />
          </td>
          <td>
            <label for="<?php echo esc_attr( $cb_id ); ?>">
              <input type="checkbox" id="<?php echo esc_attr( $cb_id ); ?>" name="<?php echo esc_attr( $name_all ); ?>[show][]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $panel['show'], true ) ); ?><?php echo $is_idx ? '' : ' aria-describedby="' . esc_attr( $note_id ) . '"'; ?><?php echo esc_attr( $dis ); ?> />
              <?php echo esc_html( $labels[ $type ] ); ?>
            </label>
            <?php if ( ! $is_idx ) : ?>
              <span class="fw-si-all-tab__note" id="<?php echo esc_attr( $note_id ); ?>">
                <?php
                echo wp_kses(
                  sprintf(
                    /* translators: %s: link to Crawl > Inclusion */
                    __( 'Not indexed, so nothing to show. Turn it on under %s.', 'searchus' ),
                    '<a href="#crawl-settings" class="fw-si-open-crawl-settings">' . esc_html__( 'Crawl → Inclusion', 'searchus' ) . '</a>'
                  ),
                  [ 'a' => [ 'href' => true, 'class' => true ] ]
                );
                ?>
              </span>
            <?php endif; ?>
          </td>
          <td>
            <label for="<?php echo esc_attr( $cap_id ); ?>" class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: result type, e.g. Pages */ __( 'Most %s in the All tab', 'searchus' ), $labels[ $type ] ) ); ?></label>
            <select id="<?php echo esc_attr( $cap_id ); ?>" name="<?php echo esc_attr( $name_caps ); ?>[<?php echo esc_attr( $type ); ?>]"<?php echo esc_attr( $dis ); ?>>
              <?php foreach ( $options as $opt ) : ?>
                <option value="<?php echo esc_attr( (string) $opt ); ?>" <?php selected( (int) $caps[ $type ], $opt ); ?>><?php echo esc_html( $opt === 0 ? __( 'Unlimited', 'searchus' ) : (string) $opt ); ?></option>
              <?php endforeach; ?>
            </select>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="screen-reader-text fw-si-all-tab__status" aria-live="polite"></p>
    <p class="description">
      <?php
      if ( $is_live ) {
        esc_html_e( 'Only the dropdown’s All tab uses these. Ticked types appear in it; Max in All is the most of each type, and the dropdown still shows no more than “Results shown” rows. The dropdown’s other tabs (Images, Shopping and so on) are not affected.', 'searchus' );
      } else {
        esc_html_e( 'Ticked types appear in the All tab of the results page, in Smart 404 suggestions and on your theme’s search page. Max in All is the most results of that type the All tab shows for one search; Unlimited shows every match. There is no overall limit, because pages split long lists. The Images, Videos, Documents, Audio and Shopping tabs always show every match.', 'searchus' );
      }
      ?>
    </p>
    <p class="description">
      <?php esc_html_e( 'Media files are unticked by default so the All tab stays focused on pages, posts and products. When nothing ticked matches but other tabs have results, visitors see a link to those results instead of an empty page.', 'searchus' ); ?>
    </p>
  </div>
  <?php
}

/**
 * Media type score multipliers (Ranking > Multipliers tab).
 * Each type is a separate settings field so WordPress renders one table row per type —
 * same <th>/<td> layout as URL Depth Multiplier, same table and column widths.
 */
function fw_si_render_media_mult_one( $type, $description ) {
  $defaults = fw_si_config_defaults()['media_type_multipliers'];
  $config   = get_option( 'fw_si_config', [] );
  $mult     = $config['media_type_multipliers'] ?? $defaults;
  $def      = isset( $defaults[ $type ] ) ? (float) $defaults[ $type ] : 0.2;
  $val      = isset( $mult[ $type ] ) ? (float) $mult[ $type ] : $def;
  $name     = 'fw_si_config[media_type_multipliers][' . $type . ']';
  fw_si_render_slider_with_default_marker( 0, 2, 0.05, $val, $def, $name );
  echo '<p class="description">' . esc_html( $description ) . '</p>';
}

function fw_si_render_media_mult_image() {
  fw_si_render_media_mult_one( 'image', __( 'Multiplies final relevance score for image results only.', 'searchus' ) );
}

function fw_si_render_media_mult_pdf() {
  fw_si_render_media_mult_one( 'pdf', __( 'Multiplies final relevance score for PDF results only.', 'searchus' ) );
}

function fw_si_render_media_mult_document() {
  fw_si_render_media_mult_one( 'document', __( 'Multiplies final relevance score for document results only.', 'searchus' ) );
}

function fw_si_render_media_mult_video() {
  fw_si_render_media_mult_one( 'video', __( 'Multiplies final relevance score for video results only.', 'searchus' ) );
}

function fw_si_render_media_mult_audio() {
  fw_si_render_media_mult_one( 'audio', __( 'Multiplies final relevance score for audio results only.', 'searchus' ) );
}

function fw_si_render_media_mult_embed() {
  fw_si_render_media_mult_one( 'embed', __( 'Multiplies final relevance score for embed results only (e.g. YouTube, Vimeo).', 'searchus' ) );
}

function fw_si_render_smart_404_toggle() {
  $enabled = get_option( 'fw_si_smart_404_enabled', true );
  ?>
  <label>
    <input type="hidden" name="fw_si_smart_404_enabled" value="0" />
    <input type="checkbox"
      name="fw_si_smart_404_enabled"
      value="1"
      <?php checked( $enabled ); ?>
    >
    <?php esc_html_e( 'Enable Smart 404 Recovery', 'searchus' ); ?>
  </label>
  <p class="description">
    <?php esc_html_e( 'Intercept 404s and attempt intent-based recovery.', 'searchus' ); ?>
  </p>
  <?php
}

/**
 * Smart 404 recovery analytics (separate from main SERP analytics toggle).
 */
function fw_si_render_smart404_analytics_toggle() {
  $enabled = (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
  ?>
  <label>
    <input type="hidden" name="fw_si_smart404_analytics_enabled" value="0" />
    <input type="checkbox"
      class="fw-si-analytics-smart404-enable"
      name="fw_si_smart404_analytics_enabled"
      value="1"
      <?php checked( $enabled ); ?>
    >
    <?php esc_html_e( 'Record Smart404 Recovery, Zero-Results and Click Metrics', 'searchus' ); ?>
  </label>
  <p class="description">
    <?php esc_html_e( 'When enabled, each Smart404 recovery (and optional result click) is aggregated by 404 URL and date. No personal data is stored.', 'searchus' ); ?>
  </p>
  <?php
}

/**
 * Shared analytics retention (same option as Analytics tab; synced in admin JS).
 *
 * @param bool $select_disabled When true, output disabled on the select (fieldset[disabled] is not reliable for selects in all browsers).
 */
function fw_si_render_smart404_analytics_retention( bool $select_disabled = false ) {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_RETENTION_DAYS' ) ) {
		echo '<p class="description">' . esc_html__( 'Analytics options are not available.', 'searchus' ) . '</p>';
		return;
	}
	$retention = (int) get_option( FW_SI_OPTION_ANALYTICS_RETENTION_DAYS, 90 );
	if ( ! in_array( $retention, [ 30, 90, 365 ], true ) ) {
		$retention = 90;
	}
	?>
	<select name="<?php echo esc_attr( FW_SI_OPTION_ANALYTICS_RETENTION_DAYS ); ?>" id="fw_si_analytics_retention_days_smart404" class="fw-si-analytics-retention-sync regular-text"<?php echo $select_disabled ? ' disabled="disabled"' : ''; ?>>
		<option value="30" <?php selected( $retention, 30 ); ?>><?php esc_html_e( '30 Days', 'searchus' ); ?></option>
		<option value="90" <?php selected( $retention, 90 ); ?>><?php esc_html_e( '90 Days', 'searchus' ); ?></option>
		<option value="365" <?php selected( $retention, 365 ); ?>><?php esc_html_e( '365 Days', 'searchus' ); ?></option>
	</select>
	<p class="description">
		<?php esc_html_e( 'Older data is removed daily by a scheduled task. Chart time ranges cannot go further back than this—wider presets are hidden automatically.', 'searchus' ); ?>
	</p>
	<?php
}

/**
 * Shared analytics timezone (same option as Analytics tab; synced in admin JS).
 *
 * @param bool $select_disabled When true, output disabled on the select (fieldset[disabled] is not reliable for selects in all browsers).
 */
function fw_si_render_smart404_analytics_timezone( bool $select_disabled = false ) {
	if ( ! defined( 'FW_SI_OPTION_ANALYTICS_TIMEZONE' ) ) {
		echo '<p class="description">' . esc_html__( 'Analytics timezone option is not available.', 'searchus' ) . '</p>';
		return;
	}
	$tz_opt = get_option( FW_SI_OPTION_ANALYTICS_TIMEZONE, '' );
	if ( ! is_string( $tz_opt ) ) {
		$tz_opt = '';
	}
	$identifiers = timezone_identifiers_list();
	if ( ! is_array( $identifiers ) ) {
		$identifiers = [];
	}
	?>
	<select name="<?php echo esc_attr( FW_SI_OPTION_ANALYTICS_TIMEZONE ); ?>" id="fw_si_analytics_timezone_smart404" class="regular-text fw-si-analytics-timezone-sync"<?php echo $select_disabled ? ' disabled="disabled"' : ''; ?>>
		<option value=""><?php esc_html_e( 'Same as WordPress (Settings → General)', 'searchus' ); ?></option>
		<?php foreach ( $identifiers as $zid ) : ?>
			<option value="<?php echo esc_attr( $zid ); ?>" <?php selected( $tz_opt, $zid ); ?>><?php echo esc_html( $zid ); ?></option>
		<?php endforeach; ?>
	</select>
	<p class="description">
		<?php esc_html_e( 'Calendar-day presets (“Today”, “Last 7 days”, …) and hour-level storage use this timezone. Empty = match WordPress.', 'searchus' ); ?>
	</p>
	<?php
}

/**
 * Smart 404s → Smart 404s Analytics sub-tab: form-table for shared options (same form as main settings).
 */
function fw_si_render_smart404_analytics_settings_table() {
	$sf_analytics_on = (bool) get_option( 'fw_si_smart404_analytics_enabled', false );
	?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Enable Smart404 Analytics', 'searchus' ); ?></th>
			<td><?php fw_si_render_smart404_analytics_toggle(); ?></td>
		</tr>
	</table>
	<fieldset class="fw-si-analytics-smart404-dependent"<?php echo $sf_analytics_on ? '' : ' disabled="disabled"'; ?>>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Data Retention', 'searchus' ); ?></th>
			<td><?php fw_si_render_smart404_analytics_retention( ! $sf_analytics_on ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Analytics Timezone', 'searchus' ); ?></th>
			<td><?php fw_si_render_smart404_analytics_timezone( ! $sf_analytics_on ); ?></td>
		</tr>
	</table>
	<?php
	// Fieldset closes in analytics-ui.php after time-range + report tables (same pattern as main Analytics tab).
}

/**
 * =========================================================
 * ADVANCED TAB
 * =========================================================
 */

function fw_si_render_advanced_placeholder() { ?>
  <div style="opacity:.45;">
    <p>
      <?php esc_html_e( 'Power features intended for debugging, experimentation, or performance tuning.', 'searchus' ); ?>
    </p>
    <ul>
      <li><?php esc_html_e( 'Debug scoring output', 'searchus' ); ?></li>
      <li><?php esc_html_e( 'Index inspection tools', 'searchus' ); ?></li>
      <li><?php esc_html_e( 'Performance throttles', 'searchus' ); ?></li>
    </ul>
    <em><?php esc_html_e( 'Status: Planned', 'searchus' ); ?></em>
  </div>
<?php }

/**
 * =========================================================
 * MULTIPLIERS
 * =========================================================
 */

function fw_si_render_rank_blog_multiplier() {
  $config  = get_option( 'fw_si_config', [] );
  $def     = (float) fw_si_config_defaults()['blog_multiplier'];
  $value   = isset( $config['blog_multiplier'] ) ? (float) $config['blog_multiplier'] : $def;
  fw_si_render_slider_with_default_marker( 0, 2, 0.05, $value, $def, 'fw_si_config[blog_multiplier]' );
  ?>
  <p class="description">
      <?php echo wp_kses_post( __( 'Multiplies the search score for <strong>blog posts</strong> (0.5 = half as relevant as a matching page). 0 hides posts.', 'searchus' ) ); ?>
    </p>
<?php }

function fw_si_render_rank_page_multiplier() {
  $config  = get_option( 'fw_si_config', [] );
  $def     = (float) fw_si_config_defaults()['page_multiplier'];
  $value   = isset( $config['page_multiplier'] ) ? (float) $config['page_multiplier'] : $def;
  fw_si_render_slider_with_default_marker( 0, 2, 0.05, $value, $def, 'fw_si_config[page_multiplier]' );
  ?>
  <p class="description">
      <?php echo wp_kses_post( __( 'Multiplies the search score for <strong>pages</strong> (service/landing pages). 1.0 is neutral; above 1.0 boosts pages over posts with the same matches.', 'searchus' ) ); ?>
    </p>
<?php }

function fw_si_render_rank_product_multiplier() {
  $config  = get_option( 'fw_si_config', [] );
  $def     = (float) fw_si_config_defaults()['product_multiplier'];
  $value   = isset( $config['product_multiplier'] ) ? (float) $config['product_multiplier'] : $def;
  fw_si_render_slider_with_default_marker( 0, 2, 0.05, $value, $def, 'fw_si_config[product_multiplier]' );
  ?>
  <p class="description">
      <?php echo wp_kses_post( __( 'Multiplies the search score for <strong>product</strong> post type only (e.g. WooCommerce products).', 'searchus' ) ); ?>
    </p>
<?php }

function fw_si_render_rank_homepage_boost() {
  $config = get_option( 'fw_si_config', [] );
  $def    = (float) fw_si_config_defaults()['homepage_boost'];
  $value  = isset( $config['homepage_boost'] ) ? (float) $config['homepage_boost'] : $def;
  fw_si_render_slider_with_default_marker( 0.5, 3, 0.1, $value, $def, 'fw_si_config[homepage_boost]' );
  ?>
  <p class="description">
      <?php echo wp_kses_post( __( 'Multiplies final relevance score for the <strong>homepage</strong>.', 'searchus' ) ); ?>
    </p>
<?php }

function fw_si_render_rank_url_depth() {
  $config   = get_option( 'fw_si_config', [] );
  $def      = (bool) fw_si_config_defaults()['url_depth_enabled'];
  $value    = isset( $config['url_depth_enabled'] ) ? (bool) $config['url_depth_enabled'] : $def;
  $name     = 'fw_si_config[url_depth_enabled]';
  $id       = 'fw_si_config_url_depth_enabled';
  ?>
  <select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>">
    <option value="1" <?php selected( $value, true ); ?>><?php esc_html_e( 'On', 'searchus' ); ?></option>
    <option value="0" <?php selected( $value, false ); ?>><?php esc_html_e( 'Off', 'searchus' ); ?></option>
  </select>
  <span class="description" style="margin-left: 0.5em;"><?php echo esc_html( '— ' ) . esc_html__( 'Depth 1 (e.g. /page), Depth 2 (e.g. /folder/page), Depth 3+ (e.g. /folder/folder/page+)', 'searchus' ); ?></span>
  <p class="description">
    <?php echo wp_kses_post( __( 'When <strong>On</strong>, applies depth-based multipliers: depth 1 → 1.5 (boost), depth 2 → 1.0 (neutral), depth 3+ → 0.5 (suppress).', 'searchus' ) ); ?><br>
    <?php echo wp_kses_post( __( 'When <strong>Off</strong>, all depths use 1.0 (neutral).', 'searchus' ) ); ?>
  </p>
<?php }

/**
 * =========================================================
 * PLANNED / DISABLED RANKING CONTROLS (REQUIRED PLACEHOLDERS)
 * =========================================================
 */

function fw_si_render_rank_intent_strictness() {
  echo '<div style="opacity:.45;">';
  echo '<p><strong>' . esc_html__( 'Intent Match Strictness', 'searchus' ) . '</strong></p>';
  echo '<p>' . esc_html__( 'Minimum semantic match required for results.', 'searchus' ) . '</p>';
  echo '<em>' . esc_html__( 'Status: Planned', 'searchus' ) . '</em>';
  echo '</div>';
}

/**
 * =========================================================
 * HELPERS
 * =========================================================
 */

/**
 * Render a range slider with a gray vertical line and "Default" label at the default value position.
 * Marker position is set by JS so it aligns with the range input track (which does not span the full container).
 *
 * @param float  $min     Min attribute.
 * @param float  $max     Max attribute.
 * @param float  $step    Step attribute.
 * @param float  $value   Current value.
 * @param float  $default     Default value (marker position).
 * @param string $name        Input name attribute.
 * @param array  $input_attrs Optional attributes for the range input (e.g. [ 'disabled' => 'disabled' ]).
 */
function fw_si_render_slider_with_default_marker( $min, $max, $step, $value, $default, $name, $input_attrs = [] ) {
  $extra = '';
  foreach ( $input_attrs as $k => $v ) {
    if ( $v === true || $v === '1' ) {
      $extra .= ' ' . esc_attr( $k );
    } else {
      $extra .= ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
    }
  }
  ?>
  <div class="fw-si-slider-with-default" style="position:relative;max-width:420px;" data-min="<?php echo esc_attr( $min ); ?>" data-max="<?php echo esc_attr( $max ); ?>" data-default="<?php echo esc_attr( $default ); ?>">
    <span class="fw-si-slider-default-label" style="position:absolute;left:0;transform:translateX(-50%);top:-24px;font-size:10px;color:#888;white-space:nowrap;pointer-events:none;"><?php esc_html_e( 'Default', 'searchus' ); ?></span>
    <div class="fw-si-slider-default-marker" style="position:absolute;left:0;transform:translateX(-50%);top:-12px;height:16px;width:1px;background:#bbb;pointer-events:none;"></div>
    <div class="fw-si-slider-row" style="display:flex;align-items:center;gap:12px;margin-top:28px;">
      <input type="range" min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" step="<?php echo esc_attr( $step ); ?>" value="<?php echo esc_attr( $value ); ?>" name="<?php echo esc_attr( $name ); ?>" oninput="this.nextElementSibling.value = this.value" style="flex:1;min-width:0;position:relative;z-index:1;"
      <?php
      // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is built from esc_attr() keys/values in the loop above.
      echo $extra;
      ?>
      >
      <output style="min-width:3ch;flex-shrink:0;" class="fw-si-slider-output"><?php echo esc_html( $value ); ?></output>
    </div>
  </div>
  <?php
}