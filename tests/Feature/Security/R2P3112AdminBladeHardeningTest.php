<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * R2-P3-112 (V-01 W3): dead scaffold removal, version/design-code
 * fingerprint removal, window.settings script-context encoding,
 * @json HEX flags, esc() sink coverage, null guards, api-token
 * fall-through, and placeholder hardening across the admin Blade set.
 */
class R2P3112AdminBladeHardeningTest extends TestCase
{
    private function src(string $rel): string
    {
        return file_get_contents(base_path($rel));
    }

    public function test_dead_laravel_scaffold_files_are_gone(): void
    {
        // F-V-01-01/02/03/04: the Mix-era scaffold (app.js -> bootstrap.js
        // with lodash/axios + commented Echo/Pusher, empty app.scss) is not
        // referenced by any build chain in this repo (no webpack.mix.js,
        // no vite config, package.json carries neither mix nor vite).
        $this->assertFileDoesNotExist(base_path('resources/js/app.js'));
        $this->assertFileDoesNotExist(base_path('resources/js/bootstrap.js'));
        $this->assertFileDoesNotExist(base_path('resources/sass/app.scss'));
        $pkg = $this->src('package.json');
        $this->assertStringNotContainsString('laravel-mix', $pkg);
        $this->assertStringNotContainsString('"vite"', $pkg);
    }

    public function test_admin_settings_use_script_safe_json_and_drop_version(): void
    {
        $blade = $this->src('resources/views/admin.blade.php');
        $start = strpos($blade, 'window.settings');
        $this->assertNotFalse($start);
        $block = substr($blade, $start, strpos($blade, '};', $start) - $start);
        // F-V-01-05: values must be JSON-encoded for the script context,
        // not {{ }} HTML-escaped into JS string literals.
        $this->assertStringContainsString('@json($title, JSON_HEX_TAG', $block);
        $this->assertStringContainsString('@json($logo, JSON_HEX_TAG', $block);
        $this->assertStringContainsString('@json($secure_path, JSON_HEX_TAG', $block);
        $this->assertStringNotContainsString('{{ $title }}', $block);
        $this->assertStringNotContainsString('{{ $logo }}', $block);
        $this->assertStringNotContainsString('{{ $secure_path }}', $block);
        // F-V-01-06: no exact backend version in window.settings.
        $this->assertStringNotContainsString('version', $block);
    }

    public function test_version_and_design_code_fingerprints_removed(): void
    {
        // F-V-01-10: layout footer must not render the exact version.
        $layout = $this->src('resources/views/admin/layout.blade.php');
        $this->assertStringNotContainsString('v{{ $appVersion }}', $layout);
        // F-V-01-07/11/21: internal design codes out of page descriptions.
        $ent = $this->src('resources/views/admin/enterprise-inventory.blade.php');
        $this->assertStringNotContainsString('SB-ENT-INV-01', $ent);
        $health = $this->src('resources/views/admin/line-health.blade.php');
        $this->assertStringNotContainsString('SB-AUTOHEAL', $health);
        $this->assertStringNotContainsString('SB-LOG', $health);
        $relay = $this->src('resources/views/admin/relay-management.blade.php');
        $this->assertStringNotContainsString('SB-RELAY-01', $relay);
        $this->assertStringNotContainsString('relay.config.v1', $relay);
        // F-V-01-16: pinned node-component version out of the page copy.
        $machine = $this->src('resources/views/admin/machine-fulfillment.blade.php');
        $this->assertStringNotContainsString('v1.13', $machine);
        $this->assertStringNotContainsString('钉死版本', $machine);
        // F-V-01-29: internal design-doc section numbers out of the page.
        $shard = $this->src('resources/views/admin/shard-detail.blade.php');
        $this->assertStringNotContainsString('§10.3', $shard);
    }

    public function test_layout_secure_path_fallback_is_strong(): void
    {
        // F-V-01-09 (verify-only; fixed earlier by F-C-02-30 in the parent
        // tree): the layout fallback must be the HMAC-based helper, never
        // the 32-bit crc32b derivation.
        $layout = $this->src('resources/views/admin/layout.blade.php');
        $this->assertStringContainsString('AdminSecurePath::fallback()', $layout);
        $this->assertStringNotContainsString('crc32b', $layout);
    }

