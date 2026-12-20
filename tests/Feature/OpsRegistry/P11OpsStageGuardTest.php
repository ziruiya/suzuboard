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

    private function service(): OpsRegistryService
    {
        $defaults = include base_path('config/ops-registry.php');
        return new OpsRegistryService($defaults, null, $this->localPath, $this->snapshotDir);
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
        $this->expectException(OpsRegistryException::class);
        $service->setStage(OpsRegistryService::STAGE_GENERATED);
    }

    public function test_set_stage_forward_still_works(): void
    {
        $service = $this->publishedService();
        $service->setStage(OpsRegistryService::STAGE_DISTRIBUTED);
        $this->assertSame(OpsRegistryService::STAGE_DISTRIBUTED, $service->publishState()['stage']);
    }
}
