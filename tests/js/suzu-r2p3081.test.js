'use strict';

/* R2-P3-081 (audit T-02) regression tests:
 * enterprise: F-01 fingerprint comment, F-06 region-dialog queueing,
 *   F-07 focus trap, F-08 esc() single quote, F-09 period-note cleanup,
 *   F-11 no forged readyState, F-12 pending XHR send must not throw,
 *   F-13 observer coalescing (structural);
 * global: F-16 no-token feedback, F-17 fingerprint comments,
 *   F-18 clone strips inline handlers, F-19 selected-state stripping
 *   limited to the menu surface, F-20 observer coalescing (structural);
 * home: F-27 androidImport click action, F-28 step-2 gate follows
 *   platformChoices, F-29 per-token caches cleared on token change
 *   (structural), F-30 step-2 poll lifecycle, F-31 observer coalescing
 *   (structural), F-32 fingerprint comments;
 * css: F-21 drawer z-index, F-22 dark scheme, F-23 focus-visible.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM, VirtualConsole } = require('jsdom');

const root = path.join(__dirname, '..', '..');
const entScript = fs.readFileSync(path.join(root, 'theme/suzu/assets/suzu-enterprise.js'), 'utf8');
const globalScript = fs.readFileSync(path.join(root, 'theme/suzu/assets/suzu-global.js'), 'utf8');
const homeScript = fs.readFileSync(path.join(root, 'theme/suzu/assets/suzu-home.js'), 'utf8');
const homeCss = fs.readFileSync(path.join(root, 'theme/suzu/assets/suzu-home.css'), 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 25));

/* ---------------- enterprise ---------------- */

function resp(payload) {
  return { status: 200, clone() { return this; }, json: async () => payload };
}

function entHandler(url) {
  const u = String(url);
  if (u.includes('/user/plan/fetch')) {
    return resp({ status: 'success', data: [
      { id: 7, machine_region_required: true },
      { id: 8, machine_region_required: true },
      { id: 3, machine_region_required: false },
    ] });
  }
  if (u.includes('/user/business/machine-regions')) {
    return resp({ status: 'success', data: { regions: [{ code: "j'p", name: "Ja'pan" }] } });
  }
  if (u.includes('/user/business/status')) return resp({ status: 'success', data: {} });
  if (u.includes('/user/enterprise/lines')) return resp({ status: 'success', data: null });
  return resp({ status: 'success', data: {} });
}

function setupEnterprise(t, hash) {
  const virtualConsole = new VirtualConsole();
  const dom = new JSDOM('<!doctype html><html><body><div id="app"></div></body></html>', {
    url: 'https://panel.example/' + hash,
    runScripts: 'outside-only',
    virtualConsole,
  });
  const { window } = dom;
  t.after(() => new Promise(r => setTimeout(() => { window.close(); r(); }, 60)));
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'tok1', expire: Date.now() + 3600000 }));
  const calls = [];
  window.fetch = (input, init) => {
    const url = typeof input === 'string' ? input : input.url;
    calls.push({ url, input, init });
    return Promise.resolve(entHandler(url));
  };
  return { window, calls };
}

async function recordPlans(window) {
  await window.fetch('/api/v1/user/plan/fetch');
  await flush();
}

test('F-T-02-01: enterprise header carries no upstream product name', () => {
  assert.ok(!/Xboard/i.test(entScript.split('\n')[0]), 'first line must not name the upstream product');
});

test('F-T-02-08: esc() escapes single quotes in region dialog markup', async (t) => {
  const { window } = setupEnterprise(t, '#/dashboard');
  // Capture the raw markup handed to innerHTML: after parsing, a
  // browser serialises a text/attribute apostrophe back to a raw
  // quote, so the escape is only observable pre-parse.
  const desc = Object.getOwnPropertyDescriptor(window.Element.prototype, 'innerHTML');
  let captured = '';
  Object.defineProperty(window.Element.prototype, 'innerHTML', {
    configurable: true,
    get() { return desc.get.call(this); },
    set(v) { captured += String(v); return desc.set.call(this, v); },
  });
  t.after(() => Object.defineProperty(window.Element.prototype, 'innerHTML', desc));
  window.eval(entScript);
  await recordPlans(window);
  const promise = window.fetch('/api/v1/user/order/save', {
    method: 'POST', body: JSON.stringify({ plan_id: 7, period: 'monthly' }),
  });
  await flush(); await flush();
  const dialog = window.document.querySelector('#suzu-region-step');
  assert.ok(dialog, 'region dialog must be offered');
  assert.ok(captured.includes('j&#39;p') && captured.includes('Ja&#39;pan'),
    'single quotes must be escaped in dialog markup');
  window.document.querySelector('#suzu-region-back').click();
  await promise.catch(() => {});
});

