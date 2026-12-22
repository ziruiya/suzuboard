<?php

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    Tests\DatabaseIsolation::install($app);
    Tests\DatabaseIsolation::requireMysql('P7_MYSQL_RACE');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($argc !== 4) {
    fwrite(STDERR, "usage: launch_cap_race.php <barrier> <order-id> <result-file>\n");
    exit(2);
}

$barrier = $argv[1];
$orderId = (int) $argv[2];
$resultFile = $argv[3];

// F-TP-10-14: bounded wait — if the parent dies before releasing the
// barrier, exit with a diagnosable error instead of spinning forever.
$barrierDeadline = microtime(true) + 60.0;
while (!file_exists($barrier)) {
    if (microtime(true) > $barrierDeadline) {
        fwrite(STDERR, "launch_cap_race: barrier {$barrier} not released within 60s\n");
        exit(3);
    }
    usleep(10000);
}

try {
    $order = App\Models\Order::findOrFail($orderId);
    $plan = App\Models\Plan::findOrFail($order->plan_id);
    $user = App\Models\User::findOrFail($order->user_id);
    $service = $app->make(App\Services\Machine\MachineFulfillmentService::class);
    $service->createForOrder($order, $plan, 'JP', $user);
    $outcome = ['outcome' => 'success'];
} catch (Throwable $e) {
    $outcome = [
        'outcome' => $e instanceof App\Exceptions\ApiException ? 'api_exception' : 'error',
        'message' => $e->getMessage(),
    ];
}

// F-TP-10-14: atomic publish (temp file in the same directory + rename)
// so the parent can never read a half-written JSON result.
$tmpResult = $resultFile . '.tmp.' . getmypid();
file_put_contents($tmpResult, json_encode($outcome));
rename($tmpResult, $resultFile);
