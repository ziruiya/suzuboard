<?php

namespace App\Services\Pool;

use App\Models\PoolCohortMember;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolMintBatch;
use App\Models\PoolParentDomain;
use App\Models\PoolWorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reserve replenishment (verdict 2.2):
 *  - Trigger: a domain's RESERVE stock < 6, or < 20% of its in-service
 *    labels -> auto-mint back up to the reserve target.
 *  - Throttle: at most one RUNNING mint batch per parent domain.
 *  - Hot-spare domains whose total stock (reserve + active) falls to
 *    <= 1 also raise a manual DOMAIN_PURCHASE work order (minting
 *    cannot fix a missing domain; the order is raised in addition to
 *    any minting the water levels call for - Filing-3 wording fix).
 *  - Cold-spare domains are not minted until enabled (enabling one
 *    requires its wildcard certificate and DNS hosting to be placed
 *    first; that is an S5 checklist item, surfaced via status()).
 *
 * Minting creates the registry row and the label's individual DNS
 * record through the DnsProvisioner boundary. There is no public
 * minting endpoint by design.
 */
final class ReplenishmentService
{
    public const RESULT_MINTED = 'MINTED';
    public const RESULT_NOT_TRIGGERED = 'NOT_TRIGGERED';
    public const RESULT_SKIPPED_CONCURRENT = 'SKIPPED_CONCURRENT_BATCH';
    public const RESULT_DOMAIN_DISABLED = 'DOMAIN_DISABLED';

    /** F-P-28-15: hard ceiling for a single forceMint call. */
    public const FORCE_MINT_MAX_COUNT = 1000;

    /**
     * F-P-28-14: a RUNNING batch older than this is presumed dead
     * (the process died before marking it COMPLETED/FAILED) and is
     * reclaimed as FAILED so the domain is not frozen forever.
     */
    public const RUNNING_BATCH_STALE_MINUTES = 60;

    public function __construct(
        private readonly LabelGenerator $generator,
        private readonly DnsProvisioner $dns,
    ) {
    }

    public function evaluateDomain(PoolParentDomain $domain, ?CarbonImmutable $at = null): string
    {
        $at ??= CarbonImmutable::now();
        if (!$domain->enabled) {
            return self::RESULT_DOMAIN_DISABLED;
        }

        $reserve = $domain->reserveLabels()->count();
        $inService = $domain->activeLabels()->count();

        if ($domain->role === PoolParentDomain::ROLE_HOT_SPARE && ($reserve + $inService) <= PoolParams::HOT_SPARE_STOCK_ALERT) {
            PoolWorkOrder::firstOrCreate(
                [
                    'type' => PoolWorkOrder::TYPE_DOMAIN_PURCHASE,
                    'parent_domain_id' => $domain->id,
                    'status' => PoolWorkOrder::STATUS_OPEN,
                ],
                ['payload' => ['stock' => $reserve + $inService, 'raised_at' => $at->toIso8601String()]]
            );
        }

        if (!PoolParams::replenishmentTriggered($reserve, $inService)) {
            return self::RESULT_NOT_TRIGGERED;
        }

        $target = PoolParams::reserveTarget($inService);
        $toMint = max(0, $target - $reserve);
        if ($toMint === 0) {
            return self::RESULT_NOT_TRIGGERED;
        }

        // F-P-28-14: reclaim stale RUNNING batches (presumed dead)
        // before claiming, so a crashed batch cannot freeze the
        // domain forever; claimBatch's lock then serializes the rest.
        $this->reclaimStaleRunningBatches($domain, $at);
        // F-P-28-10: the RUNNING check and the batch create are claimed
        // atomically (see claimBatch()); two concurrent evaluations of
        // the same domain can no longer both pass the throttle.
        $batch = $this->claimBatch($domain, $toMint, $at);
        if ($batch === null) {
            return self::RESULT_SKIPPED_CONCURRENT;
        }

        try {
            // F-P-28-11: DNS records are created OUTSIDE the registry
            // transaction (see mintLabels()); only the registry rows
            // and events are written transactionally.
            $minted = $this->mintLabels($domain, $toMint, $at);
            $batch->minted_count = count($minted);
            $batch->status = PoolMintBatch::STATUS_COMPLETED;
            $batch->finished_at = CarbonImmutable::now();
            $batch->save();
            return self::RESULT_MINTED;
        } catch (\Throwable $e) {
            $batch->status = PoolMintBatch::STATUS_FAILED;
            $batch->finished_at = CarbonImmutable::now();
            // F-P-28-12: on failure the batch records the count that
            // actually committed, not an in-memory increment.
            $batch->minted_count = $this->committedMintedCount($batch);
            $batch->save();
            throw $e;
        }
    }

