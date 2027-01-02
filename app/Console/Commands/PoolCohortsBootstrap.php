<?php

namespace App\Console\Commands;

use App\Models\PoolCohortMember;
use App\Models\PoolLabel;
use App\Models\User;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\DistributionService;
use App\Services\Pool\PoolParams;
use App\Services\Pool\PrimaryDomainUnavailableException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Batch-2 ops tool (subdist granularity design v2, section 3.1):
 * group every not-yet-grouped eligible user into cohorts of 12-15
 * via CohortAssignmentService::createCohort(). Re-running the
 * command only groups users who newly satisfy the predicate and are
 * not in any cohort yet (the transitional top-up path until the
 * batch-4 addMember mechanism lands).
 *
 * --max-cohorts=N caps how many cohorts one run creates (wave
 * rollout); users beyond the cap stay ungrouped for the next run.
 *
 * Eligibility predicate (frozen by the design, do not widen):
 *   banned = 0 AND plan_id IS NOT NULL
 *   AND expired_at IS NOT NULL AND expired_at > now
 *   AND id NOT IN (1, 429, 451, 488)
 *   AND no pool_cohort_members row with left_at NULL for the user.
 *
 * Count reconciliation (batch-3-pre ruling, 2027-01-02): production
 * eligible = 134 = 136 effective paying users - id 1 - id 429 -
 * id 488 + id 2. A NULL expired_at marks a lifetime / never-expiring
 * account (user 351, plan 1) and is NOT eligible under this
 * predicate; an account whose expired_at lies in the future
 * (id 2) IS eligible. The pre-fix predicate admitted NULL-expiry
 * accounts, which is why a production dry-run counted 135 against
 * the audited 134.
 *
 * pool_cohort_members has no FK to v2_user and createCohort() does
 * not check that user ids exist, so this command validates every
 * selected id against v2_user up front and aborts with zero writes
 * when any id is missing.
 */
class PoolCohortsBootstrap extends Command
{
    protected $signature = 'pool:cohorts-bootstrap {--dry-run} {--max-cohorts=} {--primary-exclude-domains=*}';

    protected $description = 'Group eligible un-grouped users into pool cohorts (12-15 per cohort)';

    /** Ids never grouped: 1=admin, 429=inspection, 451=probe, 488=internal test. */
    public const EXCLUDED_IDS = [1, 429, 451, 488];

    /**
     * Normalise the --primary-exclude-domains option values: the
     * option may be repeated and each value may be comma-separated.
     * Returns lower-cased, de-duplicated parent domain names.
     *
     * @param array<int, string> $values
     * @return list<string>
     */
    public static function parsePrimaryExcludeDomains(array $values): array
    {
        $domains = [];
        foreach ($values as $value) {
            foreach (explode(',', (string) $value) as $part) {
                $domain = strtolower(trim($part));
                if ($domain !== '' && !in_array($domain, $domains, true)) {
                    $domains[] = $domain;
                }
            }
        }
        return $domains;
    }

    /**
     * Pure bin packing: split an id-ascending list into cohort-sized
     * groups. Group count is ceil(N/15) whenever a full partition
     * into [12,15]-sized groups exists; the 16-23 band cannot be
     * partitioned legally, so it yields one group of 15 and the rest
     * is leftover. N < 12 yields no groups (all leftover).
     *
     * @param list<int> $ids
     * @return list<list<int>>
     */
    public static function planGroups(array $ids, ?int $maxCohorts = null): array
    {
        $n = count($ids);
        if ($n < PoolParams::COHORT_MIN_MEMBERS) {
            return [];
        }
        $minGroups = (int) ceil($n / PoolParams::COHORT_MAX_MEMBERS);
        $maxGroups = (int) floor($n / PoolParams::COHORT_MIN_MEMBERS);
        if ($minGroups > $maxGroups) {
            $groups = [array_slice($ids, 0, PoolParams::COHORT_MAX_MEMBERS)];
        } else {
            $g = $minGroups;
            $base = intdiv($n, $g);
            $remainder = $n % $g;
            $groups = [];
            $offset = 0;
            for ($i = 0; $i < $g; $i++) {
                $size = $base + ($i < $remainder ? 1 : 0);
                if ($size < PoolParams::COHORT_MIN_MEMBERS || $size > PoolParams::COHORT_MAX_MEMBERS) {
                    throw new RuntimeException("pool:cohorts-bootstrap: planned group size {$size} outside legal cohort bounds");
                }
                $groups[] = array_slice($ids, $offset, $size);
                $offset += $size;
            }
        }
        // Wave cap (batch-2 grouping plan, section 8): a capped run
        // plans only the first $maxCohorts groups of the full packing;
        // everyone else stays ungrouped and is picked up by a later
        // run, exactly like the packing leftover. Group sizes are the
        // full-packing sizes, so a capped dry-run predicts the capped
        // real run group-for-group.
        if ($maxCohorts !== null) {
            $groups = array_slice($groups, 0, $maxCohorts);
        }
        return $groups;
    }

