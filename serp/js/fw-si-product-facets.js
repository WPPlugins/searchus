/**
 * SERP product facet drawer: open/close, live counts, Apply URL.
 *
 * Counts update as boxes are checked, from the same product facts and rule the
 * server uses. Apply navigates with CSV query params for server-side filtering.
 */
(function () {
  'use strict';

  var PRICE_INPUT_FLOOR = 0;
  var PRICE_INPUT_CEILING = 100000000;
  // Box key → category ids the typed words paired it with ("attr:pa_color:red" → [shoes]). Empty when not grouped.
  var groupPins = {};
  var groupCats = [];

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

  var moneyFmt = null;

  /** The store's price format, read from two samples ("$1.00", "$1,000.00"): symbol, decimals, separators. */
  function setMoneyFormat(one, thousand) {
    var m = /^(.*?)1(\D?)(0*)(.*)$/.exec(String(one || ''));
    if (!m) {
      return;
    }
    var t = /1(\D?)000/.exec(String(thousand || ''));
    var places = m[3].length;
    moneyFmt = {
      pre: m[1],
      dec: places ? m[2] : '',
      places: places,
      post: places ? m[4] : m[2] + m[4],
      sep: t ? t[1] : ''
    };
  }

  function money(n) {
    var v = Number(n) || 0;
    if (!moneyFmt) {
      return String(Math.round(v));
    }
    var parts = v.toFixed(moneyFmt.places).split('.');
    var whole = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, moneyFmt.sep);
    return moneyFmt.pre + whole + (moneyFmt.places ? moneyFmt.dec + parts[1] : '') + moneyFmt.post;
  }

  function sizeBucket(family, slug) {
    family = String(family || 'unknown').toLowerCase();
    if (family === 'footwear' || family === 'hat' || family === 'apparel') {
      return family;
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

  function readChecked(form, sel) {
    return qsa(form, sel).map(function (el) {
      return el.value;
    }).filter(Boolean);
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

  function keysOf(obj) {
    return obj && typeof obj === 'object' ? Object.keys(obj) : [];
  }

  /** Current drawer choices, in the same shape the server parses from the URL. */
  function readSelection(form) {
    var sel = { cats: [], attrs: {}, size_apparel: [], size_footwear: [], size_hat: [], min: null, max: null };
    sel.cats = readChecked(form, 'input[data-fw-si-facet="cat"]:checked').map(function (v) {
      return parseInt(v, 10);
    }).filter(function (n) {
      return n > 0;
    });
    qsa(form, 'input[data-fw-si-facet="attr"]:checked').forEach(function (el) {
      var tax = el.getAttribute('data-fw-si-attr-tax') || '';
      if (tax && el.value) {
        (sel.attrs[tax] = sel.attrs[tax] || []).push(el.value);
      }
    });
    qsa(form, 'input[data-fw-si-facet="size"]:checked').forEach(function (el) {
      var fam = el.getAttribute('data-fw-si-size-family') || '';
      if (sel['size_' + fam] && el.value) {
        sel['size_' + fam].push(el.value);
      }
    });
    var minEl = qs(form, '[data-fw-si-price-min]');
    var maxEl = qs(form, '[data-fw-si-price-max]');
    if (minEl) {
      var vMin = parseFloat(minEl.value);
      if (!isNaN(vMin) && vMin > 0.5) {
        sel.min = vMin;
      }
    }
    if (maxEl) {
      var vMax = parseFloat(maxEl.value);
      var defMax = parseFloat(maxEl.getAttribute('data-default-max') || '');
      if (!isNaN(vMax) && (isNaN(defMax) || vMax + 0.5 < defMax)) {
        sel.max = vMax;
      }
    }
    return sel;
  }

  /** Whether a product comes in one option: key "attr:<tax>" or "size_<bucket>" (search service _offers). */
  function offers(f, key, slug) {
    if (key.indexOf('attr:') === 0) {
      return keysOf((f.attrs && f.attrs[key.slice(5)]) || {}).some(function (s) {
        return isSlugSelected(s, [slug]);
      });
    }
    return keysOf(f.sizes).some(function (s) {
      return isSlugSelected(s, [slug]) && sizeBucket(f.family, s) === key.slice(5);
    });
  }

  /**
   * Same as the search service's category_scope(): with checked categories, which categories each checked
   * option is offered in among `facts`. With two or more checked categories, an option group limits only the
   * checked categories that come in a checked option of it ("medium hats and backpacks": every backpack).
   */
  function categoryScope(facts, sel) {
    if (!sel.cats.length) {
      return null;
    }
    var cats = {};
    sel.cats.forEach(function (c) {
      cats[c] = true;
    });
    var wanted = [];
    keysOf(sel.attrs).forEach(function (tax) {
      (sel.attrs[tax] || []).forEach(function (slug) {
        wanted.push(['attr:' + tax, 'attr:' + tax, slug]);
      });
    });
    ['size_apparel', 'size_footwear', 'size_hat'].forEach(function (k) {
      (sel[k] || []).forEach(function (slug) {
        wanted.push([k, 'size', slug]);
      });
    });
    var limits = {};
    wanted.forEach(function (w) {
      limits[w[1]] = limits[w[1]] || {};
    });
    facts.forEach(function (f) {
      wanted.forEach(function (w) {
        if (offers(f, w[0], w[2])) {
          (f.cats || []).forEach(function (c) {
            limits[w[1]][c] = true;
          });
        }
      });
    });
    return { cats: cats, n: sel.cats.length, limits: limits };
  }

  /** Option groups that don't limit this product: none of its checked categories come in a checked option. */
  function freeGroups(f, scope, anyCat) {
    var free = {};
    if (!scope) {
      return free;
    }
    var mine = (f.cats || []).filter(function (c) {
      return anyCat || scope.cats[c];
    });
    if (!mine.length) {
      return free;
    }
    keysOf(scope.limits).forEach(function (g) {
      var hit = mine.some(function (c) {
        return scope.limits[g][c];
      });
      if (!hit) {
        free[g] = true;
      }
    });
    return free;
  }

  /**
   * Same rule as the search service's check_fact(): passes every checked group except `skip`.
   * Color, size, and other variation options must be on one in-stock variation. `scope` (two or more checked
   * categories) frees a group for products in checked categories that don't come in it; `anyCat` judges by all
   * the product's categories (counting categories).
   * Returns null when the product fails, else { vars: matching variations or null }.
   */
  /**
   * Slugs of one group that apply to this product. null means the group is free (every slug is paired with
   * other categories). A slug with no pairing keeps the usual rule.
   */
  function limitedSlugs(slugs, keyFn, productCats) {
    if (!slugs || !slugs.length || !keysOf(groupPins).length) {
      return slugs;
    }
    var applicable = [];
    var saw = false;
    var cats = productCats || [];
    for (var i = 0; i < slugs.length; i++) {
      var where = groupPins[keyFn(slugs[i])];
      if (where && where.length) {
        saw = true;
        var on = false;
        for (var j = 0; j < where.length && !on; j++) {
          var id = Number(where[j]);
          on = cats.indexOf(id) !== -1 || cats.indexOf(String(id)) !== -1;
        }
        if (on) {
          applicable.push(slugs[i]);
        }
      } else {
        applicable.push(slugs[i]);
      }
    }
    if (saw && !applicable.length) {
      return null;
    }
    return applicable;
  }

  function checkFact(f, sel, skip, scope, anyCat) {
    if (groupCats.length) {
      var inGroup = false;
      var productCats = f.cats || [];
      for (var g = 0; g < groupCats.length && !inGroup; g++) {
        var gid = Number(groupCats[g]);
        inGroup = productCats.indexOf(gid) !== -1 || productCats.indexOf(String(gid)) !== -1;
      }
      if (!inGroup) {
        return null;
      }
    }
    var free = freeGroups(f, scope, anyCat);
    if (skip !== 'cats' && sel.cats.length) {
      var hit = false;
      for (var i = 0; i < sel.cats.length; i++) {
        if ((f.cats || []).indexOf(sel.cats[i]) !== -1) {
          hit = true;
          break;
        }
      }
      if (!hit) {
        return null;
      }
    }
    if (skip !== 'price' && (sel.min != null || sel.max != null)) {
      if (f.price == null || (sel.min != null && f.price < sel.min) || (sel.max != null && f.price > sel.max)) {
        return null;
      }
    }
    var vtax = {};
    (f.vtax || []).forEach(function (t) {
      vtax[t] = true;
    });
    var isVar = Array.isArray(f.vars);
    var varAttrs = {};
    var failed = false;
    keysOf(sel.attrs).forEach(function (tax) {
      var slugs = sel.attrs[tax] || [];
      if (failed || !slugs.length || skip === 'attr:' + tax || free['attr:' + tax]) {
        return;
      }
      slugs = limitedSlugs(slugs, function (s) {
        return 'attr:' + tax + ':' + s;
      }, f.cats);
      if (slugs === null) {
        return;
      }
      if (isVar && vtax[tax]) {
        varAttrs[tax] = slugs;
        return;
      }
      var have = (f.attrs && f.attrs[tax]) || {};
      var ok = keysOf(have).some(function (slug) {
        return isSlugSelected(slug, slugs) || isSlugSelected(have[slug], slugs);
      });
      if (!ok) {
        failed = true;
      }
    });
    if (failed) {
      return null;
    }
    var sizeSel = {};
    var hasSize = false;
    if (skip !== 'size' && !free.size) {
      ['size_apparel', 'size_footwear', 'size_hat'].forEach(function (k) {
        if (sel[k] && sel[k].length) {
          var limited = limitedSlugs(sel[k], function (s) {
            return k + ':' + s;
          }, f.cats);
          if (limited && limited.length) {
            sizeSel[k] = limited;
            hasSize = true;
          }
        }
      });
    }
    function sizeOk(slug) {
      var b = sizeBucket(f.family, slug);
      return !!b && !!sizeSel['size_' + b] && isSlugSelected(slug, sizeSel['size_' + b]);
    }
    var varSize = hasSize && isVar && vtax.size;
    if (hasSize && !varSize && !keysOf(f.sizes).some(sizeOk)) {
      return null;
    }
    if (!isVar) {
      return { vars: null };
    }
    var kept = f.vars.filter(function (v) {
      var a = v.a || {};
      var ok = keysOf(varAttrs).every(function (tax) {
        var got = a[tax] || '';
        return got === '' || isSlugSelected(got, varAttrs[tax]);
      });
      if (ok && varSize && v.s) {
        ok = sizeOk(v.s);
      }
      return ok;
    });
    if ((keysOf(varAttrs).length || varSize) && !kept.length) {
      return null;
    }
    return { vars: kept };
  }

  /** Options a passing product offers in one group, limited to its matching variations. */
  function groupOptions(f, group, vars) {
    var vtax = {};
    (f.vtax || []).forEach(function (t) {
      vtax[t] = true;
    });
    var all;
    var field;
    if (group === 'size') {
      all = keysOf(f.sizes);
      if (vars === null || !vtax.size) {
        return all;
      }
      field = function (v) {
        return v.s || '';
      };
    } else {
      var tax = group.slice(5);
      all = keysOf(f.attrs && f.attrs[tax]);
      if (vars === null || !vtax[tax]) {
        return all;
      }
      field = function (v) {
        return (v.a && v.a[tax]) || '';
      };
    }
    var out = {};
    for (var i = 0; i < vars.length; i++) {
      var slug = field(vars[i]);
      if (slug === '') {
        return all;
      }
      out[slug] = true;
    }
    return keysOf(out);
  }

  /**
   * Unpack the search service's compact product facts (c, p, f, a, s, vt, v) into the shape checkFact() reads.
   * v is 1 when every option combination is in stock, else rows of indexes into a[vt[i]] (size last), -1 = any.
   */
  function decodeFacts(list) {
    return (list || []).map(function (c) {
      var attrs = {};
      keysOf(c.a).forEach(function (tax) {
        attrs[tax] = {};
        (c.a[tax] || []).forEach(function (slug) {
          attrs[tax][slug] = slug;
        });
      });
      var sizes = {};
      (c.s || []).forEach(function (slug) {
        sizes[slug] = slug;
      });
      var fact = { cats: c.c || [], price: c.p == null ? null : c.p, family: c.f || 'unknown', attrs: attrs, sizes: sizes, vars: null, vtax: [] };
      if (c.v === undefined) {
        return fact;
      }
      var vt = c.vt || [];
      var taxes = vt.filter(function (t) {
        return t !== 'size';
      });
      var hasSize = vt.indexOf('size') !== -1;
      var lists = taxes.map(function (t) {
        return (c.a && c.a[t]) || [];
      });
      if (hasSize) {
        lists.push(c.s || []);
      }
      var rows = [];
      if (c.v === 1) {
        rows = [[]];
        lists.forEach(function (opts) {
          var next = [];
          rows.forEach(function (r) {
            opts.forEach(function (_o, i) {
              next.push(r.concat([i]));
            });
          });
          rows = next;
        });
      } else {
        rows = c.v || [];
      }
      fact.vtax = vt;
      fact.vars = rows.map(function (r) {
        var a = {};
        taxes.forEach(function (t, i) {
          a[t] = r[i] >= 0 ? lists[i][r[i]] : '';
        });
        var s = '';
        if (hasSize) {
          var si = r[taxes.length];
          s = si >= 0 ? lists[taxes.length][si] : '';
        }
        return { a: a, s: s };
      });
      return fact;
    });
  }

  /** The scope check_fact uses for results: only with two or more checked categories. */
  function resultScope(facts, sel) {
    return sel.cats.length >= 2 ? categoryScope(facts, sel) : null;
  }

  /**
   * Same as the search service's count_facets(). A category's count is what checking it would show: with
   * another category already checked that makes two, so options it doesn't come in don't limit it.
   */
  function countFacets(facts, sel) {
    var counts = { cats: {}, attr: {}, attrByCat: {}, size: { apparel: {}, footwear: {}, hat: {} }, sizeByCat: {}, pmin: null, pmax: null, pn: 0 };
    var scope = categoryScope(facts, sel);
    var multi = scope && scope.n >= 2 ? scope : null;
    facts.forEach(function (f) {
      var plain = !!checkFact(f, sel, 'cats');
      var wide = scope ? !!checkFact(f, sel, 'cats', scope, true) : plain;
      (f.cats || []).forEach(function (c) {
        var alone = !scope || (scope.n === 1 && scope.cats[c]);
        if (alone ? plain : wide) {
          counts.cats[c] = (counts.cats[c] || 0) + 1;
        }
      });
      if (f.price != null && checkFact(f, sel, 'price', multi)) {
        counts.pn++;
        counts.pmin = counts.pmin == null ? f.price : Math.min(counts.pmin, f.price);
        counts.pmax = counts.pmax == null ? f.price : Math.max(counts.pmax, f.price);
      }
      keysOf(f.attrs).forEach(function (tax) {
        var r = checkFact(f, sel, 'attr:' + tax, multi);
        if (!r) {
          return;
        }
        var bucket = (counts.attr[tax] = counts.attr[tax] || {});
        groupOptions(f, 'attr:' + tax, r.vars).forEach(function (slug) {
          slug = String(slug).toLowerCase();
          bucket[slug] = (bucket[slug] || 0) + 1;
          var seenCat = {};
          (f.cats || []).forEach(function (c) {
            c = parseInt(c, 10);
            if (!c || seenCat[c]) {
              return;
            }
            seenCat[c] = true;
            var byCat = (counts.attrByCat[c] = counts.attrByCat[c] || {});
            var byTax = (byCat[tax] = byCat[tax] || {});
            byTax[slug] = (byTax[slug] || 0) + 1;
          });
        });
      });
      if (keysOf(f.sizes).length) {
        var r = checkFact(f, sel, 'size', multi);
        if (r) {
          groupOptions(f, 'size', r.vars).forEach(function (slug) {
            var b = sizeBucket(f.family, slug);
            if (b) {
              slug = String(slug).toLowerCase();
              counts.size[b][slug] = (counts.size[b][slug] || 0) + 1;
              var seenSize = {};
              (f.cats || []).forEach(function (c) {
                c = parseInt(c, 10);
                if (!c || seenSize[c]) {
                  return;
                }
                seenSize[c] = true;
                var byCat = (counts.sizeByCat[c] = counts.sizeByCat[c] || {});
                var byFam = (byCat[b] = byCat[b] || {});
                byFam[slug] = (byFam[slug] || 0) + 1;
              });
            }
          });
        }
      }
    });
    return counts;
  }

  /** Write counts into the drawer without rebuilding it, so an open dropdown stays open. */
  function paintCounts(form, counts, i18n) {
    qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
      var type = el.getAttribute('data-fw-si-facet');
      var val = String(el.value || '').toLowerCase();
      var n = 0;
      var pinCat = parseInt(el.getAttribute('data-fw-si-pin-cat') || '0', 10);
      if (type === 'cat') {
        n = counts.cats[parseInt(el.value, 10)] || 0;
      } else if (type === 'attr') {
        var tax = el.getAttribute('data-fw-si-attr-tax') || '';
        if (pinCat > 0) {
          n = (counts.attrByCat[pinCat] && counts.attrByCat[pinCat][tax] && counts.attrByCat[pinCat][tax][val]) || 0;
        } else {
          n = (counts.attr[tax] && counts.attr[tax][val]) || 0;
        }
      } else if (type === 'size') {
        var fam = el.getAttribute('data-fw-si-size-family') || '';
        if (pinCat > 0) {
          n = (counts.sizeByCat[pinCat] && counts.sizeByCat[pinCat][fam] && counts.sizeByCat[pinCat][fam][val]) || 0;
        } else {
          n = (counts.size[fam] && counts.size[fam][val]) || 0;
        }
      }
      var li = el.closest ? el.closest('.fw-si-serp-facets__option') : null;
      if (!li) {
        return;
      }
      var span = qs(li, '.fw-si-serp-facets__option-count');
      if (span) {
        span.textContent = String(n);
      }
      li.classList.toggle('is-zero', n < 1);
    });
    qsa(form, '[data-fw-si-ms]').forEach(function (box) {
      var opts = qsa(box, '.fw-si-serp-facets__option:not(.fw-si-serp-facets__option--all)');
      var empty = opts.length > 0 && opts.every(function (li) {
        return li.classList.contains('is-zero');
      });
      box.classList.toggle('is-empty', empty);
    });
  }


  function refreshMs(box) {
    var labels = [];
    var options = qsa(box, 'input[data-fw-si-facet]');
    var on = options.filter(function (el) {
      return el.checked;
    });
    on.forEach(function (el) {
      var lab = el.parentNode && el.parentNode.querySelector('.fw-si-serp-facets__option-label');
      if (lab && lab.textContent) {
        labels.push(lab.textContent);
      }
    });
    // "All Colors" is ticked while every option is, and then names the whole group.
    var all = qs(box, '[data-fw-si-all-toggle]');
    if (all) {
      all.checked = options.length > 1 && on.length === options.length;
      if (all.checked) {
        var allLabel = all.parentNode && all.parentNode.querySelector('.fw-si-serp-facets__option-label');
        labels = allLabel ? [allLabel.textContent] : labels;
      }
    }
    var value = qs(box, '[data-fw-si-ms-value]');
    if (!value) {
      return;
    }
    // Tight layout (more than 6 filter groups): the dropdown carries its own name, "Color" / "Color: Red" / "Color: All".
    var groupName = box.getAttribute('data-fw-si-ms-label');
    var tight = !!(groupName && box.closest && box.closest('.fw-si-serp-facets--compact'));
    box.classList.toggle('is-unset', on.length === 0);
    if (tight) {
      // "Shoe Size: All" — the group name bold, in initial caps, with or without picks.
      var picked = all && all.checked ? (box.getAttribute('data-fw-si-ms-allword') || 'All') : labels.join(', ');
      var name = document.createElement('strong');
      name.className = 'fw-si-facet-ms__name';
      name.textContent = groupName.replace(/(^|\s)(\S)/g, function (m, space, letter) {
        return space + letter.toUpperCase();
      }) + (on.length ? ':' : '');
      value.textContent = '';
      value.appendChild(name);
      if (on.length) {
        value.appendChild(document.createTextNode(' ' + picked));
      }
      return;
    }
    value.textContent = labels.length ? labels.join(', ') : box.getAttribute('data-fw-si-ms-empty') || 'Any';
  }

  /** Long dropdowns (more than 15 options) get a box to type part of an option's name; "All …" stays at the top. */
  function addOptionFinder(box) {
    var list = qs(box, '.fw-si-serp-facets__options');
    if (!list || qs(list, '.fw-si-facet-ms__find') || qsa(list, 'input[data-fw-si-facet]').length <= 15) {
      return;
    }
    var li = document.createElement('li');
    li.className = 'fw-si-facet-ms__find';
    var input = document.createElement('input');
    input.type = 'search';
    input.className = 'fw-si-facet-ms__find-input';
    input.placeholder = box.getAttribute('data-fw-si-ms-find') || 'Type to find';
    input.setAttribute('aria-label', input.placeholder);
    input.setAttribute('autocomplete', 'off');
    li.appendChild(input);
    list.insertBefore(li, list.firstChild);
    input.addEventListener('input', function () {
      var needle = input.value.trim().toLowerCase();
      qsa(list, '.fw-si-serp-facets__option:not(.fw-si-serp-facets__option--all)').forEach(function (row) {
        var name = qs(row, '.fw-si-serp-facets__option-label');
        var text = name ? name.textContent.toLowerCase() : '';
        row.hidden = needle !== '' && text.indexOf(needle) === -1;
      });
    });
    // Enter in the finder must not apply the filters.
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault();
      }
    });
  }

  /** Two-handle price slider, kept in step with the minimum and maximum boxes under it. */
  function wirePriceSlider(shell) {
    var slider = qs(shell, '[data-fw-si-price-slider]');
    var minInput = qs(shell, '[data-fw-si-price-min]');
    var maxInput = qs(shell, '[data-fw-si-price-max]');
    if (!slider || !minInput || !maxInput) {
      return;
    }
    var lowRange = qs(slider, '[data-fw-si-range-min]');
    var highRange = qs(slider, '[data-fw-si-range-max]');
    var fill = qs(slider, '[data-fw-si-price-fill]');
    var lo = parseFloat(lowRange.min);
    var hi = parseFloat(lowRange.max);
    var clamp = function (v) {
      return Math.max(lo, Math.min(hi, isNaN(v) ? lo : v));
    };
    var paint = function () {
      var a = clamp(parseFloat(lowRange.value));
      var b = clamp(parseFloat(highRange.value));
      var span = hi - lo || 1;
      fill.style.left = ((a - lo) / span) * 100 + '%';
      fill.style.right = (100 - ((b - lo) / span) * 100) + '%';
    };
    // Boxes → handles (typing an exact amount, Clear filters, Discard edits).
    var fromBoxes = function () {
      lowRange.value = String(clamp(parseFloat(minInput.value)));
      highRange.value = String(clamp(parseFloat(maxInput.value)));
      paint();
    };
    // Handles → boxes. The handles cannot cross; the count updates when a handle is let go.
    var fromHandle = function (ev, settle) {
      var a = parseFloat(lowRange.value);
      var b = parseFloat(highRange.value);
      if (a > b) {
        if (ev.target === lowRange) {
          lowRange.value = String(b);
          a = b;
        } else {
          highRange.value = String(a);
          b = a;
        }
      }
      // The top handle at the far right means no upper limit beyond the highest price.
      minInput.value = String(Math.round(a));
      maxInput.value = String(Math.round(b));
      minInput.dispatchEvent(new Event('input', { bubbles: true }));
      maxInput.dispatchEvent(new Event('input', { bubbles: true }));
      if (settle) {
        maxInput.dispatchEvent(new Event('change', { bubbles: true }));
      }
      paint();
    };
    // The handle that was moved last stays on top, so two handles at the same spot can still be separated.
    var raise = function (el) {
      lowRange.style.zIndex = el === lowRange ? '3' : '2';
      highRange.style.zIndex = el === highRange ? '3' : '2';
    };
    [lowRange, highRange].forEach(function (r) {
      r.addEventListener('input', function (ev) {
        raise(r);
        fromHandle(ev, false);
      });
      r.addEventListener('change', function (ev) {
        fromHandle(ev, true);
      });
      r.addEventListener('pointerdown', function () {
        raise(r);
      });
    });
    minInput.addEventListener('input', fromBoxes);
    maxInput.addEventListener('input', fromBoxes);
    fromBoxes();
  }

  function wireMultiSelects(shell) {
    if (!shell || shell.getAttribute('data-fw-si-ms-ready') === '1') {
      qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
      return;
    }
    shell.setAttribute('data-fw-si-ms-ready', '1');
    shell.addEventListener('click', function (ev) {
      var toggle = ev.target && ev.target.closest ? ev.target.closest('[data-fw-si-ms-toggle]') : null;
      if (!toggle || !shell.contains(toggle)) {
        // A click anywhere else in the drawer, outside an open dropdown, closes it.
        var inside = ev.target && ev.target.closest ? ev.target.closest('[data-fw-si-ms]') : null;
        qsa(shell, '[data-fw-si-ms].is-open').forEach(function (box) {
          if (box !== inside) {
            box.classList.remove('is-open');
            var btn = qs(box, '[data-fw-si-ms-toggle]');
            if (btn) {
              btn.setAttribute('aria-expanded', 'false');
            }
          }
        });
        return;
      }
      ev.preventDefault();
      var box = toggle.closest('[data-fw-si-ms]');
      if (!box) {
        return;
      }
      var open = box.classList.contains('is-open');
      qsa(shell, '[data-fw-si-ms].is-open').forEach(function (other) {
        other.classList.remove('is-open');
        var btn = qs(other, '[data-fw-si-ms-toggle]');
        if (btn) {
          btn.setAttribute('aria-expanded', 'false');
        }
      });
      if (!open) {
        box.classList.add('is-open');
        toggle.setAttribute('aria-expanded', 'true');
      }
    });
    shell.addEventListener('change', function (ev) {
      var box = ev.target && ev.target.closest ? ev.target.closest('[data-fw-si-ms]') : null;
      if (box) {
        refreshMs(box);
      }
    });
    qsa(shell, '[data-fw-si-ms]').forEach(function (box) {
      addOptionFinder(box);
      refreshMs(box);
    });
    // More filters: the groups after the first 8.
    var moreBtn = qs(shell, '[data-fw-si-more-toggle]');
    if (moreBtn) {
      moreBtn.addEventListener('click', function (ev) {
        ev.preventDefault();
        var showing = moreBtn.getAttribute('aria-expanded') === 'true';
        qsa(shell, '[data-fw-si-more]').forEach(function (group) {
          group.hidden = showing;
        });
        moreBtn.setAttribute('aria-expanded', showing ? 'false' : 'true');
        moreBtn.textContent = moreBtn.getAttribute(showing ? 'data-more' : 'data-less');
      });
    }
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

  function initFacets(root, swapped) {
    var shell = qs(root, '[data-fw-si-facets]');
    var openBtn = qs(root, '[data-fw-si-facets-open]');
    if (!shell || !openBtn || shell.getAttribute('data-fw-si-facets-ready') === '1') {
      return;
    }
    // Results updated in place re-run boot(); markup that is already set up keeps its handlers.
    shell.setAttribute('data-fw-si-facets-ready', '1');
    // Themes often put page content in a layer under their header and footer (a z-index on a wrapper);
    // nothing inside that layer can rise above them, whatever its z-index. The drawer moves to the end of
    // <body>, in a box with the results page's classes (no box of its own) so its styles still apply.
    if (document.body && shell.parentNode !== document.body) {
      var serpMain = shell.closest ? shell.closest('.fw-si-serp-main') : null;
      qsa(document, '.fw-si-serp-facets-portal').forEach(function (old) {
        old.parentNode.removeChild(old);
      });
      var portal = document.createElement('div');
      portal.className = (serpMain ? serpMain.className : 'fw-si-serp-main') + ' fw-si-serp-facets-portal';
      portal.removeAttribute('role');
      if (serpMain && serpMain.getAttribute('dir')) {
        portal.setAttribute('dir', serpMain.getAttribute('dir'));
      }
      // Colors set for the results page (inline custom properties) come along.
      if (serpMain && serpMain.getAttribute('style')) {
        portal.setAttribute('style', serpMain.getAttribute('style'));
      }
      portal.appendChild(shell);
      document.body.appendChild(portal);
    }
    var drawer = qs(shell, '.fw-si-serp-facets__drawer');
    var form = qs(shell, '[data-fw-si-facets-form]') || qs(shell, '.fw-si-serp-facets__form');
    var serverBox = document.getElementById('fw-si-serp-search-input');
    // The search these results are for comes with the filter form. The box is not replaced when results update
    // in place as the shopper types, so its own starting value can be an earlier search.
    var formQuery = form ? qs(form, 'input[name="s"]') : null;
    var serverQuery = formQuery ? formQuery.defaultValue : (serverBox ? serverBox.defaultValue : null);

    /**
     * Back/Forward can put the boxes back the way the shopper left this page, which is not what it shows
     * (a box left unchecked before Apply). Start from what the page was built with.
     * Returns true when something had to be put back. keepBox leaves the search box alone (results that
     * just updated in place while the shopper may still be typing).
     */
    function restoreServerState(keepBox) {
      var changed = false;
      if (!form) {
        return changed;
      }
      qsa(form, 'input').forEach(function (el) {
        if (el.type === 'checkbox' || el.type === 'radio') {
          if (el.checked !== el.defaultChecked) {
            el.checked = el.defaultChecked;
            changed = true;
          }
        } else if (el.type === 'number' || el.type === 'range' || el.type === 'text') {
          if (el.value !== el.defaultValue) {
            el.value = el.defaultValue;
            changed = true;
          }
        }
      });
      var hiddenQuery = qs(form, 'input[name="s"]');
      if (hiddenQuery && serverQuery !== null && hiddenQuery.value !== serverQuery) {
        hiddenQuery.value = serverQuery;
        changed = true;
      }
      if (!keepBox && serverBox && serverQuery !== null && serverBox.value !== serverQuery) {
        serverBox.value = serverQuery;
        changed = true;
      }
      return changed;
    }
    restoreServerState(!!swapped);
    wireMultiSelects(shell);
    var payloadEl = qs(shell, '[data-fw-si-facets-payload]');
    var lastFocus = null;
    var facts = [];
    var poolIds = [];
    var i18n = {};
    var recognized = [];
    var leftover = '';
    var scope = '';
    var startSel = {};
    var catParent = {};
    var startCats = null;
    // Applied options that limit only some of the checked categories (box key → category ids), for the chips.
    var appliesAtLoad = {};
    // Pins from the download, kept after the drawer rebuilds groupPins from the boxes.
    var loadPins = {};
    var matchCards = [];
    var localPage = 1;
    // The server's first page, so Next adds the rest without reshuffling those cards.
    var serverFirst = [];
    var originKey = '';
    try {
      var initialPage = parseInt(new URL(window.location.href).searchParams.get('fw_page') || '1', 10);
      if (initialPage > 0) {
        localPage = initialPage;
      }
    } catch (errPage) {
      localPage = 1;
    }

    if (payloadEl) {
      try {
        var payload = JSON.parse(payloadEl.textContent || '{}');
        if (payload && payload.index) {
          facts = payload.index.compact ? decodeFacts(payload.index.products) : payload.index.products || [];
          poolIds = payload.index.ids || [];
          i18n = payload.index.i18n || {};
          setMoneyFormat(i18n.money_1, i18n.money_1000);
          recognized = payload.index.recognized || [];
          leftover = payload.index.leftover || '';
          scope = payload.index.partial ? '' : payload.index.scope || '';
          startSel = payload.index.selection || {};
          catParent = payload.index.cat_parent || {};
          startCats = payload.index.start_cats || null;
          appliesAtLoad = payload.index.applies || {};
          loadPins = payload.index.pins || {};
          groupPins = loadPins;
          groupCats = payload.index.groups || [];
        }
      } catch (err) {
        facts = [];
      }
    }

    // Categories the checked boxes stand for, the same rule as the search service: every child checked is the
    // parent; a checked child narrows its checked parent (Shoes + Casual Shoes is Casual Shoes).
    var catChildren = {};
    keysOf(catParent).forEach(function (id) {
      var p = String(catParent[id] || 0);
      (catChildren[p] = catChildren[p] || []).push(String(id));
    });
    function catsBelow(id) {
      var out = [];
      var stack = (catChildren[String(id)] || []).slice();
      while (stack.length) {
        var k = stack.pop();
        if (out.indexOf(k) === -1) {
          out.push(k);
          stack = stack.concat(catChildren[k] || []);
        }
      }
      return out;
    }
    function effectiveCats(ids) {
      var checked = ids.map(String);
      // Every child checked is the parent (Casual + Running Shoes is Shoes), up the tree.
      var added = true;
      while (added) {
        added = false;
        keysOf(catChildren).forEach(function (p) {
          var kids = catChildren[p];
          var full = p !== '0' && checked.indexOf(p) === -1 && kids.length > 0 && kids.every(function (k) {
            return checked.indexOf(k) !== -1;
          });
          if (full) {
            checked.push(p);
            added = true;
          }
        });
      }
      var eff = checked.slice();
      checked.forEach(function (c) {
        var kids = catChildren[c] || [];
        var all = kids.length > 0 && kids.every(function (k) {
          return checked.indexOf(k) !== -1;
        });
        if (all) {
          var below = catsBelow(c);
          eff = eff.filter(function (x) {
            return below.indexOf(x) === -1;
          });
        }
      });
      return eff.filter(function (c) {
        return !catsBelow(c).some(function (d) {
          return eff.indexOf(d) !== -1;
        });
      });
    }
    function currentSelection() {
      var sel = readSelection(form);
      sel.cats = effectiveCats(sel.cats).map(function (c) {
        return parseInt(c, 10);
      });
      return withoutFullGroups(sel);
    }

    /**
     * Same rule as the search service: a group with every option checked ("All Colors") is no limit for that
     * group, so products without a color still count. Sizes are one group across clothing, shoe and hat sizes.
     */
    function withoutFullGroups(sel) {
      var groups = {};
      qsa(form, 'input[data-fw-si-facet="attr"], input[data-fw-si-facet="size"]').forEach(function (el) {
        var key = el.getAttribute('data-fw-si-facet') === 'attr'
          ? 'a:' + el.getAttribute('data-fw-si-attr-tax')
          : 's:' + el.getAttribute('data-fw-si-size-family');
        var g = (groups[key] = groups[key] || { n: 0, on: 0 });
        g.n++;
        if (el.checked) {
          g.on++;
        }
      });
      var full = function (g) {
        return !!g && g.n > 1 && g.on === g.n;
      };
      keysOf(sel.attrs).forEach(function (tax) {
        if (full(groups['a:' + tax])) {
          delete sel.attrs[tax];
        }
      });
      var families = ['apparel', 'footwear', 'hat'].filter(function (b) {
        return (sel['size_' + b] || []).length > 0;
      });
      if (families.length && families.every(function (b) {
        return full(groups['s:' + b]);
      })) {
        families.forEach(function (b) {
          sel['size_' + b] = [];
        });
      }
      return sel;
    }
    // Words the search left out ("nike", crossed out in the heading): they matched nothing, so Apply drops them.
    var leftOutWords = qsa(root, '.fw-si-serp-heading-query .fw-si-serp-dropped-word').map(function (el) {
      return (el.textContent || '').trim();
    }).filter(Boolean);
    var applyBtn = form ? qs(form, '.fw-si-serp-facets__apply') : null;
    var applyText = applyBtn ? applyBtn.textContent.trim() : '';
    var openState = null;

    var searchInput = qs(root, '#fw-si-serp-search-input') || document.getElementById('fw-si-serp-search-input');
    var queryHidden = form ? qs(form, 'input[name="s"]') : null;
    var typedQuery = queryHidden ? queryHidden.value : searchInput ? searchInput.value : '';
    // Typed money ("under 500 dollars") lives on the price slider; drop it from Apply/`s` so NL does not re-cap.
    var queryNoPrice = shell.getAttribute('data-fw-si-query-no-price');
    if (queryNoPrice !== null) {
      typedQuery = queryNoPrice;
      if (queryHidden) {
        queryHidden.value = queryNoPrice;
      }
    }
    var emptyActive = false;
    var focusBoxOnClose = false;

    function applyQueryWithoutPrice() {
      if (queryNoPrice === null) {
        return;
      }
      typedQuery = queryNoPrice;
      setQuery(queryNoPrice);
    }

    function isOpen() {
      return !shell.hasAttribute('hidden');
    }

    function open() {
      lastFocus = document.activeElement;
      openState = drawerState();
      hidePending();
      resetCatChip();
      shell.removeAttribute('hidden');
      document.documentElement.classList.add('fw-si-serp-facets-open');
      openBtn.setAttribute('aria-expanded', 'true');
      if (drawer) {
        drawer.focus();
      }
      scheduleFit(null);
    }

    function close() {
      if (!isOpen()) {
        return;
      }
      shell.setAttribute('hidden', '');
      document.documentElement.classList.remove('fw-si-serp-facets-open');
      openBtn.setAttribute('aria-expanded', 'false');
      if (focusBoxOnClose && searchInput) {
        focusBoxOnClose = false;
        searchInput.focus();
      } else if (lastFocus && typeof lastFocus.focus === 'function') {
        lastFocus.focus();
      } else {
        openBtn.focus();
      }
    }

    /** Checked boxes and price inputs, to tell whether anything changed since the drawer opened. */
    function drawerState() {
      var keys = [];
      if (form) {
        qsa(form, 'input[data-fw-si-facet]:checked').forEach(function (el) {
          keys.push(boxKey(el));
        });
      }
      var minEl = form ? qs(form, '[data-fw-si-price-min]') : null;
      var maxEl = form ? qs(form, '[data-fw-si-price-max]') : null;
      return { keys: keys.sort().join('|'), min: minEl ? minEl.value : '', max: maxEl ? maxEl.value : '' };
    }

    function changedSinceOpen() {
      if (!openState) {
        return false;
      }
      var now = drawerState();
      return now.keys !== openState.keys || now.min !== openState.min || now.max !== openState.max;
    }

    function hidePending() {
      var note = qs(shell, '.fw-si-serp-facets__pending');
      if (note) {
        note.parentNode.removeChild(note);
      }
    }

    /** Put the boxes and price back the way they were when the drawer opened. */
    function discardChanges() {
      if (!openState || !form) {
        return;
      }
      var keep = {};
      openState.keys.split('|').forEach(function (k) {
        if (k) {
          keep[k] = true;
        }
      });
      qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
        el.checked = !!keep[boxKey(el)];
      });
      var minEl = qs(form, '[data-fw-si-price-min]');
      var maxEl = qs(form, '[data-fw-si-price-max]');
      if (minEl) {
        minEl.value = openState.min;
        minEl.dispatchEvent(new Event('input', { bubbles: true }));
      }
      if (maxEl) {
        maxEl.value = openState.max;
        maxEl.dispatchEvent(new Event('input', { bubbles: true }));
      }
      qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
      resetCatChip();
      recount();
      updateApplyLabel();
    }

    /** Closing with changes that were not applied asks first, in a prompt centered over the drawer. */
    function requestClose() {
      if (!changedSinceOpen()) {
        close();
        return;
      }
      var existing = qs(shell, '.fw-si-serp-facets__pending');
      if (existing) {
        var again = qs(existing, '.fw-si-serp-facets__pending-apply');
        if (again) {
          again.focus();
        }
        return;
      }
      if (!drawer) {
        close();
        return;
      }
      var overlay = document.createElement('div');
      overlay.className = 'fw-si-serp-facets__pending';
      var note = document.createElement('div');
      note.className = 'fw-si-serp-facets__pending-box';
      note.setAttribute('role', 'alertdialog');
      note.setAttribute('aria-modal', 'true');
      var msg = document.createElement('p');
      msg.textContent = (i18n && i18n.pending) || 'Filter edits were not saved';
      var apply = document.createElement('button');
      apply.type = 'button';
      apply.className = 'fw-si-serp-facets__pending-apply';
      apply.textContent = (i18n && i18n.apply) || 'Apply filters';
      apply.addEventListener('click', function () {
        hidePending();
        if (form.requestSubmit) {
          form.requestSubmit();
        } else {
          form.dispatchEvent(new Event('submit', { cancelable: true }));
        }
      });
      var discard = document.createElement('button');
      discard.type = 'button';
      discard.className = 'fw-si-serp-facets__pending-discard';
      discard.textContent = (i18n && i18n.discard) || 'Discard edits';
      discard.addEventListener('click', function () {
        discardChanges();
        hidePending();
        close();
      });
      msg.id = 'fw-si-facets-pending-msg';
      note.setAttribute('aria-labelledby', msg.id);
      var actions = document.createElement('div');
      actions.className = 'fw-si-serp-facets__pending-actions';
      actions.appendChild(discard);
      actions.appendChild(apply);
      note.appendChild(msg);
      note.appendChild(actions);
      overlay.appendChild(note);
      drawer.appendChild(overlay);
      apply.focus();
    }

    openBtn.setAttribute('aria-expanded', 'false');
    openBtn.addEventListener('click', function (e) {
      e.preventDefault();
      if (isOpen()) {
        requestClose();
      } else {
        open();
      }
    });

    /** The Category button and category chip open the same drawer at the Category section. */
    var catBtn = qs(root, '[data-fw-si-cat-open]');
    function openAtCategories(e) {
      e.preventDefault();
      open();
      var section = qs(shell, '[data-fw-si-cat-section]');
      if (section && section.scrollIntoView) {
        section.scrollIntoView({ block: 'start' });
      }
    }
    if (catBtn) {
      catBtn.addEventListener('click', openAtCategories);
    }

    qsa(shell, '[data-fw-si-facets-close]').forEach(function (el) {
      el.addEventListener('click', function (e) {
        e.preventDefault();
        requestClose();
      });
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && isOpen()) {
        e.preventDefault();
        // Esc on the prompt dismisses it and returns to the filters.
        if (qs(shell, '.fw-si-serp-facets__pending')) {
          hidePending();
          return;
        }
        requestClose();
      }
    });

    function recount() {
      if (form && facts.length) {
        syncBoxPins();
        paintCounts(form, countFacets(facts, currentSelection()), i18n);
      }
    }

    /**
     * Checked boxes under a category heading are that category's filter.
     * Black under Hats does not limit shoes. A category with nothing checked keeps every product.
     */
    function syncBoxPins() {
      var inputs = qsa(form, 'input[data-fw-si-pin-cat]');
      if (!inputs.length) {
        return;
      }
      var checkedCats = {};
      qsa(form, 'input[data-fw-si-facet="cat"]:checked').forEach(function (el) {
        checkedCats[String(parseInt(el.value, 10))] = true;
      });
      var pins = {};
      inputs.forEach(function (el) {
        var cat = parseInt(el.getAttribute('data-fw-si-pin-cat'), 10);
        if (!el.checked || !checkedCats[String(cat)]) {
          return;
        }
        var key = boxKey(el);
        if (!pins[key]) {
          pins[key] = [];
        }
        if (pins[key].indexOf(cat) === -1) {
          pins[key].push(cat);
        }
      });
      groupPins = pins;
      var ids = [];
      qsa(form, 'input[data-fw-si-facet="cat"]:checked').forEach(function (el) {
        var id = parseInt(el.value, 10);
        if (id > 0) {
          ids.push(id);
        }
      });
      groupCats = leafIds(ids);
    }

    /** Checked categories that are not a parent of another checked category. */
    function leafIds(ids) {
      var leaves = [];
      ids.forEach(function (id) {
        var ancestor = false;
        ids.forEach(function (other) {
          if (other === id || ancestor) {
            return;
          }
          var p = catParent[String(other)] || 0;
          var guard = 0;
          while (p && guard < 12) {
            if (Number(p) === id) {
              ancestor = true;
              break;
            }
            p = catParent[String(p)] || 0;
            guard++;
          }
        });
        if (!ancestor && leaves.indexOf(id) === -1) {
          leaves.push(id);
        }
      });
      return leaves;
    }

    /** Box key for a checkbox, matching the service's recognized entries (g + ':' + v). */
    function boxKey(el) {
      var type = el.getAttribute('data-fw-si-facet');
      if (type === 'cat') {
        return 'cats:' + el.value;
      }
      if (type === 'attr') {
        return 'attr:' + (el.getAttribute('data-fw-si-attr-tax') || '') + ':' + String(el.value).toLowerCase();
      }
      return 'size_' + (el.getAttribute('data-fw-si-size-family') || '') + ':' + String(el.value).toLowerCase();
    }

    /**
     * The typed words with any word removed whose boxes are all unchecked ("shoe 10 tan" with 10 unchecked
     * reads "shoe tan"). Re-checking puts it back where it was. Boxes the shopper checks add no words.
     */
    function queryFromBoxes() {
      return buildQuery().text;
    }

    /**
     * The search box after Apply (text) and the shopper's own words without category names (own).
     * Category words are swapped for the checked categories' names, where the first one was typed:
     * "running shoes" switched to Casual reads "casual shoes"; "red" + Backpacks reads "red backpacks";
     * a category added to "size 10" goes before the size ("shoes size 10").
     */
    function buildQuery() {
      if (!form) {
        return { text: typedQuery, own: typedQuery };
      }
      var esc = function (s) {
        return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      };
      var MARK = '\u0001';
      var text = ' ' + typedQuery + ' ';
      var tidy = function (s) {
        return s.replace(/(^|\s)[,>](?=\s|$)/g, ' ').replace(/\s+,/g, ',').replace(/,+\s*$/, '').replace(/\s+/g, ' ').trim();
      };
      // Two category phrases in different places ("red shoes 11, black hats medium") stay where they
      // were typed. Checking another color does not move them or write that color into the box.
      var catPhrases = [];
      recognized.forEach(function (r) {
        var phrase = r.g === 'cats' ? String(r.w || '').toLowerCase() : '';
        if (phrase && catPhrases.indexOf(phrase) === -1) {
          catPhrases.push(phrase);
        }
      });
      if (catPhrases.length >= 2) {
        var kept = tidy(removeUncheckedWords(text));
        // "red shoes and blue hats" with shoes removed leaves a dangling "and".
        kept = kept.replace(/^(?:and|or)\b\s+/i, '').replace(/\s+\b(?:and|or)$/i, '').replace(/\s+/g, ' ').trim();
        return { text: kept, own: kept };
      }
      // Words that matched nothing are not kept: "nike shoes" with Shoes unchecked leaves nothing to search.
      leftOutWords.forEach(function (word) {
        text = text.replace(new RegExp('(\\s)' + esc(word) + '(?=\\s)', 'i'), '$1');
      });
      var mark = function (phrase) {
        if (phrase) {
          text = text.replace(new RegExp('(\\s)' + esc(phrase) + '(?=[\\s,])', 'i'), '$1' + MARK);
        }
      };
      mark(appliedCatText);
      recognized.forEach(function (r) {
        if (r.g === 'cats') {
          mark(String(r.w || ''));
        }
      });
      text = removeUncheckedWords(text);
      // A list of names ("running shoes, casual shoes", "shoes > running") collapses into one place.
      text = text.replace(new RegExp(MARK + '(\\s*[,>]?\\s*' + MARK + ')+', 'g'), MARK);
      var own = tidy(text.split(MARK).join(' '));
      // "*" (everything, admin testing) stays as typed; the chips show the category.
      if (own === '*') {
        return { text: own, own: own };
      }
      var names = catText();
      if (text.indexOf(MARK) !== -1) {
        text = text.replace(MARK, names).split(MARK).join(' ');
      } else if (names) {
        var at = -1;
        recognized.forEach(function (r) {
          if (r.g.indexOf('size_') !== 0) {
            return;
          }
          var m = new RegExp('\\s((?:size|sizes|sz)\\s+)?' + esc(String(r.w || '')) + '(?=\\s)', 'i').exec(text);
          if (m && (at === -1 || m.index < at)) {
            at = m.index;
          }
        });
        text = at === -1 ? text + ' ' + names : text.slice(0, at) + ' ' + names + text.slice(at);
      }
      return { text: tidy(text), own: own };
    }

    function removeUncheckedWords(text) {
      if (!recognized.length) {
        return text;
      }
      var checked = {};
      var present = {};
      qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
        present[boxKey(el)] = true;
        if (el.checked) {
          checked[boxKey(el)] = true;
        }
      });
      var byWord = {};
      recognized.forEach(function (r) {
        var word = String(r.w || '');
        if (!word) {
          return;
        }
        var key = r.g === 'cats' ? 'cats:' + r.v : r.g + ':' + String(r.v).toLowerCase();
        var entry = (byWord[word.toLowerCase()] = byWord[word.toLowerCase()] || { word: word, keep: false, lead: '' });
        if (checked[key] || !present[key]) {
          entry.keep = true;
        }
        // "size 10" and "color black": the word naming the group goes with the option.
        if (r.g.indexOf('size_') === 0) {
          entry.lead = '(?:(?:size|sizes|sz)\\s+)?';
        } else if (/^attr:pa_colou?r$/.test(r.g)) {
          entry.lead = '(?:(?:color|colour)\\s+)?';
        }
      });
      keysOf(byWord).forEach(function (k) {
        var entry = byWord[k];
        if (entry.keep) {
          return;
        }
        var safe = entry.word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        text = text.replace(new RegExp('(\\s)' + entry.lead + safe + '(?=\\s)', 'i'), '$1');
      });
      return text;
    }

    function setQuery(text) {
      if (searchInput) {
        searchInput.value = text;
        searchInput.dispatchEvent(new Event('input', { bubbles: true }));
      }
      if (queryHidden) {
        queryHidden.value = text;
      }
    }

    // Hidden in the empty state. The Category and Filter buttons stay so the shopper can check a box again.
    var resultParts = ['.fw-si-serp-results', '.fw-si-serp-pagination-bottom', '.fw-si-serp-heading', '.fw-si-serp-spell-suggestion', '.fw-si-serp-no-results', '.fw-si-serp-results-meta'];

    function showPrompt() {
      if (!searchInput || !searchInput.form || qs(searchInput.form, '.fw-si-search-prompt')) {
        return;
      }
      var bubble = document.createElement('div');
      bubble.className = 'fw-si-search-prompt';
      bubble.setAttribute('role', 'status');
      bubble.textContent = (i18n && i18n.empty_prompt) || "Type what you're looking for";
      // Sits above the box; the arrow (14px in) points at where the cursor blinks in the empty input.
      var box = searchInput.parentNode;
      box.appendChild(bubble);
      var pad = parseFloat(window.getComputedStyle(searchInput).paddingLeft) || 0;
      bubble.style.left = Math.max(0, searchInput.offsetLeft + pad - 14) + 'px';
      // White text on a dark accent, dark text on a light one.
      var rgb = (window.getComputedStyle(bubble).backgroundColor.match(/\d+/g) || [0, 0, 0]).map(Number);
      var lum = (0.299 * rgb[0] + 0.587 * rgb[1] + 0.114 * rgb[2]) / 255;
      bubble.classList.toggle('is-light', lum > 0.62);
    }

    function hidePrompt() {
      qsa(document, '.fw-si-search-prompt').forEach(function (el) {
        el.parentNode.removeChild(el);
      });
    }

    /** No boxes checked and no words left: nothing to show, so ask for a new search (no request is made). */
    function enterEmpty(record) {
      emptyActive = true;
      setQuery('');
      appliedAtLoad = { cats: [], filters: [] };
      renderResultChips();
      resultParts.forEach(function (sel) {
        qsa(root, sel).forEach(function (el) {
          // Inline !important, because theme and grid styles override the hidden attribute and plain inline display.
          el.setAttribute('data-fw-si-empty-hidden', el.style.display || '');
          el.style.setProperty('display', 'none', 'important');
        });
      });
      showPrompt();
      // The results are gone; bring the search box and its note into view so the page never looks blank.
      if (searchInput && searchInput.scrollIntoView) {
        searchInput.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
      if (isOpen()) {
        focusBoxOnClose = true;
      } else if (searchInput) {
        searchInput.focus({ preventScroll: true });
      }
      paintTitle('', 0);
      if (record && window.history && window.history.pushState) {
        window.history.pushState(takeSnap(), '', emptyUrl());
      }
    }

    /** Whether every product the checked boxes could show is in the starting set, so the count is exact. */
    function countIsExact(sel) {
      if (scope === 'all' || scope === 'words') {
        return true;
      }
      if (scope === 'category') {
        var start = (startCats || startSel.cats || []).map(String);
        if (!sel.cats.length) {
          return false;
        }
        return sel.cats.every(function (c) {
          var id = String(c);
          var guard = 0;
          while (id && id !== '0' && guard++ < 50) {
            if (start.indexOf(id) !== -1) {
              return true;
            }
            id = catParent[id] != null ? String(catParent[id]) : '';
          }
          return false;
        });
      }
      if (scope === 'filters') {
        var narrower = function (now, was) {
          return now.length > 0 && now.every(function (v) {
            return isSlugSelected(v, was);
          });
        };
        var ok = true;
        keysOf(startSel.attrs || {}).forEach(function (tax) {
          if ((startSel.attrs[tax] || []).length && !narrower(sel.attrs[tax] || [], startSel.attrs[tax])) {
            ok = false;
          }
        });
        ['size_apparel', 'size_footwear', 'size_hat'].forEach(function (k) {
          if ((startSel[k] || []).length && !narrower(sel[k] || [], startSel[k])) {
            ok = false;
          }
        });
        return ok;
      }
      return false;
    }

    /** "25 results" under the drawer title while choosing, when the count is exact; hidden otherwise. */
    function updateApplyLabel() {
      var countEl = qs(shell, '[data-fw-si-facets-count]');
      if (applyBtn && !applyBtn.disabled) {
        applyBtn.textContent = applyText;
      }
      if (!countEl || !form) {
        return;
      }
      var sel = currentSelection();
      var anyChecked = !!qs(form, 'input[data-fw-si-facet]:checked');
      if (!facts.length || (!anyChecked && queryFromBoxes() === '') || !countIsExact(sel)) {
        countEl.hidden = true;
        return;
      }
      var n = 0;
      var scope = resultScope(facts, sel);
      facts.forEach(function (f) {
        if (checkFact(f, sel, '', scope)) {
          n++;
        }
      });
      var tpl = n === 0 ? (i18n.show_none || 'No results') : n === 1 ? (i18n.show_one || '%d result') : (i18n.show_many || '%d results');
      countEl.textContent = tpl.replace('%d', String(n));
      countEl.classList.toggle('is-none', n === 0);
      countEl.hidden = false;
    }

    if (searchInput) {
      searchInput.addEventListener('input', hidePrompt);
    }

    if (form) {
      // Category boxes follow the tree before anything else reads them (capture runs first):
      // checking the last unchecked child checks the parent; unchecking a child of a fully checked parent
      // unchecks the parent; unchecking a parent whose children are all checked unchecks them too.
      form.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.getAttribute || t.getAttribute('data-fw-si-facet') !== 'cat') {
          return;
        }
        var byId = {};
        catInputs().forEach(function (el) {
          byId[String(el.value)] = el;
        });
        var isOn = function (id) {
          return !!(byId[id] && byId[id].checked);
        };
        var id = String(t.value);
        var kids = catChildren[id] || [];
        if (!t.checked && kids.length && kids.every(isOn)) {
          catsBelow(id).forEach(function (k) {
            if (byId[k]) {
              byId[k].checked = false;
            }
          });
        }
        var node = id;
        var guard = 0;
        while (guard++ < 50) {
          var p = catParent[node] != null ? String(catParent[node]) : '0';
          if (p === '0' || !byId[p]) {
            break;
          }
          var siblings = catChildren[p] || [];
          if (t.checked) {
            if (!siblings.every(isOn)) {
              break;
            }
            byId[p].checked = true;
          } else {
            var othersOn = siblings.every(function (k) {
              return k === node || isOn(k);
            });
            if (!byId[p].checked || !othersOn) {
              break;
            }
            byId[p].checked = false;
          }
          node = p;
        }
      }, true);
      form.addEventListener('change', function (e) {
        var t = e.target;
        // "All Colors" / "All Categories": tick or clear every option in that dropdown.
        if (t && t.hasAttribute && t.hasAttribute('data-fw-si-all-toggle')) {
          var box = t.closest ? t.closest('[data-fw-si-ms]') : null;
          qsa(box || form, 'input[data-fw-si-facet]').forEach(function (el) {
            el.checked = t.checked;
          });
          recount();
          updateApplyLabel();
          hidePending();
          return;
        }
        if (t && t.getAttribute && (t.getAttribute('data-fw-si-facet') || t.hasAttribute('data-fw-si-price-min') || t.hasAttribute('data-fw-si-price-max'))) {
          recount();
          updateApplyLabel();
          hidePending();
        }
      });
    }

    // Clear filters: uncheck colors, sizes, brands and reset price. The category stays (it is what the shopper
    // is shopping in; its chip × removes it). Nothing changes on the page until Apply.
    var clearLink = qs(shell, '[data-fw-si-facets-clear]');
    if (clearLink && form) {
      clearLink.addEventListener('click', function (e) {
        e.preventDefault();
        qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
          if (el.getAttribute('data-fw-si-facet') !== 'cat') {
            el.checked = false;
          }
        });
        ['[data-fw-si-price-min]', '[data-fw-si-price-max]'].forEach(function (sel, i) {
          var el = qs(form, sel);
          if (el) {
            el.value = el.getAttribute(i === 0 ? 'data-default-min' : 'data-default-max') || el.value;
            el.dispatchEvent(new Event('input', { bubbles: true }));
          }
        });
        qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
        recount();
        updateApplyLabel();
        hidePending();
      });
    }

    // ---- Category chip in the panel: one chip (name, Multiple (n), All (n)); × clears it and shows the dropdown.
    var catGroup = form ? qs(form, '[data-fw-si-cat-group]') : null;
    var catChip = catGroup ? qs(catGroup, '[data-fw-si-cat-chip]') : null;
    var catBox = catGroup ? qs(catGroup, '[data-fw-si-ms]') : null;
    var catChipMode = false;

    function catInputs() {
      return catGroup ? qsa(catGroup, 'input[data-fw-si-facet="cat"]') : [];
    }

    function optionLabel(el) {
      var label = el.closest ? el.closest('label') : null;
      var span = label ? qs(label, '.fw-si-serp-facets__option-label') : null;
      return span ? span.textContent.trim() : String(el.value);
    }

    function catName(id) {
      var el = catInputs().filter(function (c) {
        return String(c.value) === String(id);
      })[0];
      return el ? optionLabel(el) : String(id);
    }

    /**
     * One chip for the checked categories, counted the way the results are: Shoes + Casual Shoes reads
     * "Casual Shoes", Shoes with every child checked reads "Shoes"; otherwise Multiple (n), or All (n).
     */
    function catSummary(on) {
      var total = catInputs().length;
      if (total > 1 && on.length === total) {
        return { n: total, text: (i18n.chip_all || 'All (%d)').replace('%d', String(total)) };
      }
      var eff = effectiveCats(on.map(function (el) {
        return el.value;
      }));
      var shown = on.filter(function (el) {
        return eff.indexOf(String(el.value)) !== -1;
      });
      if (shown.length === 1) {
        return { n: 1, text: optionLabel(shown[0]) };
      }
      return { n: shown.length, text: (i18n.chip_multiple || 'Multiple (%d)').replace('%d', String(shown.length)) };
    }

    function syncCatChip() {
      if (!catChip || !catBox) {
        return;
      }
      var all = catInputs();
      var on = all.filter(function (el) {
        return el.checked;
      });
      var show = catChipMode && on.length > 0;
      catChip.hidden = !show;
      catBox.style.display = show ? 'none' : '';
      if (show) {
        var name = qs(catChip, '[data-fw-si-cat-chip-edit]');
        var text = catSummary(on).text;
        name.textContent = text;
        name.title = text;
      }
    }

    function resetCatChip() {
      catChipMode = catInputs().some(function (el) {
        return el.checked;
      });
      syncCatChip();
    }

    // ---- Category names in the search box (lowercase).
    function catInputById(id) {
      var found = null;
      catInputs().forEach(function (el) {
        if (String(el.value) === String(id)) {
          found = el;
        }
      });
      return found;
    }

    /** "running shoes" when the name already says its parent; "shoes > running" when not, or when the name repeats. */
    function catBoxName(id) {
      var el = catInputById(id);
      var name = el ? optionLabel(el).toLowerCase() : '';
      var p = catParent[id] != null ? String(catParent[id]) : '0';
      var parentEl = p !== '0' ? catInputById(p) : null;
      if (!name || !parentEl) {
        return name;
      }
      var parentName = optionLabel(parentEl).toLowerCase();
      var repeats = catInputs().filter(function (x) {
        return optionLabel(x).toLowerCase() === name;
      }).length > 1;
      return !repeats && name.indexOf(parentName) !== -1 ? name : parentName + ' > ' + name;
    }

    /**
     * Search box text for the checked categories: one name, or names joined by commas; three or more under
     * one parent read as the parent ("shoes"); every category checked adds nothing.
     */
    function catText() {
      var all = catInputs();
      var on = all.filter(function (el) {
        return el.checked;
      });
      if (!on.length || (all.length > 1 && on.length === all.length)) {
        return '';
      }
      var eff = effectiveCats(on.map(function (el) {
        return el.value;
      }));
      if (eff.length >= 3) {
        var parents = eff.map(function (c) {
          return catParent[c] != null ? String(catParent[c]) : '0';
        });
        var same = parents.every(function (p) {
          return p === parents[0];
        });
        if (same && parents[0] !== '0' && catInputById(parents[0])) {
          return catBoxName(parents[0]);
        }
      }
      return eff.map(catBoxName).filter(Boolean).join(', ');
    }

    // The category names this page's boxes stand for, as they appear in the search box after an Apply.
    var appliedCatText = catText();

    /** Swap the category chip for its dropdown, open, to change or narrow the category. */
    function showCatDropdown() {
      if (!catChip || !catBox) {
        return;
      }
      catChipMode = false;
      syncCatChip();
      catBox.classList.add('is-open');
      var toggle = qs(catBox, '[data-fw-si-ms-toggle]');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'true');
        toggle.focus();
      }
    }

    /** The category chip on the results page opens the drawer with that dropdown open, as the chip in the drawer does. */
    function openCategoryDropdown(e) {
      e.preventDefault();
      e.stopPropagation();
      open();
      showCatDropdown();
    }

    if (catChip && catBox) {
      // The name opens the category dropdown to change or narrow it.
      qs(catChip, '[data-fw-si-cat-chip-edit]').addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        showCatDropdown();
      });
      // × clears the category and shows the dropdown (pending until Apply).
      qs(catChip, '[data-fw-si-cat-chip-clear]').addEventListener('click', function (e) {
        e.preventDefault();
        catInputs().forEach(function (el) {
          el.checked = false;
        });
        catChipMode = false;
        syncCatChip();
        refreshMs(catBox);
        recount();
        updateApplyLabel();
      });
    }

    // ---- Chips on the results page for what is applied: Category: [chip] | Filters: [chips] Clear filters.
    function submitFilters() {
      if (form.requestSubmit) {
        form.requestSubmit();
      } else {
        form.dispatchEvent(new Event('submit', { cancelable: true }));
      }
    }

    function resetPrice() {
      ['[data-fw-si-price-min]', '[data-fw-si-price-max]'].forEach(function (sel, i) {
        var el = qs(form, sel);
        if (el) {
          el.value = el.getAttribute(i === 0 ? 'data-default-min' : 'data-default-max') || el.value;
        }
      });
    }

    function clearNonCategory() {
      qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
        if (el.getAttribute('data-fw-si-facet') !== 'cat') {
          el.checked = false;
        }
      });
      resetPrice();
    }

    /**
     * Chip text for the checked options of one group that limit the same categories.
     * One: "Size 10 Shoes", "M Hats", "Red Hats". Two: "Size 9, 10 Shoes", "Red, Navy Hats".
     * Three or more collapse: "Multiple Shoe Sizes (3)", "Multiple Colors (3)".
     */
    function appliedChipLabel(key, inputs, where, noun) {
      var labels = inputs.map(optionLabel);
      if (labels.length >= 3 && noun) {
        return (i18n.chip_many || 'Multiple %1$s (%2$d)').replace('%1$s', noun).replace('%2$d', String(labels.length));
      }
      var numeric = key.indexOf('s:') === 0 && labels.every(function (l) {
        return /^[0-9]+(\.[0-9]+)?$/.test(l);
      });
      var head = labels.join(', ');
      if (numeric) {
        head = (i18n.chip_size || 'Size %s').replace('%s', head);
      }
      if (where && where.length) {
        head = (i18n.chip_scoped || '%1$s %2$s').replace('%1$s', head).replace('%2$s', where.map(catName).join(', '));
      }
      return head;
    }

    /** What is applied when the page loads (the drawer may later hold edits that are not applied). */
    function appliedFilters() {
      var groups = {};
      qsa(form, 'input[data-fw-si-facet="attr"], input[data-fw-si-facet="size"]').forEach(function (el) {
        var type = el.getAttribute('data-fw-si-facet');
        var key = type === 'attr' ? 'a:' + el.getAttribute('data-fw-si-attr-tax') : 's:' + el.getAttribute('data-fw-si-size-family');
        (groups[key] = groups[key] || []).push(el);
      });
      var items = [];
      keysOf(groups).forEach(function (key) {
        var inputs = groups[key];
        var on = inputs.filter(function (el) {
          return el.checked;
        });
        // Every option checked limits nothing, so the group gets no chip.
        if (!on.length || (inputs.length > 1 && on.length === inputs.length)) {
          return;
        }
        // Options that limit the same categories share one chip.
        var buckets = {};
        var order = [];
        on.forEach(function (el) {
          var where = appliesAtLoad[boxKey(el)] || [];
          var id = where.slice().sort(function (a, b) {
            return a - b;
          }).join(',');
          if (!buckets[id]) {
            buckets[id] = { where: where, inputs: [] };
            order.push(id);
          }
          buckets[id].inputs.push(el);
        });
        var group = inputs[0].closest ? inputs[0].closest('[data-fw-si-noun]') : null;
        var noun = group ? (group.getAttribute('data-fw-si-noun') || '') : '';
        order.forEach(function (id) {
          var bucket = buckets[id];
          items.push({ label: appliedChipLabel(key, bucket.inputs, bucket.where, noun), inputs: bucket.inputs });
        });
      });
      var sel = readSelection(form);
      var minBox = qs(form, '[data-fw-si-price-min]');
      var maxBox = qs(form, '[data-fw-si-price-max]');
      if ((sel.min != null || sel.max != null) && minBox && maxBox) {
        items.push({ label: money(minBox.value) + ' \u2013 ' + money(maxBox.value), price: true });
      }
      return items;
    }

    var appliedAtLoad = null;

    function chip(text, onName, onRemove) {
      var wrap = document.createElement('span');
      wrap.className = 'fw-si-chip fw-si-chip--applied';
      var name = document.createElement('button');
      name.type = 'button';
      name.className = 'fw-si-chip__name';
      name.textContent = text;
      name.title = text;
      name.addEventListener('click', onName);
      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'fw-si-chip__x';
      x.setAttribute('aria-label', (i18n.chip_remove || 'Remove %s').replace('%s', text));
      x.textContent = '×';
      x.addEventListener('click', onRemove);
      wrap.appendChild(name);
      wrap.appendChild(x);
      return wrap;
    }

    /** Button text: "Filter" with nothing applied, "Filter:" for one, the count badge and "Filters:" for more. */
    function setButton(btn, n, zero, one, many) {
      if (!btn) {
        return;
      }
      var badge = qs(btn, '.fw-si-serp-filter-btn__count');
      var label = qs(btn, '.fw-si-serp-filter-btn__label');
      if (badge) {
        badge.textContent = String(n);
        badge.hidden = n < 2;
      }
      if (label) {
        label.textContent = n > 1 ? many : n === 1 ? one : zero;
      }
    }

    /**
     * A filter chip on the results page opens the drawer at that filter.
     * While the lists fit, the dropdown opens and the others stay open.
     * When they would scroll, that category opens, that list opens, and the other categories close.
     */
    function openGroupFor(e, el) {
      e.preventDefault();
      e.stopPropagation();
      var group = el && el.closest ? el.closest('fieldset') : null;
      if (group && group.hidden) {
        group.hidden = false;
      }
      var box = el && el.closest ? el.closest('[data-fw-si-ms]') : null;
      var block = el && el.closest ? el.closest('[data-fw-si-cat-block]') : null;
      open();
      scheduleFit(box || block ? { box: box, block: block, group: group } : null);
    }

    var fitToken = 0;

    function scheduleFit(focus) {
      var token = ++fitToken;
      window.requestAnimationFrame(function () {
        if (token !== fitToken) {
          return;
        }
        fitDrawer(focus);
      });
    }

    function setCatSection(block, openSection) {
      block.classList.toggle('is-collapsed', !openSection);
      var btn = qs(block, '[data-fw-si-cat-toggle]');
      if (btn) {
        btn.setAttribute('aria-expanded', openSection ? 'true' : 'false');
      }
    }

    function sectionHasCheck(block) {
      var on = false;
      qsa(block, 'input[data-fw-si-facet]:checked').forEach(function (el) {
        if (el.getAttribute('data-fw-si-facet') !== 'cat') {
          on = true;
        }
      });
      return on;
    }

    function paintCatSummaries() {
      qsa(form, '[data-fw-si-cat-block]').forEach(function (block) {
        var slot = qs(block, '[data-fw-si-cat-summary]');
        if (!slot) {
          return;
        }
        var labels = [];
        qsa(block, '[data-fw-si-ms]').forEach(function (box) {
          qsa(box, 'input[data-fw-si-facet]:checked').forEach(function (el) {
            var lab = el.parentNode && el.parentNode.querySelector('.fw-si-serp-facets__option-label');
            if (lab && lab.textContent && labels.length < 3) {
              labels.push(lab.textContent);
            }
          });
        });
        slot.textContent = labels.join(', ');
      });
    }

    function closeDropdowns() {
      qsa(shell, '[data-fw-si-ms].is-open').forEach(function (other) {
        other.classList.remove('is-open');
        var btn = qs(other, '[data-fw-si-ms-toggle]');
        if (btn) {
          btn.setAttribute('aria-expanded', 'false');
        }
      });
    }

    function openDropdown(box) {
      if (!box) {
        return;
      }
      closeDropdowns();
      box.classList.add('is-open');
      var toggle = qs(box, '[data-fw-si-ms-toggle]');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'true');
        try {
          toggle.focus({ preventScroll: true });
        } catch (err) {
          toggle.focus();
        }
      }
    }

    function refreshDropdownLabels() {
      qsa(form, '[data-fw-si-ms]').forEach(refreshMs);
    }

    /**
     * Sections stay open while the drawer fits. When it would scroll, a category with a checked filter
     * stays open and the others close. The tighter layout is only added if it still would scroll.
     * A chip focus opens that category and that list, and closes the other categories when they do not fit.
     */
    function fitDrawer(focus) {
      if (!form || shell.hasAttribute('hidden')) {
        return;
      }
      var body = qs(shell, '.fw-si-serp-facets__body');
      if (!body) {
        return;
      }
      var blocks = qsa(form, '[data-fw-si-cat-block]');
      blocks.forEach(function (block) {
        setCatSection(block, true);
      });
      form.classList.remove('fw-si-serp-facets--compact');
      closeDropdowns();
      refreshDropdownLabels();
      var overflows = function () {
        return body.scrollHeight > body.clientHeight + 4;
      };
      if (overflows() && blocks.length) {
        blocks.forEach(function (block) {
          var keep = focus && focus.block ? block === focus.block : sectionHasCheck(block);
          setCatSection(block, keep);
        });
      }
      if (overflows()) {
        form.classList.add('fw-si-serp-facets--compact');
        refreshDropdownLabels();
      }
      paintCatSummaries();
      if (focus && focus.box) {
        if (focus.block) {
          setCatSection(focus.block, true);
        }
        openDropdown(focus.box);
      }
      // The open list slides down over a quarter second, so scroll now and again when it has finished.
      // Otherwise Hats stays under the footer.
      var scrollEl = focus && (focus.block || focus.group || focus.box);
      var scrollToken = fitToken;
      scrollDrawerTo(scrollEl);
      window.setTimeout(function () {
        if (scrollToken !== fitToken) {
          return;
        }
        scrollDrawerTo(scrollEl);
      }, 280);
    }

    function scrollDrawerTo(el) {
      var body = qs(shell, '.fw-si-serp-facets__body');
      if (!body || !el || !el.getBoundingClientRect) {
        return;
      }
      var pad = 8;
      var bodyRect = body.getBoundingClientRect();
      var delta = el.getBoundingClientRect().top - bodyRect.top - pad;
      var list = el.querySelector ? el.querySelector('.fw-si-facet-ms.is-open .fw-si-serp-facets__options') : null;
      if (list) {
        var hang = list.getBoundingClientRect().bottom - (bodyRect.bottom - pad);
        if (hang > delta) {
          delta = hang;
        }
      }
      var next = body.scrollTop + delta;
      body.scrollTop = next < 0 ? 0 : next;
    }

    if (form) {
    qsa(form, '[data-fw-si-cat-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var block = btn.closest ? btn.closest('[data-fw-si-cat-block]') : null;
        if (!block) {
          return;
        }
        setCatSection(block, block.classList.contains('is-collapsed'));
      });
    });
    }

    /** Results page: [Category button] [chip]  [Filter button] [chips]. Each × applies at once. */
    function renderResultChips() {
      if (!form || !appliedAtLoad) {
        return;
      }
      var cats = appliedAtLoad.cats;
      var filters = appliedAtLoad.filters;
      var catSum = catSummary(cats);
      setButton(catBtn, catSum.n, i18n.btn_category || 'Category', i18n.btn_category_1 || 'Category:', i18n.btn_categories || 'Categories:');
      setButton(openBtn, filters.length, i18n.btn_filter || 'Filter', i18n.btn_filter_1 || 'Filter:', i18n.btn_filters || 'Filters:');
      qsa(root, '.fw-si-chip--applied').forEach(function (el) {
        el.parentNode.removeChild(el);
      });
      var catGroup = qs(root, '[data-fw-si-chips-cats]');
      var filterGroup = qs(root, '[data-fw-si-chips-filters]');
      var openDrawer = function (e) {
        e.preventDefault();
        open();
      };
      if (cats.length && catGroup) {
        catGroup.appendChild(chip(catSum.text, openCategoryDropdown, function (e) {
          e.preventDefault();
          catInputs().forEach(function (el) {
            el.checked = false;
          });
          submitFilters();
        }));
      }
      if (!filters.length || !filterGroup) {
        return;
      }
      // Desktop shows up to 2 filter chips (one row with the category), phones 1; more collapse into Multiple (n).
      var mobile = !!(window.matchMedia && window.matchMedia('(max-width: 639px)').matches);
      var max = mobile ? 1 : 2;
      if (filters.length <= max) {
        filters.forEach(function (item) {
          filterGroup.appendChild(chip(item.label, function (e) {
            openGroupFor(e, item.price ? qs(form, '[data-fw-si-price-min]') : item.inputs[0]);
          }, function (e) {
            e.preventDefault();
            if (item.price) {
              resetPrice();
              applyQueryWithoutPrice();
            } else {
              item.inputs.forEach(function (el) {
                el.checked = false;
              });
            }
            submitFilters();
          }));
        });
      } else {
        filterGroup.appendChild(chip((i18n.chip_multiple || 'Multiple (%d)').replace('%d', String(filters.length)), openDrawer, function (e) {
          e.preventDefault();
          clearNonCategory();
          submitFilters();
        }));
      }
    }

    if (form) {
      appliedAtLoad = {
        cats: catInputs().filter(function (el) {
          return el.checked;
        }),
        filters: appliedFilters()
      };
      renderResultChips();
      if (window.matchMedia) {
        var mq = window.matchMedia('(max-width: 639px)');
        var onChange = function () {
          renderResultChips();
        };
        if (mq.addEventListener) {
          mq.addEventListener('change', onChange);
        } else if (mq.addListener) {
          mq.addListener(onChange);
        }
      }
    }
    resetCatChip();

    // Filters with no words that match nothing anywhere: same as nothing to show, so ask for a new search.
    if (form && serverQuery === '' && !qs(root, '.fw-si-serp-results') && /[?&]fw_f=/.test(window.location.search)) {
      qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
        el.checked = false;
      });
      resetPrice();
      qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
      resetCatChip();
      enterEmpty();
    }

    recount();
    updateApplyLabel();

    // Coming back with the browser's Back button can restore the page exactly as it was left (edited boxes,
    // emptied results). Load it fresh in that case so it matches its address; otherwise re-enable Apply.
    window.addEventListener('pageshow', function (ev) {
      // Results updated in place replaced this drawer; the one showing now handles it.
      if (!ev.persisted || !document.body.contains(shell)) {
        return;
      }
      if (restoreServerState() || emptyActive) {
        window.location.reload();
        return;
      }
      if (applyBtn) {
        applyBtn.disabled = false;
        applyBtn.removeAttribute('aria-busy');
        updateApplyLabel();
      }
    });
    wirePriceReadout(shell);
    wirePriceSlider(shell);

    // From the predictive menu's Category / Filter buttons: open the drawer (Category opens its dropdown).
    var openParam = (window.location.search.match(/[?&]fw_open=(filters|categories)(?:&|$)/) || [])[1];
    if (openParam) {
      open();
      if (openParam === 'categories') {
        showCatDropdown();
        var catSection = qs(shell, '[data-fw-si-cat-section]');
        if (catSection && catSection.scrollIntoView) {
          catSection.scrollIntoView({ block: 'start' });
        }
      }
      // Reloading or sharing the page should not open the drawer again.
      if (window.history && window.history.replaceState && window.URL) {
        var cleanUrl = new URL(window.location.href);
        cleanUrl.searchParams.delete('fw_open');
        window.history.replaceState(window.history.state, '', cleanUrl.toString());
      }
    }

    function canLocal() {
      return !!(poolIds.length && poolIds.length === facts.length && scope && qs(root, '.fw-si-serp-results'));
    }

    function perPageValue() {
      var sel = document.getElementById('fw-si-serp-per-page');
      var n = sel ? parseInt(sel.value, 10) : 0;
      if (!n && form) {
        var hidden = qs(form, '[name="per_page"]');
        n = hidden ? parseInt(hidden.value, 10) : 0;
      }
      return n > 0 ? n : 6;
    }

    function syncPerPage() {
      var sel = document.getElementById('fw-si-serp-per-page');
      var hidden = form ? qs(form, '[name="per_page"]') : null;
      if (sel && hidden) {
        hidden.value = sel.value;
      }
    }

    /** Categories a checked filter was paired with. An empty list means it is not tied to one category. */
    function filterCats(el) {
      var pin = parseInt(el.getAttribute('data-fw-si-pin-cat') || '0', 10);
      if (pin > 0) {
        return [pin];
      }
      var key = boxKey(el);
      var fromApply = appliesAtLoad[key];
      var fromPin = loadPins[key];
      var src = fromApply && fromApply.length ? fromApply : fromPin;
      if (!src || !src.length) {
        return [];
      }
      var out = [];
      for (var i = 0; i < src.length; i++) {
        out.push(parseInt(src[i], 10));
      }
      return out;
    }

    /**
     * Unchecking a category drops the filters that belonged to it.
     * Unchecking the last category also drops the price and every remaining filter.
     */
    function releaseFiltersForUncheckedCats() {
      if (!form || !appliedAtLoad || !appliedAtLoad.cats || !appliedAtLoad.cats.length) {
        return;
      }
      var checkedCats = {};
      qsa(form, 'input[data-fw-si-facet="cat"]:checked').forEach(function (el) {
        checkedCats[String(parseInt(el.value, 10))] = true;
      });
      var anyCat = keysOf(checkedCats).length > 0;
      qsa(form, 'input[data-fw-si-facet="attr"], input[data-fw-si-facet="size"]').forEach(function (el) {
        if (!el.checked) {
          return;
        }
        var cats = filterCats(el);
        if (!cats.length) {
          if (!anyCat) {
            el.checked = false;
          }
          return;
        }
        var still = false;
        for (var i = 0; i < cats.length; i++) {
          if (checkedCats[String(cats[i])]) {
            still = true;
          }
        }
        if (!still) {
          el.checked = false;
        }
      });
      if (!anyCat) {
        resetPrice();
      }
      qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
    }

    function collectMatches() {
      var results = qs(root, '.fw-si-serp-results');
      if (!results || !canLocal()) {
        return null;
      }
      syncBoxPins();
      var sel = currentSelection();
      var usedScope = resultScope(facts, sel);
      var cards = {};
      qsa(results, '[data-fw-result-id]').forEach(function (el) {
        cards[el.getAttribute('data-fw-result-id')] = el;
      });
      var ordered = [];
      for (var i = 0; i < facts.length; i++) {
        if (!checkFact(facts[i], sel, '', usedScope)) {
          continue;
        }
        var id = String(poolIds[i]);
        if (!cards[id]) {
          return null;
        }
        ordered.push(cards[id]);
      }
      if (originKey && selectionKey() === originKey && serverFirst.length) {
        var byId = {};
        ordered.forEach(function (el) {
          byId[el.getAttribute('data-fw-result-id')] = el;
        });
        var merged = [];
        var seen = {};
        serverFirst.forEach(function (sid) {
          if (byId[sid]) {
            merged.push(byId[sid]);
            seen[sid] = true;
          }
        });
        ordered.forEach(function (el) {
          var eid = el.getAttribute('data-fw-result-id');
          if (!seen[eid]) {
            merged.push(el);
          }
        });
        return merged;
      }
      return ordered;
    }

    function selectionKey() {
      var checks = [];
      if (form) {
        qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
          checks.push(el.checked ? '1' : '0');
        });
      }
      var minEl = form ? qs(form, '[data-fw-si-price-min]') : null;
      var maxEl = form ? qs(form, '[data-fw-si-price-max]') : null;
      return checks.join('') + '|' + (minEl ? minEl.value : '') + '|' + (maxEl ? maxEl.value : '');
    }

    function paintTitle(text, total) {
      var site = i18n.site_name || '';
      if (!text) {
        if (site) {
          document.title = site;
        }
      } else {
        var part = (i18n.doc_title || 'Search results for %s').replace('%s', text);
        document.title = site ? part + ' | ' + site : part;
      }
      var qEl = qs(root, '.fw-si-serp-heading-query');
      if (qEl) {
        qEl.textContent = text;
      }
      var heading = qs(root, '.fw-si-serp-heading');
      if (heading && total != null && heading.firstChild && heading.firstChild.nodeType === 3) {
        heading.firstChild.nodeValue = heading.firstChild.nodeValue.replace(/^\s*\d[\d,.]*\s*/, String(total) + ' ');
      }
      var bottom = qs(root, '.fw-si-serp-pagination-bottom .fw-si-serp-result-count');
      if (bottom && total != null) {
        bottom.textContent = (i18n.results_n || '%d Results').replace('%d', String(total));
      }
    }

    function emptyUrl() {
      var action = form ? form.getAttribute('action') || window.location.href : window.location.href;
      var url;
      try {
        url = new URL(action, window.location.href);
      } catch (err) {
        return window.location.href;
      }
      if (url.protocol !== window.location.protocol) {
        url.protocol = window.location.protocol;
      }
      url.search = '';
      var view = form ? qs(form, '[name="view"]') : null;
      if (view && view.value) {
        url.searchParams.set('view', view.value);
      }
      return url.toString();
    }

    function takeSnap() {
      var checks = [];
      if (form) {
        qsa(form, 'input[data-fw-si-facet]').forEach(function (el) {
          checks.push(el.checked ? 1 : 0);
        });
      }
      var minEl = form ? qs(form, '[data-fw-si-price-min]') : null;
      var maxEl = form ? qs(form, '[data-fw-si-price-max]') : null;
      return {
        fwSi: 1,
        q: searchInput ? searchInput.value : '',
        page: localPage,
        per: perPageValue(),
        checks: checks,
        min: minEl ? minEl.value : '',
        max: maxEl ? maxEl.value : '',
        empty: !!emptyActive
      };
    }

    function leaveEmpty() {
      if (!emptyActive) {
        return;
      }
      emptyActive = false;
      qsa(root, '[data-fw-si-empty-hidden]').forEach(function (el) {
        el.style.removeProperty('display');
        el.removeAttribute('data-fw-si-empty-hidden');
      });
      hidePrompt();
    }

    function ensurePagers() {
      qsa(root, '.fw-si-serp-pagination').forEach(function (nav) {
        var status = qs(nav, '.fw-si-serp-pagination__status');
        if (!qs(nav, '.fw-si-serp-pagination__link--prev')) {
          var prev = document.createElement('a');
          prev.className = 'fw-si-serp-pagination__link fw-si-serp-pagination__link--prev';
          prev.href = '#';
          prev.textContent = i18n.page_prev || 'Previous';
          nav.insertBefore(prev, status || nav.firstChild);
        }
        if (!status) {
          status = document.createElement('span');
          status.className = 'fw-si-serp-pagination__status';
          nav.appendChild(status);
        }
        if (!qs(nav, '.fw-si-serp-pagination__link--next')) {
          var next = document.createElement('a');
          next.className = 'fw-si-serp-pagination__link fw-si-serp-pagination__link--next';
          next.href = '#';
          next.textContent = i18n.page_next || 'Next';
          nav.appendChild(next);
        }
      });
    }

    /** Show one page of the downloaded matches. record pushes a history entry for this page. */
    function paintLocalPage(record) {
      var results = qs(root, '.fw-si-serp-results');
      if (!results) {
        return;
      }
      ensurePagers();
      var per = perPageValue();
      var pages = Math.max(1, Math.ceil((matchCards.length || 0) / per));
      if (localPage > pages) {
        localPage = pages;
      }
      if (localPage < 1) {
        localPage = 1;
      }
      var start = (localPage - 1) * per;
      var show = {};
      var i;
      for (i = start; i < start + per && i < matchCards.length; i++) {
        show[matchCards[i].getAttribute('data-fw-result-id')] = true;
      }
      qsa(results, '[data-fw-result-id]').forEach(function (el) {
        if (show[el.getAttribute('data-fw-result-id')]) {
          el.hidden = false;
          el.style.removeProperty('display');
          el.classList.remove('fw-si-serp-result--lazy');
          el.classList.remove('fw-si-serp-result--pool-held');
        } else {
          el.hidden = true;
          el.classList.add('fw-si-serp-result--pool-held');
          el.style.setProperty('display', 'none', 'important');
        }
      });
      for (i = start; i < start + per && i < matchCards.length; i++) {
        results.appendChild(matchCards[i]);
      }
      var label = (i18n.page_status || 'Page %1$d of %2$d').replace('%1$d', String(localPage)).replace('%2$d', String(pages));
      qsa(root, '.fw-si-serp-pagination__status').forEach(function (status) {
        status.textContent = label;
      });
      qsa(root, '.fw-si-serp-pagination__link--prev').forEach(function (link) {
        link.hidden = localPage <= 1;
      });
      qsa(root, '.fw-si-serp-pagination__link--next').forEach(function (link) {
        link.hidden = localPage >= pages;
      });
      paintTitle(searchInput ? searchInput.value : '', matchCards.length);
      if (record && window.history && window.history.pushState) {
        syncPerPage();
        var dest = buildApplyUrl();
        if (dest) {
          window.history.pushState(takeSnap(), '', dest);
        }
      }
    }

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
      // The form action can be https while this page is http. replaceState rejects a different protocol.
      if (url.protocol !== window.location.protocol) {
        url.protocol = window.location.protocol;
      }

      var drop = [];
      url.searchParams.forEach(function (_v, k) {
        if (
          k === 'fw_fcat' ||
          k === 'fw_fmin' ||
          k === 'fw_fmax' ||
          k === 'fw_pin' ||
          k === 'fw_grp' ||
          k === 'fw_scoped' ||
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

      ['s', 'view', 'fw_scope', 'per_page', 'fw_sort'].forEach(function (name) {
        var el = qs(form, '[name="' + name + '"]');
        if (!el) {
          // Sort lives outside the facet form (meta controls); keep URL value.
          if (name === 'fw_sort') {
            var sortSel = document.getElementById('fw-si-serp-sort');
            if (sortSel && sortSel.value && sortSel.value !== 'relevance') {
              url.searchParams.set(name, sortSel.value);
            }
          }
          return;
        }
        var val = (el.value || '').trim();
        if (val !== '' && !(name === 'fw_sort' && val === 'relevance')) {
          url.searchParams.set(name, val);
        } else {
          url.searchParams.delete(name);
        }
      });

      var cats = readChecked(form, 'input[data-fw-si-facet="cat"]:checked');
      url.searchParams.set('fw_f', '1');
      // The search box shows category names; the service gets only the shopper's own words (the boxes carry the rest).
      var q = buildQuery();
      if (q.own !== q.text) {
        url.searchParams.set('fw_t', q.own);
      } else {
        url.searchParams.delete('fw_t');
      }
      if (cats.length) {
        url.searchParams.set('fw_fcat', cats.join(','));
      }

      // Color, size, brand, and price apply with or without a category.
      {
        var byTax = {};
        qsa(form, 'input[data-fw-si-facet="attr"]:checked').forEach(function (el) {
          var tax = el.getAttribute('data-fw-si-attr-tax') || '';
          if (!tax || !el.value) {
            return;
          }
          if (!byTax[tax]) {
            byTax[tax] = [];
          }
          if (byTax[tax].indexOf(el.value) === -1) {
            byTax[tax].push(el.value);
          }
        });
        Object.keys(byTax).forEach(function (tax) {
          url.searchParams.set('fw_fa_' + tax, byTax[tax].join(','));
        });

        var byFamily = { apparel: [], footwear: [], hat: [] };
        qsa(form, 'input[data-fw-si-facet="size"]:checked').forEach(function (el) {
          var fam = el.getAttribute('data-fw-si-size-family') || '';
          if ((fam === 'apparel' || fam === 'footwear' || fam === 'hat') && el.value && byFamily[fam].indexOf(el.value) === -1) {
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
        if (localPage > 1) {
          url.searchParams.set('fw_page', String(localPage));
        }

        var pinInputs = qsa(form, 'input[data-fw-si-pin-cat]');
        if (pinInputs.length) {
          var pinCats = {};
          qsa(form, 'input[data-fw-si-facet="cat"]:checked').forEach(function (el) {
            pinCats[String(parseInt(el.value, 10))] = true;
          });
          var pinParts = [];
          pinInputs.forEach(function (el) {
            var cat = parseInt(el.getAttribute('data-fw-si-pin-cat'), 10);
            if (!el.checked || !pinCats[String(cat)]) {
              return;
            }
            pinParts.push(boxKey(el) + '@' + cat);
          });
          var grp = leafIds(Object.keys(pinCats).map(function (id) {
            return parseInt(id, 10);
          }));
          url.searchParams.set('fw_scoped', '1');
          url.searchParams.set('fw_pin', pinParts.join(','));
          if (grp.length) {
            url.searchParams.set('fw_grp', grp.join(','));
          }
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

    /** A stand-in card has only the stripped price. The shopper should get the real dropdowns and button. */
    function actionsReady(el) {
      if (!el) {
        return false;
      }
      var priceOnly = el.querySelector('.fw-si-serp-product-price') &&
        !el.querySelector('.fw-si-serp-product-btn') &&
        !el.querySelector('[data-fw-si-variable-product]') &&
        !el.querySelector('.fw-si-serp-product-oos');
      return !priceOnly;
    }

    function sliceReady(list, page) {
      var per = perPageValue();
      var start = (page - 1) * per;
      var i;
      for (i = start; i < start + per && i < list.length; i++) {
        if (!actionsReady(list[i])) {
          return false;
        }
      }
      return true;
    }

    /** No color, size, or price left: the address is the same one typing the sentence would open. */
    function onlyCategoryLeft() {
      if (!form || qs(form, 'input[data-fw-si-facet="attr"]:checked, input[data-fw-si-facet="size"]:checked')) {
        return false;
      }
      var price = readSelection(form);
      return price.min == null && price.max == null;
    }

    function plainSearchUrl(text) {
      var searchForm = searchInput && searchInput.form;
      var action = (searchForm && searchForm.getAttribute('action')) || window.location.pathname;
      var url;
      try {
        url = new URL(action, window.location.href);
      } catch (err) {
        return '';
      }
      if (url.protocol !== window.location.protocol) {
        url.protocol = window.location.protocol;
      }
      url.search = '';
      ['view', 'per_page', 'fw_scope', 'fw_sort'].forEach(function (name) {
        var el = searchForm ? qs(searchForm, '[name="' + name + '"]') : null;
        if (!el && name === 'fw_sort') {
          el = document.getElementById('fw-si-serp-sort');
        }
        var val = el ? String(el.value || '').trim() : '';
        if (val !== '' && !(name === 'fw_sort' && val === 'relevance')) {
          url.searchParams.set(name, val);
        }
      });
      text = String(text || '').replace(/\s+/g, ' ').trim();
      if (text !== '') {
        url.searchParams.set('s', text);
      }
      return url.toString();
    }

    /**
     * Card Color/Size dropdowns were baked from the first search ("jackets m" → Size M).
     * After a local filter change, match them to the boxes still checked. Clearing M must
     * put Size back to Select Size; checking only Blue should select Blue when the card has it.
     */
    function syncCardSelectsToFilters() {
      if (!form || !root) {
        return;
      }
      var sel = currentSelection();
      var sizeSlugs = [];
      ['size_apparel', 'size_footwear', 'size_hat'].forEach(function (k) {
        (sel[k] || []).forEach(function (s) {
          var v = String(s || '').toLowerCase();
          if (v && sizeSlugs.indexOf(v) === -1) {
            sizeSlugs.push(v);
          }
        });
      });
      var attrWanted = {};
      keysOf(sel.attrs || {}).forEach(function (tax) {
        attrWanted[String(tax).toLowerCase()] = (sel.attrs[tax] || []).map(function (s) {
          return String(s || '').toLowerCase();
        }).filter(Boolean);
      });
      function optionValue(selectEl, want) {
        if (!want) {
          return '';
        }
        var opts = selectEl.options || [];
        var i;
        for (i = 0; i < opts.length; i++) {
          if (String(opts[i].value || '').toLowerCase() === want) {
            return opts[i].value;
          }
        }
        return '';
      }
      function wantedForKey(key) {
        var raw = String(key || '');
        var low = raw.toLowerCase();
        var tax = low.replace(/^attribute_/, '');
        // Attr taxes first — lab-outdoor Shoe Size is pa_shoe-size (attrs), not size_footwear.
        // Matching /size/ before attrs left chips empty while typed "size 10" still preselected via PHP.
        if (attrWanted[tax] && attrWanted[tax].length) {
          return attrWanted[tax];
        }
        if (attrWanted[low] && attrWanted[low].length) {
          return attrWanted[low];
        }
        // pa_color vs color; pa_shoe-size vs shoe-size
        var hit = null;
        keysOf(attrWanted).forEach(function (t) {
          if (hit) {
            return;
          }
          if (
            t === tax ||
            tax === 'pa_' + t ||
            t === 'pa_' + tax ||
            tax.indexOf(t) !== -1 ||
            t.indexOf(tax) !== -1
          ) {
            hit = attrWanted[t];
          }
        });
        if (hit && hit.length) {
          return hit;
        }
        if (/size/.test(low)) {
          return sizeSlugs.slice();
        }
        return [];
      }
      qsa(root, '[data-fw-si-variable-product] .fw-si-serp-var-select').forEach(function (selectEl) {
        var key = selectEl.getAttribute('data-attr-key') || '';
        var wanted = wantedForKey(key);
        var cur = String(selectEl.value || '').toLowerCase();
        var next = '';
        if (wanted.length === 1) {
          next = optionValue(selectEl, wanted[0]);
        } else if (wanted.length > 1 && cur && wanted.indexOf(cur) !== -1) {
          next = selectEl.value;
        } else {
          next = '';
        }
        if (String(selectEl.value || '') === String(next || '')) {
          return;
        }
        selectEl.value = next;
        if (typeof Event === 'function') {
          selectEl.dispatchEvent(new Event('change', { bubbles: true }));
        } else if (document.createEvent) {
          var ev = document.createEvent('HTMLEvents');
          ev.initEvent('change', true, false);
          selectEl.dispatchEvent(ev);
        }
      });
    }

    // First paint: URL/drawer chips (e.g. pa_shoe-size 13) must match card dropdowns even when
    // PHP baked Select Shoe Size (typed size still preselects via the matrix).
    if (form) {
      syncCardSelectsToFilters();
    }

    /**
     * Show one page of the products in this download that match the boxes. Returns false when a
     * matching product has no card yet, or the page would show a price stand-in, so Apply loads
     * a real page. opts.record pushes history. opts.keepPage keeps the page from a Back or Forward entry.
     */
    function applyDownloaded(text, opts) {
      opts = opts || {};
      if (!canLocal()) {
        return false;
      }
      leaveEmpty();
      var ordered = collectMatches();
      if (!ordered) {
        return false;
      }
      matchCards = ordered;
      localPage = opts.keepPage ? opts.page || localPage : 1;
      if (!sliceReady(matchCards, localPage)) {
        return false;
      }
      if (searchInput) {
        searchInput.value = text;
        searchInput.defaultValue = text;
      }
      if (queryHidden) {
        queryHidden.value = text;
        queryHidden.defaultValue = text;
      }
      typedQuery = text;
      serverQuery = text;
      qsa(form, 'input').forEach(function (el) {
        if (el.type === 'checkbox' || el.type === 'radio') {
          el.defaultChecked = el.checked;
        } else if (el.type === 'number' || el.type === 'range' || el.type === 'text' || el.type === 'hidden') {
          el.defaultValue = el.value;
        }
      });
      appliedAtLoad = {
        cats: catInputs().filter(function (el) {
          return el.checked;
        }),
        filters: appliedFilters()
      };
      renderResultChips();
      close();
      if (applyBtn) {
        applyBtn.disabled = false;
        applyBtn.removeAttribute('aria-busy');
        applyBtn.textContent = (i18n && i18n.apply) || 'Apply filters';
      }
      paintLocalPage(!!opts.record);
      syncCardSelectsToFilters();
      return true;
    }

    function restoreSnap(snap) {
      if (!snap || !form) {
        return;
      }
      var inputs = qsa(form, 'input[data-fw-si-facet]');
      if (snap.checks && snap.checks.length === inputs.length) {
        inputs.forEach(function (el, i) {
          el.checked = !!snap.checks[i];
        });
      }
      var minEl = qs(form, '[data-fw-si-price-min]');
      var maxEl = qs(form, '[data-fw-si-price-max]');
      if (minEl && snap.min != null) {
        minEl.value = snap.min;
      }
      if (maxEl && snap.max != null) {
        maxEl.value = snap.max;
      }
      var sel = document.getElementById('fw-si-serp-per-page');
      if (sel && snap.per) {
        sel.value = String(snap.per);
      }
      syncPerPage();
      qsa(shell, '[data-fw-si-ms]').forEach(refreshMs);
      localPage = snap.page || 1;
      if (snap.empty || (!snap.q && snap.checks && snap.checks.indexOf(1) === -1)) {
        if (searchInput) {
          searchInput.value = '';
          searchInput.defaultValue = '';
        }
        if (queryHidden) {
          queryHidden.value = '';
          queryHidden.defaultValue = '';
        }
        typedQuery = '';
        serverQuery = '';
        if (!emptyActive) {
          enterEmpty(false);
        }
        return;
      }
      applyDownloaded(snap.q || '', { record: false, keepPage: true, page: snap.page || 1 });
    }

    if (form) {
      form.addEventListener('submit', function (e) {
        hidePending();
        // Price phrase already moved onto the slider — do not keep it in `s` on Apply.
        if (queryNoPrice !== null) {
          typedQuery = queryNoPrice;
        }
        // Unchecking a category drops the filters that belonged to it before the box is rewritten.
        releaseFiltersForUncheckedCats();
        // The search box changes only when filters are applied: drop words whose boxes are unchecked.
        var text = queryFromBoxes();
        var anyChecked = !!qs(form, 'input[data-fw-si-facet]:checked');
        var priceOn = false;
        var priceSel = readSelection(form);
        if (priceSel.min != null || priceSel.max != null) {
          priceOn = true;
        }
        // Nothing checked and no words left: the empty state, with no request.
        if (!anyChecked && !priceOn && text === '') {
          e.preventDefault();
          if (!emptyActive) {
            enterEmpty(true);
          }
          openState = drawerState();
          close();
          return;
        }
        e.preventDefault();
        // The named categories are already on the page. A color, size, or price change filters
        // those cards when the page already has their dropdowns. Dropping the color, so the
        // sentence is just "shoes", loads that search. A price stand-in never stays on screen.
        var boxNow = searchInput ? String(searchInput.value || '').replace(/\s+/g, ' ').trim().toLowerCase() : '';
        var boxWas = serverQuery !== null ? String(serverQuery).replace(/\s+/g, ' ').trim().toLowerCase() : boxNow;
        if (boxNow === boxWas) {
          var orderedTry = canLocal() ? collectMatches() : null;
          if (orderedTry && sliceReady(orderedTry, 1)) {
            if (queryHidden) {
              queryHidden.value = text;
            }
            if (applyDownloaded(text, { record: true })) {
              return;
            }
          }
        }
        setQuery(text);
        var dest = boxNow === boxWas && onlyCategoryLeft() ? plainSearchUrl(text) : buildApplyUrl();
        if (!dest) {
          return;
        }
        // Show the page is loading and ignore repeat clicks. (Chips on the results page apply with the drawer closed.)
        if (applyBtn) {
          if (applyBtn.disabled) {
            return;
          }
          applyBtn.disabled = true;
          applyBtn.setAttribute('aria-busy', 'true');
          applyBtn.textContent = (i18n && i18n.loading) || 'Loading…';
        }
        window.location.assign(dest);
      });
    }

    // Next and Previous turn the downloaded list. A per-page change reslices it.
    root.addEventListener('click', function (e) {
      var link = e.target && e.target.closest ? e.target.closest('a.fw-si-serp-pagination__link') : null;
      if (!link || !canLocal()) {
        return;
      }
      var ordered = matchCards.length ? matchCards : collectMatches();
      if (!ordered) {
        return;
      }
      matchCards = ordered;
      var pages = Math.max(1, Math.ceil(matchCards.length / perPageValue()));
      var prev = link.classList.contains('fw-si-serp-pagination__link--prev');
      var nextPage = localPage + (prev ? -1 : 1);
      if (nextPage < 1 || nextPage > pages) {
        e.preventDefault();
        return;
      }
      // The next slice is a price stand-in. Follow the link so the server paints dropdowns and a button.
      if (!sliceReady(matchCards, nextPage)) {
        var href = link.getAttribute('href') || '';
        if (!href || href === '#') {
          e.preventDefault();
          localPage = nextPage;
          syncPerPage();
          var pageDest = buildApplyUrl();
          if (pageDest) {
            window.location.assign(pageDest);
          }
        }
        return;
      }
      e.preventDefault();
      localPage = nextPage;
      paintLocalPage(true);
    });
    // The select calls form.submit(), which does not fire a submit listener, so the change is handled here.
    qsa(root, '.fw-si-serp-per-page-form select[name="per_page"]').forEach(function (sel) {
      sel.onchange = function () {
        var ordered = canLocal() ? collectMatches() : null;
        syncPerPage();
        if (!ordered || !sliceReady(ordered, 1)) {
          if (sel.form) {
            sel.form.submit();
          }
          return;
        }
        matchCards = ordered;
        localPage = 1;
        paintLocalPage(true);
      };
    });
    if (!serverFirst.length) {
      var firstResults = qs(root, '.fw-si-serp-results');
      if (firstResults) {
        qsa(firstResults, '[data-fw-result-id]').forEach(function (el) {
          if (!el.hidden && el.style.display !== 'none') {
            serverFirst.push(el.getAttribute('data-fw-result-id'));
          }
        });
      }
      originKey = selectionKey();
    }
    if (window.history && window.history.replaceState) {
      window.history.replaceState(takeSnap(), '', window.location.href);
    }
    window.addEventListener('popstate', function (ev) {
      if (!document.body.contains(shell) || !canLocal()) {
        return;
      }
      if (!ev.state || !ev.state.fwSi) {
        return;
      }
      restoreSnap(ev.state);
    });
  }

  function boot(ev) {
    var swapped = !!(ev && ev.type === 'fw-si-serp-updated');
    var mains = qsa(document, '.fw-si-serp-main');
    if (!mains.length) {
      initFacets(document, swapped);
      return;
    }
    mains.forEach(function (main) {
      initFacets(main, swapped);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
  document.addEventListener('fw-si-serp-updated', boot);
})();
