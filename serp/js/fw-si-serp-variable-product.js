/**
 * SearchUs SERP — variable product color/size pickers (in-stock, two-way filtering) + Buy Now.
 */
(function () {
  'use strict';

  function parseMatrix(root) {
    var raw = root.getAttribute('data-fw-si-variations') || '';
    if (!raw) return null;
    try {
      return JSON.parse(raw);
    } catch (e) {
      return null;
    }
  }

  function getSelections(root) {
    var out = {};
    root.querySelectorAll('.fw-si-serp-var-select').forEach(function (sel) {
      var key = sel.getAttribute('data-attr-key') || '';
      if (!key) return;
      out[key] = (sel.value || '').toString();
    });
    return out;
  }

  function matchesConstraints(vAttrs, selections, ignoreKey) {
    if (!vAttrs) return false;
    for (var k in selections) {
      if (!Object.prototype.hasOwnProperty.call(selections, k)) continue;
      if (ignoreKey && k === ignoreKey) continue;
      var val = selections[k];
      if (!val) continue;
      if ((vAttrs[k] || '').toString() !== val) return false;
    }
    return true;
  }

  function eligibleVariations(matrix, selections, ignoreKey) {
    var list = (matrix && matrix.variations) || [];
    return list.filter(function (v) {
      return matchesConstraints(v.attrs || {}, selections, ignoreKey);
    });
  }

  function optionMapFromVars(vars, attrKey) {
    var map = {};
    vars.forEach(function (v) {
      var attrs = v.attrs || {};
      var labels = v.labels || {};
      var slug = (attrs[attrKey] || '').toString();
      if (!slug) return;
      if (!map[slug]) {
        map[slug] = (labels[attrKey] || slug).toString();
      }
    });
    return map;
  }

  function rebuildSelect(sel, optionMap, keepValue) {
    var key = sel.getAttribute('data-attr-key') || '';
    var labelEl = sel.closest('label');
    var labelText = 'option';
    if (labelEl) {
      var span = labelEl.querySelector('.fw-si-serp-var-label');
      if (span && span.textContent) labelText = span.textContent.trim();
    }
    var placeholder = sel.querySelector('option[value=""]');
    var placeholderText = placeholder
      ? placeholder.textContent
      : 'Select ' + labelText;

    var current = keepValue || sel.value || '';
    sel.innerHTML = '';
    var empty = document.createElement('option');
    empty.value = '';
    empty.textContent = placeholderText;
    sel.appendChild(empty);

    var keys = Object.keys(optionMap).sort(function (a, b) {
      return optionMap[a].localeCompare(optionMap[b], undefined, {
        numeric: true,
        sensitivity: 'base',
      });
    });
    keys.forEach(function (slug) {
      var opt = document.createElement('option');
      opt.value = slug;
      opt.textContent = optionMap[slug];
      sel.appendChild(opt);
    });

    if (current && optionMap[current]) {
      sel.value = current;
    } else {
      sel.value = '';
    }
  }

  function findExactMatch(matrix, selections) {
    var attrs = (matrix && matrix.attributes) || [];
    for (var i = 0; i < attrs.length; i++) {
      var key = attrs[i] && attrs[i].key;
      if (!key || !(selections[key] || '').toString()) return null;
    }
    var vars = (matrix && matrix.variations) || [];
    for (var j = 0; j < vars.length; j++) {
      if (matchesConstraints(vars[j].attrs || {}, selections, null)) {
        return vars[j];
      }
    }
    return null;
  }

  function setBuyState(root, matrix, match) {
    var btn = root.querySelector('.fw-si-serp-var-buy');
    if (!btn) return;
    var buyLabel = btn.getAttribute('data-buy-label') || 'Buy Now';
    var chooseLabel = btn.getAttribute('data-choose-label') || 'Select options';

    if (match && match.buy_url) {
      btn.href = match.buy_url;
      btn.classList.remove('fw-si-serp-product-btn--disabled');
      btn.removeAttribute('aria-disabled');
      var price = (match.price_text || '').toString();
      btn.textContent = price ? buyLabel + ' ' + price : buyLabel;
      btn.setAttribute('data-variation-id', String(match.id || ''));
    } else {
      btn.href = '#';
      btn.classList.add('fw-si-serp-product-btn--disabled');
      btn.setAttribute('aria-disabled', 'true');
      btn.textContent = chooseLabel;
      btn.removeAttribute('data-variation-id');
    }
  }

  function updateThumb(root, match) {
    if (!match || !match.image) return;
    var card = root.closest('.fw-si-serp-result');
    if (!card) return;
    var img =
      card.querySelector('.fw-si-serp-result-thumb img') ||
      card.querySelector('img.fw-si-serp-result-thumb') ||
      card.querySelector('.fw-si-serp-result-thumb-link img');
    if (img && match.image) {
      img.src = match.image;
      if (img.getAttribute('srcset')) img.removeAttribute('srcset');
    }
  }

  function refreshRoot(root) {
    var matrix = parseMatrix(root);
    if (!matrix || !matrix.variations) return;

    var selections = getSelections(root);
    var attrs = matrix.attributes || [];

    attrs.forEach(function (adef) {
      var key = adef && adef.key;
      if (!key) return;
      var sel = root.querySelector(
        '.fw-si-serp-var-select[data-attr-key="' +
          key.replace(/"/g, '') +
          '"]'
      );
      if (!sel) return;
      // Two-way: only values that appear on variations matching other selected attrs.
      var eligible = eligibleVariations(matrix, selections, key);
      var optionMap = optionMapFromVars(eligible, key);
      rebuildSelect(sel, optionMap, selections[key] || '');
    });

    // Re-read after rebuild (may have cleared invalid size after color change).
    selections = getSelections(root);
    var match = findExactMatch(matrix, selections);
    setBuyState(root, matrix, match);
    if (match) updateThumb(root, match);
  }

  function onBuyClick(e) {
    var btn = e.currentTarget;
    if (!btn || btn.getAttribute('aria-disabled') === 'true') {
      e.preventDefault();
      return;
    }
    var href = btn.getAttribute('href') || '';
    if (!href || href === '#') {
      e.preventDefault();
    }
  }

  function initRoot(root) {
    if (root.getAttribute('data-fw-si-var-ready') === '1') return;
    root.setAttribute('data-fw-si-var-ready', '1');

    root.querySelectorAll('.fw-si-serp-var-select').forEach(function (sel) {
      sel.addEventListener('change', function () {
        refreshRoot(root);
      });
    });
    var btn = root.querySelector('.fw-si-serp-var-buy');
    if (btn) {
      btn.addEventListener('click', onBuyClick);
    }
    refreshRoot(root);
  }

  function initAll(scope) {
    var base = scope || document;
    base.querySelectorAll('[data-fw-si-variable-product]').forEach(initRoot);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      initAll(document);
    });
  } else {
    initAll(document);
  }

  // Continuous scroll / dynamic SERP injects.
  if (typeof MutationObserver !== 'undefined') {
    var obs = new MutationObserver(function (mutations) {
      mutations.forEach(function (m) {
        m.addedNodes.forEach(function (node) {
          if (node.nodeType !== 1) return;
          if (node.matches && node.matches('[data-fw-si-variable-product]')) {
            initRoot(node);
          } else if (node.querySelectorAll) {
            node
              .querySelectorAll('[data-fw-si-variable-product]')
              .forEach(initRoot);
          }
        });
      });
    });
    if (document.body) {
      obs.observe(document.body, { childList: true, subtree: true });
    } else {
      document.addEventListener('DOMContentLoaded', function () {
        obs.observe(document.body, { childList: true, subtree: true });
      });
    }
  }

  window.fwSiSerpVariableProducts = { initAll: initAll };
})();
