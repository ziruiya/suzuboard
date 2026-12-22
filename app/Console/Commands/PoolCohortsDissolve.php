<?php

namespace App\Console\Commands;

use App\Models\PoolCohort;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\SubscribeUrlRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Batch-2 rollback tool (subdist granularity design v2, section 7
 * batch 3 rollback carrier): dissolve one cohort — its members get
 * left_at set, the cohort is marked DISSOLVED, the renderer's
 * cached primary for the cohort is forgotten, and its ACTIVE labels
 * are demoted back to RESERVE through the LabelStateMachine. After
 * dissolution the same users satisfy the bootstrap predicate again
 * and can be re-grouped.
 */
class PoolCohortsDissolve extends Command
{
    protected $signature = 'pool:cohorts-dissolve {cohort_id} {--dry-run}';

    protected $description = 'Dissolve one pool cohort and demote its labels back to RESERVE (rollback only)';

    public function handle(LabelStateMachine $stateMachine, SubscribeUrlRenderer $renderer): int
    {
        $cohortId = (int) $this->argument('cohort_id');
        $cohort = PoolCohort::query()->find($cohortId);
        if ($cohort === null) {
            $this->error("pool:cohorts-dissolve: cohort {$cohortId} not found");
            return self::FAILURE;
        }
        if ($cohort->status === PoolCohort::STATUS_DISSOLVED) {
            $this->error("pool:cohorts-dissolve: cohort {$cohortId} is already DISSOLVED");
            return self::FAILURE;
        }

        $members = $cohort->currentMembers()->orderBy('user_id')->get();
        $labels = $cohort->activeLabels()->with('parentDomain')->get()
            ->sortBy(fn ($l) => array_search($l->slot_role, [PoolLabel::SLOT_PRIMARY, PoolLabel::SLOT_BACKUP1, PoolLabel::SLOT_BACKUP2], true))
            ->values();

        if ((bool) $this->option('dry-run')) {
            foreach ($members as $member) {
                $this->line("member {$member->user_id} left_at -> now");
            }
            $this->line("cohort {$cohortId} -> DISSOLVED");
            $this->line("forget_cohort_cache {$cohortId}");
            foreach ($labels as $label) {
                $this->line("demote {$label->fqdn} ACTIVE -> RESERVE");
            }
            $this->line("summary cohort={$cohortId} members_to_leave=" . $members->count()
                . ' labels_to_demote=' . $labels->count() . ' dry_run=1');
            return self::SUCCESS;
        }

        $at = CarbonImmutable::now();
        DB::transaction(function () use ($cohort, $members, $labels, $stateMachine, $at) {
            foreach ($members as $member) {
                $member->left_at = $at;
                $member->save();
                $this->line("member {$member->user_id} left_at -> now");
            }
            $cohort->status = PoolCohort::STATUS_DISSOLVED;
            $cohort->save();
            $this->line("cohort {$cohort->id} -> DISSOLVED");
            foreach ($labels as $label) {
                $stateMachine->transition($label, PoolLabel::STATE_RESERVE, PoolLabelEvent::ACTOR_SYSTEM, null, [
                    'reason' => 'cohort_dissolved',
                ], $at);
                $this->line("demote {$label->fqdn} ACTIVE -> RESERVE");
            }
        });
        $renderer->forgetCohort($cohortId);
        $this->line("forget_cohort_cache {$cohortId}");
        $this->line("summary cohort={$cohortId} members_left=" . $members->count()
            . ' labels_demoted=' . $labels->count());
        return self::SUCCESS;
    }
}
