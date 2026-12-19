<?php

namespace App\Console\Commands;

use App\Services\OrderService;
use Illuminate\Console\Command;

/**
 * M13-M10-005 (D-1): periodic sweeper for pending/retryable failed
 * order open obligations and stale (>1h) pending warning emission.
 */
class DrainOrderOpenObligations extends Command
{
    protected $signature = 'suzu:drain-order-open-obligations {--no-backoff : Ignore retry backoff delays}';
    protected $description = 'Drain pending/retryable order open follow-up obligations and warn on stale pending rows';

    public function handle(): int
    {
        $stats = OrderService::drainPendingOpenObligations(
            respectBackoff: !$this->option('no-backoff'),
        );
        $this->info('order open obligations drain: ' . json_encode($stats));
        return self::SUCCESS;
    }
}
