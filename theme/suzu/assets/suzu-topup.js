/* 追加流量 (traffic topup, 2026-12-08; R2 2026-12-09;
 * TOPUP-PAID 2026-12-12).
 *
 * Dashboard module for the PAID traffic topup: ¥10 per 100 GiB
 * portion, bought through the ordinary order + payment chain. All
 * state comes from the server status block
 * (GET /api/v1/user/trafficTopup); this script never computes
 * eligibility itself. It renders only for users the server calls
 * purchasable (or cap_reached, or cycle_ending), next to the
 * dashboard's traffic-usage block, and stays completely out of
 * the page for everyone else.
 *
 * TOPUP-CYCLE-GUARD-20261212: in the cycle's last 24 hours the
 * server closes purchases (state 'cycle_ending'). The card then
 * stays visible — unlike 'ineligible', which hides it — states
 * why, names the cycle end time after which the next cycle opens
 * purchasing again, and offers no clickable buy button (a greyed
 * one plus the explanation).
 *
 * The purchase button only CREATES the order
 * (POST /api/v1/user/trafficTopup/purchase) and navigates to the
 * SPA order page, where the ordinary checkout takes payment. The
 * grant lands server-side when the paid order opens — never in
 * this script. (The free claim this module originally drove was
 * retired on 2026-12-12; the claim endpoint now answers
 * 'disabled' and this module never calls it.)
 *
 * Purchase idempotency is enforced server-side (one grant record
 * per order, UNIQUE order_id); the frontend guard is only
 * politeness.
 *
 * R2 (GPT MUSTFIX M-07/M-08):
 *  - M-07: rendering is driven by a pure render signature, never by
 *    comparing serialized innerHTML with a template string (the
 *    browser normalizes `disabled` to `disabled=""`, so the R1
 *    comparison was never equal in claimed/busy states and the
 *    MutationObserver re-rendered forever, fed by its own writes).
 *    The DOM is touched only when the signature actually changes,
 *    so the module's own mutations are no-ops for the observer.
 *  - M-08-A: every request captures a ticket (the token at send
 *    time); a late response whose ticket no longer matches the
 *    live session is dropped without touching state — including
 *    claim responses, which in R1 compared against the mutable
 *    global and could paint user A's status into user B's session.
 *  - M-08-B: status is re-fetched on dashboard re-entry, when the
 *    known cycle end passes, and after failures (bounded retry),
 *    instead of being cached for the whole token lifetime. A lost
 *    claim response resyncs from the server (the claim itself is
 *    idempotent) instead of leaving a stuck "processing" button.
 *
 * R3 (GPT R2 verdict M-08-R1/R2/R3, one unified mechanism):
 *  - A monotonic session generation + a unified request sequence
 *    (sessionTracker) isolate every response: a response may touch
 *    state — including releasing the claim guard — only while its
 *    captured generation is still current and its sequence is newer
 *    than every response applied so far. A -> B -> A with the same
 *    token is a NEW generation, so the first A's late response is
 *    dropped whole. An old GET landing after a newer POST result is
 *    dropped by sequence.
 *  - GET is de-duplicated while in flight for the current
 *    generation; a successful GET that still returns an expired
 *    cycle anchor arms the retry backoff instead of storming.
 *  - GET/POST carry a 15s timeout (AbortController): a hung request
 *    rejects, releases its waiting state (guard / in-flight flag)
 *    and the module recovers via the bounded-retry resync.
 *
 * R5 (GPT R4 verdict M-08-R3-C): the dashboard's NATIVE traffic
 * display (the theme's Pinia user store) has no refresh of its own
 * while the user stays on the page — replica CDP evidence showed it
 * still displaying the pre-change total 50s after a backend reset /
 * plan cover. Minimal linkage: whenever this module applies a
 * status whose transfer_enable differs from the previously applied
 * one, it asks the native user store to re-fetch /user/info via its
 * own getUserInfo() action. Nothing else about the native component
 * is touched, and every failure mode is silent (the module's own
 * state never depends on the linkage).
 *
 * R6 (GPT R5 verdict M-08-R3-C-R5, the sole remaining residual):
 * R5 marked a TE as consumed the moment it was OBSERVED, and the
 * linkage chain swallowed failures with an empty catch — so if
 * getUserInfo() (or the chained getUserSubscribe()) failed once,
 * later polls saw `changed === false` and never retried, leaving
 * the native display on the old quota forever. R6 separates the
 * OBSERVED TE from the LINKAGE-COMPLETED TE (nativeLinkage below):
 * a TE counts as synced only after getUserInfo() AND the necessary
 * getUserSubscribe() have both succeeded; any failure keeps the TE
 * pending, and the next ordinary 30s poll re-attempts the linkage
 * even when the TE has not changed again. Retries stay
 * single-flight and inside the session-generation boundary: a
 * stale generation's callback never starts the follow-up request.
 */
