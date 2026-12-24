"use strict";
/*
 * M-03-R1 real-SPA replica evidence driver.
 * Drives the REAL Xboard user-center SPA (umi.js from the production theme copy)
 * in headless Chrome against an isolated replica backend (sqlite, seeded test
 * data only - never production). Verifies, on the real order component:
 *   E1  actual request path (fetch vs XHR) used for order/save
 *   E2  cancel in the region step -> SPA loading restored, can order again
 *   E3  route change mid-step -> no delayed order is sent
 *   E4  machine-regions failure -> order blocked with retryable feedback,
 *       retry succeeds afterwards
 *   E5  order-count reconciliation before/after all cancel paths (+1 only for
 *       the single confirmed order, whose body carries machine_region)
 *   E6  plan 3 human-service display on the real DOM: check -> 79, switch to
 *       quarterly while checked -> 228 (the M-01-R1 collision value, not 178),
 *       back to monthly -> 79, uncheck -> 29
 * Provision a fresh 32-byte random hex REPLICA_PROOF on the replica only.
 * Serve its literal value at /.well-known/panel-test-replica (no redirects).
 * Usage: node spa-replica-drive.js
 * Env: REPLICA_BASE (default http://127.0.0.1:8000), REPLICA_EMAIL and
 *      REPLICA_PASSWORD (both REQUIRED, no defaults), CHROME_PORT
 *      (default 9333), EVIDENCE_DIR.
 */
const { spawn } = require("node:child_process");
const { writeFileSync, mkdirSync } = require("node:fs");
const path = require("node:path");
const http = require("node:http");

const BASE = process.env.REPLICA_BASE || "http://127.0.0.1:8000";
// F-TJ-02-09: no in-repo default credentials. A replica account is
// provisioned per replica environment; its email/password MUST come
// from the environment. Failing closed here (like REPLICA_PROOF
// below) means a copy of this repo alone can never log in anywhere.
const EMAIL = process.env.REPLICA_EMAIL;
const PASSWORD = process.env.REPLICA_PASSWORD;
if (!EMAIL || !PASSWORD) {
  throw new Error("Refusing replica: REPLICA_EMAIL and REPLICA_PASSWORD must be set (no defaults)");
}
const PORT = Number(process.env.CHROME_PORT || 9333);
// Default evidence dir is repo-relative (F-TJ-02-13); override with
// EVIDENCE_DIR. (Previously a machine-local absolute path from a
// one-off GPT queue workspace was baked in as the default.)
const OUT = process.env.EVIDENCE_DIR || path.join(__dirname, "evidence", "storefront-r3");

async function verifyReplica() {
  const proof = process.env.REPLICA_PROOF || "";
  const url = new URL(BASE);
  if (url.origin !== BASE || url.protocol !== "http:" || url.hostname !== "127.0.0.1" || !url.port) {
    throw new Error("Refusing replica: expected http://127.0.0.1:<port> origin");
  }
  if (!/^[a-f0-9]{64}$/.test(proof)) throw new Error("Refusing replica: missing or invalid REPLICA_PROOF");
  // Never send the expected proof, credentials or cookies on this probe.
  const response = await fetch(BASE + "/.well-known/panel-test-replica", {
    redirect: "error", cache: "no-store", credentials: "omit", signal: AbortSignal.timeout(3000),
  }).catch(error => { throw new Error("Refusing replica: identity probe failed: " + error.message); });
  if (response.status !== 200 || (await response.text()).trim() !== proof) {
    throw new Error("Refusing replica: identity proof mismatch");
  }
}

const results = [];
function record(name, pass, detail) {
  results.push({ name, pass, detail });
  console.log(`ASSERT ${name} ${pass ? "PASS" : "FAIL"} ${detail || ""}`);
}
function info(name, detail) { console.log(`INFO ${name} ${detail || ""}`); }
const sleep = ms => new Promise(r => setTimeout(r, ms));

async function login() {
  const res = await fetch(BASE + "/api/v1/passport/auth/login", {
    redirect: "error", method: "POST", headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ email: EMAIL, password: PASSWORD }),
  });
  const j = await res.json();
  if (!j.data || !j.data.auth_data) throw new Error("login failed: " + JSON.stringify(j).slice(0, 200));
  return j.data.auth_data;
}
async function orderCount(token) {
  const res = await fetch(BASE + "/api/v1/user/order/fetch?current=1&pageSize=100", {
    redirect: "error", headers: { Authorization: token },
  });
  const j = await res.json();
  const d = j.data || {};
  if (typeof d.total === "number") return d.total;
  if (Array.isArray(d)) return d.length;
  if (Array.isArray(d.data)) return d.data.length;
  throw new Error("order/fetch shape unknown: " + JSON.stringify(j).slice(0, 200));
}
function httpJson(method, path) {
  return new Promise((resolve, reject) => {
    const req = http.request({ host: "127.0.0.1", port: PORT, path, method }, r => {
      let b = ""; r.on("data", c => b += c); r.on("end", () => { try { resolve(JSON.parse(b)); } catch (e) { reject(e); } });
    });
    req.on("error", reject); req.end();
  });
}

