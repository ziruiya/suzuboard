<?php

namespace Tests\Feature\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerShard;
use App\Models\ShardFulfillmentException;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardPhaseService;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shard B2 (service level): phase/switch reads, three-layer
 * allocation, ensure paths (open + admin), trial grant, repair,
 * enterprise restore, status coordination, precheck, exception
 * queue, daily inspection. MySQL-only concurrency lives in
 * ShardB2MysqlConcurrencyTest; open() integration in
 * ShardB2OrderOpenTest.
 */
class ShardB2AttributionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);

        $this->plan(3, 1);
        $this->plan(5, 2);
        $this->plan(4, 1);
        $this->plan(2, 1);
        $this->plan(6, 5);
    }

    private function service(): ShardAttributionService
    {
        return app(ShardAttributionService::class);
    }

    private function activate(bool $autosign = true): void
    {
        DB::table('v2_settings')->where('name', 'shard_activation_state')
            ->update(['value' => 'activated']);
        DB::table('v2_settings')->where('name', 'shard_autosign_enabled')
            ->update(['value' => $autosign ? '1' : '0']);
    }

    // ---------------------------------------------------------------
    // Phase + switch reads
    // ---------------------------------------------------------------

    public function test_phase_and_autosign_defaults_and_direct_db_reads(): void
    {
        $phase = app(ShardPhaseService::class);
        $this->assertSame('not_activated', $phase->activationState());
        $this->assertFalse($phase->isActivated());
        $this->assertFalse($phase->autosignEnabled());
        $this->assertSame('0', (string) DB::table('v2_settings')
            ->where('name', 'shard_autosign_enabled')->value('value'));

        // Direct DB write is seen immediately (no admin_setting snapshot).
        DB::table('v2_settings')->where('name', 'shard_activation_state')->update(['value' => 'activated']);
        DB::table('v2_settings')->where('name', 'shard_autosign_enabled')->update(['value' => '1']);
        $this->assertTrue($phase->isActivated());
        $this->assertTrue($phase->autosignEnabled());
    }

    // ---------------------------------------------------------------
    // Allocation: three layers
    // ---------------------------------------------------------------

    public function test_allocation_picks_fewest_effective_paid_then_lowest_id(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $this->shard(3, 1, 10, [1, 2]);
        // shard 2 starts with 2 effective paid users, shard 3 with 0.
        $this->user(3, ['shard_id' => 2, 'shard_kind' => 1]);
        $this->user(3, ['shard_id' => 2, 'shard_kind' => 1]);

        $plan = Plan::find(3);
        $mk = function () use ($plan) {
            // Mirrors the state open() presents at attribution time:
            // the plan switch is already applied to the user row,
            // only the attribution is still the trial one.
            $u = $this->userModel(3, ['shard_id' => 1, 'shard_kind' => 2]);
            // Each allocation carries its own order (the audit table
            // enforces one auto_assign row per order — C14).
            $order = $this->orderRow($u->id, 3);
            $r = $this->service()->ensureAttributionForOpen($u, $plan, $order, time());
            return $r['shard_id'];
        };
        $this->assertSame(3, $mk()); // 0 < 2
        $this->assertSame(3, $mk()); // 1 < 2
        $this->assertSame(2, $mk()); // tie 2 = 2 -> lowest id
    }

    public function test_allocation_accepts_null_capacity(): void
    {
        $this->activate();
        $this->shard(3, 1, null, [1, 2]);
        $result = $this->service()->ensureAttributionForAdminAssignment($this->userModel(null), Plan::find(3), 'system');
        $this->assertSame(3, $result['shard_id']);
    }

    public function test_precheck_and_allocation_accept_full_and_over_capacity_shard(): void
    {
        $this->activate();
        $this->shard(3, 1, 1, [1, 2]);
        $this->user(3, ['shard_id' => 3, 'shard_kind' => 1]);
        $plan = Plan::find(3);
        foreach ([1, 2] as $occupancy) {
            $this->assertSame($occupancy, $this->service()->shardMetrics(3, time())['occupancy']);
            $buyer = $this->userModel(3);
            $this->assertTrue($this->service()->precheckPurchasable($buyer, $plan, time()));
            $result = $this->service()->ensureAttributionForAdminAssignment($buyer, $plan, 'system');
            $this->assertSame(3, $result['shard_id']);
        }
    }

    public function test_allocation_excludes_nonserving_and_incapable(): void
    {
        $this->activate();
        $this->shard(3, 0, 10, [1, 2]);
        $this->shard(4, 2, 10, [1, 2]);            // exit-only: not a candidate
        $this->shard(5, 1, 10, []);                // serving but no lines at all

        $u = $this->userModel(null);
        try {
            $this->service()->ensureAttributionForAdminAssignment($u, Plan::find(3), 'system');
            $this->fail('expected no_candidate');
        } catch (ShardException $e) {
            $this->assertSame('no_candidate', $e->reason);
        }
    }

    public function test_allocation_ignores_prepared_move_preoccupancy(): void
    {
        $this->activate();
        $this->shard(2, 1, 1, [1, 2]);
        $mover = $this->user(3, ['shard_id' => 1, 'shard_kind' => 1]);
        DB::table('v2_shard_move')->insert([
            'user_id' => $mover, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => 'prepared', 'prepared_at' => time(), 'actor' => 'system',
        ]);
        $u = $this->userModel(null);
        $result = $this->service()->ensureAttributionForAdminAssignment($u, Plan::find(3), 'system');
        $this->assertSame(2, $result['shard_id']);
    }

    public function test_plan5_requires_vip_exclusive_line_plan3_does_not(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [[1, 2]]); // one combined personal line, no VIP-exclusive

        $buyer5 = $this->userModel(null);
        try {
            $this->service()->ensureAttributionForAdminAssignment($buyer5, Plan::find(5), 'system');
            $this->fail('expected no_candidate for plan 5 without VIP line');
        } catch (ShardException $e) {
            $this->assertSame('no_candidate', $e->reason);
        }

        $buyer3 = $this->userModel(null);
        $r = $this->service()->ensureAttributionForAdminAssignment($buyer3, Plan::find(3), 'system');
        $this->assertSame(2, $r['shard_id']);

        $this->server(2, [2]); // add the VIP-exclusive line
        $buyer5b = $this->userModel(null);
        $r = $this->service()->ensureAttributionForAdminAssignment($buyer5b, Plan::find(5), 'system');
        $this->assertSame(2, $r['shard_id']);
    }

    // ---------------------------------------------------------------
    // ensureAttributionForOpen branches
    // ---------------------------------------------------------------

    public function test_ensure_inert_before_activation(): void
    {
        $u = $this->userModel(4, ['shard_id' => 1, 'shard_kind' => 2]);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(3), $this->orderRow($u->id, 3), time());
        $this->assertNull($r);
        $this->assertKind($u->id, 1, 2);
        $this->assertSame(0, DB::table('v2_user_shard_log')->count());
    }

    public function test_first_purchase_from_trial_allocates_and_audits(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(4, ['shard_id' => 1, 'shard_kind' => 2]);
        $order = $this->orderRow($u->id, 3);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(3), $order, time());
        $this->assertSame(['shard_id' => 2, 'kind' => 1, 'created' => true], $r);
        $this->assertKind($u->id, 2, 1);
        $log = DB::table('v2_user_shard_log')->where('user_id', $u->id)->first();
        $this->assertSame('auto_assign', $log->reason);
        $this->assertSame((int) $order->id, (int) $log->order_id);
        $this->assertSame(1, (int) $log->from_shard_id);
        $this->assertSame(2, (int) $log->from_kind);
        $this->assertSame(2, (int) $log->to_shard_id);
        $this->assertSame(1, (int) $log->to_kind);
    }

    public function test_plan_id_null_user_first_purchase_allocates(): void
    {
        // Chief-mandated case (B1 ruling §二-1): a stock account with
        // plan_id NULL (the stock plan-NULL shape) builds its attribution at
        // its first paid purchase, driven by the order's plan.
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(null, ['group_id' => 8]); // stock form 1 shape: STOCK group, no plan
        $order = $this->orderRow($u->id, 3);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(3), $order, time());
        $this->assertSame(2, $r['shard_id']);
        $this->assertKind($u->id, 2, 1);
        $this->assertSame(8, (int) DB::table('v2_user')->find($u->id)->group_id, 'group_id untouched');
    }

    public function test_existing_formal_returned_without_new_audit(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(5), $this->orderRow($u->id, 5), time());
        $this->assertSame(['shard_id' => 2, 'kind' => 1, 'created' => false], $r);
        $this->assertSame(0, DB::table('v2_user_shard_log')->count());
    }

    public function test_formal_on_exit_only_shard_is_fine(): void
    {
        $this->activate();
        $this->shard(2, 2, 10, [1, 2]);
        $u = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(3), $this->orderRow($u->id, 3), time());
        $this->assertFalse($r['created']);
        $this->assertSame(2, $r['shard_id'], 'the existing attribution is returned unchanged');
        $this->assertSame(1, $r['kind']);
        $this->assertKind($u->id, 2, 1);
    }

    public function test_formal_on_disabled_or_missing_shard_throws_group_unavailable(): void
    {
        $this->activate();
        $this->shard(2, 3, 10, [1, 2]);
        $u = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        try {
            $this->service()->ensureAttributionForOpen($u, Plan::find(3), $this->orderRow($u->id, 3), time());
            $this->fail('expected group_unavailable');
        } catch (ShardException $e) {
            $this->assertSame('group_unavailable', $e->reason);
        }
        $ghost = $this->userModel(3, ['shard_id' => 99, 'shard_kind' => 1]);
        try {
            $this->service()->ensureAttributionForOpen($ghost, Plan::find(3), $this->orderRow($ghost->id, 3), time());
            $this->fail('expected group_unavailable for missing shard');
        } catch (ShardException $e) {
            $this->assertSame('group_unavailable', $e->reason);
        }
    }

    public function test_legacy_converts_in_place_on_paid_open(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(2, ['shard_id' => 2, 'shard_kind' => 3]);
        $order = $this->orderRow($u->id, 3);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(3), $order, time());
        $this->assertSame(['shard_id' => 2, 'kind' => 1, 'created' => true], $r);
        $this->assertKind($u->id, 2, 1);
        $log = DB::table('v2_user_shard_log')->where('user_id', $u->id)->first();
        $this->assertSame('auto_assign', $log->reason);
        $this->assertSame(3, (int) $log->from_kind);
    }

    public function test_autosign_suspended_throws_for_new_buyer_but_not_for_formal_holder(): void
    {
        $this->activate(autosign: false);
        $this->shard(2, 1, 10, [1, 2]);
        $trial = $this->userModel(4, ['shard_id' => 1, 'shard_kind' => 2]);
        try {
            $this->service()->ensureAttributionForOpen($trial, Plan::find(3), $this->orderRow($trial->id, 3), time());
            $this->fail('expected autosign_suspended');
        } catch (ShardException $e) {
            $this->assertSame('autosign_suspended', $e->reason);
        }
        $formal = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        $r = $this->service()->ensureAttributionForOpen($formal, Plan::find(3), $this->orderRow($formal->id, 3), time());
        $this->assertFalse($r['created'], 'renewals of attributed users are not suspended');
    }

    public function test_enterprise_plan_open_is_noop(): void
    {
        $this->activate();
        $u = $this->userModel(6, ['shard_id' => 2, 'shard_kind' => 1]);
        $r = $this->service()->ensureAttributionForOpen($u, Plan::find(6), $this->orderRow($u->id, 6), time());
        $this->assertNull($r);
        $this->assertKind($u->id, 2, 1);
        $this->assertSame(0, DB::table('v2_user_shard_log')->count(),
            'enterprise open is a no-op: it must not write an attribution audit row');
    }

    // ---------------------------------------------------------------
    // Trial grant + creation hooks (§3.6: registration, admin create, batch)
    // ---------------------------------------------------------------

    public function test_grant_trial_writes_temporary_attribution_once(): void
    {
        $u = $this->userModel(4);
        $this->assertTrue($this->service()->grantTrial($u));
        $this->assertKind($u->id, 1, 2);
        $log = DB::table('v2_user_shard_log')->where('user_id', $u->id)->first();
        $this->assertSame('trial_grant', $log->reason);
        $this->assertFalse($this->service()->grantTrial($u->fresh()), 'second grant is a no-op');
        $formal = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        $this->assertFalse($this->service()->grantTrial($formal));
        $this->assertKind($formal->id, 2, 1);
    }

    public function test_registration_via_create_user_persisted_grants_trial_attribution(): void
    {
        admin_setting(['try_out_plan_id' => 4, 'try_out_hour' => 2]);
        $user = app(UserService::class)->createUserPersisted([
            'email' => 'b2-reg-' . Str::random(8) . '@example.invalid',
            'password' => 'secret-password',
        ]);
        $this->assertSame(4, (int) $user->fresh()->plan_id);
        $this->assertKind($user->id, 1, 2);
        $this->assertSame('trial_grant', DB::table('v2_user_shard_log')
            ->where('user_id', $user->id)->value('reason'));
    }

    public function test_admin_creation_with_paid_plan_allocates_and_batch_hook_matches(): void
    {
        $this->shard(2, 1, 10, [1, 2]); // admin path ignores phase: manual act
        $user = app(UserService::class)->createUserPersisted([
            'email' => 'b2-admin-' . Str::random(8) . '@example.invalid',
            'password' => 'secret-password',
            'plan_id' => 3,
            'expired_at' => time() + 86400,
        ]);
        $this->assertKind($user->id, 2, 1);

        // The batch generators call the same public hook after save.
        $batch = $this->userModel(3);
        app(UserService::class)->applyAttributionAfterCreation(User::find($batch->id), 'admin:1');
        $this->assertKind($batch->id, 2, 1);
    }

    public function test_assign_plan_hook_allocates_and_enterprise_assignment_freezes(): void
    {
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(4, ['shard_id' => 1, 'shard_kind' => 2]);
        app(UserService::class)->assignPlan($u->fresh(), Plan::find(3), 30);
        $this->assertKind($u->id, 2, 1);
        $audits = DB::table('v2_user_shard_log')->where('user_id', $u->id)->count();

        // Onto enterprise: attribution frozen in place (§3.2).
        app(UserService::class)->assignPlan($u->fresh(), Plan::find(6), 30);
        $this->assertKind($u->id, 2, 1);
        $this->assertSame($audits, DB::table('v2_user_shard_log')->where('user_id', $u->id)->count());
        $this->assertSame('restored', $this->service()->restoreAfterEnterprise($u->fresh())['state']);

        // Back to personal: still the same shard, no re-allocation.
        app(UserService::class)->assignPlan($u->fresh(), Plan::find(3), 30);
        $this->assertKind($u->id, 2, 1);
        $this->assertSame($audits, DB::table('v2_user_shard_log')->where('user_id', $u->id)->count());
    }

    public function test_admin_plan_change_hook_allocates_and_ignores_non_paid_targets(): void
    {
        // The V2 Admin UserController::update path calls this hook
        // after a plan change; the controller wiring is thin, the
        // semantics live here.
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(2); // admin has just force-set plan 2 -> 3
        DB::table('v2_user')->where('id', $u->id)->update(['plan_id' => 3]);
        app(UserService::class)->applyAttributionAfterPlanChange($u->fresh(), 'admin:1');
        $this->assertKind($u->id, 2, 1);

        $ent = $this->userModel(6, ['shard_id' => 2, 'shard_kind' => 1]);
        app(UserService::class)->applyAttributionAfterPlanChange($ent, 'admin:1');
        $this->assertKind($ent->id, 2, 1, 'enterprise target: attribution frozen, hook is a no-op');
    }

    // ---------------------------------------------------------------
    // Repair + enterprise restore
    // ---------------------------------------------------------------

    public function test_repair_allocates_for_missing_attribution_and_is_idempotent(): void
    {
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(3);
        $r1 = $this->service()->repairAttribution($u, null, 'admin:1');
        $this->assertTrue($r1['changed']);
        $this->assertKind($u->id, 2, 1);
        $this->assertSame('repair', DB::table('v2_user_shard_log')->where('user_id', $u->id)->value('reason'));
        $r2 = $this->service()->repairAttribution($u->fresh(), null, 'admin:1');
        $this->assertFalse($r2['changed'], 'retry after response loss must not duplicate (INV-11 case 4)');
        $this->assertSame(1, DB::table('v2_user_shard_log')->where('user_id', $u->id)->count());
    }

    public function test_repair_restores_kind_in_place_on_healthy_shard(): void
    {
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 0]); // damaged kind
        $r = $this->service()->repairAttribution($u, null, 'admin:1');
        $this->assertTrue($r['changed']);
        $this->assertKind($u->id, 2, 1);
    }

    public function test_repair_to_explicit_target_enforces_rules(): void
    {
        $this->shard(2, 1, 1, [1, 2]);  // capacity 1
        $this->shard(3, 2, 10, [1, 2]); // exit-only
        $this->user(3, ['shard_id' => 2, 'shard_kind' => 1]); // fills shard 2
        $u = $this->userModel(3);
        try {
            $this->service()->repairAttribution($u, 2, 'admin:1');
            $this->fail('expected capacity refusal');
        } catch (ShardException $e) {
            $this->assertSame('no_candidate', $e->reason);
        }
        try {
            $this->service()->repairAttribution($u, 3, 'admin:1');
            $this->fail('expected exit-only refusal for a different shard');
        } catch (ShardException $e) {
            $this->assertSame('group_unavailable', $e->reason);
        }
        $this->service()->setShardCapacity(2, 5, 'admin:1');
        $r = $this->service()->repairAttribution($u, 2, 'admin:1');
        $this->assertTrue($r['changed']);
        $this->assertKind($u->id, 2, 1);
    }

    public function test_restore_after_enterprise_states(): void
    {
        $this->shard(2, 1, 10, [1, 2]);
        $this->shard(3, 3, 10, [1, 2]);
        $healthy = $this->userModel(6, ['shard_id' => 2, 'shard_kind' => 1]);
        $this->assertSame('restored', $this->service()->restoreAfterEnterprise($healthy)['state']);
        $dead = $this->userModel(6, ['shard_id' => 3, 'shard_kind' => 1]);
        $this->assertSame('blocked_group_unavailable', $this->service()->restoreAfterEnterprise($dead)['state']);
        $none = $this->userModel(6);
        $this->assertSame('needs_assignment', $this->service()->restoreAfterEnterprise($none)['state']);
    }

    // ---------------------------------------------------------------
    // Status / capacity coordination
    // ---------------------------------------------------------------

    public function test_change_shard_status_transitions_and_guards(): void
    {
        $id = $this->shard(2, 0, null, [1, 2]);
        $this->assertNull(ServerShard::find($id)->capacity);
        $this->service()->changeShardStatus($id, 1, 'admin:1');
        $this->assertSame(1, (int) ServerShard::find($id)->status);

        $this->user(3, ['shard_id' => $id, 'shard_kind' => 1]);
        try {
            $this->service()->changeShardStatus($id, 3, 'admin:1');
            $this->fail('disable with attributed users must be refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('attributed users', $e->getMessage(),
                'the refusal must be the attributed-users gate, not any other validation');
            $this->assertSame(1, (int) ServerShard::find($id)->status,
                'a refused disable leaves the status unchanged');
        }
        $this->service()->changeShardStatus($id, 2, 'admin:1');
        $this->service()->changeShardStatus($id, 1, 'admin:1');
        try {
            $this->service()->changeShardStatus($id, 0, 'admin:1');
            $this->fail('illegal transition must be refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('illegal shard status transition 1 -> 0', $e->getMessage(),
                'the refusal must be the transition matrix, not any other validation');
            $this->assertSame(1, (int) ServerShard::find($id)->status,
                'a refused transition leaves the status unchanged');
        }
    }

    // ---------------------------------------------------------------
    // Precheck
    // ---------------------------------------------------------------

    public function test_precheck_rules(): void
    {
        $u = $this->userModel(null);
        $this->assertTrue($this->service()->precheckPurchasable($u, Plan::find(3), time()),
            'not activated: always purchasable');
        $this->activate();
        $this->assertFalse($this->service()->precheckPurchasable($u->fresh(), Plan::find(3), time()),
            'activated, no candidate: refused');
        $this->shard(2, 1, 10, [1, 2]);
        $this->assertTrue($this->service()->precheckPurchasable($u->fresh(), Plan::find(3), time()));
        $formal = $this->userModel(3, ['shard_id' => 2, 'shard_kind' => 1]);
        DB::table('v2_server_shard')->where('id', 2)->update(['capacity' => 0]);
        $this->assertTrue($this->service()->precheckPurchasable($formal, Plan::find(3), time()),
            'formal holders always pass; renewal is governed at open');
    }

    // ---------------------------------------------------------------
    // Exception queue
    // ---------------------------------------------------------------

    public function test_record_exception_idempotent_and_resolvable(): void
    {
        $u = $this->userModel(3);
        $order = $this->orderRow($u->id, 3);
        $a = $this->service()->recordException((int) $order->id, $u->id, 'no_candidate');
        $b = $this->service()->recordException((int) $order->id, $u->id, 'no_candidate');
        $this->assertSame((int) $a->id, (int) $b->id, 'repeat calls return the same open row');
        $this->assertSame(1, ShardFulfillmentException::count());
        $this->assertSame(1, $this->service()->resolveExceptionsForOrder((int) $order->id, 'system'));
        $this->assertSame(ShardFulfillmentException::STATE_RESOLVED,
            ShardFulfillmentException::find($a->id)->state);
        $c = $this->service()->recordException((int) $order->id, $u->id, 'no_candidate');
        $this->assertNotSame((int) $a->id, (int) $c->id, 'a resolved row does not block a new incident');
    }

    // ---------------------------------------------------------------
    // Daily inspection: report-only pre-activation, rediscovery after
    // ---------------------------------------------------------------

    public function test_inspect_rediscovery_only_writes_when_activated(): void
    {
        $u = $this->userModel(3); // kind 0: attribution missing
        $order = $this->orderRow($u->id, 3, ['status' => Order::STATUS_PROCESSING, 'paid_at' => time() - 600]);

        Artisan::call('shard:inspect');
        $this->assertStringContainsString('A_unassigned_paid_users=1', Artisan::output());
        $this->assertSame(0, ShardFulfillmentException::count(),
            'pre-activation the inspection is report-only (INV-14 stage 1 scope)');

        $this->activate(false);
        Artisan::call('shard:inspect');
        $this->assertSame(1, ShardFulfillmentException::count(), 'rediscovery writes the missing exception');
        $exc = ShardFulfillmentException::first();
        $this->assertSame('attribution_missing', $exc->reason);
        $this->assertSame((int) $order->id, (int) $exc->order_id);

        Artisan::call('shard:inspect');
        $this->assertSame(1, ShardFulfillmentException::count(), 'rediscovery is idempotent');
    }

    // ---------------------------------------------------------------
    // §3.6 remaining paths: unban recount, order correction
    // ---------------------------------------------------------------

    public function test_unban_recounts_user_in_effective_paid(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $this->shard(3, 1, 10, [1, 2]);
        $banned = $this->user(3, ['shard_id' => 2, 'shard_kind' => 1, 'banned' => 1]);
        $this->user(3, ['shard_id' => 3, 'shard_kind' => 1]);

        $plan = Plan::find(3);
        $first = $this->userModel(null);
        $r = $this->service()->ensureAttributionForOpen($first, $plan, $this->orderRow($first->id, 3), time());
        $this->assertSame(2, $r['shard_id'], 'banned holder does not count: shard 2 has 0 effective');

        DB::table('v2_user')->where('id', $banned)->update(['banned' => 0]);
        $this->user(3, ['shard_id' => 2, 'shard_kind' => 1]); // shard 2 now 2 effective vs shard 3: 1
        $second = $this->userModel(null);
        $r = $this->service()->ensureAttributionForOpen($second, $plan, $this->orderRow($second->id, 3), time());
        $this->assertSame(3, $r['shard_id'], 'after unban the holder counts again');
    }

    public function test_order_cancel_correction_leaves_attribution_untouched(): void
    {
        $this->activate();
        $this->shard(2, 1, 10, [1, 2]);
        $u = $this->userModel(4, ['shard_id' => 1, 'shard_kind' => 2]);
        $order = OrderService::createFromRequest($u->fresh(), Plan::find(3), Plan::PERIOD_MONTHLY)->refresh();
        (new OrderService($order))->cancel();
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->refresh()->status);
        $this->assertKind($u->id, 1, 2, 'correction paths never rewrite attribution (INV-02)');
        $this->assertSame(0, DB::table('v2_user_shard_log')->where('user_id', $u->id)->count());
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    private function plan(int $id, int $groupId): void
    {
        Plan::forceCreate([
            'id' => $id,
            'group_id' => $groupId,
            'transfer_enable' => 200,
            'name' => 'b2-plan-' . $id,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'sell' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
        ]);
    }

    private function shard(int $id, int $status, ?int $capacity, array $lineGroups): int
    {
        if ($id === 1) {
            DB::table('v2_server_shard')->where('id', 1)
                ->update(['status' => $status, 'capacity' => $capacity]);
        } else {
            DB::table('v2_server_shard')->insert([
                'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
                'status' => $status, 'capacity' => $capacity,
                'subscribe_hosts' => null, 'remark' => 'b2 test',
                'created_at' => time(), 'updated_at' => time(),
            ]);
        }
        foreach ($lineGroups as $groups) {
            $this->server($id, is_array($groups) ? $groups : [$groups]);
        }
        return $id;
    }

    private function server(int $shardId, array $groups): void
    {
        static $seq = 1000;
        $seq++;
        DB::table('v2_server')->insert([
            'id' => $seq, 'type' => 'vless', 'name' => 'b2-s-' . $seq,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(?int $plan, array $extra = []): int
    {
        static $n = 0;
        $n++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "b2-{$n}-" . uniqid() . '@example.invalid',
            'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan,
            'group_id' => 1,
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
    }

    private function userModel(?int $plan, array $extra = []): User
    {
        return User::find($this->user($plan, $extra));
    }

    private function orderRow(int $userId, int $planId, array $extra = []): Order
    {
        $id = DB::table('v2_order')->insertGetId(array_merge([
            'user_id' => $userId,
            'plan_id' => $planId,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'b2' . Str::random(16),
            'total_amount' => 2900,
            'status' => Order::STATUS_PENDING,
            'type' => Order::TYPE_NEW_PURCHASE,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
        return Order::find($id);
    }

    private function assertKind(int $userId, ?int $shard, int $kind, string $msg = ''): void
    {
        $u = DB::table('v2_user')->find($userId);
        $this->assertSame($shard, $u->shard_id === null ? null : (int) $u->shard_id, "user {$userId} shard_id {$msg}");
        $this->assertSame($kind, (int) $u->shard_kind, "user {$userId} shard_kind {$msg}");
    }
}
