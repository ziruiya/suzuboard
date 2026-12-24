<?php

namespace Tests\Unit\Services\Auth;

use App\Models\User;
use App\Services\Auth\LoginService;
use App\Support\Setting;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LoginServiceTest extends TestCase
{
    use RefreshDatabase;

    private LoginService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // App\Support\Setting hardcodes Cache::store('redis'); the test
        // environment has no Redis, so back it with array (same swap as
        // LocalCaptchaFlowTest). Without it every admin_setting() write
        // errors with RedisException (several baseline errors).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        $this->service = app(LoginService::class);
    }

    public function test_reset_password_rejects_missing_cached_email_code(): void
    {
        $user = $this->createUser('victim@example.com', 'old-password');

        [$success, $result] = $this->service->resetPassword($user->email, '', 'new-password');

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);

        $user->refresh();
        $this->assertTrue(password_verify('old-password', $user->password));
    }

    public function test_reset_password_accepts_matching_cached_email_code(): void
    {
        $user = $this->createUser('user@example.com', 'old-password');
        // F-TP-26-07: never seed a fixed, guessable verification code;
        // every test draws its own random six-digit code.
        $code = random_int(100000, 999999);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $user->email), $code, 300);

        [$success, $result] = $this->service->resetPassword($user->email, (string) $code, 'new-password');

        $this->assertTrue($success);
        $this->assertTrue($result);

        $user->refresh();
        $this->assertTrue(password_verify('new-password', $user->password));
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $user->email)));
    }

    public function test_reset_password_uses_canonical_email_for_verification_code(): void
    {
        $user = $this->createUser('José@example.com', 'old-password');
        $email = "JOSE\u{0301}@EXAMPLE.COM";
        $code = random_int(100000, 999999);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', User::normalizeEmail($email)), $code, 300);

        [$success, $result] = $this->service->resetPassword($email, (string) $code, 'new-password');

        $this->assertTrue($success);
        $this->assertTrue($result);
        $this->assertTrue(password_verify('new-password', $user->fresh()->password));
    }

    public function test_forget_password_validation_rejects_boolean_email_code(): void
    {
        // DB-06: validate with the production FormRequest's own rules
        // (App\Http\Requests\Passport\AuthForget), not a hand-copied
        // rule array in the test that drifts from the real request class
        // (the copy had already lost the email max:64 rule).
        $rules = (new \App\Http\Requests\Passport\AuthForget())->rules();
        $validator = Validator::make([
            'email' => 'victim@example.com',
            'password' => 'new-password',
            'email_code' => false,
        ], $rules);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('email_code', $validator->errors()->toArray());

        // And the production rules accept a well-formed submission.
        $ok = Validator::make([
            'email' => 'victim@example.com',
            'password' => 'new-password',
            'email_code' => '123456',
        ], $rules);
        $this->assertFalse($ok->fails());
    }

    public function test_failed_login_for_missing_account_records_failure_under_email_ip_key(): void
    {
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        admin_setting(['password_limit_enable' => 1, 'password_limit_count' => 5]);

        [, $result] = $this->service->login('missing@example.com', 'any-password', '203.0.113.1');
        $this->assertSame(400, $result[0]);
        // D-P1-10: counted under the email+IP key, never under a bare email key.
        $this->assertSame(1, Cache::get(CacheKey::get('PASSWORD_ERROR_LIMIT', 'missing@example.com|203.0.113.1')));
        $this->assertNull(Cache::get(CacheKey::get('PASSWORD_ERROR_LIMIT', 'missing@example.com')));
        $this->assertSame(1, Cache::get(CacheKey::get('PASSWORD_ERROR_LIMIT_IP', '203.0.113.1')));
    }

    public function test_successful_logins_never_consume_the_failure_budget(): void
    {
        admin_setting(['password_limit_enable' => 1, 'password_limit_count' => 2]);
        $user = $this->createUser('ok@example.com', 'correct-password');

        for ($i = 0; $i < 5; $i++) {
            [$success] = $this->service->login('ok@example.com', 'correct-password', '203.0.113.2');
            $this->assertTrue($success, "success #{$i} must not be throttled");
        }
        $this->assertNull(Cache::get(CacheKey::get('PASSWORD_ERROR_LIMIT', 'ok@example.com|203.0.113.2')));
    }

    public function test_successful_login_clears_prior_failures(): void
    {
        admin_setting(['password_limit_enable' => 1, 'password_limit_count' => 5]);
        $this->createUser('clear@example.com', 'correct-password');
        $key = CacheKey::get('PASSWORD_ERROR_LIMIT', 'clear@example.com|203.0.113.3');

        $this->service->login('clear@example.com', 'wrong-password', '203.0.113.3');
        $this->service->login('clear@example.com', 'wrong-password', '203.0.113.3');
        $this->assertSame(2, Cache::get($key));

        [$success] = $this->service->login('clear@example.com', 'correct-password', '203.0.113.3');
        $this->assertTrue($success);
        $this->assertNull(Cache::get($key));
    }

    public function test_failures_from_one_ip_do_not_lock_the_account_for_other_ips(): void
    {
        admin_setting(['password_limit_enable' => 1, 'password_limit_count' => 3]);
        $this->createUser('victim2@example.com', 'correct-password');

        for ($i = 0; $i < 3; $i++) {
            $this->service->login('victim2@example.com', 'wrong-password', '198.51.100.9');
        }
        // Attacker's IP is now at the email+IP cap: further attempts there get 429.
        [, $blocked] = $this->service->login('victim2@example.com', 'wrong-password', '198.51.100.9');
        $this->assertSame(429, $blocked[0]);
        // The legitimate user on a different IP can still log in (no targeted lockout).
        [$success] = $this->service->login('victim2@example.com', 'correct-password', '203.0.113.4');
        $this->assertTrue($success);
    }

    public function test_per_ip_cap_blocks_password_spraying_across_accounts(): void
    {
        admin_setting(['password_limit_enable' => 1, 'password_limit_count' => 5, 'password_limit_ip_count' => 3]);

        for ($i = 1; $i <= 3; $i++) {
            $this->service->login("spray{$i}@example.com", 'wrong-password', '198.51.100.10');
        }
        [, $result] = $this->service->login('spray4@example.com', 'wrong-password', '198.51.100.10');
        $this->assertSame(429, $result[0]);
    }

    public function test_reset_reserves_budget_before_successful_validation(): void
    {
        $user = $this->createUser('reserve@example.com', 'old-password');
        $code = random_int(100000, 999999);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $user->email), $code, 300);

        $this->assertSame([true, true], $this->service->resetPassword($user->email, (string) $code, 'new-password'));
        // F-P-15-16 (R2-P3-059): the reset budget is keyed email+IP (no IP
        // argument here, so the 'unknown' bucket), not by email alone.
        $this->assertSame(1, Cache::get(CacheKey::get('FORGET_REQUEST_LIMIT', $user->email . '|unknown')));
    }

    private function createUser(string $email, string $password): User
    {
        return User::forceCreate([
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}