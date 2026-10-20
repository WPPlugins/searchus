/**
 * FunnelWon SERP media modal (PDF/DOC/VIDEO/AUDIO).
 * ES5-compatible; no build step required.
 */
/* global fwSiMediaModalI18n */
(function() {
  /**
   * SVG elements expose className as SVGAnimatedString; coerce for class matching.
   *
   * @param {Node} node DOM node.
   * @return {string}
   */
  function domClassNameString(node) {
    if (!node || !node.className) {
      return '';
    }
    var cn = node.className;
    if (typeof cn === 'string') {
      return cn;
    }
    if (cn.baseVal !== undefined && cn.baseVal !== null) {
      return String(cn.baseVal);
    }
    return String(cn);
  }

  function closestByClass(node, className) {
    while (node && node !== document) {
      var cls = domClassNameString(node);
      if (cls && (' ' + cls + ' ').indexOf(' ' + className + ' ') !== -1) {
        return node;
      }
      node = node.parentNode;
    }
    return null;
  }

  function setText(node, text) {
    if (!node) return;
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
    node.appendChild(document.createTextNode(text));
  }

  function clearNode(node) {
    if (!node) return;
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  var FW_SI_ICON_EXPAND = 'data:image/png;base64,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';
  var FW_SI_ICON_CONTRACT = 'data:image/png;base64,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';

  function buildToggleIcon(expanded) {
    var img = document.createElement('img');
    img.className = 'fw-si-media-modal__toggle-icon';
    img.setAttribute('alt', '');
    img.setAttribute('aria-hidden', 'true');
    img.src = expanded ? FW_SI_ICON_CONTRACT : FW_SI_ICON_EXPAND;
    return img;
  }

  function getFilenameFromUrl(url) {
    if (!url) return '';
    var cleaned = String(url).replace(/[?#].*$/, '');
    var slashIndex = cleaned.lastIndexOf('/');
    var filename = slashIndex >= 0 ? cleaned.substring(slashIndex + 1) : cleaned;
    if (!filename) return '';
    try {
      filename = decodeURIComponent(filename);
    } catch (e) {}
    return filename;
  }

  function hasClass(node, className) {
    var cls = domClassNameString(node);
    if (!cls) return false;
    return (' ' + cls + ' ').indexOf(' ' + className + ' ') !== -1;
  }

  function addClass(node, className) {
    if (!node || hasClass(node, className)) return;
    node.className += (node.className ? ' ' : '') + className;
  }

  function removeClass(node, className) {
    if (!node || !node.className) return;
    var rx = new RegExp('(^|\\s)' + className + '(?=\\s|$)', 'g');
    node.className = node.className.replace(rx, ' ').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
  }

  function createPreviewNode(type, url, videoEmbedAccessibleTitle, captionTracks) {
    var node;
    if (type === 'image') {
      node = document.createElement('img');
      node.className = 'fw-si-media-modal__image';
      node.src = url;
      node.alt = '';
      return node;
    }
    if (type === 'video') {
      node = document.createElement('video');
      node.setAttribute('controls', 'controls');
      node.setAttribute('playsinline', 'playsinline');
      node.setAttribute('preload', 'metadata');
      node.className = 'fw-si-media-modal__video';
      node.src = url;
      if (captionTracks && captionTracks.length) {
        for (var ci = 0; ci < captionTracks.length; ci++) {
          var ct = captionTracks[ci];
          var track = document.createElement('track');
          track.kind = ct.kind || 'captions';
          track.src = ct.url;
          track.srclang = ct.srclang || 'en';
          track.label = ct.label || 'Captions';
          if (ci === 0) {
            track.default = true;
          }
          node.appendChild(track);
        }
        var vidRef = node;
        vidRef.addEventListener('loadedmetadata', function() {
          if (vidRef.textTracks && vidRef.textTracks.length) {
            vidRef.textTracks[0].mode = 'showing';
          }
        });
      }
      return node;
    }
    if (type === 'video_embed') {
      node = document.createElement('iframe');
      node.className = 'fw-si-media-modal__iframe fw-si-media-modal__iframe--video-embed';
      node.setAttribute('title', 'Embedded video');
      node.setAttribute('allow', 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share');
      node.setAttribute('allowfullscreen', 'allowfullscreen');
      node.setAttribute('loading', 'eager');
      node.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
      node.src = url;
      return node;
    }
    if (type === 'audio') {
      node = document.createElement('audio');
      node.setAttribute('controls', 'controls');
      node.className = 'fw-si-media-modal__audio';
      node.src = url;
      return node;
    }
    node = document.createElement('iframe');
    node.className = 'fw-si-media-modal__iframe';
    node.setAttribute('title', type === 'pdf' ? 'PDF preview' : 'Document preview');
    node.setAttribute('loading', 'eager');
    node.setAttribute('referrerpolicy', 'no-referrer-when-downgrade');
    node.src = url;
    return node;
  }

  function parseCaptionTracks(raw) {
    if (!raw) return [];
    var parsed;
    try {
      parsed = JSON.parse(raw);
    } catch (e) {
      return [];
    }
    if (!parsed || !parsed.length) return [];
    var out = [];
    for (var i = 0; i < parsed.length; i++) {
      var t = parsed[i];
      if (t && typeof t === 'object' && typeof t.url === 'string' && t.url) {
        out.push(t);
      }
    }
    return out;
  }

  function parseVariantUrls(raw) {
    if (!raw) return [];
    var parsed;
    try {
      parsed = JSON.parse(raw);
    } catch (e) {
      return [];
    }
    if (!parsed || !parsed.length) return [];
    var out = [];
    for (var i = 0; i < parsed.length; i++) {
      if (typeof parsed[i] === 'string' && parsed[i]) out.push(parsed[i]);
    }
    return out;
  }

  function uniqueUrls(urls) {
    var out = [];
    var seen = {};
    for (var i = 0; i < urls.length; i++) {
      var u = String(urls[i] || '');
      if (!u || seen[u]) continue;
      seen[u] = true;
      out.push(u);
    }
    return out;
  }

  function getVariantLabel(url, index) {
    var cleaned = String(url || '').replace(/[?#].*$/, '');
    var dot = cleaned.lastIndexOf('.');
    if (dot > -1 && dot < cleaned.length - 1) {
      return cleaned.substring(dot + 1).toUpperCase();
    }
    return 'Option ' + (index + 1);
  }

  function getVideoExt(url) {
    var cleaned = String(url || '').replace(/[?#].*$/, '');
    var dot = cleaned.lastIndexOf('.');
    if (dot > -1 && dot < cleaned.length - 1) {
      return cleaned.substring(dot + 1).toLowerCase();
    }
    return '';
  }

  function pickDefaultVideoUrl(urls) {
    if (!urls || !urls.length) return '';
    for (var i = 0; i < urls.length; i++) {
      if (getVideoExt(urls[i]) === 'mp4') return urls[i];
    }
    return urls[0];
  }

  var mediaModalReady = false;

  function initMediaModal() {
    var modal = document.getElementById('fw-si-media-modal');
    if (!modal || mediaModalReady) return;
    mediaModalReady = true;
    if (modal.parentNode !== document.body) {
      document.body.appendChild(modal);
    }

    var titleNode = modal.querySelector('.fw-si-media-modal__title');
    var bodyNode = modal.querySelector('.fw-si-media-modal__body');
    var closeBtn = modal.querySelector('.fw-si-media-modal__close');
    var expandBtn = modal.querySelector('.fw-si-media-modal__toggle-size');
    var openNew = modal.querySelector('.fw-si-media-modal__open-new');
    var containerLink = modal.querySelector('.fw-si-media-modal__container-link');
    var footerNode = modal.querySelector('.fw-si-media-modal__footer');
    var lastFocused = null;
    var currentType = '';
    var variantWrap = null;

    function setExpanded(expanded) {
      if (expanded) {
        addClass(modal, 'is-fullscreen');
      } else {
        removeClass(modal, 'is-fullscreen');
      }
      if (expandBtn) {
        expandBtn.setAttribute('data-fw-si-modal-expand', expanded ? '1' : '0');
        expandBtn.setAttribute('aria-label', expanded ? 'Restore window size' : 'Expand to full screen');
        expandBtn.setAttribute('title', expanded ? 'Restore window size' : 'Expand to full screen');
        clearNode(expandBtn);
        expandBtn.appendChild(buildToggleIcon(expanded));
      }
    }

    function toggleExpanded() {
      setExpanded(!hasClass(modal, 'is-fullscreen'));
    }

    function clearVariantOptions() {
      if (variantWrap && variantWrap.parentNode) {
        variantWrap.parentNode.removeChild(variantWrap);
      }
      variantWrap = null;
    }

    function setActiveVariant(url) {
      if (!variantWrap) return;
      var buttons = variantWrap.querySelectorAll('.fw-si-media-modal__variant-btn');
      for (var i = 0; i < buttons.length; i++) {
        var btn = buttons[i];
        if (btn.getAttribute('data-fw-si-variant-url') === url) {
          addClass(btn, 'is-active');
        } else {
          removeClass(btn, 'is-active');
        }
      }
    }

    function switchPreviewSource(url) {
      if (!url || currentType !== 'video') return;
      var mediaNode = bodyNode.querySelector('video');
      if (!mediaNode) return;
      mediaNode.src = url;
      if (typeof mediaNode.load === 'function') mediaNode.load();
      if (openNew) openNew.setAttribute('href', url);
      setActiveVariant(url);
      var filename = getFilenameFromUrl(url);
      if (filename) setText(titleNode, filename);
    }

    function renderVariantOptions(type, mediaUrl, variantUrls) {
      clearVariantOptions();
      if (type !== 'video') return;
      var merged = uniqueUrls([mediaUrl].concat(variantUrls || []));
      if (merged.length <= 1) return;

      variantWrap = document.createElement('div');
      variantWrap.className = 'fw-si-media-modal__variants';
      var label = document.createElement('span');
      label.className = 'fw-si-media-modal__variants-label';
      label.appendChild(document.createTextNode('Formats:'));
      variantWrap.appendChild(label);

      for (var i = 0; i < merged.length; i++) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'fw-si-media-modal__variant-btn';
        btn.setAttribute('data-fw-si-variant-url', merged[i]);
        btn.appendChild(document.createTextNode(getVariantLabel(merged[i], i)));
        variantWrap.appendChild(btn);
      }
      if (footerNode) footerNode.insertBefore(variantWrap, footerNode.firstChild);
      setActiveVariant(mediaUrl);
    }

    function closeModal() {
      var media = bodyNode.querySelector('audio, video');
      if (media) {
        try { media.pause(); } catch (ignore) {}
        media.removeAttribute('src');
        try { media.load(); } catch (ignore) {}
      }
      removeClass(modal, 'is-open');
      setExpanded(false);
      removeClass(document.body, 'fw-si-modal-open');
      clearNode(bodyNode);
      clearVariantOptions();
      currentType = '';
      if (containerLink) {
        containerLink.style.display = 'none';
        containerLink.removeAttribute('href');
      }
      if (openNew) {
        openNew.removeAttribute('href');
      }
      if (lastFocused && typeof lastFocused.focus === 'function') {
        lastFocused.focus();
      }
    }

    function openModal(type, mediaUrl, containerUrl, variantUrls, injectionModalTitle, captionTracks) {
      if (!mediaUrl) return;
      lastFocused = document.activeElement;
      currentType = type;
      var mergedVideoUrls = type === 'video' ? uniqueUrls([mediaUrl].concat(variantUrls || [])) : [];
      var defaultVideoUrl = type === 'video' ? pickDefaultVideoUrl(mergedVideoUrls) : '';
      var initialUrl = (type === 'video' && defaultVideoUrl) ? defaultVideoUrl : mediaUrl;

      var customInjTitle =
        injectionModalTitle &&
        String(injectionModalTitle).replace(/^\s+|\s+$/g, '') !== ''
          ? String(injectionModalTitle).replace(/^\s+|\s+$/g, '')
          : '';
      var label = getFilenameFromUrl(initialUrl);
      if (type === 'video_embed' && customInjTitle !== '') {
        label = customInjTitle;
      } else if (!label) {
        label = 'Media Preview';
        if (type === 'image') label = 'Image Preview';
        if (type === 'pdf') label = 'PDF Preview';
        if (type === 'document') label = 'Document Preview';
        if (type === 'video') label = 'Video Preview';
        if (type === 'video_embed') label = 'Embedded video';
        if (type === 'audio') label = 'Audio Preview';
      }
      setText(titleNode, label);

      clearNode(bodyNode);
      var previewNode = createPreviewNode(
        type,
        initialUrl,
        type === 'video_embed' ? label : '',
        type === 'video' ? (captionTracks || []) : []
      );
      bodyNode.appendChild(previewNode);
      renderVariantOptions(type, initialUrl, mergedVideoUrls);

      if (type === 'video' && previewNode && previewNode.tagName && String(previewNode.tagName).toLowerCase() === 'video') {
        previewNode.addEventListener('error', function() {
          var failedUrl = (previewNode && (previewNode.currentSrc || previewNode.src)) ? (previewNode.currentSrc || previewNode.src) : initialUrl;
          clearNode(bodyNode);
          var fallback = document.createElement('div');
          fallback.className = 'fw-si-media-modal__fallback';
          var msg = document.createElement('p');
          msg.appendChild(document.createTextNode('This video format may not be supported by your browser.'));
          var openLink = document.createElement('a');
          openLink.className = 'fw-si-media-modal__action fw-si-media-modal__action--primary';
          openLink.setAttribute('href', failedUrl);
          openLink.setAttribute('target', '_blank');
          openLink.setAttribute('rel', 'noopener noreferrer');
          openLink.appendChild(document.createTextNode('Open in new tab'));
          fallback.appendChild(msg);
          fallback.appendChild(openLink);
          bodyNode.appendChild(fallback);
        });
      }

      if (type === 'audio' && previewNode && previewNode.tagName && String(previewNode.tagName).toLowerCase() === 'audio') {
        previewNode.addEventListener('error', function() {
          var failedUrl = (previewNode && (previewNode.currentSrc || previewNode.src)) ? (previewNode.currentSrc || previewNode.src) : initialUrl;
          clearNode(bodyNode);
          var fallback = document.createElement('div');
          fallback.className = 'fw-si-media-modal__fallback';
          var msg = document.createElement('p');
          msg.appendChild(document.createTextNode('This audio format may not be supported by your browser.'));
          var openLink = document.createElement('a');
          openLink.className = 'fw-si-media-modal__action fw-si-media-modal__action--primary';
          openLink.setAttribute('href', failedUrl);
          openLink.setAttribute('target', '_blank');
          openLink.setAttribute('rel', 'noopener noreferrer');
          openLink.appendChild(document.createTextNode('Open in new tab'));
          fallback.appendChild(msg);
          fallback.appendChild(openLink);
          bodyNode.appendChild(fallback);
        });
      }

      if (openNew) {
        openNew.setAttribute('href', initialUrl);
      }

      if (containerLink && containerUrl && containerUrl !== mediaUrl) {
        containerLink.setAttribute('href', containerUrl);
        containerLink.style.display = 'inline-flex';
      } else if (containerLink) {
        containerLink.style.display = 'none';
      }

      modal.removeAttribute('hidden');
      modal.style.cssText = '';
      addClass(modal, 'is-open');
      setExpanded(type === 'pdf');
      addClass(document.body, 'fw-si-modal-open');
      if (closeBtn && typeof closeBtn.focus === 'function') {
        closeBtn.focus();
      }
    }

    // Capture phase: run before bubble listeners (e.g. analytics) so preventDefault always wins.
    document.addEventListener(
      'click',
      function(event) {
      var target = closestByClass(event.target, 'fw-si-media-open');
      if (!target) {
        var variantBtn = closestByClass(event.target, 'fw-si-media-modal__variant-btn');
        if (variantBtn && variantBtn.getAttribute) {
          event.preventDefault();
          switchPreviewSource(variantBtn.getAttribute('data-fw-si-variant-url') || '');
          return;
        }
        if (closestByClass(event.target, 'fw-si-media-modal__toggle-size')) {
          event.preventDefault();
          toggleExpanded();
          return;
        }
        if (
          closestByClass(event.target, 'fw-si-media-modal__close') ||
          closestByClass(event.target, 'fw-si-media-modal__backdrop') ||
          (event.target && event.target.getAttribute && event.target.getAttribute('data-fw-si-modal-close') === '1')
        ) {
          event.preventDefault();
          closeModal();
        }
        return;
      }

      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
        return;
      }

      var type = target.getAttribute('data-media-modal');
      var mediaUrl = target.getAttribute('data-media-url') || target.getAttribute('href');
      if (!type || !mediaUrl) return;

      if (type === 'document') {
        event.preventDefault();
        var confirmDoc = (typeof fwSiMediaModalI18n !== 'undefined' && fwSiMediaModalI18n.confirmOpenDownload) ? fwSiMediaModalI18n.confirmOpenDownload : 'This document will open/download now. Continue?';
        var wantsDownload = window.confirm(confirmDoc);
        if (wantsDownload) {
          window.location.assign(mediaUrl);
        }
        return;
      }

      event.preventDefault();
      var injTitle = target.getAttribute('data-media-modal-title');
      if (!injTitle) {
        injTitle = '';
      }
      openModal(
        type,
        mediaUrl,
        target.getAttribute('data-container-url') || '',
        parseVariantUrls(target.getAttribute('data-media-variants') || ''),
        injTitle,
        parseCaptionTracks(target.getAttribute('data-media-captions') || '')
      );
      },
      true
    );

    document.addEventListener('keydown', function(event) {
      if (!modal || !hasClass(modal, 'is-open')) return;
      if (event.key === 'Escape' || event.keyCode === 27) {
        closeModal();
      }
    });

    openRequestedMedia();
  }

  /**
   * ?fw_media=<attachment id> (sent by live search): open that result's viewer as if it was clicked.
   * The parameter is then dropped from the address so a refresh doesn't reopen it.
   */
  function openRequestedMedia() {
    var match = /[?&]fw_media=(\d+)/.exec(window.location.search);
    if (!match) return;
    if (window.history && window.history.replaceState) {
      var cleaned = window.location.search.replace(/([?&])fw_media=\d+&?/, '$1').replace(/[?&]$/, '');
      window.history.replaceState(null, '', window.location.pathname + cleaned + window.location.hash);
    }
    var article = document.getElementById('post-' + match[1]);
    var opener = article ? article.querySelector('.fw-si-media-open') : null;
    if (opener) {
      opener.click();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMediaModal);
  } else {
    initMediaModal();
  }
  // Results updated in place: the viewer's click handling is page-wide, so it only needs setting up
  // when the page first loaded without results (no viewer markup yet).
  document.addEventListener('fw-si-serp-updated', initMediaModal);
})();
