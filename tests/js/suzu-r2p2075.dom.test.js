'use strict';

/* R2-P2-075 (audit T-02) regression tests:
 *   F-T-02-03 enterprise order interception must not be bypassed by
 *     non-string bodies (FormData via fetch and via XHR);
 *   F-T-02-04 a malformed-JSON order body must not throw inside the
 *     interceptor — the native order still goes out untouched;
 *   F-T-02-05 human-service classification follows the tracked
 *     state variable, not a live DOM checkbox that an SPA re-render
 *     can remove at submit time;
 *   F-T-02-10 submit() with the business card already removed must
 *     not latch the submitting flag forever;
 *   F-T-02-15 suzu-global only navigates to http(s) redirect URLs.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM, VirtualConsole } = require('jsdom');

const entScript = fs.readFileSync(
  path.join(__dirname, '../../theme/suzu/assets/suzu-enterprise.js'), 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 25));

function resp(payload) {
  return { status: 200, clone() { return this; }, json: async () => payload };
}

function defaultHandler(url) {
  const u = String(url);
  if (u.includes('/user/plan/fetch')) {
    return resp({ status: 'success', data: [
      { id: 7, machine_region_required: true },
      { id: 3, machine_region_required: false },
    ] });
  }
  if (u.includes('/user/business/machine-regions')) {
    return resp({ status: 'success', data: { regions: [{ code: 'jp', name: 'Japan' }] } });
  }
  if (u.includes('/user/business/status')) return resp({ status: 'success', data: {} });
  if (u.includes('/user/enterprise/lines')) return resp({ status: 'success', data: null });
  return resp({ status: 'success', data: {} });
}

function setupEnterprise(t, hash, handler) {
  const virtualConsole = new VirtualConsole(); // swallow jsdom listener errors
  const dom = new JSDOM('<!doctype html><html><body><div id="app"></div></body></html>', {
    url: 'https://panel.example/' + hash,
    runScripts: 'outside-only',
    virtualConsole,
  });
  const { window } = dom;
  t.after(() => window.close());
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'tok1', expire: Date.now() + 3600000 }));
  const calls = [];
  window.fetch = (input, init) => {
    const url = typeof input === 'string' ? input : input.url;
    calls.push({ url, input, init });
    return Promise.resolve((handler || defaultHandler)(url, input, init));
  };
  return { window, calls };
}

function loadEnterprise(window) {
  window.eval(entScript);
}

async function recordPlans(window) {
  await window.fetch('/api/v1/user/plan/fetch');
  await flush();
}

async function pickRegion(window) {
  await flush(); await flush();
  const radio = window.document.querySelector('input[name="suzu-region-choice"]');
  assert.ok(radio, 'region dialog radio must be offered');
  radio.checked = true;
  window.document.querySelector('#suzu-region-confirm').click();
  await flush();
}

test('F-T-02-03: fetch with a FormData order body is intercepted (machine_region injected)', async (t) => {
  const { window, calls } = setupEnterprise(t, '#/dashboard');
  loadEnterprise(window);
  await recordPlans(window);
  const fd = new window.FormData();
  fd.append('plan_id', '7');
  fd.append('period', 'monthly');
  const promise = window.fetch('/api/v1/user/order/save', { method: 'POST', body: fd });
  await pickRegion(window);
  await promise;
  const save = calls.filter(c => String(c.url).includes('/order/save')).pop();
  assert.ok(save, 'order/save must reach the native fetch');
  assert.ok(save.init.body instanceof window.FormData, 'body stays FormData');
  assert.equal(save.init.body.get('machine_region'), 'jp');
  assert.equal(save.init.body.get('plan_id'), '7');
});

test('F-T-02-03: fetch with a URLSearchParams order body is intercepted', async (t) => {
  const { window, calls } = setupEnterprise(t, '#/dashboard');
  loadEnterprise(window);
  await recordPlans(window);
  const body = new window.URLSearchParams({ plan_id: '7', period: 'monthly' });
  const promise = window.fetch('/api/v1/user/order/save', { method: 'POST', body });
  await pickRegion(window);
  await promise;
  const save = calls.filter(c => String(c.url).includes('/order/save')).pop();
  assert.ok(save, 'order/save must reach the native fetch');
  assert.ok(save.init.body instanceof window.URLSearchParams, 'body stays URLSearchParams');
  assert.equal(save.init.body.get('machine_region'), 'jp');
});

test('F-T-02-03: XHR with a FormData order body is intercepted', async (t) => {
  const { window } = setupEnterprise(t, '#/dashboard');
  const xhrCalls = [];
  window.XMLHttpRequest.prototype.open = function (method, url) {
    this.__url = url;
    Object.defineProperty(this, 'readyState', { value: 1, configurable: true });
  };
  window.XMLHttpRequest.prototype.send = function (body) {
    xhrCalls.push({ url: this.__url, body });
  };
  window.XMLHttpRequest.prototype.abort = function () {};
  loadEnterprise(window);
  await recordPlans(window);
  const fd = new window.FormData();
  fd.append('plan_id', '7');
  fd.append('period', 'monthly');
  const xhr = new window.XMLHttpRequest();
  xhr.open('POST', '/api/v1/user/order/save');
  xhr.send(fd);
  await pickRegion(window);
  await flush();
  assert.equal(xhrCalls.length, 1, 'native send must run exactly once');
  assert.ok(xhrCalls[0].body instanceof window.FormData, 'body stays FormData');
  assert.equal(xhrCalls[0].body.get('machine_region'), 'jp');
});

async function setupHumanService(t) {
  const ctx = setupEnterprise(t, '#/plan/3');
  loadEnterprise(ctx.window);
  await flush();
  const row = ctx.window.document.getElementById('suzu-human-service');
  assert.ok(row, 'human-service row must be rendered on /plan/3');
  const checkbox = row.querySelector('input');
  checkbox.checked = true;
  ctx.window.dispatchEvent(new ctx.window.Event('change'));
  await flush();
  return ctx;
}

test('F-T-02-05: order is marked human_service from state even after the checkbox row is removed', async (t) => {
  const { window, calls } = await setupHumanService(t);
  const row = window.document.getElementById('suzu-human-service');
  row.remove(); // SPA re-render at submit time; no await before the order fires
  await window.fetch('/api/v1/user/order/save', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ plan_id: 3, period: 'monthly' }),
  });
  const save = calls.filter(c => String(c.url).includes('/order/save')).pop();
  assert.ok(save, 'order/save must reach the native fetch');
  assert.equal(JSON.parse(save.init.body).human_service, true);
});

test('F-T-02-04: malformed-JSON order body does not throw; native order goes out untouched', async (t) => {
  const { window, calls } = await setupHumanService(t);
  const body = '{bad&plan_id=3&period=monthly';
  await window.fetch('/api/v1/user/order/save', { method: 'POST', body });
  const save = calls.filter(c => String(c.url).includes('/order/save')).pop();
  assert.ok(save, 'order/save must reach the native fetch');
  assert.equal(save.init.body, body, 'body must be passed through byte-identical');
});

test('F-T-02-10: submit() with the card removed does not latch the submitting flag', async (t) => {
  const handler = (url) => {
    const u = String(url);
    if (u.includes('/user/business/status')) {
      return resp({ status: 'success', data: { has_business: true, can_rotate: true, machine: null } });
    }
    return defaultHandler(url);
  };
  const { window, calls } = setupEnterprise(t, '#/dashboard', handler);
  loadEnterprise(window);
  await flush(); await flush(); await flush();
  const card = window.document.getElementById('suzu-biz-card');
  assert.ok(card, 'business card must be rendered');
  const rotate = card.querySelector('#suzu-biz-rotate');
  assert.ok(rotate, 'rotate button must exist');
  card.remove();
  rotate.click(); // detached click: submit() runs with no card in the document
  await flush(); await flush();
  const card2 = window.document.getElementById('suzu-biz-card');
  assert.ok(card2, 'business card must be re-rendered by sync');
  card2.querySelector('#suzu-biz-rotate').click();
  await flush(); await flush();
  assert.ok(calls.some(c => String(c.url).includes('/user/business/rotate-port')),
    'a later submit must still reach the API (submitting flag must not stay latched)');
});

test('F-T-02-15: isSafeRedirectUrl only allows http(s) URLs with a host', () => {
  const mod = require(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'));
  assert.equal(typeof mod.isSafeRedirectUrl, 'function');
  assert.equal(mod.isSafeRedirectUrl('https://global.suzu.party/?ticket=T1'), true);
  assert.equal(mod.isSafeRedirectUrl('http://example.com/x'), true);
  assert.equal(mod.isSafeRedirectUrl('javascript:alert(1)'), false);
  assert.equal(mod.isSafeRedirectUrl('data:text/html;base64,PHNjcmlwdD4='), false);
  assert.equal(mod.isSafeRedirectUrl('//evil.example/phish'), false);
  assert.equal(mod.isSafeRedirectUrl('ftp://example.com/x'), false);
  assert.equal(mod.isSafeRedirectUrl(''), false);
  assert.equal(mod.isSafeRedirectUrl(null), false);
});