let msgId = 0;
const pending = new Map();
const listeners = [];
let ws;
function send(method, params = {}) {
  const id = ++msgId;
  return new Promise((resolve, reject) => {
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params }));
  });
}
function onEvent(fn) { listeners.push(fn); }
async function evaluate(expression, awaitPromise = false) {
  const r = await send("Runtime.evaluate", { expression, returnByValue: true, awaitPromise, timeout: 30000 });
  if (r.exceptionDetails) throw new Error("EVAL failed: " + JSON.stringify(r.exceptionDetails).slice(0, 400));
  return r.result ? r.result.value : undefined;
}
async function waitForOrderSave(before, timeout = 15000) {
  const start = Date.now();
  while (Date.now() - start < timeout) {
    if (requests.filter(r => r.url.includes("/order/save")).length > before) return true;
    await sleep(250);
  }
  return false;
}
async function waitFor(desc, expression, timeout = 30000) {
  const start = Date.now();
  while (Date.now() - start < timeout) {
    try { if (await evaluate(expression)) return true; } catch (e) { /* page navigating */ }
    await sleep(300);
  }
  throw new Error("TIMEOUT waiting for: " + desc);
}

const requests = []; // {url, method, type, postData}
let failRegions = false;

async function main() {
  await verifyReplica();
  mkdirSync(OUT, { recursive: true });
  const token = process.env.REPLICA_AUTH || await login();
  info("LOGIN", "token acquired");
  const chrome = spawn("google-chrome", [
    "--headless=new", "--disable-gpu", "--no-sandbox", "--disable-dev-shm-usage", "--lang=zh-CN",
    `--remote-debugging-port=${PORT}`, "--user-data-dir=/tmp/spa-replica-profile",
    "--window-size=1440,1100", "about:blank",
  ], { stdio: "ignore" });
  try {
    let target = null;
    for (let i = 0; i < 40 && !target; i++) {
      try { target = await httpJson("PUT", "/json/new?about:blank"); } catch (e) { await sleep(500); }
    }
    if (!target) throw new Error("chrome debugging endpoint never came up");
    ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej; });
    ws.onmessage = ev => {
      const m = JSON.parse(ev.data);
      if (m.id && pending.has(m.id)) {
        const p = pending.get(m.id); pending.delete(m.id);
        if (m.error) p.reject(new Error(m.error.message)); else p.resolve(m.result || {});
      } else if (m.method) {
        listeners.forEach(fn => fn(m));
      }
    };
    onEvent(m => {
      if (m.method === "Network.requestWillBeSent") {
        const r = m.params.request;
        requests.push({ url: r.url, method: r.method, type: m.params.type || "", postData: r.postData || "" });
      }
      if (m.method === "Fetch.requestPaused") {
        const id = m.params.requestId;
        const url = new URL(m.params.request.url);
        if (url.origin !== BASE || (failRegions && url.href.includes("machine-regions"))) send("Fetch.failRequest", { requestId: id, errorReason: "Failed" }).catch(() => {});
        else send("Fetch.continueRequest", { requestId: id }).catch(() => {});
      }
    });
    await send("Fetch.enable", { patterns: [{ urlPattern: "*", requestStage: "Request" }] });
    await send("Network.setBypassServiceWorker", { bypass: true });
    await send("Page.enable");
    await send("Runtime.enable");
    await send("Network.enable");
    await send("Page.addScriptToEvaluateOnNewDocument", {
      source: `if (location.origin === ${JSON.stringify(BASE)}) localStorage.setItem("VUE_NAIVE_ACCESS_TOKEN", JSON.stringify({ value: ${JSON.stringify(token)}, expire: Date.now() + 86400000 }));`,
    });
    const ordersAtStart = await orderCount(token);
    info("ORDERS_BASELINE", String(ordersAtStart));

    // ---- boot the real SPA -------------------------------------------------
    await send("Page.navigate", { url: BASE + "/" });
    await waitFor("SPA logged-in shell", `!location.href.includes("login") && document.body && document.body.innerText.length > 50`);
    await waitFor("SPA app mounted", `!!document.getElementById("app") && document.getElementById("app").children.length > 0`);
    const bootInfo = await evaluate(`({ href: location.href, hash: location.hash, hasApp: !!document.getElementById("app") })`);
    info("SPA_BOOT", JSON.stringify(bootInfo));

    const gotoPlan = async id => {
      await evaluate(`location.hash = "#/plan/${id}"`);
      try {
        await waitFor("plan page " + id, `document.body.innerText.includes(${id === 7 ? "\"独享整机\"" : "\"VIP\""})`, 12000);
      } catch (e) {
        await send("Page.navigate", { url: BASE + "/plan/" + id });
        await waitFor("plan page (path) " + id, `document.body.innerText.length > 50`, 15000);
      }
      await waitFor("plan page settled " + id,
        `(location.hash.includes("/plan/${id}") || location.pathname.includes("/plan/${id}")) && document.querySelectorAll("button").length > 0`);
    };
    const clickOrderButton = () => evaluate(`(() => {
      const btns = Array.from(document.querySelectorAll("button"));
      const okText = t => t === "Order" || t.includes("购买") || t.includes("订购") || t.includes("下单") || t.includes("立即");
      const diag = x => ({ t: (x.textContent || "").trim().slice(0, 20), w: Math.round(x.getBoundingClientRect().width),
        step: !!x.closest("#suzu-region-step"), id: x.id, tok: okText((x.textContent || "").trim()) });
      const b = btns.find(x => { const d = diag(x); return d.w > 0 && !d.step && !d.id.startsWith("suzu-") && d.tok; });
      if (!b) return "NOT-FOUND:" + btns.map(x => JSON.stringify(diag(x))).join(" ").slice(0, 400);
      b.click(); return "CLICKED:" + b.textContent.trim();
    })()`);
    const orderSaveCount = () => requests.filter(r => r.url.includes("/order/save")).length;

    // ---- plan 7: E1/E2/E3 ---------------------------------------------------
    await gotoPlan(7);
    const click1 = await clickOrderButton();
    info("ORDER_CLICK", click1);
    await waitFor("region step opens", `!!document.getElementById("suzu-region-step")`);
    record("E1_region_step_intercepts_before_send", orderSaveCount() === 0,
      "order/save sent before region chosen: " + orderSaveCount());
    const regionsReq = requests.find(r => r.url.includes("machine-regions"));
    info("E1_regions_request", regionsReq ? `${regionsReq.method} type=${regionsReq.type}` : "none");
    const shot1 = await send("Page.captureScreenshot", { format: "png" });
    writeFileSync(OUT + "/spa-region-step.png", Buffer.from(shot1.data, "base64"));

    // E2: cancel -> loading restored -> can order again
    await evaluate(`document.getElementById("suzu-region-back").click()`);
    await waitFor("region step closed after cancel", `!document.getElementById("suzu-region-step")`);
    await waitFor("order button restored after cancel", `(() => {
      const b = Array.from(document.querySelectorAll("button")).find(x => x.getBoundingClientRect().width > 0 &&
        !x.closest("#suzu-region-step") && !x.id.startsWith("suzu-") &&
        ((x.textContent || "").trim() === "Order" || /购买|订购|下单|立即/.test(x.textContent || "")));
      return !!b && !b.disabled && !/loading/.test(b.className) && !b.querySelector(".n-base-loading, .n-button__icon--loading");
    })()`, 10000).catch(() => {});
    const btnState = await evaluate(`(() => {
      const btns = Array.from(document.querySelectorAll("button"));
      const b = btns.find(x => x.getBoundingClientRect().width > 0 && !x.closest("#suzu-region-step") &&
        !x.id.startsWith("suzu-") && ((x.textContent || "").trim() === "Order" || /购买|订购|下单|立即/.test(x.textContent || "")));
      if (!b) return { found: false };
      return { found: true, disabled: !!b.disabled,
        cls: b.className, loading: /loading/.test(b.className) || !!b.querySelector(".n-base-loading, .n-button__icon--loading") };
    })()`);
    record("E2_loading_restored_after_cancel", !!(btnState.found && !btnState.disabled && !btnState.loading),
      JSON.stringify(btnState));
    const click2 = await clickOrderButton();
    record("E2_can_order_again_after_cancel",
      typeof click2 === "string" && click2.startsWith("CLICKED"), click2);
    await waitFor("region step reopens after cancel", `!!document.getElementById("suzu-region-step")`);

    // E3: route change mid-step -> nothing sent
    await evaluate(`location.hash = "#/dashboard"`);
    await waitFor("dashboard route after leaving plan", `location.hash.includes("dashboard")`);
    let e3Clean = true;
    for (let i = 0; i < 6 && e3Clean; i++) {
      if (orderSaveCount() !== 0 || (await evaluate(`!!document.getElementById("suzu-region-step")`))) e3Clean = false;
      else await sleep(250);
    }
    record("E3_no_delayed_order_on_route_change", e3Clean,
      "order/save count=" + orderSaveCount());
    const midCount = await orderCount(token);
    record("E3_order_count_unchanged", midCount === ordersAtStart, `baseline=${ordersAtStart} now=${midCount}`);

    // ---- plan 7: E4 regions failure -> blocked + retry ----------------------
    failRegions = true;
    await gotoPlan(7);
    const savesBeforeE4 = orderSaveCount();
    await clickOrderButton();
    // Feedback is a transient Naive UI toast ($message.warning) or the fallback
    // #suzu-checkout-message div; poll fast so the toast cannot expire unseen.
    let feedback = "";
    for (let i = 0; i < 25 && !feedback; i++) {
      feedback = await evaluate(`(() => {
        if (document.getElementById("suzu-checkout-message")) return "fallback-div";
        const t = document.body ? document.body.innerText : "";
        if (t.includes("暂时无法加载整机地区")) return "toast-text";
        return "";
      })()`).catch(() => "");
      if (!feedback) await sleep(200);
    }
    record("E4_no_order_when_regions_fail", orderSaveCount() === savesBeforeE4,
      "order/save delta=" + (orderSaveCount() - savesBeforeE4));
    record("E4_failure_feedback_shown", !!feedback, String(feedback || ""));
    failRegions = false;
    try {
      await waitFor("order button clickable before retry", `(() => {
        const b = Array.from(document.querySelectorAll("button")).find(x => x.getBoundingClientRect().width > 0 &&
          !x.closest("#suzu-region-step") && !x.id.startsWith("suzu-") &&
          ((x.textContent || "").trim() === "Order" || /购买|订购|下单|立即/.test(x.textContent || "")));
        return !!b && !b.disabled && !/loading/.test(b.className);
      })()`, 10000).catch(() => {});
      const retryClick = await clickOrderButton();
      info("E4_retry_click", String(retryClick));
      await waitFor("region step opens on retry", `!!document.getElementById("suzu-region-step")`, 15000);
      record("E4_retry_after_failure_works", true, "");
      await evaluate(`document.getElementById("suzu-region-back").click()`);
      await waitFor("region step closed after retry cancel", `!document.getElementById("suzu-region-step")`, 10000).catch(() => {});
    } catch (e) {
      const diag = await evaluate(`JSON.stringify({
        hash: location.hash,
        regionStep: !!document.getElementById("suzu-region-step"),
        checkoutMsg: !!document.getElementById("suzu-checkout-message"),
        text: (document.body.innerText || "").slice(0, 300)
      })`).catch(() => "eval-failed");
      info("E4_retry_diag", String(diag) + " recentRequests=" +
        JSON.stringify(requests.slice(-8).map(r => r.method + " " + r.url.split("/").slice(-2).join("/"))));
      try {
        const shot = await send("Page.captureScreenshot", { format: "png" });
        writeFileSync(OUT + "/spa-e4-retry-timeout.png", Buffer.from(shot.data, "base64"));
      } catch (e2) {}
      record("E4_retry_after_failure_works", false, String(e.message || e).slice(0, 200));
    }
    // ---- plan 7: E5 positive path (also yields E1 transport) ----------------
    await gotoPlan(7);
    await clickOrderButton();
    await waitFor("region step opens (positive)", `!!document.getElementById("suzu-region-step")`);
    await evaluate(`(() => { const r = document.querySelector("input[name=suzu-region-choice][value=JP]"); if (r) r.click(); return !!r; })()`);
    const savesBeforeConfirm = orderSaveCount();
    await evaluate(`document.getElementById("suzu-region-confirm").click()`);
    await waitForOrderSave(savesBeforeConfirm, 15000);
    const saves = requests.filter(r => r.url.includes("/order/save"));
    record("E5_exactly_one_order_after_confirm", saves.length === 1, "order/save count=" + saves.length);
    if (saves.length) {
      info("E1_order_save_transport", `${saves[0].method} type=${saves[0].type}`);
      let body = {};
      try { body = JSON.parse(saves[0].postData || "{}"); } catch (e) {
        try { body = Object.fromEntries(new URLSearchParams(saves[0].postData || "")); } catch (e2) {}
      }
      record("E5_order_body_has_region_JP", body.machine_region === "JP", "body=" + saves[0].postData.slice(0, 160));
    }
    const afterPositive = await orderCount(token);
    record("E5_order_count_plus_one", afterPositive === ordersAtStart + 1, `baseline=${ordersAtStart} now=${afterPositive}`);

    const finalCount = await orderCount(token);
    record("E5_final_order_count_reconciled", finalCount === ordersAtStart + 1,
      `baseline=${ordersAtStart} final=${finalCount} (only the confirmed order may exist)`);

    // ---- plan 3: E6 real-DOM human-service prices ---------------------------
    await gotoPlan(3);
    await waitFor("human-service checkbox injected", `!!document.getElementById("suzu-human-service-check")`, 15000);
    const readTotal = () => evaluate(`(() => {
      const text = document.body.innerText.replace(/\\s+/g, " ");
      const pats = [/总计[^\\d]*([\\d,]+(?:\\.\\d+)?)/, /Total\\s*[¥￥]\\s*([\\d,]+(?:\\.\\d+)?)\\s*CNY/, /Total[^\\d]*([\\d,]+(?:\\.\\d+)?)/];
      for (const p of pats) { const m = text.match(p); if (m) return m[1]; }
      return "NO-TOTAL";
    })()`);
    const readTotalPoll = async want => {
      let v = "";
      for (let i = 0; i < 20; i++) { v = await readTotal(); if (want.includes(v)) break; await sleep(250); }
      return v;
    };
    const t0 = await readTotal();
    await evaluate(`(() => {
      const walker = document.createTreeWalker(document.getElementById("app"), 4);
      while (walker.nextNode()) { if (/总计|Total/.test(walker.currentNode.data)) { window.__totalNode = walker.currentNode; break; } }
      return !!window.__totalNode;
    })()`);
    await evaluate(`document.getElementById("suzu-human-service-check").click()`);
    const t1 = await readTotalPoll(["79.00", "79"]);
    record("E6_plan3_checked_total_79", t1 === "79.00" || t1 === "79", `before=${t0} afterCheck=${t1}`);
    const clickPeriod = labels => {
      const wanted = JSON.stringify([labels].flat());
      return evaluate(`(() => {
        const wanted = ${wanted};
        const els = Array.from(document.querySelectorAll("#app *"));
        const leaf = els.find(x => x.children.length === 0 && wanted.some(w => (x.textContent || "").trim() === w));
        if (!leaf) return "NOT-FOUND";
        const opt = leaf.closest("[class*=cursor-pointer]") || leaf.parentElement || leaf;
        opt.click(); return "CLICKED";
      })()`);
    };
    info("E6_click_quarterly", await clickPeriod(["季付", "Quarterly"]));
    const t2 = await readTotalPoll(["228.00", "228"]);
    record("E6_switch_quarterly_checked_228", t2 === "228.00" || t2 === "228", `quarterlyChecked=${t2} (178 would be the M-01-R1 collision)`);
    const nodeInfo = await evaluate(`(() => {
      const walker = document.createTreeWalker(document.getElementById("app"), 4);
      let now = null;
      while (walker.nextNode()) { if (/总计|Total/.test(walker.currentNode.data)) { now = walker.currentNode; break; } }
      return { reused: !!window.__totalNode && now === window.__totalNode,
               connected: !!(window.__totalNode && window.__totalNode.isConnected) };
    })()`);
    info("E6_total_text_node_reuse", JSON.stringify(nodeInfo));
    const shot2 = await send("Page.captureScreenshot", { format: "png" });
    writeFileSync(OUT + "/spa-plan3-quarterly.png", Buffer.from(shot2.data, "base64"));
    info("E6_click_monthly", await clickPeriod(["月付", "Monthly"]));
    const t3 = await readTotalPoll(["79.00", "79"]);
    record("E6_back_to_monthly_checked_79", t3 === "79.00" || t3 === "79", `monthlyChecked=${t3}`);
    await evaluate(`document.getElementById("suzu-human-service-check").click()`);
    const t4 = await readTotalPoll(["29.00", "29"]);
    record("E6_unchecked_restores_29", t4 === "29.00" || t4 === "29", `unchecked=${t4}`);
  } finally {
    try { ws && ws.close(); } catch (e) {}
    chrome.kill("SIGKILL");
  }
  const failed = results.filter(r => !r.pass);
  console.log(`SUMMARY ${results.length - failed.length}/${results.length} PASS`);
  if (failed.length) process.exit(1);
}
main().catch(e => { console.error("DRIVER-ERROR", e.message); process.exit(2); });
