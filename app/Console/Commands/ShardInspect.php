<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\ServerShard;
use App\Models\ShardFulfillmentException;
use App\Models\ShardMove;
use App\Services\Shard\ShardMoveExecutor;
use App\Models\User;
use App\Services\Shard\ShardAttributionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * shard:inspect — the daily shard inspection item (design §4.3,
 * merged into the existing daily inspection system, scheduled in
 * Console/Kernel). It reports the §4.3 anomaly classes and performs
 * the INV-11 rediscovery pass: a paid-but-unopened order whose open
 * rolled back and whose compensation write never landed (process
 * died in between, INV-11 fault case 2) is re-discovered here and
 * given its exception row, so no paid order can hang silently.
 *
 * Writes (exception creation) only happen in the activated phase —
 * before activation the legacy flow owns fulfilment and these
 * classes are the expected INV-14 stage-1 reconciliation scope, so
 * the command is report-only there. --no-write forces report-only
 * in any phase.
 *
 * Classes:
 *  A  plan 3/5 users with kind=0 / shard_id NULL (unassigned)
 *  B  users attributed to a status=3 (disabled) shard
 *  C  users attributed to a shard row that does not exist
 *  D  paid orders stuck in PROCESSING (exception created when
 *     missing and writes are on); orders open > 1h are listed
 *  E  open exceptions older than 24h (SLA escalation, §4.3)
 *  F  users attributed to a status=0 (preparing) shard — §3.5
 *     promises no stock there, so any attribution is an anomaly
 *     (B3 alignment: the B3 predicate refuses these users)
 *  G  illegal plan x kind combinations (INV-03): paid plan with a
 *     temporary/legacy kind, trial plan without a temporary kind,
 *     legacy plan without a legacy kind, administrator without a
 *     formal kind (B3 alignment: the B3 predicate refuses these).
 *     Plan 6/7 is deliberately excluded: the enterprise period
 *     keeps the frozen attribution (§3.2) and is legal.
 *  H  move process records (B5, design 7 / INV-13 / C20): committed
 *     moves past the convergence deadline are turned into failed
 *     evaluations when writes are on (attribution is NOT touched -
 *     the timeout is an evaluation trigger, not a rollback), and
 *     all failed moves are listed: a failed move is a traceable
 *     process record that owes a manual disposition, never a silent
 *     state. This is the "equivalent inspection report" surface
 *     §4.3 allows for anomalies that have no order row (a failed
 *     move cannot be an exception row: v2_shard_fulfillment_
 *     exception.order_id is NOT NULL).
 */
class ShardInspect extends Command
{
    protected $signature = 'shard:inspect {--no-write : report only, never create exception rows}';

    protected $description = '组别分片每日巡检：非法归属组合、待履约异常再发现与超 SLA 升级';

    private const ID_LIST_CAP = 50;
    private const ORDER_SCAN_CAP = 500;

