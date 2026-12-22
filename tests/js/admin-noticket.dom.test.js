'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../public/suzu-assets/admin-noticket.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function setup(t, markup) {
  const { window } = new JSDOM(markup, {
    url: 'https://www.example.com/admin-test#/user/manage',
    runScripts: 'outside-only',
  });
  t.after(() => window.close());
  window.eval(script);
  return window;
}

test('hides the native ticket menu item, keeps sibling entries', async (t) => {
  const window = setup(t, `
    <ul>
      <li id="a-user"><a href="#/user/manage">用户管理</a></li>
      <li id="a-ticket"><a href="#/user/ticket">工单管理</a></li>
    </ul>
  `);
  await flush();
  const doc = window.document;
  assert.equal(doc.getElementById('a-ticket').style.display, 'none');
  assert.notEqual(doc.getElementById('a-user').style.display, 'none');
});

test('hides the dashboard pending-ticket card only', async (t) => {
  const window = setup(t, `
    <div class="grid">
      <div class="card" id="card-ticket"><div>待处理工单</div><div>3</div></div>
      <div class="card" id="card-users"><div>今日注册</div><div>5</div></div>
    </div>
  `);
  await flush();
  const doc = window.document;
  assert.equal(doc.getElementById('card-ticket').style.display, 'none');
  assert.notEqual(doc.getElementById('card-users').style.display, 'none');
});
