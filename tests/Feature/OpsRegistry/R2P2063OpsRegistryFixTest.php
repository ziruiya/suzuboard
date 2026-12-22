<?php

namespace Tests\Feature\OpsRegistry;

use App\Exceptions\OpsRegistryException;
use App\Services\OpsRegistryService;
use Tests\TestCase;

/**
 * R2-P2-063 (P-25 singles):
 *  F-P-25-23 — scalar brand/download_urls/machine_channel in the
 *              deployment JSON must be rejected with OpsRegistryException
 *              at load time (so resolveEffectiveConfig can fall back to
 *              the last VERIFIED snapshot), never escape as a TypeError
 *              from mergeLayers.
 *  F-P-25-24 — publish() must serialize its check-then-act sequence
 *              under an exclusive lock: while another holder owns the
 *              publish lock, a publish must wait, not race through.
 */
class R2P2063OpsRegistryFixTest extends TestCase
{
    private string $root;
    private string $localPath;
    private string $snapshotDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/ops-r2p2063-' . uniqid('', true);
        mkdir($this->root . '/snapshots', 0700, true);
        $this->localPath = $this->root . '/ops-registry.local.json';
        $this->snapshotDir = $this->root . '/snapshots';
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
        parent::tearDown();
    }

    private function fixture(int $version = 1): array
    {
        return [
            'version' => $version,
            'updated_at' => '2026-12-20',
            'updated_by' => 'r2p2063-test',
            'app_url' => 'https://www.example.com',
            'brand' => [
                'logo_url' => 'https://www.example.com/logo.png',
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
                ['host' => 'www.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'cb.example.com', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path'],
            ],
            'machine_channel' => [
                'panel_url' => 'https://www.example.net',
                'note' => 'test',
            ],
            'secret_refs' => [],
        ];
    }

    private function service(?array $defaults = null): OpsRegistryService
    {
        return new OpsRegistryService($defaults ?? $this->fixture(), null, $this->localPath, $this->snapshotDir);
    }

    public function test_scalar_brand_override_is_rejected_at_load(): void
    {
        file_put_contents($this->localPath, json_encode(['brand' => 'oops']));
        $this->expectException(OpsRegistryException::class);
        $this->service()->loadProductionOverrides();
    }

    public function test_scalar_download_urls_and_machine_channel_are_rejected_at_load(): void
    {
        foreach (['download_urls', 'machine_channel'] as $key) {
            file_put_contents($this->localPath, json_encode([$key => 'oops']));
            try {
                $this->service()->loadProductionOverrides();
                $this->fail("{$key} scalar override was not rejected");
            } catch (OpsRegistryException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_merge_layers_tolerates_scalar_brand_and_download_overrides(): void
    {
        [$effective] = $this->service()->mergeLayers($this->fixture(), [
            'brand' => 'oops',
            'download_urls' => 'oops',
        ]);
        // Scalar overrides are ignored, defaults keep serving.
        $this->assertSame('Example Site', $effective['brand']['site_name']);
        $this->assertSame('/app/example.apk', $effective['download_urls']['android']);
    }

    public function test_resolve_with_scalar_override_throws_registry_exception_not_type_error(): void
    {
        file_put_contents($this->localPath, json_encode(['brand' => 'oops']));
        try {
            $this->service()->resolveEffectiveConfig();
            $this->fail('resolve should have thrown');
        } catch (OpsRegistryException $e) {
            $this->addToAssertionCount(1);
        } catch (\TypeError $e) {
            $this->fail('resolve leaked a TypeError instead of OpsRegistryException: ' . $e->getMessage());
        }
    }

    public function test_publish_waits_for_publish_lock(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl unavailable');
        }
        // Hold the publish lock the same way a concurrent publisher would.
        $lockPath = dirname($this->snapshotDir) . '/registry-publish.lock';
        $handle = fopen($lockPath, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX));

        $resultFile = $this->root . '/child-result.json';
        $candidate = $this->fixture(2);
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: attempt a publish while the parent holds the lock.
            try {
                $result = $this->service()->publish($candidate);
                file_put_contents($resultFile, json_encode($result));
            } catch (\Throwable $e) {
                file_put_contents($resultFile, json_encode(['ok' => false, 'errors' => [$e->getMessage()]]));
            }
            exit(0);
        }
        $this->assertGreaterThan(0, $pid);
        // While we hold the lock, the child publish must NOT have finished.
        sleep(3);
        $finishedWhileLocked = is_file($resultFile);
        flock($handle, LOCK_UN);
        fclose($handle);
        pcntl_waitpid($pid, $status);

        $this->assertFalse($finishedWhileLocked, 'publish completed while another publisher held the lock (no serialization)');
        $this->assertFileExists($resultFile);
        $result = json_decode((string) file_get_contents($resultFile), true);
        $this->assertTrue($result['ok'] ?? false, 'publish after lock release should succeed: ' . json_encode($result));
        $this->assertSame(2, $result['version'] ?? null);
    }

    public function test_publish_same_version_different_content_is_rejected(): void
    {
        $first = $this->service()->publish($this->fixture(3));
        $this->assertTrue($first['ok'], json_encode($first));
        $changed = $this->fixture(3);
        $changed['brand']['site_name'] = 'Changed Site';
        $second = $this->service()->publish($changed);
        $this->assertFalse($second['ok']);
        $this->assertNotEmpty($second['errors']);
    }
}
