/*
 * Node unit tests for the pure anchor-decision helpers of
 * public/suzu-assets/admin-ext.js (review M-01 acceptance cases).
 * Run: node tests/js/admin-ext.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { findAnchorGroup, validateAnchor } = require(path.join(__dirname, '..', '..', 'public', 'suzu-assets', 'admin-ext.js'));

function link(href) {
  return { getAttribute: (name) => (name === 'href' ? href : null) };
}
function group(text, hrefs) {
  return {
    textContent: text,
    querySelectorAll: (sel) => (sel === 'a' ? hrefs.map(link) : []),
  };
}
const NODE_GROUP_TEXT = '节点管理服务器管理节点管理权限组管理路由管理';
const NODE_HREFS = ['#/server/manage', '#/server/machine', '#/server/group', '#/server/route'];

// Case 1: normal structure — exactly one anchor group, valid links.
{
  const children = [
    group('仪表盘', ['#/']),
    group('系统管理配置插件主题', ['#/config/system']),
    group(NODE_GROUP_TEXT, NODE_HREFS),
    group('订阅管理套餐订单', ['#/finance/plan']),
  ];
  const anchor = findAnchorGroup(children);
  assert.strictEqual(anchor, children[2], 'normal: anchor is the node group');
  assert.strictEqual(validateAnchor(anchor), true, 'normal: anchor validates');
}

// Case 2: anchor missing — no group carries both labels.
{
  const children = [group('仪表盘', ['#/']), group('用户管理用户工单', ['#/user/manage'])];
  assert.strictEqual(findAnchorGroup(children), null, 'missing anchor -> null');
}

// Case 3: duplicate anchors — ambiguous, must refuse.
{
  const children = [group(NODE_GROUP_TEXT, NODE_HREFS), group(NODE_GROUP_TEXT, NODE_HREFS)];
  assert.strictEqual(findAnchorGroup(children), null, 'duplicate anchor -> null');
}

// Case 4: empty nav.
{
  assert.strictEqual(findAnchorGroup([]), null, 'empty nav -> null');
}

// Case 5: wrong structure — label match without the real node links.
{
  const impostor = group(NODE_GROUP_TEXT, ['#/user/manage', '#/finance/plan']);
  assert.strictEqual(validateAnchor(impostor), false, 'impostor anchor rejected');
  assert.strictEqual(validateAnchor(null), false, 'null anchor rejected');
  assert.strictEqual(validateAnchor({ textContent: NODE_GROUP_TEXT }), false, 'anchor without querySelectorAll rejected');
}

console.log('admin-ext anchor tests: 5/5 cases PASS');
