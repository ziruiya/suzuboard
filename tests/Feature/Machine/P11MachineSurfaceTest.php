<?php

namespace Tests\Feature\Machine;

use App\Models\ServerMachine;
use App\Services\Machine\MachineNodeProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-P11 (F-P-24-6): the provisioner install command pins an
 * immutable installer commit and verifies its SHA-256 before running
 * it, instead of piping a mutable release tag into bash.
 */
class P11MachineSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_install_command_is_pinned_and_checksum_verified(): void
    {
        $machine = new ServerMachine();
        $machine->id = 7;
        $machine->token = 'machine-token-xyz';

        $command = MachineNodeProvisioner::installCommand($machine, 'https://panel.example.com');

        // DB-06 golden: the pinned commit + SHA-256 are asserted as
        // literals, not read back from the provisioner's own constants.
        $this->assertStringContainsString('ziruiya/xboard-node/9499a9b4ac3ff37a99dd443babba7ce8baebd47a/install.sh', $command);
        $this->assertStringContainsString('bba7ad372cd3a7955e7621ee1b1d49a8f5e29117641779762b832db342b29400', $command);
        $this->assertStringContainsString('sha256sum --check', $command);
        $this->assertStringNotContainsString('v1.13/install.sh', $command);
        // F-TP-09-26: EVERY install.sh reference in the command must
        // be the pinned commit — any other mutable ref (version tag,
        // branch, latest) fails, not only the one historical sample.
        preg_match_all('#/([^/\'"]+)/install\.sh#', $command, $refs);
        $this->assertNotEmpty($refs[1], 'the command must reference install.sh');
        foreach ($refs[1] as $ref) {
            $this->assertSame(MachineNodeProvisioner::INSTALLER_COMMIT, $ref, 'install.sh must be pinned to the immutable commit');
        }
        $this->assertStringNotContainsString('| sudo bash', $command);
    }

    public function test_get_token_endpoint_is_audited(): void
    {
        // DB-06 (was FIX-P11 source string match): call the real admin
        // endpoint and observe the audit log + the authorisation boundary.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'p11-admin']);
        \Illuminate\Support\Facades\Route::setRoutes(new \Illuminate\Routing\RouteCollection());
        (new \App\Providers\RouteServiceProvider($this->app))->map();
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();

        $machine = ServerMachine::create(['name' => 'p11-node', 'token' => 'machine-token-xyz', 'is_active' => true]);
        $admin = \App\Models\User::forceCreate([
            'email' => 'p11-admin@example.test', 'password' => bcrypt('test-password'),
            'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'token' => \Illuminate\Support\Str::random(32),
            'is_admin' => 1,
        ]);
        $plain = \App\Models\User::forceCreate([
            'email' => 'p11-user@example.test', 'password' => bcrypt('test-password'),
            'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'token' => \Illuminate\Support\Str::random(32),
            'is_admin' => 0,
        ]);

        // F-P-06-33 convergence: the standing getToken read is deleted;
        // the token is disclosed only by redeeming a single-use reveal
        // ticket, and the redemption is what is audit-logged now.
        $this->postJson('/api/v2/p11-admin/server/machine/getToken', ['id' => $machine->id])
            ->assertNotFound();

        \Illuminate\Support\Facades\DB::table('v2_settings')->updateOrInsert(
            ['name' => 'machine_reveal_admin_ids'], ['value' => (string) $admin->id]);
        \Illuminate\Support\Facades\Log::spy();
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $grant = $this->postJson('/api/v2/p11-admin/server/machine/revealToken', ['id' => $machine->id, 'confirm' => true])
            ->assertOk();
        $this->assertNull($grant->json('data.token'));
        $this->postJson('/api/v2/p11-admin/server/machine/redeemReveal', ['ticket' => $grant->json('data.reveal_ticket')])
            ->assertOk()
            ->assertJsonPath('data.token', 'machine-token-xyz');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->with('machine.token.revealed', \Mockery::on(
                fn ($ctx) => ($ctx['machine_id'] ?? null) === (int) $machine->id
                    && ($ctx['admin_id'] ?? null) === (int) $admin->id
                    && !str_contains(json_encode($ctx), 'machine-token-xyz')
            ))
            ->once();

        \Laravel\Sanctum\Sanctum::actingAs($plain);
        $this->postJson('/api/v2/p11-admin/server/machine/revealToken', ['id' => $machine->id, 'confirm' => true])
            ->assertForbidden();
    }
}
