<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * R2-P3-042 (O-01 singles): entrypoint profile fail-fast, CI syntax scope and
 * redis digest pin, Dockerfile fingerprint labels, staging battery fail-fast
 * and permission handling, scaffold/composer/package fingerprint cleanup,
 * ops-grep-gate exclusion scope, probe key floor, pool_dns credential source.
 */
class OpsSurfacesR2P3042Test extends TestCase
{
    private function sh(string $cmd, array $env = []): array
    {
        $prefix = '';
        foreach ($env as $k => $v) {
            $prefix .= $k . '=' . escapeshellarg($v) . ' ';
        }
        $out = [];
        $code = 0;
        exec($prefix . $cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function test_entrypoint_rejects_unknown_resource_profile(): void
    {
        $script = file_get_contents(base_path('.docker/entrypoint.sh'));
        $this->assertSame(1, preg_match('/case "\$RESOURCE_PROFILE" in(.*?)esac/s', $script, $m));
        $snippet = "case \"\$RESOURCE_PROFILE\" in" . $m[1] . "esac\n";
        $tmp = tempnam(sys_get_temp_dir(), 'prof') . '.sh';
        file_put_contents($tmp, $snippet);
        try {
            [$code, $out] = $this->sh('RESOURCE_PROFILE=balnced sh ' . escapeshellarg($tmp));
            $this->assertNotSame(0, $code, 'typo profile must fail');
            $this->assertStringContainsString('Unknown RESOURCE_PROFILE', $out);
            foreach (['minimal', 'balanced', 'performance', 'auto'] as $ok) {
                [$c] = $this->sh('RESOURCE_PROFILE=' . $ok . ' sh ' . escapeshellarg($tmp));
                $this->assertSame(0, $c, "profile $ok must be accepted");
            }
        } finally {
            @unlink($tmp);
        }
        // F-O-01-04: log text carries no upstream command names.
        $this->assertStringNotContainsString('Running xboard:update', $script);
        $this->assertStringNotContainsString('Skipping xboard:update', $script);
    }

    public function test_workflow_syntax_scope_and_redis_digest(): void
    {
        $wf = file_get_contents(base_path('.github/workflows/docker-publish.yml'));
        $this->assertStringContainsString('find app bootstrap config routes database', $wf);
        $this->assertStringContainsString(
            'redis:7-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe',
            $wf
        );
        $this->assertStringStartsWith('name: Container image', $wf);
    }

    public function test_dockerfile_fingerprint_labels_and_ini_name(): void
    {
        $df = file_get_contents(base_path('Dockerfile'));
        $this->assertStringNotContainsString('org.opencontainers.image.source', $df);
        $this->assertStringNotContainsString('zz-xboard.ini', $df);
        $this->assertStringContainsString('.docker/php/zz-suzuboard.ini /usr/local/etc/php/conf.d/zz-suzuboard.ini', $df);
        $this->assertFileExists(base_path('.docker/php/zz-suzuboard.ini'));
        $this->assertFileDoesNotExist(base_path('.docker/php/zz-xboard.ini'));
    }

    public function test_run_tests_battery_fails_fast(): void
    {
        $script = base_path('bf-integration/jump-layer/run-tests.sh');
        $content = file_get_contents($script);
        $this->assertStringContainsString('set -eu', $content);
        $this->assertStringContainsString('set -o pipefail', $content);
        [$code, $out] = $this->sh('bash -n ' . escapeshellarg($script));
        $this->assertSame(0, $code);
        // On this machine the staging env file does not exist: the battery
        // must abort immediately instead of running through to DONE.
        [$code, $out] = $this->sh('bash ' . escapeshellarg($script));
        $this->assertNotSame(0, $code);
        $this->assertStringNotContainsString('DONE', $out);
    }

    public function test_run_tests2_has_no_blanket_chmod_and_preflight_fails(): void
    {
        $script = base_path('bf-integration/jump-layer/run-tests2.sh');
        $content = file_get_contents($script);
        $this->assertStringNotContainsString('chmod 755 /root/jump-layer-staging', $content);
        $this->assertStringNotContainsString('chmod 644 /root/jump-layer-staging', $content);
        [$code] = $this->sh('bash -n ' . escapeshellarg($script));
        $this->assertSame(0, $code);

        $dir = sys_get_temp_dir() . '/rt2-' . uniqid();
        mkdir($dir . '/neutral', 0777, true);
        mkdir($dir . '/app-static', 0777, true);
        file_put_contents($dir . '/neutral/secret.txt', 'x');
        chmod($dir . '/neutral/secret.txt', 0600);
        $copy = $dir . '/run-tests2.sh';
        file_put_contents($copy, str_replace('/root/jump-layer-staging', $dir, $content));
        try {
            // Pass the shipped R2-P1-08 staging guard (STAGING_OK) so the
            // run reaches the preflight this test actually exercises.
            [$code, $out] = $this->sh('STAGING_OK=1 bash ' . escapeshellarg($copy));
            $this->assertSame(1, $code);
            $this->assertStringContainsString('secret.txt', $out);
            $this->assertSame(0600, fileperms($dir . '/neutral/secret.txt') & 0777, 'preflight must not widen perms');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_bootstrap_has_no_scaffold_banners(): void
    {
        $app = file_get_contents(base_path('bootstrap/app.php'));
        $this->assertStringNotContainsString('Create The Application', $app);
        $this->assertStringNotContainsString('Bind Important Interfaces', $app);
        $this->assertStringNotContainsString('Return The Application', $app);
        $this->assertStringContainsString('return $app;', $app);
    }

    public function test_1panel_sample_warns_and_drops_upstream_name(): void
    {
        $c = file_get_contents(base_path('compose.1panel.sample.yaml'));
        $this->assertStringContainsString('WARNING (F-O-01-30)', $c);
        $this->assertStringNotContainsString('To let Xboard reach', $c);
    }

    public function test_composer_and_package_metadata_are_neutral_and_pinned(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertSame('SuzuBoard panel application.', $composer['description']);
        foreach (['v2ray', 'shadowsocks', 'trojan'] as $kw) {
            $this->assertNotContains($kw, $composer['keywords']);
        }
        $pkg = json_decode(file_get_contents(base_path('package.json')), true);
        $this->assertSame('storefront-work', $pkg['name']);
        $this->assertArrayHasKey('version', $pkg);
        $this->assertArrayHasKey('scripts', $pkg);
        $this->assertSame('4.0.3', $pkg['dependencies']['chokidar']);
        $this->assertSame('26.1.0', $pkg['devDependencies']['jsdom']);
        $lock = json_decode(file_get_contents(base_path('package-lock.json')), true);
        $this->assertSame('4.0.3', $lock['packages']['']['dependencies']['chokidar']);
    }

    public function test_ops_grep_gate_scans_noncanonical_umi_js(): void
    {
        $gate = base_path('scripts/ops-grep-gate.sh');
        $content = file_get_contents($gate);
        $this->assertStringNotContainsString('*/umi.js', $content);
        $probe = base_path('theme/suzu/umi.js');
        $this->assertFileDoesNotExist($probe);
        file_put_contents($probe, "var x = '203.0.113.7';\n");
        try {
            [$code, $out] = $this->sh('bash ' . escapeshellarg($gate) . ' --mode=block');
            $this->assertSame(1, $code, 'gate must block on a same-named file outside public/');
            $this->assertStringContainsString('theme/suzu/umi.js', $out);
        } finally {
            @unlink($probe);
        }
    }

    public function test_probe_rejects_short_reporting_key(): void
    {
        $py = <<<'PY'
import importlib.util, sys
spec = importlib.util.spec_from_file_location("probe", sys.argv[1])
mod = importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
cfg = {
  "point": "overseas-hk", "key": "short",
  "ingest_url": "https://ingest.example.com/x", "canary_url": "https://canary.example.com/y",
  "resolvers": [
    {"id": "a", "address": "223.5.5.5", "mainland": True},
    {"id": "b", "address": "1.1.1.1"},
    {"id": "c", "address": "8.8.8.8"}],
  "entries": []}
try:
    mod.validate_config(cfg); print("SHORT-ACCEPTED")
except ValueError:
    print("SHORT-REJECTED")
cfg["key"] = "0123456789abcdef"
try:
    mod.validate_config(cfg); print("LONG-ACCEPTED")
except ValueError:
    print("LONG-REJECTED")
PY;
        $tmp = tempnam(sys_get_temp_dir(), 'probe') . '.py';
        file_put_contents($tmp, $py);
        try {
            [$code, $out] = $this->sh('python3 ' . escapeshellarg($tmp) . ' ' . escapeshellarg(base_path('tools/log0-probe/probe.py')));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('SHORT-REJECTED', $out);
            $this->assertStringContainsString('LONG-ACCEPTED', $out);
        } finally {
            @unlink($tmp);
        }
    }

    public function test_pool_dns_requires_env_token_and_has_no_vm_fallback(): void
    {
        $src = file_get_contents(base_path('tools/pool_dns_provision.py'));
        $this->assertStringNotContainsString('/opt/muse', $src);
        $this->assertStringNotContainsString('dynamic_credentials', $src);
        $this->assertStringNotContainsString('custom.cloudflare', $src);
        $py = <<<'PY'
import importlib.util, sys
spec = importlib.util.spec_from_file_location("pd", sys.argv[1])
mod = importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
try:
    mod.call("GET", "/zones", token=None); print("NO-GUARD")
except SystemExit as e:
    print("GUARDED:" + str(e))
PY;
        $tmp = tempnam(sys_get_temp_dir(), 'pd') . '.py';
        file_put_contents($tmp, $py);
        try {
            [$code, $out] = $this->sh('python3 ' . escapeshellarg($tmp) . ' ' . escapeshellarg(base_path('tools/pool_dns_provision.py')));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('GUARDED:POOL_CF_API_TOKEN is not set', $out);
        } finally {
            @unlink($tmp);
        }
    }
}
