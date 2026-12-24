<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\OrderOpenObligation;
use App\Models\OrderPaymentAttempt;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;
use App\Services\Payment\{PaymentEvents, PaymentReleaseState, PaymentReleaseStateService, PaymentSettlement, PaymentSource, VerifiedPaymentFact};

class OrderService
{
    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    public $order;
    public $user;
    /** SB-ENT-INV-01: result of the enterprise assignment run inside open(). */
    public $enterpriseOpenResult;
    /** Business plans batch 3: fulfilment advanced/restored inside open(). */
    public $machineOpenResult;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    private function lockCurrentOrder(): ?Order
    {
        return Order::whereKey($this->order->id)
            ->lockForUpdate()
            ->first();
    }

    private function lockCurrentOrderWhenStatus(int $status): ?Order
    {
        return Order::whereKey($this->order->id)
            ->where('status', $status)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
        ?string $enterprisePurposeCode = null,
        ?string $machineRegionCode = null,
        bool $humanService = false,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService, $enterprisePurposeCode, $machineRegionCode, $humanService) {
            $user = User::lockForUpdate()->find($user->id);
            if (!$user) {
                throw new ApiException(__('The user does not exist'));
            }

            // SB-MONEY-014: re-validate against the row-locked plan
            // inside the transaction. The caller's validatePurchase()
            // ran outside any lock, so the sell switch and the
            // capacity count (which now includes other buyers' pending
            // orders) could both change between check and insert;
            // holding the plan row lock serializes order creation per
            // plan and makes the checks decisive.
            $lockedPlan = Plan::lockForUpdate()->find($plan->id);
            if (!$lockedPlan) {
                throw new ApiException(__('Subscription plan does not exist'));
            }
            (new PlanService($lockedPlan))->validatePurchase($user, $period);
            $plan = $lockedPlan;

            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            // Shard B2 pre-purchase precheck (design §3.3 / contract
            // §5 rule 1): once the shard system is activated, a buyer
            // who would need a NEW attribution and has no qualified
            // shard is refused here — the plan shows as sold out and
            // no money moves. Inert before activation and for buyers
            // who already hold a formal attribution.
            if (!app(\App\Services\Shard\ShardAttributionService::class)
                ->precheckPurchasable($user, $plan, time())) {
                throw new ApiException('该套餐已售罄，暂时无法购买');
            }

            $newPeriod = PlanService::getPeriodKey($period);

            // Convert each component at the existing money boundary and add in integer cents.
            $priceCents = \App\Utils\MoneyAmount::priceToCents(optional($plan->prices)[$newPeriod]);
            $surcharge = null;
            // R2-P3-070 (F-P-26-10): no hardcoded plan-id default.
            // The deployment's human-service plan comes only from
            // config/human_service.php; when that config is absent
            // no plan matches and no surcharge is silently applied
            // to an arbitrary plan.
            $humanServicePlanId = config('human_service.plan_id');
            if ($humanService
                && $humanServicePlanId !== null
                && (int) $plan->id === (int) $humanServicePlanId
                && $newPeriod !== Plan::PERIOD_RESET_TRAFFIC) {
                $surcharge = config('human_service.surcharges')[$newPeriod] ?? null;
            }

            $surchargeCents = $surcharge === null ? 0 : \App\Utils\MoneyAmount::priceToCents($surcharge);
            if ($priceCents === null || $surchargeCents === null || $priceCents > PHP_INT_MAX - $surchargeCents) {
                throw new ApiException(__('Subscription price is invalid'));
            }

            // D-P1-19: only plan_id/period/coupon_id are mass-assignable
            // on Order; the order service computes user_id, trade_no and
            // every amount itself, so construction uses forceFill().
            $order = new Order();
            $order->forceFill([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => $priceCents + $surchargeCents,
                'human_service' => $surcharge !== null,
            ]);

            $order->freezePlan($plan);
            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->applyBalanceSplit($user);
            }

