<?php

namespace App\Console\Commands;

use App\Services\Log3\RetentionPurge;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class Log3PurgeRetention extends Command
{
    protected $signature = 'log3:purge-retention {--days= : Override the configured retention window (days)}';
    protected $description = 'Purge LOG-3 per-user records older than the configured retention (default 7 days)';

    public function handle(RetentionPurge $purge): int
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : null;
        $result = $purge->purge(CarbonImmutable::now('UTC'), $days, function (string $line) {
            $this->info($line);
        });
        $this->info("log3 retention purge done retention_days={$result['retention_days']} cutoff_utc={$result['cutoff_utc']}");

        return self::SUCCESS;
    }
}
