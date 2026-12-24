/*
 * Theme extension — the global-site entry in the user sidebar.
 *
 * The compiled SPA bundle is never modified; UI changes ship as
 * theme extensions. What this file does:
 *   - clones the sidebar's 「流量明细」 (Traffic route) menu item,
 *     relabels it 「全球站」 with the mdi-earth icon, and inserts the
 *     clone immediately below the original;
 *   - on click, asks a same-origin relay endpoint for a one-time
 *     ticket URL and navigates the whole page to it.
 *
 * Locating the Traffic item: the live sidebar is a Naive UI div
 * menu (.n-menu > .n-menu-item > .n-menu-item-content) — there are
 * no <li>/<a> elements in it at all. The item is identified by
 * structural features, in this order:
 *   1. the rendered single-path SVG whose parsed absolute
 *      geometry is the mdi:poll glyph (serialisation-blind — see
 *      pathGeometryKey below), or an icon reference naming
 *      mdi:poll should a renderer ever emit one;
 *   2. only if the icon route finds nothing, the item's header text
 *      in one of the panel's known languages (the label varies with
 *      the UI language, so text is never the primary anchor).
 * A tier must yield exactly one candidate, otherwise no entry is
 * built — a missing entry is acceptable, a wrong one is not.
 *
 * Discipline (shared with the other extension scripts):
 *   - exception isolation: any failure here only costs the entry
 *     itself; the native panel keeps working untouched;
 *   - the session token is captured at send time and the response
 *     is dropped whole if the session has changed by the time it
 *     lands — one account's jump must never land in another
 *     account's page after an account switch;
 *   - the ticket value is never stored, logged or reused by this
 *     script; it exists only inside the navigation URL.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested in node) ---- */

  // The stored SPA session envelope -> the Authorization header
  // value, or null when absent/expired/malformed, with the clock
  // injected for tests.
  function parseSessionToken(raw, now) {
    try {
      var session = JSON.parse(raw);
      var value = session && (!session.expire || session.expire > now) ? session.value : null;
      return (typeof value === 'string' && value) ? value : null;
    } catch (e) {
      return null;
    }
  }

  // Only web URLs may be navigated to: a relay answer carrying a
  // javascript:/data: URL, a scheme-relative or otherwise non-web
  // redirect must never reach location.assign (open redirect /
  // script injection through a poisoned ticket response).
  function isSafeRedirectUrl(raw) {
    if (typeof raw !== 'string' || !raw) return false;
    try {
      var parsed = new URL(raw);
      return (parsed.protocol === 'https:' || parsed.protocol === 'http:') && Boolean(parsed.hostname);
    } catch (e) {
      return false;
    }
  }

  // mdi-poll glyph (24x24) — the Traffic route's icon (route meta
  // icon:"mdi-poll" in the SPA bundle), written here in the
  // @mdi/js absolute serialisation. The live icon is fetched from
  // the iconify dataset at runtime and rendered as a single-path
  // SVG, and the dataset serialises the same three bars with
  // relative commands ("M3 22V8h4v14zm7 0V2h4v20zm7 0v-8h4v8z").
  // The two serialisations share no usable string signature, so
  // matching is done on parsed absolute geometry instead (see
  // pathGeometryKey): blind to absolute-vs-relative commands,
  // H/V-vs-L spelling, spacing/commas, and each subpath's start
  // point and direction.
  var POLL_PATH = 'M3,22V8H7V22H3M10,22V2H14V22H10M17,22V14H21V22H17Z';

  // Parse path data into a canonical geometry key: each subpath
  // becomes the sorted set of its undirected straight segments in
  // absolute coordinates, and the subpaths themselves are sorted.
  // Only the straight-line command family (M/L/H/V/Z, absolute
  // and relative) is resolved; a path that uses curve or arc
  // commands yields null. The poll glyph is straight lines only
  // in every known serialisation, so an unparseable candidate is
  // simply not the Traffic icon.
  function pathGeometryKey(d) {
    var tokens = String(d || '').match(/[MLHVCSQTAZmlhvcsqtaz]|-?\d*\.?\d+(?:[eE][-+]?\d+)?/g);
    if (!tokens) return null;
    var i = 0;
    var cmd = null;
    var cx = 0, cy = 0; // current point
    var sx = 0, sy = 0; // start of the current subpath
    var verts = null;   // vertices of the open subpath
    var subpaths = [];

    function num() { return parseFloat(tokens[i++]); }
    function coord(n) { return Math.round(n * 10000) / 10000; }
    function vertex(x, y) { return coord(x) + ',' + coord(y); }
    function closeSubpath() {
      if (!verts) return;
      var edges = {};
      for (var k = 0; k < verts.length; k++) {
        var a = verts[k];
        var b = verts[(k + 1) % verts.length];
        if (a === b) continue;
        edges[a < b ? a + '|' + b : b + '|' + a] = true;
      }
      var list = Object.keys(edges).sort();
      if (list.length) subpaths.push(list.join(';'));
      verts = null;
    }
    function moveTo(x, y) {
      closeSubpath();
      verts = [vertex(x, y)];
      cx = sx = x;
      cy = sy = y;
    }
    function lineTo(x, y) {
      if (!verts) moveTo(cx, cy);
      verts.push(vertex(x, y));
      cx = x;
      cy = y;
    }

    while (i < tokens.length) {
      if (/^[A-Za-z]$/.test(tokens[i])) cmd = tokens[i++];
      if (cmd === null) return null;
      var rel = cmd >= 'a';
      var up = rel ? cmd.toUpperCase() : cmd;
      if (up === 'C' || up === 'S' || up === 'Q' || up === 'T' || up === 'A') return null;
      if (up === 'Z') {
        cx = sx;
        cy = sy;
        closeSubpath();
        cmd = null;
        continue;
      }
      if (up === 'M') {
        var mx = num();
        var my = num();
        moveTo(rel ? cx + mx : mx, rel ? cy + my : my);
        cmd = rel ? 'l' : 'L'; // trailing pairs are implicit linetos
        continue;
      }
      if (up === 'L') {
        var lx = num();
        var ly = num();
        lineTo(rel ? cx + lx : lx, rel ? cy + ly : ly);
        continue;
      }
      if (up === 'H') {
        var hx = num();
        lineTo(rel ? cx + hx : hx, cy);
        continue;
      }
      if (up === 'V') {
        var vy = num();
        lineTo(cx, rel ? cy + vy : vy);
        continue;
      }
      return null;
    }
    closeSubpath();
    return subpaths.length ? subpaths.sort().join(';;') : null;
  }

  var POLL_GEOMETRY = pathGeometryKey(POLL_PATH);

  function isTrafficIconPath(d) {
    if (!d || !POLL_GEOMETRY) return false;
    return pathGeometryKey(d) === POLL_GEOMETRY;
  }

  // The Traffic item's header text across the panel's UI languages.
  // Fallback anchor only — see the header comment.
  var TRAFFIC_LABELS = ['流量明细', '流量明細', 'Transfer Data Details', '流量詳細'];

  // mdi-earth glyph (24x24, @mdi/js), swapped into the clone's
  // rendered SVG.
  var EARTH_PATH = 'M17.9,17.39C17.64,16.59 16.89,16 16,16H15V13A1,1 0 0,0 14,12H8V10H10A1,1 0 0,0 11,9V7H13A2,2 0 0,0 15,5V4.59C17.93,5.77 20,8.64 20,12C20,14.08 19.2,15.97 17.9,17.39M11,19.93C7.05,19.44 4,16.08 4,12C4,11.38 4.08,10.78 4.21,10.21L9,15V16A2,2 0 0,0 11,18M12,2A10,10 0 0,0 2,12A10,10 0 0,0 12,22A10,10 0 0,0 22,12A10,10 0 0,0 12,2Z';

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      parseSessionToken: parseSessionToken,
      isSafeRedirectUrl: isSafeRedirectUrl,
      isTrafficIconPath: isTrafficIconPath,
      POLL_PATH: POLL_PATH,
      EARTH_PATH: EARTH_PATH,
      TRAFFIC_LABELS: TRAFFIC_LABELS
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
    // DB-02: the credential lives in the httpOnly suzu_auth_token
    // cookie (bridged server-side by CookieAuthBridge). JS only reads
    // the suzu_auth_session presence fingerprint as the session
    // identity - never as a credential.
    try {
      var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
      var v = m ? decodeURIComponent(m[1]) : '';
      return v ? 'cookie:' + v : null;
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

  /* ---- entry construction (live Naive UI div menu) ---- */

  function isOwnEntry(el) {
    return !!(el.hasAttribute(ENTRY_ATTR) || (el.closest && el.closest('[' + ENTRY_ATTR + ']')));
  }

  function itemHeaderText(item) {
    var header = item.querySelector('.n-menu-item-content-header');
    var text = header ? header.textContent : item.textContent;
    return (text || '').replace(/\s+/g, ' ').trim();
  }

  // Icon identity: an iconify data-icon reference to mdi:poll, or
  // the rendered SVG path geometry of the poll glyph.
  function itemMatchesIcon(item) {
    var named = item.querySelectorAll('[data-icon]');
    for (var i = 0; i < named.length; i++) {
      var name = (named[i].getAttribute('data-icon') || '').trim();
      if (name === 'mdi:poll' || name === 'mdi-poll') return true;
    }
    var paths = item.querySelectorAll('svg path');
    for (var j = 0; j < paths.length; j++) {
      if (isTrafficIconPath(paths[j].getAttribute('d'))) return true;
    }
    return false;
  }

  // Exactly-one rule per tier: ambiguity means no entry.
  function findTrafficItem() {
    var items = document.querySelectorAll('.n-menu .n-menu-item');
    var candidates = [];
    var i;
    for (i = 0; i < items.length; i++) {
      if (isOwnEntry(items[i])) continue;
      if (itemMatchesIcon(items[i])) candidates.push(items[i]);
    }
    if (candidates.length === 1) return candidates[0];
    if (candidates.length > 1) return null;
    candidates = [];
    for (i = 0; i < items.length; i++) {
      if (isOwnEntry(items[i])) continue;
      if (TRAFFIC_LABELS.indexOf(itemHeaderText(items[i])) !== -1) candidates.push(items[i]);
    }
    return candidates.length === 1 ? candidates[0] : null;
  }

  function swapIcon(root) {
    // Live form: the clone carries a pre-rendered iconify SVG —
    // keep the svg element (size, class, viewBox) and swap only
    // its single path's geometry.
    var svg = root.querySelector('svg');
    if (svg) {
      var paths = svg.querySelectorAll('path');
      if (paths.length === 1) {
        paths[0].setAttribute('d', EARTH_PATH);
        svg.setAttribute('data-icon', 'mdi:earth');
        return;
      }
    }
    // Iconify reference form (pre-render): rename the icon.
    var named = root.querySelectorAll('[data-icon]');
    for (var j = 0; j < named.length; j++) {
      var name = named[j].getAttribute('data-icon') || '';
      if (name.indexOf('poll') !== -1) named[j].setAttribute('data-icon', 'mdi:earth');
    }
    // Font-icon form: <i class="mdi mdi-poll">.
    var fontIcons = root.querySelectorAll('[class*="mdi-"]');
    for (var i = 0; i < fontIcons.length; i++) {
      var cls = fontIcons[i].getAttribute('class') || '';
      if (/(^|\s)mdi-poll(\s|$)/.test(cls)) {
        fontIcons[i].setAttribute('class', cls.replace(/mdi-poll/g, 'mdi-earth'));
      }
    }
  }

  function relabel(item) {
    var header = item.querySelector('.n-menu-item-content-header');
    if (header) {
      header.textContent = '全球站';
      return true;
    }
    // Fallback: a leaf element or bare text node carrying one of
    // the known labels.
    var leaves = item.querySelectorAll('*');
    for (var i = 0; i < leaves.length; i++) {
      var el = leaves[i];
      if (el.children.length === 0 && TRAFFIC_LABELS.indexOf((el.textContent || '').trim()) !== -1) {
        el.textContent = '全球站';
        return true;
      }
    }
    var walker = document.createTreeWalker(item, NodeFilter.SHOW_TEXT);
    var node;
    while ((node = walker.nextNode())) {
      for (var k = 0; k < TRAFFIC_LABELS.length; k++) {
        if ((node.nodeValue || '').indexOf(TRAFFIC_LABELS[k]) !== -1) {
          node.nodeValue = node.nodeValue.replace(TRAFFIC_LABELS[k], '全球站');
          return true;
        }
      }
    }
    return false;
  }

  // The clone must not inherit the original's selected state:
  // Naive marks it with --selected / --child-active /
  // --parent-active modifier classes (plus aria state). Bare
  // active/selected/current classes are only stripped on the menu
  // item surface itself (root / n-menu-item-content / header):
  // deeper descendants may carry unrelated classes with the same
  // names that are not selection state.
  function stripSelectedState(root) {
    var all = [root];
    var descendants = root.querySelectorAll('*');
    for (var i = 0; i < descendants.length; i++) all.push(descendants[i]);
    all.forEach(function (el) {
      if (!el.getAttribute) return;
      var cls = el.getAttribute('class');
      if (cls) {
        var isMenuSurface = el === root || /n-menu-item/.test(cls);
        var kept = cls.split(/\s+/).filter(function (t) {
          if (t && /--(selected|child-active|parent-active)$/.test(t)) return false;
          if (isMenuSurface && /^(active|selected|current)$/i.test(t)) return false;
          return !!t;
        });
        if (kept.length) el.setAttribute('class', kept.join(' '));
        else el.removeAttribute('class');
      }
      el.removeAttribute('aria-selected');
      el.removeAttribute('aria-current');
    });
  }

  function buildEntry(trafficItem) {
    var clone = trafficItem.cloneNode(true);
    clone.setAttribute(ENTRY_ATTR, '1');
    clone.removeAttribute('id');
    var withIds = clone.querySelectorAll('[id]');
    for (var i = 0; i < withIds.length; i++) withIds[i].removeAttribute('id');
    stripSelectedState(clone);
    // Defensive: the live menu has no anchors, but a clone must
    // never keep a routable href if a future theme adds one.
    var anchors = clone.querySelectorAll('a');
    for (var j = 0; j < anchors.length; j++) {
      anchors[j].removeAttribute('href');
      anchors[j].removeAttribute('target');
    }

    // The clone must not carry executable or routable leftovers of
    // the original item: inline on* handlers would fire the original
    // item's action alongside goGlobal, and routing data attributes
    // could re-attach the original route under SPA delegation.
    var cloneAll = [clone];
    var cloneDesc = clone.querySelectorAll('*');
    for (var k = 0; k < cloneDesc.length; k++) cloneAll.push(cloneDesc[k]);
    cloneAll.forEach(function (el) {
      if (!el.getAttributeNames) return;
      el.getAttributeNames().forEach(function (name) {
        if (/^on/i.test(name) || /^(data-route|data-path|data-href|data-url|data-to)$/i.test(name)) {
          el.removeAttribute(name);
        }
      });
    });

    swapIcon(clone);
    if (!relabel(clone)) return null;

    var clickable = clone.querySelector('.n-menu-item-content') || clone;
    clickable.setAttribute('role', 'button');
    clickable.setAttribute('tabindex', '0');
    clickable.style.cursor = 'pointer';
    clickable.addEventListener('click', function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      goGlobal(clickable);
    });
    clickable.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        goGlobal(clickable);
      }
    });
    return clone;
  }

  function ensureEntry() {
    try {
      if (document.querySelector('[' + ENTRY_ATTR + ']')) return;
      var trafficItem = findTrafficItem();
      if (!trafficItem || !trafficItem.parentNode) return;
      var entry = buildEntry(trafficItem);
      if (!entry) return;
      trafficItem.parentNode.insertBefore(entry, trafficItem.nextSibling);
    } catch (e) { /* isolation: a failed build only costs the entry */ }
  }

  /* ---- click flow ---- */

  function setBusy(el, busy) {
    inFlight = busy;
    try {
      el.style.pointerEvents = busy ? 'none' : '';
      el.style.opacity = busy ? '0.55' : '';
      el.setAttribute('aria-disabled', busy ? 'true' : 'false');
    } catch (e) { /* cosmetic only */ }
  }

  function goGlobal(el) {
    if (inFlight) return;
    var ticket = sessionToken();
    if (!ticket) {
      notify('请先登录后再访问全球站');
      return;
    }
    setBusy(el, true);

    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var opts = {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
    };
    if (ctrl) opts.signal = ctrl.signal;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, REQUEST_TIMEOUT_MS) : null;

    origFetch(ENDPOINT, opts).then(function (r) {
      return r.json().then(function (body) { return { status: r.status, body: body }; });
    }).then(function (res) {
      if (timer) clearTimeout(timer);
      // If the session changed while the request flew, the answer
      // belongs to a dead session - drop it whole.
      if (sessionToken() !== ticket) { setBusy(el, false); return; }
      var url = res.body && res.body.data && res.body.data.redirect_url;
      if (res.status === 200 && res.body && res.body.status === 'success'
        && typeof url === 'string' && url && isSafeRedirectUrl(url)) {
        window.location.assign(url);
        return; // navigating away; leave the entry in its busy state
      }
      setBusy(el, false);
      var message = res.body && typeof res.body.message === 'string' && res.body.message
        ? res.body.message : '全球站暂时不可用，请稍后再试';
      notify(message);
    }).catch(function () {
      if (timer) clearTimeout(timer);
      if (sessionToken() !== ticket) { setBusy(el, false); return; }
      setBusy(el, false);
      notify('全球站暂时不可用，请稍后再试');
    });
  }

  /* ---- wiring ---- */

  var ensureScheduled = false;

  function scheduleEnsure() {
    // Coalesce mutation bursts: ensureEntry rescans the whole menu,
    // and menus re-render frequently while the SPA is busy.
    if (ensureScheduled) return;
    ensureScheduled = true;
    var run = function () {
      ensureScheduled = false;
      ensureEntry();
    };
    if (typeof queueMicrotask === 'function') queueMicrotask(run);
    else setTimeout(run, 0);
  }

  function start() {
    ensureEntry();
    new MutationObserver(scheduleEnsure).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', ensureEntry);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
