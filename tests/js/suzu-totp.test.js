/*
 * Node unit tests for the pure helpers of theme/suzu/assets/suzu-totp.js
 * (admin TOTP login challenge overlay, BRC phase 2 frontend batch).
 * The fixtures are the exact wire shapes of the TOTP sub-batch backend
 * (AuthController::login / token2Login / loginTotp at a62f0d0).
 * Run: node tests/js/suzu-totp.test.js
 */
'use strict';
const assert = require('node:assert');
const path = require('node:path');
const H = require(path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'suzu-totp.js'));

const CH = 'a1b2c3d4'.repeat(8); // 64 hex chars

/* ---- parseChallenge ---- */
// Password login, TOTP-enabled admin: challenge instead of auth data.
assert.deepStrictEqual(
  H.parseChallenge({ status: 'success', message: 'success', data: { totp_required: true, totp_challenge: CH }, error: null }),
  { challenge: CH });
// NOTE (F-TJ-02-04): ticket login (token2Login) returns the identical
// envelope, and parseChallenge is a pure function of the body with no
// branch input, so the case above already covers the ticket shape —
// a byte-identical duplicate here asserted nothing extra. The ticket
// branch's distinguishing logic is classifyAuthCall's 'ticket' verdict,
// covered below.
// Ordinary login success: auth data, no challenge.
assert.strictEqual(
  H.parseChallenge({ status: 'success', data: { token: 't', auth_data: 'Bearer x', is_admin: true } }),
  null);
// Ticket login non-challenge branch: bare {data} body, still no challenge.
assert.strictEqual(
  H.parseChallenge({ data: { token: 't', auth_data: 'Bearer x', is_admin: true } }),
  null);
// Malformed challenge ids must not open a dialog.
assert.strictEqual(H.parseChallenge({ data: { totp_required: true, totp_challenge: 'xyz' } }), null);
assert.strictEqual(H.parseChallenge({ data: { totp_required: true, totp_challenge: CH.toUpperCase() } }), null);
assert.strictEqual(H.parseChallenge({ data: { totp_required: 'true', totp_challenge: CH } }), null);
assert.strictEqual(H.parseChallenge(null), null);
assert.strictEqual(H.parseChallenge({}), null);
assert.strictEqual(H.parseChallenge({ data: null }), null);

/* ---- classifyAuthCall ---- */
const ORIGIN = 'https://panel.example';
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/login'), 'login');
assert.strictEqual(H.classifyAuthCall('post', '/api/v2/passport/auth/login'), 'login');
// loginTotp must never be mistaken for a challenge-issuing login.
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/loginTotp'), null);
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/telegramLogin'), null);
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/register'), null);
// F-P-11-41: redemption is POST-only and the code rides the body.
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/token2Login', JSON.stringify({ verify: 'abc', redirect: 'dashboard' })), 'ticket');
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/token2Login', { verify: 'abc' }), 'ticket');
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/token2Login', 'verify=abc&redirect=dashboard'), 'ticket');
// A code in the URL query alone no longer classifies (GET or POST):
// the backend refuses GET redemption outright.
assert.strictEqual(H.classifyAuthCall('GET', ORIGIN + '/api/v1/passport/auth/token2Login?verify=abc&redirect=dashboard'), null);
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/token2Login?verify=abc'), null);
// token2Login without verify in the body is the hand-off leg, not redeem.
assert.strictEqual(H.classifyAuthCall('POST', ORIGIN + '/api/v1/passport/auth/token2Login', { token: 'xyz' }), null);
assert.strictEqual(H.classifyAuthCall('GET', ORIGIN + '/api/v1/passport/auth/token2Login?token=xyz'), null);
assert.strictEqual(H.classifyAuthCall('GET', ORIGIN + '/api/v1/user/info'), null);
assert.strictEqual(H.classifyAuthCall('POST', null), null);

/* ---- ticketRedirect / pageRedirect / hashFor ---- */
assert.strictEqual(H.ticketRedirect('/api/v1/passport/auth/token2Login', JSON.stringify({ verify: 'a', redirect: '/ticket/3' })), '/ticket/3');
assert.strictEqual(H.ticketRedirect('/api/v1/passport/auth/token2Login?verify=a&redirect=dashboard'), 'dashboard');
assert.strictEqual(H.ticketRedirect('/api/v1/passport/auth/token2Login?verify=a&redirect=%2Fticket%2F3'), '/ticket/3');
assert.strictEqual(H.ticketRedirect('/api/v1/passport/auth/token2Login?verify=a'), 'dashboard');
assert.strictEqual(H.pageRedirect('#/login'), '/dashboard');
assert.strictEqual(H.pageRedirect('#/login?redirect=/dashboard'), '/dashboard');
assert.strictEqual(H.pageRedirect('#/login?redirect=%2Fticket%2F3'), '/ticket/3');
assert.strictEqual(H.hashFor('/dashboard'), '#/dashboard');
assert.strictEqual(H.hashFor('dashboard'), '#/dashboard');
assert.strictEqual(H.hashFor(''), '#/dashboard');
assert.strictEqual(H.hashFor(null), '#/dashboard');

/* ---- tokenEntry: byte-shape parity with the SPA's PN() ---- */
{
  const now = 1700000000000;
  const entry = H.tokenEntry('Bearer abc', now);
  assert.strictEqual(entry.key, 'VUE_NAIVE_ACCESS_TOKEN');
  assert.deepStrictEqual(JSON.parse(entry.value),
    { value: 'Bearer abc', time: now, expire: now + 21600 * 1000 });
}

/* ---- classifyTotpResult ---- */
assert.deepStrictEqual(
  H.classifyTotpResult(200, { status: 'success', data: { token: 't', auth_data: 'Bearer x', is_admin: true } }),
  { kind: 'ok', authData: 'Bearer x' });
// Wrong code: backend fail envelope, HTTP 400, generic message -> retry.
assert.strictEqual(H.classifyTotpResult(400, { status: 'fail', message: 'Invalid challenge or code', data: null }).kind, 'retry');
// Attempts exhausted: HTTP 429 -> challenge is dead.
assert.deepStrictEqual(H.classifyTotpResult(429, { status: 'fail', message: 'Too many requests' }), { kind: 'dead' });
// A 200 without auth_data is not a login.
assert.strictEqual(H.classifyTotpResult(200, { status: 'success', data: { totp_required: true, totp_challenge: CH } }).kind, 'retry');
assert.strictEqual(H.classifyTotpResult(0, null).kind, 'retry');

console.log('suzu-totp.test.js: all assertions passed');
