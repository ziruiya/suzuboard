<?php

namespace App\Console\Commands;

use App\Services\Autoheal\PanelSignals;
use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\SystemChecks;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutohealMaintain extends Command
{
    protected $signature = 'autoheal:maintain {task : checks|retention|cert}';
    protected $description = 'SB-AUTOHEAL H0 maintenance: P-05/P-09 checks, retention, cert registry scan';

    public function handle(SystemChecks $checks): int
    {
        try {
            $now = CarbonImmutable::now('UTC');
            $out = match ($this->argument('task')) {
                'checks' => ['p05' => array_keys($checks->runP05($now)), 'p09' => $checks->runP09($now), 'probe_runs' => $checks->reconcileProbeRuns($now)],
                'retention' => $checks->retention($now),
                'cert' => ['cert_alerts' => (new PanelSignals(JudgementEngine::fromConfig()))->certScan($now)],
                default => throw new \InvalidArgumentException('unknown task'),
            };
            $this->info('autoheal maintain status=ok ' . json_encode($out));
            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('autoheal maintain failed', ['task' => $this->argument('task'), 'exception' => $e]);
            $this->error('autoheal maintain status=failed');
            return self::FAILURE;
        }
    }
}
