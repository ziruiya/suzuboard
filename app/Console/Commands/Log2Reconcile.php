<?php

namespace App\Console\Commands;

use App\Services\Log1\Retention;
use App\Services\Log2\ForensicInbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class Log2Reconcile extends Command
{
    protected $signature = 'log2:reconcile {--limit=512 : Maximum forensic windows per invocation}';
    protected $description = 'Reconcile late M1 evidence for applied LOG-2 forensic windows';

    public function handle(ForensicInbox $inbox): int
    {
        // F-P-01-42: the log_forensic_state singleton row (id=1) is
        // seeded by migration; when it is missing (migrations not yet
        // applied) warn diagnosably and reconcile without a persisted
        // cursor instead of dereferencing null and crashing.
        if (!DB::table('log_forensic_state')->where('id', 1)->exists()) {
            $this->warn('log_forensic_state singleton row (id=1) is missing; reconciling without a persisted cursor — run the LOG-2 migrations to restore it');
        }
        $cutoff = Retention::cutoff(CarbonImmutable::now('UTC'), 3)->toDateTimeString();
        $limit = max(1, (int) $this->option('limit'));
        $changed = DB::transaction(function () use ($cutoff, $limit, $inbox) {
            $state = DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
            $candidate = static function (int $wanted) use ($cutoff) {
                return DB::table('log_forensic_windows')
                    ->where('window_start_utc', '>=', $cutoff)
                    ->where('applied_shard_count', '>', 0)
                    ->whereNull('superseded_by_generation')
                    ->orderBy('window_start_utc')->orderBy('node_id')->orderBy('agent_generation')
                    ->limit($wanted);
            };

            $after = null;
            if ($state?->reconcile_cursor_window_start_utc !== null
                && $state?->reconcile_cursor_node_id !== null
                && $state?->reconcile_cursor_agent_generation !== null) {
                $after = [
                    'window_start_utc' => $state->reconcile_cursor_window_start_utc,
                    'node_id' => (int) $state->reconcile_cursor_node_id,
                    'agent_generation' => (int) $state->reconcile_cursor_agent_generation,
                ];
            }

            $windows = collect();
            if ($after !== null) {
                $tail = $candidate($limit)->where(function ($query) use ($after) {
                    $query->where('window_start_utc', '>', $after['window_start_utc'])
                        ->orWhere(function ($query) use ($after) {
                            $query->where('window_start_utc', $after['window_start_utc'])
                                ->where(function ($query) use ($after) {
                                    $query->where('node_id', '>', $after['node_id'])
                                        ->orWhere(function ($query) use ($after) {
                                            $query->where('node_id', $after['node_id'])
                                                ->where('agent_generation', '>', $after['agent_generation']);
                                        });
                                });
                        });
                })->get();
                $windows = $windows->concat($tail);
                if ($windows->count() < $limit) {
                    $wrap = $candidate($limit - $windows->count())->get();
                    $windows = $windows->concat($wrap);
                }
            } else {
                $windows = $candidate($limit)->get();
            }

            $changed = 0;
            foreach ($windows as $scanned) {
                $window = DB::table('log_forensic_windows')->where([
                    'node_id' => $scanned->node_id,
                    'window_start_utc' => $scanned->window_start_utc,
                    'agent_generation' => $scanned->agent_generation,
                ])->lockForUpdate()->first();
                if (!$window || (int) $window->applied_shard_count < 1
                    || $window->superseded_by_generation !== null
                    || $window->window_start_utc < $cutoff) {
                    continue;
                }
                if (!ForensicInbox::isAuthoritativeWindow($window)) {
                    continue;
                }
                $snapshot = $inbox->effectiveM1Snapshot(
                    (int) $window->node_id,
                    (int) $window->agent_generation,
                    $window->window_start_utc,
                );
                $fingerprint = $inbox->m1FingerprintFromSnapshot($window, $snapshot);
                if (!hash_equals((string) ($window->m1_fingerprint ?? ''), $fingerprint)) {
                    $inbox->recomputeAffectedWindows(
                        (int) $window->node_id,
                        (int) $window->agent_generation,
                        $window->window_start_utc,
                        true,
                        [$window->window_start_utc => $snapshot],
                    );
                    $changed++;
                }
            }

            if ($windows->isNotEmpty()) {
                $last = $windows->last();
                DB::table('log_forensic_state')->where('id', 1)->update([
                    'reconcile_cursor_window_start_utc' => $last->window_start_utc,
                    'reconcile_cursor_node_id' => $last->node_id,
                    'reconcile_cursor_agent_generation' => $last->agent_generation,
                ]);
            }
            return $changed;
        }, 3);

        $this->info("log2 reconcile status=ok changed=$changed");
        return self::SUCCESS;
    }
}
