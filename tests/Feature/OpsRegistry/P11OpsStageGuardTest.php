<?php

namespace Tests\Feature\OpsRegistry;

use App\Exceptions\OpsRegistryException;
use App\Services\OpsRegistryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-P11 (F-P-25-18): OpsRegistryService::setStage must move stages
 * forward only, and VERIFIED must be earned through consumer loads,
 * not asserted directly.
 */
class P11OpsStageGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $root;
    private string $localPath;
    private string $snapshotDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/ops-p11-test-' . uniqid('', true);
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

    /**
     * Example-domain fixture defaults (FIX2-P2).
     *
     * The repository config/ops-registry.php is a STRUCTURE-ONLY template
     * since FIX-F1: its empty app_url/hosts are invalid by construction and
     * publish() rejects them, so this test must not include it. The
     * fixture itself is shared with OpsRegistryServiceTest
     * (legal app_url/brand/hosts/machine_channel, example.com
     * placeholders only; no real operational names).
     */
    private function fixture(): array
    {
        // F-TP-11-12: single source - the roster lives in
        // OpsRegistryServiceTest::fixture() only; this class used to
        // carry a hand-copied duplicate that could drift silently.
        return OpsRegistryServiceTest::fixture();
    }

    private function service(): OpsRegistryService
    {
        return new OpsRegistryService($this->fixture(), null, $this->localPath, $this->snapshotDir);
    }

    private function publishedService(): OpsRegistryService
    {
        $service = $this->service();
        $candidate = $service->resolveEffectiveConfig();
        $candidate['version'] = 2;
        $result = $service->publish($candidate);
        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(OpsRegistryService::STAGE_GENERATED, $service->publishState()['stage']);
        return $service;
    }

    public function test_set_stage_verified_without_consumer_loads_is_rejected(): void
    {
        $service = $this->publishedService();
        $this->expectException(OpsRegistryException::class);
        $service->setStage(OpsRegistryService::STAGE_VERIFIED);
    }

    public function test_set_stage_cannot_move_backwards(): void
    {
        $service = $this->publishedService();
        $service->setStage(OpsRegistryService::STAGE_DISTRIBUTED);
        $this->assertSame(OpsRegistryService::STAGE_DISTRIBUTED, $service->publishState()['stage']);
        try {
            $service->setStage(OpsRegistryService::STAGE_GENERATED);
            $this->fail('expected OpsRegistryException for a backwards stage move');
        } catch (OpsRegistryException $e) {
            // F-TP-11-13: the rejection must also leave the persisted
            // stage untouched (expectException alone could not assert
            // anything after the throw).
            $this->assertSame(OpsRegistryService::STAGE_DISTRIBUTED, $service->publishState()['stage']);
        }
    }

    public function test_fixture_is_the_shared_service_test_fixture(): void
    {
        // F-TP-11-12: shape pinned against the single source, so editing
        // the shared roster is immediately visible in this suite too.
        $fixture = $this->fixture();
        $this->assertSame(OpsRegistryServiceTest::fixture(), $fixture);
        $this->assertCount(23, $fixture['hosts']);
        $this->assertSame('s1.example.com', $fixture['hosts'][0]['host']);
    }

    public function test_set_stage_forward_still_works(): void
    {
        $service = $this->publishedService();
        $service->setStage(OpsRegistryService::STAGE_DISTRIBUTED);
        $this->assertSame(OpsRegistryService::STAGE_DISTRIBUTED, $service->publishState()['stage']);
    }
}
