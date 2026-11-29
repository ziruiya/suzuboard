<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterprisePurpose;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Event-driven replenishment (D04): when a kit is claimed the stock drops
 * below target and exactly one replacement kit is started. There is no
 * in-system patrol timer; the 12h external patrol calls the same entry
 * point as a backstop.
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
        // ENT-R2 M-08 temporary gate: once any kit of a purpose has
        // been migrated to own-relay entries, the legacy csmzzmb
        // blueprint must not build further stock for that purpose
        // (its entry host is dead). The binding-aware builder is a
        // later batch; until then replenishment for the purpose is
        // paused and the pause is alerted, never silent.
        if (\App\Models\EnterpriseEntryBinding::whereIn('kit_id',
            EnterpriseInventoryKit::where('purpose_id', $purpose->id)->pluck('id'))->exists()) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_BLUEPRINT_INCOMPLETE,
                "Purpose {$purpose->code}: stock migrated to own-relay entries (ENT-R2); legacy replenishment paused until the binding-aware builder lands");
            return null;
        }
        if (!$purpose->blueprintComplete()) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_BLUEPRINT_INCOMPLETE, "Purpose {$purpose->code} blueprint is incomplete; replenishment skipped");
            return null;
        }
        // Capacity guardrail surfacing (D06 §6.3): replenishment runs are a
        // natural checkpoint for the csmzzmb occupancy alerts. Read-only —
        // building consumes registered rules and never changes occupancy.
        if ($purpose->entry_provider === EnterprisePurpose::PROVIDER_CSMZZMB) {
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
            return $this->replenishUnderLock($purpose);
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
