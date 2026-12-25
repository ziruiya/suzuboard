<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseEntryBinding;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterprisePurpose;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Event-driven replenishment (D04): when a kit is claimed the stock drops
 * below target and one replacement kit is started. Own-relay kits use
 * the binding-aware builder, with post-commit advancement and a lifecycle
 * sweep for work waiting on relay ACK or DNS.
 */
class EnterpriseReplenishmentService
{
    /** Per-purpose replenishment lock TTL (seconds). */
    public const LOCK_TTL_SECONDS = 300;

    public function __construct(
        private EnterpriseInventoryService $inventory,
        private EnterpriseKitBuilderService $builder,
        private ?EnterpriseCapacityService $capacity = null,
    ) {
    }

    public function replenishIfNeeded(EnterprisePurpose $purpose): ?EnterpriseInventoryKit
    {
        if (!$purpose->is_active) {
            return null;
        }
        $gate = app(EnterpriseBlueprintEvaluator::class)->buildGate($purpose);
        if (!$gate['passes']) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_BLUEPRINT_INCOMPLETE,
                EnterpriseBlueprintEvaluator::summary($purpose, $gate));
            return null;
        }
        // ENT-R1-R1 M-6: the gap check and the build it triggers are
        // serialized per purpose. Without this lock two concurrent
        // replenishers (assignment event + patrol backstop) could both
        // read gap = 1 before either build registers its BUILDING kit,
        // and overbuild. The lock is held across check + build; the
        // BUILDING row the build creates at its start keeps counting
        // as in-flight supply for any later reader, so the guarded
        // window is exactly the check-to-create race.
        $lock = Cache::lock("enterprise-replenish-{$purpose->id}", self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            return null; // another replenishment for this purpose is in flight
        }
        try {
            // Capacity guardrail surfacing (D06 §6.3): replenishment runs are a
            // natural checkpoint for the legacy-provider occupancy alerts. Read-only —
            // building consumes registered rules and never changes occupancy.
            // R2-P3-064 F-P-20-13: this evaluation (with its occupancy
            // alerts) runs INSIDE the per-purpose lock — before this
            // fix it ran before acquisition, so concurrent callers all
            // re-ran the full evaluation and its alert side effects.
            if ($purpose->entry_provider === EnterprisePurpose::PROVIDER_CSMZZMB
                && !EnterpriseBlueprintEvaluator::purposeMigrated($purpose)) {
                ($this->capacity ?? app(EnterpriseCapacityService::class))->evaluate();
            }
            $kit = $this->replenishUnderLock($purpose);
            // R2-P3-064 F-P-20-15: advancement runs while the lock is
            // still held. It used to run after release, so once the
            // TTL expired a second replenisher could overlap the
            // first one's advance and double-advance the kit.
            if ($kit && EnterpriseEntryBinding::where('kit_id', $kit->id)
                ->whereNotIn('status', [EnterpriseEntryBinding::STATUS_COMPLETE, EnterpriseEntryBinding::STATUS_FAILED])->exists()) {
                try {
                    app(EnterpriseRelayKitBuilderService::class)->advanceKit($kit);
                } catch (\Throwable $e) {
                    EnterpriseInventoryLog::record($kit->id, 'kit.advance_error', $e->getMessage());
                }
            }
            return $kit;
        } finally {
            $lock->release();
        }
    }

    private function replenishUnderLock(EnterprisePurpose $purpose): ?EnterpriseInventoryKit
    {
        // ENT-R1-R2 M-6-R1: the gap is re-verified one final time
        // inside a database transaction serialized per purpose on the
        // purpose row lock. The cache lock in replenishIfNeeded() is
        // the fast-path mutex; this row lock is the guarantee — two
        // executors that both observed gap = 1 cannot both build,
        // because the second one's gap re-check runs only after the
        // first one's BUILDING row has committed.
        //
        // R2-P3-064 F-P-20-14: only the DECISION runs inside that
        // row-lock transaction. buildKit() itself — which can perform
        // relay/DNS external writes that no DB rollback can undo —
        // runs after the transaction commits, still under the
        // per-purpose cache lock held by replenishIfNeeded(). Holding
        // the purpose row lock across the whole build both blocked
        // unrelated purpose transactions for the build's duration and
        // pretended external side effects were transactional.
        $decision = DB::transaction(fn() => $this->replenishDecision($purpose));
        if ($decision === null) {
            return null;
        }
        [$target] = $decision;
        try {
            $kit = $this->builder->buildKit($purpose, 'replenish');
        } catch (\Throwable $e) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_STOCK_LOW, "Replenishment failed for {$purpose->code}: {$e->getMessage()}");
            return null;
        }
        $ready = $this->inventory->refreshLevel($purpose->id);
        if ($ready < $target) {
            EnterpriseInventoryAlert::raise($purpose->id, $kit->id, EnterpriseInventoryAlert::TYPE_STOCK_LOW, "Purpose {$purpose->code} READY level {$ready} below target {$target}");
        }
        return $kit;
    }

    /** @return array{0: int}|null [target] when a build should proceed, null to skip */
    private function replenishDecision(EnterprisePurpose $purpose): ?array
    {
        EnterprisePurpose::whereKey($purpose->id)->lockForUpdate()->first();
        $target = $this->inventory->targetLevel($purpose->id);
        $ready = $this->inventory->refreshLevel($purpose->id);
        if ($ready >= $target) {
            return null;
        }
        // ENT-R1: the build decision uses the single-sourced gap —
        // target minus (ready + in-flight). In-flight BUILDING/VERIFYING
        // kits (including recovery episodes) count in full, so an
        // in-flight kit never triggers a duplicate shell; kits sitting
        // in failure cooldown do not count as supply.
        if ($this->inventory->replenishmentGap($purpose->id) <= 0) {
            return null; // a replacement is already being built/verified
        }
        if (EnterpriseBlueprintEvaluator::purposeMigrated($purpose)) {
            $factors = app(EnterpriseBlueprintEvaluator::class)->evaluate($purpose)['eligibility']['factors'];
            if (!$factors['C'] || !$factors['R'] || !$factors['L']) {
                return null;
            }
        }
        return [$target];
    }

    /** @return array<int, EnterpriseInventoryKit|null> purpose_id => kit */
    public function replenishAll(): array
    {
        // R2-P3-064 F-P-20-16: stream the purposes in chunks and
        // isolate failures per purpose — one purpose throwing must
        // not abort the round and silently skip every later purpose.
        $result = [];
        EnterprisePurpose::where('is_active', true)->chunkById(50, function ($purposes) use (&$result) {
            foreach ($purposes as $purpose) {
                try {
                    $result[$purpose->id] = $this->replenishIfNeeded($purpose);
                } catch (\Throwable $e) {
                    $result[$purpose->id] = null;
                    EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_STOCK_LOW,
                        "Replenishment round failed for purpose {$purpose->id}: {$e->getMessage()}");
                }
            }
        });
        return $result;
    }
}
