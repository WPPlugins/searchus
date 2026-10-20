/**
 * SERP product facet drawer: open/close, live secondary facets, Apply URL.
 *
 * Secondary facets (price / attrs / sizes) rebuild immediately when category
 * checkboxes change, using an embedded product index (no Apply required for UI).
 * Apply still navigates with CSV query params for server-side filtering.
 */
(function () {
  'use strict';

  var PRICE_INPUT_FLOOR = 0;
  var PRICE_INPUT_CEILING = 100000000;

  var APPAREL_SIZES = {
    xxxs: 1, xxs: 2, xs: 3, s: 4, m: 5, l: 6, xl: 7, xxl: 8, xxxl: 9, xxxxl: 10,
    '2xl': 8, '3xl': 9, '4xl': 10, '5xl': 11, '6xl': 12,
    'one-size': 50, onesize: 50, os: 50, osfa: 50
  };

  function qs(root, sel) {
    return (root || document).querySelector(sel);
  }

  function qsa(root, sel) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function sizeKind(slug) {
    slug = String(slug || '').toLowerCase().trim();
    if (!slug) {
      return 'other';
    }
    if (/^[0-9]{1,2}(?:\.[05])?$/.test(slug)) {
      return 'shoe';
    }
    if (APPAREL_SIZES[slug] != null) {
      return 'apparel';
    }
    if (/^(?:xx?x?s|x?s|m|x?l|xx?x?l|\d+x\.?l)$/i.test(slug)) {
      return 'apparel';
    }
    return 'other';
  }

  function sortSizeOpts(list, family) {
    list = list.slice();
    list.sort(function (a, b) {
      if (family === 'footwear') {
        var na = parseFloat(a.slug);
        var nb = parseFloat(b.slug);
        if (!isNaN(na) && !isNaN(nb) && na !== nb) {
          return na - nb;
        }
      } else {
        var oa = APPAREL_SIZES[String(a.slug).toLowerCase()];
        var ob = APPAREL_SIZES[String(b.slug).toLowerCase()];
        if (oa != null && ob != null && oa !== ob) {
          return oa - ob;
        }
        if (oa != null && ob == null) {
          return -1;
        }
        if (oa == null && ob != null) {
          return 1;
        }
      }
      if (b.count !== a.count) {
        return b.count - a.count;
      }
      return String(a.label).localeCompare(String(b.label));
    });
    return list;
  }

  function money(n) {
    return String(Math.round(Number(n) || 0));
  }

  function fmtMoney(i18n, a, b) {
    var tpl = (i18n && i18n.price_sep) || '%1$s – %2$s';
    return tpl.replace('%1$s', money(a)).replace('%2$s', money(b));
  }

  function productInCats(product, catIds) {
    if (!catIds.length) {
      return false;
    }
    var set = {};
    (product.cats || []).forEach(function (c) {
      set[String(c)] = true;
    });
    for (var i = 0; i < catIds.length; i++) {
      if (set[String(catIds[i])]) {
        return true;
      }
    }
    return false;
  }

  function readChecked(form, sel) {
    return qsa(form, sel).map(function (el) {
      return el.value;
    }).filter(Boolean);
  }

  function collectDrawerSelection(form, preserved) {
    preserved = preserved || {};
    var attrs = {};
    qsa(form, 'input[data-fw-si-facet="attr"]:checked').forEach(function (el) {
      var tax = el.getAttribute('data-fw-si-attr-tax') || '';
      if (!tax || !el.value) {
        return;
      }
      if (!attrs[tax]) {
        attrs[tax] = [];
      }
      attrs[tax].push(el.value);
    });
    Object.keys(preserved.attrs || {}).forEach(function (tax) {
      if (!attrs[tax]) {
        attrs[tax] = (preserved.attrs[tax] || []).slice();
      }
    });

    var sizeApparel = readChecked(form, 'input[data-fw-si-facet="size"][data-fw-si-size-family="apparel"]:checked');
    var sizeFootwear = readChecked(form, 'input[data-fw-si-facet="size"][data-fw-si-size-family="footwear"]:checked');
    var sizeHat = readChecked(form, 'input[data-fw-si-facet="size"][data-fw-si-size-family="hat"]:checked');
    if (!sizeApparel.length && preserved.size_apparel) {
      sizeApparel = preserved.size_apparel.slice();
    }
    if (!sizeFootwear.length && preserved.size_footwear) {
      sizeFootwear = preserved.size_footwear.slice();
    }
    if (!sizeHat.length && preserved.size_hat) {
      sizeHat = preserved.size_hat.slice();
    }

    var minEl = qs(form, '[data-fw-si-price-min]');
    var maxEl = qs(form, '[data-fw-si-price-max]');
    var min = minEl ? parseFloat(minEl.value) : NaN;
    var max = maxEl ? parseFloat(maxEl.value) : NaN;
    if (isNaN(min) && preserved.min != null && preserved.min !== '') {
      min = parseFloat(preserved.min);
    }
    if (isNaN(max) && preserved.max != null && preserved.max !== '') {
      max = parseFloat(preserved.max);
    }

    return {
      attrs: attrs,
      size_apparel: sizeApparel,
      size_footwear: sizeFootwear,
      size_hat: sizeHat,
      min: isNaN(min) ? null : min,
      max: isNaN(max) ? null : max
    };
  }

  function isSlugSelected(slug, selected) {
    if (!selected || !selected.length) {
      return false;
    }
    var slugL = String(slug).toLowerCase();
    for (var i = 0; i < selected.length; i++) {
      var s = String(selected[i]);
      if (s === slug || s.toLowerCase() === slugL) {
        return true;
      }
      if (!isNaN(parseFloat(s)) && !isNaN(parseFloat(slug)) && parseFloat(s) === parseFloat(slug)) {
        return true;
      }
    }
    return false;
  }

  function safeClass(s) {
    return String(s).replace(/[^a-zA-Z0-9_-]+/g, '-');
  }

  function buildSecondaryHtml(products, attrLabels, i18n, selection) {
    selection = selection || {};
    var attrCounts = {};
    var sizeApp = {};
    var sizeShoe = {};
    var sizeHat = {};
    var priceMin = null;
    var priceMax = null;
    var pricedN = 0;
    var maxOpts = 30;
    var attrPri = { pa_color: 100, pa_colour: 100, pa_brand: 90, product_brand: 90 };

    function sizeBucketForProduct(family, slug) {
      family = String(family || 'unknown').toLowerCase();
      if (family === 'footwear') {
        return 'footwear';
      }
      if (family === 'hat') {
        return 'hat';
      }
      if (family === 'apparel') {
        return 'apparel';
      }
      if (family === 'accessory') {
        return null;
      }
      var sk = sizeKind(slug);
      if (sk === 'shoe') {
        return 'footwear';
      }
      if (sk === 'apparel') {
        return 'apparel';
      }
      return null;
    }

    products.forEach(function (p) {
      if (p.price != null && p.price !== '') {
        var pr = Number(p.price);
        if (!isNaN(pr)) {
          pricedN++;
          priceMin = priceMin == null ? pr : Math.min(priceMin, pr);
          priceMax = priceMax == null ? pr : Math.max(priceMax, pr);
        }
      }
      var attrs = p.attrs || {};
      Object.keys(attrs).forEach(function (tax) {
        if (!attrCounts[tax]) {
          attrCounts[tax] = {};
        }
        Object.keys(attrs[tax] || {}).forEach(function (slug) {
          if (!attrCounts[tax][slug]) {
            attrCounts[tax][slug] = { slug: slug, label: attrs[tax][slug] || slug, count: 0 };
          }
          attrCounts[tax][slug].count++;
        });
      });

      var family = p.family || 'unknown';
      var sizes = p.sizes || {};
      Object.keys(sizes).forEach(function (slug) {
        var bucket = sizeBucketForProduct(family, slug);
        if (!bucket) {
          return;
        }
        var target = sizeApp;
        if (bucket === 'footwear') {
          target = sizeShoe;
        } else if (bucket === 'hat') {
          target = sizeHat;
        }
        if (!target[slug]) {
          target[slug] = { slug: slug, label: sizes[slug] || slug, count: 0 };
        }
        target[slug].count++;
      });
    });

    var html = '';

    if (pricedN >= 2 && priceMin != null && priceMax != null && priceMax - priceMin >= 0.01) {
      // Hint/default range from result data; HTML min/max are absolute, not hit-list bounds.
      var dataMin = Math.floor(priceMin);
      var dataMax = Math.ceil(priceMax);
      if (dataMax <= dataMin) {
        dataMax = dataMin + 1;
      }
      var floor = PRICE_INPUT_FLOOR;
      var ceiling = PRICE_INPUT_CEILING;
      // Default open range: $0 → highest priced item in the selection pool.
      var selMin = selection.min != null && !isNaN(selection.min) ? selection.min : floor;
      var selMax = selection.max != null && !isNaN(selection.max) ? selection.max : dataMax;
      selMin = Math.max(floor, Math.min(ceiling, Math.round(selMin)));
      selMax = Math.max(floor, Math.min(ceiling, Math.round(selMax)));
      if (selMin > selMax) {
        selMin = floor;
        selMax = dataMax;
      }
      var rangeHint = ((i18n && i18n.price_range) || 'Available in selection: %1$s – %2$s')
        .replace('%1$s', money(dataMin))
        .replace('%2$s', money(dataMax));
      html +=
        '<fieldset class="fw-si-serp-facets__group fw-si-serp-facets__group--price">' +
        '<legend class="fw-si-serp-facets__group-title">' + esc((i18n && i18n.price) || 'Price') + '</legend>' +
        '<p class="fw-si-serp-facets__price-readout" data-fw-si-price-readout>' +
        esc(fmtMoney(i18n, selMin, selMax)) +
        '</p>' +
        '<div class="fw-si-serp-facets__price-inputs">' +
        '<label class="fw-si-serp-facets__price-field">' +
        '<span class="screen-reader-text">' + esc((i18n && i18n.min_price) || 'Minimum price') + '</span>' +
        '<input type="number" class="fw-si-serp-select fw-si-serp-facets__price-input" name="fw_fmin" id="fw-si-fmin" min="' +
        floor +
        '" max="' +
        ceiling +
        '" step="1" value="' +
        selMin +
        '" data-fw-si-price-min data-pool-min="' +
        dataMin +
        '" data-pool-max="' +
        dataMax +
        '" data-default-min="' +
        floor +
        '" data-default-max="' +
        dataMax +
        '" />' +
        '</label>' +
        '<span class="fw-si-serp-facets__price-sep" aria-hidden="true">–</span>' +
        '<label class="fw-si-serp-facets__price-field">' +
        '<span class="screen-reader-text">' + esc((i18n && i18n.max_price) || 'Maximum price') + '</span>' +
        '<input type="number" class="fw-si-serp-select fw-si-serp-facets__price-input" name="fw_fmax" id="fw-si-fmax" min="' +
        floor +
        '" max="' +
        ceiling +
        '" step="1" value="' +
        selMax +
        '" data-fw-si-price-max data-pool-min="' +
        dataMin +
        '" data-pool-max="' +
        dataMax +
        '" data-default-min="' +
        floor +
        '" data-default-max="' +
        dataMax +
        '" />' +
        '</label>' +
        '</div>' +
        '<p class="fw-si-serp-facets__hint">' +
        esc(rangeHint) +
        '</p>' +
        '</fieldset>';
    }

    var attrRank = [];
    Object.keys(attrCounts).forEach(function (tax) {
      var n = Object.keys(attrCounts[tax]).length;
      if (n < 2) {
        return;
      }
      var pri = attrPri[tax] != null ? attrPri[tax] : 0;
      attrRank.push({ tax: tax, score: pri * 1000 + n });
    });
    attrRank.sort(function (a, b) {
      return b.score - a.score;
    });
    attrRank = attrRank.slice(0, 6);

    attrRank.forEach(function (row) {
      var tax = row.tax;
      var opts = Object.keys(attrCounts[tax]).map(function (slug) {
        return attrCounts[tax][slug];
      });
      opts.sort(function (a, b) {
        if (b.count !== a.count) {
          return b.count - a.count;
        }
        return String(a.label).localeCompare(String(b.label));
      });
      if (opts.length > maxOpts) {
        opts = opts.slice(0, maxOpts);
      }
      if (opts.length < 2) {
        return;
      }
      var label = (attrLabels && attrLabels[tax]) || tax.replace(/^pa_/, '').replace(/[-_]/g, ' ');
      var selected = (selection.attrs && selection.attrs[tax]) || [];
      html +=
        '<fieldset class="fw-si-serp-facets__group">' +
        '<legend class="fw-si-serp-facets__group-title">' +
        esc(label) +
        '</legend>' +
        '<ul class="fw-si-serp-facets__options">';
      opts.forEach(function (opt) {
        var checked = isSlugSelected(opt.slug, selected) ? ' checked' : '';
        var id = 'fw-si-fa-' + safeClass(tax) + '-' + safeClass(opt.slug);
        html +=
          '<li class="fw-si-serp-facets__option"><label for="' +
          esc(id) +
          '"><input type="checkbox" data-fw-si-facet="attr" data-fw-si-attr-tax="' +
          esc(tax) +
          '" id="' +
          esc(id) +
          '" value="' +
          esc(opt.slug) +
          '"' +
          checked +
          ' /><span class="fw-si-serp-facets__option-label">' +
          esc(opt.label) +
          '</span><span class="fw-si-serp-facets__option-count">' +
          esc(String(opt.count)) +
          '</span></label></li>';
      });
      html += '</ul></fieldset>';
    });

    function appendSizeGroup(family, map, title, selected) {
      var opts = Object.keys(map).map(function (slug) {
        return map[slug];
      });
      if (opts.length < 2) {
        return;
      }
      opts = sortSizeOpts(opts, family);
      if (opts.length > maxOpts) {
        opts = opts.slice(0, maxOpts);
      }
      html +=
        '<fieldset class="fw-si-serp-facets__group">' +
        '<legend class="fw-si-serp-facets__group-title">' +
        esc(title) +
        '</legend>' +
        '<ul class="fw-si-serp-facets__options">';
      opts.forEach(function (opt) {
        var checked = isSlugSelected(opt.slug, selected) ? ' checked' : '';
        var id = 'fw-si-fsz-' + family + '-' + safeClass(opt.slug);
        html +=
          '<li class="fw-si-serp-facets__option"><label for="' +
          esc(id) +
          '"><input type="checkbox" data-fw-si-facet="size" data-fw-si-size-family="' +
          family +
          '" id="' +
          esc(id) +
          '" value="' +
          esc(opt.slug) +
          '"' +
          checked +
          ' /><span class="fw-si-serp-facets__option-label">' +
          esc(opt.label) +
          '</span><span class="fw-si-serp-facets__option-count">' +
          esc(String(opt.count)) +
          '</span></label></li>';
      });
      html += '</ul></fieldset>';
    }

    appendSizeGroup(
      'apparel',
      sizeApp,
      (i18n && i18n.size_apparel) || 'Clothing size',
      selection.size_apparel || []
    );
    appendSizeGroup(
      'hat',
      sizeHat,
      (i18n && i18n.size_hat) || 'Hat Sizes',
      selection.size_hat || []
    );
    appendSizeGroup(
      'footwear',
      sizeShoe,
      (i18n && i18n.size_footwear) || 'Shoe size',
      selection.size_footwear || []
    );

    return html;
  }

  function wirePriceReadout(shell) {
    var minInput = qs(shell, '[data-fw-si-price-min]');
    var maxInput = qs(shell, '[data-fw-si-price-max]');
    var readout = qs(shell, '[data-fw-si-price-readout]');
    if (!minInput || !maxInput || !readout) {
      return;
    }
    var sync = function () {
      readout.textContent = money(minInput.value) + ' – ' + money(maxInput.value);
    };
    minInput.addEventListener('input', sync);
    maxInput.addEventListener('input', sync);
  }

  function initFacets(root) {
    var shell = qs(root, '[data-fw-si-facets]');
    var openBtn = qs(root, '[data-fw-si-facets-open]');
    if (!shell || !openBtn || shell.getAttribute('data-fw-si-facets-ready') === '1') {
      return;
    }
    // Results updated in place re-run boot(); markup that is already set up keeps its handlers.
    shell.setAttribute('data-fw-si-facets-ready', '1');
    var drawer = qs(shell, '.fw-si-serp-facets__drawer');
    var form = qs(shell, '[data-fw-si-facets-form]') || qs(shell, '.fw-si-serp-facets__form');
    var secondary = qs(shell, '[data-fw-si-facets-secondary]');
    var hint = qs(shell, '[data-fw-si-facets-hint]');
    var payloadEl = qs(shell, '[data-fw-si-facets-payload]');
    var lastFocus = null;
    var payload = null;
    var products = [];
    var attrLabels = {};
    var i18n = {};
    var preserved = {
      attrs: {},
      size_apparel: [],
      size_footwear: [],
      size_hat: [],
      min: null,
      max: null
    };

    if (payloadEl) {
      try {
        payload = JSON.parse(payloadEl.textContent || '{}');
      } catch (err) {
        payload = null;
      }
    }
    if (payload && payload.index) {
      products = payload.index.products || [];
      attrLabels = payload.index.attr_labels || {};
      i18n = payload.index.i18n || {};
    }
    if (payload && payload.selection) {
      preserved = {
        attrs: payload.selection.attrs || {},
        size_apparel: payload.selection.size_apparel || [],
        size_footwear: payload.selection.size_footwear || [],
        size_hat: payload.selection.size_hat || [],
        min: payload.selection.min,
        max: payload.selection.max
      };
    }

    function isOpen() {
      return !shell.hasAttribute('hidden');
    }

    function open() {
      lastFocus = document.activeElement;
      shell.removeAttribute('hidden');
      document.documentElement.classList.add('fw-si-serp-facets-open');
      openBtn.setAttribute('aria-expanded', 'true');
      if (drawer) {
        drawer.focus();
      }
    }

    function close() {
      if (!isOpen()) {
        return;
      }
      shell.setAttribute('hidden', '');
      document.documentElement.classList.remove('fw-si-serp-facets-open');
      openBtn.setAttribute('aria-expanded', 'false');
      if (lastFocus && typeof lastFocus.focus === 'function') {
        lastFocus.focus();
      } else {
        openBtn.focus();
      }
    }

    openBtn.setAttribute('aria-expanded', 'false');
    openBtn.addEventListener('click', function (e) {
      e.preventDefault();
      if (isOpen()) {
        close();
      } else {
        open();
      }
    });

    qsa(shell, '[data-fw-si-facets-close]').forEach(function (el) {
      el.addEventListener('click', function (e) {
        e.preventDefault();
        close();
      });
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && isOpen()) {
        e.preventDefault();
        close();
      }
    });

    function refreshSecondary() {
      if (!form || !secondary || !products.length) {
        return;
      }
      var catIds = readChecked(form, 'input[data-fw-si-facet="cat"]:checked').map(function (v) {
        return parseInt(v, 10);
      }).filter(function (n) {
        return n > 0;
      });

      // Preserve current secondary checks before DOM wipe.
      preserved = collectDrawerSelection(form, preserved);

      if (!catIds.length) {
        secondary.innerHTML = '';
        if (hint) {
          hint.hidden = false;
        }
        return;
      }

      if (hint) {
        hint.hidden = true;
      }

      var matched = products.filter(function (p) {
        return productInCats(p, catIds);
      });
      secondary.innerHTML = buildSecondaryHtml(matched, attrLabels, i18n, preserved);
      wirePriceReadout(shell);
      // Capture live selections after paint (URL hydrate or preserved checks).
      preserved = collectDrawerSelection(form, preserved);
    }

    if (form) {
      form.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.getAttribute) {
          return;
        }
        if (t.getAttribute('data-fw-si-facet') === 'cat') {
          refreshSecondary();
        } else if (
          t.getAttribute('data-fw-si-facet') === 'attr' ||
          t.getAttribute('data-fw-si-facet') === 'size' ||
          t.hasAttribute('data-fw-si-price-min') ||
          t.hasAttribute('data-fw-si-price-max')
        ) {
          preserved = collectDrawerSelection(form, preserved);
        }
      });
    }

    // Initial paint: expand secondary when cats already checked (or on open with empty SSR).
    refreshSecondary();
    wirePriceReadout(shell);

    /**
     * Build a shareable results URL from the current drawer state.
     * Uses CSV params (not fw_fcat[]) for reliable WordPress round-trips.
     */
    function buildApplyUrl() {
      if (!form) {
        return '';
      }
      var action = form.getAttribute('action') || window.location.href;
      var url;
      try {
        url = new URL(action, window.location.href);
      } catch (err) {
        return '';
      }

      var drop = [];
      url.searchParams.forEach(function (_v, k) {
        if (
          k === 'fw_fcat' ||
          k === 'fw_fmin' ||
          k === 'fw_fmax' ||
          k === 'fw_page' ||
          k.indexOf('fw_fa_') === 0 ||
          k.indexOf('fw_fsz_') === 0 ||
          k === 'fw_fcat[]' ||
          /\[\]$/.test(k)
        ) {
          drop.push(k);
        }
      });
      drop.forEach(function (k) {
        url.searchParams.delete(k);
      });

      ['s', 'view', 'fw_scope', 'per_page'].forEach(function (name) {
        var el = qs(form, '[name="' + name + '"]');
        if (!el) {
          return;
        }
        var val = (el.value || '').trim();
        if (val !== '') {
          url.searchParams.set(name, val);
        } else {
          url.searchParams.delete(name);
        }
      });

      var cats = readChecked(form, 'input[data-fw-si-facet="cat"]:checked');
      if (cats.length) {
        url.searchParams.set('fw_fcat', cats.join(','));
      }

      if (cats.length) {
        var byTax = {};
        qsa(form, 'input[data-fw-si-facet="attr"]:checked').forEach(function (el) {
          var tax = el.getAttribute('data-fw-si-attr-tax') || '';
          if (!tax || !el.value) {
            return;
          }
          if (!byTax[tax]) {
            byTax[tax] = [];
          }
          byTax[tax].push(el.value);
        });
        Object.keys(byTax).forEach(function (tax) {
          url.searchParams.set('fw_fa_' + tax, byTax[tax].join(','));
        });

        var byFamily = { apparel: [], footwear: [], hat: [] };
        qsa(form, 'input[data-fw-si-facet="size"]:checked').forEach(function (el) {
          var fam = el.getAttribute('data-fw-si-size-family') || '';
          if ((fam === 'apparel' || fam === 'footwear' || fam === 'hat') && el.value) {
            byFamily[fam].push(el.value);
          }
        });
        if (byFamily.apparel.length) {
          url.searchParams.set('fw_fsz_apparel', byFamily.apparel.join(','));
        }
        if (byFamily.footwear.length) {
          url.searchParams.set('fw_fsz_footwear', byFamily.footwear.join(','));
        }
        if (byFamily.hat.length) {
          url.searchParams.set('fw_fsz_hat', byFamily.hat.join(','));
        }

        var minInput = qs(form, '[data-fw-si-price-min]');
        var maxInput = qs(form, '[data-fw-si-price-max]');
        if (minInput && maxInput) {
          var defMin = parseFloat(minInput.getAttribute('data-default-min') || '0');
          var defMax = parseFloat(
            minInput.getAttribute('data-default-max') ||
              maxInput.getAttribute('data-default-max') ||
              minInput.getAttribute('data-pool-max') ||
              maxInput.getAttribute('data-pool-max') ||
              ''
          );
          var vMin = parseFloat(minInput.value);
          var vMax = parseFloat(maxInput.value);
          // Unconstrained: min $0, max ≥ highest available — omit from URL.
          if (!isNaN(vMin) && Math.round(vMin) > 0) {
            url.searchParams.set('fw_fmin', String(Math.round(vMin)));
          }
          if (!isNaN(vMax) && !isNaN(defMax) && vMax + 0.5 < defMax) {
            url.searchParams.set('fw_fmax', String(Math.round(vMax)));
          } else if (!isNaN(vMax) && isNaN(defMax) && Math.round(vMax) < PRICE_INPUT_CEILING) {
            // Fallback when default max missing: only keep a real upper bound.
            url.searchParams.set('fw_fmax', String(Math.round(vMax)));
          }
        }
      }

      return url.toString();
    }

    if (form) {
      form.addEventListener('submit', function (e) {
        var dest = buildApplyUrl();
        if (!dest) {
          return;
        }
        e.preventDefault();
        shell.removeAttribute('hidden');
        window.location.assign(dest);
      });
    }
  }

  function boot() {
    var mains = qsa(document, '.fw-si-serp-main');
    if (!mains.length) {
      initFacets(document);
      return;
    }
    mains.forEach(initFacets);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
  document.addEventListener('fw-si-serp-updated', boot);
})();
