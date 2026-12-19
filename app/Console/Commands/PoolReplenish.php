<?php

namespace App\Console\Commands;

use App\Services\Pool\ReplenishmentService;
use Illuminate\Console\Command;

/**
 * Scheduled replenishment tick: evaluates every parent domain against
 * the verdict water levels and mints / raises work orders as needed.
 * Safe to run frequently; per-domain batch throttling lives in the
 * service. Intended schedule: every 10 minutes (Kernel registration is
 * an S5 deployment step, not part of S2).
 */
class PoolReplenish extends Command
{
    protected $signature = 'pool:replenish';
    protected $description = 'Evaluate domain-pool reserve water levels and replenish per verdict parameters';

    public function handle(ReplenishmentService $service): int
    {
        $results = $service->evaluateAll();
        foreach ($results as $domainId => $result) {
            $this->line("domain {$domainId}: {$result}");
        }
        return self::SUCCESS;
    }
}
