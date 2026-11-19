#!/usr/bin/env python3
"""
Demo frame end-to-end check: every way of searching inside a SearchUs demo frame must keep the
embedded demo view (the demo site's own skin, never the WordPress theme header or a nested demo page).

Live, through the real searchus.io demo pages and their iframes:
    python3 tests/demo-frame-e2e.py --live
Local, opening the frame pages directly on a demo WordPress install:
    python3 tests/demo-frame-e2e.py --wp https://searchusdemo.local

Options: --browsers chromium,firefox,webkit   --demo manufacturing   --headed   --shots /tmp/demo-e2e
Needs: pip install playwright && playwright install
Every search on the live demo counts toward the demo site's plan.
"""
import argparse
import html
import os
import re
import sys
import time
import urllib.request
from urllib.parse import quote, unquote, urlsplit, urlunsplit

from playwright.sync_api import Error as PwError
from playwright.sync_api import TimeoutError as PwTimeout
from playwright.sync_api import sync_playwright

SITE = "https://searchus.io"
DEMO_PAGES = [
    "enterprise-smb-site-search-demo",
    "manufacturing-site-search-demo",
    "schools-universities-site-search-demo",
    "woocommerce-site-search-demo",
]
UA = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36"
# Headless browsers name themselves in the user agent; the plugin treats that as a bot and runs no search.
BROWSER_UA = {
    "chromium": UA,
    "firefox": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:131.0) Gecko/20100101 Firefox/131.0",
    "webkit": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15",
}

SERP_INPUT = ".fw-si-serp-search-input"
INVARIANTS_JS = """() => {
  const heads = Array.from(document.querySelectorAll('h1,h2'));
  return {
    url: location.href,
    embed: document.body.classList.contains('fw-si-demo-embed'),
    skin: !!document.querySelector('.fw-ms-site'),
    nested: document.querySelectorAll('iframe[src*="fw_embed"]').length,
    hero: heads.some(h => /Site Search Demo/i.test(h.textContent || '') && h.offsetParent !== null),
  };
}"""


def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.read().decode("utf-8", "replace")


def starting_points(demo):
    """(src, query) for every chip on a searchus.io demo page."""
    page = fetch(f"{SITE}/demos/{demo}")
    srcs = []
    for raw in re.findall(r'data-demo-src="([^"]+)"', page):
        src = html.unescape(raw)
        if src not in srcs:
            srcs.append(src)
    queries = [html.unescape(q) for q in re.findall(r'data-demo-query="([^"]+)"', page)]
    out = []
    for s in srcs:
        m = re.search(r"[?&]s=([^&]+)", s)
        out.append((s, unquote(m.group(1)) if m else (queries[0] if queries else "search")))
    return out


def check(frame, proxied=None):
    """Problems with the frame as it is now; [] when it still shows the embedded demo.

    proxied: a full site shown through searchus.io's /demo-fw/ proxy (Enterprise demo). It has no demo
    skin or embed mode; it must stay inside the proxy.
    """
    st = None
    for attempt in range(3):
        try:
            st = frame.evaluate(INVARIANTS_JS)
            break
        except PwError as e:
            if attempt == 2:
                return [f"page not readable ({str(e).splitlines()[0][:80]})"], ""
            time.sleep(1.5)
    bad = []
    if proxied is None:
        proxied = "/demo-fw/" in urlsplit(st["url"]).path
    if proxied:
        if "/demo-fw/" not in urlsplit(st["url"]).path:
            bad.append("left the demo proxy")
        if st["nested"]:
            bad.append("a demo frame inside the frame")
        if st["hero"]:
            bad.append('"Site Search Demo" page inside the frame')
        return bad, st["url"]
    if "fw_embed=1" not in st["url"]:
        bad.append("address lost fw_embed")
    if not st["embed"]:
        bad.append("not in embed mode (theme header shows)")
    if not st["skin"]:
        bad.append("demo site skin missing")
    if st["nested"]:
        bad.append("a demo frame inside the frame")
    if st["hero"]:
        bad.append('"Site Search Demo" page inside the frame')
    return bad, st["url"]


