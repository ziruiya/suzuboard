<?php

namespace Tests\Feature\Order;

use App\Jobs\DrainOrderOpenObligationsJob;
use App\Jobs\EnterpriseDeliveryVerifyJob;
use App\Models\EnterpriseOrderIntent;
use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Models\Order;
use App\Models\OrderOpenObligation;
use App\Models\Plan;
use App\Models\User;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseGroupMembershipService;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\OrderService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Enterprise\EnterpriseTestCase;

class A013M10005ObligationTest extends EnterpriseTestCase
{
    public function test_open_records_obligations_and_recovers_from_post_commit_failure_idempotently(): void
    {
        $this->buildReadyKit();
        $user = $this->makeUser(['group_id' => $this->vipGroup->id]);
        $machineFulfillment = MachineFulfillment::forceCreate([
            'order_id' => 990001,
            'user_id' => $user->id,
            'plan_id' => $this->enterprisePlan->id,
            'region_code' => 'JP',
            'region_name' => '日本',
            'status' => MachineFulfillment::STATUS_DELIVERED,
            'group_id' => $this->vipGroup->id,
        ]);

        $order = OrderService::createFromRequest(
            $user,
            $this->enterprisePlan,
            Plan::PERIOD_MONTHLY,
            null,
            'JP_TIKTOK'
        );

        Queue::fake([EnterpriseDeliveryVerifyJob::class]);

        // Inject a one-time failure on afterOpenCommitted() to simulate a
        // process interruption/error right after open()'s transaction commits.
        $state = (object) ['failOnce' => true, 'calls' => 0];
        $realService = app(EnterpriseAssignmentService::class);
        $this->app->instance(
            EnterpriseAssignmentService::class,
            new class(
                app(EnterpriseInventoryService::class),
                app(EnterpriseGroupMembershipService::class),
                app(EnterpriseReplenishmentService::class),
                $realService,
                $state,
            ) extends EnterpriseAssignmentService {
                public function __construct(
                    EnterpriseInventoryService $inventory,
                    EnterpriseGroupMembershipService $membership,
                    EnterpriseReplenishmentService $replenishment,
                    private EnterpriseAssignmentService $inner,
                    private object $state,
                ) {
                    parent::__construct($inventory, $membership, $replenishment);
                }

                public function assignWithinOpen(Order $order, User $user, Plan $plan): ?array
                {
                    return $this->inner->assignWithinOpen($order, $user, $plan);
                }

                public function afterOpenCommitted(?array $result): void
                {
                    $this->state->calls++;
                    if ($this->state->failOnce) {
                        $this->state->failOnce = false;
                        throw new \RuntimeException('injected post-commit interruption');
                    }
                    $this->inner->afterOpenCommitted($result);
                }
            }
        );

        $this->assertTrue((new OrderService($order))->paid('CB-005-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        $order = $order->fresh();
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status);

        // First drain failed for enterprise_post_open, so obligation stays pending
        // and visible with attempts=1, while sibling machine_supersede still ran.
        $enterpriseObligation = OrderOpenObligation::where('order_id', $order->id)
            ->where('type', OrderOpenObligation::TYPE_ENTERPRISE_POST_OPEN)
            ->firstOrFail();
        $this->assertSame(OrderOpenObligation::STATUS_PENDING, $enterpriseObligation->status);
        $this->assertSame(1, (int) $enterpriseObligation->attempts);
        $this->assertStringContainsString('injected post-commit interruption', (string) $enterpriseObligation->last_error);
        $this->assertNull($enterpriseObligation->done_at);

        $supersedeObligation = OrderOpenObligation::where('order_id', $order->id)
            ->where('type', OrderOpenObligation::TYPE_MACHINE_SUPERSEDE)
            ->firstOrFail();
        $this->assertSame(OrderOpenObligation::STATUS_DONE, $supersedeObligation->status);
        $this->assertSame(MachineFulfillment::STATUS_GRACE_HELD, $machineFulfillment->fresh()->status);

        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);

        // Re-running drain recovers the pending obligation.
        DrainOrderOpenObligationsJob::dispatchSync($order->id);

        $enterpriseObligation->refresh();
        $this->assertSame(OrderOpenObligation::STATUS_DONE, $enterpriseObligation->status);
        $this->assertSame(2, (int) $enterpriseObligation->attempts);
        $this->assertNull($enterpriseObligation->last_error);
        $this->assertNotNull($enterpriseObligation->done_at);
        Queue::assertPushedTimes(EnterpriseDeliveryVerifyJob::class, 1);
        // F-TP-11-14: remember the callback count at the recovered state
        // instead of pinning an absolute total - the invariant is that
        // further drains add ZERO calls, however many legitimate calls
        // the recovery itself needed.
        $callsAfterRecovery = $state->calls;
        $this->assertGreaterThanOrEqual(1, $callsAfterRecovery);

        // Repeated drain is a pure no-op (no duplicate job dispatch or supersede).
        OrderService::drainOpenObligationsForOrder($order->id);
        Artisan::call('suzu:drain-order-open-obligations', ['--no-backoff' => true]);
        Queue::assertPushedTimes(EnterpriseDeliveryVerifyJob::class, 1);
        $this->assertSame($callsAfterRecovery, $state->calls);

        // Direct re-entry idempotency check of the two underlying targets:
        // 1) EnterpriseDeliveryVerifyJob on already-DELIVERED intent is a no-op.
        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $intent->status = EnterpriseOrderIntent::STATUS_DELIVERED;
        $intent->save();
        $healthMock = $this->createMock(EnterpriseInventoryHealthService::class);
        $healthMock->expects($this->never())->method('verifyDelivery');
        (new EnterpriseDeliveryVerifyJob((int) $intent->kit_id, (int) $intent->id))->handle($healthMock);

        // 2) supersedeActiveMachine on non-DELIVERED (GRACE_HELD) fulfillment is a no-op.
        $supersededLogsBefore = MachineFulfillmentLog::where('fulfillment_id', $machineFulfillment->id)
            ->where('event', 'fulfillment.superseded')
            ->count();
        app(MachineFulfillmentService::class)->supersedeActiveMachine($user->fresh(), 'duplicate supersede');
        $supersededLogsAfter = MachineFulfillmentLog::where('fulfillment_id', $machineFulfillment->id)
            ->where('event', 'fulfillment.superseded')
            ->count();
        $this->assertSame(1, $supersededLogsBefore);
        $this->assertSame($supersededLogsBefore, $supersededLogsAfter);
    }

