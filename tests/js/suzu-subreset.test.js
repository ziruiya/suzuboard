/*
 * Node unit tests for the pure helper of theme/suzu/assets/suzu-subreset.js
 * (subscribe-address upgrade guidance, 2026-12-05 redesign: the guidance is
 * gated solely by the server-side token_migration judgement).
 * Run: node tests/js/suzu-subreset.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { parseMigration, parseResetResult, classifyResetCall, isResetCardTitle } = require(path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-subreset.js'));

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


/* ---- parseResetResult: both backend generations (F-PERM-1) ---- */
// Legacy shape: bare URL string.
assert.deepStrictEqual(parseResetResult('https://sub.example/s/abc'),
  { ok: true, url: 'https://sub.example/s/abc', notice: null });
// Current shape (main batch 175c802): object with the server notice.
assert.deepStrictEqual(
  parseResetResult({ subscribe_url: 'https://sub.example/s/def', client_update_notice: '请立即在客户端更新订阅链接。旧链接已立即失效。' }),
  { ok: true, url: 'https://sub.example/s/def', notice: '请立即在客户端更新订阅链接。旧链接已立即失效。' });
// Object without a usable URL is not a success.
assert.deepStrictEqual(parseResetResult({ subscribe_url: '' }), { ok: false, url: '', notice: null });
assert.deepStrictEqual(parseResetResult({ client_update_notice: 'x' }), { ok: false, url: '', notice: null });
assert.deepStrictEqual(parseResetResult(null), { ok: false, url: '', notice: null });
assert.deepStrictEqual(parseResetResult(true), { ok: false, url: '', notice: null });

/* ---- classifyResetCall: only the stock GET qualifies ---- */
assert.strictEqual(classifyResetCall('GET', 'https://panel.example/api/v1/user/resetSecurity'), true);
assert.strictEqual(classifyResetCall('get', '/api/v1/user/resetSecurity?t=123'), true);
assert.strictEqual(classifyResetCall('POST', '/api/v1/user/resetSecurity'), false);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurity/extra'), false);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/getSubscribe'), false);
assert.strictEqual(classifyResetCall('GET', null), false);

/* ---- isResetCardTitle ---- */
assert.strictEqual(isResetCardTitle('重置订阅信息'), true);
assert.strictEqual(isResetCardTitle('  重置订阅信息  '), true);
assert.strictEqual(isResetCardTitle('重置订阅'), false);
assert.strictEqual(isResetCardTitle('我的钱包'), false);
assert.strictEqual(isResetCardTitle(null), false);

console.log('suzu-subreset.test.js: all assertions passed');
