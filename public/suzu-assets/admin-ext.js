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

  function validateAnchor(anchor) {
    if (!anchor || typeof anchor.querySelectorAll !== 'function') return false;
    var links = anchor.querySelectorAll('a');
    var hasServer = false, hasMachine = false;
    for (var i = 0; i < links.length; i++) {
      var href = links[i].getAttribute ? (links[i].getAttribute('href') || '') : '';
      if (href.indexOf('#/server/manage') !== -1) hasServer = true;
      if (href.indexOf('#/server/machine') !== -1) hasMachine = true;
    }
    return hasServer && hasMachine;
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

  /* Structural sidebar discovery: the unique <nav> found inside any
     <aside> whose children contain a valid anchor group. Zero or
     multiple candidates both mean "not the expected sidebar" and the
     caller must fail closed. */
  function findSidebarNav(asides) {
    var candidates = [];
    for (var i = 0; i < asides.length; i++) {
      var aside = asides[i];
      if (!aside || typeof aside.querySelectorAll !== 'function') continue;
      var navs = aside.querySelectorAll('nav');
      for (var j = 0; j < navs.length; j++) {
        if (navs[j] && findAnchorGroup(navs[j].children || [])) {
          candidates.push(navs[j]);
        }
      }
    }
    return candidates.length === 1 ? candidates[0] : null;
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      findAnchorGroup: findAnchorGroup,
      validateAnchor: validateAnchor,
      findSidebarNav: findSidebarNav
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
      chev: '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-chevron-down h-4 w-4 shrink-0 text-muted-foreground transition-transform duration-200"><path d="m6 9 6 6 6-6"/></svg>'
    };
    var ITEMS = [
      { href: '/' + sp + '/suzu-relay', label: '中转管理', icon: 'swap' },
      { href: '/' + sp + '/suzu-enterprise', label: '企业库存', icon: 'pkg' },
      { href: '/' + sp + '/suzu-machine-orders', label: '机器履约', icon: 'clip' },
      { href: '/' + sp + '/suzu-health', label: '线路健康', icon: 'act' }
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
      iconBox.innerHTML = ICONS.gauge;
      btn.appendChild(iconBox);
      btn.appendChild(document.createTextNode('运维管理'));
      var chevBox = document.createElement('div');
      chevBox.className = 'ml-auto';
      chevBox.innerHTML = ICONS.chev;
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
        ib.innerHTML = ICONS[it.icon];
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

    function tryInject() {
      var nav = findSidebarNav(document.querySelectorAll('aside'));
      if (!nav) return false;
      if (nav.querySelector('[data-suzu-menu]')) return true;
      var anchor = findAnchorGroup(nav.children);
      if (!anchor) return false;
      ensureStyle();
      var group = buildGroup();
      if (anchor.nextSibling) nav.insertBefore(group, anchor.nextSibling);
      else nav.appendChild(group);
      return true;
    }

    /* Observer lifecycle: wide watch only until the sidebar exists;
       then narrow to the sidebar subtree; if the sidebar is unmounted
       or replaced, fall back to the wide watch and re-detect. */
    var mode = 'wide';
    var timer = null;
    var observer = new MutationObserver(function () {
      if (timer) return;
      timer = setTimeout(function () {
        timer = null;
        try { step(); } catch (e) { /* extension errors stay isolated */ }
      }, 120);
    });

    function step() {
      tryInject();
      var nav = findSidebarNav(document.querySelectorAll('aside'));
      if (nav && mode === 'wide') {
        mode = 'narrow';
        observer.disconnect();
        var aside = nav.closest ? nav.closest('aside') : null;
        observer.observe(aside || nav, { childList: true, subtree: true });
      } else if (!nav && mode === 'narrow') {
        mode = 'wide';
        observer.disconnect();
        observer.observe(document.documentElement, { childList: true, subtree: true });
      }
    }

    observer.observe(document.documentElement, { childList: true, subtree: true });
    step();
  } catch (e) {
    /* Never let the extension break the native console. */
  }
})();
