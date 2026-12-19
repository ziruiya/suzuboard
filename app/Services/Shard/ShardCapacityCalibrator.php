<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B5: capacity calibration procedure (design 2.1 + F27).
 *
 * F27 established that no ready-made formula exists, but the measured
 * baselines needed for calibration do: group 1 runs 134 effective
 * paid users on 9 x 1-vCPU landing machines and is saturated (F26:
 * 9/9 machines at idle ~= 0 in the evening peak), at roughly
 * 1.3 GB/day per active user. The calibration rule encoded here is
 * the documented derivation from that baseline:
 *
 *   recommended capacity = floor(134 x resource_units / 9)
 *
 * where resource_units counts the group's own ACTIVE LANDING
 * machines (role=landing, is_active=1) in the same 1-vCPU class as
 * the F26/F27 baseline fleet - relay machines and retired boxes sit
 * in the same table but carry no subscriber traffic and must not
 * inflate the number (the B5 replica drill caught a naive all-rows
 * count overstating group 1 as 238 instead of 134). A group with
 * the same iron as group 1 calibrates to 134; a smaller group
 * proportionally less. Machine heterogeneity is absorbed by this
 * capacity number on purpose (design 3.3: no weights in the ranking
 * algorithm, differences go into calibration).
 *
 * recommend() only reads and reports its full basis (live inputs +
 * formula + result). apply() writes through the single coordination
 * entry (ShardAttributionService::setShardCapacity). Applying a
 * value BELOW the group's current occupancy freezes all new
 * allocation for that group (fail-closed) - for group 1 that is the
 * honest F26/F27 outcome, but it must be a conscious, recorded
 * choice, so apply() refuses it without the explicit force flag.
 */
final class ShardCapacityCalibrator
{
    /** F26/F27 measured baseline: group 1 landing fleet size (machines). */
    public const BASELINE_MACHINES = 9;

    /** F26/F27 measured baseline: effective paid users at saturation. */
    public const BASELINE_SATURATED_EFFECTIVE_PAID = 134;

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
            : (int) floor(self::BASELINE_SATURATED_EFFECTIVE_PAID * $resourceUnits / self::BASELINE_MACHINES);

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
            'formula' => 'floor(' . self::BASELINE_SATURATED_EFFECTIVE_PAID
                . ' * resource_units / ' . self::BASELINE_MACHINES . ')'
                . '  [F27 baseline: group 1 saturated at 134 effective paid on 9 x 1-vCPU machines]',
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
        $value ??= (int) $basis['recommended_capacity'];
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
        $userIds = DB::table('v2_user')->where('shard_id', $shardId)->pluck('id')->all();
        if ($userIds === []) {
            return ['window_days' => 7, 'bytes' => 0, 'active_users' => 0,
                'gb_per_user_per_day' => null];
        }
        $since = $now - 7 * 86400;
        $row = DB::table('v2_stat_user')
            ->whereIn('user_id', $userIds)
            ->where('record_at', '>=', $since)
            ->selectRaw('COALESCE(SUM(u),0) AS up, COALESCE(SUM(d),0) AS down, COUNT(DISTINCT user_id) AS users')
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
