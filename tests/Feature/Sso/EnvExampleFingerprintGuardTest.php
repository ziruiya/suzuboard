<?php

namespace Tests\Feature\Sso;

use Tests\TestCase;

/**
 * Wave7 T2B (R2-P3-C-DA-04 filing F-1): .env.example must not record the
 * production global-site origin. On merge with R2-P3-C-DA-04 this folds
 * into SsoFingerprintGuardTest as an additional assertion.
 */
class EnvExampleFingerprintGuardTest extends TestCase
{
    public function test_env_example_uses_the_reserved_example_origin(): void
    {
        $contents = file_get_contents(base_path('.env.example'));

        $this->assertStringNotContainsString('global.suzu.party', $contents);
        $this->assertStringContainsString('SSO_GLOBAL_ORIGIN=https://global.example.com', $contents);
    }
}
