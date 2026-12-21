'use strict';

/* GLOBAL-ENTRY-20261221: pure-helper contract for suzu-global.js —
 * session envelope parsing (M-08 capture source) and the Traffic
 * anchor matcher that decides which sidebar item gets cloned. */

const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');

const mod = require(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'));

test('parseSessionToken returns the stored value for a live envelope', () => {
  const raw = JSON.stringify({ value: 'Bearer abc', expire: 2000 });
  assert.equal(mod.parseSessionToken(raw, 1000), 'Bearer abc');
});

test('parseSessionToken accepts an envelope without expiry', () => {
  const raw = JSON.stringify({ value: 'Bearer abc' });
  assert.equal(mod.parseSessionToken(raw, 1000), 'Bearer abc');
});

test('parseSessionToken rejects expired, malformed and missing envelopes', () => {
  assert.equal(mod.parseSessionToken(JSON.stringify({ value: 'Bearer abc', expire: 999 }), 1000), null);
  assert.equal(mod.parseSessionToken('not-json', 1000), null);
  assert.equal(mod.parseSessionToken(null, 1000), null);
  assert.equal(mod.parseSessionToken(JSON.stringify({}), 1000), null);
});

test('isTrafficHref matches the hash-routed traffic anchor forms', () => {
  assert.equal(mod.isTrafficHref('#/traffic'), true);
  assert.equal(mod.isTrafficHref('#/traffic/'), true);
  assert.equal(mod.isTrafficHref('https://r8.example/#/traffic'), true);
  assert.equal(mod.isTrafficHref('/traffic'), true);
});

test('isTrafficHref rejects other routes and lookalikes', () => {
  assert.equal(mod.isTrafficHref('#/dashboard'), false);
  assert.equal(mod.isTrafficHref('#/trafficDetail'), false);
  assert.equal(mod.isTrafficHref('#/profile'), false);
  assert.equal(mod.isTrafficHref(''), false);
  assert.equal(mod.isTrafficHref(null), false);
});