            $orderService->setInvite(user: $user);

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            $orderService->initializeBusinessEntitlements($order, $plan, $user, $enterprisePurposeCode, $machineRegionCode);

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    /**
     * TOPUP-PAID-20261212: create a paid traffic-topup order
     * (¥10 per 100 GiB portion; owner ruling 2026-12-12).
     *
     * Deliberately NOT createFromRequest(): a topup is not a plan
     * purchase — no plan validation, no coupon, no VIP discount, no
     * invite commission, no surplus math, no business entitlements.
     * The price is the fixed
     * TrafficTopupService::PRICE_CENTS_PER_PORTION and the portions
     * are snapshotted onto the order (topup_portions), so open()
     * grants exactly what was paid for even if the price constant
     * changes later. Account balance is split exactly like plan
     * orders (applyBalanceSplit records the intended balance portion
     * at creation; settleBalanceAtCheckout() deducts it at checkout),
     * so a fully balance-covered order reaches checkout's free-process
     * path and opens without a gateway round-trip.
     *
     * Eligibility (including the per-cycle portions cap) is decided
     * here, under the user row lock, with current reads — the same
     * serialization point the money path uses everywhere else. The
     * grant itself re-checks no eligibility: a paid order always
     * grants (see TrafficTopupService::grantPaidTopup()).
     */
    public static function createTopupOrder(User $user, int $portions): Order
    {
        return DB::transaction(function () use ($user, $portions) {
            $locked = User::lockForUpdate()->find($user->id);
            if (!$locked) {
                throw new ApiException(__('The user does not exist'));
            }

            $reason = app(TrafficTopupService::class)
                ->purchaseEligibilityReason($locked, $portions, currentRead: true);
            if ($reason !== null) {
                throw new ApiException(self::topupRefusalMessage($reason));
            }

            $userService = app(UserService::class);
            if ($userService->isNotCompleteOrderByUserId($locked->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            // D-P1-19 discipline, same as createFromRequest: only
            // plan_id/period/coupon_id are mass-assignable, and a
            // topup order is built by the service alone — forceFill.
            $order = new Order();
            $order->forceFill([
                'user_id' => $locked->id,
                'plan_id' => $locked->plan_id,
                'period' => Plan::PERIOD_TRAFFIC_TOPUP,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => TrafficTopupService::PRICE_CENTS_PER_PORTION * $portions,
                'type' => Order::TYPE_TRAFFIC_TOPUP,
                'topup_portions' => $portions,
            ]);

            $order->freezePlan(Plan::lockForUpdate()->findOrFail($locked->plan_id));
            $orderService = new self($order);
            if ($locked->balance && $order->total_amount > 0) {
                $orderService->applyBalanceSplit($locked);
            }

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    /**
     * User-facing refusal for a topup purchase. Chinese literals,
     * matching the money path's own exception style (e.g.
     * resetTrafficOrFail's '流量重置失败，订单开通中止'): these
     * strings reach the buyer verbatim through the API error
     * envelope, and no lang-file keys exist for them.
     */
    private static function topupRefusalMessage(string $reason): string
    {
        return match ($reason) {
            'cap_exceeded' => '本周期追加流量已达上限',
            'invalid_portions' => '购买份数无效',
            'unlimited' => '当前套餐流量不限量，无需追加流量',
            'no_purchase' => '购买套餐后才能追加流量',
            'expired' => '套餐已过期，无法追加流量',
            'cycle_expired' => '当前流量周期已结束，重置后才能追加流量',
            'cycle_ending' => '当前周期即将结束，重置后才能追加流量',
            'no_reset_cycle', 'zero_traffic', 'plan_missing', 'no_plan' => '当前套餐不支持流量追加',
            'banned' => '账号已被封禁，无法购买',
            'internal' => '内部账号无法购买追加流量',
            'unavailable' => '流量追加暂不可用，请稍后再试',
            default => '当前状态无法购买追加流量',
        };
    }

    /**
     * SB-MONEY-012: the business-plan initialization an order needs
     * before it can ever be fulfilled — enterprise purpose + kit hold,
     * dedicated-machine region + fulfilment record. Extracted from
     * createFromRequest so the admin assign path creates the SAME
     * records; admin-created enterprise/machine orders previously
     * carried neither, so paying one completed the order while no
     * delivery ever started. Must be called inside a transaction,
     * after the order has been saved.
     */
    public function initializeBusinessEntitlements(
        Order $order,
        Plan $plan,
        User $user,
        ?string $enterprisePurposeCode = null,
        ?string $machineRegionCode = null,
    ): void {
        // SB-ENT-INV-01: enterprise plans require the primary purpose to
        // be fixed on the order before payment; a READY kit is held for
        // 30 minutes inside the same transaction.
        if ($plan->enterprise_purpose_required && $order->period !== Plan::PERIOD_RESET_TRAFFIC) {
            $code = $enterprisePurposeCode;
            if (!$code && $user->enterprise_kit_id) {
                $existingKit = \App\Models\EnterpriseInventoryKit::find($user->enterprise_kit_id);
                $code = $existingKit?->purpose?->code;
            }
            // Model A (D06): resolve through the SKU catalog so batch-1
            // legacy purpose codes (JP_TIKTOK / JP_SHOPPING / HK_TRADE /
            // HK_GENERAL) keep mapping to their model-A SKU and renewals
            // keep finding the customer's original kit.
            $code = \App\Services\Enterprise\EnterpriseSkuCatalog::normalizeCode($code);
            $purpose = $code
                ? \App\Models\EnterprisePurpose::where('code', $code)->where('is_active', true)->first()
                : null;
            if (!$purpose) {
                throw new ApiException(__('Please select the primary purpose for the enterprise plan'));
            }
            $order->enterprise_purpose_code = $purpose->code;
            $order->save();
            app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                ->holdForOrder($order, $purpose, $user);
        }

        // Business plans batch 3: the dedicated-VPS plan cannot become
        // a payable order without a region. The region is snapshotted
        // onto the order (immutable) and the fulfilment record is born
        // in WAITING_PAYMENT inside the same transaction.
        if ($plan->machine_region_required && $order->period !== Plan::PERIOD_RESET_TRAFFIC) {
            $region = \App\Services\Machine\MachineRegionCatalog::normalize($machineRegionCode);
            if (!$region) {
                // Renewals inherit the region of the active fulfilment.
                $active = app(\App\Services\Machine\MachineFulfillmentService::class)
                    ->activeForUser((int) $user->id, (int) $plan->id);
                $region = $active?->region_code;
            }
            if (!$region) {
                throw new ApiException(__('Please select a region for the dedicated-VPS plan'));
            }
            $order->machine_region_code = $region;
            $order->save();
            app(\App\Services\Machine\MachineFulfillmentService::class)
                ->createForOrder($order, $plan, $region, $user);
        }
    }

    public function open(): void
    {
        $this->enterpriseOpenResult = null;
        $this->machineOpenResult = null;
        $gateRejection = null;

        try {
            $openedOrder = DB::transaction(function () use (&$gateRejection) {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PROCESSING);
                if (!$order) {
                    return null;
                }

            if ($order->getRawOriginal('plan_snapshot') === null) {
                Log::warning('order.open.legacy_plan_fallback', [
                    'order_id' => $order->id,
                    'missing_plan_snapshot' => true,
                    'plan_source' => 'current',
                ]);
                $plan = Plan::find($order->plan_id);
                if (!$plan) {
                    throw new \RuntimeException('订阅不存在');
                }
            } else {
                $plan = $order->snapshotPlan();
            }

            HookManager::call('order.open.before', $order);

            $this->user = User::lockForUpdate()->find($order->user_id);
            if (!$this->user) {
                // R2-P3-070 (F-P-26-09): a missing user row used to
                // surface as an uncaught \Error on the next line,
                // leaving the order in PROCESSING with no trace in
                // the fulfilment exception queue. Throwing a
                // RuntimeException rolls the open back and leaves a
                // logged, retryable failure instead.
                Log::error('order.open.user_missing', [
                    'order_id' => $order->id,
                    'user_id' => $order->user_id,
                ]);
                throw new \RuntimeException('Order user not found.');
            }
            // SB-MONEY-007 (money side): snapshot the group the customer
            // currently holds before buyByPeriod() overwrites it with
            // the new plan's template group.
            $previousGroupId = $this->user->group_id;

            // M13-M10-007 (D-3): re-verify surplus_credit and eligible
            // surplus_order_ids against current user and source-order state
            // before crediting balance or discounting source orders.
            $this->applyReverifiedSurplusOnOpen($order);

            // TOPUP-PAID-20261212: a topup order's whole fulfilment
            // is the paid grant — no plan cover, no group change, no
            // period entitlement, no template speed/device writes
            // (guarded below). The enterprise/machine blocks key off
            // fields a topup order never carries, and the open-event
            // map further down has no arm for TYPE_TRAFFIC_TOPUP
            // (default 0), so only the period dispatch and the
            // template-limit writes need the explicit bypass.
            $isTopupOrder = (int) $order->type === Order::TYPE_TRAFFIC_TOPUP;
            if ($isTopupOrder) {
                $this->grantTrafficTopupOrFail($order);
            } else {
                match ((string) $order->period) {
                    Plan::PERIOD_ONETIME => $this->buyByOneTime($plan),
                    Plan::PERIOD_RESET_TRAFFIC => $this->resetTrafficOrFail(),
                    default => $this->buyByPeriod($order, $plan),
                };
            }

            // SB-ENT-INV-01 hard constraint 1: buyByPeriod()/buyByOneTime()
            // just wrote the plan's template group into user.group_id. For
            // enterprise orders the assignment now runs in this same
            // transaction and replaces it with the kit's own group.
            if (!$isTopupOrder && $order->enterprise_purpose_code) {
                $this->enterpriseOpenResult = app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                    ->assignWithinOpen($order, $this->user, $plan);
            }

            // Business plans batch 3: same pattern for the dedicated-VPS
            // plan — advance the fulfilment's SLA clock on payment and
            // restore the dedicated machine group on renewals (buyByPeriod
            // just overwrote it with the plan's template group).
            if (!$isTopupOrder && ($plan->machine_region_required || $order->machine_region_code)) {
                $this->machineOpenResult = app(\App\Services\Machine\MachineFulfillmentService::class)
                    ->assignWithinOpen($order, $this->user, $plan);
            }

            // SB-MONEY-007 (money side): when the new tier did not
            // actually become usable in this open — the enterprise order
            // queued for stock, or the dedicated machine is still
            // awaiting delivery — restore the customer's previous group
            // so the entitlement they still hold keeps working until
            // the new tier is delivered. (Delivery-time group switches
            // already happen inside the assignment/fulfilment services.)
            $newTierWaiting = false;
            if ($order->enterprise_purpose_code && $this->enterpriseOpenResult) {
                $newTierWaiting = ($this->enterpriseOpenResult['intent']->status ?? null)
                    === \App\Models\EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY;
            } elseif (($plan->machine_region_required || $order->machine_region_code)
                && $this->machineOpenResult) {
                $newTierWaiting = $this->machineOpenResult->status
                    !== \App\Models\MachineFulfillment::STATUS_DELIVERED;
            }
            // A first purchase restores null, never the undelivered template.
            if ($newTierWaiting) {
                $this->user->group_id = $previousGroupId;
            }

            // Period-based group entitlement (config/plan_period_groups,
            // user ruling 2026-12-03): buyByPeriod() just wrote the
            // plan's own group; for configured plans a long period
            // upgrades the group for this open (plan 3: half-year and
            // longer -> group 2 with all 44 servers incl. the VIP-only
            // lines). Periods not in the map keep the plan's group, so
            // a shorter-period renewal moves the user back down.
            $periodGroupId = config('plan_period_groups.overrides.' . $order->plan_id . '.' . $order->period);
            // Period overrides apply only to the template, never to a
            // delivered group or a restored group (including null).
            // A fresh kit already owns the group while verification
            // is pending. A renewal returns DELIVERED without a new kit.
            if ($periodGroupId && !$newTierWaiting
                && empty($this->enterpriseOpenResult['delivery_kit_id'])
                && ($this->enterpriseOpenResult['intent']->status ?? null)
                    !== \App\Models\EnterpriseOrderIntent::STATUS_DELIVERED
                && $this->machineOpenResult?->status !== \App\Models\MachineFulfillment::STATUS_DELIVERED) {
                $this->user->group_id = (int) $periodGroupId;
            }

            if (!$isTopupOrder) {
                $this->setSpeedLimit($plan->speed_limit);
                $this->setDeviceLimit($plan->device_limit);
            }

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }

            // Shard B2 (design §4.2): attribution is established in
            // this same transaction — if it cannot be established,
            // ShardException rolls the whole open back (no partial
            // entitlement, no partial attribution, no fake completed
            // state; INV-11 case 1) and the catch below persists the
            // fulfilment exception as compensation. Inert before
            // activation (the service returns null) and for plans
            // that carry no attribution.
            if (!$isTopupOrder) {
                $this->attributeShardOnOpen($order, $plan);
            }

            // SB-MONEY-009: the configured open event (e.g. event 1 =
            // traffic reset) is part of what "opened" means. It used
            // to run AFTER this transaction committed the COMPLETED
            // status, so a failed event reset left a completed order
            // whose mandated reset silently never happened and was
            // never retried. Running it here makes a failure roll the
            // whole open back: the order stays PROCESSING and the
            // order checker retries it, exactly like the in-period
            // resets above.
            $eventId = match ((int) $order->type) {
                Order::TYPE_NEW_PURCHASE => admin_setting('new_order_event_id', 0),
                Order::TYPE_RENEWAL => admin_setting('renew_order_event_id', 0),
                Order::TYPE_UPGRADE => admin_setting('change_order_event_id', 0),
                default => 0,
            };
            if ($eventId) {
                $this->openEvent($eventId);
            }

            $requiresEnterprise = !$isTopupOrder && (bool) $order->enterprise_purpose_code;
            $requiresMachine = !$isTopupOrder && (bool) ($plan->machine_region_required || $order->machine_region_code);
            if (!$this->canCompleteOpen($requiresEnterprise, $requiresMachine)) {
                Log::warning('order.open.blocked_by_completion_whitelist', [
                    'order_id' => $order->id,
                    'trade_no' => $order->trade_no,
                    'requires_enterprise' => $requiresEnterprise,
                    'enterprise_status' => is_array($this->enterpriseOpenResult)
                        ? ($this->enterpriseOpenResult['intent']->status ?? null)
                        : null,
                    'requires_machine' => $requiresMachine,
                    'machine_status' => $this->machineOpenResult instanceof \App\Models\MachineFulfillment
                        ? $this->machineOpenResult->status
                        : null,
                ]);
                $gateRejection = new \RuntimeException('order.open.blocked_by_completion_whitelist');
                throw $gateRejection;
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }

            $this->recordOpenObligations($order);

            return $order;
            });
        } catch (\App\Services\Shard\ShardException $e) {
            $this->enterpriseOpenResult = null;
            $this->machineOpenResult = null;
            // Shard B2 compensation (INV-11): the open has rolled
            // back by now, so the paid-but-unfulfilled order is
            // persisted in the fulfilment exception queue in its own
            // transaction. Idempotent per order — checker retries and
            // callback replays return the existing open row. If this
            // write itself is lost (process death), shard:inspect
            // rediscovers the order (INV-11 case 2). A compensation
            // failure must never mask the original exception.
            try {
                app(\App\Services\Shard\ShardAttributionService::class)->recordException(
                    (int) $this->order->id, (int) $this->order->user_id, $e->reason);
            } catch (\Throwable) {
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->enterpriseOpenResult = null;
            $this->machineOpenResult = null;
            if ($gateRejection !== null && $e === $gateRejection) {
                return;
            }
            throw $e;
        }

        if (!$openedOrder) {
            return;
        }

        $order = $openedOrder;
        $this->order = $order;
        $this->enterpriseOpenResult = null;
        $this->machineOpenResult = null;

        // M13-M10-005 (D-1): immediately drain the durable follow-up obligations
        // recorded inside the transaction above, preserving exact post-commit
        // execution order and semantics while remaining recoverable if interrupted.
        self::drainOpenObligationsForOrder((int) $order->id);

        // SB-MONEY-009: the open event itself now runs inside the
        // transaction above (see the note there); only the hook stays
        // post-commit.
        HookManager::call('order.open.after', $order);
    }

    /**
     * Shard B2: run the attribution step of the open (see the call
     * site in open()). Runs inside open()'s transaction on the
     * already row-locked $this->user. A successful attribution also
     * resolves any open fulfilment exceptions of this order — the
     * order is being fulfilled right now, in this transaction.
     */
    private function attributeShardOnOpen(Order $order, Plan $plan): void
    {
        $service = app(\App\Services\Shard\ShardAttributionService::class);
        $result = $service->ensureAttributionForOpen($this->user, $plan, $order, time());
        if ($result !== null) {
            $service->resolveExceptionsForOrder((int) $order->id, 'system');
        }
    }

    /**
     * M13-M10-005 (D-1): persist post-commit follow-up obligations inside open()'s
     * transaction so any rollback discards them and any post-commit crash leaves
     * them detectable and recoverable.
     */
    private function recordOpenObligations(Order $order): void
    {
        if (!$this->enterpriseOpenResult) {
            return;
        }

        $enterpriseResult = $this->enterpriseOpenResult;
        $intent = $enterpriseResult['intent'] ?? null;

        OrderOpenObligation::firstOrCreate(
            [
                'order_id' => $order->id,
                'type' => OrderOpenObligation::TYPE_ENTERPRISE_POST_OPEN,
            ],
            [
                'payload' => [
                    'intent_id' => $intent?->id,
                    'delivery_kit_id' => $enterpriseResult['delivery_kit_id'] ?? null,
                    'purpose_id' => $enterpriseResult['purpose_id'] ?? null,
                ],
                'status' => OrderOpenObligation::STATUS_PENDING,
                'attempts' => 0,
            ]
        );

        // Tier exclusivity (D06) / SB-MONEY-007: a queued (stock-out) result
        // is NOT instantly usable, so machine supersede obligation is written
        // only when the enterprise assignment is immediately usable.
        $enterpriseWaiting = ($intent->status ?? null)
            === \App\Models\EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY;
        if (!$enterpriseWaiting) {
            OrderOpenObligation::firstOrCreate(
                [
                    'order_id' => $order->id,
                    'type' => OrderOpenObligation::TYPE_MACHINE_SUPERSEDE,
                ],
                [
                    'payload' => [
                        'user_id' => $this->user->id,
                        'reason' => 'customer switched to the dedicated-port tier',
                    ],
                    'status' => OrderOpenObligation::STATUS_PENDING,
                    'attempts' => 0,
                ]
            );
        }
    }

    /**
     * Drain all pending/retryable open obligations for one order in creation
     * order. A single obligation failure never blocks sibling obligations.
     *
     * @return array{processed: int, done: int, failed: int}
     */
    public static function drainOpenObligationsForOrder(int $orderId): array
    {
        $obligations = OrderOpenObligation::where('order_id', $orderId)
            ->whereIn('status', [OrderOpenObligation::STATUS_PENDING, OrderOpenObligation::STATUS_FAILED])
            ->where('attempts', '<', OrderOpenObligation::MAX_ATTEMPTS)
            ->orderBy('id')
            ->get();

        $stats = ['processed' => 0, 'done' => 0, 'failed' => 0];
        foreach ($obligations as $obligation) {
            $stats['processed']++;
            if (self::executeOpenObligation($obligation)) {
                $stats['done']++;
            } elseif (self::$lastObligationOutcome === 'failed') {
                $stats['failed']++;
            } else {
                $stats['skipped'] = ($stats['skipped'] ?? 0) + 1;
            }
        }
        return $stats;
    }

    /**
     * Sweep pending/retryable failed open obligations across orders and emit
     * structured warnings for any obligation pending longer than one hour.
     *
     * @return array{stale_warned: int, processed: int, done: int, failed: int, skipped_backoff: int}
     */
    public static function drainPendingOpenObligations(bool $respectBackoff = true, int $limit = 100): array
    {
        $staleCutoff = now()->subHour();
        $stalePending = OrderOpenObligation::where('status', OrderOpenObligation::STATUS_PENDING)
            ->where('created_at', '<=', $staleCutoff)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $staleWarned = 0;
        foreach ($stalePending as $stale) {
            Log::warning('order.open_obligation.stale_pending', [
                'obligation_id' => $stale->id,
                'order_id' => $stale->order_id,
                'type' => $stale->type,
                'attempts' => (int) $stale->attempts,
            ]);
            $staleWarned++;
        }

        $obligations = OrderOpenObligation::whereIn('status', [OrderOpenObligation::STATUS_PENDING, OrderOpenObligation::STATUS_FAILED])
            ->where('attempts', '<', OrderOpenObligation::MAX_ATTEMPTS)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $stats = [
            'stale_warned' => $staleWarned,
            'processed' => 0,
            'done' => 0,
            'failed' => 0,
            'skipped_backoff' => 0,
        ];
        foreach ($obligations as $obligation) {
            if ($respectBackoff && !$obligation->isDueForRetry()) {
                $stats['skipped_backoff']++;
                continue;
            }
            $stats['processed']++;
            if (self::executeOpenObligation($obligation)) {
                $stats['done']++;
            } elseif (self::$lastObligationOutcome === 'failed') {
                $stats['failed']++;
            } else {
                $stats['skipped'] = ($stats['skipped'] ?? 0) + 1;
            }
        }

        return $stats;
    }

    /**
     * Execute one durable open obligation under a short per-row mutex.
     */
    /** Outcome of the most recent executeOpenObligation() call. */
    public static ?string $lastObligationOutcome = null;

    public static function executeOpenObligation(OrderOpenObligation $obligation): bool
    {
        $lock = Cache::lock("order-open-obligation-{$obligation->id}", 60);
        if (!$lock->get()) {
            // R2-P3-070 (F-P-26-11): lock contention is not a failed
            // execution — nothing ran and no attempt was consumed.
            // It is reported via $lastObligationOutcome so drain
            // statistics can keep it out of the failed count.
            self::$lastObligationOutcome = 'skipped_locked';
            return false;
        }
        self::$lastObligationOutcome = null;

        try {
            $fresh = OrderOpenObligation::find($obligation->id);
            if (!$fresh
                || $fresh->status === OrderOpenObligation::STATUS_DONE
                || (int) $fresh->attempts >= OrderOpenObligation::MAX_ATTEMPTS) {
                self::$lastObligationOutcome = 'skipped_terminal';
                return false;
            }

            try {
                $payload = (array) $fresh->payload;
                match ($fresh->type) {
                    OrderOpenObligation::TYPE_ENTERPRISE_POST_OPEN => self::executeEnterprisePostOpenObligation($payload),
                    OrderOpenObligation::TYPE_MACHINE_SUPERSEDE => self::executeMachineSupersedeObligation($payload),
                    default => throw new \RuntimeException("Unknown order open obligation type: {$fresh->type}"),
                };

                $fresh->attempts = (int) $fresh->attempts + 1;
                $fresh->status = OrderOpenObligation::STATUS_DONE;
                $fresh->last_error = null;
                $fresh->done_at = now();
                $fresh->save();
                self::$lastObligationOutcome = 'done';
                return true;
            } catch (\Throwable $e) {
                $attempts = (int) $fresh->attempts + 1;
                $fresh->attempts = $attempts;
                $fresh->last_error = mb_substr($e->getMessage(), 0, 2000);
                $fresh->status = $attempts >= OrderOpenObligation::MAX_ATTEMPTS
                    ? OrderOpenObligation::STATUS_FAILED
                    : OrderOpenObligation::STATUS_PENDING;
                $fresh->save();
                Log::error('order.open_obligation.drain_failed', [
                    'obligation_id' => $fresh->id,
                    'order_id' => $fresh->order_id,
                    'type' => $fresh->type,
                    'attempts' => $attempts,
                    'status' => $fresh->status,
                    'error' => $e->getMessage(),
                ]);
                self::$lastObligationOutcome = 'failed';
                return false;
            }
        } finally {
            $lock->release();
        }
    }

    private static function executeEnterprisePostOpenObligation(array $payload): void
    {
        $intent = !empty($payload['intent_id'])
            ? \App\Models\EnterpriseOrderIntent::find($payload['intent_id'])
            : null;
        app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
            ->afterOpenCommitted([
                'intent' => $intent,
                'delivery_kit_id' => $payload['delivery_kit_id'] ?? null,
                'purpose_id' => $payload['purpose_id'] ?? null,
            ]);
    }

    private static function executeMachineSupersedeObligation(array $payload): void
    {
        $user = !empty($payload['user_id'])
            ? User::find($payload['user_id'])
            : null;
        if (!$user) {
            return;
        }
        app(\App\Services\Machine\MachineFulfillmentService::class)
            ->supersedeActiveMachine(
                $user,
                (string) ($payload['reason'] ?? 'customer switched to the dedicated-port tier')
            );
    }

    /**
     * M13-M10-002: explicit fail-closed completion gate for business orders.
     */
    private function canCompleteOpen(bool $requiresEnterprise, bool $requiresMachine): bool
    {
        if ($requiresEnterprise) {
            $intent = is_array($this->enterpriseOpenResult)
                ? ($this->enterpriseOpenResult['intent'] ?? null)
                : null;
            $intentStatus = $intent instanceof \App\Models\EnterpriseOrderIntent
                ? ($intent->exists ? $intent->fresh()?->status : $intent->status)
                : null;
            if (!is_string($intentStatus)
                || !in_array($intentStatus, self::COMPLETION_STATUS_WHITELIST['enterprise'], true)) {
                return false;
            }
        }

        if ($requiresMachine) {
            $fulfillment = $this->machineOpenResult;
            // MachineFulfillmentService::markPaid() re-queries under lock into a
            // local variable, leaving assignWithinOpen()'s returned model with
            // the pre-markPaid status; read the persisted row inside open()'s
            // transaction so PAID_PENDING_PURCHASE is observed accurately.
            $fulfillmentStatus = $fulfillment instanceof \App\Models\MachineFulfillment
                ? ($fulfillment->exists ? $fulfillment->fresh()?->status : $fulfillment->status)
                : null;
            if (!is_string($fulfillmentStatus)
                || !in_array($fulfillmentStatus, self::COMPLETION_STATUS_WHITELIST['machine'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * M13-M10-007 (D-3): recompute surplus on open() using a scratch replica
     * of the order so creation-period fields (total_amount, surplus_amount,
     * surplus_credit) remain untouched while actual balance credit and
     * STATUS_DISCOUNTED source-order marking reflect current state.
     */
    private function applyReverifiedSurplusOnOpen(Order $order): void
    {
        if ((int) $order->surplus_credit <= 0 && empty($order->surplus_order_ids)) {
            return;
        }

        $probeOrder = $order->replicate();
        $probeOrder->id = $order->id;
        $probeOrder->surplus_amount = 0;
        $probeOrder->surplus_credit = 0;
        $probeOrder->surplus_order_ids = [];

        $this->getSurplusValue($this->user, $probeOrder);

        $createdCredit = max(0, (int) ($order->surplus_credit ?? 0));
        if ($createdCredit > 0) {
            $createdSurplusAmount = max(0, (int) ($order->surplus_amount ?? 0));
            $reverifiedSurplusAmount = max(0, (int) ($probeOrder->surplus_amount ?? 0));
            // setOrderType() sets total_amount = 0 when surplus_amount >= total_amount,
            // so the pre-surplus order price is (created_surplus_amount - created_credit).
            $preSurplusOrderAmount = max(0, $createdSurplusAmount - $createdCredit) + max(0, (int) $order->total_amount);
            $effectiveCredit = min(
                $createdCredit,
                max(0, min($createdSurplusAmount, $reverifiedSurplusAmount) - $preSurplusOrderAmount)
            );

            if ($effectiveCredit !== $createdCredit) {
                Log::warning('order.open.surplus_credit_reverified', [
                    'order_id' => $order->id,
                    'created_credit' => $createdCredit,
                    'effective_credit' => $effectiveCredit,
                    'diff' => $effectiveCredit - $createdCredit,
                    'created_surplus_amount' => $createdSurplusAmount,
                    'reverified_surplus_amount' => $reverifiedSurplusAmount,
                ]);
            }

            if ($effectiveCredit > 0) {
                $this->user->balance += $effectiveCredit;
            }
        }

        if (!empty($order->surplus_order_ids)) {
            $createdIds = array_values(array_unique(array_map('intval', (array) $order->surplus_order_ids)));
            $reverifiedIds = array_values(array_unique(array_map('intval', (array) ($probeOrder->surplus_order_ids ?? []))));
            $eligibleIds = array_values(array_intersect($createdIds, $reverifiedIds));
            if (!empty($eligibleIds)) {
                Order::whereIn('id', $eligibleIds)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
            }
        }
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ($user->plan_id !== NULL && $order->plan_id !== $user->plan_id && ($user->expired_at > time() || $user->expired_at === NULL)) {
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $order->type = Order::TYPE_UPGRADE;
            // SURPLUS-RETIRED-20261221 (owner ruling 2026-12-21): the
            // old-plan surplus offset （折抵） is discontinued. A plan
            // change is a fresh purchase at full price — no surplus is
            // computed, credited or netted here any more, so new orders
            // never carry surplus_amount / surplus_credit /
            // surplus_order_ids. Orders created before the retirement
            // keep their recorded surplus fields; open() still honours
            // them via applyReverifiedSurplusOnOpen() (legacy path).
        } else if (($user->expired_at === null || $user->expired_at > time()) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        // SB-MONEY-011: integer-cent percentage math, and the combined
        // discount (coupon + VIP) is capped at the order's original
        // total — stacking the two used to drive total_amount negative
        // and get the order rejected at checkout.
        if ($user->discount) {
            $vipDiscount = \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, $user->discount);
            if ($vipDiscount === null) {
                Log::error('order.vip_discount.invalid_percent', [
                    'order_id' => $order->id,
                    'trade_no' => $order->trade_no,
                    'user_id' => $user->id,
                    'total_amount' => (int) $order->total_amount,
                    'discount' => $user->discount,
                ]);
                throw new ApiException(__('Invalid discount configuration'));
            }
            $order->discount_amount = (int) $order->discount_amount + $vipDiscount;
        }
        if ((int) $order->discount_amount > (int) $order->total_amount) {
            $order->discount_amount = (int) $order->total_amount;
        }
        $order->total_amount = (int) $order->total_amount - (int) $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        // Admin assignment bypasses createFromRequest(). This is its
        // last shared service call before INSERT, even without an inviter.
        if (!$order->exists && $order->plan_snapshot === null) {
            $order->freezePlan(Plan::lockForUpdate()->findOrFail($order->plan_id));
        }
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        // SB-MONEY-011: integer-cent commission (was a float product
        // fed into an integer column).
        if ($inviter->commission_rate) {
            $commissionPercent = $inviter->commission_rate;
            $commissionSource = 'inviter.commission_rate';
        } else {
            $commissionPercent = admin_setting('invite_commission', 10);
            $commissionSource = 'admin_setting.invite_commission';
        }
        $commissionBalance = \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, $commissionPercent);
        if ($commissionBalance === null) {
            Log::error('order.invite_commission.invalid_percent', [
                'order_id' => $order->id,
                'trade_no' => $order->trade_no,
                'user_id' => $user->id,
                'inviter_id' => $inviter->id,
                'total_amount' => (int) $order->total_amount,
                'source' => $commissionSource,
                'percent' => $commissionPercent,
            ]);
            throw new ApiException(__('Invalid commission rate'));
        }
        $order->commission_balance = $commissionBalance;
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    protected function getSurplusValue(User $user, Order $order)
    {
        if ($user->expired_at === NULL) {
            $lastOneTimeOrder = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->orderBy('id', 'DESC')
                ->first();
            if (!$lastOneTimeOrder)
                return;

            // M13-M10-008 (D-4): price one-time surplus from the source order's
            // original purchased quota (plan_snapshot.transfer_enable), rather than
            // mutable user/plan transfer_enable. Legacy orders lacking plan_snapshot
            // (SQL NULL) fall back to the source plan's current transfer_enable.
            if ($lastOneTimeOrder->getRawOriginal('plan_snapshot') === null) {
                Log::warning('order.surplus.legacy_plan_fallback', [
                    'order_id' => $order->id,
                    'source_order_id' => $lastOneTimeOrder->id,
                    'user_id' => $user->id,
                    'plan_id' => $lastOneTimeOrder->plan_id,
                    'missing_plan_snapshot' => true,
                    'plan_source' => 'current',
                ]);
                $originPlan = Plan::find($lastOneTimeOrder->plan_id);
            } else {
                $originPlan = $lastOneTimeOrder->snapshotPlan();
            }

            $originQuotaBytes = (int) ($originPlan?->transfer_enable ?? 0) * 1073741824;
            $originQuotaGb = Helper::transferToGB($originQuotaBytes);
            if ($originQuotaGb <= 0)
                return;

            // TRAFFIC-TOPUP-20261208 (SPEC §5) & R2 (M-05): preserve consistent
            // locking reads on User and active topup grants. Because topup grants
            // only increment user.transfer_enable and never enter origin_quota_gb,
            // free/paid topup bytes are structurally excluded from the surplus base
            // and must not be subtracted from origin_quota_gb.
            $lockedUser = User::where('id', $user->id)
                ->lockForUpdate()
                ->first(['transfer_enable', 'u', 'd']);
            // R2-P3-070 (F-P-26-08): this call is a LOCKING read, not
            // a discarded computation — with currentRead: true it
            // takes lockForUpdate() on the user's applied topup rows
            // inside the surrounding transaction, serialising the
            // surplus basis against concurrent topup grants. The
            // returned bytes are intentionally NOT subtracted from
            // origin_quota_gb (topup bytes never enter that base, see
            // the TRAFFIC-TOPUP comment above); the value is captured
            // and asserted so the guarantee has a visible landing
            // point instead of resting on an invisible side effect.
            $activeTopupBytes = TrafficTopupService::activeAmountBytes($user, currentRead: true);
            if ($activeTopupBytes < 0) {
                throw new \RuntimeException('Traffic topup locking read returned a negative total.');
            }

            $paidTotalAmount = ($lastOneTimeOrder->total_amount + $lastOneTimeOrder->balance_amount);
            if (!$paidTotalAmount)
                return;

            // Approximation: user-level cumulative (u + d) is used as consumed
            // traffic because per-order traffic consumption has no separate ledger.
            $usedBytes = ($lockedUser && !$user->isDirty(['u', 'd']))
                ? ((int) $lockedUser->u + (int) $lockedUser->d)
                : ((int) $user->u + (int) $user->d);
            // R2-P3-070 (F-P-26-07): integer-cents discipline like the
            // rest of this file's money paths — surplus is
            // paidTotal * unusedBytes / quotaBytes computed in
            // integers (intdiv truncation toward zero, the same
            // direction as the former (int) cast), never via a float
            // unit price that loses precision on large amounts.
            $originQuotaBytesInt = (int) $originQuotaBytes;
            $notUsedBytes = max(0, $originQuotaBytesInt - $usedBytes);
            $order->surplus_amount = $originQuotaBytesInt > 0
                ? intdiv((int) $paidTotalAmount * $notUsedBytes, $originQuotaBytesInt)
                : 0;
            // TOPUP-PAID-20261212: topup orders are not plan value —
            // they must never be marked discounted by an upgrade, or
            // their (already granted) records would point at a
            // discounted order.
            $order->surplus_order_ids = Order::where('user_id', $user->id)
                ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_TRAFFIC_TOPUP])
                ->where('status', Order::STATUS_COMPLETED)
                ->pluck('id')
                ->all();
        } else {
            $orders = Order::query()
                ->where('user_id', $user->id)
                // TOPUP-PAID-20261212: a ¥10 topup order is not
                // subscription value — counting it here would
                // inflate the upgrade credit base with money that
                // bought bytes, not months.
                ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_ONETIME, Plan::PERIOD_TRAFFIC_TOPUP])
                ->where('status', Order::STATUS_COMPLETED)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            if ($orders->isEmpty()) {
                $order->surplus_amount = 0;
                $order->surplus_order_ids = [];
                return;
            }

            // SB-MONEY-006: only the current continuous subscription
            // segment still carries unconsumed entitlement. Orders from
            // an earlier, fully lapsed subscription inflated the credit
            // base (and were then marked discounted) even though their
            // value was already consumed. Replay the orders in order:
            // a new segment starts whenever an order was paid after the
            // running expiry of all previous ones had already passed.
            $segmentStart = 0;
            $runningExpiry = 0;
            foreach ($orders as $index => $segmentOrder) {
                $paidAt = (int) ($segmentOrder->paid_at ?: 0);
                if (!$paidAt) {
                    $createdAt = $segmentOrder->created_at;
                    $paidAt = $createdAt instanceof \DateTimeInterface
                        ? $createdAt->getTimestamp()
                        : (int) $createdAt;
                }
                if ($paidAt > $runningExpiry) {
                    $segmentStart = $index;
                }
                $months = self::STR_TO_TIME[PlanService::getPeriodKey($segmentOrder->period)] ?? 0;
                $runningExpiry = Carbon::createFromTimestamp(max($paidAt, $runningExpiry))
                    ->addMonths($months)->timestamp;
            }
            if ($segmentStart > 0) {
                $orders = $orders->slice($segmentStart)->values();
            }

            $orderAmountSum = $orders->sum(fn($item) => $item->total_amount + $item->balance_amount + $item->surplus_amount - $item->surplus_credit);
            $orderMonthSum = $orders->sum(fn($item) => self::STR_TO_TIME[PlanService::getPeriodKey($item->period)] ?? 0);
            // F-P-26-02: $orders->min('created_at') returns the Eloquent
            // date-cast value (a Carbon object), not an int. Normalise it
            // to a unix timestamp before the subtraction below — int minus
            // Carbon throws TypeError on PHP 8, which escaped open()'s
            // surplus re-verification and stranded legacy surplus orders
            // in STATUS_PROCESSING forever.
            $firstOrderAtRaw = $orders->min('created_at');
            $firstOrderAt = $firstOrderAtRaw instanceof \DateTimeInterface
                ? $firstOrderAtRaw->getTimestamp()
                : (int) $firstOrderAtRaw;
            // SB-AUD-009: the authoritative expiry is the user's real
            // expired_at. Reconstructing it from historical orders (first
            // order + summed months) drifts whenever expiry was extended,
            // shortened or granted outside the order flow, and silently
            // zeroed the surplus credit in those cases.
            $expiredAt = Carbon::createFromTimestamp($user->expired_at);

            $now = now();
            $totalSeconds = $expiredAt->timestamp - $firstOrderAt;
            $remainSeconds = max(0, $expiredAt->timestamp - $now->timestamp);
            $cycleRatio = $totalSeconds > 0 ? $remainSeconds / $totalSeconds : 0;

            $plan = Plan::find($user->plan_id);
            $totalTraffic = $plan?->transfer_enable * $orderMonthSum;
            $usedTraffic = Helper::transferToGB($user->u + $user->d);
            $remainTraffic = max(0, $totalTraffic - $usedTraffic);
            $trafficRatio = $totalTraffic > 0 ? $remainTraffic / $totalTraffic : 0;

            $ratio = $cycleRatio;
            if (admin_setting('change_order_event_id', 0) == 1) {
                $ratio = min($cycleRatio, $trafficRatio);
            }


            $order->surplus_amount = (int) max(0, $orderAmountSum * $ratio);
            $order->surplus_order_ids = $orders->pluck('id')->all();
        }
    }

    public const PAYMENT_APPLIED = 'applied';
    public const PAYMENT_REPLAY = 'replay';
    public const PAYMENT_ALREADY_PAID = 'already_paid';
    public const PAYMENT_CANCELLED = 'cancelled';
    public const PAYMENT_FAILED = 'failed';

    public function applyVerifiedPayment(VerifiedPaymentFact $fact): string
    {
        $settlement = app(PaymentSettlement::class);
        $apply = function () use ($fact, $settlement) {
            $this->order = $this->lockCurrentOrder() ?? throw new \RuntimeException('Order not found');
            return $settlement->settle($this->order, $fact);
        };
        try {
            [$result, $verdict, $paused] = DB::transaction($apply, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // A concurrent writer may win after the absence check. Re-read the
            // committed owner under lock, without repeating the remote query.
            [$result, $verdict, $paused] = DB::transaction($apply, 3);
        }

        $order = $this->order;
        DB::afterCommit(function () use ($order, $settlement, $fact, $result, $verdict, $paused) {
            try {
                $settlement->alert($order, $fact, $result, $verdict, $paused);
            } catch (\Throwable $e) {
                Log::error('Payment alert failed', ['exception' => $e::class]);
            }
            if ($result === self::PAYMENT_APPLIED) {
                OrderHandleJob::dispatchSync($order->trade_no);
            }
        });
        return $result;
    }
    /**
     * M13-M10-002: single explicit allowlist of assignment outcomes
     * that permit OrderService::open() to complete a business order.
     * Unenumerated or null outcomes fail closed and keep the order
     * in STATUS_PROCESSING.
     */
    public const COMPLETION_STATUS_WHITELIST = [
        'enterprise' => [
            \App\Models\EnterpriseOrderIntent::STATUS_DELIVERED,
            \App\Models\EnterpriseOrderIntent::STATUS_RESERVED,
            \App\Models\EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
        ],
        'machine' => [
            \App\Models\MachineFulfillment::STATUS_DELIVERED,
            \App\Models\MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
            \App\Models\MachineFulfillment::STATUS_PURCHASING,
            \App\Models\MachineFulfillment::STATUS_WAITING_IP,
            \App\Models\MachineFulfillment::STATUS_WAITING_INSTALL,
            \App\Models\MachineFulfillment::STATUS_INSTALLING,
            \App\Models\MachineFulfillment::STATUS_VERIFYING,
        ],
    ];

    public function paid(string $callbackNo, ?array $paymentEvidence = null): bool
    {
        // R2-P3-070 (F-P-26-03): "paid" means the money side actually
        // settled (applied now, a replay of the same callback, or an
        // earlier verified payment). A CANCELLED result means the
        // order was cancelled before payment — it must never read as
        // paid to a caller using paid() as a fulfilment basis.
        return in_array($this->applyPayment($callbackNo, $paymentEvidence),
            [self::PAYMENT_APPLIED, self::PAYMENT_REPLAY, self::PAYMENT_ALREADY_PAID], true);
    }

    // E2 and E3 have independent trust anchors. Legacy evidence remains
    // available for compatibility until enforcement, never for Guest notify.
    public function applyPayment(string $callbackNo, ?array $paymentEvidence = null, ?array $manual = null): string
    {
        try {
            [$order, $result] = DB::transaction(function () use ($callbackNo, $paymentEvidence, $manual) {
                $order = $this->lockCurrentOrder();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                // BALANCE-CAP-20261221: the evidence-less balance/free
                // path may only fulfil an order whose balance portion
                // is actually settled — either the order never had one
                // (fully discounted / zero-price), or the deduction
                // verifiably happened (checkout settlement marker, or a
                // legacy creation-time deduction in the balance
                // ledger). Before this gate, any pending order whose
                // recorded total_amount reached 0 completed on the
                // strength of its creation-time fields alone, with no
                // re-verification that the user's balance ever covered
                // the recorded balance_amount.
                $balance = $paymentEvidence === null && (int) $order->total_amount === 0
                    && $callbackNo === $order->trade_no
                    && ((int) ($order->balance_amount ?? 0) === 0
                        || $this->balanceDeductionExists($order));
                // R2-P3-070 (F-P-26-04): the manual path's in-file
                // credentials are validated, not merely present: the
                // note must be a non-empty string and admin_id a
                // positive integer (the caller's authenticated admin
                // id). Anything else in $manual is discarded — only
                // the whitelisted fields below may reach the audit
                // event, so the operator attribution cannot be padded
                // or reshaped by the caller.
                $manualNote = $manual['note'] ?? null;
                $manualAdminId = $manual['admin_id'] ?? null;
                // admin_id shape: a positive int (the authenticated
                // admin), or null when the calling admin route could
                // not resolve a user object (the pinned controller
                // contract — Admin OrderController is admin-route
                // guarded; MoneyBatch1FixTest calls it with a bare
                // request). Any other shape (string/object/negative)
                // is caller-forged and rejected.
                $adminIdShapeOk = $manualAdminId === null
                    || (is_int($manualAdminId) && $manualAdminId > 0);
                $admin = $paymentEvidence === null && $manual !== null
                    && is_string($manualNote) && trim($manualNote) !== ''
                    && $adminIdShapeOk
                    && $callbackNo === 'manual_operation_' . $order->trade_no;
                $releaseState = app(PaymentReleaseStateService::class)->current(true);
                if (!$balance && !$admin && in_array($releaseState,
                    [PaymentReleaseState::ENFORCED, PaymentReleaseState::PAUSED_SAFE], true)) {
                    return [$order, self::PAYMENT_FAILED];
                }
                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return [$order, match (true) {
                        (int) $order->status === Order::STATUS_CANCELLED => self::PAYMENT_CANCELLED,
                        (string) $order->callback_no === $callbackNo => self::PAYMENT_REPLAY,
                        default => self::PAYMENT_ALREADY_PAID,
                    }];
                }
                if ($paymentEvidence !== null) {
                    $this->assertPaymentEvidenceReconciles($order, $paymentEvidence);
                } elseif (!$balance && !$admin) {
                    // FIX-P4 (F-P-26-1): fail closed in EVERY release state.
                    // A pending order is fulfilled only on reconciled
                    // payment evidence, the balance/free path, or the
                    // admin manual path. The release state (OBSERVATION
                    // included) may only affect alerting/recording here;
                    // it must never let an evidence-less call fulfil.
                    Log::warning('Payment rejected: no payment evidence', [
                        'order_id' => $order->id,
                        'trade_no' => $order->trade_no,
                        'release_state' => $releaseState->value,
                    ]);
                    return [$order, self::PAYMENT_FAILED];
                }

                $order->status = Order::STATUS_PROCESSING;
                $order->paid_at = time();
                $order->callback_no = $callbackNo;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }

                if ($admin) {
                    PaymentEvents::append($order->id, PaymentSource::RECONCILIATION, 'MANUAL_PAID',
                        ['kind' => 'manual_paid', 'note' => $manualNote, 'admin_id' => $manualAdminId]);
                }
                return [$order, self::PAYMENT_APPLIED];
            });

            $this->order = $order;

            if ($result === self::PAYMENT_APPLIED) {
                OrderHandleJob::dispatchSync($order->trade_no);
            }
        } catch (\Throwable $e) {
            // R2-P3-070 (F-P-26-05): \Error (TypeError/ValueError)
            // inside the transaction must converge on the same
            // PAYMENT_FAILED contract as \Exception — the DB
            // transaction has already rolled back either way.
            Log::error($e);
            return self::PAYMENT_FAILED;
        }
        return $result;
    }

    /**
     * D-P1-15: throw unless the gateway-reported evidence reconciles
     * with the locked order row. Runs inside applyPayment()'s
     * transaction, so the decision and the status migration are atomic.
     */
    private function assertPaymentEvidenceReconciles(Order $order, array $evidence): void
    {
        $reportedTradeNo = $evidence['trade_no'] ?? null;
        if (!is_string($reportedTradeNo) || $reportedTradeNo === ''
            || $reportedTradeNo !== (string) $order->trade_no) {
            throw new \RuntimeException('Payment evidence trade_no is not bound to this order.');
        }
        $reportedCurrency = $evidence['paid_currency'] ?? null;
        if (!is_string($reportedCurrency) || strtoupper($reportedCurrency) !== 'CNY') {
            throw new \RuntimeException('Payment evidence currency is missing or not CNY.');
        }
        if (!isset($evidence['paid_amount_cents']) || !is_numeric($evidence['paid_amount_cents'])) {
            throw new \RuntimeException('Payment evidence amount is missing.');
        }
        $paidAmountCents = (int) $evidence['paid_amount_cents'];
        $payableAmounts = [(int) $order->total_amount + (int) ($order->handling_amount ?? 0)];
        foreach (OrderPaymentAttempt::where('order_id', $order->id)->pluck('payable_cents') as $attemptPayable) {
            $payableAmounts[] = (int) $attemptPayable;
        }
        if (!in_array($paidAmountCents, $payableAmounts, true)) {
            throw new \RuntimeException('Payment evidence amount does not reconcile with this order.');
        }
    }

    public function cancel(): bool
    {
        try {
            $cancelledOrder = DB::transaction(function () {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PENDING);
                if (!$order) {
                    return null;
                }

                HookManager::call('order.cancel.before', $order);

                $order->status = Order::STATUS_CANCELLED;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }
                // SB-MONEY-010: creating the order consumed one unit of
                // the coupon's global limit_use; cancelling (user- or
                // timeout-initiated — both funnel through here) must
                // release it, or limited coupons are exhausted by
                // orders that never transacted. Exactly-once is
                // structural: this block only runs on the guarded
                // PENDING -> CANCELLED transition under the row lock.
                if ($order->coupon_id) {
                    $coupon = \App\Models\Coupon::whereKey($order->coupon_id)
                        ->lockForUpdate()
                        ->first();
                    if ($coupon && $coupon->limit_use !== null) {
                        $coupon->limit_use = (int) $coupon->limit_use + 1;
                        if (!$coupon->save()) {
                            throw new \RuntimeException('Failed to release coupon usage.');
                        }
                    }
                }
                // BALANCE-CAP-20261221: refund the balance portion only
                // when it was actually deducted. Orders whose balance
                // split was recorded at creation but never settled at
                // checkout hold no balance money, so cancelling them
                // must credit nothing — the previous unconditional
                // refund let a cancel mint balance whenever the
                // recorded balance_amount exceeded what the user had
                // truly paid in (the cancel-then-recreate recycling
                // behind order 2026122114120189210986795).
                if ($order->balance_amount && $this->balanceDeductionExists($order)) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \RuntimeException('Failed to add balance.');
                    }
                }

                // M13-M10-006 (D-2): release enterprise kit hold and cancel
                // WAITING_PAYMENT machine fulfilment inside the same transaction
                // so any release failure rolls back the cancel atomically.
                $intent = \App\Models\EnterpriseOrderIntent::where('order_id', $order->id)->first();
                if ($intent) {
                    app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                        ->releaseHold($intent, 'order cancelled');
                }

                app(\App\Services\Machine\MachineFulfillmentService::class)
                    ->cancelForOrder($order);

                return $order;
            });

            if (!$cancelledOrder) {
                return false;
            }

            $this->order = $cancelledOrder;

            HookManager::call('order.cancel.after', $cancelledOrder);
            return true;
        } catch (\Throwable $e) {
            // R2-P3-070 (F-P-26-05): same convergence as applyPayment().
            Log::error($e);
            return false;
        }
    }

