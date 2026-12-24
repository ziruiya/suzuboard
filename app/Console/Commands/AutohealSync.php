<?php

namespace App\Console\Commands;

use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\SystemChecks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutohealSync extends Command
{
    protected $signature = 'autoheal:sync';
    protected $description = 'SB-AUTOHEAL H0: sync the seven-type object registry from source tables (writes autoheal_* only)';

    public function handle(ObjectRegistry $registry, SystemChecks $checks): int
    {
        try {
            $counts = $registry->syncFromSources();
            $checks->registerOwnCredential();
            $this->info('autoheal sync status=ok ' . http_build_query($counts, '', ' '));
            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('autoheal sync failed', ['exception' => $e]);
            $this->error('autoheal sync status=failed');
            return self::FAILURE;
        }
    }
}
