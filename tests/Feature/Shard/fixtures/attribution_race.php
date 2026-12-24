<?php

/**
 * Shard B2 MySQL concurrency worker (C15). Spawned by
 * ShardB2MysqlConcurrencyTest as an independent PHP process against
 * a throwaway test MySQL database; synchronises with its
 * sibling on a barrier file, performs ONE attribution operation and
 * writes the outcome as JSON.
 *
 * Usage: attribution_race.php <barrier> <op> <params-json> <result-file>
 * Ops: open | open_timeout | repair | status | hold_user
 */

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    Tests\DatabaseIsolation::install($app);
    Tests\DatabaseIsolation::requireMysql('SHARD_B2_MYSQL_CONCURRENCY');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($argc !== 5) {
    fwrite(STDERR, "usage: attribution_race.php <barrier> <op> <params-json> <result-file>\n");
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
    $service = $app->make(App\Services\Shard\ShardAttributionService::class);

    switch ($op) {
        case 'open':
        case 'open_timeout':
            if ($op === 'open_timeout') {
                Illuminate\Support\Facades\DB::statement(
                    'SET SESSION innodb_lock_wait_timeout = ' . (int) ($params['lock_wait'] ?? 2));
            }
            $user = App\Models\User::findOrFail((int) $params['user_id']);
            $plan = App\Models\Plan::findOrFail((int) $params['plan_id']);
            $order = App\Models\Order::findOrFail((int) $params['order_id']);
            $attempts = $op === 'open_timeout' ? 1 : 3;
            $result = Illuminate\Support\Facades\DB::transaction(
                static fn () => $service->ensureAttributionForOpen($user, $plan, $order, time()),
                $attempts
            );
            $write(['outcome' => 'success', 'shard_id' => $result['shard_id'] ?? null,
                'created' => $result['created'] ?? null]);
            break;

        case 'repair':
            $user = App\Models\User::findOrFail((int) $params['user_id']);
            $target = isset($params['target']) ? (int) $params['target'] : null;
            $result = Illuminate\Support\Facades\DB::transaction(
                static fn () => $service->repairAttribution($user, $target, 'race'),
                3
            );
            $write(['outcome' => 'success', 'changed' => $result['changed'] ?? null,
                'shard_id' => $result['shard_id'] ?? null]);
            break;

        case 'status':
            $result = Illuminate\Support\Facades\DB::transaction(
                static fn () => $service->changeShardStatus((int) $params['shard_id'], (int) $params['to'], 'race'),
                3
            );
            $write(['outcome' => 'success', 'status' => $result['status'] ?? null]);
            break;

        case 'hold_user':
            Illuminate\Support\Facades\DB::transaction(function () use ($params): void {
                Illuminate\Support\Facades\DB::table('v2_user')
                    ->where('id', (int) $params['user_id'])->lockForUpdate()->first();
                file_put_contents($params['ready_file'], 'locked');
                sleep((int) ($params['hold_seconds'] ?? 3));
            });
            $write(['outcome' => 'success']);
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
        ? 'lock_timeout' : 'query_error', 'message' => substr($e->getMessage(), 0, 200),
        'driver_code' => isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : null,
        'sqlstate' => $e->errorInfo[0] ?? null]);
} catch (Throwable $e) {
    $write(['outcome' => 'error', 'message' => get_class($e) . ': ' . substr($e->getMessage(), 0, 200)]);
}