(function () {
  'use strict';

  /* ---- pure helpers (unit-tested under node) ---- */

  function fmtGB(bytes) {
    var n = Number(bytes);
    if (!isFinite(n) || n < 0) n = 0;
    var rounded = Math.round((n / 1073741824) * 10) / 10;
    return String(rounded);
  }

  function topupViewModel(status) {
    // TOPUP-PAID-20261212: paid shape. 'ineligible' hides the
    // block; 'cap_reached' shows a disabled state; 'purchasable'
    // shows the buy UI. A live grant no longer changes the mode —
    // repeat purchase is the normal flow — it only feeds the
    // "已购 N 份" note. TOPUP-CYCLE-GUARD-20261212 adds
    // 'cycle_ending': a disabled state that explains the
    // cycle-end purchase closure and when buying reopens.
    if (!status || status.state === 'ineligible') {
      return { show: false };
    }
    var amountGb = status.amount_gb != null ? status.amount_gb : 100;
    var priceYuan = status.price_cents != null ? Math.round(status.price_cents / 100) : 10;
    var cycleText = status.cycle_end_text || '本周期结束';
    // Pre-payment disclosure (owner ruling, appended to
    // TOPUP-CYCLE-GUARD-20261212): renewing or switching plans
    // settles this cycle's purchased topup under the cycle
    // rules and the unused remainder is never refunded in
    // cash. It must be visible BEFORE payment, so it rides on
    // the purchasable note; the cap_reached note carries the
    // same sentence because it is the other note that speaks
    // to holders of purchased portions. cycle_ending is not a
    // payment surface (buying is closed) and stays unchanged.
    var settleNote = '续费或更换套餐时，本周期购买的追加流量将按周期规则一并结算关闭，未用完的部分不折现。';
    var vm = {
      show: true,
      amountGb: amountGb,
      priceYuan: priceYuan,
      cycleEndText: status.cycle_end_text || null,
      baseText: fmtGB(status.base_transfer_enable),
      totalText: fmtGB(status.transfer_enable),
      usedText: fmtGB(status.used_bytes),
      portionsUsed: status.portions_used != null ? status.portions_used : 0,
      portionsRemaining: status.portions_remaining != null ? status.portions_remaining : 0,
      portionsMax: status.portions_max != null ? status.portions_max : 0
    };
    if (status.state === 'cap_reached'
      || (status.eligible === false && status.reason === 'cap_exceeded')) {
      vm.mode = 'cap_reached';
      vm.headline = '本周期追加流量已达上限（' + vm.portionsUsed + '/' + vm.portionsMax + ' 份）';
      vm.note = '有效期至 ' + cycleText + '，流量重置后可继续购买。' + settleNote;
      vm.buttonText = '已达上限';
      vm.buttonDisabled = true;
      return vm;
    }
    if (status.state === 'cycle_ending'
      || (status.eligible === false && status.reason === 'cycle_ending')) {
      // TOPUP-CYCLE-GUARD-20261212: purchases are closed for the
      // rest of this cycle. Show the reason and the time buying
      // reopens (the cycle end, when the next cycle starts);
      // the button is greyed out, never clickable.
      vm.mode = 'cycle_ending';
      vm.headline = '本周期即将结束，暂停购买追加流量';
      vm.note = status.cycle_end_text
        ? '本周期将于 ' + cycleText + ' 结束，下周期开始后可购买'
        : '下周期开始后可购买';
      vm.buttonText = '暂不可购买';
      vm.buttonDisabled = true;
      return vm;
    }
    if (status.eligible === false || status.state !== 'purchasable') {
      return { show: false };
    }
    vm.mode = 'purchasable';
    vm.headline = '追加流量包 ' + amountGb + 'GB / 份 · ¥' + priceYuan;
    vm.note = '付款后立即到账，有效期至 ' + cycleText + '，流量重置时失效'
      + (vm.portionsUsed > 0 ? '；本周期已购 ' + vm.portionsUsed + ' 份' : '')
      + '，还可购买 ' + vm.portionsRemaining + ' 份。'
      + settleNote;
    vm.buttonText = '购买追加流量';
    vm.buttonDisabled = false;
    return vm;
  }

  // The single source of truth for "would the rendered block
  // change?" — a pure function of everything blockHtml() reads.
  // Comparing signatures (plain data) replaces the R1 innerHTML
  // string comparison, which browser attribute serialization made
  // permanently unequal for disabled buttons (M-07).
  function renderSignature(vm, busy, failed) {
    if (!vm || !vm.show) return 'hidden';
    return JSON.stringify([
      vm.mode, vm.headline, vm.note || '', vm.baseText, vm.totalText,
      vm.buttonText, vm.buttonDisabled ? 1 : 0, busy ? 1 : 0, failed ? 1 : 0
    ]);
  }

  // Click re-entry guard: begin() returns false while a claim is in
  // flight, so double-clicks never fire a second request.
  function claimGuard() {
    var busy = false;
    return {
      begin: function () {
        if (busy) return false;
        busy = true;
        return true;
      },
      end: function () { busy = false; },
      isBusy: function () { return busy; }
    };
  }

  // R3 M-08: session generation + unified request sequence. Pure
  // and unit-tested: the page logic below is a thin shell over it.
  function sessionTracker() {
    var gen = 0;
    var seq = 0;
    var applied = 0;
    return {
      generation: function () { return gen; },
      bump: function () { gen += 1; return gen; },
      nextSeq: function () { seq += 1; return seq; },
      isCurrent: function (g) { return g === gen; },
      shouldApply: function (g, s) { return g === gen && s > applied; },
      markApplied: function (s) { if (s > applied) applied = s; },
      appliedSeq: function () { return applied; }
    };
  }

  // R6 M-08-R3-C-R5: linkage completion tracker. Pure and
  // unit-tested. `syncedTe` is the last TE whose native linkage
  // COMPLETED (both store actions succeeded); `pendingTe` is a TE
  // still owed a completed linkage. Observing a TE never completes
  // anything by itself — that was the R5 defect. A failed settle
  // invalidates `syncedTe` — that was the R6 defect (R7 fix).
  function nativeLinkage() {
    var syncedTe = null;
    var pendingTe = null;
    var flightTe = null;
    var flightGen = -1;
    return {
      // Record an applied TE. Returns true when a linkage attempt
      // is due (TE not yet synced and no attempt in flight).
      observe: function (te) {
        if (syncedTe !== null && te === syncedTe && flightTe === null) {
          pendingTe = null;
          return false;
        }
        pendingTe = te;
        return flightTe === null;
      },
      begin: function (te, gen) {
        if (flightTe !== null) return false; // single-flight
        flightTe = te;
        flightGen = gen;
        return true;
      },
      // Settle the in-flight attempt. ok=true only when every step
      // succeeded. Returns true only when an immediate retry is due
      // for a DIFFERENT TE observed while this attempt flew. A
      // failed attempt for the still-pending TE returns false: its
      // retry waits for the next poll, never an immediate loop.
      settle: function (te, gen, ok) {
        if (flightTe === null || flightTe !== te || flightGen !== gen) return false;
        flightTe = null;
        flightGen = -1;
        if (ok) {
          syncedTe = te;
          if (pendingTe === te) pendingTe = null;
        } else {
          // R7 M-08-R3-C-R6: a failed attempt may have landed its
          // first step (getUserInfo replaces userInfo, dropping
          // plan/subscribe), so the previously synced TE no longer
          // describes the native store. Invalidate it: after a
          // failure nothing counts as synced, and re-observing
          // that TE owes a linkage instead of clearing the
          // pending one (the ABA wrongful clear).
          syncedTe = null;
        }
        return pendingTe !== null && pendingTe !== syncedTe && pendingTe !== te;
      },
      pending: function () { return pendingTe; },
      synced: function () { return syncedTe; },
      inFlight: function () { return flightTe !== null; },
      reset: function () {
        syncedTe = null;
        pendingTe = null;
        flightTe = null;
        flightGen = -1;
      }
    };
  }

  // R4 M-08-R3-C: bounded foreground poll interval (see pollTick).
  var POLL_INTERVAL_MS = 30000;

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
      fmtGB: fmtGB,
      topupViewModel: topupViewModel,
      renderSignature: renderSignature,
      claimGuard: claimGuard,
      sessionTracker: sessionTracker,
      nativeLinkage: nativeLinkage,
      pollIntervalMs: POLL_INTERVAL_MS
    };
  }
  if (typeof window === 'undefined' || !window.fetch) return;
  if (window.__suzuTopup) return;
  window.__suzuTopup = true;

  var origFetch = window.fetch.bind(window);
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var BLOCK_ID = 'suzu-topup';
  var RETRY_BACKOFF_MS = 5000;
  var REQUEST_TIMEOUT_MS = 15000;
  var authHeader = null;
  var statusData = null;
  var failed = false;
  var lastSig = null;
  var wasDashboard = false;
  var nextRetryAt = 0;
  var guard = claimGuard();
  // R3 M-08 unified isolation state.
  var tracker = sessionTracker();
  var loadedGen = -1;
  var loadedTicket = null;
  var getFlight = null; // {gen, seq, epoch} of the in-flight GET, if any
  var claimSeq = 0;     // seq of the purchase that currently owns the guard
  var portionsSel = 1;  // TOPUP-PAID: portions chosen in the stepper
  // R4 M-08-R3-B: resync state. resyncEpoch increments on every claim
  // failure / lost response / non-success response; a GET issued
  // under an older epoch may carry pre-claim state and must never
  // satisfy the resync. resyncQueued means "once the in-flight GET
  // ends, issue one genuinely new GET".
  var resyncEpoch = 0;
  var resyncQueued = false;
  // R5 M-08-R3-C: last transfer_enable this module has applied,
  // used only to detect quota changes for the native-store linkage.
  var lastKnownTe = null;
  // R6 M-08-R3-C-R5: observed TE (lastKnownTe) vs linkage-completed
  // TE are separate states; see nativeLinkage.
  var linkage = nativeLinkage();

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

  function api(path, method, body) {
    // R3 M-08-R3: every request is time-bounded. Aborting rejects
    // the fetch promise, which routes into the callers' failure
    // paths — those release the waiting state (claim guard / GET
    // in-flight flag) and schedule the bounded resync.
    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var opts = {
      method: method || 'GET',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    };
    if (body != null) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    if (ctrl) opts.signal = ctrl.signal;
    var promise = origFetch('/api/v1' + path, opts)
      .then(function (r) { return r.json(); });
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

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function currentRoute() {
    return (location.hash.slice(1) || location.pathname).split('?')[0];
  }

  // The dashboard's traffic-usage block: the smallest rendered block
  // carrying the used/total traffic line. The theme renders that line
  // in the viewer's locale — 流量 in Chinese, "Used / Total" in
  // English (verified on the real dashboard DOM in the replica
  // trial; a Chinese-only anchor silently never renders for English
  // UI users). Climb a few levels so the module is inserted as a
  // sibling of the enclosing block, not inside a text fragment. If
  // nothing matches, the module does not render — a missing anchor
  // must never mean a misplaced module.
  function looksLikeTrafficBlock(t) {
    if (!/\d+(\.\d+)?\s*GB/i.test(t)) return false;
    return t.indexOf('流量') >= 0 || t.indexOf('已用') >= 0
      || /used\s*\/\s*total/i.test(t);
  }

  function findTrafficAnchor() {
    var nodes = document.querySelectorAll('div, section, li, ul');
    var best = null;
    var bestLen = Infinity;
    for (var i = 0; i < nodes.length; i++) {
      // Never anchor onto the module's own block: its text also
      // matches the traffic pattern (流量 + a GB figure), and
      // inserting the block relative to itself throws a
      // HierarchyRequestError — which, before this guard existed,
      // wedged the claim guard and deadened the button (caught by
      // the replica CDP trial, invisible to unit tests).
      if (nodes[i].id === BLOCK_ID) continue;
      if (nodes[i].closest && nodes[i].closest('#' + BLOCK_ID)) continue;
      var t = nodes[i].textContent || '';
      if (t.length < bestLen && looksLikeTrafficBlock(t)) {
        best = nodes[i];
        bestLen = t.length;
      }
    }
    if (!best) return null;
    var el = best;
    for (var up = 0; up < 5 && el.parentElement; up++) {
      var cls = typeof el.className === 'string' ? el.className : '';
      if (/(^|\s)(n-card|card)(\s|__|$)/i.test(cls) || el.tagName === 'SECTION') break;
      el = el.parentElement;
    }
    return el;
  }

  function removeBlock() {
    var b = document.getElementById(BLOCK_ID);
    if (b) b.remove();
    lastSig = null;
  }

  function blockHtml(vm) {
    var html = '<div class="suzu-topup__title">追加流量</div>';
    if (vm.mode === 'cap_reached' || vm.mode === 'cycle_ending') {
      html += '<div class="suzu-topup__done">' + esc(vm.headline) + '</div>';
      if (vm.note) html += '<div class="suzu-topup__meta">' + esc(vm.note) + '</div>';
    } else {
      html += '<div>' + esc(vm.headline) + '</div>';
      if (vm.note) html += '<div class="suzu-topup__meta">' + esc(vm.note) + '</div>';
    }
    html += '<div class="suzu-topup__meta">基础 ' + esc(vm.baseText) + ' GB ／ 当前总量 '
      + esc(vm.totalText) + ' GB</div>';
    if (vm.mode === 'purchasable') {
      // TOPUP-PAID: portions stepper. The selection is module
      // state (portionsSel), clamped here and again in doPurchase;
      // renderInner folds it into the render signature so changing
      // it re-renders exactly once.
      var max = vm.portionsRemaining > 0 ? vm.portionsRemaining : 1;
      if (portionsSel > max) portionsSel = max;
      if (portionsSel < 1) portionsSel = 1;
      var busy = guard.isBusy();
      html += '<div class="suzu-topup__qty">'
        + '<button id="suzu-topup-minus" type="button" class="suzu-topup__qtybtn"'
        + (busy || portionsSel <= 1 ? ' disabled' : '') + '>−</button>'
        + '<span class="suzu-topup__qtynum">' + portionsSel + ' 份</span>'
        + '<button id="suzu-topup-plus" type="button" class="suzu-topup__qtybtn"'
        + (busy || portionsSel >= max ? ' disabled' : '') + '>＋</button>'
        + '</div>';
      html += '<button id="suzu-topup-go" type="button" class="suzu-topup__button"'
        + (busy ? ' disabled' : '') + '>'
        + esc(busy ? '处理中…' : '购买 ' + (portionsSel * vm.amountGb) + 'GB · ¥' + (portionsSel * vm.priceYuan))
        + '</button>';
    } else {
      html += '<button id="suzu-topup-go" type="button" class="suzu-topup__button"'
        + (vm.buttonDisabled || guard.isBusy() ? ' disabled' : '') + '>'
        + esc(guard.isBusy() ? '处理中…' : vm.buttonText) + '</button>';
    }
    if (failed) html += '<div class="suzu-topup__error">购买失败，请稍后重试。</div>';
    return html;
  }

  function render() {
    // A DOM surprise must never wedge the module (an uncaught throw
    // inside doPurchase's first render once left the claim guard busy
    // forever): on any error, drop the block and stay silent.
    try {
      renderInner();
    } catch (e) {
      removeBlock();
    }
  }

  function renderInner() {
    if (currentRoute() !== '/dashboard' || !statusData) { removeBlock(); return; }
    var vm = topupViewModel(statusData);
    if (!vm.show) { removeBlock(); return; }
    var anchor = findTrafficAnchor();
    // M-07: an anchor that has gone away takes the module with it;
    // a stale block must not linger next to an unrelated view.
    if (!anchor || !anchor.parentNode) { removeBlock(); return; }
    var block = document.getElementById(BLOCK_ID);
    if (!block) {
      block = document.createElement('div');
      block.id = BLOCK_ID;
      block.className = 'suzu-topup';
      anchor.parentNode.insertBefore(block, anchor.nextSibling);
      lastSig = null;
    } else if (block.previousSibling !== anchor) {
      anchor.parentNode.insertBefore(block, anchor.nextSibling);
    }
    // M-07: write the DOM only when the pure signature changes.
    // Our own write re-triggers the MutationObserver, whose sync()
    // lands back here, recomputes the same signature and does
    // nothing — no self-sustaining render loop, and the click
    // binding below is attached exactly once per content change.
    var sig = renderSignature(vm, guard.isBusy(), failed)
      + '|q' + (vm.mode === 'purchasable' ? portionsSel : 0);
    if (sig !== lastSig) {
      block.innerHTML = blockHtml(vm);
      lastSig = sig;
      var go = block.querySelector('#suzu-topup-go');
      if (go && vm.mode === 'purchasable') go.addEventListener('click', doPurchase);
      var minus = block.querySelector('#suzu-topup-minus');
      if (minus) minus.addEventListener('click', function () {
        if (portionsSel > 1) { portionsSel -= 1; render(); }
      });
      var plus = block.querySelector('#suzu-topup-plus');
      if (plus) plus.addEventListener('click', function () {
        var max = vm.portionsRemaining > 0 ? vm.portionsRemaining : 1;
        if (portionsSel < max) { portionsSel += 1; render(); }
      });
    }
  }

  function doPurchase() {
    if (!guard.begin()) return;
    failed = false;
    render();
    // R3 M-08-R1/R2: capture the OWNING session (generation + token)
    // and this request's sequence at send time. Both callbacks
    // check ownership BEFORE touching anything — in particular
    // before guard.end(): a late response from a dead generation
    // (including a first A in an A -> B -> A sequence) is dropped
    // whole and can never release the live session's guard.
    var gen = tracker.generation();
    var ticket = authHeader;
    var seq = tracker.nextSeq();
    claimSeq = seq;
    var max = statusData && statusData.portions_remaining > 0
      ? statusData.portions_remaining : 1;
    var portions = Math.min(Math.max(portionsSel, 1), max);
    api('/user/trafficTopup/purchase', 'POST', { portions: portions }).then(function (res) {
      if (!tracker.isCurrent(gen) || seq !== claimSeq
        || sessionToken() !== ticket || ticket !== authHeader) return;
      guard.end();
      if (res && res.status === 'success' && res.data && res.data.trade_no) {
        // The order exists; payment runs on the SPA order page
        // through the ordinary checkout. The grant lands only when
        // that order is PAID and opens — never here.
        failed = false;
        location.hash = '/order/' + res.data.trade_no;
      } else {
        // A non-success response (ineligible, cap reached, an
        // unpaid order already open) enters the same recovery flow
        // as a lost one: show the failure, resync the server truth.
        failed = true;
        render();
        requestResync();
      }
    }).catch(function () {
      if (!tracker.isCurrent(gen) || seq !== claimSeq
        || sessionToken() !== ticket || ticket !== authHeader) return;
      guard.end();
      // A lost response does not prove no order was created — and
      // an unpaid order grants nothing, so the safe recovery is
      // the authoritative status resync, never a blind retry.
      failed = true;
      render();
      requestResync();
    });
  }

  // R4 M-08-R3-B: guarantee at least one genuinely new GET after a
  // purchase failure. If a GET is already in flight it predates the
  // failure (its epoch is older), so queue the resync behind it; its
  // completion drains the queue instead of satisfying it.
  function requestResync() {
    resyncEpoch += 1;
    loadedGen = -1;
    if (getFlight) {
      resyncQueued = true;
      return;
    }
    load();
  }

  function drainResync(gen) {
    if (!resyncQueued || !tracker.isCurrent(gen)) return;
    resyncQueued = false;
    load();
  }

  function load() {
    // R3 M-08-R3: at most one GET in flight per generation.
    var gen = tracker.generation();
    // R4 M-08-R3-A: write barrier — while a purchase POST is in flight,
    // ordinary GET refreshes are paused. A GET issued now could read
    // pre-commit state yet carry a newer sequence than the POST
    // result and overwrite it. The authoritative GET happens after
    // the purchase settles (success navigates to the order page;
    // failure runs requestResync()).
    if (guard.isBusy()) return;
    if (getFlight && getFlight.gen === gen) return;
    var ticket = authHeader;
    var seq = tracker.nextSeq();
    var flight = { gen: gen, seq: seq, epoch: resyncEpoch };
    getFlight = flight;
    api('/user/trafficTopup').then(function (res) {
      if (getFlight === flight) getFlight = null;
      if (!tracker.isCurrent(gen) || sessionToken() !== ticket || ticket !== authHeader) return;
      if (res && res.status === 'success') {
        // R4 M-08-R3-B: this GET was issued before a purchase failure —
        // its payload may be pre-claim state. Discard it and let the
        // queued resync issue a genuinely new query.
        if (flight.epoch !== resyncEpoch) { drainResync(gen); return; }
        // R3: an old GET landing after a newer response (e.g. a
        // POST purchase result) must not overwrite it.
        if (!tracker.shouldApply(gen, seq)) { drainResync(gen); return; }
        tracker.markApplied(seq);
        statusData = res.data;
        loadedGen = gen;
        loadedTicket = ticket;
        noteStatusApplied(res.data);
        // R4 M-08-R3-B: an authoritative status landed — any purchase
        // failure prompt is stale now.
        failed = false;
        // R3 M-08-R3: success is not a free pass to storm — if the
        // server still returns an expired cycle anchor (the reset
        // has not rolled yet), arm the backoff before any re-fetch.
        nextRetryAt = cyclePassed() ? Date.now() + RETRY_BACKOFF_MS : 0;
        render();
        drainResync(gen);
      } else {
        nextRetryAt = Date.now() + RETRY_BACKOFF_MS;
        drainResync(gen);
      }
    }).catch(function () {
      if (getFlight === flight) getFlight = null;
      if (!tracker.isCurrent(gen)) return;
      nextRetryAt = Date.now() + RETRY_BACKOFF_MS;
      drainResync(gen);
    });
  }

  // R5 M-08-R3-C: native-store linkage. The theme's dashboard
  // traffic display reads the Pinia 'user' store, which fetches
  // /user/info once at mount and never again while the user stays
  // on the page. When this module applies a status carrying a TE
  // whose linkage has not COMPLETED yet (a claim, a backend reset,
  // an admin plan cover picked up by the 30s poll — or a retry of
  // any of those after a failed attempt), ask that store to
  // re-fetch through its own actions so all three surfaces (this
  // module, the native display, /user/info) converge within the
  // 30s poll interval plus the actual linkage request time. Purely
  // best-effort: the module's own state never depends on it.
  function findNativeUserStore() {
    try {
      var appEl = document.querySelector('#app');
      var app = appEl && appEl.__vue_app__;
      if (!app) return null;
      var pinia = app.config && app.config.globalProperties
        ? app.config.globalProperties.$pinia : null;
      if ((!pinia || !pinia._s) && app._context && app._context.provides) {
        Object.values(app._context.provides).forEach(function (v) {
          if (v && v._s) pinia = v;
        });
      }
      if (!pinia || !pinia._s) return null;
      var found = null;
      pinia._s.forEach(function (store) {
        if (!found && store && typeof store.getUserInfo === 'function'
          && store.userInfo) {
          found = store;
        }
      });
      return found;
    } catch (e) {
      return null;
    }
  }

  // One linkage attempt for `te` under session generation `gen`.
  // Resolves true ONLY when the linkage is complete: the store
  // already shows `te`, or getUserInfo() succeeded AND the chained
  // getUserSubscribe() (when the store has one) also succeeded.
  // Refresh exactly like the theme itself does at mount:
  // getUserInfo() REPLACES userInfo with the /user/info payload
  // (which has no plan/subscribe keys), so it must be followed by
  // getUserSubscribe(), which merges plan/subscribe back in.
  // Skipping — or failing — the second call drops the native
  // subscription card (and this module's anchor) from the
  // dashboard, so a second-step failure is NOT completion (R6).
  // The generation is re-checked before the follow-up request is
  // started: a stale session's callback must not fire it.
  function runNativeSync(te, gen) {
    var store = findNativeUserStore();
    if (!store) return Promise.resolve(false);
    if (Number(store.userInfo.transfer_enable) === Number(te)) {
      // Already displaying this TE. Complete only if the subscribe
      // half is also in place: a previous attempt may have landed
      // getUserInfo() and then failed getUserSubscribe(), leaving
      // userInfo without plan/subscribe (getUserSubscribe is what
      // merges them in). In that state the retry owes exactly that
      // second step — declaring completion here would strand the
      // native subscription card exactly as R5 did.
      if (typeof store.getUserSubscribe !== 'function'
        || store.userInfo.subscribe != null) {
        return Promise.resolve(true);
      }
      var subOnly;
      try {
        subOnly = store.getUserSubscribe();
      } catch (e) {
        return Promise.resolve(false);
      }
      return Promise.resolve(subOnly).then(function () {
        return tracker.isCurrent(gen);
      }, function () {
        return false;
      });
    }
    var first;
    try {
      first = store.getUserInfo();
    } catch (e) {
      return Promise.resolve(false);
    }
    return Promise.resolve(first).then(function () {
      if (!tracker.isCurrent(gen)) return false;
      if (typeof store.getUserSubscribe !== 'function') return true;
      return Promise.resolve(store.getUserSubscribe())
        .then(function () { return tracker.isCurrent(gen); });
    }).then(function (ok) {
      return !!ok && tracker.isCurrent(gen);
    }, function () {
      return false;
    });
  }

  // Single-flight driver: at most one linkage attempt at a time.
  // On failure the TE stays pending in the tracker, so the next
  // applied status (the next ordinary 30s poll, even with an
  // unchanged TE) re-attempts it. If a newer TE was observed while
  // an attempt was in flight, settle() flags it and the retry for
  // that TE starts immediately.
  function attemptNativeSync() {
    var te = linkage.pending();
    if (te === null) return;
    var gen = tracker.generation();
    if (!linkage.begin(te, gen)) return;
    runNativeSync(te, gen).then(function (ok) {
      var retry = linkage.settle(te, gen, ok);
      if (retry && tracker.isCurrent(gen)) attemptNativeSync();
    }, function () {
      var retry = linkage.settle(te, gen, false);
      if (retry && tracker.isCurrent(gen)) attemptNativeSync();
    });
  }

  function noteStatusApplied(data) {
    if (!data || data.transfer_enable == null) return;
    var te = Number(data.transfer_enable);
    if (!isFinite(te)) return;
    lastKnownTe = te;
    // R6: observing is not completing. The tracker keeps this TE
    // pending until the linkage actually completes, so a failed
    // attempt is retried by later polls even when te never changes
    // again (the R5 M-08-R3-C-R5 counterexample).
    linkage.observe(te);
    attemptNativeSync();
  }

  function reset() {
    // R3 M-08-R2: every session change starts a new generation —
    // A -> B -> A (same token) is a new generation too, so nothing
    // issued under an earlier one can land afterwards. The guard is
    // force-released HERE (by the session change itself), never by
    // a late response.
    tracker.bump();
    statusData = null;
    lastKnownTe = null;
    linkage.reset();
    portionsSel = 1;
    failed = false;
    loadedGen = -1;
    loadedTicket = null;
    nextRetryAt = 0;
    getFlight = null;
    resyncQueued = false;
    guard.end();
    removeBlock();
    authHeader = sessionToken();
    if (authHeader && currentRoute() === '/dashboard') load();
  }

  function cyclePassed() {
    return !!(statusData && statusData.cycle_end_at
      && statusData.cycle_end_at * 1000 <= Date.now());
  }

  function sync() {
    var token = sessionToken();
    if (token !== authHeader) { reset(); return; }
    var onDashboard = currentRoute() === '/dashboard';
    // M-08-B: re-entering the dashboard always refreshes — a new
    // cycle, an admin reset or a plan purchase may have landed
    // while the user was elsewhere in the app.
    if (onDashboard && !wasDashboard) {
      loadedGen = -1;
      loadedTicket = null;
      nextRetryAt = 0;
    }
    wasDashboard = onDashboard;
    if (authHeader && onDashboard) {
      // R3 M-08-R3: refresh when this generation has no status yet,
      // or when the known cycle has ended by the clock — always
      // bounded by the in-flight de-dup inside load() and by
      // nextRetryAt, which a still-expired success response re-arms.
      var needsLoad = loadedGen !== tracker.generation()
        || loadedTicket !== authHeader || cyclePassed() || resyncQueued;
      if (needsLoad && Date.now() >= nextRetryAt) {
        load();
        return;
      }
    }
    render();
  }

  // R4 M-08-R3-C: while the user stays on the dashboard, poll the
  // status at a low, bounded rate (POLL_INTERVAL_MS = 30s, so the
  // module reflects a legal reset or admin plan cover within the
  // 30s poll interval plus the actual linkage request time) so
  // server-side changes that do not move
  // the known cycle anchor still surface. Reuses load()'s in-flight
  // de-dup, the purchase write barrier, backoff and the 15s timeout;
  // hidden tabs do not poll.
  function pollTick() {
    if (typeof document !== 'undefined' && document.hidden) return;
    if (!authHeader || currentRoute() !== '/dashboard') return;
    if (Date.now() < nextRetryAt) return;
    load();
  }

  function start() {
    authHeader = sessionToken();
    setInterval(pollTick, POLL_INTERVAL_MS);
    new MutationObserver(sync).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    if (authHeader && currentRoute() === '/dashboard') load();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
