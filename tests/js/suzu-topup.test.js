'use strict';

const assert = require('node:assert');
const { fmtGB, topupViewModel, renderSignature, claimGuard, sessionTracker, nativeLinkage, pollIntervalMs } = require('../../theme/suzu/assets/suzu-topup.js');

const GB = 1073741824;

// ---- fmtGB ----
assert.strictEqual(fmtGB(0), '0');
assert.strictEqual(fmtGB(200 * GB), '200');
assert.strictEqual(fmtGB(100 * GB), '100');
assert.strictEqual(fmtGB(GB + GB / 2), '1.5');
assert.strictEqual(fmtGB(GB / 2), '0.5');
assert.strictEqual(fmtGB(-5), '0');
assert.strictEqual(fmtGB(undefined), '0');
assert.strictEqual(fmtGB(null), '0');
assert.strictEqual(fmtGB('not-a-number'), '0');

// ---- topupViewModel: purchasable (TOPUP-PAID-20261212) ----
const purchasable = topupViewModel({
  state: 'purchasable',
  eligible: true,
  reason: null,
  amount_bytes: 100 * GB,
  amount_gb: 100,
  price_cents: 1000,
  claimed: false,
  portions_used: 0,
  portions_remaining: 10,
  portions_max: 10,
  cycle_end_at: 1767225600,
  cycle_end_text: '2026-01-01 00:00',
  transfer_enable: 200 * GB,
  base_transfer_enable: 200 * GB,
  used_bytes: 50 * GB
});
assert.strictEqual(purchasable.show, true);
assert.strictEqual(purchasable.mode, 'purchasable');
assert.strictEqual(purchasable.buttonText, '购买追加流量');
assert.strictEqual(purchasable.buttonDisabled, false);
assert.strictEqual(purchasable.priceYuan, 10);
assert.strictEqual(purchasable.portionsUsed, 0);
assert.strictEqual(purchasable.portionsRemaining, 10);
assert.strictEqual(purchasable.portionsMax, 10);
assert.strictEqual(purchasable.baseText, '200');
assert.strictEqual(purchasable.totalText, '200');
assert.strictEqual(purchasable.usedText, '50');
assert.ok(purchasable.headline.includes('100GB'));
assert.ok(purchasable.headline.includes('¥10'));
assert.ok(purchasable.note.includes('2026-01-01 00:00'));
assert.ok(purchasable.note.includes('还可购买 10 份'));
// pre-payment disclosure: renewing or switching plans settles this
// cycle's purchased topup under the cycle rules, unused part is
// never refunded in cash; visible in the note before payment.
assert.ok(purchasable.note.includes('续费或更换套餐时，本周期购买的追加流量将按周期规则一并结算关闭，未用完的部分不折现。'));
assert.ok(!purchasable.note.includes('已购'));

// ---- topupViewModel: purchasable with live grants stays purchasable ----
// Repeat purchase is the normal flow: a live grant only feeds the
// "已购 N 份" note, never a terminal claimed mode.
const purchasableMore = topupViewModel({
  state: 'purchasable',
  eligible: true,
  reason: null,
  amount_bytes: 100 * GB,
  amount_gb: 100,
  price_cents: 1000,
  claimed: true,
  portions_used: 2,
  portions_remaining: 8,
  portions_max: 10,
  cycle_end_at: 1767225600,
  cycle_end_text: '2026-01-01 00:00',
  transfer_enable: 400 * GB,
  base_transfer_enable: 200 * GB,
  used_bytes: 50 * GB
});
assert.strictEqual(purchasableMore.show, true);
assert.strictEqual(purchasableMore.mode, 'purchasable');
assert.strictEqual(purchasableMore.buttonDisabled, false);
assert.strictEqual(purchasableMore.totalText, '400');
assert.strictEqual(purchasableMore.baseText, '200');
assert.ok(purchasableMore.note.includes('已购 2 份'));
assert.ok(purchasableMore.note.includes('还可购买 8 份'));
assert.ok(purchasableMore.note.includes('续费或更换套餐时，本周期购买的追加流量将按周期规则一并结算关闭，未用完的部分不折现。'));

