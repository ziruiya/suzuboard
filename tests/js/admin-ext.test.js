/*
 * Node unit tests for the anchor/sidebar discovery helpers of
 * public/suzu-assets/admin-ext.js (review M-01 acceptance cases).
 *
 * The DOM mocks model the dist sidebar structure of the
 * shipped bundle: there is NO #sidebar-menu
 * element; the sidebar is ASIDE > DIV > DIV.group > NAV whose children
 * are [A(仪表盘), DIV(系统管理), DIV(节点管理), DIV(订阅管理),
 * DIV(用户管理)], and the 节点管理 group's descendant UL carries the
 * #/server/manage and #/server/machine links. Discovery must be purely
 * structural + href-based so it works identically under zh-CN/en-US.
 *
 * Run: node tests/js/admin-ext.test.js
 */
'use strict';
// fmtGovTs formats in local time; pin the zone so the wall-clock
// expectations below hold on any host (F-TJ-01-05).
process.env.TZ = 'Asia/Tokyo';
const assert = require('node:assert');
const path = require('node:path');
const { findAnchorGroup, validateAnchor, findSidebarNav, scanSidebar, hrefMatches, routeIsNodeManage, extractRowName, rowsAlignWithNodes, validateLineIds, rowCategory, rowVisible, createFetchOwnership, wrapNodesFetch } = require(path.join(__dirname, '..', '..', 'public', 'suzu-assets', 'admin-ext.js'));

function link(href) {
  return { getAttribute: (name) => (name === 'href' ? href : null) };
}
function group(text, hrefs) {
  return {
    textContent: text,
    querySelectorAll: (sel) => (sel === 'a' ? hrefs.map(link) : []),
  };
}
function nav(children) {
  return { children, querySelectorAll: () => [] };
}
function aside(navs) {
  return { querySelectorAll: (sel) => (sel === 'nav' ? navs : []) };
}

const NODE_HREFS = ['#/server/manage', '#/server/machine', '#/server/group', '#/server/route'];

// Real measured sidebar shape (zh-CN labels).
function realNavZh() {
  return nav([
    group('仪表盘', ['#/']),
    group('系统管理系统配置插件管理主题配置公告管理支付配置知识库管理', ['#/config/system', '#/config/plugin']),
    group('节点管理服务器管理节点管理权限组管理路由管理', NODE_HREFS),
    group('订阅管理套餐管理订单管理优惠券管理礼品卡管理', ['#/finance/plan', '#/finance/order']),
    group('用户管理用户管理工单管理', ['#/user/manage', '#/user/ticket']),
  ]);
}
// Same structure, en-US labels — discovery must not depend on text.
function realNavEn() {
  return nav([
    group('Dashboard', ['#/']),
    group('System ManagementSystem ConfigurationPlugin Management', ['#/config/system', '#/config/plugin']),
    group('Node ManagementServer ManagementNode ManagementPermission GroupRoute Management', NODE_HREFS),
    group('SubscriptionPlan ManagementOrder Management', ['#/finance/plan', '#/finance/order']),
    group('User ManagementUser ManagementTicket Management', ['#/user/manage', '#/user/ticket']),
  ]);
}

// Case 1: real structure (zh) — nav found via aside, anchor is the node group.
{
  const n = realNavZh();
  assert.strictEqual(findSidebarNav([aside([n])]), n, 'real zh: sidebar nav found');
  assert.strictEqual(findAnchorGroup(n.children), n.children[2], 'real zh: anchor is the node group');
  assert.strictEqual(validateAnchor(n.children[2]), true, 'real zh: anchor validates');
}

// Case 2: real structure (en) — identical discovery without any zh text.
{
  const n = realNavEn();
  assert.strictEqual(findSidebarNav([aside([n])]), n, 'real en: sidebar nav found');
  assert.strictEqual(findAnchorGroup(n.children), n.children[2], 'real en: anchor is the node group');
}

// Case 3: impostor — zh node-group labels but foreign hrefs must NOT anchor.
{
  const impostor = group('节点管理服务器管理节点管理权限组管理路由管理', ['#/user/manage', '#/finance/plan']);
  assert.strictEqual(validateAnchor(impostor), false, 'impostor anchor rejected');
  const n = nav([group('仪表盘', ['#/']), impostor]);
  assert.strictEqual(findAnchorGroup(n.children), null, 'impostor: no anchor group');
  assert.strictEqual(findSidebarNav([aside([n])]), null, 'impostor: no sidebar nav');
}

