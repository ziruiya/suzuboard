<?php

namespace Tests\Feature\Passport;

use App\Jobs\SendEmailJob;
use App\Models\AdminAuditLog;
use App\Services\CaptchaService;
use App\Services\EmailVerifyGuardService;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EmailVerifyGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();
        // See LocalCaptchaFlowTest for why the redis store is swapped.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);

        admin_setting([
            // D-P1-09: 'exempt' no longer bypasses captcha for app-header
            // requests, so this guard test disables captcha outright
            // (captcha_enable=0 is the legitimate off switch).
            'captcha_enable' => 0,
            'captcha_type' => 'turnstile',
            'email_whitelist_enable' => 0,
            'app_captcha_mode' => 'exempt',
        ]);
    }

    private function send(string $email)
    {
        return $this->withHeaders(['X-Suzu-App' => '1'])
            ->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => $email]);
    }

    public function test_domain_limit_blocks_the_same_domain_above_the_cap(): void
    {
        admin_setting([EmailVerifyGuardService::SETTING_DOMAIN_LIMIT => 2]);

        $this->send('one@shared.example')->assertOk();
        $this->send('two@shared.example')->assertOk();
        $this->send('three@shared.example')->assertStatus(429);
        // F-TP-13-08: the 429 must be a pure rejection — the limited
        // request may not have sent mail, written a verify code,
        // kept its cooldown slot, or consumed domain/global budget.
        // (If the guard ran after any of those side effects, mail
        // abuse would still happen while this test stayed green.)
        Queue::assertPushed(SendEmailJob::class, 2);
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'three@shared.example')));
        $this->assertNull(Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', 'three@shared.example')));
        $this->assertSame(2, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_DOMAIN_RATE_LIMIT', 'shared.example')));
        $this->assertSame(2, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_GLOBAL_RATE_LIMIT', 'ALL')));
        // A different domain is unaffected by the first domain's cap.
        $this->send('other@elsewhere.example')->assertOk();
    }

    public function test_global_budget_blocks_above_the_cap_regardless_of_domain(): void
    {
        admin_setting([EmailVerifyGuardService::SETTING_GLOBAL_LIMIT => 3]);

        $this->send('a@one.example')->assertOk();
        $this->send('b@two.example')->assertOk();
        $this->send('c@three.example')->assertOk();
        $this->send('d@four.example')->assertStatus(429);
        // F-TP-13-08: same no-side-effect oracle for the global cap —
        // no job, no code, no cooldown, and neither the global budget
        // nor the rejected domain's counter may have moved.
        Queue::assertPushed(SendEmailJob::class, 3);
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'd@four.example')));
        $this->assertNull(Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', 'd@four.example')));
        $this->assertSame(3, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_GLOBAL_RATE_LIMIT', 'ALL')));
        $this->assertNull(Cache::get(CacheKey::get('APP_EMAIL_VERIFY_DOMAIN_RATE_LIMIT', 'four.example')));
    }

    public function test_anomaly_tripwire_counts_rejected_challenge_without_spending_send_budget(): void
    {
        admin_setting([
            EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 2,
            'app_captcha_mode' => 'local',
        ]);

        $this->send('a@one.example')->assertStatus(400);

        $this->assertSame('local', CaptchaService::appCaptchaMode());
        $this->assertNull(Cache::get(CacheKey::get('APP_EMAIL_VERIFY_GLOBAL_RATE_LIMIT', 'ALL')));
        $this->assertNull(Cache::get(CacheKey::get('APP_EMAIL_VERIFY_DOMAIN_RATE_LIMIT', 'one.example')));
        $this->assertNull(Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', 'a@one.example')));
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', 'ALL')));
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('v2_admin_audit_log', ['action' => EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP]);
    }

    public function test_address_cooldown_leaves_budget_for_another_address(): void
    {
        admin_setting([EmailVerifyGuardService::SETTING_GLOBAL_LIMIT => 2]);

        $this->send('a@one.example')->assertOk();
        $this->send('a@one.example')->assertStatus(400);
        $this->send('b@one.example')->assertOk();
    }

    public function test_anomaly_tripwire_flips_on_rejected_challenges_and_writes_one_audit_row(): void
    {
        admin_setting([
            EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 2,
            EmailVerifyGuardService::SETTING_ANOMALY_WINDOW => 90,
            'app_captcha_mode' => 'local',
            'captcha_enable' => 1,
        ]);

        $this->send('a@one.example')->assertStatus(400);
        $this->send('a@one.example')->assertStatus(400);
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());

        $this->send('a@one.example')->assertStatus(400);
        $rows = AdminAuditLog::where('action', EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP)->get();
        $this->assertCount(1, $rows);
        $data = json_decode($rows->sole()->request_data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            'key' => 'app_captcha_mode',
            'old_value' => 'local',
            'new_value' => 'turnstile',
            'window_seconds' => 90,
            'window_count' => 2,
            'threshold' => 2,
            'trigger_ip' => '127.0.0.1',
            'result' => 'applied',
        ], $data);
        $this->travel(91)->seconds();
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());

        // F-TP-13-09: after the 90s window lapses the anomaly counter
        // restarts — one more rejected challenge counts as 1 (not 3),
        // does not flip a second time and writes no second audit row.
        // C1 re-pin per rereview verdict A (R2-P2-056 ruling 2): that
        // next attempt is itself what lazily restores the pre-flip
        // mode once the window has expired (F-P-18-06), so after the
        // send the mode is 'local' again — not 'turnstile' — and the
        // restore leaves its own AUTO_RECOVER audit row.
        $this->send('a@one.example')->assertStatus(400);
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', 'ALL')));
        $this->assertSame('local', CaptchaService::appCaptchaMode());
        $this->assertCount(1, AdminAuditLog::where('action', EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP)->get());
        $this->assertCount(1, AdminAuditLog::where('action', EmailVerifyGuardService::AUDIT_ACTION_AUTO_RECOVER)->get());
    }

    public function test_anomaly_tripwire_does_not_flip_when_already_turnstile(): void
    {
        admin_setting([
            EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 1,
            'app_captcha_mode' => 'turnstile',
            'captcha_enable' => 1,
        ]);

        $this->send('a@one.example')->assertStatus(400);

        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', 'ALL')));
        $this->assertDatabaseMissing('v2_admin_audit_log', ['action' => EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP]);
    }

    public function test_successful_send_reserves_budget_and_triggers_anomaly_flip(): void
    {
        admin_setting([EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 1]);

        $this->send('a@one.example')->assertOk();

        Queue::assertPushed(SendEmailJob::class, 1);
        $code = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'a@one.example'));
        $this->assertIsInt($code);
        $this->assertGreaterThanOrEqual(100000, $code);
        $this->assertLessThanOrEqual(999999, $code);
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_GLOBAL_RATE_LIMIT', 'ALL')));
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_DOMAIN_RATE_LIMIT', 'one.example')));
        $this->assertSame(1, Cache::get(CacheKey::get('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', 'ALL')));
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());
        $this->assertDatabaseHas('v2_admin_audit_log', [
            'action' => EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP,
        ]);
    }
}