    public function test_log3_defaults_flags_and_esc_sinks(): void
    {
        $f = $this->src('resources/views/admin/log3-investigation.blade.php');
        // F-V-01-12: no hard-coded historical query window; the script
        // fills a rolling last-24h window instead.
        $this->assertStringNotContainsString('value="2026-12-02T00:00:00Z"', $f);
        $this->assertStringNotContainsString('value="2026-12-03T00:00:00Z"', $f);
        $this->assertStringContainsString('24 * 60 * 60 * 1000', $f);
        $this->assertStringContainsString("getElementById('from').value", $f);
        // F-V-01-13: freeze reference is a placeholder, not a prefilled value.
        $this->assertStringNotContainsString('value="investigation-event"', $f);
        $this->assertStringContainsString('id="freeze-event" placeholder=', $f);
        // F-V-01-14: base @json carries the HEX flags like its siblings.
        $this->assertStringContainsString('@json($apiBase, JSON_HEX_TAG', $f);
        // F-V-01-15: named sinks are esc()-wrapped; bare forms are gone.
        foreach (['esc(m.id)', 'esc(e.entry_mapping_id)', 'esc(e.id)', 'esc(x.subject_user_id)',
                  'esc(x.node_id)', 'esc(c.id)', 'esc(c.event_id)', 'esc(r.rule_version)',
                  'esc(r.dest_port)', 'esc(r.node_id)', 'esc(r.user_id)', 'esc(r.sessions)',
                  'esc(r.established)', 'esc(r.dial_fail)', 'esc(r.omitted_count)'] as $needle) {
            $this->assertStringContainsString($needle, $f, $needle);
        }
        foreach (["value=\"'+m.id+'\"", "'+x.subject_user_id+'", "'+x.node_id+'",
                  "data-case-state=\"'+c.id+'\"", "'+c.event_id+'</td>", "' / '+r.dest_port+'",
                  "' / '+r.node_id+'", "' / '+r.user_id+'"] as $bare) {
            $this->assertStringNotContainsString($bare, $f, $bare);
        }
    }

    public function test_relay_flags_esc_null_guards_and_placeholder(): void
    {
        $f = $this->src('resources/views/admin/relay-management.blade.php');
        // F-V-01-24: roleUrl @json carries the HEX flags like base does.
        $this->assertStringContainsString('@json($roleUrl, JSON_HEX_TAG', $f);
        // F-V-01-25: the allowlist example must not示范 an all-open source.
        $this->assertStringNotContainsString('placeholder="0.0.0.0/0"', $f);
        // F-V-01-22: named sinks esc()-wrapped.
        foreach (['esc(m.id)', 'esc(limits.rules', 'esc(m.rule_count)', 'esc(m.config_version)',
                  'esc(m.applied_version)', 'esc(r.snapshot_port || r.target_port)', 'esc(r.target_port)',
                  'esc(r.listen_port)', 'esc(r.config_version)', 'esc(r.id)', 'esc(o.version)',
                  'esc(l.actor_id)', 'esc(n.id)', 'esc(n.server_port)'] as $needle) {
            $this->assertStringContainsString($needle, $f, $needle);
        }
        foreach (["data-id=\"' + m.id + '\"", "data-mid=\"' + m.id + '\"", "' + m.rule_count + '",
                  "' + r.listen_port + '", "data-id=\"' + r.id + '\"", "data-ver=\"' + o.version + '\"",
                  "' #' + l.actor_id", "value=\"' + n.id + '\"", "':' + n.server_port"] as $bare) {
            $this->assertStringNotContainsString($bare, $f, $bare);
        }
        // F-V-01-23: missing-object guards before dereferencing limits/traffic.
        $this->assertStringContainsString('m.limits || {}', $f);
        $this->assertStringContainsString('m.traffic_today || {}', $f);
        $this->assertStringContainsString('m.traffic_month || {}', $f);
        $this->assertStringContainsString('(r.traffic_today || {})', $f);
        $this->assertStringContainsString('(r.traffic_month || {})', $f);
        $this->assertStringNotContainsString('m.limits.rules', $f);
        $this->assertStringNotContainsString('r.traffic_today.u + r.traffic_today.d', $f);
    }

