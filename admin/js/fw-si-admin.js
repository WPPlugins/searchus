/* global wp */
var fwSiLockStateBeforeReindex = null;
var fwSiReindexFaviconState = {
  spinning: false,
  originals: [],
  timer: null,
  frame: 0
};

// =========================================================
// ES5 / WP Compatibility Helpers
// =========================================================

// matches() polyfill (IE / older WP admin)
if (!Element.prototype.matches) {
  Element.prototype.matches =
    Element.prototype.msMatchesSelector ||
    Element.prototype.webkitMatchesSelector;
}

// closest() replacement (ES5-safe)
function fwSiClosest(el, selector) {
  while (el && el.nodeType === 1) {
    if (el.matches(selector)) return el;
    el = el.parentElement;
  }
  return null;
}

function fwSiBuildReindexFaviconDataUri(tailDeg, headDeg) {
  var tail = typeof tailDeg === 'number' ? tailDeg : 0;
  var head = typeof headDeg === 'number' ? headDeg : 110;
  var radius = 22;
  var center = 32;
  var toPoint = function (deg) {
    var rad = (deg * Math.PI) / 180;
    return {
      x: center + radius * Math.cos(rad),
      y: center + radius * Math.sin(rad)
    };
  };
  var arcLen = ((head - tail) % 360 + 360) % 360;
  if (arcLen < 18) {
    arcLen = 18;
    head = tail + arcLen;
  }
  if (arcLen > 330) {
    arcLen = 330;
    head = tail + arcLen;
  }
  var pTail = toPoint(tail);
  var pHead = toPoint(head);
  var largeArc = arcLen > 180 ? 1 : 0;
  var d =
    'M ' + String(pTail.x.toFixed(2)) + ' ' + String(pTail.y.toFixed(2)) +
    ' A ' + String(radius) + ' ' + String(radius) + ' 0 ' + String(largeArc) + ' 1 ' +
    String(pHead.x.toFixed(2)) + ' ' + String(pHead.y.toFixed(2));
  var svg =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">' +
    '<defs>' +
    '<linearGradient id="fwsiSpinGrad" x1="0%" y1="0%" x2="100%" y2="100%">' +
    '<stop offset="0%" stop-color="#2271b1"/>' +
    '<stop offset="100%" stop-color="#135e96"/>' +
    '</linearGradient>' +
    '</defs>' +
    '<path d="' + d + '" fill="none" stroke="url(#fwsiSpinGrad)" stroke-width="7" stroke-linecap="round"/>' +
    '</svg>';
  return 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg);
}

function fwSiGetFaviconLinks() {
  return document.querySelectorAll('link[rel~="icon"], link[rel="shortcut icon"]');
}

function fwSiCaptureOriginalFavicons() {
  if (fwSiReindexFaviconState.originals.length > 0) {
    return;
  }

  var links = fwSiGetFaviconLinks();
  var createdNode = null;
  var i;

  if (!links || links.length === 0) {
    var created = document.createElement('link');
    created.setAttribute('rel', 'icon');
    (document.head || document.documentElement).appendChild(created);
    createdNode = created;
    links = [created];
  }

  for (i = 0; i < links.length; i++) {
    fwSiReindexFaviconState.originals.push({
      node: links[i],
      created: links[i] === createdNode,
      rel: links[i].getAttribute('rel'),
      href: links[i].getAttribute('href'),
      type: links[i].getAttribute('type'),
      sizes: links[i].getAttribute('sizes')
    });
  }
}

function fwSiRestoreOriginalFavicons() {
  var originals = fwSiReindexFaviconState.originals;
  var i;

  if (!originals || originals.length === 0) {
    fwSiReindexFaviconState.spinning = false;
    return;
  }

  for (i = 0; i < originals.length; i++) {
    var item = originals[i];
    var node = item && item.node ? item.node : null;
    if (!node) continue;

    if (item.created && node.parentNode) {
      node.parentNode.removeChild(node);
      continue;
    }

    if (item.rel) node.setAttribute('rel', item.rel);
    else node.removeAttribute('rel');

    if (item.href) node.setAttribute('href', item.href);
    else node.removeAttribute('href');

    if (item.type) node.setAttribute('type', item.type);
    else node.removeAttribute('type');

    if (item.sizes) node.setAttribute('sizes', item.sizes);
    else node.removeAttribute('sizes');
  }

  fwSiReindexFaviconState.originals = [];
  if (fwSiReindexFaviconState.timer) {
    clearInterval(fwSiReindexFaviconState.timer);
    fwSiReindexFaviconState.timer = null;
  }
  fwSiReindexFaviconState.frame = 0;
  fwSiReindexFaviconState.spinning = false;
}

function fwSiApplyReindexFaviconFrame() {
  var frame = fwSiReindexFaviconState.frame;
  var cycle = 84;
  var spinFrames = 40;
  var catchFrames = 24;
  var glideFrames = 20;
  var minSweep = 87;
  var maxSweep = 330;
  var phase = ((frame % cycle) + cycle) % cycle;
  var tail;
  var head;

  // Closed-right anchor pose (3 o'clock region). Loop boundary must end/start here.
  var anchorTail = 0;
  var anchorHead = anchorTail + minSweep;

  // Phase 1: spin away from anchor while head pulls ahead.
  if (phase < spinFrames) {
    var p = phase / spinFrames;
    tail = anchorTail + (p * 180);
    head = anchorHead + (p * 360);
    if ((head - tail) > maxSweep) {
      tail = head - maxSweep;
    }
  // Phase 2: head holds, tail catches up (gap closes).
  } else if (phase < spinFrames + catchFrames) {
    var c = (phase - spinFrames) / catchFrames;
    var holdHead = anchorHead + 360;
    var catchStartTail = (anchorTail + 180);
    if ((holdHead - catchStartTail) > maxSweep) {
      catchStartTail = holdHead - maxSweep;
    }
    head = holdHead;
    tail = catchStartTail + ((holdHead - minSweep - catchStartTail) * c);
  // Phase 3: keep closed arc and rotate back to anchor orientation (+360, same visual pose).
  } else {
    var g = (phase - spinFrames - catchFrames) / glideFrames;
    var closedTail = anchorTail + 360;
    var closedHead = anchorHead + 360;
    tail = closedTail + (g * 360);
    head = closedHead + (g * 360);
  }

  var href = fwSiBuildReindexFaviconDataUri(tail, head);
  var i;
  for (i = 0; i < fwSiReindexFaviconState.originals.length; i++) {
    var item = fwSiReindexFaviconState.originals[i];
    if (!item || !item.node) continue;
    item.node.setAttribute('rel', item.rel || 'icon');
    item.node.setAttribute('href', href);
    item.node.setAttribute('type', 'image/svg+xml');
  }
}

function fwSiSetReindexFaviconSpinning(shouldSpin) {
  var i;
  var href;

  if (shouldSpin) {
    if (fwSiReindexFaviconState.spinning) return;

    fwSiCaptureOriginalFavicons();
    fwSiReindexFaviconState.frame = 0;
    fwSiApplyReindexFaviconFrame();
    fwSiReindexFaviconState.timer = setInterval(function () {
      fwSiReindexFaviconState.frame = fwSiReindexFaviconState.frame + 1;
      fwSiApplyReindexFaviconFrame();
    }, 60);

    fwSiReindexFaviconState.spinning = true;
    return;
  }

  fwSiRestoreOriginalFavicons();
}

// =========================================================
// UI State Preservation (B14a)
// =========================================================

/**
 * Save current UI state to sessionStorage before form submission
 * Preserves: open drawers, active tabs (all levels), scroll position
 */
function fwSiSaveUIState() {
  try {
    var state = {
      openDrawers: [],
      activeTabs: {},
      scrollY: window.pageYOffset || document.documentElement.scrollTop || 0
    };

    var rqi = document.getElementById('fw-si-rc-preview-query');
    if (rqi) {
      state.reorderPreviewQuery = rqi.value;
      state.reorderPreviewReload =
        String(rqi.value || '').replace(/^\s+|\s+$/g, '') !== '';
    }
    if (typeof window.fwSiReorderCaptureForSave === 'function') {
      var snap = window.fwSiReorderCaptureForSave();
      if (snap) {
        state.reorderPreviewSnapshot = snap;
      }
    }

    // Capture open drawers
    var drawers = document.querySelectorAll('.fw-drawer.is-open');
    for (var i = 0; i < drawers.length; i++) {
      var id = drawers[i].id;
      if (id) state.openDrawers.push(id);
    }

    // Capture active main tabs
    var mainTab = document.querySelector('#fw-si-tabs a.nav-tab-active');
    if (mainTab && mainTab.dataset.tab) {
      state.activeTabs.main = mainTab.dataset.tab;
    }

    // Capture active subtabs (all groups)
    var subtabGroups = document.querySelectorAll('.fw-si-subtabs');
    for (var g = 0; g < subtabGroups.length; g++) {
      var group = subtabGroups[g];
      var activeSubtab = group.querySelector('a.nav-tab-active');
      if (activeSubtab && activeSubtab.dataset.subtab) {
        // Use a unique key based on parent context
        var groupId = group.id || 'group-' + g;
        state.activeTabs[groupId] = activeSubtab.dataset.subtab;
      }
    }

    sessionStorage.setItem('fwSiUIState', JSON.stringify(state));
  } catch (err) {
    console.error('[UI State] Failed to save:', err);
  }
}

/**
 * Restore UI state from sessionStorage on page load
 * Restores: open drawers, active tabs (all levels), scroll position
 */
function fwSiRestoreUIState() {
  try {
    var saved = sessionStorage.getItem('fwSiUIState');
    if (!saved) return;

    var state = JSON.parse(saved);

    // Restore open drawers
    if (state.openDrawers && state.openDrawers.length > 0) {
      for (var i = 0; i < state.openDrawers.length; i++) {
        var drawer = document.getElementById(state.openDrawers[i]);
        if (drawer) {
          drawer.classList.add('is-open');
          var toggle = drawer.querySelector('.fw-drawer-edge');
          if (toggle) {
            toggle.setAttribute('aria-expanded', 'true');
            var label = toggle.querySelector('.fw-drawer-label');
            if (label) label.textContent = fwSiData.i18nCollapse;
          }
        }
      }
    }

    // Restore active main tab
    if (state.activeTabs && state.activeTabs.main) {
      var mainTabLink = document.querySelector(
        '#fw-si-tabs a[data-tab="' + state.activeTabs.main + '"]'
      );
      if (mainTabLink) {
        // Remove all active classes first
        var allMainTabs = document.querySelectorAll('#fw-si-tabs a');
        for (var t = 0; t < allMainTabs.length; t++) {
          allMainTabs[t].classList.remove('nav-tab-active');
        }
        var allPanels = document.querySelectorAll('.fw-si-tab-panel');
        for (var p = 0; p < allPanels.length; p++) {
          allPanels[p].style.display = 'none';
        }
        
        // Activate saved tab
        mainTabLink.classList.add('nav-tab-active');
        var panel = document.querySelector(
          '.fw-si-tab-panel[data-tab="' + state.activeTabs.main + '"]'
        );
        if (panel) panel.style.display = 'block';
      }
    }

    // Restore active subtabs (all groups)
    if (state.activeTabs) {
      for (var groupId in state.activeTabs) {
        if (groupId === 'main') continue;
        
        var subtabValue = state.activeTabs[groupId];
        var group = document.getElementById(groupId);
        if (!group) {
          // Try finding by index if no ID
          var idx = parseInt(groupId.replace('group-', ''));
          if (!isNaN(idx)) {
            var groups = document.querySelectorAll('.fw-si-subtabs');
            group = groups[idx];
          }
        }
        
        if (group) {
          var subtabLink = group.querySelector('a[data-subtab="' + subtabValue + '"]');
          if (subtabLink) {
            // Remove active from siblings
            var siblingTabs = group.querySelectorAll('a');
            for (var s = 0; s < siblingTabs.length; s++) {
              siblingTabs[s].classList.remove('nav-tab-active');
            }
            
            // Hide all sibling panels
            var parent = group.parentElement;
            var siblingPanels = parent.querySelectorAll('.fw-si-subtab-panel');
            for (var sp = 0; sp < siblingPanels.length; sp++) {
              if (siblingPanels[sp].parentElement === parent) {
                siblingPanels[sp].style.display = 'none';
              }
            }
            
            // Activate saved subtab
            subtabLink.classList.add('nav-tab-active');
            var subtabPanel = parent.querySelector(
              '.fw-si-subtab-panel[data-subtab="' + subtabValue + '"]'
            );
            if (subtabPanel && subtabPanel.parentElement === parent) {
              subtabPanel.style.display = 'block';
            }
          }
        }
      }
    }

    // Restore scroll position. Drawers opening changes layout; apply scroll several times
    // so we reach the saved position once layout has settled (fixes "only part way down").
    if (state.scrollY && state.scrollY > 0) {
      function applyScroll() {
        window.scrollTo(0, state.scrollY);
      }
      setTimeout(applyScroll, 50);
      setTimeout(applyScroll, 200);
      setTimeout(applyScroll, 450);
    }

    if (state.hasOwnProperty('reorderPreviewQuery')) {
      var rel = document.getElementById('fw-si-rc-preview-query');
      if (rel) {
        rel.value = state.reorderPreviewQuery;
      }
    }
    var hasReorderSnap =
      state.reorderPreviewSnapshot &&
      typeof state.reorderPreviewSnapshot === 'object' &&
      state.reorderPreviewSnapshot.items &&
      state.reorderPreviewSnapshot.items.length > 0;
    if (hasReorderSnap) {
      window.__fwSiReorderHydrate = state.reorderPreviewSnapshot;
    } else if (state.reorderPreviewReload) {
      window.__fwSiReorderAutoReload = true;
    }

    // Clear saved state after successful restore
    sessionStorage.removeItem('fwSiUIState');
  } catch (err) {
    console.error('[UI State] Failed to restore:', err);
  }
}

/**
 * Main SERP Analytics enable checkbox must match PHP (fwSiData.analyticsMainChecked).
 * Browsers can restore a stale checked state from bfcache or form autofill over correct HTML.
 */
function fwSiSyncMainAnalyticsCheckboxFromServer() {
  try {
    if (typeof fwSiData === 'undefined' || !fwSiData) {
      return;
    }
    if (typeof fwSiData.analyticsMainChecked === 'undefined') {
      return;
    }
    var want = !!fwSiData.analyticsMainChecked;
    var cbs = document.querySelectorAll('input.fw-si-analytics-main-enable[type="checkbox"]');
    var i;
    for (i = 0; i < cbs.length; i++) {
      cbs[i].checked = want;
    }
  } catch (e) {}
}

// SERP Reset Colors uses admin-post.php + redirect; save drawer/tabs so restore runs after return.
document.addEventListener(
  'click',
  function (e) {
    var t = e.target;
    if (!t || typeof t.closest !== 'function') {
      return;
    }
    var a = t.closest('#fw-si-reset-serp-theme-colors');
    if (!a || a.tagName !== 'A') {
      return;
    }
    if (a.getAttribute('aria-disabled') === 'true') {
      e.preventDefault();
      return;
    }
    var href = a.getAttribute('href') || '';
    if (href === '#' || href === '') {
      e.preventDefault();
      return;
    }
    if (href.indexOf('admin-post.php') === -1) {
      return;
    }
    if (typeof fwSiSaveUIState === 'function') {
      fwSiSaveUIState();
    }
  },
  true
);

// =========================================================
// Async Reindex Job Polling (A.0-4.1 Phase 2)
// =========================================================
var _fwSiReindexPollTimer = null;

function fwSiPollReindexJob(jobId, btn) {
  var pollData = new FormData();
  pollData.append('action', 'fw_si_poll_reindex_job');
  pollData.append('nonce', fwSiData.adminNonce);
  pollData.append('job_id', jobId);

  fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: pollData
  })
    .then(function (r) { return r.json(); })
    .then(function (res) {
      if (!res) {
        _fwSiReindexPollTimer = setTimeout(function () { fwSiPollReindexJob(jobId, btn); }, 2000);
        return;
      }
      var status = (res.data && res.data.status) ? res.data.status : '';

      if (status === 'completed') {
        fwSiFinishReindexSuccess(res.data || {});
        return;
      }

      if (status === 'failed' || (res.success === false)) {
        fwSiHideReindexBanner();
        fwSiHideReindexOverlay();
        fwSiSetReindexFaviconSpinning(false);
        fwSiRestoreReindexButton(btn);
        btn.disabled = false;
        btn.classList.remove('disabled');
        fwSiReleaseReindexTempLock();
        var errMsg = (res.data && res.data.message) ? res.data.message : (fwSiData.i18nReindexFailedServer || 'Reindex failed on server.');
        alert(errMsg);
        return;
      }

      if (status === 'no_job') {
        setTimeout(function () { window.location.reload(); }, 800);
        return;
      }

      _fwSiReindexPollTimer = setTimeout(function () { fwSiPollReindexJob(jobId, btn); }, 2000);
    })
    .catch(function () {
      _fwSiReindexPollTimer = setTimeout(function () { fwSiPollReindexJob(jobId, btn); }, 2000);
    });
}

// On page load: if an async reindex job is pending, resume overlay + polling.
(function () {
  if (typeof fwSiData !== 'undefined' && fwSiData.reindexJobId) {
    var initPoll = function () {
      var btn = document.querySelector('.fw-si-reindex');
      fwSiShowReindexBanner();
      fwSiShowReindexOverlay();
      fwSiSetReindexFaviconSpinning(true);
      if (btn) {
        fwSiSetReindexButtonRunning(btn);
        btn.disabled = true;
      }
      fwSiPollReindexJob(fwSiData.reindexJobId, btn);
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', initPoll);
    } else {
      initPoll();
    }
  }
})();

// =========================================================
// Reindex Banner Helpers (Phase 1.1)
// =========================================================
function fwSiShowReindexBanner() {
  if (document.querySelector('.fw-si-reindex-banner')) return;

  var wrap = document.querySelector('.fw-si-admin');
  if (!wrap) return;

  var banner = document.createElement('div');
  banner.className = 'notice notice-info fw-si-reindex-banner';
  banner.innerHTML =
  '<p>' +
    '<strong>' + fwSiData.i18nReindexInProgress + '</strong><br>' +
    fwSiData.i18nReindexRebuildingMsg +
  '</p>';

  wrap.insertBefore(banner, wrap.firstChild);
}

function fwSiHideReindexBanner() {
  var banner = document.querySelector('.fw-si-reindex-banner');
  if (banner && banner.parentNode) {
      banner.parentNode.removeChild(banner);
    }
}

// =========================================================
// Reindex Modal Overlay (Blocking UI)
// =========================================================
function fwSiShowReindexOverlay() {
  var adminWrap = document.querySelector('.fw-si-admin');
  if (!adminWrap) return;

  var overlay = document.getElementById('fw-si-reindex-overlay');
  if (!overlay) return;

  adminWrap.classList.add('is-reindexing');
  overlay.hidden = false;
}

function fwSiHideReindexOverlay() {
  var adminWrap = document.querySelector('.fw-si-admin');
  var overlay = document.getElementById('fw-si-reindex-overlay');
  if (!adminWrap || !overlay) return;

  adminWrap.classList.remove('is-reindexing');
  overlay.hidden = true;
}

// Plan limit / API push failure (HTML link; alert() cannot open tabs).
function fwSiHidePlanLimitDialog() {
  var dlg = document.getElementById('fw-si-plan-limit-dialog');
  if (dlg && dlg.parentNode) {
    dlg.parentNode.removeChild(dlg);
  }
}

function fwSiShowPlanLimitDialog(messageHtml, plainFallback, onClose) {
  fwSiHidePlanLimitDialog();
  var adminWrap = document.querySelector('.fw-si-admin');
  if (!adminWrap) {
    alert(plainFallback || '');
    if (typeof onClose === 'function') {
      onClose();
    }
    return;
  }

  var overlay = document.createElement('div');
  overlay.id = 'fw-si-plan-limit-dialog';
  overlay.className = 'fw-si-reindex-overlay fw-si-plan-limit-dialog';
  overlay.setAttribute('role', 'dialog');
  overlay.setAttribute('aria-modal', 'true');

  var modal = document.createElement('div');
  modal.className = 'fw-si-reindex-modal fw-si-plan-limit-modal';

  var text = document.createElement('div');
  text.className = 'fw-si-reindex-text fw-si-plan-limit-text';
  text.innerHTML = messageHtml;

  var okBtn = document.createElement('button');
  okBtn.type = 'button';
  okBtn.className = 'button button-primary fw-si-plan-limit-ok';
  okBtn.textContent = (fwSiData && fwSiData.i18nOk) ? fwSiData.i18nOk : 'OK';
  okBtn.addEventListener('click', function () {
    fwSiHidePlanLimitDialog();
    if (typeof onClose === 'function') {
      onClose();
    }
  });

  modal.appendChild(text);
  modal.appendChild(okBtn);
  overlay.appendChild(modal);
  adminWrap.appendChild(overlay);
  okBtn.focus();
}

function fwSiReleaseReindexTempLock() {
  if (typeof fwSiSetTempLock !== 'function') {
    return;
  }
  var restore = (typeof fwSiLockStateBeforeReindex === 'boolean')
    ? fwSiLockStateBeforeReindex
    : false;
  fwSiSetTempLock(restore);
  var reindexBtn = document.querySelector('.fw-si-reindex');
  if (reindexBtn && typeof fwSiRestoreReindexButton === 'function') {
    fwSiRestoreReindexButton(reindexBtn);
  }
}

function fwSiFinishReindexSuccess(resData) {
  var finish = function () {
    if (typeof fwSiRunPrecacheRequest === 'function') {
      fwSiRunPrecacheRequest({ reload: false, showMessage: false })
        .catch(function () { return null; })
        .then(function () { window.location.reload(); });
    } else {
      window.location.reload();
    }
  };

  fwSiReleaseReindexTempLock();

  var capped = !!(resData && (resData.capped || (resData.index_capped_count > 0)));
  var html = (resData && resData.message_html) ? resData.message_html : '';
  if (capped && html) {
    fwSiHideReindexBanner();
    fwSiHideReindexOverlay();
    fwSiSetReindexFaviconSpinning(false);
    fwSiShowPlanLimitDialog(html, (resData && resData.message) || '', finish);
    return;
  }
  if (capped && resData && resData.message) {
    fwSiHideReindexBanner();
    fwSiHideReindexOverlay();
    fwSiSetReindexFaviconSpinning(false);
    alert(resData.message);
    finish();
    return;
  }
  finish();
}

// =========================================================
// Save settings overlay (options.php POST — same shell as reindex)
// =========================================================
function fwSiShowSavePendingOverlay() {
  var adminWrap = document.querySelector('.fw-si-admin');
  if (!adminWrap) return;
  var overlay = document.getElementById('fw-si-save-overlay');
  if (!overlay) return;
  adminWrap.classList.add('is-saving-settings');
  overlay.hidden = false;
  overlay.setAttribute('aria-hidden', 'false');
  if (fwSiShowSavePendingOverlay._failTimer) {
    clearTimeout(fwSiShowSavePendingOverlay._failTimer);
  }
  fwSiShowSavePendingOverlay._failTimer = setTimeout(function () {
    fwSiHideSavePendingOverlay();
    if (typeof fwSiData !== 'undefined' && fwSiData.i18nSaveTimeout) {
      window.alert(fwSiData.i18nSaveTimeout);
    }
  }, 120000);
}

function fwSiHideSavePendingOverlay() {
  var adminWrap = document.querySelector('.fw-si-admin');
  if (adminWrap) {
    adminWrap.classList.remove('is-saving-settings');
  }
  var overlay = document.getElementById('fw-si-save-overlay');
  if (overlay) {
    overlay.hidden = true;
    overlay.setAttribute('aria-hidden', 'true');
  }
  if (fwSiShowSavePendingOverlay._failTimer) {
    clearTimeout(fwSiShowSavePendingOverlay._failTimer);
    fwSiShowSavePendingOverlay._failTimer = null;
  }
}

// =========================================================
// Option C — Canonical Index Engine State (READ-ONLY)
// =========================================================
function fwSiFetchIndexEngineState() {
  var data = new FormData();
  data.append('action', 'fw_si_get_index_engine_state');
  data.append('nonce', fwSiData.adminNonce);

  return fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) {
  return r.json();
})
    .then(function (res) {
  if (!res || !res.success || !res.data) return null;
  return res.data;
})
    .catch(function () {
  return null;
});
}

//
function fwSiApplyIndexEngineState(state) {
  if (!state || !state.crawl) return;

  var drawer = document.querySelector(
    '.fw-control[data-drawer="index-engine"]'
  );
  if (!drawer) return;

  var isEnabled = !!state.crawl.enabled;
  var isReindexing = (state.reindex && state.reindex.running === true) ? true : false;
  fwSiSetReindexFaviconSpinning(isReindexing);
    // Sync crawl toggle button from canonical state
  var toggleBtn = drawer.querySelector(
    'button[data-action="toggle-crawl-ajax"]'
  );

  if (toggleBtn) {
    // Primary button state
    toggleBtn.classList.toggle('button-primary', isEnabled);

    // Label text
    var label = toggleBtn.querySelector('.fw-drawer-label-text');
    if (label) {
      label.textContent = isEnabled
        ? fwSiData.i18nDisableCrawling
        : fwSiData.i18nEnableCrawling;
    }
  }
    
    // Sync status text
    var statusEl = drawer.querySelector(
      '[data-fw-si-status]'
    );

    if (statusEl) {
      if (isReindexing) {
        statusEl.textContent = fwSiData.i18nStatusActiveReindexing;
      } else {
        statusEl.textContent = isEnabled ? fwSiData.i18nStatusActive : fwSiData.i18nStatusPaused;
      }
    }
    
  var queueSize = state.crawl.queue_size || 0;

  // Paused warning sync
  var pausedNotice = drawer.querySelector(
    '.notice.notice-warning.inline'
  );

  // Option C: paused warnings are driven by canonical state only
    fwSiSyncPausedNotice(state);
    fwSiApplyLockStateDeferred();
}

// =========================================================
// Index Engine — Paused Notice Cleanup (UI only)
// =========================================================
function fwSiRemovePausedNoticeIfActive(isEnabled) {
  if (!isEnabled) return;

  var drawer = document.querySelector(
    '.fw-control[data-drawer="index-engine"]'
  );
  if (!drawer) return;

  var notice = drawer.querySelector(
    '.notice.notice-warning.inline'
  );

  if (notice && notice.parentNode) {
      notice.parentNode.removeChild(notice);
    }
}

// =========================================================
// Index Engine — Paused Notice Sync (Option C UI-only)
// =========================================================
function fwSiSyncPausedNotice(state) {
  if (!state || !state.crawl) return;

  var drawer = document.querySelector(
    '.fw-control[data-drawer="index-engine"]'
  );
  if (!drawer) return;

  var isPaused   = !state.crawl.enabled;
  var queueSize  = Number(state.crawl.queue_size || 0);

  var existing = drawer.querySelector(
    '.notice.notice-warning.inline'
  );

  // Show notice ONLY when paused AND queue has items
  if (isPaused && queueSize > 0) {
    if (existing) return;

    var notice = document.createElement('div');
    notice.className = 'notice notice-warning inline';
    notice.innerHTML =
  '<p>' +
    '<strong>' + fwSiData.i18nIndexingPaused + '</strong><br>' +
    fwSiData.i18nIndexingPausedMsg +
  '</p>';

    var body = drawer.querySelector('.fw-drawer-body');
    if (body) {
      body.prepend(notice);
    }

    return;
  }

  // Otherwise remove
  if (existing && existing.parentNode) {
  existing.parentNode.removeChild(existing);
}
}

//
function fwSiFormatWpDateTime(unixSeconds) {
  if (!unixSeconds) return '-';

  // wp.date.format expects MILLISECONDS
  var timestampMs = Number(unixSeconds) * 1000;

  if (
    typeof wp !== 'undefined' &&
    wp.date &&
    typeof wp.date.format === 'function' &&
    typeof fwSiData !== 'undefined' &&
    fwSiData.dateFormat &&
    fwSiData.timeFormat
  ) {
    try {
      return wp.date.format(
        fwSiData.dateFormat + ' ' + fwSiData.timeFormat,
        timestampMs
      );
    } catch (e) {}
  }

  // Absolute fallback
  return new Date(timestampMs).toLocaleString();
}

// =========================================================
// Index Activity Telemetry (READ-ONLY)
// =========================================================
function fwSiFetchIndexActivityState() {
  var data = new FormData();
  data.append('action', 'fw_si_get_index_activity_state');
  data.append('nonce', fwSiData.adminNonce);

  return fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) {
  return r.json();
})
    .then(function (res) {
  if (!res || !res.success || !res.data) return null;
  return res.data;
})
    .catch(function () {
  return null;
});
}

function fwSiApplyIndexActivityState(state) {
  if (!state) return;

  var lastRunEl = document.querySelector('[data-fw-si-last-run]');
  var queueEl   = document.querySelector('[data-fw-si-queue-size]');

  if (queueEl && typeof state.queue_size === 'number') {
    queueEl.textContent = state.queue_size;
  }

  if (lastRunEl && state.last_run) {
      lastRunEl.textContent = fwSiFormatWpDateTime(state.last_run);
    }
    
}

// Nothing left to send, but pages still wait for the service to confirm them.
function fwSiWaitingConfirmText(awaitingOnly, queueSize) {
  var waiting = Number(awaitingOnly || 0);
  if (waiting > 0 && waiting >= Number(queueSize || 0) && fwSiData.i18nStatusWaitingConfirm) {
    return fwSiData.i18nStatusWaitingConfirm.replace('%d', String(waiting));
  }
  return '';
}

//
function fwSiResolveUnifiedStatus(engineState, activityState) {
  if (!engineState || !engineState.crawl) {
    return fwSiData.i18nStatusUnknown;
  }

  var enabled   = !!engineState.crawl.enabled;
  var queueSize = Number(engineState.crawl.queue_size || 0);
  var running = !!(activityState && activityState.running);

  if (!enabled) {
    return fwSiData.i18nStatusAutoCrawlDisabled;
  }

  var waitingText = fwSiWaitingConfirmText(engineState.crawl.awaiting_only, queueSize);
  if (waitingText) {
    return waitingText;
  }

  if (enabled && queueSize > 0) {
    return fwSiData.i18nStatusActiveProcessing;
  }

  if (enabled && queueSize === 0) {
    return fwSiData.i18nStatusIdleNoQueued;
  }

  return enabled ? fwSiData.i18nStatusActive : fwSiData.i18nStatusPaused;
}

// =========================================================
// Index Engine - Unified Render Path (Option C)
// =========================================================
function fwSiRenderIndexEngine(engineState, activityState) {
  if (!engineState || !engineState.crawl) return;

  fwSiApplyIndexEngineState(engineState);

  if (activityState) {
    fwSiApplyIndexActivityState(activityState);
  }

  // ---- Single-source Status Line ----
  var drawer = document.querySelector(
    '.fw-control[data-drawer="index-engine"]'
  );
  if (!drawer) return;

  var statusStrong = drawer.querySelector('.fw-si-index-status');
  if (!statusStrong) return;

  var enabled   = !!engineState.crawl.enabled;
  var queueSize = Number(activityState && activityState.queue_size || 0);
  var running   = !!(activityState && activityState.running);

  var statusText = '';
  var waitingText = fwSiWaitingConfirmText(activityState && activityState.awaiting_only, queueSize);

  if (!enabled) {
    statusText = fwSiData.i18nStatusAutoCrawlDisabled;
  } else if (waitingText) {
    statusText = waitingText;
  } else if (enabled && running && queueSize > 0) {
    statusText = fwSiData.i18nStatusActiveProcessing;
  } else if (enabled && queueSize === 0) {
    statusText = fwSiData.i18nStatusIdleNoQueued;
  } else {
    statusText = fwSiData.i18nStatusActiveProcessing;
  }

  statusStrong.textContent = statusText;

  // Update Queued items count so it refreshes when polling (e.g. after editing a page)
  var queueCountEl = drawer.querySelector('.fw-si-queue-count');
  if (queueCountEl) {
    queueCountEl.textContent = queueSize;
  }
}

// =========================================================
// Edit Session Activity Refresh
// =========================================================

function fwSiRefreshEditSession() {

  var data = new FormData();
  data.append('action', 'fw_si_refresh_edit_session');
  data.append('nonce', fwSiData.lockNonce);

  fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) {
  return r.json();
})
    .then(function (res) {
    if (!res || !res.success || !res.data || !res.data.expires_at) return;

      // Reset timer countdown with new expiry
      fwSiStartEditTimer(res.data.expires_at);
    })
    .catch(function () {});
}

// =========================================================
// Update Reindex Blocked Message Display
// =========================================================

function fwSiUpdateReindexBlockedMsg() {
  var msgDiv = document.getElementById('fw-si-reindex-blocked-msg');
  var reindexBtn = document.querySelector('.fw-si-reindex');
  var btnContainer = document.getElementById('fw-si-reindex-button-container');
  var descText = btnContainer ? btnContainer.parentElement.querySelector('.fw-drawer-text') : null;
  
  if (!msgDiv) return;
  
  if (reindexBtn && reindexBtn.hasAttribute('data-blocked-msg')) {
    var innerSpan = msgDiv.querySelector('span span:first-child');
    if (innerSpan) {
      innerSpan.textContent = '- ' + reindexBtn.getAttribute('data-blocked-msg');
    }
    msgDiv.style.display = 'flex';
    if (descText) descText.hidden = true;
  } else {
    msgDiv.style.display = 'none';
    if (descText) descText.hidden = false;
  }
}

// =========================================================
// Reindex Button UI Swap (Phase 1.3)
// =========================================================
function fwSiSetReindexButtonRunning(btn) {
  if (!btn || btn.dataset.reindexRunning === '1') return;

  btn.dataset.reindexRunning = '1';
  
  // Only save original HTML if not already saved (preserves good HTML from click handler)
  if (!btn.dataset.originalHtml) {
    btn.dataset.originalHtml = btn.innerHTML;
  }

  //  THIS IS THE MISSING LINK
  btn.classList.add('fw-si-reindex-running');

  btn.innerHTML =
  '<span class="dashicons dashicons-update spin" aria-hidden="true"></span>' +
  '<span>' + fwSiData.i18nReindexingBtn + '</span>';
}

function fwSiRestoreReindexButton(btn) {
  if (!btn) return;

  if (btn.dataset.reindexRunning === '1') {
    btn.innerHTML = btn.dataset.originalHtml || '';
    btn.classList.remove('fw-si-reindex-running');
    delete btn.dataset.originalHtml;
    delete btn.dataset.reindexRunning;
  }

  btn.classList.remove('disabled');
  btn.removeAttribute('aria-busy');
}

//

