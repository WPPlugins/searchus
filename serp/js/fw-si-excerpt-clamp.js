/**
 * Excerpt truncation: 2 lines max, "Read more" always visible at end of line 2.
 * Uses binary search to find max chars that fit. Runs on load and resize.
 *
 * Timer: Uses window.load (not DOMContentLoaded) so layout is ready — fonts, styles,
 * and computed dimensions are correct. DOMContentLoaded can fire before layout is done,
 * causing wrong clientHeight and missing "Read more" on initial desktop load.
 *
 * COUPLED with CSS: .fw-si-excerpt line-height and max-height must stay in sync.
 * CSS uses line-height: 1.4 and max-height: calc(1.4em * 2).
 * If you change line-height, update max-height to calc({value}em * 2).
 */
(function () {
  'use strict';

  function clampExcerpt(el) {
    var textEl = el.querySelector('.fw-si-text');
    var linkEl = el.querySelector('.fw-si-read-more');
    if (!textEl || !linkEl) return;

    if (!textEl.getAttribute('data-full-text')) {
      textEl.setAttribute('data-full-text', textEl.textContent.replace(/^\s+|\s+$/g, ''));
    }

    var fullText = textEl.getAttribute('data-full-text');
    textEl.textContent = fullText;

    var maxHeight = el.clientHeight;

    /* Skip if layout not ready (container has no height yet). */
    if (maxHeight === 0) return;
    if (el.scrollHeight <= maxHeight) return;

    var low = 0;
    var high = fullText.length;
    var best = '';
    var mid;
    var slice;

    while (low <= high) {
      mid = Math.floor((low + high) / 2);
      slice = fullText.slice(0, mid).replace(/\s+$/, '') + '\u2026';
      textEl.textContent = slice;

      if (el.scrollHeight <= maxHeight) {
        best = slice;
        low = mid + 1;
      } else {
        high = mid - 1;
      }
    }

    textEl.textContent = best;
  }

  function applyAll() {
    var els = document.querySelectorAll('[data-readmore]');
    for (var i = 0; i < els.length; i++) {
      clampExcerpt(els[i]);
    }
  }

  var resizeTimer;
  function onResize() {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(applyAll, 100);
  }

  if (window.addEventListener) {
    window.addEventListener('resize', onResize);
    // Results updated in place (Update results as you type).
    document.addEventListener('fw-si-serp-updated', applyAll);
    if (document.readyState === 'complete') {
      applyAll();
    } else {
      window.addEventListener('load', applyAll);
    }
  }
})();
