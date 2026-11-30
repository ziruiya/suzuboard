/* Subscription link migration grace (subtoken-grace V1.0) for the member
 * center: dual-mode reset entry, grace countdown and the self-service
 * "revoke old link" action. The stock SPA has no UI for any of this, so —
 * like suzu-enterprise.js — this asset observes the dashboard route, reads
 * the grace state the API returns on getSubscribe (token_grace; the old
 * token itself is never exposed by the API and never shown here), and
 * renders one card. Spec: R-01/R-10/R-11/R-12 in the frozen V1.0 ruleset. */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested under node) ---- */

  // Server expiry is the truth (R-11): seconds left is recomputed from the
  // expires_at timestamp on every tick, never decremented locally.
  function formatCountdown(expiresAt, nowSeconds) {
    var left = Math.max(0, Math.floor(expiresAt - nowSeconds));
    var d = Math.floor(left / 86400);
    var h = Math.floor((left % 86400) / 3600);
    var m = Math.floor((left % 3600) / 60);
    var s = left % 60;
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return (d > 0 ? d + ' 天 ' : '') + p(h) + ':' + p(m) + ':' + p(s);
  }

  function graceStateFromSubscribe(data) {
    var g = (data && data.token_grace) || {};
    var n = (data && data.token_notice) || null;
    return {
      active: !!g.active,
      expiresAt: g.expires_at ? Number(g.expires_at) : null,
      secondsLeft: g.seconds_left ? Number(g.seconds_left) : 0,
      subscribeUrl: (data && data.subscribe_url) || '',
      notice: n && n.type ? { type: String(n.type), at: n.at ? Number(n.at) : null } : null
    };
  }

  /* SG-05-R3: request-context guard. Every async entry point captures a
   * ticket (generation + session value) before dispatch; when the account
   * or route context changes, sync() bumps the generation, and any late
   * response holding an old ticket is discarded instead of writing the
   * previous account's state or subscribe URL into the new page. */
  function createContextGuard() {
    var gen = 0;
    var auth = null;
    var route = null;
    return {
      setContext: function (nextAuth, nextRoute) { gen += 1; auth = nextAuth || null; route = nextRoute || null; return gen; },
      capture: function () { return { gen: gen, auth: auth, route: route }; },
      isCurrent: function (ticket) {
        return !!ticket && ticket.gen === gen && ticket.auth === auth && ticket.route === route;
      },
      /* SG-05-R3-R1: the cached context only updates when sync() runs.
       * A callback must ALSO compare against live reads taken at commit
       * time, so a response that lands after the session value changed
       * but before any observer fired sync() is still discarded. */
      isLive: function (ticket, liveAuth, liveRoute) {
        return this.isCurrent(ticket)
          && (liveAuth || null) === ticket.auth
          && (liveRoute || null) === ticket.route;
      }
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      formatCountdown: formatCountdown,
      graceStateFromSubscribe: graceStateFromSubscribe,
      createContextGuard: createContextGuard
    };
  }
  if (typeof window === 'undefined' || !window.fetch) return;
  if (window.__suzuSubgrace) return;
  window.__suzuSubgrace = true;

  var origFetch = window.fetch.bind(window);
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var guard = createContextGuard();
  var route = null;
  var authHeader = null;
  var state = null;          // graceStateFromSubscribe(...) result
  var pendingMode = null;    // 'grace' | 'secure' | 'revoke' awaiting confirm
  var resultUrl = '';        // new subscribe URL after a successful reset
  var busy = false;
  var message = '';
  var tickTimer = null;

  function sessionToken() {
    try {
      var session = JSON.parse(localStorage.getItem(tokenKey));
      return session && (!session.expire || session.expire > Date.now()) ? session.value : null;
    } catch (e) {
      return null;
    }
  }

  function api(path, data) {
    var opts = { headers: { Authorization: authHeader } };
    if (data) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(data);
    }
    return origFetch('/api/v1' + path, opts).then(function (r) { return r.json(); });
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function currentRoute() {
    return (location.hash.slice(1) || location.pathname).split('?')[0];
  }

  var RISK_GRACE = '平滑迁移后，新链接立即生效；旧链接在 7 天内继续有效，且能获取最新连接配置。'
    + '请务必在 7 天内把每台设备上保存的订阅地址换成新地址——只刷新旧地址不够，宽限结束后旧地址将失效。'
    + '如果旧链接已经泄露，请不要用平滑迁移，改用安全重置。';
  var RISK_SECURE = '安全重置后，新链接立即生效，旧链接立即失效。所有设备需要换成新地址后才能再刷新订阅。';
  var RISK_REVOKE = '停用后旧链接立即失效，当前链接和连接凭据不变。注意：如果旧链接已经泄露且对方已经下载过最新配置，'
    + '仅停用旧链接不能撤销对方手里的凭据，还需要再执行一次安全重置。';

  function removeCard() {
    var card = document.getElementById('suzu-grace-card');
    if (card) card.remove();
    if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
  }

  function render() {
    var app = document.getElementById('app');
    if (!app || !state) return;
    var card = document.getElementById('suzu-grace-card');
    if (!card) {
      card = document.createElement('div');
      card.id = 'suzu-grace-card';
      card.style.cssText = 'margin:16px;padding:16px 18px;border:1px solid #e4e4e7;border-radius:12px;background:#fff;color:#18181b;font-size:14px;line-height:1.7;';
      app.insertBefore(card, app.firstChild);
    }
    var html = '<div style="font-weight:700;font-size:15px;margin-bottom:6px;">订阅链接迁移</div>';

    if (state.notice && state.notice.type === 'admin_reset') {
      html += '<div style="margin-bottom:10px;padding:10px 12px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;">'
        + '您的订阅链接已由管理员于 ' + esc(state.notice.at ? new Date(state.notice.at * 1000).toLocaleString() : '')
        + ' 重置，旧链接已立即失效。请在下方复制最新订阅地址，并把各设备上保存的地址换成新地址。</div>';
    }

    if (state.active) {
      html += '<div style="margin-bottom:8px;">旧链接宽限生效中，剩余 <b id="suzu-grace-countdown">'
        + esc(formatCountdown(state.expiresAt, Date.now() / 1000)) + '</b>'
        + '（到期时间 ' + esc(new Date(state.expiresAt * 1000).toLocaleString()) + '）。'
        + '宽限期内旧链接仍可拉取最新连接配置，请尽快把各设备保存的订阅地址换成新地址。</div>'
        + '<div style="margin-bottom:10px;"><button id="suzu-grace-revoke" type="button" '
        + 'style="padding:6px 14px;border:1px solid #dc2626;color:#dc2626;background:#fff;border-radius:8px;cursor:pointer;">立即停用旧链接</button></div>';
    }

    if (pendingMode === 'revoke') {
      html += '<div style="margin:10px 0;padding:10px 12px;background:#fef2f2;border-radius:8px;">' + esc(RISK_REVOKE)
        + '<div style="margin-top:8px;"><button id="suzu-grace-confirm" type="button" '
        + 'style="padding:6px 14px;background:#dc2626;color:#fff;border:0;border-radius:8px;cursor:pointer;">确认停用</button> '
        + '<button id="suzu-grace-cancel" type="button" style="padding:6px 14px;border:1px solid #d4d4d8;background:#fff;border-radius:8px;cursor:pointer;">取消</button></div></div>';
    } else if (pendingMode === 'grace' || pendingMode === 'secure') {
      html += '<div style="margin:10px 0;padding:10px 12px;background:#fffbeb;border-radius:8px;">'
        + esc(pendingMode === 'grace' ? RISK_GRACE : RISK_SECURE)
        + '<div style="margin-top:8px;"><button id="suzu-grace-confirm" type="button" '
        + 'style="padding:6px 14px;background:#18181b;color:#fff;border:0;border-radius:8px;cursor:pointer;">确认执行</button> '
        + '<button id="suzu-grace-cancel" type="button" style="padding:6px 14px;border:1px solid #d4d4d8;background:#fff;border-radius:8px;cursor:pointer;">取消</button></div></div>';
    } else {
      html += '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px;">'
        + '<button id="suzu-grace-mode-grace" type="button" style="padding:7px 16px;background:#18181b;color:#fff;border:0;border-radius:8px;cursor:pointer;">平滑迁移（旧链接保留 7 天）</button>'
        + '<button id="suzu-grace-mode-secure" type="button" style="padding:7px 16px;border:1px solid #18181b;background:#fff;color:#18181b;border-radius:8px;cursor:pointer;">安全重置（旧链接立即失效）</button>'
        + '</div>';
    }

    if (resultUrl) {
      html += '<div style="margin-top:12px;padding:10px 12px;background:#f0fdf4;border-radius:8px;">新订阅地址：'
        + '<div style="word-break:break-all;font-family:monospace;font-size:12px;margin:6px 0;">' + esc(resultUrl) + '</div>'
        + '<button id="suzu-grace-copy" type="button" style="padding:5px 12px;border:1px solid #16a34a;color:#16a34a;background:#fff;border-radius:8px;cursor:pointer;">复制新地址</button>'
        + '<div style="margin-top:6px;">请把各设备上保存的订阅地址换成这个新地址，只刷新旧地址不够。</div></div>';
    }
    if (message) {
      html += '<div style="margin-top:8px;color:#52525b;">' + esc(message) + '</div>';
    }
    card.innerHTML = html;

    var bind = function (id, fn) { var el = document.getElementById(id); if (el) el.addEventListener('click', fn); };
    bind('suzu-grace-mode-grace', function () { pendingMode = 'grace'; render(); });
    bind('suzu-grace-mode-secure', function () { pendingMode = 'secure'; render(); });
    bind('suzu-grace-revoke', function () { pendingMode = 'revoke'; render(); });
    bind('suzu-grace-cancel', function () { pendingMode = null; render(); });
    bind('suzu-grace-confirm', function () { executePending(); });
    bind('suzu-grace-copy', function () {
      if (navigator.clipboard) navigator.clipboard.writeText(resultUrl);
    });

    if (tickTimer) clearInterval(tickTimer);
    if (state.active) {
      tickTimer = setInterval(function () {
        var el = document.getElementById('suzu-grace-countdown');
        if (!el) { clearInterval(tickTimer); tickTimer = null; return; }
        el.textContent = formatCountdown(state.expiresAt, Date.now() / 1000);
      }, 1000);
    }
  }

  function executePending() {
    if (busy || !pendingMode) return;
    busy = true;
    var mode = pendingMode;
    var ticket = guard.capture();
    var done = function () { busy = false; };
    // SG-05-R3: a response that lands after an account/route switch is
    // dropped entirely — it must not write this account's new subscribe
    // URL or messages into another account's page.
    var stale = function () { return !guard.isLive(ticket, sessionToken(), currentRoute()); };
    if (mode === 'revoke') {
      api('/user/revokePrevToken', {}).then(function (res) {
        if (stale()) { done(); return; }
        pendingMode = null;
        message = res && res.status === 'success' ? '旧链接已停用。' : '停用失败，请稍后重试。';
        return load().then(done);
      }).catch(function () { if (stale()) { done(); return; } message = '停用失败，请稍后重试。'; render(); done(); });
      return;
    }
    var path = '/user/resetSecurity' + (mode === 'grace' ? '?mode=grace' : '');
    api(path).then(function (res) {
      if (stale()) { done(); return; }
      pendingMode = null;
      if (res && res.status === 'success' && res.data) {
        resultUrl = String(res.data);
        message = mode === 'grace' ? '平滑迁移完成，旧链接宽限 7 天。' : '安全重置完成，旧链接已立即失效。';
      } else {
        message = '重置失败，请稍后重试。';
      }
      return load().then(done);
    }).catch(function () { if (stale()) { done(); return; } message = '重置失败，请稍后重试。'; render(); done(); });
  }

  function load() {
    var ticket = guard.capture();
    return api('/user/getSubscribe').then(function (res) {
      if (!guard.isLive(ticket, sessionToken(), currentRoute())) return; // SG-05-R3/R1: late response, other context
      if (res && res.status === 'success') {
        state = graceStateFromSubscribe(res.data);
        render();
      }
    }).catch(function () { /* keep the page untouched on failure */ });
  }

  function sync() {
    var nextRoute = currentRoute();
    var nextAuth = sessionToken();
    if (route !== nextRoute || authHeader !== nextAuth) {
      route = nextRoute;
      authHeader = nextAuth;
      guard.setContext(nextAuth, nextRoute);
      state = null;
      pendingMode = null;
      resultUrl = '';
      message = '';
      removeCard();
      if (authHeader && route === '/dashboard') load();
    }
  }

  function start() {
    new MutationObserver(sync).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    window.addEventListener('storage', sync);
    sync();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
