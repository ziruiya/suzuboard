/* Subscribe-address upgrade guidance (2026-12-05, owner-directed redesign).
 *
 * The old suzu-subgrace migration card is retired: users did not understand
 * it. Instead, for accounts that predate the 2026-11-06 subscribe-address
 * change and have never rotated their link through the current system,
 * the dashboard's "import subscription" action list (copy address / import
 * to Clash Mi / SingBox / Shadowrocket) is swapped for a single plain
 * guidance button: 「因系统升级，点此重置订阅，然后重新导入订阅」.
 * Clicking it performs a grace-mode reset (new link live at once, old link
 * keeps pulling the current config for 7 days), then shows the new address
 * in place for re-import. Everyone else — new accounts and anyone who has
 * already reset — sees the stock panel untouched.
 *
 * The "already reset" fact is server-side truth, never guessed from the
 * link: SubscriptionTokenService stamps v2_user.token_migrated_at on every
 * rotation, and getSubscribe reports token_migration.needed. When needed
 * is false this script does nothing at all.
 */
(function () {
  'use strict';

  /* ---- pure helper (unit-tested under node) ---- */
  function parseMigration(data) {
    var mig = (data && data.token_migration) || {};
    return {
      needed: !!mig.needed,
      migratedAt: mig.migrated_at ? Number(mig.migrated_at) : null
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { parseMigration: parseMigration };
  }
  if (typeof window === 'undefined' || !window.fetch) return;
  if (window.__suzuSubreset) return;
  window.__suzuSubreset = true;

  var origFetch = window.fetch.bind(window);
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var authHeader = null;
  var armed = false;       // server says this account still owes a migration
  var resetDone = false;   // guidance clicked and reset succeeded this session
  var newUrl = '';
  var busy = false;
  var failed = false;
  var loadedFor = null;    // auth value token_migration was last fetched for

  function sessionToken() {
    try {
      var session = JSON.parse(localStorage.getItem(tokenKey));
      return session && (!session.expire || session.expire > Date.now()) ? session.value : null;
    } catch (e) {
      return null;
    }
  }

  function api(path) {
    return origFetch('/api/v1' + path, { headers: { Authorization: authHeader } })
      .then(function (r) { return r.json(); });
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function currentRoute() {
    return (location.hash.slice(1) || location.pathname).split('?')[0];
  }

  // The stock import action list: the ul.n-list whose rows are the QR /
  // copy / one-click-import actions of the dashboard's third shortcut step.
  function findImportList() {
    var lists = document.querySelectorAll('ul.n-list');
    for (var i = 0; i < lists.length; i++) {
      var text = lists[i].textContent || '';
      if (text.indexOf('复制订阅地址') >= 0 && text.indexOf('导入到') >= 0
        && text.indexOf('扫描二维码订阅') >= 0) {
        return lists[i];
      }
    }
    return null;
  }

  var GUIDE_ID = 'suzu-subreset-guide';
  var RESULT_ID = 'suzu-subreset-result';

  function removeBlocks() {
    var g = document.getElementById(GUIDE_ID);
    if (g) g.remove();
    var r = document.getElementById(RESULT_ID);
    if (r) r.remove();
  }

  function guideHtml() {
    return '<div style="font-weight:700;font-size:15px;margin-bottom:8px;">订阅地址升级</div>'
      + '<button id="suzu-subreset-go" type="button" '
      + 'style="display:block;width:100%;padding:12px 16px;background:#18181b;color:#fff;border:0;border-radius:8px;cursor:pointer;font-size:15px;">'
      + '因系统升级，点此重置订阅，然后重新导入订阅</button>'
      + (failed ? '<div style="margin-top:8px;color:#dc2626;">重置失败，请稍后重试。</div>' : '');
  }

  function resultHtml() {
    return '<div style="font-weight:700;font-size:15px;margin-bottom:6px;">重置完成，请重新导入订阅</div>'
      + '<div style="padding:10px 12px;background:#f0fdf4;border-radius:8px;">新订阅地址：'
      + '<div style="word-break:break-all;font-family:monospace;font-size:12px;margin:6px 0;">' + esc(newUrl) + '</div>'
      + '<button id="suzu-subreset-copy" type="button" style="padding:5px 12px;border:1px solid #16a34a;color:#16a34a;background:#fff;border-radius:8px;cursor:pointer;">复制新地址</button>'
      + '<div style="margin-top:6px;">请把新地址导入客户端完成重新导入。旧地址 7 天内仍可使用，刷新本页后一键导入将使用新地址。</div></div>';
  }

  function makeBlock(id, html) {
    var div = document.createElement('div');
    div.id = id;
    div.style.cssText = 'margin:12px 16px;padding:14px 16px;border:1px solid #e4e4e7;border-radius:12px;background:#fff;color:#18181b;font-size:14px;line-height:1.7;';
    div.innerHTML = html;
    return div;
  }

  // Keep the stock import list swapped out while this account owes (or has
  // just completed) the upgrade reset. Runs on every DOM mutation; settles
  // as soon as the page matches the desired state.
  function apply() {
    if (currentRoute() !== '/dashboard') { removeBlocks(); return; }
    if (!armed && !resetDone) return;
    if (sessionToken() !== authHeader) { disarm(); return; }
    var list = findImportList();
    if (!list || !list.parentNode) return;
    var wantId = resetDone ? RESULT_ID : GUIDE_ID;
    var otherId = resetDone ? GUIDE_ID : RESULT_ID;
    var other = document.getElementById(otherId);
    if (other) other.remove();
    var block = document.getElementById(wantId);
    if (!block) {
      block = makeBlock(wantId, resetDone ? resultHtml() : guideHtml());
      list.parentNode.insertBefore(block, list);
      var go = document.getElementById('suzu-subreset-go');
      if (go) go.addEventListener('click', doReset);
      var copy = document.getElementById('suzu-subreset-copy');
      if (copy) copy.addEventListener('click', function () {
        if (navigator.clipboard) navigator.clipboard.writeText(newUrl);
      });
    }
    if (list.style.display !== 'none') list.style.display = 'none';
  }

  function doReset() {
    if (busy || resetDone) return;
    busy = true;
    failed = false;
    // Grace mode: the new link is live immediately and the old link keeps
    // pulling the current config for 7 days, so nothing breaks while the
    // user re-imports. The rotation also stamps token_migrated_at, which
    // is what makes this guidance disappear for good after a refresh.
    api('/user/resetSecurity?mode=grace').then(function (res) {
      busy = false;
      if (sessionToken() !== authHeader) { disarm(); return; }
      if (res && res.status === 'success' && res.data) {
        newUrl = String(res.data);
        resetDone = true;
        armed = false;
        var g = document.getElementById(GUIDE_ID);
        if (g) g.remove();
        apply();
      } else {
        failed = true;
        var guide = document.getElementById(GUIDE_ID);
        if (guide) { guide.innerHTML = guideHtml(); bindGo(guide); }
      }
    }).catch(function () {
      busy = false;
      failed = true;
      var guide = document.getElementById(GUIDE_ID);
      if (guide) { guide.innerHTML = guideHtml(); bindGo(guide); }
    });
  }

  function bindGo(guide) {
    var go = guide.querySelector('#suzu-subreset-go');
    if (go) go.addEventListener('click', doReset);
  }

  function disarm() {
    armed = false;
    resetDone = false;
    newUrl = '';
    removeBlocks();
    var list = findImportList();
    if (list) list.style.display = '';
    authHeader = sessionToken();
    if (authHeader && currentRoute() === '/dashboard') load();
  }

  function load() {
    var ticket = authHeader;
    loadedFor = ticket;
    api('/user/getSubscribe').then(function (res) {
      if (sessionToken() !== ticket || ticket !== authHeader) return; // context moved on
      if (res && res.status === 'success') {
        armed = parseMigration(res.data).needed;
        if (armed) apply();
      }
    }).catch(function () {
      // Leave the stock page untouched on failure, but allow a later
      // navigation/mutation to retry the fetch.
      if (loadedFor === ticket) loadedFor = null;
    });
  }

  function sync() {
    var token = sessionToken();
    if (token !== authHeader) {
      authHeader = token;
      armed = false;
      resetDone = false;
      newUrl = '';
      failed = false;
      loadedFor = null;
      removeBlocks();
      var list = findImportList();
      if (list) list.style.display = '';
      if (authHeader && currentRoute() === '/dashboard') load();
      return;
    }
    if (authHeader && currentRoute() === '/dashboard' && loadedFor !== authHeader) {
      load();
      return;
    }
    apply();
  }

  function start() {
    authHeader = sessionToken();
    new MutationObserver(sync).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    if (authHeader && currentRoute() === '/dashboard') load();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
