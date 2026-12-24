<?php

namespace Tests\Unit\Services\Auth;

use App\Http\Controllers\V1\Passport\CommController;
use App\Http\Requests\Passport\AuthRegister;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmailIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_email_normalization_handles_unicode_and_international_domains(): void
    {
        $expected = 'josé@xn--fsqu00a.xn--fiqs8s';

        $this->assertSame($expected, User::normalizeEmail('JOSÉ@例子.中国'));
        $this->assertSame($expected, User::normalizeEmail("Jose\u{0301}@XN--FSQU00A.XN--FIQS8S"));
        $this->assertSame('δοκιμή@example.com', User::normalizeEmail('ΔΟΚΙΜΉ@EXAMPLE.COM'));
    }

    public function test_email_normalization_does_not_remove_accents(): void
    {
        $this->assertSame('jose@example.com', User::normalizeEmail('jose@example.com'));
        $this->assertSame('josé@example.com', User::normalizeEmail('josé@example.com'));
    }

    public function test_generated_user_without_password_is_rejected(): void
    {
        // D-P1-12: createUser must not default the password to the
        // (publicly known) email address any more.
        // F-TP-26-03: the rejection must be side-effect free - no user
        // row may be persisted on the way to the exception.
        try {
            app(UserService::class)->createUser([
                'email' => 'Admin@EXAMPLE.COM',
            ]);
            $this->fail('Expected createUser without a password to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, User::count());
        $this->assertNull(User::byEmail('admin@example.com')->first());
    }

    public function test_system_generated_user_gets_an_unknown_random_placeholder_password(): void
    {
        $user = app(UserService::class)->createUser([
            'email' => 'Admin@EXAMPLE.COM',
            'system_generated' => true,
        ]);

        $this->assertSame('admin@example.com', $user->email);
        $this->assertTrue($user->passwordWasPlaceholder);
        $this->assertFalse(Hash::check($user->email, $user->password));
    }

    public function test_form_request_normalizes_email_before_validation(): void
    {
        $request = AuthRegister::create('/register', 'POST', [
            'email' => 'José@例子.中国',
            'password' => 'password123',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $this->assertSame('josé@xn--fsqu00a.xn--fiqs8s', $request->input('email'));
    }

    public function test_admin_user_generation_validates_the_normalized_email_length(): void
    {
        $request = UserGenerate::create('/admin/user/generate', 'POST', [
            'email_prefix' => 'Admin',
            'email_suffix' => '例子.中国',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $tooLong = UserGenerate::create('/admin/user/generate', 'POST', [
            'email_prefix' => 'Admin',
            'email_suffix' => str_repeat('例', 20) . '.' . str_repeat('例', 20) . '.' . str_repeat('例', 20),
        ]);
        $tooLong->setContainer(app())->setRedirector(app('redirect'));

        try {
            $tooLong->validateResolved();
            $this->fail('Expected an oversized normalized admin email to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email_suffix', $exception->errors());
        }
    }

    public function test_request_validation_checks_the_normalized_email_length(): void
    {
        $email = 'a@' . str_repeat('例', 20) . '.' . str_repeat('例', 20) . '.' . str_repeat('例', 20);
        $this->assertSame(64, mb_strlen($email, 'UTF-8'));
        $this->assertGreaterThan(64, mb_strlen(User::normalizeEmail($email), 'UTF-8'));

        $request = AuthRegister::create('/register', 'POST', [
            'email' => $email,
            'password' => 'password123',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));

        try {
            $request->validateResolved();
            $this->fail('Expected the normalized email length to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
    }

    public function test_email_whitelist_matches_unicode_and_punycode_domains(): void
    {
        $this->assertTrue(Helper::emailSuffixVerify('user@例子.中国', ['XN--FSQU00A.XN--FIQS8S']));
        $this->assertTrue(Helper::emailSuffixVerify('user@xn--fsqu00a.xn--fiqs8s', ['例子.中国']));
        $this->assertFalse(Helper::emailSuffixVerify('user@example.com', ['例子.中国']));
    }

    public function test_database_unique_index_distinguishes_different_email_identities(): void
    {
        $plain = $this->createUser('Jose@example.com');
        $accented = $this->createUser('José@example.com');

        $this->assertNotSame($plain->id, $accented->id);
        $this->assertSame('jose@example.com', $plain->email);
        $this->assertSame('josé@example.com', $accented->email);
    }

    public function test_database_unique_index_rejects_equivalent_unicode_email_identities(): void
    {
        $original = $this->createUser('José@example.com');

        // F-TP-26-04: the rejection must leave exactly the original
        // user, with its stored email untouched.
        try {
            $this->createUser("Jose\u{0301}@EXAMPLE.COM");
            $this->fail('Expected the unique index to reject the equivalent email.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, User::count());
        $this->assertSame('josé@example.com', $original->fresh()->email);
    }

    public function test_email_lookup_uses_the_same_normalization_as_storage(): void
    {
        $user = $this->createUser('José@例子.中国');

        $found = User::byEmail("JOSE\u{0301}@XN--FSQU00A.XN--FIQS8S")->first();

        $this->assertNotNull($found);
        $this->assertSame($user->id, $found->id);
    }

    public function test_login_accepts_equivalent_unicode_email_representation(): void
    {
        admin_setting('password_limit_enable', 0);
        $user = $this->createUser('José@example.com', 'old-password');

        [$success, $result] = app(LoginService::class)->login(
            "JOSE\u{0301}@EXAMPLE.COM",
            'old-password'
        );

        $this->assertTrue($success);
        $this->assertSame($user->id, $result->id);
    }

    public function test_mail_link_rate_limit_uses_canonical_email_identity(): void
    {
        admin_setting(['login_with_mail_link_enable' => 1]);
        Queue::fake();
        $this->createUser('José@example.com');

        $service = app(MailLinkService::class);
        [$success] = $service->handleMailLink("JOSE\u{0301}@EXAMPLE.COM");
        [$secondSuccess, $result] = $service->handleMailLink('josé@example.com');

        $this->assertTrue($success);
        $this->assertFalse($secondSuccess);
        $this->assertSame(429, $result[0]);
        $this->assertNotNull(Cache::get(CacheKey::get(
            'LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP',
            User::normalizeEmail('José@example.com')
        )));
    }

    public function test_email_verification_uses_canonical_cache_identity(): void
    {
        admin_setting([
            'captcha_enable' => 0,
            'email_whitelist_enable' => 0,
        ]);
        Queue::fake();

        $request = CommSendEmailVerify::create('/api/v1/passport/comm/sendEmailVerify', 'POST', [
            'email' => "JOSE\u{0301}@EXAMPLE.COM",
        ]);

        app(CommController::class)->sendEmailVerify($request);

        $identity = User::normalizeEmail('José@example.com');
        $this->assertNotNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $identity)));
        $this->assertNotNull(Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $identity)));
    }

    public function test_migration_normalizes_existing_email_values(): void
    {
        $user = $this->createUser('legacy@example.com');
        \Illuminate\Support\Facades\DB::table('v2_user')
            ->where('id', $user->id)
            ->update(['email' => 'Legacy@EXAMPLE.COM']);

        $migration = require base_path('database/migrations/2026_11_02_000001_normalize_user_email_identity.php');
        $migration->up();

        $this->assertDatabaseHas('v2_user', [
            'id' => $user->id,
            'email' => 'legacy@example.com',
        ]);
    }

    public function test_migration_refuses_to_merge_existing_email_collisions(): void
    {
        $first = $this->createUser('first@example.com');
        $second = $this->createUser('second@example.com');

        \Illuminate\Support\Facades\DB::table('v2_user')->where('id', $first->id)
            ->update(['email' => 'José@example.com']);
        \Illuminate\Support\Facades\DB::table('v2_user')->where('id', $second->id)
            ->update(['email' => "Jose\u{0301}@example.com"]);

        $migration = require base_path('database/migrations/2026_11_02_000001_normalize_user_email_identity.php');

        // F-TP-26-05: "refuses to merge" must be atomic - after the
        // failed migration both rows keep their exact pre-migration
        // values (no partial rewrite of the first row).
        try {
            $migration->up();
            $this->fail('Expected the migration to refuse merging collisions.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $emails = \Illuminate\Support\Facades\DB::table('v2_user')
            ->whereIn('id', [$first->id, $second->id])
            ->orderBy('id')
            ->pluck('email')
            ->all();
        $this->assertSame(['José@example.com', "Jose\u{0301}@example.com"], $emails);
    }

    private function createUser(string $email, string $password = 'password123'): User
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
