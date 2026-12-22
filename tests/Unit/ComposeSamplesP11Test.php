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
        foreach (['compose.sample.yaml', 'compose.host.sample.yaml', 'compose.1panel.sample.yaml', 'compose.split.sample.yaml'] as $file) {
            $content = file_get_contents(base_path($file));
            $this->assertStringNotContainsString('ghcr.io/cedar2025/xboard', $content, $file);
            // R2-P2-040 (F-O-01-29/32/34/35): samples now pin the immutable
            // digest instead of the floating :latest tag, per the release
            // workflow's own "deploy the digest" rule.
            $this->assertStringNotContainsString(':latest', $content, $file);
            $this->assertStringContainsString('ghcr.io/ziruiya/suzuboard@sha256:', $content, $file);
        }
    }

    public function test_split_sample_shares_redis_and_disables_builtin_redis_per_role(): void
    {
        $content = file_get_contents(base_path('compose.split.sample.yaml'));
        $this->assertStringContainsString('- redis-data:/data', $content);
        $this->assertSame(3, substr_count($content, 'ENABLE_REDIS: "false"'));
    }
}
