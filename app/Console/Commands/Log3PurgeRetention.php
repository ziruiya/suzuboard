<?php

namespace App\Console\Commands;

use App\Services\Log3\RetentionPurge;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class Log3PurgeRetention extends Command
{
    protected $signature = 'log3:purge-retention {--days= : Override the configured retention window (days)} {--force : Required when --days shortens the configured retention window}';
    protected $description = 'Purge LOG-3 per-user records older than the configured retention (default 7 days)';

    public function handle(RetentionPurge $purge): int
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : null;
        // F-P-01-47: --days=1 previously shrank the retention window
        // to a single day and bulk-purged LOG-3 personal records
        // with no guard at all. Shortening the CONFIGURED retention
        // is a destructive deviation and now requires an explicit
        // --force; extending it (or matching it) is unaffected.
        if ($days !== null && !$this->option('force')) {
            $configured = max(1, (int) config('log3.retention_days', 7));
            if ($days < $configured) {
                $this->error("Refusing to shorten the configured retention ({$configured} days) to {$days} day(s) without --force; no records were purged");
                return self::FAILURE;
            }
        }
        $result = $purge->purge(CarbonImmutable::now('UTC'), $days, function (string $line) {
            $this->info($line);
        });
        $this->info("log3 retention purge done retention_days={$result['retention_days']} cutoff_utc={$result['cutoff_utc']}");

        return self::SUCCESS;
    }
}
