'use strict';

/* GLOBAL-ENTRY-20261221: DOM behaviour of suzu-global.js — the
 * cloned sidebar entry (position, label, icon), exception isolation,
 * and the click flow against the same-origin SSO relay. */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM, VirtualConsole } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

const SIDEBAR = `
  <ul class="menu">
    <li id="m-profile"><a href="#/profile"><span class="lbl">个人中心</span></a></li>
    <li id="m-traffic"><a href="#/traffic"><i class="mdi mdi-poll"></i><span class="lbl">流量明细</span></a></li>
    <li id="m-order"><a href="#/order"><span class="lbl">购买订阅</span></a></li>
  </ul>
`;

function setup(t, markup, options = {}) {
  const virtualConsole = new VirtualConsole();
  const navErrors = [];
  virtualConsole.on('jsdomError', (e) => {
    const msg = String((e.detail && e.detail.message) || e.message || '');
    if (msg.includes('Not implemented: navigation')) navErrors.push(msg);
  });
  const { window } = new JSDOM(markup, {
    url: 'https://r8.example/#/dashboard',
    runScripts: 'outside-only',
    virtualConsole,
  });
  t.after(() => window.close());
  if (options.token !== undefined) {
    window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN', options.token);
  }
  window.fetch = options.fetch || (() => Promise.reject(new Error('no fetch stub')));
  window.$message = {
    warnings: [],
    warning(m) { this.warnings.push(m); },
  };
  window.eval(script);
  return { window, navErrors };
}

const liveToken = JSON.stringify({ value: 'Bearer TEST-TOKEN', expire: Date.now() + 60000 });

test('inserts the global entry directly below Traffic, relabelled, original untouched', async (t) => {
  const { window } = setup(t, SIDEBAR);
  await flush();
  const doc = window.document;
  const traffic = doc.getElementById('m-traffic');
  const entry = traffic.nextElementSibling;
  assert.ok(entry, 'an entry follows the traffic item');
  assert.equal(entry.getAttribute('data-suzu-global-entry'), '1');
  assert.ok(entry.textContent.includes('全球站'));
  assert.ok(!entry.textContent.includes('流量明细'));
  assert.equal(traffic.textContent.includes('流量明细'), true);
  // Icon swapped to the earth glyph class, anchor stripped of routing.
  assert.ok(entry.querySelector('.mdi-earth'));
  assert.equal(entry.querySelector('.mdi-poll'), null);
  const anchor = entry.querySelector('a');
  assert.equal(anchor.getAttribute('href'), null);
  // Exactly one entry even after further DOM churn.
  const extra = doc.createElement('div');
  doc.body.appendChild(extra);
  await flush();
  await flush();
  assert.equal(doc.querySelectorAll('[data-suzu-global-entry]').length, 1);
});

test('entry appears when the sidebar renders after load (SPA)', async (t) => {
  const { window } = setup(t, '<div id="root"></div>');
  await flush();
  const doc = window.document;
  doc.getElementById('root').innerHTML = SIDEBAR;
  await flush();
  await flush();
  assert.equal(doc.querySelectorAll('[data-suzu-global-entry]').length, 1);
});

test('no traffic item -> no entry, no throw (exception isolation)', async (t) => {
  const { window } = setup(t, '<ul><li><a href="#/profile">个人中心</a></li></ul>');
  await flush();
  assert.equal(window.document.querySelectorAll('[data-suzu-global-entry]').length, 0);
});

test('click success: relay called with the session header, page navigates to redirect_url', async (t) => {
  const calls = [];
  const { window, navErrors } = setup(t, SIDEBAR, {
    token: liveToken,
    fetch: (url, opts) => {
      calls.push({ url, opts });
      return Promise.resolve({
        status: 200,
        json: () => Promise.resolve({
          status: 'success',
          data: { redirect_url: 'https://global.suzu.party/?ticket=T1' },
        }),
      });
    },
  });
  await flush();
  const entry = window.document.querySelector('[data-suzu-global-entry]');
  entry.querySelector('a').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  await flush();
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, '/api/v1/user/sso/globalTicket');
  assert.equal(calls[0].opts.method, 'POST');
  assert.equal(calls[0].opts.headers.Authorization, 'Bearer TEST-TOKEN');
  assert.equal(navErrors.length, 1, 'exactly one navigation (to the redirect_url) was attempted');
  assert.deepEqual(window.$message.warnings, []);
});

test('click failure: server message is shown, entry restored, no navigation', async (t) => {
  const { window, navErrors } = setup(t, SIDEBAR, {
    token: liveToken,
    fetch: () => Promise.resolve({
      status: 503,
      json: () => Promise.resolve({ status: 'fail', message: '全球站暂时不可用，请稍后再试' }),
    }),
  });
  await flush();
  const anchor = window.document.querySelector('[data-suzu-global-entry] a');
  anchor.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  await flush();
  assert.deepEqual(window.$message.warnings, ['全球站暂时不可用，请稍后再试']);
  assert.equal(navErrors.length, 0);
  assert.notEqual(anchor.style.pointerEvents, 'none');
});

test('click with a stale session: late success is dropped (M-08)', async (t) => {
  let resolveFetch;
  const { window, navErrors } = setup(t, SIDEBAR, {
    token: liveToken,
    fetch: () => new Promise((resolve) => { resolveFetch = resolve; }),
  });
  await flush();
  const anchor = window.document.querySelector('[data-suzu-global-entry] a');
  anchor.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  // Session rotates while the request is in flight.
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'Bearer OTHER-TOKEN', expire: Date.now() + 60000 }));
  resolveFetch({
    status: 200,
    json: () => Promise.resolve({
      status: 'success',
      data: { redirect_url: 'https://global.suzu.party/?ticket=T2' },
    }),
  });
  await flush();
  await flush();
  assert.equal(navErrors.length, 0, 'no navigation from a dead session response');
  assert.notEqual(anchor.style.pointerEvents, 'none');
});
