=== SearchUs AI – Site Search for WordPress and WooCommerce ===
Contributors: funnelwon
Tags: site search, wordpress search, woocommerce search, internal search, product search
Requires at least: 5.9
Tested up to: 7.1
Stable tag: 4.0.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Author: FunnelWon
Author URI: https://searchus.io

Site search for WordPress and WooCommerce — live AJAX predictive search, ranked results, product filters, Buy Now and Smart 404 recovery.

== Description ==

Replace WordPress’s default search with a powerful AI site search plugin for WordPress and WooCommerce. SearchUs helps visitors quickly find pages, posts, WooCommerce products, images, videos, PDFs, documents, audio, and other media with fast, relevance-ranked results.

SearchUs delivers a better search experience with Predictive Search as visitors type, SearchUs AI ranking for natural long-tail queries, customizable results, search intent, synonyms, Smart 404 recovery, and flexible search pages. WooCommerce shoppers can filter and sort products, select variations, and buy from search results—helping them find what they need faster with fewer clicks.

**Key Features**

**SearchUs AI**
Turn on Ranking → AI when you want contextual ranking on top of the lexical search that's already tuned. Keyword relevance, intent, synonyms, and ranking weights stay the foundation; AI helps natural queries (“wash my face,” “cancel noise on plane,” “leashes that stop dogs from pulling”) connect to the right products and guides even when shoppers don’t use catalog wording.

**Predictive Search (live AJAX search as you type)**
Results and word suggestions load live in a dropdown as visitors type, without reloading the page—in your theme’s header search, search icons, Search Embeds, and on the results page. Results are grouped into All, Images, and Shopping tabs; products show their image, price, and an Add to Cart or Buy Now button so shoppers can buy without leaving the page. Word suggestions come from your own index and include popular searches, with your own blocked words and a built-in offensive-word filter. A whole typing session counts as one search, suggesting words never counts, and pressing Enter or “See all results” continues to the full results page without counting twice. On the results page itself, the results update in place when visitors pause after a finished word (no dropdown covering them; each update counts as one search, like pressing Enter), and every dropdown offers “Search for …” so visitors always see how to run what they typed. Works with the keyboard and screen readers, and is off until you turn it on under Results → Predictive Search.

**Better WordPress Search**
Replace WordPress’s built-in search with fast, relevance-ranked site search across pages, posts, WooCommerce products, images, videos, PDFs, documents, audio, and other indexed content. Show results on a dedicated search page with tabs such as All, Products, Images, Videos, Documents, and Audio; choose list or grid layouts while keeping your site’s header and footer.

**WooCommerce Search Built for Shopping**
Turn product search into a shopping experience. Index your catalog, let customers filter by category, price, brand, color, size, and other attributes, and understand natural-language searches like “under $100”—on stores with products, those buying-intent price searches open the Shopping view by default with the price filter applied. Shoppers can sort products (Price low→high, high→low, or Newest), select color, size, and other options on variable products, and use Buy Now to cart or checkout without opening the product page first. Typed categories, colors, and sizes drive the filter drawer with live counts and smarter variation preselect. Map shopper language (for example “XXL” or “sneakers”) to real variation options and intent synonyms so the right products rank and preselect. Optional AI Assist can draft those synonym and variation-alias maps for you (separate from SearchUs AI ranking).

**Scoped Search Embeds**
Place search boxes anywhere with a shortcode and choose exactly what visitors can search—products, pages, posts, images, videos, documents, audio, selected categories, or your entire site. Ideal for shop pages, landing pages, and page builders.

**Search Analytics & Content Gaps**
See what visitors are searching for—including queries that return zero results—so you can improve your site instead of guessing. Spot missing products or pages to create, decide which synonym maps to add, and focus ranking and content work where shoppers actually look. Analytics are on by default, stay on your WordPress site and can be turned off any time.

**Search Intent & Synonyms**
Understand what visitors mean—not just what they type. Built-in intent and synonym matching help connect searches like “lead gen” with content about “lead generation.”

**“Did You Mean?” Suggestions**
Reduce failed searches by suggesting better terms when no matching results are found. Unmatched words can stay crossed out so shoppers see what didn’t match without hiding the rest of the results.

**Fully Customizable Search Ranking**
Control how results are ranked by adjusting the importance of titles, headings, content, URLs, media, products, pages, posts, and more. Promote your most important content to the top of search results. Optional SearchUs AI builds on those weights when you turn it on.

**Automatic Search Indexing**
Keep your search index up to date by automatically detecting content changes, crawling your sitemap, or performing a full site scan. Scheduled sale and price changes queue the product for refresh so sale pricing stays accurate in search.

**Promote Important Content**
Feature announcements, products, promotions, or key pages by inserting promoted results into search results.

**Secure & Reliable**
Protect your search experience with settings locking, plan-tier rate protection, and automated bot filtering to reduce abusive or junk search traffic.

**Built to Scale**
Whether your site has dozens of pages or hundreds of thousands of products, SearchUs scales with your content while keeping search fast, organized, and easy to use.

