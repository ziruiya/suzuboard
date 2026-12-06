<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Unified transaction model, H0 stage (design 6 / B-04): definition +
 * persistence + READ-ONLY simulation. Simulated transactions only create
 * records; no executor exists and none may be added in H0.
 * UNKNOWN is a formal status: after a panel restart the recovery check
 * re-reads actual state and never blind-retries.
 */
class SimTransactions
{
    public static function ensureForRootEvent(int $rootEventId, int $objectId, string $actionClass): int
    {
        $key = 'sim:root:' . $rootEventId . ':' . $actionClass;
        $existing = AutohealDb::table('autoheal_sim_transactions')->where('idempotency_key', $key)->first();
        if ($existing) {
            return (int) $existing->id;
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        return ShadowAudit::insert('autoheal_sim_transactions', [
            'action_class' => $actionClass, 'object_id' => $objectId, 'root_event_id' => $rootEventId,
            'mode' => 'SIMULATED', 'status' => 'PLANNED', 'idempotency_key' => $key,
            'expected_version' => null,
            'payload' => json_encode(['shadow' => true, 'note' => 'H0 observation only - no execution path exists']),
            'result' => null, 'created_at' => $now, 'updated_at' => $now,
        ], 'sim');
    }

    /**
     * Evidence-driven simulation advance (M-16): PLANNED -> VERIFYING only
     * when the caller supplies recorded evidence (the root event exists and
     * was evaluated this cycle); VERIFYING -> DONE only when the event has
     * resolved or a second evidence cycle confirms the simulated outcome.
     * Without evidence the transaction does not move.
     */
    public function advance(int $id, bool $evidenceRecorded): string
    {
        $tx = AutohealDb::table('autoheal_sim_transactions')->find($id);
        if (!$tx) {
            return 'missing';
        }
        if (!$evidenceRecorded) {
            return $tx->status;
        }
        $event = $tx->root_event_id ? AutohealDb::table('autoheal_root_events')->find($tx->root_event_id) : null;
        $next = match ($tx->status) {
            'PLANNED' => 'VERIFYING',
            'VERIFYING' => ($event && $event->status === 'RESOLVED') ? 'DONE' : 'VERIFYING',
            default => $tx->status,
        };
        if ($next !== $tx->status) {
            ShadowAudit::update('autoheal_sim_transactions', $id, [
                'status' => $next,
                'result' => json_encode(['simulated' => true, 'evidence' => 'root event ' . ($event->status ?? 'unknown')]),
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ], 'sim');
        }
        return $next;
    }

    /** P-05 recovery check: list UNKNOWN/stuck transactions; never re-executes. */
    public function stuck(): array
    {
        return AutohealDb::table('autoheal_sim_transactions')
            ->whereIn('status', ['UNKNOWN', 'PLANNED', 'VERIFYING'])
            ->where('updated_at', '<', CarbonImmutable::now('UTC')->subMinutes(30)->toDateTimeString())
            ->pluck('id')->map(fn ($i) => (int) $i)->all();
    }
}
