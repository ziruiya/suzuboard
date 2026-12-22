<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseRecoveryBatch;
use App\Models\User;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseKitRecoveryService;
use App\Services\Enterprise\EnterpriseLifecycleService;
use App\Services\Enterprise\EnterpriseRelayKitBuilderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R2-P2-057 (panel singles P-19) regression tests:
 * F-P-19-02 probe identity quota/credential convergence,
 * F-P-19-11 attachRules deterministic role assignment,
 * F-P-19-19 one-time recovery batch registration closed by default,
 * F-P-19-23 expireAssignedKits locked re-verification of status/owner,
 * F-P-19-27 relay BUILDING + all-COMPLETE bindings self-heal.
 */
class R2P2057P19FixTest extends EnterpriseTestCase
{
    // ------------------------------------------------------------ F-P-19-02

    public function test_probe_user_created_with_capped_quota_and_short_ttl(): void
    {
        $probe = app(EnterpriseInventoryHealthService::class)->probeUser();

        $this->assertSame(10 * 1024 * 1024, (int) $probe->transfer_enable, 'probe quota must be the small operational cap, not 1 TiB');
        $this->assertGreaterThan(now()->addDays(6)->timestamp, (int) $probe->expired_at);
        $this->assertLessThan(now()->addDays(8)->timestamp, (int) $probe->expired_at, 'probe credential TTL must be days, not 5 years');
    }

    public function test_probe_user_converges_legacy_oversized_account_and_rotates_credentials(): void
    {
        $legacy = User::forceCreate([
            'email' => EnterpriseInventoryHealthService::PROBE_EMAIL,
            'password' => bcrypt(Str::random(48)),
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'token' => 'legacy-probe-token',
            'transfer_enable' => 1024 * 1073741824,
            'expired_at' => now()->addYears(5)->timestamp,
            'banned' => 0,
            'is_admin' => 0,
        ]);

        $health = app(EnterpriseInventoryHealthService::class);
        $probe = $health->probeUser();

        $this->assertSame($legacy->id, $probe->id);
        $this->assertSame(10 * 1024 * 1024, (int) $probe->transfer_enable, 'an existing oversized probe account must be converged to the cap');
        $this->assertNotSame('11111111-2222-3333-4444-555555555555', $probe->uuid, 'credentials rotate when the window is renewed');
        $this->assertNotSame('legacy-probe-token', $probe->token);
        $this->assertLessThan(now()->addDays(8)->timestamp, (int) $probe->expired_at);

        $uuidAfterRotation = $probe->uuid;
        $again = $health->probeUser();
        $this->assertSame($uuidAfterRotation, $again->uuid, 'a healthy credential window must not rotate on every call');
    }

    // ------------------------------------------------------------ F-P-19-11

    public function test_attach_rules_assigns_roles_by_caller_order_not_db_order(): void
    {
        $builder = app(EnterpriseKitBuilderService::class);
        $kit = $builder->buildKit($this->purpose);
        $this->assertSame(EnterpriseInventoryKit::STATUS_BUILDING, $kit->status);

        $pair = $this->registerRulePair();
        // Confirm in REVERSE id order: the second-registered rule is the
        // admin's primary. Role assignment must follow the caller's
        // order, not the database's return order.
        $kit = $builder->attachRules($kit, [$pair[1]->id, $pair[0]->id]);

        $this->assertSame(EnterpriseInventoryNode::ROLE_PRIMARY, $pair[1]->fresh()->node_role);
        $this->assertSame(EnterpriseInventoryNode::ROLE_BACKUP, $pair[0]->fresh()->node_role);
        $primaryNode = $kit->fresh()->nodes()->where('node_role', EnterpriseInventoryNode::ROLE_PRIMARY)->first();
        $this->assertNotNull($primaryNode);
    }

    public function test_attach_rules_refuses_preset_role_conflict(): void
    {
        $builder = app(EnterpriseKitBuilderService::class);
        $kit = $builder->buildKit($this->purpose);
        $pair = $this->registerRulePair();
        // The first-confirmed rule already carries a BACKUP designation:
        // position would make it PRIMARY — that conflict must refuse,
        // never silently re-role the rule.
        $pair[0]->node_role = EnterpriseInventoryNode::ROLE_BACKUP;
        $pair[0]->save();

        try {
            $builder->attachRules($kit, [$pair[0]->id, $pair[1]->id]);
            $this->fail('a preset role conflicting with the confirmed order must be refused');
        } catch (\RuntimeException) {
            // expected
        }
        foreach ($pair as $rule) {
            $this->assertSame(EnterpriseInventoryRule::STATUS_READY, $rule->fresh()->status);
            $this->assertNull($rule->fresh()->kit_id);
        }
    }

    // ------------------------------------------------------------ F-P-19-19

    private function quarantinedUnassignedKit(): EnterpriseInventoryKit
    {
        $kit = $this->buildReadyKit();
        DB::table('suzu_enterprise_inventory_kits')->where('id', $kit->id)->update([
            'status' => EnterpriseInventoryKit::STATUS_QUARANTINED,
            'current_user_id' => null,
            'current_order_id' => null,
            'quarantine_source' => null,
        ]);
        return $kit->fresh();
    }

