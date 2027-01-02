/*
 * jsdom walk-through for the step-12 download rework in
 * theme/suzu/assets/suzu-home.js (2026-12-17 ruling):
 *   - clicking step 2 (第二步：下载软件) opens the unified right-side
 *     download drawer for every platform (no direct download, no
 *     cross-platform manual selection row anywhere);
 *   - the drawer OPENS on the visitor's own platform:
 *     Android -> exactly one APK link, Windows -> exactly one exe
 *     link, macOS -> exactly two dmg links (Apple silicon + Intel),
 *     iOS -> tutorial guidance only, zero download items;
 *   - R1-A1 (guide revamp PLAN 4.1) supersedes the own-platform-only
 *     point of the step-12 ruling: a switcher at the top of the
 *     drawer lets the visitor view the other platforms' downloads
 *     and tutorials, every platform (Android included) has the
 *     tutorial button, and a QR code opens the knowledge page on a
 *     phone;
 *   - the old 手动选择下载 row (#suzu-dl-manual) is never rendered;
 *   - on Android (migration not needed) step 3 reads exactly
 *     在软件中登录本站账号即可使用.
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-home-download.dom.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

const STEPS = '<div id="steps">'
  + '<div class="row"><span>第一步：购买套餐</span><span>选择最适合您的计划</span></div>'
  + '<div class="row" id="step2"><span>第二步：下载软件</span><span>下载各设备客户端</span></div>'
  + '<div class="row" id="step3"><span>第三步：导入订阅</span><span>快速将节点导入对应客户端进行使用</span></div>'
  + '<div class="row"><span>第四步：查看教程</span><span>学习如何使用 用户中心</span></div>'
  + '</div>';

function setup(t, userAgent) {
  const dom = new JSDOM('<!doctype html><html><body>' + STEPS + '</body></html>', {
    url: 'https://panel.example/#/dashboard',
    runScripts: 'outside-only',
  });
  const { window } = dom;
  // jsdom's constructor userAgent option is not honoured by the
  // installed build (it reports its own default UA), so pin the UA
  // the script will read at load time directly on navigator.
  Object.defineProperty(window.navigator, 'userAgent', { value: userAgent, configurable: true });
  t.after(() => window.close());
  window.__SUZU_OPS__ = {
    version: 1,
    download_urls: {
      android: '/app/SuzuProxy.apk',
      windows: '/app/Clash.Verge_2.5.10_x64-setup.exe',
      macos: '/app/Clash.Verge_2.5.10_aarch64.dmg',
      macos_intel: '/app/Clash.Verge_2.5.10_x64.dmg',
      ios: null
    }
  };
  window.fetch = url => Promise.resolve({
    ok: true,
    json: () => Promise.resolve(String(url).includes('getSubscribe')
      ? { data: { token_migration: { needed: false } } }
      : { data: {} }),
  });
  // DB-02: session identity comes from the presence cookie.
  window.document.cookie = 'suzu_auth_session=tok-step12';
  window.eval(script);
  return window;
}

async function openDrawer(t, window) {
  await flush();
  assert.strictEqual(window.document.querySelector('#suzu-dl-manual'), null,
    'manual cross-platform selection row must never be rendered');
  assert.ok(!window.document.body.textContent.includes('手动选择下载'),
    'page must not contain 手动选择下载');
  window.document.querySelector('#step2 span').click();
  await flush();
  const drawer = window.document.querySelector('#suzu-home-drawer');
  assert.ok(drawer, 'step-2 click must open the download drawer');
  return drawer;
}

function downloadHrefs(drawer) {
  return Array.from(drawer.querySelectorAll('a[download]')).map(a => a.getAttribute('href'));
}

test('Android UA: drawer has exactly the APK link and nothing else downloadable', async (t) => {
  const window = setup(t, 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36');
  const drawer = await openDrawer(t, window);
  assert.deepStrictEqual(downloadHrefs(drawer), ['/app/SuzuProxy.apk']);
  assert.ok(!drawer.textContent.includes('.exe') && !drawer.textContent.includes('.dmg'));
  // R1-A1 P0: Android finally gets the tutorial button too.
  assert.ok(Array.from(drawer.querySelectorAll('button')).some(b => b.textContent === '查看图文教程'),
    'Android drawer must offer the tutorial button (article id=7)');
  // R1-A1: the phone QR block is present and encodes no subscription data.
  assert.ok(drawer.querySelector('.suzu-qr-svg'), 'drawer must render the knowledge-page QR code');
  // Step-3 wording (Android, migration not needed): exact new text.
  assert.strictEqual(window.document.querySelector('#step3 span').textContent,
    '在软件中登录本站账号即可使用');
});

test('Windows UA: drawer has exactly the exe link, third-party note, guide and tutorial button', async (t) => {
  const window = setup(t, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36');
  const drawer = await openDrawer(t, window);
  assert.deepStrictEqual(downloadHrefs(drawer), ['/app/Clash.Verge_2.5.10_x64-setup.exe']);
  assert.ok(drawer.textContent.includes('Clash Verge Rev 官方版（第三方软件，非本站开发）'));
  assert.ok(drawer.textContent.includes('第三步：导入订阅'));
  assert.ok(Array.from(drawer.querySelectorAll('button')).some(b => b.textContent === '查看图文教程'));
  assert.ok(!drawer.textContent.includes('.apk') && !drawer.textContent.includes('.dmg'));
});

test('macOS UA: drawer has exactly the two dmg links (aarch64 + Intel x64)', async (t) => {
  const window = setup(t, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0 Safari/537.36');
  const drawer = await openDrawer(t, window);
  assert.deepStrictEqual(downloadHrefs(drawer), [
    '/app/Clash.Verge_2.5.10_aarch64.dmg',
    '/app/Clash.Verge_2.5.10_x64.dmg'
  ]);
  assert.ok(!drawer.textContent.includes('.apk') && !drawer.textContent.includes('.exe'));
});

test('Drawer platform switcher: Windows visitor can view Android and iOS in place', async (t) => {
  const window = setup(t, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36');
  const drawer = await openDrawer(t, window);
  const switchTo = async label => {
    const btn = Array.from(drawer.querySelectorAll('.suzu-platform-btn')).find(b => b.textContent === label);
    assert.ok(btn, 'switcher must offer ' + label);
    btn.click();
    await flush();
  };
  await switchTo('安卓');
  assert.deepStrictEqual(downloadHrefs(drawer), ['/app/SuzuProxy.apk'],
    'switching to Android must show the APK download');
  await switchTo('iPhone');
  assert.deepStrictEqual(downloadHrefs(drawer), [], 'switching to iOS must show no downloads');
  assert.ok(drawer.textContent.includes('未上架中国大陆区 App Store'),
    'iOS view must state the mainland App Store fact plainly');
  await switchTo('Windows');
  assert.deepStrictEqual(downloadHrefs(drawer), ['/app/Clash.Verge_2.5.10_x64-setup.exe'],
    'switching back to Windows must restore the exe download');
});

test('iOS UA: drawer is tutorial guidance only, zero download items, zero links', async (t) => {
  const window = setup(t, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1');
  const drawer = await openDrawer(t, window);
  assert.deepStrictEqual(downloadHrefs(drawer), []);
  assert.strictEqual(drawer.querySelectorAll('.suzu-home-content a').length, 0,
    'iOS drawer must contain no links at all (no dead download_url)');
  assert.ok(drawer.textContent.includes('请按教程使用'));
  assert.ok(Array.from(drawer.querySelectorAll('button')).some(b => b.textContent === '查看图文教程'),
    'iOS drawer must offer the tutorial button (iPhone 使用方法)');
});
