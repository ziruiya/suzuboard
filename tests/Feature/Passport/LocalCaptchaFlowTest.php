<?php

namespace Tests\Feature\Passport;

use App\Jobs\SendEmailJob;
use App\Services\CaptchaService;
use App\Services\LocalCaptchaService;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * AUD-001 local captcha mode: challenge endpoint, the sendEmailVerify /
 * register verification branches, and the machine error codes the App
 * maps to UI behaviour (update prompt vs inline refresh).
 */
class LocalCaptchaFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();
        // App\Support\Setting hardcodes Cache::store('redis'); the test
        // environment has no Redis (same reason the older captcha tests
        // are environmental baseline failures), so back it with array.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);

        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'turnstile',
            'email_whitelist_enable' => 0,
            'email_verify' => 0,
            'email_gmail_limit_enable' => 0,
            'stop_register' => 0,
            'invite_force' => 0,
            'register_limit_by_ip_enable' => 0,
            'app_captcha_mode' => 'local',
        ]);
    }

    private function seedChallenge(string $id, string $code): void
    {
        Cache::put(
            CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id),
            hash_hmac('sha256', $id . ':' . strtoupper($code), (string) config('app.key')),
            LocalCaptchaService::TTL_SECONDS
        );
    }

    private function appPost(string $uri, array $data)
    {
        return $this->withHeaders(['X-Suzu-App' => '1'])->postJson($uri, $data);
    }

    public function test_challenge_endpoint_issues_a_png_data_uri(): void
    {
        $response = $this->getJson('/api/v1/guest/comm/captcha');

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $id = $response->json('data.captcha_id');
        $this->assertNotEmpty($id);
        $this->assertSame(LocalCaptchaService::TTL_SECONDS, $response->json('data.expires_in'));

        $image = $response->json('data.captcha_image');
        $this->assertStringStartsWith('data:image/png;base64,', $image);
        $png = base64_decode(substr($image, strlen('data:image/png;base64,')), true);
        $this->assertNotFalse($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);

        // The challenge really was stored server-side (hash only):
        // F-TP-13-11 pins the stored form to a sha256 hex digest, so
        // storing the plaintext answer would fail here.
        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id));
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $stored);
    }

    public function test_non_local_mode_skips_challenge_generation(): void
    {
        admin_setting(['app_captcha_mode' => 'exempt']);
        $issuer = $this->mock(LocalCaptchaService::class);
        $issuer->shouldReceive('issue')->andReturn([
            'id' => 'challenge-stub',
            'image' => 'data:image/png;base64,',
            'expires_in' => LocalCaptchaService::TTL_SECONDS,
        ]);

        $this->getJson('/api/v1/guest/comm/captcha')->assertNotFound();
        $issuer->shouldNotHaveReceived('issue');
    }

    public function test_capped_source_skips_challenge_generation(): void
    {
        Cache::put(CacheKey::get('LOCAL_CAPTCHA_IP_RATE_LIMIT', '127.0.0.1'), LocalCaptchaService::CHALLENGE_IP_LIMIT, 60);
        $issuer = $this->mock(LocalCaptchaService::class);
        $issuer->shouldReceive('issue')->andReturn([
            'id' => 'challenge-stub',
            'image' => 'data:image/png;base64,',
            'expires_in' => LocalCaptchaService::TTL_SECONDS,
        ]);

        $this->getJson('/api/v1/guest/comm/captcha')->assertTooManyRequests();
        $issuer->shouldNotHaveReceived('issue');
        $this->assertNull(Cache::get(CacheKey::get('LOCAL_CAPTCHA_GLOBAL_RATE_LIMIT', 'ALL')));
    }

    public function test_capped_global_budget_skips_challenge_generation(): void
    {
        Cache::put(CacheKey::get('LOCAL_CAPTCHA_GLOBAL_RATE_LIMIT', 'ALL'), LocalCaptchaService::CHALLENGE_GLOBAL_LIMIT, 60);
        $issuer = $this->mock(LocalCaptchaService::class);
        $issuer->shouldReceive('issue')->andReturn([
            'id' => 'challenge-stub',
            'image' => 'data:image/png;base64,',
            'expires_in' => LocalCaptchaService::TTL_SECONDS,
        ]);

        $this->getJson('/api/v1/guest/comm/captcha')->assertTooManyRequests();
        $issuer->shouldNotHaveReceived('issue');
    }

    public function test_send_email_verify_without_captcha_fields_reports_app_captcha_required(): void
    {
        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'oldapp@example.com',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'fail');
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_APP_CAPTCHA_REQUIRED);
    }

    public function test_send_email_verify_with_correct_answer_succeeds(): void
    {
        $this->seedChallenge('flow-ok', 'AB3K');

        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'newapp@example.com',
            'captcha_id' => 'flow-ok',
            'captcha_answer' => 'ab3k',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        // F-TP-13-10: "success" must mean the verification mail was
        // actually queued and its code stored — an endpoint that
        // verifies the captcha and then sends nothing must fail here.
        Queue::assertPushed(SendEmailJob::class, 1);
        $code = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'newapp@example.com'));
        $this->assertIsInt($code);
        $this->assertGreaterThanOrEqual(100000, $code);
        $this->assertLessThanOrEqual(999999, $code);
    }

    public function test_send_email_verify_with_wrong_answer_reports_captcha_invalid(): void
    {
        $this->seedChallenge('flow-wrong', 'AB3K');

        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'newapp@example.com',
            'captcha_id' => 'flow-wrong',
            'captcha_answer' => 'ZZZZ',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_INVALID);
    }

    public function test_send_email_verify_with_unknown_challenge_reports_captcha_expired(): void
    {
        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'newapp@example.com',
            'captcha_id' => 'never-issued',
            'captcha_answer' => 'AB3K',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_EXPIRED);
    }

    public function test_send_email_verify_challenge_cannot_be_replayed(): void
    {
        $this->seedChallenge('flow-replay', 'AB3K');

        $first = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'first@example.com',
            'captcha_id' => 'flow-replay',
            'captcha_answer' => 'AB3K',
        ]);
        $first->assertOk();

        $second = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'second@example.com',
            'captcha_id' => 'flow-replay',
            'captcha_answer' => 'AB3K',
        ]);
        $second->assertStatus(400);
        $second->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_EXPIRED);
    }

    public function test_web_request_in_local_mode_keeps_the_turnstile_flow_and_no_machine_code(): void
    {
        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webuser@example.com',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'fail');
        $this->assertEmpty($response->json('data.captcha_error_code'));
    }

    public function test_register_without_captcha_fields_reports_app_captcha_required(): void
    {
        $response = $this->appPost('/api/v1/passport/auth/register', [
            'email' => 'oldapp@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_APP_CAPTCHA_REQUIRED);
    }

    public function test_register_with_correct_answer_succeeds(): void
    {
        $this->seedChallenge('reg-ok', 'AB3K');

        $response = $this->appPost('/api/v1/passport/auth/register', [
            'email' => 'newuser@example.com',
            'password' => 'password123',
            'captcha_id' => 'reg-ok',
            'captcha_answer' => 'AB3K',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $this->assertDatabaseHas('v2_user', ['email' => 'newuser@example.com']);
    }

    public function test_exempt_mode_no_longer_skips_captcha_for_app_requests(): void
    {
        // D-P1-09: 'exempt' + X-Suzu-App header used to skip verification
        // entirely; now the app request faces the same turnstile flow as web.
        admin_setting(['app_captcha_mode' => 'exempt']);

        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'appuser@example.com',
        ]);

        $response->assertStatus(400);
        // F-TP-13-12: pin WHY it is a 400 — exempt fell through to the
        // turnstile flow, whose rejection carries status=fail and no
        // local-captcha machine code (same signature as turnstile mode).
        $response->assertJsonPath('status', 'fail');
        $this->assertEmpty($response->json('data.captcha_error_code'));
    }

    public function test_send_email_verify_with_real_expired_challenge_reports_captcha_expired(): void
    {
        // F-TP-13-14: a genuinely issued challenge that ages past its
        // TTL (not a never-issued id) must hit the expiry branch.
        $this->seedChallenge('flow-expired', 'AB3K');
        $this->travel(LocalCaptchaService::TTL_SECONDS + 1)->seconds();

        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'newapp@example.com',
            'captcha_id' => 'flow-expired',
            'captcha_answer' => 'AB3K',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_EXPIRED);
    }

    public function test_turnstile_mode_still_rejects_app_requests_without_token(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile']);

        $response = $this->appPost('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'appuser@example.com',
            'captcha_id' => 'whatever',
            'captcha_answer' => 'AB3K',
        ]);

        $response->assertStatus(400);
        $this->assertEmpty($response->json('data.captcha_error_code'));
    }
    // ---------- web channel: captcha_type local (2026-12-28) ----------

    private function useWebLocalType(): void
    {
        admin_setting(['app_captcha_mode' => 'turnstile', 'captcha_type' => 'local']);
    }

    public function test_web_local_type_issues_challenges(): void
    {
        $this->useWebLocalType();

        $response = $this->getJson('/api/v1/guest/comm/captcha');

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $this->assertNotEmpty($response->json('data.captcha_id'));
        $this->assertStringStartsWith('data:image/png;base64,', (string) $response->json('data.captcha_image'));
    }

    public function test_web_local_type_send_email_verify_with_correct_answer_succeeds(): void
    {
        $this->useWebLocalType();
        $this->seedChallenge('web-flow-ok', '12345');

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webnew@example.com',
            'captcha_id' => 'web-flow-ok',
            'captcha_answer' => '12345',
        ]);

        $response->assertOk();
        Queue::assertPushed(SendEmailJob::class, 1);
    }

    public function test_web_local_type_send_email_verify_with_wrong_answer_is_invalid(): void
    {
        $this->useWebLocalType();
        $this->seedChallenge('web-flow-wrong', '12345');

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webnew@example.com',
            'captcha_id' => 'web-flow-wrong',
            'captcha_answer' => '99999',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_INVALID);
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_web_local_type_send_email_verify_without_fields_is_invalid(): void
    {
        $this->useWebLocalType();

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webnew@example.com',
        ]);

        $response->assertStatus(400);
        // Web channel: NOT the App update-prompt code.
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_INVALID);
    }

    public function test_web_local_type_register_with_correct_answer_succeeds(): void
    {
        $this->useWebLocalType();
        $this->seedChallenge('web-reg-ok', '12345');

        $response = $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'webreg@example.com',
            'password' => 'password123',
            'captcha_id' => 'web-reg-ok',
            'captcha_answer' => '12345',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('v2_user', ['email' => 'webreg@example.com']);
    }

    public function test_web_local_type_ignores_a_turnstile_token(): void
    {
        // The whole point of the switch: in the local configuration a
        // Turnstile token buys nothing - no siteverify call, no pass.
        $this->useWebLocalType();

        $response = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'webnew@example.com',
            'turnstile_token' => 'some-token',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_INVALID);
    }
}