// Case 4: anchor missing — no group carries both node links.
{
  const n = nav([group('仪表盘', ['#/']), group('用户管理用户工单', ['#/user/manage'])]);
  assert.strictEqual(findAnchorGroup(n.children), null, 'missing anchor -> null');
  assert.strictEqual(findSidebarNav([aside([n])]), null, 'missing anchor -> no nav');
}

// Case 5: duplicate valid anchor groups — ambiguous, must refuse.
{
  const g = () => group('节点管理服务器管理节点管理', NODE_HREFS);
  const n = nav([g(), g()]);
  assert.strictEqual(findAnchorGroup(n.children), null, 'duplicate anchor -> null');
  assert.strictEqual(findSidebarNav([aside([n])]), null, 'duplicate anchor -> no nav');
}

// Case 6: two asides each with a valid nav — ambiguous, must refuse.
{
  assert.strictEqual(
    findSidebarNav([aside([realNavZh()]), aside([realNavEn()])]),
    null,
    'two valid sidebar navs -> null'
  );
}

// Case 7: degenerate inputs fail closed.
{
  assert.strictEqual(findSidebarNav([]), null, 'no asides -> null');
  assert.strictEqual(findSidebarNav([aside([])]), null, 'aside without nav -> null');
  assert.strictEqual(findSidebarNav([null, {}]), null, 'malformed asides -> null');
  assert.strictEqual(findAnchorGroup([]), null, 'empty nav -> null');
  assert.strictEqual(validateAnchor(null), false, 'null anchor rejected');
  assert.strictEqual(validateAnchor({ textContent: '节点管理服务器管理' }), false, 'anchor without querySelectorAll rejected');
}

// Case 8 (FIX-01 counterexample): a valid nav coexisting with an
// ambiguous nav (two valid anchors) — the ambiguous nav is ambiguity,
// not absence; globally there are 3 valid anchors, so NO injection.
{
  const good = realNavZh();
  const ambiguous = nav([
    group('节点管理服务器管理节点管理', NODE_HREFS),
    group('节点管理服务器管理节点管理', NODE_HREFS),
  ]);
  const scan = scanSidebar([aside([good]), aside([ambiguous])]);
  assert.strictEqual(scan.validCount, 3, 'global count includes ambiguous nav anchors');
  assert.strictEqual(scan.nav, null, 'valid + ambiguous navs -> no sidebar');
  assert.strictEqual(findSidebarNav([aside([good]), aside([ambiguous])]), null, 'valid + ambiguous -> null');
}

// Case 9 (FIX-01 counterexample): lookalike hrefs must not validate.
{
  assert.strictEqual(hrefMatches('#/server/manage', '/server/manage'), true, 'exact route matches');
  assert.strictEqual(hrefMatches('#/server/manage/', '/server/manage'), true, 'trailing slash tolerated');
  assert.strictEqual(hrefMatches('#/server/manage-other', '/server/manage'), false, 'lookalike route rejected');
  assert.strictEqual(hrefMatches('#/server/machine2', '/server/machine'), false, 'suffixed route rejected');
  const lookalike = group('节点管理服务器管理节点管理', ['#/server/manage-other', '#/server/machine']);
  assert.strictEqual(validateAnchor(lookalike), false, 'lookalike anchor rejected');
  const n = nav([group('仪表盘', ['#/']), lookalike]);
  assert.strictEqual(findSidebarNav([aside([n])]), null, 'lookalike anchor -> no nav');
}

/* ---- NODE-SPLIT tab helpers ----
   The row mocks model the node-manage row structure of the shipped
   bundle: 11 cells, the node name in the 4th cell. Row identity is
   order against the getNodes payload, verified per row by name (the
   visible ID badge is unreliable in this dist). All node names and
   ids in these fixtures are fictional. */

// Case T1: route gate is exact.
{
  assert.strictEqual(routeIsNodeManage('#/server/manage'), true, 'manage route matches');
  assert.strictEqual(routeIsNodeManage('#/server/manage/'), true, 'trailing slash tolerated');
  assert.strictEqual(routeIsNodeManage('#/server/machine'), false, 'machine route is not manage');
  assert.strictEqual(routeIsNodeManage('#/server/manage-other'), false, 'lookalike route rejected');
  assert.strictEqual(routeIsNodeManage(''), false, 'empty hash rejected');
  assert.strictEqual(routeIsNodeManage(null), false, 'null hash rejected');
}

