/*
 * PANEL-NOTIFY-20261221: checkout (type-1 gateway redirect) must open the
 * cashier in a NEW tab so the SPA order page stays alive: its built-in
 * 1.5s order/check polling then flips the page to the paid state and
 * refreshes user info (balance) when the gateway notify lands — the
 * panel no longer depends on the cashier page navigating the browser
 * back (cilipay's return stub is not reliably executed, see
 * hidden_files/payment-return-20261221/round2-check.md, verdict B).
 * If the popup is blocked, the expression falls back to the previous
 * same-tab navigation, so the flow never dead-ends.
 *
 * The bundle is a shipped minified asset; these tests pin the exact
 * shipped expression and execute it against mock windows.
 *
 * Run: node tests/js/checkout-newtab.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const bundle = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/assets/umi.js'), 'utf8');

function countOccurrences(haystack, needle) {
  let count = 0;
  let idx = 0;
  while ((idx = haystack.indexOf(needle, idx)) !== -1) {
    count++;
    idx += needle.length;
  }
  return count;
}

function checkoutContext() {
  assert.equal(countOccurrences(bundle, '/user/order/checkout'), 1,
    'checkout anchor must occur exactly once in the bundle (F-TJ-01-10)');
  const i = bundle.indexOf('/user/order/checkout');
  assert.notEqual(i, -1, 'checkout call exists in bundle');
  return bundle.slice(i, i + 900);
}

function redirectBody() {
  const ctx = checkoutContext();
  const matches = [...ctx.matchAll(/setTimeout\(\(\(\)=>\{([^}]*)\}\),500\)/g)]
    .map(m => m[1]);
  const body = matches.find(b => b.includes('location.href'));
  assert.ok(body, 'gateway redirect timer expression found');
  return body;
}

test('checkout redirect branch opens a new tab with same-tab fallback', () => {
  assert.ok(
    checkoutContext().includes('window.open(t,"_blank")||(window.location.href=t)'),
    'new-tab open with fallback present in checkout branch');
  assert.ok(
    !bundle.includes('setTimeout((()=>{window.location.href=t}),500)'),
    'old unconditional same-tab navigation is gone');
});

test('shipped expression: allowed popup keeps the order tab in place', () => {
  const calls = [];
  const win = {
    open: (u, tg) => { calls.push([u, tg]); return { closed: false }; },
    location: {},
  };
  new Function('window', 't', redirectBody())(win, 'https://pay.example.test/abc');
  assert.deepEqual(calls, [['https://pay.example.test/abc', '_blank']]);
  assert.equal(win.location.href, undefined);
});

test('shipped expression: blocked popup falls back to same-tab navigation', () => {
  const win = { open: () => null, location: {} };
  new Function('window', 't', redirectBody())(win, 'https://pay.example.test/abc');
  assert.equal(win.location.href, 'https://pay.example.test/abc');
});

test('order-page polling machinery the new-tab flow relies on is intact', () => {
  assert.ok(bundle.includes('setInterval(y,1500)'),
    'order/check polling interval present');
  assert.ok(bundle.includes('/user/order/check?trade_no='),
    'order/check endpoint present');
  assert.ok(bundle.includes('getUserInfo()'),
    'user info (balance) refresh on status change present');
  assert.ok(bundle.includes('订单已支付并开通'),
    'existing paid status presentation present');
});
