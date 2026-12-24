/* Enterprise lines and business fulfillment for the member center. */
(function () {
  if (window.__suzuBusiness || !window.fetch) return;
  window.__suzuBusiness = true;

  var origFetch = window.fetch.bind(window);
  var tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  var authHeader = sessionToken();
  var route = null;
  var request = null;
  var linesData = null;
  var statusData = null;
  var catalogData = null;
  var machinePlans = new Map();
  var planPrices = new Map();
  var currentPlanId;
  var checkouts = new Map();
  var regionStep = null;
  var cancelRegionStep = null;
  var SERVICE_SURCHARGES = Object.freeze({ monthly: 50, quarterly: 149, half_yearly: 288, yearly: 560, two_yearly: 1069, three_yearly: 1549 });
  var humanService = { checked: false, originals: new WeakMap(), edits: new Map() };
  var message = '';
  var submitting = false;

  function sessionToken() {
    // DB-02: the credential lives in the httpOnly suzu_auth_token
    // cookie (bridged server-side by CookieAuthBridge). JS only reads
    // the suzu_auth_session presence fingerprint, used purely as the
    // session identity for change detection - never as a credential.
    try {
      var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
      var v = m ? decodeURIComponent(m[1]) : '';
      return v ? 'cookie:' + v : null;
    } catch (e) {
      return null;
    }
  }

  var cancelled = '已取消下单';
  var unavailable = '暂时无法加载整机地区，请稍后重试';
  var duplicate = '订单正在提交，请勿重复操作';
  var legacyPeriods = {
    month_price: 'monthly', quarter_price: 'quarterly', half_year_price: 'half_yearly',
    year_price: 'yearly', two_year_price: 'two_yearly', three_year_price: 'three_yearly'
  };

  function apiPath(url) {
    try {
      var target = new URL(url, location.href);
      return target.origin === location.origin ? target.pathname : '';
    } catch (e) {
      return '';
    }
  }

  function isPageData(path) {
    return path === '/api/v1/user/plan/fetch' ||
      path === '/api/v1/user/getSubscribe' || path === '/api/v1/user/info';
  }

  function recordPlan(plan) {
    if (!plan || plan.id == null) return;
    var planId = Number(plan.id);
    if (typeof plan.machine_region_required === 'boolean') {
      machinePlans.set(planId, plan.machine_region_required);
    }
    var prices = planPrices.get(planId) || {};
    Object.keys(legacyPeriods).forEach(function (field) {
      var cents = plan[field];
      if (cents != null && Number.isFinite(Number(cents))) prices[legacyPeriods[field]] = cents / 100;
    });
    planPrices.set(planId, prices);
  }

  function recordPageData(path, payload, token) {
    if (!token || token !== authHeader || token !== sessionToken() || !payload || payload.status !== 'success') return;
    var data = payload.data;
    if (!data) return;
    if (path === '/api/v1/user/plan/fetch') {
      (Array.isArray(data) ? data : [data]).forEach(recordPlan);
    } else if (Object.prototype.hasOwnProperty.call(data, 'plan_id')) {
      currentPlanId = data.plan_id;
      recordPlan(data.plan);
    }
  }

  function classifyOrder(order) {
    var planId = Number(order.plan_id);
    var period = legacyPeriods[order.period] || order.period;
    // Judge the human-service choice from the tracked state variable,
    // not the live DOM checkbox: an SPA re-render at submit time can
    // remove the checkbox row while the priced-in choice still stands.
    if (planId === 3 && currentRoute() === '/plan/3' && humanService.checked &&
        Object.prototype.hasOwnProperty.call(SERVICE_SURCHARGES, period)) return 'human-service';
    return classifyMachineOrder(order, planId, period);
  }

  function classifyMachineOrder(order, planId, period) {
    if (!machinePlans.has(planId)) return 'unknown';
    if (machinePlans.get(planId) === true && !Object.prototype.hasOwnProperty.call(order, 'machine_region') &&
        Number(currentPlanId) !== planId && period !== 'reset_traffic' && period !== 'reset_price') return 'machine';
    return 'passthrough';
  }

  // Synchronously readable text form of a request body, or null when
  // the body type cannot be inspected synchronously (Blob is read by
  // the callers and handed in as text). FormData file parts carry no
  // order fields and are skipped.
  function bodyTextSync(body) {
    if (typeof body === 'string') return body;
    if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) return body.toString();
    if (typeof FormData !== 'undefined' && body instanceof FormData) {
      var params = new URLSearchParams();
      body.forEach(function (value, key) {
        if (typeof value === 'string') params.append(key, value);
      });
      return params.toString();
    }
    if (body && (body instanceof ArrayBuffer || ArrayBuffer.isView(body))) {
      try {
        var view = body instanceof ArrayBuffer ? new Uint8Array(body)
          : new Uint8Array(body.buffer, body.byteOffset, body.byteLength);
        return new TextDecoder().decode(view);
      } catch (e) { return null; }
    }
    return null;
  }

  function readOrder(method, path, body) {
    if (path !== '/api/v1/user/order/save' || String(method).toUpperCase() !== 'POST' ||
        !authHeader || sessionToken() !== authHeader) return null;
    var text = bodyTextSync(body);
    if (text == null) return null;
    try {
      var order = JSON.parse(text);
      return order && order.plan_id != null ? order : null;
    } catch (e) {
      var params = new URLSearchParams(text);
      return params.has('plan_id') ? Object.fromEntries(params) : null;
    }
  }

  function setOrderField(body, key, value) {
    var text = bodyTextSync(body);
    if (text != null && text.trim().startsWith('{')) {
      try {
        return JSON.stringify(Object.assign({}, JSON.parse(text), { [key]: value }));
      } catch (e) {
        // Malformed JSON: leave the original body untouched so the
        // native order flow still runs (and fails server-side)
        // instead of the interceptor throwing before any request.
        return body;
      }
    }
    // Form bodies must carry booleans as 1/0: URLSearchParams serializes
    // true as the string "true", which the backend boolean rule rejects (422).
    var serialized = typeof value === "boolean" ? (value ? "1" : "0") : value;
    if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
      var clonedParams = new URLSearchParams(body);
      clonedParams.set(key, serialized);
      return clonedParams;
    }
    if (typeof FormData !== 'undefined' && body instanceof FormData) {
      var clonedForm = new FormData();
      body.forEach(function (entryValue, entryKey) { clonedForm.append(entryKey, entryValue); });
      clonedForm.delete(key);
      clonedForm.append(key, serialized);
      return clonedForm;
    }
    var params = new URLSearchParams(text != null ? text : '');
    params.set(key, serialized);
    return params.toString();
  }

  function hasPendingCheckout(planId) {
    var attempt = checkouts.get(Number(planId));
    return attempt && attempt.active();
  }

  function startCheckout(planId, action, signal) {
    var key = Number(planId);
    var app = document.getElementById('app');
    var total = app && action === 'machine' && findTotal(app);
    var attempt = {
      controller: new AbortController(), token: authHeader, path: currentRoute(),
      app: app, view: (total && total.panel) || (app && Array.from(app.children).find(function (child) {
        return !child.id.startsWith('suzu-');
      }))
    };
    attempt.abort = function () { attempt.controller.abort(); };
    attempt.active = function () {
      return !attempt.controller.signal.aborted && attempt.token === sessionToken() &&
        attempt.path === currentRoute() && (!attempt.app || attempt.app.isConnected) &&
        (!attempt.view || attempt.view.isConnected);
    };
    if (signal) {
      if (signal.aborted) attempt.abort();
      else signal.addEventListener('abort', attempt.abort, { once: true });
    }
    attempt.release = function () {
      if (signal) signal.removeEventListener('abort', attempt.abort);
      if (checkouts.get(key) === attempt) checkouts.delete(key);
    };
    checkouts.set(key, attempt);
    return attempt;
  }

  async function machineOrder(order, body, attempt) {
    var context = attempt.controller;
    if (!attempt.active()) return { message: cancelled };
    if (currentPlanId === undefined) {
      var result = await api('/user/business/status', context).catch(function () { return null; });
      if (!attempt.active()) return { message: cancelled };
      if (!result || result.status !== 'success' || !result.data) return { message: unavailable };
      var machine = result.data.machine;
      if (machine && Number(machine.plan_id) === Number(order.plan_id)) return { body: body };
    }
    var catalog = await api('/user/business/machine-regions', context).catch(function () { return null; });
    if (!attempt.active()) return { message: cancelled };
    var data = catalog && catalog.status === 'success' && catalog.data;
    if (!data || !Array.isArray(data.regions) || !data.regions.length) return { message: unavailable };
    var region = await chooseRegion(data.regions, context.signal);
    return region !== null && attempt.active()
      ? { body: setOrderField(body, 'machine_region', region) }
      : { message: cancelled };
  }

  function orderBody(order, body, action, attempt) {
    if (action === 'machine') return machineOrder(order, body, attempt);
    if (action === 'unknown') return resolveUnknownOrder(order, body, attempt);
    if (action === 'human-service') return { body: setOrderField(body, 'human_service', true) };
    return { body: body };
  }

  async function resolveUnknownOrder(order, body, attempt) {
    var payload;
    try {
      payload = await api('/user/plan/fetch?id=' + encodeURIComponent(order.plan_id), attempt.controller);
    } catch (e) {
      payload = null;
    }
    if (!attempt.active()) return { message: cancelled };
    if (payload && payload.status === 'success' && payload.data) {
      (Array.isArray(payload.data) ? payload.data : [payload.data]).forEach(recordPlan);
    }
    var action = classifyMachineOrder(order, Number(order.plan_id), legacyPeriods[order.period] || order.period);
    if (action === 'machine') return machineOrder(order, body, attempt);
    if (action === 'passthrough') return { body: body };
    return { message: unavailable };
  }

  var regionPromise = null;

  function chooseRegion(regions, signal) {
    if (signal && signal.aborted) return Promise.resolve(null);
    // A dialog is already pending: queue behind it instead of
    // resolving null, which the caller would report as a user
    // cancellation the user never made.
    if (regionPromise) {
      return regionPromise.then(function () { return chooseRegion(regions, signal); });
    }
    if (!regionStep) {
      regionStep = document.createElement('div');
      regionStep.id = 'suzu-region-step';
      regionStep.className = 'suzu-region-step';
      regionStep.innerHTML =
        '<div class="suzu-region-step-panel" role="dialog" aria-modal="true" aria-label="独享整机 · 选择地区">' +
        '<div class="suzu-ent-head"><span class="suzu-ent-title">独享整机 · 选择地区</span></div>' +
        '<div class="suzu-region-list"></div><div class="suzu-region-error" aria-live="polite"></div>' +
        '<div class="suzu-region-actions">' +
        '<button type="button" id="suzu-region-confirm" class="suzu-biz-btn">确认地区并继续</button>' +
        '<button type="button" id="suzu-region-back" class="suzu-biz-btn suzu-biz-btn-ghost">返回</button></div></div>';
    }
    regionStep.querySelector('.suzu-region-list').innerHTML = regions.map(function (region) {
      return '<label class="suzu-region-option"><input type="radio" name="suzu-region-choice" value="' +
        esc(region.code) + '"> ' + esc(region.name) + '</label>';
    }).join('');
    var error = regionStep.querySelector('.suzu-region-error');
    var confirm = regionStep.querySelector('#suzu-region-confirm');
    var back = regionStep.querySelector('#suzu-region-back');
    var previousFocus = document.activeElement;
    error.textContent = '';
    var promise = new Promise(function (resolve) {
      var settled = false;
      function finish(region) {
        if (settled) return;
        settled = true;
        cancelRegionStep = null;
        if (regionPromise === promise) regionPromise = null;
        document.removeEventListener('keydown', onKey, true);
        if (signal) signal.removeEventListener('abort', cancel);
        regionStep.remove();
        if (previousFocus && previousFocus.isConnected) previousFocus.focus();
        resolve(region);
      }
      function cancel() { finish(null); }
      function onKey(event) {
        if (event.key === 'Escape') {
          event.preventDefault();
          event.stopPropagation();
          cancel();
          return;
        }
        if (event.key === 'Tab') {
          // Focus trap: aria-modal promises the background page is
          // inert, so Tab must cycle inside the dialog panel.
          var focusable = Array.from(regionStep.querySelectorAll('input, button'));
          if (!focusable.length) return;
          var first = focusable[0];
          var last = focusable[focusable.length - 1];
          if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
          } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
          } else if (!regionStep.contains(document.activeElement)) {
            event.preventDefault();
            first.focus();
          }
        }
      }
      cancelRegionStep = cancel;
      back.onclick = cancel;
      confirm.onclick = function () {
        var selected = regionStep.querySelector('input:checked');
        if (selected) finish(selected.value);
        else error.textContent = '请先选择地区';
      };
      document.addEventListener('keydown', onKey, true);
      if (signal) signal.addEventListener('abort', cancel);
      document.body.appendChild(regionStep);
      (regionStep.querySelector('input') || back).focus();
    });
    regionPromise = promise;
    return promise;
  }

  function orderFailure(message) {
    return new Response(JSON.stringify({ status: 'fail', message: message }), {
      status: 422, headers: { 'Content-Type': 'application/json' }
    });
  }

  async function fetchOrder(input, init, method, path, body) {
    var order = readOrder(method, path, body);
    if (!order) return origFetch(input, init);
    if (hasPendingCheckout(order.plan_id)) return orderFailure(duplicate);
    var action = classifyOrder(order);
    var attempt = startCheckout(order.plan_id, action, (init && init.signal) || input.signal);
    try {
      var next;
      try {
        next = orderBody(order, body, action, attempt);
        if (next instanceof Promise) next = await next;
      } catch (e) {
        // An interceptor failure must not swallow the native order:
        // send it with the original body untouched.
        return await origFetch(input, init);
      }
      if (next.message || !attempt.active()) return orderFailure(next.message || cancelled);
      if (next.body !== body) init = Object.assign({}, init, { body: next.body });
      return await origFetch(input, init);
    } finally {
      attempt.release();
    }
  }

  window.fetch = function (input, init) {
    var path = apiPath(input.url || input);
    var method = (init && init.method) || input.method || 'GET';
    if (String(method).toUpperCase() === 'GET' && isPageData(path)) {
      var token = sessionToken();
      return origFetch(input, init).then(async function (response) {
        try { recordPageData(path, await response.clone().json(), token); }
        catch (e) { /* Preserve the SPA response, including parse failures. */ }
        return response;
      });
    }
    if (path !== '/api/v1/user/order/save' || String(method).toUpperCase() !== 'POST') return origFetch(input, init);
    if ((!init || init.body === undefined) && typeof input.clone === 'function') {
      return input.clone().text().then(function (body) {
        return fetchOrder(input, init, method, path, body);
      }, function () { return origFetch(input, init); });
    }
    var fetchBody = init && init.body;
    if (fetchBody && typeof Blob !== 'undefined' && fetchBody instanceof Blob) {
      return fetchBody.text().then(function (text) {
        return fetchOrder(input, init, method, path, text);
      }, function () { return origFetch(input, init); });
    }
    return fetchOrder(input, init, method, path, fetchBody);
  };

  if (window.XMLHttpRequest) {
    var open = XMLHttpRequest.prototype.open;
    var send = XMLHttpRequest.prototype.send;
    var abort = XMLHttpRequest.prototype.abort;
    var xhrRequests = new WeakMap();

    function xhrFeedback(message) {
      if (window.$message && typeof window.$message.warning === 'function') {
        window.$message.warning(message);
        return;
      }
      var app = document.getElementById('app');
      if (!app) return;
      var feedback = document.getElementById('suzu-checkout-message');
      if (!feedback) {
        feedback = document.createElement('div');
        feedback.id = 'suzu-checkout-message';
        feedback.setAttribute('role', 'alert');
        app.appendChild(feedback);
      }
      feedback.textContent = message;
    }

    function abortUnsent(xhr, details) {
      abort.call(xhr);
      // The native request was opened but never sent, so it has no abort
      // events. Do not forge readyState on the instance: the SPA/framework
      // must keep reading the native state, and a leftover own property
      // would corrupt later requests on the same instance.
      details.unsent = true;
      xhr.dispatchEvent(new ProgressEvent('abort'));
      xhr.dispatchEvent(new ProgressEvent('loadend'));
    }

    XMLHttpRequest.prototype.open = function (method, url, async) {
      var previous = xhrRequests.get(this);
      if (previous && previous.pending) this.abort();
      var result = open.apply(this, arguments);
      xhrRequests.set(this, { method: String(method).toUpperCase(), path: apiPath(url), async: async !== false });
      return result;
    };
    XMLHttpRequest.prototype.abort = function () {
      var details = xhrRequests.get(this);
      if (!details || !details.pending) return abort.call(this);
      details.pending.abort();
      details.pending.release();
      details.pending = null;
      abortUnsent(this, details);
    };
    XMLHttpRequest.prototype.send = function (body) {
      var xhr = this;
      var details = xhrRequests.get(xhr);
      if (!details || !details.async || xhr.readyState !== 1) return send.apply(xhr, arguments);
      if (details.pending) {
        // A second send while an intercepted order is pending must not
        // throw synchronously into the SPA's retry/error handling;
        // surface it through the same feedback + abort path as a
        // duplicate order instead.
        xhrFeedback(duplicate);
        abortUnsent(xhr, details);
        return;
      }
      if (details.method === 'GET' && isPageData(details.path)) {
        var token = sessionToken();
        function capture() {
          if (xhr.readyState !== 4) return;
          xhr.removeEventListener('readystatechange', capture, true);
          try {
            var data = xhr.responseType === 'json' ? xhr.response : JSON.parse(xhr.responseText);
            recordPageData(details.path, data, token);
          } catch (e) { /* Leave response processing to the SPA. */ }
        }
        // Capture before the SPA's completion handler can immediately submit an order.
        xhr.addEventListener('readystatechange', capture, true);
        xhr.addEventListener('loadend', function () {
          xhr.removeEventListener('readystatechange', capture, true);
        }, { once: true });
      }
      function startOrder(parseText, sendBody) {
        var order = readOrder(details.method, details.path, parseText);
        if (!order) return send.call(xhr, sendBody);
        if (hasPendingCheckout(order.plan_id)) {
          xhrFeedback(duplicate);
          abortUnsent(xhr, details);
          return;
        }
        var feedback = document.getElementById('suzu-checkout-message');
        if (feedback) feedback.remove();
        var action = classifyOrder(order);
        var attempt = startCheckout(order.plan_id, action);
        details.pending = attempt;
        function finish(next) {
          if (details.pending !== attempt) return;
          if (next.message || !attempt.active()) {
            if (attempt.active()) xhrFeedback(next.message);
            xhr.abort();
            return;
          }
          details.pending = null;
          xhr.addEventListener('loadend', attempt.release, { once: true });
          try { send.call(xhr, next.body); }
          catch (error) {
            xhr.removeEventListener('loadend', attempt.release);
            attempt.release();
            throw error;
          }
        }
        var next;
        try {
          next = orderBody(order, sendBody, action, attempt);
        } catch (e) {
          // An interceptor failure must not swallow the native order:
          // send it with the original body untouched.
          details.pending = null;
          attempt.release();
          return send.call(xhr, sendBody);
        }
        if (next instanceof Promise) {
          next.then(finish).catch(function () {
            if (details.pending === attempt) finish({ message: unavailable });
            else xhr.dispatchEvent(new ProgressEvent('error'));
          });
        } else {
          finish(next);
        }
      }
      var syncText = bodyTextSync(body);
      if (syncText != null || body == null || typeof body === 'string') {
        startOrder(syncText, body);
      } else if (typeof Blob !== 'undefined' && body instanceof Blob) {
        body.text().then(function (text) { startOrder(text, text); },
          function () { send.call(xhr, body); });
      } else {
        return send.apply(xhr, arguments);
      }
    };
  }

  function api(path, context, data) {
    var opts = { signal: context.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } };
    if (data) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(data);
    }
    return origFetch('/api/v1' + path, opts).then(function (response) { return response.json(); });
  }

  function fmtBytes(n) {
    if (n == null) return '-';
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var i = 0, v = Number(n);
    while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
    return v.toFixed(v >= 100 ? 0 : 1) + ' ' + units[i];
  }
  function fmtTime(ts) {
    if (!ts) return '-';
    var d = new Date(Number(ts) * 1000);
    return isNaN(d.getTime()) ? '-' : d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function renderLines() {
    if (!linesData || !linesData.has_enterprise) return;
    if (document.getElementById('suzu-ent-card')) return;
    var app = document.getElementById('app');
    if (!app) return;
    var d = linesData;
    var nodeLine = function (label, n) {
      if (!n) return '';
      return '<div class="suzu-ent-row"><span class="suzu-ent-label">' + label + '</span><span>' + esc(n.name || '') + '</span><span class="suzu-ent-addr">' + esc(n.entry_address || '') + ':' + esc(n.entry_port || '') + '</span></div>';
    };
    var card = document.createElement('div');
    card.id = 'suzu-ent-card';
    card.className = 'suzu-ent-card';
    card.innerHTML =
      '<div class="suzu-ent-head"><span class="suzu-ent-title">我的企业专属线路</span><span class="suzu-ent-plan">' + esc(d.plan_name || '') + '</span></div>' +
      '<div class="suzu-ent-row"><span class="suzu-ent-label">地区</span><span>' + esc(d.region_name || '') + '</span></div>' +
      '<div class="suzu-ent-row"><span class="suzu-ent-label">用途</span><span>' + esc(d.usage_name || d.purpose_name || '') + '</span></div>' +
      nodeLine('主线', d.primary) +
      nodeLine('备线', d.backup) +
      '<div class="suzu-ent-row"><span class="suzu-ent-label">到期时间</span><span>' + esc(fmtTime(d.expired_at)) + '</span></div>' +
      '<div class="suzu-ent-row"><span class="suzu-ent-label">流量</span><span>剩余 ' + esc(fmtBytes(d.transfer_remaining)) + ' / 共 ' + esc(fmtBytes(d.transfer_enable)) + '</span></div>' +
      '<div class="suzu-ent-row"><span class="suzu-ent-label">设备数</span><span>' + (d.device_limit == null ? '不限' : esc(d.device_limit)) + '</span></div>';
    app.insertBefore(card, app.firstChild);
  }

  function renderBusiness() {
    var app = document.getElementById('app');
    if (!app) return;

    if (route !== '/dashboard' || !statusData || (!statusData.has_business && !statusData.machine)) return;
    if (document.getElementById('suzu-biz-card')) return;
    var d = statusData;
    var card = document.createElement('div');
    card.id = 'suzu-biz-card';
    card.className = 'suzu-ent-card';
    var html =
      '<div class="suzu-ent-head"><span class="suzu-ent-title">我的业务套餐</span>' +
      '<span class="suzu-ent-plan">' + (d.tier === 'machine' || (!d.has_business && d.machine) ? '独享整机' : '独享端口') + '</span></div>';
    if (d.machine) {
      html += '<div class="suzu-ent-row"><span class="suzu-ent-label">整机</span><span>' +
        esc(d.machine.region_name || '') + ' · ' + esc(d.machine.status || '') + '</span></div>';
    }
    if (d.has_business && d.can_rotate) {
      html += '<div class="suzu-ent-row"><button type="button" class="suzu-biz-btn" id="suzu-biz-rotate">更换端口</button>' +
        '<span class="suzu-ent-plan">更换入口与落地端口，凭据与订阅地址不变</span></div>';
    } else if (d.has_business && d.cooldown_seconds > 0) {
      html += '<div class="suzu-ent-row"><button type="button" class="suzu-biz-btn" disabled>更换端口</button>' +
        '<span class="suzu-ent-plan">冷却中，约 ' + Math.ceil(d.cooldown_seconds / 60) + ' 分钟后可再次更换（每 2 小时一次）</span></div>';
    }
    html += '<div class="suzu-ent-row suzu-biz-msg" id="suzu-biz-msg"></div>';
    if (d.machine && d.machine.awaiting_choice) {
      var regions = (catalogData && catalogData.regions || []).map(function (r) {
        return '<option value="' + esc(r.code) + '">' + esc(r.name) + '</option>';
      }).join('');
      html += '<div class="suzu-ent-row"><span class="suzu-ent-label">部署超时</span><span>已超过 3 小时交付目标，请选择：</span></div>' +
        '<div class="suzu-ent-row"><button type="button" class="suzu-biz-btn" id="suzu-biz-wait">继续等待原地区（最长再等 24 小时）</button></div>' +
        '<div class="suzu-ent-row"><select id="suzu-biz-switch-region">' + regions + '</select>' +
        '<button type="button" class="suzu-biz-btn" id="suzu-biz-switch"' + (regions ? '' : ' disabled') + '>免费改选该地区</button></div>';
    }
    card.innerHTML = html;
    app.insertBefore(card, app.firstChild);

    card.querySelector('#suzu-biz-msg').textContent = message;
    var rotate = card.querySelector('#suzu-biz-rotate');
    if (rotate) rotate.addEventListener('click', function () {
      submit('/user/business/rotate-port', {}, '端口已更换，订阅地址不变，客户端更新订阅即可。');
    });
    var wait = card.querySelector('#suzu-biz-wait');
    if (wait) wait.addEventListener('click', function () {
      submit('/user/business/choice', { fulfillment_id: d.machine.fulfillment_id, choice: 'WAIT_ORIGINAL' }, '已记录：继续等待原地区部署。');
    });
    var changeRegion = card.querySelector('#suzu-biz-switch');
    if (changeRegion) changeRegion.addEventListener('click', function () {
      var region = card.querySelector('#suzu-biz-switch-region').value;
      submit('/user/business/choice', { fulfillment_id: d.machine.fulfillment_id, choice: 'SWITCH_REGION', region: region }, '已改选地区，重新进入部署流程。');
    });
  }

  var totalLabel = /总计|合计|应付|total/i;
  var pricePattern = /^\s*(?:[^\d\s-]+\s*)?((?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)(?![\d.,])(?:\s*[A-Z]{3}|\s*元)?\s*$/i;
  var periodLabels = {
    monthly: /^(?:月付|月缴|monthly)$/i,
    quarterly: /^(?:季付|季度|quarterly)$/i,
    half_yearly: /^(?:半年(?:付)?|half_yearly|semi-annually)$/i,
    yearly: /^(?:年付|年度|yearly|annually)$/i,
    two_yearly: /^(?:两年(?:付)?|two_yearly|biennially)$/i,
    three_yearly: /^(?:三年(?:付)?|three_yearly|triennially)$/i
  };

  function priceNodes(element) {
    var walker = document.createTreeWalker(element, 4); // SHOW_TEXT
    var prices = [];
    while (walker.nextNode()) {
      var node = walker.currentNode;
      var parent = node.parentElement;
      if (parent.closest('#suzu-human-service, script, style')) continue;
      var raw = node.data;
      var label = raw.match(totalLabel);
      var text = label ? raw.slice(label.index + label[0].length).replace(/^\s*[:：]\s*/, '') : raw;
      var price = text.match(pricePattern);
      if (price) {
        prices.push({
          node: node, raw: raw, number: price[1],
          index: raw.length - text.length + text.indexOf(price[1])
        });
      }
    }
    return prices;
  }

  function totalPrice(element) {
    if (!totalLabel.test(element.textContent)) return null;
    var labelIndex = element.textContent.search(totalLabel);
    return priceNodes(element).find(function (price) {
      if (totalLabel.test(price.node.data)) return true;
      var before = document.createRange();
      before.selectNodeContents(element);
      before.setEndBefore(price.node);
      return before.toString().length > labelIndex;
    });
  }

  function findTotal(app) {
    var anchor = app;
    var price = totalPrice(anchor);
    if (!price) return null;
    while (anchor.children.length) {
      var smaller = null;
      for (var child of anchor.children) {
        var childPrice = totalPrice(child);
        if (childPrice) {
          smaller = child;
          price = childPrice;
          break;
        }
      }
      if (!smaller) break;
      anchor = smaller;
    }
    var panel = anchor === app ? app : anchor.parentElement;
    while (panel !== app && /^(inline|contents)$/.test(window.getComputedStyle(panel).display)) {
      panel = panel.parentElement;
    }
    return { price: price, panel: panel };
  }

  function selectedPeriod(app) {
    var keys = Object.keys(periodLabels);
    var labels = Array.from(app.querySelectorAll('*')).flatMap(function (element) {
      if (Array.from(element.children).some(function (child) {
        return keys.some(function (key) { return periodLabels[key].test(child.textContent.trim()); });
      })) return [];
      var text = element.textContent.trim().replace(/\s+/g, ' ');
      var key = keys.find(function (key) { return periodLabels[key].test(text); });
      if (!key) {
        var ownText = Array.from(element.childNodes).filter(function (node) { return node.nodeType === 3; })
          .map(function (node) { return node.data; }).join('').trim()
          .replace(/\s*[:：]?\s*[¥￥$€£]?\s*\d[\d,.]*(?:\s*[A-Z]{3}|\s*元)?$/, '').trim();
        key = keys.find(function (key) { return periodLabels[key].test(ownText); });
      }
      return key ? [{ key: key, element: element }] : [];
    });

    for (var label of labels) {
      var selected = false;
      for (var option = label.element; option && option !== app; option = option.parentElement) {
        if (labels.some(function (other) { return other !== label && option.contains(other.element); })) break;
        var control = option.control;
        selected = selected || /(?:^|[\s_-])(?:active|checked|selected|current|border-primary)(?=$|[\s_-])/i.test(option.getAttribute('class') || '')
          || option.getAttribute('aria-checked') === 'true' || !!option.querySelector('input[type="radio"]:checked')
          || !!(control && control.type === 'radio' && control.checked);
        if (selected && (priceNodes(option).length || option.matches('label, button, [role="radio"]'))) {
          return { key: label.key, element: option };
        }
      }
      if (selected) return label;
    }
    return null;
  }

  function restorePrices(nextEdits) {
    humanService.edits.forEach(function (edit, node) {
      if (!nextEdits.has(node) && node.data === edit.replacement &&
          humanService.originals.get(node) === edit.original) node.data = edit.original;
    });
    nextEdits.forEach(function (edit, node) {
      if (node.data !== edit.replacement) node.data = edit.replacement;
    });
    humanService.edits = nextEdits;
  }

  var entitledPeriods = { half_yearly: true, yearly: true, two_yearly: true, three_yearly: true };

  function periodLabelOf(element) {
    var keys = Object.keys(periodLabels);
    var text = element.textContent.trim().replace(/\s+/g, ' ');
    var key = keys.find(function (k) { return periodLabels[k].test(text); });
    if (key) return key;
    var ownText = Array.from(element.childNodes).filter(function (node) { return node.nodeType === 3; })
      .map(function (node) { return node.data; }).join('').trim()
      .replace(/\s*[:：]?\s*[¥￥$€£]?\s*\d[\d,.]*(?:\s*[A-Z]{3}|\s*元)?$/, '').trim();
    return keys.find(function (k) { return periodLabels[k].test(ownText); }) || null;
  }

  function renderPeriodNotes() {
    if (route !== '/plan/3') return;
    var app = document.getElementById('app');
    if (!app) return;
    var annotated = [];
    Array.from(app.querySelectorAll('*')).forEach(function (element) {
      var key = periodLabelOf(element);
      if (!key || !entitledPeriods[key]) return;
      // One note per period option: skip elements nested inside (or
      // wrapping) an already-annotated label element; sibling options
      // sharing a container are unrelated and each gets its own note.
      if (annotated.some(function (el) { return el === element || el.contains(element) || element.contains(el); })) return;
      var next = element.nextElementSibling;
      if (next && next.classList && next.classList.contains('suzu-period-note')) { annotated.push(element); return; }
      if (!element.parentElement) return;
      var note = document.createElement('span');
      note.className = 'suzu-period-note';
      note.textContent = '此套餐含有专享线路';
      element.parentElement.insertBefore(note, element.nextSibling);
      annotated.push(element);
    });
  }

  function renderHumanService() {
    if (route !== '/plan/3') return;
    var app = document.getElementById('app');
    if (!app) return;
    var total = findTotal(app);
    var panel = total ? total.panel : app;
    var row = document.getElementById('suzu-human-service');
    if (!row) {
      row = document.createElement('div');
      row.id = 'suzu-human-service';
      row.innerHTML = '<label class="suzu-human-service-label"><input type="checkbox" id="suzu-human-service-check">' +
        '<span class="suzu-human-service-text"><span class="suzu-human-service-title">包含人工服务</span>' +
        '<span class="suzu-ent-plan suzu-human-service-hint">不勾选则不包含</span></span></label>';
      var checkbox = row.querySelector('input');
      checkbox.checked = humanService.checked;
    }
    humanService.checked = row.querySelector('input').checked;
    var className = 'suzu-human-service' + (total ? '' : ' suzu-ent-card');
    if (row.className !== className) row.className = className;
    if (row.parentNode !== panel) panel.appendChild(row);

    var edits = new Map();
    var period = selectedPeriod(app);
    var prices = planPrices.get(3);
    var base = prices && period ? prices[period.key] : undefined;
    if (total && base !== undefined) {
      var withService = (Math.round(base * 100) + SERVICE_SURCHARGES[period.key] * 100) / 100;
      var candidates = priceNodes(period.element).concat(total.panel === app ? [] : priceNodes(total.panel), total.price);
      candidates.forEach(function (candidate) {
        var node = candidate.node;
        var amount = Number(candidate.number.replace(/,/g, ''));
        var previous = humanService.edits.get(node);
        if (amount === base) humanService.originals.set(node, candidate.raw);
        if (!humanService.checked || (amount !== base && amount !== withService && !previous)) return;
        if (amount === withService && previous && previous.period === period.key) {
          edits.set(node, previous);
          return;
        }
        var decimals = (candidate.number.split('.')[1] || '').length;
        var prefix = candidate.raw.slice(0, candidate.index);
        var suffix = candidate.raw.slice(candidate.index + candidate.number.length);
        var original = amount === base ? candidate.raw : prefix + base.toFixed(decimals) + suffix;
        humanService.originals.set(node, original);
        edits.set(node, {
          period: period.key,
          original: original,
          replacement: prefix + withService.toFixed(decimals) + suffix
        });
      });
    }
    restorePrices(edits);
  }

  function removePeriodNotes() {
    Array.from(document.querySelectorAll('.suzu-period-note')).forEach(function (note) {
      note.remove();
    });
  }

  function removeCards() {
    ['suzu-ent-card', 'suzu-biz-card'].forEach(function (id) {
      var card = document.getElementById(id);
      if (card) card.remove();
    });
    removePeriodNotes();
  }

  function current(context) {
    return request === context && authHeader === sessionToken() && route === currentRoute();
  }

  function load() {
    if (request) request.abort();
    var context = new AbortController();
    request = context;
    var lines = api('/user/enterprise/lines', context).catch(function () { return null; });
    var status = api('/user/business/status', context).catch(function () { return null; });
    Promise.all([lines, status]).then(async function (results) {
      if (!current(context)) return;
      var nextStatus = results[1] && results[1].status === 'success' ? results[1].data : null;
      if (nextStatus && nextStatus.machine && nextStatus.machine.awaiting_choice) {
        var catalog = await api('/user/business/machine-regions', context).catch(function () { return null; });
        if (!current(context)) return;
        catalogData = catalog && catalog.status === 'success' ? catalog.data : null;
      }
      linesData = results[0] && results[0].status === 'success' ? results[0].data : null;
      statusData = nextStatus;
      renderLines();
      renderBusiness();
    });
  }

  function submit(path, data, successMessage) {
    var context = request;
    if (!context || !current(context) || submitting) return;
    submitting = true;
    var card = document.getElementById('suzu-biz-card');
    var feedback = card && card.querySelector('#suzu-biz-msg');
    if (!feedback) {
      // The card was already removed by another sync path: never
      // leave the submitting latch set, or every later submit on
      // this page is silently dropped until a reload.
      submitting = false;
      return;
    }
    feedback.textContent = '正在提交…';
    api(path, context, data).then(function (result) {
      if (!current(context)) return;
      if (result && result.status === 'success') {
        message = successMessage;
        linesData = statusData = null;
        removeCards();
        submitting = false;
        load();
      } else {
        feedback.textContent = (result && result.message) || '提交失败';
      }
    }).catch(function () {
      if (current(context)) feedback.textContent = '提交失败，请稍后再试';
    }).finally(function () {
      if (context === request) submitting = false;
    });
  }

  function currentRoute() {
    return (location.hash.slice(1) || location.pathname).split('?')[0];
  }

  function sync() {
    var nextRoute = currentRoute();
    var nextAuth = sessionToken();
    checkouts.forEach(function (attempt) {
      if (!attempt.active()) attempt.abort();
    });
    if (cancelRegionStep && !regionStep.isConnected) cancelRegionStep();
    if (route !== nextRoute || authHeader !== nextAuth) {
      if (authHeader !== nextAuth) {
        machinePlans.clear();
        planPrices.clear();
        currentPlanId = undefined;
      }
      if (request) request.abort();
      request = null;
      if (cancelRegionStep) cancelRegionStep();
      humanService.checked = false;
      restorePrices(new Map());
      humanService.originals = new WeakMap();
      var feedback = document.getElementById('suzu-checkout-message');
      if (feedback) feedback.remove();
      var serviceRow = document.getElementById('suzu-human-service');
      if (serviceRow) serviceRow.remove();
      route = nextRoute;
      authHeader = nextAuth;
      linesData = statusData = catalogData = null;
      submitting = false;
      message = '';
      removeCards();
      if (authHeader && route === '/dashboard') load();
    }
    renderLines();
    renderBusiness();
    renderHumanService();
    renderPeriodNotes();
  }

  var syncScheduled = false;

  function scheduleSync() {
    // Coalesce mutation bursts: sync() rescans the page, and its own
    // text rewrites feed back into characterData observations, so an
    // unthrottled observer would rescan the whole tree per mutation.
    if (syncScheduled) return;
    syncScheduled = true;
    var run = function () {
      syncScheduled = false;
      try { sync(); } catch (e) { /* observer-driven sync must never break the host page */ }
    };
    if (typeof queueMicrotask === 'function') queueMicrotask(run);
    else setTimeout(run, 0);
  }

  function start() {
    new MutationObserver(scheduleSync).observe(document.body, {
      childList: true, subtree: true, characterData: true, attributes: true,
      attributeFilter: ['class', 'aria-checked', 'checked']
    });
    window.addEventListener('change', renderHumanService);
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    window.addEventListener('storage', sync);
    window.addEventListener('pagehide', function () {
      checkouts.forEach(function (attempt) { attempt.abort(); });
    });
    sync();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
