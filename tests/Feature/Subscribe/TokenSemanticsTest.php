<?php

namespace Tests\Feature\Subscribe;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TokenSemanticsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->user = User::forceCreate([
            'email' => 'rotation@example.test', 'password' => bcrypt('secret'),
            'uuid' => Str::uuid()->toString(), 'token' => bin2hex(random_bytes(16)),
            'transfer_enable' => 1024, 'expired_at' => time() + 864000,
            'u' => 0, 'd' => 0, 'banned' => 0,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function pull(string $token, int $status): void
    {
        $this->get(route('client.subscribe', ['token' => $token]) . '?flag=clash')->assertStatus($status);
    }

    private function rotate(string $mode): string
    {
        Sanctum::actingAs($this->user->fresh());
        $response = $this->postJson('/api/v1/user/resetSecurity', ['password' => 'secret', 'mode' => $mode])
            ->assertOk()->assertJsonStructure(['data' => ['subscribe_url', 'client_update_notice']]);
        $this->assertStringContainsString($mode === 'grace' ? '7 天' : '已立即失效', $response->json('data.client_update_notice'));
        return $this->user->fresh()->token;
    }

    public function test_password_required_before_secure_rotation(): void
    {
        $old = $this->user->token;
        foreach ([[], ['password' => 'wrong']] as $input) {
            $this->postJson('/api/v1/user/resetSecurity', $input)->assertStatus(422);
            $this->assertSame($old, $this->user->fresh()->token);
        }
        $new = $this->rotate('secure');
        $this->pull($old, 403);
        $this->pull($new, 200);
    }

    public function test_failed_password_attempt_rotates_nothing(): void
    {
        // Put the account in a grace state first, so there is a live
        // prev_token whose non-rotation is observable, not just null.
        $old = $this->user->token;
        $this->rotate('grace');
        $before = $this->user->fresh();
        // Merged storage form (R-19): the prev token is kept only as
        // its sha256 hash (prev_token_hash), never in plaintext.
        $this->assertSame(hash('sha256', $old), $before->prev_token_hash);
        $this->assertNotNull($before->prev_token_expires_at);

        foreach ([[], ['password' => 'wrong']] as $input) {
            $this->postJson('/api/v1/user/resetSecurity', $input)->assertStatus(422);
            $after = $this->user->fresh();
            $this->assertSame($before->token, $after->token);
            $this->assertSame($before->uuid, $after->uuid);
            $this->assertSame($before->prev_token_hash, $after->prev_token_hash);
            $this->assertSame(
                $before->prev_token_expires_at,
                $after->prev_token_expires_at
            );
        }

        // The untouched prev credential still pulls.
        $this->pull($old, 200);
    }

    public function test_previous_expires(): void
    {
        $old = $this->user->token;
        $this->rotate('grace');
        $this->pull($old, 200);
        $this->user->fresh()->forceFill(['prev_token_expires_at' => time() - 1])->save();
        $this->pull($old, 403);
    }

    public function test_ban_blocks_both_and_unban_cannot_restore_revoked_previous(): void
    {
        $old = $this->user->token;
        $new = $this->rotate('grace');
        $this->user->fresh()->forceFill(['banned' => 1])->save();
        $this->pull($old, 403);
        $this->pull($new, 403);
        app(\App\Services\SubscriptionTokenService::class)->revokePrev($this->user->fresh(), 'admin', 1);
        $this->user->fresh()->forceFill(['banned' => 0])->save();
        $this->pull($new, 200);
        $this->pull($old, 403);
    }

    public function test_revocation_before_ban_survives_unban(): void
    {
        $old = $this->user->token;
        $new = $this->rotate('grace');
        $this->postJson('/api/v1/user/revokePrevToken')->assertOk()->assertJsonPath('data.revoked', true);
        foreach ([1, 0] as $ban) {
            $this->user->fresh()->forceFill(['banned' => $ban])->save();
            $this->pull($old, 403);
        }
        $this->pull($new, 200);
    }
}