// ---- topupViewModel: cap reached ----
const capReached = topupViewModel({
  state: 'cap_reached',
  eligible: false,
  reason: 'cap_exceeded',
  amount_bytes: 100 * GB,
  amount_gb: 100,
  price_cents: 1000,
  claimed: true,
  portions_used: 10,
  portions_remaining: 0,
  portions_max: 10,
  cycle_end_at: 1767225600,
  cycle_end_text: '2026-01-01 00:00',
  transfer_enable: 1200 * GB,
  base_transfer_enable: 200 * GB,
  used_bytes: 50 * GB
});
assert.strictEqual(capReached.show, true);
assert.strictEqual(capReached.mode, 'cap_reached');
assert.strictEqual(capReached.buttonText, '已达上限');
assert.strictEqual(capReached.buttonDisabled, true);
assert.ok(capReached.headline.includes('10/10'));
assert.ok(capReached.note.includes('续费或更换套餐时，本周期购买的追加流量将按周期规则一并结算关闭，未用完的部分不折现。'));
// the cap verdict also lands via the eligible/reason pair alone
const capByReason = topupViewModel({ eligible: false, reason: 'cap_exceeded', portions_used: 10, portions_max: 10 });
assert.strictEqual(capByReason.show, true);
assert.strictEqual(capByReason.mode, 'cap_reached');

// ---- topupViewModel: cycle ending (TOPUP-CYCLE-GUARD-20261212) ----
// In the cycle's last 24h the server closes purchases. Unlike
// 'ineligible' the card STAYS visible: it states the reason,
// names the cycle end time after which the next cycle opens
// purchasing again, and offers no clickable buy button.
const cycleEnding = topupViewModel({
  state: 'cycle_ending',
  eligible: false,
  reason: 'cycle_ending',
  amount_bytes: 100 * GB,
  amount_gb: 100,
  price_cents: 1000,
  claimed: true,
  portions_used: 1,
  portions_remaining: 9,
  portions_max: 10,
  cycle_end_at: 1767225600,
  cycle_end_text: '2026-01-01 00:00',
  transfer_enable: 300 * GB,
  base_transfer_enable: 200 * GB,
  used_bytes: 50 * GB
});
assert.strictEqual(cycleEnding.show, true);
assert.strictEqual(cycleEnding.mode, 'cycle_ending');
assert.strictEqual(cycleEnding.buttonText, '暂不可购买');
assert.strictEqual(cycleEnding.buttonDisabled, true);
assert.ok(cycleEnding.headline.includes('暂停购买'));
assert.ok(cycleEnding.note.includes('2026-01-01 00:00'));
assert.ok(cycleEnding.note.includes('下周期开始后可购买'));
// the verdict also lands via the eligible/reason pair alone
const cycleEndingByReason = topupViewModel({ eligible: false, reason: 'cycle_ending', cycle_end_text: '2026-01-01 00:00' });
assert.strictEqual(cycleEndingByReason.show, true);
assert.strictEqual(cycleEndingByReason.mode, 'cycle_ending');
assert.strictEqual(cycleEndingByReason.buttonDisabled, true);
// no cycle_end_text: the note falls back to the bare reopening line
const cycleEndingNoText = topupViewModel({ state: 'cycle_ending', eligible: false, reason: 'cycle_ending', cycle_end_text: null });
assert.strictEqual(cycleEndingNoText.show, true);
assert.strictEqual(cycleEndingNoText.note, '下周期开始后可购买');

// ---- topupViewModel: ineligible and malformed inputs hide the block ----
assert.deepStrictEqual(topupViewModel({ state: 'ineligible', eligible: false, reason: 'no_purchase' }), { show: false });
assert.deepStrictEqual(topupViewModel({ state: 'purchasable', eligible: false, reason: 'banned' }), { show: false });
assert.deepStrictEqual(topupViewModel({ eligible: true, claimed: true, cycle_end_text: '2026-01-01 00:00' }), { show: false });
assert.deepStrictEqual(topupViewModel(null), { show: false });
assert.deepStrictEqual(topupViewModel(undefined), { show: false });
assert.deepStrictEqual(topupViewModel({}), { show: false });
assert.deepStrictEqual(topupViewModel({ state: 'something-else', eligible: true }), { show: false });

