/**
 * SERP result click tracking for Analytics (An.1).
 * Requires fw_si_analytics_click (url, nonce) from wp_localize_script.
 * ES5-safe: no closest/URLSearchParams; fetch keepalive preferred so POST body is urlencoded for admin-ajax.
 */
(function () {
  if (typeof fw_si_analytics_click === 'undefined' || !fw_si_analytics_click.url) {
    return;
  }
  function findAnchor(el) {
    while (el && el.nodeType === 1) {
      if (el.tagName === 'A' && el.href) {
        return el;
      }
      el = el.parentElement;
    }
    return null;
  }

  // One results list per page; "Update results as you type" swaps in a new one with its own query and source.
  function bind() {
    var container = document.querySelector('.fw-si-serp-results[data-fw-search-query]');
    if (!container || container.getAttribute('data-fw-si-clicks-ready') === '1') {
      return;
    }
    container.setAttribute('data-fw-si-clicks-ready', '1');
    var query = container.getAttribute('data-fw-search-query') || '';
    var source = container.getAttribute('data-fw-search-source') || 'search';
    var brokenPath = container.getAttribute('data-fw-broken-path') || '';
    if (!query) {
      return;
    }
    var bodyBase =
      'action=fw_si_analytics_click&nonce=' +
      encodeURIComponent(fw_si_analytics_click.nonce || '') +
      '&query=' +
      encodeURIComponent(query) +
      '&source=' +
      encodeURIComponent(source) +
      (brokenPath ? '&broken_path=' + encodeURIComponent(brokenPath) : '');

    container.addEventListener(
      'click',
      function (e) {
        var t = e.target;
        var link = t && t.tagName === 'A' ? t : findAnchor(t);
        if (!link || !link.href) {
          return;
        }
        if (link.classList && link.classList.contains('fw-si-serp-pagination__link')) {
          return;
        }
        var body = bodyBase + '&url=' + encodeURIComponent(link.href);
        var inj =
          link.getAttribute && link.getAttribute('data-fw-injection-id')
            ? link.getAttribute('data-fw-injection-id')
            : '';
        if (inj) {
          body = body + '&injection_id=' + encodeURIComponent(inj);
        }
        if (window.fetch) {
          try {
            fetch(fw_si_analytics_click.url, {
              method: 'POST',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
              body: body,
              keepalive: true,
              credentials: 'same-origin'
            });
            return;
          } catch (err1) {
            /* fall through */
          }
        }
        if (navigator.sendBeacon) {
          navigator.sendBeacon(
            fw_si_analytics_click.url,
            new Blob([body], { type: 'application/x-www-form-urlencoded' })
          );
        } else {
          var xhr = new XMLHttpRequest();
          xhr.open('POST', fw_si_analytics_click.url, true);
          xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
          xhr.send(body);
        }
      },
      true
    );
  }

  bind();
  document.addEventListener('fw-si-serp-updated', bind);
})();