    public function test_shard_flags_and_dead_ternary(): void
    {
        $f = $this->src('resources/views/admin/shard-detail.blade.php');
        // F-V-01-27
        $this->assertStringContainsString('@json($shardId, JSON_HEX_TAG', $f);
        // F-V-01-28
        $this->assertStringNotContainsString("(inShard ? '' : '')", $f);
    }

    public function test_machine_fulfillment_id_sinks_escaped(): void
    {
        $f = $this->src('resources/views/admin/machine-fulfillment.blade.php');
        // F-V-01-17
        $this->assertStringContainsString("'<td>' + esc(f.id) + '</td>'", $f);
        $this->assertStringContainsString('data-open="\' + esc(f.id)', $f);
        $this->assertStringNotContainsString("'<td>' + f.id + '</td>'", $f);
        $this->assertStringNotContainsString('data-open="\' + f.id', $f);
    }

    public function test_api_token_suzu_fallthrough_behavior(): void
    {
        // F-V-01-20: behavioral probe — run the real readAdminToken() from
        // the partial in Node against stubbed localStorage scenarios.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            foreach (array_merge(['/usr/local/bin/node', '/opt/homebrew/bin/node'],
                glob(getenv('HOME') . '/.nvm/versions/node/*/bin/node') ?: []) as $cand) {
                if (is_executable($cand)) { $node = $cand; break; }
            }
        }
        if ($node === '') {
            $this->markTestSkipped('node not available');
        }
        $partial = $this->src('resources/views/admin/partials/api-token.blade.php');
        $probe = <<<'JS'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
function makeStorage(map) {
  return {
    _m: map,
    getItem(k) { return Object.prototype.hasOwnProperty.call(this._m, k) ? this._m[k] : null; },
    removeItem(k) { delete this._m[k]; },
    setItem(k, v) { this._m[k] = String(v); },
  };
}
function run(map) {
  global.localStorage = makeStorage(map);
  eval(src);
  return { token: readAdminToken(), keys: Object.keys(global.localStorage._m).sort() };
}
const past = Date.now() - 10000, future = Date.now() + 100000;
let out = {};
// expired SUZU entry + valid auth_data: must fall through, auth_data kept
out.expired = run({ SUZU_ACCESS_TOKEN: JSON.stringify({ value: 'suzu-old', expire: past }), auth_data: 'auth-good' });
// corrupt SUZU entry + valid auth_data: must fall through, auth_data kept
out.corrupt = run({ SUZU_ACCESS_TOKEN: '{not-json', auth_data: 'auth-good' });
// JSON null SUZU entry + valid auth_data
out.nullEntry = run({ SUZU_ACCESS_TOKEN: 'null', auth_data: 'auth-good' });
// valid SUZU entry wins
out.valid = run({ SUZU_ACCESS_TOKEN: JSON.stringify({ value: 'suzu-good', expire: future }), auth_data: 'auth-good' });
// missing SUZU entry returns auth_data
out.missing = run({ auth_data: 'auth-good' });
console.log(JSON.stringify(out));
JS;
        $probeFile = tempnam(sys_get_temp_dir(), 'tokprobe') . '.js';
        file_put_contents($probeFile, $probe);
        $partialFile = tempnam(sys_get_temp_dir(), 'apitok') . '.js';
        file_put_contents($partialFile, $partial);
        $json = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($probeFile) . ' ' . escapeshellarg($partialFile));
        unlink($probeFile);
        unlink($partialFile);
        $out = json_decode((string) $json, true);
        $this->assertIsArray($out, 'node probe output: ' . (string) $json);
        $this->assertSame('auth-good', $out['expired']['token']);
        $this->assertContains('auth_data', $out['expired']['keys']);
        $this->assertNotContains('SUZU_ACCESS_TOKEN', $out['expired']['keys']);
        $this->assertSame('auth-good', $out['corrupt']['token']);
        $this->assertContains('auth_data', $out['corrupt']['keys']);
        $this->assertSame('auth-good', $out['nullEntry']['token']);
        $this->assertContains('auth_data', $out['nullEntry']['keys']);
        $this->assertSame('suzu-good', $out['valid']['token']);
        $this->assertSame('auth-good', $out['missing']['token']);
    }
}
