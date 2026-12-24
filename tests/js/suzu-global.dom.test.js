'use strict';

/* GLOBAL-ENTRY-20261221 (G2 rework, matcher rework 2): DOM
 * behaviour of suzu-global.js against the REAL production sidebar
 * structure.
 *
 * Fixture provenance: the first revision's fixture was a
 * hand-invented <ul><li><a href="#/traffic"> sidebar that does not
 * exist on the live panel — the G3 live-browser acceptance caught
 * the mismatch (entry never rendered). The second revision fixed
 * the structure but carried the Traffic icon in the @mdi/js
 * serialisation, which the live renderer never emits — the
 * independent review caught that one. This revision's fixtures:
 * structure, grouping, order and labels are transcribed from the
 * G3 batch's production capture (shots/order-429.png, English UI)
 * and the operator's own dashboard screenshot (Chinese UI) — a
 * Naive UI div menu (.n-menu > .n-menu-item / .n-menu-item-group >
 * .n-menu-item-content), no <li>/<a> anywhere — while every icon's
 * path data is the verbatim @iconify-json/mdi body for that icon,
 * i.e. the same dataset the live @iconify/vue renderer fetches
 * from. The invitation item's production glyph was never captured
 * (mdi:invite is not in the dataset), so the real
 * account-multiple-outline glyph stands in for it; the locator
 * depends only on the Traffic glyph, which is the exact dataset
 * value. In the English fixture the Traffic item carries Naive's
 * --selected state, as it does when the user is on the page. */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM, VirtualConsole } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'), 'utf8');
const mod = require(path.join(__dirname, '../../theme/suzu/assets/suzu-global.js'));
const flush = () => new Promise(resolve => setImmediate(resolve));

function iconSvg(d) {
  return `<svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24"><path fill="currentColor" d="${d}"/></svg>`;
}
function menuItem(label, iconD, contentClass = 'n-menu-item-content') {
  return `<div class="n-menu-item"><div class="${contentClass}"><div class="n-menu-item-content__icon">${iconSvg(iconD)}</div><div class="n-menu-item-content-header">${label}</div></div></div>`;
}
function menuGroup(label, items) {
  return `<div class="n-menu-item-group"><div class="n-menu-item-group-label">${label}</div>${items.join('')}</div>`;
}

/* Icon path data: verbatim @iconify-json/mdi bodies (see the
 * provenance note above). POLL_D is the Traffic item's glyph in
 * the serialisation the live renderer actually emits. */