test('F-T-02-06: a second machine order queues behind the open region dialog instead of being cancelled', async (t) => {
  const { window, calls } = setupEnterprise(t, '#/dashboard');
  window.eval(entScript);
  await recordPlans(window);
  const p1 = window.fetch('/api/v1/user/order/save', {
    method: 'POST', body: JSON.stringify({ plan_id: 7, period: 'monthly' }),
  });
  await flush(); await flush();
  assert.ok(window.document.querySelector('#suzu-region-step'), 'first dialog open');
  const p2 = window.fetch('/api/v1/user/order/save', {
    method: 'POST', body: JSON.stringify({ plan_id: 8, period: 'monthly' }),
  });
  await flush();
  let radio = window.document.querySelector('input[name="suzu-region-choice"]');
  radio.checked = true;
  window.document.querySelector('#suzu-region-confirm').click();
  await flush(); await flush();
  assert.ok(window.document.querySelector('#suzu-region-step'),
    'second order must get its own dialog after the first settles');
  radio = window.document.querySelector('input[name="suzu-region-choice"]');
  radio.checked = true;
  window.document.querySelector('#suzu-region-confirm').click();
  const [r1, r2] = await Promise.all([p1, p2]);
  assert.notEqual(r2 && r2.status, 422, 'second order must not be resolved as a cancellation');
  const saves = calls.filter(c => String(c.url).includes('/order/save'));
  assert.equal(saves.length, 2, 'both orders must reach the native fetch');
});

test('F-T-02-07: Tab is trapped inside the region dialog', async (t) => {
  const { window } = setupEnterprise(t, '#/dashboard');
  window.eval(entScript);
  await recordPlans(window);
  const promise = window.fetch('/api/v1/user/order/save', {
    method: 'POST', body: JSON.stringify({ plan_id: 7, period: 'monthly' }),
  });
  await flush(); await flush();
  const back = window.document.querySelector('#suzu-region-back');
  back.focus();
  assert.equal(window.document.activeElement, back);
  window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
  const first = window.document.querySelector('input[name="suzu-region-choice"]');
  assert.equal(window.document.activeElement, first, 'Tab on the last control must wrap to the first');
  window.document.querySelector('#suzu-region-back').click();
  await promise.catch(() => {});
});

test('F-T-02-11/F-T-02-12: XHR send while an order is pending neither throws nor forges readyState', async (t) => {
  const { window } = setupEnterprise(t, '#/dashboard');
  const nativeSends = [];
  class FakeXHR extends window.EventTarget {
    open() {}
    send(body) { nativeSends.push(body); }
    abort() {}
  }
  FakeXHR.UNSENT = 0;
  FakeXHR.prototype.readyState = 1;
  window.XMLHttpRequest = FakeXHR;
  window.eval(entScript);
  await recordPlans(window);
  const xhr = new window.XMLHttpRequest();
  xhr.open('POST', '/api/v1/user/order/save');
  const body = JSON.stringify({ plan_id: 7, period: 'monthly' });
  xhr.send(body);
  await flush();
  assert.doesNotThrow(() => xhr.send(body), 'second send must not throw synchronously');
  assert.equal(Object.prototype.hasOwnProperty.call(xhr, 'readyState'), false,
    'readyState must stay the native (prototype) value, never a forged own property');
});

test('F-T-02-09: period notes are removed when leaving the plan page', async (t) => {
  const { window } = setupEnterprise(t, '#/plan/3');
  window.document.querySelector('#app').innerHTML =
    '<div><div class="opt"><span>年付</span></div><div class="opt"><span>半年付</span></div></div>';
  window.eval(entScript);
  await flush();
  assert.ok(window.document.querySelectorAll('.suzu-period-note').length >= 1,
    'notes are rendered on the plan page');
  window.location.hash = '#/dashboard';
  window.dispatchEvent(new window.Event('hashchange'));
  await flush();
  assert.equal(window.document.querySelectorAll('.suzu-period-note').length, 0,
    'stale period notes must be cleaned up on route change');
});

