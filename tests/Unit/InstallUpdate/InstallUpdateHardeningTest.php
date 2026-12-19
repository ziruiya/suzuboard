<?php

namespace Tests\Unit\InstallUpdate;

use App\Support\AppKeyGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Tests\TestCase;

/**
 * Batch G (D-P1-04 .. D-P1-08): install / update surface hardening.
 */
class InstallUpdateHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The framework exception handler normally registers the errors::
        // namespace; register it here so the 500 view can be rendered
        // directly, exactly as the handler would render it.
        view()->addNamespace('errors', base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views'));
    }

    // ---------- D-P1-04 ----------

    public function test_env_example_ships_no_hardcoded_app_key(): void
    {
        $contents = file_get_contents(base_path('.env.example'));

        $this->assertDoesNotMatchRegularExpression('/^APP_KEY=\S+/m', $contents);
        $this->assertStringNotContainsString(AppKeyGuard::KNOWN_SAMPLE_KEY, $contents);
        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', $contents);
    }

    public function test_app_key_guard_rejects_empty_and_known_sample_keys(): void
    {
        foreach (['', '   ', AppKeyGuard::KNOWN_SAMPLE_KEY] as $badKey) {
            try {
                AppKeyGuard::assertValid($badKey, 'production', false, []);
                $this->fail("Guard accepted bad key: {$badKey}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('APP_KEY', $e->getMessage());
            }
        }
        $this->addToAssertionCount(1);
    }

    public function test_app_key_guard_accepts_a_unique_key(): void
    {
        AppKeyGuard::assertValid('base64:' . base64_encode(random_bytes(32)), 'production', false, []);
        $this->addToAssertionCount(1);
    }

    public function test_app_key_guard_exempts_install_and_key_generation(): void
    {
        // Without the exemption an operator could never repair a bad key.
        AppKeyGuard::assertValid('', 'production', true, ['artisan', 'xboard:install']);
        AppKeyGuard::assertValid(AppKeyGuard::KNOWN_SAMPLE_KEY, 'production', true, ['artisan', 'key:generate']);
        $this->addToAssertionCount(1);
    }

    // ---------- D-P1-05 ----------

    public function test_caddyfiles_do_not_trust_forwarded_for_from_all_sources(): void
    {
        foreach (['.docker/caddy/Caddyfile', '.docker/caddy/Caddyfile.split'] as $file) {
            $contents = file_get_contents(base_path($file));
            $this->assertStringNotContainsString('0.0.0.0/0', $contents, $file);
            $this->assertStringNotContainsString('::/0', $contents, $file);
            $this->assertStringContainsString('trusted_proxies static 127.0.0.1/32 ::1/128', $contents, $file);
        }
    }

    // ---------- D-P1-06 ----------

    public function test_scripts_pin_composer_and_verify_sha256_before_execution(): void
    {
        foreach (['init.sh', 'update.sh'] as $file) {
            $contents = file_get_contents(base_path($file));
            $this->assertStringContainsString('COMPOSER_VERSION="2.11.4"', $contents, $file);
            $this->assertStringContainsString('sha256sum -c', $contents, $file);
            $this->assertStringNotContainsString('releases/latest', $contents, $file);
            $this->assertStringContainsString('composer.phar install', $contents, $file);
        }
    }

    public function test_update_script_keeps_lockfile_and_avoids_hard_reset(): void
    {
        $contents = file_get_contents(base_path('update.sh'));

        $this->assertDoesNotMatchRegularExpression('/^git reset --hard/m', $contents);
        $this->assertDoesNotMatchRegularExpression('/^php composer\.phar update/m', $contents);
        $this->assertStringNotContainsString('rm -rf composer.lock', $contents);
        $this->assertStringContainsString('git pull --ff-only', $contents);
    }

    // ---------- D-P1-07 ----------

    public function test_xboard_update_succeeds_on_a_healthy_database(): void
    {
        $this->artisan('xboard:update')->assertExitCode(0);
    }

    public function test_xboard_update_fails_closed_when_migration_cannot_run(): void
    {
        Config::set('database.default', 'bogus-connection-for-test');
        try {
            $this->artisan('xboard:update')->assertExitCode(1);
        } finally {
            Config::set('database.default', 'sqlite');
        }
    }

    public function test_xboard_rollback_reports_failure_when_migration_cannot_run(): void
    {
        Config::set('database.default', 'bogus-connection-for-test');
        try {
            $this->artisan('xboard:rollback')->assertExitCode(1);
        } finally {
            Config::set('database.default', 'sqlite');
        }
    }

    // ---------- D-P1-08 ----------

    public function test_500_page_hides_exception_details_when_debug_is_off(): void
    {
        Config::set('app.debug', false);

        $html = view('errors.500', ['exception' => new \Exception('<script>alert(1)</script> PDO secret SQL')])->render();

        $this->assertStringContainsString('Server Error', $html);
        $this->assertStringNotContainsString('PDO secret SQL', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function test_500_page_escapes_exception_details_when_debug_is_on(): void
    {
        Config::set('app.debug', true);

        $html = view('errors.500', ['exception' => new \Exception('<script>alert(1)</script> debug detail')])->render();

        $this->assertStringContainsString('debug detail', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }
}