function nameRow(name) {
  const cells = Array.from({ length: 11 }, () => ({ textContent: '' }));
  cells[3] = { textContent: name };
  return { children: cells };
}

// Case T2: name extraction + alignment gates.
{
  assert.strictEqual(extractRowName(nameRow('  A-香港1 ')), 'A-香港1', 'name cell yields the trimmed name');
  assert.strictEqual(extractRowName(nameRow('   ')), null, 'blank name yields null');
  assert.strictEqual(extractRowName({ children: [{ textContent: 'x' }] }), null, 'short row yields null');
  assert.strictEqual(extractRowName(null), null, 'null row yields null');

  const nodes = [{ id: 11, name: 'Node JP-1' }, { id: 22, name: 'Node JP-2' }, { id: 33, name: 'Node TW-1' }];
  assert.strictEqual(rowsAlignWithNodes(['Node JP-1', 'Node JP-2', 'Node TW-1'], nodes), true, 'aligned rows pass');
  assert.strictEqual(rowsAlignWithNodes(['Node TW-1', 'Node JP-2', 'Node JP-1'], nodes), false, 'reordered rows fail');
  assert.strictEqual(rowsAlignWithNodes(['Node JP-1', 'Node JP-2'], nodes), false, 'short DOM fails');
  assert.strictEqual(rowsAlignWithNodes(['Node JP-1', 'Node JP-2', 'Node TW-1', 'x'], nodes), false, 'long DOM fails');
  assert.strictEqual(rowsAlignWithNodes(['Node JP-1', 'Node JP-2', 'Node TW-1'], [{ id: 1, name: 'Node JP-1' }, { id: 2, name: 'Node JP-2' }, { id: 3, name: 'Node TW-1 ' }]), true, 'payload names are trimmed before compare');
  const dupNodes = [{ id: 1, name: '同名' }, { id: 2, name: '同名' }];
  assert.strictEqual(rowsAlignWithNodes(['同名', '同名'], dupNodes), false, 'duplicate payload names fail closed');
  assert.strictEqual(rowsAlignWithNodes([], []), false, 'empty alignment fails');
  assert.strictEqual(rowsAlignWithNodes(null, nodes), false, 'null DOM fails');
  assert.strictEqual(rowsAlignWithNodes(['x'], null), false, 'null payload fails');
}

// Case T3: category + visibility matrix.
{
  const ent = { 61: true, 62: true };
  assert.strictEqual(rowCategory(61, ent), 'enterprise', 'registered id is enterprise');
  assert.strictEqual(rowCategory(52, ent), 'ordinary', 'unregistered id is ordinary');
  assert.strictEqual(rowCategory(61, null), 'ordinary', 'missing set degrades to ordinary');
  assert.strictEqual(rowVisible('ordinary', 'ordinary'), true, 'ordinary tab shows ordinary');
  assert.strictEqual(rowVisible('enterprise', 'ordinary'), false, 'ordinary tab hides enterprise');
  assert.strictEqual(rowVisible('enterprise', 'enterprise'), true, 'enterprise tab shows enterprise');
  assert.strictEqual(rowVisible('ordinary', 'enterprise'), false, 'enterprise tab hides ordinary');
  assert.strictEqual(rowVisible('ordinary', 'all'), true, 'all tab shows ordinary');
  assert.strictEqual(rowVisible('enterprise', 'all'), true, 'all tab shows enterprise');
}