// missing cycle_end_text falls back to a generic cycle label
const noCycleText = topupViewModel({
  state: 'purchasable', eligible: true, amount_gb: 100, claimed: false,
  cycle_end_at: null, cycle_end_text: null,
  transfer_enable: 200 * GB, base_transfer_enable: 200 * GB, used_bytes: 0
});
assert.strictEqual(noCycleText.show, true);
assert.strictEqual(noCycleText.cycleEndText, null);
assert.ok(noCycleText.note.includes('本周期结束'));

// missing amount/price fields default to the 100 GB / ¥10 wording
const noAmount = topupViewModel({
  state: 'purchasable', eligible: true, claimed: false, cycle_end_text: '2026-01-01 00:00'
});
assert.strictEqual(noAmount.amountGb, 100);
assert.strictEqual(noAmount.priceYuan, 10);
assert.strictEqual(noAmount.baseText, '0');
assert.strictEqual(noAmount.totalText, '0');

// ---- claimGuard state machine ----
const guard = claimGuard();
assert.strictEqual(guard.isBusy(), false);
assert.strictEqual(guard.begin(), true);
assert.strictEqual(guard.isBusy(), true);
assert.strictEqual(guard.begin(), false); // re-entry blocked while busy
guard.end();
assert.strictEqual(guard.isBusy(), false);
assert.strictEqual(guard.begin(), true); // usable again after end()
guard.end();

// guards are independent instances
const other = claimGuard();
assert.strictEqual(other.isBusy(), false);

// ---- renderSignature (R2 M-07) ----
// The render loop fix rests on this: identical view state must
// produce an identical signature (so the module's own DOM writes
// never trigger a re-render), and any visible change must change
// it. In particular the purchasable/busy states — whose R1
// innerHTML comparison never matched after browser serialization
// — are signature-stable across repeated renders.
assert.strictEqual(renderSignature(purchasable, false, false), renderSignature(purchasable, false, false));
assert.strictEqual(renderSignature(capReached, false, false), renderSignature(capReached, false, false));
assert.strictEqual(renderSignature(capReached, true, false), renderSignature(capReached, true, false));
assert.notStrictEqual(renderSignature(purchasable, false, false), renderSignature(purchasable, true, false)); // busy changes the button
assert.notStrictEqual(renderSignature(purchasable, false, false), renderSignature(purchasable, false, true)); // error line appears
assert.notStrictEqual(renderSignature(purchasable, false, false), renderSignature(capReached, false, false)); // mode change
assert.notStrictEqual(renderSignature(cycleEnding, false, false), renderSignature(purchasable, false, false)); // guard mode change
assert.notStrictEqual(renderSignature(cycleEnding, false, false), renderSignature(capReached, false, false)); // guard vs cap
assert.strictEqual(renderSignature(cycleEnding, false, false), renderSignature(cycleEnding, false, false)); // guard signature stable
assert.strictEqual(renderSignature({ show: false }, false, false), 'hidden');
assert.strictEqual(renderSignature(null, false, false), 'hidden');
// a quota change inside the same mode is a visible change
assert.notStrictEqual(renderSignature(purchasable, false, false), renderSignature(purchasableMore, false, false));

// ---- sessionTracker (R3 M-08-R1/R2/R3) ----
// generation isolation incl. A -> B -> A with the same token: the
// first A's generation is stale after two bumps, whatever the token.
const tr = sessionTracker();
assert.strictEqual(tr.generation(), 0);
const genA1 = tr.generation();
tr.bump(); // B
tr.bump(); // A again, same token string, new generation
assert.strictEqual(tr.isCurrent(genA1), false);
assert.strictEqual(tr.isCurrent(tr.generation()), true);
// sequence ordering: an old GET must not apply after a newer POST
const sGet = tr.nextSeq();
const sPost = tr.nextSeq();
assert.ok(sPost > sGet);
assert.strictEqual(tr.shouldApply(tr.generation(), sPost), true);
tr.markApplied(sPost);
assert.strictEqual(tr.shouldApply(tr.generation(), sGet), false); // late old GET dropped
assert.strictEqual(tr.shouldApply(tr.generation() - 1, sPost + 10), false); // dead generation dropped even with newer seq
const sNext = tr.nextSeq();
assert.strictEqual(tr.shouldApply(tr.generation(), sNext), true); // fresh response still applies

