'use strict';

/* GLOBAL-ENTRY-20261221 (G2 rework): DOM behaviour of
 * suzu-global.js against the REAL production sidebar structure.
 *
 * Fixture provenance: the previous revision's fixture was a
 * hand-invented <ul><li><a href="#/traffic"> sidebar that does not
 * exist on the live panel — the G3 live-browser acceptance caught
 * the mismatch (entry never rendered). The fixtures below are
 * transcribed item-by-item from the G3 batch's production capture
 * (shots/order-429.png, English UI) and the operator's own
 * dashboard screenshot (Chinese UI): a Naive UI div menu
 * (.n-menu > .n-menu-item / .n-menu-item-group >
 * .n-menu-item-content), no <li>/<a> anywhere, icons as rendered
 * single-path iconify SVGs. The Traffic item's icon below carries
 * the exact mdi-poll glyph — that geometry is the locator's
 * primary anchor; other icons are representative single-path
 * SVGs. In the English fixture the Traffic item carries Naive's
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

const HOME_D = 'M10,20V14H14V20H19V12H22L12,3L2,12H5V20H10Z';
const BOOK_D = 'M12,6.5C9.5,5 5.5,5 3,6.5V19.5C5.5,18 9.5,18 12,19.5C14.5,18 18.5,18 21,19.5V6.5C18.5,5 14.5,5 12,6.5Z';
const PEOPLE_D = 'M16,13C15.03,13 12,13.9 12,15.5V18H24V15.5C24,13.9 20.97,13 20,13M16,3A4,4 0 0,0 12,7A4,4 0 0,0 16,11A4,4 0 0,0 20,7A4,4 0 0,0 16,3Z';
const BAG_D = 'M20,7H16V5A4,4 0 0,0 12,1A4,4 0 0,0 8,5V7H4L3,21H21L20,7M12,3A2,2 0 0,1 14,5V7H10V5A2,2 0 0,1 12,3Z';
const CHECK_D = 'M12,2C6.48,2 2,6.48 2,12C2,17.52 6.48,22 12,22C17.52,22 22,17.52 22,12C22,6.48 17.52,2 12,2M10,17L5,12L6.41,10.59L10,14.17L17.59,6.58L19,8L10,17Z';
const ACCOUNT_D = 'M12,4A4,4 0 0,1 16,8A4,4 0 0,1 12,12A4,4 0 0,1 8,8A4,4 0 0,1 12,4M12,14C16.42,14 20,15.79 20,18V20H4V18C4,15.79 7.58,14 12,14Z';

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
    menuItem('Transfer Data Details', mod.POLL_PATH, 'n-menu-item-content n-menu-item-content--selected'),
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
    menuItem('流量明细', mod.POLL_PATH),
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
  assert.equal(traffic.querySelector('svg path').getAttribute('d'), mod.POLL_PATH);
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
  const markup = SIDEBAR_ZH.replace(mod.POLL_PATH, 'M4,4H20V20H4Z');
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
          data: { redirect_url: 'https://global.suzu.party/?ticket=T1' },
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
  assert.equal(calls[0].opts.headers.Authorization, 'Bearer test-token-1');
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
  // Session rotates while the request is in flight.
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'Bearer test-token-2', expire: Date.now() + 60000 }));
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
  assert.notEqual(content.style.pointerEvents, 'none');
});
