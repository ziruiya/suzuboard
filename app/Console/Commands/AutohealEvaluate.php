<?php

namespace App\Console\Commands;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\PanelSignals;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutohealEvaluate extends Command
{
    protected $signature = 'autoheal:evaluate';
    protected $description = 'SB-AUTOHEAL H0: collect panel signals and run one shadow judgement cycle (observe-only)';

    public function handle(): int
    {
        try {
            $now = CarbonImmutable::now('UTC');
            $engine = JudgementEngine::fromConfig();
            $signals = (new PanelSignals($engine))->collect($now);
            $summary = $engine->cycle($now);
            $this->info('autoheal evaluate status=ok '
                . http_build_query($signals, '', ' ') . ' '
                . http_build_query($summary, '', ' '));
            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('autoheal evaluate failed', ['exception' => $e]);
            $this->error('autoheal evaluate status=failed');
            return self::FAILURE;
        }
    }
}
