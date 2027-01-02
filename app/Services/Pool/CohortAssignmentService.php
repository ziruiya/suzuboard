<?php

namespace App\Services\Pool;

use App\Models\PoolCohort;
use App\Models\PoolCohortMember;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cohort composition (verdict 2.2): each cohort holds 12-15 users and
 * exactly 3 ACTIVE labels on 3 distinct parent domains (1 PRIMARY +
 * 2 backups). A parent domain never carries more than 40% of all
 * users via PRIMARY assignments (hard cap).
 *
 * Replacement labels (rotation, backfill) come from RESERVE stock on a
 * domain not already used by the cohort, so the 3-domain spread is an
 * invariant, not just an initial condition.
 */
final class CohortAssignmentService
{
    public function __construct(
        private readonly LabelStateMachine $stateMachine,
    ) {
    }

    /**
     * Create a cohort for the given users and assign its 3 labels.
     *
     * Contract (F-P-27-40, adjudicated in wave-7 track-3): cohort
     * member ids are pool-external identifiers, NOT foreign keys into
     * v2_user — the schema agrees (pool_cohort_members.user_id is
     * indexed only, no foreign() constraint, migration
     * 2026_12_19_000001). createCohort therefore deliberately performs
     * no User-existence validation; the receipt prescription to add
     * one is rejected, because every pool fixture and drill legitimately
     * enrols ids that have no v2_user row.
     *
     * @param list<int> $userIds 12-15 member ids (not v2_user FKs)
     * @param list<string> $primaryExcludeDomains parent domain names
     *        whose labels must never serve as this cohort's PRIMARY
     *        (batch-2 grouping plan, section 2.3). BACKUP slots are
     *        not constrained. Empty (the default) keeps the legacy
     *        selection behaviour verbatim. When every candidate
     *        domain is excluded, PrimaryDomainUnavailableException is
     *        thrown and the transaction rolls back - the constraint is
     *        never silently violated.
     */
    public function createCohort(array $userIds, ?CarbonImmutable $at = null, array $primaryExcludeDomains = []): PoolCohort
    {
        $primaryExcludeDomains = array_values(array_filter(array_unique(array_map(
            fn ($d) => strtolower(trim((string) $d)),
            $primaryExcludeDomains
        ))));
        $at ??= CarbonImmutable::now();
        $count = count($userIds);
        if ($count < PoolParams::COHORT_MIN_MEMBERS || $count > PoolParams::COHORT_MAX_MEMBERS) {
            throw new InvalidPoolTransitionException(
                "cohort size {$count} outside " . PoolParams::COHORT_MIN_MEMBERS . '-' . PoolParams::COHORT_MAX_MEMBERS
            );
        }

        return DB::transaction(function () use ($userIds, $at, $count, $primaryExcludeDomains) {
            // Filing-1 (chief review): reject duplicate user ids and
            // users already in another ACTIVE cohort explicitly at the
            // service layer (no DB unique constraint exists yet).
            if (count(array_unique($userIds)) !== $count) {
                throw new InvalidPoolTransitionException('cohort user list contains duplicate user ids');
            }
            $alreadyInCohort = PoolCohortMember::query()
                ->whereIn('user_id', $userIds)
                ->whereNull('left_at')
                ->exists();
            if ($alreadyInCohort) {
                throw new InvalidPoolTransitionException('a user is already a member of an active cohort');
            }
            $cohort = PoolCohort::create(['status' => PoolCohort::STATUS_ACTIVE]);
            foreach ($userIds as $userId) {
                PoolCohortMember::create([
                    'cohort_id' => $cohort->id,
                    'user_id' => $userId,
                    'joined_at' => $at,
                ]);
            }

            $primary = $this->pickReserveLabel([], true, $count, $primaryExcludeDomains);
            $backup1 = $this->pickReserveLabel([$primary->parent_domain_id], false, $count);
            $backup2 = $this->pickReserveLabel([$primary->parent_domain_id, $backup1->parent_domain_id], false, $count);

            $this->activate($primary, $cohort, PoolLabel::SLOT_PRIMARY, $at);
            $this->activate($backup1, $cohort, PoolLabel::SLOT_BACKUP1, $at);
            $this->activate($backup2, $cohort, PoolLabel::SLOT_BACKUP2, $at);

            return $cohort;
        });
    }

