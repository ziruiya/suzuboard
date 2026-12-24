<?php

namespace Tests\Feature\OpsRegistry;

use App\Services\OpsRegistryService;
use Tests\TestCase;

/**
 * R2-P3-080 / F-T-01-08: the public runtime-config artifact must not
 * enumerate unfilled download slots. publicConfig() drops null / empty
 * download_urls entries; filled entries pass through untouched, and
 * the committed placeholder artifact carries no platform keys at all.
 */
class R2P3080RuntimeConfigTest extends TestCase
{
    private function service(): OpsRegistryService
    {
        $root = sys_get_temp_dir() . '/r2p3080-ops-' . uniqid('', true);
        mkdir($root . '/snapshots', 0700, true);

        return new OpsRegistryService(
            ['version' => 1],
            null,
            $root . '/ops-registry.local.json',
            $root . '/snapshots'
        );
    }

    private function config(array $downloadUrls): array
    {
        return [
            'version' => 7,
            'app_url' => 'https://www.example.com',
            'brand' => [
                'logo_url' => 'https://www.example.com/logo.png',
                'site_name' => 'Example',
                'subscribe_title' => 'Example',
            ],
            'download_urls' => $downloadUrls,
        ];
    }

    public function test_unfilled_download_slots_are_not_published(): void
    {
        $public = $this->service()->publicConfig($this->config([
            'android' => '/app/example.apk',
            'windows' => null,
            'macos' => '',
            'macos_intel' => '/app/example-intel.dmg',
            'ios' => null,
        ]));

        $this->assertSame(
            ['android' => '/app/example.apk', 'macos_intel' => '/app/example-intel.dmg'],
            $public['download_urls']
        );

        $js = $this->service()->renderRuntimeConfigJs($this->config([
            'android' => null, 'windows' => null, 'macos' => null,
            'macos_intel' => null, 'ios' => null,
        ]));
        $this->assertStringNotContainsString('android', $js);
        $this->assertStringNotContainsString('null', $js);
    }

    public function test_committed_placeholder_artifact_has_no_platform_keys(): void
    {
        $artifact = (string) file_get_contents(public_path('runtime-config.js'));
        foreach (['android', 'windows', 'macos', 'macos_intel', 'ios'] as $platform) {
            $this->assertStringNotContainsString('"' . $platform . '"', $artifact);
        }
        $this->assertStringNotContainsString('null', $artifact);
    }
}
