/*
 * Node unit tests for the pure helper of theme/suzu/assets/suzu-subreset.js
 * (subscribe-address upgrade guidance, 2026-12-05 redesign: the guidance is
 * gated solely by the server-side token_migration judgement).
 * Run: node tests/js/suzu-subreset.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { parseMigration, parseResetResult, classifyResetCall, isResetCardTitle, isImportListText } = require(path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-subreset.js'));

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
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurity/extra'), true);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurity/'), true);
assert.strictEqual(classifyResetCall('POST', '/api/v1/user/resetSecurity/extra'), false);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurityFoo'), false);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/getSubscribe'), false);
assert.strictEqual(classifyResetCall('GET', null), false);

/* ---- isResetCardTitle ---- */
assert.strictEqual(isResetCardTitle('重置订阅信息'), true);
assert.strictEqual(isResetCardTitle('  重置订阅信息  '), true);
assert.strictEqual(isResetCardTitle('重置订阅'), false);
assert.strictEqual(isResetCardTitle('我的钱包'), false);
assert.strictEqual(isResetCardTitle(null), false);

/* ---- isImportListText: F-T-03-10 locale-independent anchor ---- */
// Chinese (baseline behaviour, unchanged)
assert.strictEqual(isImportListText('复制订阅地址 导入到 Clash Mi 扫描二维码订阅'), true);
// English
assert.strictEqual(isImportListText('Copy Subscription Address Import to Clash Mi Scan QR code'), true);
// Japanese
assert.strictEqual(isImportListText('订阅地址をコピー Clash Miにインポート QRコードをスキャン'), true);
// Vietnamese / Korean / Russian (phrase-group coverage)
assert.strictEqual(isImportListText('Sao chép địa chỉ đăng ký Nhập vào Clash Quét mã QR'), true);
assert.strictEqual(isImportListText('구독 주소 복사 Clash으로 가져오기 QR 코드 스캔'), true);
assert.strictEqual(isImportListText('Скопировать адрес подписки Импортировать в Clash Сканировать QR-код'), true);
// All three concepts are required; partial or unrelated lists never match.
assert.strictEqual(isImportListText('Copy Subscription Address Import to Clash'), false);
assert.strictEqual(isImportListText('我的订单 充值 邀请好友'), false);
assert.strictEqual(isImportListText(''), false);
assert.strictEqual(isImportListText(null), false);

console.log('suzu-subreset.test.js: all assertions passed');

// ---- F-T-03-15 (R2-P3-082): trailing-slash form of the endpoint matches ----
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurity/'), true);
assert.strictEqual(classifyResetCall('GET', '/api/v1/user/resetSecurity/?t=1'), true);
// NOTE: the /extra suffix-segment form stays pinned to false in the
// assertions above (line ~47) — that part of F-T-03-15 is registered
// as pending-ruling in the R2-P3-082 build sheet, not silently changed.

// ---- F-T-03-14 (R2-P3-082): layer-1 titles/buttons beyond zh/en ----
const { isResetButtonText } = require('../../theme/suzu/assets/suzu-subreset.js');
assert.strictEqual(isResetCardTitle('サブスクリプション情報のリセット'), true);
assert.strictEqual(isResetCardTitle('구독 정보 재설정'), true);
assert.strictEqual(isResetCardTitle('Đặt lại thông tin đăng ký'), true);
assert.strictEqual(isResetButtonText('重置'), true);
assert.strictEqual(isResetButtonText('リセット'), true);
assert.strictEqual(isResetButtonText('초기화'), true);
assert.strictEqual(isResetButtonText('Đặt lại'), true);
assert.strictEqual(isResetButtonText('Сброс'), true);
assert.strictEqual(isResetButtonText('删除'), false);
assert.strictEqual(isResetButtonText(''), false);
console.log('suzu-subreset.test.js: R2-P3-082 assertions passed');