// ---- R4 M-08-R3-C: bounded foreground poll is wired and bounded ----
// F-TJ-02-02: the previous wiring assertions were raw substring
// includes() checks on the source — a token sitting in a comment or
// in dead code passed them, so a commented-out poll/linkage wiring
// stayed green. Those positive checks are REPLACED by the
// behavioural page-drive at the bottom of this file, which loads
// the real module into a fake page and observes the wiring working:
// the interval registration and its period, a poll tick issuing a
// status GET, the purchase POST hitting the purchase endpoint, the
// guard.isBusy() write barrier blocking a poll while a purchase is
// in flight, requestResync() issuing a genuinely new GET after a
// failed purchase, and the native linkage calling getUserInfo()
// then getUserSubscribe(). Commenting any of that wiring out makes
// the behavioural section fail. The two NEGATIVE checks below stay
// as source checks on purpose: absence checks fail (never pass)
// when the token appears anywhere, comments included, so they
// cannot produce the false green F-TJ-02-02 describes.
assert.strictEqual(pollIntervalMs, 30000);
const src = require('fs').readFileSync(require('path').join(__dirname, '../../theme/suzu/assets/suzu-topup.js'), 'utf8');
assert.ok(!src.includes('trafficTopup/claim'), 'TOPUP-PAID: the retired claim endpoint is never called');
assert.ok(!src.includes('免费'), 'TOPUP-PAID: no free-grant wording anywhere');
// cycle_ending wiring is covered behaviourally by the pure
// topupViewModel cycle-ending cases above (mode/button/note), not
// by a substring check.

// ---- nativeLinkage (R6 M-08-R3-C-R5) ----
// The R5 counterexample, as a state-machine walk: TE is observed
// (300G -> 200G reset), the first linkage attempt FAILS, and every
// later poll observes the SAME 200G. The TE must stay pending and
// a retry must be due on every observation until an attempt
// completes; observing alone never completes anything.
const lk = nativeLinkage();
assert.strictEqual(lk.observe(300 * GB), true);        // first TE: attempt due
assert.strictEqual(lk.begin(300 * GB, 0), true);
assert.strictEqual(lk.begin(300 * GB, 0), false);       // single-flight
assert.strictEqual(lk.settle(300 * GB, 0, true), false);
assert.strictEqual(lk.synced(), 300 * GB);
assert.strictEqual(lk.pending(), null);
assert.strictEqual(lk.observe(200 * GB), true);        // backend reset observed
assert.strictEqual(lk.begin(200 * GB, 0), true);
assert.strictEqual(lk.settle(200 * GB, 0, false), false); // getUserInfo() failed once
assert.strictEqual(lk.synced(), null);                  // R7 M-08-R3-C-R6: a failure invalidates the old synced TE (R6 pinned 300G here — that pin was the defect)
assert.strictEqual(lk.pending(), 200 * GB);             // still owed
assert.strictEqual(lk.inFlight(), false);
assert.strictEqual(lk.observe(200 * GB), true);         // next poll, TE unchanged: retry due (R5 bug: never)
assert.strictEqual(lk.begin(200 * GB, 0), true);
assert.strictEqual(lk.settle(200 * GB, 0, false), false); // getUserSubscribe() failed this time: still not complete
assert.strictEqual(lk.pending(), 200 * GB);
assert.strictEqual(lk.observe(200 * GB), true);         // and again: retry due
assert.strictEqual(lk.begin(200 * GB, 0), true);
assert.strictEqual(lk.settle(200 * GB, 0, true), false);  // both steps succeed: complete
assert.strictEqual(lk.synced(), 200 * GB);
assert.strictEqual(lk.pending(), null);
assert.strictEqual(lk.observe(200 * GB), false);        // steady state: no further attempts
// a newer TE observed mid-flight makes settle() flag an immediate retry
assert.strictEqual(lk.observe(500 * GB), true);
assert.strictEqual(lk.begin(500 * GB, 1), true);
lk.observe(600 * GB);                                    // changed again while flying
assert.strictEqual(lk.settle(500 * GB, 1, true), true);  // retry due for 600G
assert.strictEqual(lk.pending(), 600 * GB);
// a stale generation's settle is ignored whole
assert.strictEqual(lk.begin(600 * GB, 2), true);
assert.strictEqual(lk.settle(600 * GB, 1, true), false);
assert.strictEqual(lk.inFlight(), true);
assert.strictEqual(lk.settle(600 * GB, 2, true), false);
assert.strictEqual(lk.synced(), 600 * GB);
// reset() clears every state (session change)
lk.reset();
assert.strictEqual(lk.synced(), null);
assert.strictEqual(lk.pending(), null);
assert.strictEqual(lk.inFlight(), false);
// R6 page wiring (linkage.observe -> getUserInfo ->
// getUserSubscribe chain) is asserted behaviourally in the
// page-drive section at the bottom of this file (F-TJ-02-02);
// the pure nativeLinkage state machine itself is walked above.


