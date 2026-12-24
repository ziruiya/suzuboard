'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const views = path.join(__dirname, '../../resources/views/admin');
const tokenReader = readFileSync(path.join(views, 'partials/api-token.blade.php'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function element(attributes = {}) {
  let html = '';
  let children = [];
  const classes = new Set();
  return {
    value: '',
    addEventListener(event, fn) { this[event] = fn; },
    getAttribute(name) { return attributes[name]; },
    set innerHTML(value) {
      html = value;
      children = Array.from(value.matchAll(/<(button|tr)([^>]*)>/g), ([, tag, attrs]) => ({
        tag,
        item: element(Object.fromEntries(Array.from(attrs.matchAll(/([\w-]+)="([^"]*)"/g), ([, key, val]) => [key, val]))),
      }));
    },
    get innerHTML() { return html; },
    querySelectorAll(selector) {
      return children.filter(({ tag, item }) => selector.startsWith('[')
        ? item.getAttribute(selector.slice(1, -1)) !== undefined
        : tag === selector).map(({ item }) => item);
    },
    classList: {
      add: name => classes.add(name),
      remove: name => classes.delete(name),
      contains: name => classes.has(name),
    },
  };
}

function page(name, storage = new Map(), cookie = 'suzu_auth_session=admin-session') {
  const blade = readFileSync(path.join(views, name + '.blade.php'), 'utf8');
  const blocks = Array.from(blade.matchAll(/<script>([\s\S]*?)<\/script>/g), m => m[1]);
  const targets = blocks.filter(b => b.includes("@include('admin.partials.api-token')"));
  assert.equal(targets.length, 1, name + ': exactly one script block must carry the api-token include');
  const source = targets[0]
    .replace(/@json\(\$apiBase, [^)]+\)/, '"/api"')
    .replace('@json($roleUrl)', '"/role"')
    .replace("@include('admin.partials.api-token')", tokenReader);
  const elements = new Map();
  const pending = [];
  function get(id) {
    if (!elements.has(id)) elements.set(id, element());
    return elements.get(id);
  }
  function take(url) {
    const index = pending.findIndex(request => request.url === '/api' + url);
    assert.notEqual(index, -1, 'missing request for ' + url);
    return pending.splice(index, 1)[0];
  }
  async function respond(url, data) {
    take(url).respond(data);
    await flush();
  }

  vm.runInNewContext(source, {
    confirm: () => true,
    document: { getElementById: get, cookie },
    localStorage: {
      getItem: key => storage.get(key) ?? null,
      removeItem: key => storage.delete(key),
    },
    fetch: (url, options) => new Promise(resolve => {
      pending.push({
        url, options,
        respond: data => resolve({ json: () => ({ status: 'success', data }) }),
      });
    }),
  });

  return { get, pending, take, respond };
}

function machine(id) {
  return {
    id, name: 'Machine ' + id, role: 'relay', relay_status: 'DISABLED',
    rule_count: 0, limits: {}, traffic_today: {}, traffic_month: {},
  };
}

function rule(id) {
  return { id, rule_code: 'Rule ' + id, enabled: true, traffic_today: {}, traffic_month: {} };
}

async function relayDetail(panel, id) {
  await panel.respond('/rules?machine_id=' + id, [rule(id * 10)]);
  await panel.respond('/outbox?machine_id=' + id, [{ version: id * 100 }]);
  await panel.respond('/audit?machine_id=' + id, [{ action: 'Audit ' + id }]);
  await panel.respond('/nodes', [{ id, name: 'Node ' + id }]);
}

test('relay selection discards late reads and stale controls and keeps write refreshes on their original selection', async () => {
  const panel = page('relay-management');
  await panel.respond('/machines', [machine(1), machine(2)]);
  const [first, second] = panel.get('machines-body').querySelectorAll('tr');
  first.click();
  second.click();
  assert.equal(panel.get('btn-add').disabled, true);
  // Resolve the newer node list first even though the URL is shared.
  const oldNodes = panel.take('/nodes');
  await relayDetail(panel, 2);
  assert.equal(panel.get('btn-add').disabled, false);
  await panel.respond('/rules?machine_id=1', [rule(10)]);
  await panel.respond('/outbox?machine_id=1', [{ version: 100 }]);
  await panel.respond('/audit?machine_id=1', [{ action: 'Audit 1' }]);
  oldNodes.respond([{ id: 1, name: 'Node 1' }]);
  await flush();
  assert.match(panel.get('rules-body').innerHTML, /Rule 20/);
  assert.match(panel.get('outbox-body').innerHTML, /v200/);
  assert.match(panel.get('audit-body').innerHTML, /Audit 2/);
  assert.match(panel.get('f-node').innerHTML, /Node 2/);

  const [toggle, drop] = panel.get('rules-body').querySelectorAll('button');
  const [rollback] = panel.get('outbox-body').querySelectorAll('button');
  toggle.click();
  const write = panel.take('/rules/toggle');
  assert.deepEqual(JSON.parse(write.options.body), { id: 20, enabled: false, confirm: true });
  first.click();
  drop.click();
  rollback.click();
  assert.ok(!panel.pending.some(request => request.options.method === 'POST'));
  await relayDetail(panel, 1);
  write.respond(true);
  await flush();
  await panel.respond('/machines', [machine(1), machine(2)]);
  assert.equal(panel.pending.length, 0);
  assert.match(panel.get('rules-body').innerHTML, /Rule 10/);

  panel.get('rules-body').querySelectorAll('button')[1].click();
  const dropFirst = panel.take('/rules/drop');
  assert.equal(JSON.parse(dropFirst.options.body).id, 10);
  dropFirst.respond(true);
  await flush();
  await panel.respond('/machines', [machine(1), machine(2)]);
  await relayDetail(panel, 1);
  assert.equal(panel.pending.length, 0);
});

test('fulfillment captures writes and discards old detail after selection changes', async () => {
  const panel = page('machine-fulfillment');
  const queue = { items: [{ id: 1 }, { id: 2 }] };
  await panel.respond('/queue', queue);
  const [first, second] = panel.get('queue-body').querySelectorAll('[data-open]');
  first.click();
  second.click();
  await panel.respond('/2', { id: 2, status: 'RECLAIM_PENDING', reclaim_steps: ['release'] });
  await panel.respond('/1', { id: 1 });
  assert.match(panel.get('detail-title').textContent, /# 2/);

  const [reclaim] = panel.get('reclaim-steps').querySelectorAll('[data-step]');
  panel.get('btn-purchase').click();
  const write = panel.take('/2/start-purchase');
  first.click();
  assert.ok(panel.get('detail-section').classList.contains('hidden'));
  panel.get('btn-purchase').click();
  reclaim.click();
  assert.ok(!panel.pending.some(request => request.options.method === 'POST'));
  await panel.respond('/1', { id: 1 });
  write.respond(true);
  await flush();
  await panel.respond('/queue', queue);
  assert.equal(panel.pending.length, 0);
  assert.match(panel.get('detail-title').textContent, /# 1/);

  panel.get('btn-verify').click();
  await panel.respond('/1/retry-verify', true);
  await panel.respond('/1', { id: 1 });
  await panel.respond('/queue', queue);
  assert.equal(panel.pending.length, 0);
});

test('standalone requests send no credential header; the session rides the httpOnly cookie (DB-02)', () => {
  // With a live presence cookie the request is marked as an XHR so the
  // server-side bridge can authenticate it from the httpOnly cookie.
  const live = page('relay-management', new Map(), 'suzu_auth_session=fp-1');
  const liveReq = live.take('/machines');
  assert.equal(liveReq.options.headers.Authorization, undefined);
  assert.equal(liveReq.options.headers['X-Requested-With'], 'XMLHttpRequest');

  // Legacy localStorage envelopes no longer authenticate anything:
  // even with a fresh SPA envelope present, no Authorization header is
  // produced from JS-readable storage.
  const legacy = new Map([['XBOARD_ACCESS_TOKEN', JSON.stringify({ value: 'spa-token', time: Date.now(), expire: Date.now() + 60000 })]]);
  const legacyReq = page('relay-management', legacy, '').take('/machines');
  assert.equal(legacyReq.options.headers.Authorization, undefined);
  assert.equal(legacyReq.options.headers['X-Requested-With'], 'XMLHttpRequest');
});