def here(frame):
    """Current address as the page sees it."""
    try:
        return frame.evaluate("() => location.href")
    except PwError:
        return frame.url


def settle(frame, before_url, nav_expected, timeout=10.0):
    """Wait for the frame to leave before_url (when a navigation is expected), then for it to load."""
    end = time.time() + timeout
    if nav_expected:
        while time.time() < end:
            try:
                if here(frame) != before_url:
                    break
            except PwError:
                pass
            time.sleep(0.15)
    try:
        frame.wait_for_load_state("domcontentloaded", timeout=max(1000, int((end - time.time()) * 1000)))
    except (PwTimeout, PwError):
        pass
    time.sleep(0.8)


class Skip(Exception):
    pass


def visible(frame, sel):
    loc = frame.locator(sel)
    for i in range(min(loc.count(), 10)):
        if loc.nth(i).is_visible():
            return loc.nth(i)
    return None


def serp_box(frame):
    box = visible(frame, SERP_INPUT)
    if not box:
        raise Skip("no results-page search box here")
    return box


def other_query(q):
    words = q.split()
    return words[0] if len(words) > 1 else q + " parts"


# Each action runs from a fresh load of the starting point. Return a list of (step label, frame).
def act_enter(frame, q):
    box = serp_box(frame)
    box.fill(other_query(q))
    url = here(frame)
    box.press("Enter")
    settle(frame, url, True)
    return [("after Enter", frame)]


def act_button(frame, q):
    box = serp_box(frame)
    box.fill(other_query(q))
    btn = visible(frame, ".fw-si-serp-search-submit")
    if not btn:
        raise Skip("no search button")
    url = here(frame)
    btn.click()
    settle(frame, url, True)
    return [("after search button", frame)]


def act_search_for(frame, q):
    box = serp_box(frame)
    box.fill("")
    box.press_sequentially(other_query(q), delay=60)
    go = None
    end = time.time() + 6
    while time.time() < end and not go:
        go = visible(frame, ".fw-si-live__go")
        time.sleep(0.2)
    if not go:
        raise Skip('no "Search for …" row appeared')
    url = here(frame)
    go.click()
    settle(frame, url, True)
    return [('after "Search for …"', frame)]


def act_instant(frame, q):
    box = serp_box(frame)
    if frame.evaluate("() => !!document.querySelector('.fw-si-serp-main--404-recovery')"):
        raise Skip("Smart 404 page does not update as you type")
    target = other_query(q)
    url = here(frame)
    box.click()
    box.fill("")
    box.press_sequentially(target, delay=120)
    end = time.time() + 12
    while time.time() < end and here(frame) == url:
        time.sleep(0.2)
    if here(frame) == url:
        raise Skip("results did not update in place (mode may be off)")
    time.sleep(0.8)
    steps = [("after typing (updated in place)", frame)]
    bad, _ = check(frame)
    if bad:
        return steps
    u2 = here(frame)
    frame.evaluate("() => location.reload()")
    settle(frame, u2, False)
    steps.append(("after reload", frame))
    bad, _ = check(frame)
    if bad:
        return steps
    u3 = here(frame)
    frame.evaluate("() => history.back()")
    settle(frame, u3, True, timeout=6)
    steps.append(("after Back", frame))
    return steps


def act_word(frame, q):
    box = serp_box(frame)
    box.fill("")
    box.press_sequentially(q.split()[0][:3], delay=90)
    word = None
    end = time.time() + 6
    while time.time() < end and not word:
        word = visible(frame, ".fw-si-live__word")
        time.sleep(0.2)
    if not word:
        raise Skip("no suggested words appeared")
    url = here(frame)
    word.click()
    settle(frame, url, False, timeout=6)
    time.sleep(2.5)
    return [("after clicking a suggested word", frame)]


