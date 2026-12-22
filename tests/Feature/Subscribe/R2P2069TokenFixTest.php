<?php

namespace Tests\Feature\Subscribe;

use App\Models\User;
use App\Services\SubscriptionTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-069 (audit P-31, P2 singles): F-P-31-28 / F-P-31-29.
 */
class R2P2069TokenFixTest extends TestCase
{
    use RefreshDatabase;

    private function userWithToken(string $token): User
    {
        return User::forceCreate([
            'email' => 'p31tok-' . Str::uuid() . '@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => $token,
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'expired_at' => 0,
        ]);
    }

    // F-P-31-28: missing guard seed row = no lock held = fail closed.
    public function test_rotation_guard_refuses_when_seed_row_missing(): void
    {
        DB::table('suzu_token_rotation_guard')->where('id', 1)->delete();
        $ran = false;
        try {
            app(SubscriptionTokenService::class)->runGuarded(function () use (&$ran) {
                $ran = true;
                return 'ran';
            });
            $this->fail('missing rotation guard row must refuse (fail-closed)');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('suzu_token_rotation_guard', $e->getMessage());
        }
        $this->assertFalse($ran, 'callback must not run without the guard lock');
    }

    public function test_rotation_guard_runs_when_seed_row_present(): void
    {
        $token = app(SubscriptionTokenService::class)->issueInitialToken(fn () => 'p31-fresh-token-1');
        $this->assertSame('p31-fresh-token-1', $token);
    }

    // F-P-31-29: degenerate generator must give up after bounded attempts
    // instead of looping forever inside the guard lock. The generator
    // returns an occupied value 150 times, then a free one: the bounded
    // implementation throws at 100; an unbounded one would return the
    // free token at attempt 151.
    public function test_generate_unique_token_is_bounded(): void
    {
        $this->userWithToken('p31-taken-token');
        $calls = 0;
        $generator = function () use (&$calls) {
            $calls++;
            return $calls <= 150 ? 'p31-taken-token' : 'p31-free-token';
        };
        try {
            $token = app(SubscriptionTokenService::class)->issueInitialToken($generator);
            $this->fail('expected bounded generation to throw, got token ' . $token . ' after ' . $calls . ' calls');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unique subscription token', $e->getMessage());
        }
        $this->assertLessThanOrEqual(SubscriptionTokenService::TOKEN_GENERATION_MAX_ATTEMPTS, $calls);
    }
}
