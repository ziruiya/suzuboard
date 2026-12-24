<?php

namespace Tests\Feature\Enterprise;

use App\Jobs\EnterpriseDeliveryVerifyJob;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseOrderIntent;
use App\Models\MachineFulfillment;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseLifecycleService;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\OrderService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * M13-M10-002 / FI-A01-2: explicit completion-whitelist gate in OrderService::open().
 *
 * Covers the full frozen acceptance matrix against real database rows:
 *  - Enterprise E-1..E-7 (with E-4 verified in the same cell as M10-003 group restoration)
 *  - Machine M-1..M-11 (including U-1 WAITING_PAYMENT launch-cap block & recovery)
 *  - Dual-sided conjunction U-2 (both-pass, enterprise-pass/machine-fail, enterprise-fail/machine-pass)
 *  - Ordinary & topup orders bypassing the business completion gate
 *  - Single explicit constant whitelist & fail-closed behavior for unenumerated states
 */
class OrderOpenCompletionGateTest extends EnterpriseTestCase
{
    private function makeMachinePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => $this->templateGroup->id,
            'transfer_enable' => 1024,
            'name' => '业务-独享整机',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 7,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 299],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 2,
            'business_tier' => 'machine',
            'machine_region_required' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeDualPlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => $this->templateGroup->id,
            'transfer_enable' => 1024,
            'name' => '业务-双面测试套餐',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 8,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 399],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 2,
            'enterprise_purpose_required' => 1,
            'machine_region_required' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function setLaunchCap(int $cap): void
    {
        admin_setting([MachineFulfillmentService::LAUNCH_CAP_SETTING => $cap]);
    }

    private function assertUserUntouched(User $user, ?int $expectedGroupId = null): void
    {
        $fresh = $user->fresh();
        $this->assertNull($fresh->plan_id);
        $this->assertSame($expectedGroupId, $fresh->group_id);
        $this->assertSame(0, (int) $fresh->expired_at);
        $this->assertSame(0, (int) $fresh->transfer_enable);
        $this->assertSame(0, (int) $fresh->balance);
        $this->assertSame(0, (int) $fresh->commission_balance);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(0, TrafficResetLog::where('user_id', $user->id)->count());
    }

    public function test_whitelist_constant_structure_and_fail_closed_defaults(): void
    {
        // DB-06 golden: status strings pinned literally; building the
        // expectation from the models' own STATUS_* constants let a typo'd
        // constant value drift on both sides at once.
        $this->assertSame([
            'enterprise' => ['DELIVERED', 'RESERVED', 'PAID_WAITING_INVENTORY'],
            'machine' => ['DELIVERED', 'PAID_PENDING_PURCHASE', 'PURCHASING', 'WAITING_IP', 'WAITING_INSTALL', 'INSTALLING', 'VERIFYING'],
        ], OrderService::COMPLETION_STATUS_WHITELIST);

        // Machine unenumerated status fails closed through the real MachineFulfillmentService.
        $this->setLaunchCap(0);
        $machinePlan = $this->makeMachinePlan();
        $machineUser = $this->makeUser();
        $machineOrder = OrderService::createFromRequest($machineUser, $machinePlan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fulfillment = MachineFulfillment::where('order_id', $machineOrder->id)->firstOrFail();
        $fulfillment->status = 'FUTURE_UNENUMERATED_STATUS';
        $fulfillment->save();

        $this->assertTrue((new OrderService($machineOrder))->paid('CB-' . $machineOrder->trade_no, ['trade_no' => $machineOrder->trade_no, 'paid_amount_cents' => (int) $machineOrder->total_amount + (int) ($machineOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $machineOrder->fresh()->status);
        $this->assertUserUntouched($machineUser);

        // The enterprise unenumerated-status cell lives in
        // test_enterprise_unenumerated_status_defensive_gate_blocks_completion()
        // (F-TP-06-02: split out so the enterprise defensive cell runs
        // independently of the machine launch-cap setup above, and so its
        // injected result is derived from the real assignment service).
    }

    /**
     * F-TP-06-02: capture a REAL EnterpriseAssignmentService::assignWithinOpen()
     * result from a throwaway no-inventory order. Defensive-gate cells below
     * derive their injected result from this real shape instead of a
     * hand-copied key list: if the real return structure or the real status
     * vocabulary changes, this capture (and the contract test further down)
     * fails loudly instead of the stubbed cells silently continuing to pass.
     *
     * Must be called before any READY kit exists for the fixture purpose, so
     * the probe deterministically lands on the waiting-inventory branch.
     */
    private function realAssignmentResultForProbe(): array
    {
        $probeUser = $this->makeUser();
        $probeOrder = OrderService::createFromRequest($probeUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');

        $result = app(EnterpriseAssignmentService::class)->assignWithinOpen($probeOrder, $probeUser, $this->enterprisePlan);

        $this->assertIsArray($result, 'probe order without inventory must return a waiting result array');
        $this->assertSame(
            EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
            $result['intent']->fresh()->status,
        );

        return $result;
    }

    /**
     * F-TP-06-02: build the result injected for a defensive state by taking a
     * REAL assignWithinOpen() result and swapping only the intent for a real
     * persisted intent row already in the forced state. The key set is
     * asserted identical to the real service's current shape.
     */
    private function forcedAssignmentResult(array $realResult, EnterpriseOrderIntent $forcedIntent): array
    {
        $result = $realResult;
        $result['intent'] = $forcedIntent;
        $result['delivery_kit_id'] = null;

        $this->assertSame(array_keys($realResult), array_keys($result));

        return $result;
    }

    private function bindForcedAssignmentService(array $forcedResult): void
    {
        $this->app->instance(EnterpriseAssignmentService::class, new class($forcedResult) extends EnterpriseAssignmentService {
            public function __construct(private array $forcedResult)
            {
            }
            public function assignWithinOpen(Order $order, User $user, Plan $plan): ?array
            {
                return $this->forcedResult;
            }
        });
    }

    /**
     * F-TP-06-02 contract pin: every branch of the REAL
     * EnterpriseAssignmentService::assignWithinOpen() is driven here with no
     * container substitution. The gate in OrderService::open() only ever sees
     * what this service returns, so this test pins (a) the exact return key
     * set, (b) that the returned intent is the persisted row for the order,
     * and (c) that every non-null branch's persisted intent status is inside
     * OrderService::COMPLETION_STATUS_WHITELIST['enterprise']. If the real
     * service ever starts returning FAILED / HELD / an unenumerated status —
     * the regression the defensive cells below guard the gate against — this
     * test goes red, and the defensive cells' injected shape (derived from a
     * real result via forcedAssignmentResult()) drifts with the real service
     * instead of freezing a hand-copied replica.
     */
    public function test_enterprise_assign_within_open_return_contract_is_pinned_to_real_service(): void
    {
        $expectedKeys = ['delivery_kit_id', 'intent', 'purpose_id'];
        $whitelist = OrderService::COMPLETION_STATUS_WHITELIST['enterprise'];

        // Branch 1: no inventory -> PAID_WAITING_INVENTORY, no delivery kit.
        $waitUser = $this->makeUser();
        $waitOrder = OrderService::createFromRequest($waitUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $waitResult = app(EnterpriseAssignmentService::class)->assignWithinOpen($waitOrder, $waitUser, $this->enterprisePlan);
        $this->assertIsArray($waitResult);
        $keys = array_keys($waitResult);
        sort($keys);
        $this->assertSame($expectedKeys, $keys);
        $this->assertInstanceOf(EnterpriseOrderIntent::class, $waitResult['intent']);
        $this->assertTrue($waitResult['intent']->exists);
        $this->assertSame(
            EnterpriseOrderIntent::where('order_id', $waitOrder->id)->firstOrFail()->id,
            $waitResult['intent']->id,
        );
        $this->assertSame($waitResult['intent']->purpose_id, $waitResult['purpose_id']);
        $this->assertNull($waitResult['delivery_kit_id']);
        $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY, $waitResult['intent']->fresh()->status);
        $this->assertContains($waitResult['intent']->fresh()->status, $whitelist);

        // Branch 2: READY kit claim -> RESERVED, delivery kit id set.
        $kit = $this->buildReadyKit();
        $claimUser = $this->makeUser();
        $claimOrder = OrderService::createFromRequest($claimUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $claimResult = app(EnterpriseAssignmentService::class)->assignWithinOpen($claimOrder, $claimUser, $this->enterprisePlan);
        $this->assertIsArray($claimResult);
        $keys = array_keys($claimResult);
        sort($keys);
        $this->assertSame($expectedKeys, $keys);
        $this->assertSame(
            EnterpriseOrderIntent::where('order_id', $claimOrder->id)->firstOrFail()->id,
            $claimResult['intent']->id,
        );
        $this->assertSame($claimResult['intent']->purpose_id, $claimResult['purpose_id']);
        $this->assertSame((int) $kit->id, (int) $claimResult['delivery_kit_id']);
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $claimResult['intent']->fresh()->status);
        $this->assertContains($claimResult['intent']->fresh()->status, $whitelist);

        // Branch 3: renewal for the kit owner -> DELIVERED, no new delivery kit.
        // The branch-2 claim was driven through the service directly (not
        // through paid()): claimKit() writes the kit link onto the in-memory
        // user model and OrderService::open() is what persists it, so persist
        // it here exactly as open() would. Also close out the claim order:
        // createFromRequest() refuses a new order while an earlier one is
        // still incomplete.
        $claimUser->save();
        $claimOrder->status = Order::STATUS_COMPLETED;
        $claimOrder->paid_at = time();
        $claimOrder->save();
        $renewalOrder = OrderService::createFromRequest($claimUser->fresh(), $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $renewalResult = app(EnterpriseAssignmentService::class)->assignWithinOpen($renewalOrder, $claimUser->fresh(), $this->enterprisePlan);
        $this->assertIsArray($renewalResult);
        $keys = array_keys($renewalResult);
        sort($keys);
        $this->assertSame($expectedKeys, $keys);
        $this->assertSame(
            EnterpriseOrderIntent::where('order_id', $renewalOrder->id)->firstOrFail()->id,
            $renewalResult['intent']->id,
        );
        $this->assertSame($renewalResult['intent']->purpose_id, $renewalResult['purpose_id']);
        $this->assertNull($renewalResult['delivery_kit_id']);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $renewalResult['intent']->fresh()->status);
        $this->assertContains($renewalResult['intent']->fresh()->status, $whitelist);

        // Branch 4: missing intent row -> null (gate sees no enterprise result).
        $noIntentUser = $this->makeUser();
        $noIntentOrder = OrderService::createFromRequest($noIntentUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        EnterpriseOrderIntent::where('order_id', $noIntentOrder->id)->delete();
        $this->assertNull(app(EnterpriseAssignmentService::class)->assignWithinOpen($noIntentOrder, $noIntentUser, $this->enterprisePlan));

        // Branch 5: intent exists but purpose row missing -> null.
        $noPurposeUser = $this->makeUser();
        $noPurposeOrder = OrderService::createFromRequest($noPurposeUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        EnterpriseOrderIntent::where('order_id', $noPurposeOrder->id)->update(['purpose_id' => 999999]);
        $this->assertNull(app(EnterpriseAssignmentService::class)->assignWithinOpen($noPurposeOrder, $noPurposeUser, $this->enterprisePlan));
    }

    public function test_enterprise_unenumerated_status_defensive_gate_blocks_completion(): void
    {
        // Capture the real service shape before any kit exists (probe order
        // lands on the waiting branch; see realAssignmentResultForProbe()).
        $realResult = $this->realAssignmentResultForProbe();

        $entUser = $this->makeUser();
        $entOrder = OrderService::createFromRequest($entUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $intent = EnterpriseOrderIntent::where('order_id', $entOrder->id)->firstOrFail();
        $intent->status = 'FUTURE_UNENUMERATED_STATUS';
        $intent->save();

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.blocked_by_completion_whitelist') {
                $logs[] = $event->context;
            }
        });

        $this->bindForcedAssignmentService($this->forcedAssignmentResult($realResult, $intent->fresh()));

        $this->assertTrue((new OrderService($entOrder))->paid('CB-' . $entOrder->trade_no, ['trade_no' => $entOrder->trade_no, 'paid_amount_cents' => (int) $entOrder->total_amount + (int) ($entOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $entOrder->fresh()->status);
        $this->assertUserUntouched($entUser);
        // The gate must have rejected on exactly this status, not on some
        // incidental earlier failure, and the persisted row must be untouched.
        $this->assertCount(1, $logs);
        $this->assertSame('FUTURE_UNENUMERATED_STATUS', $logs[0]['enterprise_status']);
        $this->assertSame('FUTURE_UNENUMERATED_STATUS', $intent->fresh()->status);
    }

    public function test_e1_enterprise_null_missing_intent_or_purpose_blocks_completion(): void
    {
        // E-1a: missing intent row -> assignWithinOpen returns null.
        $userA = $this->makeUser();
        $orderA = OrderService::createFromRequest($userA, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        EnterpriseOrderIntent::where('order_id', $orderA->id)->delete();

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.blocked_by_completion_whitelist') {
                $logs[] = $event->context;
            }
        });

        $this->assertTrue((new OrderService($orderA))->paid('CB-' . $orderA->trade_no, ['trade_no' => $orderA->trade_no, 'paid_amount_cents' => (int) $orderA->total_amount + (int) ($orderA->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderA->fresh()->status);
        $this->assertUserUntouched($userA);
        $this->assertCount(1, $logs);
        $this->assertTrue($logs[0]['requires_enterprise']);
        $this->assertNull($logs[0]['enterprise_status']);

        // E-1b: intent exists, purpose missing -> assignWithinOpen returns null.
        $userB = $this->makeUser();
        $orderB = OrderService::createFromRequest($userB, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        EnterpriseOrderIntent::where('order_id', $orderB->id)->update(['purpose_id' => 999999]);

        $this->assertTrue((new OrderService($orderB))->paid('CB-' . $orderB->trade_no, ['trade_no' => $orderB->trade_no, 'paid_amount_cents' => (int) $orderB->total_amount + (int) ($orderB->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderB->fresh()->status);
        $this->assertUserUntouched($userB);
    }

    public function test_e2_enterprise_delivered_renewal_and_grace_restore_complete_order(): void
    {
        // E-2a: renewal of an ASSIGNED kit.
        $kit = $this->buildReadyKit();
        $this->registerRulePair();
        $user = $this->makeUser();
        $firstOrder = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($firstOrder))->paid('CB-' . $firstOrder->trade_no, ['trade_no' => $firstOrder->trade_no, 'paid_amount_cents' => (int) $firstOrder->total_amount + (int) ($firstOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $firstOrder->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED,
            EnterpriseOrderIntent::where('order_id', $firstOrder->id)->firstOrFail()->status);

        $renewal = OrderService::createFromRequest($user->fresh(), $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($renewal))->paid('CB-' . $renewal->trade_no, ['trade_no' => $renewal->trade_no, 'paid_amount_cents' => (int) $renewal->total_amount + (int) ($renewal->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $renewal->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED,
            EnterpriseOrderIntent::where('order_id', $renewal->id)->firstOrFail()->status);
        $this->assertSame((int) $kit->stock_group_id, (int) $user->fresh()->group_id);

        // E-2b: renewal of a GRACE_HELD kit restores ASSIGNED + intent DELIVERED.
        $expiredUser = $user->fresh();
        $expiredUser->expired_at = time() - 3600;
        $expiredUser->save();
        app(EnterpriseLifecycleService::class)->expireAssignedKits();
        $this->assertSame(EnterpriseInventoryKit::STATUS_GRACE_HELD, $kit->fresh()->status);

        $graceRenewal = OrderService::createFromRequest($user->fresh(), $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($graceRenewal))->paid('CB-' . $graceRenewal->trade_no, ['trade_no' => $graceRenewal->trade_no, 'paid_amount_cents' => (int) $graceRenewal->total_amount + (int) ($graceRenewal->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $graceRenewal->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED,
            EnterpriseOrderIntent::where('order_id', $graceRenewal->id)->firstOrFail()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit->fresh()->status);
    }

    public function test_e3_enterprise_reserved_fresh_claim_completes_order(): void
    {
        Queue::fake([EnterpriseDeliveryVerifyJob::class]);
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();

        $order = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $intent->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame((int) $kit->stock_group_id, (int) $user->fresh()->group_id);
        Queue::assertPushedTimes(EnterpriseDeliveryVerifyJob::class, 1);
        Queue::assertPushed(EnterpriseDeliveryVerifyJob::class, fn (EnterpriseDeliveryVerifyJob $job) => $job->kitId === (int) $kit->id && $job->intentId === (int) $intent->id && $job->attempt === 1);
    }

    public function test_e4_enterprise_waiting_inventory_restores_previous_group_and_completes_same_cell(): void
    {
        $longPlan = $this->enterprisePlan->replicate();
        $longPlan->id = 3;
        $longPlan->prices = [Plan::PERIOD_YEARLY => 199];
        $longPlan->save();
        // DB-06: the period-group override is an INPUT this test controls,
        // not an oracle read back from production config. Set the full
        // override map for the fixture plan id explicitly (mirrors the
        // 2026-12-03 ruling for plan 3: half-year+ opens group 2).
        config(['plan_period_groups.overrides' => [$longPlan->id => [
            Plan::PERIOD_HALF_YEARLY => 2, Plan::PERIOD_YEARLY => 2,
            Plan::PERIOD_TWO_YEARLY => 2, Plan::PERIOD_THREE_YEARLY => 2,
        ]]]);

        // Same-cell verification of M10-003 + M10-002 (first purchase: null group preserved, order completed).
        $firstUser = $this->makeUser(['group_id' => null]);
        $firstOrder = OrderService::createFromRequest($firstUser, $longPlan, Plan::PERIOD_YEARLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($firstOrder))->paid('CB-' . $firstOrder->trade_no, ['trade_no' => $firstOrder->trade_no, 'paid_amount_cents' => (int) $firstOrder->total_amount + (int) ($firstOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
            EnterpriseOrderIntent::where('order_id', $firstOrder->id)->firstOrFail()->status);
        $this->assertNull($firstUser->fresh()->group_id);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $firstOrder->fresh()->status);

        // Same-cell verification of M10-003 + M10-002 (existing group preserved, order completed).
        $existingGroup = $this->makeGroup('既有分组-E4');
        $existingUser = $this->makeUser(['group_id' => $existingGroup->id]);
        $existingOrder = OrderService::createFromRequest($existingUser, $longPlan, Plan::PERIOD_YEARLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($existingOrder))->paid('CB-' . $existingOrder->trade_no, ['trade_no' => $existingOrder->trade_no, 'paid_amount_cents' => (int) $existingOrder->total_amount + (int) ($existingOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
            EnterpriseOrderIntent::where('order_id', $existingOrder->id)->firstOrFail()->status);
        $this->assertSame($existingGroup->id, (int) $existingUser->fresh()->group_id);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $existingOrder->fresh()->status);
    }

    /**
     * E-5 (FAILED) & E-6 (HELD) are defensive gate entries:
     * EnterpriseAssignmentService::assignWithinOpen() unconditionally overwrites
     * intent->status to DELIVERED / PAID_WAITING_INVENTORY / RESERVED in current
     * code, so FAILED / HELD intent rows cannot reach the gate through the real
     * call chain today. F-TP-06-02 discipline for these cells:
     *  - the forced intent rows are REAL persisted rows produced by the real
     *    service (releaseHold() -> FAILED, holdForOrder() -> HELD);
     *  - the injected result is NOT a hand-copied replica of the service's
     *    return shape: it is derived from a real assignWithinOpen() result via
     *    forcedAssignmentResult(), with the key set asserted identical;
     *  - the real service's own return contract (keys + whitelist membership
     *    of every branch) is pinned separately by
     *    test_enterprise_assign_within_open_return_contract_is_pinned_to_real_service(),
     *    so if the real service ever changes shape or starts returning one of
     *    these states, this file goes red instead of the stub silently
     *    continuing to pass;
     *  - each cell also asserts the gate's block log carried exactly the
     *    forced status, proving the rejection happened on that status.
     */
    public function test_e5_and_e6_enterprise_failed_and_held_defensive_gate_blocks_completion(): void
    {
        // Capture the real service shape first, before any kit exists (probe
        // order lands on the waiting branch; see realAssignmentResultForProbe()).
        $realResult = $this->realAssignmentResultForProbe();

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.blocked_by_completion_whitelist') {
                $logs[] = $event->context;
            }
        });

        // E-5: real FAILED intent via releaseHold().
        $kit = $this->buildReadyKit();
        $userFailed = $this->makeUser();
        $orderFailed = OrderService::createFromRequest($userFailed, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $failedIntent = EnterpriseOrderIntent::where('order_id', $orderFailed->id)->firstOrFail();
        app(EnterpriseAssignmentService::class)->releaseHold($failedIntent, 'test release');
        $failedIntent = $failedIntent->fresh();
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $failedIntent->status);

        $this->bindForcedAssignmentService($this->forcedAssignmentResult($realResult, $failedIntent));
        $this->assertTrue((new OrderService($orderFailed))->paid('CB-' . $orderFailed->trade_no, ['trade_no' => $orderFailed->trade_no, 'paid_amount_cents' => (int) $orderFailed->total_amount + (int) ($orderFailed->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderFailed->fresh()->status);
        $this->assertUserUntouched($userFailed);
        $this->assertCount(1, $logs);
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $logs[0]['enterprise_status']);
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $failedIntent->fresh()->status);

        // E-6: real HELD intent created by holdForOrder() (create before swapping service stub).
        $this->app->forgetInstance(EnterpriseAssignmentService::class);
        $userHeld = $this->makeUser();
        $orderHeld = OrderService::createFromRequest($userHeld, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $heldIntent = EnterpriseOrderIntent::where('order_id', $orderHeld->id)->firstOrFail();
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $heldIntent->status);

        $this->bindForcedAssignmentService($this->forcedAssignmentResult($realResult, $heldIntent));
        $this->assertTrue((new OrderService($orderHeld))->paid('CB-' . $orderHeld->trade_no, ['trade_no' => $orderHeld->trade_no, 'paid_amount_cents' => (int) $orderHeld->total_amount + (int) ($orderHeld->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderHeld->fresh()->status);
        $this->assertUserUntouched($userHeld);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kit->fresh()->status);
        $this->assertCount(2, $logs);
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $logs[1]['enterprise_status']);
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $heldIntent->fresh()->status);
    }

    public function test_e7_enterprise_exception_rolls_back_and_stays_processing(): void
    {
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');

        // Corrupt kit contract version so real captureAssignmentSnapshot() throws inside open().
        $kit->current_contract_version = 0;
        $kit->save();

        $order->status = Order::STATUS_PROCESSING;
        $order->paid_at = time();
        $order->save();

        try {
            (new OrderService($order))->open();
            $this->fail('open() must propagate enterprise assignment exception and roll back');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no current contract version', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kit->fresh()->status);
        $this->assertNull($user->fresh()->enterprise_kit_id);
        $this->assertUserUntouched($user);
    }

    public function test_m1_machine_null_missing_fulfillment_blocks_completion(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        MachineFulfillment::where('order_id', $order->id)->delete();

        $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertUserUntouched($user);
    }

    public function test_m2_machine_delivered_and_in_call_grace_restored_complete_order(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();
        admin_setting(['enterprise_vip_group_id' => $this->vipGroup->id]);

        // M-2a: DELIVERED renewal.
        $restoredGroup = $this->makeGroup('机器恢复分组-M2');
        $userA = $this->makeUser();
        $orderA = OrderService::createFromRequest($userA, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fA = MachineFulfillment::where('order_id', $orderA->id)->firstOrFail();
        $fA->status = MachineFulfillment::STATUS_DELIVERED;
        $fA->group_id = $restoredGroup->id;
        $fA->save();

        $this->assertTrue((new OrderService($orderA))->paid('CB-' . $orderA->trade_no, ['trade_no' => $orderA->trade_no, 'paid_amount_cents' => (int) $orderA->total_amount + (int) ($orderA->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderA->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $fA->fresh()->status);
        $this->assertSame($restoredGroup->id, (int) $userA->fresh()->group_id);

        // M-2b: GRACE_HELD WITH group_id -> restored to DELIVERED inside assignWithinOpen().
        $userB = $this->makeUser();
        $orderB = OrderService::createFromRequest($userB, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fB = MachineFulfillment::where('order_id', $orderB->id)->firstOrFail();
        $fB->status = MachineFulfillment::STATUS_GRACE_HELD;
        $fB->group_id = $restoredGroup->id;
        $fB->grace_until = now()->addHours(12);
        $fB->save();

        $this->assertTrue((new OrderService($orderB))->paid('CB-' . $orderB->trade_no, ['trade_no' => $orderB->trade_no, 'paid_amount_cents' => (int) $orderB->total_amount + (int) ($orderB->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderB->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $fB->fresh()->status);
        $this->assertSame($restoredGroup->id, (int) $userB->fresh()->group_id);
    }

    public function test_m3_machine_paid_pending_purchase_completes_order(): void
    {
        $this->setLaunchCap(1);
        $plan = $this->makeMachinePlan();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');

        $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillment->status);
        $this->assertNotNull($fulfillment->paid_at);
        $this->assertNotNull($fulfillment->delivery_deadline_at);
        $this->assertNotNull($fulfillment->contract_deadline_at);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame((int) $plan->id, (int) $user->fresh()->plan_id);
    }

    public function test_m4_machine_all_in_flight_allowed_statuses_complete_order(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();

        $allowedInFlight = [
            MachineFulfillment::STATUS_PURCHASING,
            MachineFulfillment::STATUS_WAITING_IP,
            MachineFulfillment::STATUS_WAITING_INSTALL,
            MachineFulfillment::STATUS_INSTALLING,
            MachineFulfillment::STATUS_VERIFYING,
        ];

        foreach ($allowedInFlight as $status) {
            $user = $this->makeUser();
            $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
            $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
            $fulfillment->status = $status;
            $fulfillment->paid_at = now();
            $fulfillment->save();

            $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']), "paid() should succeed for {$status}");
            $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status, "status {$status} must allow completion");
            $this->assertSame($status, $fulfillment->fresh()->status);
        }
    }

    public function test_m5_machine_waiting_payment_launch_cap_blocked_stays_processing_and_retains_clocks(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $orderA = OrderService::createFromRequest($userA, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $orderB = OrderService::createFromRequest($userB, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fulfillmentA = MachineFulfillment::where('order_id', $orderA->id)->firstOrFail();
        $fulfillmentB = MachineFulfillment::where('order_id', $orderB->id)->firstOrFail();

        // Occupy the cap=1 launch slot with orderA (temporarily cancel B so A's markPaid passes cap=1).
        $this->setLaunchCap(1);
        $fulfillmentB->status = MachineFulfillment::STATUS_CANCELLED;
        $fulfillmentB->save();
        $this->assertTrue((new OrderService($orderA))->paid('CB-' . $orderA->trade_no, ['trade_no' => $orderA->trade_no, 'paid_amount_cents' => (int) $orderA->total_amount + (int) ($orderA->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillmentA->fresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderA->fresh()->status);

        // Restore B to WAITING_PAYMENT and pay orderB while launch cap=1 is occupied.
        $fulfillmentB->status = MachineFulfillment::STATUS_WAITING_PAYMENT;
        $fulfillmentB->save();

        $this->assertTrue((new OrderService($orderB))->paid('CB-' . $orderB->trade_no, ['trade_no' => $orderB->trade_no, 'paid_amount_cents' => (int) $orderB->total_amount + (int) ($orderB->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderB->fresh()->status);
        $fulfillmentB = $fulfillmentB->fresh();
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillmentB->status);
        $this->assertNull($fulfillmentB->paid_at);
        $this->assertNull($fulfillmentB->delivery_deadline_at);
        $this->assertNull($fulfillmentB->contract_deadline_at);
        $this->assertUserUntouched($userB);

        // Once the slot is released and tick() advances B to PAID_PENDING_PURCHASE, re-running open() completes it.
        $fulfillmentA->status = MachineFulfillment::STATUS_CANCELLED;
        $fulfillmentA->save();
        app(MachineFulfillmentService::class)->tick();
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillmentB->fresh()->status);

        (new OrderService($orderB->fresh()))->open();
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderB->fresh()->status);
        $this->assertSame((int) $plan->id, (int) $userB->fresh()->plan_id);
    }

    public function test_m6_m7_m8_machine_blocked_verify_failed_suspended_block_completion(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();

        foreach ([
            MachineFulfillment::STATUS_PURCHASE_BLOCKED,
            MachineFulfillment::STATUS_VERIFY_FAILED,
            MachineFulfillment::STATUS_SUSPENDED,
        ] as $status) {
            $user = $this->makeUser();
            $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
            $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
            $fulfillment->status = $status;
            $fulfillment->save();

            $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
            $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status, "status {$status} must stay PROCESSING");
            $this->assertUserUntouched($user);
        }
    }

    public function test_m9_machine_grace_held_without_group_id_blocks_completion(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $fulfillment->status = MachineFulfillment::STATUS_GRACE_HELD;
        $fulfillment->group_id = null;
        $fulfillment->save();

        $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(MachineFulfillment::STATUS_GRACE_HELD, $fulfillment->fresh()->status);
        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertUserUntouched($user);
    }

    public function test_m10_machine_reclaim_pending_reclaimed_cancelled_block_completion(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();

        foreach ([
            MachineFulfillment::STATUS_RECLAIM_PENDING,
            MachineFulfillment::STATUS_RECLAIMED,
            MachineFulfillment::STATUS_CANCELLED,
        ] as $status) {
            $user = $this->makeUser();
            $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
            $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
            $fulfillment->status = $status;
            $fulfillment->save();

            $this->assertTrue((new OrderService($order))->paid('CB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
            $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status, "status {$status} must stay PROCESSING");
            $this->assertUserUntouched($user);
        }
    }

    public function test_m11_machine_exception_rolls_back_and_stays_processing(): void
    {
        $this->setLaunchCap(0);
        $plan = $this->makeMachinePlan();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, null, null, 'JP');
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $fulfillment->region_switch_pending = true;
        $fulfillment->save();

        $order->status = Order::STATUS_PROCESSING;
        $order->paid_at = time();
        $order->save();

        try {
            (new OrderService($order))->open();
            $this->fail('open() must propagate machine exception and roll back');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('region switch retirement is pending', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertUserUntouched($user);
    }

    public function test_dual_sided_conjunction_u2(): void
    {
        Queue::fake([EnterpriseDeliveryVerifyJob::class]);
        $this->setLaunchCap(0);
        $dualPlan = $this->makeDualPlan();

        // U-2a: both sides allowed (enterprise RESERVED + machine PAID_PENDING_PURCHASE) -> COMPLETED.
        $kitA = $this->buildReadyKit();
        $userBothPass = $this->makeUser();
        $orderBothPass = OrderService::createFromRequest($userBothPass, $dualPlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK', 'JP');
        $this->assertTrue((new OrderService($orderBothPass))->paid('CB-' . $orderBothPass->trade_no, ['trade_no' => $orderBothPass->trade_no, 'paid_amount_cents' => (int) $orderBothPass->total_amount + (int) ($orderBothPass->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderBothPass->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED,
            EnterpriseOrderIntent::where('order_id', $orderBothPass->id)->firstOrFail()->status);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
            MachineFulfillment::where('order_id', $orderBothPass->id)->firstOrFail()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kitA->fresh()->status);

        // U-2b: both sides allowed with enterprise waiting -> group restoration behavior preserved + COMPLETED.
        // kitA is ASSIGNED above, so no READY kits remain: this order waits for inventory.
        $waitGroup = $this->makeGroup('既有分组-U2');
        $userWaitPass = $this->makeUser(['group_id' => $waitGroup->id]);
        $orderWaitPass = OrderService::createFromRequest($userWaitPass, $dualPlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK', 'JP');
        $this->assertTrue((new OrderService($orderWaitPass))->paid('CB-' . $orderWaitPass->trade_no, ['trade_no' => $orderWaitPass->trade_no, 'paid_amount_cents' => (int) $orderWaitPass->total_amount + (int) ($orderWaitPass->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $orderWaitPass->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
            EnterpriseOrderIntent::where('order_id', $orderWaitPass->id)->firstOrFail()->status);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
            MachineFulfillment::where('order_id', $orderWaitPass->id)->firstOrFail()->status);
        $this->assertSame($waitGroup->id, (int) $userWaitPass->fresh()->group_id);

        // U-2c: enterprise allowed (RESERVED via READY kit) + machine rejected (PURCHASE_BLOCKED) -> PROCESSING + full rollback.
        $kitC = $this->buildReadyKit();
        $userEntPassMachFail = $this->makeUser();
        $orderEntPassMachFail = OrderService::createFromRequest($userEntPassMachFail, $dualPlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK', 'JP');
        $fulfillmentC = MachineFulfillment::where('order_id', $orderEntPassMachFail->id)->firstOrFail();
        $fulfillmentC->status = MachineFulfillment::STATUS_PURCHASE_BLOCKED;
        $fulfillmentC->save();

        $this->assertTrue((new OrderService($orderEntPassMachFail))->paid('CB-' . $orderEntPassMachFail->trade_no, ['trade_no' => $orderEntPassMachFail->trade_no, 'paid_amount_cents' => (int) $orderEntPassMachFail->total_amount + (int) ($orderEntPassMachFail->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderEntPassMachFail->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitC->fresh()->status);
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD,
            EnterpriseOrderIntent::where('order_id', $orderEntPassMachFail->id)->firstOrFail()->status);
        $this->assertNull($userEntPassMachFail->fresh()->enterprise_kit_id);
        $this->assertUserUntouched($userEntPassMachFail);

        // U-2d: enterprise rejected (null / missing intent) + machine allowed (WAITING_PAYMENT -> PAID_PENDING_PURCHASE) -> PROCESSING + full rollback.
        $userEntFailMachPass = $this->makeUser();
        $orderEntFailMachPass = OrderService::createFromRequest($userEntFailMachPass, $dualPlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK', 'JP');
        EnterpriseOrderIntent::where('order_id', $orderEntFailMachPass->id)->delete();
        $fulfillmentD = MachineFulfillment::where('order_id', $orderEntFailMachPass->id)->firstOrFail();

        $this->assertTrue((new OrderService($orderEntFailMachPass))->paid('CB-' . $orderEntFailMachPass->trade_no, ['trade_no' => $orderEntFailMachPass->trade_no, 'paid_amount_cents' => (int) $orderEntFailMachPass->total_amount + (int) ($orderEntFailMachPass->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $orderEntFailMachPass->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillmentD->fresh()->status);
        $this->assertNull($fulfillmentD->fresh()->paid_at);
        $this->assertUserUntouched($userEntFailMachPass);
    }

    public function test_ordinary_order_and_topup_bypass_whitelist_gate(): void
    {
        $ordinaryPlan = Plan::create([
            'group_id' => $this->ordinaryGroup->id,
            'transfer_enable' => 500,
            'name' => '普通测试套餐',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 29,
                Plan::PERIOD_ONETIME => 99,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 2,
            'enterprise_purpose_required' => 0,
            'machine_region_required' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        // Ordinary monthly order completes without business gate interference.
        $monthlyUser = $this->makeUser();
        $monthlyOrder = OrderService::createFromRequest($monthlyUser, $ordinaryPlan, Plan::PERIOD_MONTHLY);
        $this->assertTrue((new OrderService($monthlyOrder))->paid('CB-' . $monthlyOrder->trade_no, ['trade_no' => $monthlyOrder->trade_no, 'paid_amount_cents' => (int) $monthlyOrder->total_amount + (int) ($monthlyOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $monthlyOrder->fresh()->status);
        $this->assertSame($this->ordinaryGroup->id, (int) $monthlyUser->fresh()->group_id);

        // Ordinary onetime order completes without business gate interference.
        $onetimeUser = $this->makeUser();
        $onetimeOrder = OrderService::createFromRequest($onetimeUser, $ordinaryPlan, Plan::PERIOD_ONETIME);
        $this->assertTrue((new OrderService($onetimeOrder))->paid('CB-' . $onetimeOrder->trade_no, ['trade_no' => $onetimeOrder->trade_no, 'paid_amount_cents' => (int) $onetimeOrder->total_amount + (int) ($onetimeOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $onetimeOrder->fresh()->status);
        $this->assertSame($this->ordinaryGroup->id, (int) $onetimeUser->fresh()->group_id);

        // Topup order on a user holding an enterprise plan bypasses the business gate cleanly.
        $kit = $this->buildReadyKit();
        $topupUser = $this->makeUser();
        $initialEntOrder = OrderService::createFromRequest($topupUser, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $this->assertTrue((new OrderService($initialEntOrder))->paid('CB-' . $initialEntOrder->trade_no, ['trade_no' => $initialEntOrder->trade_no, 'paid_amount_cents' => (int) $initialEntOrder->total_amount + (int) ($initialEntOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $initialEntOrder->fresh()->status);

        $topupUser->newQuery()->whereKey($topupUser->id)->update(['next_reset_at' => time() + 10 * 86400]);
        $topupOrder = OrderService::createTopupOrder($topupUser->fresh(), 1);
        $this->assertTrue((new OrderService($topupOrder))->paid('CB-' . $topupOrder->trade_no, ['trade_no' => $topupOrder->trade_no, 'paid_amount_cents' => (int) $topupOrder->total_amount + (int) ($topupOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $topupOrder->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit->fresh()->status);
    }

    public function test_underpaid_or_wrong_currency_callback_is_rejected(): void
    {
        // DB-06/DB-07: purchaseAndPay derives the paid amount from the order
        // itself, so the amount check was never independently exercised.
        // Pin it with adversarial evidence: one cent short, and full amount
        // in the wrong currency, must both be refused.
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $full = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
        $this->assertGreaterThan(1, $full);
        $svc = new OrderService($order);
        $this->assertFalse($svc->paid('CB-UNDER-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => $full - 1, 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertFalse($svc->paid('CB-FX-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => $full, 'paid_currency' => 'USD']));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertFalse($svc->paid('CB-OVER-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => $full + 1, 'paid_currency' => 'CNY']));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
    }
}
