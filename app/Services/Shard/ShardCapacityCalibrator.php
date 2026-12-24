<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B5: capacity calibration procedure (design 2.1 + F27).
 *
 * F27 established that no ready-made formula exists, but the measured
 * baselines needed for calibration do: the reference group was
 * measured at saturation on its landing fleet (fleet size and
 * effective paid count are the BASELINE_* constants below, with the
 * per-user daily traffic figure recorded in the F27 note). The
 * calibration rule encoded here is the documented derivation from
 * that baseline:
 *
 *   recommended capacity = floor(baseline_paid x resource_units / baseline_machines)
 *
 * where resource_units counts the group's own ACTIVE LANDING
 * machines (role=landing, is_active=1) in the same 1-vCPU class as
 * the F26/F27 baseline fleet - relay machines and retired boxes sit
 * in the same table but carry no subscriber traffic and must not
 * inflate the number (the B5 replica drill caught a naive all-rows
 * count overstating the reference group well above its measured
 * baseline). A group with the same iron as the reference group
 * calibrates to the baseline count; a smaller group proportionally
 * less. Machine heterogeneity is absorbed by this
 * capacity number on purpose (design 3.3: no weights in the ranking
 * algorithm, differences go into calibration).
 *
 * recommend() only reads and reports its full basis (live inputs +
 * formula + result). apply() writes through the single coordination
 * entry (ShardAttributionService::setShardCapacity). Applying a
 * value BELOW the group's current occupancy freezes all new
 * allocation for that group (fail-closed) - for the reference
 * group that is the honest F26/F27 outcome, but it must be a
 * conscious, recorded choice, so apply() refuses it without the
 * explicit force flag.
 */
final class ShardCapacityCalibrator
{
    /**
     * F26/F27 measured baseline: group 1 landing fleet size
     * (machines). F-P-30-27: these two numbers are a MEASURED
     * baseline of one deployment at one point in time, not physical
     * constants — they go stale silently as the fleet and the user
     * base change. They stay the defaults (the B5 calibration
     * tests pin the derivation), but either can be overridden per
     * deployment via SUZU_SHARD_BASELINE_MACHINES /
     * SUZU_SHARD_BASELINE_SATURATED_PAID, and recommend() reports
     * the values actually used in its formula string so a stale
     * baseline is visible in every calibration basis an operator
     * reads. Re-measure before relying on a calibration after any
     * fleet change.
     */
    public const BASELINE_MACHINES = 9;

    /** F26/F27 measured baseline: effective paid users at saturation. */
    public const BASELINE_SATURATED_EFFECTIVE_PAID = 134;

    /** Baseline landing-fleet size in effect (env-overridable, F-P-30-27). */
    public static function baselineMachines(): int
    {
        $v = env('SUZU_SHARD_BASELINE_MACHINES');
        return is_numeric($v) && (int) $v > 0 ? (int) $v : self::BASELINE_MACHINES;
    }

    /** Baseline saturated effective-paid count in effect (env-overridable, F-P-30-27). */
    public static function baselineSaturatedPaid(): int
    {
        $v = env('SUZU_SHARD_BASELINE_SATURATED_PAID');
        return is_numeric($v) && (int) $v > 0 ? (int) $v : self::BASELINE_SATURATED_EFFECTIVE_PAID;
    }

    public function __construct(
        private ShardAttributionService $attribution,
    ) {
    }

    /**
     * @return array<string, mixed> live inputs, formula and recommendation
     */
    public function recommend(int $shardId, ?int $now = null): array
    {
        $now ??= time();
        $shard = ServerShard::findOrFail($shardId);

        $machines = DB::table('v2_server_machine')->where('shard_id', $shardId)
            ->get(['id', 'carries_enterprise', 'role', 'is_active']);
        $machineIds = $machines->pluck('id')->map(fn ($v) => (int) $v)->all();
        $resourceUnits = (int) $machines
            ->where('role', 'landing')->where('is_active', 1)->count();

        $enabledLines = (int) DB::table('v2_server')
            ->where('shard_id', $shardId)->where('enabled', 1)->count();

        $metrics = $this->attribution->shardMetrics($shardId, $now);

        $traffic = $this->trafficBasis($shardId, $now);

        $recommended = $resourceUnits === 0
            ? 0
            : (int) floor(self::baselineSaturatedPaid() * $resourceUnits / self::baselineMachines());

        return [
            'shard' => $shardId,
            'shard_status' => (int) $shard->status,
            'current_capacity' => $shard->capacity === null ? null : (int) $shard->capacity,
            'machines' => $resourceUnits,
            'machines_total' => count($machineIds),
            'machine_ids' => $machineIds,
            'machines_carrying_enterprise' => (int) $machines->where('carries_enterprise', 1)->count(),
            'enabled_lines' => $enabledLines,
            'effective_paid' => $metrics['effective_paid'],
            'occupancy' => $metrics['occupancy'],
            'traffic_7d' => $traffic,
            'formula' => 'floor(' . self::baselineSaturatedPaid()
                . ' * resource_units / ' . self::baselineMachines() . ')'
                . '  [F27 measured baseline: the reference group saturated at '
                . self::baselineSaturatedPaid() . ' effective paid on '
                . self::baselineMachines() . ' x 1-vCPU machines; values in effect, env-overridable]',
            'recommended_capacity' => $recommended,
        ];
    }