    /**
     * Atomically claim the single RUNNING batch slot for a domain:
     * the parent-domain row is locked (lockForUpdate) inside a
     * transaction while the RUNNING check and the batch create run,
     * so concurrent claimants serialize on the domain row and exactly
     * one of them creates the batch. Returns null when a batch is
     * already RUNNING. (F-P-28-10 / F-P-28-16)
     */
    private function claimBatch(PoolParentDomain $domain, int $count, CarbonImmutable $at): ?PoolMintBatch
    {
        return DB::transaction(function () use ($domain, $count, $at) {
            PoolParentDomain::query()->whereKey($domain->id)->lockForUpdate()->first();
            $running = PoolMintBatch::query()
                ->where('parent_domain_id', $domain->id)
                ->where('status', PoolMintBatch::STATUS_RUNNING)
                ->exists();
            if ($running) {
                return null;
            }
            return PoolMintBatch::create([
                'parent_domain_id' => $domain->id,
                'requested_count' => $count,
                'minted_count' => 0,
                'status' => PoolMintBatch::STATUS_RUNNING,
                'started_at' => $at,
            ]);
        });
    }

    /** @return array<int, string> domain id => evaluateDomain() result */
    public function evaluateAll(?CarbonImmutable $at = null): array
    {
        $results = [];
        foreach (PoolParentDomain::query()->orderBy('id')->get() as $domain) {
            $results[$domain->id] = $this->evaluateDomain($domain, $at);
        }
        return $results;
    }

