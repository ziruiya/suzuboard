<?php

namespace Tests\Feature\Machine;

use App\Http\Controllers\V2\Admin\EnterpriseInventoryController;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterprisePurpose;
use App\Models\MachineFulfillment;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Machine\MachineExclusivityGuard;
use App\Services\Machine\MachineNodeProvisioner;
use App\Services\Relay\MachineRoleService;
use App\Services\Relay\RelayValidationException;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;

class Plan7ExclusivityGuardTest extends MachineTestCase
{
    public function test_resume_rejects_status_changed_before_lock(): void
    {
        $f = $this->deliveredFulfillment();
        $this->service()->suspend($f);
        $f = $f->fresh();
        $f->status = MachineFulfillment::STATUS_RECLAIM_PENDING;
        $f->save();
        $beforeMachineId = $f->machine_id;
        try {
            $this->service()->resume($f->fresh(), 7);
            $this->fail('resume must reject a status changed before the in-lock check');
        } catch (\InvalidArgumentException $e) {
            // F-TP-09-29: the catch clause already guarantees the type;
            // the substantive assertion is the rejection message.
            $this->assertStringContainsString('expected one of', $e->getMessage());
        }
        $unchanged = $f->fresh();
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $unchanged->status);
        $this->assertSame($beforeMachineId, $unchanged->machine_id);
    }

    private function deliveredFulfillment(): MachineFulfillment
    {
        return $this->deliverFor($this->makeUser());
    }

    private function purpose(): EnterprisePurpose
    {
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->firstOrFail();
        $purpose->fill([
            'machine_id' => $this->vipMachine->id,
            'protocol' => EnterprisePurpose::PROTOCOL_REALITY,
            'entry_provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
            'entry_host' => 'entry.example.test',
            'dns_alias_suffix' => 'ent.example.test',
        ])->save();
        return $purpose->fresh();
    }

    private ?\App\Models\User $adminUser = null;

    private function adminPath(string $path): string
    {
        // MachineTestCase rotates config(app.key) after the routes were
        // registered, so the secure_path segment must be read back from
        // the route table rather than recomputed from the current key.
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (preg_match('#^api/v2/([^/]+)/config/fetch$#', $route->uri(), $m)) {
                return '/api/v2/' . $m[1] . $path;
            }
        }
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    private function actingAdmin(): void
    {
        $this->adminUser ??= $this->makeUser(['is_admin' => 1]);
        Sanctum::actingAs($this->adminUser);
    }

    private function updateBlueprint(EnterprisePurpose $purpose, int $machineId): array
    {
        // DB-08: through the real admin route + middleware chain.
        $this->actingAdmin();
        $response = $this->postJson($this->adminPath('/suzu/enterprise/purposes/blueprint'), [
            'confirm' => true,
            'purpose_id' => $purpose->id,
            'machine_id' => $machineId,
        ]);
        return [$response->getStatusCode(), $response->json()];
    }

    public function test_admin_entry_points_reject_anonymous_and_non_admin(): void
    {
        $purpose = $this->purpose();
        $payload = ['confirm' => true, 'purpose_id' => $purpose->id, 'machine_id' => $this->vipMachine->id];
        $this->postJson($this->adminPath('/suzu/enterprise/purposes/blueprint'), $payload)->assertForbidden();
        $this->postJson($this->adminPath('/server/manage/update'), ['id' => $this->vipServer->id, 'machine_id' => $this->vipMachine->id])->assertForbidden();
        Sanctum::actingAs($this->makeUser());
        $this->postJson($this->adminPath('/suzu/enterprise/purposes/blueprint'), $payload)->assertForbidden();
    }

    public function test_update_blueprint_rejects_fulfillment_machine_without_changing_purpose(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $purpose = $this->purpose();
        $before = $purpose->machine_id;

        [$status, $response] = $this->updateBlueprint($purpose, (int) $fulfillment->machine_id);

        $this->assertSame(422, $status);
        $this->assertSame('fail', $response['status']);
        $this->assertStringContainsString((string) $fulfillment->id, $response['message']);
        $this->assertSame((int) $before, (int) $purpose->fresh()->machine_id);
    }

    public function test_builder_rejects_direct_call_before_creating_a_kit_or_nodes(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $purpose = $this->purpose();
        $purpose->machine_id = $fulfillment->machine_id;
        $purpose->save();

        try {
            app(EnterpriseKitBuilderService::class)->buildKit($purpose->fresh());
            $this->fail('builder must reject a fulfilment machine');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('fulfilment', $e->getMessage());
        }

        $this->assertSame(0, EnterpriseInventoryKit::count());
        $this->assertSame(3, Server::where('machine_id', $fulfillment->machine_id)->count());
    }

    public function test_role_changes_are_rejected_but_same_role_is_not_a_change(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $machine = ServerMachine::findOrFail($fulfillment->machine_id);
        $sameRole = $machine->role;
        app(MachineRoleService::class)->setRole($machine, $sameRole);

        try {
            app(MachineRoleService::class)->setRole($machine, ServerMachine::ROLE_RELAY);
            $this->fail('role change on a fulfilment machine must be refused');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString((string) $fulfillment->id, $e->getMessage());
        }
        $this->assertSame($sameRole, $machine->fresh()->role);
    }

    public function test_relay_enable_is_rejected_for_fulfillment_machine(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $machine = ServerMachine::findOrFail($fulfillment->machine_id);
        $machine->forceFill(['role' => ServerMachine::ROLE_RELAY])->save();

        try {
            app(\App\Services\Relay\RelayMachineService::class)->enable($machine->fresh());
            $this->fail('relay cannot be enabled on a fulfilment machine');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString((string) $fulfillment->id, $e->getMessage());
        }
        $this->assertFalse((bool) $machine->fresh()->relay_enabled);
    }

    public function test_manage_assignment_path_and_locked_guard_reject_fulfillment_machine(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        // DB-08: ManageController::update via the real admin route.
        $this->actingAdmin();
        $testResponse = $this->postJson($this->adminPath('/server/manage/update'), [
            'id' => $this->vipServer->id,
            'machine_id' => $fulfillment->machine_id,
        ]);
        $response = $testResponse->json();

        $this->assertSame(422, $testResponse->getStatusCode());
        $this->assertSame('fail', $response['status']);
        $this->assertStringContainsString('enterprise dependencies block this reassign', $response['message']);
        $this->assertSame((int) $this->vipMachine->id, (int) $this->vipServer->fresh()->machine_id);
        $this->assertNotNull(MachineRoleService::nodeAssignmentError((int) $fulfillment->machine_id));

        try {
            DB::transaction(fn() => MachineRoleService::assertAssignableLocked((int) $fulfillment->machine_id));
            $this->fail('the locked assignment guard must reject a fulfilment machine');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString((string) $fulfillment->id, $e->getMessage());
        }
    }

    public function test_provision_adoption_refuses_fleet_machine_with_unowned_node(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $originalMachineId = (int) $fulfillment->machine_id;
        $adoptionAttempt = $fulfillment->fresh();
        $adoptionAttempt->machine_id = $this->vipMachine->id;
        $adoptionAttempt->save();

        try {
            app(\App\Services\Machine\MachineNodeProvisioner::class)->provision($adoptionAttempt);
            $this->fail('provision must not adopt a fleet machine');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to adopt', $e->getMessage());
        } finally {
            $fulfillment = $fulfillment->fresh();
            $fulfillment->machine_id = $originalMachineId;
            $fulfillment->save();
        }
        $this->assertSame((int) $fulfillment->machine_id, (int) $fulfillment->fresh()->machine_id);
    }

    public function test_provision_adoption_with_no_nodes_is_refused(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        foreach (Server::where('machine_id', $fulfillment->machine_id)->get() as $server) {
            $server->machine_id = $this->vipMachine->id;
            $server->save();
        }
        // F-TP-09-32: the scenario is built by moving the nodes away
        // (above); the attempt simply uses the fulfilment as-is.
        $adoptionAttempt = $fulfillment->fresh();

        try {
            app(MachineNodeProvisioner::class)->provision($adoptionAttempt);
            $this->fail('adoption must refuse a machine with no exact fulfilment nodes');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to adopt', $e->getMessage());
        }
    }

    public function test_provision_adoption_missing_one_declared_node_is_refused(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $fulfillment->ss1_server_id = null;
        $fulfillment->save();
        $adoptionAttempt = $fulfillment->fresh();

        try {
            app(MachineNodeProvisioner::class)->provision($adoptionAttempt);
            $this->fail('adoption must refuse a fulfilment missing a declared node');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to adopt', $e->getMessage());
        }
    }

    public function test_provision_adoption_refuses_node_owned_by_different_machine(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $server = Server::findOrFail($fulfillment->reality_server_id);
        $server->machine_id = $this->vipMachine->id;
        $server->save();

        try {
            app(MachineNodeProvisioner::class)->provision($fulfillment->fresh());
            $this->fail('adoption must refuse a declared node owned by another machine');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to adopt', $e->getMessage());
        }
    }

    public function test_provision_adoption_is_positive_and_idempotent(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $adoptionAttempt = $fulfillment->fresh();

        $first = app(MachineNodeProvisioner::class)->provision($adoptionAttempt);
        $second = app(MachineNodeProvisioner::class)->provision($adoptionAttempt->fresh());

        $this->assertSame((int) $fulfillment->machine_id, (int) $first['machine']->id);
        $this->assertSame((int) $fulfillment->group_id, (int) $first['group']->id);
        $this->assertSame($first['machine']->id, $second['machine']->id);
        $this->assertSame($first['group']->id, $second['group']->id);
        $this->assertSame($first['servers']['reality']->id, $second['servers']['reality']->id);
        $this->assertSame($first['servers']['ss1']->id, $second['servers']['ss1']->id);
        $this->assertSame($first['servers']['sw1']->id, $second['servers']['sw1']->id);
    }

    public function test_reclaimed_fulfillment_still_owns_its_machine(): void
    {
        $fulfillment = $this->deliveredFulfillment();
        $fulfillment->status = MachineFulfillment::STATUS_RECLAIMED;
        $fulfillment->save();
        $purpose = $this->purpose();

        [$status, $response] = $this->updateBlueprint($purpose, (int) $fulfillment->machine_id);

        $this->assertSame(422, $status);
        $this->assertSame('fail', $response['status']);
        $this->assertSame(
            'machine ' . $fulfillment->machine_id . ' belongs to fulfilment ' . $fulfillment->id . ' and cannot be assigned to enterprise inventory',
            $response['message']
        );
        $this->assertSame((int) $this->vipMachine->id, (int) $purpose->fresh()->machine_id);
        $this->assertSame((int) $fulfillment->id, MachineExclusivityGuard::ownerFulfillmentId((int) $fulfillment->machine_id));
    }

    public function test_ordinary_fleet_machine_remains_assignable_and_buildable(): void
    {
        $machine = ServerMachine::create([
            'name' => 'ordinary landing machine',
            'token' => ServerMachine::generateToken(),
            'is_active' => true,
        ]);
        $purpose = $this->purpose();

        [, $response] = $this->updateBlueprint($purpose, (int) $machine->id);
        $this->assertSame('success', $response['status']);
        $this->assertNull(MachineRoleService::nodeAssignmentError((int) $machine->id));
        app(MachineRoleService::class)->setRole($machine, ServerMachine::ROLE_RELAY);
        $this->assertSame(ServerMachine::ROLE_RELAY, $machine->fresh()->role);
        $machine->forceFill([
            'role' => ServerMachine::ROLE_LANDING,
            'relay_enabled' => false,
            'relay_status' => ServerMachine::RELAY_STATUS_DISABLED,
        ])->save();

        $purpose->machine_id = $machine->id;
        $purpose->save();
        $kit = app(EnterpriseKitBuilderService::class)->buildKit($purpose->fresh());
        $this->assertSame(EnterpriseInventoryKit::STATUS_BUILDING, $kit->status);
    }
}
