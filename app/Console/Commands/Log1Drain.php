<?php

namespace App\Console\Commands;

use App\Services\Log1\Inbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class Log1Drain extends Command
{
    protected $signature = 'log1:drain {--limit=512 : Maximum reports per invocation}';
    protected $description = 'Drain the independent LOG-1 diagnostic inbox';

    public function handle(Inbox $inbox): int
    {
        try {
            $counts = $inbox->drain(CarbonImmutable::now('UTC'), max(1, (int) $this->option('limit')));
            $this->info('log1 drain status=ok ' . http_build_query($counts, '', ' '));

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('log1 drain failed', ['exception' => $e]);
            $this->error('log1 drain status=failed');

            return self::FAILURE;
        }
    }
}
