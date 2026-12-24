<?php

namespace Tests\Feature\OpsRegistry;

use App\Exceptions\OpsRegistryException;
use App\Services\OpsRegistryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * BRC Phase 1 spec A6 injection + consistency tests for the ops registry,
 * updated for FIX-F1 (FA-01): the repository no longer carries the real
 * registry. Service-level tests inject an example-domain fixture registry
 * whose roster mirrors the pre-FIX-F1 baseline shape record for record
 * (23 hosts, same status/role/probe sequence, same derived views), and
 * command/guest tests install the same fixture as the deployment-time
 * source at storage/ops-registry.local.json. Real operational names must
 * never appear in this file.
 *
 * Every test runs against an isolated temp registry root; the deployment
 * source file, the publish state directory and the two generated
 * artifacts are backed up in setUp and restored in tearDown so no test
 * can touch the real storage/ops-registry state or dirty the worktree.
 */
class OpsRegistryServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $root;
    private string $localPath;
    private string $snapshotDir;
    private string $deploymentLocalPath;
    /** @var array<string, ?string> path => original content (null = absent) */
    private array $fileBackups = [];
    private ?string $registryDirBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/ops-registry-test-' . uniqid('', true);
        mkdir($this->root . '/snapshots', 0700, true);
        $this->localPath = $this->root . '/ops-registry.local.json';
        $this->snapshotDir = $this->root . '/snapshots';

        // F-TP-11-09: if a previous run died between setUp and tearDown
        // (fatal error / kill), its renamed-away registry directory is
        // still sitting next to the real one: restore it BEFORE taking
        // this run's backup, so a crashed run self-heals instead of
        // leaving the fixture behind as the deployment source.
        self::recoverStaleRegistryDir(storage_path('ops-registry'));
        // A fatal error skips tearDown; a shutdown function does not.
        register_shutdown_function(function (): void {
            $this->restoreDeploymentState();
        });

        // Command/guest tests resolve the container-bound service, which
        // reads the real deployment path: install the fixture registry
        // there (the pre-FIX-F1 production values are deployment data and
        // are never part of the repo or of this test).
        $this->deploymentLocalPath = storage_path('ops-registry.local.json');
        $this->backupFile($this->deploymentLocalPath);
        $this->backupFile(public_path('runtime-config.js'));
        $this->backupFile(config_path('autoheal_subscription_domains.generated.php'));
        $registryDir = storage_path('ops-registry');
        if (is_dir($registryDir)) {
            $this->registryDirBackup = $registryDir . '.bak-' . uniqid('', true);
            rename($registryDir, $this->registryDirBackup);
        }
        file_put_contents($this->deploymentLocalPath, json_encode($this->deploymentOverrides(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    protected function tearDown(): void
    {
        $this->restoreDeploymentState();
        parent::tearDown();
    }

    /**
     * Idempotent restore of everything setUp replaced (F-TP-11-09).
     * Called from tearDown and from a shutdown function, so a fatal
     * error mid-test still restores the deployment surface; safe to
     * call any number of times.
     */
    private function restoreDeploymentState(): void
    {
        $registryDir = storage_path('ops-registry');
        if ($this->registryDirBackup !== null) {
            if (is_dir($registryDir)) {
                $this->removeDir($registryDir);
            }
            if (is_dir($this->registryDirBackup)) {
                rename($this->registryDirBackup, $registryDir);
            }
            $this->registryDirBackup = null;
        }
        foreach ($this->fileBackups as $path => $content) {
            if ($content === null) {
                @unlink($path);
            } else {
                file_put_contents($path, $content);
            }
        }
        $this->fileBackups = [];
        if (isset($this->root) && is_dir($this->root)) {
            $this->removeDir($this->root);
        }
    }

    /**
     * Restore a registry directory left renamed by a crashed run
     * (F-TP-11-09). The .bak-* sibling holds the pre-test original;
     * whatever currently sits at the real path is leftover test state.
     */
    public static function recoverStaleRegistryDir(string $registryDir): void
    {
        $backups = glob($registryDir . '.bak-*') ?: [];
        $backups = array_values(array_filter($backups, 'is_dir'));
        if ($backups === []) {
            return;
        }
        sort($backups);
        $original = $backups[0];
        if (is_dir($registryDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($registryDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($registryDir);
        }
        rename($original, $registryDir);
    }

    public function test_stale_registry_dir_from_crashed_run_is_recovered(): void
    {
        $base = sys_get_temp_dir() . '/ops-stale-' . uniqid('', true);
        $dir = $base . '/ops-registry';
        $bak = $dir . '.bak-deadbeef';
        mkdir($bak, 0700, true);
        file_put_contents($bak . '/registry-state.json', 'original');
        // Case A: real dir missing entirely (crash before any publish).
        self::recoverStaleRegistryDir($dir);
        $this->assertFileExists($dir . '/registry-state.json');
        $this->assertSame('original', (string) file_get_contents($dir . '/registry-state.json'));
        $this->assertDirectoryDoesNotExist($bak);

        // Case B: real dir exists but holds leftover test state.
        mkdir($bak, 0700, true);
        file_put_contents($bak . '/registry-state.json', 'original2');
        file_put_contents($dir . '/registry-state.json', 'fixture-leftover');
        self::recoverStaleRegistryDir($dir);
        $this->assertFileExists($dir . '/registry-state.json');
        $this->assertSame('original2', (string) file_get_contents($dir . '/registry-state.json'));
        $this->removeDir($base);
    }

    private function backupFile(string $path): void
    {
        $this->fileBackups[$path] = is_file($path) ? (string) file_get_contents($path) : null;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Example-domain test registry. The roster mirrors the pre-FIX-F1
     * repo-defaults baseline record for record (count, order, and the
     * status/role/probe of every entry), with every operational name
     * replaced by an example-domain counterpart, so consumer outputs can
     * be asserted equivalent to the baseline shape.
     */
    /**
     * Single source of the example-domain fixture (F-TP-11-12):
     * P11OpsStageGuardTest consumes this same method instead of
     * keeping a second hand-copied roster that can drift silently.
     */
    public static function fixture(): array
    {
        return [
            'version' => 1,
            'updated_at' => '2026-12-20',
            'updated_by' => 'ops-registry-template',
            'app_url' => 'https://www.example.com',
            'brand' => [
                'logo_url' => 'https://www.example.com/download/logo.png',
                'site_name' => 'Example Site',
                'subscribe_title' => 'Example Site',
            ],
            'download_urls' => [
                'android' => '/app/example.apk',
                'windows' => '/app/example-setup.exe',
                'macos' => '/app/example.dmg',
                'macos_intel' => '/app/example-intel.dmg',
                'ios' => null,
            ],
            'hosts' => [
                ['host' => 's1.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
                ['host' => 's2.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
                ['host' => 's3.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
                ['host' => 's4.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
                ['host' => 'web.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'proxy.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'www.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'www.example.net', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200', 'note' => 'machine channel landing, registered only'],
                ['host' => 'cb.example.com', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path', 'note' => 'payment callback, owned by payment change flow'],
                ['host' => 'sub.example.org', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only', 'note' => 'independent system, registered only'],
                ['host' => 'pay.example.org', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only', 'note' => 'independent system, registered only'],
                ['host' => 'example.com', 'status' => 'observing', 'role' => 'portal', 'probe' => 'observe_only', 'note' => 'apex, observation only'],
                ['host' => 'old1.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old2.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old3.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old4.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old5.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old6.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old7.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old8.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'old9.example.org', 'status' => 'retired', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'mail.example.org', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only'],
                ['host' => 'login.example.org', 'status' => 'observing', 'role' => 'observing', 'probe' => 'observe_only'],
            ],
            'machine_channel' => [
                'panel_url' => 'https://www.example.net',
                'note' => 'Read-only observation only in BRC phase 1; evaluated in phase 4.',
            ],
            'secret_refs' => [
            ],
        ];
    }

    /** The fixture as a deployment-source payload (whitelisted keys only). */
    private function deploymentOverrides(): array
    {
        $fixture = $this->fixture();
        return [
            'app_url' => $fixture['app_url'],
            'brand' => $fixture['brand'],
            'download_urls' => $fixture['download_urls'],
            'hosts' => $fixture['hosts'],
            'machine_channel' => $fixture['machine_channel'],
        ];
    }

    /** Repository template exactly as shipped in config/ops-registry.php. */
    private function template(): array
    {
        return include base_path('config/ops-registry.php');
    }

    private function service(?array $defaults = null): OpsRegistryService
    {
        return new OpsRegistryService($defaults ?? $this->fixture(), null, $this->localPath, $this->snapshotDir);
    }

    // ------------------------------------------------------------------
    // A6-7: equal-value baseline, now against the injected test registry
    // (FIX-F1: real values are deployment data, never repo content)
    // ------------------------------------------------------------------

    public function test_injected_registry_matches_baseline_shape(): void
    {
        $service = $this->service();
        $effective = $service->resolveEffectiveConfig();

        $this->assertSame('https://www.example.com', $effective['app_url']);
        $this->assertSame('https://www.example.com/download/logo.png', $effective['brand']['logo_url']);
        // DB-06 golden: the roster is pinned by name and order (the
        // pre-FIX-F1 baseline shape), not by a bare count copied from the
        // fixture definition.
        $this->assertSame(['s1.example.com', 's2.example.com', 's3.example.com', 's4.example.com', 'web.example.com', 'proxy.example.com', 'www.example.com', 'www.example.net', 'cb.example.com', 'sub.example.org', 'pay.example.org', 'example.com', 'old1.example.org', 'old2.example.org', 'old3.example.org', 'old4.example.org', 'old5.example.org', 'old6.example.org', 'old7.example.org', 'old8.example.org', 'old9.example.org', 'mail.example.org', 'login.example.org'], array_column($effective['hosts'], 'host'));
        $this->assertSame(
            ['s1.example.com', 's2.example.com', 's3.example.com', 's4.example.com'],
            $service->issuanceHosts()
        );
        $this->assertSame(
            ['web.example.com', 'proxy.example.com', 'www.example.com', 'www.example.net'],
            $service->portalHosts()
        );
        $this->assertSame(['cb.example.com'], $service->callbackHosts());
        $this->assertSame('/app/example.apk', $effective['download_urls']['android']);
        $this->assertSame('/app/example-setup.exe', $effective['download_urls']['windows']);
        $this->assertSame('/app/example.dmg', $effective['download_urls']['macos']);
        $this->assertSame('/app/example-intel.dmg', $effective['download_urls']['macos_intel']);
        $this->assertNull($effective['download_urls']['ios']);
        $this->assertSame(1, $service->getVersion());
        // Derived active issuance+portal view, in registry order: the 4
        // issuance names followed by the 4 active portal names.
        $this->assertSame(
            ['s1.example.com', 's2.example.com', 's3.example.com', 's4.example.com', 'web.example.com', 'proxy.example.com', 'www.example.com', 'www.example.net'],
            $service->activeSubscriptionDomains()
        );
    }

    // ------------------------------------------------------------------
    // FIX-F1: deployment-source loading + fail-safe
    // ------------------------------------------------------------------

    public function test_deployment_source_loads_registry_equivalent_to_injected_fixture(): void
    {
        file_put_contents($this->localPath, json_encode($this->deploymentOverrides()));
        $viaFile = new OpsRegistryService(null, base_path('config/ops-registry.php'), $this->localPath, $this->snapshotDir);
        $viaInjection = $this->service();

        // The registry loaded from the deployment source is identical to
        // the same registry injected directly: every consumer view agrees.
        $this->assertSame($viaInjection->resolveEffectiveConfig(), $viaFile->resolveEffectiveConfig());
        $this->assertSame($viaInjection->issuanceHosts(), $viaFile->issuanceHosts());
        $this->assertSame($viaInjection->portalHosts(), $viaFile->portalHosts());
        $this->assertSame($viaInjection->callbackHosts(), $viaFile->callbackHosts());
        $this->assertSame($viaInjection->activeSubscriptionDomains(), $viaFile->activeSubscriptionDomains());
        $this->assertSame($viaInjection->publicConfig(), $viaFile->publicConfig());
        $this->assertSame($viaInjection->renderRuntimeConfigJs(), $viaFile->renderRuntimeConfigJs());
        $this->assertSame($viaInjection->renderAutohealDomainsPhp(), $viaFile->renderAutohealDomainsPhp());
        $this->assertSame($viaInjection->sentinelExport()['hosts'], $viaFile->sentinelExport()['hosts']);
        $sources = $viaFile->sources();
        $this->assertSame('local', $sources['app_url']);
        $this->assertSame('local', $sources['hosts']);
        $this->assertSame('local', $sources['machine_channel']);
        $this->assertSame('local', $sources['brand.logo_url']);
    }

    public function test_repo_template_without_deployment_source_never_resolves(): void
    {
        // Defaults come from the repository file and the deployment source
        // is absent: resolution must fail loud, never serve the template.
        $service = new OpsRegistryService(null, base_path('config/ops-registry.php'), $this->localPath, $this->snapshotDir);
        try {
            $service->resolveEffectiveConfig();
            $this->fail('expected OpsRegistryException for a missing deployment source');
        } catch (OpsRegistryException $e) {
            $this->assertStringContainsString('deployment source not loaded', $e->getMessage());
        }
    }

    public function test_injected_template_fails_validation_on_resolve(): void
    {
        // Even with the template injected programmatically, its empty
        // defaults are invalid by construction and cannot be served.
        $service = $this->service($this->template());
        $this->expectException(OpsRegistryException::class);
        $service->resolveEffectiveConfig();
    }

    public function test_template_candidate_publish_is_rejected_and_writes_nothing(): void
    {
        $service = $this->service($this->template());
        [$candidate] = $service->mergeLayers($this->template(), []);
        $result = $service->publish($candidate);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['errors']);
        // Fail-safe: no snapshot, no publish state was written.
        $this->assertSame([], glob($this->snapshotDir . '/v*.json') ?: []);
        $this->assertSame([], $service->publishState());
    }

    public function test_ops_publish_without_deployment_source_fails_and_changes_nothing(): void
    {
        @unlink($this->deploymentLocalPath);
        admin_setting(['app_url' => 'https://sentinel.example.com']);
        $runtimeBefore = (string) file_get_contents(public_path('runtime-config.js'));

        $exit = Artisan::call('ops:publish');

        $this->assertSame(1, $exit, Artisan::output());
        // Nothing was published or synced: settings and artifacts are
        // exactly as before, and no publish state exists.
        $this->assertSame('https://sentinel.example.com', admin_setting('app_url'));
        $this->assertSame($runtimeBefore, (string) file_get_contents(public_path('runtime-config.js')));
        $this->assertFileDoesNotExist(storage_path('ops-registry/registry-state.json'));
    }

    // ------------------------------------------------------------------
    // A6-1: five injection classes land in the right three-state branch
    // ------------------------------------------------------------------

    public function test_injection_corrupt_candidate_is_rejected_and_old_value_keeps_serving(): void
    {
        $service = $this->service();
        $before = $service->resolveEffectiveConfig();

        $candidate = $before;
        $candidate['version'] = 2;
        $candidate['app_url'] = 'not-a-url';
        $result = $service->publish($candidate);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['errors']);
        // Old value keeps serving business (A6-3).
        $this->assertSame($before['app_url'], $service->refresh()['app_url'] ?? $service->appUrl());
        $this->assertSame('https://www.example.com', $service->appUrl());
    }

    public function test_injection_missing_required_field_is_rejected(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 2;
        unset($candidate['brand']);
        $result = $service->publish($candidate);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('brand', implode(';', $result['errors']));
    }

    public function test_injection_illegal_url_is_rejected(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 2;
        $candidate['brand']['logo_url'] = 'javascript:alert(1)';
        $result = $service->publish($candidate);
        $this->assertFalse($result['ok']);
    }

    public function test_injection_concurrent_modification_is_rejected(): void
    {
        file_put_contents($this->localPath, json_encode(['app_url' => 'https://www.example.net']));
        $service = $this->service();
        $fingerprint = $service->sourceFingerprint();
        // Source file is swapped mid-publish.
        file_put_contents($this->localPath, json_encode(['app_url' => 'https://web.example.com']));
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 2;
        $result = $service->publish($candidate, false, $fingerprint);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('concurrent', implode(';', $result['errors']));
    }

    public function test_injection_artifact_generation_failure_keeps_old_value(): void
    {
        $service = $this->service();
        $service->resolveEffectiveConfig();
        // A regular file where the artifact directory should be: unwritable
        // for any user (including root, unlike chmod-based simulations).
        $blocked = $this->root . '/blocked';
        file_put_contents($blocked, 'not a directory');
        try {
            $service->generateArtifacts(['runtime' => $blocked . '/runtime-config.js']);
            $this->fail('generateArtifacts should have thrown OpsRegistryException');
        } catch (OpsRegistryException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        // The assertion this test is named for (previously dead code after
        // expectException): the failed artifact generation must not have
        // disturbed the in-memory effective config.
        $this->assertSame('https://www.example.com', $service->appUrl());
    }

    public function test_state1_no_valid_config_anywhere_throws(): void
    {
        $broken = $this->fixture();
        $broken['app_url'] = 'not-a-url';
        $service = $this->service($broken);
        $this->expectException(OpsRegistryException::class);
        $service->resolveEffectiveConfig();
    }

    public function test_state3_runtime_corruption_recovers_from_verified_snapshot_not_git_defaults(): void
    {
        // Publish v2 (site_name changed) and drive it to VERIFIED.
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 2;
        $candidate['brand']['site_name'] = '快照站名';
        $result = $service->publish($candidate);
        $this->assertTrue($result['ok'], json_encode($result));
        foreach (OpsRegistryService::KEY_CONSUMERS as $consumer) {
            $service->registerConsumerLoad($consumer, 2);
        }
        $this->assertSame(OpsRegistryService::STAGE_VERIFIED, $service->publishState()['stage']);

        // Now the source defaults are corrupted; a fresh process (new
        // service instance, empty memory) must recover the VERIFIED
        // snapshot, never the Git defaults.
        $corrupt = $this->fixture();
        $corrupt['app_url'] = '::::broken';
        $fresh = $this->service($corrupt);
        $recovered = $fresh->resolveEffectiveConfig();
        $this->assertSame(2, $recovered['version']);
        $this->assertSame('快照站名', $recovered['brand']['site_name']);
    }

    // ------------------------------------------------------------------
    // A6-2: three-way version consistency + publish happy path
    // ------------------------------------------------------------------

    public function test_publish_happy_path_versions_agree_everywhere(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 3;
        $result = $service->publish($candidate);
        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(OpsRegistryService::STAGE_GENERATED, $service->publishState()['stage']);
        $this->assertFileExists($service->snapshotPath(3));

        $js = $service->renderRuntimeConfigJs($candidate);
        $this->assertStringContainsString('"version":3', $js);
        foreach (OpsRegistryService::KEY_CONSUMERS as $consumer) {
            $service->registerConsumerLoad($consumer, 3);
        }
        $state = $service->publishState();
        $this->assertSame(OpsRegistryService::STAGE_VERIFIED, $state['stage']);
        $this->assertSame(3, $service->getVersion());
        foreach (OpsRegistryService::KEY_CONSUMERS as $consumer) {
            $this->assertSame(3, $state['consumers'][$consumer]);
        }
    }

    public function test_snapshot_is_immutable_for_same_version(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 4;
        $this->assertTrue($service->publish($candidate)['ok']);
        $changed = $candidate;
        $changed['brand']['site_name'] = '另一个名字';
        $result = $service->publish($changed);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('immutable', implode(';', $result['errors']));
    }

    // ------------------------------------------------------------------
    // F-1 (review): version monotonicity guard -- a lower-version
    // candidate is rejected even when its content is otherwise valid,
    // leaves neither a snapshot nor a state change behind, and cannot
    // be forced through. A same-version identical re-publish stays
    // idempotent.
    // ------------------------------------------------------------------

    public function test_publish_rejects_candidate_with_lower_version(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 6;
        $this->assertTrue($service->publish($candidate)['ok']);

        $older = $candidate;
        $older['version'] = 5;
        $older['brand']['site_name'] = 'stale version name';
        $result = $service->publish($older);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('monotonically increasing', implode(';', $result['errors']));
        // The rejected publish left no trace: no snapshot, state untouched.
        $this->assertFileDoesNotExist($service->snapshotPath(5));
        $this->assertSame(6, $service->publishState()['version']);
        $this->assertSame(OpsRegistryService::STAGE_GENERATED, $service->publishState()['stage']);

        // Force does not bypass the monotonicity guard.
        $forcedOlder = $service->publish($older, true);
        $this->assertFalse($forcedOlder['ok']);
        $this->assertFileDoesNotExist($service->snapshotPath(5));

        // Same version + identical content remains an idempotent re-publish.
        $again = $service->publish($candidate);
        $this->assertTrue($again['ok'], json_encode($again));
        $this->assertSame(6, $service->publishState()['version']);
    }

    // ------------------------------------------------------------------
    // A6-4: callback host immutable on the normal path, audited with force
    // ------------------------------------------------------------------

    public function test_callback_host_cannot_change_on_normal_publish_path(): void
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 5;
        foreach ($candidate['hosts'] as &$entry) {
            if ($entry['role'] === 'callback') {
                $entry['host'] = 'cb2.example.com';
            }
        }
        unset($entry);
        $result = $service->publish($candidate);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('callback', implode(';', $result['errors']));

        $forced = $service->publish($candidate, true);
        $this->assertTrue($forced['ok'], json_encode($forced));
    }

    // ------------------------------------------------------------------
    // A6-5: local override whitelist fail-loud
    // ------------------------------------------------------------------

    public function test_local_override_with_non_whitelist_key_fails_loud(): void
    {
        file_put_contents($this->localPath, json_encode(['version' => 99]));
        $service = $this->service();
        $this->expectException(OpsRegistryException::class);
        $service->loadProductionOverrides();
    }

    public function test_local_override_whitelisted_keys_apply_and_report_sources(): void
    {
        file_put_contents($this->localPath, json_encode(['brand' => ['site_name' => '本地站名']]));
        $service = $this->service();
        $effective = $service->resolveEffectiveConfig();
        $this->assertSame('本地站名', $effective['brand']['site_name']);
        $this->assertSame('local', $service->sources()['brand.site_name']);
        $this->assertSame('repo', $service->sources()['app_url']);
    }

    public function test_local_override_corrupt_json_fails_loud(): void
    {
        file_put_contents($this->localPath, '{broken json');
        $service = $this->service();
        $this->expectException(OpsRegistryException::class);
        $service->loadProductionOverrides();
    }

    // ------------------------------------------------------------------
    // A6-6: runtime-config.js contains only the public whitelist
    // ------------------------------------------------------------------

    public function test_runtime_config_js_contains_only_public_fields(): void
    {
        $service = $this->service();
        $js = $service->renderRuntimeConfigJs();
        $this->assertStringContainsString('window.__SUZU_OPS__', $js);
        // FP-27: generated public artifact must not carry internal tool names.
        $this->assertStringStartsWith('window.__SUZU_OPS__', $js);
        $this->assertStringNotContainsString('ops:publish', $js);
        $this->assertStringNotContainsString('ops-registry', $js);
        $this->assertStringNotContainsString('GENERATED', $js);
        $this->assertStringNotContainsString('secret_refs', $js);
        $this->assertStringNotContainsString('machine_channel', $js);
        $this->assertStringNotContainsString('panel_url', $js);
        $this->assertStringNotContainsString('hosts', $js);
        $public = $service->publicConfig();
        $this->assertSame(
            ['version', 'app_url', 'logo_url', 'site_name', 'subscribe_title', 'download_urls'],
            array_keys($public)
        );
    }

    public function test_unknown_secret_ref_fails_loud(): void
    {
        $service = $this->service();
        $this->expectException(OpsRegistryException::class);
        $service->resolveSecretRef('does-not-exist');
    }

    // ------------------------------------------------------------------
    // Commands + guest consumer
    // ------------------------------------------------------------------

    public function test_ops_show_and_export_sentinel_commands(): void
    {
        $this->assertSame(0, Artisan::call('ops:show'));
        $out = $this->root . '/sentinel.json';
        $this->assertSame(0, Artisan::call('ops:export-sentinel', ['path' => $out]));
        $export = json_decode((string) file_get_contents($out), true);
        $this->assertSame(1, $export['version']);
        $this->assertArrayHasKey('exported_at', $export);
        $this->assertNotEmpty($export['hosts']);
        $this->assertSame(['s1.example.com', 's2.example.com', 's3.example.com', 's4.example.com', 'web.example.com', 'proxy.example.com', 'www.example.com', 'www.example.net', 'cb.example.com', 'sub.example.org', 'pay.example.org', 'example.com', 'old1.example.org', 'old2.example.org', 'old3.example.org', 'old4.example.org', 'old5.example.org', 'old6.example.org', 'old7.example.org', 'old8.example.org', 'old9.example.org', 'mail.example.org', 'login.example.org'], array_column($export['hosts'], 'host')); // DB-06 golden roster
    }

    public function test_ops_publish_command_reaches_verified_and_syncs_settings(): void
    {
        $exit = Artisan::call('ops:publish');
        $this->assertSame(0, $exit, Artisan::output());
        // Single-writer settings sync read back.
        $this->assertSame('https://www.example.com', admin_setting('app_url'));
        $this->assertSame('https://www.example.com/download/logo.png', admin_setting('logo'));
        // Artifacts carry the same version.
        $runtime = (string) file_get_contents(public_path('runtime-config.js'));
        $this->assertStringContainsString('"version":1', $runtime);
        $service = app(OpsRegistryService::class);
        $this->assertSame(OpsRegistryService::STAGE_VERIFIED, $service->publishState()['stage']);
    }

    public function test_guest_comm_config_reads_ops_registry_values(): void
    {
        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $response->assertJsonPath('data.app_url', 'https://www.example.com');
        $response->assertJsonPath('data.logo', 'https://www.example.com/download/logo.png');
        // FP-09 batch D: with no tos_url configured the key stays in the
        // payload but must be null, never the empty-string dead link.
        $data = $response->json('data');
        $this->assertArrayHasKey('tos_url', $data);
        $this->assertNull($data['tos_url']);
        $this->assertGuestConfigKeySet($data);
    }

    // ------------------------------------------------------------------
    // FP-09 batch D: proven-defect fixes (tos_url dead link, app_url
    // retired domain). Key set and envelope are unchanged.
    // ------------------------------------------------------------------

    public function test_guest_comm_config_tos_url_empty_string_is_normalized_to_null(): void
    {
        admin_setting(['tos_url' => '']);

        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $data = $response->json('data');
        $this->assertArrayHasKey('tos_url', $data);
        $this->assertNull($data['tos_url']);
        $this->assertGuestConfigKeySet($data);
    }

    public function test_guest_comm_config_tos_url_passes_through_when_configured(): void
    {
        admin_setting(['tos_url' => 'https://example.test/terms']);

        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $response->assertJsonPath('data.tos_url', 'https://example.test/terms');
        $this->assertGuestConfigKeySet($response->json('data'));
    }

    /**
     * F-TP-11-10: the guest config endpoint is reachable without login,
     * so its payload key set is a closed contract - any extra key
     * (hosts, machine_channel, secret_refs, ...) is a public-surface
     * information leak and must turn this suite red.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertGuestConfigKeySet(array $data): void
    {
        $keys = array_keys($data);
        sort($keys);
        $this->assertSame([
            'app_captcha_exempt',
            'app_captcha_mode',
            'app_description',
            'app_url',
            'captcha_type',
            'email_whitelist_suffix',
            'is_captcha',
            'is_email_verify',
            'is_invite_force',
            'is_recaptcha',
            'logo',
            'recaptcha_site_key',
            'recaptcha_v3_score_threshold',
            'recaptcha_v3_site_key',
            'tos_url',
            'turnstile_site_key',
        ], $keys, 'guest comm/config payload key set drifted - new keys on a public endpoint need explicit review');
    }

    public function test_ops_publish_overwrites_stale_settings_app_url_and_does_not_revert(): void
    {
        // Simulate a stale settings value: v2_settings still holds an old
        // app_url. ops:publish is the single writer that syncs settings
        // from the registry, so after a publish the settings fallback
        // (used when the registry reader fails) must carry the registry
        // value too — the stale value must not come back.
        admin_setting(['app_url' => 'https://stale.example.com']);

        $exit = Artisan::call('ops:publish');
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame('https://www.example.com', admin_setting('app_url'));

        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $response->assertJsonPath('data.app_url', 'https://www.example.com');
    }
}
