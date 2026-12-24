<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use App\Models\Setting;
use App\Models\ShardMove;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase state + autosign switch reads for the shard system
 * (contract §3 阶段识别合同 C01, switch table).
 *
 * Both values live in v2_settings next to the other admin settings,
 * but are ALWAYS read straight from the database — never through
 * admin_setting(), whose request/Redis snapshot can be stale in
 * long-running Octane/Horizon workers (same discipline as
 * PaymentReleaseStateService). The phase state is the ONLY legal
 * source for the "not activated vs activated" distinction; code must
 * never infer the phase from switch values or deployment names.
 *
 * Writes: the ACTIVATION STATE is not written here on purpose -
 * not_activated -> activated may only be written by
 * ShardActivationService inside the INV-14 final switch sequence.
 * The three SWITCHES gained their write paths in B5 (the go-live
 * batch that also ships the move executor): setAutosignEnabled /
 * setBoundaryEnabled / setMoveEnabled below. Every flip writes the
 * settings row directly (same store the reads use) and leaves a
 * structured log line with the actor; effectiveness is judged by
 * post-reload live reads (design 11.1 / repair-3), never by the
 * write returning.
 */
final class ShardPhaseService
{
    public const ACTIVATION_KEY = 'shard_activation_state';
    public const AUTOSIGN_KEY = 'shard_autosign_enabled';
    public const BOUNDARY_KEY = 'shard_boundary_enabled';
    public const MOVE_KEY = 'shard_move_enabled';

    public const STATE_NOT_ACTIVATED = 'not_activated';
    public const STATE_ACTIVATED = 'activated';

    public function activationState(): string
    {
        $value = Setting::where('name', self::ACTIVATION_KEY)->value('value');
        return $value === self::STATE_ACTIVATED ? self::STATE_ACTIVATED : self::STATE_NOT_ACTIVATED;
    }

    public function isActivated(): bool
    {
        return $this->activationState() === self::STATE_ACTIVATED;
    }

    /**
     * shard_boundary_enabled (contract switch table: defined and
     * wired in B3, initial value 0). Single meaning in every phase
     * (design §2.5): 0 = the service-scope predicate is
     * short-circuited and subscription generation is the legacy
     * behaviour; 1 = dual-match is enforced. B5 flips it to 1 in
     * the activation sequence; after multiple shards serve, a bare
     * flip back to 0 is barred by the contract §5 item 2 gate
     * (operational rule, not encoded here).
     */
    public function boundaryEnabled(): bool
    {
        $value = Setting::where('name', self::BOUNDARY_KEY)->value('value');
        return $value === '1' || $value === 1 || $value === true;
    }

    /**
     * shard_autosign_enabled (contract switch table: defined and wired
     * in B2, initial value 0). Meaning depends on the phase: in the
     * not-activated phase the whole attribution system is inert and
     * orders follow the legacy flow regardless of this value; in the
     * activated phase 0 means "stop auto-assignment, new purchases go
     * to the fulfilment exception queue" (contract §5 case table).
     * (F-P-31-19: this docblock previously sat above boundaryEnabled
     * while autosignEnabled itself had none.)
     */
    public function autosignEnabled(): bool
    {
        $value = Setting::where('name', self::AUTOSIGN_KEY)->value('value');
        return $value === '1' || $value === 1 || $value === true;
    }

    /**
     * shard_move_enabled (contract switch table: defined in B4,
     * initial value 0). Gates the CREATION of new shard moves only:
     * 0 = the initiation entry points (admin user page, shard admin
     * API) refuse to create a prepared move; moves already prepared
     * are unaffected (their execution is B5's executor, which reads
     * its own gates). The write path is setMoveEnabled() below,
     * delivered with the B5 go-live batch together with the
     * executor that drains prepared moves. (F-P-31-19: this block
     * previously claimed B4 deliberately shipped no write path,
     * contradicting setMoveEnabled in this same file.)
     */
    public function moveEnabled(): bool
    {
        $value = Setting::where('name', self::MOVE_KEY)->value('value');
        return $value === '1' || $value === 1 || $value === true;
    }

    // ------------------------------------------------------------------
    // Switch write paths (B5). The activation state is NOT writable
    // here; see ShardActivationService.
    // ------------------------------------------------------------------

    public function setAutosignEnabled(bool $on, string $actor): void
    {
        $this->writeSwitch(self::AUTOSIGN_KEY, $on, $actor);
    }

    public function setMoveEnabled(bool $on, string $actor): void
    {
        $this->writeSwitch(self::MOVE_KEY, $on, $actor);
    }

    /**
     * Boundary flip. Turning it ON is always allowed (it only ever
     * narrows delivery to the attributed scope). Turning it OFF is
     * the dangerous direction: contract section 5 item 2 (C22/N02)
     * bars a bare disable once a multi-shard boundary actually
     * exists, because disabling is equivalent to removing the
     * cross-shard authorisation boundary. The machine-checkable core
     * of the four closing conditions is enforced here: no other
     * shard may be serving or exit-only, and no move may be in
     * flight. The remaining conditions (enterprise/agent boundary
     * unchanged, post-disable result equals the frozen compatible
     * baseline) are operational confirmations recorded in the
     * go-live / rollback runbook; this guard is the floor, not the
     * whole checklist.
     */
    public function setBoundaryEnabled(bool $on, string $actor): void
    {
        // R2-P2-069 / F-P-31-17 + R2-P3-075 / F-P-31-17/18 merged
        // verdict (075 review S4, union): guard checks and the switch
        // write run in ONE transaction for BOTH directions. The
        // boundary settings row is locked first (069: the
        // serialization point for boundary flips), then ALL shard
        // rows and the in-flight move rows are locked (075), the
        // guard counts are re-read under those locks, and the
        // "home" shard is the lowest-id shard (075 / F-P-31-18),
        // not a hardcoded id=1.
        DB::transaction(function () use ($on, $actor) {
            Setting::query()->where('name', self::BOUNDARY_KEY)->lockForUpdate()->first();
            ServerShard::query()->lockForUpdate()->pluck('id');
            ShardMove::query()
                ->whereIn('state', [ShardMove::STATE_PREPARED, ShardMove::STATE_COMMITTED])
                ->lockForUpdate()->pluck('id');
            if (!$on && $this->boundaryEnabled()) {
                $homeShardId = ServerShard::query()->min('id');
                $otherServing = ServerShard::query()
                    ->when($homeShardId !== null, fn ($q) => $q->where('id', '!=', (int) $homeShardId))
                    ->whereIn('status', [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY])
                    ->count();
                if ($otherServing > 0) {
                    throw new ShardException('boundary_disable_barred',
                        "cannot disable the shard boundary: {$otherServing} other shard(s) are serving/exit-only (contract 5.2)");
                }
                $inFlight = ShardMove::query()
                    ->whereIn('state', [ShardMove::STATE_PREPARED, ShardMove::STATE_COMMITTED])
                    ->count();
                if ($inFlight > 0) {
                    throw new ShardException('boundary_disable_barred',
                        "cannot disable the shard boundary: {$inFlight} move(s) in flight (contract 5.2)");
                }
            }
            $this->writeSwitch(self::BOUNDARY_KEY, $on, $actor);
        });
    }

    private function writeSwitch(string $key, bool $on, string $actor): void
    {
        DB::transaction(function () use ($key, $on, $actor) {
            Setting::query()->updateOrCreate(
                ['name' => $key],
                ['value' => $on ? '1' : '0']
            );
            Log::info('shard.switch_changed', [
                'key' => $key, 'value' => $on ? '1' : '0', 'actor' => $actor,
            ]);
        });
    }
}
