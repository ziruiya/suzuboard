'use strict';

const assert = require('node:assert');
const { normalizePath, isTicketPath, ticketPathOf, hashPathOf, effectiveRoutePath } = require('../../theme/suzu/assets/suzu-noticket.js');

// normalizePath
assert.strictEqual(normalizePath('/ticket'), '/ticket');
assert.strictEqual(normalizePath('/ticket/'), '/ticket');
assert.strictEqual(normalizePath('/ticket?id=3'), '/ticket');
assert.strictEqual(normalizePath('/dashboard#top'), '/dashboard');
assert.strictEqual(normalizePath(''), '');
assert.strictEqual(normalizePath(null), '');

// isTicketPath: only the removed ticket pages, nothing else
assert.strictEqual(isTicketPath('/ticket'), true);
assert.strictEqual(isTicketPath('/ticket/'), true);
assert.strictEqual(isTicketPath('/ticket/46'), true);
assert.strictEqual(isTicketPath('/ticket/46?x=1'), true);
assert.strictEqual(isTicketPath('/'), false);
assert.strictEqual(isTicketPath('/dashboard'), false);
assert.strictEqual(isTicketPath('/tickets'), false);
assert.strictEqual(isTicketPath('/user/ticket'), false);
assert.strictEqual(isTicketPath('/ticketfoo'), false);
assert.strictEqual(isTicketPath(''), false);
assert.strictEqual(isTicketPath(null), false);

// ticketPathOf: relative and absolute hrefs
assert.strictEqual(ticketPathOf('/ticket'), '/ticket');
assert.strictEqual(ticketPathOf('/ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('https://www.example.com/ticket'), '/ticket');
assert.strictEqual(ticketPathOf('https://www.example.com/ticket/46?from=home'), '/ticket/46');
assert.strictEqual(ticketPathOf('https://www.example.com/dashboard'), null);
assert.strictEqual(ticketPathOf('/dashboard'), null);
assert.strictEqual(ticketPathOf('#/user/ticket'), null);
assert.strictEqual(ticketPathOf(''), null);
assert.strictEqual(ticketPathOf(null), null);
assert.strictEqual(ticketPathOf(undefined), null);

/* ---- F-T-03-07: hash-routed ticket links (SPA routes by location.hash) ---- */
assert.strictEqual(ticketPathOf('#/ticket'), '/ticket');
assert.strictEqual(ticketPathOf('#/ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('#/ticket/46?from=home'), '/ticket/46');
assert.strictEqual(ticketPathOf('https://www.nopei.com/#/ticket'), '/ticket');
assert.strictEqual(ticketPathOf('https://www.nopei.com/#/ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('#/dashboard'), null);
assert.strictEqual(ticketPathOf('https://www.nopei.com/#/dashboard'), null);
assert.strictEqual(ticketPathOf('#/user/ticket'), null);
assert.strictEqual(hashPathOf('#/ticket'), '/ticket');
assert.strictEqual(hashPathOf('/ticket'), null);
assert.strictEqual(hashPathOf('https://www.nopei.com/#/ticket/46'), '/ticket/46');
assert.strictEqual(effectiveRoutePath('/', '#/ticket'), '/ticket');
assert.strictEqual(effectiveRoutePath('/', '#/ticket/46'), '/ticket/46');
assert.strictEqual(effectiveRoutePath('/ticket', ''), '/ticket');
assert.strictEqual(effectiveRoutePath('/', '#/dashboard'), '/dashboard');
assert.strictEqual(effectiveRoutePath('/dashboard', ''), '/dashboard');

console.log('suzu-noticket.test.js: all assertions passed');

// ---- F-T-03-08 (R2-P3-082): protocol-relative / relative / encoded hrefs ----
assert.strictEqual(ticketPathOf('//evil.example/ticket'), '/ticket');
assert.strictEqual(ticketPathOf('//evil.example/ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('//evil.example/dashboard'), null);
assert.strictEqual(ticketPathOf('ticket'), '/ticket');
assert.strictEqual(ticketPathOf('./ticket'), '/ticket');
assert.strictEqual(ticketPathOf('../ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('ticket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('/%74icket'), '/ticket');
assert.strictEqual(ticketPathOf('/%74icket/46'), '/ticket/46');
assert.strictEqual(ticketPathOf('/tick%65t'), '/ticket');
assert.strictEqual(ticketPathOf('/%zz'), null);
assert.strictEqual(ticketPathOf('dashboard'), null);
assert.strictEqual(ticketPathOf('./dashboard'), null);
console.log('suzu-noticket.test.js: F-T-03-08 assertions passed');
