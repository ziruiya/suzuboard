<?php
namespace App\Console\Commands;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\PoolIssuanceGuard;
use Illuminate\Console\Command;

/** Create one fictional cohort (12-15 fictional user ids) and read back its issuable primary name + URL via PoolIssuanceGuard. */
class PoolCohortDrill extends Command
{
    protected $signature = 'pool:cohort {--size=14} {--base=900001}';
    protected $description = 'Create a fictional cohort and read back its primary issuance name/URL';
    public function handle(CohortAssignmentService $cohorts, PoolIssuanceGuard $guard): int
    {
        $size = (int) $this->option('size'); $base = (int) $this->option('base');
        $cohort = $cohorts->createCohort(range($base, $base + $size - 1));
        foreach ($guard->issuableNamesForCohort($cohort) as $i => $fqdn) { $this->line("issuable[{$i}]={$fqdn}"); }
        $primary = $guard->primaryNameForCohort($cohort);
        $this->info("cohort_id={$cohort->id} members={$size} primary={$primary} url=https://{$primary}/");
        return self::SUCCESS;
    }
}