    public function test_waiting_inventory_open_does_not_record_machine_supersede_obligation(): void
    {
        // No READY kit available -> intent goes to PAID_WAITING_INVENTORY.
        $user = $this->makeUser(['group_id' => $this->vipGroup->id]);
        $machineFulfillment = MachineFulfillment::forceCreate([
            'order_id' => 990002,
            'user_id' => $user->id,
            'plan_id' => $this->enterprisePlan->id,
            'region_code' => 'JP',
            'region_name' => '日本',
            'status' => MachineFulfillment::STATUS_DELIVERED,
            'group_id' => $this->vipGroup->id,
        ]);

        $order = OrderService::createFromRequest(
            $user,
            $this->enterprisePlan,
            Plan::PERIOD_MONTHLY,
            null,
            'JP_TIKTOK'
        );

        $this->assertTrue((new OrderService($order))->paid('CB-WAIT-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);

        $this->assertSame(1, OrderOpenObligation::where('order_id', $order->id)->count());
        $this->assertTrue(OrderOpenObligation::where('order_id', $order->id)
            ->where('type', OrderOpenObligation::TYPE_ENTERPRISE_POST_OPEN)
            ->where('status', OrderOpenObligation::STATUS_DONE)
            ->exists());
        $this->assertFalse(OrderOpenObligation::where('order_id', $order->id)
            ->where('type', OrderOpenObligation::TYPE_MACHINE_SUPERSEDE)
            ->exists());
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $machineFulfillment->fresh()->status);
    }

    public function test_open_rollback_leaves_no_obligation_rows(): void
    {
        $user = $this->makeUser();
        $order = OrderService::createFromRequest(
            $user,
            $this->enterprisePlan,
            Plan::PERIOD_MONTHLY,
            null,
            'JP_TIKTOK'
        );
        $order->status = Order::STATUS_PROCESSING;
        $order->save();

        // Force completion whitelist rejection after assignWithinOpen() would run.
        $this->app->instance(
            EnterpriseAssignmentService::class,
            new class(
                app(EnterpriseInventoryService::class),
                app(EnterpriseGroupMembershipService::class),
                app(EnterpriseReplenishmentService::class),
            ) extends EnterpriseAssignmentService {
                public function assignWithinOpen(Order $order, User $user, Plan $plan): ?array
                {
                    $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
                    $intent->status = 'UNENUMERATED_GATE_BLOCK';
                    $intent->save();
                    return ['intent' => $intent, 'delivery_kit_id' => null, 'purpose_id' => $intent->purpose_id];
                }
            }
        );

        (new OrderService($order))->open();

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertSame(0, OrderOpenObligation::where('order_id', $order->id)->count());
    }

    public function test_stale_pending_obligation_emits_structured_warning_and_caps_at_max_attempts(): void
    {
        $user = $this->makeUser();
        $order = Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $this->enterprisePlan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'STALE005-' . uniqid(),
            'total_amount' => 9900,
            'status' => Order::STATUS_COMPLETED,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $obligation = OrderOpenObligation::create([
            'order_id' => $order->id,
            'type' => 'unknown_failing_type',
            'payload' => [],
            'status' => OrderOpenObligation::STATUS_PENDING,
            'attempts' => 0,
        ]);
        DB::table('suzu_order_open_obligations')
            ->where('id', $obligation->id)
            ->update(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        $warnings = [];
        Log::listen(function (MessageLogged $event) use (&$warnings) {
            if ($event->level === 'warning' && $event->message === 'order.open_obligation.stale_pending') {
                $warnings[] = $event->context;
            }
        });

        Artisan::call('suzu:drain-order-open-obligations', ['--no-backoff' => true]);

        $this->assertCount(1, $warnings);
        // F-TP-11-15: pin the warning semantics key by key, not the exact
        // context shape - a legitimate extra field (e.g. age_seconds)
        // must not turn this test red.
        $this->assertSame($obligation->id, $warnings[0]['obligation_id'] ?? null);
        $this->assertSame($order->id, $warnings[0]['order_id'] ?? null);
        $this->assertSame('unknown_failing_type', $warnings[0]['type'] ?? null);
        $this->assertSame(0, $warnings[0]['attempts'] ?? null);

        // Drive up to MAX_ATTEMPTS (5) failures -> moves to STATUS_FAILED and stops retrying.
        for ($i = 0; $i < 6; $i++) {
            OrderService::drainOpenObligationsForOrder($order->id);
        }
        $obligation->refresh();
        $this->assertSame(OrderOpenObligation::MAX_ATTEMPTS, (int) $obligation->attempts);
        $this->assertSame(OrderOpenObligation::STATUS_FAILED, $obligation->status);
    }

    public function test_migration_down_archives_without_dropping_rows(): void
    {
        $migration = require database_path('migrations/2026_12_16_000002_create_suzu_order_open_obligations.php');

        $obligation = OrderOpenObligation::create([
            'order_id' => 12345,
            'type' => OrderOpenObligation::TYPE_MACHINE_SUPERSEDE,
            'payload' => ['user_id' => 1, 'reason' => 'test'],
            'status' => OrderOpenObligation::STATUS_PENDING,
            'attempts' => 0,
        ]);

        $migration->down();
        $this->assertFalse(Schema::hasTable('suzu_order_open_obligations'));
        $this->assertTrue(Schema::hasTable('suzu_order_open_obligations_arc_20261216000002'));
        $this->assertSame(1, DB::table('suzu_order_open_obligations_arc_20261216000002')->where('id', $obligation->id)->count());

        $migration->up();
        $this->assertTrue(Schema::hasTable('suzu_order_open_obligations'));
        $this->assertSame(0, DB::table('suzu_order_open_obligations')->count());
    }
}