const POLL_D = 'M3 22V8h4v14zm7 0V2h4v20zm7 0v-8h4v8z';
const HOME_D = 'M10 20v-6h4v6h5v-8h3L12 3L2 12h3v8z';
const BOOK_D = 'M12 21.5c-1.35-.85-3.8-1.5-5.5-1.5c-1.65 0-3.35.3-4.75 1.05c-.1.05-.15.05-.25.05c-.25 0-.5-.25-.5-.5V6c.6-.45 1.25-.75 2-1c1.11-.35 2.33-.5 3.5-.5c1.95 0 4.05.4 5.5 1.5c1.45-1.1 3.55-1.5 5.5-1.5c1.17 0 2.39.15 3.5.5c.75.25 1.4.55 2 1v14.6c0 .25-.25.5-.5.5c-.1 0-.15 0-.25-.05c-1.4-.75-3.1-1.05-4.75-1.05c-1.7 0-4.15.65-5.5 1.5M12 8v11.5c1.35-.85 3.8-1.5 5.5-1.5c1.2 0 2.4.15 3.5.5V7c-1.1-.35-2.3-.5-3.5-.5c-1.7 0-4.15.65-5.5 1.5m1 3.5c1.11-.68 2.6-1 4.5-1c.91 0 1.76.09 2.5.28V9.23c-.87-.15-1.71-.23-2.5-.23q-2.655 0-4.5.84zm4.5.17c-1.71 0-3.21.26-4.5.79v1.69c1.11-.65 2.6-.99 4.5-.99c1.04 0 1.88.08 2.5.24v-1.5c-.87-.16-1.71-.23-2.5-.23m2.5 2.9c-.87-.16-1.71-.24-2.5-.24c-1.83 0-3.33.27-4.5.8v1.69c1.11-.66 2.6-.99 4.5-.99c1.04 0 1.88.08 2.5.24z';
const PEOPLE_D = 'M13.07 10.41a5 5 0 0 0 0-5.82A3.4 3.4 0 0 1 15 4a3.5 3.5 0 0 1 0 7a3.4 3.4 0 0 1-1.93-.59M5.5 7.5A3.5 3.5 0 1 1 9 11a3.5 3.5 0 0 1-3.5-3.5m2 0A1.5 1.5 0 1 0 9 6a1.5 1.5 0 0 0-1.5 1.5M16 17v2H2v-2s0-4 7-4s7 4 7 4m-2 0c-.14-.78-1.33-2-5-2s-4.93 1.31-5 2m11.95-4A5.32 5.32 0 0 1 18 17v2h4v-2s0-3.63-6.06-4Z';
const BAG_D = 'M19 6h-2c0-2.8-2.2-5-5-5S7 3.2 7 6H5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2m-7-3c1.7 0 3 1.3 3 3H9c0-1.7 1.3-3 3-3m7 17H5V8h14zm-7-8c-1.7 0-3-1.3-3-3H7c0 2.8 2.2 5 5 5s5-2.2 5-5h-2c0 1.7-1.3 3-3 3';
const CHECK_D = 'M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10s10-4.5 10-10S17.5 2 12 2m0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8s8 3.59 8 8s-3.59 8-8 8m4.59-12.42L10 14.17l-2.59-2.58L6 13l4 4l8-8z';
const ACCOUNT_D = 'M12 4a4 4 0 0 1 4 4a4 4 0 0 1-4 4a4 4 0 0 1-4-4a4 4 0 0 1 4-4m0 2a2 2 0 0 0-2 2a2 2 0 0 0 2 2a2 2 0 0 0 2-2a2 2 0 0 0-2-2m0 7c2.67 0 8 1.33 8 4v3H4v-3c0-2.67 5.33-4 8-4m0 1.9c-2.97 0-6.1 1.46-6.1 2.1v1.1h12.2V17c0-.64-3.13-2.1-6.1-2.1';

/* English UI, as captured by the G3 batch (order-429.png):
 * 首页 / Tutorials, Billing > My Invitation,
 * Subscription > Purchase Subscription / Access Point Status,
 * Account > User Center / Transfer Data Details (selected). */
const SIDEBAR_EN = `
<div class="n-menu n-menu--vertical">
  ${menuItem('首页', HOME_D)}
  ${menuItem('Tutorials', BOOK_D)}
  ${menuGroup('Billing', [menuItem('My Invitation', PEOPLE_D)])}
  ${menuGroup('Subscription', [menuItem('Purchase Subscription', BAG_D), menuItem('Access Point Status', CHECK_D)])}
  ${menuGroup('Account', [
    menuItem('User Center', ACCOUNT_D),
    menuItem('Transfer Data Details', POLL_D, 'n-menu-item-content n-menu-item-content--selected'),
  ])}
</div>`;

/* Chinese UI, as on the operator's dashboard: 首页 / 教程,
 * 财务 > 我的邀请, 订阅 > 购买订阅 / 节点状态,
 * 用户 > 个人中心 / 流量明细. */
const SIDEBAR_ZH = `
<div class="n-menu n-menu--vertical">
  ${menuItem('首页', HOME_D)}
  ${menuItem('教程', BOOK_D)}
  ${menuGroup('财务', [menuItem('我的邀请', PEOPLE_D)])}
  ${menuGroup('订阅', [menuItem('购买订阅', BAG_D), menuItem('节点状态', CHECK_D)])}
  ${menuGroup('用户', [
    menuItem('个人中心', ACCOUNT_D),
    menuItem('流量明细', POLL_D),
  ])}
</div>`;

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
    // DB-02: session identity comes from the suzu_auth_session
    // presence cookie; derive the fingerprint from the old envelope.
    let v = options.token;
    try { v = JSON.parse(options.token).value || options.token; } catch (e) { /* raw */ }
    window.document.cookie = 'suzu_auth_session=' + encodeURIComponent(v);
  }
  window.fetch = options.fetch || (() => Promise.reject(new Error('no fetch stub')));
  window.$message = {
    warnings: [],
    warning(m) { this.warnings.push(m); },
  };
  window.eval(script);
  return { window, navErrors };
}

const liveToken = JSON.stringify({ value: 'Bearer test-token-1', expire: Date.now() + 60000 });