    /**
     * Write a calibration through the coordination entry.
     *
     * @return array<string, mixed> the recommendation basis + applied value
     */
    public function apply(int $shardId, ?int $value, string $actor,
        bool $forceBelowOccupancy = false, ?int $now = null): array
    {
        $basis = $this->recommend($shardId, $now);
        // F-P-30-28: a DEFAULTED value is not an operator decision.
        // When the shard has no active landing machines the
        // recommendation degenerates to 0, and with occupancy also
        // 0 the below-occupancy force gate below never fires — so
        // a capacity of 0 (freeze all new allocation) used to land
        // silently, indistinguishable from a deliberate freeze.
        // Refuse that path: applying 0 to a machine-less shard
        // requires the explicit force flag, which is the recorded
        // conscious choice. An explicitly passed value, and a
        // defaulted value from a non-degenerate recommendation,
        // are unaffected.
        $defaulted = $value === null;
        $value ??= (int) $basis['recommended_capacity'];
        if ($defaulted && $value === 0 && (int) $basis['machines'] === 0 && !$forceBelowOccupancy) {
            throw new \DomainException(
                'refusing to apply a defaulted capacity of 0 for a shard with no active landing machines '
                . 'without the explicit force flag: the recommendation is degenerate (no landing machines), '
                . 'not a calibrated value, and capacity 0 freezes all new allocation for the shard');
        }
        if ($value < 0) {
            throw new \DomainException('capacity may not be negative');
        }
        if ($value < (int) $basis['occupancy'] && !$forceBelowOccupancy) {
            throw new \DomainException(
                "refusing to apply capacity {$value} below current occupancy {$basis['occupancy']} "
                . 'without the explicit force flag: this freezes all new allocation for the shard (fail-closed)');
        }
        $this->attribution->setShardCapacity($shardId, $value, $actor);
        $basis['applied_capacity'] = $value;
        $basis['applied_by'] = $actor;
        $basis['forced_below_occupancy'] = $value < (int) $basis['occupancy'];
        return $basis;
    }

    /**
     * Corroborating traffic basis (F27): 7-day traffic of the users
     * attributed to this group. v2_stat_user is a per-user daily
     * aggregate (record_type 'd') with NO server dimension - a
     * server-keyed aggregation does not exist in the production
     * schema (the B5 replica drill proved this the hard way), and
     * traffic follows users in any case. Reported, never fed into
     * the formula - the formula is machine-ratio based, traffic is
     * the cross-check a human reads before applying.
     *
     * @return array<string, mixed>|null null when the stat table is absent
     */
    private function trafficBasis(int $shardId, int $now): ?array
    {
        if (!Schema::hasTable('v2_stat_user')) {
            return null;
        }
        // F-P-30-29: aggregate in SQL with a join instead of
        // plucking every user id of the shard into memory and
        // building an unbounded whereIn list — the aggregation is
        // pushed down and memory stays constant as the shard grows.
        $hasUsers = DB::table('v2_user')->where('shard_id', $shardId)->exists();
        if (!$hasUsers) {
            return ['window_days' => 7, 'bytes' => 0, 'active_users' => 0,
                'gb_per_user_per_day' => null];
        }
        $since = $now - 7 * 86400;
        $row = DB::table('v2_stat_user')
            ->join('v2_user', 'v2_user.id', '=', 'v2_stat_user.user_id')
            ->where('v2_user.shard_id', $shardId)
            ->where('v2_stat_user.record_at', '>=', $since)
            ->selectRaw('COALESCE(SUM(v2_stat_user.u),0) AS up, COALESCE(SUM(v2_stat_user.d),0) AS down, COUNT(DISTINCT v2_stat_user.user_id) AS users')
            ->first();
        $total = (int) ($row->up ?? 0) + (int) ($row->down ?? 0);
        $users = (int) ($row->users ?? 0);
        return [
            'window_days' => 7,
            'bytes' => $total,
            'active_users' => $users,
            'gb_per_user_per_day' => $users > 0
                ? round($total / $users / 7 / 1_000_000_000, 3)
                : null,
        ];
    }
}
