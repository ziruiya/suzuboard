<?php

namespace Tests\Feature\Machine;

use App\Models\MachineFulfillment;
use Illuminate\Support\Facades\DB;

/**
 * D-P1-17: the fulfilment reclaim path must not move a row that a
 * concurrent renewal already restored to DELIVERED after it was
 * selected in its old state.
 */
class Plan7ReclaimRaceTest extends MachineTestCase
{
    public function test_tick_skips_fulfilment_renewed_after_grace_selection(): void
    {
        $user = $this->makeUser();
        $f = $this->deliverFor($user);

        // Subscription lapses: tick moves the fulfilment into grace.
        $user->expired_at = time() - 60;
        $user->save();
        $this->service()->tick();
        $f = $f->fresh();
        $this->assertSame(MachineFulfillment::STATUS_GRACE_HELD, $f->status);

        // Retention window has elapsed, so the next tick selects it.
        DB::table('suzu_machine_fulfillments')->where('id', $f->id)
            ->update(['grace_until' => now()->subHour()->toDateTimeString()]);

        // Interleave: the moment tick hydrates the GRACE_HELD row (its
        // selection), a concurrent renewal restores the DB row to
        // DELIVERED — before tick attempts the reclaim transition.
        $renewed = false;
        MachineFulfillment::retrieved(function (MachineFulfillment $model) use (&$renewed) {
            if (!$renewed && $model->status === MachineFulfillment::STATUS_GRACE_HELD) {
                $renewed = true;
                DB::table('suzu_machine_fulfillments')->where('id', $model->id)->update([
                    'status' => MachineFulfillment::STATUS_DELIVERED,
                    'grace_until' => null,
                ]);
            }
        });

        $stats = $this->service()->tick();

        $this->assertTrue($renewed, 'fixture must actually interleave the renewal');
        $this->assertSame(0, $stats['reclaim_pending']);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->fresh()->status);
    }

    public function test_mark_blocked_rechecks_status_under_lock(): void
    {
        $user = $this->makeUser();
        $order = $this->buyMachinePlan($user);
        $this->payOrder($order);
        $f = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $f->status);

        // The row moves on after the admin's screen loaded it.
        DB::table('suzu_machine_fulfillments')->where('id', $f->id)
            ->update(['status' => MachineFulfillment::STATUS_DELIVERED]);

        try {
            $this->service()->markBlocked($f, 'vendor sold out');
            $this->fail('markBlocked must refuse a fulfilment that is no longer in flight');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is ' . MachineFulfillment::STATUS_DELIVERED, $e->getMessage());
            $this->assertStringContainsString('expected one of', $e->getMessage());
            $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->fresh()->status);
        }
    }
}
