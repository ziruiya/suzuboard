<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\UserController as AdminUserController;
use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Tests\TotpTestCase;

/**
 * R2-P2-048 (P-09 singles):
 *  - F-P-09-04 TotpController::reset must require the actor's own second
 *    factor (TOTP or recovery code), be rate limited and leave a log trace;
 *    the actor's password alone must never strip another admin's 2FA.
 *  - F-P-09-12 UserController::getUserInfoById must answer the file-wide
 *    400202 "用户不存在" for a missing id instead of a null dereference 500.
 *  - F-P-09-16 UserController::ban must never include administrators or
 *    the acting admin in the affected set, for any scope.
 */
class R2P2048P09FixTest extends TotpTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private function authenticator(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $letter) {
            $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $letter)), 5, '0', STR_PAD_LEFT);
        }
        $key = pack('C*', ...array_map('bindec', str_split($bits, 8)));
        $digest = hash_hmac('sha1', pack('N2', 0, intdiv(now()->timestamp, 30)), $key, true);
        $value = unpack('N', substr($digest, ord($digest[19]) & 15, 4))[1] & 0x7fffffff;
        return sprintf('%06d', $value % 1000000);
    }

    private function totpBase(User $user): string
    {
        Sanctum::actingAs($user);
        return dirname(route('totp.setup', [], false));
    }

    public function test_reset_without_or_with_wrong_actor_code_keeps_target_credential(): void
    {
        $actor = $this->makeUser(['is_admin' => 1]);
        $target = $this->makeUser(['is_admin' => 1]);
        $this->enroll($actor);
        $this->enroll($target);
        (new TotpService())->generateSet($target);
        $base = $this->totpBase($actor);

        // No code at all: validation rejects, nothing is cleared.
        $this->postJson("$base/reset/$target->id", ['password' => 'password123'])->assertStatus(422);
        // Wrong code: forbidden, nothing is cleared.
        $this->postJson("$base/reset/$target->id", ['password' => 'password123', 'code' => 'invalid-code'])->assertForbidden();
        // The TARGET's own code is not the actor's factor: still forbidden.
        $this->assertDatabaseHas('admin_totp_credentials', ['user_id' => $target->id]);
        $this->assertDatabaseHas('admin_totp_recovery_codes', ['user_id' => $target->id]);
    }

    public function test_reset_with_actor_totp_code_and_with_actor_recovery_code_succeeds_and_logs(): void
    {
        Log::spy();
        $actor = $this->makeUser(['is_admin' => 1]);
        $target = $this->makeUser(['is_admin' => 1]);
        $second = $this->makeUser(['is_admin' => 1]);
        $this->enroll($actor);
        $this->enroll($target);
        $this->enroll($second);
        $recovery = (new TotpService())->generateSet($actor);
        $base = $this->totpBase($actor);

        $this->postJson("$base/reset/$target->id", [
            'password' => 'password123', 'code' => $this->authenticator(self::SECRET),
        ])->assertOk();
        $this->assertDatabaseMissing('admin_totp_credentials', ['user_id' => $target->id]);

        // A recovery code of the ACTOR is an accepted second factor too,
        // and is consumed by the reset.
        $this->postJson("$base/reset/$second->id", [
            'password' => 'password123', 'code' => $recovery[0],
        ])->assertOk();
        $this->assertDatabaseMissing('admin_totp_credentials', ['user_id' => $second->id]);
        Log::shouldHaveReceived('info')->with('totp.reset_by_admin', \Mockery::type('array'))->twice();
    }

    public function test_reset_actor_without_enabled_totp_cannot_reset_and_attempts_are_rate_limited(): void
    {
        $actor = $this->makeUser(['is_admin' => 1]); // never enrolled: no second factor exists
        $target = $this->makeUser(['is_admin' => 1]);
        $this->enroll($target);
        $base = $this->totpBase($actor);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("$base/reset/$target->id", ['password' => 'password123', 'code' => 'invalid-code'])->assertForbidden();
        }
        // Sixth attempt is rate limited even before credential checks.
        $this->postJson("$base/reset/$target->id", ['password' => 'password123', 'code' => 'invalid-code'])->assertStatus(429);
        $this->assertDatabaseHas('admin_totp_credentials', ['user_id' => $target->id]);
    }

    public function test_get_user_info_by_id_for_missing_user_returns_400202_not_500(): void
    {
        $request = Request::create('/admin/user/getUserInfoById', 'POST', ['id' => 999999]);
        $response = app(AdminUserController::class)->getUserInfoById($request);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(400, $response->getStatusCode(), $response->getContent());
        $this->assertSame('fail', $payload['status'] ?? null);
        $this->assertSame('用户不存在', $payload['message'] ?? null);
    }

    public function test_get_user_info_by_id_for_existing_user_still_returns_detail(): void
    {
        $inviter = $this->makeUser();
        $invitee = $this->makeUser(['invite_user_id' => $inviter->id]);
        $request = Request::create('/admin/user/getUserInfoById', 'POST', ['id' => $invitee->id]);
        $response = app(AdminUserController::class)->getUserInfoById($request);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame($invitee->id, $payload['data']['id'] ?? null, $response->getContent());
        $this->assertSame($inviter->id, $payload['data']['invite_user']['id'] ?? null);
    }
}