function fwSiApplyLockState() {
  var adminWrap = document.querySelector('.fw-si-admin');
  var lockBar = document.querySelector('.fw-si-lock-bar');
  if (!adminWrap || !lockBar) return;

  var locked =
    lockBar.classList.contains('is-locked') ||
    adminWrap.classList.contains('fw-si-temp-lock');

  // Keep localized lock flag in sync with the lock bar (unlock happens via AJAX after page load).
  if (typeof fwSiData !== 'undefined' && fwSiData) {
    fwSiData.locked = locked ? 1 : 0;
  }

  // Lock ONLY form controls (dev tier toggle stays editable so it works when locked)
  var fields = adminWrap.querySelectorAll(
    'input:not([type="button"]):not([type="file"]):not([type="hidden"]), textarea, select'
  );
  for (var f = 0; f < fields.length; f++) {
    if (fwSiClosest(fields[f], '.fw-si-dev-tier')) continue;
    fields[f].disabled = locked;
    fields[f].setAttribute('aria-disabled', locked ? 'true' : 'false');
    /* Reordering preview: older markup used readonly+disabled when locked; unlock clears disabled but must clear stale readonly or the field stays non-interactive. */
    if (fields[f].id === 'fw-si-rc-preview-query' && !locked) {
      fields[f].removeAttribute('readonly');
    }
  }

  // File inputs that must be disabled when locked (synonyms + exclusions bulk upload)
  var lockDisabledFileIds = ['fw-si-synonym-file', 'fw-si-exclude-url-file', 'fw-si-variant-alias-file'];
  for (var fi = 0; fi < lockDisabledFileIds.length; fi++) {
    var fileEl = document.getElementById(lockDisabledFileIds[fi]);
    if (fileEl) {
      fileEl.disabled = locked;
      fileEl.setAttribute('aria-disabled', locked ? 'true' : 'false');
    }
  }

  // Button handling (explicit + scoped)
  var buttons = adminWrap.querySelectorAll('button');
  for (var i = 0; i < buttons.length; i++) {
    var btn = buttons[i];

    // Always allow lock toggle
    if (btn.id === 'fw-si-lock-toggle') {
      continue;
    }

    // Always allow dev tier update (works when locked)
    if (btn.classList.contains('fw-si-tier-update')) {
      btn.disabled = false;
      btn.setAttribute('aria-disabled', 'false');
      continue;
    }

    // Always allow drawer UI
    if (btn.classList.contains('fw-drawer-edge')) continue;
    if (btn.classList.contains('fw-drawer-close')) continue;

    // Reindex button
    if (btn.classList.contains('fw-si-reindex')) {
      if (btn.dataset.reindexRunning === '1') {
        btn.disabled = true;
        btn.setAttribute('aria-disabled', 'true');
      } else if (btn.hasAttribute('data-blocked-msg')) {
        // Free tier: PHP set disabled=true because 0 reindexes available
        // Don't override this with lock state
        btn.disabled = true;
        btn.setAttribute('aria-disabled', 'true');
      } else {
        btn.disabled = locked;
        btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
        if (!locked) {
          btn.classList.remove('disabled');
          btn.removeAttribute('aria-busy');
        }
      }
      continue;
    }

    // Crawl toggle respects lock OR active reindex
    if (btn.dataset.action === 'toggle-crawl-ajax') {
      var reindexRunning =
        adminWrap.querySelector('.fw-si-reindex-running');

      var shouldLock = locked || !!reindexRunning;
      btn.disabled = shouldLock;
      btn.setAttribute('aria-disabled', shouldLock ? 'true' : 'false');
      continue;
    }

    // Clear Cache and Reset to Defaults: disabled when settings are locked (Manage Subscription link stays clickable).
    // Pre-Cache is maintenance and may run while locked (after reindex settings are usually locked).
    if (btn.id === 'fw-si-clear-search-cache' || btn.id === 'fw-si-reset-all-settings') {
      btn.disabled = locked;
      btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
      continue;
    }
    if (btn.id === 'fw-si-run-precache') {
      btn.disabled = false;
      btn.setAttribute('aria-disabled', 'false');
      continue;
    }

    // Save Changes
    if (btn.type === 'submit') {
      btn.disabled = locked;
      btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
      continue;
    }

    // Reset to default buttons: do not allow when settings are locked
    if (btn.classList.contains('fw-si-reset-default')) {
      btn.disabled = locked;
      btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
      continue;
    }

    // WP admin notice dismiss — must stay usable
    if (btn.classList.contains('notice-dismiss')) {
      continue;
    }
    if (btn.classList.contains('fw-si-usage-dismiss')) {
      continue;
    }

    // Completion / plan-limit dialog must stay clickable even if reindex temp-lock is still on.
    if (btn.classList.contains('fw-si-plan-limit-ok') || fwSiClosest(btn, '#fw-si-plan-limit-dialog')) {
      btn.disabled = false;
      btn.setAttribute('aria-disabled', 'false');
      continue;
    }

    // All other buttons (SERP reorder/inject actions, Clear form, etc.)
    btn.disabled = locked;
    btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
  }

  // SERP theme "Reset Colors" is an <a href="admin-post.php"> — not covered by button/input loops
  var resetSerpA = document.getElementById('fw-si-reset-serp-theme-colors');
  if (resetSerpA && resetSerpA.tagName === 'A') {
    var resetSerpUrl = resetSerpA.getAttribute('data-fw-si-reset-serp-theme-url');
    if (locked) {
      resetSerpA.setAttribute('href', '#');
      resetSerpA.setAttribute('aria-disabled', 'true');
      resetSerpA.setAttribute('tabindex', '-1');
      resetSerpA.style.opacity = '0.6';
      resetSerpA.style.cursor = 'not-allowed';
      resetSerpA.style.pointerEvents = 'none';
    } else {
      if (resetSerpUrl) {
        resetSerpA.setAttribute('href', resetSerpUrl);
      }
      resetSerpA.removeAttribute('aria-disabled');
      resetSerpA.removeAttribute('tabindex');
      resetSerpA.style.opacity = '';
      resetSerpA.style.cursor = '';
      resetSerpA.style.pointerEvents = '';
    }
  }

  // SERP theme swatches + hex (belt-and-suspenders; wp-search sync can re-enable inputs)
  var serpThemePickers = adminWrap.querySelectorAll(
    '.fw-si-serp-theme-color, .fw-si-serp-theme-hex'
  );
  var stp;
  for (stp = 0; stp < serpThemePickers.length; stp++) {
    serpThemePickers[stp].disabled = locked;
    serpThemePickers[stp].setAttribute(
      'aria-disabled',
      locked ? 'true' : 'false'
    );
  }

  if (typeof window.fwSiSyncInjectionClearFormButton === 'function') {
    window.fwSiSyncInjectionClearFormButton();
  }

  // Re-apply SERP > Layout theme-template lock after this pass enables all fields when unlocked.
  // Otherwise async index-engine render (fwSiApplyIndexEngineState) runs after DOMContentLoaded and clears it.
  if (!locked && typeof window.fwSiSyncSerpLayoutRowsAttr === 'function') {
    window.fwSiSyncSerpLayoutRowsAttr();
  }
}

//
function fwSiSetTempLock(locked) {
  var adminWrap = document.querySelector('.fw-si-admin');
  if (!adminWrap) return;

  adminWrap.classList.toggle('fw-si-temp-lock', locked);
  fwSiApplyLockStateDeferred();
}

//

function fwSiApplyLockStateDeferred() {
  requestAnimationFrame(function () {
  fwSiApplyLockState();
});
}

// =========================================================
// Locked settings: click hint (CSS tooltip near pointer)
// =========================================================
var fwSiLockedHintTimer = null;
var fwSiLockedHintEl = null;

function fwSiLockedSettingsClickExcluded(target) {
  if (!target || typeof target.closest !== 'function') {
    return true;
  }
  if (target.closest('.fw-si-lock-bar')) {
    return true;
  }
  if (target.closest('.fw-drawer-edge')) {
    return true;
  }
  if (target.closest('.fw-drawer-close')) {
    return true;
  }
  if (target.closest('.nav-tab')) {
    return true;
  }
  if (target.closest('#fw-si-locked-settings-tooltip')) {
    return true;
  }
  if (target.closest('#fw-si-plan-limit-dialog')) {
    return true;
  }
  if (target.closest('.fw-si-usage-block')) {
    return true;
  }
  return false;
}

function fwSiIsSettingsUiLocked() {
  var adminWrap = document.querySelector('.fw-si-admin');
  var lockBar = document.querySelector('.fw-si-lock-bar');
  if (!adminWrap) {
    return false;
  }
  var byBar = !!(lockBar && lockBar.classList.contains('is-locked'));
  var byTemp = adminWrap.classList.contains('fw-si-temp-lock');
  return byBar || byTemp;
}

function fwSiShowLockedSettingsTooltip(clientX, clientY) {
  if (!fwSiLockedHintEl) {
    fwSiLockedHintEl = document.createElement('div');
    fwSiLockedHintEl.id = 'fw-si-locked-settings-tooltip';
    fwSiLockedHintEl.className = 'fw-si-locked-settings-tooltip';
    fwSiLockedHintEl.setAttribute('role', 'status');
    fwSiLockedHintEl.setAttribute('aria-live', 'polite');
    document.body.appendChild(fwSiLockedHintEl);
  }
  fwSiLockedHintEl.textContent = fwSiData.i18nLockedTooltip;

  var pad = 12;
  var x = clientX + pad;
  var y = clientY + pad;
  fwSiLockedHintEl.style.left = x + 'px';
  fwSiLockedHintEl.style.top = y + 'px';
  fwSiLockedHintEl.classList.add('is-visible');

  window.requestAnimationFrame(function () {
    if (!fwSiLockedHintEl) {
      return;
    }
    var rect = fwSiLockedHintEl.getBoundingClientRect();
    var vw = window.innerWidth || document.documentElement.clientWidth;
    var vh = window.innerHeight || document.documentElement.clientHeight;
    var nx = x;
    var ny = y;
    if (nx + rect.width > vw - 8) {
      nx = Math.max(8, vw - rect.width - 8);
    }
    if (ny + rect.height > vh - 8) {
      ny = Math.max(8, clientY - rect.height - pad);
    }
    fwSiLockedHintEl.style.left = nx + 'px';
    fwSiLockedHintEl.style.top = ny + 'px';
  });

  if (fwSiLockedHintTimer) {
    window.clearTimeout(fwSiLockedHintTimer);
  }
  fwSiLockedHintTimer = window.setTimeout(function () {
    if (fwSiLockedHintEl) {
      fwSiLockedHintEl.classList.remove('is-visible');
    }
  }, 2600);
}

document.addEventListener(
  'click',
  function (e) {
    var adminWrap = document.querySelector('.fw-si-admin');
    if (!adminWrap || !fwSiIsSettingsUiLocked()) {
      return;
    }
    if (!adminWrap.contains(e.target)) {
      return;
    }
    if (fwSiLockedSettingsClickExcluded(e.target)) {
      return;
    }
    fwSiShowLockedSettingsTooltip(e.clientX, e.clientY);
  },
  false
);

//

(function () {
  // Initial lock application on page load
  if (!document.querySelector('.fw-si-admin')) return;

  fwSiApplyLockState();
  var loadReindexBtn = document.querySelector('.fw-si-reindex');
  if (loadReindexBtn && typeof fwSiIsSettingsUiLocked === 'function' && !fwSiIsSettingsUiLocked()) {
    fwSiRestoreReindexButton(loadReindexBtn);
    loadReindexBtn.disabled = false;
    loadReindexBtn.setAttribute('aria-disabled', 'false');
  }

  // Cleanup stale reindex banner on load
  fwSiHideReindexBanner();
  fwSiHideReindexOverlay();
  fwSiSetReindexFaviconSpinning(!!document.querySelector('.fw-si-reindex-running'));
  
  // Restore UI state from sessionStorage (B14a)
  fwSiRestoreUIState();

  fwSiSyncMainAnalyticsCheckboxFromServer();

  // Set initial reindex blocked message display
  fwSiUpdateReindexBlockedMsg();

  // When page was loaded while reindex was running (e.g. user navigated away and came back),
  // poll until server says reindex is done, then reload so notice/Reindexing UI clears.
  if (fwSiData && fwSiData.reindexRunning && fwSiData.ajaxUrl) {
    var pollMs = 4000;
    var reindexPollTimer = setInterval(function () {
      var data = new FormData();
      data.append('action', 'fw_si_get_index_activity_state');
      data.append('nonce', fwSiData.adminNonce);
      fetch(fwSiData.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        body: data
      })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success && res.data && res.data.running === false) {
            clearInterval(reindexPollTimer);
            window.location.reload();
          }
        })
        .catch(function () {});
    }, pollMs);
  }
})();

if (typeof window.addEventListener === 'function') {
  window.addEventListener('pageshow', function () {
    if (typeof fwSiSyncMainAnalyticsCheckboxFromServer === 'function') {
      fwSiSyncMainAnalyticsCheckboxFromServer();
    }
  });
}

// =========================================================
// Clear Search Cache (Advanced > Plugin Settings > Manage Subscription)
// =========================================================
(function () {
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.nodeType === 1 ? e.target : (e.target ? e.target.parentElement : null);
    var btn = fwSiClosest(target, '#fw-si-clear-search-cache');
    if (!btn && target && target.id === 'fw-si-clear-search-cache') {
      btn = target;
    }
    if (!btn) return;

    e.preventDefault();

    if (!fwSiData || !fwSiData.ajaxUrl || !fwSiData.clearCacheNonce) {
      return;
    }
    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
      return;
    }
    var lockBar = document.querySelector('.fw-si-lock-bar');
    if (lockBar && lockBar.classList.contains('is-locked')) {
      alert(fwSiData.i18nLockedClearCache);
      return;
    }

    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');

    var data = new FormData();
    data.append('action', 'fw_si_clear_search_cache');
    data.append('nonce', fwSiData.clearCacheNonce);

    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : fwSiData.i18nFailedClearCache;
          alert(msg);
        } else if (res.data && res.data.message) {
          alert(res.data.message);
        }
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
      })
      .catch(function () {
        alert(fwSiData.i18nFailedClearCache);
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
      });
  });
})();

// =========================================================
// Pre-Cache (Advanced > Plugin Settings > Search Cache)
// =========================================================
/**
 * @param {boolean|object} reloadOrOpts True to reload on success, or { reload, showMessage }.
 *   showMessage: only for manual Pre-Cache click (not auto after reindex).
 */
function fwSiRunPrecacheRequest(reloadOrOpts) {
  if (!fwSiData || !fwSiData.ajaxUrl || !fwSiData.precacheNonce) {
    return Promise.resolve(null);
  }
  var reloadOnSuccess = false;
  var showMessage = false;
  if (reloadOrOpts && typeof reloadOrOpts === 'object') {
    reloadOnSuccess = !!reloadOrOpts.reload;
    showMessage = !!reloadOrOpts.showMessage;
  } else {
    reloadOnSuccess = !!reloadOrOpts;
  }
  // Pre-cache is a maintenance warm, not a settings edit — do NOT require unlock.
  var data = new FormData();
  data.append('action', 'fw_si_run_precache');
  data.append('nonce', fwSiData.precacheNonce);
  return fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) { return r.json(); })
    .then(function (res) {
      if (!res || !res.success) {
        return res;
      }
      if (showMessage && res.data && res.data.message) {
        alert(res.data.message);
      }
      if (reloadOnSuccess) {
        window.location.reload();
      }
      return res;
    });
}

(function () {
  var runAuto = function () {
    if (!fwSiData || !fwSiData.precacheAutoRun) {
      return;
    }
    // Silent after reindex — no popup.
    fwSiRunPrecacheRequest({ reload: true, showMessage: false });
  };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', runAuto);
  } else {
    runAuto();
  }
})();

(function () {
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.nodeType === 1 ? e.target : (e.target ? e.target.parentElement : null);
    var btn = fwSiClosest(target, '#fw-si-run-precache');
    if (!btn && target && target.id === 'fw-si-run-precache') {
      btn = target;
    }
    if (!btn) return;

    e.preventDefault();

    if (!fwSiData || !fwSiData.ajaxUrl || !fwSiData.precacheNonce) {
      return;
    }
    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
      return;
    }

    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');

    fwSiRunPrecacheRequest({ reload: true, showMessage: true })
      .then(function (res) {
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : fwSiData.i18nPreCacheFailed;
          alert(msg);
          btn.disabled = false;
          btn.removeAttribute('aria-busy');
        }
      })
      .catch(function () {
        alert(fwSiData.i18nPreCacheFailed);
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
      });
  });
})();

// =========================================================
// Query Cache table: Expand / Collapse doc IDs (Advanced > Plugin Settings)
// =========================================================
(function () {
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.nodeType === 1 ? e.target : (e.target ? e.target.parentElement : null);
    var btn = fwSiClosest(target, '.fw-si-doc-ids-toggle');
    if (!btn && target && target.classList && target.classList.contains('fw-si-doc-ids-toggle')) {
      btn = target;
    }
    if (!btn) return;

    e.preventDefault();
    var cell = fwSiClosest(btn, '.fw-si-doc-ids-cell');
    if (!cell) return;

    var preview = cell.querySelector('.fw-si-doc-ids-preview');
    var full = cell.querySelector('.fw-si-doc-ids-full');
    if (!preview || !full) return;

    var expanded = btn.getAttribute('aria-expanded') === 'true';
    if (expanded) {
      preview.style.display = '';
      full.style.display = 'none';
      full.setAttribute('aria-hidden', 'true');
      btn.setAttribute('aria-expanded', 'false');
      btn.textContent = fwSiData.i18nExpand;
    } else {
      preview.style.display = 'none';
      full.style.display = 'block';
      full.removeAttribute('aria-hidden');
      btn.setAttribute('aria-expanded', 'true');
      btn.textContent = fwSiData.i18nCollapse;
    }
  });
})();

// =========================================================
// Query Cache table: Delete single cached query
// =========================================================
(function () {
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.nodeType === 1 ? e.target : (e.target ? e.target.parentElement : null);
    var btn = fwSiClosest(target, '.fw-si-delete-single-cache');
    if (!btn && target && target.classList && target.classList.contains('fw-si-delete-single-cache')) {
      btn = target;
    }
    if (!btn) return;
    e.preventDefault();

    var cacheKey = btn.getAttribute('data-cache-key');
    if (!cacheKey || !fwSiData || !fwSiData.ajaxUrl || !fwSiData.clearCacheNonce) return;
    if (btn.disabled) return;

    btn.disabled = true;
    btn.textContent = fwSiData.i18nDeleting || 'Deleting...';

    var data = new FormData();
    data.append('action', 'fw_si_delete_single_cache');
    data.append('nonce', fwSiData.clearCacheNonce);
    data.append('cache_key', cacheKey);

    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    }).then(function (res) { return res.json(); })
      .then(function (json) {
        if (json && json.success) {
          var row = fwSiClosest(btn, 'tr');
          if (row) row.remove();
        } else {
          btn.disabled = false;
          btn.textContent = fwSiData.i18nDelete || 'Delete';
          alert((json && json.data && json.data.message) ? json.data.message : (fwSiData.i18nGenericError || 'Error'));
        }
      })
      .catch(function () {
        btn.disabled = false;
        btn.textContent = fwSiData.i18nDelete || 'Delete';
      });
  });
})();

// =========================================================
// Reset All Settings to Defaults (Advanced > Plugin Settings)
// =========================================================
(function () {
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.nodeType === 1 ? e.target : (e.target ? e.target.parentElement : null);
    var btn = fwSiClosest(target, '#fw-si-reset-all-settings');
    if (!btn && target && target.id === 'fw-si-reset-all-settings') {
      btn = target;
    }
    if (!btn) return;

    e.preventDefault();

    if (!fwSiData || !fwSiData.ajaxUrl || !fwSiData.resetSettingsNonce) {
      alert(fwSiData.i18nResetUnavailable);
      return;
    }

    var lockBar = document.querySelector('.fw-si-lock-bar');
    if (lockBar && lockBar.classList.contains('is-locked')) {
      alert(fwSiData.i18nLockedReset);
      return;
    }

    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
      return;
    }

    if (!window.confirm(fwSiData.i18nConfirmResetDefaults)) {
      return;
    }
    if (!window.confirm(fwSiData.i18nConfirmResetFinal)) {
      return;
    }

    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');

    var data = new FormData();
    data.append('action', 'fw_si_reset_all_settings');
    data.append('nonce', fwSiData.resetSettingsNonce);

    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : fwSiData.i18nFailedResetSettings;
          alert(msg);
          btn.disabled = false;
          btn.removeAttribute('aria-busy');
          return;
        }

        if (typeof fwSiSaveUIState === 'function') {
          fwSiSaveUIState();
        }
        window.location.reload();
      })
      .catch(function () {
        alert(fwSiData.i18nFailedResetSettings);
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
      });
  });
})();

// Reset to default (task 4.8): one-click restore of a setting to its default value
(function () {
  var wrap = document.querySelector('.fw-si-admin');
  if (!wrap) return;
  wrap.addEventListener('click', function (e) {
    var btn = fwSiClosest(e.target, '.fw-si-reset-default');
    if (!btn) return;
    e.preventDefault();
    var lockBar = document.querySelector('.fw-si-lock-bar');
    if (lockBar && lockBar.classList.contains('is-locked')) return;
    if (btn.disabled) return;
    var span = fwSiClosest(btn, '.fw-si-default-reset');
    if (!span) return;
    var name = span.getAttribute('data-name');
    var def = span.getAttribute('data-default');
    var type = span.getAttribute('data-type') || 'number';
    if (!name || def === null) return;
    var defaultVal = def;
    try {
      if (def.charAt(0) === '[' || def.charAt(0) === '{') defaultVal = JSON.parse(def);
    } catch (err) { /* keep string */ }
    var form = fwSiClosest(span, 'form');
    if (!form) return;
    if (type === 'slider' || type === 'number') {
      var input = form.querySelector('input[name="' + name + '"]');
      if (input && (input.type === 'range' || input.type === 'number' || input.type === 'text')) {
        input.value = defaultVal;
        var out = input.nextElementSibling;
        if (out && out.tagName === 'OUTPUT') out.textContent = defaultVal;
        input.dispatchEvent(new Event('input', { bubbles: true }));
      }
    } else if (type === 'checkbox') {
      var cb = form.querySelector('input[name="' + name + '"]');
      if (cb && cb.type === 'checkbox') {
        cb.checked = defaultVal === true || defaultVal === '1' || defaultVal === 1;
        cb.dispatchEvent(new Event('change', { bubbles: true }));
      }
    } else if (type === 'radio') {
      var radios = form.querySelectorAll('input[name="' + name + '"]');
      for (var r = 0; r < radios.length; r++) {
        radios[r].checked = (radios[r].value === defaultVal);
      }
      if (radios.length) radios[0].dispatchEvent(new Event('change', { bubbles: true }));
    } else if (type === 'select') {
      var sel = form.querySelector('select[name="' + name + '"]');
      if (sel) {
        sel.value = defaultVal;
        sel.dispatchEvent(new Event('change', { bubbles: true }));
      }
    } else if (type === 'multi-checkbox') {
      var arr = Array.isArray(defaultVal) ? defaultVal : (defaultVal ? [defaultVal] : []);
      var boxes = form.querySelectorAll('input[name="' + name + '[]"]');
      for (var b = 0; b < boxes.length; b++) {
        boxes[b].checked = arr.indexOf(boxes[b].value) !== -1;
      }
      if (boxes.length) boxes[0].dispatchEvent(new Event('change', { bubbles: true }));
    } else {
      var textInput = form.querySelector('input[name="' + name + '"], textarea[name="' + name + '"]');
      if (textInput) {
        textInput.value = defaultVal;
        textInput.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }
  });
})();


///
(function () {

  // ==============================
  // MAIN TABS
  // ==============================
  var mainTabs = document.querySelectorAll('#fw-si-tabs a');
  for (var i = 0; i < mainTabs.length; i++) {
    (function (tab) {
      tab.addEventListener('click', function (e) {
        e.preventDefault();

        var allTabs = document.querySelectorAll('#fw-si-tabs a');
        for (var t = 0; t < allTabs.length; t++) {
          allTabs[t].classList.remove('nav-tab-active');
        }

        var panels = document.querySelectorAll('.fw-si-tab-panel');
        for (var p = 0; p < panels.length; p++) {
          panels[p].style.display = 'none';
        }

        tab.classList.add('nav-tab-active');

        var panel = document.querySelector(
          '.fw-si-tab-panel[data-tab="' + tab.dataset.tab + '"]'
        );
        if (panel) {
          panel.style.display = 'block';
          requestAnimationFrame(fwSiPositionSliderDefaultMarkers);
        }
      });
    })(mainTabs[i]);
  }

  // ==============================
  // SUBTABS
  // ==============================
  var subtabWrappers = document.querySelectorAll('.fw-si-subtabs');
  for (var w = 0; w < subtabWrappers.length; w++) {
    (function (wrapper) {
      /* Analytics inner tabs use data-fw-analytics-view + .fw-si-analytics-subtabs; do not run generic subtab logic (it would hide the nested white panel). */
      if (wrapper.classList && wrapper.classList.contains('fw-si-analytics-subtabs')) {
        return;
      }
      var tabs = wrapper.querySelectorAll('a');
      /* Only select direct child panels (not nested grandchildren). For top-level drawer tabs (tabs that are direct children of .fw-drawer-body), use the drawer body so "Auto-Crawl Logs" / "All Index Logs" and "Reindex Logs" / "All Index Logs" find the right panels. */
      var parent = wrapper.parentElement;
      var drawer = fwSiClosest(wrapper, '.fw-drawer');
      if (drawer) {
        var body = drawer.querySelector('.fw-drawer-body');
        if (body && wrapper.parentElement === body) {
          parent = body;
        }
      }
      var panels = [];
      var allPanels = parent.querySelectorAll('.fw-si-subtab-panel');
      for (var ap = 0; ap < allPanels.length; ap++) {
        if (allPanels[ap].parentElement === parent) {
          panels.push(allPanels[ap]);
        }
      }

      for (var i = 0; i < tabs.length; i++) {
        (function (tab) {
          tab.addEventListener('click', function (e) {
            e.preventDefault();
            if (tab.classList && tab.classList.contains('fw-si-tab-disabled-wp-search')) {
              return;
            }

            for (var t = 0; t < tabs.length; t++) {
              tabs[t].classList.remove('nav-tab-active');
            }

            for (var p = 0; p < panels.length; p++) {
              panels[p].style.display = 'none';
            }

            tab.classList.add('nav-tab-active');

            /* Find the matching panel at this level only */
            var targetPanel = null;
            for (var tp = 0; tp < panels.length; tp++) {
              if (panels[tp].getAttribute('data-subtab') === tab.dataset.subtab) {
                targetPanel = panels[tp];
                break;
              }
            }
            if (targetPanel) {
              targetPanel.style.display = 'block';
              requestAnimationFrame(fwSiPositionSliderDefaultMarkers);
            }
            if (wrapper.id === 'plugin-settings-subtabs' && tab.dataset && tab.dataset.subtab === 'plugin-settings-reset') {
              if (typeof window.fwSiLoadPluginSetupSources === 'function') {
                window.fwSiLoadPluginSetupSources(true);
              }
            }
          });
        })(tabs[i]);
      }
    })(subtabWrappers[w]);
  }

  // ==============================
  // FAQ deep links: #fw-si-faq-* opens Lock drawer → Plugin Settings → FAQs
  // ==============================
  function fwSiActivateLockDrawerPluginSettings() {
    var lockDrawer = document.getElementById('lock-drawer');
    if (!lockDrawer) return;
    lockDrawer.classList.add('is-open');
    var edgeBtn = lockDrawer.querySelector('.fw-drawer-edge');
    if (edgeBtn) {
      edgeBtn.setAttribute('aria-expanded', 'true');
      var lbl = edgeBtn.querySelector('.fw-drawer-label');
      if (lbl) lbl.textContent = fwSiData.i18nCollapse;
    }
    var lockDrawerTabs = document.getElementById('lock-drawer-tabs');
    if (lockDrawerTabs) {
      var ltabs = lockDrawerTabs.querySelectorAll('.nav-tab');
      for (var ti = 0; ti < ltabs.length; ti++) {
        ltabs[ti].classList.remove('nav-tab-active');
        if (ltabs[ti].getAttribute('data-subtab') === 'lock-system-settings') {
          ltabs[ti].classList.add('nav-tab-active');
        }
      }
    }
    var body = lockDrawer.querySelector('.fw-drawer-body');
    if (body) {
      var ch = body.firstElementChild;
      while (ch) {
        if (ch.classList && ch.classList.contains('fw-si-subtab-panel')) {
          ch.style.display = ch.getAttribute('data-subtab') === 'lock-system-settings' ? 'block' : 'none';
        }
        ch = ch.nextElementSibling;
      }
    }
  }

  function fwSiActivatePluginSettingsFaqTab() {
    var pluginBar = document.getElementById('plugin-settings-subtabs');
    if (!pluginBar) return;
    var parentPanel = fwSiClosest(pluginBar, '.fw-si-subtab-panel');
    if (!parentPanel) return;
    var tabs = pluginBar.querySelectorAll('a[data-subtab]');
    for (var t = 0; t < tabs.length; t++) {
      tabs[t].classList.remove('nav-tab-active');
      if (tabs[t].getAttribute('data-subtab') === 'plugin-settings-faq') {
        tabs[t].classList.add('nav-tab-active');
      }
    }
    var c = parentPanel.firstElementChild;
    while (c) {
      if (c.classList && c.classList.contains('fw-si-subtab-panel')) {
        c.style.display = c.getAttribute('data-subtab') === 'plugin-settings-faq' ? 'block' : 'none';
      }
      c = c.nextElementSibling;
    }
  }

  function fwSiApplyFaqHashFromUrl() {
    var h = window.location.hash || '';
    if (h.indexOf('#fw-si-faq-') !== 0) return;
    fwSiActivateLockDrawerPluginSettings();
    fwSiActivatePluginSettingsFaqTab();
    var id = h.slice(1);
    function scrollToFaqSection() {
      var el = document.getElementById(id);
      if (el && el.scrollIntoView) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
    setTimeout(scrollToFaqSection, 100);
    setTimeout(scrollToFaqSection, 350);
  }

  fwSiApplyFaqHashFromUrl();
  window.addEventListener('hashchange', fwSiApplyFaqHashFromUrl);

  // ==============================
  // SETTINGS LINK: open drawer to Plugin Settings (top-level tab)
  // ==============================
  var settingsLink = document.getElementById('fw-si-settings-link');
  if (settingsLink) {
    settingsLink.addEventListener('click', function (e) {
      e.preventDefault();
      var lockDrawer = document.getElementById('lock-drawer');
      if (!lockDrawer) return;
      lockDrawer.classList.add('is-open');
      var edgeBtn = lockDrawer.querySelector('.fw-drawer-edge');
      if (edgeBtn) {
        edgeBtn.setAttribute('aria-expanded', 'true');
      }
      var lockDrawerTabs = document.getElementById('lock-drawer-tabs');
      if (lockDrawerTabs) {
        var tabs = lockDrawerTabs.querySelectorAll('.nav-tab');
        for (var t = 0; t < tabs.length; t++) {
          tabs[t].classList.remove('nav-tab-active');
          if (tabs[t].getAttribute('data-subtab') === 'lock-system-settings') {
            tabs[t].classList.add('nav-tab-active');
          }
        }
      }
      var body = lockDrawer.querySelector('.fw-drawer-body');
      if (body) {
        var child = body.firstElementChild;
        while (child) {
          if (child.classList && child.classList.contains('fw-si-subtab-panel')) {
            child.style.display = child.getAttribute('data-subtab') === 'lock-system-settings' ? 'block' : 'none';
          }
          child = child.nextElementSibling;
        }
      }
    });
  }

  // ==============================
  // SYNONYM FILE UPLOAD
  // ==============================
  var file = document.getElementById('fw-si-synonym-file');
  var textarea = document.getElementById('fw-si-synonym-textarea');

  if (file && textarea) {
    file.addEventListener('change', function () {
      var f = file.files[0];
      if (!f) return;

      if (!confirm(fwSiData.i18nConfirmReplaceSynonyms)) {
        file.value = '';
        return;
      }

      var r = new FileReader();
      r.onload = function (e) {
        textarea.value = e.target.result || '';
      };
      r.readAsText(f);
    });
  }

  // ==============================
  // VARIANT ALIAS FILE UPLOAD (Ecommerce → WooCommerce)
  // ==============================
  var variantAliasFile = document.getElementById('fw-si-variant-alias-file');
  var variantAliasTextarea = document.getElementById('fw-si-variant-alias-textarea');

  if (variantAliasFile && variantAliasTextarea) {
    variantAliasFile.addEventListener('change', function () {
      var f = variantAliasFile.files[0];
      if (!f) return;

      var msg = (fwSiData && fwSiData.i18nConfirmReplaceVariantAliases)
        ? fwSiData.i18nConfirmReplaceVariantAliases
        : 'Replace all existing variant option aliases?';
      if (!confirm(msg)) {
        variantAliasFile.value = '';
        return;
      }

      var r = new FileReader();
      r.onload = function (e) {
        variantAliasTextarea.value = e.target.result || '';
      };
      r.readAsText(f);
    });
  }

  // ==============================
  // AI / CATALOG SUGGEST (merge into synonym + variant textareas)
  // ==============================
  function fwSiBindSuggestButton(btnId, textareaId, statusId, kind) {
    var btn = document.getElementById(btnId);
    var ta = document.getElementById(textareaId);
    var status = document.getElementById(statusId);
    if (!btn || !ta) return;

    btn.addEventListener('click', function () {
      var lockBar = document.querySelector('.fw-si-lock-bar');
      var adminWrap = document.querySelector('.fw-si-admin');
      var liveLocked = !!(
        (lockBar && lockBar.classList.contains('is-locked')) ||
        (adminWrap && adminWrap.classList.contains('fw-si-temp-lock'))
      );
      if (liveLocked) {
        if (status) {
          status.textContent = (fwSiData.i18nSuggestLocked) || 'Unlock settings to use Suggest.';
        }
        return;
      }
      var working = (fwSiData && fwSiData.i18nSuggestWorking) ? fwSiData.i18nSuggestWorking : 'Suggesting…';
      var failed = (fwSiData && fwSiData.i18nSuggestFailed) ? fwSiData.i18nSuggestFailed : 'Suggest failed.';
      btn.disabled = true;
      if (status) status.textContent = working;

      var body = new FormData();
      body.append('action', 'fw_si_ai_suggest_config');
      body.append('nonce', (fwSiData && fwSiData.adminNonce) ? fwSiData.adminNonce : '');
      body.append('kind', kind);
      body.append('existing_raw', ta.value || '');

      var ajaxUrl = (fwSiData && fwSiData.ajaxUrl) ? fwSiData.ajaxUrl : (typeof ajaxurl !== 'undefined' ? ajaxurl : '');
      fetch(ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (json) {
          btn.disabled = false;
          if (!json || !json.success || !json.data) {
            var err = (json && json.data && json.data.message) ? json.data.message : failed;
            if (status) status.textContent = err;
            return;
          }
          if (typeof json.data.merged_raw === 'string') {
            ta.value = json.data.merged_raw;
          }
          if (status) {
            status.textContent = json.data.message || ('Added ' + (json.data.added_count || 0) + ' phrase(s).');
          }
        })
        .catch(function () {
          btn.disabled = false;
          if (status) status.textContent = failed;
        });
    });
  }

  fwSiBindSuggestButton('fw-si-synonym-suggest', 'fw-si-synonym-textarea', 'fw-si-synonym-suggest-status', 'synonyms');
  fwSiBindSuggestButton('fw-si-variant-alias-suggest', 'fw-si-variant-alias-textarea', 'fw-si-variant-alias-suggest-status', 'variant_aliases');

  // ==============================
  // CRAWL EXCLUSION FILE UPLOAD
  // ==============================
  var exclusionFile = document.getElementById('fw-si-exclude-url-file');
  var exclusionTextarea = document.getElementById('fw-si-exclude-url-textarea');

  if (exclusionFile && exclusionTextarea) {
    exclusionFile.addEventListener('change', function () {
      var f = exclusionFile.files[0];
      if (!f) return;

      if (!confirm(fwSiData.i18nConfirmReplaceExclusions)) {
        exclusionFile.value = '';
        return;
      }

      var r = new FileReader();
      r.onload = function (e) {
        exclusionTextarea.value = e.target.result || '';
      };
      r.readAsText(f);
    });
  }

})();


/**
 * Reindex confirm (all plans). Limits enforced by the SearchUs service on submit.
 */
	function fwSiConfirmReindex() {
	  return confirm(fwSiData.i18nConfirmReindexPaid);
	}


///
	document.addEventListener('click', function (e) {
	  if (e.target.classList.contains('fw-si-notice-close')) {
  var notice = fwSiClosest(e.target, '.fw-si-notice');
  if (notice && notice.parentNode) {
    notice.parentNode.removeChild(notice);
  }
}
	});

// =========================================================
// FunnelWon Drawer Toggle (Delegated / AJAX-safe)
// =========================================================
document.addEventListener('click', function (e) {

  var edge = fwSiClosest(e.target, '.fw-drawer-edge');
var closeBtn = fwSiClosest(e.target, '.fw-drawer-close');

  if (!edge && !closeBtn) return;

  var drawer = fwSiClosest(e.target, '.fw-drawer');
  if (!drawer) return;

  var headerToggle = drawer.querySelector('.fw-drawer-edge');
  var label = headerToggle
  ? headerToggle.querySelector('.fw-drawer-label')
  : null;

  var forceClose = !!closeBtn;
  var isOpen = forceClose
    ? false
    : !drawer.classList.contains('is-open');

  drawer.classList.toggle('is-open', isOpen);

  if (headerToggle) {
    headerToggle.setAttribute('aria-expanded', String(isOpen));
  }

  if (label) {
    label.textContent = isOpen ? fwSiData.i18nClose : fwSiData.i18nExpand;
  }

  if (drawer.id === 'lock-drawer') {
    try {
      if (isOpen) {
        sessionStorage.removeItem('fw_si_lock_drawer_collapsed');
      } else {
        sessionStorage.setItem('fw_si_lock_drawer_collapsed', '1');
      }
    } catch (ex) {}
  }

  // When Index Engine drawer is opened, refresh status/queue so user sees current Queued items right away
  if (isOpen && drawer.id === 'crawl-drawer' && typeof fwSiRefreshAllLogs === 'function') {
    setTimeout(fwSiRefreshAllLogs, 300);
  }
});

// =========================================================
// FunnelWon REFRESH BODY WHEN QUEUE CHANGES 
// =========================================================
        
// Option A legacy refresh removed — UI is state-driven via Option C
function fwSiRefreshIndexEngineBodyOnly() {}

// =========================================================
// FunnelWon AJAX Refresh (All Log Sections - Combined)
// =========================================================
function fwSiRefreshAllLogs(allLogPage) {
  // Check if any log containers are visible before making the request
  var autoCrawlContainer = document.getElementById('fw-si-logs-auto-crawl');
  var reindexContainer = document.getElementById('fw-si-logs-reindex');
  var allContainer = document.getElementById('fw-si-logs-all');
  var allReindexContainer = document.getElementById('fw-si-logs-all-reindex');
  
  // Only poll if at least one container exists and its drawer/tab is visible (or explicit pagination click)
  var shouldPoll = typeof allLogPage === 'number' && allLogPage >= 1;
  
  // Check if Index Engine drawer is open (any tab — so Status / Queued items refresh after editing a page)
  if (autoCrawlContainer) {
    var crawlDrawer = document.getElementById('crawl-drawer');
    if (crawlDrawer && crawlDrawer.classList.contains('is-open')) {
      shouldPoll = true;
    }
  }
  
  // Reindex drawer open: poll for Reindex Logs or All Index Logs (usage block + list must stay in sync with Crawl drawer)
  if (reindexContainer) {
    var reindexDrawer = document.getElementById('reindex-drawer');
    if (reindexDrawer && reindexDrawer.classList.contains('is-open')) {
      var reindexLogTab = document.querySelector('.fw-si-subtab-panel[data-subtab="reindex-log"]');
      if (reindexLogTab && reindexLogTab.style.display !== 'none') {
        shouldPoll = true;
      }
      var reindexAllLogsTab = document.querySelector('.fw-si-subtab-panel[data-subtab="reindex-all-logs"]');
      if (reindexAllLogsTab && reindexAllLogsTab.style.display !== 'none') {
        shouldPoll = true;
      }
    }
  }
  
  // Check if Crawl drawer is open and All Index Logs tab is visible (live block lives there)
  if (allContainer) {
    var crawlDrawerAll = document.getElementById('crawl-drawer');
    if (crawlDrawerAll && crawlDrawerAll.classList.contains('is-open')) {
      var crawlAllLogsTab = document.querySelector('.fw-si-subtab-panel[data-subtab="crawl-all-logs"]');
      if (crawlAllLogsTab && crawlAllLogsTab.style.display !== 'none') {
        shouldPoll = true;
      }
    }
  }
  
  if (!shouldPoll) return;

  var data = new FormData();
  data.append('action', 'fw_si_refresh_all_logs');
  data.append('nonce', fwSiData.adminNonce);
  if (typeof allLogPage === 'number' && allLogPage >= 1) {
    data.append('fw_si_all_log_page', String(allLogPage));
  }

  fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
  .then(function (r) {
  return r.json();
})
  .then(function (res) {
  if (!res || !res.success || !res.data) return;

  // Update Index Engine status and Queued items first (before any outerHTML replace) so the DOM elements are still present
  if (res.data.engine && res.data.activity) {
    fwSiRenderIndexEngine(res.data.engine, res.data.activity);
  }

  // Update URL usage under both All Index Logs panels (Crawl + Reindex drawers share the same HTML)
  if (res.data.url_usage_html) {
    var urlUsageBlock = document.getElementById('fw-si-url-usage-block');
    if (urlUsageBlock) {
      urlUsageBlock.innerHTML = res.data.url_usage_html;
    }
    var urlUsageBlockReindex = document.getElementById('fw-si-url-usage-block-reindex');
    if (urlUsageBlockReindex) {
      urlUsageBlockReindex.innerHTML = res.data.url_usage_html;
    }
  }

  // Update auto-crawl logs (Index Engine drawer)
  if (autoCrawlContainer && res.data.auto_crawl_html) {
    autoCrawlContainer.outerHTML = res.data.auto_crawl_html;
  }
  
  // Update reindex logs (Reindex drawer)
  if (reindexContainer && res.data.reindex_html) {
    reindexContainer.outerHTML = res.data.reindex_html;
  }
  
  // Update all logs (Index Engine drawer)
  if (allContainer && res.data.all_html) {
    allContainer.outerHTML = res.data.all_html;
  }

  // Update all logs (Reindex drawer — same data, distinct container id)
  if (allReindexContainer && res.data.all_html_reindex) {
    allReindexContainer.outerHTML = res.data.all_html_reindex;
  }

  fwSiApplyLockStateDeferred();
})
  .catch(function () {});
}

// All Index Logs pagination: prevent full reload; fetch page via AJAX and stay in context
document.addEventListener('click', function (e) {
  var link = e.target && fwSiClosest(e.target, 'a.fw-si-all-log-page-link');
  if (!link) return;
  var page = link.getAttribute('data-page');
  if (page === null || page === '') return;
  page = parseInt(page, 10);
  if (isNaN(page) || page < 1) return;
  e.preventDefault();
  fwSiRefreshAllLogs(page);
});

// Tier-based polling: Paid 30s, Free 60s (single call updates all 3 log sections)
var logRefreshInterval = 30000;
setInterval(fwSiRefreshAllLogs, logRefreshInterval);
// Run one refresh soon after load so Status/Queued items update without waiting for first interval
setTimeout(fwSiRefreshAllLogs, 2000);
// When user returns to this tab (e.g. after editing a page), refresh if Index Engine or Reindex drawer is open
window.addEventListener('focus', function () {
  if (typeof fwSiRefreshAllLogs !== 'function') return;
  var crawlDrawer = document.getElementById('crawl-drawer');
  var reindexDrawer = document.getElementById('reindex-drawer');
  if (
    (crawlDrawer && crawlDrawer.classList.contains('is-open')) ||
    (reindexDrawer && reindexDrawer.classList.contains('is-open'))
  ) {
    fwSiRefreshAllLogs();
  }
});

// Opening All Index Logs in either drawer should sync usage HTML immediately (not only on interval)
document.addEventListener('click', function (e) {
  var tab = e.target && (e.target.classList && e.target.classList.contains('nav-tab') ? e.target : (e.target.closest ? e.target.closest('a.nav-tab') : null));
  if (!tab || !tab.getAttribute) return;
  var st = tab.getAttribute('data-subtab');
  if (st !== 'crawl-all-logs' && st !== 'reindex-all-logs') return;
  setTimeout(function () {
    if (typeof fwSiRefreshAllLogs === 'function') {
      fwSiRefreshAllLogs();
    }
  }, 50);
});
          
// =========================================================
// FunnelWon AJAX Toggle Crawl (Index Engine)
// =========================================================
(function () {

  document.addEventListener('click', function (e) {

    var btn = fwSiClosest(e.target, 'button[data-action="toggle-crawl-ajax"]');
    if (!btn) return;

    // HARD CLIENT GUARD — SECURITY MODE
    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
      alert(fwSiData.i18nLockedCrawling);
      return;
    }

    e.preventDefault();

    /* INSTANT UI FEEDBACK — show processing state immediately */
    var label = btn.querySelector('.fw-drawer-label-text');
    var originalText = label ? label.textContent : '';
    var isEnabling = originalText.indexOf(fwSiData.i18nEnableCrawling) >= 0;
    
    if (label) {
      label.textContent = isEnabling ? fwSiData.i18nEnabling : fwSiData.i18nDisabling;
    }
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');

    var data = new FormData();
    data.append('action', 'fw_si_toggle_crawl_batch');
    data.append('nonce', btn.dataset.nonce);

    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    })
      .then(function (r) {
  return r.json();
})
      .then(function (res) {
  if (!res || !res.success || !res.data) return;

      // Batched response contains: enabled, session, engine, activity
      var engineState = res.data.engine;
      var activityState = res.data.activity;
      
      // Update edit session timer if provided
      if (res.data.session && res.data.session.expires_at) {
        var expiresAt = parseInt(res.data.session.expires_at, 10);
        fwSiStartEditTimer(expiresAt);
      }

      // Render UI with combined state
      fwSiRenderIndexEngine(engineState, activityState);
      
      /* Clean up processing state after render completes */
      btn.removeAttribute('aria-busy');

    })
      
    .catch(function () {});

      });

    })();
          
