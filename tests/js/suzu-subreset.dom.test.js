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
// Condition-based wait (F-TJ-02-01): poll until the awaited state is
// actually observable instead of sleeping a fixed 10ms. The old
// fixed-window flush raced under CPU load: the script's async work
// could finish after the window closed, so assertions ran against a
// not-yet-settled state and intermittently went false red/green.
async function until(predicate, label) {
  const deadline = Date.now() + 5000;
  for (;;) {
    const value = predicate();
    if (value) return value;
    if (Date.now() > deadline) assert.fail('Timed out waiting for: ' + label);
    await new Promise(resolve => setTimeout(resolve, 5));
  }
}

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
  // Batch-2 grouping plan, section 6 item 2: the confirm modal must
  // carry the do-not-reset-when-unreachable warning verbatim.
  assert.ok(
    doc.getElementById('suzu-subreset-modal').textContent.includes('打不开／刷新失败时请勿重置：重置不会改变服务器地址，只会让您现在用的链接立即失效。打不开请先联系客服。'),
    'confirm modal carries the batch-2 reset warning line'
  );

  // Wrong password: layer 1 owns the fetch, so it can retry in place.
  window.__fetchQueue.push({ status: 422, body: { status: 'fail', message: 'Invalid password', data: null, error: null } });
  pw.value = 'wrong';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  await until(() => fetchCalls.length === 1
    && /密码不正确/.test(doc.getElementById('suzu-subreset-modal-error').textContent),
  'layer 1 wrong-password fetch + inline error');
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
  const result = await until(() => {
    const el = doc.getElementById('suzu-subreset-modal-result');
    return el && /旧链接已立即失效/.test(el.textContent) ? el : null;
  }, 'layer 1 success result block');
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

/* ---- F-T-03-10: English import list on the dashboard gets the guidance ---- */

const EN_LIST = '<ul class="n-list">'
  + '<li>Copy Subscription Address</li>'
  + '<li>Import to Clash Mi</li>'
  + '<li>Scan QR code to Subscribe</li></ul>';

function setupDashboard(t, fetchImpl) {
  const dom = new JSDOM('<!doctype html><html><body>' + EN_LIST + '</body></html>', {
    url: 'https://panel.example/#/dashboard',
    runScripts: 'outside-only',
  });
  const { window } = dom;
  t.after(() => window.close());
  window.XMLHttpRequest = makeFakeXHR();
  window.fetch = fetchImpl;
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'Bearer <redacted>', time: Date.now(), expire: Date.now() + 3600000 }));
  window.eval(script);
  return { window };
}

test('F-T-03-10: non-Chinese (English) import list is swapped for the guidance block', async (t) => {
  const { window } = setupDashboard(t, () => Promise.resolve({
    status: 200,
    json: () => Promise.resolve({ status: 'success', data: { token_migration: { needed: true, migrated_at: null } } }),
  }));
  const doc = window.document;
  await flush(); await flush();
  assert.ok(doc.getElementById('suzu-subreset-guide'), 'guidance block inserted for English UI');
  assert.equal(doc.querySelector('ul.n-list').style.display, 'none', 'stock list hidden');
});

/* ---- F-T-03-12: hung requests time out and release their guards ---- */

function clampTimers(window) {
  const orig = window.setTimeout.bind(window);
  window.setTimeout = (fn, ms, ...a) => orig(fn, Math.min(ms || 0, 25), ...a);
}

test('F-T-03-12: hung getSubscribe times out; a later sync retries and renders', async (t) => {
  let calls = 0;
  const { window } = setupDashboard(t, (url, opts) => {
    calls++;
    if (calls === 1) {
      // Hung request: settles only when the caller's AbortSignal fires.
      return new Promise((resolve, reject) => {
        opts.signal.addEventListener('abort', () => reject(new Error('aborted')));
      });
    }
    return Promise.resolve({
      status: 200,
      json: () => Promise.resolve({ status: 'success', data: { token_migration: { needed: true, migrated_at: null } } }),
    });
  });
  clampTimers(window);
  const doc = window.document;
  await flush(); await flush(); await flush();
  assert.equal(doc.getElementById('suzu-subreset-guide'), null, 'nothing rendered while hung/timed out');
  // A later mutation-driven sync must retry (loadedFor was released),
  // where the baseline pinned loadedFor and never retried.
  doc.body.appendChild(doc.createElement('div'));
  await flush(); await flush(); await flush();
  assert.ok(calls >= 2, 'getSubscribe retried after the timeout, calls=' + calls);
  assert.ok(doc.getElementById('suzu-subreset-guide'), 'guidance rendered after the retry');
});

