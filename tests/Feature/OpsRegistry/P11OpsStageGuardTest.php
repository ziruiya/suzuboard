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
     * Self-contained example-domain fixture defaults (FIX2-P2).
     *
     * The repository config/ops-registry.php is a STRUCTURE-ONLY template
     * since FIX-F1: its empty app_url/hosts are invalid by construction and
     * publish() rejects them, so this test must not include it. The fixture
     * below mirrors the valid fixture shape used by
     * OpsRegistryServiceTest (legal app_url/brand/hosts/machine_channel,
     * example.com placeholders only; no real operational names).
     */
    private function fixture(): array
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
