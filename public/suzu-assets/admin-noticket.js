/*
 * SuzuBoard admin extension — removes the native ticket-management
 * surface from the compiled admin SPA (the dist bundle is never
 * modified; see admin-ext.js for the sibling integration contract).
 *
 * The admin ticket backend (routes + controller) was deleted, so
 * the native pages behind these entries are dead. This
 * file only hides the dead ends and bounces direct visits:
 *   - hides sidebar anchors pointing at #/user/ticket,
 *   - hides the dashboard "pending tickets" stat card,
 *   - redirects the #/user/ticket hash route back to the dashboard.
 * Hiding is cosmetic and fail-open: the backend is gone regardless,
 * and any mismatch here leaves the native console exactly as shipped.
 * Every entry point is exception-isolated.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested in node) ---- */

  /* Hash-route of an href, mirroring admin-ext's normalization: take
     the part after '#', tolerate one trailing slash. */
  function hashRouteOf(href) {
    if (!href) return '';
    var h = String(href);
    var idx = h.indexOf('#');
    if (idx !== -1) h = h.slice(idx + 1);
    if (h.length > 1 && h.charAt(h.length - 1) === '/') h = h.slice(0, -1);
    return h;
  }

  function isTicketAdminRoute(route) {
    if (!route) return false;
    return route === '/user/ticket' || route.indexOf('/user/ticket/') === 0;
  }

  function isTicketHref(href) {
    return isTicketAdminRoute(hashRouteOf(href));
  }

  /* Labels of the dashboard pending-ticket card across the shipped
     admin locales (zh-CN / en-US; ru-RU falls back to the anchor rule
     because its label differs). */
  var PENDING_LABELS = ['待处理工单', 'Pending Tickets', '待处理工单数'];

  function isPendingLabel(text) {
    if (!text) return false;
    var t = String(text).replace(/\s+/g, ' ').trim();
    for (var i = 0; i < PENDING_LABELS.length; i++) {
      if (t === PENDING_LABELS[i]) return true;
    }
    return false;
  }

  /* The node to hide for a matched element: enclosing <li> for menu
     anchors; for the stat card, the closest ancestor carrying a
     "card" class (bounded climb); otherwise the element itself. */
  function removalTargetFor(el, kind) {
    if (!el) return null;
    if (kind === 'menu') {
      var li = el.closest ? el.closest('li') : null;
      return li || el;
    }
    var node = el;
    for (var i = 0; i < 6 && node.parentElement; i++) {
      node = node.parentElement;
      var cls = (node.className && typeof node.className === 'string') ? node.className : '';
      if (/(^|\s)card(\s|$)|rounded|border/.test(cls)) return node;
    }
    return el.parentElement || el;
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { hashRouteOf, isTicketAdminRoute, isTicketHref, isPendingLabel, removalTargetFor, PENDING_LABELS };
  }

  /* ---- browser bootstrap ---- */

  if (typeof window === 'undefined' || typeof document === 'undefined') return;
  if (window.__suzuAdminNoTicket) return;
  window.__suzuAdminNoTicket = true;

  function guardRoute() {
    try {
      if (isTicketAdminRoute(hashRouteOf(window.location.href))) {
        window.location.hash = '#/';
      }
    } catch (e) { /* never break the console */ }
  }

  function hide(el) {
    if (el && el.style.display !== 'none') el.style.display = 'none';
  }

  function sweep() {
    try {
      guardRoute();
      var anchors = document.querySelectorAll('a[href]');
      for (var i = 0; i < anchors.length; i++) {
        if (isTicketHref(anchors[i].getAttribute('href'))) {
          hide(removalTargetFor(anchors[i], 'menu'));
        }
      }
      var all = document.querySelectorAll('div, span, p, h1, h2, h3, h4');
      for (var j = 0; j < all.length; j++) {
        var el = all[j];
        if (el.childElementCount === 0 && isPendingLabel(el.textContent)) {
          hide(removalTargetFor(el, 'card'));
        }
      }
    } catch (e) { /* never break the console */ }
  }

  /* SPA DOM churn can fire the observer in bursts; coalesce pending
     sweeps into one scheduled run instead of a full-page scan per
     mutation batch. The 100ms window is a coalescing delay only: the
     initial sweep and hash changes still run immediately. */
  var sweepTimer = null;
  function scheduleSweep() {
    if (sweepTimer !== null) return;
    sweepTimer = setTimeout(function () {
      sweepTimer = null;
      sweep();
    }, 100);
  }

  function start() {
    try {
      new MutationObserver(scheduleSweep).observe(document.body, { childList: true, subtree: true });
    } catch (e) { /* observer is best-effort */ }
    window.addEventListener('hashchange', sweep);
    sweep();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