// =========================================================
// FunnelWon AJAX Run Full Reindex
// =========================================================
(function () {

  document.addEventListener('click', function (e) {

    var btn = fwSiClosest(e.target, '.fw-si-reindex');
    if (!btn) return;

    //  HARD CLIENT GUARD — SECURITY MODE
    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
      alert(fwSiData.i18nLockedReindex);
      return;
    }

    e.preventDefault();

    if (!fwSiConfirmReindex()) return;

    /* INSTANT UI FEEDBACK — save original HTML, then show processing state immediately */
    if (!btn.dataset.originalHtml) {
      btn.dataset.originalHtml = btn.innerHTML;
    }
    btn.textContent = fwSiData.i18nAnalyzing;
    btn.disabled = true;
    btn.classList.add('disabled');
    btn.setAttribute('aria-busy', 'true');
      
    // REFRESH EDIT SESSION (counts as activity)
    fwSiRefreshEditSession();

    // Capture current lock state
    var lockBar = document.querySelector('.fw-si-lock-bar');
    if (lockBar && lockBar.classList.contains('is-locked')) {
      fwSiLockStateBeforeReindex = true;
    } else {
      fwSiLockStateBeforeReindex = false;
    }
    // Force TEMP UI lock (does NOT touch server state)
    fwSiSetTempLock(true);
    var crawlToggle = document.querySelector(
      'button[data-action="toggle-crawl-ajax"]'
    );
    if (crawlToggle) {
      crawlToggle.disabled = true;
      crawlToggle.setAttribute('aria-disabled', 'true');
    }

    var data = new FormData();
    data.append('action', 'fw_si_run_reindex');
    data.append('nonce', fwSiData.reindexNonce);

    // Defer overlay so a quick denial (e.g. 24h / 5-used gate) never shows the "Reindexing..." UI.
    var overlayShown = false;
    var overlayTimer = setTimeout(function () {
      if (overlayShown) return;
      overlayShown = true;
      fwSiShowReindexBanner();
      fwSiShowReindexOverlay();
      fwSiSetReindexFaviconSpinning(true);
      fwSiSetReindexButtonRunning(btn);
    }, 700);

    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    })
      .then(function (r) {
  return r.json();
})
      .then(function (res) {
  clearTimeout(overlayTimer);
  if (!res || !res.success) {
    if (overlayShown) {
      fwSiHideReindexBanner();
      fwSiHideReindexOverlay();
      fwSiSetReindexFaviconSpinning(false);
      fwSiRestoreReindexButton(btn);
    } else {
      /* Restore button if overlay never showed (quick failure) */
      btn.innerHTML = btn.dataset.originalHtml || fwSiData.i18nRunFullReindex;
      delete btn.dataset.originalHtml;
    }
    btn.disabled = false;
    btn.classList.remove('disabled');
    btn.removeAttribute('aria-busy');
    fwSiSetTempLock(fwSiLockStateBeforeReindex);
    fwSiApplyLockStateDeferred();
    var errMsg = (res && res.data && res.data.message) ? res.data.message : fwSiData.i18nReindexFailed;
    var errHtml = (res && res.data && res.data.message_html) ? res.data.message_html : '';
    if (errHtml) {
      fwSiShowPlanLimitDialog(errHtml, errMsg);
    } else {
      alert(errMsg);
    }
    return;
  }
  if (!overlayShown) {
    overlayShown = true;
    fwSiShowReindexBanner();
    fwSiShowReindexOverlay();
    fwSiSetReindexFaviconSpinning(true);
    fwSiSetReindexButtonRunning(btn);
  }

  if (res.data && res.data.async) {
    fwSiPollReindexJob(res.data.job_id, btn);
    return;
  }

  fwSiFinishReindexSuccess(res.data || {});
    })
      .catch(function () {
    clearTimeout(overlayTimer);
    alert(fwSiData.i18nReindexRequestFailed);
    if (overlayShown) {
      fwSiHideReindexBanner();
      fwSiHideReindexOverlay();
      fwSiSetReindexFaviconSpinning(false);
      fwSiRestoreReindexButton(btn);
    } else {
      /* Restore button if overlay never showed (quick failure) */
      btn.innerHTML = btn.dataset.originalHtml || fwSiData.i18nRunFullReindex;
      delete btn.dataset.originalHtml;
    }
    btn.disabled = false;
    btn.classList.remove('disabled');
    btn.removeAttribute('aria-busy');
    fwSiSetTempLock(fwSiLockStateBeforeReindex);
    fwSiApplyLockStateDeferred();
    })
      .finally(function () {
  fwSiRestoreReindexButton(btn);
  fwSiApplyLockStateDeferred();
});

  });

})();
          
// =========================================================
// FunnelWon Refresh index Event Listener
// =========================================================
      
document.addEventListener('fw-si-refresh-index', function () {
  fwSiHideReindexBanner();
  fwSiRefreshAllLogs();
  if (typeof fwSiRefreshDevTestingDisplay === 'function') fwSiRefreshDevTestingDisplay();
  fwSiUpdateReindexBlockedMsg();
});

// =========================================================
// Debug Toggle — Option C Visibility (Read Only)
// =========================================================
(function () {

  document.addEventListener('click', function (e) {

    var btn = fwSiClosest(e.target, '#fw-si-debug-toggle');
    if (!btn) return;

    var panel = document.getElementById('fw-si-debug-panel');
    if (!panel) return;

    var isOpen = panel.style.display === 'block';
    panel.style.display = isOpen ? 'none' : 'block';

    if (isOpen) return;

    Promise.all([
      fwSiFetchIndexEngineState(),
      fwSiFetchIndexActivityState()
    ]).then(function (results) {
  var engineState = results[0];
  var activityState = results[1];

      panel.textContent = JSON.stringify(
        {
          engine_state: engineState,
          activity_state: activityState,
          client_time: new Date().toISOString()
        },
        null,
        2
      );

    });

  });

})();
      
// =========================================================
// FunnelWon Passive Sync (Cross-Tab State)
// =========================================================
(function () {

  function checkIndexEngineState() {

      Promise.all([
      fwSiFetchIndexEngineState(),
      fwSiFetchIndexActivityState()
    ]).then(function (results) {
      var engineState = results[0];
      var activityState = results[1];

      fwSiRenderIndexEngine(engineState, activityState);
    });

}

  // Tier-based polling: Free 60s, Paid 30s
  var engineStateInterval = 30000;
  setInterval(checkIndexEngineState, engineStateInterval);

})();

// =========================================================
// Edit Session Countdown Timer (Phase 1.x)
// =========================================================

var fwSiEditSessionExpiresAt = null;
var fwSiEditTimerInterval = null;
var fwSiTakeoverCheckInterval = null;

function fwSiFormatRemaining(seconds) {
  var m = Math.floor(seconds / 60);
  var s = seconds % 60;
  var mm = (m < 10 ? '0' : '') + m;
  var ss = (s < 10 ? '0' : '') + s;
  return mm + ':' + ss;
}

function fwSiStopEditTimer() {
  if (fwSiEditTimerInterval) {
    clearInterval(fwSiEditTimerInterval);
    fwSiEditTimerInterval = null;
  }
  if (fwSiTakeoverCheckInterval) {
    clearInterval(fwSiTakeoverCheckInterval);
    fwSiTakeoverCheckInterval = null;
  }

  var timer = document.getElementById('fw-si-edit-timer');
  if (timer) {
    timer.hidden = true;
  }
  var lockBar = document.querySelector('.fw-si-lock-bar');
  var desc = lockBar ? lockBar.querySelector('.fw-si-lock-desc') : null;
  if (desc) {
    desc.hidden = false;
  }
}

function fwSiStartEditTimer(expiresAt) {
  fwSiEditSessionExpiresAt = expiresAt;

  var timer = document.getElementById('fw-si-edit-timer');
  if (!timer) return;

  var strong = timer.querySelector('strong');
  if (!strong) return;

  // Clear any existing interval first (StopEditTimer hides the timer, so we must call it before showing)
  fwSiStopEditTimer();

  timer.removeAttribute('hidden');
  var lockBar = document.querySelector('.fw-si-lock-bar');
  var desc = lockBar ? lockBar.querySelector('.fw-si-lock-desc') : null;
  if (desc) {
    desc.hidden = true;
  }

  function tick() {
    var now = Math.floor(Date.now() / 1000);
    var remaining = Math.max(0, fwSiEditSessionExpiresAt - now);

    if (remaining <= 0) {
      fwSiStopEditTimer();
      /* Auto-lock UI + server so idle tabs do not leave flip-toggle races. */
      fwSiApplyLockBarState(true);
      fwSiServerSetLocked(true);
      /* Bug fix: Wait 15s before starting non-editor poll to let server session fully expire
         This prevents infinite reset loop where client expires but server still active */
      setTimeout(function () {
        fwSiStartNonEditorPoll();
      }, 15000);
      return;
    }

    strong.textContent = fwSiFormatRemaining(remaining);
  }

  tick();
  fwSiEditTimerInterval = setInterval(tick, 1000);

  // Poll: detect takeover by another user, or lock/unlock in another tab (same user)
  // Only poll if Multi-User Mode is enabled
  if (fwSiTakeoverCheckInterval) clearInterval(fwSiTakeoverCheckInterval);
  
  if (fwSiData.multiUserMode) {
    // Tier-based: Paid 10s (fast for teams), Free 30s (slower but still functional)
    var takeoverInterval = 15000;
    
    fwSiTakeoverCheckInterval = setInterval(function () {
      var data = new FormData();
      data.append('action', 'fw_si_get_edit_session');
      data.append('nonce', fwSiData.adminNonce);
      fetch(fwSiData.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res || !res.success || !res.data) return;
          /* Takeover by different user */
          if (res.data.active && !res.data.is_editor) {
            fwSiStopEditTimer();
            var name = res.data.editor_name ? String(res.data.editor_name) : fwSiData.i18nAnotherUser;
            alert(fwSiData.i18nTakeoverAlert.replace('%s', name));
            window.location.reload();
          } 
          /* Same user: sync lock/unlock state from other tabs */
          else if (res.data.is_editor) {
            var currentlyLocked = document.querySelector('.fw-si-lock-bar') && 
                                  document.querySelector('.fw-si-lock-bar').classList.contains('is-locked');
            var serverLocked = res.data.locked !== false;
            
            /* Sync lock state if changed */
            if (currentlyLocked !== serverLocked) {
              fwSiApplyLockBarState(serverLocked, { skipRefresh: true });
            }
            
            /* Always sync timer across tabs (Bug fix: timer sync) */
            if (!serverLocked && res.data.expires_at) {
              var serverExpires = parseInt(res.data.expires_at, 10);
              /* Only restart timer if timestamp differs by more than 2s (avoid constant restarts) */
              if (!fwSiEditSessionExpiresAt || Math.abs(fwSiEditSessionExpiresAt - serverExpires) > 2) {
                fwSiStartEditTimer(serverExpires);
              }
            }
          }
          /* No active session but we're still showing unlocked: sync to locked */
          else if (!res.data.active) {
            fwSiApplyLockBarState(true);
          }
        })
        .catch(function () {});
    }, takeoverInterval);
  } else {
    // Multi-User Mode OFF: Check session status every 5 mins (no takeover detection, no auto-refresh)
    fwSiTakeoverCheckInterval = setInterval(function () {
      var data = new FormData();
      data.append('action', 'fw_si_get_edit_session');
      data.append('nonce', fwSiData.adminNonce);
      fetch(fwSiData.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (!res || !res.success || !res.data) return;
          
          /* If session expired or taken over, sync UI to locked state */
          if (!res.data.active || !res.data.is_editor) {
            fwSiStopEditTimer();
            fwSiApplyLockBarState(true);
          }
          /* Same user, still editor: sync timer across tabs */
          else if (res.data.is_editor && res.data.expires_at) {
            var serverExpires = parseInt(res.data.expires_at, 10);
            /* Only restart timer if timestamp differs by >2s (avoid constant restarts) */
            if (!fwSiEditSessionExpiresAt || Math.abs(fwSiEditSessionExpiresAt - serverExpires) > 2) {
              fwSiStartEditTimer(serverExpires);
            }
          }
        })
        .catch(function () {});
    }, 300000); // 5 minutes
  }
}

var fwSiNonEditorPollInterval = null;
var fwSiNoticeCountdownInterval = null;

function fwSiStartNoticeCountdown(expiresAt) {
  if (fwSiNoticeCountdownInterval) clearInterval(fwSiNoticeCountdownInterval);
  var span = document.querySelector('.fw-si-edit-session-remaining');
  if (!span) return;

  function tick() {
    var notice = document.querySelector('.fw-si-edit-session-notice');
    if (!notice) {
      clearInterval(fwSiNoticeCountdownInterval);
      fwSiNoticeCountdownInterval = null;
      return;
    }
    var now = Math.floor(Date.now() / 1000);
    var remaining = Math.max(0, parseInt(expiresAt, 10) - now);
    span.textContent = remaining > 0 ? fwSiFormatRemaining(remaining) : '0:00';
    if (remaining <= 0) {
      clearInterval(fwSiNoticeCountdownInterval);
      fwSiNoticeCountdownInterval = null;
    }
  }

  tick();
  fwSiNoticeCountdownInterval = setInterval(tick, 1000);
}

function fwSiInjectEditSessionNotice(editorName, expiresAt) {
  if (document.querySelector('.fw-si-edit-session-notice')) return;
  var wrap = document.querySelector('.wrap.fw-si-admin');
  if (!wrap) return;
  var name = editorName || fwSiData.i18nAnotherUser;
  var div = document.createElement('div');
  div.className = 'notice notice-info fw-si-edit-session-notice';
  div.setAttribute('data-expires-at', String(expiresAt));
  div.innerHTML =
    '<p><strong>' + fwSiData.i18nEditingInProgress + '</strong><br>' +
    fwSiData.i18nEditSessionMsg.replace('%s', fwSiEscapeHtml(name)) + '</p>' +
    '<p class="description fw-si-edit-session-countdown">' +
    fwSiData.i18nEditSessionCountdown.replace('%s', '<span class="fw-si-edit-session-remaining">--:--</span>') + '</p>';
  wrap.insertBefore(div, wrap.firstChild);
  fwSiStartNoticeCountdown(expiresAt);
}

function fwSiEscapeHtml(s) {
  var div = document.createElement('div');
  div.textContent = s;
  return div.innerHTML;
}

/**
 * Poll when we're not the editor. Injects notice when someone else claims; clears when we become editor or session ends.
 * Only runs if Multi-User Mode is enabled.
 */
function fwSiStartNonEditorPoll() {
  if (fwSiNonEditorPollInterval) {
    return;
  }
  
  // Skip if Multi-User Mode is OFF
  if (!fwSiData.multiUserMode) {
    return;
  }

  function doPoll() {
    var data = new FormData();
    data.append('action', 'fw_si_get_edit_session');
    data.append('nonce', fwSiData.adminNonce);
    fetch(fwSiData.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res || !res.success || !res.data) return;
        var active = res.data.active;
        var is_editor = res.data.is_editor;
        var expires_at = res.data.expires_at;
        var editor_name = res.data.editor_name;
        var locked = res.data.locked;

        if (is_editor && expires_at) {
          fwSiRemoveEditSessionNotice();
          fwSiApplyLockBarState(locked === false ? false : true);
          fwSiStartEditTimer(parseInt(expires_at, 10));
          if (fwSiNonEditorPollInterval) {
            clearInterval(fwSiNonEditorPollInterval);
            fwSiNonEditorPollInterval = null;
          }
        } else if (active && !is_editor && expires_at) {
          var notice = document.querySelector('.fw-si-edit-session-notice');
          if (!notice) {
            fwSiInjectEditSessionNotice(editor_name, expires_at);
          } else {
            /* Sync expiry when editor extends session — keep countdown accurate */
            var prevExp = notice.getAttribute('data-expires-at');
            var newExp = String(expires_at);
            if (prevExp !== newExp) {
              notice.setAttribute('data-expires-at', newExp);
              fwSiStartNoticeCountdown(parseInt(expires_at, 10));
            }
          }
        } else {
          /* No active session or not editor - remove any stale notice, but KEEP POLLING to detect future sessions */
          fwSiRemoveEditSessionNotice();
        }
      })
      .catch(function () {});
  }

  doPoll();
  // Tier-based: Paid 20s (team awareness), Free 60s (occasional sync)
  var nonEditorInterval = 30000;
  fwSiNonEditorPollInterval = setInterval(doPoll, nonEditorInterval);
}

/**
 * Fetch current edit session state and update timer
 */
function fwSiInitEditSessionTimer() {
  var data = new FormData();
  data.append('action', 'fw_si_get_edit_session');
  data.append('nonce', fwSiData.adminNonce);

  fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) {
  return r.json();
})
    .then(function (res) {
  if (!res || !res.success || !res.data) {
        fwSiStopEditTimer();
        return;
      }

      var active = res.data.active;
var is_editor = res.data.is_editor;
var expires_at = res.data.expires_at;
var locked = res.data.locked;

      if (!active || !is_editor || !expires_at) {
        fwSiStopEditTimer();
        fwSiStartNonEditorPoll();
        return;
      }

      fwSiApplyLockBarState(locked === false ? false : true, { skipRefresh: true });
      fwSiStartEditTimer(parseInt(expires_at, 10));
    })
    .catch(function () {
  fwSiStopEditTimer();
});
}

/**
 * Position "Default" label and vertical marker on sliders so they align with the range input thumb.
 * Browsers position the thumb along the track, which is inset from the input element edges;
 * we use getBoundingClientRect and a track inset so the marker matches the thumb.
 */
function fwSiPositionSliderDefaultMarkers() {
  var TRACK_INSET = 8; /* px each side; browser default track padding */
  var wrappers = document.querySelectorAll('.fw-si-slider-with-default');
  for (var i = 0; i < wrappers.length; i++) {
    var wrapper = wrappers[i];
    var row = wrapper.querySelector('.fw-si-slider-row');
    var input = row ? row.querySelector('input[type="range"]') : null;
    if (!row || !input) continue;
    var min = parseFloat(wrapper.getAttribute('data-min')) || 0;
    var max = parseFloat(wrapper.getAttribute('data-max')) || 5;
    var def = parseFloat(wrapper.getAttribute('data-default')) || min;
    var range = max - min;
    if (range <= 0) continue;
    var frac = (def - min) / range;
    var wrapperRect = wrapper.getBoundingClientRect();
    var inputRect = input.getBoundingClientRect();
    var wrapperWidth = wrapperRect.width;
    if (wrapperWidth <= 0) continue;
    var inputLeftInWrapper = inputRect.left - wrapperRect.left;
    var trackWidth = inputRect.width - 2 * TRACK_INSET;
    if (trackWidth <= 0) trackWidth = inputRect.width;
    var trackLeftInWrapper = inputLeftInWrapper + (inputRect.width - trackWidth) / 2;
    var thumbCenterInWrapper = trackLeftInWrapper + frac * trackWidth;
    var leftPct = (thumbCenterInWrapper / wrapperWidth) * 100;
    var label = wrapper.querySelector('.fw-si-slider-default-label');
    var marker = wrapper.querySelector('.fw-si-slider-default-marker');
    if (label) label.style.left = leftPct + '%';
    if (marker) marker.style.left = leftPct + '%';
  }
}

/**
 * Data Retention + Analytics Timezone appear under Smart 404s and under Analytics; same option keys.
 * Sync values on change; strip duplicate name attributes on submit so options.php receives one value each.
 */
function fwSiInitAnalyticsSharedSelectSync() {
  var form = document.querySelector('.fw-si-admin form[action="options.php"]');
  if (!form) return;

  function syncRetentionFrom(sourceEl) {
    var nodes = form.querySelectorAll('select.fw-si-analytics-retention-sync');
    var v = sourceEl.value;
    var i;
    for (i = 0; i < nodes.length; i++) {
      if (nodes[i] !== sourceEl) {
        nodes[i].value = v;
      }
    }
  }

  function syncTzFrom(sourceEl) {
    var nodes = form.querySelectorAll('select.fw-si-analytics-timezone-sync');
    var v = sourceEl.value;
    var i;
    for (i = 0; i < nodes.length; i++) {
      if (nodes[i] !== sourceEl) {
        nodes[i].value = v;
      }
    }
  }

  var retNodes = form.querySelectorAll('select.fw-si-analytics-retention-sync');
  var tzNodes = form.querySelectorAll('select.fw-si-analytics-timezone-sync');
  var ri, ti;
  for (ri = 0; ri < retNodes.length; ri++) {
    retNodes[ri].addEventListener('change', function () {
      syncRetentionFrom(this);
    });
  }
  for (ti = 0; ti < tzNodes.length; ti++) {
    tzNodes[ti].addEventListener('change', function () {
      syncTzFrom(this);
    });
  }

  form.addEventListener('submit', function () {
    var depFs = form.querySelectorAll('fieldset.fw-si-analytics-main-dependent, fieldset.fw-si-analytics-smart404-dependent');
    var di;
    for (di = 0; di < depFs.length; di++) {
      if (depFs[di].getAttribute('data-fw-si-analytics-serp-locked') === '1') {
        continue;
      }
      depFs[di].disabled = false;
      var depSels = depFs[di].querySelectorAll('select');
      var dsi;
      for (dsi = 0; dsi < depSels.length; dsi++) {
        depSels[dsi].disabled = false;
      }
      var depRanges = depFs[di].querySelectorAll('button.fw-si-analytics-range');
      var dri;
      for (dri = 0; dri < depRanges.length; dri++) {
        depRanges[dri].disabled = false;
      }
    }
    /* Smart404 analytics: one hidden reflects .checked so POST always has fw_si_smart404_analytics_enabled (disabled checkboxes omit). */
    var sfCb = form.querySelector('input.fw-si-analytics-smart404-enable[type="checkbox"]');
    if (sfCb) {
      var sfNamed = form.querySelectorAll('input[name="fw_si_smart404_analytics_enabled"]');
      var sfi;
      for (sfi = 0; sfi < sfNamed.length; sfi++) {
        sfNamed[sfi].removeAttribute('name');
      }
      var sfMir = document.createElement('input');
      sfMir.type = 'hidden';
      sfMir.name = 'fw_si_smart404_analytics_enabled';
      sfMir.value = sfCb.checked ? '1' : '0';
      form.appendChild(sfMir);
    }
    var r = form.querySelectorAll('select.fw-si-analytics-retention-sync');
    for (var j = 1; j < r.length; j++) {
      r[j].removeAttribute('name');
    }
    var z = form.querySelectorAll('select.fw-si-analytics-timezone-sync');
    for (var k = 1; k < z.length; k++) {
      z[k].removeAttribute('name');
    }
  });
}

// Initialize once on page load
document.addEventListener('DOMContentLoaded', function () {
  fwSiPositionSliderDefaultMarkers();
  window.addEventListener('resize', fwSiPositionSliderDefaultMarkers);

  fwSiSyncMainAnalyticsCheckboxFromServer();

  fwSiInitAnalyticsSharedSelectSync();

  fwSiInitEditSessionTimer();
  fwSiInitLockNonceRefresh();

  var notice = document.querySelector('.fw-si-edit-session-notice');
  if (notice) {
    // If Multi-User Mode is OFF, remove any stale notice (edge case: was ON, then turned OFF)
    if (!fwSiData.multiUserMode) {
      fwSiRemoveEditSessionNotice();
    } else {
      var exp = notice.getAttribute('data-expires-at');
      if (exp) fwSiStartNoticeCountdown(exp);
    }
  }

    Promise.all([
      fwSiFetchIndexEngineState(),
      fwSiFetchIndexActivityState()
    ]).then(function (results) {
      var engineState = results[0];
      var activityState = results[1];

      fwSiRenderIndexEngine(engineState, activityState);
    });

});


function fwSiRemoveEditSessionNotice() {
  if (fwSiNoticeCountdownInterval) {
    clearInterval(fwSiNoticeCountdownInterval);
    fwSiNoticeCountdownInterval = null;
  }
  var notice = document.querySelector('.fw-si-edit-session-notice');
  if (notice && notice.parentNode) {
    notice.parentNode.removeChild(notice);
  }
}

