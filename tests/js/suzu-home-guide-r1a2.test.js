/*
 * R1-A2 (guide revamp, PLAN 4.1 / 4.2 / 4.3) tests for suzu-home.js:
 *   - entitlementState(): the six-state judgement table, decided
 *     from plan_id + expired_at + traffic fields together (never
 *     from the created_at+2h heuristic alone, never from a failed
 *     load);
 *   - DOM: first-screen CTA bar, step-1 wording and the countdown
 *     line render per state; the load-failure state shows
 *     "temporarily unconfirmed" + retry and never "buy a plan";
 *   - CSS: the countdown line and CTA bar stack vertically on
 *     narrow screens.
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-home-guide-r1a2.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const scriptPath = path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.js');
const cssPath = path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-home.css');
const script = fs.readFileSync(scriptPath, 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 25));

const NOW = 1800000000; // fixed reference second for the pure table
const H = 3600;

test('entitlementState: six-state judgement table', () => {
  globalThis.__SUZU_OPS__ = { download_urls: {} };
  delete require.cache[scriptPath];
  const { entitlementState } = require(scriptPath);
  // (6) load failure wins over everything, even over a null plan.
  assert.deepStrictEqual(entitlementState(null, NOW, true), { kind: 'error' });
  assert.deepStrictEqual(entitlementState({ plan_id: null, created_at: NOW }, NOW, true), { kind: 'error' });
  // pending: nothing usable yet.
  assert.deepStrictEqual(entitlementState(null, NOW, false), { kind: 'pending' });
  assert.deepStrictEqual(entitlementState({}, NOW, false), { kind: 'pending' });
  // (1) registered, no plan ever granted.
  assert.deepStrictEqual(
    entitlementState({ plan_id: null, created_at: NOW - H, expired_at: null, transfer_enable: 10485760, u: 0, d: 0 }, NOW, false),
    { kind: 'ungranted' });
  // (2) trial active with traffic left.
  assert.deepStrictEqual(
    entitlementState({ plan_id: 4, created_at: NOW - 600, expired_at: NOW - 600 + 2 * H, transfer_enable: 1000000, u: 10, d: 5 }, NOW, false),
    { kind: 'trial', remain: 6600 });
  // (3) trial not yet expired but traffic exhausted (u+d >= quota).
  assert.deepStrictEqual(
    entitlementState({ plan_id: 4, created_at: NOW - 600, expired_at: NOW - 600 + 2 * H, transfer_enable: 1000, u: 900, d: 100 }, NOW, false),
    { kind: 'exhausted', remain: 6600 });
  // (4) trial ended.
  assert.deepStrictEqual(
    entitlementState({ plan_id: 4, created_at: NOW - 3 * H, expired_at: NOW - H, transfer_enable: 1000000, u: 0, d: 0 }, NOW, false),
    { kind: 'ended', trial: true });
  // (5) paid active: a 30-day plan whose created_at+2h is long past
  // must NOT be misread as an ended trial (the legacy heuristic's
  // blind spot), and a lifetime plan (no expiry) is paid too.
  assert.deepStrictEqual(
    entitlementState({ plan_id: 3, created_at: NOW - 10 * 24 * H, expired_at: NOW + 20 * 24 * H, transfer_enable: 1000000, u: 0, d: 0 }, NOW, false),
    { kind: 'paid', remain: 20 * 24 * H, exhausted: false });
  assert.deepStrictEqual(
    entitlementState({ plan_id: 3, created_at: NOW - 10 * 24 * H, expired_at: null, transfer_enable: 1000000, u: 0, d: 0 }, NOW, false),
    { kind: 'paid', remain: null, exhausted: false });
  // paid ended is the ended state with trial:false.
  assert.deepStrictEqual(
    entitlementState({ plan_id: 3, created_at: NOW - 40 * 24 * H, expired_at: NOW - 10 * 24 * H, transfer_enable: 1000000, u: 0, d: 0 }, NOW, false),
    { kind: 'ended', trial: false });
  // traffic fields missing: exhaustion is undecidable, so an active
  // trial stays 'trial' instead of guessing 'exhausted'.
  assert.deepStrictEqual(
    entitlementState({ plan_id: 4, created_at: NOW - 600, expired_at: NOW - 600 + 2 * H }, NOW, false),
    { kind: 'trial', remain: 6600 });
  delete globalThis.__SUZU_OPS__;
});

test('CSS: countdown line and CTA bar stack on narrow screens', () => {
  const css = fs.readFileSync(cssPath, 'utf8');
  const media = /@media \(max-width: 640px\) \{[^}]*\.suzu-trial-line[^}]*flex-direction: column/s;
  assert.ok(media.test(css), 'narrow-screen stacking rule for the trial line is required');
  assert.ok(css.includes('.suzu-cta-bar'), 'CTA bar styles are required');
});

const STEPS = '<div id="steps">'
  + '<div class="row" id="step1"><span>第一步：购买套餐</span><span>选择最适合您的计划</span></div>'
  + '<div class="row" id="step2"><span>第二步：下载软件</span><span>下载各设备客户端</span></div>'
  + '<div class="row" id="step3"><span>第三步：导入订阅</span><span>快速将节点导入对应客户端进行使用</span></div>'
  + '<div class="row" id="step4"><span>第四步：查看教程</span><span>学习如何使用 用户中心</span></div>'
  + '</div>';

function setup(t, userAgent, infoFixture) {
  const dom = new JSDOM('<!doctype html><html><body>' + STEPS + '</body></html>', {
    url: 'https://panel.example/#/dashboard',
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
    const u = String(url);
    if (u.includes('/user/info')) {
      if (infoFixture === 'FAIL') return Promise.reject(new Error('network down'));
      return Promise.resolve({ ok: true, json: () => Promise.resolve({ data: infoFixture }) });
    }
    let data = {};
    if (u.includes('getSubscribe')) data = { token_migration: { needed: false } };
    const idMatch = /knowledge\/fetch\?id=(\d+)/.exec(u);
    if (idMatch) data = { id: Number(idMatch[1]), title: '文章' + idMatch[1], body: '正文内容 ' + idMatch[1] };
    return Promise.resolve({ ok: true, json: () => Promise.resolve({ data }) });
  };
  window.document.cookie = 'suzu_auth_session=tok-r1a2';
  window.eval(script);
  return { window, calls };
}

const WIN_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';
const ANDROID_UA = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';
const nowSec = () => Math.floor(Date.now() / 1000);

function trialInfo(overrides) {
  const created = nowSec() - 600;
  return Object.assign({
    plan_id: 4, created_at: created, expired_at: created + 7200,
    transfer_enable: 1073741824, u: 0, d: 0,
  }, overrides || {});
}

test('DOM state 2 (trial): CTA with live remaining, countdown line links this platform tutorial', async (t) => {
  const { window, calls } = setup(t, WIN_UA, trialInfo());
  await flush(); await flush();
  const doc = window.document;
  const bar = doc.querySelector('#suzu-cta-bar');
  assert.ok(bar, 'CTA bar must exist');
  assert.ok(bar.textContent.includes('试用已开通，先把设备连接起来'));
  assert.ok(/试用剩余 \d{2}:\d{2}:\d{2}/.test(bar.textContent), 'CTA shows live remaining: ' + bar.textContent);
  assert.ok(bar.textContent.includes('开始安装（Windows）'));
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line, 'countdown line must exist');
  assert.ok(/试用剩余 \d{2}:\d{2}:\d{2}｜还没连接？/.test(line.textContent), 'PLAN 4.3 active line: ' + line.textContent);
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：试用已开通');
  Array.from(line.querySelectorAll('button')).find(b => b.textContent === '查看本设备教程').click();
  await flush(); await flush();
  assert.ok(calls.some(u => u.includes('knowledge/fetch?id=3')), 'line tutorial entry must fetch article 3, got: ' + calls.join(', '));
});

test('DOM state 3 (exhausted): line names the traffic state, offers tutorial and plan', async (t) => {
  const { window } = setup(t, ANDROID_UA, trialInfo({ transfer_enable: 1000, u: 1000, d: 0 }));
  await flush(); await flush();
  const doc = window.document;
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line && line.textContent.includes('流量已用尽'), 'line: ' + (line && line.textContent));
  assert.ok(line.textContent.includes('查看本设备教程'));
  const plan = Array.from(line.querySelectorAll('a')).find(a => a.textContent === '选择套餐');
  assert.ok(plan && plan.getAttribute('href') === '#/plan');
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：试用流量已用尽');
  const bar = doc.querySelector('#suzu-cta-bar');
  assert.ok(bar && bar.textContent.includes('试用流量已用尽'));
});

test('DOM state 4 (ended): PLAN 4.3 ended line, tutorial still reachable', async (t) => {
  const created = nowSec() - 8000;
  const { window } = setup(t, WIN_UA, trialInfo({ created_at: created, expired_at: created + 7200 }));
  await flush(); await flush();
  const doc = window.document;
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line && line.textContent.includes('试用已结束｜'), 'line: ' + (line && line.textContent));
  assert.ok(line.textContent.includes('查看安装教程'));
  assert.ok(Array.from(line.querySelectorAll('a')).some(a => a.textContent === '选择套餐'));
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：试用已结束');
});

test('DOM state 5 (paid): CTA is start-install for a new device, step 1 says plan active', async (t) => {
  const created = nowSec() - 10 * 86400;
  const { window } = setup(t, WIN_UA, {
    plan_id: 3, created_at: created, expired_at: created + 30 * 86400,
    transfer_enable: 214748364800, u: 0, d: 0,
  });
  await flush(); await flush();
  const doc = window.document;
  const bar = doc.querySelector('#suzu-cta-bar');
  assert.ok(bar && bar.textContent.includes('开始安装（Windows）'), 'bar: ' + (bar && bar.textContent));
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：套餐有效');
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line && line.textContent.includes('套餐有效'));
});

test('DOM state 1 (ungranted): pending-confirmation wording plus a support entry, no buy wording in step 1', async (t) => {
  const { window, calls } = setup(t, WIN_UA, {
    plan_id: null, created_at: nowSec() - 3600, expired_at: null,
    transfer_enable: 10485760, u: 0, d: 0,
  });
  await flush(); await flush();
  const doc = window.document;
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line && line.textContent.includes('试用权益待确认'), 'line: ' + (line && line.textContent));
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：试用待确认');
  Array.from(line.querySelectorAll('button')).find(b => b.textContent === '查看常见问题').click();
  await flush(); await flush();
  assert.ok(calls.some(u => u.includes('knowledge/fetch?id=4')), 'support entry must fetch FAQ article 4, got: ' + calls.join(', '));
});

test('DOM state 6 (load failure): unconfirmed + retry, and never rendered as unpurchased', async (t) => {
  const { window } = setup(t, WIN_UA, 'FAIL');
  await flush(); await flush(); await flush();
  const doc = window.document;
  const line = doc.querySelector('#suzu-trial-line');
  assert.ok(line && line.textContent.includes('暂时无法确认'), 'line: ' + (line && line.textContent));
  assert.ok(Array.from(line.querySelectorAll('button')).some(b => b.textContent === '重试'), 'retry button required');
  assert.ok(!doc.body.textContent.includes('购买套餐'), 'error state must not show buy-a-plan wording anywhere');
  assert.strictEqual(doc.querySelector('#step1 span').textContent, '第一步：权益状态确认中');
});
