<?php

namespace Tests\Feature\Audit;

use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R2-P3-055 (P-11 singles):
 *  - F-P-11-46: server/machine getToken & installCommand (credential-
 *    bearing responses) are POST-only, like resetToken, and the
 *    install-command retrieval is audit-logged like getToken.
 *  - F-P-11-47: the commented-out Update route group is removed from
 *    AdminRoute (dead code).
 *  - F-P-11-48: AutohealRoute no longer imports the unused
 *    AutohealIngestController; it still registers no routes (the
 *    2026-12-10 stop and 2026-12-21 adjudication record stay in-code).
 */
class R2P3055P11RoutesTest extends TestCase
{
    use RefreshDatabase;

    private function routeBySuffix(string $suffix): ?\Illuminate\Routing\Route
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v2/') && str_ends_with($route->uri(), $suffix)) {
                return $route;
            }
        }
        return null;
    }

    private function adminUriBySuffix(string $suffix): string
    {
        $route = $this->routeBySuffix($suffix);
        $this->assertNotNull($route, "route *{$suffix} is not registered");
        return '/' . $route->uri();
    }

    private function adminActing(): User
    {
        $admin = User::forceCreate([
            'email' => 'r2p3055-admin@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'is_admin' => 1,
        ]);
        Sanctum::actingAs($admin);
        return $admin;
    }

    private function machineRow(int $id): ServerMachine
    {
        return ServerMachine::forceCreate([
            'id' => $id, 'name' => 'r2p3055-m-' . $id, 'role' => 'landing',
            'is_active' => 1, 'token' => 'machine-token-' . $id . '-secret',
        ]);
    }

    // F-P-11-46 ------------------------------------------------------

    public function test_machine_credential_routes_are_post_only(): void
    {
        // F-P-06-33 convergence: the standing credential reads this batch
        // made POST-only are now DELETED; disclosure goes through the
        // reveal channel (grant + single-use redeem), POST-only as well.
        $this->assertNull($this->routeBySuffix('server/machine/getToken'), 'getToken must be deleted');
        $this->assertNull($this->routeBySuffix('server/machine/installCommand'), 'installCommand must be deleted');
        foreach (['server/machine/revealToken', 'server/machine/revealInstallCommand', 'server/machine/redeemReveal'] as $suffix) {
            $route = $this->routeBySuffix($suffix);
            $this->assertNotNull($route, "route *{$suffix} missing");
            $this->assertContains('POST', $route->methods(), "{$suffix} must accept POST");
            $this->assertNotContains('GET', $route->methods(), "{$suffix} must not accept GET");
        }
        // resetToken was already POST in the baseline; pin it with the set.
        $reset = $this->routeBySuffix('server/machine/resetToken');
        $this->assertNotNull($reset);
        $this->assertContains('POST', $reset->methods());
    }

    public function test_get_on_machine_credential_routes_is_405_and_post_works(): void
    {
        $admin = $this->adminActing();
        $machine = $this->machineRow(55);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'machine_reveal_admin_ids'], ['value' => (string) $admin->id]);

        $this->call('GET', $this->adminUriBySuffix('server/machine/revealToken'), ['id' => $machine->id])
            ->assertStatus(405);
        $this->call('GET', $this->adminUriBySuffix('server/machine/revealInstallCommand'), ['id' => $machine->id])
            ->assertStatus(405);

        // The grant returns a single-use ticket, never the token itself.
        $grant = $this->postJson($this->adminUriBySuffix('server/machine/revealToken'), ['id' => $machine->id, 'confirm' => true])
            ->assertOk();
        $this->assertNull($grant->json('data.token'));
        $ticket = $grant->json('data.reveal_ticket');
        $this->assertIsString($ticket);
        $this->postJson($this->adminUriBySuffix('server/machine/redeemReveal'), ['ticket' => $ticket])
            ->assertOk()
            ->assertJsonPath('data.token', 'machine-token-55-secret');
    }

    public function test_install_command_post_works_and_is_audit_logged(): void
    {
        $admin = $this->adminActing();
        $machine = $this->machineRow(56);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'machine_reveal_admin_ids'], ['value' => (string) $admin->id]);

        $grant = $this->postJson($this->adminUriBySuffix('server/machine/revealInstallCommand'), ['id' => $machine->id, 'confirm' => true])
            ->assertOk();
        Log::spy();
        $this->postJson($this->adminUriBySuffix('server/machine/redeemReveal'), ['ticket' => $grant->json('data.reveal_ticket')])
            ->assertOk()
            ->assertJsonStructure(['data' => ['command']]);
        Log::shouldHaveReceived('info')
            ->with('machine.install_command.revealed', \Mockery::on(
                fn ($ctx) => ($ctx['machine_id'] ?? null) === 56 && array_key_exists('admin_id', $ctx)
            ))
            ->once();
    }

    public function test_install_command_retrieval_audit_is_in_source(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/V2/Admin/Server/MachineController.php'));
        $this->assertStringContainsString("'machine.install_command.revealed'", $source);
        $this->assertStringContainsString("'machine.token.revealed'", $source);
        $this->assertStringNotContainsString('function getToken', $source);
        $this->assertStringNotContainsString('function installCommand', $source);
    }

    // F-P-11-47 ------------------------------------------------------

    public function test_commented_update_route_group_is_removed(): void
    {
        $source = file_get_contents(app_path('Http/Routes/V2/AdminRoute.php'));
        $this->assertStringNotContainsString('checkUpdate', $source);
        $this->assertStringNotContainsString('executeUpdate', $source);
        $this->assertStringNotContainsString("//     'prefix' => 'update'", $source);
        // No live update route may appear either (feature stays disabled).
        $this->assertNull($this->routeBySuffix('/update/check'));
        $this->assertNull($this->routeBySuffix('/update/execute'));
    }

    // F-P-11-48 ------------------------------------------------------

    public function test_autoheal_route_has_no_dead_import_and_registers_nothing(): void
    {
        $source = file_get_contents(app_path('Http/Routes/V2/AutohealRoute.php'));
        $this->assertStringNotContainsString(
            'use App\Http\Controllers\V2\Diagnostics\AutohealIngestController;',
            $source
        );
        // The stop record itself stays (2026-12-10 user order).
        $this->assertStringContainsString('AUTOHEAL SHADOW STOPPED 2026-12-10', $source);
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('diagnostics/autoheal/ingest', $route->uri());
            $this->assertStringNotContainsString('diagnostics/health/ingest', $route->uri());
        }
    }
}
