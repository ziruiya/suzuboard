<?php

namespace Tests\Feature\Machine;

use App\Models\MachineFulfillment;
use App\Models\ServerMachine;
use App\Services\Machine\MachineExclusivityGuard;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\Machine\MachineNodeProvisioner;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class Plan7RegionSwitchRetirementTest extends MachineTestCase
{
    public function test_provision_refuses_while_switch_region_retirement_is_pending(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $f = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($f);
        $this->service()->backfillIp($f->fresh(), [
            'public_ip' => '203.0.113.10',
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
        ]);
        $f = $f->fresh();
        $f->sla_overdue = true;
        $f->save();
        $this->service()->recordUserChoice(
            $f->fresh(),
            $user,
            MachineFulfillment::CHOICE_SWITCH_REGION,
            'SG'
        );

        try {
            app(MachineNodeProvisioner::class)->provision($f->fresh());
            $this->fail('provision must refuse while retirement is pending');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('region switch retirement is pending', $e->getMessage());
        }
        $this->assertTrue($f->fresh()->region_switch_pending);
    }

    public function test_pending_retirement_blocks_switch_backfill_and_double_confirmation(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $f = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($f);
        $this->service()->backfillIp($f->fresh(), [
            'public_ip' => '203.0.113.10',
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
        ]);
        $f = $f->fresh();
        $f->sla_overdue = true;
        $f->save();
        $this->service()->recordUserChoice($f->fresh(), $user, MachineFulfillment::CHOICE_SWITCH_REGION, 'SG');
        $pending = $f->fresh();

        try {
            $this->service()->recordUserChoice($pending, $user, MachineFulfillment::CHOICE_SWITCH_REGION, 'KR');
            $this->fail('switch choice must be refused while retirement is pending');
        } catch (\InvalidArgumentException $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
            $this->assertStringContainsString('region switch retirement is pending', $e->getMessage());
        }
        try {
            $this->service()->backfillIp($pending, ['public_ip' => '203.0.113.11']);
            $this->fail('backfill must be refused while retirement is pending');
        } catch (\InvalidArgumentException $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
            $this->assertStringContainsString('region switch retirement is pending', $e->getMessage());
        }
        $this->assertTrue($pending->fresh()->region_switch_pending);
        $this->assertSame(MachineFulfillment::STATUS_PURCHASE_BLOCKED, $pending->fresh()->status);
        $snapshot = $pending->reclaim_checklist['_region_retirement'];
        $good = [
            'vendor_name' => $snapshot['vendor_name'],
            'vendor_instance_id' => $snapshot['vendor_instance_id'],
            'disposal_action' => 'destroyed',
            'disposal_confirmed_at' => now()->toDateTimeString(),
            'fee_action' => 'contract_terminated',
            'disposal_evidence_ref' => 'ref://retirement',
        ];
        $this->service()->confirmRegionRetirement($pending, $good, 7);
        try {
            $this->service()->confirmRegionRetirement($pending->fresh(), $good, 7);
            $this->fail('double confirmation must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
            $this->assertStringContainsString('region switch retirement is not pending', $e->getMessage());
        }
        $confirmed = $pending->fresh();
        $this->assertFalse($confirmed->region_switch_pending);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $confirmed->status);
    }

    public function test_switch_rechecks_pending_retirement_under_lock(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($fulfillment);
        $this->service()->backfillIp($fulfillment->fresh(), [
            'public_ip' => '203.0.113.10',
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
        ]);
        $fulfillment = $fulfillment->fresh();
        $fulfillment->sla_overdue = true;
        $fulfillment->save();
        $loaded = $fulfillment->fresh();
        $originalRegion = $loaded->region_code;
        $originalChecklist = $loaded->reclaim_checklist;
        $originalRetiredMachineIds = $loaded->retired_machine_ids;

        DB::table('suzu_machine_fulfillments')
            ->where('id', $loaded->id)
            ->update(['region_switch_pending' => true]);

        try {
            $this->service()->recordUserChoice(
                $loaded,
                $user,
                MachineFulfillment::CHOICE_SWITCH_REGION,
                'SG'
            );
            $this->fail('switch choice must be refused when retirement became pending');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('region switch retirement is pending', $e->getMessage());
        }

        $afterRejectedSwitch = $loaded->fresh();
        $this->assertSame($originalRegion, $afterRejectedSwitch->region_code);
        $this->assertSame($originalChecklist, $afterRejectedSwitch->reclaim_checklist);
        $this->assertSame($originalRetiredMachineIds, $afterRejectedSwitch->retired_machine_ids);
        $this->assertTrue($afterRejectedSwitch->region_switch_pending);

        DB::table('suzu_machine_fulfillments')
            ->where('id', $loaded->id)
            ->update(['region_switch_pending' => false]);

        $this->service()->recordUserChoice(
            $loaded,
            $user,
            MachineFulfillment::CHOICE_SWITCH_REGION,
            'SG'
        );

        $switched = $loaded->fresh();
        $this->assertTrue($switched->region_switch_pending);
        $this->assertSame('JP', $switched->region_code);
        $this->assertArrayHasKey('_region_retirement', $switched->reclaim_checklist);
        $this->assertContains((int) $fulfillment->machine_id, array_map('intval', $switched->retired_machine_ids));
    }

    public function test_external_switch_is_pending_and_confirmation_preserves_retired_ownership(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($fulfillment);
        $this->service()->backfillIp($fulfillment->fresh(), [
            'public_ip' => '203.0.113.10',
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
            'resource_expires_at' => now()->addMonth()->toDateTimeString(),
        ]);
        $fulfillment = $fulfillment->fresh();
        $machineId = (int) $fulfillment->machine_id;
        $deadline = $fulfillment->contract_deadline_at->toDateTimeString();
        $fulfillment->delivery_deadline_at = Carbon::parse('2026-11-25 13:00:00');
        $fulfillment->save();
        Carbon::setTestNow('2026-11-25 13:05:00');
        $this->service()->tick();
        Carbon::setTestNow();
        $fulfillment = $fulfillment->fresh();
        $this->assertTrue($fulfillment->sla_overdue);

        $service = app(MachineFulfillmentService::class);
        $service->recordUserChoice(
            $fulfillment->fresh(),
            $fulfillment->user,
            MachineFulfillment::CHOICE_SWITCH_REGION,
            'SG'
        );

        $pending = $fulfillment->fresh();
        $this->assertTrue($pending->region_switch_pending);
        $this->assertSame(MachineFulfillment::STATUS_PURCHASE_BLOCKED, $pending->status);
        $this->assertSame($deadline, $pending->contract_deadline_at->toDateTimeString());
        $this->assertContains($machineId, array_map('intval', $pending->retired_machine_ids));
        $this->assertNotNull(MachineExclusivityGuard::errorFor($machineId));

        $bad = [
            'vendor_name' => 'wrong',
            'vendor_instance_id' => 'wrong',
            'disposal_action' => 'destroyed',
            'disposal_confirmed_at' => '2026-12-01 10:00:00',
            'fee_action' => 'contract_terminated',
            'disposal_evidence_ref' => 'ref://1',
        ];
        try {
            $service->confirmRegionRetirement($pending, $bad, 7);
            $this->fail('mismatched retirement evidence must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('mismatch', $e->getMessage());
        }
        $this->assertTrue($pending->fresh()->region_switch_pending);

        $snapshot = $pending->reclaim_checklist['_region_retirement'];
        $good = $bad;
        $good['vendor_name'] = $snapshot['vendor_name'];
        $good['vendor_instance_id'] = $snapshot['vendor_instance_id'];
        $service->confirmRegionRetirement($pending->fresh(), $good, 7);

        $confirmed = $pending->fresh();
        $this->assertFalse($confirmed->region_switch_pending);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $confirmed->status);
        $this->assertSame('SG', $confirmed->region_code);
        $this->assertContains($machineId, array_map('intval', $confirmed->retired_machine_ids));
        $this->assertNotNull(MachineExclusivityGuard::errorFor($machineId));
    }

    public function test_record_user_choice_refuses_another_users_fulfilment(): void
    {
        // F-TP-10-08: every other recordUserChoice case passes the
        // fulfilment's own user. A different user attempting a region
        // switch on someone else's fulfilment must be refused on
        // ownership grounds and must leave the fulfilment untouched.
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $f = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($f);
        $this->service()->backfillIp($f->fresh(), [
            'public_ip' => '203.0.113.10',
            'vendor_name' => 'TestVendor',
            'vendor_instance_id' => 'ins-001',
        ]);
        $f = $f->fresh();
        $f->sla_overdue = true;
        $f->save();
        $before = $f->fresh();

        $intruder = $this->makeUser();
        $this->assertNotSame($user->id, $intruder->id);
        try {
            $this->service()->recordUserChoice(
                $before,
                $intruder,
                MachineFulfillment::CHOICE_SWITCH_REGION,
                'SG'
            );
            $this->fail('switch choice by a non-owner must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('fulfilment does not belong to this user', $e->getMessage());
        }

        $after = $before->fresh();
        $this->assertFalse($after->region_switch_pending);
        $this->assertSame($before->region_code, $after->region_code);
        $this->assertSame($before->status, $after->status);
        $this->assertSame($before->retired_machine_ids, $after->retired_machine_ids);
        $this->assertSame($before->user_choice, $after->user_choice);
    }

    public function test_switch_without_external_resource_is_immediate(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user, 'JP');
        $this->payOrder($order);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->service()->startPurchase($fulfillment);
        $fulfillment->machine_id = null;
        $fulfillment->vendor_instance_id = null;
        $fulfillment->delivery_deadline_at = Carbon::parse('2026-11-25 13:00:00');
        $fulfillment->save();
        Carbon::setTestNow('2026-11-25 13:05:00');
        $this->service()->tick();
        Carbon::setTestNow();
        $this->assertTrue($fulfillment->fresh()->sla_overdue);

        app(MachineFulfillmentService::class)->recordUserChoice(
            $fulfillment->fresh(),
            $fulfillment->user,
            MachineFulfillment::CHOICE_SWITCH_REGION,
            'SG'
        );
        $switched = $fulfillment->fresh();
        $this->assertFalse($switched->region_switch_pending);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $switched->status);
        $this->assertSame('SG', $switched->region_code);
    }
}
