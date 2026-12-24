'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:http');
const { once } = require('node:events');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const script = readFileSync(path.join(__dirname, '../../theme/suzu/assets/suzu-enterprise.js'), 'utf8');
const api = '/api/v1/user';
const endpoints = {
  plan: api + '/plan/fetch',
  subscription: api + '/getSubscribe',
  catalog: api + '/business/machine-regions',
  status: api + '/business/status',
  order: api + '/order/save',
};
// Synthetic fixture prices (F-TJ-02-08): invented values, NOT the real
// price ladder. withService = base + the production script's
// SERVICE_SURCHARGES (50/149/288/560/1069/1549); the deliberate
// collision withService[0] == base[1] (11 + 50 == 61) is preserved.
const periods = [
  ['月付', 'month_price', 11, 61],
  ['季付', 'quarter_price', 61, 210],
  ['半年付', 'half_year_price', 97, 385],
  ['年付', 'year_price', 131, 691],
  ['两年付', 'two_year_price', 167, 1236],
  ['三年付', 'three_year_price', 199, 1748],
];
const money = value => '¥' + value.toFixed(2);
const tick = () => new Promise(resolve => setImmediate(resolve));

// Condition wait with a wall-clock budget (F-TJ-02-07): the old
// 100 x 5ms loop gave up after ~500ms, which slow machines exceed
// before the checkout state settles (false red). Poll the predicate
// until it holds or the 10s deadline passes.
async function until(predicate) {
  const deadline = Date.now() + 10000;
  for (;;) {
    const value = predicate();
    if (value) return value;
    if (Date.now() >= deadline) assert.fail('Timed out waiting for checkout state');
    await new Promise(resolve => setTimeout(resolve, 5));
  }
}

const appMarkup = '<main><section>' + periods.map(([label, , base], i) =>
  '<label><input type="radio" name="period"' + (i === 0 ? ' checked' : '') +
  '><span>' + label + '</span><strong>' + money(base) + '</strong></label>'
).join('') + '</section><div><p>总计 <b>' + money(periods[0][2]) + '</b></p></div></main>';