    /**
     * Ids not placed into any planned group.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function leftoverIds(array $ids, ?int $maxCohorts = null): array
    {
        $placed = array_sum(array_map('count', self::planGroups($ids, $maxCohorts)));
        return array_slice($ids, $placed);
    }

    /**
     * Validate that every id exists in v2_user; throws listing the
     * missing ids. Must run before any cohort is created so a stale
     * id can never produce a ghost-member cohort.
     *
     * @param list<int> $ids
     */
    public static function assertUsersExist(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $found = User::query()->whereIn('id', $ids)->pluck('id')
            ->map(fn ($i) => (int) $i)->all();
        $missing = array_values(array_diff($ids, $found));
        if ($missing !== []) {
            throw new RuntimeException(
                'pool:cohorts-bootstrap: user ids not found in v2_user: ' . implode(',', $missing)
            );
        }
    }

    /**
     * Eligible, not-yet-grouped user ids, ascending.
     *
     * @return list<int>
     */
    public static function eligibleUserIds(): array
    {
        $now = time();
        return User::query()
            ->where('banned', 0)
            ->whereNotNull('plan_id')
            ->whereNotNull('expired_at')
            ->where('expired_at', '>', $now)
            ->whereNotIn('id', self::EXCLUDED_IDS)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('pool_cohort_members')
                    ->whereColumn('pool_cohort_members.user_id', 'v2_user.id')
                    ->whereNull('pool_cohort_members.left_at');
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($i) => (int) $i)
            ->all();
    }

    public function handle(CohortAssignmentService $cohorts): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $maxCohorts = null;
        $maxCohortsRaw = $this->option('max-cohorts');
        if ($maxCohortsRaw !== null && $maxCohortsRaw !== '') {
            if (!is_numeric($maxCohortsRaw) || (int) $maxCohortsRaw < 1 || (string) (int) $maxCohortsRaw !== (string) $maxCohortsRaw) {
                $this->error('pool:cohorts-bootstrap: --max-cohorts must be a positive integer');
                return self::FAILURE;
            }
            $maxCohorts = (int) $maxCohortsRaw;
        }

        $ids = self::eligibleUserIds();

        try {
            self::assertUsersExist($ids);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $primaryExcludeDomains = self::parsePrimaryExcludeDomains((array) $this->option('primary-exclude-domains'));

        $groups = self::planGroups($ids, $maxCohorts);
        $leftover = self::leftoverIds($ids, $maxCohorts);
        $groupedCount = array_sum(array_map('count', $groups));

        if ($dryRun) {
            $simulated = $this->simulate($groups, $primaryExcludeDomains);
            $primaryCounts = [];
            $backupCounts = [];
            $skippedGroups = 0;
            $skippedMembers = [];
            foreach ($groups as $i => $group) {
                $n = $i + 1;
                $this->line("group {$n} size " . count($group) . ' members ' . implode(',', $group));
                $pick = $simulated[$i] ?? null;
                if (is_array($pick) && ($pick['primary_domain_unavailable'] ?? false)) {
                    $skippedGroups++;
                    $skippedMembers = [...$skippedMembers, ...$group];
                    $this->warn("group {$n} skipped: no PRIMARY-eligible parent domain under --primary-exclude-domains ("
                        . implode(',', $primaryExcludeDomains) . '); members left ungrouped');
                    continue;
                }
                if ($pick === null) {
                    $this->warn("group {$n} names unavailable: not enough reserve labels on distinct enabled domains");
                    continue;
                }
                $this->line("group {$n} primary {$pick['primary']['fqdn']} backup1 {$pick['backup1']['fqdn']} backup2 {$pick['backup2']['fqdn']}");
                $primaryCounts[$pick['primary']['domain']] = ($primaryCounts[$pick['primary']['domain']] ?? 0) + 1;
                foreach (['backup1', 'backup2'] as $slot) {
                    $backupCounts[$pick[$slot]['domain']] = ($backupCounts[$pick[$slot]['domain']] ?? 0) + 1;
                }
            }
            foreach ($primaryCounts as $domain => $count) {
                $this->line("domain_count PRIMARY {$domain} {$count}");
            }
            foreach ($backupCounts as $domain => $count) {
                $this->line("domain_count BACKUP {$domain} {$count}");
            }
            $dryLeftover = [...$leftover, ...$skippedMembers];
            if ($dryLeftover !== []) {
                $this->line('leftover members ' . implode(',', $dryLeftover));
            }
            $this->line('summary eligible=' . count($ids)
                . ' groups=' . (count($groups) - $skippedGroups)
                . ' users_grouped=' . ($groupedCount - count($skippedMembers))
                . ' labels_to_activate=' . (3 * (count($groups) - $skippedGroups))
                . ' leftover=' . count($dryLeftover)
                . ($skippedGroups > 0 ? ' skipped_groups=' . $skippedGroups : ''));
            return self::SUCCESS;
        }

        $labelsActivated = 0;
        $createdGroups = 0;
        $groupedIds = [];
        $skippedGroups = 0;
        foreach ($groups as $i => $group) {
            $n = $i + 1;
            try {
                $cohort = $cohorts->createCohort($group, null, $primaryExcludeDomains);
            } catch (PrimaryDomainUnavailableException $e) {
                // Constraint-safe skip (plan section 2.3): never force
                // a PRIMARY onto an excluded domain and never abort
                // the whole run for one un-placeable group - say so
                // and leave its members for a later run.
                $skippedGroups++;
                $this->warn("group {$n} skipped: {$e->getMessage()}; members left ungrouped");
                continue;
            }
            $createdGroups++;
            $groupedIds = [...$groupedIds, ...$group];
            $labels = $cohort->activeLabels()->with('parentDomain')->get()
                ->sortBy(fn ($l) => array_search($l->slot_role, [PoolLabel::SLOT_PRIMARY, PoolLabel::SLOT_BACKUP1, PoolLabel::SLOT_BACKUP2], true))
                ->values();
            $bySlot = $labels->keyBy('slot_role');
            $labelsActivated += $labels->count();
            $this->line("group {$n} size " . count($group) . ' members ' . implode(',', $group));
            $this->line("group {$n} cohort_id {$cohort->id}"
                . ' primary ' . ($bySlot[PoolLabel::SLOT_PRIMARY]->fqdn ?? '-')
                . ' backup1 ' . ($bySlot[PoolLabel::SLOT_BACKUP1]->fqdn ?? '-')
                . ' backup2 ' . ($bySlot[PoolLabel::SLOT_BACKUP2]->fqdn ?? '-'));
        }
        $realLeftover = array_values(array_diff($ids, $groupedIds));
        if ($realLeftover !== []) {
            $this->line('leftover members ' . implode(',', $realLeftover));
        }
        $this->line('summary created_groups=' . $createdGroups
            . ' users_grouped=' . count($groupedIds)
            . ' labels_activated=' . $labelsActivated
            . ' leftover=' . count($realLeftover)
            . ($skippedGroups > 0 ? ' skipped_groups=' . $skippedGroups : ''));
        return self::SUCCESS;
    }

    /**
     * Dry-run label selection: mirrors CohortAssignmentService's
     * picking rules (minted_at order, 40% PRIMARY share cap with
     * least-loaded fallback, backups = first reserve label on a
     * domain the cohort does not already use) against virtual state,
     * without writing anything.
     *
     * @param list<list<int>> $groups
     * @param list<string> $primaryExcludeDomains
     * @return array<int, array{primary: array, backup1: array, backup2: array}|array{primary_domain_unavailable: true}|null>
     */
    private function simulate(array $groups, array $primaryExcludeDomains = []): array
    {
        $candidates = PoolLabel::query()
            ->where('state', PoolLabel::STATE_RESERVE)
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true))
            ->orderBy('minted_at')
            ->orderBy('id')
            ->with('parentDomain')
            ->get()
            ->map(fn ($l) => [
                'id' => (int) $l->id,
                'fqdn' => $l->fqdn,
                'domain_id' => (int) $l->parent_domain_id,
                'domain' => $l->parentDomain->domain,
            ])
            ->all();

        // Landing-layer names are never cohort labels in any slot
        // (mirrors CohortAssignmentService::withoutLandingLabels()).
        $landing = app(DistributionService::class)->landingNames();
        if ($landing !== []) {
            $candidates = array_values(array_filter(
                $candidates,
                fn ($c) => !in_array(
                    DistributionService::normalizeName((string) $c['fqdn']),
                    $landing,
                    true
                )
            ));
        }

        $virtualTotal = PoolCohortMember::query()->whereNull('left_at')->count();
        $carried = [];
        foreach (PoolLabel::query()->where('state', PoolLabel::STATE_ACTIVE)->where('slot_role', PoolLabel::SLOT_PRIMARY)->get() as $primary) {
            $carried[(int) $primary->parent_domain_id] = ($carried[(int) $primary->parent_domain_id] ?? 0)
                + PoolCohortMember::query()->whereNull('left_at')->where('cohort_id', $primary->cohort_id)->count();
        }

        $result = [];
        foreach ($groups as $i => $group) {
            $size = count($group);
            // PRIMARY: group candidates by domain in minted order.
            $byDomainAll = [];
            foreach ($candidates as $cand) {
                $byDomainAll[$cand['domain_id']] ??= $cand;
            }
            if (count($byDomainAll) < 3) {
                $result[$i] = null;
                continue;
            }
            // The PRIMARY exclusion list constrains only the PRIMARY
            // pick; backups below still draw from every domain.
            $byDomain = $primaryExcludeDomains === [] ? $byDomainAll : array_filter(
                $byDomainAll,
                fn ($cand) => !in_array(strtolower((string) $cand['domain']), $primaryExcludeDomains, true)
            );
            if ($byDomain === []) {
                $result[$i] = ['primary_domain_unavailable' => true];
                continue;
            }
            $bestCapped = null;
            $bestCappedShare = null;
            $bestAny = null;
            $bestAnyShare = null;
            foreach ($byDomain as $domainId => $cand) {
                $share = (($carried[$domainId] ?? 0) + $size) / ($virtualTotal + $size);
                if ($share <= PoolParams::DOMAIN_USER_SHARE_CAP
                    && ($bestCappedShare === null || $share < $bestCappedShare)) {
                    $bestCapped = $cand;
                    $bestCappedShare = $share;
                }
                if ($bestAnyShare === null || $share < $bestAnyShare) {
                    $bestAny = $cand;
                    $bestAnyShare = $share;
                }
            }
            $primary = $bestCapped ?? $bestAny;
            $candidates = array_values(array_filter($candidates, fn ($c) => $c['id'] !== $primary['id']));

            $backup1 = null;
            foreach ($candidates as $cand) {
                if ($cand['domain_id'] !== $primary['domain_id']) {
                    $backup1 = $cand;
                    break;
                }
            }
            if ($backup1 === null) {
                $result[$i] = null;
                continue;
            }
            $candidates = array_values(array_filter($candidates, fn ($c) => $c['id'] !== $backup1['id']));

            $backup2 = null;
            foreach ($candidates as $cand) {
                if (!in_array($cand['domain_id'], [$primary['domain_id'], $backup1['domain_id']], true)) {
                    $backup2 = $cand;
                    break;
                }
            }
            if ($backup2 === null) {
                $result[$i] = null;
                continue;
            }
            $candidates = array_values(array_filter($candidates, fn ($c) => $c['id'] !== $backup2['id']));

            $carried[$primary['domain_id']] = ($carried[$primary['domain_id']] ?? 0) + $size;
            $virtualTotal += $size;
            $result[$i] = ['primary' => $primary, 'backup1' => $backup1, 'backup2' => $backup2];
        }
        return $result;
    }
}
