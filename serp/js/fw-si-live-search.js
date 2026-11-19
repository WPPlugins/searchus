/**
 * SearchUs live search (B.20). ES5.
 *
 * Visible theme search boxes and Search Embeds get a dropdown attached under the box itself.
 * Search icons (and boxes that are hidden or off-screen when focused) open an overlay with its
 * own input. The results-page box gets an inline dropdown whose contents follow the
 * "On the results page" setting.
 *
 * Words: matched against the site word list (no searches counted).
 * Previews: after a pause, one request per settled query; one typing session = one search.
 */
(function () {
	'use strict';

	var cfg = window.fwSiLive;
	if (!cfg || !cfg.ajaxUrl || !document.querySelector) {
		return;
	}
	var T = cfg.i18n || {};
	/** Predictive Search level: off | words (word suggestions only) | full (suggestions and previews); '' when unknown. */
	function levelOf(v) {
		return v === 'off' || v === 'words' || v === 'full' ? v : '';
	}
	var HEADER_LEVEL = levelOf(cfg.headerLevel) || 'full';
	var BODY_LEVEL = levelOf(cfg.bodyLevel) || 'off';
	var HEADER_SELECTOR = String(cfg.headerSelector || '').replace(/^\s+|\s+$/g, '');
	// A box focused this soon after a click in the header (e.g. a search icon opening a popup elsewhere in the page) is header search.
	var HEADER_CLICK_MS = 2500;
	// wp_localize_script sends numbers as strings, and "0" is truthy.
	var ON_SERP = parseInt(cfg.onSerp, 10) === 1;
	var ANALYTICS = parseInt(cfg.analytics, 10) === 1;
	var MIN_WORD_CHARS = 3;
	var MIN_PREVIEW_CHARS = 3;
	var PREVIEW_PAUSE_MS = 500;
	// Only one word left: a short pause still skips letters typed in quick succession ("blu" while typing "blue").
	var SURE_PAUSE_MS = 150;
	// With no clear word yet, show the top suggestion's results after this long without typing.
	var HOLD_FALLBACK_MS = 3000;
	// Phones: close the keyboard only after typing pauses. A space or backspace often
	// already has results cached, and dismissing on that keystroke cuts off the next letter.
	var KEYBOARD_IDLE_MS = 1000;
	// Mid-word (results are for a completed word), or just deleted: more edits are likely.
	var KEYBOARD_PARTIAL_MS = 2000;
	// Ends in a space: the next word is on its way.
	var KEYBOARD_SPACE_MS = 3000;
	var MAX_SUGGESTIONS = Math.max(1, Math.min(8, parseInt(cfg.suggestCount, 10) || 4));
	// One letter into a later word ("red s"): only past searches are suggested, at most this many.
	var MAX_EARLY_PHRASES = 3;

	/* ---------- word list ---------- */

	var words = null; // { mode: 'local'|'server', rows: [], phrases: [], partial: only the most common words }
	var wordsLoading = false;
	var wordsWaiters = [];

	function loadWords(done) {
		if (words) { done(); return; }
		wordsWaiters.push(done);
		if (wordsLoading) { return; }
		wordsLoading = true;
		var storeKey = 'fwSiLiveWords:' + (cfg.wordsUrl.split('v=')[1] || '');
		try {
			var stored = window.localStorage && window.localStorage.getItem(storeKey);
			if (stored) {
				words = JSON.parse(stored);
				flushWaiters();
				return;
			}
		} catch (e) {}
		request(cfg.wordsUrl, function (data) {
			if (data && data.mode === 'local') {
				words = { mode: 'local', rows: data.words || [], phrases: data.phrases || [], scopes: data.scopes || null, partial: !!data.partial };
				try {
					clearOldWordStores();
					window.localStorage.setItem(storeKey, JSON.stringify(words));
				} catch (e) {}
			} else {
				words = { mode: 'server', rows: [], phrases: [] };
			}
			flushWaiters();
		}, function () {
			words = { mode: 'server', rows: [], phrases: [] };
			flushWaiters();
		});
	}

	function clearOldWordStores() {
		var ls = window.localStorage;
		for (var i = ls.length - 1; i >= 0; i--) {
			var k = ls.key(i);
			if (k && k.indexOf('fwSiLiveWords:') === 0) { ls.removeItem(k); }
		}
	}

	function flushWaiters() {
		wordsLoading = false;
		var list = wordsWaiters;
		wordsWaiters = [];
		for (var i = 0; i < list.length; i++) { list[i](); }
	}

	function fold(s) {
		s = String(s || '').toLowerCase();
		if (s.normalize) {
			s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').normalize('NFC');
		}
		return s.replace(/\u03c2/g, '\u03c3');
	}

	var COLS = { page: 2, post: 3, product: 4, media: 5, other: 6 };
	// Per-box count columns (limited Search Embeds) follow the type columns.
	var SCOPE_COL0 = 7;

	/**
	 * How a box limits suggestions: { cols } type columns (no limits, or a word list without box columns),
	 * { col } its own count column, or { none: true } a limited box the word list has no column for.
	 */
	function scopeLimit(scope, cols) {
		var keys = cfg.scopeKeys || {};
		if (!cols || !cols.length) { return { cols: [] }; }
		if (!words || !words.scopes || !scope || !keys[scope]) { return { cols: cols }; }
		for (var i = 0; i < words.scopes.length; i++) {
			if (words.scopes[i] === keys[scope]) { return { col: SCOPE_COL0 + i, colIndex: i }; }
		}
		return { none: true };
	}

	function rowInScope(row, limit) {
		if (limit.col) { return row[limit.col] > 0; }
		var cols = limit.cols;
		if (!cols || !cols.length) { return true; }
		for (var i = 0; i < cols.length; i++) {
			if (row[COLS[cols[i]]] > 0) { return true; }
		}
		return false;
	}

	/** A past search in a limited box: every word of it exists inside the box's limits (checked by the server). */
	function phraseInScope(phrase, limit) {
		if (!limit.col) { return true; }
		var allowed = phrase[2] || [];
		for (var i = 0; i < allowed.length; i++) {
			if (allowed[i] === limit.colIndex) { return true; }
		}
		return false;
	}

	/** Enough typed to suggest words: 3 letters, or 2 when it is a later word. */
	function wordKeyReady(typed) {
		var parts = typed.replace(/\s+/g, ' ').replace(/^\s+/, '').toLowerCase().split(' ');
		var key = fold(parts.pop());
		return key.length >= MIN_WORD_CHARS || (parts.length > 0 && key.length >= 2);
	}

	/** Suggestions for typed text: past searches first, then word completions of the last word. */
	function localSuggestions(typed, live) {
		var clean = typed.replace(/\s+/g, ' ').replace(/^\s+/, '');
		var lower = clean.toLowerCase();
		var parts = lower.split(' ');
		var last = parts.pop();
		var lead = parts.length ? parts.join(' ') + ' ' : '';
		var key = fold(last);
		var out = [];
		var seen = {};
		var limit = scopeLimit(live.scope, live.cols);
		var early = !wordKeyReady(typed);
		if (limit.none || (early && !(key.length && lead.length > MIN_WORD_CHARS))) { return out; }
		var phraseMax = early ? Math.min(MAX_EARLY_PHRASES, MAX_SUGGESTIONS) : MAX_SUGGESTIONS;
		var i;
		for (i = 0; i < words.phrases.length && out.length < phraseMax; i++) {
			var p = String(words.phrases[i][0]);
			if (p.indexOf(lower) === 0 && p !== lower && !seen[p] && phraseInScope(words.phrases[i], limit)) {
				seen[p] = 1;
				out.push(p);
			}
		}
		out.phrases = out.length;
		if (early) { return out; }
		// Short numbers ("size 10") are never index words; only 3+ digits may be a SKU being typed.
		if (/^\d{1,2}$/.test(key)) { return out; }
		for (i = 0; i < words.rows.length && out.length < MAX_SUGGESTIONS; i++) {
			var row = words.rows[i];
			var w = String(row[0]);
			if (w.indexOf(key) !== 0 || w === key || !rowInScope(row, limit)) { continue; }
			var s = lead + (row[1] ? String(row[1]) : w);
			if (!seen[s]) {
				seen[s] = 1;
				out.push(s);
			}
		}
		return out;
	}

	/**
	 * The last word can only become one site word ("shoe" -> shoes), so results need no typing pause.
	 * Needs the full word list: with only the most common words, a rarer longer word may exist.
	 */
	function oneWordLeft(q, live) {
		if (!words || words.mode !== 'local' || words.partial || !words.rows.length) { return false; }
		var key = fold(q.toLowerCase().split(' ').pop());
		var limit = scopeLimit(live.scope, live.cols);
		if (key.length < MIN_PREVIEW_CHARS || limit.none) { return false; }
		var found = 0;
		var i;
		for (i = 0; i < words.rows.length; i++) {
			if (String(words.rows[i][0]).indexOf(key) === 0 && rowInScope(words.rows[i], limit) && ++found > 1) { return false; }
		}
		if (found === 1) { return true; }
		// Stored words are singular ("shoes" is kept as "shoe"): a typed plural with nothing longer is a whole word.
		var bases = {};
		bases[key.replace(/ies$/, 'y')] = 1;
		bases[key.replace(/es$/, '')] = 1;
		bases[key.replace(/s$/, '')] = 1;
		delete bases[key];
		for (i = 0; i < words.rows.length; i++) {
			if (bases[String(words.rows[i][0])] && rowInScope(words.rows[i], limit)) { return true; }
		}
		return false;
	}

	/** Some word in the browser list starts with the last typed word (in scope). */
	function knownStart(v, live) {
		var key = fold(v.toLowerCase().split(' ').pop());
		var limit = scopeLimit(live.scope, live.cols);
		for (var i = 0; i < words.rows.length; i++) {
			if (String(words.rows[i][0]).indexOf(key) === 0 && rowInScope(words.rows[i], limit)) { return true; }
		}
		return false;
	}

	var stopSet = {};
	(function () {
		var list = cfg.stopWords || [];
		for (var i = 0; i < list.length; i++) { stopSet[String(list[i]).toLowerCase()] = 1; }
	})();

	function onlyStopWords(q) {
		var parts = q.toLowerCase().split(/\s+/);
		for (var i = 0; i < parts.length; i++) {
			if (parts[i] !== '' && !stopSet[parts[i]]) { return false; }
		}
		return true;
	}

	/* ---------- network ---------- */

	function request(url, ok, fail) {
		var xhr = new XMLHttpRequest();
		xhr.open('GET', url, true);
		// Live preview must never reuse a stale GET from disk/bfcache after the index changes.
		try { xhr.setRequestHeader('Cache-Control', 'no-cache'); } catch (eHdr) {}
		try { xhr.setRequestHeader('Pragma', 'no-cache'); } catch (ePragma) {}
		xhr.onreadystatechange = function () {
			if (xhr.readyState !== 4) { return; }
			if (xhr.status >= 200 && xhr.status < 300) {
				var data = null;
				try { data = JSON.parse(xhr.responseText); } catch (e) {}
				if (data && data.success) { ok(data.data); return; }
			}
			if (fail && xhr.status !== 0) { fail(); }
		};
		xhr.send();
		return xhr;
	}

	function qs(params) {
		var out = [];
		for (var k in params) {
			if (Object.prototype.hasOwnProperty.call(params, k) && params[k] !== '' && params[k] !== null) {
				out.push(encodeURIComponent(k) + '=' + encodeURIComponent(params[k]));
			}
		}
		return out.join('&');
	}

	function trimQ(s) {
		return String(s || '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
	}

	/**
	 * The address the results page form submits for q: its own fields in order (view, results per page,
	 * scope) with q as the search. A GET form drops the action's query string, so only the path is kept.
	 */
	function serpFormUrl(form, q) {
		var action = (form.getAttribute('action') || window.location.pathname).split('#')[0].split('?')[0];
		var parts = [];
		var els = form.elements;
		for (var i = 0; i < els.length; i++) {
			var el = els[i];
			if (!el.name || el.disabled || (el.type !== 'hidden' && el.name !== 's')) { continue; }
			parts.push(encodeURIComponent(el.name) + '=' + encodeURIComponent(el.name === 's' ? q : el.value));
		}
		return action + '?' + parts.join('&');
	}

	/**
	 * The last word is still being typed: it starts a longer site word and isn't a word itself ("red sho").
	 * A space after it, a number, or a word the site doesn't have (a typo) counts as finished.
	 */
	function wordUnfinished(raw, live) {
		if (/\s$/.test(raw)) { return false; }
		var key = fold(trimQ(raw).toLowerCase().split(' ').pop());
		if (key === '' || /^\d/.test(key)) { return false; }
		var bases = {};
		bases[key] = 1;
		// Stored words are singular ("shoes" is kept as "shoe").
		bases[key.replace(/ies$/, 'y')] = 1;
		bases[key.replace(/es$/, '')] = 1;
		bases[key.replace(/s$/, '')] = 1;
		var longer = false;
		var i;
		if (words && words.mode === 'local' && words.rows.length) {
			var limit = scopeLimit(live.scope, live.cols);
			if (limit.none) { return false; }
			for (i = 0; i < words.rows.length; i++) {
				var w = String(words.rows[i][0]);
				if (!rowInScope(words.rows[i], limit)) { continue; }
				if (bases[w]) { return false; }
				if (w.indexOf(key) === 0) { longer = true; }
			}
			return longer;
		}
		// Server word list: the completions it sent for this text.
		var list = live.suggestions || [];
		for (i = 0; i < list.length; i++) {
			var last = fold(trimQ(list[i]).toLowerCase().split(' ').pop());
			if (bases[last]) { return false; }
			if (last.indexOf(key) === 0) { longer = true; }
		}
		return longer;
	}

	/**
	 * Tell Analytics how a typing session ended (click | abandon | cart | cartend). The server already knows
	 * what was searched; sessions that continue to the results page are recorded there, so they send nothing.
	 */
	function sendSessionEnd(session, outcome, url, product) {
		if (!ANALYTICS || !session || !outcome) { return; }
		var body = qs({ action: 'fw_si_live_end', session: session, outcome: outcome, url: url || '', product: product || '' });
		if (navigator.sendBeacon) {
			try {
				if (navigator.sendBeacon(cfg.ajaxUrl, new Blob([body], { type: 'application/x-www-form-urlencoded' }))) { return; }
			} catch (e) {}
		}
		var xhr = new XMLHttpRequest();
		xhr.open('POST', cfg.ajaxUrl, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
		xhr.send(body);
	}

	function newSessionId() {
		var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		var out = '';
		var buf = null;
		if (window.crypto && window.crypto.getRandomValues) {
			buf = new Uint8Array(20);
			window.crypto.getRandomValues(buf);
		}
		for (var i = 0; i < 20; i++) {
			out += chars.charAt((buf ? buf[i] : Math.floor(Math.random() * 256)) % chars.length);
		}
		return out;
	}

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function fmt(str, val) {
		return String(str || '').replace('%s', val);
	}

	/** Translated sentence with markup in place of %s: the text is escaped, the given HTML is not. */
	function fmtHtml(str, html) {
		var parts = String(str || '%s').split('%s');
		return esc(parts.shift()) + html + esc(parts.join('%s'));
	}

	/** What was typed with the words that match nothing crossed out ("red <del>ferari</del>"). */
	function droppedHtml(typed, dropped) {
		var gone = {};
		var i;
		for (i = 0; i < dropped.length; i++) { gone[String(dropped[i]).toLowerCase()] = 1; }
		var words = trimQ(typed).split(' ');
		var out = [];
		for (i = 0; i < words.length; i++) {
			out.push(gone[words[i].toLowerCase()]
				? '<del class="fw-si-live__dropped">' + esc(words[i]) + '</del><span class="screen-reader-text"> ' + esc(T.noResultsWord || '(no results)') + '</span>'
				: esc(words[i]));
		}
		return out.join(' ');
	}

	/** "A", "A or B", "A, B or C" from link HTML, with the translated patterns (%1$s, %2$s, %3$s). */
	function orList(links) {
		if (links.length < 2) { return links[0] || ''; }
		var pattern = esc(links.length === 2 ? (T.orTwo || '%1$s or %2$s') : (T.orThree || '%1$s, %2$s or %3$s'));
		return pattern.replace(/%([1-3])\$s/g, function (m, n) { return links[n - 1] || ''; });
	}

	/** Media opens on the results page (its tab) with the media viewer already showing that file. */
	function mediaUrl(r, tabs) {
		for (var i = 0; i < tabs.length; i++) {
			if (tabs[i].id === r.view && tabs[i].see_all_url) {
				var base = tabs[i].see_all_url;
				return base + (base.indexOf('?') === -1 ? '?' : '&') + 'fw_media=' + encodeURIComponent(r.id);
			}
		}
		return r.url;
	}

	function resultRow(r, tabs) {
		var isProduct = r.kind === 'product';
		var meta = isProduct && !r.in_stock ? '<em class="fw-si-live__oos">' + esc(T.outOfStock) + '</em>' : '';
		var href = r.kind === 'media' && r.view ? mediaUrl(r, tabs || []) : r.url;
		var thumb = r.image
			? '<img class="fw-si-live__thumb" src="' + esc(r.image) + '" alt="" loading="lazy" />'
			: '<span class="fw-si-live__thumb fw-si-live__thumb--empty"></span>';
		var matrix = isProduct && r.var_matrix && r.var_matrix.variations && r.var_matrix.variations.length
			? r.var_matrix
			: null;
		var varsHtml = matrix ? varFieldsHtml(matrix) : '';
		var actions = isProduct ? productActions(r, !!matrix) : '';
		if (!actions && !varsHtml) {
			return '<li><a class="fw-si-live__item fw-si-live__result" href="' + esc(href) + '">' +
				thumb +
				'<span class="fw-si-live__text"><span class="fw-si-live__title">' + esc(r.title) + '</span>' +
				(meta ? '<span class="fw-si-live__meta">' + meta + '</span>' : '') + '</span></a></li>';
		}
		// Thumb | (title + vars under it) so dropdowns sit tight under the title, not below the whole thumb row.
		var main = '<div class="fw-si-live__product-main">' +
			'<a class="fw-si-live__thumb-link" href="' + esc(href) + '" tabindex="-1" aria-hidden="true">' + thumb + '</a>' +
			'<div class="fw-si-live__product-col">' +
			'<a class="fw-si-live__item fw-si-live__result" href="' + esc(href) + '"><span class="fw-si-live__title">' + esc(r.title) + '</span></a>' +
			(meta ? '<span class="fw-si-live__meta">' + meta + '</span>' : '') +
			varsHtml +
			'</div></div>';
		var attrs = matrix ? ' class="fw-si-live__row--product" data-fw-si-live-variable="1" data-fw-si-variations="' + esc(JSON.stringify(matrix)) + '"' : ' class="fw-si-live__row--product"';
		return '<li' + attrs + '>' + main + (actions ? '<div class="fw-si-live__actions">' + actions + '</div>' : '') + '</li>';
	}

	function withPrice(label, r) {
		return r.price ? label + ' ' + r.price : label;
	}

	/** Option text: "Color: Red" so the closed select needs no external label. */
	function varOptionLabel(attrLabel, valueLabel) {
		var a = String(attrLabel || '').replace(/^\s+|\s+$/g, '');
		var v = String(valueLabel || '').replace(/^\s+|\s+$/g, '');
		if (!a) { return v; }
		if (!v) { return a; }
		return a + ': ' + v;
	}

	/** Compact Color / Size selects under the title (same matrix as the results page). */
	function varFieldsHtml(matrix) {
		var attrs = matrix.attributes || [];
		var vars = matrix.variations || [];
		var pre = matrix.preselect || {};
		var optionsByAttr = {};
		var i, j, key, slug, labs, attrLabel;
		for (i = 0; i < vars.length; i++) {
			if (!vars[i] || !vars[i].attrs) { continue; }
			labs = vars[i].labels || {};
			for (key in vars[i].attrs) {
				if (!Object.prototype.hasOwnProperty.call(vars[i].attrs, key)) { continue; }
				slug = String(vars[i].attrs[key] || '');
				if (!slug) { continue; }
				if (!optionsByAttr[key]) { optionsByAttr[key] = {}; }
				if (!optionsByAttr[key][slug]) {
					optionsByAttr[key][slug] = labs[key] ? String(labs[key]) : slug;
				}
			}
		}
		var html = '<div class="fw-si-live__vars">';
		for (i = 0; i < attrs.length; i++) {
			key = attrs[i] && attrs[i].key ? String(attrs[i].key) : '';
			if (!key || !optionsByAttr[key]) { continue; }
			attrLabel = attrs[i].label ? String(attrs[i].label) : key;
			var selected = pre[key] ? String(pre[key]) : '';
			var pid = matrix.product_id || 0;
			var fieldId = 'fw-si-live-var-' + pid + '-' + key.replace(/[^a-zA-Z0-9_-]/g, '');
			var placeholder = fmt(T.selectAttr || 'Select %s', attrLabel);
			html += '<label class="fw-si-live__var" for="' + esc(fieldId) + '">';
			html += '<span class="fw-si-live__var-label">' + esc(attrLabel) + '</span>';
			html += '<select class="fw-si-live__var-select" id="' + esc(fieldId) + '" data-attr-key="' + esc(key) + '" data-attr-label="' + esc(attrLabel) + '" aria-label="' + esc(attrLabel) + '">';
			html += '<option value="">' + esc(placeholder) + '</option>';
			var slugs = Object.keys(optionsByAttr[key]).sort(function (a, b) {
				return optionsByAttr[key][a].localeCompare(optionsByAttr[key][b], undefined, { numeric: true, sensitivity: 'base' });
			});
			for (j = 0; j < slugs.length; j++) {
				html += '<option value="' + esc(slugs[j]) + '"' + (selected === slugs[j] ? ' selected' : '') + '>' +
					esc(varOptionLabel(attrLabel, optionsByAttr[key][slugs[j]])) + '</option>';
			}
			html += '</select></label>';
		}
		html += '</div>';
		return html;
	}

	function productActions(r, hasVars) {
		var dest = hasVars && r.var_matrix && r.var_matrix.dest === 'cart' ? 'cart' : 'checkout';
		var buyCls = 'fw-si-live__btn fw-si-live__btn--primary' + (hasVars ? ' fw-si-live__var-buy' : '');
		if (hasVars) {
			// Price sits above the button; JS updates both when dropdowns change.
			var priceHtml = '<span class="fw-si-live__var-price" aria-live="polite"></span>';
			if (dest === 'cart' && cfg.wc && cfg.wc.addUrl) {
				var cartReady = r.cta === 'cart' && r.add_id;
				return priceHtml + '<button type="button" class="' + buyCls + (cartReady ? '' : ' is-choose') + '" data-buy-label="' + esc(T.addToCart) + '" data-choose-label="' + esc(T.options) + '"' +
					(cartReady ? ' data-add-to-cart="' + esc(r.add_id) + '" data-label="' + esc(T.addToCart) + '"' : ' disabled') + '>' +
					esc(cartReady ? T.addToCart : T.options) + '</button>';
			}
			var buyReady = r.cta === 'buy' && r.buy_url;
			return priceHtml + '<a class="' + buyCls + (buyReady ? '' : ' is-choose') + '" href="' + esc(buyReady ? r.buy_url : (r.cta_url || r.url)) + '" data-buy-label="' + esc(T.buyNow) + '" data-choose-label="' + esc(T.options) + '"' +
				(buyReady ? '' : ' aria-disabled="true"') + '>' + esc(buyReady ? T.buyNow : T.options) + '</a>';
		}
		// Same price-above / mobile price-right layout as variables (price span + label-only button).
		var simplePrice = r.price ? '<span class="fw-si-live__var-price">' + esc(r.price) + '</span>' : '';
		if (r.cta === 'buy') {
			return simplePrice + '<a class="' + buyCls + '" href="' + esc(r.buy_url) + '">' + esc(T.buyNow) + '</a>';
		}
		if (r.cta === 'cart' && cfg.wc && cfg.wc.addUrl) {
			return simplePrice + '<button type="button" class="' + buyCls + '" data-add-to-cart="' + esc(r.add_id) + '" data-label="' + esc(T.addToCart) + '">' + esc(T.addToCart) + '</button>';
		}
		if (r.cta === 'options') {
			return '<a class="' + buyCls + '" href="' + esc(r.cta_url) + '">' + esc(T.options) + '</a>';
		}
		if (r.cta === 'external') {
			return '<a class="fw-si-live__btn fw-si-live__btn--primary" href="' + esc(r.cta_url) + '" target="_blank" rel="noopener">' + esc(withPrice(r.cta_label || T.buyNow, r)) + '</a>';
		}
		return '';
	}

	/* ---------- variable product dropdowns (compact; same two-way rules as SERP) ---------- */

	function liveVarParse(root) {
		var raw = root.getAttribute('data-fw-si-variations') || '';
		if (!raw) { return null; }
		try { return JSON.parse(raw); } catch (e) { return null; }
	}

	function liveVarSelections(root) {
		var out = {};
		var sels = root.querySelectorAll('.fw-si-live__var-select');
		for (var i = 0; i < sels.length; i++) {
			var key = sels[i].getAttribute('data-attr-key') || '';
			if (key) { out[key] = String(sels[i].value || ''); }
		}
		return out;
	}

	function liveVarMatches(vAttrs, selections, ignoreKey) {
		if (!vAttrs) { return false; }
		for (var k in selections) {
			if (!Object.prototype.hasOwnProperty.call(selections, k) || (ignoreKey && k === ignoreKey)) { continue; }
			if (!selections[k]) { continue; }
			if (String(vAttrs[k] || '') !== selections[k]) { return false; }
		}
		return true;
	}

	function liveVarEligible(matrix, selections, ignoreKey) {
		var list = (matrix && matrix.variations) || [];
		var out = [];
		for (var i = 0; i < list.length; i++) {
			if (liveVarMatches(list[i].attrs || {}, selections, ignoreKey)) { out.push(list[i]); }
		}
		return out;
	}

	function liveVarOptionMap(vars, attrKey) {
		var map = {};
		for (var i = 0; i < vars.length; i++) {
			var slug = String((vars[i].attrs || {})[attrKey] || '');
			if (slug && !map[slug]) {
				map[slug] = String((vars[i].labels || {})[attrKey] || slug);
			}
		}
		return map;
	}

	function liveVarAttrLabel(sel, matrix, attrKey) {
		var fromSel = sel.getAttribute('data-attr-label') || '';
		if (fromSel) { return fromSel; }
		var attrs = (matrix && matrix.attributes) || [];
		for (var i = 0; i < attrs.length; i++) {
			if (attrs[i] && attrs[i].key === attrKey) {
				return attrs[i].label ? String(attrs[i].label) : attrKey;
			}
		}
		return attrKey || 'option';
	}

	/** Size each select to the longest option text (native selects do not hug content). */
	function liveVarSizeSelect(sel) {
		if (!sel || !sel.options || !sel.options.length) { return; }
		var cs = window.getComputedStyle(sel);
		var probe = document.createElement('span');
		probe.setAttribute('aria-hidden', 'true');
		probe.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden;white-space:nowrap;' +
			'font-family:' + cs.fontFamily + ';font-size:' + cs.fontSize + ';font-weight:' + cs.fontWeight + ';' +
			'font-style:' + cs.fontStyle + ';letter-spacing:' + cs.letterSpacing + ';';
		document.body.appendChild(probe);
		var max = 0;
		var i;
		for (i = 0; i < sel.options.length; i++) {
			probe.textContent = sel.options[i].textContent || '';
			if (probe.offsetWidth > max) { max = probe.offsetWidth; }
		}
		document.body.removeChild(probe);
		// Extra room for the custom caret.
		sel.style.width = Math.ceil(max + 36) + 'px';
	}

	function liveVarRebuildSelect(sel, optionMap, keepValue, matrix, attrKey) {
		var labelText = liveVarAttrLabel(sel, matrix, attrKey);
		var placeholder = sel.querySelector('option[value=""]');
		var placeholderText = placeholder ? placeholder.textContent : fmt(T.selectAttr || 'Select %s', labelText);
		var current = keepValue || sel.value || '';
		sel.innerHTML = '';
		var empty = document.createElement('option');
		empty.value = '';
		empty.textContent = placeholderText;
		sel.appendChild(empty);
		var keys = Object.keys(optionMap).sort(function (a, b) {
			return optionMap[a].localeCompare(optionMap[b], undefined, { numeric: true, sensitivity: 'base' });
		});
		for (var i = 0; i < keys.length; i++) {
			var opt = document.createElement('option');
			opt.value = keys[i];
			opt.textContent = varOptionLabel(labelText, optionMap[keys[i]]);
			sel.appendChild(opt);
		}
		sel.value = current && optionMap[current] ? current : '';
		liveVarSizeSelect(sel);
	}

	function liveVarExact(matrix, selections) {
		var attrs = (matrix && matrix.attributes) || [];
		for (var i = 0; i < attrs.length; i++) {
			if (!attrs[i] || !attrs[i].key || !selections[attrs[i].key]) { return null; }
		}
		var vars = (matrix && matrix.variations) || [];
		for (var j = 0; j < vars.length; j++) {
			if (liveVarMatches(vars[j].attrs || {}, selections, null)) { return vars[j]; }
		}
		return null;
	}

	/**
	 * Apply search preselect only (e.g. Color: Red from "red shoes size 7").
	 * Do not invent a fallback size/color — leave "Select Size" when that size is unavailable.
	 */
	function liveVarApplyPreselect(matrix, selections) {
		var attrs = (matrix && matrix.attributes) || [];
		var out = {};
		var i, key;
		for (i = 0; i < attrs.length; i++) {
			key = attrs[i] && attrs[i].key ? attrs[i].key : '';
			if (key) { out[key] = selections[key] ? String(selections[key]) : ''; }
		}
		var pre = (matrix && matrix.preselect) || {};
		for (key in pre) {
			if (Object.prototype.hasOwnProperty.call(pre, key) && pre[key] && !out[key]) {
				out[key] = String(pre[key]);
			}
		}
		// Drop values that are not in stock with the other chosen attrs (e.g. size 7 with red).
		for (i = 0; i < attrs.length; i++) {
			key = attrs[i] && attrs[i].key ? attrs[i].key : '';
			if (!key || !out[key]) { continue; }
			var map = liveVarOptionMap(liveVarEligible(matrix, out, key), key);
			if (!map[out[key]]) { out[key] = ''; }
		}
		return out;
	}

	function liveVarPriceRangeText(eligible) {
		var minP = null;
		var maxP = null;
		var minText = '';
		var maxText = '';
		for (var i = 0; i < eligible.length; i++) {
			var p = eligible[i].price;
			var t = String(eligible[i].price_text || '');
			if (p === null || p === undefined || p === '' || !t) { continue; }
			p = Number(p);
			if (isNaN(p)) { continue; }
			if (minP === null || p < minP) { minP = p; minText = t; }
			if (maxP === null || p > maxP) { maxP = p; maxText = t; }
		}
		if (minP === null) { return ''; }
		if (maxP === null || Math.abs(maxP - minP) < 0.001) { return minText; }
		return minText + ' – ' + maxText;
	}

	function liveVarSetPrice(root, text) {
		var el = root.querySelector('.fw-si-live__var-price');
		if (!el) { return; }
		el.textContent = text || '';
		el.style.display = text ? '' : 'none';
	}

	function liveVarSetBuy(root, matrix, match, selections) {
		var btn = root.querySelector('.fw-si-live__var-buy');
		if (!btn) { return; }
		var buyLabel = btn.getAttribute('data-buy-label') || T.buyNow || 'Buy Now';
		var chooseLabel = btn.getAttribute('data-choose-label') || T.options || 'Select Options';
		var dest = (matrix && matrix.dest) || 'checkout';
		var eligible = liveVarEligible(matrix, selections || {}, null);
		if (match) {
			liveVarSetPrice(root, String(match.price_text || ''));
			btn.classList.remove('is-choose');
			btn.removeAttribute('aria-disabled');
			btn.textContent = buyLabel;
			if (dest === 'cart' && match.id) {
				btn.setAttribute('data-add-to-cart', String(match.id));
				btn.setAttribute('data-label', buyLabel);
				btn.disabled = false;
			} else if (match.buy_url) {
				btn.href = match.buy_url;
			}
			if (match.image) {
				var img = root.querySelector('.fw-si-live__thumb');
				if (img && img.tagName === 'IMG') {
					img.src = match.image;
					if (img.getAttribute('srcset')) { img.removeAttribute('srcset'); }
				}
			}
		} else {
			liveVarSetPrice(root, liveVarPriceRangeText(eligible.length ? eligible : ((matrix && matrix.variations) || [])));
			btn.classList.add('is-choose');
			btn.setAttribute('aria-disabled', 'true');
			btn.textContent = chooseLabel;
			btn.removeAttribute('data-add-to-cart');
			if (btn.tagName === 'BUTTON') {
				btn.disabled = true;
			} else {
				var productLink = root.querySelector('a.fw-si-live__result');
				btn.href = productLink ? productLink.href : '#';
			}
		}
	}

	function liveVarApplySelections(root, matrix, selections) {
		var attrs = (matrix && matrix.attributes) || [];
		for (var i = 0; i < attrs.length; i++) {
			var key = attrs[i] && attrs[i].key;
			if (!key) { continue; }
			var sel = root.querySelector('.fw-si-live__var-select[data-attr-key="' + key.replace(/"/g, '') + '"]');
			if (sel) { sel.value = selections[key] ? String(selections[key]) : ''; }
		}
	}

	function liveVarRefresh(root, applyPreselect) {
		var matrix = liveVarParse(root);
		if (!matrix || !matrix.variations) { return; }
		var selections = liveVarSelections(root);
		if (applyPreselect) {
			selections = liveVarApplyPreselect(matrix, selections);
			liveVarApplySelections(root, matrix, selections);
		}
		var attrs = matrix.attributes || [];
		for (var i = 0; i < attrs.length; i++) {
			var key = attrs[i] && attrs[i].key;
			if (!key) { continue; }
			var sel = root.querySelector('.fw-si-live__var-select[data-attr-key="' + key.replace(/"/g, '') + '"]');
			if (!sel) { continue; }
			liveVarRebuildSelect(sel, liveVarOptionMap(liveVarEligible(matrix, selections, key), key), selections[key] || '', matrix, key);
		}
		selections = liveVarSelections(root);
		liveVarSetBuy(root, matrix, liveVarExact(matrix, selections), selections);
	}

	function liveVarInit(root) {
		if (!root || root.getAttribute('data-fw-si-live-var-ready') === '1') { return; }
		root.setAttribute('data-fw-si-live-var-ready', '1');
		var sels = root.querySelectorAll('.fw-si-live__var-select');
		for (var i = 0; i < sels.length; i++) {
			sels[i].addEventListener('change', function () { liveVarRefresh(root, false); });
			sels[i].addEventListener('click', function (e) { e.stopPropagation(); });
			sels[i].addEventListener('mousedown', function (e) { e.stopPropagation(); });
		}
		// First paint only: honor search preselect; never invent a substitute size/color.
		liveVarRefresh(root, true);
	}

	function liveVarInitAll(scope) {
		var roots = (scope || document).querySelectorAll('[data-fw-si-live-variable]');
		for (var i = 0; i < roots.length; i++) { liveVarInit(roots[i]); }
	}

	/** WooCommerce's own add-to-cart request, so the visitor stays in the overlay. */
	function addToCart(btn, live) {
		if (btn.disabled || !cfg.wc) { return; }
		var productId = btn.getAttribute('data-add-to-cart');
		btn.disabled = true;
		btn.textContent = T.adding;
		var xhr = new XMLHttpRequest();
		xhr.open('POST', cfg.wc.addUrl, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
		xhr.onreadystatechange = function () {
			if (xhr.readyState !== 4) { return; }
			var data = null;
			try { data = JSON.parse(xhr.responseText); } catch (e) {}
			if (!data || data.error) {
				// WooCommerce sends the product URL when it needs the visitor to choose something first.
				if (data && data.product_url) { window.location.href = data.product_url; return; }
				btn.disabled = false;
				btn.textContent = btn.getAttribute('data-label') || T.addToCart;
				return;
			}
			if (window.jQuery) {
				window.jQuery(document.body).trigger('added_to_cart', [data.fragments, data.cart_hash, window.jQuery(btn)]);
				// WooCommerce appends its own unstyled "View cart" link beside the button; ours replaces it.
				var wcView = btn.parentNode.querySelector('a.added_to_cart:not(.fw-si-live__view-cart)');
				if (wcView) { wcView.parentNode.removeChild(wcView); }
			}
			if (cfg.wc.redirectToCart && cfg.wc.cartUrl) {
				if (live) { live.endSession('cartend', '', productId); }
				window.location.href = cfg.wc.cartUrl;
				return;
			}
			if (live) { sendSessionEnd(live.session, 'cart', '', productId); }
			btn.textContent = T.added;
			btn.classList.add('is-added');
			if (cfg.wc.cartUrl && !btn.parentNode.querySelector('.fw-si-live__view-cart')) {
				var view = document.createElement('a');
				view.className = 'fw-si-live__btn fw-si-live__view-cart';
				view.href = cfg.wc.cartUrl;
				view.textContent = T.viewCart;
				btn.parentNode.insertBefore(view, btn.nextSibling);
			}
		};
		xhr.send('product_id=' + encodeURIComponent(productId) + '&quantity=1');
	}

	/* ---------- controller (one per open overlay / inline box) ---------- */

	var visitCache = {}; // scope|q -> preview response, for this page view
	var limitReached = false;
	var allLives = [];

	function Live(opts) {
		this.input = opts.input;
		this.panel = opts.panel;
		this.scope = opts.scope || '';
		this.cols = opts.cols || [];
		this.previews = opts.previews;
		this.onNavigate = opts.onNavigate;
		this.session = '';
		this.lastValue = '';
		this.timer = null;
		this.xhr = null;
		this.wordXhr = null;
		this.items = [];
		this.active = -1;
		this.preview = null;
		this.suggestions = [];
		this.phraseCount = 0;
		this.serverQ = '';
		this.tab = 'all';
		// Screen readers: the field announces the list it controls and the highlighted row.
		this.uid = 'fw-si-live-' + (allLives.length + 1);
		var body = this.panel.querySelector('.fw-si-live__body');
		if (body) { body.id = this.uid + '-list'; }
		this.input.setAttribute('role', 'combobox');
		this.input.setAttribute('aria-autocomplete', 'list');
		this.input.setAttribute('aria-expanded', 'false');
		if (body) { this.input.setAttribute('aria-controls', body.id); }
		var self = this;
		var scroll = this.panel.querySelector('.fw-si-live__scroll');
		if (scroll) {
			scroll.addEventListener('scroll', function () { self.syncScrollFade(); }, { passive: true });
		}
		this.input.addEventListener('input', function () {
			// Typing again: the next results may dismiss the keyboard, after a pause.
			self.keepKeyboard = false;
			self.lastEditAt = Date.now();
			self.lastEditDeleted = self.input.value.length < self.lastValue.length;
			clearTimeout(self.keyboardTimer);
			self.onInput();
			if (self.serpInstant) { self.serpSchedule(); }
		});
		// After results dismiss the keyboard, a tap must bring it back. iOS will not
		// open it if the field is still read-only, or if we blur again for the same results.
		this.input.addEventListener('touchstart', function () { self.holdKeyboard(); });
		this.input.addEventListener('pointerdown', function (e) {
			if (e.pointerType && e.pointerType !== 'touch') { return; }
			self.holdKeyboard();
		});
		this.input.addEventListener('touchend', function () { self.holdKeyboard(true); });
		this.input.addEventListener('keydown', function (e) {
			// Phones send Shift as a key (not 123/ABC/globe, which send nothing): still typing.
			self.lastEditAt = Date.now();
			self.onKey(e);
		});
		this.panel.addEventListener('mousedown', function (e) {
			// Keep focus in the input while clicking rows/links so the float does not close on blur.
			// Must NOT preventDefault on <select> — native menus need mousedown to open.
			var tag = e.target && e.target.tagName ? e.target.tagName : '';
			var inVars = e.target.closest && e.target.closest('.fw-si-live__vars');
			if (tag !== 'INPUT' && tag !== 'SELECT' && tag !== 'OPTION' && !inVars) {
				e.preventDefault();
			}
			// A word that searches right away acts on press, so nothing on the page (blur, a value reset) can get in first.
			var word = e.target.closest ? e.target.closest('.fw-si-live__word') : null;
			if (word && e.button === 0 && (!self.previews || limitReached)) {
				self.pressedWord = word;
				self.activate(word);
			}
			var goRow = e.target.closest ? e.target.closest('.fw-si-live__go') : null;
			if (goRow && e.button === 0) {
				self.pressedWord = goRow;
				self.activate(goRow);
			}
		});
		this.panel.addEventListener('click', function (e) { self.onClick(e); });
		allLives.push(this);
	}

	Live.prototype.ensureSession = function () {
		if (!this.session) { this.session = newSessionId(); }
		return this.session;
	};

	/** outcome: click | abandon | cartend for Analytics; omit when the session continues to the results page. */
	Live.prototype.endSession = function (outcome, url, product) {
		sendSessionEnd(this.session, outcome, url, product);
		this.session = '';
		this.tab = 'all';
	};

	Live.prototype.onInput = function () {
		var v = this.input.value;
		var prev = this.lastValue;
		// New typing session: field cleared, or text replaced in one go with nothing kept from the start.
		if (v === '' || (prev !== '' && v !== '' && v.charAt(0).toLowerCase() !== prev.charAt(0).toLowerCase())) {
			this.endSession('abandon');
		}
		this.lastValue = v;
		this.update();
	};

	Live.prototype.update = function () {
		var self = this;
		var v = this.input.value.replace(/^\s+/, '');
		var typed = v.replace(/\s+$/, '');
		// One letter after earlier words ("red s"): searched as typed, since it may be a variation ("hoody s" = size S).
		// When that finds nothing, the earlier words' results show instead, with a "keep typing" note.
		this.waitLetter = /\s[^\s\d]$/.test(typed);
		this.letterFallback = false;
		clearTimeout(this.timer);
		clearTimeout(this.holdTimer);
		if (this.xhr) { this.xhr.abort(); this.xhr = null; }
		if (v.replace(/\s+$/, '') === '') {
			this.suggestions = [];
			this.preview = null;
			this.render();
			return;
		}
		loadWords(function () {
			if (words.mode === 'local') {
				self.suggestions = localSuggestions(v, self);
				self.phraseCount = self.suggestions.phrases || 0;
				self.render();
				// Only the most common words are here: a word they don't cover may still be on the site.
				if (words.partial && !self.suggestions.length && !knownStart(v, self)) { self.serverSuggest(v); }
			} else {
				self.serverSuggest(v);
			}
		});
		if (!this.previews || limitReached) { return; }
		var q = typed;
		if (q.length < MIN_PREVIEW_CHARS) {
			this.preview = null;
			this.render();
			return;
		}
		// Stop words still go to the API when they may be the start of a site word ("the" -> "theoretical"),
		// since the last word is completed there. A space after them, or no site word that continues
		// them, means nothing can match: show the "too common" note without a (billed) request.
		if (onlyStopWords(q) && (/\s$/.test(v) || (words && words.mode === 'local' && words.rows.length && !localSuggestions(q, this).length))) {
			this.preview = { q: q, total: 0, tabs: [] };
			this.render();
			return;
		}
		// Drop any empty-state message so it never shows the new text.
		if (this.preview && !(this.preview.tabs && this.preview.tabs.length)) {
			this.preview = null;
			this.render();
		}
		// previewVersion changes when the index/word list changes so a long-lived tab cannot keep pre-index rankings.
		var key = (cfg.previewVersion || '') + '|' + this.scope + '|' + q.toLowerCase();
		if (visitCache[key]) {
			this.preview = visitCache[key];
			this.render();
			this.letterLead(this.preview, typed);
			this.releaseKeyboard();
			return;
		}
		this.timer = setTimeout(function () { self.fetchPreview(q, key, typed); }, oneWordLeft(q, this) ? SURE_PAUSE_MS : PREVIEW_PAUSE_MS);
	};

	/** One letter after earlier words found nothing ("red x"): show the earlier words' results instead. */
	Live.prototype.letterLead = function (data, typed) {
		if (!this.waitLetter || !data || data.hold || data.limit_reached || (data.tabs && data.tabs.length)) { return; }
		var lead = typed.replace(/\s+\S$/, '');
		if (lead.length < MIN_PREVIEW_CHARS) { return; }
		var leadKey = (cfg.previewVersion || '') + '|' + this.scope + '|' + lead.toLowerCase();
		this.letterFallback = true;
		if (visitCache[leadKey]) {
			this.preview = visitCache[leadKey];
			this.render();
			this.releaseKeyboard();
			return;
		}
		this.fetchPreview(lead, leadKey, typed);
	};

	Live.prototype.serverSuggest = function (v) {
		var self = this;
		if (this.wordXhr) { this.wordXhr.abort(); this.wordXhr = null; }
		this.serverQ = v;
		if (!wordKeyReady(v)) {
			this.suggestions = [];
			this.render();
			return;
		}
		this.wordXhr = request(cfg.ajaxUrl + '?' + qs({ action: 'fw_si_live_words', q: v, scope: this.scope }), function (data) {
			if (self.serverQ !== v) { return; }
			var list = (data && data.suggestions) || [];
			self.suggestions = [];
			self.phraseCount = (data && data.phrase_count) || 0;
			for (var i = 0; i < list.length; i++) { self.suggestions.push(String(list[i])); }
			self.render();
		});
	};

	/** "typed" is the box text the results are for; it differs from "q" when showing the top suggestion after a hold. */
	Live.prototype.fetchPreview = function (q, key, typed) {
		var self = this;
		typed = typed || q;
		var url = cfg.ajaxUrl + '?' + qs({
			action: 'fw_si_live_preview',
			q: q,
			session: this.ensureSession(),
			scope: this.scope,
			v: cfg.previewVersion || '',
			_: String(Date.now())
		});
		this.xhr = request(url, function (data) {
			self.xhr = null;
			if (data && data.limit_reached) {
				limitReached = true;
			} else if (data && !data.hold) {
				visitCache[key] = data;
			}
			if (self.input.value.replace(/^\s+|\s+$/g, '') === typed) {
				self.preview = data;
				self.render();
				if (q === typed) { self.letterLead(data, typed); }
				self.releaseKeyboard();
				// No clear word yet: if they stop typing, show results for the top suggestion.
				var top = data && data.hold && data.words && data.words.length ? String(data.words[0]) : '';
				if (top) {
					clearTimeout(self.holdTimer);
					self.holdTimer = setTimeout(function () {
						if (self.input.value.replace(/^\s+|\s+$/g, '') === typed) { self.fetchPreview(top, key, typed); }
					}, HOLD_FALLBACK_MS);
				}
			}
		});
	};

	/** Phones: the visitor tapped the field to edit, so leave the keyboard up. */
	Live.prototype.holdKeyboard = function (refocus) {
		this.keepKeyboard = true;
		clearTimeout(this.keyboardTimer);
		var input = this.input;
		if (!input) { return; }
		input.removeAttribute('readonly');
		// iOS will not reopen the keyboard after we dismissed it unless focus()
		// runs again inside the tap. A first tap (keyboard never dismissed) is left alone.
		if (!refocus || !this.keyboardDismissed) { return; }
		this.keyboardDismissed = false;
		if (document.activeElement === input) {
			this.keepOpenOnBlur = true;
			input.blur();
		}
		input.focus();
	};

	/** Phones: leave the field once this query's results are on screen and typing has paused. */
	Live.prototype.releaseKeyboard = function () {
		if (this.keepKeyboard) { return; }
		if (!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) { return; }
		var data = this.preview;
		if (!data || data.hold || data.limit_reached || !(data.tabs && data.tabs.length)) { return; }
		var input = this.input;
		if (!input || document.activeElement !== input) { return; }
		var self = this;
		var waited = Date.now() - (this.lastEditAt || 0);
		var wait = this.keyboardPause() - waited;
		clearTimeout(this.keyboardTimer);
		if (wait <= 0) {
			this.dismissKeyboard();
			return;
		}
		this.keyboardTimer = setTimeout(function () { self.dismissKeyboard(); }, wait);
	};

	/** How long typing must pause before the keyboard closes, from what is in the box now. */
	Live.prototype.keyboardPause = function () {
		var v = this.input.value;
		if (/\s$/.test(v)) { return KEYBOARD_SPACE_MS; }
		if (this.lastEditDeleted || this.letterFallback) { return KEYBOARD_PARTIAL_MS; }
		var typedLast = (v.replace(/^\s+|\s+$/g, '').split(/\s+/).pop() || '').toLowerCase();
		var shown = String((this.preview && this.preview.search_q) || '').replace(/^\s+|\s+$/g, '');
		var shownLast = (shown.split(/\s+/).pop() || '').toLowerCase();
		// "red sho" showing results for "red shoes": the word is not finished yet.
		if (shownLast !== '' && shownLast !== typedLast) { return KEYBOARD_PARTIAL_MS; }
		return KEYBOARD_IDLE_MS;
	};

	Live.prototype.dismissKeyboard = function () {
		if (this.keepKeyboard) { return; }
		var self = this;
		var left = this.keyboardPause() - (Date.now() - (this.lastEditAt || 0));
		// A key since the timer was set (e.g. Shift): wait out the rest of the pause.
		if (left > 0) {
			clearTimeout(this.keyboardTimer);
			this.keyboardTimer = setTimeout(function () { self.dismissKeyboard(); }, left);
			return;
		}
		if (!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) { return; }
		var data = this.preview;
		if (!data || data.hold || data.limit_reached || !(data.tabs && data.tabs.length)) { return; }
		// The float's blur handler would otherwise close the list.
		this.putKeyboardAway(true);
	};

	Live.prototype.putKeyboardAway = function (keepOpen) {
		var input = this.input;
		if (!input || document.activeElement !== input) { return; }
		this.keepOpenOnBlur = !!keepOpen;
		// iOS ignores blur() from a network callback unless the field is read-only first.
		input.setAttribute('readonly', 'readonly');
		input.blur();
		this.keyboardDismissed = true;
		setTimeout(function () { input.removeAttribute('readonly'); }, 80);
	};

	/* ---------- results page: update the results below the box as the visitor types ---------- */

	/** Same pauses as the phone keyboard: 3s after a space, 2s after a delete, else 1s. */
	Live.prototype.serpPause = function () {
		if (/\s$/.test(this.input.value)) { return KEYBOARD_SPACE_MS; }
		return this.lastEditDeleted ? KEYBOARD_PARTIAL_MS : KEYBOARD_IDLE_MS;
	};

	Live.prototype.serpSchedule = function () {
		var self = this;
		clearTimeout(this.serpTimer);
		var q = trimQ(this.input.value);
		if (q === '' || q.toLowerCase() === this.serpShown.toLowerCase()) { return; }
		var wait = this.serpPause() - (Date.now() - (this.lastEditAt || 0));
		this.serpTimer = setTimeout(function () { self.serpTick(); }, Math.max(0, wait));
	};

	Live.prototype.serpTick = function () {
		var self = this;
		var left = this.serpPause() - (Date.now() - (this.lastEditAt || 0));
		// A key since the timer was set (e.g. Shift): wait out the rest of the pause.
		if (left > 0) {
			this.serpTimer = setTimeout(function () { self.serpTick(); }, left);
			return;
		}
		var raw = this.input.value;
		var q = trimQ(raw);
		if (q === '' || q.toLowerCase() === this.serpShown.toLowerCase() || onlyStopWords(q)) { return; }
		// Still mid-word ("red sho"): wait for the rest; "Search for …" in the dropdown runs it as typed.
		if (wordUnfinished(raw, this)) { return; }
		this.serpFetch(q);
	};

	Live.prototype.serpFetch = function (q) {
		var self = this;
		if (this.serpXhr) { this.serpXhr.abort(); }
		var url = serpFormUrl(this.input.form, q);
		var xhr = new XMLHttpRequest();
		this.serpXhr = xhr;
		this.serpStatus(T.updating, true);
		xhr.open('GET', url + '&fw_typed=1', true);
		try { xhr.setRequestHeader('Cache-Control', 'no-cache'); } catch (eHdr) {}
		xhr.onreadystatechange = function () {
			if (xhr.readyState !== 4 || self.serpXhr !== xhr) { return; }
			self.serpXhr = null;
			// Typed on since: the newer text gets its own update.
			if (trimQ(self.input.value) !== q) {
				self.serpStatus('', false);
				return;
			}
			// Some SEO plugins send the results page with a 404 status; the markup is what matters.
			if (xhr.status && self.serpApply(xhr.responseText, url, q)) {
				self.serpStatus(fmt(T.updated, q), false, true);
			} else {
				self.serpStatus(T.updateFailed, false);
			}
		};
		xhr.send();
	};

	/** Visible while updating or after a failure; a finished update is only announced to screen readers. */
	Live.prototype.serpStatus = function (text, busy, quiet) {
		var el = this.serpStatusEl;
		if (!el) { return; }
		el.textContent = text;
		el.className = 'fw-si-serp-live-status' + (quiet ? ' fw-si-serp-live-status--quiet' : '');
		if (this.serpMain) { this.serpMain.classList.toggle('fw-si-serp-main--updating', !!busy); }
	};

	/** Everything in the results area except the search form and its status line. */
	Live.prototype.serpTake = function () {
		var inner = this.serpInner;
		var form = this.input.form;
		var screen = { before: [], after: [], cls: this.serpMain.className, dir: this.serpMain.getAttribute('dir') };
		var past = false;
		var n = inner.firstChild;
		while (n) {
			var next = n.nextSibling;
			if (n === form) {
				past = true;
			} else if (n !== this.serpStatusEl) {
				(past ? screen.after : screen.before).push(n);
				inner.removeChild(n);
			}
			n = next;
		}
		return screen;
	};

	Live.prototype.serpPut = function (screen) {
		var inner = this.serpInner;
		var form = this.input.form;
		var i;
		for (i = 0; i < screen.before.length; i++) { inner.insertBefore(screen.before[i], form); }
		for (i = 0; i < screen.after.length; i++) { inner.appendChild(screen.after[i]); }
		this.serpMain.className = screen.cls;
		this.serpMain.classList.remove('fw-si-serp-main--updating');
		if (screen.dir) { this.serpMain.setAttribute('dir', screen.dir); } else { this.serpMain.removeAttribute('dir'); }
	};

	Live.prototype.serpApply = function (html, url, q) {
		var doc;
		try { doc = new DOMParser().parseFromString(html, 'text/html'); } catch (eParse) { return false; }
		var newMain = doc ? doc.querySelector('.fw-si-serp-main') : null;
		var newInner = newMain ? newMain.querySelector('.fw-si-serp-inner') : null;
		if (!newInner) { return false; }
		var screen = { before: [], after: [], cls: newMain.className, dir: newMain.getAttribute('dir') };
		var past = false;
		var n = newInner.firstChild;
		while (n) {
			var next = n.nextSibling;
			if (n.nodeType === 1 && n.tagName === 'FORM' && n.classList.contains('fw-si-serp-search-form')) {
				past = true;
			} else {
				(past ? screen.after : screen.before).push(document.importNode(n, true));
			}
			n = next;
		}
		var old = this.serpTake();
		// Back returns to the page as it first loaded, so keep that one; later screens are replaced.
		if (!this.serpFirst) {
			this.serpFirst = { screen: old, url: window.location.href, title: document.title, q: this.serpShown };
		} else if (!this.serpShowingLatest) {
			// Typing again after going Back: that page stays the start, and this begins a new entry.
			this.serpFirst.screen = old;
			this.serpPushed = false;
		}
		this.serpPut(screen);
		this.serpShowingLatest = true;
		// The media viewer moves itself to <body> once; drop the copy that came with the new results.
		var dupModal = this.serpInner.querySelector('#fw-si-media-modal');
		var modals = document.querySelectorAll('#fw-si-media-modal');
		if (dupModal && modals.length > 1) { dupModal.parentNode.removeChild(dupModal); }
		var title = fmt(T.serpTitle, q) + (cfg.siteName ? ' | ' + cfg.siteName : '');
		var state = { fwSiTyped: 1, q: q };
		// One history entry for the whole editing session: Back goes to where they started.
		if (this.serpPushed) {
			window.history.replaceState(state, '', url);
		} else {
			window.history.pushState(state, '', url);
			this.serpPushed = true;
		}
		this.serpLatest = { url: window.location.href, title: title, q: q };
		document.title = title;
		this.serpShown = q;
		this.serpAfterSwap();
		if (this.closePanel) { this.closePanel(); }
		// Phones: put the keyboard away so the new results are visible (tapping the box brings it back).
		if (!this.keepKeyboard && window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
			this.putKeyboardAway(false);
		}
		var formTop = this.input.form.getBoundingClientRect().top;
		if (formTop < 0) { window.scrollBy(0, formTop - 8); }
		return true;
	};

	/** Results scripts (filters, media viewer, click tracking, continuous scroll, …) set up the new markup. */
	Live.prototype.serpAfterSwap = function () {
		var ev;
		try {
			ev = new CustomEvent('fw-si-serp-updated', { detail: { root: this.serpMain } });
		} catch (eEv) {
			ev = document.createEvent('CustomEvent');
			ev.initCustomEvent('fw-si-serp-updated', false, false, { root: this.serpMain });
		}
		document.dispatchEvent(ev);
	};

	/** Back / Forward between the page as loaded and the results the visitor typed their way to. */
	Live.prototype.serpPopState = function (state) {
		if (!this.serpFirst || !this.serpLatest) { return; }
		var toLatest = !!(state && state.fwSiTyped);
		if (toLatest === !!this.serpShowingLatest) { return; }
		if (this.serpXhr) {
			this.serpXhr.abort();
			this.serpXhr = null;
		}
		clearTimeout(this.serpTimer);
		this.serpStatus('', false);
		var current = this.serpTake();
		if (toLatest) {
			this.serpFirst.screen = current;
			this.serpPut(this.serpLatest.screen);
			document.title = this.serpLatest.title;
			this.serpShown = this.serpLatest.q;
		} else {
			this.serpLatest.screen = current;
			this.serpPut(this.serpFirst.screen);
			document.title = this.serpFirst.title;
			this.serpShown = this.serpFirst.q;
		}
		this.serpShowingLatest = toLatest;
		this.serpPushed = toLatest;
		this.input.value = this.serpShown;
		this.lastValue = this.serpShown;
		if (this.closePanel) { this.closePanel(); }
		this.serpAfterSwap();
	};

	Live.prototype.resultsUrl = function (q) {
		var base = cfg.resultsUrl;
		var params = { s: q, fw_scope: this.scope };
		if (this.session) { params.fw_ls = this.session; }
		return base + (base.indexOf('?') === -1 ? '?' : '&') + qs(params);
	};

	/** Where "Search for …" leads: the results page form's own search here, else the results page. */
	Live.prototype.goUrl = function (q) {
		return this.input.classList.contains('fw-si-serp-search-input') && this.input.form ? serpFormUrl(this.input.form, q) : this.resultsUrl(q);
	};

	Live.prototype.go = function (url) {
		// Links carrying the session (See all, media) continue to the results page, which records them.
		this.endSession(/[?&]fw_ls=/.test(url) ? '' : 'click', url);
		if (this.onNavigate) { this.onNavigate(); }
		window.location.href = url;
	};

	/**
	 * What a search from the box runs: the completed word the previews are showing ("trai" showing trainer),
	 * so the results page matches the dropdown; otherwise what was typed. The service completes only a word
	 * the site doesn't have, so a whole word ("trail") is never swapped.
	 */
	Live.prototype.submitQuery = function () {
		var q = trimQ(this.input.value);
		var p = this.preview;
		if (q === '' || !p || !p.search_q || !(p.tabs && p.tabs.length) || (limitReached && this.previews) || (p.spell && p.spell.suggestion)) {
			return q;
		}
		return trimQ(p.q).toLowerCase() === q.toLowerCase() ? trimQ(p.search_q) : q;
	};

	Live.prototype.submit = function () {
		var q = this.submitQuery();
		if (q === '') { return; }
		this.go(this.resultsUrl(q));
	};

	/**
	 * Past searches first, then the word completions the previews ranked (most matches with the earlier
	 * words; words sharing none are left out). Until the previews arrive, the word list's own order is shown.
	 * The word list cannot tell which words share a result ("hoody redline"): a checked empty list drops them.
	 */
	Live.prototype.mergedSuggestions = function () {
		var base = this.suggestions;
		var p = this.preview;
		var v = this.input.value.replace(/^\s+|\s+$/g, '').toLowerCase();
		if (!base.length || !p || String(p.q || '').toLowerCase() !== v) { return base; }
		if (!(p.words && p.words.length) && !p.words_checked) { return base; }
		var n = Math.min(this.phraseCount || 0, base.length);
		var out = base.slice(0, n);
		var seen = {};
		var i;
		for (i = 0; i < out.length; i++) { seen[out[i]] = 1; }
		var rest = p.words || [];
		for (i = 0; i < rest.length && out.length < MAX_SUGGESTIONS; i++) {
			var s = String(rest[i]);
			if (!seen[s]) {
				seen[s] = 1;
				out.push(s);
			}
		}
		return out;
	};

	Live.prototype.render = function () {
		var html = '';
		var seeAllHtml = '';
		var v = this.input.value.replace(/^\s+|\s+$/g, '');
		var i;
		var list = this.mergedSuggestions();
		var p = this.preview;
		var tabs = (p && p.tabs) || [];
		var showingResults = tabs.length && !(limitReached && this.previews);
		// Spelling help, as on the results page: a fixed search shows the fixed words; "suggest" only offers them.
		var spell = (p && p.spell) ? p.spell : null;
		var corrected = (spell && spell.suggestion) ? spell : null;
		// A suggestion that is the search already shown adds nothing.
		if (showingResults) {
			var shown = String(corrected ? corrected.suggestion : (p.search_q || v)).replace(/^\s+|\s+$/g, '').toLowerCase();
			// Words offered in "Did you mean …" are not listed again.
			var offered = {};
			var offeredAlts = (spell && spell.alternatives) || [];
			for (i = 0; i < offeredAlts.length; i++) { offered[String(offeredAlts[i].word).toLowerCase()] = 1; }
			var kept = [];
			for (i = 0; i < list.length; i++) {
				var listed = String(list[i]).replace(/^\s+|\s+$/g, '').toLowerCase();
				if (listed !== shown && !offered[listed]) { kept.push(list[i]); }
			}
			list = kept;
		}
		var wordsHtml = '';
		if (list.length) {
			wordsHtml = '<div class="fw-si-live__words fw-si-live__words--suggest' + (showingResults ? ' fw-si-live__words--other' : '') + '"><span class="fw-si-live__words-label">' +
				esc(showingResults ? T.otherSuggestedWords : T.suggestedWords) + '</span> ';
			for (i = 0; i < list.length; i++) {
				var s = list[i];
				wordsHtml += (i ? '<span class="fw-si-live__words-sep">, </span>' : '') +
					'<a href="#" class="fw-si-live__item fw-si-live__word" data-fill="' + esc(s) + '">' + esc(s) + '</a>';
			}
			wordsHtml += '</div>';
		}
		// No result previews to show: always offer to run what they typed, so the box never looks idle.
		// Not for stop words alone (they can't match), nor on the results page when that search is already showing.
		var goHtml = '';
		if (v !== '' && !showingResults && !onlyStopWords(v) && !(this.serpShown !== undefined && v.toLowerCase() === this.serpShown.toLowerCase())) {
			goHtml = '<a href="' + esc(this.goUrl(v)) + '" class="fw-si-live__item fw-si-live__go" data-go="1">' +
				'<span class="fw-si-live__go-label">' + esc(fmt(T.searchFor, v)) + '</span> <span class="fw-si-live__go-arrow" aria-hidden="true">&rarr;</span></a>';
		}
		html += goHtml + wordsHtml;
		var tabsHtml = '';
		if (limitReached && this.previews) {
			html += '<div class="fw-si-live__note">' + esc(T.limit) + '</div>';
		} else if (tabs.length) {
			var tab = tabs[0];
			for (i = 0; i < tabs.length; i++) {
				if (tabs[i].id === this.tab) { tab = tabs[i]; }
			}
			var searchedFor = corrected ? corrected.suggestion : (p.search_q || v);
			if (this.letterFallback) {
				html += '<div class="fw-si-live__note">' + esc(T.keepTypingLetter) + '</div>';
			}
			// Same order as the results page: "No results for …" first, then what is shown.
			if (spell && spell.original) {
				var altLinks = [];
				var alts = spell.alternatives || [];
				for (i = 0; i < alts.length && altLinks.length < 3; i++) {
					altLinks.push('<a href="' + esc(alts[i].url) + '" class="fw-si-live__item fw-si-live__suggested">' + esc(alts[i].word) + '</a>');
				}
				var spellLine = spell.kind === 'spelling' ? fmtHtml(T.noResultsFor, '<strong>' + esc(spell.original) + '</strong>') : '';
				if (altLinks.length) { spellLine += (spellLine ? ' ' : '') + fmtHtml(T.didYouMean, orList(altLinks)); }
				if (spellLine) { html += '<div class="fw-si-live__words fw-si-live__words--noresults">' + spellLine + '</div>'; }
			}
			if (searchedFor) {
				// Cross out unmatched words on the query being shown (suggestion for spelling, else typed).
				html += '<div class="fw-si-live__words fw-si-live__words--showing"><span class="fw-si-live__words-label">' + esc(T.showingFor) + '</span> ' +
					'<span class="fw-si-live__searched">' + (spell && spell.dropped && spell.dropped.length ? droppedHtml(searchedFor, spell.dropped) : esc(searchedFor)) + '</span></div>';
			}
			html += '<div class="fw-si-live__section"><ul class="fw-si-live__list">';
			for (i = 0; i < tab.items.length; i++) { html += resultRow(tab.items[i], tabs); }
			html += '</ul></div>';
			// Kept outside the scrolling list so it stays visible above branding.
			seeAllHtml = '<a href="' + esc(tab.see_all_url) + '" class="fw-si-live__item fw-si-live__all" data-see-all="1">' +
				esc(fmt(T.seeAll, tab.count)) + ' &rarr;</a>';
			if (tabs.length > 1) {
				tabsHtml = '<div class="fw-si-live__tabs" role="tablist" aria-label="' + esc(T.tabs) + '">';
				for (i = 0; i < tabs.length; i++) {
					var on = tabs[i].id === tab.id;
					tabsHtml += '<button type="button" role="tab" class="fw-si-live__tab' + (on ? ' is-active' : '') + '" aria-selected="' + (on ? 'true' : 'false') + '" data-tab="' + esc(tabs[i].id) + '">' +
						esc(tabs[i].label) + '</button>';
				}
				tabsHtml += '</div>';
			}
		} else if (p && p.hold && this.previews && String(p.q || '').toLowerCase() === v.toLowerCase()) {
			html += '<div class="fw-si-live__note">' + esc(T.keepTyping) + '</div>';
		} else if (p && this.waitLetter && this.previews) {
			html += '<div class="fw-si-live__note">' + esc(T.keepTypingLetter) + '</div>';
		} else if (p && !p.hold && this.previews && v.length >= MIN_PREVIEW_CHARS && onlyStopWords(v)) {
			// Nothing found otherwise: the "Search for …" row above takes the place of a "No results" note.
			html += '<div class="fw-si-live__note">' + esc(fmt(T.tooCommon, v)) + '</div>';
		}
		var body = this.panel.querySelector('.fw-si-live__body') || this.panel;
		var seeAllSlot = this.panel.querySelector('.fw-si-live__see-all');
		var tabBar = this.panel.querySelector('.fw-si-live__tabbar');
		if (tabBar) {
			tabBar.innerHTML = tabsHtml;
		} else {
			html = tabsHtml + html;
		}
		if (seeAllSlot) {
			body.innerHTML = html;
			seeAllSlot.innerHTML = seeAllHtml;
			this.items = this.panel.querySelectorAll('.fw-si-live__body .fw-si-live__item, .fw-si-live__see-all .fw-si-live__item');
		} else {
			body.innerHTML = html + seeAllHtml;
			this.items = body.querySelectorAll('.fw-si-live__item');
		}
		for (i = 0; i < this.items.length; i++) { this.items[i].id = this.uid + '-item-' + i; }
		this.active = -1;
		this.panel.setAttribute('data-has-content', (html || seeAllHtml) ? '1' : '0');
		this.input.setAttribute('aria-expanded', (html || seeAllHtml) ? 'true' : 'false');
		this.input.removeAttribute('aria-activedescendant');
		liveVarInitAll(body);
		this.syncScrollFade();
		if (this.onRender) { this.onRender(); }
		// Term highlight: use spelling suggestion when results are for a corrected query.
		try {
			var hlQ = (p && p.spell && p.spell.suggestion) ? String(p.spell.suggestion) : v;
			if (p && p.spell && p.spell.suggestion) {
				this.panel.setAttribute('data-fw-si-spell-suggestion', p.spell.suggestion);
			} else if (this.panel.removeAttribute) {
				this.panel.removeAttribute('data-fw-si-spell-suggestion');
			}
			if (window.fwSiTermHighlightApi && typeof window.fwSiTermHighlightApi.refreshFromQuery === 'function') {
				window.fwSiTermHighlightApi.refreshFromQuery(hlQ);
			} else {
				document.dispatchEvent(new CustomEvent('fw-si-live-rendered', { detail: { q: hlQ } }));
			}
		} catch (hlErr) { /* ignore */ }
	};

	/** Soft fade at the bottom of the result list when more rows are scrolled out of view. */
	Live.prototype.syncScrollFade = function () {
		var scroll = this.panel.querySelector('.fw-si-live__scroll');
		if (!scroll) { return; }
		var canScroll = scroll.scrollHeight > scroll.clientHeight + 4;
		var atEnd = scroll.scrollTop + scroll.clientHeight >= scroll.scrollHeight - 4;
		scroll.classList.toggle('has-more', canScroll && !atEnd);
	};

	Live.prototype.setActive = function (i) {
		if (!this.items.length) { return; }
		if (this.active >= 0 && this.items[this.active]) {
			this.items[this.active].classList.remove('is-active');
		}
		this.active = (i + this.items.length) % this.items.length;
		var el = this.items[this.active];
		el.classList.add('is-active');
		this.input.setAttribute('aria-activedescendant', el.id);
		if (el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
	};

	Live.prototype.activate = function (el) {
		if (el.getAttribute('data-go') !== null) {
			this.submit();
			return;
		}
		if (el.getAttribute('data-fill') !== null) {
			this.input.value = el.getAttribute('data-fill');
			this.lastValue = this.input.value;
			// Words-only mode (results page) or paused previews: filling alone shows nothing new, so search now.
			if (!this.previews || limitReached) {
				this.submit();
				return;
			}
			this.refocus();
			this.update();
			return;
		}
		this.go(el.getAttribute('href'));
	};

	/** Back to the field after a tab or word tap; on phones, not once the keyboard was put away. */
	Live.prototype.refocus = function () {
		if (document.activeElement !== this.input && window.matchMedia && window.matchMedia('(pointer: coarse)').matches) { return; }
		this.input.focus();
	};

	Live.prototype.onKey = function (e) {
		var k = e.key || e.keyCode;
		if (k === 'ArrowDown' || k === 40) {
			e.preventDefault();
			this.setActive(this.active + 1);
		} else if (k === 'ArrowUp' || k === 38) {
			e.preventDefault();
			this.setActive(this.active - 1);
		} else if (k === 'Enter' || k === 13) {
			e.preventDefault();
			if (this.active >= 0 && this.items[this.active]) {
				this.activate(this.items[this.active]);
			} else {
				this.submit();
			}
		}
	};

	Live.prototype.onClick = function (e) {
		var el = e.target;
		// Variation dropdowns: changing options must not activate the product row.
		if (el.closest && el.closest('.fw-si-live__vars')) {
			return;
		}
		var addBtn = el.closest ? el.closest('[data-add-to-cart]') : null;
		if (addBtn) {
			e.preventDefault();
			addToCart(addBtn, this);
			return;
		}
		// Buy Now / Select options / vendor links navigate normally; record them as result clicks.
		var btnLink = el.closest ? el.closest('a.fw-si-live__btn') : null;
		if (btnLink && btnLink.href) {
			if (btnLink.getAttribute('aria-disabled') === 'true') {
				e.preventDefault();
				return;
			}
			// View cart after adding: the add was already recorded; the session just ends.
			if (btnLink.classList.contains('fw-si-live__view-cart')) {
				this.endSession('abandon');
			} else {
				this.endSession('click', btnLink.href);
			}
			return;
		}
		while (el && el !== this.panel && !(el.classList && (el.classList.contains('fw-si-live__item') || el.classList.contains('fw-si-live__tab')))) {
			el = el.parentNode;
		}
		if (!el || el === this.panel) { return; }
		e.preventDefault();
		if (el === this.pressedWord) { return; }
		if (el.classList.contains('fw-si-live__tab')) {
			// Every tab's top results came with the same response: switching never sends another search.
			this.tab = el.getAttribute('data-tab') || 'all';
			this.render();
			this.refocus();
			return;
		}
		this.activate(el);
	};

	/* ---------- service credit ---------- */

	// The service sends the credit as a box with a new random class and inline !important styles,
	// so no theme or custom CSS rule can name or hide it. Only this layout's spacing is added here.
	var creditClass = '';

	/** Credit row: top = above the input (over the monthly searches), floating = dropdown under a theme box. */
	function creditBox(top, floating) {
		var t = document.createElement('div');
		t.innerHTML = cfg.branding;
		var box = t.firstElementChild;
		if (!box || box.tagName !== 'DIV' || !/^fw[0-9a-f]{6,32}$/.test(box.className)) {
			// Credit saved before the service sent boxes (link only); replaced by the next API response.
			box = document.createElement('div');
			box.className = 'fw-si-a0-live';
			box.style.cssText = 'display:flex;align-items:center;justify-content:center;white-space:nowrap;padding:0.6rem 1rem;' +
				'background:var(--fw-si-live-surface,#ffffff);font-size:' + (top ? '0.875rem;font-weight:700' : '0.75rem') + ';' +
				'color:var(--fw-si-live-' + (top ? 'text,#202124' : 'muted,#5f6368') + ')';
			box.innerHTML = cfg.branding;
		}
		creditClass = box.className;
		if (top && !floating) { box.style.setProperty('padding', '0.5rem 2.6rem 0', 'important'); }
		if (floating) {
			box.style.setProperty('flex', '0 0 auto', 'important');
			box.style.setProperty(top ? 'border-bottom' : 'border-top', '1px solid var(--fw-si-live-border,#dadce0)', 'important');
		}
		return box.outerHTML;
	}

	/** A color variable set to transparent is the one thing inline styles cannot block; fall back to a plain color. */
	function creditCheck(root) {
		var el = root && root.querySelector && creditClass ? root.querySelector('.' + creditClass) : null;
		if (!el || !window.getComputedStyle) { return; }
		var c = window.getComputedStyle(el).color;
		if (c === 'transparent' || /rgba\([^)]*,\s*0(\.0*)?\)$/.test(c)) {
			el.style.setProperty('color', '#5f6368', 'important');
		}
	}

	/* ---------- the page's own search ---------- */

	// On a results page, themes put the current search back in their own search boxes. That text isn't
	// something the visitor typed, so it never opens Predictive Search pre-filled or starts a preview.
	var CURRENT_QUERY = String(cfg.currentQuery || '').replace(/^\s+|\s+$/g, '').toLowerCase();
	function isPageQuery(v) {
		return CURRENT_QUERY !== '' && String(v || '').replace(/^\s+|\s+$/g, '').toLowerCase() === CURRENT_QUERY;
	}

	/* ---------- overlay for theme boxes and embeds ---------- */

	var overlay = null;

	function buildOverlay() {
		// Credit from the service; it also decides the spot (above the input once a free site is over its monthly searches).
		var hasBrand = !!cfg.branding;
		var brandTop = hasBrand && cfg.brandingPlace === 'above_input';
		var root = document.createElement('div');
		root.className = 'fw-si-live-overlay';
		root.setAttribute('role', 'dialog');
		root.setAttribute('aria-modal', 'true');
		root.setAttribute('aria-label', T.search || '');
		root.innerHTML =
			'<div class="fw-si-live-overlay__backdrop"></div>' +
			'<div class="fw-si-live-overlay__panel fw-si-live">' +
			'<div class="fw-si-live-overlay__box">' +
			(brandTop ? creditBox(true, false) : '') +
			'<div class="fw-si-live__bar">' +
			// Same field as the results-page search box: clear on the left, search icon on the right.
			'<div class="fw-si-live__field">' +
			'<span class="fw-si-live__field-left">' +
			'<button type="button" class="fw-si-live__clear" aria-label="' + esc(T.clearSearch) + '" title="' + esc(T.clear) + '">' +
			'<svg width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true"><path d="M13.5 4.5L4.5 13.5M4.5 4.5l9 9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>' +
			'</button>' +
			'<span class="fw-si-live__divider" aria-hidden="true">|</span>' +
			'</span>' +
			'<input type="search" class="fw-si-live__input" autocomplete="off" autocorrect="off" spellcheck="false" aria-label="' + esc(T.search) + '" />' +
			'<button type="button" class="fw-si-live__submit" aria-label="' + esc(T.search) + '">' +
			'<svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M9 16A7 7 0 1 0 9 2a7 7 0 0 0 0 14zM18 18l-4.35-4.35" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>' +
			'</button>' +
			'</div>' +
			'<button type="button" class="fw-si-live__close" aria-label="' + esc(T.close) + '" title="' + esc(T.close) + '">' +
			'<svg width="16" height="16" viewBox="0 0 18 18" fill="none" aria-hidden="true"><path d="M14 4L4 14M4 4l10 10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>' +
			'</button>' +
			'</div>' +
			'<div class="fw-si-live__tabbar"></div>' +
			'<div class="fw-si-live__scroll">' +
			'<div class="fw-si-live__body"></div>' +
			'<div class="fw-si-live__fade" aria-hidden="true"></div>' +
			'</div>' +
			'<div class="fw-si-live__see-all"></div>' +
			(hasBrand && !brandTop ? creditBox(false, false) : '') +
			'</div>' +
			'</div>';
		document.body.appendChild(root);
		var input = root.querySelector('.fw-si-live__input');
		input.setAttribute('placeholder', T.placeholder || '');
		var panel = root.querySelector('.fw-si-live-overlay__panel');
		var live = new Live({ input: input, panel: panel, previews: true, onNavigate: function () {} });
		root.querySelector('.fw-si-live-overlay__backdrop').addEventListener('click', closeOverlay);
		root.querySelector('.fw-si-live__close').addEventListener('click', closeOverlay);
		var field = root.querySelector('.fw-si-live__field');
		var syncClear = function () { field.classList.toggle('has-value', input.value !== ''); };
		root.querySelector('.fw-si-live__clear').addEventListener('click', function () {
			input.value = '';
			live.onInput();
			syncClear();
			input.focus();
		});
		root.querySelector('.fw-si-live__submit').addEventListener('click', function () { live.submit(); });
		input.addEventListener('input', syncClear);
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' || e.keyCode === 27) { closeOverlay(); }
		});
		overlay = { root: root, input: input, live: live, source: null, syncClear: syncClear };
		return overlay;
	}

	function openOverlay(sourceInput, level) {
		var o = overlay || buildOverlay();
		var form = sourceInput ? sourceInput.form : null;
		var scopeField = form ? form.querySelector('input[name="fw_scope"]') : null;
		o.source = sourceInput;
		o.live.scope = scopeField ? scopeField.value : '';
		o.live.cols = scopeColumns(o.live.scope);
		o.live.endSession('abandon');
		// Word suggestions only: never request result previews (nothing counted).
		o.live.previews = level !== 'words';
		o.live.preview = null;
		o.input.setAttribute('placeholder', (sourceInput && sourceInput.placeholder) || T.placeholder || '');
		var start = sourceInput ? sourceInput.value : '';
		o.input.value = isPageQuery(start) ? '' : start;
		o.live.lastValue = o.input.value;
		o.syncClear();
		o.root.classList.add('is-open');
		creditCheck(o.root);
		document.documentElement.classList.add('fw-si-live-locked');
		o.themeLayer = sourceInput ? themeSearchLayer(sourceInput) : null;
		if (o.themeLayer) { o.themeLayer.classList.add('fw-si-live-theme-hidden'); }
		if (sourceInput) { sourceInput.blur(); }
		o.input.focus();
		o.live.update();
	}

	function closeOverlay() {
		if (!overlay) { return; }
		overlay.root.classList.remove('is-open');
		document.documentElement.classList.remove('fw-si-live-locked');
		if (overlay.source) { overlay.source.value = overlay.input.value; }
		overlay.live.endSession('abandon');
		closeThemeLayer(overlay.themeLayer);
		overlay.themeLayer = null;
	}

	// Themes like Hoshi open their own full-screen search layer; the field inside it is what
	// triggers our overlay, so hide that layer behind ours instead of stacking two searches.
	function themeSearchLayer(el) {
		var vw = window.innerWidth || document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;
		var node = el.parentElement;
		while (node && node !== document.body) {
			var cs = window.getComputedStyle(node);
			if (cs.position === 'fixed') {
				var r = node.getBoundingClientRect();
				var shown = cs.visibility !== 'hidden' && cs.display !== 'none' && parseFloat(cs.opacity) > 0;
				return (shown && r.width >= vw * 0.8 && r.height >= vh * 0.8) ? node : null;
			}
			node = node.parentElement;
		}
		return null;
	}

	function closeThemeLayer(layer) {
		if (!layer) { return; }
		var closer = layer.querySelector('a[class*="close"], button[class*="close"]') ||
			layer.querySelector('[class*="close"] a, [class*="close"] button, [class*="close"]');
		if (closer) { closer.click(); }
		// Keep it hidden until the theme's own fade-out finishes, so it doesn't flash back.
		setTimeout(function () { layer.classList.remove('fw-si-live-theme-hidden'); }, closer ? 600 : 0);
	}

	function scopeColumns(scope) {
		var map = cfg.scopes || {};
		return scope && map[scope] ? map[scope] : [];
	}

	/* ---------- inline dropdown under a box (results page, theme boxes, Search Embeds) ---------- */

	var FLOAT_GAP = 4;
	var FLOAT_MARGIN = 8;
	var FLOAT_FLIP_SLACK = 40;
	var FLOAT_CRAMPED = 160;

	function viewportSize() {
		// visualViewport shrinks when the iOS keyboard is open. innerHeight stays full screen, so a
		// dropdown sized from it paints under the keyboard.
		var vv = window.visualViewport;
		if (vv && vv.height) {
			return {
				w: vv.width,
				h: vv.height,
				offsetTop: vv.offsetTop || 0,
				offsetLeft: vv.offsetLeft || 0
			};
		}
		return {
			w: document.documentElement.clientWidth || window.innerWidth,
			h: window.innerHeight || document.documentElement.clientHeight,
			offsetTop: 0,
			offsetLeft: 0
		};
	}

	/** A box the visitor can see, so the dropdown can sit under it (hidden/off-screen boxes use the overlay). */
	function boxOnScreen(input) {
		var r = input.getBoundingClientRect();
		var vp = viewportSize();
		return r.width > 0 && r.height > 0 && r.right > 0 && r.left < vp.w && r.bottom > 0 && r.top < vp.h;
	}

	/**
	 * Geometry for anchoring the float: Search Embed row (input + button), or input + nearby submit.
	 * Falls back to the input alone.
	 */
	function floatAnchorRect(input) {
		var embedRow = input.closest ? input.closest('.fw-si-search-embed__row') : null;
		if (embedRow) { return embedRow.getBoundingClientRect(); }
		var ir = input.getBoundingClientRect();
		var form = input.form;
		if (!form) { return ir; }
		var submit = form.querySelector('button[type="submit"], input[type="submit"], button.fw-si-search-embed__submit');
		if (!submit || submit === input) { return ir; }
		var sr = submit.getBoundingClientRect();
		if (sr.width <= 0 || sr.height <= 0) { return ir; }
		// Same control strip (not a submit buried elsewhere in a tall form).
		if (Math.abs(ir.top - sr.top) > 48 && Math.abs(ir.bottom - sr.bottom) > 48) { return ir; }
		var left = Math.min(ir.left, sr.left);
		var right = Math.max(ir.right, sr.right);
		var top = Math.min(ir.top, sr.top);
		var bottom = Math.max(ir.bottom, sr.bottom);
		return { left: left, right: right, top: top, bottom: bottom, width: right - left, height: bottom - top };
	}

	/**
	 * Fixed-position dropdown under (or above) the box, re-measured on render, scroll and resize.
	 * state.up: opened upward. Goes back under the box as soon as it fits there (or there is more room
	 * below). Turns upward on open, scroll and resize; while typing only when the space below is cramped,
	 * so a growing list doesn't jump.
	 */
	function placeFloating(input, panel, state, moved) {
		var r = floatAnchorRect(input);
		var vp = viewportSize();
		var maxW = vp.w - FLOAT_MARGIN * 2;
		// Match the search control width (input + Search button when present).
		var width = r.width;
		if (vp.w <= 640 && width < 240) { width = maxW; }
		width = Math.min(width, maxW);
		var left = Math.max(FLOAT_MARGIN, Math.min(r.left, vp.w - FLOAT_MARGIN - width));
		// getBoundingClientRect is relative to the visible area; position:fixed is relative to the layout.
		left += vp.offsetLeft;
		var below = vp.h - r.bottom - FLOAT_GAP - FLOAT_MARGIN;
		var above = r.top - FLOAT_GAP - FLOAT_MARGIN;
		var scroller = panel.querySelector('.fw-si-live__scroll');
		var keepScroll = scroller ? scroller.scrollTop : 0;
		panel.style.width = width + 'px';
		panel.style.left = left + 'px';
		// Measuring with maxHeight:none expands the panel and clears the list scroller — restore after.
		panel.style.maxHeight = 'none';
		var need = panel.scrollHeight;
		if (state.up) {
			if (need <= below || below >= above) { state.up = false; }
		} else if (need > below && above > below + FLOAT_FLIP_SLACK && (moved || below < FLOAT_CRAMPED)) {
			state.up = true;
		}
		panel.style.maxHeight = Math.max(80, state.up ? above : below) + 'px';
		panel.style.top = state.up ? 'auto' : (r.bottom + vp.offsetTop + FLOAT_GAP) + 'px';
		panel.style.bottom = state.up ? (vp.h - r.top + FLOAT_GAP) + 'px' : 'auto';
		if (scroller && keepScroll) { scroller.scrollTop = keepScroll; }
	}

	/**
	 * opts.floating: theme box or Search Embed (dropdown appended to <body>, positioned under the box,
	 * with the service credit). Without it: the results-page box (dropdown inside its own wrapper).
	 * opts.level: 'words' | 'full' for floating boxes. Returns a function that opens the dropdown.
	 */
	var closeOpenFloat = null;
	function attachInline(input, opts) {
		opts = opts || {};
		if (input.getAttribute('data-fw-si-live')) { return null; }
		input.setAttribute('data-fw-si-live', 'inline');
		var floating = !!opts.floating;
		var panel = document.createElement('div');
		if (floating) {
			var hasBrand = !!cfg.branding;
			var brandTop = hasBrand && cfg.brandingPlace === 'above_input';
			panel.className = 'fw-si-live fw-si-live--inline fw-si-live--float';
			panel.innerHTML = (brandTop ? creditBox(true, true) : '') +
				'<div class="fw-si-live__scroll">' +
				'<div class="fw-si-live__body"></div>' +
				'<div class="fw-si-live__fade" aria-hidden="true"></div>' +
				'</div>' +
				'<div class="fw-si-live__see-all"></div>' +
				(hasBrand && !brandTop ? creditBox(false, true) : '');
			document.body.appendChild(panel);
			// The browser's own autofill list would cover the dropdown.
			input.setAttribute('autocomplete', 'off');
		} else {
			var box = input.closest ? input.closest('.fw-si-serp-search-box') || input.parentNode : input.parentNode;
			panel.className = 'fw-si-live fw-si-live--inline';
			panel.innerHTML = '<div class="fw-si-live__scroll">' +
				'<div class="fw-si-live__body"></div>' +
				'<div class="fw-si-live__fade" aria-hidden="true"></div>' +
				'</div>' +
				'<div class="fw-si-live__see-all"></div>';
			box.style.position = box.style.position || 'relative';
			box.appendChild(panel);
		}
		var form = input.form;
		var scopeField = form ? form.querySelector('input[name="fw_scope"]') : null;
		var live = new Live({
			input: input,
			panel: panel,
			scope: scopeField ? scopeField.value : '',
			previews: floating ? opts.level !== 'words' : cfg.serpMode === 'full'
		});
		live.cols = scopeColumns(live.scope);
		// The page's search already in the box: focusing it shows nothing new until the visitor types.
		if (isPageQuery(input.value)) { live.lastValue = input.value; }
		var state = { up: false };
		var isOpen = function () { return panel.classList.contains('is-open'); };
		var place = function (moved) {
			if (!floating || !isOpen() || panel.getAttribute('data-has-content') !== '1') { return; }
			placeFloating(input, panel, state, !!moved);
		};
		var open = function () {
			// The theme or results page may change the value without an input event (e.g. its own clear button).
			if (input.value !== live.lastValue) { live.onInput(); }
			if (floating) {
				// Only one box's dropdown at a time.
				if (closeOpenFloat && closeOpenFloat !== close) { closeOpenFloat(); }
				closeOpenFloat = close;
			}
			panel.classList.add('is-open');
			creditCheck(panel);
			input.setAttribute('aria-expanded', panel.getAttribute('data-has-content') === '1' ? 'true' : 'false');
			place(true);
		};
		var close = function () {
			panel.classList.remove('is-open');
			input.setAttribute('aria-expanded', 'false');
			input.removeAttribute('aria-activedescendant');
			state.up = false;
		};
		var isOutside = function (target) {
			if (!isOpen() || target === input || panel.contains(target)) { return false; }
			// Native <select> menus paint outside the panel; keep open while a panel select is active.
			var ae = document.activeElement;
			return !(ae && panel.contains(ae) && (ae.tagName === 'SELECT' || (ae.closest && ae.closest('.fw-si-live__vars'))));
		};
		// iOS sends no mousedown for a tap on plain text, and once results put the keyboard
		// away there is no blur either: close on a tap outside (a scroll moves the finger).
		var touchAt = null;
		document.addEventListener('touchstart', function (e) {
			var t = e.touches && e.touches.length === 1 ? e.touches[0] : null;
			touchAt = t ? { x: t.clientX, y: t.clientY } : null;
		}, { capture: true, passive: true });
		document.addEventListener('touchend', function (e) {
			var start = touchAt;
			var t = e.changedTouches && e.changedTouches[0];
			touchAt = null;
			if (!start || !t || Math.abs(t.clientX - start.x) > 10 || Math.abs(t.clientY - start.y) > 10) { return; }
			if (isOutside(e.target)) { close(); }
		}, { capture: true, passive: true });
		if (floating) {
			// Enter and word clicks go to the SearchUs results page (Live default); the form's own button keeps the session.
			live.onRender = function () {
				// A reply can land after the dropdown closed.
				if (!isOpen()) { input.setAttribute('aria-expanded', 'false'); return; }
				place();
				live.syncScrollFade();
			};
			if (form) {
				form.addEventListener('submit', function () {
					var q = live.submitQuery();
					if (q !== '') { input.value = q; }
					if (!live.session) { return; }
					var hidden = form.querySelector('input[name="fw_ls"]') || document.createElement('input');
					hidden.type = 'hidden';
					hidden.name = 'fw_ls';
					hidden.value = live.session;
					form.appendChild(hidden);
					live.endSession();
				});
			}
			input.addEventListener('input', function () {
				if (!isOpen()) { open(); }
			});
			input.addEventListener('keydown', function (e) {
				var k = e.key || e.keyCode;
				if ((k === 'Escape' || k === 27) && isOpen()) {
					// Close only; a search field would otherwise also clear its text.
					e.preventDefault();
					close();
				} else if ((k === 'ArrowDown' || k === 40) && !isOpen()) {
					open();
				}
			});
			var follow = function (e) {
				if (!isOpen()) { return; }
				// Scrolling the result list must not re-place the panel (that was snapping scrollTop to 0).
				if (e && e.target && panel.contains(e.target)) { return; }
				var r = input.getBoundingClientRect();
				if (r.bottom < 0 || r.top > viewportSize().h) { close(); return; }
				place(true);
			};
			// When the keyboard opens, slide the field toward the top so the list has room under it.
			var liftForKeyboard = function () {
				var vv = window.visualViewport;
				if (!vv || !vv.height || !isOpen()) { return; }
				var layout = window.innerHeight || vv.height;
				if (layout - vv.height < 80) { return; }
				var r = input.getBoundingClientRect();
				if (r.top > 24) { window.scrollBy(0, r.top - 8); }
			};
			// Capture: scrolling inside any container (sticky headers, drawers) moves the box too.
			window.addEventListener('scroll', follow, true);
			window.addEventListener('resize', follow);
			// iOS fires these when the keyboard opens; window resize often does not.
			if (window.visualViewport) {
				window.visualViewport.addEventListener('resize', function () {
					liftForKeyboard();
					follow();
				});
				window.visualViewport.addEventListener('scroll', follow);
			}
			document.addEventListener('mousedown', function (e) {
				if (isOutside(e.target)) { close(); }
			}, true);
		} else {
			live.submit = function () {
				if (!form) { return; }
				var q = live.submitQuery();
				if (q === '') { return; }
				input.value = q;
				if (live.session) {
					var hidden = form.querySelector('input[name="fw_ls"]') || document.createElement('input');
					hidden.type = 'hidden';
					hidden.name = 'fw_ls';
					hidden.value = live.session;
					form.appendChild(hidden);
				}
				live.endSession();
				clearTimeout(live.serpTimer);
				form.submit();
			};
			// Results page box: the search on screen, so "Search for …" only offers something new.
			live.serpShown = trimQ(input.value);
			// Reopen after the dropdown closed for an in-place update.
			input.addEventListener('input', function () {
				if (!isOpen()) { open(); }
			});
			var serpMain = input.closest ? input.closest('.fw-si-serp-main') : null;
			var serpInner = serpMain ? serpMain.querySelector('.fw-si-serp-inner') : null;
			if (cfg.serpMode === 'instant' && parseInt(cfg.serpRecovery, 10) !== 1 && serpMain && serpInner && form && form.parentNode === serpInner &&
				!serpMain.classList.contains('fw-si-serp-main--404-recovery') && window.DOMParser && window.history && window.history.pushState) {
				live.serpInstant = true;
				live.serpMain = serpMain;
				live.serpInner = serpInner;
				live.closePanel = close;
				var status = document.createElement('p');
				status.className = 'fw-si-serp-live-status';
				status.setAttribute('role', 'status');
				status.setAttribute('aria-live', 'polite');
				serpInner.insertBefore(status, form.nextSibling);
				live.serpStatusEl = status;
				window.addEventListener('popstate', function (e) { live.serpPopState(e.state); });
			}
		}
		input.addEventListener('focus', open);
		input.addEventListener('blur', function () {
			if (live.keepOpenOnBlur) {
				live.keepOpenOnBlur = false;
				return;
			}
			setTimeout(function () {
				// Floating: focus may have come straight back, or only the window lost focus.
				if (floating && document.activeElement === input) { return; }
				// Keep open while using Color/Size selects (or any control) inside the panel.
				if (floating && panel.contains(document.activeElement)) { return; }
				close();
			}, 150);
		});
		return open;
	}

	/* ---------- wiring ---------- */

	// Header, navigation and mobile/off-canvas menus, plus header search popups some themes
	// render outside the header (Astra, Kadence, Blocksy, Botiga).
	var HEADER_AREAS = 'header, nav, [role="banner"], [role="navigation"], #masthead, .site-header, .main-navigation, ' +
		'.mobile-menu, .mobile-navigation, [class*="offcanvas"], [class*="off-canvas"], [class*="side-menu"], .menu-drawer, #mobile-menu, #mobile-drawer, ' +
		'.ast-mobile-popup-drawer, .ct-panel, .botiga-offcanvas-menu, ' +
		'.ast-search-box, #search-drawer, #search-modal, .header-search-form';
	var FOOTER_AREAS = 'footer, [role="contentinfo"], #colophon, .site-footer';
	// Inside content, or page/post title areas: <header> / <nav> there is not site header.
	var NOT_SITE_HEADER = 'main, article, [role="main"], .page-header, .entry-header, .archive-header, .woocommerce-page-header, .woocommerce-products-header';
	var lastHeaderClick = 0;

	function closestIn(el, sel) {
		if (!el || !el.closest) { return null; }
		try { return el.closest(sel); } catch (e) { return null; }
	}

	function inCustomHeader(el) {
		return HEADER_SELECTOR !== '' && !!closestIn(el, HEADER_SELECTOR);
	}

	function inHeaderArea(el) {
		var area = closestIn(el, HEADER_AREAS);
		while (area) {
			// <body>/<html> carry theme layout classes (e.g. "…-side-menu-slide…") that the class* matches would catch.
			if (area !== document.body && area !== document.documentElement &&
				!((area.tagName === 'HEADER' || area.tagName === 'NAV') && closestIn(area, NOT_SITE_HEADER))) {
				return true;
			}
			area = closestIn(area.parentElement, HEADER_AREAS);
		}
		return false;
	}

	function isHeaderBox(el) {
		if (inCustomHeader(el)) { return true; }
		if (lastHeaderClick && new Date().getTime() - lastHeaderClick < HEADER_CLICK_MS) { return true; }
		if (closestIn(el, FOOTER_AREAS)) { return false; }
		return inHeaderArea(el);
	}

	/** Level for a focused field: 'off' for anything Predictive Search should leave alone. */
	function levelFor(el) {
		if (!el || el.tagName !== 'INPUT') { return 'off'; }
		// "inline": already has the results-page dropdown. "off": a Search Embed with live search turned off.
		var mark = el.getAttribute('data-fw-si-live');
		if (mark === 'inline' || mark === 'off') { return 'off'; }
		if (el.classList.contains('fw-si-live__input')) { return 'off'; }
		if (el.classList.contains('fw-si-search-embed__input')) {
			// Embed markup without a level (e.g. a page cached before levels existed) always had full.
			return levelOf(el.getAttribute('data-fw-si-live-level')) || 'full';
		}
		if (el.name !== 's' || !el.form || closestIn(el, '#wpadminbar')) { return 'off'; }
		return isHeaderBox(el) ? HEADER_LEVEL : BODY_LEVEL;
	}

	function isSearchInput(el) {
		return levelFor(el) !== 'off';
	}

	// A theme's "open search" icon/button (e.g. a header magnifier). Detected by markup, not by
	// theme name, so the theme's own search popup never gets a chance to open.
	function searchTrigger(target) {
		var el = target && target.closest ? target.closest('a, button, [role="button"]') : null;
		if (!el || el.form || el.type === 'submit') { return null; }
		if (el.closest('.fw-si-live-overlay, .fw-si-live--inline, #wpadminbar')) { return null; }
		if (el.tagName === 'A') {
			var href = el.getAttribute('href') || '';
			if (href !== '' && href.charAt(0) !== '#' && href.indexOf('javascript:') !== 0) { return null; }
		}
		var sig = [el.getAttribute('class'), el.id, el.getAttribute('aria-label'), el.getAttribute('title')].join(' ');
		var icon = el.querySelector('[class*="search"]');
		if (icon) { sig += ' ' + icon.getAttribute('class'); }
		if (!/search/i.test(sig) || /close/i.test(sig)) { return null; }
		return el;
	}

	function searchInputNear(el) {
		var node = el.parentElement;
		for (var depth = 0; node && depth < 6; depth++, node = node.parentElement) {
			var found = node.querySelectorAll('input');
			for (var i = 0; i < found.length; i++) { if (isSearchInput(found[i])) { return found[i]; } }
		}
		var all = document.querySelectorAll('input[name="s"]');
		for (var j = 0; j < all.length; j++) { if (isSearchInput(all[j])) { return all[j]; } }
		return null;
	}

	function init() {
		if (ON_SERP && cfg.serpMode !== 'off') {
			var serpInputs = document.querySelectorAll('.fw-si-serp-search-input');
			for (var i = 0; i < serpInputs.length; i++) { attachInline(serpInputs[i]); }
		} else if (ON_SERP) {
			var off = document.querySelectorAll('.fw-si-serp-search-input');
			for (var j = 0; j < off.length; j++) { off[j].setAttribute('data-fw-si-live', 'inline'); }
		}
		// Capture phase so the overlay opens before a theme's own focus handlers run.
		document.addEventListener('focusin', function (e) {
			var level = levelFor(e.target);
			if (level === 'off') { return; }
			// Themes often focus their own search field again after opening it; keep typing in the overlay.
			if (overlay && overlay.root.classList.contains('is-open')) {
				e.target.blur();
				overlay.input.focus();
				return;
			}
			// A box the visitor can see keeps working as itself, with the dropdown under it.
			if (boxOnScreen(e.target)) {
				var openInline = attachInline(e.target, { floating: true, level: level });
				if (openInline) { openInline(); }
				return;
			}
			openOverlay(e.target, level);
		}, true);
		// Window capture runs before any theme click handler (direct or delegated).
		window.addEventListener('click', function (e) {
			var clicked = closestIn(e.target, 'a, button, [role="button"]');
			var inHeader = !!clicked && (inCustomHeader(clicked) || inHeaderArea(clicked));
			if (inHeader) { lastHeaderClick = new Date().getTime(); }
			var trigger = searchTrigger(e.target);
			if (!trigger) { return; }
			// Header icons follow Header search; any other search icon follows Body search boxes.
			var level = inHeader ? HEADER_LEVEL : BODY_LEVEL;
			if (level === 'off') { return; }
			e.preventDefault();
			e.stopImmediatePropagation();
			e.stopPropagation();
			if (!(overlay && overlay.root.classList.contains('is-open'))) { openOverlay(searchInputNear(trigger), level); }
		}, true);
		document.addEventListener('keydown', function (e) {
			if ((e.key === 'Escape' || e.keyCode === 27) && overlay && overlay.root.classList.contains('is-open')) {
				closeOverlay();
			}
		});
		window.addEventListener('focus', function () {
			if (overlay && overlay.root.classList.contains('is-open') && document.activeElement !== overlay.input) {
				overlay.input.focus();
			}
		});
		// Leaving the page (or closing the tab) with previews still showing ends that session.
		window.addEventListener('pagehide', function () {
			for (var k = 0; k < allLives.length; k++) {
				if (allLives[k].session) { allLives[k].endSession('abandon'); }
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
