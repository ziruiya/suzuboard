'use strict';

// BRC Phase 1 (spec A4-3): when window.__SUZU_OPS__ is missing, suzu-home.js
// must fall back to an empty download table (per-platform drawer choices
// come out empty / linkless) and warn - it must never fall back to inlined
// hard-coded URLs.
const assert = require('node:assert');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(__dirname + '/../../theme/suzu/assets/suzu-home.js', 'utf8');

function loadInSandbox(ops) {
  const warnings = [];
  const sandbox = {
    console: { warn: (...args) => warnings.push(args.join(' ')), log() {}, error() {} },
    module: { exports: {} },
    window: undefined,
  };
  sandbox.globalThis = sandbox;
  if (ops !== undefined) {
    sandbox.__SUZU_OPS__ = ops;
  }
  vm.createContext(sandbox);
  vm.runInContext(source, sandbox);
  return { exports: sandbox.module.exports, warnings };
}

// Case 1: __SUZU_OPS__ entirely missing -> empty table, linkless manual
// options, and a console.warn was emitted.
{
  const { exports: api, warnings } = loadInSandbox(undefined);
  // DOWNLOADS comes from the vm realm, so compare structurally via JSON.
  assert.strictEqual(JSON.stringify(api.DOWNLOADS), '{}');
  assert.ok(warnings.length >= 1, 'expected a console.warn when __SUZU_OPS__ is missing');
  for (const target of ['android', 'windows', 'macos', 'ios', 'other']) {
    // platformChoices comes from the vm realm: compare via JSON.
    assert.strictEqual(JSON.stringify(api.platformChoices(target)), '[]',
      `platform choices for ${target} must be empty when __SUZU_OPS__ is missing`);
  }
  for (const option of api.manualMacChoices()) {
    assert.strictEqual(option.url, undefined, `mac choice ${option.key} must render without a link`);
  }
}

// Case 2: __SUZU_OPS__ present but a key is missing -> that key stays
// linkless, present keys are used, key name macos_intel maps to macosIntel.
{
  const { exports: api } = loadInSandbox({
    download_urls: {
      android: '/app/SuzuProxy.apk',
      windows: '/app/win.exe',
      macos: '/app/mac-arm.dmg',
      macos_intel: '/app/mac-intel.dmg',
      ios: null
    }
  });
  assert.strictEqual(JSON.stringify(api.DOWNLOADS), JSON.stringify({
    android: '/app/SuzuProxy.apk',
    windows: '/app/win.exe',
    macos: '/app/mac-arm.dmg',
    macosIntel: '/app/mac-intel.dmg'
  }));
}

console.log('suzu-home-fallback.test.js OK');
