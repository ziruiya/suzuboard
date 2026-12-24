<?php

namespace App\Console\Commands;

use App\Services\Log2\ForensicInbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class Log2Drain extends Command
{
    protected $signature = 'log2:drain {--limit=512 : Maximum forensic reports per invocation}';
    protected $description = 'Drain the independent LOG-2 forensic diagnostic inbox';

    public function handle(ForensicInbox $inbox): int
    {
        try {
            $counts = $inbox->drain(CarbonImmutable::now('UTC'), max(1, (int) $this->option('limit')));
            $this->info('log2 drain status=ok ' . http_build_query($counts, '', ' '));

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('log2 drain failed', ['exception' => $e]);
            $this->error('log2 drain status=failed');

            return self::FAILURE;
        }
    }
}
