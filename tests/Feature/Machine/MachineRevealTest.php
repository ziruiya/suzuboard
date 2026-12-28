<?php

namespace Tests\Feature\Machine;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * F-P-06-33 (wave7 T2B + convergence batch): machine credentials are
 * disclosed ONLY through the reveal channel —
 *  - an independent permission bit (machine_reveal_admin_ids allowlist,
 *    MachineRevealGate) on top of the admin guard (condition 4);
 *  - grant endpoints (POST + confirm=true) issue a single-use,
 *    60-second reveal ticket and never return plaintext (condition 4,
 *    short-TTL taken at the strictest in-repo value);
 *  - redeemReveal produces the plaintext exactly once, bound to the
 *    issuing admin, audit-logged at grant and at redemption;
 *  - save() / resetToken() carry only a ticket, never plaintext
 *    (condition 5);
 *  - the legacy getToken / installCommand reads are deleted
 *    (condition 2).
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

    private function allowReveal(User ...$admins): void
    {
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'machine_reveal_admin_ids'],
            ['value' => implode(',', array_map(fn (User $u) => (string) $u->id, $admins))]
        );
    }

    private function grant(User $admin, string $suffix, int $machineId): string
    {
        Sanctum::actingAs($admin);
        $response = $this->postJson($this->uriBySuffix($suffix), ['id' => $machineId, 'confirm' => true]);
        $response->assertOk();
        $ticket = $response->json('data.reveal_ticket');
        $this->assertIsString($ticket);
        $this->assertSame(60, $response->json('data.expires_in'));
        return $ticket;
    }

    public function test_grant_requires_confirm_and_returns_ticket_not_plaintext(): void
    {
        $admin = $this->makeAdmin();
        $this->allowReveal($admin);
        Sanctum::actingAs($admin);
        $url = $this->uriBySuffix('server/machine/revealToken');

        $this->postJson($url, ['id' => $this->vipMachine->id])->assertStatus(422);

        Log::spy();
        $response = $this->postJson($url, ['id' => $this->vipMachine->id, 'confirm' => true]);
        $response->assertOk();
        $this->assertSame(60, $response->json('data.expires_in'));
        $this->assertStringNotContainsString($this->vipMachine->token, $response->getContent());
        Log::shouldHaveReceived('info')->with('machine.reveal.granted', \Mockery::type('array'));
    }

    public function test_redeem_returns_token_exactly_once_and_is_audited(): void
    {
        $admin = $this->makeAdmin();
        $this->allowReveal($admin);
        $ticket = $this->grant($admin, 'server/machine/revealToken', $this->vipMachine->id);

        Log::spy();
        $redeemUrl = $this->uriBySuffix('server/machine/redeemReveal');
        $response = $this->postJson($redeemUrl, ['ticket' => $ticket]);
        $response->assertOk();
        $this->assertSame($this->vipMachine->token, $response->json('data.token'));
        Log::shouldHaveReceived('info')->with('machine.token.revealed', \Mockery::type('array'));

        // Single use: a second redemption of the same ticket is gone.
        $this->postJson($redeemUrl, ['ticket' => $ticket])->assertStatus(410);
    }

    public function test_redeem_install_command_embeds_token_and_is_audited(): void
    {
        $admin = $this->makeAdmin();
        $this->allowReveal($admin);
        $ticket = $this->grant($admin, 'server/machine/revealInstallCommand', $this->vipMachine->id);

        Log::spy();
        $response = $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket]);
        $response->assertOk();
        $this->assertStringContainsString($this->vipMachine->token, $response->json('data.command'));
        Log::shouldHaveReceived('info')->with('machine.install_command.revealed', \Mockery::type('array'));
    }

    public function test_ticket_is_bound_to_issuing_admin_and_expires(): void
    {
        $issuer = $this->makeAdmin();
        $other = $this->makeAdmin();
        $this->allowReveal($issuer, $other);
        $ticket = $this->grant($issuer, 'server/machine/revealToken', $this->vipMachine->id);

        // A different (even allowlisted) admin cannot redeem it.
        Sanctum::actingAs($other);
        $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket])
            ->assertStatus(410);

        // After the 60-second TTL the ticket is gone for the issuer too.
        $ticket2 = $this->grant($issuer, 'server/machine/revealToken', $this->vipMachine->id);
        $this->travel(61)->seconds();
        Sanctum::actingAs($issuer);
        $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket2])
            ->assertStatus(410);
    }

    public function test_reveal_gate_rejects_admin_without_permission_bit(): void
    {
        $admin = $this->makeAdmin();
        // No allowlist seeded at all: fail-closed for every admin.
        Sanctum::actingAs($admin);
        $this->postJson($this->uriBySuffix('server/machine/revealToken'), ['id' => $this->vipMachine->id, 'confirm' => true])
            ->assertForbidden();
        $this->postJson($this->uriBySuffix('server/machine/revealInstallCommand'), ['id' => $this->vipMachine->id, 'confirm' => true])
            ->assertForbidden();
        $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => 'whatever'])
            ->assertForbidden();

        // Allowlist naming someone else does not help this admin.
        $this->allowReveal($this->makeAdmin());
        $this->postJson($this->uriBySuffix('server/machine/revealToken'), ['id' => $this->vipMachine->id, 'confirm' => true])
            ->assertForbidden();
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
        $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => 'whatever'])->assertForbidden();
    }

    public function test_legacy_credential_reads_are_deleted(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('server/machine/getToken', $route->uri());
            $this->assertStringNotContainsString('server/machine/installCommand', $route->uri());
        }
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);
        $base = dirname($this->uriBySuffix('server/machine/revealToken'));
        $this->postJson($base . '/getToken', ['id' => $this->vipMachine->id])->assertNotFound();
        $this->postJson($base . '/installCommand', ['id' => $this->vipMachine->id])->assertNotFound();
    }

    public function test_save_create_returns_ticket_and_redeem_displays_once(): void
    {
        $admin = $this->makeAdmin();
        $this->allowReveal($admin);
        Sanctum::actingAs($admin);

        $saveUrl = dirname($this->uriBySuffix('server/machine/revealToken')) . '/save';
        $response = $this->postJson($saveUrl, ['name' => 'Reveal Created']);
        $response->assertOk();
        $this->assertNull($response->json('data.token'));
        $this->assertNull($response->json('data.install_command'));
        $ticket = $response->json('data.reveal_ticket');
        $this->assertIsString($ticket);

        $redeemed = $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket]);
        $redeemed->assertOk();
        $machine = \App\Models\ServerMachine::findOrFail($response->json('data.id'));
        $this->assertSame($machine->token, $redeemed->json('data.token'));
        $this->assertStringContainsString($machine->token, $redeemed->json('data.install_command'));
        // One-time: the creation display cannot be re-read.
        $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket])->assertStatus(410);
    }

    public function test_reset_token_returns_ticket_and_redeem_shows_new_token(): void
    {
        $admin = $this->makeAdmin();
        $this->allowReveal($admin);
        Sanctum::actingAs($admin);
        $oldToken = $this->vipMachine->token;

        $resetUrl = dirname($this->uriBySuffix('server/machine/revealToken')) . '/resetToken';
        $response = $this->postJson($resetUrl, ['id' => $this->vipMachine->id]);
        $response->assertOk();
        $this->assertNull($response->json('data.token'));
        $ticket = $response->json('data.reveal_ticket');
        $this->assertIsString($ticket);

        $redeemed = $this->postJson($this->uriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket]);
        $redeemed->assertOk();
        $newToken = $this->vipMachine->fresh()->token;
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($newToken, $redeemed->json('data.token'));
    }
}
