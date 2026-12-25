<?php

namespace Tests\Feature\Machine;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * F-P-06-33 (wave7 T2B): dedicated audited reveal endpoints for the
 * machine token and the install command (which embeds the token).
 * Disclosure requires POST + confirm=true and is audit-logged; the
 * legacy GET endpoints stay until the admin SPA switches over.
 */
class MachineRevealTest extends MachineTestCase
{
    private function uriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route *{$suffix} is not registered");
    }

    private function makeAdmin(): User
    {
        return User::forceCreate([
            'email' => 'reveal-' . Str::random(8) . '@example.com',
            'password' => bcrypt(bin2hex(random_bytes(8))),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 1, 'is_staff' => 0,
            'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function test_reveal_token_requires_confirm_and_is_audited(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $url = $this->uriBySuffix('server/machine/revealToken');

        $this->postJson($url, ['id' => $this->vipMachine->id])->assertStatus(422);

        Log::spy();
        $response = $this->postJson($url, ['id' => $this->vipMachine->id, 'confirm' => true]);
        $response->assertOk();
        $this->assertSame($this->vipMachine->token, $response->json('data.token'));
        Log::shouldHaveReceived('info')->with('machine.token.revealed', \Mockery::type('array'));
    }

    public function test_reveal_install_command_requires_confirm_and_embeds_token(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $url = $this->uriBySuffix('server/machine/revealInstallCommand');

        $this->postJson($url, ['id' => $this->vipMachine->id])->assertStatus(422);

        Log::spy();
        $response = $this->postJson($url, ['id' => $this->vipMachine->id, 'confirm' => true]);
        $response->assertOk();
        $this->assertStringContainsString($this->vipMachine->token, $response->json('data.command'));
        Log::shouldHaveReceived('info')->with('machine.install_command.revealed', \Mockery::type('array'));
    }

    public function test_reveal_endpoints_reject_non_admin(): void
    {
        $user = User::forceCreate([
            'email' => 'plain-' . Str::random(8) . '@example.com',
            'password' => bcrypt(bin2hex(random_bytes(8))),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        Sanctum::actingAs($user);
        $this->postJson($this->uriBySuffix('server/machine/revealToken'), ['id' => $this->vipMachine->id, 'confirm' => true])->assertForbidden();
        $this->postJson($this->uriBySuffix('server/machine/revealInstallCommand'), ['id' => $this->vipMachine->id, 'confirm' => true])->assertForbidden();
    }
}
