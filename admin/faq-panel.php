<?php
/**
 * In-admin FAQs for SearchUs AI – Site Search for WordPress and WooCommerce (Plugin Settings → FAQs).
 *
 * @package SearchUs_by_FunnelWon
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Echo the FAQs sub-tab panel (anchors use prefix fw-si-faq- for deep links).
 */
function fw_si_render_faq_tab_panel(): void {
	?>
	<div class="fw-si-subtab-panel drawer-sub-sub-tab" data-subtab="plugin-settings-faq" style="display:none;">
		<div class="fw-si-faq" id="fw-si-faq-root">
			<h3 class="fw-si-faq-title"><?php esc_html_e( 'FAQs', 'searchus' ); ?></h3>
			<p class="fw-si-faq-walkthrough">
				<a href="#" id="fw-si-restart-settings-tour"><?php esc_html_e( 'Explanatory walkthrough', 'searchus' ); ?></a>
			</p>
			<p class="description">
				<?php esc_html_e( 'Quick answers about SearchUs AI – Site Search for WordPress and WooCommerce (SearchUs AI). Use the links below to jump to a topic. The walkthrough above restarts the in-admin settings tour (unlock settings first if prompted).', 'searchus' ); ?>
			</p>

			<nav class="fw-si-faq-toc" aria-label="<?php esc_attr_e( 'FAQ topics', 'searchus' ); ?>">
				<ul>
					<li><a href="#fw-si-faq-lock-save"><?php esc_html_e( 'Lock, Save & Editing', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-serp"><?php esc_html_e( 'Search on Your Site (Results & Layout)', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-crawl"><?php esc_html_e( 'What Gets Indexed (Crawl)', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-index-reindex"><?php esc_html_e( 'Index Engine, Auto-Crawl & Full Reindex', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-ranking-intent"><?php esc_html_e( 'Ranking & Intent', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-smart404"><?php esc_html_e( 'Smart 404 Recovery', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-analytics"><?php esc_html_e( 'Analytics', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-privacy-indexing"><?php esc_html_e( 'Privacy & How Indexing Works', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-plugin-settings"><?php esc_html_e( 'Subscription, Cache & Reset', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-pinning"><?php esc_html_e( 'Reordering & Injections', 'searchus' ); ?></a></li>
					<li><a href="#fw-si-faq-ineligible-not-indexed"><?php esc_html_e( 'Ineligible / Not Indexed URLs', 'searchus' ); ?></a></li>
				</ul>
			</nav>

			<div class="fw-si-faq-section" id="fw-si-faq-lock-save">
				<h4><?php esc_html_e( 'Lock, Save & Editing', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Settings are locked by default so they are read-only until you click Unlock Settings. After editing, use Save Changes at the bottom of the page — nothing applies until you save.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Multi-User Mode (under Plugin Settings → Multi-User Mode) can show other admins when someone already has an editing session, so you avoid stepping on each other’s work.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-serp">
				<h4><?php esc_html_e( 'Search on Your Site (Results → Design & UX)', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Under Search Results Experience (Results), you choose whether visitors use WordPress’s default search or SearchUs. If you use SearchUs, you can choose how results are presented — for example your theme’s search template or SearchUs’s results experience.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'After your license is activated, SearchUs visitor search uses the API. Until your first full reindex has finished successfully, search may show no matches—this is expected. Run a full reindex from the plugin settings. If you need WordPress’s normal search behavior until indexing completes, select “WordPress Default Search Results” under Results → Design & UX.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'When the SearchUs SERP template is active, you can configure layout options such as list vs. tile view, pagination, excerpts, vertical tabs (for example All vs. media-focused views where enabled), grouping, and how many results appear per type.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'With WooCommerce active and products indexed, Ecommerce → WooCommerce controls Buy Now destination (checkout, cart, or off). Simple in-stock products show Buy Now. Variable products show option pickers (color, size, and other attributes) so shoppers can select an in-stock variation and buy from the results. Grouped products use the product title link; external products can show a vendor buy link. Buy Now requires published WooCommerce Cart and/or Checkout pages. Stock and price refresh when a results page includes those products.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Under Ecommerce → WooCommerce you can also define Variant Option Aliases (same format as Intent synonyms) so search phrases like “extra extra large” or “5 bedroom” preselect the matching variation option slug on product result cards. That map does not replace Intent synonyms used for ranking.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'If WordPress default search is selected, SearchUs still uses your index for matching in many setups, but SERP-only features (layout, pagination, grouping, and main search analytics) stay inactive until you switch to the SearchUs SERP template where those options apply.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-crawl">
				<h4><?php esc_html_e( 'What Gets Indexed (Crawl)', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'The Crawl tab controls Inclusion (which post types, pages, products, media, and other content are eligible) and Exclusion (paths, rules, and markup to strip before indexing). Stop words and short words live under Intent → Words. Only included, non-excluded content is sent for indexing.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Changes here affect what is sent on future crawls and reindexes — they do not replace a full reindex by themselves if you need the whole index rebuilt.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-index-reindex">
				<h4><?php esc_html_e( 'Index Engine, Auto-Crawl & Full Reindex', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'The Index Engine area (crawl drawer on the main settings screen) has a primary control: Enable Crawling / Disable Crawling. When crawling is enabled, SearchUs processes content changes in batches in the background on a scheduled interval (about one minute in normal mode, or faster when fast crawl mode is on). When crawling is disabled, automatic queue processing stops until you turn it back on.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Expand the Index Engine drawer to see Auto-Crawl logs (recent per-item activity) and All Index Logs (auto-crawl plus full reindex events, plus usage context on the All tab).', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Full reindex is a separate control (Reindex). It rebuilds the entire search index from your site. Large sites may take a while. How often you can run a full reindex depends on your SearchUs plan—the service enforces allowance and may return a retry time in usage or API responses; the plugin does not use hidden local timers to block reindex. After major changes (for example large synonym updates), a reindex is often recommended so the live index matches your settings.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-ranking-intent">
				<h4><?php esc_html_e( 'Ranking & Intent', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Ranking weights, multipliers, and intent options are configured in the plugin on every plan. The SearchUs service applies your saved settings when scoring results. Plan limits (indexed URLs, monthly queries, reindexes) are enforced on the service, not by hiding these admin screens.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Synonyms live under Intent → Synonyms. Stop words and short words (TV, HP, keep/ignore) live under Intent → Words. After you change synonyms or short words, the plugin may recommend a reindex so results stay consistent.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-smart404">
				<h4><?php esc_html_e( 'Smart 404 Recovery', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'When enabled, visitors who hit a broken URL can see helpful search-style results instead of an empty 404, using your SearchUs index. You configure Smart 404s under their own tab; behavior respects your overall search and SERP choices where applicable.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Analytics includes a view focused on traffic that came through Smart 404 recovery, separate from main site search analytics. Smart 404 analytics recording uses its own toggle under Smart 404 settings and can collect recovery metrics even when your theme’s search template is used instead of the SearchUs SERP.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-analytics">
				<h4><?php esc_html_e( 'Analytics', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Main search analytics record each visitor search that counts toward the monthly allowance, including when the theme search template is used. Turn recording on under Analytics. A repeat search answered from the saved result on this site still counts.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'You can turn main search recording on or off, choose retention for aggregated data, and decide whether Smart 404 recovery searches are mixed into the main analytics view. Personal data such as IP addresses or logged-in user IDs is not stored — only query text and aggregated counts.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-privacy-indexing">
				<h4><?php esc_html_e( 'Privacy & How Indexing Works', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'SearchUs builds your search index through the hosted service: your site sends allowlisted content for indexing, and the service stores the index used for ranking. After license activation, each visitor search counts toward the monthly search allowance (not a public web search engine). The service ranks a search when this site does not already have that result saved. A repeat can be answered from the saved result here and still counts. Optional analytics, if enabled, stay in your WordPress database. Junk scanner-style queries are blocked locally and are not counted.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Exactly which fields are sent depends on your Crawl and SERP settings. Use Exclusion rules and plan limits to control scope.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-plugin-settings">
				<h4><?php esc_html_e( 'Subscription, Cache & Reset', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Manage Subscription opens your SearchUs account to change plan or billing. Deactivate removes the license from this site.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Where available, Download / Upload configuration sends an allowlisted snapshot of settings to the SearchUs API for backup or restoring another environment. After you change options and Save, upload again if you want the cloud copy to match the site.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Search Cache: clear cached query results after large content or settings changes if something looks stale; Pre-Cache warms common queries where supported. The table near those actions is a read-only view of what is cached.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Reset to Defaults restores many plugin options but does not delete your index, crawl queue, synonym lists, inclusion/exclusion rules, or your search results page configuration.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-pinning">
				<h4><?php esc_html_e( 'Reordering & Injections', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'Under Results → Reordering and Results → Injections you configure organic order rules and promoted (injection) results for the “All” tab when the SearchUs SERP template is active. Smart 404 recovery can use the same rules. Theme-only search templates do not apply these SERP-only features.', 'searchus' ); ?></p>
			</div>

			<div class="fw-si-faq-section" id="fw-si-faq-ineligible-not-indexed">
				<h4><?php esc_html_e( 'Ineligible / Not Indexed URLs', 'searchus' ); ?></h4>
				<p><?php esc_html_e( 'The Usage line compares how many URLs WordPress considers eligible for indexing to how many documents SearchUs currently stores. The difference is often much larger than “URLs SearchUs refused one by one,” because a full reindex sends up to your plan cap plus an oversend buffer (extra candidates so SearchUs can fill the cap when some items have no searchable text; the buffer is sized so most sites can be evaluated in one run).', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'We describe the remainder as “likely due to your plan’s index cap” because the largest share is usually URLs that were not part of that send batch yet — not a separate error for every row. When you are at or near your cap, a few items may be reported as ineligible (see below); the plugin can adjust the headline count so you are not pushed to upgrade over documents that do not count toward your index.', 'searchus' ); ?></p>
				<p><?php esc_html_e( 'Full reindex sends up to your cap plus oversend in a fixed order: published posts and pages (newest first by date), then media to fill remaining send slots. That batch stays the same until something changes (new publishes, exclusions, or settings). When SearchUs reports an ineligible count in the index response, we subtract it. Until then, when you have more eligible URLs than your cap but the stored index count is still below the cap, we subtract that shortfall (empty slots) so a nearly-full index is not double-counted as “not indexed.” When the index is already full at the cap but a few sent URLs are still ineligible, SearchUs should report them; a future version may keep a local list so those IDs are not resent.', 'searchus' ); ?></p>
				<p><strong><?php esc_html_e( 'Why a URL might be ineligible (not stored, not billed)', 'searchus' ); ?></strong></p>
				<ul style="list-style:disc;margin-left:1.25em;">
					<li><?php esc_html_e( 'No searchable tokens after normalization — for example very short titles or alt text, or filenames that do not yield letter/number tokens the indexer can use.', 'searchus' ); ?></li>
					<li><?php esc_html_e( 'Plan index cap and batch ordering — SearchUs keeps up to your document limit; lower-priority items in the same batch (often media after posts/pages) may not be stored once the cap is filled.', 'searchus' ); ?></li>
					<li><?php esc_html_e( 'Not sent on the last full reindex — eligible URLs beyond cap plus oversend are not evaluated in that run; they stay off-index until you raise the cap or change what is eligible.', 'searchus' ); ?></li>
					<li><?php esc_html_e( 'Crawl / URL rules — excluded paths or rules mean WordPress does not treat those URLs as eligible, or they are skipped before send.', 'searchus' ); ?></li>
					<li><?php esc_html_e( 'Stale snapshot — after large changes, run a fresh reindex and refresh usage so counts align.', 'searchus' ); ?></li>
				</ul>
			</div>

		</div>
	</div>
	<?php
}

/**
 * Admin deep link: Plugin Settings → FAQs → Ineligible / not indexed URLs.
 *
 * @return string
 */
function fw_si_get_faq_ineligible_not_indexed_url(): string {
	return admin_url( 'admin.php?page=searchus#fw-si-faq-ineligible-not-indexed' );
}
