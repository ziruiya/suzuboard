<?php

namespace Tests\Unit\Services;

use App\Services\CaptchaService;
use App\Services\LocalCaptchaService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CaptchaServiceTest extends TestCase
{
    use RefreshDatabase;

    private CaptchaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // Same redis->array Setting swap as LocalCaptchaFlowTest (the
        // test environment has no Redis; without it admin_setting()
        // writes error out, as in the baseline for this whole class).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'turnstile',
        ]);

        $this->service = app(CaptchaService::class);
    }

    private function makeRequest(bool $withAppHeader, array $params = []): Request
    {
        $request = Request::create('/api/v1/passport/comm/sendEmailVerify', 'POST', array_merge([
            'email' => 'user@example.com',
        ], $params));
        if ($withAppHeader) {
            $request->headers->set('X-Suzu-App', '1');
        }
        return $request;
    }

    public function test_exempt_mode_with_app_header_no_longer_skips_verification(): void
    {
        // D-P1-09: the self-reported X-Suzu-App header must never lower
        // verification strength; 'exempt' now behaves like 'turnstile'.
        admin_setting(['app_captcha_mode' => 'exempt']);

        [$valid, $error] = $this->service->verify($this->makeRequest(true));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
        $this->assertFalse(CaptchaService::isAppCaptchaExempt($this->makeRequest(true)));
    }

    public function test_exempt_mode_without_app_header_still_verifies(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        [$valid, $error] = $this->service->verify($this->makeRequest(false));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_turnstile_mode_with_app_header_still_verifies(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile']);

        [$valid, $error] = $this->service->verify($this->makeRequest(true));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_missing_mode_setting_defaults_to_turnstile(): void
    {
        // app_captcha_mode was never written in this test's settings.
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());

        [$valid, $error] = $this->service->verify($this->makeRequest(true));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_local_mode_is_reserved_and_does_not_exempt(): void
    {
        admin_setting(['app_captcha_mode' => 'local']);

        $this->assertSame('local', CaptchaService::appCaptchaMode());

        [$valid, $error] = $this->service->verify($this->makeRequest(true));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    // F-TP-26-10: positive control. Every case above only proves that
    // tokenless requests are rejected; without this pair, verify() could
    // be broken into an unconditional reject-everything and the whole
    // file would still pass. A faked siteverify success must let a
    // request carrying a token through, and a faked failure must not.
    public function test_turnstile_valid_token_is_accepted(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile', 'turnstile_secret_key' => 'test-secret']);
        Http::fake([
            'https://challenges.cloudflare.com/*' => Http::response(['success' => true], 200),
        ]);

        [$valid, $error] = $this->service->verify($this->makeRequest(true, [
            'turnstile_token' => 'valid-token',
        ]));

        $this->assertTrue($valid);
        $this->assertNull($error);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'challenges.cloudflare.com/turnstile/v0/siteverify')
            && $request['response'] === 'valid-token'
            && $request['secret'] === 'test-secret');
    }

    public function test_turnstile_rejected_token_stays_rejected(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile', 'turnstile_secret_key' => 'test-secret']);
        Http::fake([
            'https://challenges.cloudflare.com/*' => Http::response(['success' => false], 200),
        ]);

        [$valid, $error] = $this->service->verify($this->makeRequest(true, [
            'turnstile_token' => 'rejected-token',
        ]));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_invalid_mode_value_falls_back_to_turnstile(): void
    {
        admin_setting(['app_captcha_mode' => 'bogus']);

        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());
        $this->assertFalse(CaptchaService::isAppCaptchaExempt($this->makeRequest(true)));

        // F-TP-26-11: the fallback must be behavioural, not just a mode
        // label - verify() itself follows the turnstile path and rejects
        // a tokenless request.
        [$valid, $error] = $this->service->verify($this->makeRequest(true));

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }
    // ---------- web channel: captcha_type local (2026-12-28) ----------

    private function seedWebChallenge(string $id, string $code): void
    {
        Cache::put(
            CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id),
            hash_hmac('sha256', $id . ':' . strtoupper($code), (string) config('app.key')),
            LocalCaptchaService::TTL_SECONDS
        );
    }

    public function test_web_local_type_without_fields_is_invalid_not_app_required(): void
    {
        admin_setting(['captcha_type' => 'local']);

        $request = $this->makeRequest(false);
        [$valid, $error] = $this->service->verify($request);

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
        $this->assertSame(
            ['captcha_error_code' => CaptchaService::ERR_CAPTCHA_INVALID],
            CaptchaService::errorDataFor($request)
        );
    }

    public function test_web_local_type_accepts_the_correct_answer(): void
    {
        admin_setting(['captcha_type' => 'local']);
        $this->seedWebChallenge('web-ok', '12345');

        [$valid, $error] = $this->service->verify($this->makeRequest(false, [
            'captcha_id' => 'web-ok',
            'captcha_answer' => '12345',
        ]));

        $this->assertTrue($valid);
        $this->assertNull($error);
    }

    public function test_web_local_type_rejects_a_wrong_answer(): void
    {
        admin_setting(['captcha_type' => 'local']);
        $this->seedWebChallenge('web-wrong', '12345');

        $request = $this->makeRequest(false, [
            'captcha_id' => 'web-wrong',
            'captcha_answer' => '99999',
        ]);
        [$valid, $error] = $this->service->verify($request);

        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
        $this->assertSame(
            ['captcha_error_code' => CaptchaService::ERR_CAPTCHA_INVALID],
            CaptchaService::errorDataFor($request)
        );
    }

    public function test_app_header_request_also_uses_local_when_type_is_local(): void
    {
        // Mode stays turnstile (setUp): an App-header request does not
        // enter the app local branch, but the web type branch must
        // still serve the local challenge - the outcome is local
        // either way, which is what makes the EmailVerifyGuard
        // auto-flip harmless under the site-wide local configuration.
        admin_setting(['captcha_type' => 'local']);
        $this->seedWebChallenge('app-via-type', '54321');

        [$valid, $error] = $this->service->verify($this->makeRequest(true, [
            'captcha_id' => 'app-via-type',
            'captcha_answer' => '54321',
        ]));

        $this->assertTrue($valid);
        $this->assertNull($error);
    }

    public function test_local_captcha_availability_matrix(): void
    {
        admin_setting(['app_captcha_mode' => 'local', 'captcha_type' => 'turnstile']);
        $this->assertTrue(CaptchaService::localCaptchaAvailable());

        admin_setting(['app_captcha_mode' => 'turnstile', 'captcha_type' => 'local', 'captcha_enable' => 1]);
        $this->assertTrue(CaptchaService::localCaptchaAvailable());

        admin_setting(['app_captcha_mode' => 'turnstile', 'captcha_type' => 'turnstile']);
        $this->assertFalse(CaptchaService::localCaptchaAvailable());

        admin_setting(['app_captcha_mode' => 'turnstile', 'captcha_type' => 'local', 'captcha_enable' => 0]);
        $this->assertFalse(CaptchaService::localCaptchaAvailable());
    }
}