    public function test_register_batch_closed_by_default_and_allowlist_gated(): void
    {
        $kit = $this->quarantinedUnassignedKit();
        $this->assertContains($kit->id, EnterpriseKitRecoveryService::FROZEN_KIT_IDS);
        $recovery = app(EnterpriseKitRecoveryService::class);
        $evidence = [$kit->id => 'review#r2-p2-057'];

        config(['suzu_enterprise.recovery_batch_registration_enabled' => false]);
        try {
            $recovery->registerBatch('R2P2057-BATCH', [$kit->id], $evidence, 7);
            $this->fail('registration must be closed by default');
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertNull($kit->fresh()->quarantine_source, 'a refused registration stamps nothing');
        $this->assertSame(0, EnterpriseRecoveryBatch::count());

        config([
            'suzu_enterprise.recovery_batch_registration_enabled' => true,
            'suzu_enterprise.recovery_batch_id_allowlist' => ['SOME-OTHER-BATCH'],
        ]);
        try {
            $recovery->registerBatch('R2P2057-BATCH', [$kit->id], $evidence, 7);
            $this->fail('a batch id outside the allowlist must be refused');
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertNull($kit->fresh()->quarantine_source);

        config(['suzu_enterprise.recovery_batch_id_allowlist' => ['R2P2057-BATCH']]);
        $results = $recovery->registerBatch('R2P2057-BATCH', [$kit->id], $evidence, 7);
        $this->assertSame('registered', $results[0]['outcome']);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, $kit->fresh()->quarantine_source);

        // Idempotent replay of a committed batch stays readable after
        // the entry is closed again — it writes nothing.
        config(['suzu_enterprise.recovery_batch_registration_enabled' => false]);
        $replay = $recovery->registerBatch('R2P2057-BATCH', [$kit->id], $evidence, 7);
        $this->assertSame('registered', $replay[0]['outcome']);
    }

    // ------------------------------------------------------------ F-P-19-23

    public function test_expire_assigned_kits_skips_kit_reassigned_after_scan(): void
    {
        $expiredUser = $this->makeUser(['expired_at' => time() - 3600]);
        $newOwner = $this->makeUser(['expired_at' => time() + 86400]);

        $makeAssigned = function () use ($expiredUser) {
            $group = $this->makeGroup('expire-stock');
            return EnterpriseInventoryKit::create([
                'purpose_id' => $this->purpose->id,
                'sequence' => $this->purpose->kits()->count() + 1,
                'status' => EnterpriseInventoryKit::STATUS_ASSIGNED,
                'stock_group_id' => $group->id,
                'current_user_id' => $expiredUser->id,
                'current_contract_version' => 1,
            ]);
        };
        $kit1 = $makeAssigned();
        $kit2 = $makeAssigned();

        // Simulate the race: while kit1 is being moved to grace (its
        // transition save fires the model event), kit2 is re-assigned
        // to a new owner — after the outer scan already snapshotted it
        // as the expired user's kit.
        $raced = false;
        EnterpriseInventoryKit::updated(function ($kit) use (&$raced, $kit2, $newOwner) {
            if (!$raced && $kit->status === EnterpriseInventoryKit::STATUS_GRACE_HELD) {
                $raced = true;
                DB::table('suzu_enterprise_inventory_kits')->where('id', $kit2->id)
                    ->update(['current_user_id' => $newOwner->id]);
            }
        });

        $moved = app(EnterpriseLifecycleService::class)->expireAssignedKits();

        $this->assertTrue($raced, 'fixture: the reassignment must actually interleave');
        $this->assertSame(1, $moved, 'only the kit that actually transitioned may be counted');
        $this->assertSame(EnterpriseInventoryKit::STATUS_GRACE_HELD, $kit1->fresh()->status);
        $kit2 = $kit2->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit2->status, 'a re-assigned kit must not be graced under the old owner');
        $this->assertSame($newOwner->id, (int) $kit2->current_user_id);
        $this->assertNull($kit2->grace_until);
    }

    // ------------------------------------------------------------ F-P-19-27

    private function buildingKitWithCompleteBindings(int $portBase): EnterpriseInventoryKit
    {
        config(['suzu_enterprise.build_verify_backoff_seconds' => [0, 0]]);
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0]]);
        $kit = $this->buildReadyKit();
        foreach ($kit->nodes()->get() as $i => $node) {
            $rule = $kit->rules()->where('node_role', $node->node_role)->firstOrFail();
            Binding::create([
                'kit_id' => $kit->id,
                'node_role' => $node->node_role,
                'inventory_node_id' => $node->id,
                'inventory_rule_id' => $rule->id,
                'server_id' => $node->server_id,
                'relay_machine_id' => $this->machine->id,
                'ingress_port' => $portBase + $i,
                'dns_alias' => $node->dns_alias,
                'legacy_dns_alias' => $node->dns_alias,
                'status' => Binding::STATUS_COMPLETE,
            ]);
        }
        DB::table('suzu_enterprise_inventory_kits')->where('id', $kit->id)
            ->update(['status' => EnterpriseInventoryKit::STATUS_BUILDING]);
        return $kit->fresh();
    }

    public function test_relay_advance_kit_heals_building_with_complete_bindings(): void
    {
        $kit = $this->buildingKitWithCompleteBindings(19101);
        $result = app(EnterpriseRelayKitBuilderService::class)->advanceKit($kit);

        $this->assertContains($result['state'], ['verifying', 'ready'], 'BUILDING + all-COMPLETE must advance, not noop');
        $this->assertNotSame(EnterpriseInventoryKit::STATUS_BUILDING, $kit->fresh()->status);
    }

    public function test_relay_sweep_selects_building_with_complete_bindings(): void
    {
        $kit = $this->buildingKitWithCompleteBindings(19201);
        $counts = app(EnterpriseRelayKitBuilderService::class)->advanceInFlightKits();

        $this->assertNotSame(EnterpriseInventoryKit::STATUS_BUILDING, $kit->fresh()->status, 'the sweep must pick up BUILDING + all-COMPLETE kits');
        $this->assertGreaterThanOrEqual(1, ($counts['verifying'] ?? 0) + ($counts['ready'] ?? 0));
    }
}
