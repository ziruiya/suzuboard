<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;

/**
 * ENT-R4-01 regression: assignment-time contract snapshots.
 *
 * Fixture shape mirroring the post-ENT-R2-migration state: every kit's
 * v1 snapshot rows describe the RETIRED seller entry, and the migration
 * already carried the live own-relay facts forward to a new version
 * (v2 for a plain kit; v3 for a kit that already had a v2 from a
 * pre-migration assignment). The old captureAssignmentSnapshot blindly
 * copied v1 -> v2, so the first post-migration order for ANY kit died
 * on the (kit_id, server_id, contract_version) unique key and open()
 * rolled back — a paid order stuck in PROCESSING, nothing delivered.
 * The fix copies the kit's CURRENT version forward to max+1 with the
 * buyer's uuid. (F-TP-03-12: production kit/plan numbers, production
 * entry-port values and incident specifics are deliberately NOT
 * recorded here; the ports below are synthetic fixture values.)
 */
class EntR4SnapshotTest extends EnterpriseTestCase
{
    private function purchaseAndPay(User $user): Order
    {
        $order = OrderService::createFromRequest(
            $user,
            $this->enterprisePlan,
            Plan::PERIOD_MONTHLY,
            null,
            'JP_TIKTOK'
        );
        (new OrderService($order))->paid('CB-R4SNAP-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']);
        return $order->fresh();
    }

    /** Carry the latest snapshot rows forward one version, migration-style. */
    private function carryForward(EnterpriseInventoryKit $kit, int $entryPort, ?string $uuid): int
    {
        $max = (int) EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->max('contract_version');
        $source = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', $max)->get();
        foreach ($source as $row) {
            $copy = $row->replicate();
            $copy->contract_version = $max + 1;
            $copy->revision = $max + 1;
            $copy->entry_port = $entryPort;
            $copy->uuid = $uuid;
            $copy->captured_at = now();
            $copy->save();
        }
        $kit->current_contract_version = $max + 1;
        $kit->save();
        // The real ENT-R2 migration moved the node entry ports
        // together with the snapshots (nodes, bindings and snapshots
        // describe the same frozen entry facts); mirror that here so
        // the fixture stays internally consistent under R4-M03-R1.
        \App\Models\EnterpriseInventoryNode::where('kit_id', $kit->id)
            ->update(['port' => $entryPort]);
        return $max + 1;
    }

    public function test_assignment_after_relay_migration_binds_current_facts_at_new_version(): void
    {
        $kit = $this->buildReadyKit();
        // Post-R2 fixture shape: v2 rows carry the own-relay entry
        // (synthetic port 21101), uuid still unbound; v1 keeps the stale entry.
        $this->carryForward($kit, 21101, '');
        $this->assertSame(2, (int) $kit->fresh()->current_contract_version);
        // DB-06 golden: the carried-forward v2 rows are pinned field by
        // field against literals (version/revision 2, entry port 21101,
        // uuid still unbound), so a drift in what the fixture produces is
        // visible here rather than silently absorbed by the assignment
        // assertions below. (The fixture itself is retained because the
        // real phaseSnapshots() needs the full synced-binding gate; the
        // real migration path is exercised in EnterpriseRelayMigrationR2Test.)
        $v2 = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->where('contract_version', 2)->get();
        $this->assertNotEmpty($v2);
        foreach ($v2 as $row) {
            $this->assertSame(2, (int) $row->revision);
            $this->assertSame(21101, (int) $row->entry_port);
            $this->assertSame('', (string) $row->uuid);
        }

        $buyer = $this->makeUser();
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status, 'paid order must complete, not stick in PROCESSING');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit->status);
        $this->assertSame(3, (int) $kit->current_contract_version);
        $v3 = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->where('contract_version', 3)->get();
        $this->assertCount(2, $v3);
        foreach ($v3 as $row) {
            // R2-P2-003 (F-D-02-53): the snapshot binds the buyer credential by its SHA-256 hash, never the plaintext uuid.
            $this->assertSame(hash('sha256', $buyer->uuid), $row->uuid, 'assignment snapshot binds the buyer credential (hashed)');
            $this->assertNotSame($buyer->uuid, $row->uuid, 'snapshot must never store the plaintext credential');
            $this->assertSame(21101, (int) $row->entry_port, 'snapshot must carry the CURRENT entry facts, not the retired v1 entry');
        }
    }

    public function test_assignment_for_kit_with_pre_migration_assignment_history(): void
    {
        $kit = $this->buildReadyKit();
        // Pre-migration-assignment fixture shape: a pre-migration
        // assignment wrote v2 (old customer, stale facts), the
        // migration then wrote v3 carrying that uuid forward with the
        // live entry facts. Ports are synthetic fixture values.
        $this->carryForward($kit, 34009, 'old-customer-uuid');
        $this->carryForward($kit, 21101, 'old-customer-uuid');
        $this->assertSame(3, (int) $kit->fresh()->current_contract_version);

        $buyer = $this->makeUser();
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status);
        $kit = $kit->fresh();
        $this->assertSame(4, (int) $kit->current_contract_version);
        $v4 = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->where('contract_version', 4)->get();
        $this->assertCount(2, $v4);
        foreach ($v4 as $row) {
            $this->assertSame(hash('sha256', $buyer->uuid), $row->uuid); // R2-P2-003 (F-D-02-53): hashed binding, see above
            $this->assertSame(21101, (int) $row->entry_port);
        }
    }

    public function test_assignment_without_any_snapshot_baseline_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->delete();

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'a kit with no contract baseline must not be delivered silently');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_incomplete_current_version_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        // R4-M03: the current version must carry BOTH node snapshots.
        // Losing one (backup) makes the set incomplete — fail closed.
        EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', 2)
            ->limit(1)
            ->delete();

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'incomplete current snapshot set must not be bound to a customer');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_foreign_server_in_current_version_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        // R4-M03: a current-version row pointing at a server that is
        // not one of the kit's two nodes is an identity inconsistency.
        $row = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', 2)
            ->firstOrFail();
        // R5 (056 combination): snapshot rows are immutable through the
        // model, so the drift this case needs is written below the model
        // layer, the operator-tooling channel the 056 guard leaves open.
        DB::table('suzu_enterprise_kit_contract_snapshots')
            ->where('id', $row->id)
            ->update(['server_id' => (int) $row->server_id + 100000]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'identity-inconsistent current snapshot set must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_missing_backup_node_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        // R4-M03-R1: the raw node set must be exactly primary+backup.
        \App\Models\EnterpriseInventoryNode::where('kit_id', $kit->id)
            ->where('node_role', \App\Models\EnterpriseInventoryNode::ROLE_BACKUP)
            ->delete();

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status);
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_unbound_node_server_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        \App\Models\EnterpriseInventoryNode::where('kit_id', $kit->id)
            ->where('node_role', \App\Models\EnterpriseInventoryNode::ROLE_BACKUP)
            ->update(['server_id' => null]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status);
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_snapshot_entry_port_drift_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        // R4-M03-R1: current snapshot entry facts must match the node.
        $row = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', 2)
            ->firstOrFail();
        // R5: DB-native drift write, see the foreign-server case above.
        DB::table('suzu_enterprise_kit_contract_snapshots')
            ->where('id', $row->id)
            ->update(['entry_port' => (int) $row->entry_port + 1]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'entry-port drift in the current snapshot must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_snapshot_protocol_field_missing_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        // R4-M03-R1: delivery-necessary protocol fields must be
        // present (Reality kits cannot be delivered without the
        // public key material).
        EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', 2)
            ->update(['public_key' => null]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'missing protocol fields in the current snapshot must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_binding_drift_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        // R4-M03-R1: where a COMPLETE frozen entry binding exists,
        // the current snapshot must agree with it.
        $node = $kit->nodes()->where('node_role', \App\Models\EnterpriseInventoryNode::ROLE_PRIMARY)->firstOrFail();
        \App\Models\EnterpriseEntryBinding::create([
            'kit_id' => $kit->id,
            'node_role' => $node->node_role,
            'inventory_node_id' => $node->id,
            'inventory_rule_id' => 1,
            'server_id' => $node->server_id,
            'relay_machine_id' => 101,
            'relay_rule_id' => null,
            'ingress_port' => (int) $node->port + 555,
            'dns_alias' => $node->dns_alias,
            'legacy_dns_alias' => 'legacy.invalid',
            'status' => \App\Models\EnterpriseEntryBinding::STATUS_COMPLETE,
        ]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'snapshot/binding entry drift must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    /** Create a frozen entry binding row for one of the kit's nodes. */
    private function createBinding(EnterpriseInventoryKit $kit, string $role, array $overrides = []): void
    {
        $node = $kit->nodes()->where('node_role', $role)->firstOrFail();
        // F-TP-03-13: the binding must point at THIS kit's own rule row
        // for the role — deriving it from the kit (instead of hardcoding
        // id 1) keeps the fixture honest when seed/creation order shifts
        // the auto-increment start.
        $rule = \App\Models\EnterpriseInventoryRule::where('kit_id', $kit->id)
            ->where('node_role', $role)->firstOrFail();
        $this->assertSame($kit->id, (int) $rule->kit_id, 'derived rule must belong to this kit');
        \App\Models\EnterpriseEntryBinding::create(array_merge([
            'kit_id' => $kit->id,
            'node_role' => $node->node_role,
            'inventory_node_id' => $node->id,
            'inventory_rule_id' => $rule->id,
            'server_id' => $node->server_id,
            // Primary and backup live on different fixture relays
            // (RelayVendorA 101 / RelayVendorB 102) and may share
            // the ingress port number; the binding table is unique
            // per (relay_machine_id, ingress_port).
            'relay_machine_id' => $role === 'primary' ? 101 : 102,
            'relay_rule_id' => null,
            'ingress_port' => (int) $node->port,
            'dns_alias' => $node->dns_alias,
            'legacy_dns_alias' => 'legacy.invalid',
            'status' => \App\Models\EnterpriseEntryBinding::STATUS_COMPLETE,
        ], $overrides));
    }

    /** Mirror the R2 snapshots phase: entry_address = binding dns_alias. */
    private function freezeEntryAddresses(EnterpriseInventoryKit $kit, int $version): void
    {
        foreach (EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->where('contract_version', $version)->get() as $row) {
            $row->entry_address = $row->dns_alias;
            $row->save();
        }
    }

    public function test_assignment_with_complete_consistent_bindings_succeeds(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        $this->freezeEntryAddresses($kit, 2);
        $this->createBinding($kit, 'primary');
        $this->createBinding($kit, 'backup');

        $buyer = $this->makeUser();
        $order = $this->purchaseAndPay($buyer);

        // R4-M03-R2 positive control: a migrated kit whose bindings
        // are complete and fully consistent must still be delivered.
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit->fresh()->status);
        $this->assertSame(3, (int) $kit->fresh()->current_contract_version);
    }

    public function test_assignment_with_incomplete_binding_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        $this->freezeEntryAddresses($kit, 2);
        $this->createBinding($kit, 'primary');
        $this->createBinding($kit, 'backup', ['status' => \App\Models\EnterpriseEntryBinding::STATUS_APPLIED]);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'a non-COMPLETE binding must fail closed on the migrated track');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_missing_binding_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        $this->freezeEntryAddresses($kit, 2);
        $this->createBinding($kit, 'primary');

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'a migrated kit missing one binding must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_entry_address_drift_fails_closed(): void
    {
        $kit = $this->buildReadyKit();
        $this->carryForward($kit, 21101, '');
        $this->freezeEntryAddresses($kit, 2);
        $this->createBinding($kit, 'primary');
        $this->createBinding($kit, 'backup');
        // R4-M03-R2: entry_address must equal the frozen binding
        // address; a non-empty but stale address is drift.
        $row = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', 2)
            ->firstOrFail();
        // R5: DB-native drift write, see the foreign-server case above.
        DB::table('suzu_enterprise_kit_contract_snapshots')
            ->where('id', $row->id)
            ->update(['entry_address' => 'stale-entry.invalid']);

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'entry_address drift against the frozen binding must fail closed');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
    }

    public function test_assignment_with_missing_current_version_does_not_fall_back(): void
    {
        $kit = $this->buildReadyKit();
        // R4-M03: current_contract_version is the sole source of
        // truth. Point it at a version with no rows while complete
        // older versions exist — the assignment must fail closed,
        // never silently fall back to the latest existing version.
        $kit->current_contract_version = 9;
        $kit->save();

        $buyer = $this->makeUser();
        $versionBefore = (int) $kit->fresh()->current_contract_version;
        $order = $this->purchaseAndPay($buyer);

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->status, 'missing current version must not fall back to another version');
        $kitAfter = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitAfter->status, 'fail-closed: the kit stays HELD (reserved by the paid order), never ASSIGNED');
        $this->assertSame($versionBefore, (int) $kitAfter->current_contract_version, 'fail-closed: no assignment snapshot version may be written');
        $this->assertNull($buyer->fresh()->plan_id, 'fail-closed: the buyer must not be bound to a plan');
        $this->assertSame(0, EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->where('contract_version', '>', 1)->count());
    }

    public function test_underpaid_callback_is_rejected_and_order_stays_pending(): void
    {
        // DB-06 (with DB-07): purchaseAndPay() derives the evidence amount
        // from the order itself in three near-identical copies; pin the
        // amount check independently here with a one-cent-short callback.
        $buyer = $this->makeUser();
        $order = OrderService::createFromRequest($buyer, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $full = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
        $this->assertFalse((new OrderService($order))->paid('CB-R4-UNDER-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => $full - 1, 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
    }
}
