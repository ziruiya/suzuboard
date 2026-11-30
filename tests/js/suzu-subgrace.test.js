/*
 * Node unit tests for the pure helpers of theme/Xboard/assets/suzu-subgrace.js
 * (subtoken-grace V1.0: R-11 countdown truth, getSubscribe grace parsing).
 * Run: node tests/js/suzu-subgrace.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const { formatCountdown, graceStateFromSubscribe, createContextGuard } = require(path.join(__dirname, '..', '..', 'theme', 'Xboard', 'assets', 'suzu-subgrace.js'));

// Countdown is always recomputed from the server expiry (R-11).
assert.strictEqual(formatCountdown(1000 + 7 * 86400, 1000), '7 天 00:00:00');
assert.strictEqual(formatCountdown(1000 + 3661, 1000), '01:01:01');
assert.strictEqual(formatCountdown(1000 + 59, 1000), '00:00:59');
assert.strictEqual(formatCountdown(1000, 1000), '00:00:00');
assert.strictEqual(formatCountdown(999, 1000), '00:00:00'); // never negative

// Grace state parsing tolerates a missing token_grace block (old cache).
assert.deepStrictEqual(graceStateFromSubscribe(null), { active: false, expiresAt: null, secondsLeft: 0, subscribeUrl: '', notice: null });
assert.deepStrictEqual(graceStateFromSubscribe({ subscribe_url: 'https://x/s/abc' }),
  { active: false, expiresAt: null, secondsLeft: 0, subscribeUrl: 'https://x/s/abc', notice: null });
assert.deepStrictEqual(
  graceStateFromSubscribe({ token_grace: { active: true, expires_at: 2000000000, seconds_left: 42 }, subscribe_url: 'u' }),
  { active: true, expiresAt: 2000000000, secondsLeft: 42, subscribeUrl: 'u', notice: null });

// SG-05-R1: the admin-reset notice is parsed through to the card state.
assert.deepStrictEqual(
  graceStateFromSubscribe({ token_notice: { type: 'admin_reset', at: 1795000000 }, subscribe_url: 'u' }).notice,
  { type: 'admin_reset', at: 1795000000 });

// SG-05-R3: a response captured under account A must be discarded after
// the context switches to account B (or the route changes).
{
  const guard = createContextGuard();
  guard.setContext('Bearer A', '/dashboard');
  const ticketA = guard.capture();
  assert.strictEqual(guard.isCurrent(ticketA), true);
  guard.setContext('Bearer B', '/dashboard'); // account switch bumps the generation
  assert.strictEqual(guard.isCurrent(ticketA), false);
  const ticketB = guard.capture();
  assert.strictEqual(guard.isCurrent(ticketB), true);
  guard.setContext('Bearer B', '/plan'); // route change with the same account also invalidates
  assert.strictEqual(guard.isCurrent(ticketB), false);
  assert.strictEqual(guard.isCurrent(null), false);
}

// SG-05-R3-R1: the delayed-response case GPT required — the session
// value changes but sync() has NOT run yet, so the cached context still
// matches (isCurrent true). The commit-time live comparison must still
// reject the stale response: it must not render account A's subscribe
// URL into account B's page.
{
  const guard = createContextGuard();
  guard.setContext('Bearer A', '/dashboard');
  const ticket = guard.capture(); // request dispatched for account A
  // ...meanwhile the user switches to account B; no observer has fired,
  // so sync() has not updated the guard's cached context:
  assert.strictEqual(guard.isCurrent(ticket), true); // cache alone would pass — the R3 hole
  assert.strictEqual(guard.isLive(ticket, 'Bearer B', '/dashboard'), false); // live read rejects it
  assert.strictEqual(guard.isLive(ticket, 'Bearer A', '/plan'), false); // live route change also rejects
  assert.strictEqual(guard.isLive(ticket, 'Bearer A', '/dashboard'), true); // unchanged context passes
  assert.strictEqual(guard.isLive(null, 'Bearer A', '/dashboard'), false);
}

console.log('suzu-subgrace.test.js: all assertions passed');
