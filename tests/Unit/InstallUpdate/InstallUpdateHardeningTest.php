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
            $this->assertStringNotContainsString('releases/latest', $contents, $file);
            // F-TP-25-24: ordering is the behaviour — the checksum of the
            // downloaded phar must be verified BEFORE it is moved into place
            // and BEFORE any `composer.phar install` executes it.
            $verify = strpos($contents, 'sha256sum -c');
            $promote = strpos($contents, 'mv composer.phar.tmp composer.phar');
            $execute = strpos($contents, 'composer.phar install');
            $this->assertNotFalse($verify, $file);
            $this->assertNotFalse($promote, $file);
            $this->assertNotFalse($execute, $file);
            $this->assertLessThan($promote, $verify, $file . ': checksum must be verified before the phar is promoted');
            $this->assertLessThan($execute, $promote, $file . ': phar must be promoted before it is executed');
        }
    }

    public function test_update_script_keeps_lockfile_and_avoids_hard_reset(): void
    {
        $contents = file_get_contents(base_path('update.sh'));

        // F-TP-25-24: forbid the dangerous forms anywhere in the file, in
        // any spelling position — not only at line start.
        $this->assertStringNotContainsString('git reset --hard', $contents);
        $this->assertStringNotContainsString('composer.phar update', $contents);
        $this->assertStringNotContainsString('rm -rf composer.lock', $contents);
        $this->assertStringContainsString('git pull --ff-only', $contents);
    }

    // ---------- D-P1-07 ----------

    public function test_xboard_update_succeeds_on_a_healthy_database(): void
    {
        $this->artisan('xboard:update')->assertExitCode(0);
        // F-TP-25-25: exit 0 alone proves nothing — the update must have
        // actually run migrations and refreshed the version cache (the
        // command itself reads both back; assert the end state directly).
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('migrations'));
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('migrations')->count(), 'migrations must have been recorded');
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(\App\Services\UpdateService::CACHE_VERSION), 'version cache must be refreshed by the update');
    }

    public function test_xboard_update_fails_closed_when_migration_cannot_run(): void
    {
        // F-TP-25-26: restore the value that was in force before the test,
        // never a hard-coded connection name.
        $previous = Config::get('database.default');
        Config::set('database.default', 'bogus-connection-for-test');
        try {
            $this->artisan('xboard:update')->assertExitCode(1);
        } finally {
            Config::set('database.default', $previous);
        }
    }

    public function test_xboard_rollback_reports_failure_when_migration_cannot_run(): void
    {
        $previous = Config::get('database.default');
        Config::set('database.default', 'bogus-connection-for-test');
        try {
            $this->artisan('xboard:rollback')->assertExitCode(1);
        } finally {
            Config::set('database.default', $previous);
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

    public function test_500_response_through_exception_handler_hides_details_when_debug_is_off(): void
    {
        // F-TP-25-27: go through the real HTTP exception-handling path —
        // a throwing route rendered by the framework handler, not a view
        // rendered by hand with a hand-made exception variable.
        Config::set('app.debug', false);
        \Illuminate\Support\Facades\Route::get('/__tp25_boom', function () {
            throw new \Exception('handler-secret-marker PDO secret SQL');
        });
        $response = $this->get('/__tp25_boom');
        $response->assertStatus(500);
        $this->assertStringNotContainsString('handler-secret-marker', $response->getContent());
        $this->assertStringNotContainsString('PDO secret SQL', $response->getContent());
    }

    public function test_500_page_renders_only_generic_message_regardless_of_debug_mode(): void
    {
        // F-V-02-11 contract: the 500 page is a constant generic message in
        // every mode. The exception message (in any form), the exception
        // class name and stack-trace fragments must never appear; the old
        // debug-on branch that rendered the (escaped) message is the defect.
        foreach ([true, false] as $debug) {
            Config::set('app.debug', $debug);
            $mode = $debug ? 'debug on' : 'debug off';

            $exception = new \Exception('<script>alert(1)</script> debug detail');
            $html = view('errors.500', ['exception' => $exception])->render();

            $this->assertStringContainsString('Server Error', $html, $mode);
            $this->assertStringNotContainsString('debug detail', $html, $mode);
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html, $mode);
            $this->assertStringNotContainsString('&lt;script&gt;', $html, $mode);
            $this->assertStringNotContainsString('alert(1)', $html, $mode);
            $this->assertStringNotContainsString($exception::class, $html, $mode);
            $this->assertStringNotContainsString('#0', $html, $mode);
            $this->assertStringNotContainsString('InstallUpdateHardeningTest.php', $html, $mode);
        }
    }
}