function fwSiApplyLockBarState(locked, opts) {
  var btn = document.getElementById('fw-si-lock-toggle');
  if (!btn) return;

  if (locked) {
    fwSiStopEditTimer();
  } else if (!(opts && opts.skipRefresh)) {
    fwSiRefreshEditSession();
  }

  var lockBar = document.querySelector('.fw-si-lock-bar');
  var label   = btn.querySelector('.fw-si-lock-label');
  var icon    = btn.querySelector('.dashicons');

  if (!lockBar) return;

  lockBar.classList.toggle('is-locked', locked);
  lockBar.classList.toggle('is-unlocked', !locked);

  btn.classList.toggle('button-primary', locked);

  if (label) {
    label.textContent = locked ? fwSiData.i18nUnlockSettings : fwSiData.i18nLockSettings;
  }

  if (icon) {
    icon.className =
      'dashicons ' + (locked ? 'dashicons-unlock' : 'dashicons-lock');
  }

  var desc = lockBar.querySelector('.fw-si-lock-desc');
  if (desc) {
    desc.textContent = locked
      ? fwSiData.i18nLockDescLocked
      : fwSiData.i18nLockDescUnlocked;
    /* When locked: show desc. When unlocked: timer shows, keep desc hidden. */
    desc.hidden = !locked;
  }

  /* Re-enable button after processing completes */
  btn.disabled = false;
  btn.removeAttribute('aria-busy');

  fwSiApplyLockStateDeferred();

  var lockDrawer = document.getElementById('lock-drawer');
  if (lockDrawer) {
    var edgeBtn = lockDrawer.querySelector('.fw-drawer-edge');
    if (!locked) {
      var userCollapsed = false;
      try { userCollapsed = sessionStorage.getItem('fw_si_lock_drawer_collapsed') === '1'; } catch (ex) {}
      if (!userCollapsed) {
        lockDrawer.classList.add('is-open');
        if (edgeBtn) {
          edgeBtn.setAttribute('aria-expanded', 'true');
          var lbl = edgeBtn.querySelector('.fw-drawer-label');
          if (lbl) lbl.textContent = fwSiData.i18nCollapse;
        }
      }
    } else {
      try { sessionStorage.removeItem('fw_si_lock_drawer_collapsed'); } catch (ex) {}
      lockDrawer.classList.remove('is-open');
      if (edgeBtn) {
        edgeBtn.setAttribute('aria-expanded', 'false');
        var lbl2 = edgeBtn.querySelector('.fw-drawer-label');
        if (lbl2) lbl2.textContent = fwSiData.i18nExpand;
      }
    }
  }
}

function toggleSettingsLock(desiredLocked) {

  var btn = document.getElementById('fw-si-lock-toggle');
  if (!btn) return Promise.resolve({ success: false });

  var nonce = btn.dataset.nonce || (fwSiData && fwSiData.lockNonce);
  if (!nonce) return Promise.resolve({ success: false });

  var data = new FormData();
  data.append('action', 'fw_si_toggle_lock_ajax');
  data.append('nonce', nonce);
  // Explicit desired state — avoids flip races after idle (UI locked but server still unlocked).
  if (typeof desiredLocked === 'boolean') {
    data.append('locked', desiredLocked ? '1' : '0');
  }

  return fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
    .then(function (r) {
  return r.json();
})
    .then(function (res) {
      if (!res || !res.success) {
        /* Lock toggle failed — restore button label based on current lock bar */
        var labelSpan = btn.querySelector('.fw-si-lock-label');
        var bar = document.querySelector('.fw-si-lock-bar');
        var isLocked = !!(bar && bar.classList.contains('is-locked'));
        if (labelSpan) {
          labelSpan.textContent = isLocked ? fwSiData.i18nUnlockSettings : fwSiData.i18nLockSettings;
        }
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        return res || { success: false };
      }

      var locked = !!res.data.locked;
      fwSiApplyLockBarState(locked);
      return res;
    })
    .catch(function () {
      /* Lock toggle error — restore button from DOM state */
      var labelSpan = btn.querySelector('.fw-si-lock-label');
      var bar = document.querySelector('.fw-si-lock-bar');
      var isLocked = !!(bar && bar.classList.contains('is-locked'));
      if (labelSpan) {
        labelSpan.textContent = isLocked ? fwSiData.i18nUnlockSettings : fwSiData.i18nLockSettings;
      }
      btn.disabled = false;
      btn.removeAttribute('aria-busy');
      return { success: false };
    });
}

/** Fire-and-forget server lock (session expiry). Nonce from lock toggle or localize. */
function fwSiServerSetLocked(locked) {
  var btn = document.getElementById('fw-si-lock-toggle');
  var nonce = (btn && btn.dataset.nonce) || (fwSiData && fwSiData.lockNonce);
  if (!fwSiData || !fwSiData.ajaxUrl || !nonce) return;
  var data = new FormData();
  data.append('action', 'fw_si_toggle_lock_ajax');
  data.append('nonce', nonce);
  data.append('locked', locked ? '1' : '0');
  fetch(fwSiData.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data }).catch(function () {});
}

// =========================================================
// FunnelWon AJAX Toggle Settings Lock
// =========================================================
var fwSiClaimInProgress = false;
var fwSiLockNonceRetried = false;

function fwSiApplyFreshLockNonces(data) {
  if (!data || !fwSiData) return;
  var btn = document.getElementById('fw-si-lock-toggle');
  if (data.fw_si_lock_nonce) {
    fwSiData.lockNonce = data.fw_si_lock_nonce;
    if (btn) btn.setAttribute('data-nonce', data.fw_si_lock_nonce);
  }
  if (data.fw_si_admin_nonce) {
    fwSiData.adminNonce = data.fw_si_admin_nonce;
  }
}

function fwSiInitLockNonceRefresh() {
  if (!window.jQuery || !fwSiData) return;
  jQuery(document).on('heartbeat-send', function (e, data) {
    data.fw_si_refresh_nonces = 1;
  });
  jQuery(document).on('heartbeat-tick', function (e, data) {
    fwSiApplyFreshLockNonces(data);
  });
}

/* Ask WordPress heartbeat for a new lock nonce, then continue. */
function fwSiRefreshLockNonces() {
  return new Promise(function (resolve) {
    var done = false;
    function finish() {
      if (done) return;
      done = true;
      resolve();
    }
    if (window.jQuery) {
      jQuery(document).one('heartbeat-tick.fwSiNonce', function (e, data) {
        fwSiApplyFreshLockNonces(data);
        finish();
      });
    }
    if (window.wp && wp.heartbeat && typeof wp.heartbeat.connectNow === 'function') {
      wp.heartbeat.connectNow();
    }
    setTimeout(finish, 2500);
  });
}

function fwSiLockFailureIsStale(res) {
  if (!res || res.success) return false;
  var data = res.data || {};
  if (data.reason === 'bad_response' || data.reason === 'nonce_expired') return true;
  /* GET_LOCK miss or expired session: nobody is actually holding the editor lock. */
  if (data.reason === 'claim_failed' && !data.expires_at) return true;
  return false;
}

function fwSiRestoreLockToggleButton(btn, labelSpan, text) {
  if (labelSpan && typeof text === 'string') {
    labelSpan.textContent = text;
  }
  if (btn) {
    btn.disabled = false;
    btn.removeAttribute('aria-busy');
  }
  fwSiClaimInProgress = false;
}

document.addEventListener('click', function (e) {

  var btn = fwSiClosest(e.target, '#fw-si-lock-toggle');
  if (!btn) return;

  e.preventDefault();

  if (fwSiClaimInProgress) return;

  var lockBar = document.querySelector('.fw-si-lock-bar');
  var labelSpan = btn.querySelector('.fw-si-lock-label');
  var isUnlocking = !!(
    (lockBar && lockBar.classList.contains('is-locked')) ||
    (labelSpan && labelSpan.textContent.indexOf(fwSiData.i18nUnlockSettings) >= 0)
  );

  var nonce = btn.dataset.nonce || (fwSiData && fwSiData.lockNonce);
  if (!nonce) return;
  if (!fwSiData || !fwSiData.ajaxUrl) return;

  /* INSTANT UI FEEDBACK — show processing state immediately */
  var originalText = labelSpan ? labelSpan.textContent : '';
  if (labelSpan) {
    labelSpan.textContent = isUnlocking ? fwSiData.i18nUnlocking : fwSiData.i18nLocking;
  }
  btn.disabled = true;
  btn.setAttribute('aria-busy', 'true');
  /* A stalled request after the laptop slept must not leave Unlock dead until a manual refresh. */
  setTimeout(function () {
    if (btn.getAttribute('aria-busy') === 'true') {
      fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
    }
  }, 20000);

  // Lock path: set locked=true (releases session). No claim needed.
  if (!isUnlocking) {
    fwSiClaimInProgress = true;
    toggleSettingsLock(true)
      .then(function (res) {
        if (!res || !res.success) {
          fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
          return;
        }
        // toggleSettingsLock already applied lock bar state
        fwSiClaimInProgress = false;
      })
      .catch(function () {
        fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
      });
    return;
  }

  // Unlock path: always claim (or re-claim) then set locked=false. Never flip.
  try { sessionStorage.removeItem('fw_si_lock_drawer_collapsed'); } catch (ex) {}
  fwSiClaimInProgress = true;

  function runClaimFlow() {
    doClaim(false)
      .then(function (res) {
        if (res && res.success) {
          fwSiLockNonceRetried = false;
          return;
        }

        /* Stale page (expired nonce or a lock that nobody holds). Refresh once, then reload. */
        if (fwSiLockFailureIsStale(res)) {
          if (!fwSiLockNonceRetried) {
            fwSiLockNonceRetried = true;
            fwSiRefreshLockNonces().then(function () {
              nonce = (btn && btn.getAttribute('data-nonce')) || (fwSiData && fwSiData.lockNonce);
              runClaimFlow();
            });
            return;
          }
          window.location.reload();
          return;
        }
        
        // Multi-User Mode OFF: Don't show editor name or offer takeover
        if (!fwSiData.multiUserMode) {
          var remaining = (res && res.data && res.data.expires_at)
            ? Math.max(0, res.data.expires_at - Math.floor(Date.now() / 1000))
            : 0;
          var msg = fwSiData.i18nSettingsCurrentlyLocked;
          if (remaining > 0) {
            var mins = Math.floor(remaining / 60);
            var secs = remaining % 60;
            msg += fwSiData.i18nTryAgainIn.replace('%s', mins + ':' + (secs < 10 ? '0' : '') + secs);
          } else {
            msg += ' ' + (fwSiData.i18nEditSessionVerifyFailed || 'Please try again, or refresh the page.');
          }
          alert(msg);
          fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
          return;
        }
        
        // Multi-User Mode ON: Show editor name and offer takeover
        var name = (res && res.data && res.data.editor_name)
          ? res.data.editor_name
          : fwSiData.i18nAnotherUser;
        var remainingMU = (res && res.data && res.data.expires_at)
          ? Math.max(0, res.data.expires_at - Math.floor(Date.now() / 1000))
          : 0;
        var msgMU = fwSiData.i18nCurrentlyEditingSettings.replace('%s', name);
        if (remainingMU > 0) {
          var minsMU = Math.floor(remainingMU / 60);
          var secsMU = remainingMU % 60;
          msgMU += '\n' + fwSiData.i18nTryAgainIn.replace('%s', minsMU + ':' + (secsMU < 10 ? '0' : '') + secsMU);
        }
        msgMU += fwSiData.i18nTakeoverConfirm;
        if (confirm(msgMU)) {
          return doClaim(true);
        }
        fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
      })
      .catch(function () {
        fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
        alert(fwSiData.i18nEditSessionVerifyFailed);
      });
  }

  function doClaim(force) {
    fwSiClaimInProgress = true;
    var claim = new FormData();
    claim.append('action', 'fw_si_claim_edit_session');
    claim.append('nonce', nonce);
    if (force) claim.append('force', '1');

    return fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: claim
    })
      .then(function (r) {
        // Nonce/auth failures often return non-JSON (-1); surface as hard fail with restore.
        return r.json().catch(function () {
          return { success: false, data: { reason: 'bad_response' } };
        });
      })
      .then(function (res) {
        if (!res || !res.success) return res;
        fwSiRemoveEditSessionNotice();
        var expiresAt = (res.data && res.data.expires_at)
          ? parseInt(res.data.expires_at, 10)
          : Math.floor(Date.now() / 1000) + (fwSiData.editSessionTTL || 1800);
        // Explicit unlock — never toggle (idle tabs used to re-lock when server was still open).
        return toggleSettingsLock(false).then(function (lockRes) {
          if (!lockRes || !lockRes.success) {
            fwSiRestoreLockToggleButton(btn, labelSpan, originalText);
            return { success: false };
          }
          fwSiStartEditTimer(expiresAt);
          fwSiClaimInProgress = false;
          return res;
        });
      });
  }

  runClaimFlow();
});

// Disabled checkboxes are omitted from POST. PHP then treats the option as unchecked even when
// the UI shows checked (_sent hidden still posts). Append a same-name hidden at end of form:
// PHP keeps the last value for duplicate keys; mirror reflects .checked even when disabled.
// Do not skip when Settings Lock is on — saves still reach options.php and would otherwise wipe the flag.
document.addEventListener(
  'submit',
  function (e) {
    var form = e.target;
    if (!form || form.tagName !== 'FORM') return;
    var act = form.getAttribute('action') || '';
    if (act.indexOf('options.php') === -1) return;
    if (!fwSiClosest(form, '.fw-si-admin')) return;
    var logo = document.getElementById('fw-si-include-logo-icon-placeholder-media');
    if (!logo || logo.name !== 'fw_si_include_logo_icon_placeholder_named_media') return;
    var prevMirrors = form.querySelectorAll('input.fw-si-logo-include-mirror[type="hidden"]');
    for (var mi = 0; mi < prevMirrors.length; mi++) {
      var pm = prevMirrors[mi];
      if (pm.parentNode) {
        pm.parentNode.removeChild(pm);
      }
    }
    logo.disabled = false;
    var mirror = document.createElement('input');
    mirror.type = 'hidden';
    mirror.className = 'fw-si-logo-include-mirror';
    mirror.name = 'fw_si_include_logo_icon_placeholder_named_media';
    mirror.value = logo.checked ? '1' : '0';
    form.appendChild(mirror);
  },
  true
);
    
// Refresh edit session on Save Changes — must complete before form navigates away
document.addEventListener('submit', function (e) {
  var form = e.target;
  if (!form || !fwSiClosest(form, '.fw-si-admin')) return;

  var submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
  if (submitBtn && submitBtn.getAttribute('aria-disabled') === 'true') return;

  var urlField = form.querySelector('[name="fw_si_rc_ins_url"]');
  var queriesField = form.querySelector('[name="fw_si_rc_ins_queries"]');
  var injIdField = document.getElementById('fw-si-rc-ins-id');
  var injUrl = urlField ? urlField.value.trim() : '';
  var injQueries = queriesField ? queriesField.value.trim() : '';
  var injEditId = injIdField ? String(injIdField.value || '').replace(/^\s+|\s+$/g, '') : '';

  /* New injections only: dup check calls the search API per query phrase and can block save on slow hosts. */
  if (injUrl && injQueries && injEditId === '' && fwSiData && fwSiData.ajaxUrl && fwSiData.resultControlNonce && !form.getAttribute('data-dup-checked')) {
    e.preventDefault();
    var data = new FormData();
    data.append('action', 'fw_si_check_injection_dup');
    data.append('nonce', fwSiData.resultControlNonce);
    data.append('url', injUrl);
    data.append('queries', injQueries);

    var dupFetchMs = 8000;
    var dupAbortCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var dupFetchOpts = {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    };
    if (dupAbortCtrl) {
      dupFetchOpts.signal = dupAbortCtrl.signal;
    }
    var dupFetch = fetch(fwSiData.ajaxUrl, dupFetchOpts);
    var dupTimeout = new Promise(function (_, reject) {
      setTimeout(function () {
        if (dupAbortCtrl) {
          dupAbortCtrl.abort();
        }
        reject(new Error('fw_si_dup_check_timeout'));
      }, dupFetchMs);
    });
    Promise.race([dupFetch, dupTimeout])
      .then(function (res) {
        if (!res || !res.json) {
          throw new Error('fw_si_dup_check_bad_response');
        }
        return res.json();
      })
      .then(function (json) {
        if (json && json.success && json.data && json.data.is_dup) {
          var dupQ = json.data.dup_queries || [];
          if (fwSiData.i18nInjectionDupBlock) {
            alert(fwSiData.i18nInjectionDupBlock.replace('%s', dupQ.join(', ')));
          } else {
            alert(fwSiData.i18nGenericError || 'Error');
          }
          return;
        }
        form.setAttribute('data-dup-checked', '1');
        fwSiShowSavePendingOverlay();
        form.submit();
      })
      .catch(function () {
        form.setAttribute('data-dup-checked', '1');
        fwSiShowSavePendingOverlay();
        form.submit();
      });
    return;
  }

  var formAction = form.getAttribute('action') || '';
  if (formAction.indexOf('options.php') !== -1) {
    fwSiShowSavePendingOverlay();
  }

  /* Refresh session on save — counts as user activity */
  fwSiRefreshEditSession();

  /* Save UI state before form navigates away (B14a) */
  fwSiSaveUIState();
});


// =========================================================
// Multi-User Mode Checkbox Sync (Drawer → Form)
// =========================================================
(function () {
  var drawerCheckbox = document.getElementById('fw_si_multi_user_mode');
  var hiddenInput = document.getElementById('fw_si_multi_user_mode_hidden');
  
  if (drawerCheckbox && hiddenInput) {
    drawerCheckbox.addEventListener('change', function () {
      hiddenInput.value = drawerCheckbox.checked ? '1' : '0';
    });
  }
})();

// =========================================================
// Fixed Save Button Toggle (Task 4.15)
// =========================================================
(function () {
  var saveBar = document.querySelector('.fw-si-save-bar');
  var toggleBtn = document.querySelector('.fw-si-save-toggle');
  var adminWrap = document.querySelector('.fw-si-admin');
  
  if (!saveBar || !toggleBtn || !adminWrap) return;
  
  /**
   * Apply collapsed/expanded state
   */
  function applySaveButtonState(collapsed) {
    if (collapsed) {
      saveBar.classList.add('collapsed');
      adminWrap.classList.add('save-collapsed');
      toggleBtn.setAttribute('title', fwSiData.i18nExpand);
    } else {
      saveBar.classList.remove('collapsed');
      adminWrap.classList.remove('save-collapsed');
      toggleBtn.setAttribute('title', fwSiData.i18nMinimize);
    }
    
    // Save state to localStorage
    try {
      localStorage.setItem('fwSiSaveButtonState', collapsed ? 'collapsed' : 'expanded');
    } catch (err) {
      console.error('[Save Button] Failed to save state:', err);
    }
  }
  
  /**
   * Restore state from localStorage on page load
   */
  function restoreSaveButtonState() {
    try {
      var saved = localStorage.getItem('fwSiSaveButtonState');
      if (saved === 'collapsed') {
        applySaveButtonState(true);
      }
    } catch (err) {
      console.error('[Save Button] Failed to restore state:', err);
    }
  }
  
  /**
   * Toggle between collapsed and expanded
   */
  toggleBtn.addEventListener('click', function (e) {
    e.preventDefault();
    var isCollapsed = saveBar.classList.contains('collapsed');
    applySaveButtonState(!isCollapsed);
  });
  
  // Restore state on page load
  restoreSaveButtonState();
})();

// ==============================
// P.1: CHECK REINDEX REQUIRED ON PAGE LOAD (only when licensed — suppress on activation screen)
// ==============================
function fwSiCheckReindexRequired() {
  if (typeof fwSiData === 'undefined' || !fwSiData.ajaxUrl) return;
  // Do not run on unactivated view (activation screen) — backend also returns required:false, but skip request entirely
  if (document.querySelector('.fw-si-unactivated')) return;

  var data = new FormData();
  data.append('action', 'fw_si_check_reindex_required');
  data.append('nonce', fwSiData.adminNonce);

  fetch(fwSiData.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: data
  })
  .then(function (res) { return res.json(); })
  .then(function (json) {
    if (!json.success || !json.data || !json.data.required) return;
    
    // Check if banner already exists (PHP-rendered)
    var existingBanner = document.querySelector('.fw-si-reindex-notice');
    if (existingBanner) {
      existingBanner.scrollIntoView({ behavior: 'smooth', block: 'center' });
      existingBanner.style.animation = 'fwSiPulse 0.5s ease-in-out 2';
      return;
    }
    
    // Inject banner at top of notices area
    var noticesArea = document.querySelector('.wrap h1');
    if (!noticesArea) return;
    
    var notice = document.createElement('div');
    notice.className = 'notice notice-warning is-dismissible fw-si-reindex-notice';
    notice.innerHTML = '<p>' + json.data.message + '</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">' + fwSiData.i18nDismissNotice + '</span></button>';
    notice.style.animation = 'fwSiPulse 0.5s ease-in-out 2';
    noticesArea.parentNode.insertBefore(notice, noticesArea.nextSibling);
    
    // Add dismiss handler
    var dismissBtn = notice.querySelector('.notice-dismiss');
    if (dismissBtn) {
      dismissBtn.addEventListener('click', function () {
        notice.parentNode.removeChild(notice);
      });
    }
    
    notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
  })
  .catch(function () {});
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', fwSiCheckReindexRequired);
} else {
  fwSiCheckReindexRequired();
}

// Usage block dismiss: own button (not WP .notice-dismiss / .is-dismissible — core intercepts those).
document.addEventListener('DOMContentLoaded', function () {
  var block = document.querySelector('.fw-si-usage-block');
  if (!block) return;
  var btn = block.querySelector('.fw-si-usage-dismiss');
  if (!btn) return;
  btn.addEventListener('click', function (e) {
    e.preventDefault();
    e.stopImmediatePropagation();
    block.style.display = 'none';
    block.setAttribute('hidden', 'hidden');
    block.setAttribute('aria-hidden', 'true');
    if (!fwSiData || !fwSiData.ajaxUrl || !fwSiData.adminNonce) {
      return;
    }
    var fd = new FormData();
    fd.append('action', 'fw_si_dismiss_usage_notice');
    fd.append('nonce', fwSiData.adminNonce);
    fetch(fwSiData.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: fd
    })
      .then(function (r) {
        return r.text();
      })
      .then(function (txt) {
        var j = null;
        try {
          j = JSON.parse(txt);
        } catch (err) {
          j = null;
        }
        if (!j || !j.success) {
          return;
        }
      })
      .catch(function () {});
  });
});

// ==============================
// 4.11: WORDPRESS DEFAULT SEARCH CONFIRMATION
// ==============================
(function () {
  var wpDefaultRadio = document.querySelector('input[name="fw_si_search_result_source"][value="wp_default"]');
  var funnelwonRadio = document.querySelector('input[name="fw_si_search_result_source"][value="funnelwon"]');
  var funnelwonTemplateRadio = document.querySelector('input[name="fw_si_serp_template"][value="funnelwon"]');
  var themeTemplateRadio = document.querySelector('input[name="fw_si_serp_template"][value="theme"]');
  var presentationWrap = document.getElementById('fw-si-search-presentation');
  var presentationRow = presentationWrap ? fwSiClosest(presentationWrap, 'tr') : null;
  var adminWrap = document.querySelector('.fw-si-admin');
  
  if (!wpDefaultRadio || !funnelwonRadio) return;

  function fwSiWpSearchIsDisabled() {
    return !!(adminWrap && adminWrap.classList.contains('fw-si-search-disabled'));
  }

  function fwSiWpSearchToggleTabDisabled(tabEl, dis) {
    if (!tabEl) {
      return;
    }
    if (dis) {
      tabEl.classList.add('fw-si-tab-disabled-wp-search');
      tabEl.setAttribute('aria-disabled', 'true');
      tabEl.setAttribute('tabindex', '-1');
    } else {
      tabEl.classList.remove('fw-si-tab-disabled-wp-search');
      tabEl.removeAttribute('aria-disabled');
      tabEl.removeAttribute('tabindex');
    }
  }

  function fwSiWpSearchCollectDisableRoots() {
    var roots = [];
    var el;
    var i;
    var subs = ['lock-info', 'crawl-settings', 'ranking-settings', 'intent-settings', 'smart-404s', 'analytics'];
    for (i = 0; i < subs.length; i++) {
      el = document.querySelector('#lock-drawer .fw-drawer-body .fw-si-subtab-panel[data-subtab="' + subs[i] + '"]');
      if (el) {
        roots.push(el);
      }
    }
    el = document.querySelector('.fw-si-subtab-panel.drawer-sub-sub-tab[data-subtab="serp-reordering"]');
    if (el) {
      roots.push(el);
    }
    el = document.querySelector('.fw-si-subtab-panel.drawer-sub-sub-tab[data-subtab="serp-injections"]');
    if (el) {
      roots.push(el);
    }
    el = document.querySelector('.fw-si-hide-when-wp-default-search');
    if (el) {
      roots.push(el);
    }
    el = document.getElementById('fw-si-search-presentation');
    if (el && typeof fwSiClosest === 'function') {
      var trPr = fwSiClosest(el, 'tr');
      if (trPr) {
        roots.push(trPr);
      }
    }
    el = document.getElementById('fw-si-serp-theme-root');
    if (el && typeof fwSiClosest === 'function') {
      var trTh = fwSiClosest(el, 'tr');
      if (trTh) {
        roots.push(trTh);
      }
    }
    el = document.querySelector('[data-subtab="lock-system-settings"]');
    if (el) {
      var ch = el.querySelectorAll('.fw-si-subtab-panel.drawer-sub-sub-tab');
      for (i = 0; i < ch.length; i++) {
        if (ch[i].getAttribute('data-subtab') !== 'plugin-settings-subscription') {
          roots.push(ch[i]);
        }
      }
    }
    el = document.getElementById('crawl-drawer');
    if (el) {
      roots.push(el);
    }
    el = document.getElementById('reindex-drawer');
    if (el) {
      roots.push(el);
    }
    return roots;
  }

  function fwSiWpSearchToggleControls(dis) {
    var roots = fwSiWpSearchCollectDisableRoots();
    var sel = 'input:not([type="hidden"]), select, textarea, button';
    var r;
    var j;
    var node;
    for (r = 0; r < roots.length; r++) {
      var ctrls = roots[r].querySelectorAll(sel);
      for (j = 0; j < ctrls.length; j++) {
        node = ctrls[j];
        if (node.name === 'fw_si_search_result_source') {
          continue;
        }
        if (node.name === 'fw_si_serp_template') {
          continue;
        }
        if (node.closest && node.closest('[data-subtab="plugin-settings-subscription"]')) {
          continue;
        }
        if (node.getAttribute && node.getAttribute('form') === 'fw-si-deactivate-license-form') {
          continue;
        }
        if (dis) {
          if (node.getAttribute('data-fw-si-wp-ctl') === '1') {
            continue;
          }
          node.setAttribute('data-fw-si-wp-ctl', '1');
          node.setAttribute('data-fw-si-wp-prev-dis', node.disabled ? '1' : '0');
          node.disabled = true;
        } else {
          if (node.getAttribute('data-fw-si-wp-ctl') !== '1') {
            continue;
          }
          node.disabled = node.getAttribute('data-fw-si-wp-prev-dis') === '1';
          node.removeAttribute('data-fw-si-wp-ctl');
          node.removeAttribute('data-fw-si-wp-prev-dis');
        }
      }
    }
  }

  function fwSiWpSearchSyncTabs(dis) {
    var lockMuted = ['lock-info', 'crawl-settings', 'ranking-settings', 'intent-settings', 'smart-404s', 'analytics'];
    var i;
    var t;
    for (i = 0; i < lockMuted.length; i++) {
      t = document.querySelector('#lock-drawer-tabs .nav-tab[data-subtab="' + lockMuted[i] + '"]');
      fwSiWpSearchToggleTabDisabled(t, dis);
    }
    fwSiWpSearchToggleTabDisabled(document.querySelector('#serp-subtabs .nav-tab[data-subtab="serp-reordering"]'), dis);
    fwSiWpSearchToggleTabDisabled(document.querySelector('#serp-subtabs .nav-tab[data-subtab="serp-injections"]'), dis);
    var ps = document.querySelectorAll('#plugin-settings-subtabs .nav-tab');
    for (i = 0; i < ps.length; i++) {
      t = ps[i];
      if (t.getAttribute('data-subtab') === 'plugin-settings-subscription') {
        fwSiWpSearchToggleTabDisabled(t, false);
      } else {
        fwSiWpSearchToggleTabDisabled(t, dis);
      }
    }
    var crawlTabs = document.querySelectorAll('#crawl-drawer-tabs .nav-tab');
    for (i = 0; i < crawlTabs.length; i++) {
      fwSiWpSearchToggleTabDisabled(crawlTabs[i], dis);
    }
    var reTabs = document.querySelectorAll('#reindex-drawer-tabs .nav-tab');
    for (i = 0; i < reTabs.length; i++) {
      fwSiWpSearchToggleTabDisabled(reTabs[i], dis);
    }
    var nested = document.querySelectorAll('#crawl-log-subtabs .nav-tab, #crawl-all-logs-subtabs .nav-tab, #reindex-log-subtabs .nav-tab, #reindex-all-logs-subtabs .nav-tab, #smart-404-subtabs .nav-tab');
    for (i = 0; i < nested.length; i++) {
      fwSiWpSearchToggleTabDisabled(nested[i], dis);
    }
  }

  function fwSiWpSearchSyncAll() {
    var dis = fwSiWpSearchIsDisabled();
    fwSiWpSearchSyncTabs(dis);
    fwSiWpSearchToggleControls(dis);
    // Restoring controls after "FunnelWon search" re-enabled must not override Settings Lock
    if (typeof fwSiApplyLockStateDeferred === 'function') {
      fwSiApplyLockStateDeferred();
    }
  }
  
  function syncSearchTemplateState() {
    var isWpDefault = !!wpDefaultRadio.checked;

    // Keep disabled-mode CSS in sync immediately (no save required).
    if (adminWrap) {
      if (isWpDefault) {
        adminWrap.classList.add('fw-si-search-disabled');
        adminWrap.setAttribute('data-search-disabled', '1');
      } else {
        adminWrap.classList.remove('fw-si-search-disabled');
        adminWrap.setAttribute('data-search-disabled', '0');
      }
    }

    if (presentationRow) {
      presentationRow.style.display = isWpDefault ? 'none' : '';
    }

    if (funnelwonTemplateRadio) {
      funnelwonTemplateRadio.disabled = isWpDefault;
    }
    if (themeTemplateRadio) {
      themeTemplateRadio.disabled = isWpDefault;
    }

    fwSiWpSearchSyncAll();
    if (typeof window.fwSiSyncSerpLayoutRowsAttr === 'function') {
      window.fwSiSyncSerpLayoutRowsAttr();
    }
  }

  // Track previous state to detect actual changes
  var wasWpDefault = wpDefaultRadio.checked;
  syncSearchTemplateState();
  
  wpDefaultRadio.addEventListener('change', function () {
    // Only show popup when switching TO wp_default (not when already selected)
    if (!wasWpDefault && wpDefaultRadio.checked) {
      var confirmed = window.confirm(fwSiData.i18nConfirmDisableSearch);
      
      if (!confirmed) {
        funnelwonRadio.checked = true;
        wasWpDefault = false;
      } else {
        if (themeTemplateRadio) {
          themeTemplateRadio.checked = true;
        }
        wasWpDefault = true;
      }
    }
    syncSearchTemplateState();
  });
  
  funnelwonRadio.addEventListener('change', function () {
    if (funnelwonRadio.checked) {
      if (wasWpDefault && funnelwonTemplateRadio) {
        funnelwonTemplateRadio.checked = true;
      }
      wasWpDefault = false;
    }
    syncSearchTemplateState();
  });

  window.fwSiWpSearchSyncAll = fwSiWpSearchSyncAll;
})();

// SERP theme colors: show only for FunnelWon results + FunnelWon SERP template; sync HTML5 color + hex text.
(function () {
  var root = document.getElementById('fw-si-serp-theme-root');
  if (!root) {
    return;
  }

  var wpDefaultRadio = document.querySelector('input[name="fw_si_search_result_source"][value="wp_default"]');
  var funnelwonRadio = document.querySelector('input[name="fw_si_search_result_source"][value="funnelwon"]');
  var funnelwonTemplateRadio = document.querySelector('input[name="fw_si_serp_template"][value="funnelwon"]');
  var themeTemplateRadio = document.querySelector('input[name="fw_si_serp_template"][value="theme"]');
  var themeTr = fwSiClosest(root, 'tr');

  function fwSiNormalizeSerpThemeHex(str) {
    if (!str || typeof str !== 'string') {
      return null;
    }
    var s = str.replace(/\s/g, '');
    if (s.charAt(0) !== '#') {
      s = '#' + s;
    }
    if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(s)) {
      return null;
    }
    if (s.length === 4) {
      s = '#' + s.charAt(1) + s.charAt(1) + s.charAt(2) + s.charAt(2) + s.charAt(3) + s.charAt(3);
    }
    return s.toUpperCase();
  }

  function fwSiHexForColorInput(upperHex) {
    if (!upperHex) {
      return '#000000';
    }
    return upperHex.toLowerCase();
  }

  function syncFwSiSerpThemeVisibility() {
    var fw = funnelwonRadio && funnelwonRadio.checked;
    var tplFw = funnelwonTemplateRadio && funnelwonTemplateRadio.checked;
    var show = !!(fw && tplFw);
    root.setAttribute('data-fw-si-visible', show ? '1' : '0');
    if (themeTr) {
      themeTr.style.display = show ? '' : 'none';
    }
  }

  function bindColorHexPair(colorEl) {
    var tid = colorEl.getAttribute('data-fw-si-serp-hex-target');
    var hexEl = tid ? document.getElementById(tid) : null;
    if (!hexEl) {
      return;
    }

    colorEl.addEventListener('input', function () {
      var v = fwSiNormalizeSerpThemeHex(colorEl.value);
      if (v) {
        hexEl.value = v;
      }
    });

    colorEl.addEventListener('change', function () {
      var v = fwSiNormalizeSerpThemeHex(colorEl.value);
      if (v) {
        hexEl.value = v;
        colorEl.value = fwSiHexForColorInput(v);
      }
    });

    hexEl.addEventListener('input', function () {
      var v = fwSiNormalizeSerpThemeHex(hexEl.value);
      if (v) {
        colorEl.value = fwSiHexForColorInput(v);
      }
    });

    hexEl.addEventListener('blur', function () {
      var v = fwSiNormalizeSerpThemeHex(hexEl.value);
      if (v) {
        hexEl.value = v;
        colorEl.value = fwSiHexForColorInput(v);
      }
    });
  }

  var pickers = root.querySelectorAll('.fw-si-serp-theme-color');
  var i;
  for (i = 0; i < pickers.length; i++) {
    bindColorHexPair(pickers[i]);
  }

  function syncFwSiSerpBgTransparentUi() {
    var cb = document.getElementById('fw_si_serp_theme_bg_transparent');
    var on = !!(cb && cb.checked);
    root.setAttribute('data-fw-si-bg-transparent', on ? '1' : '0');
    var bgCol = root.querySelector('[data-fw-si-serp-bg-controls="1"]');
    if (!bgCol) {
      return;
    }
    var controls = bgCol.querySelectorAll('.fw-si-serp-theme-color, .fw-si-serp-theme-hex');
    var j;
    for (j = 0; j < controls.length; j++) {
      controls[j].disabled = on;
      if (on) {
        controls[j].setAttribute('aria-disabled', 'true');
      } else {
        controls[j].removeAttribute('aria-disabled');
      }
    }
  }

  var bgTransparentCb = document.getElementById('fw_si_serp_theme_bg_transparent');
  if (bgTransparentCb) {
    bgTransparentCb.addEventListener('change', syncFwSiSerpBgTransparentUi);
  }
  syncFwSiSerpBgTransparentUi();

  // SERP Frame Width: mode dropdown; Custom reveals px|% and keeps min/max/step in sync.
  (function bindFwSiSerpFrameWidthUnit() {
    var root = document.getElementById('fw-si-serp-frame-width');
    var modeEl = document.getElementById('fw_si_serp_frame_width_mode');
    var customWrap = document.getElementById('fw-si-serp-frame-width-custom');
    var input = document.getElementById('fw_si_serp_frame_width');
    var unitEl = document.getElementById('fw_si_serp_frame_width_unit');
    if (!modeEl || !customWrap || !input || !unitEl) {
      return;
    }
    var minPx = parseFloat(input.getAttribute('data-fw-si-frame-min-px') || '800');
    var minPct = parseFloat(input.getAttribute('data-fw-si-frame-min-pct') || '50');
    if (isNaN(minPx)) {
      minPx = 800;
    }
    if (isNaN(minPct)) {
      minPct = 50;
    }
    function syncFrameMode() {
      var isCustom = modeEl.value === 'custom';
      // Keep inputs enabled while hidden so Custom px/% survive mode toggles on save.
      if (isCustom) {
        customWrap.removeAttribute('hidden');
      } else {
        customWrap.setAttribute('hidden', '');
      }
      if (root) {
        root.setAttribute('data-fw-si-frame-mode', modeEl.value || 'full');
      }
    }
    function syncFrameUnit() {
      var isPct = unitEl.value === '%';
      var min = isPct ? minPct : minPx;
      input.min = String(min);
      input.max = isPct ? '100' : '5000';
      input.step = isPct ? '0.1' : '1';
      var n = parseFloat(input.value);
      if (isNaN(n) || input.value === '') {
        return;
      }
      if (n > 0 && n < min) {
        input.value = String(min);
      }
      if (isPct && n > 100) {
        input.value = '100';
      }
    }
    modeEl.addEventListener('change', function () {
      syncFrameMode();
      syncFrameUnit();
    });
    unitEl.addEventListener('change', syncFrameUnit);
    input.addEventListener('change', syncFrameUnit);
    syncFrameMode();
    syncFrameUnit();
  })();

  syncFwSiSerpThemeVisibility();

  if (wpDefaultRadio) {
    wpDefaultRadio.addEventListener('change', syncFwSiSerpThemeVisibility);
  }
  if (funnelwonRadio) {
    funnelwonRadio.addEventListener('change', syncFwSiSerpThemeVisibility);
  }
  if (funnelwonTemplateRadio) {
    funnelwonTemplateRadio.addEventListener('change', syncFwSiSerpThemeVisibility);
  }
  if (themeTemplateRadio) {
    themeTemplateRadio.addEventListener('change', syncFwSiSerpThemeVisibility);
  }
})();