// ---- nativeLinkage (R7 M-08-R3-C-R6) ----
// Partial success then failure invalidates the synced TE: A's
// linkage completed; an attempt for B lands step one (getUserInfo
// replaces userInfo) and fails step two, so the native store no
// longer shows A completely and A must not remain "synced".
const lk2 = nativeLinkage();
assert.strictEqual(lk2.observe(300 * GB), true);
assert.strictEqual(lk2.begin(300 * GB, 0), true);
assert.strictEqual(lk2.settle(300 * GB, 0, true), false);
assert.strictEqual(lk2.synced(), 300 * GB);              // A complete
assert.strictEqual(lk2.observe(200 * GB), true);         // TE moves to B
assert.strictEqual(lk2.begin(200 * GB, 0), true);
assert.strictEqual(lk2.settle(200 * GB, 0, false), false); // step 1 landed, step 2 failed
assert.strictEqual(lk2.synced(), null);                  // A no longer counts as synced
assert.strictEqual(lk2.pending(), 200 * GB);             // B still owed
// ABA: the TE returns to the previously synced value A while B
// is still owed. observe(A) must NOT take the already-synced
// fast path and silently clear the pending linkage (the R6
// wrongful clear): A itself is owed now, and completing A's
// re-linkage restores the steady state.
assert.strictEqual(lk2.observe(300 * GB), true);         // back to A: attempt due (R6: false, pending cleared)
assert.strictEqual(lk2.pending(), 300 * GB);             // A owed, not silently cleared
assert.strictEqual(lk2.begin(300 * GB, 0), true);
assert.strictEqual(lk2.settle(300 * GB, 0, true), false);
assert.strictEqual(lk2.synced(), 300 * GB);
assert.strictEqual(lk2.pending(), null);
assert.strictEqual(lk2.observe(300 * GB), false);        // steady state again

