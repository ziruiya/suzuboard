/*
 * Node unit tests for the anchor/sidebar discovery helpers of
 * public/suzu-assets/admin-ext.js (review M-01 acceptance cases).
 *
 * The DOM mocks model the REAL dist sidebar structure, measured on the
 * shipped bundle (replica probe, 2026-11-29): there is NO #sidebar-menu
 * element; the sidebar is ASIDE > DIV > DIV.group > NAV whose children
 * are [A(仪表盘), DIV(系统管理), DIV(节点管理), DIV(订阅管理),
 * DIV(用户管理)], and the 节点管理 group's descendant UL carries the
 * #/server/manage and #/server/machine links. Discovery must be purely
 * structural + href-based so it works identically under zh-CN/en-US.
 *
 * Run: node tests/js/admin-ext.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { findAnchorGroup, validateAnchor, findSidebarNav, scanSidebar, hrefMatches } = require(path.join(__dirname, '..', '..', 'public', 'suzu-assets', 'admin-ext.js'));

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

console.log('admin-ext anchor tests: 9/9 cases PASS');
