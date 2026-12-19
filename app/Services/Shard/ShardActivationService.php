<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shard B5: the activation-state writer (INV-14).
 *
 * ShardPhaseService deliberately ships no write path for the
 * activation state; this service is the ONLY code allowed to write
 * shard_activation_state = activated, and it refuses every other
 * transition (the state is one-way by design 3.6: code rollback
 * never un-activates a phase). The write happens inside the
 * shard:activate runbook command, which performs the INV-14 final
 * switch sequence around it:
 *
 *   writes paused (window operation, confirmed by flag)
 *   -> final catch-up backfill + reconciliation
 *   -> illegal-attribution gate (this class, mirroring
 *      shard:inspect classes A/C/F/G) must read zero
 *   -> markActivated() + the three switches set to 1
 *   -> live read-back acceptance
 *   -> writes resumed (window operation)
 *
 * The audit trail for the transition is the structured log line
 * plus the go-live window record; the state row itself is the
 * durable fact every later boot reads.
 */
final class ShardActivationService
{
    public function __construct(
        private ShardPhaseService $phase,
    ) {
    }

    public function isActivated(): bool
    {
        return $this->phase->isActivated();
    }

    /**
     * The INV-14 pre-write gate: illegal attribution combinations
     * that the final catch-up must have reconciled to zero. Mirrors
     * shard:inspect classes A/C/F/G exactly (same predicates); the
     * inspect command stays the reporting surface, this is the
     * machine gate the activation sequence refuses to pass.
     *
     * @return array{A: int, C: int, F: int, G: int}
     */
    public function illegalAttributionCounts(): array
    {
        $a = User::query()
            ->whereIn('plan_id', ShardAttributionService::PAID_PLAN_IDS)
            ->where(fn ($q) => $q->where('shard_kind', ShardAttributionService::KIND_UNASSIGNED)
                ->orWhereNull('shard_id'))
            ->count();

        $existing = ServerShard::query()->pluck('id')->all();
        $c = User::query()
            ->whereNotNull('shard_id')
            ->when($existing !== [], fn ($q) => $q->whereNotIn('shard_id', $existing))
            ->count();

        $preparingIds = ServerShard::query()
            ->where('status', ServerShard::STATUS_PREPARING)->pluck('id')->all();
        $f = $preparingIds === [] ? 0 : User::query()
            ->whereIn('shard_id', $preparingIds)->count();

        $g = User::query()
            ->where(function ($q) {
                $q->where(fn ($w) => $w->whereIn('plan_id', ShardAttributionService::PAID_PLAN_IDS)
                        ->whereIn('shard_kind', [ShardAttributionService::KIND_TEMPORARY, ShardAttributionService::KIND_LEGACY]))
                    ->orWhere(fn ($w) => $w->where('plan_id', 1)
                        ->where('shard_kind', '!=', ShardAttributionService::KIND_FORMAL))
                    ->orWhere(fn ($w) => $w->where('plan_id', 4)
                        ->where('shard_kind', '!=', ShardAttributionService::KIND_TEMPORARY))
                    ->orWhere(fn ($w) => $w->where('plan_id', 2)
                        ->where('shard_kind', '!=', ShardAttributionService::KIND_LEGACY));
            })
            ->count();

        return ['A' => $a, 'C' => $c, 'F' => $f, 'G' => $g];
    }

    /**
     * Write the one-way transition. Refuses when already activated:
     * re-running the activation sequence must be a no-op failure,
     * never a second write.
     */
    public function markActivated(string $actor): void
    {
        if ($this->phase->isActivated()) {
            throw new ShardException('already_activated',
                'shard_activation_state is already activated; the transition is one-way (design 3.6)');
        }
        DB::transaction(function () use ($actor) {
            Setting::query()->updateOrCreate(
                ['name' => ShardPhaseService::ACTIVATION_KEY],
                ['value' => ShardPhaseService::STATE_ACTIVATED]
            );
            Log::info('shard.activated', ['actor' => $actor, 'at' => time()]);
        });
    }
}
