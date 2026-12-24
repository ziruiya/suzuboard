/*
 * Node unit tests for theme/suzu/assets/api-base.js (FIX-F2 / FA-06):
 * multi-base API failover — list parsing, health probing, fastest-healthy
 * racing, failure switching and the cached-winner rules.
 * Run: node tests/js/api-base.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const api = require(path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'api-base.js'));

function makeStorage(initial) {
  const map = new Map(Object.entries(initial || {}));
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
    _map: map,
  };
}

function jsonResponse({ ok = true, status = 200, payload = { data: { app_url: 'x' } }, contentType = 'application/json; charset=utf-8', delay = 0 } = {}) {
  return new Promise((resolve) => {
    setTimeout(() => {
      resolve({
        ok,
        status,
        headers: { get: (name) => (name.toLowerCase() === 'content-type' ? contentType : null) },
        json: () => Promise.resolve(payload),
      });
    }, delay);
  });
}

async function run() {
  /* ---- normalizeApiBaseUrl ---- */
  assert.strictEqual(api.normalizeApiBaseUrl(' https://a.example.com/ '), 'https://a.example.com');
  assert.strictEqual(api.normalizeApiBaseUrl('https://a.example.com///'), 'https://a.example.com');
  assert.strictEqual(api.normalizeApiBaseUrl(''), '');
  assert.strictEqual(api.normalizeApiBaseUrl(null), '');
  assert.strictEqual(api.normalizeApiBaseUrl('/'), '');

  /* ---- withTrailingSlash (routerBase contract of the SPA bundle) ---- */
  assert.strictEqual(api.withTrailingSlash('https://a.example.com'), 'https://a.example.com/');
  assert.strictEqual(api.withTrailingSlash('https://a.example.com/'), 'https://a.example.com/');
  assert.strictEqual(api.withTrailingSlash(''), '/');
  assert.strictEqual(api.withTrailingSlash('/'), '/');

  /* ---- getStaticApiBaseUrls: array / comma string / missing ---- */
  assert.deepStrictEqual(
    api.getStaticApiBaseUrls({ static_base_urls: ['https://a.example.com/', ' https://b.example.com ', ''] }),
    ['https://a.example.com', 'https://b.example.com']);
  assert.deepStrictEqual(
    api.getStaticApiBaseUrls({ static_base_urls: 'https://a.example.com, https://b.example.com/' }),
    ['https://a.example.com', 'https://b.example.com']);
  assert.deepStrictEqual(api.getStaticApiBaseUrls({}), []);
  assert.deepStrictEqual(api.getStaticApiBaseUrls(null), []);
  // The shipped default must contain no loopback/sample address anywhere.
  assert.deepStrictEqual(api.getStaticApiBaseUrls({ static_base_urls: [] }), []);

  /* ---- buildApiCheckUrl ---- */
  assert.strictEqual(
    api.buildApiCheckUrl('https://a.example.com/'),
    'https://a.example.com/api/v1/guest/comm/config');
  assert.strictEqual(
    api.buildApiCheckUrl('https://a.example.com', { check_path: 'healthz' }),
    'https://a.example.com/healthz');

  /* ---- getAvailableApiUrl: cached winner rules ---- */
  {
    const storage = makeStorage({ [api.STORAGE_KEY]: 'https://b.example.com/' });
    const config = { static_base_urls: ['https://a.example.com', 'https://b.example.com'] };
    assert.strictEqual(api.getAvailableApiUrl(config, storage), 'https://b.example.com');
  }
  {
    // Stale cached winner (no longer configured) is dropped, first entry wins.
    const storage = makeStorage({ [api.STORAGE_KEY]: 'https://gone.example.com' });
    const config = { static_base_urls: ['https://a.example.com', 'https://b.example.com'] };
    assert.strictEqual(api.getAvailableApiUrl(config, storage), 'https://a.example.com');
    assert.strictEqual(storage.getItem(api.STORAGE_KEY), null);
  }
  assert.strictEqual(api.getAvailableApiUrl({ static_base_urls: [] }, makeStorage()), '');

  /* ---- shouldCheckApiAvailability ---- */
  {
    const two = { static_base_urls: ['https://a.example.com', 'https://b.example.com'] };
    assert.strictEqual(api.shouldCheckApiAvailability(two, makeStorage()), true);
    assert.strictEqual(api.shouldCheckApiAvailability(
      { static_base_urls: ['https://a.example.com'] }, makeStorage()), false);
    assert.strictEqual(api.shouldCheckApiAvailability(
      { ...two, check_enabled: false }, makeStorage()), false);
    assert.strictEqual(api.shouldCheckApiAvailability(
      { ...two, url_mode: 'auto' }, makeStorage()), false);
    // Valid cached winner suppresses probing (friend apiConfig behaviour).
    const storage = makeStorage({ [api.STORAGE_KEY]: 'https://b.example.com' });
    assert.strictEqual(api.shouldCheckApiAvailability(two, storage), false);
  }

  /* ---- checkSingleApi: payload validation ---- */
  {
    const okFetch = () => jsonResponse({});
    const r = await api.checkSingleApi('https://a.example.com', { fetchImpl: okFetch });
    assert.strictEqual(r.ok, true);
    assert.strictEqual(r.status, 200);
    assert.strictEqual(r.url, 'https://a.example.com');
  }
  {
    // HTTP 200 but no `data` object payload -> not a healthy API base.
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => jsonResponse({ payload: { hello: 'world' } }),
    });
    assert.strictEqual(r.ok, false);
  }
  {
    // Non-JSON content type -> not healthy.
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => jsonResponse({ contentType: 'text/html' }),
    });
    assert.strictEqual(r.ok, false);
  }
  {
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => jsonResponse({ ok: false, status: 502 }),
    });
    assert.strictEqual(r.ok, false);
    assert.strictEqual(r.status, 502);
  }
  {
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => Promise.reject(new Error('network down')),
    });
    assert.strictEqual(r.ok, false);
    assert.strictEqual(r.status, 0);
  }
  {
    // Timeout: fetch that never resolves within the budget.
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => new Promise(() => {}),
      timeoutMs: 20,
    });
    assert.strictEqual(r.ok, false);
    assert.strictEqual(r.message, 'timeout');
  }

  /* ---- selectAvailableApiBase: race + failover ---- */
  {
    // Faster healthy base beats the slower primary. Latency is driven
    // by the injected clock, not wall-clock timers (F-TJ-01-08): both
    // probes start at 0, a's response is stamped 40, b's is stamped 5.
    const immediate = () => Promise.resolve({
      ok: true, status: 200,
      headers: { get: (name) => (name.toLowerCase() === 'content-type' ? 'application/json; charset=utf-8' : null) },
      json: () => Promise.resolve({ data: { app_url: 'x' } }),
    });
    const ticks = [0, 0, 40, 5];
    const nowImpl = () => (ticks.length ? ticks.shift() : 5);
    const sel = await api.selectAvailableApiBase(
      ['https://a.example.com', 'https://b.example.com'], { fetchImpl: immediate, nowImpl });
    assert.strictEqual(sel.url, 'https://b.example.com');
    assert.strictEqual(sel.results.length, 2);
  }
  {
    // Primary dead -> healthy secondary is selected (failover).
    const fetchImpl = (url) => url.startsWith('https://a.example.com')
      ? Promise.reject(new Error('dead'))
      : jsonResponse({ delay: 1 });
    const sel = await api.selectAvailableApiBase(
      ['https://a.example.com', 'https://b.example.com'], { fetchImpl });
    assert.strictEqual(sel.url, 'https://b.example.com');
  }
  {
    // All dead -> null (caller keeps the configured primary).
    const sel = await api.selectAvailableApiBase(
      ['https://a.example.com', 'https://b.example.com'],
      { fetchImpl: () => Promise.reject(new Error('dead')) });
    assert.strictEqual(sel, null);
  }
  assert.strictEqual(await api.selectAvailableApiBase([], {}), null);

  /* ---- resolveRouterBase: synchronous initial selection ---- */
  {
    const settings = { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } };
    assert.strictEqual(api.resolveRouterBase(settings, makeStorage()), 'https://a.example.com/');
    const storage = makeStorage({ [api.STORAGE_KEY]: 'https://b.example.com' });
    assert.strictEqual(api.resolveRouterBase(settings, storage), 'https://b.example.com/');
    // No list configured -> same-origin default, never a sample address.
    assert.strictEqual(api.resolveRouterBase({ api: { static_base_urls: [] } }, makeStorage()), '/');
    assert.strictEqual(api.resolveRouterBase({}, makeStorage()), '/');
  }

  /* ---- bootstrap: dead primary triggers exactly one guarded reload ---- */
  {
    const storage = makeStorage();
    let reloads = 0;
    const win = {
      settings: { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } },
      location: { reload: () => { reloads += 1; } },
    };
    const fetchImpl = (url) => url.startsWith('https://a.example.com')
      ? Promise.reject(new Error('dead'))
      : jsonResponse({ delay: 1 });
    const res = await api.bootstrap(win, { storage, fetchImpl });
    assert.strictEqual(win.routerBase, 'https://a.example.com/');
    assert.strictEqual(res.probed, true);
    assert.strictEqual(res.url, 'https://b.example.com');
    assert.strictEqual(storage.getItem(api.STORAGE_KEY), 'https://b.example.com');
    assert.strictEqual(reloads, 1);

    // Next load starts on the cached winner synchronously and does not probe.
    const win2 = {
      settings: { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } },
      location: { reload: () => { reloads += 1; } },
    };
    const res2 = await api.bootstrap(win2, { storage, fetchImpl });
    assert.strictEqual(win2.routerBase, 'https://b.example.com/');
    assert.strictEqual(res2.probed, false);
    assert.strictEqual(reloads, 1);
  }
  {
    // Slower-but-alive primary: no reload, winner only cached for next load.
    const storage = makeStorage();
    let reloads = 0;
    const win = {
      settings: { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } },
      location: { reload: () => { reloads += 1; } },
    };
    const immediate = () => Promise.resolve({
      ok: true, status: 200,
      headers: { get: (name) => (name.toLowerCase() === 'content-type' ? 'application/json; charset=utf-8' : null) },
      json: () => Promise.resolve({ data: { app_url: 'x' } }),
    });
    const ticks = [0, 0, 40, 5];
    const nowImpl = () => (ticks.length ? ticks.shift() : 5);
    const res = await api.bootstrap(win, { storage, fetchImpl: immediate, nowImpl });
    assert.strictEqual(res.url, 'https://b.example.com');
    assert.strictEqual(storage.getItem(api.STORAGE_KEY), 'https://b.example.com');
    assert.strictEqual(reloads, 0);
  }
  {
    // Single-base config: bootstrap is a no-op beyond the sync selection.
    const win = { settings: { api: { static_base_urls: [] } } };
    const res = await api.bootstrap(win, { storage: makeStorage() });
    assert.strictEqual(win.routerBase, '/');
    assert.strictEqual(res.probed, false);
  }

  console.log('api-base.test.js: all assertions passed');
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
