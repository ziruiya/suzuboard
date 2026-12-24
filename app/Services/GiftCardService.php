<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Http\Resources\PlanResource;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class GiftCardService
{
    private const RESTRICTED_PLAN_MESSAGE = '企业或机器类套餐暂不支持通过礼品卡兑换';

    protected GiftCardCode $code;
    protected GiftCardTemplate $template;
    protected ?User $user = null;

    public function __construct(string $code)
    {
        $this->code = GiftCardCode::where('code', $code)->first()
            ?? throw new ApiException('兑换码不存在');

        $this->template = $this->code->template;
    }

    /**
     * 设置使用用户
     */
    public function setUser(User $user): self
    {
        $this->user = $user;
        return $this;
    }

    /**
     * 验证兑换码
     */
    public function validate(): self
    {
        $this->validateIsActive();

        $eligibility = $this->checkUserEligibility();
        if (!$eligibility['can_redeem']) {
            throw new ApiException($eligibility['reason']);
        }

        return $this;
    }

    /**
     * 验证礼品卡本身是否可用 (不检查用户条件)
     * @throws ApiException
     */
    public function validateIsActive(): self
    {
        if (!$this->template->isAvailable()) {
            throw new ApiException('该礼品卡类型已停用');
        }

        if (!$this->code->isAvailable()) {
            throw new ApiException('兑换码不可用：' . $this->code->status_name);
        }
        return $this;
    }

    /**
     * 检查用户是否满足兑换条件 (不抛出异常)
     */
    public function checkUserEligibility(): array
    {
        if (!$this->user) {
            return [
                'can_redeem' => false,
                'reason' => '用户信息未提供'
            ];
        }

        if (!$this->template->checkUserConditions($this->user)) {
            return [
                'can_redeem' => false,
                'reason' => '您不满足此礼品卡的使用条件'
            ];
        }

        if (!$this->template->checkUsageLimit($this->user)) {
            return [
                'can_redeem' => false,
                'reason' => '您已达到此礼品卡的使用限制'
            ];
        }

        // R2-P3-064 F-P-20-23: eligibility must judge the plan that
        // redeem() will actually grant — calculateActualRewards()
        // output (e.g. a mystery draw) — not the template's declared
        // rewards, or validate() can pass a user whom redeem() then
        // aborts inside the transaction.
        $targetPlanId = $this->template->calculateActualRewards($this->user)['plan_id'] ?? null;
        if ($targetPlanId) {
            $plan = Plan::find($targetPlanId);
            if ($plan && ($plan->enterprise_purpose_required || $plan->machine_region_required)) {
                return [
                    'can_redeem' => false,
                    'reason' => self::RESTRICTED_PLAN_MESSAGE
                ];
            }
        }

        return ['can_redeem' => true, 'reason' => null];
    }

    /**
     * 使用礼品卡
     */
    public function redeem(array $options = []): array
    {
        if (!$this->user) {
            throw new ApiException('未设置使用用户');
        }

        return DB::transaction(function () use ($options) {
            $this->code = GiftCardCode::whereKey($this->code->id)
                ->lockForUpdate()
                ->first()
                ?? throw new ApiException('兑换码不存在');

            $this->template = GiftCardTemplate::whereKey($this->code->template_id)
                ->lockForUpdate()
                ->first()
                ?? throw new ApiException('该礼品卡类型不存在');

            // R2-P3-064 F-P-20-24 🔴: lock the redeemer and the
            // inviter in canonical ascending-id order. Locking the
            // redeemer first and the inviter second (inside
            // giveInviteRewards) deadlocks whenever two users who
            // invited each other redeem concurrently (A→B vs B→A).
            $lockIds = collect([$this->user->id, $this->user->invite_user_id])
                ->filter(fn($id) => $id !== null)->unique()->sort()->values();
            $lockedUsers = [];
            foreach ($lockIds as $lockId) {
                $lockedUsers[$lockId] = User::whereKey($lockId)->lockForUpdate()->first();
            }
            $this->user = $lockedUsers[$this->user->id]
                ?? throw new ApiException('用户信息未提供');

            $this->validate();

            $actualRewards = $this->template->calculateActualRewards($this->user);

            if ($this->template->type === GiftCardTemplate::TYPE_MYSTERY) {
                $this->code->setActualRewards($actualRewards);
            }

            $this->giveRewards($actualRewards);

            $inviteRewards = null;
            if ($this->user->invite_user_id && isset($actualRewards['invite_reward_rate'])) {
                $inviteRewards = $this->giveInviteRewards($actualRewards);
            }

            // R2-P1-03 (F-P-12-36): fail closed — if the atomic claim
            // in markAsUsed() loses the race, abort the whole
            // redemption (this runs inside DB::transaction, so the
            // throw rolls back any rewards already granted above).
            if (!$this->code->markAsUsed($this->user)) {
                throw new ApiException('兑换码不可用：' . $this->code->status_name);
            }

            GiftCardUsage::createRecord(
                $this->code,
                $this->user,
                $actualRewards,
                array_merge($options, [
                    'invite_rewards' => $inviteRewards,
                    'multiplier' => $this->calculateMultiplier(),
                ])
            );

            return [
                'rewards' => $actualRewards,
                'invite_rewards' => $inviteRewards,
                'code' => $this->code->code,
                'template_name' => $this->template->name,
            ];
        });
    }

    /**
     * 发放奖励
     */
    protected function giveRewards(array $rewards): void
    {
        $userService = app(UserService::class);
        $redemptionUseIndex = (int) ($this->code->usage_count ?? 0);
        $redemptionRef = sprintf('gift_card_code:%d:use:%d', $this->code->id, $redemptionUseIndex);

        if (isset($rewards['balance']) && $rewards['balance'] > 0) {
            $idempotencyKey = sprintf('gift_card_redeem:%d:%d:self', $this->code->id, $redemptionUseIndex);
            if (!$userService->addBalance(
                $this->user->id,
                (int) $rewards['balance'],
                'gift_card_reward',
                $redemptionRef,
                $idempotencyKey
            )) {
                throw new ApiException('余额发放失败');
            }
        }

        if (isset($rewards['transfer_enable']) && $rewards['transfer_enable'] > 0) {
            $this->user->transfer_enable = ($this->user->transfer_enable ?? 0) + $rewards['transfer_enable'];
        }

        if (isset($rewards['device_limit']) && $rewards['device_limit'] > 0) {
            $this->user->device_limit = ($this->user->device_limit ?? 0) + $rewards['device_limit'];
        }

        if (isset($rewards['reset_package']) && $rewards['reset_package']) {
            if (!$this->user->plan_id) {
                throw new ApiException('您当前没有套餐，无法重置流量');
            }
            // SB-AUD-008 (same pattern as OrderService): a failed
            // reset must not be silently ignored — abort the
            // redemption so this transaction rolls back and the
            // card is not consumed without its reset.
            if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_GIFT_CARD)) {
                throw new \RuntimeException('流量重置失败，礼品卡兑换中止');
            }
        }

        if (isset($rewards['plan_id'])) {
            $plan = Plan::find($rewards['plan_id']);
            // SB-MONEY-013: a plan reward that cannot be delivered
            // must abort the redemption (the surrounding transaction
            // rolls back and the code is NOT consumed). Silently
            // skipping it burned the code for nothing.
            if (!$plan) {
                throw new ApiException('礼品卡套餐奖励不存在，兑换中止');
            }
            if ($plan->enterprise_purpose_required || $plan->machine_region_required) {
                throw new ApiException(self::RESTRICTED_PLAN_MESSAGE);
            }
            $userService->assignPlan(
                $this->user,
                $plan,
                $rewards['plan_validity_days'] ?? 0
            );
        } else {
            // 只有在不是套餐卡的情况下，才处理独立的有效期奖励
            if (isset($rewards['expire_days']) && $rewards['expire_days'] > 0) {
                $userService->extendSubscription($this->user, $rewards['expire_days']);
            }
        }

        // 保存用户更改
        if (!$this->user->save()) {
            throw new ApiException('用户信息更新失败');
        }
    }

    /**
     * 发放邀请人奖励
     */
    protected function giveInviteRewards(array $rewards): ?array
    {
        if (!$this->user->invite_user_id) {
            return null;
        }

        $inviteUser = User::lockForUpdate()->find($this->user->invite_user_id);
        if (!$inviteUser) {
            return null;
        }

        $rate = $rewards['invite_reward_rate'] ?? 0.2;
        $inviteRewards = [];

        $userService = app(UserService::class);
        $redemptionUseIndex = (int) ($this->code->usage_count ?? 0);
        $inviteSourceRef = sprintf('gift_card_code:%d:use:%d:from:%d', $this->code->id, $redemptionUseIndex, $this->user->id);

        // 邀请人余额奖励
        if (isset($rewards['balance']) && $rewards['balance'] > 0) {
            $inviteBalance = intval($rewards['balance'] * $rate);
            if ($inviteBalance > 0) {
                $idempotencyKey = sprintf('gift_card_redeem:%d:%d:invite', $this->code->id, $redemptionUseIndex);
                if (!$userService->addBalance(
                    $inviteUser->id,
                    $inviteBalance,
                    'gift_card_invite_reward',
                    $inviteSourceRef,
                    $idempotencyKey
                )) {
                    throw new ApiException('邀请人余额发放失败');
                }
                $inviteRewards['balance'] = $inviteBalance;
            }
        }

        // 邀请人流量奖励
        if (isset($rewards['transfer_enable']) && $rewards['transfer_enable'] > 0) {
            $inviteTransfer = intval($rewards['transfer_enable'] * $rate);
            if ($inviteTransfer > 0) {
                $inviteUser->transfer_enable = ($inviteUser->transfer_enable ?? 0) + $inviteTransfer;
                if (!$inviteUser->save()) {
                    throw new ApiException('邀请人流量发放失败');
                }
                $inviteRewards['transfer_enable'] = $inviteTransfer;
            }
        }

        return $inviteRewards;
    }

    /**
     * 计算倍率
     */
    protected function calculateMultiplier(): float
    {
        return $this->getFestivalBonus();
    }

    /**
     * 获取节日加成倍率
     */
    private function getFestivalBonus(): float
    {
        $festivalConfig = $this->template->special_config ?? [];
        $now = time();

        // R2-P3-064 F-P-20-25 🔴: this multiplier scales granted
        // rewards, so dirty template config must never reach the
        // comparison or the return value — non-numeric window bounds
        // disable the bonus (previously a TypeError mid-transaction)
        // and a non-numeric / out-of-range bonus is clamped to a
        // sane multiplier instead of passing through raw.
        $start = $festivalConfig['start_time'] ?? null;
        $end = $festivalConfig['end_time'] ?? null;
        if (!is_numeric($start) || !is_numeric($end)) {
            return 1.0;
        }
        if ($now >= (float) $start && $now <= (float) $end) {
            $bonus = $festivalConfig['festival_bonus'] ?? 1.0;
            if (!is_numeric($bonus)) {
                return 1.0;
            }
            return max(0.0, min((float) $bonus, 10.0));
        }

        return 1.0;
    }

    /**
     * 获取兑换码信息（不包含敏感信息）
     */
    public function getCodeInfo(): array
    {
        $info = [
            'code' => $this->code->code,
            'template' => [
                'name' => $this->template->name,
                'description' => $this->template->description,
                'type' => $this->template->type,
                'type_name' => $this->template->type_name,
                'icon' => $this->template->icon,
                'background_image' => $this->template->background_image,
                'theme_color' => $this->template->theme_color,
            ],
            'status' => $this->code->status,
            'status_name' => $this->code->status_name,
            'expires_at' => $this->code->expires_at,
            'usage_count' => $this->code->usage_count,
            'max_usage' => $this->code->max_usage,
        ];
        if ($this->template->type === GiftCardTemplate::TYPE_PLAN) {
            // R2-P3-064 F-P-20-26: read the locked/refreshed template
            // ($this->template, as everywhere else in this service),
            // not the constructor-time $this->code->template, and
            // tolerate a rewards array without a plan_id key.
            $planId = $this->template->rewards['plan_id'] ?? null;
            $plan = $planId ? Plan::find($planId) : null;
            if ($plan) {
                $info['plan_info'] = PlanResource::make($plan)->toArray(request());
            }
        }
        return $info;
    }

    /**
     * 预览奖励（不实际发放）
     */
    public function previewRewards(): array
    {
        if (!$this->user) {
            throw new ApiException('未设置使用用户');
        }

        return $this->template->calculateActualRewards($this->user);
    }

    /**
     * 获取兑换码
     */
    public function getCode(): GiftCardCode
    {
        return $this->code;
    }

    /**
     * 获取模板
     */
    public function getTemplate(): GiftCardTemplate
    {
        return $this->template;
    }

}