    /**
     * Whole-pool status snapshot for ops surfaces: per-domain reserve
     * vs target, whole-pool reserve vs the >= 108 target, and the
     * diversity floor check (>= 2 TLDs / registrars / DNS providers
     * among enabled domains).
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $domains = PoolParentDomain::query()->where('enabled', true)->get();
        $perDomain = [];
        $poolReserve = 0;
        foreach ($domains as $domain) {
            $reserve = $domain->reserveLabels()->count();
            $inService = $domain->activeLabels()->count();
            $poolReserve += $reserve;
            // Chief ruling 2, condition (a): expose each domain's
            // primary-carried user share so the 40% hard cap can be
            // reconciled from the ops surface (and any bootstrap
            // overage is a visible number, not a hidden state).
            $primaryCohortIds = PoolLabel::query()
                ->where('state', PoolLabel::STATE_ACTIVE)
                ->where('slot_role', PoolLabel::SLOT_PRIMARY)
                ->where('parent_domain_id', $domain->id)
                ->pluck('cohort_id');
            $primaryUsers = PoolCohortMember::query()
                ->whereNull('left_at')
                ->whereIn('cohort_id', $primaryCohortIds)
                ->count();
            $totalUsers = PoolCohortMember::query()->whereNull('left_at')->count();
            $perDomain[$domain->domain] = [
                'role' => $domain->role,
                'reserve' => $reserve,
                'in_service' => $inService,
                'reserve_target' => PoolParams::reserveTarget($inService),
                'triggered' => PoolParams::replenishmentTriggered($reserve, $inService),
                'primary_users' => $primaryUsers,
                'total_users' => $totalUsers,
                'primary_user_share' => $totalUsers > 0 ? $primaryUsers / $totalUsers : 0.0,
                'primary_user_share_cap' => PoolParams::DOMAIN_USER_SHARE_CAP,
                'primary_user_share_within_cap' => $totalUsers === 0
                    || ($primaryUsers / $totalUsers) <= PoolParams::DOMAIN_USER_SHARE_CAP + 1e-9,
            ];
        }

        return [
            'per_domain' => $perDomain,
            'pool_reserve' => $poolReserve,
            'pool_reserve_target' => PoolParams::POOL_RESERVE_TARGET,
            'pool_reserve_ok' => $poolReserve >= PoolParams::POOL_RESERVE_TARGET,
            'diversity' => [
                'tlds' => $domains->pluck('tld')->unique()->count(),
                'registrars' => $domains->pluck('registrar')->unique()->count(),
                'dns_providers' => $domains->pluck('dns_provider')->unique()->count(),
                'ok' => $domains->pluck('tld')->unique()->count() >= PoolParams::DOMAIN_MIN_TLDS
                    && $domains->pluck('registrar')->unique()->count() >= PoolParams::DOMAIN_MIN_REGISTRARS
                    && $domains->pluck('dns_provider')->unique()->count() >= PoolParams::DOMAIN_MIN_DNS_PROVIDERS,
            ],
        ];
    }

    /**
     * Force-mint an exact count into RESERVE (ops / E2E entry point used
     * by the pool:mint command). Bypasses the water-level trigger but
     * keeps the mint-batch bookkeeping of evaluateDomain().
     *
     * @return list<PoolLabel>
     */
    public function forceMint(PoolParentDomain $domain, int $count, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        // F-P-28-15: validate the ops-supplied count before any batch
        // row or external DNS write exists. count <= 0 previously
        // created a zero/negative-request batch that "completed"
        // successfully; an unbounded count would mint (and create
        // external DNS records) without limit on a typo.
        if ($count < 1 || $count > self::FORCE_MINT_MAX_COUNT) {
            throw new InvalidPoolTransitionException(
                "forceMint refused: count must be between 1 and " . self::FORCE_MINT_MAX_COUNT . ", got {$count}"
            );
        }
        // Filing-4 (chief review): forceMint is a manual ops entry
        // point only. It still bypasses the water-level trigger, but
        // it no longer bypasses the enabled gate or the per-domain
        // single-running-batch throttle, and it must never be wired
        // into a scheduled path.
        if (!$domain->enabled) {
            throw new InvalidPoolTransitionException("forceMint refused: parent domain {$domain->domain} is disabled");
        }
        // F-P-28-14: reclaim stale RUNNING batches before claiming.
        $this->reclaimStaleRunningBatches($domain, $at);
        // F-P-28-16: same atomic claim as evaluateDomain (claimBatch).
        $batch = $this->claimBatch($domain, $count, $at);
        if ($batch === null) {
            throw new InvalidPoolTransitionException("forceMint refused: a mint batch is already RUNNING for {$domain->domain}");
        }
        try {
            $labels = $this->mintLabels($domain, $count, $at);
            $batch->minted_count = count($labels);
            $batch->status = PoolMintBatch::STATUS_COMPLETED;
            $batch->finished_at = CarbonImmutable::now();
            $batch->save();
            return $labels;
        } catch (\Throwable $e) {
            $batch->status = PoolMintBatch::STATUS_FAILED;
            $batch->finished_at = CarbonImmutable::now();
            $batch->minted_count = $this->committedMintedCount($batch);
            $batch->save();
            throw $e;
        }
    }

    /**
     * Mint $count labels in two phases (F-P-28-11):
     *
     * Phase 1 (no DB transaction open): generate candidate values and
     * create each label's external DNS record through the
     * DnsProvisioner boundary. External writes are never held inside
     * a database transaction, so a later registry failure cannot
     * strand a DNS record whose registry row was rolled back, and no
     * long transaction is held open across external HTTP round trips.
     *
     * Phase 2 (one DB transaction): create the registry rows and
     * their MINTED events from the prepared (value, dns_record_ref)
     * pairs.
     *
     * If either phase fails, every DNS record created in phase 1 is
     * deleted again on a best-effort basis, so a failed batch leaves
     * neither registry rows nor orphan DNS records behind.
     *
     * @return list<PoolLabel>
     */
    private function mintLabels(PoolParentDomain $domain, int $count, CarbonImmutable $at): array
    {
        /** @var list<array{value: string, ref: string}> $prepared */
        $prepared = [];
        try {
            for ($i = 0; $i < $count; $i++) {
                $prepared[] = $this->prepareLabel($domain, array_column($prepared, 'value'));
            }
        } catch (\Throwable $e) {
            $this->deletePreparedRecords($domain, $prepared);
            throw $e;
        }

        try {
            return DB::transaction(function () use ($domain, $prepared, $at) {
                $out = [];
                foreach ($prepared as $item) {
                    try {
                        $label = PoolLabel::create([
                            'label' => $item['value'],
                            'parent_domain_id' => $domain->id,
                            'fqdn' => $item['value'] . '.' . $domain->domain,
                            'state' => PoolLabel::STATE_RESERVE,
                            'dns_record_ref' => $item['ref'],
                            'minted_at' => $at,
                        ]);
                    } catch (QueryException $e) {
                        // F-P-28-13: prepareLabel's exists() probe is
                        // not the authority — a concurrent insert of
                        // the same value between the probe and this
                        // create surfaces as a unique-key
                        // QueryException. That IS the collision the
                        // retry exists for: drop the orphaned DNS
                        // record (no registry row references it),
                        // prepare a fresh value and retry the create
                        // once instead of exploding the whole batch.
                        $this->deletePreparedRecords($domain, [$item]);
                        $item = $this->prepareLabel($domain, array_column($prepared, 'value'));
                        $label = PoolLabel::create([
                            'label' => $item['value'],
                            'parent_domain_id' => $domain->id,
                            'fqdn' => $item['value'] . '.' . $domain->domain,
                            'state' => PoolLabel::STATE_RESERVE,
                            'dns_record_ref' => $item['ref'],
                            'minted_at' => $at,
                        ]);
                    }
                    PoolLabelEvent::create([
                        'label_id' => $label->id,
                        'event' => PoolLabelEvent::EVENT_MINTED,
                        'from_state' => null,
                        'to_state' => PoolLabel::STATE_RESERVE,
                        'actor_type' => PoolLabelEvent::ACTOR_SYSTEM,
                        'created_at' => $at,
                    ]);
                    $out[] = $label;
                }
                return $out;
            });
        } catch (\Throwable $e) {
            $this->deletePreparedRecords($domain, $prepared);
            throw $e;
        }
    }

