<?php

namespace Tests\Unit\Services;

use App\Services\CaptchaService;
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
}
