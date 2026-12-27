<?php

namespace Tests\Feature\Security;

use App\Support\AdminSecurePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R2-P2-001 (C-02 second tier): config/route hardening assertions.
 * F-C-02-01, F-C-02-03, F-C-02-04, F-C-02-11, F-C-02-20,
 * F-C-02-25, F-C-02-30, F-C-02-33, F-C-02-34.
 */
class R2P2001ConfigHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanctum_tokens_have_a_finite_expiration(): void
    {
        $expiration = config('sanctum.expiration');
        $this->assertNotNull($expiration, 'F-C-02-01: sanctum expiration must not be null (tokens would never expire)');
        $this->assertGreaterThan(0, (int) $expiration);
    }

    public function test_session_cookie_is_secure_by_default(): void
    {
        $this->assertTrue(config('session.secure'), 'F-C-02-11: session cookie must default to Secure when SESSION_SECURE_COOKIE is unset');
    }

    public function test_scribe_docs_are_not_generated_into_public_directory(): void
    {
        $outputPath = (string) config('scribe.static.output_path');
        $this->assertStringStartsNotWith('public', $outputPath, 'F-C-02-03: scribe static output must not land in a web-accessible directory');
    }

    public function test_scribe_laravel_routes_disabled_and_admin_gated(): void
    {
        // F-C-02-07 adjudication (wave7-t3): the scribe package is not
        // installed and config/scribe.php was deleted with it, so no
        // docs endpoint can auto-register at all. Pin the F-C-02-04
        // contract against that reality: the provider is absent, the
        // config value is not truthy, and if the config file is ever
        // restored its middleware must contain the admin gate.
        $this->assertFalse(class_exists(\Knuckles\Scribe\ScribeServiceProvider::class), 'F-C-02-04: scribe must not auto-register a docs endpoint');
        $this->assertNotTrue(config('scribe.laravel.add_routes'), 'F-C-02-04: scribe must not auto-register a docs endpoint');
        if (config('scribe.laravel.add_routes') !== null) {
            $this->assertContains('admin', (array) config('scribe.laravel.middleware'), 'F-C-02-04: if the laravel docs endpoint is ever enabled it must sit behind the admin middleware');
        }
    }

    public function test_enterprise_capacity_thresholds_are_ordered_and_in_range(): void
    {
        $warn = config('suzu_enterprise.rule_capacity_warn_percent');
        $stop = config('suzu_enterprise.rule_capacity_stop_percent');
        $this->assertGreaterThanOrEqual(0, $warn);
        $this->assertLessThanOrEqual(100, $stop);
        $this->assertLessThan($stop, $warn, 'F-C-02-20: warn must stay strictly below stop');
    }

    public function test_admin_secure_path_fallback_is_not_crc32b(): void
    {
        $fallback = AdminSecurePath::fallback();
        $this->assertSame(32, strlen($fallback), 'F-C-02-30: fallback must carry 128 bits, not the 32-bit crc32b space');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $fallback);
        $this->assertNotSame(hash('crc32b', (string) config('app.key')), $fallback);
        $this->assertSame($fallback, AdminSecurePath::fallback(), 'fallback must be deterministic so route registration and URL generation agree');
    }

    public function test_bunny_trusted_proxy_snapshot_entries_are_valid_unique_cidrs(): void
    {
        $ranges = require config_path('trustedproxy-bunny.php');
        $this->assertNotEmpty($ranges);
        $this->assertSame(count($ranges), count(array_unique($ranges)), 'F-C-02-25: snapshot must not contain duplicates');
        foreach ($ranges as $range) {
            $this->assertMatchesRegularExpression('#\A[0-9a-fA-F.:]+/\d{1,3}\z#', $range);
            [$ip, $bits] = explode('/', $range);
            $this->assertNotFalse(filter_var($ip, FILTER_VALIDATE_IP), "invalid IP in snapshot: {$range}");
            $max = str_contains($ip, ':') ? 128 : 32;
            $this->assertLessThanOrEqual($max, (int) $bits);
        }
    }

    public function test_homepage_with_missing_theme_does_not_persist_fallback(): void
    {
        admin_setting(['frontend_theme' => 'ghost-theme-r2p2001']);
        $before = admin_setting('current_theme');

        $response = $this->get('/');

        $response->assertOk();
        $this->assertSame('ghost-theme-r2p2001', admin_setting('frontend_theme'), 'F-C-02-33: anonymous GET / must not rewrite the frontend_theme setting');
        $this->assertSame($before, admin_setting('current_theme'), 'F-C-02-33: anonymous GET / must not switch the global current_theme');
    }

    public function test_homepage_with_traversal_theme_value_falls_back_safely(): void
    {
        admin_setting(['frontend_theme' => '../../secret']);

        $response = $this->get('/');

        $response->assertOk();
        $this->assertSame('../../secret', admin_setting('frontend_theme'), 'F-C-02-34: the poisoned setting is left untouched for an admin to fix; the request itself must render the default theme');
    }
}