**Smart 404 Recovery**
Recover visitors before they leave by replacing dead-end 404 pages with relevant pages, posts, products, or media based on the requested URL.

**Options**

Use the SearchUs search results page, or keep your theme’s default WordPress search template while benefiting from SearchUs indexing and relevance ranking.

Choose which post types, products, and media types to index. Configure layouts, ranking, excerpts, results per page, Buy Now destination, excluded URLs, excluded page sections, and more from one settings area.

Requires PHP 7.4 or later.

After license activation, SearchUs securely communicates with the FunnelWon service for indexing, search queries, licensing, and plan usage. Free plans include a “Site Search by SearchUs.io” attribution link where applicable. Paid plans can remove attribution based on license level. SearchUs does not include third-party advertising or behavioral tracking.

== External services ==

This plugin connects to **FunnelWon SearchUs** (hosted API and account dashboard at https://searchus.io). Use of the service is subject to our Terms and Privacy (links below).

**When data is sent**

* **License activation / validation** – When you enter or refresh an API key (and on periodic checks the plugin performs).
* **Indexing** – When you run a full reindex, delta/index push, or auto-crawl sends content to build or update the remote index.
* **Visitor search** – After activation, each real visitor search counts toward the monthly search allowance (unless blocked locally as junk; see below). The service ranks a search when this site does not already have that result saved. A repeat search can be answered from the saved result on the site and still counts.
* **Predictive Search (if turned on)** – While a visitor types, the text typed so far is sent after a short pause to show preview results, with a random typing-session ID so the whole session counts as one search. The ID lives only in the open page (no cookie) and is not linked to the visitor. Word suggestions come from a word list the site downloads from the service after each index update; suggesting words sends nothing.
* **Usage and configuration** – When the admin loads usage, reindex eligibility, or optional cloud settings backup/sync features you use.
* **Attribution check (free plans)** – On free plans, the SearchUs service may load your site's public search results and Smart 404 pages to confirm the SearchUs attribution is shown and its link is followed.

**What is sent (summary)**

* Site URL, API key, plugin version, site identifier, and technical headers needed for authentication and plan routing.
* Content and metadata you enable for indexing (titles, body areas, headings, product fields, media alt text, filenames, etc.).
* Visitor **search query text**, including text typed into Predictive Search (not used for third-party advertising).
* Aggregated usage for quotas (e.g. query counts, indexed URL counts, reindex allowance).

**What stays on your server**

* **SearchUs analytics** (on by default, can be turned off) is stored in your WordPress database only.
* **Query guard** (`core/query-guard.php`) evaluates queries locally and **does not** send obvious bot/scanner probes to the API or third parties. Searches from crawlers, monitors and scripts (recognised by their user agent) are not sent or counted either.
* A **search result cache** (transients) may store a recent result on the site for speed. A later search for the same text can use that saved result. It still counts as a visitor search. The cache is not shared with advertisers.

**Legal**

* Terms of Service: https://searchus.io/tos/
* Privacy Policy: https://searchus.io/privacy/

For more detail, see the **Privacy** section below and the in-plugin FAQ.

== Privacy ==

**Licensing and API**

When the plugin contacts FunnelWon's (SearchUs) services—for **license validation**, **indexing**, **search results**, or **configuration sync**—it may send your **site URL**, **API key** (if you have entered one), **plugin version**, and other technical data needed to operate the service. Your site URL is used among other things to apply your plan and **allowed environments** (for example production, staging, and development URLs permitted under your license). **After you complete license activation**, indexing sends the content and metadata described in the plugin and settings (e.g. pages, posts, products). Each visitor search counts toward the monthly search allowance. Query text is sent when the site does not already have that result saved; a repeat answered from the saved result still counts. Before activation, those flows are not used for front-end `?s=` requests.

**Support (information you choose to share)**

If you contact support, we may ask you to share **diagnostic details** so we can reproduce issues and spot conflicts—for example your **hosting provider or environment**, **active WordPress theme** (name and version), and **list of active plugins**, often by pasting **Tools → Site Health → Info** from your admin. You decide what to send; we use it only to troubleshoot (including cache and plugin conflicts) and improve compatibility. Unless a future feature clearly discloses it and asks for consent, the plugin does **not** automatically upload your theme or full plugin list to us solely for support.

**What the plugin sends automatically (no separate ad or marketing profile)**

* **Site identity and licensing:** your site URL (and any staging/dev URLs your license allows), **API key** if you enter one, **plugin version**, and related technical fields so we can validate the license, apply plan limits, and route API requests.
* **Indexing:** text and metadata from the content types you enable (e.g. titles, excerpts, body areas, headings, product fields, image alt text, file names)—only what is needed to build and update the search index.
* **Search:** each **visitor search** counts toward the plan’s monthly search allowance once license activation is complete. The service ranks the search when the site does not already have that result saved. A repeat can be answered from the saved result on the site and still counts. Until an API key is stored after activation, front-end `?s=` search uses WordPress’s built-in search and is not sent to SearchUs. Queries are not used for third-party advertising.
* **In-plugin analytics (on by default, can be turned off in the Analytics tab):** aggregated search and click counts stored **on your WordPress site** in its database. No cookies are used and nothing personal is stored. This data is **not** sent to FunnelWon; it stays on your server and is used for the Analytics tab and popular search suggestions (both can be turned off).

**What we do not do**

* We do **not** sell your site URL, license details, index payloads, search queries, or support diagnostics to **third parties for advertising** or to build ad profiles.
* The plugin does **not** load third-party advertising or behavioral-tracking scripts for FunnelWon’s benefit.
* We do **not** automatically upload your theme name, plugin list, or Site Health dump—only what **you** choose to send if you contact support.

**Personal data (PII) in plain language**

SearchUs is **not** designed to collect visitor identities for marketing. However, **search queries** can contain anything a visitor types, and **indexed content** may include names, emails, or other data **you** published on the site—those flows are part of normal search and indexing, not a separate “PII harvesting” feature. If you are a **data controller** for your site’s visitors, you should describe SearchUs in **your** privacy policy (and comply with applicable law). FunnelWon’s own handling of data received through the service is described in our policies below.

**Terms of Service and Privacy Policy**

Use of the hosted SearchUs service is governed by our **Terms of Service** and **Privacy Policy** on the SearchSaaS dashboard site:

* **Terms of Service:** https://searchus.io/tos/
* **Privacy Policy:** https://searchus.io/privacy/

For retention, security, legal bases, subprocessors, and other details, see the Privacy Policy link above. That policy governs FunnelWon / SearchUs as the service provider; your site still needs its own policy where required. The Privacy Policy is also published at https://funnelwon.com/privacy/ for convenience.

== Third-party libraries ==

The plugin bundles **Driver.js** (https://github.com/kamranahmedse/driver.js) under the **MIT License** for the in-admin setup walkthrough. Source is included under `admin/vendor/driver/`.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` (for example `searchus/`) or install via Plugins → Add New.
2. Activate the plugin. Complete **free or paid license activation** in SearchUs settings (register or paste an API key). The plugin creates a Search page; **after activation**, search and indexing use the SearchUs API as described in Privacy and External services. Until activation, visitor `?s=` search stays on WordPress’s built-in search.
3. In the WordPress admin sidebar, open **SearchUs AI – Site Search for WordPress and WooCommerce** to lock settings, run a full reindex, and configure SERP, ranking, and Smart 404.
4. Run "Full site reindex" at least once so the index is built. After that, optional auto-crawl can keep it updated.

**Before the first successful reindex:** With license activation complete and SearchUs handling visitor search (the default), searches are counted toward the monthly allowance and ranked by SearchUs when the site does not already have a saved result. If nothing has been indexed yet, visitors often see **no results**—the plugin does **not** switch back to WordPress’s built-in search in that mode. Run a full reindex as soon as setup allows. If you need core WordPress search until indexing finishes, choose **WordPress Default Search Results** under Results → Design & UX in settings.

== Screenshots ==

1. Included content: choose post types and media for the index, plus URL/DOM exclusions and crawl-related options.
2. Search experience (SERP): search page layout, redirect, results per page, list or tile view, excerpts, and visitor-facing search UI.
3. Synonyms and intent detection: map phrases and intents so informal queries still match the right content.
4. Auto-crawl and reindex logs: see scheduled and automatic index updates after content changes.
5. Results page, list view: stacked results with titles, URLs, snippets, and thumbnails where available.
6. Results page, tile view: grid layout for a more visual browse of results.
7. Results page, Images tab: image-only results from indexed media (alt text, titles, filenames help relevance).
8. Results, image pop-up: larger preview of an image result without leaving search.
9. Results page, Videos tab: video results from indexed video content.
10. Results, video pop-up: in-place playback for a video result.
11. Results page, shopping tab: product-focused results when products are indexed (e.g. WooCommerce), respecting your ranking settings.
12. Predictive Search: word suggestions and live result previews (All, Images, Shopping tabs) in a dropdown as visitors type, with Add to Cart on products.

== Frequently Asked Questions ==

= Do I need to reindex? =

Yes. Run a full site reindex from the plugin admin (Plugin Settings → Reindex / crawl area) after activation and when you add or change a lot of content. Optional auto-crawl can then keep the index updated when you publish or update posts/pages.

**After your license is activated**, visitor search uses the SearchUs API (unless you chose **WordPress Default Search Results** under Results → Design & UX). **Until the first full reindex has completed**, many sites will show **empty search results**—that is expected, not a fallback to WordPress’s native search. Complete a full reindex to populate the service index; choose **WordPress Default Search Results** temporarily if you need the theme’s normal search while indexing is still running.

= Can I use my theme's search template? =

Yes. Under Results → Design & UX, choose "WordPress Default Search Results." **After license activation**, we still supply the results and ranking via the API; your theme controls the layout. Attribution may appear on the free tier per your license and API response.

= What is Smart 404? =

When a visitor hits a 404, the plugin can show "similar" results derived from the URL (e.g. missing product or page). Enable it under Smart 404s in settings.

= Does it work with WooCommerce? =

Yes. Enable the product post type for indexing under Crawl → Inclusion. Product caps and ranking multipliers are under Ranking. On the SearchUs SERP template, **Ecommerce → WooCommerce** controls Buy Now destination (checkout, cart, or off). Simple in-stock products show Buy Now. Variable products show option pickers (color, size, and other attributes) and Buy Now for the selected in-stock variation. Grouped products link via the product title. External/affiliate products can show a vendor buy link. Buy Now requires published WooCommerce Cart and/or Checkout pages. Stock and price refresh when results load. The same screen holds **Variant Option Aliases** (YAML map like Intent synonyms) so query language such as “extra extra large” maps to your attribute term slugs for variation preselect.

= What data is sent to SearchUs by FunnelWon? =

See **Privacy** and **External services**. In short: your **site URL**, **API key** (if any), **plugin version**, and data required for **indexing/search/API** are transmitted **after activation** as part of the service. **Theme, hosting, and plugin lists** are not sent automatically for support—you may be asked to provide those manually if you open a ticket. Junk scanner queries are blocked locally and are not sent.

= What are the minimum requirements? =

* WordPress 5.9 or higher (see “Tested up to” at the top of this readme).
* PHP 7.4 or higher (see header above).
* Outbound **HTTPS** connectivity from your server to FunnelWon’s SearchUs API for **license activation**, **indexing**, and **visitor search** once setup is complete.
* A modern hosting stack; `curl` or equivalent is used via WordPress HTTP APIs.

MySQL/MariaDB versions follow WordPress core requirements for your WordPress version.

= What does “Tested up to” mean? =

The **Tested up to** value in this readme is the latest WordPress release the authors have smoke-tested with this plugin version. Use a current, supported WordPress version on your site.

= Why do I need license activation for search and indexing? =

SearchUs is a **hosted search service**: indexing and ranked results run against FunnelWon’s API after a **free or paid** API key is stored. Until you finish activation, front-end search requests use WordPress’s default search so visitors are not routed through SearchUs for `?s=` results.

= Is this plugin a fork of another search plugin? =

No. **SearchUs by FunnelWon** is developed and maintained by FunnelWon. It is not a fork of any plugin or other third-party search plugins.

= Do you offer paid plans? What changes when I upgrade? =

This is **one plugin** with the same settings UI on every plan. Upgrading means a **FunnelWon / SearchUs license** with higher **service quotas**, for example:

* More **indexed URLs** (index cap on the API).
* Higher **monthly search queries**. On paid production sites, search keeps working past the monthly allowance: **search credits** are added automatically (up to a monthly limit per plan), and if credits are not being charged the SearchUs attribution shows until the month resets or you upgrade.
* More frequent **full reindexes** when your plan allows (the service returns allowance and retry timing in usage/API responses—not hidden timers in the plugin).
* **Attribution removal** on results while your paid site is within its allowance.

Ranking weights, intent, media extraction, SERP injections, reordering, and multi-user mode remain available in the plugin; the service applies your saved configuration when processing search and indexing. For plan comparison and pricing, see https://searchus.io/

= Where can I find documentation? =

Product and setup information are published on **FunnelWon** (see the Author link above). The in-plugin **FAQ** panel and settings descriptions explain individual controls. For WordPress.org installs, use the plugin’s support forum for general questions.

= Will it work with my theme? =

In most cases, yes. **After license activation**, the plugin adds a dedicated search page template and can redirect normal WordPress search (`?s=`) to it, or you can use **default WordPress search results** so your theme’s search template wraps our results (see Results → Design & UX). You may need minor CSS adjustments so the search page matches your theme. Themes that heavily override search or use unusual routing should be tested after installation.

= Where can I report bugs, request features, or get help? =

* **WordPress.org users:** use the plugin’s **Support** tab / forum on this listing.
* **License customers:** use the support channel provided with your SearchUs by FunnelWon subscription (see https://searchus.io).

When reporting issues, include WordPress version, PHP version, active theme, and (if asked) a paste of **Tools → Site Health → Info**—see the Privacy section.

== Changelog ==

= 4.0.0 =
* New: SearchUs AI - It's under Ranking → AI tab (default off). When on, Predictive Search and the results page send ai=true for AI ranking. SearchUs AI doesn’t replace the lexical search that's already fine-tuned—it builds on it. Keyword relevance, intent, synonyms, and ranking weights stay the foundation; AI adds contextual understanding so natural queries (“wash my face,” “cancel noise on plane,” “leashes that stop dogs from pulling”) connect to the right products and guides even when shoppers don’t use catalog wording. Results still come from your index—not generated copy—so you get the long-tail lift competitors promise from “AI search,” without the chatbot slop.
* Improved: Shopping **Sort** dropdown on products view (Price low→high / high→low / Newest).
* Improved: Buying-intent price searches (e.g. under $100) open the Shopping view by default on stores with products.
* Fixed: Related / upsell / cross-sell product blocks are no longer indexed as the product’s own keywords (needs crawl/reindex for affected products).
* Improved: Scheduled sale / price meta changes force-queue the product for index refresh.
* Improved: Shopping price sort with a pinned size/option uses that variation’s price.
* Improved: Broader size taxonomy recognition (pa_shoe-size and footwear/clothing/hat *-size) for Shopping Refine.
* Improved: GBP “pounds” vs mass handling in price natural-language parse; cheapest / price_asc helpers.

= 3.1.16 =
* Improved: Ranking → AI defaults to off. When on, the plugin sends ai=true so production hosts can use AI ranking.

= 3.1.15 =
* New: Ranking → AI tab (after Multipliers). Checkbox to turn AI ranking on or off for Predictive Search and the results page. Heading is now “Ranking Weights, Multipliers & AI”.

= 3.1.10 =
* Improved: On stores with products, buying-intent price searches such as "under $100" and "everything under $100" open the Shopping view by default.
* Fixed: Related, upsell, and cross-sell product blocks on WooCommerce product pages are no longer indexed as that product’s own keywords, so neighbor titles (for example HP on a Chromebook page) stop polluting search. Affected products need a crawl or reindex to refresh.
* Improved: When a scheduled sale starts or ends, or a product’s price / sale price / regular price changes, SearchUs force-queues that product so sale pricing updates correctly in the search results without waiting for unrelated text edits.

= 3.1.9 =
* Fixed: Opened-page search-term highlighting marks matching words in the main page content and no longer highlights theme header menus. No reindex required.
* New: SERP Frame Width modes — Full Width (default), Auto Width (match theme header/footer content width), and Custom Width (px or %).

= 3.1.8 =
* New: SERP Frame Width under Results → Design & UX. Set a centered max width (px or %) for the SearchUs results block so your theme’s page background can show as side gutters. Empty stays full width.
* New: Highlight Search Terms settings now live under Results → Design & UX (below Text Direction) instead of a separate Highlight tab.
* Improved: Admin labels — main tab Results (was SERP), section Search Results Experience, first sub-tab Design & UX (was Layout).

= 3.1.7 =
* Improved: Spelling help is clearer. “No results for …” appears in red above the results heading; unmatched words stay crossed out on spelling and partial fixes; words the spelling fix replaced are crossed out in the search box until you edit them. Predictive Search uses the same order and crosses out unmatched words on the query being shown.
* New: Short words under Intent → Words. SearchUs can keep catalog two-letter words (TV, HP, sizes), you can Keep or Ignore your own list, and changing the list asks for a reindex so older pages match.
* New: Optional Internal Backlink Text (inbound) under Ranking. When on, words from links that open a page help that page rank for those words after a full reindex.
* Improved: Curly quotes, inch marks, and similar punctuation match normal typing. No reindex required.
* Improved: On WooCommerce stores, products are indexed from a fresh install without an extra content-types save. Price, stock, and option changes are sent even when the product text did not change.
* Improved: Product and media titles keep hyphens and model spelling as stored (USB-C, Zip-Off).
* Improved: Shopping filters follow typed categories, colors, and sizes more accurately; the drawer shows live counts, “All …” options, filters-only browsing, and a prompt if you close with unapplied edits. Variant aliases also drive which filters get checked.
* Improved: Add to Cart / Buy Now preselect follows the drawer and typed options together (including paired color-by-category), so the wrong shade is not chosen via aliases.
* Improved: Suggest More for synonyms and variant aliases; color starter lists include your store’s colors and editable built-in color words.
* Improved: Settings Lock no longer blocks plan, URL allowance, or environment updates from SearchUs.
* Improved: The first save of search settings (and short words / aliases / synonyms) pushes them to SearchUs, not only later saves.
* Improved: After a full reindex, the completion summary can show the URL count from the job when the service sends it.
* More automated junk probes are ignored and are not counted.

= 3.1.6 =
* Improved: Smarter spelling help. Misspelled searches show results for the corrected words, with up to three "Did you mean" suggestions that always have results.
* Improved: A word that matches nothing is crossed out instead of hiding the other results.
* Improved: Pages load with fewer database queries and less memory.
* Improved: The search page loads faster when it's opened without a search.
* Updated: The bundled PDF reader libraries.

= 3.1.5 =
* Improved: Repeat searches load faster.
* Improved: On servers without the pdftotext tool, PDF indexing no longer tries it for every PDF.

= 3.1.4 =
* Improved: Search uses less of your server. Search boxes send visitors straight to the results page instead of through a redirect.
* Improved: Crawlers, monitors and scripts that request a search results page get a short page right away instead of a full results page. Their searches were already not counted.
* Improved: Smart 404 no longer searches for missing addresses made only of scanner words (such as /admin/login or /api/config), and more scanner and spam patterns in searches are ignored, so they don't count toward your plan.

= 3.1.3 =
* Improved: SearchUs displays consistently across more themes, on the results page and in Predictive Search.
* Improved: If SearchUs search is unavailable due to lack of payment or not following the Terms of Service, visitors get WordPress's built-in search instead of an error message.
* Changed: Predictive Search counts up to 4 result previews within 30 seconds as one search, and going on to the results page isn't counted again.

= 3.1.2 =
* Improved: protection against bot and automated traffic adding to search usage and search credit charges.
* Changed: predictive search counts up to 8 result previews within 60 seconds as one search.

= 3.1.1 =
* Fixed: searching from the results page (Enter, "Search for …", a suggested word, results per page, product filters) and from Search Embed boxes dropped any extra settings in your search page's address (for example ?lang=fr), which could open the wrong page.

= 3.1.0 =
* New: Update Results as You Type for the search box on your results page. When visitors pause after a finished word, the results refresh on the page without a reload and without a dropdown covering them. Each update counts as one search, the same as pressing Enter. This is now the default for the results page (Results → Predictive Search → On the Results Page).
* Sites set to Word Suggestions Only on the results page switch to Update Results as You Type once, and see a notice in the admin. To switch back, change Results → Predictive Search → On the Results Page.
* While results update as visitors type, the browser keeps one history entry per search session, so Back returns to the results they started from. Product filters reset when the search changes, as they do when pressing Enter. The Smart 404 recovery page keeps word suggestions only.
* Every Predictive Search dropdown now starts with "Search for …", so visitors always see how to run what they typed. It also replaces the "No results" message in result previews.
* Phones: after a pause, the keyboard closes so results are visible: 1 second after a finished word, 2 seconds after a partial word or a delete, and 3 seconds after a space so visitors can keep typing. Pressing keys such as Shift counts as still typing. Tapping the search box brings the keyboard back; tapping a tab or a suggested word doesn't. Tapping outside closes the dropdown.
* Analytics now separates results-page searches visitors ran by pressing Enter from those that updated as they typed, with matching filters and summary cards.
* Account sign-up in the plugin: if you already entered your code at searchus.io, a note under the code box explains how to copy your API key from searchus.io.
* New: Activating on a public domain that isn't connected to SearchUs yet now proves you control the site. The plugin publishes a short verification code that SearchUs checks automatically. Local and staging sites skip this, and sites already connected aren't asked again. If the check fails, the plugin explains why; fix it and click Activate again, or upload the code as a plain-text file to /.well-known/searchus-verify.txt.
* The account sign-up box is more compact, with "Or register at searchus.io" next to the Register button.
* Predictive Search: searches are limited to 100 characters, and each visitor address can start up to 20 new result-preview sessions a minute (typing within a session doesn't count). Past that, the dropdown shows "Predictive results are paused. Press Enter to search." Pressing Enter still searches.
* Fixed: "Exit Setup Forever" in the setup walkthrough didn't stick while settings were locked.
* Fixed: with Multi-User Mode off, another administrator's earlier editing session could stop you from unlocking and editing settings.

= 3.0.0 =
* New: Predictive Search. Suggestions and result previews appear while visitors type in your header and navigation search (including search icons and mobile menus) by default. Other search boxes on the page and each Search Embed can be set to Off, Word suggestions only, or Full, and the results-page box has its own setting. Turn it on under Results → Predictive Search.
* Word suggestions come from your own index, finish partly typed words, and never count as searches. Optional popular searches suggest what other visitors searched for.
* Result previews show All, Images, and Shopping tabs. Products show image, price, and an Add to Cart or Buy Now button with its own destination setting. Shopping previews put products that match the color and size you typed ahead of partial matches.
* “See all results” stays visible while the preview list scrolls, with a fade when more results are below.
* A typing session counts as one search (up to 8 previews within 60 seconds; typing past that starts a new counted search). Continuing to the results page with Enter or “See all results” is not counted again.
* Choose how many results and how many word suggestions appear, and what the results-page search box shows.
* Blocked words and a built-in offensive-word filter keep unwanted suggestions out of the dropdown. Search results are never filtered.
* Analytics shows Predictive Search sessions, dropdown click rate, and how many sessions went on to the results page.
* Works with the keyboard and screen readers; buttons are sized for phones.
* Searches from crawlers, monitors and scripts are no longer sent to the service or counted, and searches made only of very common words (such as “and” or “the”) are not counted.
* Free plans can now tune ranking: page, post, product and media multipliers, the homepage boost, and intent settings all apply on every plan.
* On free plans that are over the monthly search allowance, the Predictive Search credit appears above the search box instead of at the bottom of the dropdown.
* External and affiliate products show their own buy button, using the button text you set.
* Unpublishing, making private, trashing, or deleting an item removes it from search right away, including searches visitors already made.
* Republishing an unpublished item puts it back in search immediately, even when the content did not change.
* Background indexing finishes while Settings Lock is on.
* Pages stay in the crawl queue, marked “Sent – waiting for confirmation”, until the service confirms they are indexed.
* New or republished pages show up in searches that were already cached.
* Reordering and injection rules apply when the search contains every word of the rule (synonyms count). When several rules match, the one matching the most words wins.
* A full reindex keeps running in the background after you leave the settings page, then refreshes cached searches.
* New: All Tab Results under Results → Design & UX. Choose which types appear in the All tab (pages, posts, products, images, PDFs, documents, videos, audio) and the most of each type it shows.
* The All tab can mix results by relevance (Display by score) or show one block per type in an order you drag or set with the arrow buttons (Display by group).
* Media files are no longer mixed into the All tab by default; they stay in their own Images, Videos, Documents and Audio tabs, which always show every match.
* When nothing ticked matches but another tab has results, the All tab links to them (for example “No pages found. See 12 images”) instead of showing an empty page.
* All Tab Results also apply to Smart 404 suggestions and to your theme’s search page. Your previous Max Results Per Type values carry over.
* Predictive Search can use the results page’s All tab settings (“Same as results page”, on by default) or its own types, order and maximums.
* Removed the Result Grouping checkbox; Display by group replaces it.

= 2.0.21 =
* Improved Setup Walkthrough

= 2.0.20 =
* Improved Setup Walkthrough

= 2.0.19 =
* Expanded EAN, GTIN, ISBN and UPC Support

= 2.0.18 =
* Improved SKU indexing and results

= 2.0.17 =
* More automated junk probes are ignored and are not counted.

= 2.0.16 =
* Optimized to improve performance and reduce resources

= 2.0.15 =
* Background indexing confirms a page index only after it has been stored in the API. If that does not finish, the page is sent again.
* Publishing, updating, or removing a page still updates search right away.

= 2.0.14 =
* Unlock Settings recovers after the settings page session has expired.

= 2.0.13 =
* Analytics records each visitor search that counts toward the monthly allowance.
* More automated junk probes are ignored and are not counted.
* All plans were updated to provide more searches and queries.

= 2.0.12 =
* Improved account creation flow; After you create an account in the plugin, enter the 6-digit code from your email on that same screen to verify. Your API key is then filled in so you can activate.

= 2.0.11 =
* Search Embeds can now limit results by category, tag, and other taxonomies — not just post type — so a shop or docs search box stays in its own section of the site. Run a full reindex after updating.

= 2.0.10 =
* Ranking multipliers now scale the search score (e.g. Posts 0.5 = half as relevant). 0 still hides that type.
* Added a Page multiplier so pages can be suppressed or boosted the same way.

= 2.0.9 =
* Declare compatibility with WordPress 7.1 (Tested up to).

= 2.0.8 =
* Point dashboard, attribution, and upgrade links to searchus.io.

= 2.0.7 =
* Improved phrase synonyms: multi-word queries like "search ads" match the longest synonym phrase (e.g. ppc) instead of a single ambiguous token (e.g. search → seo).

= 2.0.6 =
* Restore “SearchUs AI – Site Search for WordPress and WooCommerce.”

= 2.0.5 =
* Plugin Check naming updates.

= 2.0.4 =
* Show the API plan-cap reindex summary dialog before reload, with Crawl Inclusion and upgrade actions.

= 2.0.3 =
* Let the SearchUs API apply plan URL limits to full reindexes, then show how many eligible URLs were stored or excluded by the API plan cap.
* Add Crawl > Inclusion guidance when an index reaches its API plan limit, so site owners can prioritize content and media without plugin-side plan enforcement.

= 2.0.2 =
* Fix mobile SERP product/image grids overflowing the viewport (fixed 225px tracks). Tiles now use fluid two-column columns that fit theme content width without horizontal scrolling.

= 2.0.1 =
* Admin sidebar menu label shortened to “SearchUs” (full plugin name unchanged on the Plugins screen and WordPress.org).

= 2.0.0 =
* Search Embeds (Results → Search Embeds): create named shortcodes that limit search to pages, posts, products (optional WooCommerce categories), and/or media types that match your crawl settings (Images, PDFs, Documents, videos, audio, embeds). Custom name, shortcode ID, placeholder, and button label; paste into pages, posts, or builders via [searchus_search scope="your-id"].
* Scoped results page: embeds send visitors to SearchUs results with clear “search is limited to…” context and matching tabs/filters for that scope (products-only, media-only, etc.).
* Product filter drawer (WooCommerce): on Shopping tab or products-only embeds, open Filters for categories, min/max price ($0 allowed; high ceiling for expensive catalogs), brands (store brands + brand attributes when both exist), color, and size systems (clothing, footwear, hats) so shoe sizes aren’t mixed with apparel.
* Shareable filter URLs: applied filters stay in the address bar and survive pagination; reopening the drawer keeps your current selections.
* Natural-language price in the query: phrases like “under $100” or “between 200 and 500” are recognized, cleaned from the keyword query, and applied as product price filters (with chips on the results for active constraints).
* Variable products on SERP: color/size (and related) pickers with in-stock awareness and two-way filtering, plus Buy Now for the selected variation.
* Ecommerce variant option aliases (separate from intent synonyms): map shopper language (e.g. sizes/colors people type) to real WooCommerce variation options; starter pack included and editable under Ecommerce.
* Intent synonyms vs. catalog aliases cleanly split: Suggest Assist helps with either store intent synonyms or variation aliases—not a single mixed map—so language expansion and variation matching stay distinct.
* AI Assist for Intent synonyms and Ecommerce variant aliases: with one click, Suggest can draft shopper-language mappings for you—so searches like “sneakers” or “XXL” connect to the right content and variation options without hand-building every alias. Free licensed sites include a monthly assist budget; paid plans are unlimited.

= 1.0.4 =
* SERP Background default is solid white; optional “Transparent / match theme background” shows the theme behind the results.

= 1.0.3 =
* Update Shopping tab result tiles to match Images, Videos, and other grid tile styling (card borders, rounded corners, square thumbs).

= 1.0.2 =
* Updated plugin description on WordPress.org.

= 1.0.1 =
* Fix license activation on hosted staging/preview URLs (Kinsta, WP.com staging, and similar).
* Fix activation verify URL on sites using plain permalinks (uses /fw-si-v-{token}/ path instead of ?page_id=).

= 1.0.0 =
* Initial release: SERP page template, redirect, Smart 404, intent/synonyms, ranking and media controls in admin, "Did you mean?", crawl/reindex, URL and DOM exclusions, settings lock, optional local rate limits and junk-query guard. PHP 7.4+ supported via polyfills.
* WordPress.org compliance: all plugin settings available on every plan; plan limits (indexed URLs, monthly queries, reindex allowance, attribution) enforced by the SearchUs API only. Readme and External services documentation updated accordingly.

== Upgrade Notice ==

= 4.0.0 =
New SearchUs AI. Optional Ranking → AI (off by default). Price searches open Shopping on stores. Related/upsell text no longer pollutes product keywords — run a crawl/reindex for affected products. Sale and price changes refresh the index promptly.

= 3.1.10 =
Price searches like “under $100” open Shopping on stores; related products on a product page no longer muddy that product’s search keywords (reindex/crawl to refresh); scheduled sale and price changes update search promptly.

= 3.1.9 =
Opened-page highlights use main content, not header menus. SERP Frame Width adds Full / Auto / Custom. Existing custom px/% keep working. No reindex required.

= 3.1.8 =
Optional SERP Frame Width for theme gutters. Results tab and Design & UX; Highlight under Design & UX. No reindex required.

= 3.1.7 =
Short words (TV, HP, sizes), clearer spelling help, better Shopping filters and variant matching, Changing short words or Internal Backlink Text needs a reindex.

= 3.1.6 =
Smarter spelling help, and faster page loading. No reindex required.

= 3.1.5 =
Repeat searches load faster. No reindex required.

= 3.1.4 =
Search uses less of the WordPress server resources and improved blocking of bot crawlers. No reindex required.

= 3.1.3 =
Theme compatibility improvements and a WordPress search fallback.

= 3.1.2 =
Improved protection against bot and automated traffic adding to search usage, and predictive search now counts up to 8 previews within 60 seconds as one search.

= 3.1.0 =
The results-page search box now updates results as visitors type (each update counts as one search). No reindex required.

= 3.0.0 =
Adds Predictive Search: live AJAX search that shows suggestions and results in a dropdown as visitors type, without reloading the page. Off until you turn it on under Results → Predictive Search. No reindex required.

= 2.0.12 =
After creating an account in the plugin, enter the 6-digit email code on that screen to verify. No reindex required.

= 2.0.11 =
Search Embeds can now limit results by category, tag, and other taxonomies — not just post type. Run a full reindex after updating.

= 2.0.10 =
Blog post, page, and product multipliers now change result order. After updating, save Ranking → Multipliers (only if you change a value). No reindex required.

= 2.0.9 =
Declares Tested up to WordPress 7.1 so the Plugins screen no longer shows “not tested with your current version.”

= 2.0.8 =
Dashboard and attribution links now use searchus.io.

= 2.0.7 =
Improved phrase synonyms for clearer intent matching on multi-word searches.

= 2.0.6 =
Restore “SearchUs AI – Site Search for WordPress and WooCommerce.”

= 2.0.5 =
Plugin Check naming updates.

= 2.0.4 =
Shows the plan-cap reindex summary with Crawl Inclusion guidance before the admin page reloads.

= 2.0.3 =
Improves large-site reindex handling and clearly reports API plan-cap results with Crawl inclusion guidance.

= 2.0.2 =
Fixes mobile search result grids so product and media tiles fit the screen without sideways scrolling.

= 2.0.1 =
Shortens the WordPress admin sidebar menu to “SearchUs.”

= 2.0.0 =
Major ecommerce and embed release: Search Embeds shortcodes, product filter drawer, natural-language price filters, variation pickers & option aliases.

= 1.0.4 =
SERP Background paints solid white by default; use Transparent / match theme if you want the theme background to show through.

= 1.0.3 =
Updates Shopping tab tile styling to match Images and other grid SERP layouts.

= 1.0.2 =
Updated plugin description on WordPress.org.

= 1.0.1 =
Fixes license activation on Kinsta and other staging preview hosts, and on sites with plain permalinks. Update, then re-save your license in SearchUs settings if activation failed before.

= 1.0.0 =
First public release. Complete free or paid license activation in SearchUs settings, then run a full reindex so indexing and visitor search use the API.