    private function setSpeedLimit($speedLimit)
    {
        $this->user->speed_limit = $speedLimit;
    }

    private function setDeviceLimit($deviceLimit)
    {
        $this->user->device_limit = $deviceLimit;
    }

    /**
     * SB-AUD-008: performReset() reports failure by returning false (it
     * swallows the exception). The order flow must not ignore that: a
     * purchase whose traffic reset failed must not complete, so turn
     * the failure into an exception and let the surrounding transaction
     * roll the whole open back (the order stays PROCESSING and is
     * retried by the order checker instead of completing half-applied).
     */
    /**
     * TOPUP-PAID-20261212: the paid counterpart of
     * resetTrafficOrFail() (SB-AUD-008 pattern) — a grant failure
     * must not complete the order. Throwing rolls the whole open
     * back: the order stays PROCESSING and is retried by the order
     * checker; the payment itself is never re-taken, because
     * applyPayment() dispatches the open only on the
     * PENDING -> PROCESSING transition.
     */
    private function grantTrafficTopupOrFail(Order $order): void
    {
        $granted = app(TrafficTopupService::class)
            ->grantPaidTopup($this->user, $order);
        if (!$granted) {
            throw new \RuntimeException('流量追加发放失败，订单开通中止');
        }
    }

    private function resetTrafficOrFail(?TrafficResetService $resetService = null): void
    {
        $resetService ??= app(TrafficResetService::class);
        if (!$resetService->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
            throw new \RuntimeException('流量重置失败，订单开通中止');
        }
    }