function trafficItem(doc) {
  const items = doc.querySelectorAll('.n-menu .n-menu-item');
  for (const el of items) {
    const p = el.querySelector('svg path');
    if (p && mod.isTrafficIconPath(p.getAttribute('d'))) return el;
  }
  return null;
}

test('inserts the entry below the Traffic item of the real menu, relabelled, selected state stripped', async (t) => {
  const { window } = setup(t, SIDEBAR_EN);
  await flush();
  const doc = window.document;
  const traffic = trafficItem(doc);
  assert.ok(traffic, 'fixture carries a locatable traffic item');
  const entry = traffic.nextElementSibling;
  assert.ok(entry, 'an entry follows the traffic item');
  assert.equal(entry.getAttribute('data-suzu-global-entry'), '1');
  assert.equal(entry.parentElement, traffic.parentElement, 'entry stays in the same menu group');
  // Relabelled, and the original is untouched.
  assert.equal(entry.querySelector('.n-menu-item-content-header').textContent, '全球站');
  assert.equal(traffic.querySelector('.n-menu-item-content-header').textContent, 'Transfer Data Details');
  // Icon swapped to the earth glyph; the original keeps the poll glyph.
  assert.equal(entry.querySelector('svg path').getAttribute('d'), mod.EARTH_PATH);
  assert.equal(traffic.querySelector('svg path').getAttribute('d'), POLL_D);
  // Selected state: stripped from the clone everywhere, kept on the original.
  assert.ok(traffic.querySelector('.n-menu-item-content--selected'), 'fixture traffic item starts selected');
  assert.ok(!/--(selected|child-active|parent-active)/.test(entry.outerHTML), 'clone carries no selected-state classes');
  // Exactly one entry even after further DOM churn.
  doc.body.appendChild(doc.createElement('div'));
  await flush();
  await flush();
  assert.equal(doc.querySelectorAll('[data-suzu-global-entry]').length, 1);
});

test('locates the Traffic item by icon geometry when its label is not a known language string', async (t) => {
  const markup = SIDEBAR_EN.replace('Transfer Data Details', 'Verkehrsdetails');
  const { window } = setup(t, markup);
  await flush();
  const doc = window.document;
  const traffic = trafficItem(doc);
  assert.ok(traffic);
  const entry = traffic.nextElementSibling;
  assert.ok(entry && entry.getAttribute('data-suzu-global-entry') === '1');
  assert.equal(entry.querySelector('.n-menu-item-content-header').textContent, '全球站');
});

test('label fallback locates the item when the icon geometry is unrecognisable', async (t) => {
  const markup = SIDEBAR_ZH.replace(POLL_D, 'M4,4H20V20H4Z');
  const { window } = setup(t, markup);
  await flush();
  const doc = window.document;
  const items = doc.querySelectorAll('.n-menu .n-menu-item');
  const zhTraffic = [...items].find(el => el.textContent.includes('流量明细'));
  assert.ok(zhTraffic);
  const entry = zhTraffic.nextElementSibling;
  assert.ok(entry && entry.getAttribute('data-suzu-global-entry') === '1');
});

test('entry appears when the sidebar renders after load (SPA)', async (t) => {
  const { window } = setup(t, '<div id="root"></div>');
  await flush();
  const doc = window.document;
  doc.getElementById('root').innerHTML = SIDEBAR_EN;
  await flush();
  await flush();
  assert.equal(doc.querySelectorAll('[data-suzu-global-entry]').length, 1);
});

test('entry is rebuilt below the Traffic item after a language switch re-renders the menu', async (t) => {
  const { window } = setup(t, SIDEBAR_EN);
  await flush();
  const doc = window.document;
  assert.equal(doc.querySelectorAll('[data-suzu-global-entry]').length, 1);
  // The SPA swaps the whole menu for the new language's render.
  doc.querySelector('.n-menu').outerHTML = SIDEBAR_ZH;
  await flush();
  await flush();
  const entries = doc.querySelectorAll('[data-suzu-global-entry]');
  assert.equal(entries.length, 1, 'exactly one entry after the switch');
  const traffic = trafficItem(doc);
  assert.ok(traffic, 'traffic item locatable in the Chinese menu');
  assert.equal(traffic.querySelector('.n-menu-item-content-header').textContent, '流量明细');
  assert.equal(traffic.nextElementSibling, entries[0], 'entry sits directly below the traffic item');
  assert.equal(entries[0].querySelector('.n-menu-item-content-header').textContent, '全球站');
});

