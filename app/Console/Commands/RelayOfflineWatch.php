<?php

namespace App\Console\Commands;

use App\Services\Relay\MachineOfflineWatchService;
use Illuminate\Console\Command;

class RelayOfflineWatch extends Command
{
    protected $signature = 'relay:offline-watch';
    protected $description = 'Observe stale relay heartbeats and overdue revocations';

    public function handle(MachineOfflineWatchService $watch): int
    {
        foreach ($watch->scan() as $row) {
            $this->line(sprintf('machine=%d offline=%d alert=%d overdue=%d observations=%d',
                $row['machine_id'], $row['offline'], $row['alert'], $row['overdue'], $row['observations']));
        }
        return self::SUCCESS;
    }
}
