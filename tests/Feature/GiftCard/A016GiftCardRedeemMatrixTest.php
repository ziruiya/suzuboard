<?php

namespace Tests\Feature\GiftCard;

use App\Exceptions\ApiException;
use App\Models\BalanceLog;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class A016GiftCardRedeemMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'a016-' . Str::random(10) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 10,
            'name' => 'A016 Plan ' . Str::random(6),
            'speed_limit' => null,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 3,
            'enterprise_purpose_required' => false,
            'machine_region_required' => false,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeCard(int $type, array $rewards, array $templateOverrides = [], array $codeOverrides = []): array
    {
        $now = time();
        $template = GiftCardTemplate::create(array_merge([
            'name' => 'A016 Template ' . Str::random(6),
            'description' => 'test template',
            'type' => $type,
            'status' => 1,
            'conditions' => null,
            'rewards' => $rewards,
            'limits' => null,
            'special_config' => null,
            'admin_id' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $templateOverrides));

        $code = GiftCardCode::create(array_merge([
            'template_id' => $template->id,
            'code' => 'A016' . strtoupper(Str::random(10)),
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $codeOverrides));

        return [$template, $code];
    }

    // ---------------- M13-M3-001 ----------------

    public function test_m13_m3_001_no_plan_mystery_with_reset_package_aborts_and_rolls_back(): void
    {
        $user = $this->makeUser(['plan_id' => null, 'balance' => 100]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_MYSTERY, [
            'balance' => 500,
            'random_rewards' => [
                ['reset_package' => true, 'weight' => 100],
            ],
        ]);

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Mystery card with reset_package must abort for user without a plan.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('套餐', $e->getMessage());
        }

        $code->refresh();
        $user->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertNull($code->actual_rewards);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertSame(100, (int) $user->balance);
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_m13_m3_001_no_plan_plan_card_carrying_reset_package_aborts_and_rolls_back(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $plan->id,
            'plan_validity_days' => 30,
            'reset_package' => true,
        ]);

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Plan card carrying reset_package must abort for user without a plan.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('套餐', $e->getMessage());
        }

        $code->refresh();
        $user->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertNull($user->plan_id);
    }

    public function test_m13_m3_001_no_plan_general_with_reset_package_rejected_by_eligibility_regression(): void
    {
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'reset_package' => true,
        ]);

        $service = (new GiftCardService($code->code))->setUser($user);
        $eligibility = $service->checkUserEligibility();
        $this->assertFalse($eligibility['can_redeem']);

        try {
            $service->redeem();
            $this->fail('General card with reset_package must reject user without a plan.');
        } catch (ApiException $e) {
            $this->assertSame('您不满足此礼品卡的使用条件', $e->getMessage());
        }

        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->fresh()->status);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
    }

    public function test_m13_m3_001_active_plan_reset_package_succeeds_regression(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'transfer_enable' => 10737418240,
            'u' => 500000,
            'd' => 250000,
            'expired_at' => time() + 86400,
        ]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_MYSTERY, [
            'random_rewards' => [
                ['reset_package' => true, 'weight' => 100],
            ],
        ]);

        $result = (new GiftCardService($code->code))->setUser($user)->redeem();

        $this->assertTrue($result['rewards']['reset_package']);
        $user->refresh();
        $code->refresh();
        $this->assertSame(0, (int) $user->u);
        $this->assertSame(0, (int) $user->d);
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code->status);
        $this->assertSame(1, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertSame(
            1,
            TrafficResetLog::where('user_id', $user->id)
                ->where('trigger_source', TrafficResetLog::SOURCE_GIFT_CARD)
                ->count()
        );
    }

    public function test_m13_m3_001_active_plan_reset_failure_rolls_back_whole_redemption_regression(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'balance' => 100,
            'transfer_enable' => 10737418240,
            'u' => 500000,
            'd' => 250000,
            'expired_at' => time() + 86400,
        ]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_MYSTERY, [
            'balance' => 300,
            'random_rewards' => [
                ['reset_package' => true, 'weight' => 100],
            ],
        ]);

        $failingResetService = new class extends TrafficResetService {
            public function performReset(User $user, string $triggerSource = TrafficResetLog::SOURCE_MANUAL, bool $onlyIfDue = false): bool
            {
                return false;
            }
        };
        $this->app->instance(TrafficResetService::class, $failingResetService);

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Failed traffic reset must abort redemption.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('流量重置失败', $e->getMessage());
        } finally {
            $this->app->forgetInstance(TrafficResetService::class);
        }

        $code->refresh();
        $user->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertSame(100, (int) $user->balance);
        $this->assertSame(500000, (int) $user->u);
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
    }

    // ---------------- M13-M3-002 ----------------

    public function test_m13_m3_002_normal_plan_card_redeems_successfully_regression(): void
    {
        $plan = $this->makePlan([
            'transfer_enable' => 20,
            'enterprise_purpose_required' => false,
            'machine_region_required' => false,
        ]);
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $plan->id,
            'plan_validity_days' => 30,
        ]);

        $service = (new GiftCardService($code->code))->setUser($user);
        $this->assertTrue($service->checkUserEligibility()['can_redeem']);
        $service->redeem();

        $user->refresh();
        $code->refresh();
        $this->assertSame($plan->id, (int) $user->plan_id);
        $this->assertSame(20 * 1073741824, (int) $user->transfer_enable);
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code->status);
        $this->assertSame(1, GiftCardUsage::where('code_id', $code->id)->count());
    }

    public function test_m13_m3_002_enterprise_plan_card_rejected_fail_closed(): void
    {
        $plan = $this->makePlan([
            'enterprise_purpose_required' => true,
            'machine_region_required' => false,
        ]);
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $plan->id,
            'plan_validity_days' => 30,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/gift-card/check', ['code' => $code->code])
            ->assertOk()
            ->assertJsonPath('data.can_redeem', false);

        $this->postJson('/api/v1/user/gift-card/redeem', ['code' => $code->code])
            ->assertStatus(400)
            ->assertJsonPath('message', '企业或机器类套餐暂不支持通过礼品卡兑换');

        $code->refresh();
        $user->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertNull($user->plan_id);
    }

    public function test_m13_m3_002_machine_plan_card_rejected_fail_closed(): void
    {
        $plan = $this->makePlan([
            'enterprise_purpose_required' => false,
            'machine_region_required' => true,
        ]);
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $plan->id,
            'plan_validity_days' => 30,
        ]);

        $service = (new GiftCardService($code->code))->setUser($user);
        $eligibility = $service->checkUserEligibility();
        $this->assertFalse($eligibility['can_redeem']);
        // DB-06 golden: the rejection reason is pinned to the literal
        // user-facing message, not read back from the same eligibility
        // result the exception is then compared against.
        $this->assertSame('企业或机器类套餐暂不支持通过礼品卡兑换', $eligibility['reason']);

        try {
            $service->redeem();
            $this->fail('Machine-flagged plan card must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('企业或机器类套餐暂不支持通过礼品卡兑换', $e->getMessage());
        }

        $code->refresh();
        $user->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertNull($user->plan_id);
    }

    public function test_m13_m3_002_dual_flag_plan_and_mystery_plan_card_rejected_fail_closed(): void
    {
        $dualFlagPlan = $this->makePlan([
            'enterprise_purpose_required' => true,
            'machine_region_required' => true,
        ]);
        $user = $this->makeUser(['plan_id' => null]);
        [, $planCode] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, [
            'plan_id' => $dualFlagPlan->id,
            'plan_validity_days' => 30,
        ]);

        try {
            (new GiftCardService($planCode->code))->setUser($user)->redeem();
            $this->fail('Dual-flag plan card must be rejected.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('不支持', $e->getMessage());
        }

        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $planCode->fresh()->status);
        $this->assertSame(0, GiftCardUsage::where('code_id', $planCode->id)->count());
        $this->assertNull($user->fresh()->plan_id);

        [, $mysteryCode] = $this->makeCard(GiftCardTemplate::TYPE_MYSTERY, [
            'random_rewards' => [
                ['plan_id' => $dualFlagPlan->id, 'plan_validity_days' => 30, 'weight' => 100],
            ],
        ]);

        try {
            (new GiftCardService($mysteryCode->code))->setUser($user)->redeem();
            $this->fail('Mystery card resolving to dual-flag plan must also be rejected.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('不支持', $e->getMessage());
        }

        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $mysteryCode->fresh()->status);
        $this->assertSame(0, GiftCardUsage::where('code_id', $mysteryCode->id)->count());
        $this->assertNull($user->fresh()->plan_id);
    }

    // ---------------- M13-M3-003 ----------------

    public function test_m13_m3_003_inviter_traffic_save_failure_rolls_back_entire_redemption(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser([
            'balance' => 100,
            'transfer_enable' => 1000,
        ]);
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'invite_user_id' => $inviter->id,
            'balance' => 50,
            'transfer_enable' => 2000,
        ]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 500,
            'transfer_enable' => 10000,
            'invite_reward_rate' => 0.2,
        ]);

        // Real Eloquent save failure injection via User::updating event on inviter traffic write.
        User::updating(function (User $model) use ($inviter) {
            if ((int) $model->id === (int) $inviter->id && $model->isDirty('transfer_enable')) {
                return false;
            }
        });

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Inviter traffic save returning false must throw ApiException and roll back.');
        } catch (ApiException $e) {
            $this->assertSame('邀请人流量发放失败', $e->getMessage());
        } finally {
            User::flushEventListeners();
        }

        $code->refresh();
        $user->refresh();
        $inviter->refresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status);
        $this->assertSame(0, (int) $code->usage_count);
        $this->assertNull($code->user_id);
        $this->assertSame(50, (int) $user->balance);
        $this->assertSame(2000, (int) $user->transfer_enable);
        $this->assertSame(100, (int) $inviter->balance);
        $this->assertSame(1000, (int) $inviter->transfer_enable);
        $this->assertSame(0, BalanceLog::count());
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
    }

    public function test_m13_m3_003_inviter_traffic_save_success_persists_and_matches_usage_regression(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser([
            'balance' => 100,
            'transfer_enable' => 1000,
        ]);
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'invite_user_id' => $inviter->id,
            'balance' => 50,
            'transfer_enable' => 2000,
        ]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 500,
            'transfer_enable' => 10000,
            'invite_reward_rate' => 0.2,
        ]);

        $result = (new GiftCardService($code->code))->setUser($user)->redeem();

        $user->refresh();
        $inviter->refresh();
        $usage = GiftCardUsage::where('code_id', $code->id)->firstOrFail();

        $this->assertSame(550, (int) $user->balance);
        $this->assertSame(12000, (int) $user->transfer_enable);
        $this->assertSame(200, (int) $inviter->balance);
        $this->assertSame(3000, (int) $inviter->transfer_enable);
        $this->assertSame(['balance' => 100, 'transfer_enable' => 2000], $result['invite_rewards']);
        $this->assertSame(['balance' => 100, 'transfer_enable' => 2000], $usage->invite_rewards);
    }

    public function test_m13_m3_003_missing_inviter_returns_null_and_skips_regression(): void
    {
        $plan = $this->makePlan();
        $userWithoutInviter = $this->makeUser(['plan_id' => $plan->id, 'invite_user_id' => null]);
        $userWithDeletedInviter = $this->makeUser(['plan_id' => $plan->id, 'invite_user_id' => 999999]);

        [, $codeA] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 300,
            'transfer_enable' => 5000,
            'invite_reward_rate' => 0.2,
        ]);
        [, $codeB] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 300,
            'transfer_enable' => 5000,
            'invite_reward_rate' => 0.2,
        ]);

        $resA = (new GiftCardService($codeA->code))->setUser($userWithoutInviter)->redeem();
        $resB = (new GiftCardService($codeB->code))->setUser($userWithDeletedInviter)->redeem();

        $this->assertNull($resA['invite_rewards']);
        $this->assertNull($resB['invite_rewards']);
        $this->assertSame(300, (int) $userWithoutInviter->fresh()->balance);
        $this->assertSame(5000, (int) $userWithoutInviter->fresh()->transfer_enable);
        $this->assertSame(300, (int) $userWithDeletedInviter->fresh()->balance);
        $this->assertSame(5000, (int) $userWithDeletedInviter->fresh()->transfer_enable);
        $this->assertNull(GiftCardUsage::where('code_id', $codeA->id)->firstOrFail()->invite_rewards);
        $this->assertNull(GiftCardUsage::where('code_id', $codeB->id)->firstOrFail()->invite_rewards);
    }

    // ---------------- M07-B-001 ----------------

    public function test_m07_b_001_no_plan_user_rejected_when_allowed_plans_configured(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => null]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 200], [
            'conditions' => ['allowed_plans' => [$plan->id]],
        ]);

        $service = (new GiftCardService($code->code))->setUser($user);
        $this->assertFalse($service->checkUserEligibility()['can_redeem']);

        try {
            $service->redeem();
            $this->fail('User without a plan must be rejected when allowed_plans is configured.');
        } catch (ApiException $e) {
            $this->assertSame('您不满足此礼品卡的使用条件', $e->getMessage());
        }

        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->balance);
    }

    public function test_m07_b_001_allowed_and_disallowed_plan_users_regression(): void
    {
        $planA = $this->makePlan();
        $planB = $this->makePlan();

        // Keep loose in_array comparison compatible (string vs int).
        $conditions = ['allowed_plans' => [(string) $planA->id]];

        $allowedUser = $this->makeUser(['plan_id' => $planA->id]);
        $disallowedUser = $this->makeUser(['plan_id' => $planB->id]);

        [, $code1] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 200], ['conditions' => $conditions]);
        [, $code2] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 200], ['conditions' => $conditions]);

        $this->assertFalse((new GiftCardService($code1->code))->setUser($disallowedUser)->checkUserEligibility()['can_redeem']);
        try {
            (new GiftCardService($code1->code))->setUser($disallowedUser)->redeem();
            $this->fail('User on disallowed plan must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('您不满足此礼品卡的使用条件', $e->getMessage());
        }

        $this->assertTrue((new GiftCardService($code2->code))->setUser($allowedUser)->checkUserEligibility()['can_redeem']);
        (new GiftCardService($code2->code))->setUser($allowedUser)->redeem();
        $this->assertSame(200, (int) $allowedUser->fresh()->balance);
    }

    public function test_m07_b_001_unset_allowed_plans_unaffected_regression(): void
    {
        $plan = $this->makePlan();
        $noPlanUser = $this->makeUser(['plan_id' => null]);
        $planUser = $this->makeUser(['plan_id' => $plan->id]);

        [, $code1] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 150], ['conditions' => null]);
        [, $code2] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 150], ['conditions' => []]);

        (new GiftCardService($code1->code))->setUser($noPlanUser)->redeem();
        (new GiftCardService($code2->code))->setUser($planUser)->redeem();

        $this->assertSame(150, (int) $noPlanUser->fresh()->balance);
        $this->assertSame(150, (int) $planUser->fresh()->balance);
    }

    public function test_m07_b_001_combined_with_m3_001_general_rewards_guard_regression(): void
    {
        $planA = $this->makePlan();
        $planB = $this->makePlan();

        $noPlanUser = $this->makeUser(['plan_id' => null]);
        $disallowedUser = $this->makeUser(['plan_id' => $planB->id, 'u' => 100]);
        $allowedUser = $this->makeUser(['plan_id' => $planA->id, 'u' => 100, 'expired_at' => time() + 86400]);

        $templateOverrides = ['conditions' => ['allowed_plans' => [$planA->id]]];
        $rewards = ['reset_package' => true];

        [, $code1] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, $rewards, $templateOverrides);
        [, $code2] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, $rewards, $templateOverrides);
        [, $code3] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, $rewards, $templateOverrides);

        $this->assertFalse((new GiftCardService($code1->code))->setUser($noPlanUser)->checkUserEligibility()['can_redeem']);
        $this->assertFalse((new GiftCardService($code2->code))->setUser($disallowedUser)->checkUserEligibility()['can_redeem']);

        (new GiftCardService($code3->code))->setUser($allowedUser)->redeem();
        $this->assertSame(0, (int) $allowedUser->fresh()->u);
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code3->fresh()->status);
    }

    // ---------------- F-A15-01 ----------------

    public function test_f_a15_01_gift_card_balance_uses_distinct_stable_idempotent_keys_and_replay_does_not_double_credit(): void
    {
        $inviter = $this->makeUser(['balance' => 100]);
        $user = $this->makeUser(['balance' => 50, 'invite_user_id' => $inviter->id]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 1000,
            'invite_reward_rate' => 0.2,
        ]);

        (new GiftCardService($code->code))->setUser($user)->redeem();

        $selfKey = sprintf('gift_card_redeem:%d:0:self', $code->id);
        $inviteKey = sprintf('gift_card_redeem:%d:0:invite', $code->id);

        $selfLog = BalanceLog::where('idempotency_key', $selfKey)->first();
        $inviteLog = BalanceLog::where('idempotency_key', $inviteKey)->first();

        $this->assertNotNull($selfLog);
        $this->assertNotNull($inviteLog);
        $this->assertNotSame($selfKey, $inviteKey);
        $this->assertSame('gift_card_reward', $selfLog->source_type);
        $this->assertSame('gift_card_invite_reward', $inviteLog->source_type);
        $this->assertSame($user->id, (int) $selfLog->user_id);
        $this->assertSame(1000, (int) $selfLog->delta);
        $this->assertSame($inviter->id, (int) $inviteLog->user_id);
        $this->assertSame(200, (int) $inviteLog->delta);

        // Replay the same (code->id, usage_count=0) grant directly: idempotency must prevent double credit.
        $replayService = new class($code->code) extends GiftCardService {
            public function replayAtZero(User $targetUser, array $rewards): void
            {
                $this->setUser($targetUser);
                $this->code->usage_count = 0;
                $this->giveRewards($rewards);
                $this->giveInviteRewards($rewards);
            }
        };
        $replayService->replayAtZero($user->fresh(), [
            'balance' => 1000,
            'invite_reward_rate' => 0.2,
        ]);

        $this->assertSame(1050, (int) $user->fresh()->balance);
        $this->assertSame(300, (int) $inviter->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('idempotency_key', $selfKey)->count());
        $this->assertSame(1, BalanceLog::where('idempotency_key', $inviteKey)->count());
    }

    // ---------------- F-TP-06-21 ----------------
    // Replay / invalidation attack surface through the REAL redeem() path.
    // Before this section the fixture only ever created status=1 templates
    // and STATUS_UNUSED codes, and the F-A15-01 anti-replay check simulated
    // a replay by calling giveRewards()/giveInviteRewards() directly with a
    // hand-reset usage_count. The cases below drive a second redeem() call
    // (and disabled / expired / exhausted variants) through the real entry
    // point, so a state-machine regression that stops blocking replays turns
    // this file red.

    public function test_f_tp_06_21_used_code_second_redeem_through_real_redeem_is_rejected_and_grants_nothing_twice(): void
    {
        $inviter = $this->makeUser(['balance' => 100]);
        $user = $this->makeUser(['balance' => 50, 'invite_user_id' => $inviter->id]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 1000,
            'invite_reward_rate' => 0.2,
        ]);

        (new GiftCardService($code->code))->setUser($user)->redeem();

        $this->assertSame(1050, (int) $user->fresh()->balance);
        $this->assertSame(300, (int) $inviter->fresh()->balance);
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code->fresh()->status);
        $this->assertSame(1, (int) $code->fresh()->usage_count);
        $this->assertSame(1, GiftCardUsage::where('code_id', $code->id)->count());

        // Replay through the real entry point, same user, fresh service instance.
        try {
            (new GiftCardService($code->code))->setUser($user->fresh())->redeem();
            $this->fail('Second redeem() of a used single-use code must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已使用', $e->getMessage());
        }

        // Replay by a different user must be rejected as well.
        $otherUser = $this->makeUser(['balance' => 0]);
        try {
            (new GiftCardService($code->code))->setUser($otherUser)->redeem();
            $this->fail('Redeem() of a used code by another user must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已使用', $e->getMessage());
        }

        $this->assertSame(1050, (int) $user->fresh()->balance);
        $this->assertSame(300, (int) $inviter->fresh()->balance);
        $this->assertSame(0, (int) $otherUser->fresh()->balance);
        $this->assertSame(1, (int) $code->fresh()->usage_count);
        $this->assertSame(1, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertSame(1, BalanceLog::where('idempotency_key', sprintf('gift_card_redeem:%d:0:self', $code->id))->count());
        $this->assertSame(1, BalanceLog::where('idempotency_key', sprintf('gift_card_redeem:%d:0:invite', $code->id))->count());
    }

    public function test_f_tp_06_21_disabled_template_rejected_through_real_redeem(): void
    {
        $user = $this->makeUser(['balance' => 70]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 400,
        ], ['status' => 0]);

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Redeem() under a disabled template must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('该礼品卡类型已停用', $e->getMessage());
        }

        $this->assertSame(70, (int) $user->fresh()->balance);
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->fresh()->status);
        $this->assertSame(0, (int) $code->fresh()->usage_count);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_f_tp_06_21_disabled_code_rejected_through_real_redeem(): void
    {
        $user = $this->makeUser(['balance' => 70]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 400,
        ], [], ['status' => GiftCardCode::STATUS_DISABLED]);

        try {
            (new GiftCardService($code->code))->setUser($user)->redeem();
            $this->fail('Redeem() of a disabled code must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已禁用', $e->getMessage());
        }

        $this->assertSame(70, (int) $user->fresh()->balance);
        $this->assertSame(GiftCardCode::STATUS_DISABLED, (int) $code->fresh()->status);
        $this->assertSame(0, (int) $code->fresh()->usage_count);
        $this->assertSame(0, GiftCardUsage::where('code_id', $code->id)->count());
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_f_tp_06_21_expired_code_rejected_through_real_redeem(): void
    {
        $user = $this->makeUser(['balance' => 70]);

        // Variant A: code already in the EXPIRED state.
        [, $expiredStatusCode] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 400,
        ], [], ['status' => GiftCardCode::STATUS_EXPIRED]);

        try {
            (new GiftCardService($expiredStatusCode->code))->setUser($user)->redeem();
            $this->fail('Redeem() of an expired-status code must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已过期', $e->getMessage());
        }

        // Variant B: still UNUSED on paper, but expires_at is in the past.
        [, $pastExpiryCode] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, [
            'balance' => 400,
        ], [], ['expires_at' => time() - 3600]);

        try {
            (new GiftCardService($pastExpiryCode->code))->setUser($user)->redeem();
            $this->fail('Redeem() of a code past its expires_at must be rejected.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('兑换码不可用', $e->getMessage());
        }

        $this->assertSame(70, (int) $user->fresh()->balance);
        foreach ([$expiredStatusCode, $pastExpiryCode] as $rejectedCode) {
            $this->assertSame(0, (int) $rejectedCode->fresh()->usage_count);
            $this->assertSame(0, GiftCardUsage::where('code_id', $rejectedCode->id)->count());
        }
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_f_tp_06_21_max_usage_exhausted_rejected_through_real_redeem(): void
    {
        $user1 = $this->makeUser(['balance' => 0]);
        $user2 = $this->makeUser(['balance' => 0]);
        $user3 = $this->makeUser(['balance' => 0]);
        [, $code] = $this->makeCard(
            GiftCardTemplate::TYPE_GENERAL,
            ['balance' => 250],
            [],
            ['max_usage' => 2]
        );

        (new GiftCardService($code->code))->setUser($user1)->redeem();
        (new GiftCardService($code->code))->setUser($user2)->redeem();

        $this->assertSame(250, (int) $user1->fresh()->balance);
        $this->assertSame(250, (int) $user2->fresh()->balance);
        $this->assertSame(2, (int) $code->fresh()->usage_count);
        $this->assertSame(2, GiftCardUsage::where('code_id', $code->id)->count());

        // Third redemption exceeds max_usage: the state machine itself must
        // stop it at the real redeem() entry point.
        try {
            (new GiftCardService($code->code))->setUser($user3)->redeem();
            $this->fail('Redeem() beyond max_usage must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已使用', $e->getMessage());
        }

        // A repeat redemption by an earlier user is equally exhausted.
        try {
            (new GiftCardService($code->code))->setUser($user1->fresh())->redeem();
            $this->fail('Repeat redeem() beyond max_usage must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('兑换码不可用：已使用', $e->getMessage());
        }

        $this->assertSame(250, (int) $user1->fresh()->balance);
        $this->assertSame(250, (int) $user2->fresh()->balance);
        $this->assertSame(0, (int) $user3->fresh()->balance);
        $this->assertSame(2, (int) $code->fresh()->usage_count);
        $this->assertSame(2, GiftCardUsage::where('code_id', $code->id)->count());
    }

    public function test_f_a15_01_multi_use_code_uses_distinct_per_use_keys(): void
    {
        $user1 = $this->makeUser(['balance' => 0]);
        $user2 = $this->makeUser(['balance' => 0]);
        [, $code] = $this->makeCard(
            GiftCardTemplate::TYPE_GENERAL,
            ['balance' => 250],
            [],
            ['max_usage' => 2]
        );

        (new GiftCardService($code->code))->setUser($user1)->redeem();
        (new GiftCardService($code->code))->setUser($user2)->redeem();

        $this->assertSame(250, (int) $user1->fresh()->balance);
        $this->assertSame(250, (int) $user2->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('idempotency_key', sprintf('gift_card_redeem:%d:0:self', $code->id))->count());
        $this->assertSame(1, BalanceLog::where('idempotency_key', sprintf('gift_card_redeem:%d:1:self', $code->id))->count());
    }
}