test('no traffic item -> no entry, no throw (exception isolation)', async (t) => {
  const markup = `<div class="n-menu n-menu--vertical">${menuItem('User Center', ACCOUNT_D)}</div>`;
  const { window } = setup(t, markup);
  await flush();
  assert.equal(window.document.querySelectorAll('[data-suzu-global-entry]').length, 0);
});

test('click success: relay called with the session header, page navigates to redirect_url', async (t) => {
  const calls = [];
  const { window, navErrors } = setup(t, SIDEBAR_EN, {
    token: liveToken,
    fetch: (url, opts) => {
      calls.push({ url, opts });
      return Promise.resolve({
        status: 200,
        json: () => Promise.resolve({
          status: 'success',
          data: { redirect_url: 'https://global.example.com/?ticket=T1' },
        }),
      });
    },
  });
  await flush();
  const entry = window.document.querySelector('[data-suzu-global-entry]');
  entry.querySelector('.n-menu-item-content').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  await flush();
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, '/api/v1/user/sso/globalTicket');
  assert.equal(calls[0].opts.method, 'POST');
  assert.equal(calls[0].opts.headers.Authorization, undefined,
    'no credential is sent as a header (DB-02: httpOnly cookie carries it)');
  assert.equal(calls[0].opts.headers['X-Requested-With'], 'XMLHttpRequest');
  assert.equal(navErrors.length, 1, 'exactly one navigation (to the redirect_url) was attempted');
  assert.deepEqual(window.$message.warnings, []);
});

test('click failure: server message is shown, entry restored, no navigation', async (t) => {
  const { window, navErrors } = setup(t, SIDEBAR_EN, {
    token: liveToken,
    fetch: () => Promise.resolve({
      status: 503,
      json: () => Promise.resolve({ status: 'fail', message: '全球站暂时不可用，请稍后再试' }),
    }),
  });
  await flush();
  const content = window.document.querySelector('[data-suzu-global-entry] .n-menu-item-content');
  content.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await flush();
  await flush();
  assert.deepEqual(window.$message.warnings, ['全球站暂时不可用，请稍后再试']);
  assert.equal(navErrors.length, 0);
  assert.notEqual(content.style.pointerEvents, 'none');
});

test('click with a stale session: late success is dropped (M-08)', async (t) => {
  let resolveFetch;
  const { window, navErrors } = setup(t, SIDEBAR_EN, {
    token: liveToken,
    fetch: () => new Promise((resolve) => { resolveFetch = resolve; }),
  });
  await flush();
  const content = window.document.querySelector('[data-suzu-global-entry] .n-menu-item-content');
  content.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  // Session rotates while the request is in flight. The rotated
  // fingerprint must carry a DIFFERENT value, not only a new
  // expiry (F-TJ-01-12: this distinction is what M-08 proves;
  // merged form: DB-02 cookie presence fingerprint, value rotated).
  const sessionBefore = window.document.cookie;
  window.document.cookie = 'suzu_auth_session=' + encodeURIComponent('rotated-session');
  assert.notEqual(window.document.cookie, sessionBefore,
    'M-08 rotation must change the session value, not only the envelope');
  resolveFetch({
    status: 200,
    json: () => Promise.resolve({
      status: 'success',
      data: { redirect_url: 'https://global.example.com/?ticket=T2' },
    }),
  });
  await flush();
  await flush();
  assert.equal(navErrors.length, 0, 'no navigation from a dead session response');
  assert.notEqual(content.style.pointerEvents, 'none');
});

test('keyboard: Enter on the entry triggers the relay call', async (t) => {
  const calls = [];
  const { window } = setup(t, SIDEBAR_EN, {
    token: liveToken,
    fetch: (url, opts) => {
      calls.push({ url, opts });
      return Promise.resolve({
        status: 200,
        json: () => Promise.resolve({
          status: 'success',
          data: { redirect_url: 'https://global.example.com/?ticket=T3' },
        }),
      });
    },
  });
  await flush();
  const content = window.document.querySelector('[data-suzu-global-entry] .n-menu-item-content');
  content.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
  await flush();
  await flush();
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, '/api/v1/user/sso/globalTicket');
  assert.equal(calls[0].opts.method, 'POST');
});