test('F-T-03-12: hung resetSecurity times out; busy is released and a retry goes through', async (t) => {
  let resetCalls = 0;
  const { window } = setupDashboard(t, (url, opts) => {
    if (String(url).indexOf('resetSecurity') >= 0) {
      resetCalls++;
      if (resetCalls === 1) {
        return new Promise((resolve, reject) => {
          opts.signal.addEventListener('abort', () => reject(new Error('aborted')));
        });
      }
      return Promise.resolve({
        status: 200,
        json: () => Promise.resolve({ status: 'success', data: { subscribe_url: 'https://sub.example/s/after-retry', client_update_notice: null } }),
      });
    }
    return Promise.resolve({
      status: 200,
      json: () => Promise.resolve({ status: 'success', data: { token_migration: { needed: true, migrated_at: null } } }),
    });
  });
  clampTimers(window);
  const doc = window.document;
  await flush(); await flush();
  const pw = doc.getElementById('suzu-subreset-password');
  assert.ok(pw, 'guide password field present');
  pw.value = 'secret';
  doc.getElementById('suzu-subreset-go').click();
  await flush(); await flush(); await flush();
  assert.equal(resetCalls, 1);
  assert.match(doc.getElementById('suzu-subreset-guide').textContent, /重置失败/, 'timeout surfaces as a retryable failure');
  // busy must be released: clicking again issues a second request.
  doc.getElementById('suzu-subreset-password').value = 'secret';
  doc.getElementById('suzu-subreset-go').click();
  await flush(); await flush(); await flush();
  assert.equal(resetCalls, 2, 'second click went through after the timeout');
  assert.ok(doc.getElementById('suzu-subreset-result'), 'result block rendered after the retry');
});

/* ---- F-T-03-13: two held XHRs queue instead of discarding each other ---- */

test('layer 2 queue: a second held XHR waits for the first modal, then gets its own', async (t) => {
  const { window, FakeXHR } = setup(t, '');
  const doc = window.document;

  const first = new FakeXHR();
  first.open('GET', 'https://panel.example/api/v1/user/resetSecurity');
  first.send();
  const second = new FakeXHR();
  second.open('GET', 'https://panel.example/api/v1/user/resetSecurity');
  second.send();
  assert.equal(first.sent.length, 0);
  assert.equal(second.sent.length, 0);
  assert.equal(doc.querySelectorAll('#suzu-subreset-modal').length, 1, 'exactly one modal at a time');

  // Confirm the FIRST request: only it is sent, as POST.
  doc.getElementById('suzu-subreset-modal-password').value = 'pw-one';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  assert.equal(first.sent.length, 1);
  assert.equal(first.sent[0].method, 'POST');
  assert.equal(first.sent[0].body, 'password=pw-one');
  assert.equal(second.sent.length, 0, 'second still held while the first is in flight');

  first.deliver(200, { status: 'success', data: { subscribe_url: 'https://sub.example/s/first', client_update_notice: null } });
  assert.match(doc.getElementById('suzu-subreset-modal-result').textContent, /s\/first/,
    'first response rendered into the first modal');

  // Closing the first modal opens the second request's own modal.
  doc.getElementById('suzu-subreset-modal-cancel').click();
  assert.ok(doc.getElementById('suzu-subreset-modal-password'), 'second modal opened after the first closed');
  assert.equal(second.sent.length, 0, 'second still held until its own confirmation');

  // Cancel the second: it settles with its original GET.
  doc.getElementById('suzu-subreset-modal-cancel').click();
  assert.equal(second.sent.length, 1);
  assert.equal(second.sent[0].method, 'GET');
  assert.equal(doc.getElementById('suzu-subreset-modal'), null, 'all modals closed, nothing left hanging');
});

