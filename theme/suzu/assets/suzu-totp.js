/* Admin two-factor (TOTP) login challenge — theme overlay.
 *
 * Backend contract:
 *   - POST /api/v1/passport/auth/login and POST
 *     /api/v1/passport/auth/token2Login {verify} answer a TOTP-enabled
 *     admin NOT with auth data but with a challenge marker in the
 *     response data ({ totp_required: true, totp_challenge: ... }).
 *   - POST /api/v1/passport/auth/loginTotp { totp_challenge, code }
 *     accepts a TOTP code or a recovery code and returns the normal
 *     auth data { token, auth_data, is_admin }.
 *
 * The stock SPA cannot complete this: its login handlers only look for
 * data.auth_data, so a challenge response reads as "login did nothing".
 * This overlay therefore OBSERVES the SPA's own auth XHRs (axios — the
 * bundle issues auth calls over XMLHttpRequest only; verified in the
 * shipped umi.js) and, when a challenge comes back, runs the second
 * step itself: code dialog -> loginTotp -> persist the returned
 * auth_data under the same storage entry the SPA's own login writes ->
 * navigate to the intended route and reload into a booted session.
 *
 * Fail-open by design: the overlay never alters, delays or drops the
 * SPA's requests or responses. If anything here breaks, the stock login
 * behaves exactly as before (non-TOTP accounts are never challenged and
 * never see this code path at all).
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested under node) ---- */

  var CHALLENGE_RE = /^[a-f0-9]{64}$/;
  var TOKEN_KEY = 'VUE_NAIVE_ACCESS_TOKEN';
  var TOKEN_TTL_MS = 21600 * 1000; // mirrors the stock bundle's own login entry

  // A response body (already-parsed JSON) is a TOTP challenge iff its
  // data block carries totp_required plus a well-formed challenge id.
  // Works for both envelope shapes the backend emits: the login and
  // loginTotp endpoints use the {status, message, data, error} envelope,
  // and the challenge branch of token2Login uses the same envelope (the
  // non-challenge branch returns a bare {data} body — also fine here,
  // it simply has no totp_required flag).
  function parseChallenge(body) {
    var data = body && body.data;
    if (data && data.totp_required === true
      && typeof data.totp_challenge === 'string'
      && CHALLENGE_RE.test(data.totp_challenge)) {
      return { challenge: data.totp_challenge };
    }
    return null;
  }

  // Normalize an XHR/fetch request body into a flat params object:
  // JSON string, form-encoded string, URLSearchParams, FormData or a
  // plain object. Returns null when nothing readable is present.
  function bodyParams(body) {
    if (!body) return null;
    if (typeof body === 'string') {
      try {
        var j = JSON.parse(body);
        if (j && typeof j === 'object') return j;
      } catch (e) { /* not JSON: fall through to form-encoded */ }
      var out = {};
      body.split('&').forEach(function (pair) {
        var kv = pair.split('=');
        if (kv.length >= 2) {
          try { out[decodeURIComponent(kv[0])] = decodeURIComponent(kv.slice(1).join('=')); }
          catch (e) { /* keep the raw pair out */ }
        }
      });
      return out;
    }
    if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
      var u = {};
      body.forEach(function (v, k) { u[k] = v; });
      return u;
    }
    if (typeof FormData !== 'undefined' && body instanceof FormData) {
      var f = {};
      body.forEach(function (v, k) { f[k] = v; });
      return f;
    }
    if (typeof body === 'object') return body;
    return null;
  }

  // Classify an outgoing request. Only the two challenge-issuing calls
  // qualify; loginTotp itself must NOT match (its name merely starts
  // with the login path), and neither may telegramLogin or register.
  // F-P-11-41: the mail-link redemption is POST-only and its single-use
  // code rides the request BODY, so classification needs the body —
  // the XHR hook below therefore classifies at send() time, not open().
  function classifyAuthCall(method, url, body) {
    if (typeof url !== 'string') return null;
    var path = url.split('?')[0];
    var m = String(method || '').toUpperCase();
    if (m === 'POST' && /\/passport\/auth\/login$/.test(path)) return 'login';
    if (m === 'POST' && /\/passport\/auth\/token2Login$/.test(path)) {
      var p = bodyParams(body);
      if (p && typeof p.verify === 'string' && p.verify) return 'ticket';
    }
    return null;
  }

  // The redirect target a ticket-login request carries (F-P-11-41: in
  // the POST body; the URL query is still read for robustness). Default
  // 'dashboard', which is also the backend's own default for mail links.
  function ticketRedirect(url, body) {
    var p = bodyParams(body);
    if (p && p.redirect) return String(p.redirect);
    var m = /[?&]redirect=([^&]*)/.exec(url || '');
    if (!m) return 'dashboard';
    try { return decodeURIComponent(m[1]) || 'dashboard'; }
    catch (e) { return 'dashboard'; }
  }

  // The redirect target on the login page URL (#/login?redirect=...),
  // used after a password login completes its second factor.
  function pageRedirect(hash) {
    var q = (hash || '').split('?')[1] || '';
    var m = /(^|&)redirect=([^&]*)/.exec(q);
    if (!m) return '/dashboard';
    try { return decodeURIComponent(m[2]) || '/dashboard'; }
    catch (e) { return '/dashboard'; }
  }

  // Normalize a route for a hash assignment: '#/dashboard'.
  function hashFor(route) {
    var r = String(route == null ? '' : route).replace(/^#/, '').replace(/^\//, '');
    return '#/' + (r || 'dashboard');
  }

  // The localStorage entry the SPA's own login writes, in the same
  // on-disk form the SPA's storage layer produces.
  function tokenEntry(authData, nowMs) {
    return {
      key: TOKEN_KEY,
      value: JSON.stringify({ value: authData, time: nowMs, expire: nowMs + TOKEN_TTL_MS })
    };
  }

  // loginTotp outcome classification, kept pure so the dialog logic is
  // a thin shell: 'ok' carries auth data; 'dead' means the challenge is
  // gone (expired / attempts exhausted / consumed) and the admin must
  // restart the login; anything else is a retryable bad code.
  function classifyTotpResult(httpStatus, body) {
    var data = body && body.data;
    if (httpStatus === 200 && body && body.status === 'success'
      && data && typeof data.auth_data === 'string' && data.auth_data) {
      return { kind: 'ok', authData: data.auth_data };
    }
    // Only 429 is a trustworthy 'dead' signal: the backend answers a
    // wrong code and an expired/consumed challenge with the identical
    // 400 'Invalid challenge or code', so the two cannot be told apart
    // from the wire (the dialog adds a client-side age hint instead).
    if (httpStatus === 429) return { kind: 'dead' };
    return { kind: 'retry', message: (body && body.message) || '' };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      parseChallenge: parseChallenge,
      classifyAuthCall: classifyAuthCall,
      ticketRedirect: ticketRedirect,
      pageRedirect: pageRedirect,
      hashFor: hashFor,
      tokenEntry: tokenEntry,
      classifyTotpResult: classifyTotpResult
    };
  }
  if (typeof window === 'undefined' || !window.XMLHttpRequest) return;
  if (window.__suzuTotp) return;
  window.__suzuTotp = true;

  /* ---- XHR observation (tee only; requests/responses untouched) ---- */

  var origOpen = window.XMLHttpRequest.prototype.open;
  var origSend = window.XMLHttpRequest.prototype.send;

  window.XMLHttpRequest.prototype.open = function (method, url) {
    // F-P-11-41: classification is deferred to send(), when the body
    // (and with it the ticket's verify code) is known.
    try { this.__suzuTotpPending = { method: String(method || ''), url: String(url) }; }
    catch (e) { this.__suzuTotpPending = null; }
    return origOpen.apply(this, arguments);
  };

  window.XMLHttpRequest.prototype.send = function (body) {
    var info = null;
    try {
      var pending = this.__suzuTotpPending;
      if (pending) {
        var kind = classifyAuthCall(pending.method, pending.url, body);
        info = kind ? { kind: kind, url: pending.url, body: body } : null;
      }
    } catch (e) { info = null; }
    if (info) {
      var xhr = this;
      this.addEventListener('load', function () {
        try { onAuthResponse(xhr, info); } catch (e) { /* never surface */ }
      });
    }
    return origSend.apply(this, arguments);
  };

  function responseBody(xhr) {
    var body = null;
    try { body = xhr.response; } catch (e) { body = null; }
    if (typeof body === 'string') {
      try { body = JSON.parse(body); } catch (e) { return null; }
    }
    return body || null;
  }

  function onAuthResponse(xhr, info) {
    if (xhr.status !== 200) return;
    var hit = parseChallenge(responseBody(xhr));
    if (!hit) return;
    openDialog({
      challenge: hit.challenge,
      mode: info.kind,
      redirect: info.kind === 'ticket' ? ticketRedirect(info.url, info.body) : pageRedirect(location.hash)
    });
  }

  /* ---- challenge dialog ---- */

  var DIALOG_ID = 'suzu-totp-dialog';
  var current = null; // {challenge, mode, redirect, busy}

  function closeDialog() {
    var d = document.getElementById(DIALOG_ID);
    if (d) d.remove();
    current = null;
  }

  function openDialog(state) {
    if (current && current.challenge === state.challenge) return; // duplicate observation
    closeDialog();
    current = { challenge: state.challenge, mode: state.mode, redirect: state.redirect, busy: false, openedAt: Date.now() };

    var wrap = document.createElement('div');
    wrap.id = DIALOG_ID;
    wrap.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(9,9,11,.55);display:flex;align-items:center;justify-content:center;padding:16px;';
    wrap.innerHTML =
      '<div style="background:#fff;color:#18181b;border-radius:12px;max-width:380px;width:100%;padding:22px 22px 18px;box-shadow:0 20px 50px rgba(0,0,0,.3);font-size:14px;line-height:1.7;">'
      + '<div style="font-weight:700;font-size:16px;margin-bottom:6px;">两步验证</div>'
      + '<div>该管理员账号已开启两步验证。请输入验证器应用中的 6 位验证码'
      + '（或一条未使用的恢复码）。验证码 5 分钟内有效，最多尝试 5 次。</div>'
      + '<input id="suzu-totp-code" type="text" inputmode="numeric" autocomplete="one-time-code" '
      + 'placeholder="6 位验证码 / 恢复码" '
      + 'style="display:block;width:100%;box-sizing:border-box;margin:12px 0 4px;padding:10px 12px;border:1px solid #d4d4d8;border-radius:8px;font-size:16px;letter-spacing:1px;">'
      + '<div id="suzu-totp-error" style="display:none;color:#dc2626;margin-top:6px;"></div>'
      + '<div style="display:flex;gap:8px;margin-top:14px;">'
      + '<button id="suzu-totp-submit" type="button" style="flex:1;padding:10px 16px;background:#18181b;color:#fff;border:0;border-radius:8px;cursor:pointer;font-size:15px;">验证并登录</button>'
      + '<button id="suzu-totp-cancel" type="button" style="padding:10px 16px;background:#fff;color:#18181b;border:1px solid #d4d4d8;border-radius:8px;cursor:pointer;font-size:15px;">取消</button>'
      + '</div>'
      + (state.mode === 'ticket'
        ? '<div style="margin-top:10px;color:#71717a;font-size:12px;">取消后本次邮件登录链接即失效，需要重新获取一封登录邮件。</div>'
        : '')
      + '</div>';
    document.body.appendChild(wrap);

    var input = document.getElementById('suzu-totp-code');
    if (input) {
      input.focus();
      input.addEventListener('keydown', function (e) { if (e.key === 'Enter') submitCode(); });
    }
    document.getElementById('suzu-totp-submit').addEventListener('click', submitCode);
    document.getElementById('suzu-totp-cancel').addEventListener('click', closeDialog);
  }

  function showError(text) {
    var el = document.getElementById('suzu-totp-error');
    if (el) { el.textContent = text; el.style.display = 'block'; }
  }

  function submitCode() {
    if (!current || current.busy) return;
    var input = document.getElementById('suzu-totp-code');
    var code = input ? input.value.trim() : '';
    if (!code) { showError('请输入验证码。'); return; }
    current.busy = true;
    var challenge = current.challenge;
    var redirect = current.redirect;

    fetch('/api/v1/passport/auth/loginTotp', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ totp_challenge: challenge, code: code })
    }).then(function (r) {
      return r.json().then(function (body) { return { status: r.status, body: body }; })
        .catch(function () { return { status: r.status, body: null }; });
    }).then(function (res) {
      if (!current || current.challenge !== challenge) return; // dialog moved on
      current.busy = false;
      var verdict = classifyTotpResult(res.status, res.body);
      if (verdict.kind === 'ok') {
        completeLogin(verdict.authData, redirect);
      } else if (verdict.kind === 'dead') {
        showError('本次验证已失效（超时或尝试次数用完），请重新登录获取新的验证码。');
        var submit = document.getElementById('suzu-totp-submit');
        if (submit) submit.disabled = true;
      } else if (Date.now() - current.openedAt > 300 * 1000) {
        // Past the backend's 5-minute challenge TTL a 400 almost
        // certainly means the challenge itself is gone, not the code.
        showError('本次验证已超时失效，请重新登录获取新的验证码。');
        var submitBtn2 = document.getElementById('suzu-totp-submit');
        if (submitBtn2) submitBtn2.disabled = true;
      } else {
        showError(verdict.message ? '验证码不正确：' + verdict.message : '验证码不正确，请重新输入。');
        var inp = document.getElementById('suzu-totp-code');
        if (inp) { inp.select(); }
      }
    }).catch(function () {
      if (!current || current.challenge !== challenge) return;
      current.busy = false;
      showError('网络异常，请稍后重试。');
    });
  }

  function completeLogin(authData, redirect) {
    // DB-02: the loginTotp response already set the httpOnly session
    // cookie server-side, so nothing credential-shaped is written to
    // JS storage here; after the reload the SPA reads the presence
    // cookie. (tokenEntry above is retained only as a tested pure
    // helper for the legacy envelope shape; it is no longer used to
    // persist credentials.)
    closeDialog();
    // Assigning the target hash first drops any consumed ?verify= ticket
    // from the URL, so the reload cannot replay the mail-link login.
    location.hash = hashFor(redirect);
    location.reload();
  }
})();
