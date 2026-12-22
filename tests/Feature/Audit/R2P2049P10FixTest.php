<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Http\Middleware\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F-P-10-22 (R2-P2-049): the Staff middleware verified only is_staff from
 * AuthService::decryptAuthData() and never checked banned, so a banned
 * staff account kept access on staff-guarded routes. decryptAuthData()
 * does not return a banned key, so the middleware now reads the flag
 * from the user record at the consumption point (SB-TA-014), mirroring
 * the User.php / Admin.php ban checks.
 */
class R2P2049P10FixTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'staff-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function runStaffMiddleware(?string $authorization): mixed
    {
        $request = Request::create('/', 'GET');
        if ($authorization !== null) {
            $request->headers->set('authorization', $authorization);
        }

        return (new Staff())->handle($request, fn () => response('OK', 200));
    }

    private function bearerFor(User $user): string
    {
        return 'Bearer ' . $user->createToken('staff-test')->plainTextToken;
    }

    public function test_unbanned_staff_passes(): void
    {
        $staff = $this->makeUser(['is_staff' => 1]);

        $response = $this->runStaffMiddleware($this->bearerFor($staff));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_banned_staff_with_pre_ban_token_is_rejected(): void
    {
        $staff = $this->makeUser(['is_staff' => 1]);
        $bearer = $this->bearerFor($staff);

        // Ban lands after the token was issued.
        $staff->forceFill(['banned' => 1])->save();

        try {
            $this->runStaffMiddleware($bearer);
            $this->fail('a banned staff account must be rejected by the Staff middleware');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame('账号已被封禁', $e->getMessage());
        }
    }

    public function test_non_staff_is_still_rejected(): void
    {
        $plain = $this->makeUser(['is_staff' => 0]);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->runStaffMiddleware($this->bearerFor($plain));
    }

    public function test_missing_credentials_are_still_rejected(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->runStaffMiddleware(null);
    }
}
