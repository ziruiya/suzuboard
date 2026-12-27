<?php

namespace Tests\Feature\Sso;

use Tests\TestCase;

/**
 * R2-P3-C-DA-04 (F-C-02-14 / F-TJ-01-13 / F-TP-21-02): the production
 * global-site origin must not be recorded in the repository - not as
 * the config default, and not in the SSO test fixtures. Fixtures use
 * the reserved example origin and a non-production loopback port.
 */
class SsoFingerprintGuardTest extends TestCase
{
    public function test_config_default_origin_is_the_example_placeholder(): void
    {
        // phpunit.xml sets no SSO_GLOBAL_ORIGIN, so this reads the
        // shipped default from config/sso.php itself.
        $this->assertSame('https://global.example.com', config('sso.global_origin'));
    }

    public function test_env_example_uses_the_reserved_example_origin(): void
    {
        // Folded in from EnvExampleFingerprintGuardTest (wave7-t2b
        // filing F-4): .env.example must not record the production
        // global-site origin either.
        $contents = file_get_contents(base_path('.env.example'));

        $this->assertStringNotContainsString('global.suzu.party', $contents);
        $this->assertStringContainsString('SSO_GLOBAL_ORIGIN=https://global.example.com', $contents);
    }

    public function test_fixtures_do_not_record_the_production_origin_or_port(): void
    {
        $php = file_get_contents(base_path('tests/Feature/Sso/GlobalTicketTest.php'));
        $js = file_get_contents(base_path('tests/js/suzu-global.dom.test.js'));

        $this->assertStringNotContainsString('global.suzu.party', $php);
        $this->assertStringNotContainsString('127.0.0.1:7099', $php);
        $this->assertStringNotContainsString('global.suzu.party', $js);
    }
}
