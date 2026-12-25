'use strict';

const assert = require('node:assert');
// BRC Phase 1 (spec A4-3): suzu-home.js reads download URLs from the ops
// registry public config; the harness provides it via globalThis, which
// the script accepts as the non-browser equivalent of window.__SUZU_OPS__.
globalThis.__SUZU_OPS__ = {
  version: 1,
  download_urls: {
    android: '/app/SuzuProxy.apk',
    windows: '/app/Clash.Verge_2.5.10_x64-setup.exe',
    macos: '/app/Clash.Verge_2.5.10_aarch64.dmg',
    macos_intel: '/app/Clash.Verge_2.5.10_x64.dmg',
    ios: null
  }
};
const {
  detectPlatform, trialState, fmtRemain, DOWNLOADS, platformChoices, manualMacChoices, renderMarkdownLite
} = require('../../theme/suzu/assets/suzu-home.js');

assert.strictEqual(detectPlatform('Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 2), 'windows');
assert.strictEqual(detectPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 0), 'macos');
assert.strictEqual(detectPlatform('Mozilla/5.0 (Linux; Android 15)', 5), 'android');
assert.strictEqual(detectPlatform('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)', 5), 'ios');
assert.strictEqual(detectPlatform('Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X)', 5), 'ios');
assert.strictEqual(detectPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', 5), 'ios');
assert.strictEqual(detectPlatform('Mozilla/5.0 (X11; Linux x86_64)', 0), 'other');
// Browser brand is irrelevant to detection (only the OS string counts):
// QQ Browser on Windows / macOS / Android must land on the same
// platforms as stock Chrome with the same OS strings.
assert.strictEqual(detectPlatform('Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/94.0.4606.71 Safari/537.36 Core/1.94.225.400 QQBrowser/11.6.5723.400', 0), 'windows');
assert.strictEqual(detectPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/94.0.4606.71 Safari/537.36 QQBrowser/11.6.5723.400', 0), 'macos');
assert.strictEqual(detectPlatform('Mozilla/5.0 (Linux; U; Android 12; zh-cn) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/89.0.4389.72 MQQBrowser/12.8 Mobile Safari/537.36', 5), 'android');

const created = 1796000000;
const deadline = created + 7200;
const info = { created_at: created, expired_at: deadline };
assert.deepStrictEqual(trialState(info, deadline - 59), { show: true, active: true, remain: 59 });
assert.deepStrictEqual(trialState(info, deadline), { show: true, active: false, remain: 0 });
assert.deepStrictEqual(trialState({ ...info, expired_at: deadline + 61 }, created), { show: false });
assert.deepStrictEqual(trialState({ ...info, expired_at: deadline - 61 }, created), { show: false });
assert.deepStrictEqual(trialState({ created_at: created }, created), { show: false });
assert.deepStrictEqual(trialState({ expired_at: deadline }, created), { show: false });
for (const offset of [-60, 60]) {
  assert.deepStrictEqual(trialState({ ...info, expired_at: deadline + offset }, created),
    { show: true, active: true, remain: 7200 });
}

assert.strictEqual(fmtRemain(0), '00:00:00');
assert.strictEqual(fmtRemain(59), '00:00:59');
assert.strictEqual(fmtRemain(3600), '01:00:00');
assert.strictEqual(fmtRemain(7261), '02:01:01');
assert.strictEqual(fmtRemain(-1), '00:00:00');
assert.strictEqual(fmtRemain(360000), '100:00:00');

assert.deepStrictEqual(DOWNLOADS, {
  windows: '/app/Clash.Verge_2.5.10_x64-setup.exe',
  macos: '/app/Clash.Verge_2.5.10_aarch64.dmg',
  macosIntel: '/app/Clash.Verge_2.5.10_x64.dmg',
  android: '/app/SuzuProxy.apk'
});

// Step-12 ruling: the download drawer offers only the visitor's own
// platform — there is no cross-platform manual selection. Windows
// points at the mirrored official Clash Verge Rev installer, macOS
// keeps both builds (UA cannot split Intel from Apple silicon), and
// iOS has no download choices at all (tutorial-only drawer).
assert.deepStrictEqual(platformChoices('android'), [
  { key: 'android', label: '安卓 APK', url: DOWNLOADS.android }
]);
assert.deepStrictEqual(platformChoices('windows'), [
  { key: 'windows', label: 'Windows 版', url: DOWNLOADS.windows }
]);
assert.deepStrictEqual(platformChoices('macos'), manualMacChoices());
assert.deepStrictEqual(platformChoices('ios'), []);
assert.deepStrictEqual(platformChoices('other'), []);
assert.deepStrictEqual(manualMacChoices(), [
  { key: 'macos', label: 'Mac（苹果芯片）', url: DOWNLOADS.macos },
  { key: 'macosIntel', label: 'Mac（Intel）', url: DOWNLOADS.macosIntel }
]);
assert.strictEqual(DOWNLOADS.android, '/app/SuzuProxy.apk');

const html = renderMarkdownLite(
  '## 安装\n### 打开软件\n\n![截图](/app.png)\n[下载](https://example.com/?a=1&b=2)\n**重要**\n<script>alert(1)</script>'
);
assert.ok(html.includes('<h2>安装</h2>'));
assert.ok(html.includes('<h3>打开软件</h3>'));
assert.ok(html.includes('<p><img src="/app.png" alt="截图" referrerpolicy="no-referrer"></p>'));
assert.ok(html.includes('<a href="https://example.com/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">下载</a>'));
assert.ok(html.includes('<p><strong>重要</strong></p>'));
assert.ok(html.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
assert.ok(!/<\/?script\b/i.test(html));
assert.ok(!renderMarkdownLite('[打开](javascript:alert(1))').includes('<a '));

console.log('suzu-home.test.js: all assertions passed');

// --- isSafeUrl (M-01) ---
const { isSafeUrl } = require('../../theme/suzu/assets/suzu-home.js');
assert.strictEqual(isSafeUrl('https://example.com/a?b=1&c=2'), true);
assert.strictEqual(isSafeUrl('http://example.com'), true);
assert.strictEqual(isSafeUrl('/uploads/img.png'), true);
assert.strictEqual(isSafeUrl('images/a.png'), true);
assert.strictEqual(isSafeUrl('https://example.com/?a=1&amp;b=2'), true);
assert.strictEqual(isSafeUrl('//example.com/path'), false);
assert.strictEqual(isSafeUrl('javascript:alert(1)'), false);
assert.strictEqual(isSafeUrl('JaVaScRiPt:alert(1)'), false);
assert.strictEqual(isSafeUrl('data:text/html;base64,AAAA'), false);
assert.strictEqual(isSafeUrl('vbscript:msgbox'), false);
assert.strictEqual(isSafeUrl('https:\\evil.com'), false);
assert.strictEqual(isSafeUrl('https://exa mple.com'), false);
assert.strictEqual(isSafeUrl('java\tscript:alert(1)'), false);
assert.strictEqual(isSafeUrl(''), false);
assert.strictEqual(isSafeUrl(null), false);
// renderMarkdownLite must not emit unsafe hrefs/srcs at all
const evil = renderMarkdownLite('[x](javascript:alert(1)) ![y](//evil.com/a.png) [z](https://ok.example/)');
assert.ok(!evil.includes('href="javascript:'), 'no javascript href');
assert.ok(!evil.includes('src="//evil.com'), 'no protocol-relative src');
assert.ok(evil.includes('href="https://ok.example/"'), 'https link kept');
console.log('suzu-home.test.js: M-01 assertions passed');

// --- isSafeUrl R1 addenda (M-01-R1: standard URL parser, no trimming) ---
assert.strictEqual(isSafeUrl('https:'), false);
assert.strictEqual(isSafeUrl('https:example.com'), true); // WHATWG URL normalizes to https://example.com/
assert.strictEqual(isSafeUrl('https://example.com'), true);
assert.strictEqual(isSafeUrl(' https://example.com'), false);
assert.strictEqual(isSafeUrl('https://example.com '), false);
assert.strictEqual(isSafeUrl('http://'), false);
assert.strictEqual(isSafeUrl('a/b:c'), true);
assert.strictEqual(isSafeUrl('path:with-colon'), false);
assert.strictEqual(isSafeUrl('&#106;avascript:alert(1)'), false);
console.log('suzu-home.test.js: M-01-R1 assertions passed');
