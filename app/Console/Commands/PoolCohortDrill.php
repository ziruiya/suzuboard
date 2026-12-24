<?php
namespace App\Console\Commands;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\PoolIssuanceGuard;
use Illuminate\Console\Command;

/** Create one fictional cohort (12-15 fictional user ids) and read back its issuable primary name + URL via PoolIssuanceGuard. */
class PoolCohortDrill extends Command
{
    protected $signature = 'pool:cohort {--size=14} {--base=900001} {--force : Run in production / skip the confirmation prompt (explicit opt-in)}';
    protected $description = 'Create a fictional cohort and read back its primary issuance name/URL';
    public function handle(CohortAssignmentService $cohorts, PoolIssuanceGuard $guard): int
    {
        // F-P-02-17: this drill writes a FICTIONAL cohort into the real
        // database. In production it requires an explicit --force (a
        // mistyped --base overlapping real user ids would mix fictional
        // members into real cohorts); elsewhere an interactive run must
        // confirm. Non-interactive non-production runs (tests) proceed.
        if (!$this->option('force')) {
            if (app()->environment('production')) {
                $this->error('pool:cohort writes a fictional cohort into the real database and is refused in production without --force.');
                return self::FAILURE;
            }
            if ($this->input->isInteractive() && stream_isatty(STDIN) && !$this->confirm('pool:cohort will create a fictional cohort in this database. Continue?')) {
                $this->error('aborted: not confirmed.');
                return self::FAILURE;
            }
        }
        $size = (int) $this->option('size'); $base = (int) $this->option('base');
        // F-P-02-18: range() with size<=0 produces a descending pair of
        // ids, silently creating a 2-member "cohort"; refuse instead.
        if ($size < 1) {
            $this->error("pool:cohort: --size must be >= 1 (got {$size})");
            return self::FAILURE;
        }
        $cohort = $cohorts->createCohort(range($base, $base + $size - 1));
        foreach ($guard->issuableNamesForCohort($cohort) as $i => $fqdn) { $this->line("issuable[{$i}]={$fqdn}"); }
        $primary = $guard->primaryNameForCohort($cohort);
        $this->info("cohort_id={$cohort->id} members={$size} primary={$primary} url=https://{$primary}/");
        return self::SUCCESS;
    }
}
