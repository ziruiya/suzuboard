/*
 * Suzu theme extension — the global-site entry in the user sidebar
 * (GLOBAL-ENTRY-20261221).
 *
 * The compiled SPA bundle in this codebase is never modified; UI
 * changes ship as theme extensions (same as suzu-home / suzu-topup /
 * suzu-noticket). What this file does:
 *   - clones the sidebar's 「流量明细」 (Traffic route) menu item,
 *     relabels it 「全球站」 with the mdi-earth icon, and inserts the
 *     clone immediately below the original — the last item of the
 *     「用户」 group, exactly where the operator asked for it;
 *   - on click, asks the same-origin relay
 *     POST /api/v1/user/sso/globalTicket for a one-time ticket URL
 *     and navigates the whole page to it. The global site consumes
 *     the ticket, establishes its own session, and unlocks member
 *     content iff the account holds an unexpired plan (that verdict
 *     is computed by browser-api / the global site, never here).
 *
 * Why the relay: browser-api sends no CORS headers and the panel is
 * served from rotating issuance names, so the SPA cannot call it
 * directly. The relay forwards the caller's own credential
 * server-side with a server-side target origin.
 *
 * Discipline (shared with the other extension scripts):
 *   - exception isolation: any failure here only costs the entry
 *     itself; the native panel keeps working untouched;
 *   - M-08 (suzu-topup): the session token is captured at send time
 *     and the response is dropped whole if the session has changed
 *     by the time it lands — user A's jump must never land in user
 *     B's page after an account switch;
 *   - the ticket value is never stored, logged or reused by this
 *     script; it exists only inside the navigation URL.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested in node) ---- */

  // The stored SPA session envelope -> the Authorization header
  // value, or null when absent/expired/malformed. Mirrors
  // suzu-topup's sessionToken(), with the clock injected for tests.
  function parseSessionToken(raw, now) {
    try {
      var session = JSON.parse(raw);
      var value = session && (!session.expire || session.expire > now) ? session.value : null;
      return (typeof value === 'string' && value) ? value : null;
    } catch (e) {
      return null;
    }
  }

  // Does an href point at the Traffic route? The SPA is hash-routed,
  // so the live forms are "#/traffic" (possibly on a full URL);
  // the plain-path form is accepted for completeness. Query strings
  // and deeper paths do not match.
  function isTrafficHref(href) {
    if (!href) return false;
    var s = String(href);
    var hash = s.indexOf('#');
    if (hash !== -1) {
      var frag = s.slice(hash + 1);
      return frag === '/traffic' || frag === '/traffic/';
    }
    var q = s.indexOf('?');
    if (q !== -1) s = s.slice(0, q);
    if (s.length > 1 && s.charAt(s.length - 1) === '/') s = s.slice(0, -1);
    return s === '/traffic' || s.slice(-9) === '/traffic' && s.indexOf('://') !== -1;
  }

  // mdi-earth glyph (24x24, @mdi/js), used only as the last-resort
  // icon swap when the clone carries a pre-rendered SVG.
  var EARTH_PATH = 'M17.9,17.39C17.64,16.59 16.89,16 16,16H15V13A1,1 0 0,0 14,12H8V10H10A1,1 0 0,0 11,9V7H13A2,2 0 0,0 15,5V4.59C17.93,5.77 20,8.64 20,12C20,14.08 19.2,15.97 17.9,17.39M11,19.93C7.05,19.44 4,16.08 4,12C4,11.38 4.08,10.78 4.21,10.21L9,15V16A2,2 0 0,0 11,18M12,2A10,10 0 0,0 2,12A10,10 0 0,0 12,22A10,10 0 0,0 22,12A10,10 0 0,0 12,2Z';

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      parseSessionToken: parseSessionToken,
      isTrafficHref: isTrafficHref,
      EARTH_PATH: EARTH_PATH
    };
  }
  if (typeof window === 'undefined' || !window.fetch) return;
  if (window.__suzuGlobal) return;
  window.__suzuGlobal = true;

  var origFetch = window.fetch.bind(window);
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var ENDPOINT = '/api/v1/user/sso/globalTicket';
  var REQUEST_TIMEOUT_MS = 15000;
  var ENTRY_ATTR = 'data-suzu-global-entry';
  var inFlight = false;

  function sessionToken() {
    try {
      return parseSessionToken(localStorage.getItem(tokenKey), Date.now());
    } catch (e) {
      return null;
    }
  }

  function notify(message) {
    try {
      if (window.$message && typeof window.$message.warning === 'function') {
        window.$message.warning(message);
      }
    } catch (e) { /* feedback is best-effort only */ }
  }

  /* ---- entry construction ---- */

  function findTrafficItem() {
    var anchors = document.querySelectorAll('a[href]');
    for (var i = 0; i < anchors.length; i++) {
      var a = anchors[i];
      var href = a.getAttribute('href') || a.href || '';
      if (!isTrafficHref(href)) continue;
      var li = a.closest ? a.closest('li') : null;
      if (li) return { li: li, anchor: a };
    }
    return null;
  }

  function swapIcon(root) {
    var swapped = false;
    // Font-icon form: <i class="mdi mdi-poll">.
    var fontIcons = root.querySelectorAll('[class*="mdi-"]');
    for (var i = 0; i < fontIcons.length; i++) {
      var cls = fontIcons[i].getAttribute('class') || '';
      if (/(^|\s)mdi-poll(\s|$)/.test(cls)) {
        fontIcons[i].setAttribute('class', cls.replace(/mdi-poll/g, 'mdi-earth'));
        swapped = true;
      }
    }
    // Iconify form: the (pre-render) element names its icon.
    var named = root.querySelectorAll('[data-icon]');
    for (var j = 0; j < named.length; j++) {
      var name = named[j].getAttribute('data-icon') || '';
      if (name.indexOf('poll') !== -1) {
        named[j].setAttribute('data-icon', 'mdi:earth');
        swapped = true;
      }
    }
    if (swapped) return;
    // Rendered-SVG form: keep the original svg element (size, class,
    // viewBox) and swap only its single path's geometry.
    var svg = root.querySelector('svg');
    if (svg) {
      var paths = svg.querySelectorAll('path');
      if (paths.length === 1) {
        paths[0].setAttribute('d', EARTH_PATH);
        svg.setAttribute('data-icon', 'mdi:earth');
      }
    }
  }

  function relabel(root) {
    var leaves = root.querySelectorAll('*');
    for (var i = 0; i < leaves.length; i++) {
      var el = leaves[i];
      if (el.children.length === 0 && (el.textContent || '').trim() === '流量明细') {
        el.textContent = '全球站';
        return true;
      }
    }
    // Fallback: a bare text node carrying the label.
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    var node;
    while ((node = walker.nextNode())) {
      if ((node.nodeValue || '').indexOf('流量明细') !== -1) {
        node.nodeValue = node.nodeValue.replace('流量明细', '全球站');
        return true;
      }
    }
    return false;
  }

  function buildEntry(found) {
    var clone = found.li.cloneNode(true);
    clone.setAttribute(ENTRY_ATTR, '1');
    clone.removeAttribute('id');
    var withIds = clone.querySelectorAll('[id]');
    for (var i = 0; i < withIds.length; i++) withIds[i].removeAttribute('id');
    // The clone must not inherit the original's selected state.
    var cls = (clone.getAttribute('class') || '').split(/\s+/).filter(function (t) {
      return t && !/active|selected|current/i.test(t);
    });
    clone.setAttribute('class', cls.join(' '));
    clone.removeAttribute('aria-current');

    var anchor = clone.querySelector('a') || clone;
    anchor.removeAttribute('href');
    anchor.removeAttribute('target');
    anchor.setAttribute('role', 'button');
    anchor.setAttribute('tabindex', '0');
    anchor.style.cursor = 'pointer';

    swapIcon(clone);
    if (!relabel(clone)) return null;

    anchor.addEventListener('click', function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      goGlobal(anchor);
    });
    anchor.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        goGlobal(anchor);
      }
    });
    return clone;
  }

  function ensureEntry() {
    try {
      if (document.querySelector('[' + ENTRY_ATTR + ']')) return;
      var found = findTrafficItem();
      if (!found || !found.li.parentNode) return;
      var entry = buildEntry(found);
      if (!entry) return;
      found.li.parentNode.insertBefore(entry, found.li.nextSibling);
    } catch (e) { /* isolation: a failed build only costs the entry */ }
  }

  /* ---- click flow ---- */

  function setBusy(anchor, busy) {
    inFlight = busy;
    try {
      anchor.style.pointerEvents = busy ? 'none' : '';
      anchor.style.opacity = busy ? '0.55' : '';
      anchor.setAttribute('aria-disabled', busy ? 'true' : 'false');
    } catch (e) { /* cosmetic only */ }
  }

  function goGlobal(anchor) {
    if (inFlight) return;
    var ticket = sessionToken();
    if (!ticket) return;
    setBusy(anchor, true);

    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var opts = {
      method: 'POST',
      headers: { Authorization: ticket, Accept: 'application/json' }
    };
    if (ctrl) opts.signal = ctrl.signal;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, REQUEST_TIMEOUT_MS) : null;

    origFetch(ENDPOINT, opts).then(function (r) {
      return r.json().then(function (body) { return { status: r.status, body: body }; });
    }).then(function (res) {
      if (timer) clearTimeout(timer);
      // M-08: if the session changed while the request flew, the
      // answer belongs to a dead session - drop it whole.
      if (sessionToken() !== ticket) { setBusy(anchor, false); return; }
      var url = res.body && res.body.data && res.body.data.redirect_url;
      if (res.status === 200 && res.body && res.body.status === 'success'
        && typeof url === 'string' && url) {
        window.location.assign(url);
        return; // navigating away; leave the entry in its busy state
      }
      setBusy(anchor, false);
      var message = res.body && typeof res.body.message === 'string' && res.body.message
        ? res.body.message : '全球站暂时不可用，请稍后再试';
      notify(message);
    }).catch(function () {
      if (timer) clearTimeout(timer);
      if (sessionToken() !== ticket) { setBusy(anchor, false); return; }
      setBusy(anchor, false);
      notify('全球站暂时不可用，请稍后再试');
    });
  }

  /* ---- wiring ---- */

  function start() {
    ensureEntry();
    new MutationObserver(ensureEntry).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', ensureEntry);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
