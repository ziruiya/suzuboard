<?php

namespace Tests\Feature\Machine;

use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Support\Facades\Artisan;

class Plan7UnlimitedTrafficTest extends MachineTestCase
{
    public function test_delivered_lifecycle_exposes_only_delivered_dedicated_nodes(): void
    {
        $user = $this->makeUser([
            'plan_id' => $this->machinePlan->id,
            'transfer_enable' => 0,
            'expired_at' => null,
        ]);
        $f = $this->deliverFor($user);
        $nodeIds = $f->nodeIds();
        // F-TP-10-10: the three visibility loops below iterate $nodeIds;
        // without this guard an empty node set would pass them vacuously.
        $this->assertNotEmpty($nodeIds, 'delivered fulfilment must expose at least one node');

        $this->assertTrue($user->fresh()->hasUnlimitedTraffic());
        $this->assertTrue(app(UserService::class)->isAvailable($user->fresh()));
        $this->assertTrue(app(UserService::class)->getAvailableUsers()->contains('id', $user->id));
        foreach ($nodeIds as $nodeId) {
            $node = Server::findOrFail($nodeId);
            $this->assertTrue(ServerService::getAvailableUsers($node)->contains('id', $user->id));
        }

        $this->service()->suspend($f);
        foreach ($nodeIds as $nodeId) {
            $this->assertFalse(ServerService::getAvailableUsers(Server::findOrFail($nodeId))->contains('id', $user->id));
        }

        $f = $f->fresh();
        $f->status = \App\Models\MachineFulfillment::STATUS_RECLAIM_PENDING;
        $f->reclaim_checklist = [
            'entitlement_stopped' => ['done' => true],
            'retention_elapsed' => ['done' => true],
        ];
        $f->save();
        foreach ($nodeIds as $nodeId) {
            $this->assertFalse(ServerService::getAvailableUsers(Server::findOrFail($nodeId))->contains('id', $user->id));
        }
    }

    public function test_plan7_zero_quota_is_available_but_ordinary_zero_quota_is_not(): void
    {
        $plan7 = $this->machinePlan;
        $plan7->transfer_enable = 0;
        $plan7->save();
        $plan7User = $this->makeUser(['plan_id' => $plan7->id, 'transfer_enable' => 0, 'expired_at' => null]);

        $ordinary = Plan::create([
            'group_id' => $this->plainGroup->id,
            'transfer_enable' => 0,
            'name' => 'Ordinary',
            'show' => true,
            'machine_region_required' => 0,
            'prices' => [],
        ]);
        $ordinaryUser = $this->makeUser(['plan_id' => $ordinary->id, 'transfer_enable' => 0, 'expired_at' => null]);

        $service = app(UserService::class);
        $this->assertTrue($plan7User->hasUnlimitedTraffic());
        $this->assertTrue($service->isAvailable($plan7User));
        $this->assertFalse($ordinaryUser->hasUnlimitedTraffic());
        $this->assertFalse($service->isAvailable($ordinaryUser));
        $this->assertTrue($service->getAvailableUsers()->contains('id', $plan7User->id));
        $this->assertFalse($service->getAvailableUsers()->contains('id', $ordinaryUser->id));
    }

    public function test_plan7_banned_and_expired_users_remain_unavailable(): void
    {
        $plan7User = $this->makeUser([
            'plan_id' => $this->machinePlan->id,
            'transfer_enable' => 0,
            'expired_at' => null,
            'banned' => 1,
        ]);
        $this->assertFalse(app(UserService::class)->isAvailable($plan7User));

        $expired = $this->makeUser([
            'plan_id' => $this->machinePlan->id,
            'transfer_enable' => 0,
            'expired_at' => time() - 60,
        ]);
        $this->assertFalse(app(UserService::class)->isAvailable($expired));
    }

    public function test_traffic_exceeded_does_not_flag_plan7_user(): void
    {
        $plan7User = $this->makeUser([
            'plan_id' => $this->machinePlan->id,
            'transfer_enable' => 0,
            'u' => 999,
            'd' => 999,
            'expired_at' => null,
        ]);
        Artisan::call('check:traffic-exceeded');
        $this->assertFalse((bool) $plan7User->fresh()->banned);
    }
}
