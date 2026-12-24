/*
 * SuzuBoard admin extension — sidebar integration for the self-built
 * operations pages (relay / enterprise inventory / machine fulfilment /
 * line health). Loaded by resources/views/admin.blade.php from our own
 * image layer; the upstream dist bundle is never modified.
 *
 * Fail-closed contract (review M-01/M-02): the 运维管理 group is
 * inserted ONLY when the native sidebar structure matches the expected
 * shape exactly — a unique <nav> inside an <aside> (the real dist DOM
 * has no #sidebar-menu; measured structure is ASIDE > … > NAV whose
 * children are the dashboard link plus the menu groups), and a unique
 * anchor group that provably is the 节点管理 group, proven by href
 * alone (it contains the #/server/manage and #/server/machine links;
 * no locale text is consulted). Any absence, duplication or mismatch
 * means NO injection at all: the native menu and the four pages'
 * direct URLs keep working untouched. The extension never modifies,
 * replaces or removes native nodes, and every entry point is
 * exception-isolated so an extension error can never surface as an
 * admin-console error.
 */
(function () {
  'use strict';

  /* ---- pure decision helpers (unit-tested in node) ---- */

  /* Exact route match (review FIX-01): the hash route must equal the
     target route exactly — substring matches would let lookalike
     routes such as #/server/manage-other pass as the anchor. A single
     trailing slash is tolerated; a leading path before '#' is not
     part of the measured native format and is stripped. */
  function hrefMatches(href, route) {
    if (!href) return false;
    var h = href;
    var hashIdx = h.indexOf('#');
    if (hashIdx !== -1) h = h.slice(hashIdx + 1);
    if (h.length > 1 && h.charAt(h.length - 1) === '/') h = h.slice(0, -1);
    return h === route;
  }

  function validateAnchor(anchor) {
    if (!anchor || typeof anchor.querySelectorAll !== 'function') return false;
    var links = anchor.querySelectorAll('a');
    var hasServer = false, hasMachine = false;
    for (var i = 0; i < links.length; i++) {
      var href = links[i].getAttribute ? (links[i].getAttribute('href') || '') : '';
      if (hrefMatches(href, '/server/manage')) hasServer = true;
      if (hrefMatches(href, '/server/machine')) hasMachine = true;
    }
    return hasServer && hasMachine;
  }

  function countValidAnchors(children) {
    var n = 0;
    for (var i = 0; i < children.length; i++) {
      if (validateAnchor(children[i])) n++;
    }
    return n;
  }

  /* The anchor group is the unique nav child that validates by href.
     Href-first (no text matching) keeps discovery locale-independent:
     the same structure is found under zh-CN and en-US sidebars. */
  function findAnchorGroup(children) {
    var matches = [];
    for (var i = 0; i < children.length; i++) {
      if (validateAnchor(children[i])) matches.push(children[i]);
    }
    return matches.length === 1 ? matches[0] : null;
  }

  /* Structural sidebar discovery with GLOBAL uniqueness (review
     FIX-01): enumerate every nav inside every aside and count every
     valid anchor in the whole scan. The sidebar exists only when the
     total count is exactly one — a nav carrying two valid anchors is
     ambiguity, not absence, and must veto injection just like two
     valid navs do. */
  function scanSidebar(asides) {
    var total = 0;
    var foundNav = null;
    var foundAnchor = null;
    for (var i = 0; i < asides.length; i++) {
      var aside = asides[i];
      if (!aside || typeof aside.querySelectorAll !== 'function') continue;
      var navs = aside.querySelectorAll('nav');
      for (var j = 0; j < navs.length; j++) {
        var nav = navs[j];
        if (!nav) continue;
        var children = nav.children || [];
        var n = countValidAnchors(children);
        if (n > 0) {
          total += n;
          if (n === 1) {
            foundNav = nav;
            foundAnchor = findAnchorGroup(children);
          }
        }
      }
    }
    if (total !== 1) return { nav: null, anchor: null, validCount: total };
    return { nav: foundNav, anchor: foundAnchor, validCount: 1 };
  }

  function findSidebarNav(asides) {
    return scanSidebar(asides).nav;
  }

  /* ---- node-manage tab helpers (NODE-SPLIT, unit-tested in node) ----
     The native node list (#/server/manage) renders ALL nodes in one
     table with no pagination, in exactly the order the getNodes API
     returns them (both facts measured by replica DOM probe on the
     shipped dist, 2026-11-29). The row's visible ID badge is NOT a
     reliable identity: on 41 of 97 production rows it shows a number
     that is not the node's id (a rendering artifact of the shipped
     table), so identity is established by ORDER against the getNodes
     payload and VERIFIED per row by the node's name (4th cell), with
     a global name-uniqueness gate. Any verification failure means the
     tabs are not injected at all (fail-closed). These helpers are the
     pure decision core; the browser glue below only applies their
     verdicts to the DOM. */

  /* Exact route check for the node-manage hash route (same
     normalization discipline as hrefMatches). */
  function routeIsNodeManage(hash) {
    if (!hash) return false;
    var h = String(hash);
    var hashIdx = h.indexOf('#');
    if (hashIdx !== -1) h = h.slice(hashIdx + 1);
    if (h.length > 1 && h.charAt(h.length - 1) === '/') h = h.slice(0, -1);
    return h === '/server/manage';
  }

  /* The visible name of a table row: the 4th cell (Node column),
     trimmed. Null when the row does not have the measured shape. */
  function extractRowName(row) {
    if (!row || !row.children || row.children.length < 4) return null;
    var cell = row.children[3];
    if (!cell) return null;
    var t = (cell.textContent || '').trim();
    return t === '' ? null : t;
  }

  /* Verify that DOM rows (by visible name, in order) line up 1:1
     with the getNodes payload (by name, in order) and that names
     are globally unique, so order-based identity is sound. Returns
     true only on a full alignment. */
  function rowsAlignWithNodes(domNames, nodes) {
    if (!Array.isArray(domNames) || !Array.isArray(nodes)) return false;
    if (domNames.length !== nodes.length || domNames.length === 0) return false;
    var seen = {};
    for (var i = 0; i < nodes.length; i++) {
      var name = nodes[i] && nodes[i].name != null ? String(nodes[i].name).trim() : '';
      if (name === '' || seen[name]) return false;
      seen[name] = true;
      if (domNames[i] !== name) return false;
    }
    return true;
  }

  /* Strict validation of the lines/ids payload against the
     getNodes id list (GPT M-04 + M-04-R1): BOTH id lists must be
     arrays of unique POSITIVE INTEGERS (no floats, strings, zero
     or negatives; duplicates on either side refuse), every
     enterprise id must exist among the nodes, and the counts must
     reconcile exactly (enterprise == set size, total == node
     count, ordinary == total - enterprise). Returns {set, counts}
     or null — null means classification is refused, never a
     silent downgrade. */
  function validateLineIds(data, nodeIds) {
    if (!data || !Array.isArray(data.enterprise_server_ids)) return null;
    if (!Array.isArray(nodeIds) || nodeIds.length === 0) return null;
    var counts = data.counts || {};
    function isPosInt(v) {
      return typeof v === 'number' && isFinite(v) && Math.floor(v) === v && v > 0;
    }
    var set = {};
    var ids = data.enterprise_server_ids;
    for (var i = 0; i < ids.length; i++) {
      if (!isPosInt(ids[i])) return null;
      if (set[ids[i]]) return null;
      set[ids[i]] = true;
    }
    var nodeSet = {};
    for (var j = 0; j < nodeIds.length; j++) {
      if (!isPosInt(nodeIds[j])) return null;
      if (nodeSet[nodeIds[j]]) return null;
      nodeSet[nodeIds[j]] = true;
    }
    for (var k = 0; k < ids.length; k++) {
      if (!nodeSet[ids[k]]) return null;
    }
    if (counts.enterprise !== ids.length) return null;
    if (counts.total !== nodeIds.length) return null;
    if (counts.ordinary !== counts.total - counts.enterprise) return null;
    return { set: set, counts: counts };
  }

  /* Category of a node id against the enterprise id set (a plain
     object map id->true, as built from the lines/ids endpoint). */
  function rowCategory(id, entSet) {
    return entSet && entSet[id] ? 'enterprise' : 'ordinary';
  }

  /* Visibility verdict for one row under a tab mode. Modes:
     'ordinary' (default), 'enterprise', 'all'. */
  function rowVisible(category, mode) {
    if (mode === 'all') return true;
    return category === mode;
  }

  /* Request-level fetch ownership (GPT M-01-R1 residual): the
     native-refresh hook must tell the extension's own requests from
     the native app's, per REQUEST, not via a flag held for a whole
     async flight. A shared boolean raised at request start and
     cleared at settle misattributes any native request that happens
     to settle inside the window (its refresh is swallowed) and lets
     a stale settle clear a newer request's flag. The gate below is
     therefore only ever held SYNCHRONOUSLY: runOwn raises it for the
     duration of the fetch() call itself (restored in finally, even
     on throw), and the fetch wrapper snapshots it at entry — that
     snapshot is the request's ownership for its entire life, and no
     completion path reads or writes the gate again. */
  function createFetchOwnership() {
    var flag = false;
    return {
      runOwn: function (fn) {
        var prev = flag;
        flag = true;
        try { return fn(); } finally { flag = prev; }
      },
      capture: function () { return flag; }
    };
  }

  /* The fetch wrapper installed over window.fetch: passes every
     request through untouched and, for NATIVE requests to the
     getNodes URL only, registers a completion callback. Ownership
     is captured synchronously at wrapper entry (see above), so
     interleaved native/extension requests settle in any order
     without affecting each other's attribution. */
  function wrapNodesFetch(origFetch, ownership, urlTest, onNative) {
    var wrapped = function () {
      var req = arguments[0];
      var url = typeof req === 'string' ? req : (req && req.url);
      var isOwn = ownership.capture();
      var p = origFetch.apply(this, arguments);
      if (!isOwn && urlTest(url)) {
        try { p.then(function () { onNative(); }, function () {}); } catch (e) {}
      }
      return p;
    };
    return wrapped;
  }

  /* The native-refresh hook (browser section below) records its
     uninstaller here instead of marking the wrapped fetch / XHR
     prototype with an expando flag: the hook leaves no detectable
     marker on the global request channel, chained wrappers installed
     later are never mistaken for ours, and the originals can be
     restored exactly. */
  var nativeHookUninstaller = null;
  function uninstallNativeRefreshHook() {
    var fn = nativeHookUninstaller;
    nativeHookUninstaller = null;
    if (fn) fn();
  }

  /* Static icon markup is parsed into DOM nodes instead of being
     assigned through innerHTML: the ICONS strings are compile-time
     constants with no user data, and keeping them out of innerHTML
     removes the DOM-XSS-shaped pattern for good. */
  function setIcon(box, svg) {
    try {
      var doc = new DOMParser().parseFromString(svg, 'image/svg+xml');
      var node = doc && doc.documentElement;
      if (node && node.nodeName === 'svg') {
        box.appendChild(document.importNode(node, true));
        return;
      }
    } catch (e) { /* fall through to the fragment parser */ }
    var range = document.createRange();
    range.selectNodeContents(box);
    box.appendChild(range.createContextualFragment(svg));
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      findAnchorGroup: findAnchorGroup,
      validateAnchor: validateAnchor,
      findSidebarNav: findSidebarNav,
      scanSidebar: scanSidebar,
      hrefMatches: hrefMatches,
      routeIsNodeManage: routeIsNodeManage,
      extractRowName: extractRowName,
      rowsAlignWithNodes: rowsAlignWithNodes,
      validateLineIds: validateLineIds,
      rowCategory: rowCategory,
      rowVisible: rowVisible,
      createFetchOwnership: createFetchOwnership,
      wrapNodesFetch: wrapNodesFetch,
      uninstallNativeRefreshHook: uninstallNativeRefreshHook,
      setIcon: setIcon,
      parseDialogUserId, resolveDialogUserId,
      validateGovStatusPayload,
      govStateView, fmtGovTs
    };
  }
  if (typeof window === 'undefined' || typeof document === 'undefined') return;

  try {
    var sp = (window.settings && window.settings.secure_path) || '';
    if (!/^[A-Za-z0-9_-]+$/.test(sp)) return;

    var ICONS = {
      gauge: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 14 4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0"/></svg>',
      swap: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3 4 7l4 4"/><path d="M4 7h16"/><path d="m16 21 4-4-4-4"/><path d="M20 17H4"/></svg>',
      pkg: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/><path d="M12 22V12"/><path d="m3.3 7 7.7 4.73a2 2 0 0 0 2 0L20.7 7"/></svg>',
      clip: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6"/><path d="M9 16h6"/></svg>',
      act: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/></svg>',
      shield: '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 13c0 5-3.5 7.5-8 9-4.5-1.5-8-4-8-9V5l8-3 8 3z"/><path d="m9 12 2 2 4-4"/></svg>',
      chev: '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-chevron-down h-4 w-4 shrink-0 text-muted-foreground transition-transform duration-200"><path d="m6 9 6 6 6-6"/></svg>'
    };
    var ITEMS = [
      { href: '/' + sp + '/suzu-relay', label: '中转管理', icon: 'swap' },
      { href: '/' + sp + '/suzu-enterprise', label: '企业库存', icon: 'pkg' },
      { href: '/' + sp + '/suzu-machine-orders', label: '机器履约', icon: 'clip' },
      { href: '/' + sp + '/suzu-shards', label: '组别管理', icon: 'pkg' },
      { href: '/' + sp + '/suzu-shard-exceptions', label: '异常队列', icon: 'act' },
      { href: '/' + sp + '/suzu-health', label: '线路健康', icon: 'act' },
      { href: '/' + sp + '/suzu-distribution', label: '分发状态', icon: 'act' },
      { href: '/' + sp + '/suzu-support', label: '客服桥设置', icon: 'act' },
      { href: '/' + sp + '/suzu-log3-investigation', label: 'LOG-3调查工作台', icon: 'shield' },
      { href: '/' + sp + '/suzu-totp', label: '两步验证', icon: 'shield' }
    ];
    for (var v = 0; v < ITEMS.length; v++) {
      if (ITEMS[v].href.indexOf('/' + sp + '/suzu-') !== 0) return;
    }

    function buildGroup() {
      var wrap = document.createElement('div');
      wrap.setAttribute('data-suzu-menu', '1');

      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'inline-flex items-center whitespace-nowrap text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 hover:bg-accent hover:text-accent-foreground h-12 justify-start text-wrap rounded-none px-6 w-full';
      var iconBox = document.createElement('div');
      iconBox.className = 'mr-2';
      setIcon(iconBox, ICONS.gauge);
      btn.appendChild(iconBox);
      btn.appendChild(document.createTextNode('运维管理'));
      var chevBox = document.createElement('div');
      chevBox.className = 'ml-auto';
      setIcon(chevBox, ICONS.chev);
      btn.appendChild(chevBox);

      var listWrap = document.createElement('div');
      listWrap.className = 'overflow-hidden text-sm transition-all';
      var ul = document.createElement('ul');
      ITEMS.forEach(function (it) {
        var li = document.createElement('li');
        li.className = 'my-1 ml-8';
        var a = document.createElement('a');
        a.setAttribute('href', it.href);
        var ab = document.createElement('button');
        ab.type = 'button';
        ab.className = 'inline-flex items-center whitespace-nowrap text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 hover:bg-accent hover:text-accent-foreground h-10 justify-start text-wrap rounded-none px-2 w-full border-l border-l-slate-500';
        var ib = document.createElement('div');
        ib.className = 'mr-2';
        setIcon(ib, ICONS[it.icon]);
        ab.appendChild(ib);
        ab.appendChild(document.createTextNode(it.label));
        a.appendChild(ab);
        li.appendChild(a);
        ul.appendChild(li);
      });
      listWrap.appendChild(ul);
      btn.addEventListener('click', function () {
        try {
          var open = listWrap.style.display !== 'none';
          listWrap.style.display = open ? 'none' : '';
          var svg = chevBox.querySelector('svg');
          if (svg) svg.style.transform = open ? 'rotate(-90deg)' : '';
        } catch (e) { /* isolated */ }
      });
      wrap.appendChild(btn);
      wrap.appendChild(listWrap);
      return wrap;
    }

    function ensureStyle() {
      if (document.querySelector('style[data-suzu-menu-style]')) return;
      var st = document.createElement('style');
      st.setAttribute('data-suzu-menu-style', '1');
      st.textContent = 'nav[data-collapsed="true"] [data-suzu-menu]{display:none}';
      document.head.appendChild(st);
    }

    /* Reconcile the injected group with the current structure:
       - exactly one valid anchor worldwide: our group must sit in
         that nav, right after the anchor group (inject or relocate);
       - anything else (sidebar gone, replaced, or ambiguous): our
         group — and only our group — is withdrawn. Native nodes are
         never touched. */
    function reconcile() {
      var scan = scanSidebar(document.querySelectorAll('aside'));
      var ours = document.querySelector('[data-suzu-menu]');
      if (scan.validCount !== 1 || !scan.nav || !scan.anchor) {
        if (ours) ours.remove();
        return;
      }
      if (ours && ours.parentNode !== scan.nav) {
        ours.remove();
        ours = null;
      }
      if (!ours) {
        ensureStyle();
        var group = buildGroup();
        if (scan.anchor.nextSibling) scan.nav.insertBefore(group, scan.anchor.nextSibling);
        else scan.nav.appendChild(group);
      }
    }

    /* Observer lifecycle (review FIX-02): ONE global childList
       observer for the whole document lifetime. A narrow observer on
       the aside subtree cannot perceive the aside itself being
       removed or replaced (the mutation lands on its parent), so the
       watch never narrows; instead, mutation records are filtered for
       relevance (anything touching an aside/nav, or a top-level
       structural change) and reconciles are debounced at 120ms. Our
       own injection produces relevant mutations too, but reconcile is
       idempotent, so the follow-up pass is a no-op. */
    function nodeRelevant(node) {
      if (!node || node.nodeType !== 1) return false;
      if (node.tagName === 'ASIDE' || node.tagName === 'NAV') return true;
      return typeof node.querySelector === 'function' && !!node.querySelector('aside, nav');
    }

    function mutationRelevant(m) {
      var t = m.target;
      if (t && t.nodeType === 1) {
        if (t.tagName === 'ASIDE' || t.tagName === 'NAV') return true;
        if (t === document.documentElement || t === document.body) return true;
        if (typeof t.closest === 'function' && t.closest('aside')) return true;
      }
      for (var i = 0; i < m.addedNodes.length; i++) {
        if (nodeRelevant(m.addedNodes[i])) return true;
      }
      for (var j = 0; j < m.removedNodes.length; j++) {
        if (nodeRelevant(m.removedNodes[j])) return true;
      }
      return false;
    }

    var timer = null;
    var observer = new MutationObserver(function (mutations) {
      var relevant = false;
      for (var i = 0; i < mutations.length; i++) {
        if (mutationRelevant(mutations[i])) { relevant = true; break; }
      }
      if (!relevant || timer) return;
      timer = setTimeout(function () {
        timer = null;
        try { reconcile(); } catch (e) { /* extension errors stay isolated */ }
      }, 120);
    });

    observer.observe(document.documentElement, { childList: true, subtree: true });
    reconcile();

    /* ==== NODE-SPLIT: category tabs on the native node-manage page ====
       Injects a 普通线路 / 企业线路 / 全部 tab bar above the node
       table and filters rows by category. Category truth comes from
       GET /api/v2/<secure>/suzu/enterprise/lines/ids (the inventory-
       node registry). Row identity comes from the page's own data
       channel: the table renders nodes in exactly the order
       GET .../server/manage/getNodes returns them, and each row is
       VERIFIED against that payload by its visible node name, under
       a global name-uniqueness gate (the rendered ID badge is not a
       reliable identity in this dist — measured 41/97 rows showing
       a number that is not the node's id). Fail-closed like the
       sidebar: any misalignment (route, counts, names, duplicates)
       means nothing is injected and nothing is hidden. Only rows
       this code hid itself (through its own sz-nodetab-hidden
       class) are ever un-hidden again, and a row's inline display
       is never written. */
    try {
      var HIDE_CLASS = 'sz-nodetab-hidden';
      var nm = {
        mode: 'ordinary',
        idsData: null,    // raw lines/ids payload, validated before use
        ent: null,        // validated { set: {id:true}, counts: {...} }
        nodes: null,      // getNodes payload: [{id, name}] in render order
        /* In-flight fetch ownership, per generation (GPT M-01-R1):
           the value is the gen that owns the in-flight request, 0
           when idle. A stale request settling must never clear a
           newer generation's flag. */
        idsFetchGen: 0,
        nodesFetchGen: 0,
        /* Request-level ownership gate (GPT M-01-R1 residual): held
           only for the synchronous fetch() call itself; see
           createFetchOwnership. */
        ownership: createFetchOwnership(),
        /* Data lifecycle (GPT M-01): datasets are scoped to one
           route entry. gen is bumped on route entry, route leave
           and the single bounded auto-refetch; a fetch response
           carrying a stale gen is discarded, never applied. */
        gen: 0,
        active: false,
        refetchSpent: false,
        bar: null,
        table: null
      };

      function enterRoute() {
        nm.gen++;
        nm.active = true;
        nm.mode = 'ordinary';
        nm.idsData = null;
        nm.ent = null;
        nm.nodes = null;
        nm.refetchSpent = false;
      }

      function leaveRoute() {
        nm.gen++;
        nm.active = false;
        nm.idsData = null;
        nm.ent = null;
        nm.nodes = null;
        teardownNodeTabs();
      }

      /* One bounded auto-refetch per route entry when the rendered
         table and the fetched datasets disagree (the native page
         may have refreshed its own data after an edit). A second
         disagreement leaves the tabs off until the next entry. */
      function handleMisalignment() {
        if (!nm.refetchSpent) {
          nm.refetchSpent = true;
          nm.gen++;
          nm.idsData = null;
          nm.ent = null;
          nm.nodes = null;
          teardownNodeTabs();
          fetchLineIds();
          fetchNodeOrder();
          return;
        }
        teardownNodeTabs();
      }

      function readAdminToken() {
        // DB-02: the credential lives in the httpOnly suzu_auth_token cookie
        // and is bridged server-side (CookieAuthBridge); JS only reads the
        // suzu_auth_session presence fingerprint. A truthy return means
        // "session present" - it is never sent as an Authorization value.
        try {
          var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
          var v = m ? decodeURIComponent(m[1]) : '';
          if (!v) return '';
          ['access_token', 'SUZU_ACCESS_TOKEN', 'auth_data'].forEach(function (k) {
            try { localStorage.removeItem(k); } catch (e) {}
          });
          return 'cookie:' + v;
        } catch (e) { /* cookie unavailable */ }
        return '';
      }

      function fetchLineIds() {
        if (nm.idsData || nm.idsFetchGen === nm.gen || !nm.active) return;
        var token = readAdminToken();
        if (!token) return;
        var gen = nm.gen;
        nm.idsFetchGen = gen;
        nm.ownership.runOwn(function () {
          return fetch('/api/v2/' + sp + '/suzu/enterprise/lines/ids', {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }
          });
        }).then(function (r) { return r.json(); }).then(function (j) {
          if (nm.idsFetchGen === gen) nm.idsFetchGen = 0;
          if (gen !== nm.gen) return; // stale response: a newer generation owns the state
          if (!j || j.status !== 'success' || !j.data) return;
          nm.idsData = j.data;
          applyNodeTabs();
        }).catch(function () {
          if (nm.idsFetchGen === gen) nm.idsFetchGen = 0;
        });
      }

      /* The page's own node payload, in render order — the identity
         channel for the table rows (verified per row by name). */
      function fetchNodeOrder() {
        if (nm.nodes || nm.nodesFetchGen === nm.gen || !nm.active) return;
        var token = readAdminToken();
        if (!token) return;
        var gen = nm.gen;
        nm.nodesFetchGen = gen;
        nm.ownership.runOwn(function () {
          return fetch('/api/v2/' + sp + '/server/manage/getNodes', {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }
          });
        }).then(function (r) { return r.json(); }).then(function (j) {
          if (nm.nodesFetchGen === gen) nm.nodesFetchGen = 0;
          if (gen !== nm.gen) return; // stale response guard, as above
          if (!j || j.status !== 'success' || !Array.isArray(j.data)) return;
          nm.nodes = j.data.map(function (n) { return { id: n.id, name: n.name }; });
          applyNodeTabs();
        }).catch(function () {
          if (nm.nodesFetchGen === gen) nm.nodesFetchGen = 0;
        });
      }

      /* Native-data refresh hook (GPT M-01-R1): while this page is
         open, the native app may refetch its node list after an
         edit (or another admin's change lands in its refresh). Any
         such refetch invalidates the extension's datasets so
         classification is rebuilt from fresh payloads — a same-name
         rebuild or a membership change can no longer ride on stale
         caches. The hook only OBSERVES request URLs (fetch + XHR);
         requests pass through untouched. Attribution is per request
         (GPT M-01-R1 residual): the fetch wrapper snapshots the
         ownership gate synchronously at entry and registers this
         callback only for requests that are not the extension's
         own, so a native completion is never swallowed by an
         in-flight extension request, whatever the settle order.
         (XHR needs no gate: the extension never issues XHRs, so
         every XHR getNodes is native by construction.) */
      var nativeRefreshTimer = null;
      function onNativeNodesFetch() {
        if (!nm.active) return;
        if (nativeRefreshTimer) return;
        nativeRefreshTimer = setTimeout(function () {
          nativeRefreshTimer = null;
          if (!nm.active) return;
          nm.gen++;
          nm.idsData = null;
          nm.ent = null;
          nm.nodes = null;
          nm.refetchSpent = false;
          teardownNodeTabs();
          applyNodeTabs();
        }, 250);
      }

      function isNodesUrl(u) {
        try { return /\/server\/manage\/getNodes(\?|#|$)/.test(String(u || '')); }
        catch (e) { return false; }
      }

      var installedNodesFetch = null;
      var installedNodesXhr = null;

      function installNativeRefreshHook() {
        var origFetch = null;
        var origOpen = null;
        var origSend = null;
        try {
          if (typeof window.fetch === 'function' && window.fetch !== installedNodesFetch) {
            origFetch = window.fetch;
            installedNodesFetch = wrapNodesFetch(window.fetch, nm.ownership, isNodesUrl, onNativeNodesFetch);
            window.fetch = installedNodesFetch;
          }
        } catch (e) { /* observation only; never break the native channel */ }
        try {
          var XHR = window.XMLHttpRequest;
          if (XHR && XHR.prototype && installedNodesXhr !== XHR) {
            origOpen = XHR.prototype.open;
            origSend = XHR.prototype.send;
            XHR.prototype.open = function (m, u) {
              try { this.__suzuNodesUrl = isNodesUrl(u); } catch (e) {}
              return origOpen.apply(this, arguments);
            };
            XHR.prototype.send = function () {
              try {
                if (this.__suzuNodesUrl) {
                  this.addEventListener('load', function () { onNativeNodesFetch(); });
                }
              } catch (e) {}
              return origSend.apply(this, arguments);
            };
            installedNodesXhr = XHR;
          }
        } catch (e) { /* as above */ }
        // Record how to put the global channel back exactly as found;
        // reachable through the module export uninstallNativeRefreshHook.
        nativeHookUninstaller = function () {
          try {
            if (origFetch && window.fetch === installedNodesFetch) window.fetch = origFetch;
          } catch (e) { /* ignore */ }
          try {
            if (installedNodesXhr) {
              if (origOpen) installedNodesXhr.prototype.open = origOpen;
              if (origSend) installedNodesXhr.prototype.send = origSend;
            }
          } catch (e) { /* ignore */ }
          installedNodesFetch = null;
          installedNodesXhr = null;
        };
      }

      function ensureTabStyle() {
        if (document.querySelector('style[data-suzu-nodetabs-style]')) return;
        var st = document.createElement('style');
        st.setAttribute('data-suzu-nodetabs-style', '1');
        st.textContent =
          '.sz-nodetabs{display:flex;align-items:center;gap:.25rem;flex-wrap:wrap;margin-bottom:1rem}' +
          '.sz-nodetabs button{appearance:none;border:1px solid hsl(var(--border));background:hsl(var(--card));color:hsl(var(--muted-foreground));' +
          'border-radius:.5rem;padding:.375rem .875rem;font-size:.875rem;font-weight:500;cursor:pointer;line-height:1.25rem}' +
          '.sz-nodetabs button:hover{color:hsl(var(--foreground))}' +
          '.sz-nodetabs button.active{background:hsl(var(--secondary));color:hsl(var(--secondary-foreground))}' +
          '.sz-nodetabs .sz-nodetabs-count{font-weight:400;opacity:.75;margin-left:.25rem}' +
          '.sz-nodetabs .sz-nodetabs-note{margin-left:auto;font-size:.8125rem;color:hsl(var(--muted-foreground))}' +
          /* Row hiding is owned exclusively through this class
             (GPT M-02): the extension never writes a row's inline
             display, so rows hidden by the native logic for its own
             reasons are never restored or claimed by the tabs. */
          '.' + HIDE_CLASS + '{display:none !important}';
        document.head.appendChild(st);
      }

      /* Find the node table: the first table whose every row yields
         a visible node name (4th cell). Returns
         {table, rows:[{tr, name}]} or null. */
      function probeNodeTable() {
        var tables = document.querySelectorAll('table');
        for (var ti = 0; ti < tables.length; ti++) {
          var table = tables[ti];
          var body = table.querySelector('tbody');
          if (!body) continue;
          var trs = body.querySelectorAll('tr');
          if (!trs.length) continue;
          var rows = [];
          var named = 0;
          for (var i = 0; i < trs.length; i++) {
            var name = extractRowName(trs[i]);
            if (name !== null) named++;
            rows.push({ tr: trs[i], name: name });
          }
          if (named === trs.length) {
            return { table: table, rows: rows };
          }
        }
        return null;
      }

      function findTableCard(table) {
        var el = table;
        for (var i = 0; i < 6 && el; i++) {
          var cls = (el.className || '').toString();
          if (cls.indexOf('rounded-md') !== -1 && cls.indexOf('border') !== -1) return el;
          el = el.parentElement;
        }
        return null;
      }

      function buildTabBar() {
        var bar = document.createElement('div');
        bar.setAttribute('data-suzu-nodetabs', '1');
        bar.className = 'sz-nodetabs';
        var defs = [
          { mode: 'ordinary', label: '普通线路', count: nm.ent.counts.ordinary },
          { mode: 'enterprise', label: '企业线路', count: nm.ent.counts.enterprise },
          { mode: 'all', label: '全部', count: nm.ent.counts.total }
        ];
        defs.forEach(function (d) {
          var b = document.createElement('button');
          b.type = 'button';
          b.setAttribute('data-suzu-nodetab', d.mode);
          b.appendChild(document.createTextNode(d.label));
          var c = document.createElement('span');
          c.className = 'sz-nodetabs-count';
          c.textContent = '(' + (d.count != null ? d.count : '?') + ')';
          b.appendChild(c);
          if (d.mode === nm.mode) b.className = 'active';
          b.addEventListener('click', function () {
            nm.mode = d.mode;
            var btns = bar.querySelectorAll('button[data-suzu-nodetab]');
            for (var i = 0; i < btns.length; i++) {
              btns[i].className = btns[i].getAttribute('data-suzu-nodetab') === nm.mode ? 'active' : '';
            }
            applyNodeTabs();
          });
          bar.appendChild(b);
        });
        var note = document.createElement('span');
        note.className = 'sz-nodetabs-note';
        note.setAttribute('data-suzu-nodetabs-note', '1');
        bar.appendChild(note);
        return bar;
      }

      function unhideMarked(scope) {
        var marked = (scope || document).querySelectorAll('tr.' + HIDE_CLASS);
        for (var i = 0; i < marked.length; i++) {
          marked[i].classList.remove(HIDE_CLASS);
        }
      }

      function teardownNodeTabs() {
        if (nm.bar) { nm.bar.remove(); nm.bar = null; }
        nm.table = null;
        unhideMarked(document);
      }

      function applyNodeTabs() {
        if (!routeIsNodeManage(location.hash)) {
          if (nm.active) leaveRoute(); else teardownNodeTabs();
          return;
        }
        if (!nm.active) enterRoute();
        if (!nm.idsData) fetchLineIds();
        if (!nm.nodes) fetchNodeOrder();
        if (!nm.idsData || !nm.nodes) return;
        if (!nm.ent) {
          /* Strict payload validation (GPT M-04) before any row is
             hidden: shape, uniqueness, membership and counts must
             all reconcile against the getNodes payload. */
          nm.ent = validateLineIds(nm.idsData, nm.nodes.map(function (n) { return n.id; }));
          if (!nm.ent) { handleMisalignment(); return; }
        }
        var probe = probeNodeTable();
        if (!probe) { teardownNodeTabs(); return; }
        /* Integrity gates: the rendered rows, the page payload and
           the endpoint counts must all reconcile — same total, every
           row's visible name matching the payload node at the same
           position under global name uniqueness, and the classified
           enterprise row count equal to the endpoint count. Any
           drift means: no filtering (one bounded refetch first). */
        var domNames = probe.rows.map(function (r) { return r.name; });
        var entRows = 0;
        nm.nodes.forEach(function (n) { if (nm.ent.set[n.id]) entRows++; });
        if (probe.rows.length !== nm.ent.counts.total
            || entRows !== nm.ent.counts.enterprise
            || !rowsAlignWithNodes(domNames, nm.nodes)) {
          handleMisalignment();
          return;
        }
        /* (Re)insert the bar above the table card when missing or
           when React replaced the table subtree. */
        if (!nm.bar || nm.table !== probe.table || !nm.bar.isConnected) {
          if (nm.bar) nm.bar.remove();
          nm.bar = buildTabBar();
          nm.table = probe.table;
          ensureTabStyle();
          var card = findTableCard(probe.table);
          var anchor = card || probe.table;
          if (anchor.parentNode) anchor.parentNode.insertBefore(nm.bar, anchor);
          else { teardownNodeTabs(); return; }
        }
        var visible = 0;
        probe.rows.forEach(function (r, i) {
          var show = rowVisible(rowCategory(nm.nodes[i].id, nm.ent.set), nm.mode);
          if (show) {
            visible++;
            r.tr.classList.remove(HIDE_CLASS);
          } else {
            r.tr.classList.add(HIDE_CLASS);
          }
        });
        /* Write the note only when its text actually changes
           (GPT M-03): rewriting it on every pass re-triggers the
           MutationObserver and the refresh never settles. */
        var note = nm.bar.querySelector('[data-suzu-nodetabs-note]');
        /* GPT R-02 deployment condition: the tabs are a display
           filter only — native select-all and bulk actions still
           cover every node, including tab-hidden ones (verified in
           the replica). The bar must say so, next to the tabs. */
        var noteText = '分类仅影响显示，原生全选及批量操作仍作用于全部节点 · 当前显示 ' + visible + ' 条';
        if (note && note.textContent !== noteText) note.textContent = noteText;
      }

      var nmTimer = null;
      function scheduleNodeTabs() {
        if (nmTimer) return;
        nmTimer = setTimeout(function () {
          nmTimer = null;
          try { applyNodeTabs(); } catch (e) { /* isolated */ }
        }, 150);
      }

      /* Revalidation is cheap and idempotent (probe + reconcile), and
         route content swaps land as large subtree replacements, so on
         the manage route any structural mutation earns one debounced
         re-check; off-route we only watch for a bar to tear down. */
      var nmObserver = new MutationObserver(function () {
        if (!routeIsNodeManage(location.hash) && !nm.bar) return;
        scheduleNodeTabs();
      });
      nmObserver.observe(document.documentElement, { childList: true, subtree: true });
      window.addEventListener('hashchange', scheduleNodeTabs);
      installNativeRefreshHook();
      scheduleNodeTabs();
    } catch (e) {
      /* Node tabs are an overlay; any failure leaves the native page as-is. */
    }
  } catch (e) {
    /* Never let the extension break the native console. */
  }

  /* ==== USER-GOV: governance on the native user details dialog ==== */
  function parseDialogUserId(text) {
    if (typeof text !== 'string' || text.length > 64) return null;
    var match = text.match(/[:：]\s*(\d+)\s*$/);
    return match ? parseInt(match[1], 10) : null;
  }

  /* The dialog user id is acted on by governance/shard write POSTs, so
     a first-match read of the visible text is not enough (F-T-01-14):
     any muted element whose text ends in a colon-number would win if it
     happened to render first. Require consensus instead: every such
     element in the dialog must agree on one id; conflicting or absent
     evidence yields null and the overlays stay out (fail-closed). */
  function resolveDialogUserId(texts) {
    if (!Array.isArray(texts)) return null;
    var found = null;
    for (var i = 0; i < texts.length; i++) {
      var id = parseDialogUserId(texts[i]);
      if (id === null) continue;
      if (found === null) found = id;
      else if (id !== found) return null;
    }
    return found;
  }

  function validateGovStatusPayload(j) {
    if (!j || j.status !== 'success') return null;
    var data = j.data;
    if (!data || typeof data !== 'object' || Array.isArray(data) ||
        !Number.isInteger(data.user_id) || data.user_id <= 0 ||
        typeof data.exempt !== 'boolean' ||
        (data.suppressed_until !== null && !Number.isInteger(data.suppressed_until))) return null;
    var gov = data.gov;
    if (gov === null) return data;
    if (!gov || typeof gov !== 'object' || Array.isArray(gov) ||
        (gov.status !== 'LIMITED' && gov.status !== 'RELEASED') ||
        !Number.isInteger(gov.limit_bps) || !Number.isInteger(gov.started_at) ||
        !Number.isInteger(gov.expires_at) ||
        (gov.status === 'LIMITED' && !Number.isInteger(gov.generation)) ||
        (gov.released_at !== null && !Number.isInteger(gov.released_at))) return null;
    return data;
  }

  function fmtGovTs(ts) {
    var date = new Date(ts * 1000);
    function pad(n) { return String(n).padStart(2, '0'); }
    return String(date.getFullYear()).padStart(4, '0') + '-' +
      pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + ' ' +
      pad(date.getHours()) + ':' + pad(date.getMinutes());
  }

  function govStateView(data, nowSec) {
    var gov = data.gov;
    if (gov && gov.status === 'LIMITED') {
      return { kind: 'limited', text: '自动限速中 · ' + Math.round(gov.limit_bps / 102.4) / 10 +
        ' KB/s · 至 ' + fmtGovTs(gov.expires_at), canRelease: true };
    }
    if (data.suppressed_until && data.suppressed_until > nowSec) {
      return { kind: 'suppressed', text: '已手动解除 · 本周期抑制至 ' +
        fmtGovTs(data.suppressed_until), canRelease: false };
    }
    if (gov) return { kind: 'released', text: '治理限速已解除', canRelease: false };
    if (data.exempt) return { kind: 'exempt', text: '管理员套餐 · 治理豁免', canRelease: false };
    return { kind: 'none', text: '未触发', canRelease: false };
  }

  try {
    var govPath = (window.settings && window.settings.secure_path) || '';
    if (!/^[A-Za-z0-9_-]+$/.test(govPath)) return;

    var govRow = null;
    var govTimer = null;
    var govRowMarker = '[data-suzu-gov-row]';

    function readGovToken() {
      // DB-02: the credential lives in the httpOnly suzu_auth_token cookie
      // and is bridged server-side (CookieAuthBridge); JS only reads the
      // suzu_auth_session presence fingerprint. A truthy return means
      // "session present" - it is never sent as an Authorization value.
      try {
        var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
        var v = m ? decodeURIComponent(m[1]) : '';
        if (!v) return '';
        ['access_token', 'SUZU_ACCESS_TOKEN', 'auth_data'].forEach(function (k) {
          try { localStorage.removeItem(k); } catch (e) {}
        });
        return 'cookie:' + v;
      } catch (e) { /* cookie unavailable */ }
      return '';
    }

    function onGovRoute() {
      return location.hash.replace(/^#/, '').split('?')[0].replace(/\/$/, '') === '/user/manage';
    }

    function findGovDialog() {
      if (!onGovRoute()) return null;
      var candidates = [];
      document.querySelectorAll('[role="dialog"]').forEach(function (dialog) {
        var headers = dialog.querySelectorAll('div.text-muted-foreground');
        var texts = [];
        headers.forEach(function (header) { texts.push(header.textContent); });
        var id = resolveDialogUserId(texts);
        if (id === null) return;

        var sections = dialog.querySelectorAll('div.rounded-lg.border.p-4');
        if (sections.length < 2) return;
        var container = sections[1].querySelector('div.space-y-0\\.5');
        if (!container) return;
        var rows = container.querySelectorAll(':scope > div.flex.items-center:not(' + govRowMarker + '):not([data-suzu-shard-row])');
        if (rows.length !== 5) return;
        candidates.push({ dialog: dialog, id: id, anchor: rows[4] });
      });
      return candidates.length === 1 ? candidates[0] : null;
    }

    var removeGovRow = function () {
      if (!govRow) return;
      clearInterval(govRow.refreshTimer);
      govRow.refreshTimer = null;
      govRow.row.remove();
      govRow = null;
    };

    function matchesGovDialog(state, candidate) {
      return candidate && candidate.id === state.id && candidate.dialog === state.dialog &&
        candidate.anchor === state.anchor && state.dialog.contains(state.row) &&
        state.row.previousSibling === state.anchor;
    }

    function ownsGovDialog(state) {
      if (govRow !== state) return false;
      if (matchesGovDialog(state, findGovDialog())) return true;
      removeGovRow();
      return false;
    }

    async function govRequest(path, method, body) {
      var token = readGovToken();
      if (!token) throw new Error('Missing admin token');
      var response = await fetch('/api/v2/' + govPath + '/user/' + path, {
        method: method,
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
        body: body
      });
      if (!response.ok) {
        var err = new Error('Governance request failed');
        err.status = response.status;
        throw err;
      }
      return response.json();
    }

    async function releaseGovRow(state, button) {
      try {
        if (!ownsGovDialog(state) || state.loading || state.releasing) return;
        if (!state.cycle) {
          await loadGovRow(state);
          return;
        }
        state.releasing = true;
        button.disabled = true;
        button.textContent = '解除中…';
        var result;
        try {
          result = await govRequest('govRelease', 'POST', JSON.stringify({
            id: state.id,
            generation: state.cycle.generation,
            expires_at: state.cycle.expires_at
          }));
          if (!result || result.status !== 'success' || !result.data || result.data.released !== true) {
            throw new Error('Governance release failed');
          }
        } catch (e) {
          if (!ownsGovDialog(state)) return;
          state.releasing = false;
          if (e.status === 409) {
            state.value.textContent = '状态已变化，正在刷新…';
            await loadGovRow(state);
            return;
          }
          state.value.textContent = '解除失败，请刷新重试';
          button.disabled = false;
          button.textContent = '解除限速';
          return;
        }
        if (!ownsGovDialog(state)) return;
        state.releasing = false;
        await loadGovRow(state);
      } catch (e) {
        if (govRow === state) removeGovRow();
      }
    }

    async function loadGovRow(state) {
      state.loading = true;
      try {
        var payload = await govRequest('govStatus?id=' + state.id, 'GET');
        if (!ownsGovDialog(state)) return;
        var data = validateGovStatusPayload(payload);
        if (!data || data.user_id !== state.id) {
          removeGovRow();
          return;
        }

        var view = govStateView(data, Math.floor(Date.now() / 1000));
        state.cycle = view.canRelease
          ? { generation: data.gov.generation, expires_at: data.gov.expires_at }
          : null;
        state.cell.replaceChildren(state.value);
        state.value.textContent = view.text;
        if (view.canRelease) {
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'ml-2 rounded border border-input px-2 py-0.5 text-xs hover:bg-accent';
          button.textContent = '解除限速';
          button.addEventListener('click', function () { releaseGovRow(state, button); });
          state.cell.appendChild(button);
        }
        state.fetchedAt = Date.now();
      } catch (e) {
        if (govRow === state) removeGovRow();
      } finally {
        state.loading = false;
      }
    }

    function reconcileGovRow() {
      var candidate = findGovDialog();
      if (govRow && !matchesGovDialog(govRow, candidate)) removeGovRow();
      if (!candidate) return;
      if (!govRow) {
        var row = candidate.anchor.cloneNode(true);
        if (row.children.length !== 2) return;
        row.setAttribute('data-suzu-gov-row', '');
        row.setAttribute('data-user-id', candidate.id);
        row.children[0].textContent = '治理限速';
        var cell = row.children[1];
        var value = document.createElement('span');
        value.textContent = '…';
        cell.replaceChildren(value);
        var state = Object.assign(candidate, { row: row, cell: cell, value: value, fetchedAt: 0, cycle: null });
        govRow = state;
        candidate.anchor.after(row);
        state.refreshTimer = setInterval(function () {
          try {
            if (ownsGovDialog(state) && !state.loading && !state.releasing) {
              loadGovRow(state);
            }
          } catch (e) {
            if (govRow === state) removeGovRow();
          }
        }, 10000);
      }
      if (!govRow.loading && !govRow.releasing && Date.now() - govRow.fetchedAt >= 10000) {
        loadGovRow(govRow);
      }
    }

    function scheduleGovRow() {
      if (govTimer !== null) return;
      govTimer = setTimeout(function () {
        govTimer = null;
        try { reconcileGovRow(); } catch (e) { removeGovRow(); }
      }, 150);
    }

    var govObserver = new MutationObserver(function (records) {
      try {
        if (!govRow && !onGovRoute()) return;
        var nativeChanged = records.some(function (record) {
          var target = record.target.nodeType === 1 ? record.target : record.target.parentElement;
          if (target && target.closest(govRowMarker)) return false;
          if (record.type !== 'childList') return true;
          return Array.from(record.addedNodes).concat(Array.from(record.removedNodes)).some(function (node) {
            if (govRow && node === govRow.row) return !govRow.dialog.contains(node);
            return node.nodeType !== 1 || !node.matches(govRowMarker);
          });
        });
        if (nativeChanged) scheduleGovRow();
      } catch (e) {
        removeGovRow();
      }
    });
    govObserver.observe(document.documentElement, {
      childList: true, subtree: true, characterData: true, attributes: true,
      attributeFilter: ['class', 'role']
    });
    window.addEventListener('hashchange', scheduleGovRow);
    scheduleGovRow();
  } catch (e) {
    /* Governance is an isolated overlay. */
    if (govRow) removeGovRow();
  }

  /* ==== USER-SHARD (B4): shard attribution on the native user details dialog ====
     Shows the user's shard attribution (group + kind) and, only when
     the move switch is on, the move-initiation entry. With the
     switch off the entry renders closed — the server refuses too
     (ShardMoveService), so UI and API agree. Fail-closed like every
     other overlay in this file: any anomaly removes the row and
     leaves the native dialog untouched. */
  try {
    var shardPath = (window.settings && window.settings.secure_path) || '';
    if (!/^[A-Za-z0-9_-]+$/.test(shardPath)) return;

    var shardRow = null;
    var shardTimer = null;
    var shardRowMarker = '[data-suzu-shard-row]';
    var KIND_LABELS = { 0: '未归属', 1: '正式', 2: '临时(试用)', 3: '历史' };

    function readShardToken() {
      // DB-02: the credential lives in the httpOnly suzu_auth_token cookie
      // and is bridged server-side (CookieAuthBridge); JS only reads the
      // suzu_auth_session presence fingerprint. A truthy return means
      // "session present" - it is never sent as an Authorization value.
      try {
        var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
        var v = m ? decodeURIComponent(m[1]) : '';
        if (!v) return '';
        ['access_token', 'SUZU_ACCESS_TOKEN', 'auth_data'].forEach(function (k) {
          try { localStorage.removeItem(k); } catch (e) {}
        });
        return 'cookie:' + v;
      } catch (e) { /* cookie unavailable */ }
      return '';
    }

    function onShardRoute() {
      return location.hash.replace(/^#/, '').split('?')[0].replace(/\/$/, '') === '/user/manage';
    }

    function findShardDialog() {
      if (!onShardRoute()) return null;
      var candidates = [];
      document.querySelectorAll('[role="dialog"]').forEach(function (dialog) {
        var headers = dialog.querySelectorAll('div.text-muted-foreground');
        var texts = [];
        headers.forEach(function (header) { texts.push(header.textContent); });
        var id = resolveDialogUserId(texts);
        if (id === null) return;
        var sections = dialog.querySelectorAll('div.rounded-lg.border.p-4');
        if (sections.length < 2) return;
        var container = sections[1].querySelector('div.space-y-0\\.5');
        if (!container) return;
        var rows = container.querySelectorAll(':scope > div.flex.items-center:not([data-suzu-gov-row]):not(' + shardRowMarker + ')');
        if (rows.length !== 5) return;
        candidates.push({ dialog: dialog, id: id, anchor: rows[4] });
      });
      return candidates.length === 1 ? candidates[0] : null;
    }

    function removeShardRow() {
      if (!shardRow) return;
      clearInterval(shardRow.refreshTimer);
      shardRow.refreshTimer = null;
      shardRow.row.remove();
      shardRow = null;
    }

    function matchesShardDialog(state, candidate) {
      return candidate && candidate.id === state.id && candidate.dialog === state.dialog &&
        candidate.anchor === state.anchor && state.dialog.contains(state.row);
    }

    function ownsShardDialog(state) {
      if (shardRow !== state) return false;
      if (matchesShardDialog(state, findShardDialog())) return true;
      removeShardRow();
      return false;
    }

    async function shardRequest(path, method, body) {
      var token = readShardToken();
      if (!token) throw new Error('Missing admin token');
      var response = await fetch('/api/v2/' + shardPath + '/suzu/shard/' + path, {
        method: method,
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
        body: body
      });
      var payload = await response.json().catch(function () { return null; });
      if (!response.ok || !payload || payload.status !== 'success') {
        var err = new Error((payload && payload.message) || 'Shard request failed');
        err.status = response.status;
        throw err;
      }
      return payload.data;
    }

    function renderShardRow(state, data) {
      var user = data.user || {};
      var cell = state.cell;
      cell.replaceChildren();
      var value = document.createElement('span');
      if (user.shard_id) {
        var shardName = data.shard ? data.shard.name : ('#' + user.shard_id);
        value.textContent = shardName + ' · ' + (KIND_LABELS[user.shard_kind] || ('kind ' + user.shard_kind));
      } else {
        value.textContent = '未归属';
      }
      cell.appendChild(value);

      if (data.in_flight_move) {
        var mv = document.createElement('span');
        mv.className = 'ml-2 text-xs';
        mv.textContent = '迁组在途 → 组别 #' + data.in_flight_move.to_shard_id + '（' + data.in_flight_move.state + '）';
        cell.appendChild(mv);
        var withdraw = document.createElement('button');
        withdraw.type = 'button';
        withdraw.className = 'ml-2 rounded border border-input px-2 py-0.5 text-xs hover:bg-accent';
        withdraw.textContent = '撤回迁组';
        withdraw.addEventListener('click', function () {
          if (!ownsShardDialog(state)) return;
          withdraw.disabled = true;
          shardRequest('moves/' + data.in_flight_move.id + '/withdraw', 'POST', JSON.stringify({}))
            .then(function () { return loadShardRow(state); })
            .catch(function () { withdraw.disabled = false; });
        });
        cell.appendChild(withdraw);
        return;
      }

      if (!data.move_enabled) {
        var off = document.createElement('span');
        off.className = 'ml-2 text-xs';
        off.textContent = '迁组未开启';
        cell.appendChild(off);
        return;
      }
      if (!user.shard_id || user.shard_kind !== 1) return;

      var select = document.createElement('select');
      select.className = 'ml-2 rounded border border-input px-1 py-0.5 text-xs';
      (data.serving_shards || []).forEach(function (s) {
        if (s.id === user.shard_id) return;
        var opt = document.createElement('option');
        opt.value = s.id;
        opt.textContent = s.name;
        select.appendChild(opt);
      });
      if (!select.children.length) return;
      cell.appendChild(select);
      var go = document.createElement('button');
      go.type = 'button';
      go.className = 'ml-2 rounded border border-input px-2 py-0.5 text-xs hover:bg-accent';
      go.textContent = '发起迁组';
      go.addEventListener('click', function () {
        if (!ownsShardDialog(state)) return;
        go.disabled = true;
        shardRequest('users/' + state.id + '/move', 'POST',
          JSON.stringify({ to_shard_id: parseInt(select.value, 10) }))
          .then(function () { return loadShardRow(state); })
          .catch(function (e) {
            value.textContent = '发起失败：' + (e.message || '请求失败');
            go.disabled = false;
          });
      });
      cell.appendChild(go);
    }

    async function loadShardRow(state) {
      state.loading = true;
      try {
        var data = await shardRequest('users/' + state.id + '/attribution', 'GET');
        if (!ownsShardDialog(state)) return;
        if (!data || !data.user || data.user.id !== state.id) { removeShardRow(); return; }
        renderShardRow(state, data);
        state.fetchedAt = Date.now();
      } catch (e) {
        if (shardRow === state) removeShardRow();
      } finally {
        state.loading = false;
      }
    }

    function reconcileShardRow() {
      var candidate = findShardDialog();
      if (shardRow && !matchesShardDialog(shardRow, candidate)) {
        removeShardRow();
      }
      if (!candidate) return;
      if (!shardRow) {
        var row = candidate.anchor.cloneNode(true);
        if (row.children.length !== 2) return;
        row.setAttribute('data-suzu-shard-row', '');
        row.setAttribute('data-user-id', candidate.id);
        row.children[0].textContent = '组别归属';
        var cell = row.children[1];
        var value = document.createElement('span');
        value.textContent = '…';
        cell.replaceChildren(value);
        var state = Object.assign(candidate, { row: row, cell: cell, fetchedAt: 0, loading: false });
        shardRow = state;
        candidate.anchor.after(row);
        state.refreshTimer = setInterval(function () {
          try {
            if (ownsShardDialog(state) && !state.loading) loadShardRow(state);
          } catch (e) {
            if (shardRow === state) removeShardRow();
          }
        }, 15000);
      }
      if (!shardRow.loading && Date.now() - shardRow.fetchedAt >= 15000) {
        loadShardRow(shardRow);
      }
    }

    function scheduleShardRow() {
      if (shardTimer !== null) return;
      shardTimer = setTimeout(function () {
        shardTimer = null;
        try { reconcileShardRow(); } catch (e) { removeShardRow(); }
      }, 150);
    }

    var shardObserver = new MutationObserver(function () {
      try {
        if (!shardRow && !onShardRoute()) return;
        scheduleShardRow();
      } catch (e) {
        removeShardRow();
      }
    });
    shardObserver.observe(document.documentElement, { childList: true, subtree: true });
    window.addEventListener('hashchange', scheduleShardRow);
    scheduleShardRow();
  } catch (e) {
    /* Shard attribution is an isolated overlay. */
    if (shardRow) removeShardRow();
  }
})();