    /**
     * Backfill a cohort slot vacated by quarantine/rotation with a
     * RESERVE label from a domain the cohort does not already use.
     * Returns null when no eligible reserve label exists (the caller
     * surfaces this as a replenishment emergency, not a silent gap).
     */
    /**
     * @param list<int> $extraExcludeDomainIds domains to avoid in
     *        addition to the cohort's active ones — RetirementService
     *        passes the just-quarantined label's domain so a cohort
     *        never immediately re-lands on the domain that produced a
     *        confirmed-dead name.
     */
    public function backfillSlot(PoolCohort $cohort, string $slotRole, ?CarbonImmutable $at = null, array $extraExcludeDomainIds = []): ?PoolLabel
    {
        $at ??= CarbonImmutable::now();
        $usedDomains = array_merge(
            $cohort->activeLabels()->pluck('parent_domain_id')->all(),
            $extraExcludeDomainIds
        );
        $candidates = PoolLabel::query()
            ->where('state', PoolLabel::STATE_RESERVE)
            ->whereNotIn('parent_domain_id', $usedDomains)
            // F-2 (chief review): never activate stock from a disabled
            // (cold-spare / decommissioned) parent domain into a slot.
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true))
            ->orderBy('minted_at')
            ->get();
        $candidates = $this->withoutLandingLabels($candidates);
        if ($candidates->isEmpty()) {
            return null;
        }
        // F-1 (chief review): a PRIMARY backfill is a primary-name
        // change, so it goes through the same 40% hard-cap accounting
        // as cohort creation (the cohort already exists, so its size
        // is not added to the fleet total again).
        $candidate = $slotRole === PoolLabel::SLOT_PRIMARY
            ? $this->selectPrimaryLabel($candidates, $cohort->currentMembers()->count(), true)
            : $candidates->first();
        $this->activate($candidate, $cohort, $slotRole, $at);
        return $candidate;
    }

    /**
     * Event-driven rotation of the cohort PRIMARY: the old primary is
     * quarantined as ROTATED_OUT (it leaves issuance immediately), the
     * backups shift up, and a fresh reserve label takes BACKUP2.
     * Refused before the 72h minimum service age unless forced by a
     * confirmed-pollution / leak event (those go through
     * RetirementService instead).
     */
    public function rotatePrimary(PoolCohort $cohort, ?CarbonImmutable $at = null): PoolLabel
    {
        $at ??= CarbonImmutable::now();
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        if ($primary === null) {
            throw new InvalidPoolTransitionException("cohort {$cohort->id} has no PRIMARY label");
        }
        $minAge = CarbonImmutable::parse($primary->activated_at)->addHours(PoolParams::MIN_SERVICE_HOURS);
        if ($at->lessThan($minAge)) {
            throw new InvalidPoolTransitionException(
                "cohort {$cohort->id} PRIMARY has not reached the 72h minimum service age"
            );
        }

        return DB::transaction(function () use ($cohort, $primary, $at) {
            $this->stateMachine->transition($primary, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, [
                'reason' => PoolLabel::REASON_ROTATED_OUT,
            ], $at);

            $backup1 = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_BACKUP1)->first();
            $backup2 = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_BACKUP2)->first();
            // F-1 (chief review): promotion to PRIMARY is a primary-name
            // change and must pass the same 40% hard-cap accounting as
            // cohort creation. Among the two backups, promote the one
            // whose domain results in the lowest compliant share (the
            // chief-accepted bootstrap fallback - lowest resulting
            // share overall - applies when neither is compliant).
            $backups = collect([$backup1, $backup2])->filter()->values();
            if ($backups->isNotEmpty()) {
                $cohortSize = $cohort->currentMembers()->count();
                $promoted = $backups->count() === 1
                    ? $backups->first()
                    : $this->selectPrimaryLabel($backups, $cohortSize, true);
                $other = $backups->first(fn ($b) => $b->id !== $promoted->id);
                $fromSlot = $promoted->slot_role;
                $promoted->slot_role = PoolLabel::SLOT_PRIMARY;
                $promoted->save();
                $this->logSlotChange($promoted, $fromSlot, PoolLabel::SLOT_PRIMARY, $at);
                if ($other !== null && $other->id !== $promoted->id) {
                    $otherFrom = $other->slot_role;
                    $other->slot_role = PoolLabel::SLOT_BACKUP1;
                    $other->save();
                    $this->logSlotChange($other, $otherFrom, PoolLabel::SLOT_BACKUP1, $at);
                }
            }

            $fresh = $this->backfillSlot($cohort, PoolLabel::SLOT_BACKUP2, $at, [$primary->parent_domain_id]);
            if ($fresh === null) {
                throw new InvalidPoolTransitionException(
                    "cohort {$cohort->id}: no reserve label on an unused domain to complete rotation"
                );
            }
            return $fresh;
        });
    }

    /**
     * Users carried by a domain = members of cohorts whose PRIMARY
     * label sits on that domain.
     */
    public function domainUserShare(int $domainId): float
    {
        $total = PoolCohortMember::query()->whereNull('left_at')->count();
        if ($total === 0) {
            return 0.0;
        }
        $primaryCohortIds = PoolLabel::query()
            ->where('state', PoolLabel::STATE_ACTIVE)
            ->where('slot_role', PoolLabel::SLOT_PRIMARY)
            ->where('parent_domain_id', $domainId)
            ->pluck('cohort_id');
        $carried = PoolCohortMember::query()->whereNull('left_at')->whereIn('cohort_id', $primaryCohortIds)->count();
        return $carried / $total;
    }

    /**
     * Remove landing-layer names from a reserve-label candidate set.
     *
     * Landing names (DistributionService::landingNames(), the
     * DIST_LANDING_NAMES config path) are public entry points, never
     * issuance names (two-layer separation, plan sections 1.3 / R7):
     * a landing name must never be picked as a cohort label in ANY
     * slot (PRIMARY or BACKUP), however early it was minted. This
     * mirrors the exclusion DistributionService applies to its own
     * issuance set; DistributionService itself and the HRW issuance
     * set are deliberately not modified here.
     *
     * @param  \Illuminate\Support\Collection<int, PoolLabel>  $candidates
     * @return \Illuminate\Support\Collection<int, PoolLabel>
     */
    private function withoutLandingLabels($candidates)
    {
        $landing = app(DistributionService::class)->landingNames();
        if ($landing === []) {
            return $candidates;
        }
        return $candidates
            ->filter(fn ($label) => !in_array(
                DistributionService::normalizeName((string) $label->fqdn),
                $landing,
                true
            ))
            ->values();
    }

    /**
     * @param list<int> $excludeDomainIds
     *
     * PRIMARY selection balances the 40% per-domain user-share hard
     * cap: among domains holding eligible reserve stock it prefers a
     * domain whose resulting share stays within the cap (lowest such
     * share wins). During bootstrap (fleet smaller than one cohort per
     * domain) no assignment can satisfy the cap arithmetically, so the
     * least-loaded domain is chosen and the cap binds as soon as the
     * fleet makes it satisfiable; this interpretation is recorded in
     * the design note for chief review.
     */
    private function pickReserveLabel(array $excludeDomainIds, bool $isPrimary, int $cohortSize, array $primaryExcludeDomains = []): PoolLabel
    {
        $candidates = PoolLabel::query()
            ->where('state', PoolLabel::STATE_RESERVE)
            ->whereNotIn('parent_domain_id', $excludeDomainIds)
            // F-2 (chief review): disabled (cold-spare / decommissioned)
            // domains' reserve stock must never be assigned.
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true))
            ->orderBy('minted_at')
            ->with('parentDomain')
            ->get();
        $candidates = $this->withoutLandingLabels($candidates);

        if ($candidates->isEmpty()) {
            throw new InvalidPoolTransitionException('no reserve label available on an unused parent domain');
        }
        if (!$isPrimary) {
            return $candidates->first();
        }
        if ($primaryExcludeDomains !== []) {
            // PRIMARY-only domain constraint (plan section 2.3): a
            // label whose parent domain is on the exclusion list can
            // never be PRIMARY. The 40% share cap and the FIFO order
            // inside selectPrimaryLabel() then run on the allowed
            // domains only.
            $candidates = $candidates->filter(
                fn ($label) => !in_array(strtolower((string) ($label->parentDomain->domain ?? '')), $primaryExcludeDomains, true)
            )->values();
            if ($candidates->isEmpty()) {
                throw new PrimaryDomainUnavailableException(
                    'no reserve label on a PRIMARY-eligible parent domain (excluded: '
                    . implode(',', $primaryExcludeDomains) . ')'
                );
            }
        }
        return $this->selectPrimaryLabel($candidates, $cohortSize, false);
    }

    /**
     * Pick the label that should become PRIMARY from $candidates (one
     * per candidate domain at most is returned - the first candidate
     * of the winning domain). Prefers the domain whose resulting
     * primary user share stays within the 40% hard cap (lowest such
     * share wins). When no domain can satisfy the cap (bootstrap, per
     * the chief-accepted cold-start ruling), the least-loaded domain
     * wins so the fleet converges monotonically toward the cap.
     *
     * @param \Illuminate\Support\Collection<int, PoolLabel> $candidates
     */
    private function selectPrimaryLabel($candidates, int $cohortSize, bool $cohortAlreadyCounted): PoolLabel
    {
        $byDomain = $candidates->groupBy('parent_domain_id');
        $best = null;
        $bestShare = null;
        foreach ($byDomain as $domainId => $labels) {
            $share = $this->resultingShare((int) $domainId, $cohortSize, $cohortAlreadyCounted);
            if ($share <= PoolParams::DOMAIN_USER_SHARE_CAP
                && ($bestShare === null || $share < $bestShare)) {
                $best = $labels->first();
                $bestShare = $share;
            }
        }
        if ($best !== null) {
            return $best;
        }
        foreach ($byDomain as $domainId => $labels) {
            $share = $this->resultingShare((int) $domainId, $cohortSize, $cohortAlreadyCounted);
            if ($bestShare === null || $share < $bestShare) {
                $best = $labels->first();
                $bestShare = $share;
            }
        }
        return $best;
    }

    /**
     * Share of all users the domain would carry as PRIMARY after a
     * cohort of $cohortSize lands on it. For cohort creation the cohort
     * is not counted yet, so its size is added to the fleet total; for
     * rotation / PRIMARY backfill the cohort already exists in the
     * total, so it must not be added a second time.
     */
    private function resultingShare(int $domainId, int $cohortSize, bool $cohortAlreadyCounted = false): float
    {
        $totalAfter = PoolCohortMember::query()->whereNull('left_at')->count()
            + ($cohortAlreadyCounted ? 0 : $cohortSize);
        if ($totalAfter === 0) {
            return 0.0;
        }
        $primaryCohortIds = PoolLabel::query()
            ->where('state', PoolLabel::STATE_ACTIVE)
            ->where('slot_role', PoolLabel::SLOT_PRIMARY)
            ->where('parent_domain_id', $domainId)
            ->pluck('cohort_id');
        $carriedAfter = PoolCohortMember::query()->whereNull('left_at')->whereIn('cohort_id', $primaryCohortIds)->count()
            + $cohortSize;
        return $carriedAfter / $totalAfter;
    }

    private function activate(PoolLabel $label, PoolCohort $cohort, string $slotRole, CarbonImmutable $at): void
    {
        $label->cohort_id = $cohort->id;
        $label->slot_role = $slotRole;
        $label->save();
        $this->stateMachine->transition($label, PoolLabel::STATE_ACTIVE, PoolLabelEvent::ACTOR_SYSTEM, null, [
            'cohort_id' => $cohort->id,
            'slot_role' => $slotRole,
        ], $at);
    }

    private function logSlotChange(PoolLabel $label, string $from, string $to, CarbonImmutable $at): void
    {
        PoolLabelEvent::create([
            'label_id' => $label->id,
            'event' => PoolLabelEvent::EVENT_SLOT_CHANGED,
            'from_state' => PoolLabel::STATE_ACTIVE,
            'to_state' => PoolLabel::STATE_ACTIVE,
            'actor_type' => PoolLabelEvent::ACTOR_SYSTEM,
            'payload' => ['from_slot' => $from, 'to_slot' => $to],
            'created_at' => $at,
        ]);
    }
}