// Case T4: lines/ids payload validation (GPT M-04) — anything that
// does not reconcile exactly is refused, never downgraded.
{
  const nodeIds = [52, 61, 43];
  const ok = validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds);
  assert.ok(ok && ok.set[61] === true && ok.counts.total === 3, 'valid payload passes');
  assert.strictEqual(validateLineIds({ counts: { enterprise: 0, ordinary: 3, total: 3 } }, nodeIds), null, 'missing id field refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: '61', counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'non-array id field refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61, 61], counts: { enterprise: 2, ordinary: 1, total: 3 } }, nodeIds), null, 'duplicate ids refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [999], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'enterprise id outside the node set refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 2, ordinary: 1, total: 3 } }, nodeIds), null, 'enterprise count mismatch refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 4 } }, nodeIds), null, 'total mismatch refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 1, total: 3 } }, nodeIds), null, 'ordinary count mismatch refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, []), null, 'empty node list refused');
  assert.strictEqual(validateLineIds(null, nodeIds), null, 'null payload refused');
  // M-04-R1: positive-integer + uniqueness discipline on BOTH sides.
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61.5], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'float enterprise id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: ['61'], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'string enterprise id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [0], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'zero enterprise id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [-61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, nodeIds), null, 'negative enterprise id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, [52, 61, 61]), null, 'duplicate node id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, [52, 61, 0]), null, 'zero node id refused');
  assert.strictEqual(validateLineIds({ enterprise_server_ids: [61], counts: { enterprise: 1, ordinary: 2, total: 3 } }, [52, 61, 43.5]), null, 'float node id refused');
}

console.log('admin-ext anchor tests: 9/9 cases PASS');
console.log('admin-ext node-tab tests: 4/4 cases PASS');

/* Case T5 (GPT M-01-R1 residual): request-level fetch ownership
   under concurrency and out-of-order completion. Drives the REAL
   wrapNodesFetch + createFetchOwnership with manually settled
   promises. The pre-fix design (one shared boolean held for the
   whole async flight, checked at completion time) fails scenario A:
   the native request settling inside the extension's flight window
   was misread as the extension's own and its refresh swallowed. */
function deferred() {
  let res, rej;
  const p = new Promise((r, j) => { res = r; rej = j; });
  return { p, res, rej };
}
function flush() { return new Promise((r) => setImmediate(r)); }

