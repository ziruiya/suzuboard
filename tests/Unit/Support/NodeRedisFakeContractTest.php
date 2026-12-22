<?php

namespace Tests\Unit\Support;

use App\Services\DeviceStateService;
use Illuminate\Support\Facades\Redis;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

/**
 * DB-06 contract for NodeRedisFake (F-TP-25-16): the fake re-implements
 * the production Lua scripts in PHP, so the suites that use it validate
 * the replica instead of real Redis. This contract pins the fake's
 * observable behaviour to the semantics documented on the production
 * side (DeviceStateService::reportDevices): a complete snapshot replaces
 * ONLY the reporting node's fields in the shared per-user hashes, a
 * legacy (incomplete) report only refreshes, and other nodes' fields are
 * preserved. If the fake drifts from those semantics, this fails here
 * rather than silently blessing the suites above it. Residual risk: the
 * fake still cannot prove the real Lua executes identically on a real
 * Redis — that needs a Redis-backed integration run, out of scope here.
 */
class NodeRedisFakeContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // reportDevices also stamps online counts on the users table.
        \Illuminate\Support\Facades\Schema::create('v2_user', function ($table) {
            $table->increments('id');
            $table->integer('online_count')->nullable();
            $table->timestamp('last_online_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_device_script_semantics_match_the_production_contract(): void
    {
        $redis = new NodeRedisFake();
        Redis::swap($redis);
        $service = new DeviceStateService();

        // Node 7 reports user 1 with two IPs (complete), node 9 reports
        // the same user with one IP (complete): both nodes' fields live
        // side by side in the user's hash.
        $service->reportDevices(7, [1 => ['192.0.2.1', '192.0.2.2']], true);
        $service->reportDevices(9, [1 => ['192.0.2.9']], true);
        $fields = array_keys($redis->hgetall('user_devices:1'));
        sort($fields);
        $this->assertSame(['7:192.0.2.1', '7:192.0.2.2', '9:192.0.2.9'], $fields);

        // A complete snapshot from node 7 replaces only node 7's fields.
        $service->reportDevices(7, [1 => ['192.0.2.3']], true);
        $fields = array_keys($redis->hgetall('user_devices:1'));
        sort($fields);
        $this->assertSame(['7:192.0.2.3', '9:192.0.2.9'], $fields);

        // A legacy (incomplete) report refreshes/adds but never deletes.
        $service->reportDevices(7, [1 => ['192.0.2.4']], false);
        $fields = array_keys($redis->hgetall('user_devices:1'));
        sort($fields);
        $this->assertSame(['7:192.0.2.3', '7:192.0.2.4', '9:192.0.2.9'], $fields);

        // A malformed snapshot must not authorize deletions either.
        $service->reportDevices(7, ['x' => ['192.0.2.99']], true);
        $fields = array_keys($redis->hgetall('user_devices:1'));
        sort($fields);
        $this->assertSame(['7:192.0.2.3', '7:192.0.2.4', '9:192.0.2.9'], $fields);
    }
}
