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
        // Capacity guardrail surfacing (D06 §6.3): replenishment runs are a
        // natural checkpoint for the csmzzmb occupancy alerts. Read-only —
        // building consumes registered rules and never changes occupancy.
        if ($purpose->entry_provider === EnterprisePurpose::PROVIDER_CSMZZMB
            && !EnterpriseBlueprintEvaluator::purposeMigrated($purpose)) {
            ($this->capacity ?? app(EnterpriseCapacityService::class))->evaluate();
        }
        // ENT-R1-R1 M-6: the gap check and the build it triggers are
        // serialized per purpose. Without this lock two concurrent
        // replenishers (assignment event + patrol backstop) could both
        // read gap = 1 before either build registers its BUILDING kit,
        // and overbuild. The lock is held across check + build; the
        // BUILDING row the build creates at its start keeps counting
        // as in-flight supply for any later reader, so the guarded
        // window is exactly the check-to-create race.
        $lock = Cache::lock("enterprise-replenish-{$purpose->id}", 300);
        if (!$lock->acquire()) {
            return null; // another replenishment for this purpose is in flight
        }
        try {
            $kit = $this->replenishUnderLock($purpose);
        } finally {
            $lock->release();
        }
        if ($kit && EnterpriseEntryBinding::where('kit_id', $kit->id)
            ->whereNotIn('status', [EnterpriseEntryBinding::STATUS_COMPLETE, EnterpriseEntryBinding::STATUS_FAILED])->exists()) {
            try {
                app(EnterpriseRelayKitBuilderService::class)->advanceKit($kit);
            } catch (\Throwable $e) {
                EnterpriseInventoryLog::record($kit->id, 'kit.advance_error', $e->getMessage());
            }
        }
        return $kit;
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
        return DB::transaction(fn() => $this->replenishSerialized($purpose));
    }

    private function replenishSerialized(EnterprisePurpose $purpose): ?EnterpriseInventoryKit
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

    /** @return array<int, EnterpriseInventoryKit|null> purpose_id => kit */
    public function replenishAll(): array
    {
        $result = [];
        foreach (EnterprisePurpose::where('is_active', true)->get() as $purpose) {
            $result[$purpose->id] = $this->replenishIfNeeded($purpose);
        }
        return $result;
    }
}