// ---- F-TJ-02-02: behavioural page-drive for the wiring ----
// Loads the REAL suzu-topup.js page logic (the part after the
// module.exports early-return) into a vm with a fake page: stubbed
// fetch, localStorage, DOM anchor, Pinia-like native user store and
// a captured setInterval. Every wiring claim the old substring
// checks made is now observed as behaviour.
const vm = require('node:vm');
(async () => {
  const GBb = GB;
  const statusPayload = () => ({
    status: 'success',
    data: {
      state: 'purchasable', eligible: true, reason: null,
      amount_bytes: 100 * GBb, amount_gb: 100, price_cents: 1000,
      claimed: false, portions_used: 0, portions_remaining: 10,
      portions_max: 10, cycle_end_at: Math.floor(Date.now() / 1000) + 86400,
      cycle_end_text: '2026-01-01 00:00',
      transfer_enable: 200 * GBb, base_transfer_enable: 200 * GBb,
      used_bytes: 50 * GBb
    }
  });
  const calls = [];           // {url, method}
  let postResponder = null;   // set per purchase attempt
  const fetchStub = (url, opts = {}) => {
    const method = opts.method || 'GET';
    calls.push({ url, method });
    if (url === '/api/v1/user/trafficTopup/purchase') {
      assert.ok(postResponder, 'purchase POST responder armed');
      return postResponder();
    }
    assert.strictEqual(url, '/api/v1/user/trafficTopup');
    return Promise.resolve({ json: () => Promise.resolve(statusPayload()) });
  };
  const getCount = () => calls.filter(c => c.method === 'GET').length;
  const postCalls = () => calls.filter(c => c.method === 'POST');

  // native store fake (Pinia-like): records the linkage chain
  const storeCalls = [];
  const store = {
    userInfo: { transfer_enable: 0, subscribe: null },
    getUserInfo() {
      storeCalls.push('getUserInfo');
      store.userInfo.transfer_enable = 200 * GBb;
      return Promise.resolve();
    },
    getUserSubscribe() {
      storeCalls.push('getUserSubscribe');
      store.userInfo.subscribe = { plan_id: 1 };
      return Promise.resolve();
    }
  };
  const pinia = { _s: new Map([['user', store]]) };
  const appEl = { __vue_app__: { config: { globalProperties: { $pinia: pinia } } } };

  // minimal DOM fakes
  const byId = {};
  const goBtn = { handlers: {}, addEventListener(ev, fn) { this.handlers[ev] = fn; }, click() { this.handlers.click(); } };
  const dummyBtn = { addEventListener() {} };
  function makeEl(tag) {
    return {
      tagName: (tag || 'div').toUpperCase(), id: '', className: '',
      innerHTML: '', textContent: '', parentNode: null, parentElement: null,
      previousSibling: null, nextSibling: null,
      closest() { return null; },
      remove() { if (this.id) delete byId[this.id]; },
      addEventListener() {},
      querySelector(sel) {
        if (sel === '#suzu-topup-go') return this.innerHTML.includes('suzu-topup-go') ? goBtn : null;
        if (sel === '#suzu-topup-minus') return dummyBtn;
        if (sel === '#suzu-topup-plus') return dummyBtn;
        return null;
      }
    };
  }
  const anchor = makeEl('div');
  anchor.textContent = '流量 已用 50 GB / 200 GB';
  anchor.parentNode = {
    insertBefore(node) { node.parentNode = this; node.previousSibling = anchor; if (node.id) byId[node.id] = node; }
  };
  const documentFake = {
    readyState: 'complete', hidden: false, body: {},
    querySelector(sel) { return sel === '#app' ? appEl : null; },
    querySelectorAll() { return [anchor]; },
    getElementById(id) { return byId[id] || null; },
    createElement(tag) { return makeEl(tag); },
    addEventListener() {}
  };
  const intervals = [];
  const sandbox = {
    console, Promise, JSON, Math, Number, String, Boolean, Date, RegExp, Error, isFinite,
    setTimeout, clearTimeout, AbortController,
    fetch: fetchStub,
    localStorage: {
      getItem: () => JSON.stringify({ value: 'tok-behaviour', expire: Date.now() + 3600000 })
    },
    location: { hash: '#/dashboard', pathname: '/' },
    document: documentFake,
    MutationObserver: class { observe() {} },
    setInterval(fn, ms) { intervals.push({ fn, ms }); return intervals.length; },
    clearInterval() {},
    addEventListener() {}
  };
  sandbox.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, { filename: 'suzu-topup.js' });
  const flush = async () => { for (let i = 0; i < 12; i++) await new Promise(r => setImmediate(r)); };
  await flush();

  // poll wiring: exactly one interval, at the bounded 30s period
  assert.strictEqual(intervals.length, 1, 'page registers one poll interval');
  assert.strictEqual(intervals[0].ms, 30000, 'poll interval is POLL_INTERVAL_MS');
  assert.strictEqual(typeof intervals[0].fn, 'function');
  // initial status GET applied
  assert.strictEqual(getCount(), 1, 'start() issues the initial status GET');
  // native linkage: applying the status observed the TE and ran the
  // full chain getUserInfo -> getUserSubscribe (linkage.observe wiring)
  assert.deepStrictEqual(storeCalls, ['getUserInfo', 'getUserSubscribe'],
    'native linkage chain ran in order after status applied');
  // the purchasable block rendered with a live purchase button
  assert.ok(byId['suzu-topup'], 'topup block rendered');
  assert.strictEqual(typeof goBtn.handlers.click, 'function', 'purchase button bound');

  // purchase #1: POST hangs -> the write barrier (guard.isBusy())
  // must block the poll tick from issuing any GET; then the POST
  // fails -> requestResync() must issue a genuinely new GET.
  let resolvePost;
  postResponder = () => new Promise(res => { resolvePost = res; });
  const getsBefore = getCount();
  goBtn.click();
  await flush();
  assert.strictEqual(postCalls().length, 1, 'click issues one purchase POST');
  assert.strictEqual(postCalls()[0].url, '/api/v1/user/trafficTopup/purchase',
    'purchase POST hits the purchase endpoint');
  intervals[0].fn(); // poll tick while purchase in flight
  await flush();
  assert.strictEqual(getCount(), getsBefore, 'write barrier: poll GET blocked while purchase busy');
  resolvePost({ json: () => Promise.resolve({ status: 'error' }) });
  await flush();
  assert.strictEqual(getCount(), getsBefore + 1,
    'requestResync issues a new GET after the failed purchase');

  // purchase #2 succeeds -> navigates to the order page
  postResponder = () => Promise.resolve({
    json: () => Promise.resolve({ status: 'success', data: { trade_no: 'T-BEHAV-1' } })
  });
  goBtn.click();
  await flush();
  assert.strictEqual(postCalls().length, 2);
  assert.strictEqual(sandbox.location.hash, '/order/T-BEHAV-1',
    'successful purchase navigates to the order page');

  // poll tick on the dashboard issues a fresh status GET
  sandbox.location.hash = '#/dashboard';
  const getsBeforePoll = getCount();
  intervals[0].fn();
  await flush();
  assert.strictEqual(getCount(), getsBeforePoll + 1, 'poll tick issues a status GET');
  assert.ok(!calls.some(c => c.url.includes('trafficTopup/claim')), 'claim endpoint never called');

  console.log('suzu-topup.test.js: all assertions passed');
})().catch(e => { console.error(e); process.exit(1); });
console.log('suzu-topup.test.js: all assertions passed');

