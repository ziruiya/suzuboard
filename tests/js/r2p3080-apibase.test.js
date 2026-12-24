/*
 * R2-P3-080 regression tests for theme/suzu/assets/api-base.js:
 *  F-T-01-18 http:// bases are never probed or selected;
 *  F-T-01-19 timeout aborts the underlying fetch and a settled probe
 *            clears its timer;
 *  F-T-01-20 manual recheck clears the one-shot reload guard.
 * Run: node tests/js/r2p3080-apibase.test.js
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

function jsonResponse({ delay = 0 } = {}) {
  return new Promise((resolve) => {
    setTimeout(() => {
      resolve({
        ok: true,
        status: 200,
        headers: { get: (name) => (name.toLowerCase() === 'content-type' ? 'application/json' : null) },
        json: () => Promise.resolve({ data: { app_url: 'x' } }),
      });
    }, delay);
  });
}

async function run() {
  /* ---- F-T-01-18: http bases are not probe candidates ---- */
  assert.strictEqual(api.isSecureProbeBase('http://a.example.com'), false);
  assert.strictEqual(api.isSecureProbeBase('https://a.example.com'), true);
  assert.strictEqual(api.isSecureProbeBase('/api'), true);
  assert.strictEqual(api.isSecureProbeBase('a.example.com'), false);

  {
    // Only-http list: no availability check is even started.
    const cfg = { static_base_urls: ['http://a.example.com', 'http://b.example.com'] };
    assert.strictEqual(api.shouldCheckApiAvailability(cfg, makeStorage()), false);
    const mixed = { static_base_urls: ['http://a.example.com', 'https://b.example.com'] };
    assert.strictEqual(api.shouldCheckApiAvailability(mixed, makeStorage()), true);
  }
  {
    // checkSingleApi refuses http without touching the network layer.
    let calls = 0;
    const r = await api.checkSingleApi('http://a.example.com', {
      fetchImpl: () => { calls += 1; return jsonResponse(); },
    });
    assert.strictEqual(r.ok, false);
    assert.strictEqual(r.message, 'insecure http base skipped');
    assert.strictEqual(calls, 0);
  }
  {
    // Selection never returns the http base even when it is "fastest".
    const fetchImpl = (url) => url.startsWith('http:')
      ? jsonResponse({ delay: 0 })
      : jsonResponse({ delay: 5 });
    const sel = await api.selectAvailableApiBase(
      ['http://a.example.com', 'https://b.example.com'], { fetchImpl });
    assert.strictEqual(sel.url, 'https://b.example.com');
  }

  /* ---- F-T-01-19: timeout aborts; settled probe clears the timer ---- */
  {
    let seenSignal = null;
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: (url, opts) => { seenSignal = opts && opts.signal; return new Promise(() => {}); },
      timeoutMs: 20,
    });
    assert.strictEqual(r.ok, false);
    assert.strictEqual(r.message, 'timeout');
    assert.ok(seenSignal, 'fetch must receive an AbortSignal');
    assert.strictEqual(seenSignal.aborted, true);
  }
  {
    // Probe settles in ~1ms with a 3s budget: the awaited result must
    // arrive immediately and the process must not be held by the timer
    // (this file exiting promptly is the observable evidence).
    const started = Date.now();
    const r = await api.checkSingleApi('https://a.example.com', {
      fetchImpl: () => jsonResponse({ delay: 1 }),
      timeoutMs: 3000,
    });
    assert.strictEqual(r.ok, true);
    assert.ok(Date.now() - started < 3000, 'result must not wait for the timeout');
  }

  /* ---- F-T-01-20: recheck clears the reload guard ---- */
  {
    const storage = makeStorage({ [api.RELOAD_GUARD_KEY]: '1' });
    let reloads = 0;
    const win = {
      settings: { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } },
      location: { reload: () => { reloads += 1; } },
    };
    const fetchImpl = (url) => url.startsWith('https://a.example.com')
      ? Promise.reject(new Error('dead'))
      : jsonResponse({ delay: 1 });
    const res = await api.recheck(win, { storage, fetchImpl });
    assert.strictEqual(res.probed, true);
    assert.strictEqual(res.url, 'https://b.example.com');
    // Guard was cleared by recheck, so the dead in-use base triggers
    // the guarded reload again (bootstrap alone would have skipped it).
    assert.strictEqual(reloads, 1);
  }
  {
    // Control: bootstrap with the guard still set does NOT reload.
    const storage = makeStorage({ [api.RELOAD_GUARD_KEY]: '1' });
    let reloads = 0;
    const win = {
      settings: { api: { static_base_urls: ['https://a.example.com', 'https://b.example.com'] } },
      location: { reload: () => { reloads += 1; } },
    };
    const fetchImpl = (url) => url.startsWith('https://a.example.com')
      ? Promise.reject(new Error('dead'))
      : jsonResponse({ delay: 1 });
    await api.bootstrap(win, { storage, fetchImpl });
    assert.strictEqual(reloads, 0);
  }

  console.log('r2p3080-apibase: all assertions passed');
}

run().catch((e) => { console.error(e); process.exit(1); });