async function fixture({
  planId = 104, subscription = null, via = 'fetch', catalogFails = false, statusPlan,
  skipPlanCapture = false, planLookupFails = false,
} = {}, test) {
  const calls = [];
  // Synthetic fixture plan ids (F-TJ-02-08): 102 = ordinary plan,
  // 103/104 = machine-region plans — invented ids, not production ids.
  // The priced plan keeps id 3: the production script under test
  // (theme/suzu/assets/suzu-enterprise.js) hardcodes plan 3 for the
  // human-service feature (renderHumanService route '/plan/3',
  // planPrices.get(3), classifyOrder planId === 3), so this fixture
  // cannot exercise that feature under any other id. De-fingerprinting
  // id 3 requires a production-code change — see build doc, 待裁决.
  const plans = [3, 102, 103, 104].map(id => ({
    id, machine_region_required: id === 103 || id === 104, sell: true,
    ...(id === 3 ? Object.fromEntries(periods.map(([, field, base]) => [field, base * 100])) : {}),
  }));
  const server = createServer(async (request, response) => {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const { pathname, searchParams } = new URL(request.url, 'http://localhost');
    calls.push({ pathname, searchParams, body: Buffer.concat(chunks).toString(), method: request.method });
    let data;
    switch (pathname) {
      case endpoints.plan:
        if (searchParams.has('id') && planLookupFails) {
          response.writeHead(503).end('unavailable');
          return;
        }
        data = searchParams.has('id') ? plans.find(plan => plan.id === Number(searchParams.get('id'))) : plans;
        break;
      case endpoints.subscription:
        data = { plan_id: subscription };
        break;
      case endpoints.catalog:
        if (catalogFails) {
          response.writeHead(503).end('unavailable');
          return;
        }
        data = { regions: [{ code: 'HK', name: '香港' }, { code: 'JP', name: '日本' }] };
        break;
      case endpoints.status:
        data = { machine: statusPlan == null ? null : { plan_id: statusPlan } };
        break;
      case endpoints.order:
        data = 'order-number';
        break;
      default:
        response.writeHead(404).end();
        return;
    }
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({ status: 'success', data }));
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  const url = 'http://127.0.0.1:' + server.address().port;
  const dom = new JSDOM('<div id="app"><div id="layout">' + appMarkup + '</div></div>', {
    url: url + '/#/plan/' + planId, runScripts: 'outside-only'
  });
  const { window } = dom;
  const { document } = window;
  window.localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN', JSON.stringify({ value: 'test-token' }));
  window.Response = Response;
  window.AbortController = AbortController;
  const observers = [];
  const MutationObserver = window.MutationObserver;
  window.MutationObserver = class extends MutationObserver {
    constructor(callback) {
      super(callback);
      observers.push(this);
    }
  };
  window.fetch = (input, init) => fetch(typeof input === 'string' ? new URL(input, url) : input, init);
  window.eval(script);
  await tick();

  function xhr(method, endpoint, body, contentType = 'application/json') {
    const request = new window.XMLHttpRequest();
    const events = [];
    const settled = new Promise(resolve => {
      for (const name of ['abort', 'load', 'error']) request.addEventListener(name, () => events.push(name));
      request.addEventListener('loadend', () => {
        events.push('loadend');
        resolve({ status: request.status, readyState: request.readyState, events });
      });
    });
    request.open(method, endpoint);
    if (method === 'POST') request.setRequestHeader('Content-Type', contentType);
    request.send(body);
    return { request, settled, events };
  }

  const count = endpoint => calls.filter(call => call.pathname === endpoint).length;
  const planLookups = () => calls.filter(call => call.pathname === endpoints.plan && call.searchParams.has('id'))
    .map(call => call.searchParams.get('id'));
  const orders = () => calls.filter(call => call.pathname === endpoints.order);
  const modal = () => document.querySelector('#suzu-region-step');
  const confirm = () => document.querySelector('#suzu-region-confirm').click();
  const select = () => { modal().querySelector('input[value="HK"]').checked = true; };
  const cancel = () => document.querySelector('#suzu-region-back').click();
  const orderBody = '{ "plan_id": ' + planId + ', "period": "month_price", "coupon_code": "ABC", "nested": {"keep": true} }';
  const fetchOrder = (body, contentType) => window.fetch(endpoints.order, {
    method: 'POST', body: body ?? orderBody,
    headers: contentType ? { 'Content-Type': contentType } : undefined,
  });
  try {
    for (const endpoint of [
      ...(skipPlanCapture ? [] : [endpoints.plan]),
      ...(subscription === 'unknown' ? [] : [endpoints.subscription]),
    ]) {
      if (via === 'xhr') assert.equal((await xhr('GET', endpoint).settled).status, 200);
      else assert.equal((await window.fetch(endpoint)).status, 200);
    }
    assert.equal(count(endpoints.catalog), 0, 'Page load must not fetch the region catalog');
    assert.equal(count(endpoints.status), 0, 'Checkout page load must not fetch business status');
    assert.equal(document.querySelector('[id*="machine-region"], #suzu-region-card, #suzu-ent-card'), null);
    assert.equal(modal(), null);
    await test({ window, document, count, planLookups, orders, modal, confirm, select, cancel, orderBody, fetchOrder, xhr });
  } finally {
    observers.forEach(observer => observer.disconnect());
    window.close();
    await new Promise(resolve => server.close(resolve));
  }
}

async function checkPriceSwitches(page, periodCount) {
  const { document, window } = page;
  const total = document.querySelector('main b');
  const text = total.firstChild;
  const options = [...document.querySelectorAll('main section label')];
  const checkbox = document.querySelector('#suzu-human-service-check');
  const change = element => element.dispatchEvent(new window.Event('change', { bubbles: true }));
  checkbox.checked = true;
  change(checkbox);
  assert.equal(text.data, money(periods[0][3]));
  for (let i = 1; i < periodCount; i++) {
    const [, , base, withService] = periods[i];
    const option = options[i];
    const radio = option.querySelector('input');
    const price = option.querySelector('strong');
    assert.equal(price.textContent, money(base));
    text.data = money(base);
    radio.checked = true;
    change(radio);
    await tick();
    assert.equal(total.firstChild, text);
    assert.equal(text.data, money(withService));
    assert.equal(price.textContent, money(withService));
  }
  checkbox.checked = false;
  change(checkbox);
  assert.equal(total.firstChild, text);
  assert.equal(text.data, money(periods[periodCount - 1][2]));
}

const formContentType = 'application/x-www-form-urlencoded';

async function confirmFormMachineOrder(via) {
  await fixture({ planId: 103, via }, async page => {
    const body = 'plan_id=103&period=month_price';
    const pending = via === 'xhr'
      ? page.xhr('POST', endpoints.order, body, formContentType).settled
      : page.fetchOrder(body, formContentType);
    await until(page.modal);
    assert.equal(page.orders().length, 0);
    page.select();
    page.confirm();
    assert.equal((await pending).status, 200);
    assert.equal(page.orders().length, 1);
    const sent = page.orders()[0].body;
    assert.deepEqual(Object.fromEntries(new URLSearchParams(sent)), {
      plan_id: '103', period: 'month_price', machine_region: 'HK',
    });
  });
}

const cases = {
  fetchFormMachineOrder: () => confirmFormMachineOrder('fetch'),
  xhrFormMachineOrder: () => confirmFormMachineOrder('xhr'),

  fetchCancellation: () => fixture({}, async page => {
    const button = page.document.createElement('button');
    page.document.querySelector('main').appendChild(button);
    async function placeOrder() {
      button.disabled = true;
      try {
        return await page.fetchOrder();
      } finally {
        button.disabled = false;
      }
    }
    const pending = placeOrder();
    await until(page.modal);
    assert.equal(button.disabled, true);
    page.cancel();
    const response = await pending;
    assert.equal(response.status, 422);
    assert.equal((await response.json()).message, '已取消下单');
    assert.equal(button.disabled, false);
    assert.equal(page.modal(), null);
    assert.equal(page.orders().length, 0);
  }),

  xhrCancellation: () => fixture({ via: 'xhr' }, async page => {
    const { settled, events } = page.xhr('POST', endpoints.order, page.orderBody);
    await until(page.modal);
    assert.deepEqual(events, []);
    page.cancel();
    const result = await settled;
    assert.deepEqual(result.events, ['abort', 'loadend']);
    assert.equal(result.status, 0);
    assert.equal(result.readyState, 0);
    assert.equal(page.modal(), null);
    assert.equal(page.orders().length, 0);
  }),

  duplicateAndRegionConfirmation: () => fixture({}, async page => {
    const pending = page.fetchOrder();
    const duplicate = page.xhr('POST', endpoints.order, page.orderBody);
    assert.deepEqual((await duplicate.settled).events, ['abort', 'loadend']);
    assert.equal((await page.fetchOrder()).status, 422);
    await until(page.modal);
    page.confirm();
    assert.equal(page.modal().querySelector('.suzu-region-error').textContent, '请先选择地区');
    assert.equal(page.orders().length, 0);
    page.select();
    page.confirm();
    assert.equal((await pending).status, 200);
    assert.equal(page.orders().length, 1);
    assert.equal(page.count(endpoints.catalog), 1);
    assert.equal(page.count(endpoints.status), 0);
    assert.deepEqual(JSON.parse(page.orders()[0].body), { ...JSON.parse(page.orderBody), machine_region: 'HK' });
  }),

  routeChangeAndDestruction: async () => {
    for (const destroy of [
      page => { page.window.location.hash = '#/profile'; },
      page => page.document.querySelector('main').remove(),
      page => page.window.dispatchEvent(new page.window.Event('pagehide')),
    ]) {
      await fixture({}, async page => {
        const pending = page.fetchOrder();
        const dialog = await until(page.modal);
        destroy(page);
        assert.equal((await pending).status, 422);
        dialog.querySelector('#suzu-region-confirm').click();
        assert.equal(page.modal(), null);
        assert.equal(page.orders().length, 0);
      });
    }
  },

  explicitRegion: () => fixture({}, async page => {
    const body = page.orderBody.replace(' }', ', "machine_region": "JP" }');
    assert.equal((await page.fetchOrder(body)).status, 200);
    assert.equal(page.orders()[0].body, body);
    assert.equal(page.modal(), null);
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 0);
  }),

  plan6PassesThrough: () => fixture({ planId: 102, catalogFails: true }, async page => {
    assert.equal((await page.fetchOrder()).status, 200);
    assert.equal((await page.xhr('POST', endpoints.order, page.orderBody).settled).status, 200);
    assert.deepEqual(page.orders().map(order => order.body), [page.orderBody, page.orderBody]);
    assert.equal(page.modal(), null);
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 0);
  }),

  ordinaryPlanWhileMachineCheckoutIsPending: () => fixture({}, async page => {
    const machine = page.fetchOrder();
    await until(page.modal);
    const regionCalls = page.count(endpoints.catalog);
    const ordinaryBody = page.orderBody.replace('"plan_id": 104', '"plan_id": 102');
    assert.equal((await page.fetchOrder(ordinaryBody)).status, 200);
    assert.equal((await page.xhr('POST', endpoints.order, ordinaryBody).settled).status, 200);
    assert.deepEqual(page.orders().map(order => order.body), [ordinaryBody, ordinaryBody]);
    assert.equal(page.count(endpoints.catalog), regionCalls);
    assert.equal(page.count(endpoints.status), 0);
    assert.equal(page.count(endpoints.plan), 1);
    page.cancel();
    assert.equal((await machine).status, 422);
    assert.equal(page.orders().length, 2);
  }),

  machineRenewal: () => fixture({ subscription: 104, via: 'xhr' }, async page => {
    assert.equal((await page.xhr('POST', endpoints.order, page.orderBody).settled).status, 200);
    assert.equal((await page.fetchOrder()).status, 200);
    assert.deepEqual(page.orders().map(order => order.body), [page.orderBody, page.orderBody]);
    assert.equal(page.modal(), null);
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 0);
  }),

  machineRenewalStatusFallback: () => fixture({ subscription: 'unknown', statusPlan: 104 }, async page => {
    assert.equal((await page.fetchOrder()).status, 200);
    assert.equal(page.orders()[0].body, page.orderBody);
    assert.equal(page.modal(), null);
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 1);
  }),

  catalogFailure: () => fixture({ catalogFails: true }, async page => {
    const response = await page.fetchOrder();
    assert.equal(response.status, 422);
    assert.equal((await response.json()).message, '暂时无法加载整机地区，请稍后重试');
    const xhr = await page.xhr('POST', endpoints.order, page.orderBody).settled;
    assert.deepEqual(xhr.events, ['abort', 'loadend']);
    assert.equal(page.document.querySelector('[role="alert"]').textContent, '暂时无法加载整机地区，请稍后重试');
    assert.equal(page.count(endpoints.catalog), 2);
    assert.equal(page.modal(), null);
    assert.equal(page.orders().length, 0);
  }),

  humanServicePricingAndEntitlements: () => fixture({ planId: 3 }, async page => {
    const { document, window } = page;
    const main = document.querySelector('main');
    const total = main.querySelector('b');
    const options = [...main.querySelectorAll('section label')];
    const checkbox = document.querySelector('#suzu-human-service-check');
    const change = element => element.dispatchEvent(new window.Event('change', { bubbles: true }));

    for (const [i, [label, period, base, withService]] of periods.entries()) {
      const option = options[i];
      const price = option.querySelector('strong');
      assert.equal(option.querySelector('span').textContent, label);
      assert.equal(price.textContent, money(base));
      option.querySelector('input').checked = true;
      total.textContent = money(base);
      change(option.querySelector('input'));
      assert.equal(total.textContent, money(base));

      checkbox.checked = true;
      change(checkbox);
      await tick();
      assert.equal(total.textContent, money(withService));
      assert.equal(price.textContent, money(withService));
      const body = page.orderBody.replace('month_price', period);
      assert.equal((await page.fetchOrder(body)).status, 200);
      assert.deepEqual(JSON.parse(page.orders().at(-1).body), { ...JSON.parse(body), human_service: true });

      checkbox.checked = false;
      change(checkbox);
      assert.equal(total.textContent, money(base));
      assert.equal(price.textContent, money(base));
      assert.equal((await page.fetchOrder(body)).status, 200);
      assert.equal(page.orders().at(-1).body, body);
    }
    checkbox.checked = true;
    change(checkbox);
    const formBody = 'plan_id=3&period=month_price&coupon_code=ABC';
    assert.equal((await page.fetchOrder(formBody, formContentType)).status, 200);
    assert.deepEqual(Object.fromEntries(new URLSearchParams(page.orders().at(-1).body)), {
      plan_id: '3', period: 'month_price', coupon_code: 'ABC', human_service: '1',
    });
    const reset = page.orderBody.replace('month_price', 'reset_price');
    assert.equal((await page.fetchOrder(reset)).status, 200);
    assert.equal(page.orders().at(-1).body, reset);
    main.classList.add('rerender');
    await tick();
    const notes = [...main.querySelectorAll('.suzu-period-note')];
    assert.equal(notes.length, 4);
    assert.deepEqual(notes.map(note => note.previousElementSibling.textContent), periods.slice(2).map(([label]) => label));
    assert.ok(notes.every(note => note.textContent === '此套餐含有专享线路'));
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 0);
  }),

  humanServicePriceCollision: () => fixture({ planId: 3 }, page => checkPriceSwitches(page, 2)),

  humanServiceContinuousSwitching: () => fixture({ planId: 3 }, page => checkPriceSwitches(page, 3)),

  humanServiceRestorePreservesFreshOriginal: () => fixture({ planId: 3 }, async ({ document, window }) => {
    const text = document.querySelector('main b').firstChild;
    const checkbox = document.querySelector('#suzu-human-service-check');
    checkbox.checked = true;
    checkbox.dispatchEvent(new window.Event('change', { bubbles: true }));
    assert.equal(text.data, money(periods[0][3]));
    text.data = money(periods[0][3]);
    document.querySelectorAll('main section input')[1].checked = true;
    checkbox.checked = false;
    checkbox.dispatchEvent(new window.Event('change', { bubbles: true }));
    await tick();
    assert.equal(text.data, money(periods[0][3]));
    assert.equal(document.querySelector('main strong').textContent, money(periods[0][2]));
  }),

  unknownMachinePlan: async () => {
    for (const via of ['fetch', 'xhr']) {
      await fixture({ skipPlanCapture: true, via }, async page => {
        const pending = via === 'fetch' ? page.fetchOrder() : page.xhr('POST', endpoints.order, page.orderBody).settled;
        await until(page.modal);
        assert.equal(page.count(endpoints.plan), 1);
        assert.deepEqual(page.planLookups(), ['104']);
        assert.equal(page.orders().length, 0);
        page.select();
        page.confirm();
        assert.equal((await pending).status, 200);
        assert.equal(page.orders().length, 1);
        assert.equal(JSON.parse(page.orders()[0].body).machine_region, 'HK');
      });
    }
  },

  unknownOrdinaryPlan: () => fixture({ planId: 102, skipPlanCapture: true }, async page => {
    assert.equal((await page.fetchOrder()).status, 200);
    assert.equal(page.count(endpoints.plan), 1);
    assert.deepEqual(page.planLookups(), ['102']);
    assert.deepEqual(page.orders().map(order => order.body), [page.orderBody]);
    assert.equal(page.count(endpoints.catalog), 0);
    assert.equal(page.count(endpoints.status), 0);
  }),

  unknownPlanLookupFailure: () => fixture({ skipPlanCapture: true, planLookupFails: true }, async page => {
    const response = await page.fetchOrder();
    assert.equal(response.status, 422);
    assert.equal((await response.json()).message, '暂时无法加载整机地区，请稍后重试');
    assert.deepEqual(page.planLookups(), ['104']);
    assert.equal(page.orders().length, 0);
    assert.equal(page.modal(), null);
    const xhr = await page.xhr('POST', endpoints.order, page.orderBody).settled;
    assert.deepEqual(xhr.events, ['abort', 'loadend']);
    assert.equal(page.orders().length, 0);
  }),

  machinePlanAfterTokenSwitch: () => fixture({}, async page => {
    const { window } = page;
    const key = 'VUE_NAIVE_ACCESS_TOKEN';
    const newValue = JSON.stringify({ value: 'next-token' });
    window.localStorage.setItem(key, newValue);
    window.dispatchEvent(new window.StorageEvent('storage', { key, newValue }));
    const pending = page.fetchOrder();
    await until(page.modal);
    assert.equal(page.count(endpoints.plan), 2);
    assert.deepEqual(page.planLookups(), ['104']);
    page.select();
    page.confirm();
    assert.equal((await pending).status, 200);
    assert.equal(JSON.parse(page.orders()[0].body).machine_region, 'HK');
  }),

  knownMachinePlanSkipsLookup: () => fixture({}, async page => {
    assert.equal(page.count(endpoints.plan), 1);
    const pending = page.fetchOrder();
    await until(page.modal);
    page.select();
    page.confirm();
    assert.equal((await pending).status, 200);
    assert.equal(page.count(endpoints.plan), 1);
    assert.deepEqual(page.planLookups(), []);
  }),
};

(async () => {
  for (const [name, test] of Object.entries(cases)) {
    await test();
    process.stdout.write('PASS ' + name + '\n');
  }
  process.stdout.write('Passed ' + Object.keys(cases).length + ' storefront smoke cases\n');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
