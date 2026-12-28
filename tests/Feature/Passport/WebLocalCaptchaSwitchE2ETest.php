<?php

namespace Tests\Feature\Passport;

use App\Jobs\SendEmailJob;
use App\Services\CaptchaService;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * E2E for the 2026-12-28 site-wide local captcha switch
 * (captcha_enable=1 + captcha_type 'local' + app_captcha_mode 'local',
 * the exact production configuration of the switch):
 * guest config -> challenge issuance -> PNG render -> wrong answer
 * rejected -> correct answer releases the email code -> register ->
 * forget-password (login family, gated by the same sendEmailVerify).
 *
 * The expected code is recovered through the keyed-hash oracle: the
 * challenge answer exists server-side only as an HMAC keyed with the
 * app key, and the 5-digit space is enumerable in the test
 * environment where the key is known. The rendered image is never
 * OCR-decoded.
 */
class WebLocalCaptchaSwitchE2ETest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();
        // Same redis->array Setting swap as LocalCaptchaFlowTest.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);

        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'local',
            'app_captcha_mode' => 'local',
            'email_verify' => 1,
            'email_whitelist_enable' => 0,
            'email_gmail_limit_enable' => 0,
            'stop_register' => 0,
            'invite_force' => 0,
            'register_limit_by_ip_enable' => 0,
        ]);
    }

    /** @return array{0: string, 1: string} [challenge id, PNG data URI] */
    private function issueChallenge(): array
    {
        $response = $this->getJson('/api/v1/guest/comm/captcha');
        $response->assertOk();
        $id = $response->json('data.captcha_id');
        $image = $response->json('data.captcha_image');
        $this->assertNotEmpty($id);
        $this->assertIsString($image);
        return [$id, $image];
    }

    /**
     * Test hook: recover the expected code for a challenge from its
     * stored keyed hash by enumerating the 5-digit space.
     */
    private function recoverCode(string $id): string
    {
        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $id));
        $this->assertIsString($stored, 'challenge must be stored server-side');
        for ($n = 0; $n < 100000; $n++) {
            $candidate = str_pad((string) $n, 5, '0', STR_PAD_LEFT);
            if (hash_equals($stored, hash_hmac('sha256', $id . ':' . $candidate, (string) config('app.key')))) {
                return $candidate;
            }
        }
        $this->fail('no 5-digit code reproduces the stored hash');
    }

    private function wrongCodeFor(string $code): string
    {
        return str_pad((string) (((int) $code + 1) % 100000), 5, '0', STR_PAD_LEFT);
    }

    public function test_guest_config_advertises_local_captcha(): void
    {
        $response = $this->getJson('/api/v1/guest/comm/config');

        $response->assertOk();
        $response->assertJsonPath('data.is_captcha', 1);
        $response->assertJsonPath('data.captcha_type', 'local');
        $response->assertJsonPath('data.app_captcha_mode', 'local');
    }

    public function test_challenge_image_is_a_real_png(): void
    {
        [, $image] = $this->issueChallenge();

        $this->assertStringStartsWith('data:image/png;base64,', $image);
        $png = base64_decode(substr($image, strlen('data:image/png;base64,')), true);
        $this->assertNotFalse($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
    }

    public function test_full_register_and_forget_flow_on_local_captcha(): void
    {
        Http::fake();

        $email = 'switch-e2e@example.com';

        // 1. Wrong answer: rejected, no mail queued.
        [$idA] = $this->issueChallenge();
        $codeA = $this->recoverCode($idA);
        $rejected = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $email,
            'captcha_id' => $idA,
            'captcha_answer' => $this->wrongCodeFor($codeA),
        ]);
        $rejected->assertStatus(400);
        $rejected->assertJsonPath('data.captcha_error_code', CaptchaService::ERR_CAPTCHA_INVALID);
        Queue::assertNotPushed(SendEmailJob::class);

        // 2. Correct answer (fresh challenge - the wrong guess consumed
        // the first one): the email code is released.
        [$idB] = $this->issueChallenge();
        $sent = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $email,
            'captcha_id' => $idB,
            'captcha_answer' => $this->recoverCode($idB),
        ]);
        $sent->assertOk();
        Queue::assertPushed(SendEmailJob::class, 1);
        $emailCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        $this->assertNotEmpty($emailCode);

        // 3. Register with the email code and a fresh solved challenge.
        [$idC] = $this->issueChallenge();
        $registered = $this->postJson('/api/v1/passport/auth/register', [
            'email' => $email,
            'password' => 'password123',
            'email_code' => (string) $emailCode,
            'captcha_id' => $idC,
            'captcha_answer' => $this->recoverCode($idC),
        ]);
        $registered->assertOk();
        $registered->assertJsonPath('status', 'success');
        $this->assertDatabaseHas('v2_user', ['email' => $email]);

        // 4. Forget-password (login family): its only captcha gate is
        // the same sendEmailVerify. The 60s resend cooldown from step 2
        // must elapse first.
        $this->travel(61)->seconds();
        [$idD] = $this->issueChallenge();
        $sentAgain = $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $email,
            'captcha_id' => $idD,
            'captcha_answer' => $this->recoverCode($idD),
        ]);
        $sentAgain->assertOk();
        $emailCode2 = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        $this->assertNotEmpty($emailCode2);

        $forgot = $this->postJson('/api/v1/passport/auth/forget', [
            'email' => $email,
            'email_code' => (string) $emailCode2,
            'password' => 'newpassword456',
        ]);
        $forgot->assertOk();
        $forgot->assertJsonPath('status', 'success');

        // 5. No request in the whole flow touched Cloudflare.
        Http::assertNothingSent();
    }
}
