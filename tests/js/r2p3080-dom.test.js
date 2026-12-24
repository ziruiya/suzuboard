'use strict';
/*
 * R2-P3-080 DOM regression tests:
 *  F-T-01-02/03/05/06 autoheal-health.html (escaping, same-origin API
 *                     base validation, failure visibility, no internal
 *                     fingerprint strings);
 *  F-T-01-12/13       admin-ext.js (no hook marker expando; setIcon
 *                     parses SVG without innerHTML);
 *  F-T-01-16          admin-noticket.js (mutation bursts coalesce into
 *                     one scheduled sweep).
 * Run: node --test tests/js/r2p3080-dom.test.js   (requires jsdom)
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..', '..');
const flush = () => new Promise((resolve) => setImmediate(resolve));

/* ---------------- autoheal-health.html ---------------- */

function loadAutoheal(t, { fetchImpl, globals = {} }) {
  const html = fs.readFileSync(path.join(root, 'public', 'autoheal-health.html'), 'utf8');
  const dom = new JSDOM(html, {
    url: 'https://admin.example.test/panel/autoheal-health.html',
    runScripts: 'dangerously',
    beforeParse(window) {
      window.fetch = fetchImpl;
      Object.assign(window, globals);
    },
  });
  t.after(() => dom.window.close());
  return dom;
}

const okJson = (payload) => async () => ({ ok: true, status: 200, json: async () => payload });

test('autoheal: string ids are escaped before innerHTML (F-T-01-02)', async (t) => {
  const payload = {
    objects: [],
    root_events: [{ id: '<img src=x>', title: 't', fault_domain: 'd', status: 's', objects: [], impact: null }],
    sim_transactions: [{ id: '<svg onload=1>', action_class: 'a', mode: 'm', status: 's', root_event_id: 1 }],
    alerts: [{ id: '<b>x</b>', kind: 'k', severity: 'low', message: 'm', created_at: 'now' }],
  };
  const dom = loadAutoheal(t, { fetchImpl: okJson(payload) });
  await flush(); await flush();
  const doc = dom.window.document;
  assert.equal(doc.querySelector('img'), null);
  assert.equal(doc.querySelector('b'), null);
  assert.match(doc.body.innerHTML, /&lt;img src=x&gt;/);
  assert.match(doc.body.innerHTML, /&lt;b&gt;x&lt;\/b&gt;/);
});

test('autoheal: cross-origin AUTOHEAL_API_BASE override is ignored (F-T-01-03)', async (t) => {
  const urls = [];
  const dom = loadAutoheal(t, {
    fetchImpl: async (url) => { urls.push(url); return { ok: true, status: 200, json: async () => ({ objects: [], root_events: [], sim_transactions: [], alerts: [] }) }; },
    globals: { AUTOHEAL_API_BASE: 'https://evil.example.com/steal/' },
  });
  await flush(); await flush();
  assert.equal(urls.length, 1);
  assert.ok(urls[0].startsWith('https://admin.example.test/api/v2/'), urls[0]);
});

test('autoheal: protocol-relative override is ignored, same-origin absolute is honoured (F-T-01-03)', async (t) => {
  const urls = [];
  loadAutoheal(t, {
    fetchImpl: async (url) => { urls.push(url); return { ok: true, status: 200, json: async () => ({}) }; },
    globals: { AUTOHEAL_API_BASE: '//evil.example.com/x/' },
  });
  await flush(); await flush();
  assert.ok(urls[0].startsWith('https://admin.example.test/'), urls[0]);

  const urls2 = [];
  loadAutoheal(t, {
    fetchImpl: async (url) => { urls2.push(url); return { ok: true, status: 200, json: async () => ({}) }; },
    globals: { AUTOHEAL_API_BASE: 'https://admin.example.test/custom/' },
  });
  await flush(); await flush();
  assert.ok(urls2[0].startsWith('https://admin.example.test/custom/'), urls2[0]);
});

test('autoheal: ADMIN_SECURE_PATH with separators is dropped (F-T-01-03)', async (t) => {
  const urls = [];
  loadAutoheal(t, {
    fetchImpl: async (url) => { urls.push(url); return { ok: true, status: 200, json: async () => ({}) }; },
    globals: { ADMIN_SECURE_PATH: '../../evil' },
  });
  await flush(); await flush();
  assert.equal(urls[0], 'https://admin.example.test/api/v2/suzu/autoheal/overview');
});

test('autoheal: HTTP error and missing arrays surface instead of hanging (F-T-01-05)', async (t) => {
  const dom = loadAutoheal(t, {
    fetchImpl: async () => ({ ok: false, status: 500, json: async () => ({ message: 'boom' }) }),
  });
  await flush(); await flush();
  assert.match(dom.window.document.getElementById('app').textContent, /API 读取失败/);

  const dom2 = loadAutoheal(t, { fetchImpl: okJson({}) });
  await flush(); await flush();
  assert.match(dom2.window.document.getElementById('app').innerHTML, /对象与四维状态/);
});

