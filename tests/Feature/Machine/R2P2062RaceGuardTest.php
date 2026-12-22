<?php

namespace Tests\Feature\Machine;

use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\RelayPortClaim;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\Relay\RelayMachineService;
use App\Services\Relay\RelayRuleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R2-P2-062 (F-P-24-01/02/03/05/14): locked re-check discipline for the
 * machine fulfilment + port rotation paths. Concurrency is simulated
 * with the established retrieved-event interleave: the first hydration
 * of the target row flips the DB row to its concurrently-advanced
 * state, exactly as a competing writer would between the caller's
 * selection and its write.
 */
class R2P2062RaceGuardTest extends MachineTestCase
{
    /** F-P-24-01: renewal re-check inside the plan-locked transaction. */
    public function test_create_for_order_rechecks_renewal_inside_transaction(): void
    {
        admin_setting([MachineFulfillmentService::LAUNCH_CAP_SETTING => 0]);
        $user = $this->makeUser();
        $order1 = $this->buyMachinePlan($user);
        $existing = MachineFulfillment::where('order_id', $order1->id)->firstOrFail();
        // The pre-existing fulfilment is cancelled, so the outer
        // renewal check finds nothing — until a concurrent checkout
        // for the same user+plan lands one mid-transaction.
        DB::table('suzu_machine_fulfillments')->where('id', $existing->id)
            ->update(['status' => MachineFulfillment::STATUS_CANCELLED]);

        $attrs = $order1->getAttributes();
        unset($attrs['id']);
        $attrs['trade_no'] = 'T' . Str::random(16);
        $order2 = Order::forceCreate($attrs);

        $flipped = false;
        Plan::retrieved(function (Plan $plan) use (&$flipped, $existing) {
            if (!$flipped && (int) $plan->id === (int) $this->machinePlan->id) {
                $flipped = true;
                DB::table('suzu_machine_fulfillments')->where('id', $existing->id)
                    ->update(['status' => MachineFulfillment::STATUS_DELIVERED]);
            }
        });

        $result = $this->service()->createForOrder($order2, $this->machinePlan, 'JP', $user->fresh());

        $this->assertTrue($flipped, 'fixture must interleave the concurrent fulfilment');
        $this->assertSame((int) $existing->id, (int) $result->id, 'must fold into the concurrently created fulfilment');
        $this->assertSame(1, MachineFulfillment::where('user_id', $user->id)->where('plan_id', $this->machinePlan->id)->count(), 'no dual fulfilment');
    }

