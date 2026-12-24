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

$waitForFile = static function (string $file, int $timeoutSeconds, string $description): void {
    $deadline = microtime(true) + $timeoutSeconds;
    while (!is_file($file)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException("Timed out after {$timeoutSeconds}s waiting for {$description}: {$file}");
        }
        usleep(1000);
    }
};

try {
    $work = $argv[1] ?? '';
    $now = Carbon\CarbonImmutable::parse($argv[2] ?? 'now', 'UTC');
    $barrier = $argv[3] ?? '';
    // Bounded barrier wait: if the parent dies before releasing the
    // workers, exit in a controlled way instead of spinning forever.
    $waitForFile($barrier, 120, 'barrier file');

    // Rendezvous: announce this worker inside the work section and wait
    // for the peer to announce itself too, so both are provably inside
    // the race window at the same time.
    $peer = ['drain' => 'retention', 'retention' => 'drain'][$work] ?? null;
    $peerSeen = false;
    if ($peer !== null) {
        $directory = dirname($barrier);
        file_put_contents("{$directory}/{$work}.started", (string) microtime(true));
        $waitForFile("{$directory}/{$peer}.started", 30, 'peer start marker');
        $peerSeen = true;
    }

    if ($work === 'drain') {
        $counts = app(App\Services\Log2\ForensicInbox::class)->drain($now, 10);
        $outcome = ['peer_seen' => $peerSeen, 'counts' => $counts];
    } elseif ($work === 'retention') {
        app(App\Services\Log1\Retention::class)->clean($now, static fn () => null);
        $outcome = ['peer_seen' => $peerSeen, 'counts' => null];
    } else {
        exit(2);
    }
    file_put_contents(dirname($barrier) . "/{$work}.outcome.json", json_encode($outcome, JSON_THROW_ON_ERROR));
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}
