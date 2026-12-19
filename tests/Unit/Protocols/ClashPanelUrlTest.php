<?php

namespace Tests\Unit\Protocols;

use App\Protocols\Clash;
use App\Services\OpsRegistryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ClashPanelUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_url_follows_registry_defaults_and_local_override(): void
    {
        $root = storage_path('framework/testing/registry-' . bin2hex(random_bytes(8)));
        File::makeDirectory($root . '/snapshots', 0700, true);
        $path = $root . '/ops-registry.local.json';
        $defaults = include base_path('config/ops-registry.php');
        try {
            foreach ([$defaults['app_url'], 'https://web.suzu.party'] as $index => $expected) {
                if ($index) {
                    file_put_contents($path, json_encode(['app_url' => $expected]));
                }
                $registry = new OpsRegistryService($defaults, null, $path, $root . '/snapshots');
                $this->app->instance(OpsRegistryService::class, $registry);
                $this->assertSame($expected, $registry->get('app_url'));
                $response = (new Clash(['u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => 0], []))->handle();
                $this->assertSame($expected, $response->headers->get('profile-web-page-url'));
            }
        } finally {
            File::deleteDirectory($root);
        }
    }
}
