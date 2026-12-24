'use strict';

/*
 * Step 8 (user frontend) iOS Safari mobile input auto-zoom fix — static tests.
 *
 * Plain-node counterpart of tests/js/suzu-uifix.test.js (admin candidate
 * 29f63429, branch deploy-window/step8-uifix). This file uses a distinct
 * name (suzu-uifix-user.test.js) so the admin and user candidates do not
 * add/add-conflict on the same test path when both are merged.
 *
 * Scope under test: the USER (customer) frontend only —
 *   theme/suzu/dashboard.blade.php  (live user SPA shell, routes/web.php '/')
 *   theme/suzu/index.html           (static theme entry)
 * The admin secure-path template (resources/views/admin.blade.php) and the
 * admin custom pages (resources/views/admin/**) are OUT of scope for this
 * file (F-TJ-02-05): admin-side suzu-uifix coverage — including the admin
 * templates' own reference to the fix — is asserted by the sibling
 * tests/js/suzu-uifix.test.js, not here.
 */

const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const repoRoot = path.resolve(__dirname, '../..');

const publicCssPath = path.join(repoRoot, 'public/suzu-assets/suzu-uifix.css');
const themeCssPath = path.join(repoRoot, 'theme/suzu/assets/suzu-uifix.css');
const dashboardBladePath = path.join(repoRoot, 'theme/suzu/dashboard.blade.php');
const themeIndexPath = path.join(repoRoot, 'theme/suzu/index.html');

// (1) both CSS files exist and are identical
assert.ok(fs.existsSync(publicCssPath), 'public/suzu-assets/suzu-uifix.css must exist');
assert.ok(fs.existsSync(themeCssPath), 'theme/suzu/assets/suzu-uifix.css must exist');

const publicCss = fs.readFileSync(publicCssPath, 'utf8');
const themeCss = fs.readFileSync(themeCssPath, 'utf8');
assert.strictEqual(publicCss, themeCss, 'both suzu-uifix.css files must be identical');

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
  ['public/suzu-assets/suzu-uifix.css', publicCss],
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

  // (4) no 'font-size' occurrence outside the media-query block (desktop untouched)
  assert.strictEqual(
    outside.includes('font-size'),
    false,
    `${label} must not contain font-size outside @media (max-width: 767.98px)`
  );
}

// (5) dashboard.blade.php (user SPA shell) references the theme copy of the CSS,
//     after the existing suzu-topup.css link and before </head>
const dashboardBlade = fs.readFileSync(dashboardBladePath, 'utf8');
assert.ok(dashboardBlade.includes('suzu-uifix.css'), 'dashboard.blade.php must reference suzu-uifix.css');
const topupIdx = dashboardBlade.indexOf('suzu-topup.css');
const dashUifixIdx = dashboardBlade.indexOf('suzu-uifix.css');
const dashHeadEndIdx = dashboardBlade.indexOf('</head>');
assert.ok(topupIdx !== -1 && dashUifixIdx > topupIdx, 'dashboard suzu-uifix.css link must come after suzu-topup.css link');
assert.ok(dashHeadEndIdx !== -1 && dashUifixIdx < dashHeadEndIdx, 'dashboard suzu-uifix.css link must be before </head>');

// (6) index.html of theme contains 'suzu-uifix.css' before </head>
const themeIndex = fs.readFileSync(themeIndexPath, 'utf8');
assert.ok(themeIndex.includes('suzu-uifix.css'), 'theme/suzu/index.html must reference suzu-uifix.css');
assert.ok(
  themeIndex.indexOf('suzu-uifix.css') < themeIndex.indexOf('</head>'),
  'theme/suzu/index.html suzu-uifix.css link must be before </head>'
);

// (7)+(8) scope guards REMOVED at window2 merge (chief-review F-3 disposition):
//     these assertions ("admin templates must NOT reference suzu-uifix") only held
//     while the user-frontend candidate stood alone. In this merged window the
//     admin candidate (29f63429 + e9b4fae9) intentionally adds the same reference
//     to resources/views/admin.blade.php and resources/views/admin/layout.blade.php;
//     admin-side coverage is asserted by tests/js/suzu-uifix.test.js instead.

console.log('suzu-uifix-user.test.js: all assertions passed');
