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
assert.strictEqual(pollIntervalMs, 30000);
const src = require('fs').readFileSync(require('path').join(__dirname, '../../theme/suzu/assets/suzu-topup.js'), 'utf8');
assert.ok(src.includes('requestResync'), 'R4 resync helper present');
assert.ok(src.includes('resyncEpoch'), 'R4 resync epoch present');
assert.ok(src.includes('guard.isBusy()'), 'R4 purchase write barrier present');
assert.ok(src.includes('/user/trafficTopup/purchase'), 'TOPUP-PAID purchase endpoint wired');
assert.ok(src.includes('cycle_ending'), 'TOPUP-CYCLE-GUARD cycle_ending mode wired');
assert.ok(!src.includes('trafficTopup/claim'), 'TOPUP-PAID: the retired claim endpoint is never called');
assert.ok(!src.includes('免费'), 'TOPUP-PAID: no free-grant wording anywhere');
assert.ok(src.includes('setInterval(pollTick, POLL_INTERVAL_MS)'), 'R4 poll wired');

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
// R6 source wiring: completion-gated retry lives in the page logic
assert.ok(src.includes('nativeLinkage'), 'R6 linkage tracker present');
assert.ok(src.includes('linkage.observe'), 'R6 observe wired');
assert.ok(src.includes('getUserSubscribe'), 'R6 chained subscribe step kept');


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

console.log('suzu-topup.test.js: all assertions passed');