    public function handle(ShardAttributionService $service): int
    {
        $now = time();
        $activated = $service->phase()->isActivated();
        $write = $activated && !$this->option('no-write');
        $this->info(sprintf(
            'shard:inspect phase=%s autosign=%s writes=%s',
            $service->phase()->activationState(),
            $service->phase()->autosignEnabled() ? '1' : '0',
            $write ? 'on' : 'off',
        ));

        // A: unassigned paid-plan users.
        $classA = User::query()
            ->whereIn('plan_id', ShardAttributionService::PAID_PLAN_IDS)
            ->where(fn ($q) => $q->where('shard_kind', ShardAttributionService::KIND_UNASSIGNED)
                ->orWhereNull('shard_id'))
            ->orderBy('id');
        $this->reportClass('A_unassigned_paid_users', $classA->count(), $classA->limit(self::ID_LIST_CAP)->pluck('id')->all());

        // B: users on a disabled shard.
        $disabledIds = ServerShard::query()
            ->where('status', ServerShard::STATUS_DISABLED)->pluck('id')->all();
        $classB = $disabledIds === [] ? User::query()->whereRaw('1 = 0') : User::query()
            ->whereIn('shard_id', $disabledIds)->orderBy('id');
        $this->reportClass('B_users_on_disabled_shard', $classB->count(), $classB->limit(self::ID_LIST_CAP)->pluck('id')->all());

        // C: users pointing at a shard row that does not exist.
        $existing = ServerShard::query()->pluck('id')->all();
        $classC = User::query()
            ->whereNotNull('shard_id')
            ->when($existing !== [], fn ($q) => $q->whereNotIn('shard_id', $existing))
            ->orderBy('id');
        $this->reportClass('C_users_on_missing_shard', $classC->count(), $classC->limit(self::ID_LIST_CAP)->pluck('id')->all());

        // F: users on a preparing (status=0) shard.
        $preparingIds = ServerShard::query()
            ->where('status', ServerShard::STATUS_PREPARING)->pluck('id')->all();
        $classF = $preparingIds === [] ? User::query()->whereRaw('1 = 0') : User::query()
            ->whereIn('shard_id', $preparingIds)->orderBy('id');
        $this->reportClass('F_users_on_preparing_shard', $classF->count(), $classF->limit(self::ID_LIST_CAP)->pluck('id')->all());

        // G: illegal plan x kind combinations (INV-03). Enterprise
        // plans are excluded on purpose (frozen attribution, §3.2).
        $classG = User::query()
            ->where(function ($q) {
                $q->where(fn ($w) => $w->whereIn('plan_id', ShardAttributionService::PAID_PLAN_IDS)
                        ->whereIn('shard_kind', [ShardAttributionService::KIND_TEMPORARY, ShardAttributionService::KIND_LEGACY]))
                    ->orWhere(fn ($w) => $w->where('plan_id', 1)
                        ->where(fn ($k) => $k->where('shard_kind', '!=', ShardAttributionService::KIND_FORMAL)
                            ->orWhereNull('shard_kind')))
                    ->orWhere(fn ($w) => $w->where('plan_id', 4)
                        ->where(fn ($k) => $k->where('shard_kind', '!=', ShardAttributionService::KIND_TEMPORARY)
                            ->orWhereNull('shard_kind')))
                    ->orWhere(fn ($w) => $w->where('plan_id', 2)
                        ->where(fn ($k) => $k->where('shard_kind', '!=', ShardAttributionService::KIND_LEGACY)
                            ->orWhereNull('shard_kind')));
            })
            ->orderBy('id');
        $this->reportClass('G_illegal_plan_kind_combinations', $classG->count(), $classG->limit(self::ID_LIST_CAP)->pluck('id')->all());

        // D: paid orders stuck in PROCESSING. F-P-03-01: the scan must
        // cover the whole backlog, not just the first ORDER_SCAN_CAP
        // rows by id — orders that already carry an exception stay in
        // PROCESSING, so a capped id-ordered scan re-consumed its whole
        // budget on them every day and never reached the tail. Scan in
        // id chunks until the backlog is exhausted and report the true
        // total, so INV-11 rediscovery holds for every stuck order.
        $created = 0;
        $scanned = 0;
        $stuckLong = [];
        $stuckQuery = Order::query()
            ->where('status', Order::STATUS_PROCESSING)
            ->whereNotNull('paid_at');
        $totalStuck = (clone $stuckQuery)->count();
        $stuckQuery->orderBy('id')->chunkById(self::ORDER_SCAN_CAP, function ($orders) use ($service, $write, $now, &$created, &$scanned, &$stuckLong) {
            foreach ($orders as $order) {
                $scanned++;
                if ($service->openExceptionForOrder((int) $order->id) === null) {
                    if ($write) {
                        $service->recordException((int) $order->id, (int) $order->user_id,
                            $this->deriveReason($order));
                        $created++;
                    }
                }
                if ((int) $order->paid_at < $now - 3600) {
                    $stuckLong[] = (int) $order->id;
                }
            }
        });
        $this->info(sprintf('D_paid_unopened_orders=%d scanned=%d exceptions_created=%d open_over_1h=%s',
            $totalStuck, $scanned, $created, json_encode($stuckLong)));
        if ($stuckLong !== []) {
            Log::warning('shard.inspect.paid_unopened_over_1h', ['order_ids' => $stuckLong]);
        }

        // E: open exceptions past the 24h SLA.
        $overdueQuery = ShardFulfillmentException::query()
            ->where('state', ShardFulfillmentException::STATE_OPEN)
            ->where('created_at', '<', $now - 86400)
            ->orderBy('id');
        $overdueTotal = $overdueQuery->count();
        $overdue = $overdueQuery->limit(self::ID_LIST_CAP)->pluck('id')->all();
        $this->info(sprintf('E_open_exceptions_over_24h=%d ids=%s', $overdueTotal, json_encode($overdue)));
        if ($overdue !== []) {
            Log::warning('shard.inspect.exceptions_over_sla', ['count' => $overdueTotal, 'exception_ids' => $overdue]);
        }

        // H: move convergence deadlines + failed-move disposition surface.
        $evaluated = [];
        if ($write) {
            $evaluated = app(ShardMoveExecutor::class)->evaluateTimeouts($now);
        }
        $staleCommitted = ShardMove::query()
            ->where('state', ShardMove::STATE_COMMITTED)
            ->where('committed_at', '<=', $now - ShardMoveExecutor::CONVERGENCE_DEADLINE)
            ->count();
        $failedMoves = ShardMove::query()
            ->where('state', ShardMove::STATE_FAILED)
            ->orderBy('id');
        $this->info(sprintf('H_moves_timeout_evaluated=%d stale_committed=%d failed_moves=%d failed_ids=%s',
            count($evaluated), $staleCommitted, $failedMoves->count(),
            json_encode($failedMoves->limit(self::ID_LIST_CAP)->pluck('id')->all())));
        if ($failedMoves->count() > 0) {
            Log::warning('shard.inspect.failed_moves_awaiting_disposition', [
                'count' => $failedMoves->count(),
            ]);
        }

        return self::SUCCESS;
    }

    private function reportClass(string $name, int $total, array $ids): void
    {
        $this->info(sprintf('%s=%d ids=%s', $name, $total, json_encode($ids)));
        if ($total > 0) {
            Log::warning('shard.inspect.' . strtolower($name), ['count' => $total, 'sample_ids' => $ids]);
        }
    }

    /** Reason for a rediscovered order, from the buyer's current state. */
    private function deriveReason(Order $order): string
    {
        $user = User::query()->where('id', $order->user_id)->first();
        if (!$user || (int) $user->shard_kind !== ShardAttributionService::KIND_FORMAL
            || $user->shard_id === null) {
            return ShardAttributionService::EXC_ATTRIBUTION_MISSING;
        }
        $shard = ServerShard::query()->where('id', (int) $user->shard_id)->first();
        if (!$shard || (int) $shard->status === ServerShard::STATUS_DISABLED
            || (int) $shard->status === ServerShard::STATUS_PREPARING) {
            return ShardAttributionService::EXC_GROUP_UNAVAILABLE;
        }
        return ShardAttributionService::EXC_NO_CANDIDATE;
    }
}
