'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync(path.join(__dirname, '../../public/suzu-assets/admin-ext.js'), 'utf8');
const marker = '[data-suzu-gov-row]';
const expiresAt = 2000000000;
const flush = () => new Promise(resolve => setImmediate(resolve));

function dialog(id) {
  return `<div role="dialog">
    <div class="text-muted-foreground">用户详情 · ID: ${id}</div>
    <div class="rounded-lg border p-4"></div>
    <div class="rounded-lg border p-4">
      <div class="space-y-0.5">
        ${'<div class="flex items-center"><span>项目</span><span>值</span></div>'.repeat(5)}
      </div>
    </div>
  </div>`;
}

function status(id, gov = null, exempt = false) {
  return { status: 'success', data: { user_id: id, gov, exempt, suppressed_until: null } };
}

const limited = {
  status: 'LIMITED', generation: 1, limit_bps: 102400,
  started_at: expiresAt - 86400, expires_at: expiresAt, released_at: null,
};

function setup(t, markup = dialog(1)) {
  const { window } = new JSDOM(markup, {
    url: 'https://admin.example.test/#/user/manage',
    runScripts: 'outside-only',
  });
  const observers = [];
  const MutationObserver = window.MutationObserver;
  window.MutationObserver = class extends MutationObserver {
    constructor(callback) {
      super(callback);
      observers.push(this);
    }
  };
  t.after(() => {
    observers.forEach(observer => observer.disconnect());
    window.close();
  });
  window.settings = { secure_path: 'admin-test' };
  // DB-02: admin-ext authenticates via the httpOnly cookie; the test
  // seeds only the JS-readable presence fingerprint.
  window.document.cookie = 'suzu_auth_session=test-session';
  Object.defineProperty(window, 'localStorage', {
    value: { getItem: () => null, removeItem: () => {} },
  });

  const requests = [];
  window.fetch = (url, options) => new Promise((resolve, reject) => {
    requests.push({
      url, options, reject,
      respond: (payload, code = 200) =>
        resolve({ ok: code >= 200 && code < 300, status: code, json: async () => payload }),
    });
  });

  let now = Date.now();
  window.Date.now = () => now;
  let nextId = 0;
  const timers = new Map();
  function schedule(callback, delay, repeat) {
    const id = ++nextId;
    timers.set(id, { callback, delay, repeat, due: now + delay });
    return id;
  }
  window.setInterval = (callback, delay) => schedule(callback, delay, true);
  window.setTimeout = (callback, delay) => schedule(callback, delay, false);
  window.clearInterval = window.clearTimeout = id => timers.delete(id);

  async function tick(ms) {
    await flush();
    const end = now + ms;
    while (true) {
      const next = [...timers].filter(([, timer]) => timer.due <= end)
        .sort((a, b) => a[1].due - b[1].due)[0];
      if (!next) break;
      const [id, timer] = next;
      now = timer.due;
      if (timer.repeat) timer.due += timer.delay;
      else timers.delete(id);
      timer.callback();
      await flush();
    }
    now = end;
  }

  window.eval(script);
  const { document } = window;
  return {
    window, document, requests, tick,
    row: () => document.querySelector(marker),
    refreshTimers: () => [...timers.values()].filter(timer => timer.repeat && timer.delay === 10000).length,
    statusUrls: () => requests.filter(request => request.options.method === 'GET').map(request => request.url),
  };
}

const statusUrl = id => '/api/v2/admin-test/user/govStatus?id=' + id;

test('a pending status response cannot update a different user dialog', async t => {
  const app = setup(t);
  await app.tick(150);
  assert.deepEqual(app.statusUrls(), [statusUrl(1)]);
  app.document.body.innerHTML = dialog(2);
  await app.tick(150);
  assert.deepEqual(app.statusUrls(), [statusUrl(1), statusUrl(2)]);
  app.requests[1].respond(status(2, null, true));
  await flush();
  app.requests[0].respond(status(1, limited));
  await flush();
  assert.equal(app.row().dataset.userId, '2');
  assert.match(app.row().textContent, /管理员套餐 · 治理豁免/);
  assert.equal(app.row().querySelector('button'), null);
  assert.equal(app.refreshTimers(), 1);
});

