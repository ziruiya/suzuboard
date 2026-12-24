<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * FIX-P11 (F-O-01-30/34/38/46): every shipped compose sample must pull
 * this repository's published image, not the upstream cedar2025 one.
 * FIX-P11 (F-O-01-43): the split sample must share the redis volume and
 * disable the per-role builtin redis so roles use the dedicated redis.
 */
class ComposeSamplesP11Test extends TestCase
{
    public function test_all_samples_reference_the_suzuboard_image(): void
    {
        // F-TP-25-22: no upstream/personal account literals in the test.
        // The invariant is structural: every sample pulls one and the same
        // product image (repository segment = the product name), so swapping
        // any sample to a different publisher breaks cross-sample equality.
        $images = [];
        foreach (['compose.sample.yaml', 'compose.host.sample.yaml', 'compose.1panel.sample.yaml', 'compose.split.sample.yaml'] as $file) {
            $content = file_get_contents(base_path($file));
            $this->assertStringNotContainsString('ghcr.io/cedar2025/xboard', $content, $file);
            // R2-P2-040 (F-O-01-29/32/34/35): samples now pin the immutable
            // digest instead of the floating :latest tag, per the release
            // workflow's own "deploy the digest" rule.
            $this->assertStringNotContainsString(':latest', $content, $file);
            $this->assertStringContainsString('ghcr.io/ziruiya/suzuboard@sha256:', $content, $file);
            preg_match_all('/^\s*image:\s*(\S+)/m', $content, $m);
            foreach ($m[1] as $image) {
                if (str_contains($image, 'suzuboard')) {
                    $images[$file] = $image;
                }
            }
            $this->assertArrayHasKey($file, $images, $file . ' must reference the product image');
        }
        $this->assertCount(1, array_unique(array_values($images)), 'all samples must share one identical product image reference');
    }

    public function test_split_sample_shares_redis_and_disables_builtin_redis_per_role(): void
    {
        $content = file_get_contents(base_path('compose.split.sample.yaml'));
        $this->assertStringContainsString('- redis-data:/data', $content);
        // F-TP-25-23: per-role attribution, not a bare count — parse the YAML
        // and require every application role to disable its builtin redis,
        // while the dedicated redis service itself must not carry the flag.
        $doc = \Symfony\Component\Yaml\Yaml::parse($content);
        $services = $doc['services'] ?? [];
        foreach (['web', 'horizon', 'ws-server'] as $role) {
            $this->assertSame('false', (string) ($services[$role]['environment']['ENABLE_REDIS'] ?? ''), $role . ' must disable builtin redis');
            $this->assertContains('redis-data:/data', $services[$role]['volumes'] ?? [], $role . ' must share the redis volume');
        }
        $this->assertArrayNotHasKey('ENABLE_REDIS', $services['redis']['environment'] ?? []);
    }
}
