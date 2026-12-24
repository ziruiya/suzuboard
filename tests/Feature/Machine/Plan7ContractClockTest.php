<?php

namespace Tests\Feature\Machine;

use App\Models\EnterpriseInventoryAlert;
use App\Models\MailLog;
use App\Models\MachineFulfillment;
use App\Services\Machine\MachineFulfillmentService;
use Carbon\Carbon;

class Plan7ContractClockTest extends MachineTestCase
{
    protected function tearDown(): void
    {
        // F-TP-09-28: never leak a frozen clock into later tests,
        // even when an assertion fails mid-test.
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_payment_starts_contract_deadline_exactly_72_hours_later(): void
    {
        Carbon::setTestNow('2026-11-01 08:15:30');
        $order = $this->buyMachinePlan($this->makeUser());
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        $this->assertSame(
            $fulfillment->paid_at->copy()->addHours(72)->toDateTimeString(),
            $fulfillment->contract_deadline_at->toDateTimeString()
        );
    }

    public function test_three_hour_internal_notice_does_not_mark_contract_overdue(): void
    {
        Carbon::setTestNow('2026-11-02 08:00:00');
        $order = $this->buyMachinePlan($this->makeUser());
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow($fulfillment->paid_at->copy()->addHours(3));
        $this->service()->tick();
        $fulfillment = $fulfillment->fresh();
        $this->assertTrue($fulfillment->sla_overdue);
        $this->assertFalse($fulfillment->contract_overdue);
        $this->assertSame(3, (int) $fulfillment->sla_stage);
    }

    public function test_contract_deadline_sends_separate_notice_and_high_priority_alert(): void
    {
        Carbon::setTestNow('2026-11-03 08:00:00');
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user);
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow($fulfillment->contract_deadline_at->copy());
        $this->service()->tick();
        $fulfillment = $fulfillment->fresh();

        $this->assertTrue($fulfillment->contract_overdue);
        $this->assertSame(now()->toDateTimeString(), $fulfillment->contract_notice_at->toDateTimeString());
        // F-TP-09-27: the alert table has no priority/severity column —
        // high priority is carried by the "HIGH PRIORITY" message prefix
        // written by MachineFulfillmentService::adminAlert()'s call site.
        // Pin that prefix and the OPEN status, not just the 72h substring.
        $alert = EnterpriseInventoryAlert::where('alert_type', 'machine_contract_overdue')
            ->where('message', 'like', '%72h%')->firstOrFail();
        $this->assertStringStartsWith('HIGH PRIORITY', $alert->message);
        $this->assertSame(EnterpriseInventoryAlert::STATUS_OPEN, $alert->status);
        // F2-E / M-1: subjects are now the registry bilingual pair
        // "{app} 您的独享整机交付进度说明 / Dedicated Machine Delivery Progress".
        // F-TP-09-27: the notice must be addressed to the purchasing
        // user, not merely exist somewhere with a matching subject.
        $mail = MailLog::where('subject', 'like', '%您的独享整机交付进度说明%')->firstOrFail();
        $this->assertSame($user->email, $mail->email);
    }

    public function test_wait_and_region_switch_choices_preserve_contract_deadline(): void
    {
        $order = $this->buyMachinePlan($this->makeUser());
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $deadline = $fulfillment->contract_deadline_at->toDateTimeString();
        $fulfillment->sla_overdue = true;
        $fulfillment->save();

        $this->service()->recordUserChoice(
            $fulfillment->fresh(),
            $order->user,
            MachineFulfillment::CHOICE_WAIT_ORIGINAL
        );
        $this->assertSame($deadline, $fulfillment->fresh()->contract_deadline_at->toDateTimeString());

        $fulfillment->sla_overdue = true;
        $fulfillment->save();
        $this->service()->recordUserChoice(
            $fulfillment->fresh(),
            $order->user,
            MachineFulfillment::CHOICE_SWITCH_REGION,
            'SG'
        );
        $this->assertSame($deadline, $fulfillment->fresh()->contract_deadline_at->toDateTimeString());
    }

    public function test_internal_notice_termination_review_can_still_trigger_before_contract_deadline(): void
    {
        Carbon::setTestNow('2026-11-04 08:00:00');
        $order = $this->buyMachinePlan($this->makeUser());
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        Carbon::setTestNow($fulfillment->delivery_deadline_at->copy());
        $this->service()->tick();
        Carbon::setTestNow($fulfillment->delivery_deadline_at->copy()->addHours(24));
        $this->service()->tick();
        $fulfillment = $fulfillment->fresh();
        $this->assertTrue($fulfillment->sla_overdue);
        $this->assertTrue($fulfillment->termination_review);
        $this->assertFalse($fulfillment->contract_overdue);
    }
}