// SERP > Layout: data-fw-serp-layout-rows=1 when editable (FunnelWon search + SearchUs SERP template); else disable presentation fields in layout table (values preserved on save via PHP merge).
// Max results per type stays enabled: it syncs to SearchUs and limits the result set for theme template too, not only the SearchUs SERP page.
(function () {
  function fwSiSerpLayoutFieldIsQueryCaps(el) {
    var n = el.name || '';
    return n.indexOf('fw_si_config[serp_result_caps]') === 0 || n.indexOf('fw_si_config[serp_all]') === 0;
  }

  function fwSiSyncSerpLayoutRowsAttr() {
    var wrap = document.querySelector('.wrap.fw-si-admin');
    if (!wrap) {
      return;
    }
    var fwOn = document.querySelector('input[name="fw_si_search_result_source"][value="funnelwon"]');
    var tplFw = document.querySelector('input[name="fw_si_serp_template"][value="funnelwon"]');
    var editable = !!(fwOn && fwOn.checked && tplFw && tplFw.checked);
    wrap.setAttribute('data-fw-serp-layout-rows', editable ? '1' : '0');

    var roots = [];
    var tables = document.querySelectorAll('.fw-si-serp-layout-fields-table');
    var ti;
    for (ti = 0; ti < tables.length; ti++) {
      roots.push(tables[ti]);
    }
    // Highlight requires SearchUs SERP template too (same gate as layout presentation fields).
    var hlPanel = document.getElementById('fw-si-term-highlight-panel');
    if (hlPanel) {
      roots.push(hlPanel);
    }
    if (!roots.length) {
      return;
    }
    var ri;
    for (ri = 0; ri < roots.length; ri++) {
    var table = roots[ri];
    var isHl = table.id === 'fw-si-term-highlight-panel';
    var sel = 'input, select, textarea, button';
    var nodes = table.querySelectorAll(sel);
    var i;
    var el;
    for (i = 0; i < nodes.length; i++) {
      el = nodes[i];
      if (!el.name || el.type === 'hidden') {
        continue;
      }
      if (!isHl && fwSiSerpLayoutFieldIsQueryCaps(el)) {
        if (el.getAttribute('data-fw-si-layout-locked') === '1') {
          el.disabled = el.getAttribute('data-fw-si-layout-prev-dis') === '1';
          el.removeAttribute('data-fw-si-layout-locked');
          el.removeAttribute('data-fw-si-layout-prev-dis');
        }
        continue;
      }
      if (editable) {
        if (el.getAttribute('data-fw-si-layout-locked') === '1') {
          el.disabled = el.getAttribute('data-fw-si-layout-prev-dis') === '1';
          el.removeAttribute('data-fw-si-layout-locked');
          el.removeAttribute('data-fw-si-layout-prev-dis');
        }
      } else {
        if (el.getAttribute('data-fw-si-layout-locked') !== '1') {
          el.setAttribute('data-fw-si-layout-prev-dis', el.disabled ? '1' : '0');
          el.setAttribute('data-fw-si-layout-locked', '1');
        }
        el.disabled = true;
      }
    }
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', fwSiSyncSerpLayoutRowsAttr);
  } else {
    fwSiSyncSerpLayoutRowsAttr();
  }
  document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || !t.name) {
      return;
    }
    if (t.name === 'fw_si_search_result_source' || t.name === 'fw_si_serp_template') {
      fwSiSyncSerpLayoutRowsAttr();
    }
  });
  window.fwSiSyncSerpLayoutRowsAttr = fwSiSyncSerpLayoutRowsAttr;
})();

