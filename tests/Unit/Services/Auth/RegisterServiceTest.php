<?php

namespace Tests\Unit\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\Auth\RegisterService;
use App\Services\UserService;
use App\Support\Setting;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class RegisterServiceTest extends TestCase
{
    use RefreshDatabase;

    private RegisterService $service;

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
        admin_setting([
            'email_verify' => 1,
            'email_whitelist_enable' => 0,
            'email_gmail_limit_enable' => 0,
            'stop_register' => 0,
            'invite_force' => 0,
            'captcha_enable' => 0,
            'register_limit_by_ip_enable' => 0,
        ]);

        $this->service = app(RegisterService::class);
    }

    public function test_validate_register_rejects_missing_cached_email_code(): void
    {
        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email_code' => '123456',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
    }

    public function test_validate_register_rejects_boolean_email_code(): void
    {
        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email_code' => false,
        ]));

        $this->assertFalse($success);
        $this->assertSame(422, $result[0]);
    }

    public function test_validate_register_accepts_matching_cached_email_code(): void
    {
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', 'user@example.com'), 123456, 300);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email_code' => '123456',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_validate_register_uses_canonical_email_for_verification_code(): void
    {
        $email = "Jose\u{0301}@EXAMPLE.COM";
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', User::normalizeEmail($email)), 123456, 300);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => $email,
            'email_code' => '123456',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_register_handles_a_concurrent_duplicate_email_insert(): void
    {
        $email = 'race@example.com';
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), 123456, 300);

        // SG-04-R2-R1-R1 re-seam: creation now persists inside
        // UserService::createUserPersisted(), so the race is simulated
        // by committing the competing registration first; the guarded
        // creation then hits the email unique index at INSERT and the
        // service must surface the duplicate-email outcome, not a 500.
        User::forceCreate([
            'email' => $email,
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        [$success, $result] = $this->service->register($this->makeRequest([
            'email' => $email,
            'email_code' => '123456',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400201, $result[0]);
        $this->assertSame(1, User::byEmail($email)->count());
    }


    // --- B-06: Gmail alias check is scoped to gmail.com / googlemail.com ---

    public function test_b06_gmail_dot_alias_is_rejected(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@gmail.com',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
        $this->assertSame(__('Gmail alias is not supported'), $result[1]);
    }

    public function test_b06_gmail_plus_alias_is_rejected(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'user+tag@gmail.com',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
        $this->assertSame(__('Gmail alias is not supported'), $result[1]);
    }

    public function test_b06_googlemail_dot_alias_is_rejected(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@googlemail.com',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
    }

    public function test_b06_googlemail_plus_alias_is_rejected(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'user+tag@googlemail.com',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
    }

    public function test_b06_qq_dot_address_is_allowed(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@qq.com',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_b06_163_plus_address_is_allowed(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'user+tag@163.com',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_b06_gmail_clean_address_is_allowed(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'user@gmail.com',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_b06_gmail_dot_is_allowed_when_limit_disabled(): void
    {
        admin_setting(['email_gmail_limit_enable' => 0, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@gmail.com',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    public function test_b06_gmail_domain_match_is_case_insensitive(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@GMAIL.COM',
        ]));

        $this->assertFalse($success);
        $this->assertSame(400, $result[0]);
    }

    public function test_b06_gmail_subdomain_is_not_treated_as_gmail(): void
    {
        admin_setting(['email_gmail_limit_enable' => 1, 'email_verify' => 0]);

        [$success, $result] = $this->service->validateRegister($this->makeRequest([
            'email' => 'first.last@mail.gmail.com',
        ]));

        $this->assertTrue($success);
        $this->assertNull($result);
    }

    private function makeInviteCode(string $code, int $inviterId): InviteCode
    {
        $invite = new InviteCode();
        $invite->user_id = $inviterId;
        $invite->code = $code;
        $invite->status = InviteCode::STATUS_UNUSED;
        $invite->created_at = time();
        $invite->updated_at = time();
        $invite->save();
        return $invite;
    }

    private function makeInviter(): User
    {
        return User::forceCreate([
            'email' => 'inviter@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_register_consumes_invite_code_and_links_inviter(): void
    {
        admin_setting(['invite_force' => 1, 'invite_never_expire' => 0, 'email_verify' => 0]);
        $inviter = $this->makeInviter();
        $invite = $this->makeInviteCode('CODE-ONCE', $inviter->id);

        [$success, $user] = $this->service->register($this->makeRequest([
            'email' => 'invited@example.com',
            'invite_code' => 'CODE-ONCE',
        ]));

        $this->assertTrue($success);
        $this->assertSame($inviter->id, (int) $user->invite_user_id);
        $this->assertSame(InviteCode::STATUS_USED, (int) $invite->fresh()->status);
    }

    public function test_invite_code_can_only_be_claimed_once(): void
    {
        admin_setting(['invite_force' => 1, 'invite_never_expire' => 0, 'email_verify' => 0]);
        $inviter = $this->makeInviter();
        $this->makeInviteCode('CODE-RACE', $inviter->id);

        // First claim wins (this is the claim half of a registration).
        $this->assertSame($inviter->id, $this->service->handleInviteCode('CODE-RACE'));
        // A second, concurrent-style claim of the same code must lose:
        // the conditional UPDATE affects 0 rows once the code is USED.
        try {
            $second = $this->service->handleInviteCode('CODE-RACE');
            $this->fail('second claim should have thrown under invite_force');
        } catch (ApiException) {
            $this->assertSame(InviteCode::STATUS_USED, (int) InviteCode::where('code', 'CODE-RACE')->first()->status);
        }
    }

    public function test_two_registrations_with_the_same_code_only_the_first_succeeds(): void
    {
        admin_setting(['invite_force' => 1, 'invite_never_expire' => 0, 'email_verify' => 0]);
        $inviter = $this->makeInviter();
        $this->makeInviteCode('CODE-TWO-REG', $inviter->id);

        [$firstSuccess] = $this->service->register($this->makeRequest([
            'email' => 'first@example.com',
            'invite_code' => 'CODE-TWO-REG',
        ]));
        $this->assertTrue($firstSuccess);

        try {
            [$secondSuccess] = $this->service->register($this->makeRequest([
                'email' => 'second@example.com',
                'invite_code' => 'CODE-TWO-REG',
            ]));
            $this->assertFalse($secondSuccess);
        } catch (ApiException) {
            // invite_force rejects the second claim with an exception: also a loss.
        }
        $this->assertSame(1, User::byEmail('first@example.com')->count());
        $this->assertSame(0, User::byEmail('second@example.com')->count());
    }

    public function test_failed_registration_does_not_burn_the_invite_code(): void
    {
        admin_setting(['invite_force' => 1, 'invite_never_expire' => 0, 'email_verify' => 0]);
        $inviter = $this->makeInviter();
        $invite = $this->makeInviteCode('CODE-NOBURN', $inviter->id);

        // Password omitted: user creation throws (D-P1-12) AFTER the code
        // was claimed inside the transaction; the rollback must restore it.
        try {
            $this->service->register($this->makeRequest([
                'email' => 'noburn@example.com',
                'password' => null,
                'invite_code' => 'CODE-NOBURN',
            ]));
            $this->fail('registration without a password should have thrown');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(InviteCode::STATUS_UNUSED, (int) $invite->fresh()->status);
        $this->assertSame(0, User::byEmail('noburn@example.com')->count());

        // And the same code still works for a well-formed registration.
        [$success] = $this->service->register($this->makeRequest([
            'email' => 'noburn@example.com',
            'invite_code' => 'CODE-NOBURN',
        ]));
        $this->assertTrue($success);
        $this->assertSame(InviteCode::STATUS_USED, (int) $invite->fresh()->status);
    }

    private function makeRequest(array $overrides = []): Request
    {
        return Request::create('/api/v1/passport/auth/register', 'POST', array_merge([
            'email' => 'user@example.com',
            'password' => 'password123',
        ], $overrides));
    }
}