// ---- F-T-03-14 (R2-P3-082): layer 1 also captures the ja card/button ----
test('layer 1 (ja): Japanese card title + reset button opens the modal', async (t) => {
  const markup = '<div class="n-card">'
    + '<div class="n-card-header"><span class="n-card-header__main">サブスクリプション情報のリセット</span></div>'
    + '<div class="n-card__content"><button type="button" class="n-button n-button--error-type" id="ja-reset">リセット</button></div>'
    + '</div>';
  const { window } = setup(t, markup);
  const doc = window.document;
  let stock = 0;
  doc.getElementById('ja-reset').addEventListener('click', () => { stock++; });
  doc.getElementById('ja-reset').click();
  assert.equal(stock, 0, 'stock handler never ran');
  assert.ok(doc.getElementById('suzu-subreset-modal-password'), 'modal opened for the ja card');
});

// ---- F-T-03-16/17 (R2-P3-082): dark modal colours; password wiped on done ----
test('dark theme: modal uses the dark palette and showDone wipes the password value', async (t) => {
  const { window } = setup(t, CARD);
  const doc = window.document;
  doc.documentElement.classList.add('dark');
  doc.getElementById('stock-reset').click();
  const panel = doc.querySelector('#suzu-subreset-modal > div');
  assert.match(panel.getAttribute('style'), /#1B1E25/i, 'dark panel background, not hard-coded white');
  const pw = doc.getElementById('suzu-subreset-modal-password');
  window.__fetchQueue.push({
    status: 200,
    body: { status: 'success', message: 'success',
      data: { subscribe_url: 'https://sub.example/s/dark', client_update_notice: null }, error: null },
  });
  pw.value = 'secret-pw';
  doc.getElementById('suzu-subreset-modal-confirm').click();
  await flush(); await flush();
  assert.match(doc.getElementById('suzu-subreset-modal-result').textContent, /sub\.example\/s\/dark/);
  assert.equal(pw.value, '', 'password value wiped from the DOM once done (F-T-03-17)');
  assert.equal(pw.style.display, 'none');
});

// ---- F-T-03-18 (R2-P3-082): copy button reports success and failure ----
test('guidance result copy button surfaces clipboard success/failure', async (t) => {
  const dom = new JSDOM('<!doctype html><html><body><div>'
    + '<ul class="n-list"><li>复制订阅地址</li><li>导入到 Clash</li><li>扫描二维码订阅</li></ul>'
    + '</div></body></html>', { url: 'https://panel.example/#/dashboard', runScripts: 'outside-only' });
  const { window } = dom;
  t.after(() => window.close());
  window.XMLHttpRequest = makeFakeXHR();
  const queue = [
    { status: 200, body: { status: 'success', data: { token_migration: { needed: true, migrated_at: null } } } },
    { status: 200, body: { status: 'success', data: { subscribe_url: 'https://sub.example/s/cp', client_update_notice: null } } },
  ];
  window.fetch = () => { const n = queue.shift(); return Promise.resolve({ status: n.status, json: () => Promise.resolve(n.body) }); };
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
    JSON.stringify({ value: 'Bearer x', time: Date.now(), expire: Date.now() + 3600000 }));
  window.eval(script);
  const doc = window.document;
  await flush(); await flush();
  const pwInput = doc.getElementById('suzu-subreset-password');
  assert.ok(pwInput, 'guidance block rendered');
  pwInput.value = 'pw';
  doc.getElementById('suzu-subreset-go').click();
  await flush(); await flush();
  const copyBtn = doc.getElementById('suzu-subreset-copy');
  assert.ok(copyBtn, 'result block with copy button rendered');
  let mode = 'reject';
  Object.defineProperty(window.navigator, 'clipboard', {
    configurable: true,
    value: { writeText: () => (mode === 'reject' ? Promise.reject(new Error('denied')) : Promise.resolve()) },
  });
  copyBtn.click();
  await flush(); await flush();
  assert.match(copyBtn.textContent, /复制失败/, 'rejection is surfaced, not silent');
  mode = 'resolve';
  copyBtn.click();
  await flush(); await flush();
  assert.equal(copyBtn.textContent, '已复制', 'success is surfaced');
});