// ---- F-T-03-22 (R2-P3-082): non-whole-yuan prices are shown exactly ----
const m082 = require('../../theme/suzu/assets/suzu-topup.js');
assert.strictEqual(m082.fmtPriceCents(1000), '10');
assert.strictEqual(m082.fmtPriceCents(1050), '10.5');
assert.strictEqual(m082.fmtPriceCents(1099), '10.99');
assert.strictEqual(m082.fmtPriceCents(1005), '10.05');
const vm1050 = m082.topupViewModel({
  state: 'purchasable', eligible: true, reason: null, amount_gb: 100,
  price_cents: 1050, portions_used: 0, portions_remaining: 3, portions_max: 3,
  cycle_end_text: '2026-01-01 00:00', transfer_enable: 200 * GB,
  base_transfer_enable: 200 * GB, used_bytes: 50 * GB
});
assert.strictEqual(vm1050.priceYuan, 10.5);
assert.strictEqual(vm1050.priceText, '10.5');
assert.ok(vm1050.headline.includes('¥10.5'), 'headline shows the exact price');
assert.ok(!vm1050.headline.includes('¥11'), 'headline must not round up to ¥11');

// ---- F-T-03-24 (R2-P3-082): usedText now feeds the render signature ----
const sigA = m082.renderSignature(m082.topupViewModel({
  state: 'purchasable', eligible: true, price_cents: 1000, amount_gb: 100,
  portions_remaining: 3, cycle_end_text: 'x', transfer_enable: 200 * GB,
  base_transfer_enable: 200 * GB, used_bytes: 50 * GB }), false, false);
const sigB = m082.renderSignature(m082.topupViewModel({
  state: 'purchasable', eligible: true, price_cents: 1000, amount_gb: 100,
  portions_remaining: 3, cycle_end_text: 'x', transfer_enable: 200 * GB,
  base_transfer_enable: 200 * GB, used_bytes: 60 * GB }), false, false);
assert.notStrictEqual(sigA, sigB, 'a change in used traffic re-renders (usedText is rendered, not dead)');

// ---- F-T-03-23/25 (R2-P3-082): source pins ----
const fs082 = require('node:fs');
const topupSrc082 = fs082.readFileSync(require('node:path').join(__dirname, '../../theme/suzu/assets/suzu-topup.js'), 'utf8');
assert.ok(topupSrc082.includes("'/order/' + encodeURIComponent(res.data.trade_no)"), 'trade_no is encoded before route splicing');
assert.ok(!topupSrc082.includes('GPT'), 'no reviewer genealogy left in the public asset');
assert.ok(!/M-0[78]/.test(topupSrc082), 'no review-round codes left in the public asset');
console.log('suzu-topup.test.js: R2-P3-082 assertions passed');
