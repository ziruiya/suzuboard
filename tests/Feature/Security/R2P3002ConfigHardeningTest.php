<?php

namespace Tests\Feature\Security;

use App\Models\Setting as SettingModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * R2-P3-002 (C-02 third tier, P3 singles): config/route hardening.
 * F-C-02-02, 05, 06, 09, 10, 12, 15, 17, 18, 21, 22, 23, 24,
 * 26, 27, 28, 32, 35 (structural), 36, 37 (structural).
 */
class R2P3002ConfigHardeningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Re-require a config file with temporary env overrides so the
     * file's own env() expressions are re-evaluated under them.
     */
    private function requireConfigWithEnv(string $configFile, array $overrides): array
    {
        $saved = [];
        foreach ($overrides as $key => $value) {
            $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }
        try {
            return require config_path($configFile);
        } finally {
            foreach ($saved as $key => [$env, $server, $put]) {
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
                if ($put === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$put}");
                }
            }
        }
    }

    public function test_sanctum_tokens_carry_a_scannable_prefix(): void
    {
        $this->assertSame('suzu_', config('sanctum.token_prefix'), 'F-C-02-02: token_prefix must default to a non-empty, secret-scanning-visible prefix');
    }

    // F-C-02-07 (wave-7 track-3 adjudication): config/scribe.php is
    // deleted outright. The knuckleswtf/scribe package is not installed
    // (absent from composer.json/composer.lock), so the config file was
    // a pure fingerprint surface; if the package is ever reinstalled it
    // must be reconfigured from scratch (try_it_out off, no database
    // example source) before use. The two scribe tests below now pin
    // the absence contract instead of individual config values.
    public function test_scribe_config_is_absent(): void
    {
        $this->assertFileDoesNotExist(config_path('scribe.php'), 'F-C-02-07: scribe config must stay deleted while the package is uninstalled');
        $this->assertNull(config('scribe'), 'F-C-02-07: no scribe config may be registered');
        $composer = file_get_contents(base_path('composer.json'));
        $this->assertStringNotContainsString('knuckleswtf/scribe', $composer, 'F-C-02-07: scribe package must stay uninstalled');
    }

    public function test_scribe_try_it_out_is_disabled(): void
    {
        $this->assertEmpty(config('scribe.try_it_out.enabled'), 'F-C-02-05: no scribe config exists, so no live request tester can be embedded');
    }

    public function test_scribe_examples_never_read_the_database(): void
    {
        $this->assertNotContains('databaseFirst', (array) config('scribe.examples.models_source'), 'F-C-02-06: doc examples must never fall back to real database rows');
    }

    public function test_services_dead_template_blocks_are_removed(): void
    {
        // Runtime: mailgun is not part of the Laravel 12 framework base
        // config either, so removing it from the app file removes it
        // from the effective config for good.
        $this->assertArrayNotHasKey('mailgun', (array) config('services'), 'F-C-02-09: unused mailgun block is template residue');
        // File level: neither dead block may be defined by the app file.
        // (postmark additionally exists in the framework base config
        // that LoadConfiguration merges underneath the app config;
        // that vendor-side default is outside this codebase's control
        // and carries no credentials beyond an env reference.)
        $contents = (string) file_get_contents(config_path('services.php'));
        $this->assertStringNotContainsString("'mailgun'", $contents, 'F-C-02-09: app config must not define the dead mailgun block');
        $this->assertStringNotContainsString("'postmark'", $contents, 'F-C-02-09: app config must not define the dead postmark block');
        $this->assertArrayHasKey('ses', (array) config('services'), 'ses block is owned by the F-C-02-08 batch and must survive this batch');
    }

    public function test_session_data_is_encrypted_by_default(): void
    {
        $this->assertTrue(config('session.encrypt'), 'F-C-02-10: session payload must be encrypted at rest by default');
    }

    public function test_session_cookie_sets_same_site_lax_by_default(): void
    {
        $this->assertSame('lax', config('session.same_site'), 'F-C-02-12: session cookie must carry an explicit SameSite policy');
    }

    public function test_sso_ticket_timeout_is_clamped(): void
    {
        $this->assertSame(5, config('sso.ticket_timeout_seconds'));
        $low = $this->requireConfigWithEnv('sso.php', ['SSO_TICKET_TIMEOUT_SECONDS' => '0']);
        $this->assertSame(1, $low['ticket_timeout_seconds'], 'F-C-02-15: a 0 timeout must clamp to the 1s floor');
        $high = $this->requireConfigWithEnv('sso.php', ['SSO_TICKET_TIMEOUT_SECONDS' => '9999']);
        $this->assertSame(30, $high['ticket_timeout_seconds'], 'F-C-02-15: an oversized timeout must clamp to the 30s ceiling');
        $neg = $this->requireConfigWithEnv('sso.php', ['SSO_TICKET_TIMEOUT_SECONDS' => '-3']);
        $this->assertSame(1, $neg['ticket_timeout_seconds'], 'F-C-02-15: a negative timeout must clamp to the 1s floor');
    }

    public function test_cloudflare_token_has_no_generic_fallback(): void
    {
        $cfg = $this->requireConfigWithEnv('suzu_endpoint.php', [
            'SUZU_CF_API_TOKEN' => null,
            'CLOUDFLARE_API_TOKEN' => 'generic-token-must-not-leak-in',
        ]);
        $this->assertNull($cfg['cloudflare']['api_token'], 'F-C-02-17: missing SUZU_CF_API_TOKEN must not fall back to the generic CLOUDFLARE_API_TOKEN');

        $cfg = $this->requireConfigWithEnv('suzu_endpoint.php', [
            'SUZU_CF_API_TOKEN' => 'dedicated-token',
            'CLOUDFLARE_API_TOKEN' => 'generic-token',
        ]);
        $this->assertSame('dedicated-token', $cfg['cloudflare']['api_token']);
    }

    public function test_probe_http_check_url_defaults_to_https(): void
    {
        $this->assertStringStartsWith('https://', (string) config('suzu_endpoint.probe.http_check_url'), 'F-C-02-18: the through-node connectivity check must not default to plaintext HTTP');
    }

    public function test_enterprise_backoffs_never_degenerate_to_zero(): void
    {
        $this->assertSame([20, 40, 60, 90], config('suzu_enterprise.delivery_verify_backoff_seconds'));
        $this->assertSame([15, 30, 45, 60], config('suzu_enterprise.build_verify_backoff_seconds'));
        $this->assertSame([20, 40, 60, 90], config('suzu_enterprise.health_verify_backoff_seconds'));

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', ['SUZU_ENT_DELIVERY_VERIFY_BACKOFF' => '']);
        $this->assertSame([20, 40, 60, 90], $cfg['delivery_verify_backoff_seconds'], 'F-C-02-21: an empty env must restore the documented backoff, not [0]');

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', ['SUZU_ENT_BUILD_VERIFY_BACKOFF' => '']);
        $this->assertSame([15, 30, 45, 60], $cfg['build_verify_backoff_seconds'], 'F-C-02-22: an empty env must restore the documented backoff, not [0]');

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', ['SUZU_ENT_HEALTH_VERIFY_BACKOFF' => '0,0']);
        $this->assertSame([20, 40, 60, 90], $cfg['health_verify_backoff_seconds'], 'F-C-02-23: an all-zero env must restore the documented backoff');

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', ['SUZU_ENT_DELIVERY_VERIFY_BACKOFF' => '0,7,0']);
        $this->assertSame([7], $cfg['delivery_verify_backoff_seconds'], 'non-positive steps are dropped, positive steps survive in order');
    }

    public function test_enterprise_deferral_settings_are_bounded(): void
    {
        $this->assertSame(20, config('suzu_enterprise.delivery_verify_max_deferrals'));
        $this->assertSame(3600, config('suzu_enterprise.delivery_verify_defer_deadline_seconds'));

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', [
            'SUZU_ENT_DELIVERY_VERIFY_MAX_DEFERRALS' => '999999',
            'SUZU_ENT_DELIVERY_VERIFY_DEFER_DEADLINE' => '99999999',
        ]);
        $this->assertSame(1000, $cfg['delivery_verify_max_deferrals'], 'F-C-02-24: deferral count must have a ceiling');
        $this->assertSame(604800, $cfg['delivery_verify_defer_deadline_seconds'], 'F-C-02-24: defer deadline must have a ceiling');

        $cfg = $this->requireConfigWithEnv('suzu_enterprise.php', ['SUZU_ENT_DELIVERY_VERIFY_DEFER_DEADLINE' => '0']);
        $this->assertSame(60, $cfg['delivery_verify_defer_deadline_seconds'], 'F-C-02-24: defer deadline must have a floor');
    }

    public function test_bunny_snapshot_header_carries_no_tooling_fingerprint(): void
    {
        $contents = (string) file_get_contents(config_path('trustedproxy-bunny.php'));
        $this->assertStringNotContainsString('gen-bunny-ranges.sh', $contents, 'F-C-02-26: generator script name must not ship in the file header');
        $this->assertStringNotContainsString('2026-12-15T01:42:19', $contents, 'F-C-02-26: exact generation timestamp must not ship in the file header');
        $ranges = require config_path('trustedproxy-bunny.php');
        $this->assertGreaterThan(900, count($ranges), 'the CIDR payload itself must be untouched');
    }

    public function test_view_compiled_path_is_always_a_string(): void
    {
        $compiled = config('view.compiled');
        $this->assertIsString($compiled, 'F-C-02-27: compiled must resolve to a path string, never false');
        $this->assertNotSame('', $compiled);

        // The failure mode only appears when the directory is missing:
        // realpath() then returns false and the baseline expression
        // yields boolean false instead of a path. Simulate the missing
        // directory, re-require the config, restore the directory.
        $viewsDir = storage_path('framework/views');
        $movedDir = storage_path('framework/views-missing-sim');
        rename($viewsDir, $movedDir);
        try {
            $cfg = $this->requireConfigWithEnv('view.php', ['VIEW_COMPILED_PATH' => null]);
        } finally {
            rename($movedDir, $viewsDir);
        }
        $this->assertIsString($cfg['compiled'], 'F-C-02-27: with the compiled-views directory missing, compiled must still be a path string, not false');
        $this->assertSame($viewsDir, $cfg['compiled']);
    }

    public function test_template_broadcast_channel_is_gone(): void
    {
        $contents = (string) file_get_contents(base_path('routes/channels.php'));
        $this->assertStringNotContainsString('Broadcast::channel', $contents, 'F-C-02-28: the template example broadcast channel must not be registered');
    }

    public function test_web_routes_have_no_dangling_todo_and_catch_throwable(): void
    {
        $contents = (string) file_get_contents(base_path('routes/web.php'));
        $this->assertStringNotContainsString('//TODO::', $contents, 'F-C-02-37: content-free legacy TODO comment must be gone');
        $this->assertStringContainsString('catch (\\Throwable $e)', $contents, 'F-C-02-35: the homepage outer catch must handle Error/TypeError, not only Exception');
        $this->assertStringNotContainsString('catch (Exception $e)', $contents, 'F-C-02-35: no Exception-only catch may remain in web routes');
    }

    public function test_homepage_does_not_leak_exact_version(): void
    {
        // Structural oracle scoped to the homepage render array: the
        // admin shell route further down web.php keeps its own version
        // (separate finding), only the public '/' params are in scope.
        // (A response-content assertion is impossible in this test
        // environment: homepage rendering itself fails on the missing
        // ext-redis before any content is produced - a baseline
        // environment failure, see the baseline failure list.)
        $contents = (string) file_get_contents(base_path('routes/web.php'));
        $start = strpos($contents, '$renderParams = [');
        $end = strpos($contents, "return view('theme::'", $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $segment = substr($contents, $start, $end - $start);
        $this->assertStringContainsString("'version' => ''", $segment, 'F-C-02-32: the public homepage settings block must not carry the exact application version');
        $this->assertStringNotContainsString('getCurrentVersion', $segment, 'F-C-02-32: the homepage render params must not resolve the exact application version');
    }

    public function test_homepage_safe_mode_with_unparseable_app_url_is_not_locked(): void
    {
        // Same real-Redis isolation as the mismatch test below: the
        // shared 'admin_settings' snapshot must not shadow this
        // test's rows (in a full-suite run it can hold another
        // test's app_url, or none, and the check would never run).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        // Written through the model on purpose: the Setting support
        // class flushes a redis-backed cache on save, and this test
        // environment has no ext-redis (baseline environment gap).
        SettingModel::createOrUpdate('app_url', 'not a url');
        SettingModel::createOrUpdate('safe_mode_enable', 1);
        // Setting is a scoped binding whose in-request cache may have
        // been loaded (empty) before these rows existed; drop it so
        // the request re-reads from the database.
        $this->app->forgetInstance(\App\Support\Setting::class);

        Log::spy();
        $response = $this->get('/');

        $this->assertNotSame(403, $response->getStatusCode(), 'F-C-02-36: an unparseable app_url host must degrade (logged skip), not 403 the whole homepage');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains((string) $message, 'safe_mode host check skipped'));
    }

    public function test_homepage_safe_mode_still_rejects_a_real_host_mismatch(): void
    {
        // Environment preparation (same swap the sibling Passport
        // classes use): Setting::load() caches through the 'redis'
        // cache store via rememberForever, and this machine runs a
        // real Redis, so a stale 'admin_settings' snapshot from an
        // earlier test would shadow the rows written below. Point the
        // redis store at the array driver so the load reads this
        // test's database.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        SettingModel::createOrUpdate('app_url', 'https://panel.example.test');
        SettingModel::createOrUpdate('safe_mode_enable', 1);
        $this->app->forgetInstance(\App\Support\Setting::class);

        $response = $this->get('/');
        $response->assertForbidden();
    }
}
