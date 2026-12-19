'use strict';

/*
 * Node unit + structural tests for theme/suzu/assets/umi.js:
 *   FIX 1: Captcha error/expired handler `_()` surfaces an error toast via
 *          window.$message.error(...) while still clearing token & resetting widget.
 *   FIX 2: Email compose sites guard against doubling the suffix when the input
 *          already contains `@`.
 *
 * Run: node tests/js/reset-captcha-fix.test.js
 */
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const umiPath = path.join(__dirname, '..', '..', 'theme', 'suzu', 'assets', 'umi.js');
const umi = fs.readFileSync(umiPath, 'utf8');

function extractBalancedBlock(src, startIdx) {
  const openIdx = src.indexOf('{', startIdx);
  assert.notStrictEqual(openIdx, -1, `expected '{' after index ${startIdx}`);
  let depth = 0;
  let inSingle = false;
  let inDouble = false;
  let inTemplate = false;
  let escaped = false;
  for (let i = openIdx; i < src.length; i++) {
    const ch = src[i];
    if (escaped) {
      escaped = false;
      continue;
    }
    if (ch === '\\') {
      escaped = true;
      continue;
    }
    if (inSingle) {
      if (ch === "'") inSingle = false;
      continue;
    }
    if (inDouble) {
      if (ch === '"') inDouble = false;
      continue;
    }
    if (inTemplate) {
      if (ch === '`') inTemplate = false;
      continue;
    }
    if (ch === "'") { inSingle = true; continue; }
    if (ch === '"') { inDouble = true; continue; }
    if (ch === '`') { inTemplate = true; continue; }
    if (ch === '{') depth++;
    else if (ch === '}') {
      depth--;
      if (depth === 0) {
        return src.slice(startIdx, i + 1);
      }
    }
  }
  assert.fail(`unterminated block starting at ${startIdx}`);
}

function countOccurrences(haystack, needle) {
  let count = 0;
  let idx = 0;
  while ((idx = haystack.indexOf(needle, idx)) !== -1) {
    count++;
    idx += needle.length;
  }
  return count;
}

// ---------------------------------------------------------------------------
// 3. Structural checks on shipped theme/suzu/assets/umi.js
// ---------------------------------------------------------------------------

// Every email+suffix compose in umi.js must be guarded against `@`.
const legacyCompose = 'c.suffix?`${c.email}${c.suffix}`:c.email';
const guardedCompose = '!c.email.includes("@")&&' + legacyCompose;
assert.strictEqual(
  countOccurrences(umi, guardedCompose),
  countOccurrences(umi, legacyCompose),
  'every email+suffix compose in umi.js must have the @ guard'
);
assert.strictEqual(
  countOccurrences(umi, guardedCompose),
  3,
  'expected exactly 3 guarded email+suffix compose sites in umi.js'
);

// Legacy silent error handler must be completely gone.
const legacySilentHandler = 'function _(){f.value="",T()}';
assert.strictEqual(
  countOccurrences(umi, legacySilentHandler),
  0,
  'silent clear+reset-only captcha error handler must not remain in umi.js'
);

// All 3 email compose sites must contain the `@` guard.
const composeSiteAnchors = [
  {
    name: 'sendEmailVerify E()',
    prefix: 'function E(){return v(this,null,(function*(){z.value=!0;const e=',
    suffix: ';try{const t=f.value?k(f.value):void 0,{data:n}=yield function(e,t){return EN.post("/passport/comm/sendEmailVerify"',
  },
  {
    name: 'forgetpassword submit B()',
    prefix: 'L.value=!0;try{const e=',
    suffix: ',{data:o}=yield function(e,t,n){return EN.post("/passport/auth/forget"',
  },
  {
    name: 'register submit D()',
    prefix: 'const{password:e,invite_code:t,email_code:o}=c,i=',
    suffix: ';L.value=!0;try{const a=f.value?k(f.value):{},{data:l}=yield(e=>EN({url:"/passport/auth/register"',
  },
];

const extractedComposeExprs = composeSiteAnchors.map((site) => {
  const pIdx = umi.indexOf(site.prefix);
  assert.notStrictEqual(pIdx, -1, `missing prefix anchor for ${site.name}`);
  assert.strictEqual(countOccurrences(umi, site.prefix), 1, `ambiguous prefix anchor for ${site.name}`);

  const exprStart = pIdx + site.prefix.length;
  const sIdx = umi.indexOf(site.suffix, exprStart);
  assert.notStrictEqual(sIdx, -1, `missing suffix anchor for ${site.name}`);
  assert.strictEqual(countOccurrences(umi, site.suffix), 1, `ambiguous suffix anchor for ${site.name}`);

  const expr = umi.slice(exprStart, sIdx);
  assert.ok(expr.includes('includes("@")'), `${site.name} compose expression must guard on '@'`);
  return { name: site.name, expr };
});

