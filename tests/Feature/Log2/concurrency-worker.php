<?php

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    Tests\DatabaseIsolation::install($app);
    Tests\DatabaseIsolation::requireMysql('LOG2_MYSQL_CONCURRENCY');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

$work = $argv[1] ?? '';
$now = Carbon\CarbonImmutable::parse($argv[2] ?? 'now', 'UTC');
$barrier = $argv[3] ?? '';
while (!is_file($barrier)) {
    usleep(1000);
}

try {
    if ($work === 'drain') {
        app(App\Services\Log2\ForensicInbox::class)->drain($now, 10);
    } elseif ($work === 'retention') {
        app(App\Services\Log1\Retention::class)->clean($now, static fn () => null);
    } else {
        exit(2);
    }
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}