test('closing during release prevents the response from reinjecting a row', async t => {
  const app = setup(t);
  await app.tick(150);
  app.requests[0].respond(status(1, limited));
  await flush();
  app.row().querySelector('button').click();
  assert.equal(app.requests[1].options.method, 'POST');
  app.document.querySelector('[role="dialog"]').remove();
  app.requests[1].respond({ status: 'success', data: { released: true } });
  await app.tick(20150);
  assert.equal(app.row(), null);
  assert.deepEqual(app.statusUrls(), [statusUrl(1)]);
  assert.equal(app.refreshTimers(), 0);
});

test('two candidate dialogs prevent injection', async t => {
  const app = setup(t, dialog(1) + dialog(2));
  await app.tick(20150);
  assert.equal(app.row(), null);
  assert.equal(app.requests.length, 0);
  assert.equal(app.refreshTimers(), 0);
});

test('a failed fetch or invalid status payload removes the owned row', async t => {
  for (const [name, fail] of [
    ['rejected fetch', request => request.reject(new Error('offline'))],
    ['invalid cycle', request => request.respond(status(1, { ...limited, generation: null }))],
  ]) {
    await t.test(name, async subtest => {
      const app = setup(subtest);
      await app.tick(150);
      assert.ok(app.row());
      fail(app.requests[0]);
      await app.tick(20150);
      assert.equal(app.row(), null);
      assert.equal(app.requests.length, 1);
      assert.equal(app.refreshTimers(), 0);
    });
  }
});

test('an idle dialog refreshes after ten seconds without DOM mutations', async t => {
  const app = setup(t);
  await app.tick(150);
  await app.tick(500);
  app.requests[0].respond(status(1, limited));
  await app.tick(9499);
  assert.deepEqual(app.statusUrls(), [statusUrl(1)]);
  await app.tick(1);
  assert.deepEqual(app.statusUrls(), [statusUrl(1), statusUrl(1)]);
  app.requests[1].respond(status(1));
  await flush();
  assert.match(app.row().textContent, /未触发/);
});

test('a 409 displays refresh feedback and reloads the current cycle', async t => {
  const app = setup(t);
  await app.tick(150);
  app.requests[0].respond(status(1, limited));
  await flush();
  app.row().querySelector('button').click();
  assert.equal(app.requests[1].url, '/api/v2/admin-test/user/govRelease');
  assert.equal(app.requests[1].options.method, 'POST');
  assert.deepEqual(JSON.parse(app.requests[1].options.body), { id: 1, generation: 1, expires_at: expiresAt });
  app.requests[1].respond({ status: 'fail' }, 409);
  await flush();
  assert.match(app.row().textContent, /状态已变化，正在刷新…/);
  assert.deepEqual(app.statusUrls(), [statusUrl(1), statusUrl(1)]);
  app.requests[2].respond(status(1, {
    ...limited, generation: 2, limit_bps: 204800, expires_at: expiresAt + 86400,
  }));
  await flush();
  assert.match(app.row().textContent, /自动限速中 · 200 KB\/s/);
  app.row().querySelector('button').click();
  assert.deepEqual(JSON.parse(app.requests[3].options.body), {
    id: 1, generation: 2, expires_at: expiresAt + 86400,
  });
});

test('leaving user management removes the row and clears periodic refresh', async t => {
  const app = setup(t);
  await app.tick(150);
  app.requests[0].respond(status(1, limited));
  await flush();
  assert.ok(app.row());
  assert.equal(app.refreshTimers(), 1);
  app.window.location.hash = '#/dashboard';
  await app.tick(150);
  assert.equal(app.row(), null);
  assert.equal(app.refreshTimers(), 0);
  await app.tick(30000);
  assert.deepEqual(app.statusUrls(), [statusUrl(1)]);
});
