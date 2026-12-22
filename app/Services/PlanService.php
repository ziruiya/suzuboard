<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Collection;

class PlanService
{
    public Plan $plan;

    private const TAG_PROBE_TEST_ONLY = 'probe_test_only';
    private const PROBE_USER_IDS_SETTING_KEY = 'probe_purchase_user_ids';

    public function __construct(Plan $plan)
    {
        $this->plan = $plan;
    }

    /**
     * 获取所有可销售的订阅计划列表
     * 条件：show 和 sell 为 true，且容量充足
     *
     * @return Collection
     */
    public function getAvailablePlans(): Collection
    {
        return Plan::where('show', true)
            ->where('sell', true)
            ->orderBy('sort')
            ->get()
            ->filter(function ($plan) {
                return $this->hasCapacity($plan);
            });
    }

    /**
     * 获取指定订阅计划的可用状态
     * 条件：renew 和 sell 为 true
     *
     * @param int $planId
     * @return Plan|null
     */
    public function getAvailablePlan(int $planId): ?Plan
    {
        return Plan::where('id', $planId)
            ->where('sell', true)
            ->where('renew', true)
            ->first();
    }

    /**
     * 检查指定计划是否可用于指定用户
     * 
     * @param Plan $plan
     * @param User $user
     * @return bool
     */
    public function isPlanAvailableForUser(Plan $plan, User $user): bool
    {
        // 如果是续费
        if ($user->plan_id === $plan->id) {
            return $plan->renew && $this->canOccupySeat($plan, $user);
        }

        // 如果是新购
        return $plan->show && $plan->sell && $this->hasCapacity($plan);
    }

    public function validatePurchase(User $user, string $period): void
    {
        if (!$this->plan) {
            throw new ApiException(__('Subscription plan does not exist'));
        }

        // 转换周期格式为新版格式
        $periodKey = self::getPeriodKey($period);
        $price = $this->plan->prices[$periodKey] ?? null;

        // R2-P1-03 (F-P-27-01): align with getAvailablePeriods(),
        // which only treats prices > 0 as sellable — a period priced
        // 0 or negative must not pass purchase validation.
        if ($price === null || $price <= 0) {
            throw new ApiException(__('This payment period cannot be purchased, please choose another period'));
        }

        if ($periodKey === Plan::PERIOD_RESET_TRAFFIC) {
            $this->validateResetTrafficPurchase($user);
            return;
        }

        // SB-MONEY-014: the sell switch was never consulted on the
        // order path — a plan kept visible with sales off could still
        // be ordered. Sales-off blocks new purchases and plan changes;
        // same-plan renewals stay governed by the renew switch (the
        // admin's explicit "existing customers may renew" control).
        if ($user->plan_id !== $this->plan->id && !$this->plan->sell) {
            throw new ApiException(__('This subscription has been sold out, please choose another subscription'));
        }

        if (!$this->canOccupySeat($this->plan, $user)) {
            throw new ApiException(__('Current product is sold out'));
        }

        $this->validatePlanAvailability($user);
    }

    /**
     * 智能转换周期格式为新版格式
     * 如果是新版格式直接返回，如果是旧版格式则转换为新版格式
     *
     * @param string $period
     * @return string
     */
    public static function getPeriodKey(string $period): string
    {
        // 如果是新版格式直接返回
        if (in_array($period, self::getNewPeriods())) {
            return $period;
        }

        // 如果是旧版格式则转换为新版格式
        return Plan::LEGACY_PERIOD_MAPPING[$period] ?? $period;
    }
    /**
     * 只能转换周期格式为旧版本
     */
    public static function convertToLegacyPeriod(string $period): string
    {
        $flippedMapping = array_flip(Plan::LEGACY_PERIOD_MAPPING);
        return $flippedMapping[$period] ?? $period;
    }

    /**
     * 获取所有支持的新版周期格式
     *
     * @return array
     */
    public static function getNewPeriods(): array
    {
        return array_values(Plan::LEGACY_PERIOD_MAPPING);
    }

    /**
     * 获取旧版周期格式
     *
     * @param string $period
     * @return string
     */
    public static function getLegacyPeriod(string $period): string
    {
        $flipped = array_flip(Plan::LEGACY_PERIOD_MAPPING);
        return $flipped[$period] ?? $period;
    }