    private function buyByPeriod(Order $order, Plan $plan)
    {
        // COVER-20261221 (owner ruling 2026-12-21): EVERY period
        // purchase covers the current subscription — the plan is
        // replaced, traffic usage resets to the new plan's base, and
        // the expiry is purchase-time + the new period. Nothing stacks
        // and nothing carries over: no remaining-term extension on
        // renewal (previously getTime() extended from the old
        // expired_at) and no used-traffic carry-over on renewal /
        // upgrade (previously the reset only ran for new purchases
        // and one-time conversions).
        //
        // TRAFFIC-TOPUP R2 (M-01/M-03, GPT option ③ — explicit intent,
        // never inferred from transfer_enable values): this method
        // overwrites transfer_enable with the new plan's authoritative
        // base. Declare that intent before the overwrite: deposit the
        // TE-cover intent as a static one-shot mark keyed by user id
        // on TrafficTopupService (markTeCoverForUser), which the
        // reset that runs next consumes, so the reset closes live
        // topup grants as superseded and leaves the new base
        // untouched (any value — including one numerically equal
        // to the old base + grant). A reset now always follows, so
        // the former no-reset branch (closing grants in place via
        // supersedeAppliedRecords) is gone.
        TrafficTopupService::markTeCoverForUser((int) $this->user->id);
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        try {
            $this->resetTrafficOrFail();
        } finally {
            // performReset() consumes the mark; clearing again
            // here only matters when the reset never consumed it
            // (a test double, or a failure before entry) — a
            // stale mark must not leak into this user's next
            // unrelated reset in the same process.
            TrafficTopupService::clearTeCoverForUser((int) $this->user->id);
        }
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = $this->getTime($order->period, time());
    }

