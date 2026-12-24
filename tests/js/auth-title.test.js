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
 * F-TJ-01-09: these tests EXECUTE suzu-login.js in jsdom against a
 * minimal auth-card DOM and assert the resulting document.title, so
 * a fixTitle that assigns the title to the wrong variable or swaps
 * the route mapping fails here. (The previous revision only pinned
 * source substrings.)
 *
 * Run: node tests/js/auth-title.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const src = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/assets/suzu-login.js'), 'utf8');
const blade = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/dashboard.blade.php'), 'utf8');

const CARD = '<div id="outer"><div class="n-card">'
  + '<div class="n-card__content"><div class="p-6"></div></div>'
  + '</div></div>';

async function titleAfterLoad(hash, locale) {
  const dom = new JSDOM(
    '<!doctype html><html><head><title>stock</title></head><body>' + CARD + '</body></html>',
    { url: 'https://panel.example.test/' + hash, runScripts: 'outside-only' });
  const { window } = dom;
  try {
    window.settings = { title: 'Suzu' };
    if (locale) {
      window.localStorage.setItem('VUE_NAIVE_LOCALE', JSON.stringify({ value: locale }));
    }
    window.eval(src);
    if (window.document.readyState !== 'complete') {
      await new Promise(resolve => window.addEventListener('DOMContentLoaded', resolve));
    }
    await new Promise(resolve => setImmediate(resolve));
    return window.document.title;
  } finally {
    window.close();
  }
}

test('fixTitle sets the login title from the active locale dict (en)', async () => {
  assert.equal(await titleAfterLoad('#/login', 'en-US'), 'Login | Suzu');
});

test('fixTitle sets the register title, not the login title (en)', async () => {
  assert.equal(await titleAfterLoad('#/register', 'en-US'), 'Register | Suzu');
});

test('fixTitle sets the forget title, not the register title (en)', async () => {
  assert.equal(await titleAfterLoad('#/forgetpassword', 'en-US'), 'Reset Password | Suzu');
});

test('fixTitle follows the zh dict on all three auth routes', async () => {
  assert.equal(await titleAfterLoad('#/login', 'zh-CN'), '登录 | Suzu');
  assert.equal(await titleAfterLoad('#/register', 'zh-CN'), '注册 | Suzu');
  assert.equal(await titleAfterLoad('#/forgetpassword', 'zh-CN'), '重置密码 | Suzu');
});

test('fixTitle follows the ja dict on register and forget routes', async () => {
  assert.equal(await titleAfterLoad('#/register', 'ja-JP'), '新規登録 | Suzu');
  assert.equal(await titleAfterLoad('#/forgetpassword', 'ja-JP'), 'パスワード再設定 | Suzu');
});

test('fixTitle leaves the title alone off the auth routes', async () => {
  assert.equal(await titleAfterLoad('#/dashboard', 'en-US'), 'stock');
});

test('dashboard bumps the enhancer asset version', () => {
  assert.ok(blade.includes('suzu-login.js?v=20261222a'),
    'suzu-login.js cache-bust version bumped for this batch');
  assert.ok(!blade.includes('suzu-login.js?v=20261221a'),
    'old enhancer version string gone');
});
