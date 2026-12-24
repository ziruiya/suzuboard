/*
 * Multi-base API failover for the suzu theme (FIX-F2 / FA-06).
 *
 * The stock theme had exactly one API base (window.routerBase) and the
 * shipped env.js even pointed it at a leftover loopback sample address.
 * Deployments may now configure a LIST of API base URLs in
 * window.settings.api.static_base_urls (array or comma-separated string,
 * first entry = primary). This module mirrors the mechanism used by the
 * friend theme's apiConfig utility:
 *
 *   1. every configured base is probed against the guest config endpoint
 *      (default /api/v1/guest/comm/config) with a timeout;
 *   2. a probe only counts as healthy when the response is HTTP 200, has a
 *      JSON content type, and carries an object `data` payload;
 *   3. the fastest healthy base wins and is cached in sessionStorage, so
 *      the next page load starts on the known-good base synchronously;
 *   4. if the base in use for the current load turns out to be dead while
 *      another base is healthy, the winner is cached and the page reloads
 *      exactly once (sessionStorage guard) onto the healthy base.
 *
 * The compiled SPA bundle reads window.routerBase once at startup, so the
 * synchronous part of bootstrap() below (cached winner / first entry)
 * runs from env.js before the bundle executes; the async probe only ever
 * changes the base for the next load, or via the single guarded reload.
 *
 * No real operational hostnames are baked in here or in env.js: the base
 * list is deployment configuration supplied through env.js.
 *
 * Pure helpers are exported for Node unit tests (tests/js/api-base.test.js),
 * following the same UMD pattern as the other suzu theme assets.
 */
'use strict';