// Turnstile and reCAPTCHA bindings and surrounding flow invariants must remain intact.
assert.ok(
  umi.includes('onError:_,onExpired:_,ref_key:"vueTurnstileRef",ref:b'),
  'Turnstile component must remain bound to onError:_ and onExpired:_'
);
assert.ok(
  umi.includes('onVerify:S,onExpire:_,onFail:_,onError:_,ref_key:"vueRecaptchaRef",ref:g'),
  'reCAPTCHA component must remain bound to onExpire/onFail/onError:_'
);
assert.ok(
  umi.includes('lr(m,(e=>{e&&y.value&&S(e)}))'),
  'token watcher lr(m, ...) must remain intact'
);
assert.ok(
  umi.includes('"register"===t?D():"sendEmailVerify"===t&&E()'),
  'captcha success callback S(e) must still trigger D() / E()'
);
assert.ok(
  umi.includes('R.value=60') && umi.includes('{second}秒后可重新发送'),
  '60s resend countdown and warning must remain intact'
);
assert.ok(
  umi.includes('window.$message.error(o),Promise.resolve({code:r,message:o,errors:i})'),
  'global EN response interceptor RN must remain intact'
);

// ---------------------------------------------------------------------------
// 1. Compose rule: evaluate each extracted expression in vm sandbox
// ---------------------------------------------------------------------------
for (const { name, expr } of extractedComposeExprs) {
  const evalCompose = (email, suffix) => {
    const sandbox = { c: { email, suffix }, result: null };
    vm.createContext(sandbox);
    vm.runInContext(`result = (${expr});`, sandbox);
    return sandbox.result;
  };

  assert.strictEqual(
    evalCompose('miuraharudori@gmail.com', '@gmail.com'),
    'miuraharudori@gmail.com',
    `${name}: full email with matching suffix must not double`
  );
  assert.strictEqual(
    evalCompose('miuraharudori@outlook.com', '@gmail.com'),
    'miuraharudori@outlook.com',
    `${name}: full email with different suffix must stay as typed`
  );
  assert.strictEqual(
    evalCompose('miuraharudori', '@gmail.com'),
    'miuraharudori@gmail.com',
    `${name}: local-part with suffix must append suffix`
  );
  assert.strictEqual(
    evalCompose('miuraharudori', ''),
    'miuraharudori',
    `${name}: local-part with empty suffix must return local-part`
  );
  assert.strictEqual(
    evalCompose('miuraharudori', null),
    'miuraharudori',
    `${name}: local-part with null suffix must return local-part`
  );
}

// ---------------------------------------------------------------------------
// 2. Error callback: extract actual _() and T() from passport component & run
// ---------------------------------------------------------------------------
const passportAnchor = 'function S(e){f.value=e,h.value=!1;const t=y.value;y.value="","register"===t?D():"sendEmailVerify"===t&&E()}';
const passportIdx = umi.indexOf(passportAnchor);
assert.notStrictEqual(passportIdx, -1, 'passport component anchor S(e) not found');
assert.strictEqual(countOccurrences(umi, passportAnchor), 1, 'passport component anchor must be unique');

const errFnAnchor = 'function _(){';
const errFnIdx = umi.indexOf(errFnAnchor, passportIdx);
assert.notStrictEqual(errFnIdx, -1, 'captcha error handler function _() not found in passport component');
const errFnSrc = extractBalancedBlock(umi, errFnIdx);
assert.ok(
  errFnSrc.includes('$message.error('),
  `extracted _() must call $message.error(...), got: ${errFnSrc}`
);

const resetFnAnchor = 'function T(){';
const resetFnIdx = umi.indexOf(resetFnAnchor, passportIdx);
assert.notStrictEqual(resetFnIdx, -1, 'captcha reset helper function T() not found in passport component');
const resetFnSrc = extractBalancedBlock(umi, resetFnIdx);

{
  let resetCalls = 0;
  const errorMessages = [];
  const sandbox = {
    f: { value: 'stale-turnstile-token' },
    m: { value: 'stale-model-token' },
    C: { value: 'turnstile' },
    g: { value: null },
    b: { value: { reset: () => { resetCalls++; } } },
    window: {
      $message: {
        error: (msg) => errorMessages.push(msg),
      },
    },
  };
  vm.createContext(sandbox);
  vm.runInContext(`${resetFnSrc}\n${errFnSrc}\n_();`, sandbox);

  assert.strictEqual(sandbox.f.value, '', 'token ref f.value must be cleared');
  assert.strictEqual(sandbox.m.value, '', 'modelValue ref m.value must be cleared');
  assert.strictEqual(resetCalls, 1, 'turnstile widget reset() must be called once');
  assert.strictEqual(errorMessages.length, 1, 'window.$message.error must be called once');
  assert.strictEqual(typeof errorMessages[0], 'string', 'error message must be a string');
  assert.ok(errorMessages[0].trim().length > 0, 'error message must be non-empty');
  assert.ok(errorMessages[0].includes('验证失败'), 'error message must inform user of verification failure');
}

console.log('reset-captcha-fix.test.js: all assertions passed');