    /**
     * Generate one unused label value and create its DNS record.
     * Collision retry: the (domain, label) unique index is the
     * authority; 2^60 space makes retries vanishingly rare.
     *
     * @param list<string> $reservedValues values already prepared in this batch
     * @return array{value: string, ref: string}
     */
    private function prepareLabel(PoolParentDomain $domain, array $reservedValues): array
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $value = $this->generator->generate();
            if (in_array($value, $reservedValues, true)) {
                continue;
            }
            $exists = PoolLabel::query()
                ->where('parent_domain_id', $domain->id)
                ->where('label', $value)
                ->exists();
            if ($exists) {
                continue;
            }
            return ['value' => $value, 'ref' => $this->dns->createRecord($domain, $value)];
        }
        throw new InvalidPoolTransitionException("could not mint a unique label for domain {$domain->domain} after 5 attempts");
    }

    /**
     * Best-effort compensation for F-P-28-11: delete DNS records that
     * were created for a batch whose registry rows will not exist.
     *
     * @param list<array{value: string, ref: string}> $prepared
     */
    private function deletePreparedRecords(PoolParentDomain $domain, array $prepared): void
    {
        foreach ($prepared as $item) {
            try {
                $probe = new PoolLabel();
                $probe->setRawAttributes(['label' => $item['value'], 'dns_record_ref' => $item['ref']], true);
                $probe->setRelation('parentDomain', $domain);
                $this->dns->deleteRecord($probe);
            } catch (\Throwable) {
                // Best effort: the batch failure is already propagating.
            }
        }
    }

    private function committedMintedCount(PoolMintBatch $batch): int
    {
        return PoolLabel::query()
            ->where('parent_domain_id', $batch->parent_domain_id)
            ->where('minted_at', $batch->started_at)
            ->count();
    }

    /**
     * F-P-28-14: mark RUNNING batches older than the stale window as
     * FAILED (with their true committed minted_count) so a process
     * that died mid-batch does not freeze the domain's replenishment
     * forever. Fresh RUNNING batches are untouched.
     */
    private function reclaimStaleRunningBatches(PoolParentDomain $domain, CarbonImmutable $at): void
    {
        $staleBefore = $at->subMinutes(self::RUNNING_BATCH_STALE_MINUTES);
        PoolMintBatch::query()
            ->where('parent_domain_id', $domain->id)
            ->where('status', PoolMintBatch::STATUS_RUNNING)
            ->where('started_at', '<', $staleBefore)
            ->get()
            ->each(function (PoolMintBatch $batch) {
                $batch->status = PoolMintBatch::STATUS_FAILED;
                $batch->finished_at = CarbonImmutable::now();
                $batch->minted_count = $this->committedMintedCount($batch);
                $batch->save();
            });
    }
}
