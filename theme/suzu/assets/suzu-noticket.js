/*
 * Suzu theme extension — removes the user-facing ticket system UI.
 *
 * The ticket product surface was removed in v1.4.57 (the compiled SPA
 * bundle is never modified in this codebase; UI changes ship as theme
 * extensions, same as suzu-home / suzu-topup). What this file does:
 *   - hides every SPA anchor that points at the ticket pages
 *     (the "我的工单" menu entry and the home-page "N tickets being
 *     processed" prompt bar), and
 *   - redirects direct visits to /ticket or /ticket/<id> back home.
 * The SPA routes by location.hash (#/login, #/dashboard, ...), so the
 * ticket route can arrive as a hash route (#/ticket) as well as a plain
 * pathname; both shapes are recognised (F-T-03-07).
 * The /api/v1/user/ticket/* endpoints that remain are the transport of
 * the floating online-consultation widget, not a ticket UI.
 * Everything is exception-isolated: if anything here fails, the native
 * SPA keeps working untouched.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested in node) ---- */

  function normalizePath(p) {
    if (!p) return '';
    var s = String(p);
    var q = s.indexOf('?');
    if (q !== -1) s = s.slice(0, q);
    var h = s.indexOf('#');
    if (h !== -1) s = s.slice(0, h);
    if (s.length > 1 && s.charAt(s.length - 1) === '/') s = s.slice(0, -1);
    return s;
  }

  function isTicketPath(pathname) {
    var p = normalizePath(pathname);
    return p === '/ticket' || p.indexOf('/ticket/') === 0;
  }

  /* The hash-route path of a URL/href ("#/ticket/46" or
     "https://host/#/ticket/46" -> "/ticket/46"), or null when the
     value carries no "#/..." route. */
  function hashPathOf(s) {
    var i = String(s).indexOf('#/');
    return i === -1 ? null : String(s).slice(i + 1);
  }

  /* Extract the path of an href value (absolute or relative) and tell
     whether it points at the removed ticket pages. Hash-routed hrefs
     ("#/ticket", "https://host/#/ticket/46") are resolved through
     their hash route first: normalizePath alone would truncate at
     '#' and the ticket target would be lost (F-T-03-07). F-T-03-08:
     also covers protocol-relative URLs ('//host/ticket' — no '://'
     to find), relative hrefs ('ticket', './ticket', '../ticket' —
     resolved against the root, the only base this SPA serves from)
     and percent-encoded paths ('/%74icket' — decoded once per
     segment before matching, malformed escapes left as-is). */
  function ticketPathOf(href) {
    if (!href) return null;
    var s = String(href);
    var hashPath = hashPathOf(s);
    if (hashPath !== null) {
      var hp = normalizePath(hashPath);
      return isTicketPath(hp) ? hp : null;
    }
    var path = s;
    var scheme = s.indexOf('://');
    if (scheme !== -1) {
      var rest = s.slice(scheme + 3);
      var slash = rest.indexOf('/');
      path = slash === -1 ? '/' : rest.slice(slash);
    } else if (s.indexOf('//') === 0) {
      var rest2 = s.slice(2);
      var slash2 = rest2.indexOf('/');
      path = slash2 === -1 ? '/' : rest2.slice(slash2);
    }
    if (path.charAt(0) !== '/') {
      path = '/' + path.replace(/^(\.\/|\.\.\/)+/, '');
    }
    var decoded = path.split('/').map(function (seg) {
      try { return decodeURIComponent(seg); } catch (e) { return seg; }
    }).join('/');
    var p = normalizePath(decoded);
    return isTicketPath(p) ? p : null;
  }

  /* The route the SPA is actually showing: the hash route when one
     is present, the pathname otherwise. */
  function effectiveRoutePath(pathname, hash) {
    var h = hash || '';
    if (h.indexOf('#/') === 0) return normalizePath(h.slice(1));
    return normalizePath(pathname || '');
  }

  /* The node to hide for a ticket anchor: the enclosing <li> when the
     anchor lives in a menu; otherwise the anchor itself wrapped by up
     to three single-child ancestors (the home prompt bar shape).
     F-T-03-09: an ancestor is only climbed when it is a pure wrapper
     around the anchor — its whole text is the anchor's text and it
     holds no other link/button/input — so a composite container (a
     whole nav block or info bar that merely CONTAINS the ticket
     anchor among other content) is never hidden wholesale; in that
     case only the anchor itself is hidden. */
  function removalTargetFor(anchor) {
    if (!anchor) return null;
    var li = anchor.closest ? anchor.closest('li') : null;
    if (li) return li;
    var anchorText = (anchor.textContent || '').trim();
    var node = anchor;
    for (var i = 0; i < 3; i++) {
      var parent = node.parentElement;
      if (!parent || parent === anchor.ownerDocument.body) break;
      var elements = 0;
      for (var j = 0; j < parent.childNodes.length; j++) {
        if (parent.childNodes[j].nodeType === 1) elements++;
      }
      if (elements !== 1) break;
      if ((parent.textContent || '').trim() !== anchorText) break;
      var others = parent.querySelectorAll('a, button, input, select, textarea');
      var onlyAnchor = others.length === 1 && others[0] === anchor;
      if (!onlyAnchor) break;
      node = parent;
    }
    return node;
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { normalizePath, isTicketPath, ticketPathOf, removalTargetFor, hashPathOf, effectiveRoutePath };
  }

  /* ---- browser bootstrap ---- */

  if (typeof window === 'undefined' || typeof document === 'undefined') return;
  if (window.__suzuNoTicket) return;
  window.__suzuNoTicket = true;

  function guardRoute() {
    try {
      var route = effectiveRoutePath(window.location.pathname, window.location.hash);
      if (!isTicketPath(route)) return;
      if ((window.location.hash || '').indexOf('#/') === 0) {
        // Hash-routed visit: send the SPA itself back to the dashboard
        // instead of reloading the shell.
        window.location.hash = '/dashboard';
      } else {
        window.location.replace('/');
      }
    } catch (e) { /* never break the SPA */ }
  }

  function sweep() {
    try {
      guardRoute();
      var anchors = document.querySelectorAll('a[href]');
      for (var i = 0; i < anchors.length; i++) {
        var a = anchors[i];
        if (!ticketPathOf(a.getAttribute('href'))) continue;
        var target = removalTargetFor(a);
        if (target && target.style.display !== 'none') target.style.display = 'none';
      }
    } catch (e) { /* never break the SPA */ }
  }

  function handleClick(ev) {
    try {
      var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
      if (a && ticketPathOf(a.getAttribute('href'))) {
        ev.preventDefault();
        ev.stopPropagation();
        sweep();
      }
    } catch (e) { /* never break the SPA */ }
  }

  function start() {
    try {
      new MutationObserver(sweep).observe(document.body, { childList: true, subtree: true });
    } catch (e) { /* observer is best-effort */ }
    document.addEventListener('click', handleClick, true);
    window.addEventListener('popstate', sweep);
    window.addEventListener('hashchange', sweep);
    sweep();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