(function (global) {
  var STORAGE_KEY = 'suzu_available_api_url';
  var RELOAD_GUARD_KEY = 'suzu_api_base_reload_guard';
  var DEFAULT_CHECK_PATH = '/api/v1/guest/comm/config';
  var DEFAULT_TIMEOUT_MS = 6000;

  function trimEndSlash(url) {
    return String(url).replace(/\/+$/, '');
  }

  function ensureStartSlash(path) {
    var value = String(path || '');
    return value.charAt(0) === '/' ? value : '/' + value;
  }

  function normalizeApiBaseUrl(url) {
    var value = (url === null || url === undefined) ? '' : String(url).trim();
    if (!value) return '';
    return trimEndSlash(value);
  }

  // window.routerBase must keep its trailing slash: the SPA bundle appends
  // "api/v1" to it verbatim.
  function withTrailingSlash(url) {
    var value = normalizeApiBaseUrl(url);
    if (!value) return '/';
    return value + '/';
  }

  // Only https (or same-origin relative) bases may be probed and
  // selected: an http:// base would carry API traffic - auth headers
  // included - in cleartext, so it is never a failover candidate.
  function isSecureProbeBase(url) {
    var value = normalizeApiBaseUrl(url);
    return /^https:\/\//i.test(value) || value.charAt(0) === '/';
  }

  function getApiConfig(settings) {
    return (settings && settings.api) || {};
  }

  function getStaticApiBaseUrls(config) {
    var urls = (config || {}).static_base_urls;
    if (Array.isArray(urls)) {
      return urls.map(normalizeApiBaseUrl).filter(function (u) { return !!u; });
    }
    if (typeof urls === 'string') {
      return urls.split(',').map(normalizeApiBaseUrl).filter(function (u) { return !!u; });
    }
    return [];
  }

  function getApiCheckPath(config) {
    return ensureStartSlash((config || {}).check_path || DEFAULT_CHECK_PATH);
  }

  function buildApiCheckUrl(baseUrl, config) {
    return normalizeApiBaseUrl(baseUrl) + getApiCheckPath(config);
  }

  function safeStorage(win) {
    try {
      return (win || global).sessionStorage || null;
    } catch (e) {
      return null;
    }
  }

  function readStored(storage) {
    if (!storage) return '';
    try {
      return normalizeApiBaseUrl(storage.getItem(STORAGE_KEY) || '');
    } catch (e) {
      return '';
    }
  }

  function writeStored(storage, url) {
    if (!storage) return;
    try {
      storage.setItem(STORAGE_KEY, normalizeApiBaseUrl(url));
    } catch (e) { /* storage unavailable: failover still works per-load */ }
  }

  function clearStored(storage) {
    if (!storage) return;
    try {
      storage.removeItem(STORAGE_KEY);
    } catch (e) { /* ignore */ }
  }

  // The cached winner is only honoured while it is still in the configured
  // list; a stale entry (config changed) is dropped, never followed.
  function getAvailableApiUrl(config, storage) {
    var urls = getStaticApiBaseUrls(config);
    var stored = readStored(storage);
    if (stored && urls.indexOf(stored) !== -1) return stored;
    if (stored) clearStored(storage);
    return urls[0] || '';
  }

  function shouldCheckApiAvailability(config, storage) {
    config = config || {};
    if (config.check_enabled === false) return false;
    if (config.url_mode && config.url_mode !== 'static') return false;
    var urls = getStaticApiBaseUrls(config);
    if (urls.length <= 1) return false;
    var stored = readStored(storage);
    if (stored && urls.indexOf(stored) !== -1) return false;
    if (stored) clearStored(storage);
    return urls.some(isSecureProbeBase);
  }

  function checkSingleApi(baseUrl, deps) {
    deps = deps || {};
    var fetchImpl = deps.fetchImpl ||
      (typeof global.fetch === 'function' ? global.fetch.bind(global) : null);
    var nowImpl = deps.nowImpl || function () { return Date.now(); };
    var timeoutMs = deps.timeoutMs || DEFAULT_TIMEOUT_MS;
    var base = normalizeApiBaseUrl(baseUrl);
    var checkUrl = buildApiCheckUrl(base, deps.config);
    var startedAt = nowImpl();

    if (!fetchImpl) {
      return Promise.resolve({
        url: base, ok: false, status: 0, latency: 0,
        message: 'fetch unavailable'
      });
    }

    if (!isSecureProbeBase(base)) {
      return Promise.resolve({
        url: base, ok: false, status: 0, latency: 0,
        message: 'insecure http base skipped'
      });
    }

    var abortCtor = deps.abortControllerImpl ||
      (typeof global.AbortController === 'function' ? global.AbortController : null);
    var controller = abortCtor ? new abortCtor() : null;

    var probe = Promise.resolve()
      .then(function () {
        return fetchImpl(checkUrl, {
          method: 'GET',
          headers: { Accept: 'application/json' },
          signal: controller ? controller.signal : undefined
        });
      })
      .then(function (response) {
        var latency = Math.round(nowImpl() - startedAt);
        var contentType = '';
        try {
          contentType = (response.headers && response.headers.get('content-type')) || '';
        } catch (e) { contentType = ''; }
        if (!response.ok || contentType.indexOf('application/json') === -1) {
          return { url: base, ok: false, status: response.status || 0, latency: latency };
        }
        return Promise.resolve()
          .then(function () { return response.json(); })
          .then(function (payload) {
            var hasApiPayload = !!payload && typeof payload === 'object' &&
              !!payload.data && typeof payload.data === 'object';
            return {
              url: base,
              ok: hasApiPayload,
              status: response.status || 0,
              latency: latency
            };
          })
          .catch(function () {
            return { url: base, ok: false, status: response.status || 0, latency: latency };
          });
      })
      .catch(function (error) {
        return {
          url: base, ok: false, status: 0,
          latency: Math.round(nowImpl() - startedAt),
          message: error && error.message ? error.message : 'check failed'
        };
      });

    var timeoutId = null;
    var timeout = new Promise(function (resolve) {
      timeoutId = setTimeout(function () {
        // Cancel the underlying probe instead of letting it run to
        // completion in the background after the race is lost.
        if (controller) { try { controller.abort(); } catch (e) { /* ignore */ } }
        resolve({
          url: base, ok: false, status: 0,
          latency: Math.round(nowImpl() - startedAt),
          message: 'timeout'
        });
      }, timeoutMs);
    });

    return Promise.race([probe, timeout]).then(function (result) {
      // The probe settled first: the timer must not linger until the
      // default timeout expires.
      if (timeoutId !== null) clearTimeout(timeoutId);
      return result;
    });
  }

  // Probe every configured base in parallel and pick the fastest healthy
  // one. Returns { url, results } or null when no base is healthy.
  function selectAvailableApiBase(urls, deps) {
    deps = deps || {};
    var list = (urls || []).map(normalizeApiBaseUrl).filter(function (u) { return !!u; });
    if (!list.length) return Promise.resolve(null);
    return Promise.all(list.map(function (u) { return checkSingleApi(u, deps); }))
      .then(function (results) {
        var healthy = results.filter(function (r) { return r.ok; });
        if (!healthy.length) return null;
        healthy.sort(function (a, b) { return a.latency - b.latency; });
        return { url: healthy[0].url, results: results };
      });
  }

  // Synchronous initial base for this page load: cached winner when still
  // configured, otherwise the first configured entry, otherwise same-origin.
  function resolveRouterBase(settings, storage) {
    var config = getApiConfig(settings);
    return withTrailingSlash(getAvailableApiUrl(config, storage) || '/');
  }

  /*
   * Browser bootstrap, called from env.js after window.settings is set.
   * Sets window.routerBase synchronously, then (when more than one base is
   * configured and no valid winner is cached) races the probes. A winner
   * that differs from the in-use base is cached for the next load; when the
   * in-use base itself is dead, one guarded reload switches immediately.
   */
  function bootstrap(win, deps) {
    deps = deps || {};
    win = win || global;
    var storage = deps.storage || safeStorage(win);
    var config = getApiConfig(win.settings);
    var urls = getStaticApiBaseUrls(config);

    win.routerBase = resolveRouterBase(win.settings, storage);

    if (!shouldCheckApiAvailability(config, storage)) {
      return Promise.resolve({ probed: false, url: normalizeApiBaseUrl(win.routerBase) });
    }

    var probeDeps = {
      fetchImpl: deps.fetchImpl,
      nowImpl: deps.nowImpl,
      timeoutMs: deps.timeoutMs,
      config: config
    };

    return selectAvailableApiBase(urls, probeDeps).then(function (selection) {
      if (!selection) {
        return { probed: true, url: null, results: [] };
      }
      var current = normalizeApiBaseUrl(win.routerBase);
      writeStored(storage, selection.url);
      if (selection.url === current) {
        if (storage) {
          try { storage.removeItem(RELOAD_GUARD_KEY); } catch (e) { /* ignore */ }
        }
        return { probed: true, url: selection.url, results: selection.results };
      }
      var currentResult = null;
      selection.results.forEach(function (r) {
        if (r.url === current) currentResult = r;
      });
      var currentDead = !!currentResult && !currentResult.ok;
      if (currentDead && storage) {
        var alreadyReloaded = false;
        try { alreadyReloaded = !!storage.getItem(RELOAD_GUARD_KEY); } catch (e) { /* ignore */ }
        if (!alreadyReloaded) {
          try { storage.setItem(RELOAD_GUARD_KEY, '1'); } catch (e) { /* ignore */ }
          var reloadImpl = deps.reloadImpl || function () {
            if (win.location && typeof win.location.reload === 'function') {
              win.location.reload();
            }
          };
          reloadImpl();
        }
      }
      return { probed: true, url: selection.url, results: selection.results };
    });
  }

  function clearReloadGuard(storage) {
    if (!storage) return;
    try {
      storage.removeItem(RELOAD_GUARD_KEY);
    } catch (e) { /* ignore */ }
  }

  // Manual re-check (availability-check hook): forget the cached winner
  // and the one-shot reload guard, then probe again, applying the result
  // exactly like bootstrap does. Clearing the guard lets a recheck whose
  // in-use base turns out dead perform the guarded reload again.
  function recheck(win, deps) {
    deps = deps || {};
    var storage = deps.storage || safeStorage(win || global);
    clearStored(storage);
    clearReloadGuard(storage);
    return bootstrap(win, deps);
  }

  var api = {
    STORAGE_KEY: STORAGE_KEY,
    RELOAD_GUARD_KEY: RELOAD_GUARD_KEY,
    DEFAULT_CHECK_PATH: DEFAULT_CHECK_PATH,
    normalizeApiBaseUrl: normalizeApiBaseUrl,
    withTrailingSlash: withTrailingSlash,
    getApiConfig: getApiConfig,
    getStaticApiBaseUrls: getStaticApiBaseUrls,
    getApiCheckPath: getApiCheckPath,
    buildApiCheckUrl: buildApiCheckUrl,
    getAvailableApiUrl: getAvailableApiUrl,
    isSecureProbeBase: isSecureProbeBase,
    shouldCheckApiAvailability: shouldCheckApiAvailability,
    checkSingleApi: checkSingleApi,
    selectAvailableApiBase: selectAvailableApiBase,
    resolveRouterBase: resolveRouterBase,
    bootstrap: bootstrap,
    recheck: recheck
  };

  global.SuzuApiBase = api;

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
})(typeof window !== 'undefined' ? window : globalThis);
