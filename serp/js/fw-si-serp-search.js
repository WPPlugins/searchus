/**
 * FunnelWon SERP search box — clear (X) button, icon behavior, and URL sync on back/forward.
 */
(function() {
  function getQueryParam(name) {
    var search = window.location.search;
    if (!search) return '';
    var params = search.slice(1).split('&');
    for (var i = 0; i < params.length; i++) {
      var pair = params[i].split('=');
      if (pair[0] === name) {
        return decodeURIComponent((pair[1] || '').replace(/\+/g, ' '));
      }
    }
    return '';
  }

  function syncSearchInputFromUrl() {
    var form = document.querySelector('.fw-si-serp-search-form');
    if (!form) return;
    var input = form.querySelector('.fw-si-serp-search-input');
    var clearBtn = form.querySelector('.fw-si-serp-search-clear');
    if (!input) return;
    var s = getQueryParam('s');
    var view = getQueryParam('view');
    input.value = s;
    var viewInput = form.querySelector('input[name="view"]');
    if (viewInput) {
      viewInput.value = view || viewInput.value;
    }
    if (clearBtn) clearBtn.style.display = input.value ? 'flex' : 'none';
  }

  function init() {
    var form = document.querySelector('.fw-si-serp-search-form');
    if (!form) return;

    var input = form.querySelector('.fw-si-serp-search-input');
    var clearBtn = form.querySelector('.fw-si-serp-search-clear');
    if (!input || !clearBtn) return;

    function toggleClear() {
      clearBtn.style.display = input.value ? 'flex' : 'none';
    }

    clearBtn.addEventListener('click', function() {
      input.value = '';
      input.focus();
      clearBtn.style.display = 'none';
    });

    // Text the visitor typed that hasn't been searched yet; the URL sync below must leave it alone
    // (on phones the box loses focus when results put the keyboard away).
    var edited = false;
    input.addEventListener('input', function() {
      edited = true;
      toggleClear();
    });
    input.addEventListener('keyup', toggleClear);
    toggleClear();
    document.addEventListener('fw-si-serp-updated', function() {
      edited = false;
      toggleClear();
    });

    // Blank search: stay put instead of reloading an empty results page.
    form.addEventListener('submit', function(e) {
      if (input.value.replace(/^\s+|\s+$/g, '') === '') {
        e.preventDefault();
        input.focus();
      }
    });

    window.addEventListener('popstate', function() {
      edited = false;
      syncSearchInputFromUrl();
    });
    window.addEventListener('pageshow', function(event) {
      if (event.persisted) {
        edited = false;
        syncSearchInputFromUrl();
      }
    });

    // URL is source of truth while the visitor isn't editing: show the URL value.
    setInterval(function() {
      if (input && document.activeElement !== input && !edited) {
        var expected = getQueryParam('s');
        if (input.value !== expected) {
          input.value = expected;
          toggleClear();
        }
      }
    }, 300);

    initContinuousScroll();
    setTimeout(captureVideoThumbs, 60);
  }

    // Continuous scroll: progressively reveal hidden result cards.
    function initContinuousScroll() {
      var container = document.querySelector('.fw-si-serp-results[data-pagination-mode="continuous"]');
      if (!container || container.getAttribute('data-fw-si-scroll-ready') === '1') return;
      container.setAttribute('data-fw-si-scroll-ready', '1');

      var sentinel = document.querySelector('.fw-si-serp-load-more-sentinel');
      if (!sentinel) return;

      var batchSize = parseInt(container.getAttribute('data-page-size') || '0', 10);
      if (!batchSize || batchSize < 1) batchSize = 6;

      function revealBatch() {
        var hidden = container.querySelectorAll('.fw-si-serp-result--lazy');
        if (!hidden || !hidden.length) return false;
        var shown = 0;
        for (var i = 0; i < hidden.length && shown < batchSize; i++) {
          hidden[i].removeAttribute('style');
          hidden[i].className = hidden[i].className.replace(/\s*fw-si-serp-result--lazy\b/, '');
          shown++;
        }
        if (container.querySelectorAll('.fw-si-serp-result--lazy').length === 0 && sentinel.parentNode) {
          sentinel.parentNode.removeChild(sentinel);
        }
        return shown > 0;
      }

      if ('IntersectionObserver' in window) {
        var loading = false;
        var observer = new IntersectionObserver(function(entries) {
          for (var i = 0; i < entries.length; i++) {
            if (!entries[i].isIntersecting || loading) continue;
            loading = true;
            revealBatch();
            loading = false;
          }
        }, { rootMargin: '300px 0px' });
        observer.observe(sentinel);
      } else {
        window.addEventListener('scroll', function() {
          var rect = sentinel.getBoundingClientRect();
          if (rect.top <= (window.innerHeight || document.documentElement.clientHeight) + 220) {
            revealBatch();
          }
        });
      }
    }

    // Best-effort thumbnail capture for video cards/pages using same-origin assets.
    function captureVideoThumbs() {
      var view = getQueryParam('view') || 'all';
      var thumbs = document.querySelectorAll('.fw-si-serp-result-thumb[data-video-preview]');
      if (!thumbs || !thumbs.length) return;
      var maxProbes = 6;
      if (view === 'videos') {
        maxProbes = 10;
      } else if (view === 'media') {
        maxProbes = 8;
      }

      function isSameOriginUrl(url) {
        if (!url) return false;
        var a = document.createElement('a');
        a.href = url;
        if (!a.host) return true;
        return a.protocol === window.location.protocol && a.host === window.location.host;
      }

      function abortProbe(probe) {
        try {
          if (typeof probe.pause === 'function') probe.pause();
          probe.removeAttribute('src');
          if (typeof probe.load === 'function') probe.load();
        } catch (e) {}
      }

      function captureThumb(thumb) {
        if (!thumb || thumb.getAttribute('data-video-preview-ready') === '1') return;
        var videoUrl = thumb.getAttribute('data-video-preview');
        var img = thumb.querySelector('img');
        if (!videoUrl || !img) return;
        if (!isSameOriginUrl(videoUrl)) return;

        thumb.setAttribute('data-video-preview-ready', '1');
        var probe = document.createElement('video');
        probe.preload = 'auto';
        probe.muted = true;
        probe.playsInline = true;
        probe.src = videoUrl;

        var cleaned = false;
        var seekAttempted = false;
        var timeoutId = setTimeout(function() {
          if (!cleaned) {
            cleaned = true;
            abortProbe(probe);
          }
        }, 3000);

        function seekToTarget() {
          if (cleaned || seekAttempted) return;
          seekAttempted = true;
          var target = 4;
          if (isFinite(probe.duration) && probe.duration > 0) {
            target = Math.min(4, Math.max(0.1, probe.duration - 0.1));
          }
          try {
            probe.currentTime = target;
          } catch (e) {}
        }

        probe.addEventListener('loadeddata', seekToTarget);
        probe.addEventListener('loadedmetadata', function() {
          if (cleaned || seekAttempted) return;
          setTimeout(seekToTarget, 100);
        });

        probe.addEventListener('seeked', function() {
          if (cleaned) return;
          try {
            var canvas = document.createElement('canvas');
            var w = probe.videoWidth || 720;
            var h = probe.videoHeight || 404;
            canvas.width = w;
            canvas.height = h;
            var ctx = canvas.getContext('2d');
            if (!ctx) throw new Error('No canvas context');
            ctx.drawImage(probe, 0, 0, w, h);
            img.src = canvas.toDataURL('image/jpeg', 0.82);
          } catch (e) {
            // Ignore and keep existing placeholder/poster fallback.
          }
          clearTimeout(timeoutId);
          cleaned = true;
          abortProbe(probe);
        });

        probe.addEventListener('error', function() {
          clearTimeout(timeoutId);
          cleaned = true;
          abortProbe(probe);
        });
      }

      var limit = Math.min(thumbs.length, maxProbes);
      for (var i = 0; i < limit; i++) {
        captureThumb(thumbs[i]);
      }
  }

  function openExternalLinksInNewTab() {
    var main = document.querySelector('.fw-si-serp-main');
    if (!main) return;
    var links = main.querySelectorAll('a[href]');
    var host = window.location.host;
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      try {
        var linkHost = a.hostname || '';
        if (linkHost && linkHost !== host) {
          a.setAttribute('target', '_blank');
          a.setAttribute('rel', 'noopener noreferrer');
        }
      } catch (e) {}
    }
  }

  function initAll() {
    init();
    openExternalLinksInNewTab();
  }

  // Results updated in place (Update results as you type): set up the new results.
  document.addEventListener('fw-si-serp-updated', function() {
    initContinuousScroll();
    captureVideoThumbs();
    openExternalLinksInNewTab();
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