test('F-T-02-13 (structural): enterprise MutationObserver is coalesced', () => {
  assert.ok(/new MutationObserver\(scheduleSync\)/.test(entScript),
    'observer must route through the coalescing scheduler');
});

/* ---------------- global ---------------- */

const MENU = '<div class="n-menu"><div class="n-menu-item">'
  + '<div class="n-menu-item-content n-menu-item-content--selected">'
  + '<span class="n-menu-item-content-header">流量明细</span>'
  + '<span class="deep active" onclick="return originalAction()" data-route="/traffic">x</span>'
  + '</div></div></div>';

function setupGlobal(t, withToken) {
  const virtualConsole = new VirtualConsole();
  const dom = new JSDOM('<!doctype html><html><body>' + MENU + '</body></html>', {
    url: 'https://panel.example/#/dashboard',
    runScripts: 'outside-only',
    virtualConsole,
  });
  const { window } = dom;
  t.after(() => new Promise(r => setTimeout(() => { window.close(); r(); }, 60)));
  if (withToken) {
    window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
      JSON.stringify({ value: 'tok1', expire: Date.now() + 3600000 }));
  }
  window.fetch = () => Promise.resolve({ status: 200, json: async () => ({ status: 'success', data: {} }) });
  const warnings = [];
  window.$message = { warning: m => warnings.push(m) };
  window.eval(globalScript);
  return { window, warnings };
}

test('F-T-02-16: clicking the global entry without a session gives feedback', async (t) => {
  const { window, warnings } = setupGlobal(t, false);
  await flush();
  const entry = window.document.querySelector('[data-suzu-global-entry]');
  assert.ok(entry, 'entry must be built');
  entry.querySelector('.n-menu-item-content')
    .dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  assert.ok(warnings.length >= 1, 'a no-token click must tell the user to log in first');
});

test('F-T-02-18: the clone carries no inline handlers or routing data attributes', async (t) => {
  const { window } = setupGlobal(t, true);
  await flush();
  const entry = window.document.querySelector('[data-suzu-global-entry]');
  assert.ok(entry, 'entry must be built');
  const all = [entry, ...entry.querySelectorAll('*')];
  for (const el of all) {
    if (!el.getAttributeNames) continue;
    for (const name of el.getAttributeNames()) {
      assert.ok(!/^on/i.test(name), 'inline handler attribute must be stripped: ' + name);
      assert.notEqual(name, 'data-route', 'routing data attributes must be stripped');
    }
  }
});

test('F-T-02-19: bare active/selected classes survive on non-menu descendants of the clone', async (t) => {
  const { window } = setupGlobal(t, true);
  await flush();
  const entry = window.document.querySelector('[data-suzu-global-entry]');
  assert.ok(entry, 'entry must be built');
  const deep = entry.querySelector('.deep');
  assert.ok(deep, 'descendant fixture must be cloned');
  assert.ok(deep.classList.contains('active'),
    'unrelated active class on a deep descendant must not be stripped');
  assert.ok(!/--(selected|child-active|parent-active)/.test(entry.outerHTML),
    'Naive selected-state modifiers must still be stripped');
});

test('F-T-02-17: global header carries no internal codenames or relay internals', () => {
  assert.ok(!/GLOBAL-ENTRY|M-08|browser-api/.test(globalScript),
    'public asset must not expose internal codenames/architecture');
});

test('F-T-02-20 (structural): global MutationObserver is coalesced', () => {
  assert.ok(/new MutationObserver\(scheduleEnsure\)/.test(globalScript),
    'observer must route through the coalescing scheduler');
});

/* ---------------- home ---------------- */

const STEPS = '<div id="steps">'
  + '<div class="row"><span>第一步：购买套餐</span><span>选择最适合您的计划</span></div>'
  + '<div class="row" id="step2"><span>第二步：下载软件</span><span>下载各设备客户端</span></div>'
  + '<div class="row" id="step3"><span>第三步：导入订阅</span><span>快速将节点导入对应客户端进行使用</span></div>'
  + '<div class="row"><span>第四步：查看教程</span><span>学习如何使用 用户中心</span></div>'
  + '</div>';

