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
 * link: the server records every rotation, and getSubscribe reports
 * token_migration.needed. When needed is false this script does
 * nothing at all.
 *
 * resetSecurity contract: the endpoint REQUIRES its caller's account
 * password (missing or
 * wrong password -> HTTP 422, no rotation) and answers with an object
 *   { subscribe_url, client_update_notice }
 * instead of the bare URL string. Every reset flow in this file was
 * adapted accordingly:
 *   1. the guidance reset below asks for the password inline and POSTs
 *      { password, mode: 'grace' }, rendering subscribe_url plus the
 *      server-issued client_update_notice;
 *   2. the stock account page's own reset card (card title 重置订阅信息,
 *      red 重置 button -> stock confirm dialog -> GET resetSecurity) is
 *      intercepted in two layers so the stock feature keeps working:
 *      layer 1 captures the button click before the stock dialog and
 *      runs a combined confirm+password dialog of our own; layer 2 is a
 *      safety net that holds any GET resetSecurity XHR that still slips
 *      through, asks for the password, then re-issues the very same XHR
 *      as a POST carrying the password (single execution — the real
 *      backend response flows back to the SPA untouched).
 * parseResetResult also accepts the legacy bare-string shape, so this
 * overlay stays correct against a pre-change backend during mixed
 * deploy windows.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested under node) ---- */
  function parseMigration(data) {
    var mig = (data && data.token_migration) || {};
    return {
      needed: !!mig.needed,
      migratedAt: mig.migrated_at ? Number(mig.migrated_at) : null
    };
  }

  // resetSecurity success payload, both generations:
  //   legacy: data is the bare subscribe URL string;
  //   current: data is { subscribe_url, client_update_notice }.
  function parseResetResult(data) {
    if (typeof data === 'string' && data) {
      return { ok: true, url: data, notice: null };
    }
    if (data && typeof data === 'object'
      && typeof data.subscribe_url === 'string' && data.subscribe_url) {
      return {
        ok: true,
        url: data.subscribe_url,
        notice: typeof data.client_update_notice === 'string' ? data.client_update_notice : null
      };
    }
    return { ok: false, url: '', notice: null };
  }

  // The one stock call the layer-2 net exists for: the account page's
  // GET /user/resetSecurity (no password, legacy shape expectation).
  // F-T-03-15: a trailing slash on the endpoint still matches, and
  // so do deeper suffix segments (the pinned assertion that froze
  // the /extra form to false was revised under the contract-sync
  // ruling for this item; POST and other endpoints stay unmatched).
  function classifyResetCall(method, url) {
    if (typeof url !== 'string') return false;
    var path = url.split('?')[0].split('#')[0];
    return String(method || '').toUpperCase() === 'GET'
      && /\/user\/resetSecurity(\/.*)?\/?$/.test(path);
  }

  // Stock reset-card titles across the SPA's shipped locales (zh/en/ja/
  // vi/ko/ru/fa). Layer 1
  // keys on this title (plus the red button) so lookalike cards are
  // never touched; if a future locale renames it, layer 1 quietly stops
  // matching and layer 2 still covers the flow.
  var RESET_CARD_TITLES = ['重置订阅信息', '重置訂閱信息',
    'Reset Subscription Information', 'Reset subscription information',
    'サブスクリプション情報のリセット', 'サブスクリプション情報をリセット',
    'Đặt lại thông tin đăng ký', '구독 정보 재설정', '구독 정보 초기화',
    'Сброс информации о подписке', 'بازنشانی اطلاعات اشتراک'];
  // Import-list anchor phrases (F-T-03-10): see findImportList.
  var IMPORT_COPY_PHRASES = ['复制订阅地址', '複製訂閱地址', '複製訂閱網址',
    'Copy Subscription Address', 'Copy subscription address', 'Copy Subscription URL',
    '订阅地址をコピー', '購読アドレスをコピー', 'Sao chép địa chỉ đăng ký',
    '구독 주소 복사', 'Скопировать адрес подписки', 'کپی آدرس اشتراک'];
  var IMPORT_TO_PHRASES = ['导入到', '導入到', 'Import to', 'Import into',
    'にインポート', 'へインポート', 'Nhập vào', '가져오기', '으로 가져오기',
    'Импортировать в', 'Импорт в', 'وارد کردن به'];
  var IMPORT_QR_PHRASES = ['扫描二维码订阅', '掃描二維碼訂閱', '掃描 QR',
    'Scan QR Code to Subscribe', 'Scan QR code', 'Scan the QR',
    'QRコードをスキャン', 'QRコードで購読', 'Quét mã QR', 'QR 코드 스캔',
    'QR 코드로 구독', 'Сканировать QR-код', 'اسکن کد QR'];
  function textHasAny(text, phrases) {
    for (var i = 0; i < phrases.length; i++) {
      if (text.indexOf(phrases[i]) >= 0) return true;
    }
    return false;
  }
  function isImportListText(text) {
    var t = String(text == null ? '' : text);
    return textHasAny(t, IMPORT_COPY_PHRASES)
      && textHasAny(t, IMPORT_TO_PHRASES)
      && textHasAny(t, IMPORT_QR_PHRASES);
  }

  function isResetCardTitle(text) {
    return RESET_CARD_TITLES.indexOf(String(text == null ? '' : text).trim()) !== -1;
  }
  // Stock reset-button labels across the same shipped locales (layer 1
  // previously recognised only 重置 / Reset, so ja/vi/ko/ru/fa users
  // silently fell through to layer 2 — F-T-03-14).
  var RESET_BUTTON_TEXTS = ['重置', '重設', 'Reset', 'リセット',
    'Đặt lại', '초기화', 'Сброс', 'بازنشانی'];
  function isResetButtonText(text) {
    return RESET_BUTTON_TEXTS.indexOf(String(text == null ? '' : text).trim()) !== -1;
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      parseMigration: parseMigration,
      parseResetResult: parseResetResult,
      classifyResetCall: classifyResetCall,
      isResetCardTitle: isResetCardTitle,
      isImportListText: isImportListText,
      isResetButtonText: isResetButtonText
    };
  }
  if (typeof window === 'undefined' || !window.fetch) return;
  if (window.__suzuSubreset) return;
  window.__suzuSubreset = true;

  var origFetch = window.fetch.bind(window);
  var REQUEST_TIMEOUT_MS = 15000;

  // Every fetch this file issues is time-bounded (F-T-03-12, same
  // pattern as suzu-topup.js): without it a hung getSubscribe left
  // loadedFor pinned so sync() never retried, and a hung
  // resetSecurity left doReset's busy flag set for the whole session.
  // Aborting rejects the promise, which routes into the callers'
  // existing failure paths (they clear loadedFor / busy).
  function timedFetch(url, opts) {
    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var o = opts || {};
    if (ctrl) o.signal = ctrl.signal;
    var promise = origFetch(url, o);
    if (!ctrl) return promise;
    var timer = setTimeout(function () { ctrl.abort(); }, REQUEST_TIMEOUT_MS);
    return promise.then(function (v) {
      clearTimeout(timer);
      return v;
    }, function (e) {
      clearTimeout(timer);
      throw e;
    });
  }
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var authHeader = null;
  var armed = false;       // server says this account still owes a migration
  var resetDone = false;   // guidance clicked and reset succeeded this session
  var newUrl = '';
  var serverNotice = null; // client_update_notice from the reset response
  var busy = false;
  var failedMsg = '';
  var loadedFor = null;    // auth value token_migration was last fetched for

  function sessionToken() {
    // DB-02: the credential lives in the httpOnly suzu_auth_token
    // cookie (bridged server-side by CookieAuthBridge). JS only reads
    // the suzu_auth_session presence fingerprint, used purely as the
    // session identity for change detection - never as a credential.
    try {
      var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
      var v = m ? decodeURIComponent(m[1]) : '';
      return v ? 'cookie:' + v : null;
    } catch (e) {
      return null;
    }
  }

  function api(path) {
    return timedFetch('/api/v1' + path, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); });
  }

  function apiPost(path, bodyObj) {
    return timedFetch('/api/v1' + path, {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
      body: JSON.stringify(bodyObj)
    }).then(function (r) {
      return r.json().then(function (body) { return { status: r.status, body: body }; })
        .catch(function () { return { status: r.status, body: null }; });
    });
  }

  /* F-T-03-16: the guidance/result blocks and the password modal pick
     their colours from the panel's active theme (the stock app toggles
     a .dark class on <html>) instead of hard-coding a white card, which
     glared as a bright block on dark-themed panels. */
  function isDarkTheme() {
    try {
      return document.documentElement.classList.contains('dark')
        || (document.body && document.body.classList.contains('dark'));
    } catch (e) { return false; }
  }
  function blockColors() {
    return isDarkTheme()
      ? { bg: '#1B1E25', fg: '#F5F6F8', border: '#3A404B', inputBg: '#282C35', doneBg: '#14532d' }
      : { bg: '#fff', fg: '#18181b', border: '#e4e4e7', inputBg: '#fff', doneBg: '#f0fdf4' };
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
  // All three concepts (copy / import-to / scan-QR) must be present, in
  // ANY of the SPA's shipped locales: the previous Chinese-only anchor
  // never matched for en/ja/vi/ko/ru/fa users, so the upgrade guidance
  // silently never rendered for them (F-T-03-10; the same defect
  // suzu-topup.js already fixed for its own anchor).
  function findImportList() {
    var lists = document.querySelectorAll('ul.n-list');
    for (var i = 0; i < lists.length; i++) {
      if (isImportListText(lists[i].textContent || '')) return lists[i];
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
    var c = blockColors();
    return '<div style="font-weight:700;font-size:15px;margin-bottom:8px;">订阅地址升级</div>'
      + '<div style="margin-bottom:8px;">因系统升级，点此重置订阅，然后重新导入订阅。重置需要输入账号密码确认。</div>'
      + '<input id="suzu-subreset-password" type="password" autocomplete="current-password" placeholder="账号密码" '
      + 'style="display:block;width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid ' + c.border + ';border-radius:8px;font-size:14px;margin-bottom:8px;background:' + c.inputBg + ';color:' + c.fg + ';">'
      + '<button id="suzu-subreset-go" type="button" '
      + 'style="display:block;width:100%;padding:12px 16px;background:#18181b;color:#fff;border:0;border-radius:8px;cursor:pointer;font-size:15px;">'
      + '重置订阅并显示新地址</button>'
      + (failedMsg ? '<div style="margin-top:8px;color:#dc2626;">' + esc(failedMsg) + '</div>' : '');
  }

  function resultHtml() {
    var notice = serverNotice
      || '请把新地址导入客户端完成重新导入。旧地址 7 天内仍可使用，刷新本页后一键导入将使用新地址。';
    var c = blockColors();
    return '<div style="font-weight:700;font-size:15px;margin-bottom:6px;">重置完成，请重新导入订阅</div>'
      + '<div style="padding:10px 12px;background:' + c.doneBg + ';border-radius:8px;">新订阅地址：'
      + '<div style="word-break:break-all;font-family:monospace;font-size:12px;margin:6px 0;">' + esc(newUrl) + '</div>'
      + '<button id="suzu-subreset-copy" type="button" style="padding:5px 12px;border:1px solid #16a34a;color:#16a34a;background:' + c.bg + ';border-radius:8px;cursor:pointer;">复制新地址</button>'
      + '<div style="margin-top:6px;">' + esc(notice) + '</div></div>';
  }

  function makeBlock(id, html) {
    var div = document.createElement('div');
    div.id = id;
    var c = blockColors();
    div.style.cssText = 'margin:12px 16px;padding:14px 16px;border:1px solid ' + c.border + ';border-radius:12px;background:' + c.bg + ';color:' + c.fg + ';font-size:14px;line-height:1.7;';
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
        // F-T-03-18: surface success/failure — a rejected clipboard
        // promise (permission denied, non-secure context) must not
        // vanish as an unhandled rejection leaving the user unsure
        // whether the NEW address was copied.
        var report = function (ok) {
          copy.textContent = ok ? '已复制' : '复制失败，请手动复制上方地址';
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(newUrl).then(
            function () { report(true); },
            function () { report(false); });
        } else {
          report(false);
        }
      });
    }
    if (list.style.display !== 'none') list.style.display = 'none';
  }

  function doReset() {
    if (busy || resetDone) return;
    var pwInput = document.getElementById('suzu-subreset-password');
    var password = pwInput ? pwInput.value : '';
    if (!password) {
      failedMsg = '请输入账号密码。';
      refreshGuide();
      return;
    }
    busy = true;
    failedMsg = '';
    // Grace mode: the new link is live immediately and the old link keeps
    // pulling the current config for 7 days, so nothing breaks while the
    // user re-imports. The server records the rotation, which is what
    // makes this guidance disappear for good after a refresh.
    // The backend additionally requires the account password and
    // answers with the {subscribe_url, client_update_notice} object.
    apiPost('/user/resetSecurity', { password: password, mode: 'grace' }).then(function (res) {
      busy = false;
      if (sessionToken() !== authHeader) { disarm(); return; }
      var parsed = res.body && res.body.status === 'success'
        ? parseResetResult(res.body.data) : { ok: false };
      if (res.status === 200 && parsed.ok) {
        newUrl = parsed.url;
        serverNotice = parsed.notice;
        resetDone = true;
        armed = false;
        var g = document.getElementById(GUIDE_ID);
        if (g) g.remove();
        apply();
      } else if (res.status === 422) {
        failedMsg = '密码不正确，请重新输入。';
        refreshGuide();
      } else {
        failedMsg = '重置失败，请稍后重试。';
        refreshGuide();
      }
    }).catch(function () {
      busy = false;
      failedMsg = '重置失败，请稍后重试。';
      refreshGuide();
    });
  }

  function refreshGuide() {
    var guide = document.getElementById(GUIDE_ID);
    if (guide) { guide.innerHTML = guideHtml(); bindGo(guide); }
  }

  function bindGo(guide) {
    var go = guide.querySelector('#suzu-subreset-go');
    if (go) go.addEventListener('click', doReset);
  }

  function disarm() {
    armed = false;
    resetDone = false;
    newUrl = '';
    serverNotice = null;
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
      serverNotice = null;
      failedMsg = '';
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

  /* ---- stock account-page reset: shared password modal ---- */

  var MODAL_ID = 'suzu-subreset-modal';
  var modalApi = null;
  var modalHandlers = null;
  // Layer-2 held requests queue here (F-T-03-13): only one password
  // modal may exist at a time, and a queued request's modal opens
  // when the previous one closes — never by discarding it.
  var heldQueue = [];
  var heldModalActive = false;

  // One modal, three callers (layer 1, layer 2, and — via its own
  // inline form — none other). handlers: onConfirm(password, api),
  // onCancel(). api: showError (retryable), showDone(url, notice),
  // showTerminalError (flow over, close-only), close().
  function openPasswordModal(handlers) {
    closePasswordModal();
    modalHandlers = handlers;
    var wrap = document.createElement('div');
    wrap.id = MODAL_ID;
    wrap.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(9,9,11,.55);display:flex;align-items:center;justify-content:center;padding:16px;';
    var mc = blockColors();
    wrap.innerHTML =
      '<div style="background:' + mc.bg + ';color:' + mc.fg + ';border-radius:12px;max-width:400px;width:100%;padding:22px 22px 18px;box-shadow:0 20px 50px rgba(0,0,0,.3);font-size:14px;line-height:1.7;">'
      + '<div style="font-weight:700;font-size:16px;margin-bottom:6px;">确定要重置订阅信息？</div>'
      + '<div>如果你的订阅地址或信息泄露可以进行此操作。重置后你的UUID及订阅将会变更，需要重新进行订阅。</div>'
      + '<div style="margin-top:8px;color:#dc2626;">打不开／刷新失败时请勿重置：重置不会改变服务器地址，只会让您现在用的链接立即失效。打不开请先联系客服。</div>'
      + '<div style="margin-top:8px;">为确认是本人操作，请输入账号密码：</div>'
      + '<input id="suzu-subreset-modal-password" type="password" autocomplete="current-password" placeholder="账号密码" '
      + 'style="display:block;width:100%;box-sizing:border-box;margin:10px 0 4px;padding:10px 12px;border:1px solid ' + mc.border + ';border-radius:8px;font-size:15px;background:' + mc.inputBg + ';color:' + mc.fg + ';">'
      + '<div id="suzu-subreset-modal-error" style="display:none;color:#dc2626;margin-top:6px;"></div>'
      + '<div id="suzu-subreset-modal-result" style="display:none;margin-top:10px;padding:10px 12px;background:' + mc.doneBg + ';border-radius:8px;"></div>'
      + '<div style="display:flex;gap:8px;margin-top:14px;">'
      + '<button id="suzu-subreset-modal-confirm" type="button" style="flex:1;padding:10px 16px;background:#dc2626;color:#fff;border:0;border-radius:8px;cursor:pointer;font-size:15px;">确认重置</button>'
      + '<button id="suzu-subreset-modal-cancel" type="button" style="padding:10px 16px;background:' + mc.bg + ';color:' + mc.fg + ';border:1px solid ' + mc.border + ';border-radius:8px;cursor:pointer;font-size:15px;">取消</button>'
      + '</div></div>';
    document.body.appendChild(wrap);

    var input = document.getElementById('suzu-subreset-modal-password');
    var confirmBtn = document.getElementById('suzu-subreset-modal-confirm');
    var cancelBtn = document.getElementById('suzu-subreset-modal-cancel');
    var errorEl = document.getElementById('suzu-subreset-modal-error');
    var resultEl = document.getElementById('suzu-subreset-modal-result');
    var settled = false;

    var api = {
      showError: function (text) {
        errorEl.textContent = text;
        errorEl.style.display = 'block';
        confirmBtn.disabled = false;
        input.disabled = false;
      },
      showDone: function (url, notice) {
        settled = true;
        // F-T-03-17: wipe the typed password from the DOM node, not
        // just hide it — a hidden input's value stays readable to any
        // same-origin script / extension until the modal is closed.
        input.value = '';
        input.style.display = 'none';
        errorEl.style.display = 'none';
        resultEl.style.display = 'block';
        resultEl.innerHTML = '新订阅地址：'
          + '<div style="word-break:break-all;font-family:monospace;font-size:12px;margin:6px 0;">' + esc(url) + '</div>'
          + (notice ? '<div>' + esc(notice) + '</div>' : '');
        confirmBtn.style.display = 'none';
        cancelBtn.textContent = '关闭';
      },
      showTerminalError: function (text) {
        settled = true;
        errorEl.textContent = text;
        errorEl.style.display = 'block';
        input.style.display = 'none';
        confirmBtn.style.display = 'none';
        cancelBtn.textContent = '关闭';
      },
      close: function () { closePasswordModal(); }
    };
    modalApi = api;

    confirmBtn.addEventListener('click', function () {
      var password = input.value;
      if (!password) { api.showError('请输入账号密码。'); return; }
      confirmBtn.disabled = true;
      input.disabled = true;
      errorEl.style.display = 'none';
      handlers.onConfirm(password, api);
    });
    if (input) {
      input.focus();
      input.addEventListener('keydown', function (e) { if (e.key === 'Enter') confirmBtn.click(); });
    }
    cancelBtn.addEventListener('click', function () {
      var wasSettled = settled;
      closePasswordModal();
      if (!wasSettled && handlers.onCancel) handlers.onCancel();
    });
    return api;
  }

  function closePasswordModal() {
    var d = document.getElementById(MODAL_ID);
    if (d) d.remove();
    modalApi = null;
    var handlers = modalHandlers;
    modalHandlers = null;
    if (handlers && handlers.onClose) handlers.onClose();
  }

  /* ---- stock account-page reset, layer 1: capture the button ---- */

  function stockResetButton(target) {
    var el = target;
    while (el && el !== document.body) {
      if (el.tagName === 'BUTTON') {
        var text = (el.textContent || '').trim();
        var cls = el.className || '';
        if (isResetButtonText(text)
          && String(cls).indexOf('n-button--error-type') !== -1) {
          var card = el.closest ? el.closest('.n-card') : null;
          if (!card) return null;
          var titleEl = card.querySelector('.n-card-header__main');
          if (titleEl && isResetCardTitle(titleEl.textContent)) return el;
          return null;
        }
        return null;
      }
      el = el.parentElement;
    }
    return null;
  }

  document.addEventListener('click', function (e) {
    var btn = null;
    try { btn = stockResetButton(e.target); } catch (err) { btn = null; }
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    openPasswordModal({
      onConfirm: function (password, api) {
        // Secure mode (the stock semantics): no mode field, old link
        // dies at once. authHeader tracks the session via sync(); read
        // the token fresh so a just-logged-in session works.
        var token = sessionToken();
        timedFetch('/api/v1/user/resetSecurity', {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
          body: JSON.stringify({ password: password })
        }).then(function (r) {
          return r.json().then(function (body) { return { status: r.status, body: body }; })
            .catch(function () { return { status: r.status, body: null }; });
        }).then(function (res) {
          var parsed = res.body && res.body.status === 'success'
            ? parseResetResult(res.body.data) : { ok: false };
          if (res.status === 200 && parsed.ok) {
            api.showDone(parsed.url, parsed.notice);
          } else if (res.status === 422) {
            api.showError('密码不正确，请重新输入。');
          } else {
            api.showError('重置失败，请稍后重试。');
          }
        }).catch(function () {
          api.showError('网络异常，请稍后重试。');
        });
      },
      onCancel: function () {}
    });
  }, true);

  /* ---- stock account-page reset, layer 2: hold a slipped GET XHR ---- */

  if (window.XMLHttpRequest && !window.__suzuSubresetXhr) {
    window.__suzuSubresetXhr = true;
    var xhrProto = window.XMLHttpRequest.prototype;
    var origOpen = xhrProto.open;
    var origSend = xhrProto.send;
    var origSetHeader = xhrProto.setRequestHeader;

    xhrProto.open = function (method, url) {
      try {
        this.__suzuReset = classifyResetCall(method, url)
          ? { url: String(url), headers: [], converted: false } : null;
      } catch (err) { this.__suzuReset = null; }
      return origOpen.apply(this, arguments);
    };
    xhrProto.setRequestHeader = function (name, value) {
      if (this.__suzuReset) this.__suzuReset.headers.push([name, value]);
      return origSetHeader.apply(this, arguments);
    };
    xhrProto.send = function (body) {
      var track = this.__suzuReset;
      if (!track || track.converted) return origSend.apply(this, arguments);
      // Hold the request unsent and queue it (F-T-03-13): previously a
      // second held XHR's modal discarded the first one's via
      // closePasswordModal(), leaving the first request neither sent
      // nor timed out — the SPA hung forever. Each queued request now
      // gets its own modal, in arrival order, when the previous modal
      // closes, and its response is rendered into ITS OWN modal api.
      heldQueue.push({ xhr: this, track: track, body: body });
      pumpHeldQueue();
      return undefined;
    };

    function pumpHeldQueue() {
      if (heldModalActive) return;
      var item = heldQueue.shift();
      if (!item) return;
      heldModalActive = true;
      var xhr = item.xhr;
      var track = item.track;
      // The SPA's axios instance arms a 12 s timeout; the password
      // prompt must not race it.
      try { xhr.timeout = 0; } catch (err) { /* read-only in some engines */ }
      var itemApi = null;
      xhr.addEventListener('load', function () {
        try { onHeldResetResponse(xhr, itemApi); } catch (err) { /* never surface */ }
      });
      itemApi = openPasswordModal({
        onConfirm: function (password) {
          track.converted = true;
          origOpen.call(xhr, 'POST', track.url);
          for (var i = 0; i < track.headers.length; i++) {
            origSetHeader.call(xhr, track.headers[i][0], track.headers[i][1]);
          }
          origSetHeader.call(xhr, 'Content-Type', 'application/x-www-form-urlencoded');
          origSend.call(xhr, 'password=' + encodeURIComponent(password));
        },
        onCancel: function () {
          // Settle the SPA's pending call with its original request;
          // the backend's 422 (password now required) is the honest
          // outcome of backing out of the password step.
          track.converted = true;
          origSend.call(xhr, item.body);
        },
        onClose: function () {
          heldModalActive = false;
          pumpHeldQueue();
        }
      });
    }

    function onHeldResetResponse(xhr, api) {
      if (!api) return;
      var body = null;
      try { body = JSON.parse(xhr.responseText); } catch (err) { body = null; }
      var parsed = body && body.status === 'success'
        ? parseResetResult(body.data) : { ok: false };
      if (xhr.status === 200 && parsed.ok) {
        api.showDone(parsed.url, parsed.notice);
      } else if (xhr.status === 422) {
        // This XHR is spent; a retry needs a fresh click on the page.
        api.showTerminalError('密码不正确，重置未执行。请重新点击页面上的「重置」按钮再试。');
      } else {
        api.showTerminalError('重置失败，请稍后重试。');
      }
    }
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