def act_tab(frame, q):
    tabs = frame.locator(".fw-si-serp-tab-link")
    target = None
    for i in range(tabs.count()):
        t = tabs.nth(i)
        if t.is_visible() and "active" not in (t.get_attribute("class") or "") and t.get_attribute("aria-current") != "page":
            target = t
            break
    if not target:
        raise Skip("no other result tab")
    url = here(frame)
    target.click()
    settle(frame, url, True)
    return [("after result tab", frame)]


def act_per_page(frame, q):
    sel = visible(frame, "#fw-si-serp-per-page")
    if not sel:
        raise Skip("no results-per-page control")
    opts = sel.evaluate("s => Array.from(s.options).map(o => o.value).filter(v => v !== s.value)")
    if not opts:
        raise Skip("only one per-page option")
    url = here(frame)
    sel.select_option(opts[0])
    settle(frame, url, True)
    return [("after results per page", frame)]


def act_next_page(frame, q):
    link = visible(frame, ".fw-si-serp-pagination__link[rel=next], .fw-si-serp-pagination a.fw-si-serp-pagination__link")
    if not link:
        raise Skip("only one page of results")
    url = here(frame)
    link.click()
    settle(frame, url, True)
    return [("after next page", frame)]


def act_scope_remove(frame, q):
    chip = visible(frame, "a.fw-si-serp-scope-chip:not(.fw-si-serp-scope-chip--price)")
    if not chip:
        raise Skip("no scope chip")
    url = here(frame)
    chip.click()
    settle(frame, url, True)
    return [("after removing the scope chip", frame)]


def act_result(frame, q):
    link = visible(frame, ".fw-si-serp-result a[href]")
    if not link:
        raise Skip("no result links")
    url = here(frame)
    link.click()
    settle(frame, url, True)
    steps = [("after opening a result", frame)]
    bad, _ = check(frame)
    if bad:
        return steps
    u2 = here(frame)
    frame.evaluate("() => history.back()")
    settle(frame, u2, True, timeout=6)
    steps.append(("after Back from the result", frame))
    return steps


def act_header_search(frame, q):
    box = visible(frame, ".fw-ms-header__search input[type=search], .fw-ms-header__search input[name=s]")
    if not box:
        raise Skip("no search box in the demo site header")
    box.fill(other_query(q))
    url = here(frame)
    box.press("Enter")
    settle(frame, url, True)
    return [("after header search", frame)]


ACTIONS = [
    ("Enter", act_enter),
    ("search button", act_button),
    ('"Search for …"', act_search_for),
    ("type and pause", act_instant),
    ("suggested word", act_word),
    ("result tab", act_tab),
    ("results per page", act_per_page),
    ("next page", act_next_page),
    ("scope chip ×", act_scope_remove),
    ("open a result", act_result),
    ("header search", act_header_search),
]


class FrameRef:
    """The demo frame, looked up again on every use: WebKit replaces the frame object when an
    embedded cross-site page navigates, so a stored reference goes stale."""

    def __init__(self, page, live):
        self.page = page
        self.live = live

    def current(self):
        if not self.live:
            return self.page.main_frame
        kids = [f for f in self.page.main_frame.child_frames if not f.is_detached()]
        for f in kids:
            if "demo.searchus.io" in f.url or "/demo-fw/" in f.url or "/demo-wp/" in f.url:
                return f
        return kids[0] if kids else self.page.main_frame

    def __getattr__(self, name):
        return getattr(self.current(), name)


def goto(page, url, tries=3):
    """page.goto with retries for dropped connections and slow loads."""
    for i in range(tries):
        try:
            page.goto(url, wait_until="domcontentloaded", timeout=45000)
            return
        except PwError:
            if i == tries - 1:
                raise
            time.sleep(5 * (i + 1))


