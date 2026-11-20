/**
 * SERP Auto Width: match theme header/footer content width (and break out of a
 * narrower parent when needed). Custom/Full Width are handled in PHP/CSS.
 */
(function () {
	'use strict';

	var cfg = window.fwSiSerpFrame || {};
	if (cfg.mode !== 'auto') {
		return;
	}

	var MIN_PX = Math.max(400, parseInt(cfg.minPx, 10) || 800);
	var MOBILE_BP = Math.max(320, parseInt(cfg.mobileBp, 10) || 639);
	var SERP_SEL = '.fw-si-serp-main';
	var applied = {
		maxWidth: '',
		width: '',
		marginLeft: '',
		marginRight: '',
		boxSizing: '',
		position: '',
		left: ''
	};

	function viewportWidth() {
		return document.documentElement.clientWidth || window.innerWidth || 0;
	}

	function chromeRoots() {
		var list = [];
		var seen = {};
		function add(el) {
			if (!el || seen[el]) {
				return;
			}
			seen[el] = 1;
			list.push(el);
		}
		add(document.getElementById('header'));
		add(document.querySelector('header'));
		add(document.querySelector('[role="banner"]'));
		add(document.getElementById('footer'));
		add(document.querySelector('footer'));
		add(document.querySelector('[role="contentinfo"]'));
		return list;
	}

	/**
	 * Largest stable content plate in header/footer that is not full-bleed viewport.
	 * Themes differ (Blocksy ct-container, Astra, Kadence, core groups) — measure rendered boxes.
	 */
	function measureSiteContentWidth() {
		var vw = viewportWidth();
		if (vw < 1) {
			return 0;
		}
		var floor = Math.min(MIN_PX, vw * 0.55);
		var ceiling = vw * 0.985;
		var widths = [];
		var i;
		var j;
		var roots = chromeRoots();
		var sel =
			'nav, .menu, .entry-content, .ct-container, .ct-container-full, .ast-container, ' +
			'.site-container, .site-content, .container, .wrap, .inner-container, ' +
			'.wp-block-group, .wp-block-group__inner-container, .wp-block-columns, ' +
			'.kb-row-layout-wrap, .kadence-container, .elementor-section, .e-con';

		for (i = 0; i < roots.length; i++) {
			var root = roots[i];
			var nodes = root.querySelectorAll(sel);
			for (j = 0; j < nodes.length; j++) {
				var r = nodes[j].getBoundingClientRect();
				if (r.width >= floor && r.width <= ceiling && r.height >= 12) {
					widths.push(r.width);
				}
			}
			// Fallback: root’s own content box if it is a mid-width plate.
			var rr = root.getBoundingClientRect();
			if (rr.width >= floor && rr.width <= ceiling && rr.height >= 12) {
				widths.push(rr.width);
			}
		}

		if (!widths.length) {
			return 0;
		}
		widths.sort(function (a, b) {
			return b - a;
		});
		// Prefer the widest content plate (header nav row), not a skinny nested column.
		return Math.round(widths[0]);
	}

	function rememberStyles(el) {
		applied.maxWidth = el.style.maxWidth;
		applied.width = el.style.width;
		applied.marginLeft = el.style.marginLeft;
		applied.marginRight = el.style.marginRight;
		applied.boxSizing = el.style.boxSizing;
		applied.position = el.style.position;
		applied.left = el.style.left;
	}

	function clearInline(el) {
		el.style.maxWidth = applied.maxWidth;
		el.style.width = applied.width;
		el.style.marginLeft = applied.marginLeft;
		el.style.marginRight = applied.marginRight;
		el.style.boxSizing = applied.boxSizing;
		el.style.position = applied.position;
		el.style.left = applied.left;
	}

	function applyFrame(el, targetPx) {
		var parent = el.parentElement;
		var parentW = parent ? parent.getBoundingClientRect().width : targetPx;
		var vw = viewportWidth();
		var target = Math.min(targetPx, vw);
		if (target < 1) {
			return;
		}

		el.style.boxSizing = 'border-box';
		el.style.maxWidth = target + 'px';
		el.style.width = '100%';
		el.style.position = '';
		el.style.left = '';

		if (parentW + 1 < target) {
			// Parent is narrower than header plate — expand equally past parent edges.
			var expand = (target - parentW) / 2;
			el.style.width = target + 'px';
			el.style.maxWidth = Math.min(target, vw) + 'px';
			el.style.marginLeft = -expand + 'px';
			el.style.marginRight = -expand + 'px';
		} else {
			el.style.marginLeft = 'auto';
			el.style.marginRight = 'auto';
		}
	}

	function sync() {
		var el = document.querySelector(SERP_SEL);
		if (!el) {
			return;
		}
		if (!el.getAttribute('data-fw-si-frame-remembered')) {
			rememberStyles(el);
			el.setAttribute('data-fw-si-frame-remembered', '1');
		}

		var vw = viewportWidth();
		if (vw <= MOBILE_BP) {
			clearInline(el);
			return;
		}

		var siteW = measureSiteContentWidth();
		if (siteW < MIN_PX) {
			clearInline(el);
			return;
		}
		applyFrame(el, siteW);
	}

	var scheduled = false;
	function schedule() {
		if (scheduled) {
			return;
		}
		scheduled = true;
		requestAnimationFrame(function () {
			scheduled = false;
			sync();
		});
	}

	function boot() {
		sync();
		window.addEventListener('resize', schedule, { passive: true });
		if (typeof ResizeObserver === 'function') {
			var ro = new ResizeObserver(schedule);
			chromeRoots().forEach(function (root) {
				try {
					ro.observe(root);
				} catch (e) { /* ignore */ }
			});
			var serp = document.querySelector(SERP_SEL);
			if (serp && serp.parentElement) {
				try {
					ro.observe(serp.parentElement);
				} catch (e2) { /* ignore */ }
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