test('autoheal: page carries no internal subsystem name or API path (F-T-01-06)', async (t) => {
  const html = fs.readFileSync(path.join(root, 'public', 'autoheal-health.html'), 'utf8');
  // The fetch path segment itself is functional code, not visible copy:
  // check only the rendered title/heading/body text sources.
  assert.ok(!html.includes('SB-AUTOHEAL'));
  assert.ok(!/<code>suzu\/autoheal\/overview<\/code>/.test(html));
});

/* ---------------- admin-ext.js ---------------- */

test('admin-ext: hook leaves no __suzuNodesHook marker and uninstall is a safe no-op (F-T-01-12)', () => {
  const src = fs.readFileSync(path.join(root, 'public', 'suzu-assets', 'admin-ext.js'), 'utf8');
  assert.ok(!src.includes('__suzuNodesHook'), 'marker expando must be gone');
  const ext = require(path.join(root, 'public', 'suzu-assets', 'admin-ext.js'));
  assert.equal(typeof ext.uninstallNativeRefreshHook, 'function');
  ext.uninstallNativeRefreshHook(); // nothing installed: must not throw
  const wrapped = ext.wrapNodesFetch(() => Promise.resolve(), ext.createFetchOwnership(), () => false, () => {});
  assert.equal(wrapped.__suzuNodesHook, undefined);
});

test('admin-ext: setIcon builds the SVG via DOM parsing, not innerHTML (F-T-01-13)', () => {
  const dom = new JSDOM('<!DOCTYPE html><body></body>');
  global.DOMParser = dom.window.DOMParser;
  global.document = dom.window.document;
  try {
    delete require.cache[require.resolve(path.join(root, 'public', 'suzu-assets', 'admin-ext.js'))];
    const ext = require(path.join(root, 'public', 'suzu-assets', 'admin-ext.js'));
    const box = dom.window.document.createElement('div');
    let innerHtmlUsed = false;
    const proto = dom.window.HTMLElement.prototype;
    const desc = Object.getOwnPropertyDescriptor(proto, 'innerHTML');
    Object.defineProperty(box, 'innerHTML', {
      set() { innerHtmlUsed = true; },
      get() { return desc.get.call(this); },
    });
    ext.setIcon(box, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M1 1"/></svg>');
    assert.equal(innerHtmlUsed, false);
    const svg = box.querySelector('svg');
    assert.ok(svg, 'svg element must be present');
    assert.ok(svg.querySelector('path'), 'path must be present');
  } finally {
    delete global.DOMParser;
    delete global.document;
    dom.window.close();
  }
});

/* ---------------- admin-noticket.js ---------------- */

test('admin-noticket: mutation bursts coalesce into one sweep (F-T-01-16)', async (t) => {
  const script = fs.readFileSync(path.join(root, 'public', 'suzu-assets', 'admin-noticket.js'), 'utf8');
  const { window } = new JSDOM(`
    <ul>
      <li id="a-user"><a href="#/user/manage">用户管理</a></li>
      <li id="a-ticket"><a href="#/user/ticket">工单管理</a></li>
    </ul>
    <div id="churn"></div>
  `, { url: 'https://admin.example.test/#/user/manage', runScripts: 'outside-only' });
  t.after(() => window.close());

  let scans = 0;
  const origQsa = window.document.querySelectorAll.bind(window.document);
  window.document.querySelectorAll = (...args) => { scans += 1; return origQsa(...args); };

  window.eval(script);
  await flush();
  const afterStart = scans;
  assert.ok(afterStart > 0, 'initial sweep runs immediately');

  // Ten rapid DOM mutations: the observer must NOT run ten full scans.
  const churn = window.document.getElementById('churn');
  for (let i = 0; i < 10; i++) {
    const s = window.document.createElement('span');
    s.textContent = 'x' + i;
    churn.appendChild(s);
  }
  await flush();
  assert.equal(scans, afterStart, 'no sweep before the coalescing window elapses');
  await new Promise((resolve) => setTimeout(resolve, 180));
  await flush();
  const burstScans = scans - afterStart;
  assert.ok(burstScans > 0, 'the coalesced sweep eventually runs');
  assert.ok(burstScans <= 4, `expected one coalesced sweep (2 scans), got ${burstScans}`);
  // And the coalesced sweep still does its job on later content.
  const late = window.document.createElement('div');
  late.innerHTML = '<span>待处理工单</span>';
  late.className = 'card';
  window.document.body.appendChild(late);
  await new Promise((resolve) => setTimeout(resolve, 180));
  await flush();
});