// ==============================
// 4.11: Hide Search Presentation row and auto-open SERP when disabled
// ==============================
(function () {
  var wrapper = document.querySelector('.fw-si-admin');
  if (!wrapper) return;
  
  var isDisabled = wrapper.getAttribute('data-search-disabled') === '1';
  if (isDisabled) {
  // Hide the entire table row containing Search Presentation
  var searchPresentationDiv = document.getElementById('fw-si-search-presentation');
  if (searchPresentationDiv) {
    var parentTr = searchPresentationDiv.closest('tr');
    if (parentTr) {
      parentTr.style.display = 'none';
    }
  }
  
  // Auto-open to SERP > Layout tab when FunnelWon is disabled
  // 1. Open the Lock drawer
  var lockDrawer = document.getElementById('lock-drawer');
  if (lockDrawer) {
    lockDrawer.classList.add('is-open');
    // Update the edge button aria state
    var edgeBtn = lockDrawer.querySelector('.fw-drawer-edge');
    if (edgeBtn) {
      edgeBtn.setAttribute('aria-expanded', 'true');
    }
  }
  
  // 2. The drawer body visibility is handled by CSS (.fw-drawer.is-open .fw-drawer-body)
  
  // 3. Switch to SERP tab in lock drawer
  var lockDrawerTabs = document.getElementById('lock-drawer-tabs');
  if (lockDrawerTabs) {
    // Deactivate all tabs
    var tabs = lockDrawerTabs.querySelectorAll('.nav-tab');
    for (var i = 0; i < tabs.length; i++) {
      tabs[i].classList.remove('nav-tab-active');
    }
    // Activate SERP tab
    var serpTab = lockDrawerTabs.querySelector('.nav-tab[data-subtab="lock-serp"]');
    if (serpTab) {
      serpTab.classList.add('nav-tab-active');
    }
  }
  
  // 4. Hide all lock drawer panels, show only lock-serp
  var lockPanels = document.querySelectorAll('.fw-drawer-body > .fw-si-subtab-panel');
  for (var j = 0; j < lockPanels.length; j++) {
    var subtab = lockPanels[j].getAttribute('data-subtab');
    if (subtab === 'lock-serp') {
      lockPanels[j].style.display = 'block';
    } else {
      lockPanels[j].style.display = 'none';
    }
  }
  
  // 5. Switch to Layout subtab within SERP (where re-enable controls live)
  var serpSubtabs = document.getElementById('serp-subtabs');
  if (serpSubtabs) {
    // Deactivate all SERP subtabs
    var serpTabs = serpSubtabs.querySelectorAll('.nav-tab');
    for (var k = 0; k < serpTabs.length; k++) {
      serpTabs[k].classList.remove('nav-tab-active');
    }
    // Activate Layout tab
    var layoutTab = serpSubtabs.querySelector('.nav-tab[data-subtab="serp-layout"]');
    if (layoutTab) {
      layoutTab.classList.add('nav-tab-active');
    }
  }
  
  // 6. Hide all SERP subtab panels, show only serp-layout (Layout)
  var serpPanelContainer = document.querySelector('[data-subtab="lock-serp"]');
  if (serpPanelContainer) {
    var serpPanels = serpPanelContainer.querySelectorAll('.fw-si-subtab-panel');
    for (var l = 0; l < serpPanels.length; l++) {
      var serpSubtab = serpPanels[l].getAttribute('data-subtab');
      if (serpSubtab === 'serp-layout') {
        serpPanels[l].style.display = 'block';
      } else {
        serpPanels[l].style.display = 'none';
      }
    }
  }

    if (typeof window.fwSiWpSearchSyncAll === 'function') {
      window.fwSiWpSearchSyncAll();
    }
  } // end if (isDisabled) — analytics below must run when search is enabled

  // ==============================
  // ANALYTICS TAB: fetch and render stats (always register; not gated on search disabled)
  // ==============================
  function fwSiAnalyticsLeaveHourSubtab(panelEl) {
    var hourTab = panelEl.querySelector('.fw-si-analytics-hour-tab');
    if (!hourTab || !hourTab.classList.contains('nav-tab-active')) return;
    var topLink = panelEl.querySelector('.fw-si-analytics-subtab-link[data-fw-analytics-view="top"]');
    if (!topLink) return;
    var tabs = panelEl.querySelectorAll('.fw-si-analytics-subtab-link');
    for (var ti = 0; ti < tabs.length; ti++) {
      tabs[ti].classList.remove('nav-tab-active');
      tabs[ti].setAttribute('aria-selected', 'false');
    }
    topLink.classList.add('nav-tab-active');
    topLink.setAttribute('aria-selected', 'true');
    var subpanels = panelEl.querySelectorAll('.fw-si-analytics-subpanel');
    for (var si = 0; si < subpanels.length; si++) {
      var sp = subpanels[si];
      sp.style.display = sp.getAttribute('data-fw-analytics-view') === 'top' ? 'block' : 'none';
    }
  }

  function fwSiAnalyticsSetHourTabVisible(panelEl, range, hourHas) {
    var hourTab = panelEl.querySelector('.fw-si-analytics-hour-tab');
    if (!hourTab) return;
    var show = range === 'today' && hourHas;
    if (!show) {
      fwSiAnalyticsLeaveHourSubtab(panelEl);
      hourTab.style.display = 'none';
    } else {
      hourTab.style.removeProperty('display');
    }
  }

  function fwSiAnalyticsPad2z(n) {
    return (n < 10 ? '0' : '') + String(n);
  }

  /** Local hour bucket h (0–23): label "h-(h+1)" e.g. 0-1 … 23-24. */
  function fwSiAnalyticsHourBucketLabel(h) {
    return String(h) + '-' + String(h + 1);
  }

  function fwSiAnalyticsHourBucketTooltip(h) {
    return 'Local time ' + fwSiAnalyticsPad2z(h) + ':00–' + fwSiAnalyticsPad2z(h) + ':59';
  }

  /** Sum each block of 4 consecutive hours (6 blocks / day). */
  function fwSiAnalyticsMergeHourlyFourHour(searches24) {
    var out = [0, 0, 0, 0, 0, 0];
    for (var b = 0; b < 6; b++) {
      var sum = 0;
      for (var h = b * 4; h < b * 4 + 4; h++) {
        sum += searches24[h] || 0;
      }
      out[b] = sum;
    }
    return out;
  }

  /** Sum each block of 3 consecutive hours (8 blocks / day): 0-3, 3-6, … 21-24. */
  function fwSiAnalyticsMergeHourlyThreeHour(searches24) {
    var out = [0, 0, 0, 0, 0, 0, 0, 0];
    for (var b3 = 0; b3 < 8; b3++) {
      var sum3 = 0;
      for (var h3 = b3 * 3; h3 < b3 * 3 + 3; h3++) {
        sum3 += searches24[h3] || 0;
      }
      out[b3] = sum3;
    }
    return out;
  }

  /**
   * Usable analytics column width (below admin menu), not full window — same as hourly breakpoint root.
   */
  function fwSiAnalyticsGetHourlyContentWidthPx(panelEl) {
    var root = panelEl.querySelector('.fw-si-analytics-tables') || panelEl.querySelector('.fw-si-analytics-content');
    if (root && root.getBoundingClientRect) {
      var rw = root.getBoundingClientRect().width;
      if (rw > 0) {
        return rw;
      }
    }
    if (typeof window.innerWidth === 'number') {
      return window.innerWidth;
    }
    return 1260;
  }

  /**
   * Three column layouts by content width (px). Tune FULL24_MIN_PX / MERGE4_AT_PX after visual check.
   * - full: 24 one-hour columns (0-1 … 23-24)
   * - merge3: eight 3-hour bands (0-3 … 21-24)
   * - merge4: six 4-hour bands (0-4 … 20-24)
   */
  function fwSiAnalyticsGetHourlyLayoutMode(panelEl) {
    var FULL24_MIN_PX = 1260;
    var MERGE4_AT_PX = 1000;
    var w = fwSiAnalyticsGetHourlyContentWidthPx(panelEl);
    if (w > FULL24_MIN_PX) {
      return 'full';
    }
    if (w > MERGE4_AT_PX) {
      return 'merge3';
    }
    return 'merge4';
  }

  function fwSiAnalyticsBuildHourTable(panelEl, searchesByLocalHour) {
    var hourHeadRow = panelEl.querySelector('.fw-si-analytics-hour-head-row');
    var hourCountRow = panelEl.querySelector('.fw-si-analytics-hour-count-row');
    if (!hourHeadRow || !hourCountRow || !Array.isArray(searchesByLocalHour) || searchesByLocalHour.length !== 24) {
      return;
    }
    var hourTotal = 0;
    for (var ht = 0; ht < 24; ht++) {
      hourTotal += searchesByLocalHour[ht] || 0;
    }
    var hourSearchesLbl = panelEl.getAttribute('data-analytics-hourly-searches-label') || 'Searches:';
    var hourMode = fwSiAnalyticsGetHourlyLayoutMode(panelEl);
    hourHeadRow.innerHTML = '';
    hourCountRow.innerHTML = '';
    var timeRowLabel = document.createElement('th');
    timeRowLabel.setAttribute('scope', 'row');
    timeRowLabel.className = 'fw-si-analytics-hour-row-label';
    timeRowLabel.innerHTML = '<strong>' + fwSiData.i18nMilitaryTime + '</strong>';
    hourHeadRow.appendChild(timeRowLabel);
    var searchesRowLabel = document.createElement('th');
    searchesRowLabel.setAttribute('scope', 'row');
    searchesRowLabel.className = 'fw-si-analytics-hour-row-label';
    searchesRowLabel.innerHTML = '<strong>' + String(hourTotal) + ' ' + hourSearchesLbl + '</strong>';
    hourCountRow.appendChild(searchesRowLabel);
    if (hourMode === 'merge4') {
      var merged = fwSiAnalyticsMergeHourlyFourHour(searchesByLocalHour);
      for (var bi = 0; bi < 6; bi++) {
        var h0 = bi * 4;
        var hEnd = h0 + 4;
        var htdTime = document.createElement('td');
        htdTime.textContent = String(h0) + '-' + String(hEnd);
        htdTime.setAttribute(
          'title',
          'Local time ' + fwSiAnalyticsPad2z(h0) + ':00–' + fwSiAnalyticsPad2z(hEnd) + ':00 (sum of four hour buckets)'
        );
        htdTime.className = 'fw-si-analytics-hour-num';
        hourHeadRow.appendChild(htdTime);
        var htd = document.createElement('td');
        htd.className = 'fw-si-analytics-hour-num';
        htd.textContent = String(merged[bi]);
        hourCountRow.appendChild(htd);
      }
    } else if (hourMode === 'merge3') {
      var merged3 = fwSiAnalyticsMergeHourlyThreeHour(searchesByLocalHour);
      for (var bj = 0; bj < 8; bj++) {
        var h0m = bj * 3;
        var hEndm = h0m + 3;
        var htdTm = document.createElement('td');
        htdTm.textContent = String(h0m) + '-' + String(hEndm);
        htdTm.setAttribute(
          'title',
          'Local time ' + fwSiAnalyticsPad2z(h0m) + ':00–' + fwSiAnalyticsPad2z(hEndm) + ':00 (sum of three hour buckets)'
        );
        htdTm.className = 'fw-si-analytics-hour-num';
        hourHeadRow.appendChild(htdTm);
        var htdM = document.createElement('td');
        htdM.className = 'fw-si-analytics-hour-num';
        htdM.textContent = String(merged3[bj]);
        hourCountRow.appendChild(htdM);
      }
    } else {
      for (var hh = 0; hh < 24; hh++) {
        var htdTimeW = document.createElement('td');
        htdTimeW.textContent = fwSiAnalyticsHourBucketLabel(hh);
        htdTimeW.setAttribute('title', fwSiAnalyticsHourBucketTooltip(hh));
        htdTimeW.className = 'fw-si-analytics-hour-num';
        hourHeadRow.appendChild(htdTimeW);
        var htdW = document.createElement('td');
        htdW.className = 'fw-si-analytics-hour-num';
        htdW.textContent = String(searchesByLocalHour[hh] || 0);
        hourCountRow.appendChild(htdW);
      }
    }
  }

  var fwSiAnalyticsHourlyResizeTimer = null;
  function fwSiAnalyticsRefreshStoredHourlyTables() {
    var panels = document.querySelectorAll('.fw-si-analytics-panel[data-fw-hourly-json]');
    for (var pi = 0; pi < panels.length; pi++) {
      try {
        var raw = panels[pi].getAttribute('data-fw-hourly-json');
        if (!raw) continue;
        var arr = JSON.parse(raw);
        if (Array.isArray(arr) && arr.length === 24) {
          fwSiAnalyticsBuildHourTable(panels[pi], arr);
        }
      } catch (err) {}
    }
  }

  function fwSiAnalyticsOnViewportHourly() {
    if (fwSiAnalyticsHourlyResizeTimer) {
      clearTimeout(fwSiAnalyticsHourlyResizeTimer);
    }
    fwSiAnalyticsHourlyResizeTimer = setTimeout(fwSiAnalyticsRefreshStoredHourlyTables, 150);
  }

  /** Footer row: leading th (optional colspan) + numeric cells. */
  function fwSiAnalyticsAppendTotalsRow(tbody, leadColspan, labelText, cellTexts) {
    if (!tbody || !labelText) return;
    var cs = typeof leadColspan === 'number' && leadColspan > 1 ? leadColspan : 1;
    var tr = document.createElement('tr');
    tr.className = 'fw-si-analytics-totals-row';
    var th = document.createElement('th');
    th.className = 'fw-si-analytics-totals-label';
    th.setAttribute('scope', 'row');
    if (cs > 1) {
      th.setAttribute('colspan', String(cs));
    }
    th.appendChild(document.createTextNode(labelText));
    tr.appendChild(th);
    var texts = cellTexts || [];
    for (var xi = 0; xi < texts.length; xi++) {
      var tdx = document.createElement('td');
      tdx.appendChild(document.createTextNode(String(texts[xi])));
      tr.appendChild(tdx);
    }
    tbody.appendChild(tr);
  }

  function fwSiAnalyticsCtrPercent(sumClicks, sumSearches) {
    if (!sumSearches || sumSearches <= 0) {
      return '0%';
    }
    var p = (sumClicks * 100) / sumSearches;
    return (Math.round(p * 10) / 10) + '%';
  }

  function fwSiEscCell(s) {
    if (!s) return '';
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
  }

  var FW_SI_ANALYTICS_PER_PAGE_ALL = 0;
  var FW_SI_ANALYTICS_PER_PAGE_DEFAULT = 10;
  var FW_SI_ANALYTICS_PER_PAGE_OPTIONS = [10, 25, 50, 100, FW_SI_ANALYTICS_PER_PAGE_ALL];

  function fwSiAnalyticsGetPager(panelEl, tableKey) {
    if (!panelEl.fwSiAnalyticsPager) {
      panelEl.fwSiAnalyticsPager = {};
    }
    if (!panelEl.fwSiAnalyticsPager[tableKey]) {
      panelEl.fwSiAnalyticsPager[tableKey] = { page: 1, perPage: FW_SI_ANALYTICS_PER_PAGE_DEFAULT };
    }
    return panelEl.fwSiAnalyticsPager[tableKey];
  }

  function fwSiAnalyticsSlice(arr, page, perPage) {
    var total = Array.isArray(arr) ? arr.length : 0;
    var pp = perPage;
    if (typeof pp !== 'number' || pp !== pp || pp === Infinity) {
      pp = FW_SI_ANALYTICS_PER_PAGE_DEFAULT;
    }
    if (!pp || pp <= 0) {
      return { rows: arr || [], total: total, totalPages: 1, page: 1 };
    }
    var totalPages = Math.max(1, Math.ceil(total / pp));
    var p = page;
    if (typeof p !== 'number' || p !== p || p === Infinity) {
      p = 1;
    }
    p = Math.floor(p);
    if (p < 1) p = 1;
    if (p > totalPages) p = totalPages;
    var start = (p - 1) * pp;
    if (start !== start || start < 0) {
      start = 0;
    }
    var rows = (arr || []).slice(start, start + pp);
    return { rows: rows, total: total, totalPages: totalPages, page: p };
  }

  function fwSiAnalyticsFormatShowingRowsLabel(panelEl, showing, total) {
    var tpl = panelEl.getAttribute('data-i18n-analytics-rows') || '%1$d of %2$d rows';
    return tpl.replace('%1$d', String(showing)).replace('%2$d', String(total));
  }

  function fwSiAnalyticsFormatPageOf(panelEl, p, totalPages) {
    var tpl = panelEl.getAttribute('data-i18n-analytics-page-of') || 'Page %1$d of %2$d';
    return tpl.replace('%1$d', String(p)).replace('%2$d', String(totalPages));
  }

  function fwSiAnalyticsBuildTableMetaBar(panelEl, tableKey, sliceInfo, idSuffix) {
    var pg = fwSiAnalyticsGetPager(panelEl, tableKey);
    var total = sliceInfo.total;
    var totalPages = sliceInfo.totalPages;
    var page = sliceInfo.page;
    var perPage = pg.perPage;
    var rowsArr = sliceInfo.rows;
    var showing = rowsArr && rowsArr.length ? rowsArr.length : 0;
    var prevL = panelEl.getAttribute('data-i18n-analytics-previous') || 'Previous';
    var nextL = panelEl.getAttribute('data-i18n-analytics-next') || 'Next';
    var perPageL = panelEl.getAttribute('data-i18n-analytics-per-page') || 'Results Per Page:';
    var allL = panelEl.getAttribute('data-i18n-analytics-all') || 'All';

    var metaOuter = document.createElement('div');
    metaOuter.className = 'fw-si-serp-results-meta fw-si-analytics-results-meta';

    var countP = document.createElement('p');
    countP.className = 'fw-si-serp-result-count';
    countP.textContent = fwSiAnalyticsFormatShowingRowsLabel(panelEl, showing, total);
    metaOuter.appendChild(countP);

    if (totalPages > 1) {
      var sep = document.createElement('span');
      sep.className = 'fw-si-serp-results-meta-sep';
      sep.setAttribute('aria-hidden', 'true');
      sep.textContent = '-';
      metaOuter.appendChild(sep);

      var nav = document.createElement('nav');
      nav.className = 'fw-si-serp-pagination fw-si-serp-pagination--inline';
      nav.setAttribute('aria-label', fwSiData.i18nPagination);

      if (page > 1) {
        var aPrev = document.createElement('a');
        aPrev.href = '#';
        aPrev.className = 'fw-si-serp-pagination__link fw-si-analytics-page-link';
        aPrev.setAttribute('data-fw-analytics-page-table', tableKey);
        aPrev.setAttribute('data-fw-analytics-page', String(page - 1));
        aPrev.textContent = prevL;
        nav.appendChild(aPrev);
      }

      var st = document.createElement('span');
      st.className = 'fw-si-serp-pagination__status';
      st.textContent = fwSiAnalyticsFormatPageOf(panelEl, page, totalPages);
      nav.appendChild(st);

      if (page < totalPages) {
        var aNext = document.createElement('a');
        aNext.href = '#';
        aNext.className = 'fw-si-serp-pagination__link fw-si-analytics-page-link';
        aNext.setAttribute('data-fw-analytics-page-table', tableKey);
        aNext.setAttribute('data-fw-analytics-page', String(page + 1));
        aNext.textContent = nextL;
        nav.appendChild(aNext);
      }

      metaOuter.appendChild(nav);
    }

    var minOpt = FW_SI_ANALYTICS_PER_PAGE_OPTIONS[0];
    if (total > minOpt) {
      var form = document.createElement('div');
      form.className = 'fw-si-serp-per-page-form fw-si-analytics-per-page-wrap';

      var selId = 'fw-si-analytics-per-' + String(tableKey).replace(/[^a-z0-9_-]/gi, '-') + '-' + idSuffix;
      var lab = document.createElement('label');
      lab.setAttribute('for', selId);
      lab.textContent = perPageL;

      var sel = document.createElement('select');
      sel.id = selId;
      sel.className = 'fw-si-analytics-per-page-select';
      sel.setAttribute('data-fw-analytics-page-table', tableKey);

      for (var oi = 0; oi < FW_SI_ANALYTICS_PER_PAGE_OPTIONS.length; oi++) {
        var opt = FW_SI_ANALYTICS_PER_PAGE_OPTIONS[oi];
        var op = document.createElement('option');
        op.value = String(opt);
        op.textContent = opt === FW_SI_ANALYTICS_PER_PAGE_ALL ? allL : String(opt);
        if (perPage === opt) {
          op.selected = true;
        }
        sel.appendChild(op);
      }

      form.appendChild(lab);
      form.appendChild(sel);
      metaOuter.appendChild(form);
    }

    return metaOuter;
  }

  function fwSiAnalyticsSubpanelViewForTableKey(tableKey) {
    if (tableKey === 'top_searches' || tableKey === 'top_searches_smart404') {
      return 'top';
    }
    if (tableKey === 'zero_result_queries') {
      return 'zero';
    }
    if (tableKey === 'ctr_by_url' || tableKey === 'ctr_by_url_smart404') {
      return 'ctr';
    }
    return '';
  }

  function fwSiAnalyticsFindAnalyticsTable(panelEl, tableKey) {
    var view = fwSiAnalyticsSubpanelViewForTableKey(tableKey);
    if (view) {
      var sub = panelEl.querySelector('.fw-si-analytics-subpanel[data-fw-analytics-view="' + view + '"]');
      if (sub) {
        var scoped = sub.querySelector('.fw-si-analytics-table[data-table="' + tableKey + '"]');
        if (scoped) {
          return scoped;
        }
      }
    }
    return panelEl.querySelector('.fw-si-analytics-table[data-table="' + tableKey + '"]');
  }

  function fwSiAnalyticsFindTableTbody(panelEl, tableKey) {
    var tbl = fwSiAnalyticsFindAnalyticsTable(panelEl, tableKey);
    return tbl && tbl.querySelector ? tbl.querySelector('tbody') : null;
  }

  function fwSiAnalyticsRenderTableMeta(panelEl, tableKey, sliceInfo) {
    var table = fwSiAnalyticsFindAnalyticsTable(panelEl, tableKey);
    if (!table) return;
    var wrap = table.closest('.fw-si-analytics-datatable');
    if (!wrap) return;
    var metaEls = wrap.querySelectorAll('.fw-si-analytics-table-meta');
    if (!metaEls || metaEls.length < 1) return;
    var mi;
    var total = sliceInfo.total;
    for (mi = 0; mi < metaEls.length; mi++) {
      metaEls[mi].innerHTML = '';
    }
    if (total < 1) {
      return;
    }
    var barTop = fwSiAnalyticsBuildTableMetaBar(panelEl, tableKey, sliceInfo, 'top');
    metaEls[0].appendChild(barTop);
    if (metaEls.length > 1) {
      metaEls[1].appendChild(fwSiAnalyticsBuildTableMetaBar(panelEl, tableKey, sliceInfo, 'btm'));
    }
  }

  function fwSiAnalyticsRenderOneTable(panelEl, tableKey) {
    var cache = panelEl.fwSiAnalyticsCache;
    if (!cache || !cache.d) return;
    var d = cache.d;
    var agg = cache.agg;
    var totalsWord = cache.totalsWord;
    var arr = [];
    if (tableKey === 'top_searches_smart404' || tableKey === 'top_searches') {
      arr = Array.isArray(d.top_searches) ? d.top_searches : [];
    } else if (tableKey === 'recovered_result_queries') {
      arr = Array.isArray(d.recovered_result_queries) ? d.recovered_result_queries : [];
    } else if (tableKey === 'zero_result_queries') {
      arr = Array.isArray(d.zero_result_queries) ? d.zero_result_queries : [];
    } else if (tableKey === 'ctr_by_url_smart404' || tableKey === 'ctr_by_url') {
      arr = Array.isArray(d.ctr_by_url) ? d.ctr_by_url : [];
    }
    var tbody = fwSiAnalyticsFindTableTbody(panelEl, tableKey);
    if (!tbody) return;
    var pg = fwSiAnalyticsGetPager(panelEl, tableKey);
    var sliceInfo = fwSiAnalyticsSlice(arr, pg.page, pg.perPage);
    pg.page = sliceInfo.page;
    tbody.innerHTML = '';

    var i;
    var ri;
    var sumRowS;
    var sumRowC;
    var sumRowZ;
    var sumRecW;
    var sumZeroC;

    if (tableKey === 'top_searches_smart404') {
      sumRowS = 0;
      sumRowC = 0;
      var sumTopS404R = 0;
      for (i = 0; i < sliceInfo.rows.length; i++) {
        var row0 = sliceInfo.rows[i];
        var bp0 = row0.broken_path ? String(row0.broken_path) : '';
        var rec0 = typeof row0.recovered === 'number' ? row0.recovered : Math.max(0, (row0.searches || 0) - (row0.zeros || 0));
        var s0 = row0.searches || 0;
        sumRowS += s0;
        sumRowC += row0.clicks || 0;
        sumTopS404R += rec0;
        var recPct0 = fwSiAnalyticsCtrPercent(rec0, s0);
        var tr0 = document.createElement('tr');
        tr0.innerHTML = '<td style="word-break:break-all;max-width:280px;">' + fwSiEscCell(bp0) + '</td><td>' + fwSiEscCell(row0.query) + '</td><td>' + s0 + '</td><td>' + (row0.clicks || 0) + '</td><td>' + rec0 + '</td><td>' + recPct0 + '</td>';
        tbody.appendChild(tr0);
      }
      var topS404AggS = agg && typeof agg.searches === 'number' ? agg.searches : sumRowS;
      var topS404AggR = agg && typeof agg.recovered === 'number' ? agg.recovered : sumTopS404R;
      fwSiAnalyticsAppendTotalsRow(tbody, 2, totalsWord, [
        topS404AggS,
        agg && typeof agg.clicks === 'number' ? agg.clicks : sumRowC,
        topS404AggR,
        fwSiAnalyticsCtrPercent(topS404AggR, topS404AggS)
      ]);
    } else if (tableKey === 'top_searches') {
      var showCarts = panelEl.getAttribute('data-woo') === '1';
      var sumRowK = 0;
      sumRowS = 0;
      sumRowC = 0;
      sumRowZ = 0;
      for (i = 0; i < sliceInfo.rows.length; i++) {
        var row = sliceInfo.rows[i];
        sumRowS += row.searches || 0;
        sumRowC += row.clicks || 0;
        sumRowZ += row.zeros || 0;
        sumRowK += row.carts || 0;
        var tr = document.createElement('tr');
        var cartCell = showCarts ? '<td>' + (row.carts || 0) + ' (' + fwSiAnalyticsCtrPercent(row.carts || 0, row.searches || 0) + ')</td>' : '';
        tr.innerHTML = '<td>' + fwSiEscCell(row.query) + '</td><td>' + (row.searches || 0) + '</td><td>' + (row.clicks || 0) + '</td><td>' + (row.zeros || 0) + '</td>' + cartCell;
        tbody.appendChild(tr);
      }
      var topAggS = agg && typeof agg.searches === 'number' ? agg.searches : sumRowS;
      var topTotals = [
        topAggS,
        agg && typeof agg.clicks === 'number' ? agg.clicks : sumRowC,
        agg && typeof agg.zeros === 'number' ? agg.zeros : sumRowZ
      ];
      if (showCarts) {
        var topAggK = agg && typeof agg.carts === 'number' ? agg.carts : sumRowK;
        topTotals.push(topAggK + ' (' + fwSiAnalyticsCtrPercent(topAggK, topAggS) + ')');
      }
      fwSiAnalyticsAppendTotalsRow(tbody, 1, totalsWord, topTotals);
    } else if (tableKey === 'recovered_result_queries') {
      sumRecW = 0;
      sumRowS = 0;
      for (ri = 0; ri < sliceInfo.rows.length; ri++) {
        var r = sliceInfo.rows[ri];
        sumRecW += r.recovered_count || 0;
        sumRowS += r.searches || 0;
        var rtr = document.createElement('tr');
        rtr.innerHTML = '<td style="word-break:break-all;max-width:280px;">' + fwSiEscCell(r.broken_path) + '</td><td>' + fwSiEscCell(r.query) + '</td><td>' + (r.recovered_count || 0) + '</td><td>' + (r.searches || 0) + '</td>';
        tbody.appendChild(rtr);
      }
      fwSiAnalyticsAppendTotalsRow(tbody, 2, totalsWord, [
        agg && typeof agg.recovered === 'number' ? agg.recovered : sumRecW,
        agg && typeof agg.recovered_queries_searches === 'number' ? agg.recovered_queries_searches : sumRowS
      ]);
    } else if (tableKey === 'zero_result_queries') {
      sumZeroC = 0;
      sumRowS = 0;
      for (i = 0; i < sliceInfo.rows.length; i++) {
        var z = sliceInfo.rows[i];
        sumZeroC += z.zero_count || 0;
        sumRowS += z.searches || 0;
        var ztr = document.createElement('tr');
        ztr.innerHTML = '<td>' + fwSiEscCell(z.query) + '</td><td>' + (z.zero_count || 0) + '</td><td>' + (z.searches || 0) + '</td>';
        tbody.appendChild(ztr);
      }
      fwSiAnalyticsAppendTotalsRow(tbody, 1, totalsWord, [
        agg && typeof agg.zeros === 'number' ? agg.zeros : sumZeroC,
        agg && typeof agg.zero_queries_searches === 'number' ? agg.zero_queries_searches : sumRowS
      ]);
    } else if (tableKey === 'ctr_by_url_smart404') {
      sumRowS = 0;
      sumRowC = 0;
      for (i = 0; i < sliceInfo.rows.length; i++) {
        var cs = sliceInfo.rows[i];
        var ctrs = typeof cs.ctr === 'number' ? cs.ctr : 0;
        sumRowS += cs.searches || 0;
        sumRowC += cs.clicks || 0;
        var us = cs.click_url ? String(cs.click_url) : '';
        if (!us) {
          us = '\u2014';
        } else {
          us = us.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
        }
        var rec404 = typeof cs.recovered === 'number' ? cs.recovered : 0;
        var recPct404 = fwSiAnalyticsCtrPercent(rec404, cs.searches || 0);
        var ctrtrs = document.createElement('tr');
        ctrtrs.innerHTML = '<td style="word-break:break-all;max-width:200px;">' + fwSiEscCell(cs.broken_path) + '</td><td>' + fwSiEscCell(cs.query) + '</td><td style="word-break:break-all;max-width:280px;">' + us + '</td><td>' + (cs.searches || 0) + '</td><td>' + (cs.clicks || 0) + '</td><td>' + ctrs + '%</td><td>' + recPct404 + '</td>';
        tbody.appendChild(ctrtrs);
      }
      var ctrS404S = agg && typeof agg.searches === 'number' ? agg.searches : sumRowS;
      var ctrS404C = agg && typeof agg.clicks === 'number' ? agg.clicks : sumRowC;
      var ctrS404R = agg && typeof agg.recovered === 'number' ? agg.recovered : 0;
      fwSiAnalyticsAppendTotalsRow(tbody, 3, totalsWord, [ctrS404S, ctrS404C, fwSiAnalyticsCtrPercent(ctrS404C, ctrS404S), fwSiAnalyticsCtrPercent(ctrS404R, ctrS404S)]);
    } else if (tableKey === 'ctr_by_url') {
      sumRowS = 0;
      sumRowC = 0;
      for (i = 0; i < sliceInfo.rows.length; i++) {
        var c = sliceInfo.rows[i];
        var ctr = typeof c.ctr === 'number' ? c.ctr : 0;
        sumRowS += c.searches || 0;
        sumRowC += c.clicks || 0;
        var u = c.click_url ? String(c.click_url) : '';
        u = u.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
        var ctrtr = document.createElement('tr');
        ctrtr.innerHTML = '<td>' + fwSiEscCell(c.query) + '</td><td style="word-break:break-all;max-width:360px;">' + u + '</td><td>' + (c.searches || 0) + '</td><td>' + (c.clicks || 0) + '</td><td>' + ctr + '%</td>';
        tbody.appendChild(ctrtr);
      }
      var ctrGS = agg && typeof agg.searches === 'number' ? agg.searches : sumRowS;
      var ctrGC = agg && typeof agg.clicks === 'number' ? agg.clicks : sumRowC;
      fwSiAnalyticsAppendTotalsRow(tbody, 2, totalsWord, [ctrGS, ctrGC, fwSiAnalyticsCtrPercent(ctrGC, ctrGS)]);
    }

    fwSiAnalyticsRenderTableMeta(panelEl, tableKey, sliceInfo);
  }

  function fwSiAnalyticsRenderSummary(panelEl, d) {
    var box = panelEl.querySelector('.fw-si-analytics-summary');
    if (!box) return;
    if (!d) {
      box.style.display = 'none';
      return;
    }
    var agg = d.aggregate_totals || {};
    var live = d.live_summary && typeof d.live_summary === 'object' && !Array.isArray(d.live_summary) ? d.live_summary : null;
    var searches = parseInt(agg.searches, 10) || 0;
    var carts = parseInt(agg.carts, 10) || 0;
    var sessions = live ? (parseInt(live.sessions, 10) || 0) : 0;
    var serp = d.serp_breakdown && typeof d.serp_breakdown === 'object' && !Array.isArray(d.serp_breakdown) ? d.serp_breakdown : null;
    var serpEnter = serp ? (parseInt(serp.enter, 10) || 0) : 0;
    var serpTyped = serp ? (parseInt(serp.typed, 10) || 0) : 0;
    var values = {
      searches: String(searches),
      serp_enter: serp ? serpEnter + ' (' + fwSiAnalyticsCtrPercent(serpEnter, serpEnter + serpTyped) + ')' : null,
      serp_typed: serp ? serpTyped + ' (' + fwSiAnalyticsCtrPercent(serpTyped, serpEnter + serpTyped) + ')' : null,
      live_sessions: live ? String(sessions) : null,
      dropdown_rate: live ? fwSiAnalyticsCtrPercent(parseInt(live.dropdown_clicks, 10) || 0, sessions) : null,
      to_results: live ? (parseInt(live.to_results_page, 10) || 0) + ' (' + fwSiAnalyticsCtrPercent(parseInt(live.to_results_page, 10) || 0, sessions) + ')' : null,
      carts: carts + ' (' + fwSiAnalyticsCtrPercent(carts, searches) + ')'
    };
    var cards = box.querySelectorAll('.fw-si-analytics-summary__card');
    for (var ci = 0; ci < cards.length; ci++) {
      var key = cards[ci].getAttribute('data-summary');
      var val = Object.prototype.hasOwnProperty.call(values, key) ? values[key] : null;
      cards[ci].style.display = val === null ? 'none' : '';
      var valEl = cards[ci].querySelector('.fw-si-analytics-summary__value');
      if (valEl && val !== null) valEl.textContent = val;
    }
    box.style.display = 'flex';
  }

  function fwSiAnalyticsRenderAllDataTables(panelEl) {
    var cache = panelEl.fwSiAnalyticsCache;
    if (!cache) return;
    if (cache.smart404Only) {
      fwSiAnalyticsRenderOneTable(panelEl, 'top_searches_smart404');
      fwSiAnalyticsRenderOneTable(panelEl, 'ctr_by_url_smart404');
    } else {
      fwSiAnalyticsRenderOneTable(panelEl, 'top_searches');
      fwSiAnalyticsRenderOneTable(panelEl, 'zero_result_queries');
      fwSiAnalyticsRenderOneTable(panelEl, 'ctr_by_url');
    }
  }

  function fwSiAnalyticsDependentFieldsetDisabled(panelEl) {
    var smart404Only = panelEl.getAttribute('data-smart404-only') === '1';
    if (!smart404Only) {
      var mainCb0 = panelEl.querySelector('input.fw-si-analytics-main-enable[type="checkbox"]');
      if (mainCb0 && !mainCb0.checked) return true;
    } else {
      var sfCb0 = panelEl.querySelector('input.fw-si-analytics-smart404-enable[type="checkbox"]');
      if (sfCb0 && !sfCb0.checked) return true;
    }
    var fdMain = panelEl.querySelector('fieldset.fw-si-analytics-main-dependent');
    if (fdMain && fdMain.disabled) return true;
    var fdSmart = panelEl.querySelector('fieldset.fw-si-analytics-smart404-dependent');
    if (fdSmart && fdSmart.disabled) return true;
    return false;
  }

  function fwSiAnalyticsSyncRecordingNotices(panelEl) {
    if (!panelEl) return;
    var smart404Only = panelEl.getAttribute('data-smart404-only') === '1';
    if (smart404Only) {
      var n404 = panelEl.querySelector('#fw-si-analytics-smart404-recording-notice');
      var sfCb = panelEl.querySelector('input.fw-si-analytics-smart404-enable[type="checkbox"]');
      if (n404 && sfCb) {
        n404.style.display = sfCb.checked ? 'none' : '';
      }
      return;
    }
    var nSearch = panelEl.querySelector('#fw-si-analytics-search-recording-notice');
    var mainCbN = panelEl.querySelector('input.fw-si-analytics-main-enable[type="checkbox"]');
    if (nSearch && mainCbN) {
      nSearch.style.display = mainCbN.checked ? 'none' : '';
    }
  }

  function fwSiAnalyticsSyncDependentFieldsets(panelEl) {
    var mainCb = panelEl.querySelector('input.fw-si-analytics-main-enable[type="checkbox"]');
    var mainFs = panelEl.querySelector('fieldset.fw-si-analytics-main-dependent');
    if (mainCb && mainFs) {
      var mainOff = !mainCb.checked;
      mainFs.disabled = mainOff;
      var mainSelects = mainFs.querySelectorAll('select');
      var mi;
      for (mi = 0; mi < mainSelects.length; mi++) {
        mainSelects[mi].disabled = mainOff;
      }
      var mainRanges = panelEl.querySelectorAll('button.fw-si-analytics-range');
      var mr;
      for (mr = 0; mr < mainRanges.length; mr++) {
        mainRanges[mr].disabled = mainOff;
      }
      var mainInc = panelEl.querySelector('select.fw-si-analytics-sources');
      if (mainInc) {
        mainInc.disabled = mainOff;
      }
    }
    var sfCb = panelEl.querySelector('input.fw-si-analytics-smart404-enable[type="checkbox"]');
    var sfFs = panelEl.querySelector('fieldset.fw-si-analytics-smart404-dependent');
    if (sfCb && sfFs) {
      var sfOff = !sfCb.checked;
      sfFs.disabled = sfOff;
      var sfSelects = sfFs.querySelectorAll('select');
      var sj;
      for (sj = 0; sj < sfSelects.length; sj++) {
        sfSelects[sj].disabled = sfOff;
      }
      var sfRanges = sfFs.querySelectorAll('button.fw-si-analytics-range');
      var sr;
      for (sr = 0; sr < sfRanges.length; sr++) {
        sfRanges[sr].disabled = sfOff;
      }
    }
    fwSiAnalyticsSyncRecordingNotices(panelEl);
  }

  function fwSiAnalyticsLoad(panelEl) {
    if (!panelEl || !panelEl.classList || !panelEl.classList.contains('fw-si-analytics-panel')) return;
    if (panelEl.getAttribute('data-analytics-disabled') === '1') return;
    if (fwSiAnalyticsDependentFieldsetDisabled(panelEl)) return;
    var nonce = panelEl.getAttribute('data-nonce');
    if (!nonce) return;
    var range = 'today';
    var rangeBtn = panelEl.querySelector('.fw-si-analytics-range.button-primary');
    if (rangeBtn) range = rangeBtn.getAttribute('data-range') || 'today';
    if (range !== 'today') {
      panelEl.removeAttribute('data-fw-hourly-json');
      fwSiAnalyticsSetHourTabVisible(panelEl, range, false);
    }
    var sourcesSel = panelEl.querySelector('select.fw-si-analytics-sources');
    var sourcesVal = sourcesSel ? sourcesSel.value : 'search_live';
    var smart404Only = panelEl.getAttribute('data-smart404-only') === '1';
    var url = ajaxurl + '?action=fw_si_analytics_fetch&nonce=' + encodeURIComponent(nonce) + '&range=' + encodeURIComponent(range);
    if (!smart404Only) url += '&sources=' + encodeURIComponent(sourcesVal);
    if (smart404Only) url += '&source=smart404';
    var loading = panelEl.querySelector('.fw-si-analytics-loading');
    var content = panelEl.querySelector('.fw-si-analytics-content');
    var noDataEl = panelEl.querySelector('.fw-si-analytics-no-data');
    if (loading) loading.style.display = 'block';
    var xhr = new XMLHttpRequest();
    xhr.open('GET', url, true);
    xhr.onreadystatechange = function () {
      if (xhr.readyState !== 4) return;
      if (loading) loading.style.display = 'none';
      var noDataEl = panelEl.querySelector('.fw-si-analytics-no-data');
      var ok = xhr.status >= 200 && xhr.status < 300;
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) {}
      if (!ok || !data || !data.success || !data.data) {
        if (content) content.style.display = 'block';
        if (noDataEl) noDataEl.style.display = 'block';
        panelEl.removeAttribute('data-fw-hourly-json');
        delete panelEl.fwSiAnalyticsCache;
        panelEl.fwSiAnalyticsPager = {};
        fwSiAnalyticsSetHourTabVisible(panelEl, range, false);
        fwSiAnalyticsRenderSummary(panelEl, null);
        return;
      }
      var d = data.data;
      var totalsWord = panelEl.getAttribute('data-label-totals') || 'Totals';
      var agg = d.aggregate_totals;
      var hasAny;
      if (smart404Only) {
        hasAny = (Array.isArray(d.top_searches) && d.top_searches.length > 0) || (Array.isArray(d.ctr_by_url) && d.ctr_by_url.length > 0);
      } else {
        hasAny = (Array.isArray(d.top_searches) && d.top_searches.length > 0) || (Array.isArray(d.zero_result_queries) && d.zero_result_queries.length > 0) || (Array.isArray(d.ctr_by_url) && d.ctr_by_url.length > 0);
      }
      if (noDataEl) noDataEl.style.display = hasAny ? 'none' : 'block';
      if (content) content.style.display = 'block';
      var hourHeadRow = panelEl.querySelector('.fw-si-analytics-hour-head-row');
      var hourCountRow = panelEl.querySelector('.fw-si-analytics-hour-count-row');
      var hourHas = false;
      if (range === 'today' && hourHeadRow && hourCountRow && Array.isArray(d.searches_by_local_hour) && d.searches_by_local_hour.length === 24) {
        for (var hx = 0; hx < 24; hx++) {
          if ((d.searches_by_local_hour[hx] || 0) > 0) {
            hourHas = true;
            break;
          }
        }
        hourHeadRow.innerHTML = '';
        hourCountRow.innerHTML = '';
        if (hourHas) {
          panelEl.setAttribute('data-fw-hourly-json', JSON.stringify(d.searches_by_local_hour));
          fwSiAnalyticsBuildHourTable(panelEl, d.searches_by_local_hour);
        } else {
          panelEl.removeAttribute('data-fw-hourly-json');
        }
      } else if (hourHeadRow && hourCountRow) {
        panelEl.removeAttribute('data-fw-hourly-json');
        hourHeadRow.innerHTML = '';
        hourCountRow.innerHTML = '';
      }
      fwSiAnalyticsSetHourTabVisible(panelEl, range, hourHas);
      panelEl.fwSiAnalyticsPager = {};
      panelEl.fwSiAnalyticsCache = {
        d: d,
        agg: agg,
        totalsWord: totalsWord,
        smart404Only: smart404Only
      };
      fwSiAnalyticsRenderSummary(panelEl, smart404Only ? null : d);
      fwSiAnalyticsRenderAllDataTables(panelEl);
    };
    xhr.send();
  }

  /**
   * True if this element or any ancestor up to <body> is not shown (display:none / visibility:hidden).
   * Do not rely only on the nearest .fw-si-subtab-panel inline style: nested Smart 404s Analytics can stay
   * display:block while the parent Smart 404s tab is hidden, which made MaybeLoad fetch the wrong panel first
   * and skip the main Analytics panel entirely.
   */
  function fwSiAnalyticsPanelChainHidden(el) {
    if (!el || el.nodeType !== 1) return true;
    var cur = el;
    while (cur && cur.nodeType === 1) {
      if (cur === document.body || cur === document.documentElement) break;
      if (typeof window.getComputedStyle === 'function') {
        try {
          var cs = window.getComputedStyle(cur);
          if (cs.display === 'none' || cs.visibility === 'hidden') {
            return true;
          }
        } catch (e) {}
      } else if (cur.style && cur.style.display === 'none') {
        return true;
      }
      cur = cur.parentElement;
    }
    return false;
  }

  function fwSiAnalyticsMaybeLoad() {
    var panels = document.querySelectorAll('.fw-si-analytics-panel');
    for (var i = 0; i < panels.length; i++) {
      var panel = panels[i];
      if (!document.body || !document.body.contains(panel)) {
        continue;
      }
      if (fwSiAnalyticsPanelChainHidden(panel)) {
        continue;
      }
      fwSiAnalyticsLoad(panel);
      break;
    }
  }

  document.addEventListener('click', function (e) {
    var tab = e.target && (e.target.classList && e.target.classList.contains('nav-tab') ? e.target : (e.target.closest ? e.target.closest('.nav-tab') : null));
    if (!tab || !tab.getAttribute) return;
    var subtab = tab.getAttribute('data-subtab');
    if (subtab === 'analytics' || subtab === 'smart-404-analytics') {
      setTimeout(fwSiAnalyticsMaybeLoad, 50);
    }
  });

  var analyticsPanels = document.querySelectorAll('.fw-si-analytics-panel');
  for (var ap = 0; ap < analyticsPanels.length; ap++) {
    (function (panel) {
      var rangeBtns = panel.querySelectorAll('.fw-si-analytics-range');
      for (var r = 0; r < rangeBtns.length; r++) {
        rangeBtns[r].addEventListener('click', function () {
          if (panel.getAttribute('data-analytics-disabled') === '1') return;
          var all = panel.querySelectorAll('.fw-si-analytics-range');
          for (var a = 0; a < all.length; a++) all[a].classList.remove('button-primary');
          this.classList.add('button-primary');
          fwSiAnalyticsLoad(panel);
        });
      }
      var sourcesSel = panel.querySelector('select.fw-si-analytics-sources');
      if (sourcesSel) {
        sourcesSel.addEventListener('change', function () {
          if (panel.getAttribute('data-analytics-disabled') === '1') return;
          fwSiAnalyticsLoad(panel);
        });
      }

      panel.addEventListener('change', function (e) {
        var sel = e.target;
        if (!sel || !sel.classList || !sel.classList.contains('fw-si-analytics-per-page-select')) return;
        if (!panel.contains(sel)) return;
        var tk = sel.getAttribute('data-fw-analytics-page-table');
        if (!tk) return;
        var v = parseInt(sel.value, 10);
        if (isNaN(v)) return;
        var st = fwSiAnalyticsGetPager(panel, tk);
        st.perPage = v;
        st.page = 1;
        fwSiAnalyticsRenderOneTable(panel, tk);
      });

      var todayRange = panel.querySelector('.fw-si-analytics-range[data-range="today"]');
      if (todayRange) todayRange.classList.add('button-primary');

      panel.addEventListener('click', function (e) {
        if (panel.getAttribute('data-analytics-disabled') === '1') return;
        var pageLink = e.target && fwSiClosest(e.target, '.fw-si-analytics-page-link');
        if (pageLink && panel.contains(pageLink)) {
          e.preventDefault();
          var tk = pageLink.getAttribute('data-fw-analytics-page-table');
          var np = parseInt(pageLink.getAttribute('data-fw-analytics-page'), 10);
          if (tk && !isNaN(np)) {
            var pst = fwSiAnalyticsGetPager(panel, tk);
            pst.page = np;
            fwSiAnalyticsRenderOneTable(panel, tk);
          }
          return;
        }
        var el = e.target;
        var link = null;
        if (el && el.classList && el.classList.contains('fw-si-analytics-subtab-link')) {
          link = el;
        } else if (el && el.closest) {
          link = el.closest('.fw-si-analytics-subtab-link');
        } else {
          link = fwSiClosest(el, '.fw-si-analytics-subtab-link');
        }
        if (!link || !panel.contains(link)) return;
        e.preventDefault();
        var view = link.getAttribute('data-fw-analytics-view');
        if (!view) return;
        var tabs = panel.querySelectorAll('.fw-si-analytics-subtab-link');
        for (var t = 0; t < tabs.length; t++) {
          tabs[t].classList.remove('nav-tab-active');
          tabs[t].setAttribute('aria-selected', 'false');
        }
        link.classList.add('nav-tab-active');
        link.setAttribute('aria-selected', 'true');
        var subpanels = panel.querySelectorAll('.fw-si-analytics-subpanel');
        for (var s = 0; s < subpanels.length; s++) {
          var sp = subpanels[s];
          sp.style.display = sp.getAttribute('data-fw-analytics-view') === view ? 'block' : 'none';
        }
        if (view === 'hour') {
          setTimeout(fwSiAnalyticsOnViewportHourly, 0);
        }
      });

      if (typeof ResizeObserver === 'function') {
        var fwSiATablesRoot = panel.querySelector('.fw-si-analytics-tables');
        if (fwSiATablesRoot) {
          var fwSiHourRo = new ResizeObserver(function () {
            fwSiAnalyticsOnViewportHourly();
          });
          fwSiHourRo.observe(fwSiATablesRoot);
        }
      }

      fwSiAnalyticsSyncDependentFieldsets(panel);
      panel.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.classList) return;
        if (t.classList.contains('fw-si-analytics-main-enable')) {
          fwSiAnalyticsSyncDependentFieldsets(panel);
          if (t.checked) {
            fwSiAnalyticsLoad(panel);
          }
          return;
        }
        if (t.classList.contains('fw-si-analytics-smart404-enable')) {
          fwSiAnalyticsSyncDependentFieldsets(panel);
          if (t.checked) {
            fwSiAnalyticsLoad(panel);
          }
        }
      });
    })(analyticsPanels[ap]);
  }

  if (typeof window.addEventListener === 'function') {
    window.addEventListener('resize', fwSiAnalyticsOnViewportHourly);
  }
  if (typeof window.matchMedia === 'function') {
    var mqlFwSiHour = window.matchMedia('(max-width: 1170px)');
    if (mqlFwSiHour) {
      if (typeof mqlFwSiHour.addEventListener === 'function') {
        mqlFwSiHour.addEventListener('change', fwSiAnalyticsRefreshStoredHourlyTables);
      } else if (typeof mqlFwSiHour.addListener === 'function') {
        mqlFwSiHour.addListener(fwSiAnalyticsRefreshStoredHourlyTables);
      }
    }
  }

  setTimeout(fwSiAnalyticsMaybeLoad, 200);

  // SERP > Reordering (visual preview) / Injections / saved rule delete
  (function () {
    if (
      typeof fwSiData === 'undefined' ||
      !fwSiData.resultControlNonce ||
      !fwSiData.ajaxUrl
    ) {
      return;
    }
    function rcPost(action, params, onDone) {
      var body = 'action=' + encodeURIComponent(action) + '&nonce=' + encodeURIComponent(fwSiData.resultControlNonce);
      for (var k in params) {
        if (!Object.prototype.hasOwnProperty.call(params, k)) {
          continue;
        }
        var v = params[k];
        if (k === 'order_json' && v != null && typeof v === 'object') {
          v = JSON.stringify(v);
        }
        body += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(v == null ? '' : String(v));
      }
      var xhr = new XMLHttpRequest();
      xhr.open('POST', fwSiData.ajaxUrl, true);
      xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
      xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) {
          return;
        }
        onDone(xhr.status, xhr.responseText);
      };
      xhr.send(body);
    }

    var reorderRoot = document.getElementById('fw-si-rc-reorder-root');
    if (reorderRoot) {
      var canSaveReorder = reorderRoot.getAttribute('data-can-save') === '1';
      var reorderItems = [];
      var reorderPreviewEverLoaded = false;
      var reorderDirty = false;
      var reorderSubmitSkip = false;
      var resultPrefix = fwSiData.reorderResultPrefix || 'Result';
      var injectedPrefix = fwSiData.reorderInjectedPrefix || 'Injected';
      var reorderInjectionSlotMax = 5;
      var previewCap = parseInt(fwSiData.reorderPreviewMax || '25', 10) || 25;
      var queryEl = document.getElementById('fw-si-rc-preview-query');
      var reorderOriginalRank = {};
      var reorderUserPinnedIds = {};
      var reorderNaturalResetPending = false;

      function fwSiNormalizeRuleKey(q) {
        return String(q || '')
          .replace(/^\s+|\s+$/g, '')
          .replace(/\s+/g, ' ')
          .toLowerCase();
      }

      function fwSiReorderDocIdKey(id) {
        if (typeof id === 'number' && id === Math.floor(id)) {
          return String(id);
        }
        var s = String(id);
        if (/^\d+$/.test(s)) {
          return String(parseInt(s, 10));
        }
        return s;
      }

      function fwSiReorderItemsMatchNatural(items) {
        if (!items || items.length === 0) {
          return true;
        }
        var copy = items.slice();
        copy.sort(function (a, b) {
          var ar =
            typeof a.organic_rank === 'number' && !isNaN(a.organic_rank)
              ? a.organic_rank
              : 9999;
          var br =
            typeof b.organic_rank === 'number' && !isNaN(b.organic_rank)
              ? b.organic_rank
              : 9999;
          if (ar !== br) {
            return ar - br;
          }
          return fwSiReorderDocIdKey(a.id).localeCompare(
            fwSiReorderDocIdKey(b.id)
          );
        });
        for (var im = 0; im < items.length; im++) {
          if (
            fwSiReorderDocIdKey(items[im].id) !==
            fwSiReorderDocIdKey(copy[im].id)
          ) {
            return false;
          }
        }
        return true;
      }

      window.fwSiReorderCaptureForSave = function () {
        try {
          if (!queryEl || !reorderPreviewEverLoaded || reorderItems.length === 0) {
            return null;
          }
          return {
            query: queryEl.value,
            items: JSON.parse(JSON.stringify(reorderItems)),
            reorderOriginalRank: JSON.parse(JSON.stringify(reorderOriginalRank)),
            reorderUserPinnedIds: JSON.parse(JSON.stringify(reorderUserPinnedIds)),
          };
        } catch (capEx) {
          return null;
        }
      };

      function fwSiFormatReorderPreviously(num) {
        var fmt =
          fwSiData && fwSiData.reorderPreviouslyFormat
            ? fwSiData.reorderPreviouslyFormat
            : '(Previously %s)';
        var s = String(num);
        if (fmt.indexOf('%s') !== -1) {
          return fmt.split('%s').join(s);
        }
        if (fmt.indexOf('%d') !== -1) {
          return fmt.split('%d').join(s);
        }
        return '(Previously ' + s + ')';
      }

      function renderReorderEmptyMessage() {
        var list = document.getElementById('fw-si-rc-preview-list');
        if (!list) {
          return;
        }
        list.innerHTML =
          '<p class="description">' +
          fwSiData.i18nReorderEmptyMsg +
          '</p>';
      }

      function renderReorderList() {
        var list = document.getElementById('fw-si-rc-preview-list');
        if (!list) {
          return;
        }
        list.innerHTML = '';
        var n = reorderItems.length;
        if (n === 0) {
          if (!reorderPreviewEverLoaded) {
            renderReorderEmptyMessage();
          } else {
            list.innerHTML =
              '<p class="description">' + fwSiData.i18nNoResultsForQuery + '</p>';
          }
          return;
        }
        for (var r = 0; r < n; r++) {
          var row = document.createElement('div');
          row.className = 'fw-si-rc-preview-row';
          var posCol = document.createElement('div');
          posCol.className = 'fw-si-rc-preview-pos-col';
          var sel = document.createElement('select');
          sel.className = 'fw-si-rc-pos-select';
          sel.setAttribute('data-row-index', String(r));
          var rowPosPrefix = reorderItems[r].is_injection
            ? injectedPrefix
            : resultPrefix;
          sel.setAttribute('aria-label', rowPosPrefix + ' position');
          var optMax = reorderItems[r].is_injection
            ? reorderInjectionSlotMax
            : n;
          var curSelPos = reorderItems[r].is_injection
            ? Math.min(r + 1, reorderInjectionSlotMax)
            : r + 1;
          for (var o = 1; o <= optMax; o++) {
            var opt = document.createElement('option');
            opt.value = String(o);
            opt.textContent = rowPosPrefix + ' ' + o;
            if (o === curSelPos) {
              opt.selected = true;
            }
            sel.appendChild(opt);
          }
          posCol.appendChild(sel);
          var idKey = fwSiReorderDocIdKey(reorderItems[r].id);
          var origRank = reorderOriginalRank[idKey];
          var curPos = r + 1;
          var isUserPinned = !!reorderUserPinnedIds[idKey];
          if (isUserPinned && typeof origRank === 'number' && curPos === origRank) {
            delete reorderUserPinnedIds[idKey];
            isUserPinned = false;
          }
          var liftedNatural =
            typeof origRank === 'number' &&
            curPos !== origRank &&
            origRank > curPos;
          var showPrev =
            typeof origRank === 'number' &&
            curPos !== origRank &&
            (isUserPinned || liftedNatural);
          if (showPrev) {
            var prevEl = document.createElement('div');
            prevEl.className = 'fw-si-rc-prev-pos';
            prevEl.appendChild(
              document.createTextNode(fwSiFormatReorderPreviously(origRank))
            );
            posCol.appendChild(prevEl);
          }
          var bodyEl = document.createElement('div');
          bodyEl.className = 'fw-si-rc-preview-body';
          var tit = document.createElement('div');
          tit.className = 'fw-si-rc-preview-title';
          var ttxt =
            reorderItems[r].title ||
            reorderItems[r].url ||
            String(reorderItems[r].id);
          tit.appendChild(document.createTextNode(ttxt));
          if (reorderItems[r].is_injection) {
            tit.appendChild(document.createTextNode(' '));
            var injEm = document.createElement('em');
            injEm.appendChild(document.createTextNode(fwSiData.i18nPromoted));
            tit.appendChild(injEm);
          }
          var uel = document.createElement('div');
          uel.className = 'fw-si-rc-preview-url';
          uel.appendChild(
            document.createTextNode(reorderItems[r].url || '')
          );
          var idc = document.createElement('code');
          idc.className = 'fw-si-rc-preview-id';
          idc.appendChild(document.createTextNode(String(reorderItems[r].id)));
          bodyEl.appendChild(tit);
          bodyEl.appendChild(uel);
          bodyEl.appendChild(idc);
          row.appendChild(posCol);
          row.appendChild(bodyEl);
          list.appendChild(row);
        }
      }

      window.fwSiReorderOnRuleDeleted = function (ruleKey) {
        try {
          if (!queryEl || !reorderPreviewEverLoaded || reorderItems.length === 0) {
            return;
          }
          var qk = String(queryEl.value || '')
            .replace(/^\s+|\s+$/g, '')
            .replace(/\s+/g, ' ')
            .toLowerCase();
          if (String(ruleKey || '').toLowerCase() !== qk) {
            return;
          }
          var copy = reorderItems.slice();
          copy.sort(function (a, b) {
            var ar =
              typeof a.organic_rank === 'number' && !isNaN(a.organic_rank)
                ? a.organic_rank
                : 9999;
            var br =
              typeof b.organic_rank === 'number' && !isNaN(b.organic_rank)
                ? b.organic_rank
                : 9999;
            return ar - br;
          });
          reorderItems = copy;
          reorderUserPinnedIds = {};
          reorderDirty = false;
          reorderNaturalResetPending = false;
          renderReorderList();
        } catch (ruleDelEx) {
          /* ignore */
        }
      };

      reorderRoot.addEventListener('change', function (e) {
        var rawT = e.target;
        if (!rawT || rawT.nodeType !== 1) {
          return;
        }
        var t =
          rawT.classList && rawT.classList.contains('fw-si-rc-pos-select')
            ? rawT
            : fwSiClosest(rawT, '.fw-si-rc-pos-select');
        if (!t) {
          return;
        }
        var ri = parseInt(t.getAttribute('data-row-index') || '-1', 10);
        var newPos = parseInt(t.value || '0', 10);
        if (ri < 0 || newPos < 1) {
          return;
        }
        if (reorderItems[ri].is_injection && newPos > reorderInjectionSlotMax) {
          newPos = reorderInjectionSlotMax;
        }
        if (newPos === ri + 1) {
          return;
        }
        var movedId = fwSiReorderDocIdKey(reorderItems[ri].id);
        reorderUserPinnedIds[movedId] = true;
        var moved = reorderItems.splice(ri, 1)[0];
        var insertAt = newPos - 1;
        if (moved.is_injection && insertAt > reorderInjectionSlotMax - 1) {
          insertAt = reorderInjectionSlotMax - 1;
        }
        reorderItems.splice(insertAt, 0, moved);
        if (fwSiReorderItemsMatchNatural(reorderItems)) {
          reorderUserPinnedIds = {};
          reorderDirty = false;
          reorderNaturalResetPending = true;
        } else {
          reorderDirty = true;
          reorderNaturalResetPending = false;
        }
        renderReorderList();
      });

      var loadBtn = document.getElementById('fw-si-rc-preview-load');
      if (loadBtn && queryEl) {
        loadBtn.addEventListener('click', function () {
          var st = document.getElementById('fw-si-rc-preview-status');
          var loading = document.getElementById('fw-si-rc-preview-loading');
          if (st) {
            st.textContent = '';
          }
          if (loading) {
            loading.style.display = 'block';
          }
          reorderDirty = false;
          reorderNaturalResetPending = false;
          rcPost(
            'fw_si_reorder_preview',
            { query: queryEl.value },
            function (status, text) {
              if (loading) {
                loading.style.display = 'none';
              }
              var j = null;
              try {
                j = JSON.parse(text);
              } catch (ePrev) {}
              var ok = status >= 200 && status < 300 && j && j.success;
              if (!ok) {
                var msg =
                  j && j.data && j.data.message
                    ? j.data.message
                    : fwSiData.i18nCouldNotLoadResults;
                if (st) {
                  st.textContent = msg;
                }
                reorderItems = [];
                reorderDirty = false;
                reorderNaturalResetPending = false;
                reorderOriginalRank = {};
                reorderUserPinnedIds = {};
                renderReorderList();
                return;
              }
              reorderPreviewEverLoaded = true;
              reorderDirty = false;
              reorderNaturalResetPending = false;
              var raw = j.data && j.data.items ? j.data.items : [];
              reorderItems = raw.slice(0, previewCap);
              reorderOriginalRank = {};
              reorderUserPinnedIds = {};
              for (var io = 0; io < reorderItems.length; io++) {
                var it0 = reorderItems[io];
                var k0 = fwSiReorderDocIdKey(it0.id);
                var or0 = it0.organic_rank;
                if (
                  typeof or0 === 'number' &&
                  !isNaN(or0) &&
                  or0 >= 1
                ) {
                  reorderOriginalRank[k0] = or0;
                } else {
                  reorderOriginalRank[k0] = io + 1;
                }
              }
              renderReorderList();
              if (reorderItems.length === 0 && st) {
                st.textContent = fwSiData.i18nNoResultsForQuery;
              }
            }
          );
        });
        queryEl.addEventListener('keydown', function (ev) {
          if (ev.keyCode === 13) {
            ev.preventDefault();
            loadBtn.click();
          }
        });
      }

      var mainForm = document.querySelector('.fw-si-admin form[action="options.php"]');
      if (mainForm && canSaveReorder && queryEl) {
        mainForm.addEventListener(
          'submit',
          function (ev) {
            if (reorderSubmitSkip) {
              reorderSubmitSkip = false;
              return;
            }
            var q = String(queryEl.value || '').replace(/^\s+|\s+$/g, '');
            if (!q) {
              return;
            }
            var matchNatDel =
              reorderItems.length > 0 &&
              fwSiReorderItemsMatchNatural(reorderItems);
            if (reorderNaturalResetPending && matchNatDel) {
              ev.preventDefault();
              var stRulesDel = document.getElementById('fw-si-rc-rules-status');
              if (stRulesDel) {
                stRulesDel.textContent = fwSiData.i18nRemovingReorderRule;
              }
              var rkDel = fwSiNormalizeRuleKey(queryEl.value);
              rcPost(
                'fw_si_save_result_control_rule',
                { subaction: 'delete', rule_key: rkDel },
                function (statusDel, textDel) {
                  var jDel = null;
                  try {
                    jDel = JSON.parse(textDel);
                  } catch (eDel) {}
                  var okDel =
                    statusDel >= 200 &&
                    statusDel < 300 &&
                    jDel &&
                    jDel.success;
                  if (!okDel) {
                    var msgDel =
                      jDel && jDel.data && jDel.data.message
                        ? jDel.data.message
                        : fwSiData.i18nCouldNotRemoveRule;
                    if (stRulesDel) {
                      stRulesDel.textContent = msgDel;
                    }
                    window.alert(msgDel);
                    return;
                  }
                  reorderNaturalResetPending = false;
                  if (stRulesDel) {
                    stRulesDel.textContent = '';
                  }
                  var trList = document.querySelectorAll(
                    '#fw-si-rc-rules-tbody tr[data-rule-key]'
                  );
                  for (var ti = 0; ti < trList.length; ti++) {
                    var tr = trList[ti];
                    var trk = tr.getAttribute('data-rule-key');
                    if (
                      trk &&
                      String(trk).toLowerCase() === rkDel.toLowerCase()
                    ) {
                      if (tr.parentNode) {
                        tr.parentNode.removeChild(tr);
                      }
                      break;
                    }
                  }
                  var subDel = mainForm.querySelector(
                    'button.fw-si-save-btn[type="submit"]'
                  );
                  if (!subDel) {
                    return;
                  }
                  reorderSubmitSkip = true;
                  subDel.click();
                }
              );
              return;
            }
            if (!reorderDirty || reorderItems.length === 0) {
              return;
            }
            ev.preventDefault();
            var stRules = document.getElementById('fw-si-rc-rules-status');
            if (stRules) {
              stRules.textContent = fwSiData.i18nSavingReorderRule;
            }
            var ids = [];
            for (var ri2 = 0; ri2 < reorderItems.length; ri2++) {
              ids.push(reorderItems[ri2].id);
            }
            rcPost(
              'fw_si_save_result_control_rule',
              { query: queryEl.value, order_json: ids },
              function (status, text) {
                var j2 = null;
                try {
                  j2 = JSON.parse(text);
                } catch (eRs) {}
                var ok2 =
                  status >= 200 && status < 300 && j2 && j2.success;
                if (!ok2) {
                  var msg2 =
                    j2 && j2.data && j2.data.message
                      ? j2.data.message
                      : fwSiData.i18nReorderRuleSaveFailed;
                  if (stRules) {
                    stRules.textContent = msg2;
                  }
                  window.alert(msg2);
                  return;
                }
                reorderDirty = false;
                reorderNaturalResetPending = false;
                if (stRules) {
                  stRules.textContent = '';
                }
                var submitTrigger = mainForm.querySelector(
                  'button.fw-si-save-btn[type="submit"]'
                );
                if (!submitTrigger) {
                  return;
                }
                reorderSubmitSkip = true;
                submitTrigger.click();
              }
            );
          },
          true
        );
      }

      renderReorderEmptyMessage();

      if (window.__fwSiReorderHydrate) {
        var hyd = window.__fwSiReorderHydrate;
        try {
          delete window.__fwSiReorderHydrate;
        } catch (hydDel) {
          window.__fwSiReorderHydrate = undefined;
        }
        if (hyd.items && hyd.items.length > 0) {
          if (queryEl && hyd.query != null) {
            queryEl.value = hyd.query;
          }
          reorderItems = hyd.items;
          reorderOriginalRank =
            hyd.reorderOriginalRank && typeof hyd.reorderOriginalRank === 'object'
              ? hyd.reorderOriginalRank
              : {};
          reorderUserPinnedIds = {};
          var rup = hyd.reorderUserPinnedIds;
          if (rup && typeof rup === 'object') {
            for (var hk in rup) {
              if (
                Object.prototype.hasOwnProperty.call(rup, hk) &&
                rup[hk]
              ) {
                reorderUserPinnedIds[hk] = true;
              }
            }
          }
          reorderPreviewEverLoaded = true;
          reorderDirty = false;
          reorderNaturalResetPending = false;
          var loadingH = document.getElementById('fw-si-rc-preview-loading');
          if (loadingH) {
            loadingH.style.display = 'none';
          }
          renderReorderList();
        }
      } else if (window.__fwSiReorderAutoReload) {
        try {
          delete window.__fwSiReorderAutoReload;
        } catch (delErr) {
          window.__fwSiReorderAutoReload = undefined;
        }
        setTimeout(function () {
          var lb = document.getElementById('fw-si-rc-preview-load');
          if (lb && !lb.disabled) {
            lb.click();
          }
        }, 0);
      }
    }

    var rulesTbody = document.getElementById('fw-si-rc-rules-tbody');
    if (rulesTbody) {
      rulesTbody.addEventListener('click', function (ev) {
        var viewBtn = fwSiClosest(ev.target, '.fw-si-rc-view-edit-rule');
        if (viewBtn) {
          var sq = viewBtn.getAttribute('data-saved-query');
          if (sq === null) {
            return;
          }
          var qel = document.getElementById('fw-si-rc-preview-query');
          var lb = document.getElementById('fw-si-rc-preview-load');
          if (!qel || !lb || lb.disabled || qel.disabled || qel.readOnly) {
            return;
          }
          qel.value = sq;
          var rRoot = document.getElementById('fw-si-rc-reorder-root');
          if (rRoot && rRoot.scrollIntoView) {
            rRoot.scrollIntoView(true);
          }
          lb.click();
          return;
        }
        var btn = ev.target;
        if (!btn || !btn.classList || !btn.classList.contains('fw-si-rc-delete-rule')) {
          return;
        }
        var rk = btn.getAttribute('data-rule-key');
        if (!rk) {
          return;
        }
        if (btn.disabled) {
          return;
        }
        var st = document.getElementById('fw-si-rc-rules-status');
        btn.disabled = true;
        if (st) {
          st.textContent = fwSiData.i18nRemoving;
        }
        rcPost(
          'fw_si_save_result_control_rule',
          { subaction: 'delete', rule_key: rk },
          function (status, text) {
            var ok = status >= 200 && status < 300;
            var j = null;
            try {
              j = JSON.parse(text);
            } catch (e2) {}
            if (ok && j && j.success) {
              var row = fwSiClosest(btn, 'tr');
              if (row && row.parentNode) {
                row.parentNode.removeChild(row);
              }
              if (st) {
                st.textContent = '';
              }
              if (typeof window.fwSiReorderOnRuleDeleted === 'function') {
                window.fwSiReorderOnRuleDeleted(rk);
              }
              return;
            }
            btn.disabled = false;
            if (st) {
              st.textContent = fwSiData.i18nRemoveFailed;
            }
          }
        );
      });
    }

    // Always bind when paid injections table exists — even if page loaded locked
    // (PHP omits data-can-edit="1" then; unlock is AJAX-only and does not re-render HTML).
    var injWrap = document.querySelector('.fw-si-result-control--injections');
    if (!injWrap || !document.getElementById('fw-si-rc-inserts-tbody')) {
      if (typeof fwSiApplyLockStateDeferred === 'function') {
        fwSiApplyLockStateDeferred();
      }
      return;
    }
    function fwSiInjectionCharsLen(s) {
      if (!s) {
        return 0;
      }
      return String(s).replace(/^\s+|\s+$/g, '').length;
    }
    function fwSiInjectionTypeSkipsExcerpt(v) {
      return (
        v === 'image' ||
        v === 'pdf' ||
        v === 'video' ||
        v === 'video_embed' ||
        v === 'audio' ||
        v === 'document'
      );
    }
    function fwSiInjectionYoutubeFormFromOptions(yt) {
      yt = yt || {};
      function setCb(id, val) {
        var el = document.getElementById(id);
        if (el) {
          el.checked = !!val;
        }
      }
      setCb('fw-si-rc-ins-yt-rel', yt.rel);
      setCb('fw-si-rc-ins-yt-modest', yt.modestbranding);
      setCb('fw-si-rc-ins-yt-controls', yt.controls_hide);
      setCb('fw-si-rc-ins-yt-autoplay', yt.autoplay);
      setCb('fw-si-rc-ins-yt-muted', yt.muted);
      setCb('fw-si-rc-ins-yt-loop', yt.loop);
      var st = document.getElementById('fw-si-rc-ins-yt-start');
      if (st) {
        st.value =
          yt.start != null && String(yt.start).replace(/^\s+|\s+$/g, '') !== ''
            ? String(yt.start)
            : '';
      }
    }
    function fwSiInjectionUnlockContentType() {
      var typ = document.getElementById('fw-si-rc-ins-type');
      var hid = document.getElementById('fw-si-rc-ins-type-hidden');
      if (hid && hid.parentNode) {
        hid.parentNode.removeChild(hid);
      }
      if (typ) {
        typ.disabled = false;
        typ.removeAttribute('aria-disabled');
        typ.setAttribute('name', 'fw_si_rc_ins_content_type');
      }
    }
    function fwSiInjectionLockContentType() {
      var typ = document.getElementById('fw-si-rc-ins-type');
      if (!typ) {
        return;
      }
      var v = String(typ.value || '').replace(/^\s+|\s+$/g, '');
      fwSiInjectionUnlockContentType();
      if (v === '') {
        return;
      }
      typ.disabled = true;
      typ.setAttribute('aria-disabled', 'true');
      typ.removeAttribute('name');
      var hid = document.createElement('input');
      hid.type = 'hidden';
      hid.id = 'fw-si-rc-ins-type-hidden';
      hid.name = 'fw_si_rc_ins_content_type';
      hid.value = v;
      if (typ.parentNode) {
        typ.parentNode.insertBefore(hid, typ.nextSibling);
      }
    }
    function fwSiInjectionFormUpdateVisibility() {
      var typ = document.getElementById('fw-si-rc-ins-type');
      var detail = document.getElementById('fw-si-rc-ins-detail');
      if (!detail) {
        return;
      }
      var v = typ ? String(typ.value || '').replace(/^\s+|\s+$/g, '') : '';
      if (v === '') {
        detail.style.display = 'none';
      } else {
        detail.style.display = 'table-row-group';
      }
      var prodRows = injWrap.querySelectorAll('.fw-si-rc-ins-product-only');
      var pi;
      for (pi = 0; pi < prodRows.length; pi++) {
        prodRows[pi].style.display = v === 'product' ? 'table-row' : 'none';
      }
      var exRow = document.getElementById('fw-si-rc-ins-excerpt-row');
      var exHelp = document.getElementById('fw-si-rc-ins-excerpt-help');
      if (exRow) {
        exRow.style.display = fwSiInjectionTypeSkipsExcerpt(v) ? 'none' : 'table-row';
      }
      var urlNote = document.getElementById('fw-si-rc-ins-url-note');
      var urlIn = document.getElementById('fw-si-rc-ins-url');
      var urlTa = document.getElementById('fw-si-rc-ins-url-embed');
      var urlLb = document.getElementById('fw-si-rc-ins-url-label');
      if (urlIn && urlTa) {
        if (v === 'video_embed') {
          if (String(urlTa.value || '').replace(/^\s+|\s+$/g, '') === '' && String(urlIn.value || '').replace(/^\s+|\s+$/g, '') !== '') {
            urlTa.value = urlIn.value;
          }
          urlTa.style.display = 'block';
          urlIn.style.display = 'none';
          urlTa.setAttribute('name', 'fw_si_rc_ins_url');
          urlIn.removeAttribute('name');
          urlIn.setAttribute('type', 'url');
          if (urlLb) {
            urlLb.textContent = urlLb.getAttribute('data-fw-si-embed-label') || 'Embed URL or code';
            urlLb.setAttribute('for', 'fw-si-rc-ins-url-embed');
          }
        } else {
          if (String(urlIn.value || '').replace(/^\s+|\s+$/g, '') === '' && String(urlTa.value || '').replace(/^\s+|\s+$/g, '') !== '') {
            urlIn.value = urlTa.value;
          }
          urlIn.style.display = '';
          urlTa.style.display = 'none';
          urlIn.setAttribute('name', 'fw_si_rc_ins_url');
          urlTa.removeAttribute('name');
          urlIn.setAttribute('type', 'url');
          if (urlLb) {
            urlLb.textContent = urlLb.getAttribute('data-fw-si-default-label') || 'URL';
            urlLb.setAttribute('for', 'fw-si-rc-ins-url');
          }
        }
      } else if (urlIn) {
        urlIn.setAttribute('type', 'url');
        if (!urlIn.getAttribute('name')) {
          urlIn.setAttribute('name', 'fw_si_rc_ins_url');
        }
      }
      if (urlNote) {
        if (v === 'video_embed') {
          urlNote.textContent =
            fwSiData.i18nVideoEmbedUrlNote;
        } else if (urlNote.getAttribute('data-fw-si-default-note')) {
          urlNote.textContent = urlNote.getAttribute('data-fw-si-default-note');
        }
      }
      if (exHelp) {
        if (fwSiInjectionTypeSkipsExcerpt(v)) {
          exHelp.textContent =
            v === 'video_embed'
              ? fwSiData.i18nExcerptNotUsedEmbed
              : fwSiData.i18nExcerptNotUsedMedia;
        } else if (typeof fwSiData !== 'undefined' && fwSiData.injectionExcerptMin) {
          exHelp.textContent = fwSiData.i18nExcerptRequired.replace('%d', String(fwSiData.injectionExcerptMin));
        } else {
          exHelp.textContent = fwSiData.i18nExcerptRequired.replace('%d', '120');
        }
      }
      var ytRow = document.getElementById('fw-si-rc-ins-youtube-opts');
      if (ytRow) {
        ytRow.style.display = v === 'video_embed' ? 'table-row' : 'none';
      }
      var clearWrap = document.getElementById('fw-si-rc-clear-form-wrap');
      if (clearWrap) {
        clearWrap.style.display = v === '' ? 'none' : '';
      }
      fwSiSyncInjectionClearFormButton();
    }
    function fwSiResetInsertForm() {
      var h = document.getElementById('fw-si-rc-ins-id');
      var idRow = document.getElementById('fw-si-rc-ins-id-row');
      var idDisp = document.getElementById('fw-si-rc-ins-id-display');
      var typ = document.getElementById('fw-si-rc-ins-type');
      var q = document.getElementById('fw-si-rc-ins-queries');
      var sl = document.getElementById('fw-si-rc-ins-slot');
      var u = document.getElementById('fw-si-rc-ins-url');
      var uEmb = document.getElementById('fw-si-rc-ins-url-embed');
      var t = document.getElementById('fw-si-rc-ins-title');
      var ex = document.getElementById('fw-si-rc-ins-excerpt');
      var pprice = document.getElementById('fw-si-rc-ins-product-price');
      var buyu = document.getElementById('fw-si-rc-ins-buy-now-url');
      var pimg = document.getElementById('fw-si-rc-ins-product-image-url');
      if (h) {
        h.value = '';
      }
      if (idRow) {
        idRow.style.display = 'none';
      }
      if (idDisp) {
        idDisp.value = '';
      }
      fwSiInjectionUnlockContentType();
      if (typ) {
        typ.value = '';
      }
      if (q) {
        q.value = '';
      }
      if (sl) {
        sl.value = '1';
      }
      var sld = document.getElementById('fw-si-rc-ins-slot-dirty');
      if (sld) {
        sld.value = '0';
      }
      if (u) {
        u.value = '';
        u.readOnly = false;
      }
      if (uEmb) {
        uEmb.value = '';
        uEmb.readOnly = false;
      }
      if (t) {
        t.value = '';
      }
      if (ex) {
        ex.value = '';
      }
      if (pprice) {
        pprice.value = '';
      }
      if (buyu) {
        buyu.value = '';
      }
      if (pimg) {
        pimg.value = '';
      }
      fwSiInjectionYoutubeFormFromOptions({});
      fwSiInjectionFormUpdateVisibility();
    }
    function fwSiInjectionYoutubeDraftDirty() {
      var ytIds = [
        'fw-si-rc-ins-yt-rel',
        'fw-si-rc-ins-yt-modest',
        'fw-si-rc-ins-yt-controls',
        'fw-si-rc-ins-yt-autoplay',
        'fw-si-rc-ins-yt-muted',
        'fw-si-rc-ins-yt-loop',
      ];
      var yi;
      for (yi = 0; yi < ytIds.length; yi++) {
        var yEl = document.getElementById(ytIds[yi]);
        if (yEl && yEl.type === 'checkbox' && yEl.checked) {
          return true;
        }
      }
      var yStart = document.getElementById('fw-si-rc-ins-yt-start');
      if (
        yStart &&
        String(yStart.value || '').replace(/^\s+|\s+$/g, '') !== ''
      ) {
        return true;
      }
      return false;
    }
    function fwSiInjectionDraftHasAnyField() {
      var h = document.getElementById('fw-si-rc-ins-id');
      var q = document.getElementById('fw-si-rc-ins-queries');
      var u = document.getElementById('fw-si-rc-ins-url');
      var uEmb = document.getElementById('fw-si-rc-ins-url-embed');
      var ex = document.getElementById('fw-si-rc-ins-excerpt');
      var pprice = document.getElementById('fw-si-rc-ins-product-price');
      var buyu = document.getElementById('fw-si-rc-ins-buy-now-url');
      var pimg = document.getElementById('fw-si-rc-ins-product-image-url');
      var titleEl = document.getElementById('fw-si-rc-ins-title');
      var sld = document.getElementById('fw-si-rc-ins-slot-dirty');
      if (!h || !q || !u || !ex) {
        return false;
      }
      if (String(h.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (String(q.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (titleEl && String(titleEl.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (sld && String(sld.value || '') === '1') {
        return true;
      }
      if (String(u.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (uEmb && String(uEmb.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (fwSiInjectionCharsLen(ex.value) > 0) {
        return true;
      }
      if (pprice && String(pprice.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (buyu && String(buyu.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (pimg && String(pimg.value || '').replace(/^\s+|\s+$/g, '') !== '') {
        return true;
      }
      if (fwSiInjectionYoutubeDraftDirty()) {
        return true;
      }
      return false;
    }
    function fwSiSyncInjectionClearFormButton() {
      var clearWrap = document.getElementById('fw-si-rc-clear-form-wrap');
      var resetIns = document.getElementById('fw-si-rc-reset-insert-form');
      if (!resetIns) {
        return;
      }
      var typ = document.getElementById('fw-si-rc-ins-type');
      var v = typ ? String(typ.value || '').replace(/^\s+|\s+$/g, '') : '';
      if (!clearWrap || v === '' || clearWrap.style.display === 'none') {
        resetIns.disabled = true;
        resetIns.setAttribute('aria-disabled', 'true');
        return;
      }
      if (typeof fwSiIsSettingsUiLocked === 'function' && fwSiIsSettingsUiLocked()) {
        resetIns.disabled = true;
        resetIns.setAttribute('aria-disabled', 'true');
        return;
      }
      var hasDraft = fwSiInjectionDraftHasAnyField();
      resetIns.disabled = !hasDraft;
      resetIns.setAttribute('aria-disabled', !hasDraft ? 'true' : 'false');
    }
    window.fwSiSyncInjectionClearFormButton = fwSiSyncInjectionClearFormButton;
    var optsFormInj = document.querySelector('.fw-si-admin form[action="options.php"]');
    if (optsFormInj) {
      optsFormInj.addEventListener('submit', function (ev) {
        if (!document.getElementById('fw-si-rc-ins-queries')) {
          return;
        }
        if (!fwSiInjectionDraftHasAnyField()) {
          return;
        }
        var typEl = document.getElementById('fw-si-rc-ins-type');
        var typHid = document.getElementById('fw-si-rc-ins-type-hidden');
        var typValSubmit = '';
        if (typHid && String(typHid.value || '').replace(/^\s+|\s+$/g, '') !== '') {
          typValSubmit = String(typHid.value || '').replace(/^\s+|\s+$/g, '');
        } else if (typEl) {
          typValSubmit = String(typEl.value || '').replace(/^\s+|\s+$/g, '');
        }
        if (!typEl || typValSubmit === '') {
          ev.preventDefault();
          window.alert(fwSiData.i18nSelectContentType);
          return;
        }
        var typSave = document.getElementById('fw-si-rc-ins-type');
        var typVal = typValSubmit;
        if (typSave && fwSiInjectionTypeSkipsExcerpt(typVal)) {
          return;
        }
        var minEx = 120;
        if (typeof fwSiData !== 'undefined' && fwSiData.injectionExcerptMin) {
          minEx = parseInt(fwSiData.injectionExcerptMin, 10) || 120;
        }
        var exEl = document.getElementById('fw-si-rc-ins-excerpt');
        var exLen = fwSiInjectionCharsLen(exEl ? exEl.value : '');
        if (exLen < minEx) {
          ev.preventDefault();
          window.alert(fwSiData.i18nExcerptMinChars.replace('%1$d', String(minEx)).replace('%2$d', String(exLen)));
        }
      });
    }
    var resetIns = document.getElementById('fw-si-rc-reset-insert-form');
    if (resetIns) {
      resetIns.addEventListener('click', function () {
        fwSiResetInsertForm();
      });
    }
    var insTypeEl = document.getElementById('fw-si-rc-ins-type');
    if (insTypeEl) {
      insTypeEl.addEventListener('change', fwSiInjectionFormUpdateVisibility);
    }
    injWrap.addEventListener('input', function () {
      fwSiSyncInjectionClearFormButton();
    });
    injWrap.addEventListener('change', function (evCh) {
      var tCh = evCh.target;
      if (tCh && tCh.id === 'fw-si-rc-ins-type') {
        return;
      }
      fwSiSyncInjectionClearFormButton();
    });
    var insSlotEl = document.getElementById('fw-si-rc-ins-slot');
    var insSlotDirty = document.getElementById('fw-si-rc-ins-slot-dirty');
    if (insSlotEl && insSlotDirty) {
      insSlotEl.addEventListener('change', function () {
        insSlotDirty.value = '1';
      });
      insSlotEl.addEventListener('input', function () {
        insSlotDirty.value = '1';
      });
    }
    fwSiInjectionFormUpdateVisibility();
    var insTbody = document.getElementById('fw-si-rc-inserts-tbody');
    if (insTbody) {
      insTbody.addEventListener('click', function (ev) {
        var btn = ev.target;
        if (!btn || !btn.classList) {
          return;
        }
        if (btn.classList.contains('fw-si-rc-edit-insert')) {
          var raw = btn.getAttribute('data-row');
          if (!raw) {
            return;
          }
          var row = null;
          try {
            row = JSON.parse(raw);
          } catch (e5) {
            return;
          }
          var h = document.getElementById('fw-si-rc-ins-id');
          var idRow = document.getElementById('fw-si-rc-ins-id-row');
          var idDisp = document.getElementById('fw-si-rc-ins-id-display');
          var typ = document.getElementById('fw-si-rc-ins-type');
          var q = document.getElementById('fw-si-rc-ins-queries');
          var sl = document.getElementById('fw-si-rc-ins-slot');
          var u = document.getElementById('fw-si-rc-ins-url');
          var uEmb = document.getElementById('fw-si-rc-ins-url-embed');
          var t = document.getElementById('fw-si-rc-ins-title');
          var ex = document.getElementById('fw-si-rc-ins-excerpt');
          var pprice = document.getElementById('fw-si-rc-ins-product-price');
          var buyu = document.getElementById('fw-si-rc-ins-buy-now-url');
          var pimg = document.getElementById('fw-si-rc-ins-product-image-url');
          if (h && row.injection_id) {
            h.value = row.injection_id;
          }
          if (idRow) {
            idRow.style.display = '';
          }
          if (idDisp) {
            idDisp.value = row.injection_id || '';
          }
          if (typ && row.content_type) {
            typ.value = row.content_type;
          }
          fwSiInjectionLockContentType();
          if (q) {
            q.value = row.queries || '';
          }
          if (sl) {
            sl.value = String(row.slot != null ? row.slot : 1);
          }
          var sldEd = document.getElementById('fw-si-rc-ins-slot-dirty');
          if (sldEd) {
            sldEd.value = '0';
          }
          if (u) {
            u.value = '';
            u.readOnly = false;
          }
          if (uEmb) {
            uEmb.value = '';
            uEmb.readOnly = false;
          }
          fwSiInjectionFormUpdateVisibility();
          var urlSaved = row.url || '';
          if (row.content_type === 'video_embed') {
            if (uEmb) {
              uEmb.value = urlSaved;
            }
            if (u) {
              u.value = '';
            }
          } else {
            if (u) {
              u.value = urlSaved;
            }
            if (uEmb) {
              uEmb.value = '';
            }
          }
          if (u) {
            u.readOnly = true;
          }
          if (uEmb) {
            uEmb.readOnly = true;
          }
          fwSiInjectionYoutubeFormFromOptions(
            row.content_type === 'video_embed' ? row.yt_embed_options || {} : {}
          );
          if (t) {
            t.value = row.title || '';
          }
          if (ex) {
            ex.value = row.excerpt || '';
          }
          if (pprice) {
            pprice.value = row.product_price || '';
          }
          if (buyu) {
            buyu.value = row.product_buy_now_url || '';
          }
          if (pimg) {
            pimg.value = row.product_image_url || '';
          }
          fwSiInjectionFormUpdateVisibility();
          var scrollEl = document.getElementById('fw-si-rc-ins-queries');
          if (scrollEl && scrollEl.scrollIntoView) {
            scrollEl.scrollIntoView(true);
          }
          return;
        }
        if (!btn.classList.contains('fw-si-rc-delete-insert')) {
          return;
        }
        var iid = btn.getAttribute('data-injection-id');
        if (!iid) {
          return;
        }
        var delInput = document.getElementById('fw-si-rc-ins-delete-ids');
        if (delInput) {
          var cur = delInput.value ? delInput.value.split(',') : [];
          var already = false;
          for (var di = 0; di < cur.length; di++) {
            if (cur[di] === iid) {
              already = true;
              break;
            }
          }
          if (!already) {
            cur.push(iid);
            delInput.value = cur.join(',');
          }
        }
        var delRow = fwSiClosest(btn, 'tr');
        if (delRow && delRow.parentNode) {
          delRow.parentNode.removeChild(delRow);
        }
      });
    }
    if (typeof fwSiApplyLockStateDeferred === 'function') {
      fwSiApplyLockStateDeferred();
    }
  })();

  // ── SERP > Search Embeds builder ──
  (function initSearchEmbeds() {
    var root = document.getElementById('fw-si-search-embeds-panel');
    if (!root) {
      return;
    }
    // Prefer window data; fall back to page JSON if inline script race left data empty.
    var data = window.fwSiSearchEmbedsData || null;
    if (!data || typeof data !== 'object') {
      var bootEl = document.getElementById('fw-si-search-embeds-boot');
      if (bootEl && bootEl.textContent) {
        try {
          data = JSON.parse(bootEl.textContent);
          window.fwSiSearchEmbedsData = data;
        } catch (bootErr) {
          data = {};
        }
      } else {
        data = {};
      }
    }
    var embeds = Array.isArray(data.embeds) ? data.embeds.slice() : [];
    var i18n = data.i18n || {};
    // Prefer boot data; HTML data-can-edit is the server source of truth if boot race missed canEdit.
    var canEdit =
      !!data.canEdit || (root.getAttribute('data-can-edit') === '1');
    var mediaCrawl = Array.isArray(data.mediaCrawl) ? data.mediaCrawl : [];
    var jsonInput = document.getElementById('fw-si-search-embeds-json');
    var listEl = document.getElementById('fw-si-search-embeds-list');
    var emptyEl = document.getElementById('fw-si-search-embeds-empty');
    var statusEl = document.getElementById('fw-si-search-embeds-status');
    // Child map for hierarchy: parentId -> [childId, ...]
    var catChildMap = {};
    var catCbsCache = null;
    var statusTimer = null;

    function qs(id) {
      return document.getElementById(id);
    }
    function setStatus(msg, isError) {
      if (!statusEl) {
        return;
      }
      if (statusTimer) {
        window.clearTimeout(statusTimer);
        statusTimer = null;
      }
      if (!msg) {
        statusEl.style.display = 'none';
        statusEl.textContent = '';
        return;
      }
      statusEl.textContent = msg;
      statusEl.style.display = '';
      statusEl.style.color = isError ? '#b32d2e' : '#1d2327';
      statusTimer = window.setTimeout(function () {
        statusEl.style.display = 'none';
      }, 6000);
    }
    function allCatCbs() {
      if (!catCbsCache) {
        catCbsCache = Array.prototype.slice.call(root.querySelectorAll('.fw-si-embed-cat-cb'));
        catCbsCache.forEach(function (cb) {
          var pid = parseInt(cb.getAttribute('data-parent') || '0', 10) || 0;
          var id = parseInt(cb.value, 10);
          if (!id) {
            return;
          }
          if (!catChildMap[pid]) {
            catChildMap[pid] = [];
          }
          catChildMap[pid].push(id);
        });
      }
      return catCbsCache;
    }
    function descendantsOf(id) {
      var out = [];
      var stack = (catChildMap[id] || []).slice();
      var cur;
      var kids;
      var k;
      while (stack.length) {
        cur = stack.pop();
        out.push(cur);
        kids = catChildMap[cur] || [];
        for (k = 0; k < kids.length; k++) {
          stack.push(kids[k]);
        }
      }
      return out;
    }
    function syncJson() {
      if (jsonInput) {
        jsonInput.value = JSON.stringify(embeds);
      }
      // Signal intentional wipe of every embed so server sanitize accepts [] over previous list.
      var allowEmpty = document.getElementById('fw-si-search-embeds-allow-empty');
      if (allowEmpty) {
        allowEmpty.value = embeds.length === 0 ? '1' : '0';
      }
    }
    function slugify(s) {
      return String(s || '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 64);
    }
    function shortcodeFor(id) {
      return '[searchus_search scope="' + id + '"]';
    }
    function copyText(text, btn) {
      var done = function () {
        if (btn) {
          var old = btn.textContent;
          btn.textContent = i18n.copied || 'Copied';
          setTimeout(function () {
            btn.textContent = old;
          }, 1200);
        }
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(function () {
          window.prompt('Shortcode', text);
        });
      } else {
        window.prompt('Shortcode', text);
        done();
      }
    }
    function scopeSummary(e) {
      if (e.include_all) {
        return 'All indexed content';
      }
      var parts = [];
      if (e.include_pages) {
        parts.push('Pages');
      }
      if (e.include_posts) {
        parts.push('Posts');
      }
      if (e.include_products) {
        var n = (e.product_cat_ids || []).length;
        parts.push(n ? 'Products (' + n + ' cats)' : 'Products (all categories)');
      }
      if (e.include_media) {
        var mts = e.media_types || [];
        if (!mts.length || mts.length === mediaCrawl.length) {
          parts.push('All media');
        } else {
          parts.push(mts.join(', '));
        }
      }
      return parts.join(' · ') || 'All indexed content';
    }
    function renderList() {
      if (!listEl) {
        return;
      }
      listEl.innerHTML = '';
      if (!embeds.length) {
        if (emptyEl) {
          emptyEl.style.display = '';
        }
        return;
      }
      if (emptyEl) {
        emptyEl.style.display = 'none';
      }
      embeds.forEach(function (e) {
        var row = document.createElement('div');
        row.className = 'fw-si-search-embed-row';
        row.innerHTML =
          '<div class="fw-si-search-embed-row__main">' +
          '<strong class="fw-si-search-embed-row__name"></strong>' +
          '<span class="fw-si-search-embed-row__scope description"></span>' +
          '<code class="fw-si-search-embed-row__sc"></code>' +
          '</div>' +
          '<div class="fw-si-search-embed-row__actions"></div>';
        row.querySelector('.fw-si-search-embed-row__name').textContent = e.label || e.id;
        row.querySelector('.fw-si-search-embed-row__scope').textContent =
          scopeSummary(e) + ' · ' + (e.live === 'off' ? i18n.liveOff || 'Predictive Search Off' : e.live === 'words' ? i18n.liveWords || 'Predictive Search: Word Suggestions Only' : i18n.liveFull || 'Predictive Search: Full');
        row.querySelector('.fw-si-search-embed-row__sc').textContent = shortcodeFor(e.id);
        var actions = row.querySelector('.fw-si-search-embed-row__actions');
        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'button button-small';
        copyBtn.textContent = i18n.copy || 'Copy shortcode';
        copyBtn.addEventListener('click', function () {
          copyText(shortcodeFor(e.id), copyBtn);
        });
        actions.appendChild(copyBtn);
        if (canEdit) {
          var editBtn = document.createElement('button');
          editBtn.type = 'button';
          editBtn.className = 'button button-small';
          editBtn.textContent = i18n.edit || 'Edit';
          editBtn.addEventListener('click', function () {
            loadIntoForm(e, true);
          });
          actions.appendChild(editBtn);
          var delBtn = document.createElement('button');
          delBtn.type = 'button';
          delBtn.className = 'button button-small';
          delBtn.textContent = i18n.delete || 'Delete';
          delBtn.addEventListener('click', function () {
            if (!window.confirm(i18n.confirmDelete || 'Remove?')) {
              return;
            }
            embeds = embeds.filter(function (x) {
              return x.id !== e.id;
            });
            syncJson();
            renderList();
            if (qs('fw-si-embed-edit-id') && qs('fw-si-embed-edit-id').value === e.id) {
              resetForm();
            }
          });
          actions.appendChild(delBtn);
        }
        listEl.appendChild(row);
      });
    }
    function getCheckedMediaTypes() {
      var allCb = qs('fw-si-embed-media-all');
      if (allCb && allCb.checked) {
        return mediaCrawl.slice();
      }
      var out = [];
      root.querySelectorAll('.fw-si-embed-media-type-cb:checked').forEach(function (cb) {
        out.push(cb.value);
      });
      return out;
    }
    /**
     * Return explicit category ids. Empty array = all categories (same semantics as media "all").
     */
    function getCheckedCats() {
      var allCb = qs('fw-si-embed-cats-all');
      var cbs = allCatCbs();
      if (!cbs.length) {
        return [];
      }
      if (allCb && allCb.checked) {
        return [];
      }
      var out = [];
      var j;
      var n;
      for (j = 0; j < cbs.length; j++) {
        if (cbs[j].checked) {
          n = parseInt(cbs[j].value, 10);
          if (n) {
            out.push(n);
          }
        }
      }
      // All individuals checked → store as all (empty).
      if (out.length === cbs.length) {
        return [];
      }
      return out;
    }
    function setCatTreeChecked(ids, allSelected) {
      var cbs = allCatCbs();
      var allCb = qs('fw-si-embed-cats-all');
      var map = {};
      var j;
      var id;
      var desc;
      var d;
      ids = ids || [];
      if (allSelected) {
        if (allCb) {
          allCb.checked = true;
        }
        for (j = 0; j < cbs.length; j++) {
          cbs[j].checked = true;
          cbs[j].disabled = !canEdit || true;
        }
        return;
      }
      if (allCb) {
        allCb.checked = false;
      }
      for (j = 0; j < ids.length; j++) {
        map[parseInt(ids[j], 10)] = true;
        desc = descendantsOf(ids[j]);
        for (d = 0; d < desc.length; d++) {
          map[desc[d]] = true;
        }
      }
      for (j = 0; j < cbs.length; j++) {
        id = parseInt(cbs[j].value, 10);
        cbs[j].checked = !!map[id];
        cbs[j].disabled = !canEdit;
      }
      // If everything selected after expand, treat as "all".
      var allOn = cbs.length > 0;
      for (j = 0; j < cbs.length; j++) {
        if (!cbs[j].checked) {
          allOn = false;
          break;
        }
      }
      if (allOn) {
        applyAllCatsMode(true);
      }
    }
    function applyAllCatsMode(on) {
      var allCb = qs('fw-si-embed-cats-all');
      var cbs = allCatCbs();
      var j;
      if (allCb) {
        allCb.checked = !!on;
      }
      for (j = 0; j < cbs.length; j++) {
        cbs[j].checked = !!on;
        cbs[j].disabled = !canEdit || !!on;
      }
    }
    function onParentCatToggle(cb) {
      var id = parseInt(cb.value, 10);
      var on = !!cb.checked;
      var desc = descendantsOf(id);
      var cbs = allCatCbs();
      var j;
      var vid;
      var d;
      var want = {};
      var parentId;
      var parentCb;
      for (d = 0; d < desc.length; d++) {
        want[desc[d]] = true;
      }
      for (j = 0; j < cbs.length; j++) {
        vid = parseInt(cbs[j].value, 10);
        if (want[vid]) {
          cbs[j].checked = on;
        }
      }
      cb.checked = on;
      // If a child was unchecked, clear ancestors so "parent" is not falsely full-selected.
      if (!on) {
        parentId = parseInt(cb.getAttribute('data-parent') || '0', 10) || 0;
        while (parentId) {
          parentCb = null;
          for (j = 0; j < cbs.length; j++) {
            if (parseInt(cbs[j].value, 10) === parentId) {
              parentCb = cbs[j];
              break;
            }
          }
          if (!parentCb) {
            break;
          }
          parentCb.checked = false;
          parentId = parseInt(parentCb.getAttribute('data-parent') || '0', 10) || 0;
        }
      }
      var allCb = qs('fw-si-embed-cats-all');
      if (allCb) {
        allCb.checked = false;
      }
      for (j = 0; j < cbs.length; j++) {
        cbs[j].disabled = !canEdit;
      }
      var allOn = cbs.length > 0;
      for (j = 0; j < cbs.length; j++) {
        if (!cbs[j].checked) {
          allOn = false;
          break;
        }
      }
      if (allOn) {
        applyAllCatsMode(true);
      }
    }
    function applyCatFilter() {
      var filter = qs('fw-si-embed-cat-filter');
      var emptyMsg = qs('fw-si-embed-cat-filter-empty');
      var q = filter ? (filter.value || '').toLowerCase().trim() : '';
      var rows = root.querySelectorAll('.fw-si-embed-cat-row');
      var visible = 0;
      var j;
      var name;
      for (j = 0; j < rows.length; j++) {
        name = rows[j].getAttribute('data-name') || '';
        if (!q || name.indexOf(q) !== -1) {
          rows[j].classList.remove('is-filtered-out');
          visible++;
        } else {
          rows[j].classList.add('is-filtered-out');
        }
      }
      if (emptyMsg) {
        emptyMsg.style.display = q && visible === 0 ? '' : 'none';
      }
    }
    function setMediaUi(types, includeMedia) {
      var panel = qs('fw-si-embed-media-panel');
      if (panel) {
        panel.style.display = includeMedia ? '' : 'none';
      }
      types = types || [];
      var allCrawl =
        mediaCrawl.length > 0 &&
        types.length === mediaCrawl.length &&
        mediaCrawl.every(function (t) {
          return types.indexOf(t) !== -1;
        });
      var allCb = qs('fw-si-embed-media-all');
      if (allCb) {
        allCb.checked = includeMedia && (allCrawl || types.length === 0);
      }
      root.querySelectorAll('.fw-si-embed-media-type-cb').forEach(function (cb) {
        cb.checked =
          includeMedia &&
          (allCb && allCb.checked ? true : types.indexOf(cb.value) !== -1);
        cb.disabled = !canEdit || (allCb && allCb.checked);
      });
    }
    function setProductsUi(includeProducts, catIds) {
      var panel = qs('fw-si-embed-products-panel');
      if (panel) {
        panel.style.display = includeProducts ? '' : 'none';
      }
      if (!includeProducts) {
        return;
      }
      // Only touch cat checkboxes when products panel is open.
      if (typeof catIds === 'undefined') {
        // Leave current tree state; ensure filter still works.
        applyCatFilter();
        return;
      }
      // Empty array = all categories (default).
      if (!catIds || !catIds.length) {
        setCatTreeChecked([], true);
      } else {
        setCatTreeChecked(catIds, false);
      }
      applyCatFilter();
    }
    function updatePartVsAll() {
      var all = qs('fw-si-embed-all');
      var parts = root.querySelectorAll('.fw-si-embed-part');
      if (!all) {
        return;
      }
      if (all.checked) {
        parts.forEach(function (cb) {
          cb.checked = false;
          cb.disabled = true || !canEdit;
        });
        setMediaUi([], false);
        setProductsUi(false);
      } else {
        parts.forEach(function (cb) {
          if (cb.id === 'fw-si-embed-media' && !mediaCrawl.length) {
            cb.disabled = true;
          } else {
            cb.disabled = !canEdit;
          }
        });
        var mediaOn = qs('fw-si-embed-media') && qs('fw-si-embed-media').checked;
        var prodOn = qs('fw-si-embed-products') && qs('fw-si-embed-products').checked;
        setMediaUi(mediaOn ? getCheckedMediaTypes() : [], !!mediaOn);
        // Don’t rewrite cat checks just for show/hide.
        setProductsUi(!!prodOn);
      }
      updatePreview();
    }
    function updatePreview() {
      var slug = (qs('fw-si-embed-slug') && qs('fw-si-embed-slug').value) || '';
      if (!slug && qs('fw-si-embed-label')) {
        slug = slugify(qs('fw-si-embed-label').value);
      }
      var sc = qs('fw-si-embed-shortcode-preview');
      if (sc) {
        sc.textContent = shortcodeFor(slug || '…');
      }
    }
    function collectFromForm() {
      var label = (qs('fw-si-embed-label') && qs('fw-si-embed-label').value.trim()) || '';
      var id =
        (qs('fw-si-embed-slug') && qs('fw-si-embed-slug').value.trim()) || slugify(label);
      id = slugify(id);
      var includeAll = !!(qs('fw-si-embed-all') && qs('fw-si-embed-all').checked);
      var includePages = !includeAll && !!(qs('fw-si-embed-pages') && qs('fw-si-embed-pages').checked);
      var includePosts = !includeAll && !!(qs('fw-si-embed-posts') && qs('fw-si-embed-posts').checked);
      var includeProducts =
        !includeAll && !!(qs('fw-si-embed-products') && qs('fw-si-embed-products').checked);
      var includeMedia = !includeAll && !!(qs('fw-si-embed-media') && qs('fw-si-embed-media').checked);
      return {
        id: id,
        label: label || id,
        include_all: includeAll,
        include_pages: includePages,
        include_posts: includePosts,
        include_products: includeProducts,
        include_media: includeMedia,
        media_types: includeMedia ? getCheckedMediaTypes() : [],
        product_cat_ids: includeProducts ? getCheckedCats() : [],
        placeholder: (qs('fw-si-embed-placeholder') && qs('fw-si-embed-placeholder').value.trim()) || '',
        button_label: (qs('fw-si-embed-button') && qs('fw-si-embed-button').value.trim()) || '',
        live: qs('fw-si-embed-live') ? qs('fw-si-embed-live').value || 'off' : 'off',
      };
    }
    function loadIntoForm(e, isEdit) {
      if (qs('fw-si-embed-edit-id')) {
        qs('fw-si-embed-edit-id').value = isEdit ? e.id : '';
      }
      var title = qs('fw-si-embed-builder-title');
      if (title) {
        title.textContent = isEdit ? i18n.editTitle || 'Edit embed' : i18n.createTitle || 'Create embed';
      }
      var saveBtn = qs('fw-si-embed-save-btn');
      if (saveBtn) {
        saveBtn.textContent = isEdit ? i18n.updateBtn || 'Update embed' : i18n.addBtn || 'Add to list';
      }
      if (qs('fw-si-embed-label')) {
        qs('fw-si-embed-label').value = e.label || '';
      }
      if (qs('fw-si-embed-slug')) {
        qs('fw-si-embed-slug').value = e.id || '';
      }
      if (qs('fw-si-embed-placeholder')) {
        qs('fw-si-embed-placeholder').value = e.placeholder || '';
      }
      if (qs('fw-si-embed-button')) {
        qs('fw-si-embed-button').value = e.button_label || '';
      }
      if (qs('fw-si-embed-live')) {
        // Embeds saved before levels existed have no value (or "on"): they keep full.
        qs('fw-si-embed-live').value = e.live === 'off' || e.live === 'words' ? e.live : 'full';
      }
      if (qs('fw-si-embed-all')) {
        qs('fw-si-embed-all').checked = !!e.include_all;
      }
      if (qs('fw-si-embed-pages')) {
        qs('fw-si-embed-pages').checked = !!e.include_pages;
      }
      if (qs('fw-si-embed-posts')) {
        qs('fw-si-embed-posts').checked = !!e.include_posts;
      }
      if (qs('fw-si-embed-products')) {
        qs('fw-si-embed-products').checked = !!e.include_products;
      }
      if (qs('fw-si-embed-media')) {
        qs('fw-si-embed-media').checked = !!e.include_media;
      }
      if (qs('fw-si-embed-cat-filter')) {
        qs('fw-si-embed-cat-filter').value = '';
      }
      updatePartVsAll();
      setMediaUi(e.media_types || [], !!e.include_media && !e.include_all);
      if (qs('fw-si-embed-products') && qs('fw-si-embed-products').checked && !e.include_all) {
        setProductsUi(true, e.product_cat_ids || []);
      }
      updatePreview();
    }
    function resetForm() {
      if (qs('fw-si-embed-cat-filter')) {
        qs('fw-si-embed-cat-filter').value = '';
      }
      loadIntoForm(
        {
          id: '',
          label: '',
          include_all: true,
          include_pages: false,
          include_posts: false,
          include_products: false,
          include_media: false,
          media_types: [],
          product_cat_ids: [],
          placeholder: '',
          button_label: '',
          live: 'off',
        },
        false
      );
      if (qs('fw-si-embed-edit-id')) {
        qs('fw-si-embed-edit-id').value = '';
      }
      // Fresh create defaults to all categories when Products is later enabled.
      applyAllCatsMode(true);
      setProductsUi(false);
    }
    /**
     * Merge current builder values into embeds[].
     * @param {Object} opts
     * @param {boolean} [opts.quiet] Skip alerts (form submit).
     * @param {boolean} [opts.requireValid] Require name+scope (default true).
     * @param {boolean} [opts.resetAfter] Clear builder after merge (default true for button).
     * @return {boolean} Whether embeds changed.
     */
    function commitFormToEmbeds(opts) {
      opts = opts || {};
      var quiet = !!opts.quiet;
      var requireValid = opts.requireValid !== false;
      var resetAfter = opts.resetAfter !== false;
      if (!canEdit) {
        if (!quiet) {
          setStatus(i18n.unlockFirst || 'Unlock settings to add or edit search embeds.', true);
        }
        return false;
      }
      // Normalize shortcode id from whatever the user typed.
      if (qs('fw-si-embed-slug') && qs('fw-si-embed-slug').value) {
        qs('fw-si-embed-slug').value = slugify(qs('fw-si-embed-slug').value);
      }
      var row = collectFromForm();
      var hasName = !!(row.label && String(row.label).trim());
      var hasScope =
        !!row.include_all ||
        !!row.include_pages ||
        !!row.include_posts ||
        !!row.include_products ||
        !!row.include_media;
      // On quiet submit: only auto-pick draft if user filled something meaningful
      // (not the idle empty form defaults).
      if (quiet) {
        if (!hasName || !hasScope) {
          return false;
        }
      }
      if (requireValid) {
        if (!hasName) {
          if (!quiet) {
            setStatus(i18n.needName || 'Name required', true);
          }
          return false;
        }
        if (!hasScope) {
          if (!quiet) {
            setStatus(i18n.needScope || 'Select types', true);
          }
          return false;
        }
      }
      if (!row.id) {
        row.id = slugify(row.label) || 'embed';
      }
      var editId = qs('fw-si-embed-edit-id') && qs('fw-si-embed-edit-id').value;
      var wasEdit = !!editId;
      if (editId) {
        embeds = embeds.map(function (x) {
          if (x.id === editId) {
            if (!row.id) {
              row.id = editId;
            }
            return row;
          }
          return x;
        });
        var seen = {};
        embeds = embeds.filter(function (x) {
          if (seen[x.id]) {
            return false;
          }
          seen[x.id] = true;
          return true;
        });
      } else {
        // Quiet submit: if same id already exists, update it instead of creating -2.
        if (quiet) {
          var existingIdx = -1;
          var ei;
          for (ei = 0; ei < embeds.length; ei++) {
            if (embeds[ei].id === row.id) {
              existingIdx = ei;
              break;
            }
          }
          if (existingIdx >= 0) {
            embeds[existingIdx] = row;
            wasEdit = true;
          } else {
            embeds.push(row);
          }
        } else {
          var base = row.id;
          var n = 2;
          while (
            embeds.some(function (x) {
              return x.id === row.id;
            })
          ) {
            row.id = base.slice(0, 56) + '-' + n;
            n++;
          }
          embeds.push(row);
        }
      }
      syncJson();
      renderList();
      if (resetAfter) {
        resetForm();
      }
      if (!quiet) {
        setStatus(
          wasEdit
            ? i18n.updated || 'Updated in the list. Click “Save Changes” to persist permanently.'
            : i18n.added || 'Added to the list. Click “Save Changes” to persist permanently.',
          false
        );
      }
      return true;
    }
    function saveFromForm() {
      commitFormToEmbeds({ quiet: false, requireValid: true, resetAfter: true });
    }

    // Events
    if (qs('fw-si-embed-all')) {
      qs('fw-si-embed-all').addEventListener('change', updatePartVsAll);
    }
    root.querySelectorAll('.fw-si-embed-part').forEach(function (cb) {
      cb.addEventListener('change', function () {
        if (qs('fw-si-embed-all')) {
          qs('fw-si-embed-all').checked = false;
        }
        // When enabling Products with no prior selection, default to all categories.
        if (cb.id === 'fw-si-embed-products' && cb.checked) {
          var noneChecked = true;
          var cbs = allCatCbs();
          var allCats = qs('fw-si-embed-cats-all');
          var j;
          for (j = 0; j < cbs.length; j++) {
            if (cbs[j].checked) {
              noneChecked = false;
              break;
            }
          }
          if (noneChecked && allCats && !allCats.checked) {
            applyAllCatsMode(true);
          }
        }
        updatePartVsAll();
      });
    });
    if (qs('fw-si-embed-media-all')) {
      qs('fw-si-embed-media-all').addEventListener('change', function () {
        root.querySelectorAll('.fw-si-embed-media-type-cb').forEach(function (cb) {
          cb.checked = qs('fw-si-embed-media-all').checked;
          cb.disabled = !canEdit || qs('fw-si-embed-media-all').checked;
        });
      });
    }
    root.querySelectorAll('.fw-si-embed-media-type-cb').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var allCb = qs('fw-si-embed-media-all');
        if (allCb) {
          allCb.checked = false;
        }
        cb.disabled = !canEdit;
        var allOn = true;
        root.querySelectorAll('.fw-si-embed-media-type-cb').forEach(function (c) {
          if (!c.checked) {
            allOn = false;
          }
        });
        if (allOn && allCb) {
          allCb.checked = true;
          root.querySelectorAll('.fw-si-embed-media-type-cb').forEach(function (c) {
            c.disabled = !canEdit || true;
          });
        }
      });
    });
    if (qs('fw-si-embed-cats-all')) {
      qs('fw-si-embed-cats-all').addEventListener('change', function () {
        applyAllCatsMode(!!qs('fw-si-embed-cats-all').checked);
      });
    }
    root.querySelectorAll('.fw-si-embed-cat-cb').forEach(function (cb) {
      cb.addEventListener('change', function () {
        onParentCatToggle(cb);
      });
    });
    if (qs('fw-si-embed-cat-filter')) {
      qs('fw-si-embed-cat-filter').addEventListener('input', applyCatFilter);
    }
    if (qs('fw-si-embed-label')) {
      qs('fw-si-embed-label').addEventListener('input', function () {
        if (qs('fw-si-embed-slug') && !qs('fw-si-embed-edit-id').value) {
          qs('fw-si-embed-slug').value = slugify(qs('fw-si-embed-label').value);
        }
        updatePreview();
      });
    }
    if (qs('fw-si-embed-slug')) {
      qs('fw-si-embed-slug').addEventListener('input', updatePreview);
    }
    if (qs('fw-si-embed-save-btn')) {
      qs('fw-si-embed-save-btn').addEventListener('click', saveFromForm);
    }
    if (qs('fw-si-embed-reset-btn')) {
      qs('fw-si-embed-reset-btn').addEventListener('click', resetForm);
    }
    if (qs('fw-si-embed-copy-preview')) {
      qs('fw-si-embed-copy-preview').addEventListener('click', function () {
        var sc = qs('fw-si-embed-shortcode-preview');
        if (sc) {
          copyText(sc.textContent, qs('fw-si-embed-copy-preview'));
        }
      });
    }

    // Prefer server-rendered JSON as source of truth after full save
    if (jsonInput && jsonInput.value) {
      try {
        var parsed = JSON.parse(jsonInput.value);
        if (Array.isArray(parsed)) {
          embeds = parsed;
        }
      } catch (err) {
        /* keep data.embeds */
      }
    }
    // Before options.php save: commit a filled builder draft into the hidden JSON
    // so floating "Save Changes" alone works without a separate "Add to list" click.
    var optsForm = root.closest('form');
    if (optsForm) {
      optsForm.addEventListener(
        'submit',
        function () {
          commitFormToEmbeds({ quiet: true, requireValid: true, resetAfter: false });
          syncJson();
          // Ensure disabled category checkboxes do not matter — embeds JSON is the source.
          if (jsonInput && !jsonInput.disabled) {
            /* always enabled */
          }
        },
        true
      );
    }
    // Warm cat cache for hierarchy once.
    allCatCbs();
    renderList();
    resetForm();
  })();
})();

// Open Crawl > Inclusion from API cap guidance (dialog or usage notice).
function fwSiOpenCrawlInclusion() {
  var drawer = document.getElementById('lock-drawer');
  if (!drawer) {
    return;
  }
  drawer.classList.add('is-open');

  var edge = drawer.querySelector('.fw-drawer-edge');
  if (edge) {
    edge.setAttribute('aria-expanded', 'true');
    var label = edge.querySelector('.fw-drawer-label');
    if (label && window.fwSiData && fwSiData.i18nCollapse) {
      label.textContent = fwSiData.i18nCollapse;
    }
  }

  var crawlTab = drawer.querySelector('#lock-drawer-tabs a[data-subtab="crawl-settings"]');
  if (crawlTab) {
    crawlTab.click();
  }
  var inclusionTab = drawer.querySelector(
    '.fw-si-subtab-panel[data-subtab="crawl-settings"] a[data-subtab="index-inclusion"]'
  );
  if (inclusionTab) {
    inclusionTab.click();
  }

  var panel = document.querySelector(
    '.fw-si-subtab-panel[data-subtab="index-inclusion"]'
  );
  var table = document.getElementById('fw-si-inclusion-table');
  var target = table || panel;
  if (target && target.scrollIntoView) {
    target.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
  if (panel) {
    panel.classList.remove('fw-si-focus-highlight');
    void panel.offsetWidth;
    panel.classList.add('fw-si-focus-highlight');
    window.setTimeout(function () {
      panel.classList.remove('fw-si-focus-highlight');
    }, 2400);
  }
  window.location.hash = 'index-inclusion';
}

(function () {
  document.addEventListener('click', function (event) {
    var link = event.target && event.target.closest
      ? event.target.closest('.fw-si-open-crawl-settings')
      : null;
    if (!link) return;
    event.preventDefault();

    if (link.closest('#fw-si-plan-limit-dialog')) {
      fwSiHidePlanLimitDialog();
      fwSiReleaseReindexTempLock();
    }

    fwSiOpenCrawlInclusion();
  });
})();

// All Tab Results panel (SERP > Layout and the Predictive Search override): mode, reorder, lock.
(function () {
  var i18n = (window.fwSiData && fwSiData.allTab) ? fwSiData.allTab : {};

  function panelLocked(panel) {
    // Settings Lock (and read-only edit sessions) disable the move buttons; drag follows them.
    var btn = panel.querySelector('.fw-si-all-tab__move');
    return !!(btn && btn.disabled);
  }

  function announce(panel, row) {
    var status = panel.querySelector('.fw-si-all-tab__status');
    if (!status || !row) {
      return;
    }
    var rows = panel.querySelectorAll('.fw-si-all-tab__row');
    var pos = 0;
    for (var i = 0; i < rows.length; i++) {
      if (rows[i] === row) {
        pos = i + 1;
      }
    }
    var msg = i18n.moved || '%1$s: position %2$d of %3$d';
    status.textContent = msg
      .replace('%1$s', row.getAttribute('data-label') || '')
      .replace('%2$d', String(pos))
      .replace('%3$d', String(rows.length));
  }

  function initPanel(panel) {
    if (panel.getAttribute('data-fw-si-all-tab-ready') === '1') {
      return;
    }
    panel.setAttribute('data-fw-si-all-tab-ready', '1');
    var tbody = panel.querySelector('.fw-si-all-tab__rows');

    panel.addEventListener('change', function (event) {
      var t = event.target;
      if (t && t.type === 'radio' && /\[mode\]$/.test(t.name || '') && t.checked) {
        panel.setAttribute('data-mode', t.value === 'group' ? 'group' : 'score');
      }
    });

    panel.addEventListener('click', function (event) {
      var btn = event.target && event.target.closest ? event.target.closest('.fw-si-all-tab__move') : null;
      if (!btn || btn.disabled) {
        return;
      }
      event.preventDefault();
      var row = btn.closest('.fw-si-all-tab__row');
      if (!row) {
        return;
      }
      if (btn.getAttribute('data-dir') === 'up') {
        var prev = row.previousElementSibling;
        if (prev) {
          row.parentNode.insertBefore(row, prev);
        }
      } else {
        var next = row.nextElementSibling;
        if (next) {
          row.parentNode.insertBefore(next, row);
        }
      }
      btn.focus();
      announce(panel, row);
    });

    if (tbody && window.jQuery && jQuery.fn && jQuery.fn.sortable) {
      var $tbody = jQuery(tbody);
      $tbody.sortable({
        items: '> tr',
        handle: '.fw-si-all-tab__handle',
        axis: 'y',
        containment: 'parent',
        tolerance: 'pointer',
        helper: function (e, tr) {
          var $orig = tr.children();
          var $helper = tr.clone();
          $helper.children().each(function (index) {
            jQuery(this).width($orig.eq(index).width());
          });
          return $helper;
        },
        update: function (e, ui) {
          announce(panel, ui.item && ui.item[0]);
        }
      });
      // Re-check the lock right before every drag (it can change without a page load).
      tbody.addEventListener('mousedown', function () {
        $tbody.sortable('option', 'disabled', panelLocked(panel));
      }, true);
      tbody.addEventListener('touchstart', function () {
        $tbody.sortable('option', 'disabled', panelLocked(panel));
      }, true);
    }
  }

  function initAll() {
    var panels = document.querySelectorAll('[data-fw-si-all-tab="1"]');
    for (var i = 0; i < panels.length; i++) {
      initPanel(panels[i]);
    }
  }

  // Predictive Search: "Same as results page" hides the dropdown's own panel.
  document.addEventListener('change', function (event) {
    var box = event.target;
    if (!box || box.id !== 'fw-si-live-all-same') {
      return;
    }
    var own = document.getElementById('fw-si-live-all-panel');
    if (own) {
      own.hidden = !!box.checked;
    }
  });

  // By-score help links to Ranking > Multipliers.
  document.addEventListener('click', function (event) {
    var link = event.target && event.target.closest ? event.target.closest('.fw-si-open-ranking-multipliers') : null;
    if (!link) {
      return;
    }
    event.preventDefault();
    var drawer = document.getElementById('lock-drawer');
    var rankTab = drawer ? drawer.querySelector('#lock-drawer-tabs a[data-subtab="ranking-settings"]') : null;
    if (rankTab) {
      rankTab.click();
    }
    var multTab = document.querySelector('.fw-si-subtab-panel[data-subtab="ranking-settings"] a[data-subtab="ranking-multipliers"]');
    if (multTab) {
      multTab.click();
    }
    var target = document.querySelector('.fw-si-subtab-panel[data-subtab="ranking-multipliers"]');
    if (target && target.scrollIntoView) {
      target.scrollIntoView({ block: 'start', behavior: 'smooth' });
    }
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();

// SERP > Highlight: dependent rows + color swatch/hex pair (same pattern as SERP Background).
(function () {
  function fwSiNormalizeHlHex(v) {
    v = String(v || '').replace(/^\s+|\s+$/g, '');
    if (!v) return '';
    if (v.charAt(0) !== '#') v = '#' + v;
    if (/^#([0-9A-Fa-f]{3})$/.test(v)) {
      return ('#' + v.charAt(1) + v.charAt(1) + v.charAt(2) + v.charAt(2) + v.charAt(3) + v.charAt(3)).toUpperCase();
    }
    if (/^#([0-9A-Fa-f]{6})$/.test(v)) return v.toUpperCase();
    return '';
  }
  function fwSiHexForColorInput(v) {
    var n = fwSiNormalizeHlHex(v);
    return n ? n.toLowerCase() : '#ffe58a';
  }
  document.addEventListener('change', function (event) {
    var box = event.target;
    if (!box || box.id !== 'fw-si-term-hl-results') return;
    var panel = document.getElementById('fw-si-term-highlight-panel');
    if (!panel) return;
    var rows = panel.querySelectorAll('.fw-si-term-hl-dependent');
    for (var i = 0; i < rows.length; i++) {
      rows[i].style.display = box.checked ? '' : 'none';
    }
  });
  function bindHlColor() {
    var root = document.getElementById('fw-si-term-highlight-panel');
    if (!root) return;
    var colorEl = root.querySelector('.fw-si-serp-theme-color');
    var hexEl = root.querySelector('.fw-si-serp-theme-hex');
    if (!colorEl || !hexEl || colorEl.getAttribute('data-fw-si-hl-bound')) return;
    colorEl.setAttribute('data-fw-si-hl-bound', '1');
    colorEl.addEventListener('input', function () {
      hexEl.value = String(colorEl.value || '').toUpperCase();
    });
    hexEl.addEventListener('input', function () {
      var v = fwSiNormalizeHlHex(hexEl.value);
      if (v) colorEl.value = fwSiHexForColorInput(v);
    });
    hexEl.addEventListener('blur', function () {
      var v = fwSiNormalizeHlHex(hexEl.value);
      if (v) {
        hexEl.value = v;
        colorEl.value = fwSiHexForColorInput(v);
      }
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindHlColor);
  } else {
    bindHlColor();
  }
})();

// SERP > Live Search: settings below the master checkbox only apply while it is on.
(function () {
  document.addEventListener('change', function (event) {
    var box = event.target;
    if (!box || box.id !== 'fw-si-live-enabled') return;
    var panel = document.getElementById('fw-si-live-search-panel');
    if (!panel) return;
    var rows = panel.querySelectorAll('.fw-si-live-dependent');
    for (var i = 0; i < rows.length; i++) {
      rows[i].style.display = box.checked ? '' : 'none';
    }
  });

  // Currently suggested: the x adds that search to Blocked words; it stops showing once settings are saved.
  document.addEventListener('click', function (event) {
    var btn = event.target && event.target.closest ? event.target.closest('.fw-si-live-past-block') : null;
    if (!btn || btn.disabled) return;
    event.preventDefault();
    var area = document.getElementById('fw-si-live-blocked');
    var q = btn.getAttribute('data-q') || '';
    if (!area || !q) return;
    var lines = area.value.split(/\r?\n/);
    var has = false;
    for (var i = 0; i < lines.length; i++) {
      if (lines[i].replace(/^\s+|\s+$/g, '').toLowerCase() === q.toLowerCase()) {
        has = true;
        break;
      }
    }
    if (!has) {
      area.value = area.value.replace(/\s+$/, '') + (area.value.replace(/\s+$/, '') ? '\n' : '') + q;
      area.dispatchEvent(new Event('input', { bubbles: true }));
      area.dispatchEvent(new Event('change', { bubbles: true }));
    }
    var chip = btn.closest('.fw-si-live-past-chip');
    if (chip) chip.className += ' is-blocked';
    btn.disabled = true;
    var note = document.getElementById('fw-si-live-past-save-note');
    if (note) note.hidden = false;
  });

  // Built-in offensive words: x allows a word (kept as an exception, so list updates still apply); the arrow blocks it again.
  document.addEventListener('click', function (event) {
    var btn = event.target && event.target.closest ? event.target.closest('.fw-si-live-builtin-toggle') : null;
    if (!btn || btn.disabled) return;
    event.preventDefault();
    var field = document.getElementById('fw-si-live-allowed');
    var word = btn.getAttribute('data-word') || '';
    if (!field || !word) return;
    var list = field.value ? field.value.split('\n') : [];
    var idx = list.indexOf(word);
    var chip = btn.closest('.fw-si-live-builtin-chip');
    if (idx === -1) {
      list.push(word);
      if (chip) chip.className += ' is-blocked';
      btn.innerHTML = '&#8634;';
      btn.setAttribute('aria-label', btn.getAttribute('data-restore-label') || '');
    } else {
      list.splice(idx, 1);
      if (chip) chip.className = chip.className.replace(/\s*is-blocked/g, '');
      btn.innerHTML = '&times;';
      btn.setAttribute('aria-label', btn.getAttribute('data-remove-label') || '');
    }
    field.value = list.join('\n');
    field.dispatchEvent(new Event('change', { bubbles: true }));
    var chips = document.querySelectorAll('.fw-si-live-builtin-chip.is-blocked');
    var info = document.getElementById('fw-si-live-builtin-removed');
    if (info) {
      info.hidden = chips.length === 0;
      var count = info.querySelector('.fw-si-live-builtin-count');
      if (count) count.textContent = String(chips.length);
    }
  });

  // Intent → Words: live conflict alerts (Keep / Ignore / Stop). Case is always folded.
  (function () {
    var keepEl = document.getElementById('fw-si-short-words-keep');
    var ignoreEl = document.getElementById('fw-si-short-words-ignore');
    var stopEl = document.getElementById('fw-si-stop-words');
    if (!keepEl || !ignoreEl) return;
    var cfg = (typeof fwSiData !== 'undefined' && fwSiData.shortWords) ? fwSiData.shortWords : null;
    if (!cfg) return;

    function parseWordLines(raw, mode) {
      // mode: 'keep' = two-letter only; 'short' = 1–3 letter (ignore); 'stop' = any letters word
      var out = {};
      var lines = String(raw || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
      var i, w;
      for (i = 0; i < lines.length; i++) {
        w = String(lines[i] || '').replace(/^\s+|\s+$/g, '').toLowerCase();
        if (!w || w.charAt(0) === '#') continue;
        if (mode === 'stop') {
          if (!/^[a-z]+$/.test(w)) continue;
        } else if (mode === 'keep') {
          if (!/^[a-z]{2}$/.test(w)) continue;
        } else if (!/^[a-z]{1,3}$/.test(w)) {
          continue;
        }
        out[w] = true;
      }
      return out;
    }

    function setAlert(el, className, text) {
      if (!el) return;
      el.innerHTML = '';
      if (!text) return;
      var box = document.createElement('div');
      box.className = 'notice notice-' + className + ' inline';
      var p = document.createElement('p');
      p.textContent = text;
      box.appendChild(p);
      el.appendChild(box);
    }

    function fmt(tpl, words) {
      if (!tpl || !words || !words.length) return '';
      return tpl.replace('%s', words.join(', '));
    }

    function refresh() {
      var keep = parseWordLines(keepEl.value, 'keep');
      var ignore = parseWordLines(ignoreEl.value, 'short');
      var stop = stopEl ? parseWordLines(stopEl.value, 'stop') : {};
      var never = {};
      var auto = {};
      var i, w;
      var neverList = cfg.never || [];
      var autoList = cfg.auto || [];
      for (i = 0; i < neverList.length; i++) never[String(neverList[i])] = true;
      for (i = 0; i < autoList.length; i++) auto[String(autoList[i])] = true;

      var keepIgnore = [];
      var keepStop = [];
      var keepNever = [];
      var ignoreKeep = [];
      var ignoreOnly = [];
      var showCase = false;

      for (w in keep) {
        if (!Object.prototype.hasOwnProperty.call(keep, w)) continue;
        if (ignore[w]) keepIgnore.push(w);
        if (stop[w] && !ignore[w]) keepStop.push(w);
        if (never[w] && !ignore[w]) keepNever.push(w);
        if (w === 'it' || w === 'us' || w === 'in') showCase = true;
      }
      for (w in ignore) {
        if (!Object.prototype.hasOwnProperty.call(ignore, w)) continue;
        if (keep[w]) ignoreKeep.push(w);
        if (!keep[w] && !auto[w]) ignoreOnly.push(w);
      }
      keepIgnore.sort();
      keepStop.sort();
      keepNever.sort();
      ignoreKeep.sort();
      ignoreOnly.sort();

      var keepBits = [];
      if (keepIgnore.length) keepBits.push(fmt(cfg.i18nKeepIgnore, keepIgnore));
      if (keepStop.length) keepBits.push(fmt(cfg.i18nKeepStop, keepStop));
      if (keepNever.length) keepBits.push(fmt(cfg.i18nKeepNever, keepNever));
      if (showCase && cfg.i18nCaseNote) keepBits.push(cfg.i18nCaseNote);
      setAlert(
        document.getElementById('fw-si-short-words-keep-alerts'),
        keepIgnore.length ? 'error' : (keepNever.length || keepStop.length ? 'warning' : 'info'),
        keepBits.join(' ')
      );

      var ignBits = [];
      if (ignoreKeep.length) ignBits.push(fmt(cfg.i18nIgnoreKeep, ignoreKeep));
      if (ignoreOnly.length) ignBits.push(fmt(cfg.i18nIgnoreOnly, ignoreOnly));
      setAlert(
        document.getElementById('fw-si-short-words-ignore-alerts'),
        ignoreKeep.length ? 'error' : 'info',
        ignBits.join(' ')
      );

      setAlert(
        document.getElementById('fw-si-short-words-stop-alerts'),
        keepStop.length ? 'warning' : 'info',
        keepStop.length ? fmt(cfg.i18nKeepStop, keepStop) : ''
      );
    }

    keepEl.addEventListener('input', refresh);
    ignoreEl.addEventListener('input', refresh);
    if (stopEl) stopEl.addEventListener('input', refresh);
    refresh();
  })();
})();