    protected function validateResetTrafficPurchase(User $user): void
    {
        if (!app(UserService::class)->isAvailable($user) || $this->plan->id !== $user->plan_id) {
            throw new ApiException(__('Subscription has expired or no active subscription, unable to purchase Data Reset Package'));
        }
    }

    /**
     * Strictly parse the probe purchaser id list from settings.
     *
     * All-or-nothing (fail-closed): a missing key, an unparseable value,
     * or ANY illegal element (0, negative, float, bool, non-numeric
     * string, nested array, null) voids the whole list.
     *
     * @return int[]
     */
    private static function probePurchaseUserIds(): array
    {
        $raw = admin_setting(self::PROBE_USER_IDS_SETTING_KEY);
        if (is_int($raw)) {
            $raw = [$raw];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } elseif (preg_match('/^\d+$/', trim($raw))) {
                $raw = [(int) trim($raw)];
            } else {
                return [];
            }
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value) && $value > 0) {
                $ids[] = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) && (int) $value > 0) {
                $ids[] = (int) $value;
            } else {
                return [];
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Dual-condition probe bypass: the plan must carry the reserved
     * probe_test_only tag AND the buyer id must be on the probe list.
     * Holders (renewal semantics) and non-renewable plans never bypass.
     */
    private function isProbeTestPurchase(User $user): bool
    {
        if ($user->plan_id === $this->plan->id) {
            return false;
        }
        if (!$this->plan->renew) {
            return false;
        }
        $tags = $this->plan->tags;
        if (!is_array($tags) || !in_array(self::TAG_PROBE_TEST_ONLY, $tags, true)) {
            return false;
        }
        return in_array((int) $user->id, self::probePurchaseUserIds(), true);
    }

    protected function validatePlanAvailability(User $user): void
    {
        $probeBypass = $this->isProbeTestPurchase($user);

        if (((!$this->plan->show && !$this->plan->renew) || (!$this->plan->show && $user->plan_id !== $this->plan->id)) && !$probeBypass) {
            throw new ApiException(__('This subscription has been sold out, please choose another subscription'));
        }

        if (!$this->plan->renew && $user->plan_id == $this->plan->id) {
            throw new ApiException(__('This subscription cannot be renewed, please change to another subscription'));
        }

        if (!$this->plan->show && $this->plan->renew && !app(UserService::class)->isAvailable($user) && !$probeBypass) {
            throw new ApiException(__('This subscription has expired, please change to another subscription'));
        }
    }

    private function canOccupySeat(Plan $plan, User $user): bool
    {
        // 同套餐仅在席位已计入活跃用户时豁免容量检查。
        return ($user->plan_id === $plan->id && ($user->expired_at === null || $user->expired_at >= time()))
            || $this->hasCapacity($plan);
    }

    public function hasCapacity(Plan $plan): bool
    {
        if ($plan->capacity_limit === null) {
            return true;
        }

        $now = time();
        $activeSeat = static function ($query) use ($plan, $now) {
            $query->where('plan_id', $plan->id)
                ->where(function ($query) use ($now) {
                    $query->where('expired_at', '>=', $now)->orWhereNull('expired_at');
                });
        };

        // 同一快照统计两类席位。超时由 OrderHandleJob 实际取消后才释放，
        // 续费下单后若原席位过期，未终结订单接续占位。
        $heldOrders = Order::where('plan_id', $plan->id)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->whereDoesntHave('user', $activeSeat)
            ->selectRaw('count(*)');

        $occupied = User::where($activeSeat)
            ->selectRaw('count(*) as active_count')
            ->selectSub($heldOrders, 'held_count')
            ->toBase()->first();

        return $occupied->active_count + $occupied->held_count < $plan->capacity_limit;
    }

    public function getAvailablePeriods(Plan $plan): array
    {
        return array_filter(
            $plan->getActivePeriods(),
            fn($period) => isset($plan->prices[$period]) && $plan->prices[$period] > 0
        );
    }

    public function canResetTraffic(Plan $plan): bool
    {
        return $plan->reset_traffic_method !== Plan::RESET_TRAFFIC_NEVER
            && $plan->getResetTrafficPrice() > 0;
    }
}