def open_start(page, args, demo, src):
    """Load a starting point; return the frame that shows the demo site."""
    if args.live:
        goto(page, f"{SITE}/demos/{demo}")
        chip = page.locator(f'[data-demo-src="{src}"]').first
        frame_el = page.locator("iframe").first
        chip.click()
        want = urlsplit(src).path
        end = time.time() + 35
        frame = None
        while time.time() < end:
            frame = frame_el.element_handle().content_frame()
            if frame and want in frame.url:
                break
            time.sleep(0.2)
        if not frame or want not in frame.url:
            raise RuntimeError(f"frame did not load {src}")
        frame.wait_for_load_state("domcontentloaded", timeout=30000)
        time.sleep(1.0)
        return FrameRef(page, True)
    parts = urlsplit(src)
    base = urlsplit(args.wp)
    url = urlunsplit((base.scheme, base.netloc, parts.path, parts.query, ""))
    goto(page, url)
    time.sleep(1.0)
    return FrameRef(page, False)


def run(args):
    os.makedirs(args.shots, exist_ok=True)
    demos = [d for d in DEMO_PAGES if not args.demo or args.demo in d]
    plan = []
    for demo in demos:
        for src, q in starting_points(demo):
            if not args.live and src.startswith("/demo-fw/"):
                continue  # Enterprise demo is served through searchus.io's proxy; covered by --live.
            plan.append((demo, src, q))
    results = []
    with sync_playwright() as p:
        for bname in args.browsers.split(","):
            browser = getattr(p, bname).launch(headless=not args.headed)
            ctx = browser.new_context(ignore_https_errors=True, viewport={"width": 1280, "height": 900}, user_agent=BROWSER_UA.get(bname, UA))
            for demo, src, q in plan:
                for aname, fn in ACTIONS:
                    page = ctx.new_page()
                    label = f"{bname} | {demo.split('-site')[0]} | {urlsplit(src).path}{(' "' + q + '"') if 's=' in src else ''} | {aname}"
                    try:
                        frame = open_start(page, args, demo, src)
                        proxied = src.startswith("/demo-fw/")
                        bad, url = check(frame, proxied)
                        if bad:
                            results.append(("FAIL", label + " | at start", "; ".join(bad), url))
                        else:
                            for step, fr in fn(frame, q):
                                bad, url = check(fr, proxied)
                                if bad:
                                    shot = os.path.join(args.shots, re.sub(r"[^a-z0-9]+", "-", (label + " " + step).lower())[:150] + ".png")
                                    page.screenshot(path=shot, full_page=False)
                                    results.append(("FAIL", f"{label} | {step}", "; ".join(bad), url))
                                    break
                            else:
                                results.append(("PASS", label, "", ""))
                    except Skip as s:
                        results.append(("SKIP", label, str(s), ""))
                    except Exception as e:  # noqa: BLE001 - report and continue with the next case
                        results.append(("ERROR", label, str(e).splitlines()[0][:160], ""))
                    finally:
                        page.close()
                    mark = results[-1]
                    print(f"{mark[0]:5} {mark[1]}" + (f"  -> {mark[2]}" if mark[2] else "") + (f"  [{mark[3]}]" if mark[0] == "FAIL" else ""), flush=True)
            browser.close()
    counts = {k: sum(1 for r in results if r[0] == k) for k in ("PASS", "FAIL", "SKIP", "ERROR")}
    print("\nSummary: " + ", ".join(f"{k} {v}" for k, v in counts.items()))
    return 1 if counts["FAIL"] or counts["ERROR"] else 0


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--live", action="store_true", help="test through the searchus.io demo pages")
    ap.add_argument("--wp", default="", help="demo WordPress base URL for local runs, e.g. https://searchusdemo.local")
    ap.add_argument("--browsers", default="chromium")
    ap.add_argument("--demo", default="", help="only demo pages whose slug contains this")
    ap.add_argument("--headed", action="store_true")
    ap.add_argument("--shots", default="/tmp/demo-e2e")
    a = ap.parse_args()
    if not a.live and not a.wp:
        ap.error("use --live or --wp <url>")
    sys.exit(run(a))
