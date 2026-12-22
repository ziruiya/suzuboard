'use strict';

const assert = require('node:assert');
const { hashRouteOf, isTicketAdminRoute, isTicketHref, isPendingLabel, PENDING_LABELS } = require('../../public/suzu-assets/admin-noticket.js');

// hashRouteOf
assert.strictEqual(hashRouteOf('#/user/ticket'), '/user/ticket');
assert.strictEqual(hashRouteOf('#/user/ticket/'), '/user/ticket');
assert.strictEqual(hashRouteOf('/admin-test#/user/ticket'), '/user/ticket');
assert.strictEqual(hashRouteOf('#/user/manage'), '/user/manage');
assert.strictEqual(hashRouteOf('/user/ticket'), '/user/ticket');
assert.strictEqual(hashRouteOf(''), '');
assert.strictEqual(hashRouteOf(null), '');

// isTicketAdminRoute
assert.strictEqual(isTicketAdminRoute('/user/ticket'), true);
assert.strictEqual(isTicketAdminRoute('/user/ticket/46'), true);
assert.strictEqual(isTicketAdminRoute('/user/manage'), false);
assert.strictEqual(isTicketAdminRoute('/user/tickets'), false);
assert.strictEqual(isTicketAdminRoute(''), false);
assert.strictEqual(isTicketAdminRoute(null), false);

// isTicketHref
assert.strictEqual(isTicketHref('#/user/ticket'), true);
assert.strictEqual(isTicketHref('/admin-test#/user/ticket'), true);
assert.strictEqual(isTicketHref('#/user/manage'), false);
assert.strictEqual(isTicketHref('#/server/manage'), false);
assert.strictEqual(isTicketHref(''), false);
assert.strictEqual(isTicketHref(undefined), false);

// isPendingLabel: exact card labels only, whitespace tolerant
assert.strictEqual(isPendingLabel('待处理工单'), true);
assert.strictEqual(isPendingLabel('Pending Tickets'), true);
assert.strictEqual(isPendingLabel('  待处理工单  '), true);
assert.strictEqual(isPendingLabel('待处理工单 3'), false);
assert.strictEqual(isPendingLabel('工单管理'), false);
assert.strictEqual(isPendingLabel(''), false);
assert.strictEqual(isPendingLabel(null), false);
assert.ok(Array.isArray(PENDING_LABELS) && PENDING_LABELS.length >= 2);

console.log('admin-noticket.test.js: all assertions passed');