    private function buyByOneTime(Plan $plan)
    {
        $this->resetTrafficOrFail();
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = NULL;
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int $timestamp
     * @return int
     * @throws ApiException
     */
    private function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $timestamp = $timestamp < time() ? time() : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);

        if (isset(self::STR_TO_TIME[$periodKey])) {
            $months = self::STR_TO_TIME[$periodKey];
            return Carbon::createFromTimestamp($timestamp)->addMonths($months)->timestamp;
        }

        throw new ApiException('无效的套餐周期');
    }

    private function openEvent($eventId)
    {
        switch ((int) $eventId) {
            case 0:
                break;
            case 1:
                $this->resetTrafficOrFail();
                break;
            default:
                // R2-P3-070 (F-P-26-06): an unknown configured event
                // id used to be a silent no-op while the order still
                // completed — the SB-MONEY-009 comment above makes the
                // configured event part of "opened" semantics, so a
                // misconfiguration must at least be visible.
                Log::warning('order.open_event.unknown', [
                    'order_id' => $this->order->id ?? null,
                    'event_id' => (int) $eventId,
                ]);
                break;
        }
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * BALANCE-CAP-20261221: record the intended balance/gateway split
     * for a freshly created order. This NO LONGER moves money. The
     * balance portion is a proposal capped at the user's current
     * balance (balance_amount = min(balance, payable)); the actual
     * deduction happens atomically at checkout in
     * settleBalanceAtCheckout(), which re-reads the balance under the
     * user row lock and re-caps against it.
     *
     * Deducting at creation (the previous behaviour of the removed
     * handleUserBalance()) let a pending order's recorded
     * balance_amount drift away from the user's real funds: a
     * cancel-refund of a previous order transiently inflated the
     * balance the creation check read, so order
     * 2026122114120189210986795 recorded balance_amount 25908 against
     * a standing balance of 25000 with total_amount 0 — a ¥0 checkout
     * the user's balance never covered.
     */
    protected function applyBalanceSplit(User $user): void
    {
        $fromBalance = min((int) $user->balance, (int) $this->order->total_amount);
        if ($fromBalance <= 0) {
            return;
        }
        $this->order->balance_amount = $fromBalance;
        $this->order->total_amount = (int) $this->order->total_amount - $fromBalance;
    }

    /**
     * BALANCE-CAP-20261221: settle the order's balance portion at
     * checkout. Idempotent and fail-closed:
     *  - no balance portion recorded -> nothing to settle;
     *  - already settled (settlement marker set, or a legacy
     *    creation-time deduction proven from the balance ledger) ->
     *    no-op success; the marker is stamped for later fast-path
     *    checks so a legacy order is never deducted twice;
     *  - otherwise the user's CURRENT balance is re-read under the
     *    user row lock and the deduction is capped at
     *    min(current balance, recorded balance_amount); any shortfall
     *    moves back into total_amount so it is collected through the
     *    payment gateway instead of silently vanishing;
     *  - the deduction goes through UserService::addBalance() with a
     *    per-order idempotency key, so concurrent or repeated
     *    checkouts can never deduct twice; if the deduction cannot be
     *    made, the settlement transaction rolls back and checkout
     *    fails — the order is never fulfilled on unsettled balance.
     */
    public function settleBalanceAtCheckout(): bool
    {
        try {
            return DB::transaction(function (): bool {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PENDING);
                if (!$order) {
                    // Paid or cancelled in a race: nothing to settle,
                    // and checkout must not proceed on this instance.
                    return false;
                }
                $this->order = $order;

                if ((int) ($order->balance_amount ?? 0) <= 0) {
                    return true;
                }
                if ($this->balanceDeductionExists($order)) {
                    if ($order->balance_deducted_at === null) {
                        $order->balance_deducted_at = (int) $order->getRawOriginal('created_at');
                        if (!$order->save()) {
                            throw new \RuntimeException('Failed to save order balance settlement marker.');
                        }
                    }
                    return true;
                }

                $user = User::lockForUpdate()->find($order->user_id);
                if (!$user) {
                    return false;
                }
                $fromBalance = min((int) $user->balance, (int) $order->balance_amount);
                if ($fromBalance > 0) {
                    $userService = app(UserService::class);
                    if (!$userService->addBalance(
                        (int) $order->user_id,
                        -$fromBalance,
                        'order_checkout_balance',
                        'order.balance_settle:' . $order->trade_no,
                        'order-balance:' . $order->trade_no
                    )) {
                        throw new \RuntimeException('Failed to deduct balance at checkout.');
                    }
                }
                $shortfall = (int) $order->balance_amount - $fromBalance;
                $order->balance_amount = $fromBalance;
                $order->total_amount = (int) $order->total_amount + $shortfall;
                $order->balance_deducted_at = time();
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order balance settlement.');
                }
                return true;
            });
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
    }

    /**
     * BALANCE-CAP-20261221: has this order's balance portion actually
     * been deducted from the user's balance? True when the checkout
     * settlement marker (balance_deducted_at) is set, when the ledger
     * carries this order's checkout deduction (idempotency key), or
     * when it carries a legacy creation-time deduction by the
     * pre-20261221 handleUserBalance that is uniquely attributable
     * to this order (F-P-26-01: exactly one matching ledger row and
     * exactly one possible claimant order; ambiguous matches fail
     * closed). Gates the refund in
     * cancel() and the evidence-less free path in applyPayment().
     */
    public function balanceDeductionExists(Order $order): bool
    {
        if ((int) ($order->balance_amount ?? 0) <= 0) {
            return false;
        }
        if ($order->balance_deducted_at !== null) {
            return true;
        }
        if (BalanceLog::where('idempotency_key', 'order-balance:' . $order->trade_no)->exists()) {
            return true;
        }
        // F-P-26-01: the legacy branch below is NOT order-bound evidence
        // on its own — a pre-20261221 handleUserBalance ledger row carries
        // no order reference, so any same-amount legacy deduction inside
        // the time window could previously impersonate this order's
        // deduction (minting a cancel() refund, or fulfilling an order
        // whose balance was never deducted). Accept the legacy row only
        // when the attribution is unique in BOTH directions: exactly one
        // matching ledger row in this order's window, and exactly one
        // order of this user with the same balance_amount whose creation
        // window could claim that row. Any ambiguity fails closed.
        $createdAt = (int) $order->getRawOriginal('created_at');
        $legacyRows = BalanceLog::where('user_id', $order->user_id)
            ->where('delta', -(int) $order->balance_amount)
            ->where('source_ref', 'like', '%handleUserBalance%')
            ->whereBetween('created_at', [$createdAt - 10, $createdAt + 120])
            ->get(['id', 'created_at']);
        if ($legacyRows->count() !== 1) {
            return false;
        }
        $legacyAt = (int) $legacyRows->first()->getRawOriginal('created_at');
        $claimants = Order::where('user_id', $order->user_id)
            ->where('balance_amount', (int) $order->balance_amount)
            ->whereBetween('created_at', [$legacyAt - 120, $legacyAt + 10])
            ->count();
        return $claimants === 1;
    }
}
