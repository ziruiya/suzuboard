/*
 * R2-P3-082 walk-through for suzu-login.js / suzu-login.css fixes:
 *   F-T-03-04 — vi/ko/ru/fa locales get their OWN dicts, not en fallback
 *   F-T-03-05 — a title rewrite with no body mutation is still corrected
 *   F-T-03-06 — inserted nodes are built via textContent (no HTML sink)
 *   F-T-03-02 — footer children are tagged by content, not position
 *   F-T-03-01/03 — CSS source pins (no spec provenance; deduped rules)
 * Run: NODE_PATH=<jsdom_modules> node tests/js/suzu-login-r2p3082.dom.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-login.js'), 'utf8');
const css = fs.readFileSync(
  path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-login.css'), 'utf8');
const wait = (ms) => new Promise(r => setTimeout(r, ms));

// Footer row deliberately puts the LANGUAGE cell FIRST and the links
// cell SECOND — the exact arrangement the old positional CSS got
// wrong (it hid the first child and floated the last child).
const MARKUP = `<!doctype html><html><head><title>Login | Suzu</title></head><body>
<div class="outer"><div class="n-card"><div class="n-card__content"><div class="p-6">
  <div class="text-center"><img src="/logo.png"></div>
  <div class="mt-5"><input type="email"></div>
  <div class="mt-5"><input type="password"></div>
  <div class="mt-5"><button class="n-button n-button--primary-type h-9" type="button">Đăng nhập</button></div>
</div>
  <div class="flex justify-between">
    <div class="lang-cell"><button type="button">Tiếng Việt</button></div>
    <div class="links-cell"><a href="#/forgetpassword">Quên mật khẩu?</a></div>
  </div>
</div></div></div>
</body></html>`;

function setup(t) {
  const dom = new JSDOM(MARKUP, { url: 'https://panel.example/#/login', runScripts: 'outside-only' });
  const { window } = dom;
  t.after(() => window.close());
  window.settings = { title: 'Suzu' };
  window.localStorage.setItem('VUE_NAIVE_LOCALE', JSON.stringify({ value: 'vi-VN' }));
  window.eval(script);
  return window;
}

test('vi locale: inserted texts come from the vi dict, not the en fallback', async (t) => {
  const window = setup(t);
  await wait(50);
  const doc = window.document;
  assert.equal(doc.querySelector('.suzu-form-title').textContent, 'Chào mừng trở lại');
  assert.equal(doc.querySelector('.suzu-brand-sub').textContent, 'Kết nối an toàn · Quản lý dễ dàng');
  assert.equal(doc.querySelector('.suzu-field-label-row .suzu-field-label').textContent, 'Mật khẩu');
  assert.equal(doc.title, 'Đăng nhập | Suzu', 'vi title word used');
});

test('footer children are tagged by content: button cell = lang, other = links', async (t) => {
  const window = setup(t);
  await wait(50);
  const doc = window.document;
  assert.ok(doc.querySelector('.lang-cell').classList.contains('suzu-footer-lang'),
    'the cell holding a button is the language cell wherever it sits');
  assert.ok(doc.querySelector('.links-cell').classList.contains('suzu-footer-links'),
    'the non-button cell is the links cell wherever it sits');
});

test('title rewrite without any body mutation is corrected (title observer)', async (t) => {
  const window = setup(t);
  await wait(50);
  const doc = window.document;
  assert.equal(doc.title, 'Đăng nhập | Suzu');
  doc.title = '登录 | Suzu'; // stock router re-composing from zh meta, DOM untouched
  await wait(300);
  assert.equal(doc.title, 'Đăng nhập | Suzu', 'fixTitle re-applied after the silent title change');
});

test('source pins: no HTML-string sink in suzu-login.js; CSS deduped + de-provenanced', () => {
  assert.ok(!script.includes('innerHTML'), 'suzu-login.js contains no innerHTML sink (F-T-03-06)');
  assert.ok(!css.includes('GPT'), 'login css carries no internal spec provenance (F-T-03-01)');
  assert.ok(css.includes('html.suzu-login .suzu-brand,\nhtml.suzu-auth .suzu-brand'),
    'brand rule is shared by both scopes, defined once (F-T-03-03)');
  assert.ok(css.includes('html.suzu-login .suzu-form-title,\nhtml.suzu-auth .suzu-form-title'),
    'form-title rule is shared by both scopes, defined once (F-T-03-03)');
  assert.equal(css.split('font-size: 22px').length - 1, 1, 'the shared form-title body appears exactly once');
  assert.ok(css.includes('div.suzu-footer-links { display: none; }'), 'links cell hidden by class (F-T-03-02)');
  assert.ok(!css.includes('div.flex.justify-between > div:first-child'), 'no positional footer selector remains');
  assert.ok(!css.includes('div.flex.justify-between > div:last-child'), 'no positional footer selector remains');
});
