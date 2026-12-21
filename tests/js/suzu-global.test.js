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

test('isTrafficIconPath matches the iconify dataset serialisation (the live one)', () => {
  // mdi-poll exactly as @iconify-json/mdi serves it and @iconify/vue
  // renders it on the live DOM: relative commands, no commas. This
  // is the serialisation the matcher actually meets in production.
  assert.equal(mod.isTrafficIconPath('M3 22V8h4v14zm7 0V2h4v20zm7 0v-8h4v8z'), true);
  // The same glyph with spaces around every command.
  assert.equal(mod.isTrafficIconPath('M3 22 V8 h4 v14 z m7 0 V2 h4 v20 z m7 0 v-8 h4 v8 z'), true);
  // The same geometry spelled with explicit linetos throughout.
  assert.equal(
    mod.isTrafficIconPath('M3 22L3 8L7 8L7 22Z M10 22L10 2L14 2L14 22Z M17 22L17 14L21 14L21 22Z'),
    true,
  );
});

test('isTrafficIconPath rejects the other sidebar glyphs in iconify serialisation', () => {
  // Every value below is the verbatim @iconify-json/mdi body for
  // that icon — the serialisation space the live renderer emits.
  // mdi-home (straight lines only, different geometry)
  assert.equal(mod.isTrafficIconPath('M10 20v-6h4v6h5v-8h3L12 3L2 12h3v8z'), false);
  // mdi-book-open-variant
  assert.equal(mod.isTrafficIconPath('M12 21.5c-1.35-.85-3.8-1.5-5.5-1.5c-1.65 0-3.35.3-4.75 1.05c-.1.05-.15.05-.25.05c-.25 0-.5-.25-.5-.5V6c.6-.45 1.25-.75 2-1c1.11-.35 2.33-.5 3.5-.5c1.95 0 4.05.4 5.5 1.5c1.45-1.1 3.55-1.5 5.5-1.5c1.17 0 2.39.15 3.5.5c.75.25 1.4.55 2 1v14.6c0 .25-.25.5-.5.5c-.1 0-.15 0-.25-.05c-1.4-.75-3.1-1.05-4.75-1.05c-1.7 0-4.15.65-5.5 1.5M12 8v11.5c1.35-.85 3.8-1.5 5.5-1.5c1.2 0 2.4.15 3.5.5V7c-1.1-.35-2.3-.5-3.5-.5c-1.7 0-4.15.65-5.5 1.5m1 3.5c1.11-.68 2.6-1 4.5-1c.91 0 1.76.09 2.5.28V9.23c-.87-.15-1.71-.23-2.5-.23q-2.655 0-4.5.84zm4.5.17c-1.71 0-3.21.26-4.5.79v1.69c1.11-.65 2.6-.99 4.5-.99c1.04 0 1.88.08 2.5.24v-1.5c-.87-.16-1.71-.23-2.5-.23m2.5 2.9c-.87-.16-1.71-.24-2.5-.24c-1.83 0-3.33.27-4.5.8v1.69c1.11-.66 2.6-.99 4.5-.99c1.04 0 1.88.08 2.5.24z'), false);
  // mdi-shopping-outline
  assert.equal(mod.isTrafficIconPath('M19 6h-2c0-2.8-2.2-5-5-5S7 3.2 7 6H5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2m-7-3c1.7 0 3 1.3 3 3H9c0-1.7 1.3-3 3-3m7 17H5V8h14zm-7-8c-1.7 0-3-1.3-3-3H7c0 2.8 2.2 5 5 5s5-2.2 5-5h-2c0 1.7-1.3 3-3 3'), false);
  // mdi-check-circle-outline
  assert.equal(mod.isTrafficIconPath('M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10s10-4.5 10-10S17.5 2 12 2m0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8s8 3.59 8 8s-3.59 8-8 8m4.59-12.42L10 14.17l-2.59-2.58L6 13l4 4l8-8z'), false);
  // mdi-account-outline
  assert.equal(mod.isTrafficIconPath('M12 4a4 4 0 0 1 4 4a4 4 0 0 1-4 4a4 4 0 0 1-4-4a4 4 0 0 1 4-4m0 2a2 2 0 0 0-2 2a2 2 0 0 0 2 2a2 2 0 0 0 2-2a2 2 0 0 0-2-2m0 7c2.67 0 8 1.33 8 4v3H4v-3c0-2.67 5.33-4 8-4m0 1.9c-2.97 0-6.1 1.46-6.1 2.1v1.1h12.2V17c0-.64-3.13-2.1-6.1-2.1'), false);
  // mdi-account-multiple-outline (the invitation item's stand-in glyph)
  assert.equal(mod.isTrafficIconPath('M13.07 10.41a5 5 0 0 0 0-5.82A3.4 3.4 0 0 1 15 4a3.5 3.5 0 0 1 0 7a3.4 3.4 0 0 1-1.93-.59M5.5 7.5A3.5 3.5 0 1 1 9 11a3.5 3.5 0 0 1-3.5-3.5m2 0A1.5 1.5 0 1 0 9 6a1.5 1.5 0 0 0-1.5 1.5M16 17v2H2v-2s0-4 7-4s7 4 7 4m-2 0c-.14-.78-1.33-2-5-2s-4.93 1.31-5 2m11.95-4A5.32 5.32 0 0 1 18 17v2h4v-2s0-3.63-6.06-4Z'), false);
  // mdi-earth in iconify serialisation (the glyph the clone swaps in)
  assert.equal(mod.isTrafficIconPath('M17.9 17.39c-.26-.8-1.01-1.39-1.9-1.39h-1v-3a1 1 0 0 0-1-1H8v-2h2a1 1 0 0 0 1-1V7h2a2 2 0 0 0 2-2v-.41a7.984 7.984 0 0 1 2.9 12.8M11 19.93c-3.95-.49-7-3.85-7-7.93c0-.62.08-1.22.21-1.79L9 15v1a2 2 0 0 0 2 2m1-16A10 10 0 0 0 2 12a10 10 0 0 0 10 10a10 10 0 0 0 10-10A10 10 0 0 0 12 2'), false);
});

test('isTrafficIconPath rejects other glyphs and partial matches', () => {
  assert.equal(mod.isTrafficIconPath(mod.EARTH_PATH), false);
  // mdi-home (@mdi/js serialisation)
  assert.equal(mod.isTrafficIconPath('M10,20V14H14V20H19V12H22L12,3L2,12H5V20H10Z'), false);
  // only the first bar of the poll glyph, in both serialisations
  assert.equal(mod.isTrafficIconPath('M3,22V8H7V22H3'), false);
  assert.equal(mod.isTrafficIconPath('M3 22V8h4v14z'), false);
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
