'use strict';

/* GLOBAL-ENTRY-20261221 (G2 rework): pure-helper contract for
 * suzu-global.js — session envelope parsing (M-08 capture source)
 * and the Traffic item's icon fingerprint. The live sidebar is a
 * Naive UI div menu with no anchors at all, so the matcher works
 * on the mdi-poll glyph geometry, not on hrefs. */

const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');

const mod = require(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'));

test('parseSessionToken returns the stored value for a live envelope', () => {
  const raw = JSON.stringify({ value: 'Bearer test-token-1', expire: 2000 });
  assert.equal(mod.parseSessionToken(raw, 1000), 'Bearer test-token-1');
});

test('parseSessionToken accepts an envelope without expiry', () => {
  const raw = JSON.stringify({ value: 'Bearer test-token-1' });
  assert.equal(mod.parseSessionToken(raw, 1000), 'Bearer test-token-1');
});

test('parseSessionToken rejects expired, malformed and missing envelopes', () => {
  assert.equal(mod.parseSessionToken(JSON.stringify({ value: 'Bearer test-token-1', expire: 999 }), 1000), null);
  assert.equal(mod.parseSessionToken('not-json', 1000), null);
  assert.equal(mod.parseSessionToken(null, 1000), null);
  assert.equal(mod.parseSessionToken(JSON.stringify({}), 1000), null);
});

test('POLL_PATH is the canonical mdi-poll glyph', () => {
  assert.equal(mod.POLL_PATH, 'M3,22V8H7V22H3M10,22V2H14V22H10M17,22V14H21V22H17Z');
});

test('isTrafficIconPath matches the exact glyph', () => {
  assert.equal(mod.isTrafficIconPath(mod.POLL_PATH), true);
});

test('isTrafficIconPath tolerates serialisation spacing differences', () => {
  assert.equal(
    mod.isTrafficIconPath('M3, 22 V8 H7 V22 H3 M10, 22 V2 H14 V22 H10 M17, 22 V14 H21 V22 H17 Z'),
    true,
  );
  assert.equal(
    mod.isTrafficIconPath('M3,22V8H7V22H3\nM10,22V2H14V22H10\nM17,22V14H21V22H17Z'),
    true,
  );
});

test('isTrafficIconPath rejects other glyphs and partial matches', () => {
  assert.equal(mod.isTrafficIconPath(mod.EARTH_PATH), false);
  // mdi-home
  assert.equal(mod.isTrafficIconPath('M10,20V14H14V20H19V12H22L12,3L2,12H5V20H10Z'), false);
  // only the first bar of the poll glyph
  assert.equal(mod.isTrafficIconPath('M3,22V8H7V22H3'), false);
  assert.equal(mod.isTrafficIconPath(''), false);
  assert.equal(mod.isTrafficIconPath(null), false);
  assert.equal(mod.isTrafficIconPath(undefined), false);
});

test('TRAFFIC_LABELS covers the panel languages for the fallback tier', () => {
  assert.ok(mod.TRAFFIC_LABELS.includes('流量明细'));
  assert.ok(mod.TRAFFIC_LABELS.includes('流量明細'));
  assert.ok(mod.TRAFFIC_LABELS.includes('Transfer Data Details'));
  assert.ok(mod.TRAFFIC_LABELS.includes('流量詳細'));
});
