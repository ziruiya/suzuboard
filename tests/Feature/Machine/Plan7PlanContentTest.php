<?php

namespace Tests\Feature\Machine;

use App\Console\Commands\MachinePlanSeed;
use App\Models\Plan;

class Plan7PlanContentTest extends MachineTestCase
{
    public function test_frozen_plan_copy_discloses_monthly_and_fair_use_terms_together(): void
    {
        $content = MachinePlanSeed::planContent();
        // F-TP-10-02: locate the monthly paragraph by its content, not by
        // line position, so seed copy reflow cannot shift the oracle.
        $monthlyParagraphs = array_values(array_filter(
            explode("\n", $content),
            fn ($line) => str_contains($line, '无月度流量额度')
        ));
        $this->assertCount(1, $monthlyParagraphs, 'exactly one paragraph must carry the monthly-quota disclosure');
        $monthlyParagraph = $monthlyParagraphs[0];

        $this->assertStringContainsString('公平使用', $monthlyParagraph);
        $this->assertStringContainsString('10 GiB（10,737,418,240 字节）', $content);
        $this->assertStringContainsString('100 KiB/s（102,400 字节/秒）', $content);
        $this->assertStringContainsString('72 小时', $content);
        $this->assertStringNotContainsString('1TB', $content);
        $this->assertStringNotContainsString('无限制流量', $content);
        $this->assertStringContainsString('本套餐不是"无限速"产品', $content);
        $this->assertStringContainsString('不提供 VPS root', $content);
        $this->assertStringContainsString('不承诺自动故障切换', $content);
        $this->assertStringContainsString('不承诺固定 IP', $content);
    }

    public function test_seed_repairs_existing_copy_and_allowance_without_changing_sale_flags(): void
    {
        $this->machinePlan->content = 'old copy';
        $this->machinePlan->transfer_enable = 1024;
        $this->machinePlan->show = true;
        $this->machinePlan->sell = true;
        $this->machinePlan->save();

        $this->artisan('suzu:machine-plan-seed')->assertExitCode(0);

        $plan = Plan::findOrFail($this->machinePlan->id);
        $this->assertSame(MachinePlanSeed::planContent(), $plan->content);
        $this->assertSame(0, (int) $plan->transfer_enable);
        $this->assertTrue((bool) $plan->show);
        $this->assertTrue((bool) $plan->sell);
    }

    public function test_seed_does_not_relist_a_delisted_plan(): void
    {
        // F-TP-10-01: the true->true case above cannot detect a seed that
        // unconditionally forces show/sell to true. Pre-set both flags to
        // false (a delisted plan) and assert the seed leaves them false.
        $this->machinePlan->content = 'old copy';
        $this->machinePlan->transfer_enable = 1024;
        $this->machinePlan->show = false;
        $this->machinePlan->sell = false;
        $this->machinePlan->save();

        $this->artisan('suzu:machine-plan-seed')->assertExitCode(0);

        $plan = Plan::findOrFail($this->machinePlan->id);
        $this->assertSame(MachinePlanSeed::planContent(), $plan->content);
        $this->assertSame(0, (int) $plan->transfer_enable);
        $this->assertFalse((bool) $plan->show, 'seed must not flip show back on for a delisted plan');
        $this->assertFalse((bool) $plan->sell, 'seed must not flip sell back on for a delisted plan');
    }
}