    /** F-P-24-02: cancel must not overwrite a concurrently paid fulfilment. */
    public function test_cancel_for_order_rechecks_status_under_lock(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user);
        $f = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $f->status);

        $flipped = false;
        MachineFulfillment::retrieved(function (MachineFulfillment $model) use (&$flipped, $f) {
            if (!$flipped && (int) $model->id === (int) $f->id && $model->status === MachineFulfillment::STATUS_WAITING_PAYMENT) {
                $flipped = true;
                DB::table('suzu_machine_fulfillments')->where('id', $f->id)
                    ->update(['status' => MachineFulfillment::STATUS_PAID_PENDING_PURCHASE]);
            }
        });

        $this->service()->cancelForOrder($order);

        $this->assertTrue($flipped, 'fixture must interleave the payment');
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $f->fresh()->status, 'paid fulfilment must not be cancelled by a stale cancel');
        $this->assertSame(0, MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.cancelled')->count());
    }

    /** F-P-24-03: deliver() refuses a row a concurrent leg already delivered. */
    public function test_deliver_rechecks_status_under_lock(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);
        $deliveredAt = $f->delivered_at;
        DB::table('suzu_machine_fulfillments')->where('id', $f->id)
            ->update(['status' => MachineFulfillment::STATUS_VERIFYING]);
        $stale = $f->fresh();
        $this->assertSame(MachineFulfillment::STATUS_VERIFYING, $stale->status);

        // A concurrent verification leg delivers the row after the
        // caller's instance was loaded (stale VERIFYING instance,
        // DB already DELIVERED with its original delivered_at).
        DB::table('suzu_machine_fulfillments')->where('id', $f->id)
            ->update(['status' => MachineFulfillment::STATUS_DELIVERED]);

        Carbon::setTestNow(now()->addHours(2));
        try {
            $this->service()->deliver($stale);
            $this->fail('deliver must refuse an already-delivered fulfilment');
        } catch (\InvalidArgumentException $e) {
            $fresh = $f->fresh();
            $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $fresh->status);
            $this->assertSame($deliveredAt->toDateTimeString(), $fresh->delivered_at->toDateTimeString(), 'delivered_at must not be overwritten');
            $this->assertSame(1, MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.delivered')->count(), 'no duplicate delivered transition');
        } finally {
            Carbon::setTestNow();
        }
    }

    /** F-P-24-03: runVerification on an already-delivered row is a no-op. */
    public function test_run_verification_skips_already_delivered(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->status);
        $verifyingBefore = MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.verifying')->count();
        $deliveredBefore = MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.delivered')->count();

        $stale = $f->fresh();
        $stale->status = MachineFulfillment::STATUS_VERIFYING; // in-memory only
        $result = $this->service()->runVerification($stale);

        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $result->status);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->fresh()->status);
        $this->assertSame($verifyingBefore, MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.verifying')->count(), 'verification leg must not re-run');
        $this->assertSame($deliveredBefore, MachineFulfillmentLog::where('fulfillment_id', $f->id)->where('event', 'fulfillment.delivered')->count(), 'delivery must not repeat');
    }

    /** F-P-24-05: supersede must not drag a concurrently moved row into grace. */
    public function test_supersede_rechecks_status_under_lock(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);

        $flipped = false;
        MachineFulfillment::retrieved(function (MachineFulfillment $model) use (&$flipped, $f) {
            if (!$flipped && (int) $model->id === (int) $f->id && $model->status === MachineFulfillment::STATUS_DELIVERED) {
                $flipped = true;
                DB::table('suzu_machine_fulfillments')->where('id', $f->id)
                    ->update(['status' => MachineFulfillment::STATUS_SUSPENDED]);
            }
        });

        $this->service()->supersedeActiveMachine($user->fresh(), 'switch to port tier');

        $this->assertTrue($flipped, 'fixture must interleave the concurrent move');
        $fresh = $f->fresh();
        $this->assertSame(MachineFulfillment::STATUS_SUSPENDED, $fresh->status, 'concurrently suspended fulfilment must not be forced into grace');
        $this->assertNull($fresh->grace_until);
    }

    /** F-P-24-05: tick expiry (beginGrace) must skip a concurrently moved row. */
    public function test_tick_begin_grace_rechecks_status_under_lock(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);
        $user->expired_at = time() - 60;
        $user->save();

        $flipped = false;
        MachineFulfillment::retrieved(function (MachineFulfillment $model) use (&$flipped, $f) {
            if (!$flipped && (int) $model->id === (int) $f->id && $model->status === MachineFulfillment::STATUS_DELIVERED) {
                $flipped = true;
                DB::table('suzu_machine_fulfillments')->where('id', $f->id)
                    ->update(['status' => MachineFulfillment::STATUS_SUSPENDED]);
            }
        });

        $this->service()->tick();

        $this->assertTrue($flipped, 'fixture must interleave the concurrent move');
        $this->assertSame(MachineFulfillment::STATUS_SUSPENDED, $f->fresh()->status, 'concurrently suspended fulfilment must not be forced into grace by tick expiry');
    }

    /** F-P-24-14: allocation never lands on a port occupied on the shared machine. */
    public function test_rotation_allocation_skips_occupied_pool_head(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);
        $user = $user->fresh();
        $node = Server::findOrFail($f->reality_server_id);

        $relayMachine = ServerMachine::create([
            'name' => '中转机', 'token' => Str::random(40), 'is_active' => true, 'relay_tier' => 'small',
            'role' => ServerMachine::ROLE_RELAY,
        ]);
        ServerMachine::findOrFail($node->machine_id)->forceFill(['public_address' => '203.0.113.10'])->save();
        app(RelayMachineService::class)->enable($relayMachine);
        $rule = app(RelayRuleService::class)->create($relayMachine->fresh(), [
            'name' => '整机-Reality 入口', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0',
            'listen_port' => 20001, 'target_type' => 'NODE', 'target_node_id' => $node->id,
        ], 'admin', 1);
        $node->port = '20001';
        $node->save();

        // Occupy the pool head on BOTH shared surfaces: a foreign claim
        // on the relay machine and a foreign node on the landing machine.
        RelayPortClaim::create(['machine_id' => $relayMachine->id, 'listen_port' => 20000, 'rule_id' => $rule->id + 999, 'transport' => 'tcp', 'bind_family' => 'ipv4', 'bind_ip' => '0.0.0.0']);
        Server::create([
            'name' => '占位节点', 'type' => Server::TYPE_VLESS, 'host' => 'other.example.test',
            'port' => '20000', 'server_port' => 20000, 'group_ids' => [], 'show' => true, 'enabled' => true,
            'machine_id' => $node->machine_id, 'rate' => 1, 'sort' => 999,
        ]);

        $results = app(\App\Services\Machine\PortRotationService::class)->rotateForUser($user);
        $relayResult = collect($results)->firstWhere('server_id', $node->id);
        $this->assertSame('relay', $relayResult['provider']);
        $this->assertNotSame(20000, $relayResult['entry_port'], 'entry must not collide with the foreign claim');
        $this->assertNotSame(20000, $relayResult['new_port'], 'landing must not collide with the foreign node');
        $this->assertSame($relayResult['entry_port'], (int) $rule->fresh()->listen_port);
        $this->assertTrue(RelayPortClaim::where('machine_id', $relayMachine->id)->where('listen_port', $relayResult['entry_port'])->where('rule_id', $rule->id)->exists());
    }
}
