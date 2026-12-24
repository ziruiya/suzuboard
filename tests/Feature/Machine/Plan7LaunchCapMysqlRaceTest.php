<?php

namespace Tests\Feature\Machine;

use App\Exceptions\ApiException;
use App\Models\MachineFulfillment;
use App\Models\Order;
use App\Models\User;
use App\Services\Machine\MachineFulfillmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Plan7LaunchCapMysqlRaceTest extends MachineTestCase
{
    protected function setUpTraits()
    {
        // MachineTestCase creates fixtures immediately after RefreshDatabase.
        // DB-09 gate: explicit skip locally, hard failure in CI / dedicated
        // runs (see DatabaseIsolation::requireMysqlVersion). Dedicated
        // entry point: ci/run-dedicated-concurrency.sh (MySQL 5.7 suite).
        \Tests\DatabaseIsolation::requireMysql('P7_MYSQL_RACE');

        return parent::setUpTraits();
    }

    public function test_two_processes_contend_for_single_launch_slot(): void
    {
        admin_setting([MachineFulfillmentService::LAUNCH_CAP_SETTING => 0]);
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $orderA = $this->buyMachinePlan($userA);
        $orderB = $this->buyMachinePlan($userB);
        MachineFulfillment::query()->delete();
        admin_setting([MachineFulfillmentService::LAUNCH_CAP_SETTING => 1]);

        // The coordinator runs this test against a throwaway MySQL database.
        DB::commit();

        $dir = sys_get_temp_dir() . '/p7ga-race-' . Str::random(10);
        mkdir($dir);
        $barrier = $dir . '/barrier';
        $fixture = __DIR__ . '/fixtures/launch_cap_race.php';
        $resultA = $dir . '/a.json';
        $resultB = $dir . '/b.json';

        // F-TP-09-34: child stdout/stderr go to files, not pipes —
        // unread pipes can fill and deadlock the child, and the
        // proc_close exit code is asserted for every child.
        $processes = [];
        foreach ([[$orderA->id, $resultA], [$orderB->id, $resultB]] as $i => [$orderId, $result]) {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' ' .
                escapeshellarg($barrier) . ' ' . escapeshellarg((string) $orderId) . ' ' . escapeshellarg($result);
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $dir . '/child-' . $i . '.out', 'a'],
                2 => ['file', $dir . '/child-' . $i . '.err', 'a'],
            ];
            $processes[] = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 3));
            fclose($pipes[0]);
        }
        file_put_contents($barrier, 'go');

        $outcomes = [];
        foreach ($processes as $i => $process) {
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, 'race child must exit cleanly; see child-' . $i . '.err in ' . $dir);
            $result = $i === 0 ? $resultA : $resultB;
            $this->assertFileExists($result);
            $outcome = json_decode((string) file_get_contents($result), true);
            $outcome['order_id'] = $i === 0 ? $orderA->id : $orderB->id;
            $outcomes[] = $outcome;
        }

        $successes = array_values(array_filter($outcomes, fn(array $v) => ($v['outcome'] ?? null) === 'success'));
        $rejections = array_values(array_filter($outcomes, fn(array $v) => ($v['outcome'] ?? null) === 'api_exception'));

        $this->assertCount(1, $successes);
        $this->assertCount(1, $rejections);
        $this->assertStringContainsString('同时仅接受一笔订单', $rejections[0]['message']);
        $this->assertSame(1, MachineFulfillment::count());
        // F-TP-09-35: the surviving fulfilment must belong to the
        // order the winning child reported as successful.
        $this->assertSame((int) $successes[0]['order_id'], (int) MachineFulfillment::firstOrFail()->order_id);
    }
}
