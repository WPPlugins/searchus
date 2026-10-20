/**
 * SERP: extend .fw-si-serp-main min-height only when in-flow content is shorter than the viewport
 * so short result pages fill the screen without guessing header/footer sizes (theme-agnostic).
 *
 * Uses document.body getBoundingClientRect().bottom vs innerHeight — not scrollHeight on html/body.
 * Themes often set html { height: 100% }; then root scrollHeight matches the viewport even when
 * the real header + content + footer block is shorter, which falsely zeroes the fill gap.
 *
 * @package FunnelWon_Search_Engine
 */
(function () {
  var debounceTimer = null;

  function fwSiViewportHeight() {
    return window.innerHeight || document.documentElement.clientHeight || 0;
  }

  function fwSiApplySerpMainMinHeight() {
    var main = document.querySelector('.fw-si-serp-main');
    if (!main) {
      return;
    }
    main.style.minHeight = '';
    var vh = fwSiViewportHeight();
    if (vh < 1) {
      return;
    }
    var body = document.body;
    if (!body) {
      return;
    }
    // Bottom of the body's border box in viewport coordinates (in-flow layout; short page => below vh).
    var contentBottom = body.getBoundingClientRect().bottom;
    if (contentBottom >= vh - 2) {
      return;
    }
    var gap = vh - contentBottom;
    if (gap <= 0) {
      return;
    }
    var cur = main.offsetHeight;
    var next = cur + gap;
    if (next < cur) {
      next = cur;
    }
    main.style.minHeight = Math.floor(next) + 'px';
  }

  function fwSiOnResize() {
    if (debounceTimer) {
      window.clearTimeout(debounceTimer);
    }
    debounceTimer = window.setTimeout(function () {
      debounceTimer = null;
      fwSiApplySerpMainMinHeight();
    }, 100);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', fwSiApplySerpMainMinHeight);
  } else {
    fwSiApplySerpMainMinHeight();
  }
  window.addEventListener('load', fwSiApplySerpMainMinHeight);
  window.addEventListener('resize', fwSiOnResize);
  document.addEventListener('fw-si-serp-updated', fwSiApplySerpMainMinHeight);
  window.setTimeout(fwSiApplySerpMainMinHeight, 100);
})();
