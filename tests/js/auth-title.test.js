/*
 * WRAPUP-20261222 (item 1): register/forget document.title must follow
 * the active locale exactly like the login page has since the guest
 * walkthrough batch (fixTitle in the theme enhancer suzu-login.js).
 * The bundle's router composes "<zh meta word> | <app>" in EVERY
 * locale (route meta titles are hardcoded zh: 登录 / 注册 / 重置密码 —
 * see umi.js afterEach), so non-zh users saw Chinese tab titles on
 * the register and forget pages. The enhancer now overrides all
 * three auth routes from its own locale dicts.
 *
 * Run: node tests/js/auth-title.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const src = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/assets/suzu-login.js'), 'utf8');
const blade = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/dashboard.blade.php'), 'utf8');

test('all three locale dicts carry per-page title words', () => {
  const pins = [
    'titleRegister: "注册"', 'titleForget: "重置密码"',
    'titleRegister: "Register"', 'titleForget: "Reset Password"',
    'titleRegister: "新規登録"', 'titleForget: "パスワード再設定"',
  ];
  for (const p of pins) assert.ok(src.includes(p), `dict pin present: ${p}`);
});

test('fixTitle is route-aware and no longer login-only', () => {
  const i = src.indexOf('function fixTitle()');
  assert.notEqual(i, -1, 'fixTitle exists');
  const body = src.slice(i, i + 700);
  assert.ok(body.includes('route()'), 'fixTitle keys off the current route');
  assert.ok(body.includes('d.titleRegister'), 'register page word used');
  assert.ok(body.includes('d.titleForget'), 'forget page word used');
  assert.ok(body.includes('d.title'), 'login page word still used');
  assert.ok(!body.includes('isLogin()'), 'login-only guard removed');
  assert.ok(body.includes('" | "'), 'same "<page> | <app>" shape as login');
});

test('register/forget enhancer path invokes fixTitle', () => {
  const i = src.indexOf('function enhanceAuth(kind)');
  assert.notEqual(i, -1, 'enhanceAuth exists');
  const body = src.slice(i, src.indexOf('function fixTitle()'));
  assert.ok(body.includes('fixTitle();'), 'enhanceAuth calls fixTitle');
  const j = src.indexOf('function enhanceLogin()');
  const loginBody = src.slice(j, src.indexOf('function enhanceAuth(kind)'));
  assert.ok(loginBody.includes('fixTitle();'), 'enhanceLogin still calls fixTitle');
});

test('dashboard bumps the enhancer asset version', () => {
  assert.ok(blade.includes('suzu-login.js?v=20261222a'),
    'suzu-login.js cache-bust version bumped for this batch');
  assert.ok(!blade.includes('suzu-login.js?v=20261221a'),
    'old enhancer version string gone');
});
