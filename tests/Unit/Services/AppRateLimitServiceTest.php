<?php

namespace Tests\Unit\Services;

use App\Services\AppRateLimitService;
use App\Services\Auth\RegisterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AppRateLimitServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // Same redis->array Setting swap as LocalCaptchaFlowTest:
        // RegisterService validation reads admin settings via the
        // redis-backed Setting store, which is unreachable here.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    public function test_attempt_allows_up_to_the_limit_then_blocks(): void
    {
        $service = app(AppRateLimitService::class);

        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.7', 3), "attempt {$i} should pass");
        }
        $this->assertFalse($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.7', 3));
    }

    public function test_attempt_buckets_and_ips_are_independent(): void
    {
        $service = app(AppRateLimitService::class);

        $this->assertTrue($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.7', 1));
        $this->assertFalse($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.7', 1));
        // Different IP in the same bucket is unaffected
        $this->assertTrue($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.8', 1));
        // Same IP in a different bucket is unaffected
        $this->assertTrue($service->attempt('APP_EMAIL_VERIFY_IP_RATE_LIMIT', '203.0.113.7', 1));
    }

    /**
     * F-TP-26-01: the hourly register cap is a product contract. It is
     * pinned ONCE here as the independent baseline; the loop and the
     * rejection assertion both derive from this single value, so a
     * production change to the cap must be a deliberate, visible test
     * change - and an accidental production change turns this red.
     */
    private const REGISTER_LIMIT_PER_HOUR = 50;

    public function test_register_validation_is_rate_limited_per_ip_per_hour(): void
    {
        admin_setting([
            'captcha_enable' => 0,
            'email_verify' => 0,
            'email_whitelist_enable' => 0,
            'email_gmail_limit_enable' => 0,
            'stop_register' => 0,
            'invite_force' => 0,
            'register_limit_by_ip_enable' => 0,
        ]);

        $service = app(RegisterService::class);
        $makeRequest = function (int $i): Request {
            return Request::create('/api/v1/passport/auth/register', 'POST', [
                'email' => "ratelimit{$i}@example.com",
                'password' => 'password123',
            ], [], [], ['REMOTE_ADDR' => '203.0.113.9']);
        };

        for ($i = 1; $i <= self::REGISTER_LIMIT_PER_HOUR; $i++) {
            [$success, $result] = $service->validateRegister($makeRequest($i));
            $this->assertTrue($success, "attempt {$i} should validate, got: " . json_encode($result));
        }

        [$success, $result] = $service->validateRegister($makeRequest(self::REGISTER_LIMIT_PER_HOUR + 1));
        $this->assertFalse($success);
        $this->assertSame(429, $result[0]);
    }

    public function test_attempt_budget_is_released_after_the_window_expires(): void
    {
        // F-TP-26-01: the fixed window must actually expire - after the
        // decay passes, the same bucket/IP pair is allowed again.
        $service = app(AppRateLimitService::class);

        $this->assertTrue($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.10', 1, 1));
        $this->assertFalse($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.10', 1, 1));

        sleep(2);

        $this->assertTrue($service->attempt('APP_REGISTER_IP_RATE_LIMIT', '203.0.113.10', 1, 1));
    }
}
