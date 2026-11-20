/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Highlight search terms on SERP / Predictive / Embeds, and optionally on the opened page (same tab).
 */
(function () {
	'use strict';

	var cfg = window.fwSiTermHighlight;
	function flagOn(v) {
		return v === 1 || v === true || v === '1';
	}
	if (!cfg || !flagOn(cfg.resultsEnabled)) {
		return;
	}

	var MARK_CLASS = 'fw-si-term-hl';
	var STORAGE_KEY = String(cfg.storageKey || 'fw_si_term_hl');
	var PAGE_ENABLED = flagOn(cfg.pageEnabled);
	var ON_404 = flagOn(cfg.on404);
	var MATCH_QUERY = cfg.matchQuery === undefined ? true : flagOn(cfg.matchQuery);
	var MATCH_SYNONYMS = flagOn(cfg.matchSynonyms);
	if (!MATCH_QUERY && !MATCH_SYNONYMS) {
		MATCH_QUERY = true;
	}
	var stopSet = {};
	var expansion = (MATCH_SYNONYMS && cfg.expansion && typeof cfg.expansion === 'object') ? cfg.expansion : {};
	(cfg.stopWords || []).forEach(function (w) {
		stopSet[String(w).toLowerCase()] = true;
	});

	var SERP_SELECTORS = [
		'.fw-si-serp-result-title',
		'.fw-si-excerpt .fw-si-text',
		'.fw-si-excerpt',
		'.fw-si-search-embed__title',
		'.fw-si-search-embed__excerpt'
	].join(',');

	var LIVE_SELECTORS = '.fw-si-live__title, .fw-si-live__snippet, .fw-si-live__text .fw-si-live__title';

	// Prefer main/body content. Blocksy (and similar) put header menus in article.entry-content
	// before #main — querySelector('article .entry-content') would wrongly target the header.
	var PAGE_ROOT_SELECTORS = [
		'main .entry-content',
		'#main .entry-content',
		'[role="main"] .entry-content',
		'main article .entry-content',
		'#main article .entry-content',
		'main article',
		'#main article',
		'[role="main"] article',
		'article .entry-content',
		'.entry-content',
		'.post-content',
		'.page-content',
		'.mkd-content-inner',
		'.mkd-content',
		'.site-content',
		'#content',
		'#primary',
		'#main',
		'main',
		'[role="main"]',
		'article'
	];

	var EXCLUDE = 'script, style, noscript, textarea, input, select, button, [role="button"], [contenteditable], [hidden], [aria-hidden="true"], mark.' + MARK_CLASS;
	// Opened-page only: never paint chrome (header menus, footer, nav) even if root is wide.
	var PAGE_EXCLUDE = EXCLUDE + ', header, footer, nav, #header, #footer, [role="banner"], [role="navigation"], [role="contentinfo"]';

	/**
	 * True when text sits on a button surface (native button, role=button, or link styled as a button).
	 * Plain anchor text links are not treated as buttons.
	 */
	function isInsideButtonSurface(el) {
		if (!el || !el.closest) {
			return false;
		}
		if (el.closest('button, [role="button"], input[type="submit"], input[type="button"], input[type="reset"]')) {
			return true;
		}
		// Common WP / builder / theme button links (not regular content links).
		if (el.closest('.wp-block-button__link, .wp-element-button, .elementor-button, .mkd-btn, .et_pb_button, .btn, a.button')) {
			return true;
		}
		var a = el.closest('a');
		if (!a) {
			return false;
		}
		var cls = typeof a.className === 'string' ? a.className : (a.getAttribute && a.getAttribute('class')) || '';
		if (!cls) {
			return false;
		}
		var tokens = cls.toLowerCase().split(/\s+/);
		var i;
		for (i = 0; i < tokens.length; i++) {
			var t = tokens[i];
			if (!t) {
				continue;
			}
			if (t === 'button' || t === 'btn') {
				return true;
			}
			// elementor-button, wp-block-button__link, mkd-btn, btn-primary, cta-button, etc.
			if (t.indexOf('button') !== -1 || /(^|-)btn($|-)/.test(t)) {
				return true;
			}
		}
		return false;
	}

	function escapeRegex(text) {
		return String(text).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	}

	function normalizePlural(word) {
		var w = String(word).toLowerCase();
		var block = {
			business: 1, success: 1, process: 1, analysis: 1,
			glass: 1, class: 1, access: 1, status: 1,
			news: 1, series: 1, species: 1
		};
		if (block[w] || w.length < 4) {
			return w;
		}
		if (/ies$/.test(w)) {
			return w.slice(0, -3) + 'y';
		}
		if (/sses$/.test(w)) {
			return w.slice(0, -2);
		}
		if (/(xes|ches|shes)$/.test(w)) {
			return w.slice(0, -2);
		}
		if (/s$/.test(w) && !/ss$/.test(w) && !/us$/.test(w) && !/is$/.test(w)) {
			return w.slice(0, -1);
		}
		return w;
	}

	function wordForms(word) {
		var raw = String(word || '').toLowerCase().trim();
		if (!raw) {
			return [];
		}
		// Keep multi-word synonym phrases intact for phrase highlighting.
		if (/\s/.test(raw)) {
			var cleaned = raw.replace(/[^\p{L}\p{N}\s]+/gu, ' ').replace(/\s+/g, ' ').trim();
			return cleaned ? [cleaned] : [];
		}
		var w = raw.replace(/[^\p{L}\p{N}]+/gu, '');
		if (!w) {
			return [];
		}
		var forms = [w];
		var stem = normalizePlural(w);
		if (stem && forms.indexOf(stem) === -1) {
			forms.push(stem);
		}
		var base = stem || w;
		if (base.length >= 3) {
			var plural;
			if (/y$/.test(base) && base.length > 3 && !/[aeiou]y$/.test(base)) {
				plural = base.slice(0, -1) + 'ies';
			} else if (/(s|x|z|ch|sh)$/.test(base)) {
				plural = base + 'es';
			} else {
				plural = base + 's';
			}
			if (forms.indexOf(plural) === -1) {
				forms.push(plural);
			}
		}
		return forms;
	}

	function tokensFromQuery(query) {
		var q = String(query || '').trim();
		if (!q) {
			return [];
		}
		var seen = {};
		var out = [];
		function add(t, allowShort) {
			t = String(t || '').toLowerCase().trim();
			if (!t || seen[t] || stopSet[t]) {
				return;
			}
			if (t.length < 2 || (!allowShort && t.length < 4)) {
				return;
			}
			seen[t] = true;
			out.push(t);
		}
		q.toLowerCase().split(/\s+/).forEach(function (raw) {
			var w = raw.replace(/[^\p{L}\p{N}]+/gu, '');
			if (!w || stopSet[w]) {
				return;
			}
			wordForms(w).forEach(function (form) {
				if (MATCH_QUERY) {
					add(form, true);
				}
				if (!MATCH_SYNONYMS) {
					return;
				}
				var group = expansion[form];
				if (group && group.length) {
					group.forEach(function (g) {
						wordForms(g).forEach(function (gf) {
							add(gf, false);
						});
					});
				}
			});
		});
		out.sort(function (a, b) {
			return b.length - a.length;
		});
		return out;
	}

	function currentTokens(overrideQuery) {
		if (overrideQuery != null && String(overrideQuery).trim() !== '') {
			return tokensFromQuery(overrideQuery);
		}
		if (cfg.tokens && cfg.tokens.length) {
			return cfg.tokens.slice();
		}
		return tokensFromQuery(cfg.appliedQuery || '');
	}

	function clearMarks(root) {
		if (!root) {
			return;
		}
		var marks = root.querySelectorAll('mark.' + MARK_CLASS);
		var i;
		for (i = 0; i < marks.length; i++) {
			var mark = marks[i];
			var text = document.createTextNode(mark.textContent || '');
			if (mark.parentNode) {
				mark.parentNode.replaceChild(text, mark);
			}
		}
		if (root.normalize) {
			root.normalize();
		}
	}

	function highlightRoot(root, tokens, excludeSel) {
		if (!root || !tokens || !tokens.length) {
			return;
		}
		var skip = excludeSel || EXCLUDE;
		var pattern;
		try {
			pattern = new RegExp('\\b(?:' + tokens.map(escapeRegex).join('|') + ')\\b', 'gi');
		} catch (e) {
			return;
		}

		var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
			acceptNode: function (node) {
				if (!node.nodeValue || !String(node.nodeValue).trim()) {
					return NodeFilter.FILTER_REJECT;
				}
				var parent = node.parentElement;
				if (!parent || parent.closest(skip) || isInsideButtonSurface(parent)) {
					return NodeFilter.FILTER_REJECT;
				}
				return NodeFilter.FILTER_ACCEPT;
			}
		});

		var nodes = [];
		while (walker.nextNode()) {
			nodes.push(walker.currentNode);
		}

		nodes.forEach(function (node) {
			var text = node.nodeValue;
			var matches = text.match(pattern);
			if (!matches) {
				return;
			}
			pattern.lastIndex = 0;
			var frag = document.createDocumentFragment();
			var last = 0;
			var m;
			while ((m = pattern.exec(text)) !== null) {
				if (m.index > last) {
					frag.appendChild(document.createTextNode(text.slice(last, m.index)));
				}
				var mark = document.createElement('mark');
				mark.className = MARK_CLASS;
				mark.textContent = m[0];
				frag.appendChild(mark);
				last = m.index + m[0].length;
			}
			if (last < text.length) {
				frag.appendChild(document.createTextNode(text.slice(last)));
			}
			if (node.parentNode) {
				node.parentNode.replaceChild(frag, node);
			}
		});
	}

	function highlightIn(selector, tokens, scope) {
		var root = scope || document;
		var nodes = root.querySelectorAll(selector);
		var i;
		for (i = 0; i < nodes.length; i++) {
			clearMarks(nodes[i]);
			highlightRoot(nodes[i], tokens);
		}
	}

	function isPageChrome(el) {
		if (!el || !el.closest) {
			return true;
		}
		if (el.closest('header, footer, #header, #footer, [role="banner"], [role="contentinfo"], nav, [role="navigation"]')) {
			return true;
		}
		// Blocksy custom header/footer/hook posts reuse article.entry-content outside main.
		if (el.closest('[data-block^="header:"], [data-block^="footer:"]')) {
			return true;
		}
		if (el.closest('[data-block^="hook:"]') && !el.closest('main, #main, [role="main"]')) {
			return true;
		}
		return false;
	}

	function pageContentRoot() {
		var i;
		var j;
		var nodes;
		var el;
		for (i = 0; i < PAGE_ROOT_SELECTORS.length; i++) {
			nodes = document.querySelectorAll(PAGE_ROOT_SELECTORS[i]);
			for (j = 0; j < nodes.length; j++) {
				el = nodes[j];
				if (el && !isPageChrome(el)) {
					return el;
				}
			}
		}
		return null;
	}

	function normalizeUrl(href) {
		try {
			var u = new URL(href, window.location.href);
			u.hash = '';
			return u.href;
		} catch (e) {
			return String(href || '').split('#')[0];
		}
	}

	function readHandoff() {
		try {
			var raw = sessionStorage.getItem(STORAGE_KEY);
			if (!raw) {
				return null;
			}
			var data = JSON.parse(raw);
			if (!data || !data.url || !data.terms || !data.terms.length) {
				return null;
			}
			return data;
		} catch (e) {
			return null;
		}
	}

	function writeHandoff(url, terms) {
		if (!PAGE_ENABLED || !terms || !terms.length) {
			return;
		}
		try {
			sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
				url: normalizeUrl(url),
				terms: terms,
				ts: Date.now()
			}));
		} catch (e) { /* private mode */ }
	}

	function clearHandoff() {
		try {
			sessionStorage.removeItem(STORAGE_KEY);
		} catch (e) { /* ignore */ }
	}

	function applyPageHighlight() {
		if (!PAGE_ENABLED || ON_404) {
			return;
		}
		var data = readHandoff();
		if (!data) {
			return;
		}
		var here = normalizeUrl(window.location.href);
		if (data.url !== here) {
			// Landed on a different content URL — drop the handoff.
			clearHandoff();
			return;
		}
		var root = pageContentRoot();
		if (!root) {
			return;
		}
		clearMarks(root);
		highlightRoot(root, data.terms, PAGE_EXCLUDE);
	}

	function isResultLink(el) {
		if (!el || el.tagName !== 'A') {
			return false;
		}
		if (el.closest('.fw-si-live-overlay, .fw-si-live, .fw-si-serp-results, .fw-si-search-embed')) {
			if (el.classList.contains('fw-si-live__result') || el.classList.contains('fw-si-live__all') ||
				el.closest('.fw-si-serp-result-title, .fw-si-serp-result-thumb, .fw-si-search-embed__title') ||
				el.classList.contains('fw-si-serp-result-thumb')) {
				return true;
			}
			// Title link inside result article.
			if (el.closest('article[class*="fw-si-serp-result"]')) {
				return true;
			}
		}
		return false;
	}

	function onClickCapture(e) {
		if (!PAGE_ENABLED || e.defaultPrevented) {
			return;
		}
		// Same-tab only: skip new-tab modifiers / non-primary button.
		if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
			return;
		}
		var a = e.target && e.target.closest ? e.target.closest('a') : null;
		if (!isResultLink(a) || !a.href) {
			return;
		}
		if (a.target === '_blank') {
			return;
		}
		var tokens = currentTokens();
		if (!tokens.length) {
			return;
		}
		writeHandoff(a.href, tokens);
	}

	function highlightResults(tokens) {
		if (ON_404) {
			return;
		}
		highlightIn(SERP_SELECTORS, tokens);
		highlightIn(LIVE_SELECTORS, tokens);
	}

	function refreshFromQuery(query) {
		var tokens = tokensFromQuery(query);
		cfg.tokens = tokens;
		cfg.appliedQuery = query;
		highlightResults(tokens);
	}

	// Predictive / instant SERP: re-highlight after dropdown or results update.
	function observeLive() {
		var scheduled = null;
		var applying = false;
		function schedule() {
			if (applying) {
				return;
			}
			if (scheduled) {
				clearTimeout(scheduled);
			}
			scheduled = setTimeout(function () {
				scheduled = null;
				// Prefer the query results are for (spelling / PHP applied), not the raw typed box.
				var q = '';
				var panel = document.querySelector('.fw-si-live[data-fw-si-spell-suggestion], .fw-si-live');
				if (panel && panel.getAttribute('data-fw-si-spell-suggestion')) {
					q = panel.getAttribute('data-fw-si-spell-suggestion');
				}
				if (!q && cfg.appliedQuery) {
					q = cfg.appliedQuery;
				}
				if (!q) {
					var input = document.querySelector('#fw-si-serp-search-input, .fw-si-live__input');
					if (input && input.value) {
						q = input.value;
					}
				}
				if (!q) {
					return;
				}
				var next = tokensFromQuery(q);
				var prev = (cfg.tokens || []).join('\0');
				var nextKey = next.join('\0');
				// Same tokens already marked — skip (avoids MutationObserver loops wiping marks).
				if (prev === nextKey && document.querySelector('mark.' + MARK_CLASS)) {
					return;
				}
				applying = true;
				try {
					refreshFromQuery(q);
				} finally {
					setTimeout(function () { applying = false; }, 0);
				}
			}, 120);
		}

		var roots = [];
		var serp = document.querySelector('.fw-si-serp-results, .fw-si-serp-main');
		if (serp) {
			roots.push(serp);
		}
		document.addEventListener('fw-si-live-rendered', schedule);
		document.addEventListener('fw-si-serp-updated', schedule);

		var obs = new MutationObserver(schedule);
		roots.forEach(function (r) {
			obs.observe(r, { childList: true, subtree: true });
		});
		// Live panel is created later — watch body for it once.
		var bodyObs = new MutationObserver(function () {
			var panel = document.querySelector('.fw-si-live__body, .fw-si-live');
			if (panel && roots.indexOf(panel) === -1) {
				roots.push(panel);
				obs.observe(panel, { childList: true, subtree: true });
			}
		});
		bodyObs.observe(document.body, { childList: true, subtree: true });
	}

	function start() {
		if (!ON_404) {
			highlightResults(currentTokens());
			observeLive();
		}
		document.addEventListener('click', onClickCapture, true);
		if (PAGE_ENABLED) {
			applyPageHighlight();
			window.addEventListener('pageshow', function (ev) {
				// bfcache restore already has marks; still re-check URL match.
				if (ev.persisted) {
					applyPageHighlight();
				}
			});
		}

		// Expose for live-search integration.
		window.fwSiTermHighlightApi = {
			refreshFromQuery: refreshFromQuery,
			tokensFromQuery: tokensFromQuery,
			highlightResults: highlightResults
		};
	}

	// Defer so wp_add_inline_script (applied query/tokens) can run after this file.
	function boot() {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', function () {
				setTimeout(start, 0);
			}, { once: true });
		} else {
			setTimeout(start, 0);
		}
	}
	boot();
})();
