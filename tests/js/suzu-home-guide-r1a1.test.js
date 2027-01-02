/*
 * R1-A1 (guide revamp, PLAN 1.1 / 4.1) tests for suzu-home.js:
 *   - the stable platform -> article_id map is the exported single
 *     source of truth (windows 3 / macos 6 / android 7 / ios 8,
 *     first-use 2, terms 5) and no title-based lookup remains;
 *   - Android step 4: the row stays visible with the unified label
 *     查看本设备安装教程 and its click fetches article id=7;
 *   - Windows step 4: same label, click fetches article id=3;
 *   - the QR encoder reproduces a frozen reference matrix for the
 *     knowledge URL. The frozen matrix was verified decodable back
 *     to the exact URL with an independent decoder (OpenCV
 *     QRCodeDetector) when this test was written; its data
 *     codewords were additionally cross-checked byte-for-byte
 *     against the segno encoder (the only divergence was one
 *     trailing pad byte, which decoders ignore).
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-home-guide-r1a1.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const scriptPath = path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.js');
const script = fs.readFileSync(scriptPath, 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 25));

test('stable platform -> article_id map is exported and title lookup is gone', () => {
  globalThis.__SUZU_OPS__ = { download_urls: { android: '/app/a.apk' } };
  delete require.cache[scriptPath];
  const home = require(scriptPath);
  assert.deepStrictEqual(home.PLATFORM_ARTICLES, { windows: 3, macos: 6, android: 7, ios: 8 });
  assert.strictEqual(home.ARTICLE_FIRST_USE, 2);
  assert.strictEqual(home.ARTICLE_TERMS, 5);
  assert.strictEqual(home.articleIdForPlatform('android'), 7);
  assert.strictEqual(home.articleIdForPlatform('other'), null);
  assert.ok(!script.includes('tutorialTitles'), 'title-based tutorial lookup must not return');
  delete globalThis.__SUZU_OPS__;
});

test('QR matrix for the knowledge URL matches the verified frozen reference', () => {
  globalThis.__SUZU_OPS__ = { download_urls: {} };
  delete require.cache[scriptPath];
  const home = require(scriptPath);
  assert.strictEqual(home.knowledgeUrl('https://panel.example', '/'), 'https://panel.example/#/knowledge');
  const matrix = home.qrMatrix('https://panel.example/#/knowledge');
  assert.ok(matrix, 'URL must fit a supported QR version');
  assert.strictEqual(matrix.size, 29);
  const rows = matrix.modules.map(row => row.map(cell => (cell ? '1' : '0')).join(''));
  assert.deepStrictEqual(rows, FROZEN_URL_QR);
  delete globalThis.__SUZU_OPS__;
});

const STEPS = '<div id="steps">'
  + '<div class="row"><span>第一步：购买套餐</span><span>选择最适合您的计划</span></div>'
  + '<div class="row" id="step2"><span>第二步：下载软件</span><span>下载各设备客户端</span></div>'
  + '<div class="row" id="step3"><span>第三步：导入订阅</span><span>快速将节点导入对应客户端进行使用</span></div>'
  + '<div class="row" id="step4"><span>第四步：查看教程</span><span>学习如何使用 用户中心</span></div>'
  + '</div>';

function setup(t, userAgent, route) {
  const dom = new JSDOM('<!doctype html><html><body>' + STEPS + '</body></html>', {
    url: 'https://panel.example/#' + route,
    runScripts: 'outside-only',
  });
  const { window } = dom;
  Object.defineProperty(window.navigator, 'userAgent', { value: userAgent, configurable: true });
  t.after(() => window.close());
  window.__SUZU_OPS__ = {
    version: 1,
    download_urls: { android: '/app/SuzuProxy.apk', windows: '/app/win.exe', macos: '/app/mac.dmg', macos_intel: '/app/mac-intel.dmg', ios: null },
  };
  const calls = [];
  window.fetch = url => {
    calls.push(String(url));
    let data = {};
    if (String(url).includes('getSubscribe')) data = { token_migration: { needed: false } };
    const idMatch = /knowledge\/fetch\?id=(\d+)/.exec(String(url));
    if (idMatch) data = { id: Number(idMatch[1]), title: '文章' + idMatch[1], body: '正文内容 ' + idMatch[1] };
    return Promise.resolve({ ok: true, json: () => Promise.resolve({ data }) });
  };
  window.document.cookie = 'suzu_auth_session=tok-r1a1';
  window.eval(script);
  return { window, calls };
}

test('Android: step 4 visible, unified label, click opens article id=7 in the drawer', async (t) => {
  const { window, calls } = setup(t, 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', '/dashboard');
  await flush(); await flush();
  const row = window.document.querySelector('#step4');
  assert.notStrictEqual(row.style.display, 'none', 'Android step-4 row must not be hidden');
  assert.strictEqual(row.querySelector('span').textContent, '查看本设备安装教程');
  row.querySelector('span').click();
  await flush(); await flush();
  assert.ok(calls.some(u => u.includes('knowledge/fetch?id=7')), 'step-4 click must fetch article 7, got: ' + calls.join(', '));
  const drawer = window.document.querySelector('#suzu-home-drawer');
  assert.ok(drawer && drawer.textContent.includes('正文内容 7'), 'drawer must render article 7');
});

test('Windows: step 4 unified label, click opens article id=3', async (t) => {
  const { window, calls } = setup(t, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', '/dashboard');
  await flush(); await flush();
  const row = window.document.querySelector('#step4');
  assert.strictEqual(row.querySelector('span').textContent, '查看本设备安装教程');
  row.querySelector('span').click();
  await flush(); await flush();
  assert.ok(calls.some(u => u.includes('knowledge/fetch?id=3')), 'step-4 click must fetch article 3, got: ' + calls.join(', '));
});

test('Knowledge page: device picker, first-use entry and terms badge by ID', async (t) => {
  const dom = new JSDOM('<!doctype html><html><body>'
    + '<div id="kb"><input placeholder="使用文档"><button>搜索</button></div>'
    + '<div class="list"><div class="item"><span>请遵守您所在国家的法律</span></div></div>'
    + '</body></html>', {
    url: 'https://panel.example/#/knowledge',
    runScripts: 'outside-only',
  });
  const { window } = dom;
  t.after(() => window.close());
  window.__SUZU_OPS__ = { version: 1, download_urls: {} };
  const calls = [];
  window.fetch = url => {
    calls.push(String(url));
    let data = {};
    if (String(url).includes('knowledge/fetch?language=')) {
      data = { '安装和使用': [{ id: 3, title: 'Windows 教程' }, { id: 5, title: '请遵守您所在国家的法律' }] };
    }
    const idMatch = /knowledge\/fetch\?id=(\d+)/.exec(String(url));
    if (idMatch) data = { id: Number(idMatch[1]), title: '文章' + idMatch[1], body: '正文内容 ' + idMatch[1] };
    return Promise.resolve({ ok: true, json: () => Promise.resolve({ data }) });
  };
  window.document.cookie = 'suzu_auth_session=tok-r1a1';
  window.eval(script);
  await flush(); await flush(); await flush();
  const toolbar = window.document.querySelector('#suzu-kb-toolbar');
  assert.ok(toolbar, 'knowledge page must gain the device picker toolbar');
  const labels = Array.from(toolbar.querySelectorAll('button')).map(b => b.textContent);
  assert.deepStrictEqual(labels, ['Windows', 'Mac', '安卓', 'iPhone', '第一次使用']);
  const badge = window.document.querySelector('.suzu-terms-badge');
  assert.ok(badge && badge.textContent === '条款', 'article id=5 row must carry the 条款 badge');
  Array.from(toolbar.querySelectorAll('button')).find(b => b.textContent === '安卓').click();
  await flush(); await flush();
  assert.ok(calls.some(u => u.includes('knowledge/fetch?id=7')), 'picker 安卓 must fetch article 7');
  const drawer = window.document.querySelector('#suzu-home-drawer');
  assert.ok(drawer && drawer.textContent.includes('正文内容 7'));
});

const FROZEN_URL_QR = [
  "11111110001001110110101111111",
  "10000010100100010110101000001",
  "10111010111000101001101011101",
  "10111010111100110111101011101",
  "10111010010101110111001011101",
  "10000010010001101100101000001",
  "11111110101010101010101111111",
  "00000000101111000000100000000",
  "10000010101010110100011001110",
  "10110101001000100111000110110",
  "01011011101100000110001110000",
  "10111001101010111000100111000",
  "01101110001001101000111100001",
  "10110101110111100111101110011",
  "00000111100101111100001001100",
  "00100101011101100010100100101",
  "11001111001100110100100001100",
  "10010000000110011111101110111",
  "11010011110101110001001011001",
  "10110000010110111000110010000",
  "10111110001000010101111110111",
  "00000000111111010000100011000",
  "11111110001101110101101011100",
  "10000010000011001001100010010",
  "10111010011101011001111111011",
  "10111010001111011111010001101",
  "10111010011101111000001111110",
  "10000010010111100010000011101",
  "11111110111011010101010011100"
];
