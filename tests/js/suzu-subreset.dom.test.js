/*
 * jsdom walk-through for the resetSecurity adaptation in
 * theme/suzu/assets/suzu-subreset.js (BRC phase 2 frontend batch,
 * reviewer F-PERM-1 + U-5):
 *   layer 1 — a capture-phase click on the stock account page's red
 *     重置 button (card 重置订阅信息) never reaches the stock handler;
 *     our confirm+password modal runs the POST itself, retries on a
 *     422 and renders subscribe_url + client_update_notice on success.
 *   layer 2 — a GET resetSecurity XHR that slips past layer 1 is held
 *     unsent until the password is submitted, then re-issued once, as
 *     a POST carrying the password, with the original headers replayed;
 *     cancelling settles it with the original GET.
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-subreset.dom.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-subreset.js'), 'utf8');
// Timer-based flush: setImmediate can beat a pending setTimeout(0)
// under CPU load, which once made an in-flight fake XHR deliver late.
const flush = () => new Promise(resolve => setTimeout(resolve, 10));

function makeFakeXHR() {
  function FakeXHR() {
    this.listeners = {};
    this.headers = [];
    this.status = 0;
    this.responseText = '';
    this.sent = []; // snapshots of REAL sends: {method, url, body, headers}
  }
  FakeXHR.prototype.open = function (method, url) { this.method = method; this.url = url; };
  FakeXHR.prototype.setRequestHeader = function (name, value) { this.headers.push([name, value]); };
  FakeXHR.prototype.addEventListener = function (name, fn) {
    (this.listeners[name] = this.listeners[name] || []).push(fn);
  };
  FakeXHR.prototype.send = function (body) {
    this.sent.push({ method: this.method, url: this.url, body, headers: this.headers.slice() });
  };
  FakeXHR.prototype.deliver = function (status, bodyObj) {
    this.status = status;
    this.responseText = JSON.stringify(bodyObj);
    (this.listeners.load || []).forEach(fn => fn.call(this));
  };
  return FakeXHR;
}

function setup(t, markup) {
  const dom = new JSDOM('<!doctype html><html><body>' + (markup || '') + '</body></html>', {
    url: 'https://panel.example/#/profile',
    runScripts: 'outside-only',
  });
  const { window } = dom;
  t.after(() => window.close());
  window.XMLHttpRequest = makeFakeXHR();
  const fetchCalls = [];
  window.fetch = (url, opts) => {
    fetchCalls.push({ url, opts });
    const next = window.__fetchQueue.shift();
    return Promise.resolve({ status: next.status, json: () => Promise.resolve(next.body) });
  };
  window.__fetchQueue = [];
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'Bearer sess', time: Date.now(), expire: Date.now() + 3600000 }));
  window.eval(script);
  return { window, fetchCalls, FakeXHR: window.XMLHttpRequest };
}

const CARD = '<div class="n-card">'
  + '<div class="n-card-header"><span class="n-card-header__main">重置订阅信息</span></div>'
  + '<div class="n-card__content"><button type="button" class="n-button n-button--error-type n-button--small-type" id="stock-reset">重置</button></div>'
  + '</div>';

test('layer 1: stock button click is captured; 422 retries; success renders url + notice', async (t) => {
  const { window, fetchCalls } = setup(t, CARD);
  const doc = window.document;
  let stockClicks = 0;
  doc.getElementById('stock-reset').addEventListener('click', () => { stockClicks++; });

  doc.getElementById('stock-reset').click();
  assert.equal(stockClicks, 0, 'stock handler never ran');
  const pw = doc.getElementById('suzu-subreset-modal-password');
  assert.ok(pw, 'password modal opened instead of the stock dialog');

  // Wrong password: layer 1 owns the fetch, so it can retry in place.
  window.__fetchQueue.push({ status: 422, body: { status: 'fail', message: 'Invalid password', data: null, error: null } });
  pw.value = 'wrong';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  await flush(); await flush();
  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].url, '/api/v1/user/resetSecurity');
  assert.equal(fetchCalls[0].opts.method, 'POST');
  assert.deepEqual(JSON.parse(fetchCalls[0].opts.body), { password: 'wrong' });
  assert.match(doc.getElementById('suzu-subreset-modal-error').textContent, /密码不正确/);
  assert.ok(doc.getElementById('suzu-subreset-modal-password'), 'modal still open for a retry');

  // Right password: result block shows the new-shape payload verbatim.
  window.__fetchQueue.push({
    status: 200,
    body: {
      status: 'success', message: 'success',
      data: { subscribe_url: 'https://sub.example/s/new', client_update_notice: '请立即在客户端更新订阅链接。旧链接已立即失效。' },
      error: null,
    },
  });
  pw.value = 'correct';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  await flush(); await flush();
  const result = doc.getElementById('suzu-subreset-modal-result');
  assert.match(result.textContent, /https:\/\/sub\.example\/s\/new/);
  assert.match(result.textContent, /旧链接已立即失效/);
});

test('layer 1: lookalike buttons and other cards are left alone', async (t) => {
  const markup = '<div class="n-card">'
    + '<div class="n-card-header"><span class="n-card-header__main">我的钱包</span></div>'
    + '<div class="n-card__content"><button type="button" class="n-button n-button--error-type" id="other">重置</button></div>'
    + '</div>';
  const { window } = setup(t, markup);
  const doc = window.document;
  let clicks = 0;
  doc.getElementById('other').addEventListener('click', () => { clicks++; });
  doc.getElementById('other').click();
  assert.equal(clicks, 1, 'unrelated button behaves stock');
  assert.equal(doc.getElementById('suzu-subreset-modal'), null);
});

test('layer 2: a slipped GET XHR is held, then re-issued once as POST with the password', async (t) => {
  const { window, FakeXHR } = setup(t, '');
  const doc = window.document;

  const xhr = new FakeXHR();
  xhr.open('GET', 'https://panel.example/api/v1/user/resetSecurity');
  xhr.setRequestHeader('Authorization', 'Bearer sess');
  xhr.send();
  assert.equal(xhr.sent.length, 0, 'request held unsent while the password is asked');
  const pw = doc.getElementById('suzu-subreset-modal-password');
  assert.ok(pw, 'password modal opened for the held request');

  pw.value = 'hunter2';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  assert.equal(xhr.sent.length, 1, 'exactly one real send after confirmation');
  assert.equal(xhr.sent[0].method, 'POST');
  assert.equal(xhr.sent[0].url, 'https://panel.example/api/v1/user/resetSecurity');
  assert.equal(xhr.sent[0].body, 'password=hunter2');
  assert.ok(xhr.sent[0].headers.some(h => h[0] === 'Authorization' && h[1] === 'Bearer sess'),
    'original Authorization header replayed after re-open');

  xhr.deliver(200, {
    status: 'success',
    data: { subscribe_url: 'https://sub.example/s/l2', client_update_notice: '请立即在客户端更新订阅链接。旧链接已立即失效。' },
  });
  const result = doc.getElementById('suzu-subreset-modal-result');
  assert.match(result.textContent, /https:\/\/sub\.example\/s\/l2/);
});

test('layer 2: cancelling settles the held XHR with its original GET', async (t) => {
  const { window, FakeXHR } = setup(t, '');
  const doc = window.document;
  const xhr = new FakeXHR();
  xhr.open('GET', 'https://panel.example/api/v1/user/resetSecurity');
  xhr.send();
  assert.equal(xhr.sent.length, 0);
  doc.getElementById('suzu-subreset-modal-cancel').click();
  assert.equal(xhr.sent.length, 1);
  assert.equal(xhr.sent[0].method, 'GET');
  assert.equal(doc.getElementById('suzu-subreset-modal'), null, 'modal closed');
});
