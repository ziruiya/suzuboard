/*
 * Node unit tests for the pure helper of theme/Xboard/assets/suzu-subreset.js
 * (subscribe-address upgrade guidance, 2026-12-05 redesign: the guidance is
 * gated solely by the server-side token_migration judgement).
 * Run: node tests/js/suzu-subreset.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { parseMigration } = require(path.join(__dirname, '..', '..', 'theme', 'Xboard', 'assets', 'suzu-subreset.js'));

// Missing block (old cache / pre-fix API) must default to "not needed":
// the stock page stays untouched rather than showing a phantom prompt.
assert.deepStrictEqual(parseMigration(null), { needed: false, migratedAt: null });
assert.deepStrictEqual(parseMigration({}), { needed: false, migratedAt: null });
assert.deepStrictEqual(parseMigration({ token_migration: null }), { needed: false, migratedAt: null });

// Pre-announcement account that never rotated: guidance owed.
assert.deepStrictEqual(
  parseMigration({ token_migration: { needed: true, migrated_at: null } }),
  { needed: true, migratedAt: null });

// Already reset: no guidance, timestamp parsed through.
assert.deepStrictEqual(
  parseMigration({ token_migration: { needed: false, migrated_at: 1796000000 } }),
  { needed: false, migratedAt: 1796000000 });

console.log('suzu-subreset.test.js: all assertions passed');
