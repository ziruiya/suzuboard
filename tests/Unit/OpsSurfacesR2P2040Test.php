<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * R2-P2-040 (O-01 ops surfaces, 33 findings): entrypoint / Dockerfile /
 * release workflow / jump-layer scripts / compose samples / composer
 * manifest / install-update scripts / ops-grep-gate / python tools.
 */
class OpsSurfacesR2P2040Test extends TestCase
{
    private function runShell(string $script): array
    {
        $out = [];
        $code = 0;
        exec($script . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    private function python3(): string
    {
        [$code, $out] = $this->runShell('command -v python3');
        if ($code !== 0 || trim($out) === '') {
            $this->markTestSkipped('python3 not available');
        }
        return trim($out);
    }

    // ---------- F-O-01-01 ----------

    public function test_entrypoint_caddy_flag_fails_closed(): void
    {
        $header = [];
        foreach (file(base_path('.docker/entrypoint.sh')) as $line) {
            $header[] = $line;
            if (str_starts_with($line, 'export OCTANE_HOST')) {
                break;
            }
        }
        $snippet = implode('', $header) . 'echo "$ENABLE_CADDY $OCTANE_HOST $WS_HOST $OCTANE_PORT";' . "\n";
        $tmp = tempnam(sys_get_temp_dir(), 'entry') . '.sh';
        file_put_contents($tmp, $snippet);
        try {
            foreach (['True' => '127.0.0.1', '1' => '127.0.0.1', 'tru' => '127.0.0.1', '' => '127.0.0.1'] as $value => $host) {
                [$code, $out] = $this->runShell('ENABLE_CADDY=' . escapeshellarg($value) . ' sh ' . escapeshellarg($tmp));
                $this->assertSame(0, $code, $out);
                $this->assertStringContainsString('true ' . $host . ' 127.0.0.1 7002', $out, "ENABLE_CADDY=$value must fail closed");
            }
            [$code, $out] = $this->runShell('ENABLE_CADDY=false sh ' . escapeshellarg($tmp));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('false 0.0.0.0 0.0.0.0 7001', $out);
            [$code, $out] = $this->runShell('ENABLE_CADDY=FALSE sh ' . escapeshellarg($tmp));
            $this->assertStringContainsString('false 0.0.0.0 0.0.0.0 7001', $out);
        } finally {
            @unlink($tmp);
        }
    }

    // ---------- F-O-01-02 ----------

    public function test_entrypoint_validates_extracted_redis_command(): void
    {
        $contents = file_get_contents(base_path('.docker/entrypoint.sh'));
        $this->assertStringContainsString('"redis-server "*', $contents);
        $this->assertStringContainsString('shell metacharacters; aborting', $contents);
        // validation must sit before the pcntl_exec hand-off
        $this->assertLessThan(
            strpos($contents, 'pcntl_exec'),
            strpos($contents, 'shell metacharacters; aborting')
        );
    }

    // ---------- F-O-01-10 / 11 / 13 ----------

    public function test_dockerfile_pins_digests_and_drops_app_key_arg(): void
    {
        $contents = file_get_contents(base_path('Dockerfile'));
        foreach (['phpswoole/swoole:php8.2-alpine@sha256:', 'mlocati/php-extension-installer:2.12.3@sha256:',
                  'composer:2.10.3@sha256:', 'redis:8-alpine@sha256:', 'alpine:3.20@sha256:'] as $ref) {
            $this->assertStringContainsString($ref, $contents);
        }
        $this->assertDoesNotMatchRegularExpression('/^ARG APP_KEY/m', $contents);
        $this->assertStringContainsString('supervisor program without non-root user', $contents);
    }

    // ---------- F-O-01-13 (rework): assertion must actually run ----------

    public function test_supervisor_assertion_runs_on_real_conf_and_rejects_root_program(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $this->assertMatchesRegularExpression(
            "/awk '([^']+)' \\.docker\\/supervisor\\/supervisord\\.conf/",
            $dockerfile
        );
        preg_match("/awk '([^']+)' \\.docker\\/supervisor\\/supervisord\\.conf/", $dockerfile, $m);
        $awk = $m[1];

        // Positive: the assertion extracted from the Dockerfile, run for
        // real against the repo's actual supervisord.conf (whose
        // [supervisord] section itself declares user=root on line 3, and
        // whose [program:caddy] is exempt), must pass.
        [$code, $out] = $this->runShell(
            'awk ' . escapeshellarg($awk) . ' ' . escapeshellarg(base_path('.docker/supervisor/supervisord.conf'))
        );
        $this->assertSame(0, $code, 'assertion must pass on the real supervisord.conf: ' . $out);

        $tmp = tempnam(sys_get_temp_dir(), 'supconf') . '.conf';
        try {
            // Negative: a [program:x] (non-caddy) section with user=root
            // must fail, even when preceded by [supervisord] user=root.
            file_put_contents($tmp, "[supervisord]\nuser=root\n\n[program:x]\nuser=root\n");
            [$code, $out] = $this->runShell('awk ' . escapeshellarg($awk) . ' ' . escapeshellarg($tmp));
            $this->assertNotSame(0, $code, 'root program must be rejected');
            $this->assertStringContainsString('supervisor program without non-root user: [program:x]', $out);

            // Scope: a user=root line in a non-program section appearing
            // after a program section must not be attributed to that
            // program, and the caddy exemption must still hold.
            file_put_contents($tmp, "[program:octane]\nuser=www\n\n[program:caddy]\nuser=root\n\n[unix_http_server]\nuser=root\n");
            [$code, $out] = $this->runShell('awk ' . escapeshellarg($awk) . ' ' . escapeshellarg($tmp));
            $this->assertSame(0, $code, 'non-program sections and caddy must be exempt: ' . $out);
        } finally {
            @unlink($tmp);
        }
    }

    // ---------- F-O-01-05 / 07 ----------

    public function test_workflow_uses_production_php_and_hardens_release_gate(): void
    {
        $contents = file_get_contents(base_path('.github/workflows/docker-publish.yml'));
        // F-O-01-05 contract: the release-gating `test` job must prove the
        // version that ships (8.2). The merged workflow also carries the
        // DB-09 dedicated-concurrency job on 8.4; publish does not need
        // that job, so it sits outside this finding's scope -- scope the
        // version assertions to the test job's own segment.
        $testJob = substr($contents, strpos($contents, "\n  test:"));
        $testJob = substr($testJob, 0, strpos($testJob, "\n  concurrency:"));
        $this->assertStringContainsString("php-version: '8.2'", $testJob);
        $this->assertStringNotContainsString("php-version: '8.4'", $testJob);
        $this->assertStringContainsString('environment: release', $contents);
        $this->assertStringContainsString('Release receipt was edited after posting', $contents);
    }

    // ---------- F-O-01-15 / 16 ----------

    public function test_jump_layer_build_validates_and_keeps_secrets_out_of_repo(): void
    {
        $build = file_get_contents(base_path('bf-integration/jump-layer/build.sh'));
        $this->assertStringContainsString('JUMP_LAYER_STATE_DIR', $build);
        $this->assertStringContainsString("^[A-Fa-f0-9]{32}$", $build);
        $this->assertStringNotContainsString('> panel-key.txt', $build);
        $this->assertStringNotContainsString('> nginx.conf', $build);
        $compose = file_get_contents(base_path('bf-integration/jump-layer/docker-compose.yml'));
        $this->assertStringContainsString('${JUMP_LAYER_STATE_DIR:-/root/jump-layer-staging}/nginx.conf', $compose);
    }

    public function test_jump_layer_build_rejects_poisoned_key_file(): void
    {
        $dir = sys_get_temp_dir() . '/jumpbuild-' . bin2hex(random_bytes(4));
        mkdir($dir . '/state', 0700, true);
        mkdir($dir . '/bin', 0700, true);
        copy(base_path('bf-integration/jump-layer/build.sh'), $dir . '/build.sh');
        copy(base_path('bf-integration/jump-layer/nginx.conf.template'), $dir . '/nginx.conf.template');
        file_put_contents($dir . '/bin/docker', "#!/bin/sh\nexit 0\n");
        chmod($dir . '/bin/docker', 0755);
        $env = 'PATH=' . escapeshellarg($dir . '/bin:/usr/bin:/bin') . ' JUMP_LAYER_STATE_DIR=' . escapeshellarg($dir . '/state');
        try {
            // poisoned key: contains a sed/nginx-breaking payload
            file_put_contents($dir . '/state/panel-key.txt', "abc/def&ghi\nroot /etc;");
            file_put_contents($dir . '/state/panel-host.txt', 'panel-x.staging.test');
            [$code, $out] = $this->runShell($env . ' bash ' . escapeshellarg($dir . '/build.sh'));
            $this->assertNotSame(0, $code, 'poisoned key must be rejected: ' . $out);
            $this->assertFileDoesNotExist($dir . '/state/nginx.conf');
            // clean generated-format values pass and render outside the repo dir
            file_put_contents($dir . '/state/panel-key.txt', bin2hex(random_bytes(16)));
            [$code, $out] = $this->runShell($env . ' bash ' . escapeshellarg($dir . '/build.sh'));
            $this->assertSame(0, $code, $out);
            $this->assertFileExists($dir . '/state/nginx.conf');
            $this->assertFileDoesNotExist($dir . '/panel-key.txt');
            $this->assertSame(0600, fileperms($dir . '/state/nginx.conf') & 0777);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    // ---------- F-O-01-18 / 20 / 27 ----------

    public function test_jump_layer_test_scripts_guards_and_tmp_hygiene(): void
    {
        $run = file_get_contents(base_path('bf-integration/jump-layer/run-tests.sh'));
        // The shipped staging guard is R2-P1-08's STAGING_OK (both
        // jump-layer scripts refuse without it; documented in-script).
        $this->assertStringContainsString('STAGING_OK', $run);
        $this->assertStringContainsString('FLEET_IPS_FILE', $run);
        $this->assertStringContainsString('did NOT run', $run);
        // the self-referential scan is gone
        $this->assertStringNotContainsString('IPS=$(grep -oE', $run);

        $run2 = file_get_contents(base_path('bf-integration/jump-layer/run-tests2.sh'));
        $this->assertStringContainsString('mktemp -d', $run2);
        // Shipped variant (R2-P1-08): the trap runs a cleanup function
        // over $TMPD instead of an inline rm over $WORK; the fixed /tmp
        // body paths appear only as a stale-file sweep inside that
        // cleanup, never as write targets.
        $this->assertStringContainsString('trap cleanup EXIT', $run2);
        $this->assertStringContainsString('rm -rf "$TMPD"', $run2);
        $this->assertStringContainsString('rm -f /tmp/j.yaml /tmp/d.yaml', $run2);
        $this->assertStringNotContainsString('> /tmp/j.yaml', $run2);
        $this->assertStringNotContainsString('> /tmp/d.yaml', $run2);
        $this->assertStringNotContainsString('-o /tmp/', $run2);
    }

    public function test_run_tests_refuses_without_staging_opt_in(): void
    {
        [$code, $out] = $this->runShell('env -u STAGING_OK bash ' . escapeshellarg(base_path('bf-integration/jump-layer/run-tests.sh')));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('STAGING_OK=1', $out);
    }

    // ---------- F-O-01-29 / 32 / 33 / 34 / 35 ----------

    public function test_compose_samples_pin_digests_not_latest(): void
    {
        foreach (['compose.sample.yaml', 'compose.host.sample.yaml', 'compose.1panel.sample.yaml', 'compose.split.sample.yaml'] as $file) {
            $content = file_get_contents(base_path($file));
            $this->assertStringNotContainsString(':latest', $content, $file);
            $this->assertStringContainsString('ghcr.io/ziruiya/suzuboard@sha256:', $content, $file);
        }
        $split = file_get_contents(base_path('compose.split.sample.yaml'));
        $this->assertStringContainsString('caddy:2-alpine@sha256:', $split);
        $this->assertStringContainsString('redis:7-alpine@sha256:', $split);
        $host = file_get_contents(base_path('compose.host.sample.yaml'));
        $this->assertStringContainsString('network_mode: host removes ALL port isolation', $host);
    }

    // ---------- F-O-01-37 / 38 ----------

    public function test_composer_manifest_bounds_and_dev_only_tinker(): void
    {
        $json = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertSame('^7.3', $json['require']['symfony/yaml']);
        $this->assertSame('^2.1', $json['require']['webmozart/assert']);
        $this->assertArrayNotHasKey('laravel/tinker', $json['require']);
        $this->assertArrayHasKey('laravel/tinker', $json['require-dev']);
    }

    // ---------- F-O-01-40 / 41 / 42 / 56 / 57 / 58 ----------

    public function test_install_update_scripts_hardened(): void
    {
        $init = file_get_contents(base_path('init.sh'));
        $this->assertStringContainsString('composer.phar install --no-interaction --no-dev', $init);
        $this->assertStringContainsString('must run from the root of the ziruiya/suzuboard checkout', $init);
        $this->assertStringContainsString('git submodule foreach', $init);
        // repo guard must run before composer.phar is downloaded/executed
        $this->assertLessThan(strpos($init, 'fetch_composer' . "\n" . 'php'), strpos($init, 'must run from the root'));

        $update = file_get_contents(base_path('update.sh'));
        $this->assertStringContainsString('composer.phar install --no-interaction --no-dev', $update);
        $this->assertStringContainsString('git pull --ff-only origin main', $update);
        $this->assertStringNotContainsString('origin master', $update);
        $this->assertStringContainsString('git status --porcelain', $update);
        $this->assertStringContainsString('git submodule foreach', $update);
    }

    // ---------- F-O-01-44 / 45 ----------

    public function test_ops_grep_gate_blocks_by_default_and_fails_on_scan_error(): void
    {
        $root = sys_get_temp_dir() . '/opsgate-' . bin2hex(random_bytes(4));
        foreach (['scripts', 'app', 'config', 'theme/suzu', 'resources', 'public'] as $d) {
            mkdir($root . '/' . $d, 0777, true);
        }
        copy(base_path('scripts/ops-grep-gate.sh'), $root . '/scripts/ops-grep-gate.sh');
        file_put_contents($root . '/scripts/ops-grep-gate.whitelist', '');
        file_put_contents($root . '/app/clean.php', "<?php // nothing here\n");
        try {
            [$code, $out] = $this->runShell('bash ' . escapeshellarg($root . '/scripts/ops-grep-gate.sh'));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('mode=block', $out);
            // an unlisted hit must block by default now
            file_put_contents($root . '/app/bad.php', '<?php $x = ' . "'" . 'https://evil.suzu.life/' . "'" . ';' . "\n");
            [$code, $out] = $this->runShell('bash ' . escapeshellarg($root . '/scripts/ops-grep-gate.sh'));
            $this->assertSame(1, $code, $out);
            // explicit warn mode still only warns
            [$code, $out] = $this->runShell('bash ' . escapeshellarg($root . '/scripts/ops-grep-gate.sh') . ' --mode=warn');
            $this->assertSame(0, $code, $out);
            // a missing scan directory is a scan failure (exit 2), never a pass
            exec('rm -rf ' . escapeshellarg($root . '/resources'));
            [$code, $out] = $this->runShell('bash ' . escapeshellarg($root . '/scripts/ops-grep-gate.sh'));
            $this->assertSame(2, $code, $out);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    // ---------- F-O-01-47 / 49 ----------

    public function test_probe_config_validation_rejects_arbitrary_binaries_and_plugin_keys(): void
    {
        $py = $this->python3();
        $harness = <<<'PY'
import importlib.util, json, sys
spec = importlib.util.spec_from_file_location("probe", sys.argv[1])
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
base = {
  "point": "overseas-jp", "key": "x" * 32,
  "ingest_url": "https://example.com/ingest", "canary_url": "https://example.com/canary",
  "entries": [{"entry_id": 1, "port": 443, "hostname": "node.example.com",
               "outbound": {"type": "vless", "uuid": "u"}}],
}
def check(cfg, want_ok, label):
    try:
        m.validate_config(cfg); ok = True
    except Exception:
        ok = False
    print(("PASS " if ok == want_ok else "FAIL ") + label)
    return ok == want_ok
import copy
results = []
results.append(check(copy.deepcopy(base), True, "base config accepted"))
c = copy.deepcopy(base); c["entries"][0]["sing_box"] = "/bin/evil"
results.append(check(c, False, "arbitrary binary rejected"))
c = copy.deepcopy(base); c["entries"][0]["sing_box"] = "relative/sing-box"
results.append(check(c, False, "relative sing-box path rejected"))
c = copy.deepcopy(base); c["entries"][0]["outbound"]["plugin"] = "evil-plugin"
results.append(check(c, False, "plugin key rejected"))
c = copy.deepcopy(base); c["entries"][0]["outbound"]["tls"] = {"enabled": True, "certificate_path": "/etc/passwd"}
results.append(check(c, False, "tls certificate_path rejected"))
c = copy.deepcopy(base); c["entries"][0]["outbound"]["unexpected_key"] = 1
results.append(check(c, False, "unknown outbound key rejected"))
sys.exit(0 if all(results) else 1)
PY;
        $tmp = tempnam(sys_get_temp_dir(), 'probe') . '.py';
        file_put_contents($tmp, $harness);
        try {
            [$code, $out] = $this->runShell(escapeshellarg($py) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg(base_path('tools/log0-probe/probe.py')));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('PASS base config accepted', $out);
        } finally {
            @unlink($tmp);
        }
    }

    public function test_probe_refuses_world_readable_config(): void
    {
        $py = $this->python3();
        $dir = sys_get_temp_dir() . '/probe-' . bin2hex(random_bytes(4));
        mkdir($dir . '/state', 0700, true);
        $cfg = $dir . '/config.json';
        file_put_contents($cfg, json_encode(['point' => 'nowhere']));
        chmod($cfg, 0644);
        try {
            [$code, $out] = $this->runShell(escapeshellarg($py) . ' ' . escapeshellarg(base_path('tools/log0-probe/probe.py')) . ' ' . escapeshellarg($cfg) . ' ' . escapeshellarg($dir . '/state') . ' --once');
            $this->assertSame(1, $code);
            $this->assertStringContainsString('must not be group/other accessible', $out);
            chmod($cfg, 0600);
            [$code, $out] = $this->runShell(escapeshellarg($py) . ' ' . escapeshellarg(base_path('tools/log0-probe/probe.py')) . ' ' . escapeshellarg($cfg) . ' ' . escapeshellarg($dir . '/state') . ' --once');
            $this->assertSame(1, $code); // invalid point still rejected, but not for permissions
            $this->assertStringNotContainsString('must not be group/other accessible', $out);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    // ---------- F-O-01-51 / 52 / 53 / 54 ----------

    public function test_pool_dns_guards_verify_exit_codes_and_conflicts(): void
    {
        $py = $this->python3();
        $harness = <<<'PY'
import importlib.util, io, json, sys, urllib.request
spec = importlib.util.spec_from_file_location("pool", sys.argv[1])
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
labels = [{"fqdn": "a.example.com"}, {"fqdn": "b.example.com"}]
tmp = sys.argv[2]
json.dump(labels, open(tmp + "/labels.json", "w"))
posts = []
m.call = lambda method, path, body=None, token=None: (posts.append(body), {"success": True, "result": {"id": "new1"}})[1]
class Resp:
    def __enter__(self): return self
    def __exit__(self, *a): return False
    def read(self): return json.dumps({"Status": 3, "Answer": []}).encode()
urllib.request.urlopen = lambda req, timeout=0: Resp()
def run(argv, existing):
    m.list_records = lambda zone, token: existing
    sys.argv = ["pool"] + argv
    try:
        m.main(); return 0
    except SystemExit as e:
        return e.code if isinstance(e.code, int) else 99
results = []
def expect(cond, label):
    print(("PASS " if cond else "FAIL ") + label); results.append(cond)
base = ["--labels", tmp + "/labels.json", "--zone-id", "z1"]
# 51: presence-only verify (no --target) must not die in argparse
expect(run(["verify"] + base, {"a.example.com": {"id": "1", "type": "CNAME", "content": "edge", "proxied": False},
                               "b.example.com": {"id": "2", "type": "CNAME", "content": "edge", "proxied": False}}) == 0,
       "verify without --target runs")
# 52: missing record -> exit 1
expect(run(["verify"] + base + ["--target", "edge"], {"a.example.com": {"id": "1", "type": "CNAME", "content": "edge", "proxied": False}}) == 1,
       "verify missing exits 1")
# 52: expect-absent present -> exit 1
expect(run(["verify"] + base + ["--target", "edge", "--expect-absent", "a.example.com"],
           {"a.example.com": {"id": "1", "type": "CNAME", "content": "edge", "proxied": False},
            "b.example.com": {"id": "2", "type": "CNAME", "content": "edge", "proxied": False}}) == 1,
       "verify expect-absent violation exits 1")
# 53: conflicting existing record (A record, wrong content) -> write refuses
code = run(["write"] + base + ["--target", "edge", "--yes", "--out", tmp + "/refs.json"],
           {"a.example.com": {"id": "9", "type": "A", "content": "1.2.3.4", "proxied": False}})
expect(code == 99, "write conflict aborts")
expect(not posts, "write conflict made no API writes")
# 54: write without --yes -> argparse error (exit 2)
expect(run(["write"] + base + ["--target", "edge"], {}) == 2, "write without --yes refused")
# 54: dry-run creates nothing and writes no refs
posts.clear()
expect(run(["write"] + base + ["--target", "edge", "--dry-run", "--out", tmp + "/refs2.json"], {}) == 0, "dry-run ok")
expect(not posts, "dry-run made no API writes")
import os
expect(not os.path.exists(tmp + "/refs2.json"), "dry-run wrote no refs file")
# happy path: exact-match existing skipped, missing created
posts.clear()
expect(run(["write"] + base + ["--target", "edge", "--yes", "--out", tmp + "/refs3.json"],
           {"a.example.com": {"id": "1", "type": "CNAME", "content": "edge", "proxied": False}}) == 0, "write happy path")
expect(len(posts) == 1, "write created exactly the missing record")
sys.exit(0 if all(results) else 1)
PY;
        $tmp = tempnam(sys_get_temp_dir(), 'pool') . '.py';
        file_put_contents($tmp, $harness);
        $work = sys_get_temp_dir() . '/poolwork-' . bin2hex(random_bytes(4));
        mkdir($work, 0700, true);
        try {
            [$code, $out] = $this->runShell(escapeshellarg($py) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg(base_path('tools/pool_dns_provision.py')) . ' ' . escapeshellarg($work));
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('PASS write happy path', $out);
        } finally {
            @unlink($tmp);
            exec('rm -rf ' . escapeshellarg($work));
        }
    }
}
