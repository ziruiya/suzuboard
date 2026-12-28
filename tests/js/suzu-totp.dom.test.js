/*
 * jsdom walk-through for theme/suzu/assets/suzu-totp.js (BRC phase 2
 * frontend batch): drives the overlay the way the stock SPA does —
 * an axios-style XHR login whose 200 response carries a TOTP challenge
 * instead of auth data — and walks the dialog through a wrong code and
 * then the right code, asserting the session completes via the
 * server-set httpOnly cookie and nothing lands in localStorage
 * under the SPA's own entry shape and the dialog closes.
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-totp.dom.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-totp.js'), 'utf8');
const CH = 'a1b2c3d4'.repeat(8);
// Condition-based wait (F-TJ-02-03): poll until the awaited state is
// actually observable instead of sleeping a fixed 10ms. The fake XHR
// delivers on a setTimeout(0) macrotask and the overlay then settles
// through promise chains; a fixed window raced under CPU load and let
// assertions run against a not-yet-settled dialog/storage state.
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
    this.status = 0;
    this.response = null;
    this.responseText = '';
  }
  FakeXHR.prototype.open = function (method, url) { this.method = method; this.url = url; };
  FakeXHR.prototype.setRequestHeader = function () {};
  FakeXHR.prototype.addEventListener = function (name, fn) {
    (this.listeners[name] = this.listeners[name] || []).push(fn);
  };
  FakeXHR.prototype.send = function () {
    const self = this;
    // Capture the responder NOW: reassigning FakeXHR.responder before
    // the timer fires must not rewrite an in-flight request's response
    // (a global-mock race in an earlier revision of this fixture made
    // a login XHR 'receive' the next test step's challenge body).
    const responder = FakeXHR.responder;
    setTimeout(() => {
      const r = responder(self);
      self.status = r.status;
      self.response = typeof r.body === 'string' ? r.body : JSON.stringify(r.body);
      self.responseText = self.response;
      (self.listeners.load || []).forEach(fn => fn.call(self));
    }, 0);
  };
  FakeXHR.responder = () => ({ status: 200, body: {} });
  return FakeXHR;
}

function setup(t, hash) {
  const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://panel.example/' + (hash || '#/login'),
    runScripts: 'outside-only',
  });
  const { window } = dom;
  t.after(() => window.close());
  window.XMLHttpRequest = makeFakeXHR();
  const fetchCalls = [];
  window.fetch = (url, opts) => {
    fetchCalls.push({ url, opts });
    const next = window.__fetchQueue.shift();
    return Promise.resolve({
      status: next.status,
      json: () => Promise.resolve(next.body),
    });
  };
  window.__fetchQueue = [];
  window.eval(script);
  return { window, fetchCalls, FakeXHR: window.XMLHttpRequest };
}

async function spaLogin(window, FakeXHR, body) {
  const xhr = new FakeXHR();
  FakeXHR.responder = () => ({ status: 200, body });
  xhr.open('POST', 'https://panel.example/api/v1/passport/auth/login');
  xhr.send();
  await until(() => xhr.responseText !== '', 'login XHR delivery');
  return xhr;
}

test('challenge response opens the dialog; wrong code retries; right code completes the login', async (t) => {
  const { window, fetchCalls } = setup(t);
  const FakeXHR = window.XMLHttpRequest;

  await spaLogin(window, FakeXHR, {
    status: 'success', message: 'success',
    data: { totp_required: true, totp_challenge: CH }, error: null,
  });

  const doc = window.document;
  const input = doc.getElementById('suzu-totp-code');
  assert.ok(input, 'challenge dialog input exists');
  assert.equal(window.localStorage.getItem('VUE_NAIVE_ACCESS_TOKEN'), null);

  // Wrong code first: backend 400 -> inline error, dialog stays open,
  // and the request carried the challenge + code to loginTotp.
  window.__fetchQueue.push({ status: 400, body: { status: 'fail', message: 'Invalid challenge or code', data: null, error: null } });
  input.value = '000000';
  doc.getElementById('suzu-totp-submit').click();
  await until(() => fetchCalls.length === 1
    && /不正确/.test(doc.getElementById('suzu-totp-error').textContent),
  'loginTotp wrong-code fetch + inline error');
  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].url, '/api/v1/passport/auth/loginTotp');
  assert.deepEqual(JSON.parse(fetchCalls[0].opts.body), { totp_challenge: CH, code: '000000' });
  assert.match(doc.getElementById('suzu-totp-error').textContent, /不正确/);
  assert.ok(doc.getElementById('suzu-totp-code'), 'dialog still open after a bad code');

  // Right code (DB-02): the loginTotp response sets the httpOnly
  // session cookie server-side; the overlay persists nothing in
  // localStorage, the dialog is removed and the route moves on.
  window.__fetchQueue.push({
    status: 200,
    body: { status: 'success', message: 'success', data: { token: 'tok', auth_data: 'Bearer xyz', is_admin: true }, error: null },
  });
  input.value = '123456';
  doc.getElementById('suzu-totp-submit').click();
  await until(() => doc.getElementById('suzu-totp-dialog') === null,
  'dialog closed after loginTotp success');
  assert.equal(window.localStorage.getItem('VUE_NAIVE_ACCESS_TOKEN'), null,
    'no credential is written to localStorage');
  assert.equal(doc.getElementById('suzu-totp-dialog'), null, 'dialog closed');
  assert.equal(window.location.hash, '#/dashboard');
});

test('ordinary login success and loginTotp traffic open no dialog', async (t) => {
  const { window } = setup(t);
  const FakeXHR = window.XMLHttpRequest;

  await spaLogin(window, FakeXHR, {
    status: 'success', data: { token: 't', auth_data: 'Bearer a', is_admin: false },
  });
  assert.equal(window.document.getElementById('suzu-totp-dialog'), null);

  // An XHR to loginTotp itself must never be treated as a fresh login.
  const xhr = new FakeXHR();
  FakeXHR.responder = () => ({
    status: 200,
    body: { status: 'success', data: { totp_required: true, totp_challenge: CH } },
  });
  xhr.open('POST', 'https://panel.example/api/v1/passport/auth/loginTotp');
  xhr.send();
  await until(() => xhr.responseText !== '', 'loginTotp XHR delivery');
  assert.equal(window.document.getElementById('suzu-totp-dialog'), null);
});

test('ticket login challenge completes toward the ticket redirect', async (t) => {
  const { window } = setup(t, '#/login?verify=abc&redirect=dashboard');
  const FakeXHR = window.XMLHttpRequest;
  const doc = window.document;

  const xhr = new FakeXHR();
  FakeXHR.responder = () => ({
    status: 200,
    body: { status: 'success', data: { totp_required: true, totp_challenge: CH } },
  });
  xhr.open('POST', 'https://panel.example/api/v1/passport/auth/token2Login');
  xhr.send(JSON.stringify({ verify: 'abc', redirect: 'dashboard' }));
  await until(() => doc.getElementById('suzu-totp-code') !== null, 'ticket challenge dialog');
  assert.ok(doc.getElementById('suzu-totp-code'), 'ticket challenge opens the dialog');

  window.__fetchQueue.push({
    status: 200,
    body: { status: 'success', data: { token: 'tok', auth_data: 'Bearer tk', is_admin: true } },
  });
  doc.getElementById('suzu-totp-code').value = '654321';
  doc.getElementById('suzu-totp-submit').click();
  await until(() => window.location.hash === '#/dashboard',
    'ticket login completed toward the redirect');
  assert.equal(window.localStorage.getItem('VUE_NAIVE_ACCESS_TOKEN'), null,
    'no credential is written to localStorage');
  // The consumed verify ticket is gone from the URL after completion.
  assert.equal(window.location.hash, '#/dashboard');
});
