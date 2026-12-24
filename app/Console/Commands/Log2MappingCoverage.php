<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\Log1\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\Log2\ForensicInbox;

class Log2MappingCoverage extends Command
{
    protected $signature = 'log2:mapping-coverage';
    protected $description = 'Read-only audit of LOG-2 mapping and coverage gaps';

    public function handle(): int
    {
        $cutoff = Retention::cutoff(CarbonImmutable::now('UTC'), 3)->toDateTimeString();
        // Single streaming pass over the window (was: full get() into
        // memory plus two extra full queries per node — N+1). Per node
        // we keep only distinct window starts (<= 3 days of 5-minute
        // windows) and the unmapped starts, both bounded sets.
        $byNode = [];
        DB::table('log_forensic_windows')->where('window_start_utc', '>=', $cutoff)
            ->whereNull('superseded_by_generation')->where('received_shard_count', '>', 0)
            ->orderBy('window_start_utc')
            ->cursor()
            ->filter(fn ($window) => ForensicInbox::isAuthoritativeWindow($window))
            ->each(function ($window) use (&$byNode) {
                $entry = $byNode[$window->node_id] ?? ['starts' => [], 'absent' => [], 'unmapped' => []];
                $entry['starts'][$window->window_start_utc] = true;
                if ($window->coverage_state !== 'measured'
                    || (int) $window->applied_shard_count < (int) $window->declared_shard_total) {
                    $entry['absent'][$window->window_start_utc] = true;
                }
                if ($window->mapping_confidence === 'AMBIGUOUS') {
                    $entry['unmapped'][$window->window_start_utc] = true;
                }
                $byNode[$window->node_id] = $entry;
            });

        foreach (Server::query()->orderBy('id')->get() as $node) {
            $metrics = $byNode[$node->id] ?? null;
            $unmapped = $metrics ? count($metrics['unmapped']) : 0;
            $absent = $metrics ? count($metrics['absent']) : 0;
            $forensicWindows = $metrics ? count($metrics['starts']) : 0;
            $starts = $metrics ? array_keys($metrics['starts']) : [];
            sort($starts);
            $missingWindows = 0;
            $previous = null;
            foreach ($starts as $start) {
                if ($previous !== null) {
                    $steps = intdiv(
                        CarbonImmutable::parse($start, 'UTC')->getTimestamp()
                            - CarbonImmutable::parse($previous, 'UTC')->getTimestamp(),
                        300,
                    );
                    $missingWindows += max(0, $steps - 1);
                }
                $previous = $start;
            }
            $total = $forensicWindows;
            $capability = $forensicWindows > 0 ? 'supported' : 'not_observed';
            $ratio = $total ? number_format($absent / $total, 4, '.', '') : 'n/a';
            $this->line("node_id=$node->id log2_capability=$capability forensic_windows=$forensicWindows"
                . " missing_windows=$missingWindows unmapped_windows=$unmapped"
                . " coverage_absent_windows=$absent total_windows=$total"
                . " coverage_absent_ratio=$ratio");

            if ($unmapped) {
                $windows = array_keys($metrics['unmapped']);
                sort($windows);
                $this->line('  unmapped=' . implode(',', $windows));
            }
        }

        return self::SUCCESS;
    }
}
