'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../theme/suzu/assets/suzu-noticket.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function setup(t, markup) {
  const { window } = new JSDOM(markup, {
    url: 'https://www.example.com/dashboard',
    runScripts: 'outside-only',
  });
  t.after(() => window.close());
  window.eval(script);
  return window;
}

test('hides the ticket menu item and the home prompt bar, keeps other entries', async (t) => {
  const window = setup(t, `
    <ul class="menu">
      <li id="m-dash"><a href="/dashboard">仪表盘</a></li>
      <li id="m-ticket"><a href="/ticket">我的工单</a></li>
      <li id="m-order"><a href="/order">我的订单</a></li>
    </ul>
    <div id="prompt"><a href="/ticket">3 条工单正在处理中 → 立即查看</a></div>
    <div id="other"><a href="/ticketshop">周边</a></div>
  `);
  await flush();
  const doc = window.document;
  assert.equal(doc.getElementById('m-ticket').style.display, 'none');
  assert.notEqual(doc.getElementById('m-dash').style.display, 'none');
  assert.notEqual(doc.getElementById('m-order').style.display, 'none');
  assert.equal(doc.getElementById('prompt').style.display, 'none');
  assert.notEqual(doc.getElementById('other').style.display, 'none');
});

test('hides ticket anchors injected after load (SPA re-render)', async (t) => {
  const window = setup(t, '<div id="root"></div>');
  await flush();
  const doc = window.document;
  const li = doc.createElement('li');
  li.id = 'late-ticket';
  li.innerHTML = '<a href="/ticket/46">工单详情</a>';
  doc.getElementById('root').appendChild(li);
  await flush();
  await flush();
  assert.equal(li.style.display, 'none');
});

test('F-T-03-07: hides hash-routed ticket anchors (#/ticket)', async (t) => {
  const window = setup(t, `
    <ul class="menu">
      <li id="h-dash"><a href="#/dashboard">仪表盘</a></li>
      <li id="h-ticket"><a href="#/ticket">我的工单</a></li>
      <li id="h-ticket-id"><a href="#/ticket/46">工单详情</a></li>
      <li id="h-abs"><a href="https://www.nopei.com/#/ticket">工单(绝对)</a></li>
    </ul>
  `);
  await flush();
  const doc = window.document;
  assert.equal(doc.getElementById('h-ticket').style.display, 'none');
  assert.equal(doc.getElementById('h-ticket-id').style.display, 'none');
  assert.equal(doc.getElementById('h-abs').style.display, 'none');
  assert.notEqual(doc.getElementById('h-dash').style.display, 'none');
});

test('F-T-03-07: direct hash visit to #/ticket is routed back to the dashboard', async (t) => {
  const { window } = new JSDOM('<body></body>', {
    url: 'https://www.nopei.com/#/ticket',
    runScripts: 'outside-only',
  });
  t.after(() => window.close());
  window.eval(script);
  await flush();
  assert.equal(window.location.hash, '#/dashboard');
// ---- F-T-03-09 (R2-P3-082): composite containers are not hidden wholesale ----
test('info bar with extra text around the ticket anchor: only the anchor is hidden', async (t) => {
  const window = setup(t, `
    <div id="infobar">您有工单待处理：<a href="/ticket">查看工单</a>，也可前往帮助中心</div>
    <div id="purewrap"><div><a href="/ticket">3 条工单正在处理中</a></div></div>
  `);
  await flush();
  const doc = window.document;
  const bar = doc.getElementById('infobar');
  assert.notEqual(bar.style.display, 'none', 'composite info bar stays visible');
  assert.equal(bar.querySelector('a').style.display, 'none', 'only the ticket anchor itself is hidden');
  assert.equal(doc.getElementById('purewrap').style.display, 'none', 'pure single-child wrapper chain still climbs');
});
