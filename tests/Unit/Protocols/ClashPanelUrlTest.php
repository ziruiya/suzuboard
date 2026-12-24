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
        // FIX-F1: the repository config is a structure-only template, so
        // the test injects a complete example-domain registry directly.
        $defaults = [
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
                'android' => null,
                'windows' => null,
                'macos' => null,
                'macos_intel' => null,
                'ios' => null,
            ],
            'hosts' => [
                ['host' => 'www.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 'web.example.com', 'status' => 'active', 'role' => 'portal', 'probe' => 'http200'],
                ['host' => 's1.example.com', 'status' => 'active', 'role' => 'issuance', 'probe' => 'subscribe_pull'],
                ['host' => 'cb.example.com', 'status' => 'active', 'role' => 'callback', 'probe' => 'callback_path'],
            ],
            'machine_channel' => [
                'panel_url' => 'https://www.example.com',
                'note' => 'test fixture',
            ],
            'secret_refs' => [
            ],
        ];
        try {
            // F-TP-25-41: the meaningful behaviour is the Clash response
            // header following the registry (defaults first, local override
            // second). The registry->get() self-comparison is dropped: its
            // expected value came from the very same fixture array.
            foreach ([$defaults['app_url'], 'https://web.example.com'] as $index => $expected) {
                if ($index) {
                    file_put_contents($path, json_encode(['app_url' => $expected]));
                }
                $registry = new OpsRegistryService($defaults, null, $path, $root . '/snapshots');
                $this->app->instance(OpsRegistryService::class, $registry);
                // DB-06: the old first-round get('app_url') assertion compared
                // the registry against the very $defaults array injected into
                // it (always true). The behaviour that matters is the response
                // header asserted below in both rounds (injected default, then
                // the local-file override).
                $response = (new Clash(['u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => 0], []))->handle();
                $this->assertSame($expected, $response->headers->get('profile-web-page-url'));
            }
        } finally {
            File::deleteDirectory($root);
        }
    }
}
