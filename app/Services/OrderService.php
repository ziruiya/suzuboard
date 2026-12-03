<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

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

            $newPeriod = PlanService::getPeriodKey($period);

            // Convert each component at the existing money boundary and add in integer cents.
            $priceCents = \App\Utils\MoneyAmount::priceToCents(optional($plan->prices)[$newPeriod]);
            $surcharge = null;
            if ($humanService
                && (int) $plan->id === (int) config('human_service.plan_id', 3)
                && $newPeriod !== Plan::PERIOD_RESET_TRAFFIC) {
                $surcharge = config('human_service.surcharges')[$newPeriod] ?? null;
            }

            $surchargeCents = $surcharge === null ? 0 : \App\Utils\MoneyAmount::priceToCents($surcharge);
            if ($priceCents === null || $surchargeCents === null || $priceCents > PHP_INT_MAX - $surchargeCents) {
                throw new ApiException(__('Subscription price is invalid'));
            }

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => $priceCents + $surchargeCents,
                'human_service' => $surcharge !== null,
            ]);

            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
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
        $openedOrder = DB::transaction(function () {
            $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PROCESSING);
            if (!$order) {
                return null;
            }

            $plan = Plan::find($order->plan_id);
            if (!$plan) {
                throw new \RuntimeException('订阅不存在');
            }

            HookManager::call('order.open.before', $order);

            $this->user = User::lockForUpdate()->find($order->user_id);
            // SB-MONEY-007 (money side): snapshot the group the customer
            // currently holds before buyByPeriod() overwrites it with
            // the new plan's template group.
            $previousGroupId = $this->user->group_id;

            if ($order->surplus_credit) {
                $this->user->balance += $order->surplus_credit;
            }

            if ($order->surplus_order_ids) {
                Order::whereIn('id', $order->surplus_order_ids)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
            }

            match ((string) $order->period) {
                Plan::PERIOD_ONETIME => $this->buyByOneTime($plan),
                Plan::PERIOD_RESET_TRAFFIC => $this->resetTrafficOrFail(),
                default => $this->buyByPeriod($order, $plan),
            };

            // SB-ENT-INV-01 hard constraint 1: buyByPeriod()/buyByOneTime()
            // just wrote the plan's template group into user.group_id. For
            // enterprise orders the assignment now runs in this same
            // transaction and replaces it with the kit's own group.
            if ($order->enterprise_purpose_code) {
                $this->enterpriseOpenResult = app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                    ->assignWithinOpen($order, $this->user, $plan);
            }

            // Business plans batch 3: same pattern for the dedicated-VPS
            // plan — advance the fulfilment's SLA clock on payment and
            // restore the dedicated machine group on renewals (buyByPeriod
            // just overwrote it with the plan's template group).
            if ($plan->machine_region_required || $order->machine_region_code) {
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
            if ($newTierWaiting
                && $previousGroupId !== null
                && (int) $previousGroupId !== (int) $this->user->group_id) {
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
            if ($periodGroupId) {
                $this->user->group_id = (int) $periodGroupId;
            }

            $this->setSpeedLimit($plan->speed_limit);
            $this->setDeviceLimit($plan->device_limit);

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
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

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }

            return $order;
        });

        if (!$openedOrder) {
            return;
        }

        $order = $openedOrder;
        $this->order = $order;

        // SB-ENT-INV-01: post-commit follow-ups (delivery verification job,
        // event-driven replenishment) for the assignment done above.
        if ($this->enterpriseOpenResult) {
            $enterpriseResult = $this->enterpriseOpenResult;
            app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                ->afterOpenCommitted($enterpriseResult);
            $this->enterpriseOpenResult = null;
            // Tier exclusivity (D06): the kit assignment above is instantly
            // usable, so a DELIVERED machine fulfilment is superseded now
            // (48h retention, then reclaim) — never before this moment.
            // SB-MONEY-007: a queued (stock-out) result is NOT instantly
            // usable — it previously still sent the customer's delivered
            // machine into its reclaim grace window while they had
            // nothing. Supersede only on an actual assignment.
            $enterpriseWaiting = ($enterpriseResult['intent']->status ?? null)
                === \App\Models\EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY;
            if (!$enterpriseWaiting) {
                app(\App\Services\Machine\MachineFulfillmentService::class)
                    ->supersedeActiveMachine($this->user, 'customer switched to the dedicated-port tier');
            }
        }

        // SB-MONEY-009: the open event itself now runs inside the
        // transaction above (see the note there); only the hook stays
        // post-commit.
        HookManager::call('order.open.after', $order);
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
            if ((int) admin_setting('surplus_enable', 1))
                $this->getSurplusValue($user, $order);
            if ($order->surplus_amount >= $order->total_amount) {
                $order->surplus_credit = (int) ($order->surplus_amount - $order->total_amount);
                $order->total_amount = 0;
            } else {
                $order->total_amount = (int) ($order->total_amount - $order->surplus_amount);
            }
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
            $order->discount_amount = (int) $order->discount_amount
                + \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, $user->discount);
        }
        if ((int) $order->discount_amount > (int) $order->total_amount) {
            $order->discount_amount = (int) $order->total_amount;
        }
        $order->total_amount = (int) $order->total_amount - (int) $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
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
            $order->commission_balance = \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, $inviter->commission_rate);
        } else {
            $order->commission_balance = \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, admin_setting('invite_commission', 10));
        }
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    private function getSurplusValue(User $user, Order $order)
    {
        if ($user->expired_at === NULL) {
            $lastOneTimeOrder = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->orderBy('id', 'DESC')
                ->first();
            if (!$lastOneTimeOrder)
                return;
            $nowUserTraffic = Helper::transferToGB($user->transfer_enable);
            if (!$nowUserTraffic)
                return;
            $paidTotalAmount = ($lastOneTimeOrder->total_amount + $lastOneTimeOrder->balance_amount);
            if (!$paidTotalAmount)
                return;
            $trafficUnitPrice = $paidTotalAmount / $nowUserTraffic;
            $notUsedTraffic = $nowUserTraffic - Helper::transferToGB($user->u + $user->d);
            $result = $trafficUnitPrice * $notUsedTraffic;
            $order->surplus_amount = (int) ($result > 0 ? $result : 0);
            $order->surplus_order_ids = Order::where('user_id', $user->id)
                ->where('period', '!=', Plan::PERIOD_RESET_TRAFFIC)
                ->where('status', Order::STATUS_COMPLETED)
                ->pluck('id')
                ->all();
        } else {
            $orders = Order::query()
                ->where('user_id', $user->id)
                ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_ONETIME])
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
            $firstOrderAt = $orders->min('created_at');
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

    public function paid(string $callbackNo): bool
    {
        return $this->applyPayment($callbackNo) !== self::PAYMENT_FAILED;
    }

    public function applyPayment(string $callbackNo): string
    {
        try {
            [$order, $result] = DB::transaction(function () use ($callbackNo) {
                $order = $this->lockCurrentOrder();
                if (!$order) {
                    throw new \RuntimeException('Order not found.');
                }
                if ((int) $order->status !== Order::STATUS_PENDING) {
                    return [$order, match (true) {
                        (int) $order->status === Order::STATUS_CANCELLED => self::PAYMENT_CANCELLED,
                        (string) $order->callback_no === $callbackNo => self::PAYMENT_REPLAY,
                        default => self::PAYMENT_ALREADY_PAID,
                    }];
                }

                $order->status = Order::STATUS_PROCESSING;
                $order->paid_at = time();
                $order->callback_no = $callbackNo;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }

                return [$order, self::PAYMENT_APPLIED];
            });

            $this->order = $order;

            if ($result === self::PAYMENT_APPLIED) {
                OrderHandleJob::dispatchSync($order->trade_no);
            }
        } catch (\Exception $e) {
            Log::error($e);
            return self::PAYMENT_FAILED;
        }
        return $result;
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
                if ($order->balance_amount) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \RuntimeException('Failed to add balance.');
                    }
                }

                return $order;
            });

            if (!$cancelledOrder) {
                return false;
            }

            $this->order = $cancelledOrder;

            // SB-ENT-INV-01: a cancelled enterprise order releases its kit hold.
            $intent = \App\Models\EnterpriseOrderIntent::where('order_id', $cancelledOrder->id)->first();
            if ($intent) {
                app(\App\Services\Enterprise\EnterpriseAssignmentService::class)
                    ->releaseHold($intent, 'order cancelled');
            }

            // Business plans batch 3: an unpaid machine order cancels its
            // WAITING_PAYMENT fulfilment with it.
            app(\App\Services\Machine\MachineFulfillmentService::class)
                ->cancelForOrder($cancelledOrder);

            HookManager::call('order.cancel.after', $cancelledOrder);
            return true;
        } catch (\Exception $e) {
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
    private function resetTrafficOrFail(): void
    {
        if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
            throw new \RuntimeException('流量重置失败，订单开通中止');
        }
    }

    private function buyByPeriod(Order $order, Plan $plan)
    {
        // change plan process
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            $this->user->expired_at = time();
        }
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        // 从一次性转换到循环或者新购的时候，重置流量
        if ($this->user->expired_at === NULL || $order->type === Order::TYPE_NEW_PURCHASE)
            $this->resetTrafficOrFail();
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = $this->getTime($order->period, $this->user->expired_at);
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
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $this->order->total_amount;

        if ($remainingBalance >= 0) {
            if (!$userService->addBalance($this->order->user_id, -$this->order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $this->order->total_amount;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $user->balance;
            $this->order->total_amount = $this->order->total_amount - $user->balance;
        }
    }
}