function setupHome(t, opts) {
  const virtualConsole = new VirtualConsole();
  const dom = new JSDOM('<!doctype html><html><body><div id="app">' + STEPS + '</div></body></html>', {
    url: 'https://panel.example/#/dashboard',
    runScripts: 'outside-only',
    virtualConsole,
  });
  const { window } = dom;
  t.after(() => new Promise(r => setTimeout(() => { window.close(); r(); }, 60)));
  Object.defineProperty(window.navigator, 'userAgent', { value: opts.ua, configurable: true });
  window.__SUZU_OPS__ = { download_urls: opts.downloads || {} };
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'tok1', expire: Date.now() + 3600000 }));
  window.fetch = (input) => {
    const u = String(typeof input === 'string' ? input : input.url);
    if (u.includes('/user/getSubscribe')) {
      return Promise.resolve({ ok: true, json: async () => ({ data: { token_migration: { needed: false } } }) });
    }
    return Promise.resolve({ ok: true, json: async () => ({ data: {} }) });
  };
  window.eval(homeScript);
  return { window };
}

test('F-T-02-28: step-2 click opens the drawer when only the Intel mac build is configured', async (t) => {
  const { window } = setupHome(t, {
    ua: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Safari/605.1.15',
    downloads: { macos_intel: 'https://example.com/mac-intel.dmg' },
  });
  await flush();
  window.document.querySelector('#step2 span')
    .dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  const drawer = window.document.querySelector('#suzu-home-drawer');
  assert.ok(drawer, 'download drawer must open');
  assert.ok(drawer.innerHTML.includes('mac-intel.dmg'), 'the Intel build must be offered');
});

test('F-T-02-27: android step-3 click produces an action, not a silent swallow', async (t) => {
  const { window } = setupHome(t, {
    ua: 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
    downloads: { android: '/app/SuzuProxy.apk' },
  });
  await flush(); await flush();
  window.document.querySelector('#step3 span')
    .dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  const drawer = window.document.querySelector('#suzu-home-drawer');
  assert.ok(drawer, 'clicking step 3 on Android must open the import guidance');
  assert.ok(drawer.textContent.includes('登录本站账号'), 'guidance text must be shown');
});

test('F-T-02-30: the step-2 poll dies when the user leaves the knowledge page', async (t) => {
  const { window } = setupHome(t, {
    ua: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36',
    downloads: {},
  });
  await flush();
  let jumped = 0;
  window.suzuOpenDownload();
  window.location.hash = '#/dashboard';
  window.dispatchEvent(new window.Event('hashchange'));
  window.jump = () => { jumped++; };
  await new Promise(resolve => setTimeout(resolve, 400));
  assert.equal(jumped, 0, 'a stale poll must never call another page\'s jump helper');
});

test('F-T-02-29 (structural): token change clears the per-token caches', () => {
  const block = /if \(tokenChanged\) \{[\s\S]*?\n    \}/.exec(homeScript);
  assert.ok(block, 'tokenChanged block must exist');
  assert.ok(/infoByToken\.clear\(\)/.test(block[0]) && /migByToken\.clear\(\)/.test(block[0]),
    'both per-token caches must be cleared on token change');
});

test('F-T-02-31 (structural): home MutationObserver is coalesced', () => {
  assert.ok(/new MutationObserver\(scheduleSync\)/.test(homeScript),
    'observer must route through the coalescing scheduler');
});

test('F-T-02-32: home source carries no internal codenames', () => {
  assert.ok(!/M-\d|BRC Phase|A4-3|suzu-subreset/.test(homeScript),
    'public asset must not expose internal codenames or sibling asset names');
});

/* ---------------- css ---------------- */

test('F-T-02-21/22/23: drawer layering, dark scheme and visible focus', () => {
  const z = /\.suzu-home-drawer\s*\{[^}]*z-index:\s*(\d+)/.exec(homeCss);
  assert.ok(z, 'drawer z-index must be declared');
  assert.ok(Number(z[1]) <= 10000, 'drawer z-index must stay in a normal layering range');
  assert.ok(/@media \(prefers-color-scheme: dark\)/.test(homeCss),
    'panel colours must follow a dark colour scheme');
  assert.ok(/\.suzu-home-close:focus-visible/.test(homeCss)
    && /\.suzu-dl-btn:focus-visible/.test(homeCss),
    'close and download buttons must have a visible focus style');
});
