<?php

namespace Tests\Feature\Passport;

use App\Jobs\SendEmailJob;
use App\Services\CaptchaService;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AppCaptchaConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        Cache::flush();
        Queue::fake();
        // Same redis-store swap as the sibling Passport tests (see
        // EmailVerifyGuardTest): Setting flushes through the 'redis'
        // store, so point that store at the array driver to run
        // without ext-redis. No assertion depends on this.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'turnstile',
            'email_whitelist_enable' => 0,
        ]);
    }

    public function test_comm_config_outputs_mode_and_derived_exempt_flag(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $response->assertJsonPath('data.app_captcha_mode', 'exempt');
        $response->assertJsonPath('data.app_captcha_exempt', 1);

        admin_setting(['app_captcha_mode' => 'turnstile']);

        $response = $this->getJson('/api/v1/guest/comm/config');
        $response->assertOk();
        $response->assertJsonPath('data.app_captcha_mode', 'turnstile');
        $response->assertJsonPath('data.app_captcha_exempt', 0);
    }

    public function test_send_email_verify_with_app_header_in_exempt_mode_is_still_rejected_by_captcha(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        // F-TP-12-37 (see also D-P1-09 in CaptchaService): the
        // X-Suzu-App header is client self-report — any network
        // client can forge it — so it must never lower verification
        // strength. 'exempt' is a legacy setting value that no
        // longer exempts anyone: a header-only request carrying no
        // captcha proof is rejected exactly like a web request, and
        // no verification mail is queued. The previous version of
        // this test pinned the opposite (header alone succeeds) as
        // the contract; that assertion endorsed a captcha bypass
        // and has been inverted, not loosened.
        $forged = Request::create('http://localhost', 'POST', [], [], [], ['HTTP_X_SUZU_APP' => '1']);
        $this->assertFalse(CaptchaService::isAppCaptchaExempt($forged));

        $response = $this->withHeaders(['X-Suzu-App' => '1'])
            ->postJson('/api/v1/passport/comm/sendEmailVerify', [
                'email' => 'appuser@example.com',
            ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'fail');
        Queue::assertNothingPushed();
    }

    public function test_send_email_verify_with_any_app_header_value_in_exempt_mode_is_rejected(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        // No header value turns self-report into proof: every
        // variant is rejected while no captcha token is supplied.
        foreach (['1', 'true', 'yes', 'app'] as $value) {
            $response = $this->withHeaders(['X-Suzu-App' => $value])
                ->postJson('/api/v1/passport/comm/sendEmailVerify', [
                    'email' => 'appuser@example.com',
                ]);
            $response->assertStatus(400, "header value {$value} must not bypass captcha");
            $response->assertJsonPath('status', 'fail');
        }
        Queue::assertNothingPushed();
    }

    public function test_send_email_verify_without_app_header_is_rejected_by_captcha(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webuser@example.com',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'fail');
    }

    public function test_send_email_verify_with_app_header_in_turnstile_mode_is_rejected_by_captcha(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile']);

        $response = $this->withHeaders(['X-Suzu-App' => '1'])
            ->postJson('/api/v1/passport/comm/sendEmailVerify', [
                'email' => 'appuser@example.com',
            ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'fail');
    }

    public function test_send_email_verify_success_queues_mail_and_stores_code(): void
    {
        // Success path with the captcha gate disabled at the setting
        // level (the exempt-header path is covered by its own tests):
        // a 200/success response alone is not enough — the endpoint
        // must actually queue the verification mail and store the code
        // it generated, or registration by email code is silently dead.
        admin_setting(['captcha_enable' => 0]);

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'sidefx@example.com',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        Queue::assertPushed(SendEmailJob::class, function ($job) {
            $prop = new \ReflectionProperty($job, 'params');
            $prop->setAccessible(true);
            $params = $prop->getValue($job);

            return is_array($params)
                && ($params['email'] ?? null) === 'sidefx@example.com'
                && ($params['template_value']['code'] ?? null) !== null;
        });
        $code = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'sidefx@example.com'));
        $this->assertNotNull($code, 'A successful send must store the verification code.');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);
    }

    public function test_send_email_verify_is_rate_limited_per_email_by_cooldown(): void
    {
        admin_setting(['captcha_enable' => 0]);

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'cooldown@example.com',
        ])->assertOk();

        // Per-email dimension: the same address cannot be re-sent to
        // inside its cooldown window...
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'cooldown@example.com',
        ])->assertStatus(400);

        // ...while a different address from the same IP still sends.
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'other@example.com',
        ])->assertOk();
    }

    public function test_send_email_verify_is_rate_limited_per_ip_per_hour(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);

        // Since D-P1-09 the header no longer exempts, so each of
        // these requests is rejected by the captcha (400) — but the
        // endpoint records its per-IP attempt BEFORE the captcha
        // check (CommController), so the hourly budget is still
        // consumed and the 31st attempt is refused with 429. The
        // success-path budget is covered by EmailVerifyGuardTest
        // with the captcha legitimately disabled (captcha_enable=0).
        // Merge composition: R2-P3-056 also put a throttle:10,1 route
        // middleware on this endpoint, so a fast burst is refused by
        // the route layer at #11 before the hourly limiter can be
        // observed. Pace the attempts across minute windows (time
        // travel) so all 30 counted attempts reach the controller;
        // the hourly budget and every assertion are unchanged.
        for ($i = 1; $i <= 30; $i++) {
            if ($i > 1 && ($i - 1) % 10 === 0) {
                $this->travel(61)->seconds();
            }
            $response = $this->withHeaders(['X-Suzu-App' => '1'])
                ->postJson('/api/v1/passport/comm/sendEmailVerify', [
                    'email' => "bulk{$i}@example.com",
                ]);
            $response->assertStatus(400, "request {$i} should be captcha-rejected but counted");
        }

        $response = $this->withHeaders(['X-Suzu-App' => '1'])
            ->postJson('/api/v1/passport/comm/sendEmailVerify', [
                'email' => 'bulk31@example.com',
            ]);
        $response->assertStatus(429);
        $response->assertJsonPath('status', 'fail');
    }

    public function test_send_email_verify_is_rate_limited_per_ip_per_hour_property(): void
    {
        admin_setting(['captcha_enable' => 0]);

        // Property under test: a per-IP hourly limit EXISTS and trips.
        // The exact cap is an implementation constant, so this test
        // does not pin a specific count: it sends until the first 429
        // (with a hard ceiling so a missing limiter fails instead of
        // looping forever) and requires the trip to happen.
        $successes = 0;
        $trippedAt = null;
        for ($i = 1; $i <= 60; $i++) {
            $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
                'email' => "bulk{$i}@d{$i}.example.com",
            ]);
            if ($response->status() === 429) {
                $trippedAt = $i;
                break;
            }
            $response->assertOk("request {$i} should pass until the limit trips");
            $successes++;
        }

        $this->assertNotNull($trippedAt, 'Per-IP rate limit never tripped within 60 requests.');
        $this->assertGreaterThanOrEqual(1, $successes);
        // And once tripped, the limiter keeps refusing.
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'after-limit@d61.example.com',
        ])->assertStatus(429);
    }
}
