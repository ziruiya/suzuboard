'use strict';

const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const repoRoot = path.resolve(__dirname, '../..');

const adminCssPath = path.join(repoRoot, 'public/suzu-assets/suzu-uifix.css');
const themeCssPath = path.join(repoRoot, 'theme/suzu/assets/suzu-uifix.css');
const adminBladePath = path.join(repoRoot, 'resources/views/admin.blade.php');
const adminLayoutBladePath = path.join(repoRoot, 'resources/views/admin/layout.blade.php');
const dashboardBladePath = path.join(repoRoot, 'theme/suzu/dashboard.blade.php');
const themeIndexPath = path.join(repoRoot, 'theme/suzu/index.html');

// (1) both CSS files exist and are identical
assert.ok(fs.existsSync(adminCssPath), 'public/suzu-assets/suzu-uifix.css must exist');
assert.ok(fs.existsSync(themeCssPath), 'theme/suzu/assets/suzu-uifix.css must exist');

const adminCss = fs.readFileSync(adminCssPath, 'utf8');
const themeCss = fs.readFileSync(themeCssPath, 'utf8');
assert.strictEqual(adminCss, themeCss, 'both suzu-uifix.css files must be identical');

function extractMediaBlock(cssText) {
  const stripped = cssText.replace(/\/\*[\s\S]*?\*\//g, '');
  const marker = '@media (max-width: 767.98px)';
  const idx = stripped.indexOf(marker);
  assert.notStrictEqual(idx, -1, `missing "${marker}"`);
  const openBrace = stripped.indexOf('{', idx + marker.length);
  assert.notStrictEqual(openBrace, -1, 'missing opening brace for media query');
  let depth = 0;
  let closeBrace = -1;
  for (let i = openBrace; i < stripped.length; i += 1) {
    if (stripped[i] === '{') depth += 1;
    else if (stripped[i] === '}') {
      depth -= 1;
      if (depth === 0) {
        closeBrace = i;
        break;
      }
    }
  }
  assert.notStrictEqual(closeBrace, -1, 'missing closing brace for media query');
  return {
    mediaBody: stripped.slice(openBrace + 1, closeBrace),
    outside: stripped.slice(0, idx) + stripped.slice(closeBrace + 1),
  };
}

for (const [label, css] of [
  ['public/suzu-assets/suzu-uifix.css', adminCss],
  ['theme/suzu/assets/suzu-uifix.css', themeCss],
]) {
  // (2) each contains '@media (max-width: 767.98px)'
  assert.ok(css.includes('@media (max-width: 767.98px)'), `${label} missing media query`);

  const { mediaBody, outside } = extractMediaBlock(css);

  // (3) each contains a rule matching input, textarea, select with font-size: 16px !important inside the media query
  assert.match(
    mediaBody,
    /input\s*,\s*textarea\s*,\s*select\s*\{\s*font-size\s*:\s*16px\s+!important\s*;?\s*\}/,
    `${label} missing input/textarea/select 16px !important rule inside media query`
  );

  // (4) no 'font-size' occurrence outside the media-query block
  assert.strictEqual(
    outside.includes('font-size'),
    false,
    `${label} must not contain font-size outside @media (max-width: 767.98px)`
  );
}

// (5) admin.blade.php contains 'suzu-assets/suzu-uifix.css' (outside @if/@else, before </head>)
const adminBlade = fs.readFileSync(adminBladePath, 'utf8');
assert.ok(adminBlade.includes('suzu-assets/suzu-uifix.css'), 'admin.blade.php must reference suzu-assets/suzu-uifix.css');
const endifIdx = adminBlade.lastIndexOf('@endif');
const headEndIdx = adminBlade.indexOf('</head>');
const uifixIdx = adminBlade.indexOf('suzu-assets/suzu-uifix.css');
assert.ok(endifIdx !== -1 && uifixIdx > endifIdx && uifixIdx < headEndIdx, 'admin.blade.php link must be after @endif and before </head>');

// (6) dashboard.blade.php contains 'suzu-uifix.css'
const dashboardBlade = fs.readFileSync(dashboardBladePath, 'utf8');
assert.ok(dashboardBlade.includes('suzu-uifix.css'), 'dashboard.blade.php must reference suzu-uifix.css');

// (7) index.html of theme contains 'suzu-uifix.css'
const themeIndex = fs.readFileSync(themeIndexPath, 'utf8');
assert.ok(themeIndex.includes('suzu-uifix.css'), 'theme/suzu/index.html must reference suzu-uifix.css');

// (8) admin/layout.blade.php contains 'suzu-assets/suzu-uifix.css' inside <head>
const adminLayoutBlade = fs.readFileSync(adminLayoutBladePath, 'utf8');
assert.ok(adminLayoutBlade.includes('suzu-assets/suzu-uifix.css'), 'admin/layout.blade.php must reference suzu-assets/suzu-uifix.css');
const layoutHeadStartIdx = adminLayoutBlade.indexOf('<head>');
const layoutHeadEndIdx = adminLayoutBlade.indexOf('</head>');
const layoutUifixIdx = adminLayoutBlade.indexOf('suzu-assets/suzu-uifix.css');
assert.ok(
  layoutHeadStartIdx !== -1 && layoutHeadEndIdx !== -1 && layoutUifixIdx !== -1 && layoutUifixIdx > layoutHeadStartIdx && layoutUifixIdx < layoutHeadEndIdx,
  'admin/layout.blade.php link must be inside <head> (after <head> and before </head>)'
);

console.log('suzu-uifix.test.js: all assertions passed');
