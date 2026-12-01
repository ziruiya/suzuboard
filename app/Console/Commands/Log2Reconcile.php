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
        $cutoff = Retention::cutoff(CarbonImmutable::now('UTC'), 3)->toDateTimeString();
        $windows = DB::table('log_forensic_windows')
            ->where('window_start_utc', '>=', $cutoff)
            ->where('applied_shard_count', '>', 0)
            ->whereNull('superseded_by_generation')
            ->orderBy('window_start_utc')->orderBy('node_id')->orderBy('agent_generation')
            ->limit(max(1, (int) $this->option('limit')))->get();

        $changed = 0;
        foreach ($windows as $window) {
            if (!ForensicInbox::isAuthoritativeWindow($window)) {
                continue;
            }
            $fingerprint = $inbox->m1Fingerprint(
                (int) $window->node_id,
                (int) $window->agent_generation,
                $window->window_start_utc,
            );
            if (hash_equals((string) ($window->m1_fingerprint ?? ''), $fingerprint)) {
                continue;
            }
            $inbox->recomputeAffectedWindows(
                (int) $window->node_id,
                (int) $window->agent_generation,
                $window->window_start_utc,
                true,
            );
            DB::table('log_forensic_windows')->where([
                'node_id' => $window->node_id,
                'window_start_utc' => $window->window_start_utc,
                'agent_generation' => $window->agent_generation,
            ])->update(['m1_fingerprint' => $fingerprint]);
            $changed++;
        }

        $this->info("log2 reconcile status=ok changed=$changed");
        return self::SUCCESS;
    }
}
