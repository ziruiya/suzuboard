<?php

namespace App\Console\Commands;

use App\Services\Log1\Anomalies;
use App\Services\Log1\Baselines;
use App\Services\Log1\Retention;
use App\Services\Log1\Rollups;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class Log1Maintain extends Command
{
    protected $signature = 'log1:maintain {task : rollup, baseline, anomalies, retention or status}
        {--limit=48 : Maximum dirty windows to process}
        {--window= : Replay one retained five-minute UTC rollup window (YYYY-MM-DDTHH:MM:00Z)}';
    protected $description = 'Maintain LOG-1 diagnostic rollups, baseline summaries, marks and retention';

    public function handle(Rollups $rollups, Baselines $baselines, Anomalies $anomalies, Retention $retention): int
    {
        $task = $this->argument('task');
        if (!in_array($task, ['rollup', 'baseline', 'anomalies', 'retention', 'status'], true)) {
            $this->error('Unknown LOG-1 task.');

            return self::INVALID;
        }
        $now = CarbonImmutable::now('UTC');
        $limit = max(1, (int) $this->option('limit'));
        $replay = null;
        if ($value = $this->option('window')) {
            if ($task !== 'rollup' || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:00Z\z/', $value)) {
                $this->error('Expected a retained five-minute UTC rollup window.');

                return self::INVALID;
            }
            $replay = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, 'UTC');
            if (!$replay || $replay->format('Y-m-d\TH:i:s\Z') !== $value || $replay->minute % 5
                || $replay->lt(Retention::cutoff($now, 7)) || $replay->addMinutes(5)->gt($now)) {
                $this->error('Expected a retained five-minute UTC rollup window.');

                return self::INVALID;
            }
        }

        try {
            $counts = match ($task) {
                'rollup' => ['windows' => $rollups->run($now, $limit, $replay)],
                'baseline' => ['rows' => $baselines->recompute($now)],
                'anomalies' => $anomalies->run($now, $limit),
                'retention' => $retention->clean($now, fn ($line) => $this->line($line)),
                'status' => $retention->status(fn ($line) => $this->line($line)),
            };
            $this->info("log1 $task status=ok" . ($counts ? ' ' . http_build_query($counts, '', ' ') : ''));

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('log1 maintain failed', ['task' => $task, 'exception' => $e]);
            $this->error("log1 $task status=failed");

            return self::FAILURE;
        }
    }
}
