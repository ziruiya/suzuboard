'use strict';

/* R2-P2-075 (audit T-02) regression tests for suzu-home.js:
 *   F-T-02-25 download URLs from window.__SUZU_OPS__ must pass the
 *     same isSafeUrl gate as markdown URLs before becoming hrefs;
 *   F-T-02-26 SUPERSEDED by R1-A1 (guide revamp PLAN 4.1 P0): the
 *     Android step-4 row is no longer hidden — it is the Android
 *     tutorial entry. The re-render half of the original test is
 *     kept: after the SPA replaces the step nodes, the row must
 *     still be visible with the unified tutorial label.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.js'), 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 25));

test('F-T-02-25: unsafe download_urls entries are dropped at load', () => {
  globalThis.__SUZU_OPS__ = {
    download_urls: {
      android: 'javascript:alert(1)',
      windows: 'https://example.com/win-setup.exe',
      macos: 'data:text/html;base64,PHNjcmlwdD4=',
      macos_intel: 'https://example.com/mac-intel.dmg',
    },
  };
  const home = require(path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.js'));
  assert.equal(home.DOWNLOADS.android, undefined, 'javascript: URL must be dropped');
  assert.equal(home.DOWNLOADS.macos, undefined, 'data: URL must be dropped');
  assert.equal(home.DOWNLOADS.windows, 'https://example.com/win-setup.exe');
  assert.equal(home.DOWNLOADS.macosIntel, 'https://example.com/mac-intel.dmg');
  delete globalThis.__SUZU_OPS__;
});

const STEPS = '<div id="steps">'
  + '<div class="row"><span>第一步：购买套餐</span><span>选择最适合您的计划</span></div>'
  + '<div class="row" id="step2"><span>第二步：下载软件</span><span>下载各设备客户端</span></div>'
  + '<div class="row" id="step3"><span>第三步：导入订阅</span><span>快速将节点导入对应客户端进行使用</span></div>'
  + '<div class="row"><span>第四步：查看教程</span><span>学习如何使用 用户中心</span></div>'
  + '</div>';

test('F-T-02-26 (as superseded by R1-A1): Android step-4 row stays visible after the SPA replaces the step nodes', async (t) => {
  const dom = new JSDOM('<!doctype html><html><body>' + STEPS + '</body></html>', {
    url: 'https://panel.example/#/dashboard',
    runScripts: 'outside-only',
  });
  const { window } = dom;
  t.after(() => window.close());
  Object.defineProperty(window.navigator, 'userAgent', {
    value: 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
    configurable: true,
  });
  window.__SUZU_OPS__ = {
    version: 1,
    download_urls: { android: '/app/SuzuProxy.apk', windows: '/app/win.exe', macos: '/app/mac.dmg', macos_intel: '/app/mac-intel.dmg', ios: null },
  };
  window.fetch = url => Promise.resolve({
    ok: true,
    json: () => Promise.resolve(String(url).includes('getSubscribe')
      ? { data: { token_migration: { needed: false } } }
      : { data: {} }),
  });
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'tok-f26', expire: Date.now() + 3600000 }));
  window.eval(script);
  await flush(); await flush();
  let rows = window.document.querySelectorAll('#steps .row');
  assert.notEqual(rows[3].style.display, 'none', 'step-4 row visible on Android (R1-A1)');
  assert.equal(rows[3].querySelector('span').textContent, '查看本设备安装教程',
    'step-4 row carries the unified tutorial label');
  // SPA re-renders the step card: brand-new row nodes, same markup.
  window.document.querySelector('#steps').outerHTML = STEPS;
  await flush(); await flush();
  rows = window.document.querySelectorAll('#steps .row');
  assert.equal(rows.length, 4);
  assert.notEqual(rows[3].style.display, 'none', 're-rendered step-4 row must stay visible (R1-A1)');
  assert.equal(rows[3].querySelector('span').textContent, '查看本设备安装教程',
    're-rendered step-4 row keeps the unified tutorial label');
});
