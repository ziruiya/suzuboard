<?php

/**
 * Shard B5 MySQL concurrency worker (C02 / C15 form). Spawned by
 * ShardB5MysqlConcurrencyTest as an independent PHP process against
 * a throwaway test MySQL database; synchronises with its
 * sibling on a barrier file, performs ONE move/open/status operation
 * and writes the outcome as JSON.
 *
 * Usage: move_race.php <barrier> <op> <params-json> <result-file>
 * Ops: commit | withdraw | open | status
 */

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    Tests\DatabaseIsolation::install($app);
    Tests\DatabaseIsolation::requireMysql('SHARD_B5_MYSQL_CONCURRENCY');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($argc !== 5) {
    fwrite(STDERR, "usage: move_race.php <barrier> <op> <params-json> <result-file>\n");
    exit(2);
}

[$_, $barrier, $op, $paramsJson, $resultFile] = $argv;
$params = json_decode($paramsJson, true) ?: [];

$barrierDeadline = microtime(true) + 120;
while (!file_exists($barrier)) {
    if (microtime(true) >= $barrierDeadline) {
        fwrite(STDERR, "barrier timeout: parent never released the race\n");
        exit(3);
    }
    usleep(10000);
}

$write = static function (array $outcome) use ($resultFile): void {
    file_put_contents($resultFile, json_encode($outcome));
};

try {
    switch ($op) {
        case 'commit':
            $move = $app->make(App\Services\Shard\ShardMoveExecutor::class)
                ->commit((int) $params['move_id'], 'race');
            $write(['outcome' => 'success', 'state' => $move->state,
                'failure_reason' => $move->failure_reason]);
            break;

        case 'withdraw':
            $move = $app->make(App\Services\Shard\ShardMoveService::class)
                ->withdraw((int) $params['move_id'], 'race');
            $write(['outcome' => 'success', 'state' => $move->state]);
            break;

        case 'open':
            $service = $app->make(App\Services\Shard\ShardAttributionService::class);
            $user = App\Models\User::findOrFail((int) $params['user_id']);
            $plan = App\Models\Plan::findOrFail((int) $params['plan_id']);
            $order = App\Models\Order::findOrFail((int) $params['order_id']);
            $result = Illuminate\Support\Facades\DB::transaction(
                static fn () => $service->ensureAttributionForOpen($user, $plan, $order, time()),
                3
            );
            $write(['outcome' => 'success', 'shard_id' => $result['shard_id'] ?? null,
                'created' => $result['created'] ?? null]);
            break;

        case 'status':
            $service = $app->make(App\Services\Shard\ShardAttributionService::class);
            $result = Illuminate\Support\Facades\DB::transaction(
                static fn () => $service->changeShardStatus(
                    (int) $params['shard_id'], (int) $params['to'], 'race'),
                3
            );
            $write(['outcome' => 'success', 'status' => $result['status'] ?? null]);
            break;

        default:
            fwrite(STDERR, "unknown op {$op}\n");
            exit(2);
    }
} catch (App\Services\Shard\ShardException $e) {
    $write(['outcome' => 'shard_exception', 'reason' => $e->reason]);
} catch (DomainException $e) {
    $write(['outcome' => 'domain_exception', 'message' => $e->getMessage()]);
} catch (Illuminate\Database\QueryException $e) {
    $write(['outcome' => str_contains($e->getMessage(), 'Lock wait timeout')
        ? 'lock_timeout' : 'query_error', 'message' => substr($e->getMessage(), 0, 200)]);
} catch (Throwable $e) {
    $write(['outcome' => 'error', 'message' => get_class($e) . ': ' . substr($e->getMessage(), 0, 200)]);
}
