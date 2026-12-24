<?php

namespace App\Console\Commands;

use App\Services\GovUsageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SB-GOV rule v2 cutover (owner ruling 2026-12-09): events projected
 * before the raw-traffic basis took effect still carry rate-multiplied
 * bytes. This command rewrites the byte amounts of recent events in
 * place from the original inbox payloads, so the rolling 24h window is
 * fully raw the moment the new projector starts. Only the byte columns
 * change; event identity (batch, user, node, window) is untouched.
 *
 * Idempotent: amounts are recomputed from the payload every run, so a
 * second run lands the same values. Events whose batch has no usable
 * inbox payload (or whose user is absent from it) are left as-is and
 * counted in the summary as skipped.
 *
 * R2 (GPT M-02): an event whose amounts are set from — or confirmed
 * equal to — its payload is also stamped bytes_basis = BASIS_RAW,
 * which is what licenses enforcement to sum it. Skipped events keep
 * BASIS_UNVERIFIED and stay out of every enforcement total. A run that
 * only flips the stamp counts the event as 'verified', not 'updated',
 * so a converged second run performs no writes at all.
 */
class GovRawBackfill extends Command
{
    protected $signature = 'suzu:gov-raw-backfill {--hours=48 : Rewrite events collected within this many hours} {--dry-run : Report only, write nothing}';

    protected $description = 'Rewrite recent governance usage events to real (pre-multiplier) bytes from inbox payloads';

    public function handle(GovUsageService $usage): int
    {
        if ((int) $this->option('hours') > 720) {
            $this->error('--hours is capped at 720 (30 days); refusing an unbounded backfill.');
            return self::FAILURE;
        }
        if (!Schema::hasTable('suzu_gov_usage_events')) {
            $this->error('Governance usage migration is pending.');
            return self::FAILURE;
        }
        $hours = max(1, (int) $this->option('hours'));
        $dryRun = (bool) $this->option('dry-run');
        $now = now()->timestamp;
        $from = $now - $hours * 3600;

        $summary = ['batches' => 0, 'updated' => 0, 'verified' => 0, 'unchanged' => 0, 'skipped_no_payload' => 0, 'skipped_user' => 0, 'skipped_invalid' => 0];
        DB::table('suzu_gov_usage_events')
            ->where('collected_to', '>', $from)
            ->where('collected_to', '<=', $now)
            ->distinct()->orderBy('batch_identity')
            ->pluck('batch_identity')
            ->chunk(500)
            ->each(function ($identities) use ($usage, $dryRun, &$summary) {
                $apply = function () use ($identities, $usage, $dryRun, &$summary) {
                    foreach ($identities as $identity) {
                        $summary['batches']++;
                        $rawData = $usage->rawBatchData((string) $identity);
                        if ($rawData === null) {
                            $summary['skipped_no_payload'] += DB::table('suzu_gov_usage_events')
                                ->where('batch_identity', $identity)->count();
                            continue;
                        }
                        $events = DB::table('suzu_gov_usage_events')
                            ->where('batch_identity', $identity)
                            ->get(['id', 'user_id', 'bytes_up', 'bytes_down', 'bytes_basis']);
                        foreach ($events as $event) {
                            if (!array_key_exists($event->user_id, $rawData)) {
                                $summary['skipped_user']++;
                                continue;
                            }
                            // Same shared trust boundary as the projector
                            // (R3, GPT M-02-R1): present-but-invalid byte
                            // values are skipped, never stamped raw.
                            $raw = $usage->rawUserBytes($rawData, (int) $event->user_id);
                            if ($raw === null) {
                                $summary['skipped_invalid']++;
                                continue;
                            }
                            if ((int) $event->bytes_up === $raw[0] && (int) $event->bytes_down === $raw[1]) {
                                if ((int) $event->bytes_basis === GovUsageService::BASIS_RAW) {
                                    $summary['unchanged']++;
                                    continue;
                                }
                                // Amounts already agree with the payload;
                                // only the provenance stamp is missing.
                                if (!$dryRun) {
                                    DB::table('suzu_gov_usage_events')->where('id', $event->id)
                                        ->update(['bytes_basis' => GovUsageService::BASIS_RAW]);
                                }
                                $summary['verified']++;
                                continue;
                            }
                            if (!$dryRun) {
                                DB::table('suzu_gov_usage_events')->where('id', $event->id)
                                    ->update([
                                        'bytes_up' => $raw[0],
                                        'bytes_down' => $raw[1],
                                        'bytes_basis' => GovUsageService::BASIS_RAW,
                                    ]);
                            }
                            $summary['updated']++;
                        }
                    }
                };
                if ($dryRun) {
                    $apply();
                } else {
                    DB::transaction($apply);
                }
            });

        $this->info(json_encode($summary + ['dry_run' => $dryRun, 'hours' => $hours], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
