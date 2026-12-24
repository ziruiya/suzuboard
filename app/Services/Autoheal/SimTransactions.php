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
        $row = [
            'action_class' => $actionClass, 'object_id' => $objectId, 'root_event_id' => $rootEventId,
            'mode' => 'SIMULATED', 'status' => 'PLANNED', 'idempotency_key' => $key,
            'expected_version' => null,
            'payload' => json_encode(['shadow' => true, 'note' => 'H0 observation only - no execution path exists']),
            'result' => null, 'created_at' => $now, 'updated_at' => $now,
        ];
        // F-P-16-17: the check-then-insert above is racy - two concurrent
        // cycles can both find no row. The idempotency_key UNIQUE index
        // (migration 2026_11_29_000001) is the real enforcement, so the
        // insert itself must be insert-or-ignore inside a transaction
        // with a re-read: the loser of the race returns the winner's id
        // instead of throwing (or, without the index, duplicating), and
        // only the cycle that actually inserted writes the audit row.
        return AutohealDb::transaction(function () use ($key, $row) {
            $raced = AutohealDb::table('autoheal_sim_transactions')->where('idempotency_key', $key)->first();
            if ($raced) {
                return (int) $raced->id;
            }
            $inserted = AutohealDb::table('autoheal_sim_transactions')->insertOrIgnore($row);
            $landed = AutohealDb::table('autoheal_sim_transactions')->where('idempotency_key', $key)->first();
            if ($landed) {
                if ($inserted) {
                    ShadowAudit::record('autoheal_sim_transactions', (int) $landed->id, 'insert', 'sim');
                }
                return (int) $landed->id;
            }
            // No unique index on this schema variant and the row did
            // not land: fall back to the audited plain insert.
            return ShadowAudit::insert('autoheal_sim_transactions', $row, 'sim');
        });
    }

    /**
     * Evidence-driven simulation advance (M-16): PLANNED -> VERIFYING only
     * when the caller supplies recorded evidence AND the root event
     * actually exists (F-P-16-18: the existence half of this contract was
     * previously asserted in prose but never checked - a transaction
     * pointing at a missing event advanced on the caller's word alone).
     * VERIFYING -> DONE only when the event has resolved. (An earlier
     * wording of this docblock also promised a "second evidence cycle
     * confirms" path into DONE; no such path exists in code and the
     * wording is removed rather than the path invented - DONE requires
     * a RESOLVED event.)
     * Without evidence - or without an existing root event - the
     * transaction does not move.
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
        if ($tx->status === 'PLANNED' && !$event) {
            return $tx->status; // no root event: the claimed evidence cannot exist
        }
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
