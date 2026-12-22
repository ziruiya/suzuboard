<?php

namespace Tests\Feature\Passport;

use App\Models\User;
use App\Services\Auth\MailLinkService;
use App\Services\Auth\TotpService;
use App\Utils\CacheKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TotpTestCase;

class AdminTotpLoginTest extends TotpTestCase
{
    private function login(User $user)
    {
        return $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->assertOk();
    }

    private function challenge(User $user): string
    {
        $response = $this->login($user)->assertJsonPath('data.totp_required', true)
            ->assertJsonMissingPath('data.token')->assertJsonMissingPath('data.auth_data');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $response->json('data.totp_challenge'));
        return $response->json('data.totp_challenge');
    }

    private function submit(string $token, string $code)
    {
        return $this->postJson('/api/v1/passport/auth/loginTotp', ['totp_challenge' => $token, 'code' => $code]);
    }

    public function test_gate_only_for_enrolled_admins(): void
    {
        $regular = $this->makeUser(['is_admin' => 0]);
        $this->enroll($regular);
        foreach ([$regular, $this->makeUser()] as $user) {
            $this->login($user)->assertJsonStructure(['data' => ['auth_data', 'token', 'is_admin']])
                ->assertJsonMissingPath('data.totp_required');
        }
    }

    public function test_password_challenge_is_single_use(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(1234567890));
        $user = $this->makeUser();
        $this->enroll($user);
        $token = $this->challenge($user);
        $this->submit($token, '999999')->assertStatus(400)->assertJsonMissingPath('data.auth_data');
        $this->assertSame(0, $user->tokens()->count());
        $this->submit($token, '005924')->assertOk()->assertJsonStructure(['data' => ['token', 'auth_data']]);
        $this->submit($token, '005924')->assertStatus(400);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_attempt_limit_and_absolute_expiry(): void
    {
        $user = $this->makeUser();
        $this->enroll($user);
        $token = $this->challenge($user);
        for ($i = 0; $i < 5; $i++) {
            $this->submit($token, 'bad')->assertStatus(400);
        }
        $this->submit($token, 'bad')->assertStatus(429);
        $this->submit($token, 'bad')->assertStatus(400);
        $token = $this->challenge($user);
        $this->travel(290)->seconds();
        $this->submit($token, 'bad')->assertStatus(400);
        $this->travel(11)->seconds();
        // Expiry is proven at the endpoint, not via a literal cache
        // key: if the implementation renamed its key prefix, an
        // assertNull on a Cache::get of the literal key would be
        // vacuously true even for a live challenge. Even the correct
        // code must now be refused and no session may be issued.
        $code = (new TotpService())->generateSet($user)[0];
        $this->submit($token, $code)->assertStatus(400)->assertJsonMissingPath('data.auth_data');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_recovery_cannot_be_reused_across_challenges(): void
    {
        $user = $this->makeUser();
        $this->enroll($user);
        $code = (new TotpService())->generateSet($user)[0];
        $this->submit($this->challenge($user), $code)->assertOk()->assertJsonStructure(['data' => ['auth_data']]);
        $this->submit($this->challenge($user), $code)->assertStatus(400);
    }

    public function test_revoked_auth_version_invalidates_challenge(): void
    {
        $user = $this->makeUser();
        $this->enroll($user);
        $token = $this->challenge($user);
        $code = (new TotpService())->generateSet($user)[0];
        $user->increment('auth_version');
        $this->submit($token, $code)->assertStatus(400);
        $this->assertSame(0, $user->tokens()->count());
        // The challenge is dead, not merely failing once: resubmitting
        // it is refused at the endpoint as well. (Asserted via the
        // endpoint rather than a literal cache key, whose assertNull
        // would stay vacuously true if the key prefix ever changed.)
        $this->submit($token, $code)->assertStatus(400);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_mail_redeem_also_requires_second_factor(): void
    {
        $user = $this->makeUser();
        $this->enroll($user);
        Cache::put(CacheKey::get('TEMP_TOKEN', 'mailtest'), MailLinkService::ticketPayload($user, null), 300);
        $token = $this->getJson('/api/v2/passport/auth/token2Login?verify=mailtest')->assertOk()
            ->assertJsonMissingPath('data.auth_data')->assertJsonPath('data.totp_required', true)
            ->json('data.totp_challenge');
        $this->submit($token, (new TotpService())->generateSet($user)[0])->assertOk();
    }
}
