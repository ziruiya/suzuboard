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

while (!file_exists($barrier)) {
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

file_put_contents($resultFile, json_encode($outcome));