async function caseT5() {
  const ownership = createFetchOwnership();
  const calls = [];
  const fakeFetch = function () { const d = deferred(); calls.push(d); return d.p; };
  let nativeHits = 0;
  const wrapped = wrapNodesFetch(fakeFetch, ownership, (u) => /\/server\/manage\/getNodes(\?|#|$)/.test(String(u || '')), () => { nativeHits++; });
  const NODES = '/api/v2/admin-test/server/manage/getNodes';

  // Gate discipline: held only synchronously, restored even on throw.
  assert.strictEqual(ownership.capture(), false, 'gate idle at rest');
  assert.throws(() => ownership.runOwn(() => { throw new Error('boom'); }), /boom/, 'runOwn propagates');
  assert.strictEqual(ownership.capture(), false, 'gate restored after throw');

  // Scenario A (the residual): extension request in flight, native
  // request starts and settles FIRST — it must still be observed.
  ownership.runOwn(() => wrapped(NODES));            // calls[0] extension
  assert.strictEqual(ownership.capture(), false, 'gate restored synchronously, flight still pending');
  wrapped(NODES);                                     // calls[1] native
  calls[1].res({}); await flush();
  assert.strictEqual(nativeHits, 1, 'A: native settle during extension flight is observed, not swallowed');
  calls[0].res({}); await flush();
  assert.strictEqual(nativeHits, 1, 'A: extension settle registers nothing and clears nothing');
  wrapped(NODES);                                     // calls[2] native, after the interleave
  calls[2].res({}); await flush();
  assert.strictEqual(nativeHits, 2, 'A: later native settle still observed (no poisoned state)');

  // Scenario B (reverse order): native starts first, extension
  // second; extension settles first — the pending native
  // observation must survive it.
  wrapped(NODES);                                     // calls[3] native
  ownership.runOwn(() => wrapped(NODES));            // calls[4] extension
  calls[4].res({}); await flush();
  assert.strictEqual(nativeHits, 2, 'B: extension settle does not consume the pending native observation');
  calls[3].res({}); await flush();
  assert.strictEqual(nativeHits, 3, 'B: native settle after extension settle still fires');

  // Scenario C: non-getNodes native traffic is not observed, and a
  // rejected native getNodes is swallowed without firing.
  wrapped('/api/v2/admin-test/server/machine/getList'); // calls[5]
  calls[5].res({}); await flush();
  assert.strictEqual(nativeHits, 3, 'C: non-nodes URL not observed');
  wrapped(NODES);                                     // calls[6] native, will reject
  calls[6].rej(new Error('net down')); await flush();
  assert.strictEqual(nativeHits, 3, 'C: rejected native request does not fire the refresh');

  console.log('admin-ext fetch-ownership tests: 1/1 cases PASS');
}

caseT5().catch((e) => { console.error(e); process.exitCode = 1; });

const { parseDialogUserId, resolveDialogUserId, validateGovStatusPayload, govStateView, fmtGovTs } =
  require(path.join(__dirname, '..', '..', 'public', 'suzu-assets', 'admin-ext.js'));

assert.strictEqual(parseDialogUserId('用户编号： 123 '), 123);
assert.strictEqual(parseDialogUserId('Account:42'), 42);
assert.strictEqual(parseDialogUserId('Account:42 users'), null);
assert.strictEqual(parseDialogUserId(null), null);
assert.strictEqual(parseDialogUserId('a'.repeat(63) + ':1'), null);

// F-T-01-14: the dialog user id feeds governance/shard write POSTs, so
// it is only trusted when every colon-number muted element in the
// dialog agrees on it. A first-match read would silently take whichever
// element renders first (e.g. an unrelated field ending in a number).
assert.strictEqual(resolveDialogUserId(['User detail - ID: 7']), 7);
assert.strictEqual(resolveDialogUserId(['User detail - ID: 7', 'Ref: 7']), 7);
assert.strictEqual(resolveDialogUserId(['no number here', 'ID: 7']), 7);
assert.strictEqual(resolveDialogUserId(['Balance: 999', 'User detail - ID: 7']), null);
assert.strictEqual(resolveDialogUserId(['User detail - ID: 7', 'Order: 8']), null);
assert.strictEqual(resolveDialogUserId(['no number here']), null);
assert.strictEqual(resolveDialogUserId([]), null);
assert.strictEqual(resolveDialogUserId(null), null);
assert.strictEqual(resolveDialogUserId([null, 42, 'ID: 3']), 3);
console.log('admin-ext resolveDialogUserId tests: PASS');

const expiry = Date.UTC(2026, 11, 2, 19, 5) / 1000; // 2026-12-03 04:05 in the pinned Asia/Tokyo zone
const govBase = { user_id: 123, exempt: false, gov: null, suppressed_until: null };
const govLimited = { status: 'LIMITED', generation: 1, limit_bps: 102400, started_at: expiry - 86400, expires_at: expiry, released_at: null };
const govReleased = { ...govLimited, status: 'RELEASED', released_at: expiry - 60 };
const validateGov = (data) => validateGovStatusPayload({ status: 'success', data });
const limitedData = { ...govBase, gov: govLimited };
assert.strictEqual(validateGov(govBase), govBase);
assert.strictEqual(validateGov(limitedData), limitedData);
assert.strictEqual(validateGovStatusPayload({ status: 'fail', data: govBase }), null);
assert.strictEqual(validateGov({ ...govBase, gov: { ...govLimited, status: 'NORMAL' } }), null);
assert.strictEqual(validateGov({ user_id: 123, exempt: false, gov: null }), null);
assert.strictEqual(validateGov({ ...govBase, gov: { status: 'LIMITED', limit_bps: 102400 } }), null);
assert.strictEqual(validateGov({ ...govBase, user_id: '123' }), null);

assert.strictEqual(fmtGovTs(expiry), '2026-12-03 04:05');
assert.deepStrictEqual(govStateView({ ...limitedData, exempt: true, suppressed_until: expiry }, expiry - 1), {
  kind: 'limited', text: '自动限速中 · 100 KB/s · 至 2026-12-03 04:05', canRelease: true,
});
const suppressedData = { ...govBase, gov: govReleased, suppressed_until: expiry };
assert.deepStrictEqual(govStateView(suppressedData, expiry - 1), {
  kind: 'suppressed', text: '已手动解除 · 本周期抑制至 2026-12-03 04:05', canRelease: false,
});
assert.deepStrictEqual(govStateView(suppressedData, expiry), {
  kind: 'released', text: '治理限速已解除', canRelease: false,
});
assert.deepStrictEqual(govStateView({ ...govBase, exempt: true }, expiry), {
  kind: 'exempt', text: '管理员套餐 · 治理豁免', canRelease: false,
});
assert.deepStrictEqual(govStateView(govBase, expiry), {
  kind: 'none', text: '未触发', canRelease: false,
});
console.log('admin-ext USER-GOV helper tests: PASS');
