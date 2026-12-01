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
        $rows = DB::table('log_forensic_windows')->where('window_start_utc', '>=', $cutoff)
            ->whereNull('superseded_by_generation')->where('received_shard_count', '>', 0)->get()
            ->filter(fn ($window) => ForensicInbox::isAuthoritativeWindow($window));
        $byNode = $rows->groupBy('node_id')->map(function ($windows) {
            return (object) [
                'unmapped_windows' => $windows->where('mapping_confidence', 'AMBIGUOUS')->pluck('window_start_utc')->unique()->count(),
                'absent_windows' => $windows->filter(fn ($window) =>
                    $window->coverage_state !== 'measured'
                    || (int) $window->applied_shard_count < (int) $window->declared_shard_total
                )->pluck('window_start_utc')->unique()->count(),
                'forensic_windows' => $windows->pluck('window_start_utc')->unique()->count(),
            ];
        });

        foreach (Server::query()->orderBy('id')->get() as $node) {
            $metrics = $byNode->get($node->id);
            $unmapped = $metrics ? (int) $metrics->unmapped_windows : 0;
            $absent = $metrics ? (int) $metrics->absent_windows : 0;
            $forensicWindows = $metrics ? (int) $metrics->forensic_windows : 0;
            $starts = DB::table('log_forensic_windows')->where('node_id', $node->id)
                ->where('window_start_utc', '>=', $cutoff)->whereNull('superseded_by_generation')
                ->where('received_shard_count', '>', 0)->orderBy('window_start_utc')->get()
                ->filter(fn ($window) => ForensicInbox::isAuthoritativeWindow($window))
                ->pluck('window_start_utc')->unique();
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
                $windows = DB::table('log_forensic_windows')->where('node_id', $node->id)
                    ->where('window_start_utc', '>=', $cutoff)->whereNull('superseded_by_generation')
                    ->where('received_shard_count', '>', 0)->where('mapping_confidence', 'AMBIGUOUS')
                    ->orderBy('window_start_utc')->get()
                    ->filter(fn ($window) => ForensicInbox::isAuthoritativeWindow($window))
                    ->pluck('window_start_utc')->unique();
                $this->line('  unmapped=' . $windows->implode(','));
            }
        }

        return self::SUCCESS;
    }
}
