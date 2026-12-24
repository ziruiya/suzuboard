<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Label state machine (verdict section 2.2).
 *
 * States: RESERVE -> ACTIVE -> QUARANTINED -> RETIRED, with the two
 * sanctioned side exits: ACTIVE -> RESERVE (demotion) and
 * QUARANTINED -> RESERVE (manual revival after the 72h quarantine
 * review; a revived label is demoted to reserve stock, never restored
 * directly to ACTIVE). RETIRED is terminal. RESERVE labels may also be
 * quarantined directly (a reserve name can be confirmed polluted
 * before it ever serves).
 *
 * Every transition writes an append-only pool_label_events row; the
 * registry is the issuance source of truth, so the QUARANTINED flip is
 * itself the issuance block (S4 reads only ACTIVE labels).
 */
final class LabelStateMachine
{
    /** @var array<string, list<string>> allowed from-state => to-states */
    private const TRANSITIONS = [
        PoolLabel::STATE_RESERVE => [PoolLabel::STATE_ACTIVE, PoolLabel::STATE_QUARANTINED],
        PoolLabel::STATE_ACTIVE => [PoolLabel::STATE_RESERVE, PoolLabel::STATE_QUARANTINED],
        PoolLabel::STATE_QUARANTINED => [PoolLabel::STATE_RESERVE, PoolLabel::STATE_RETIRED],
        PoolLabel::STATE_RETIRED => [],
    ];

    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * @param array<string, mixed> $payload audit payload stored on the event row
     */
    public function transition(
        PoolLabel $label,
        string $to,
        string $actorType,
        ?int $actorId = null,
        array $payload = [],
        ?CarbonImmutable $at = null,
    ): PoolLabel {
        $at ??= CarbonImmutable::now();
        // F-P-28-05: the flip and its audit event are one atomic unit.
        // The label row is re-read under lockForUpdate inside a
        // transaction, so the gate is checked against the committed
        // state (not a possibly stale in-memory model), two concurrent
        // flips cannot both pass and overwrite each other, and a
        // failed event write rolls the flip back instead of leaving a
        // flipped state with no audit event. This class is the only
        // write path for pool label state, so the guarantee holds for
        // direct callers too, not only for callers that open their own
        // outer transaction (nested calls join via savepoint).
        return DB::transaction(fn () => $this->transitionInTransaction($label, $to, $actorType, $actorId, $payload, $at));
    }

    /**
     * @param array<string, mixed> $payload audit payload stored on the event row
     */
    private function transitionInTransaction(
        PoolLabel $label,
        string $to,
        string $actorType,
        ?int $actorId,
        array $payload,
        CarbonImmutable $at,
    ): PoolLabel {
        if ($label->id !== null) {
            $locked = PoolLabel::query()->whereKey($label->id)->lockForUpdate()->first();
            if ($locked !== null) {
                // Judge the gate on the locked row's state; the caller's
                // model is then mutated and saved against that truth.
                $label->state = $locked->state;
            }
        }
        $from = $label->state;
        if (!$this->canTransition($from, $to)) {
            throw new InvalidPoolTransitionException(
                "pool label {$label->id}: transition {$from} -> {$to} is not allowed"
            );
        }

        $label->state = $to;
        switch ($to) {
            case PoolLabel::STATE_ACTIVE:
                $label->activated_at = $at;
                $label->rotation_due_at = $at
                    ->addDays(PoolParams::ROTATION_MAX_DAYS)
                    ->addDays(random_int(-PoolParams::ROTATION_JITTER_DAYS, PoolParams::ROTATION_JITTER_DAYS));
                $label->quarantined_at = null;
                $label->quarantine_reason = null;
                break;
            case PoolLabel::STATE_QUARANTINED:
                $label->quarantined_at = $at;
                $label->quarantine_reason = $payload['reason'] ?? PoolLabel::REASON_MANUAL;
                // F-P-28-06: quarantine vacates the cohort slot on the
                // label row itself. Slot release must not depend on a
                // caller-side backfill orchestration happening to run:
                // a direct transition() caller otherwise leaves an
                // isolated label still occupying cohort_id/slot_role
                // with a stale rotation_due_at. (Callers that backfill
                // capture the cohort/slot BEFORE calling transition —
                // see RetirementService.)
                $label->cohort_id = null;
                $label->slot_role = null;
                $label->activated_at = null;
                $label->rotation_due_at = null;
                break;
            case PoolLabel::STATE_RETIRED:
                $label->retired_at = $at;
                $label->cohort_id = null;
                $label->slot_role = null;
                break;
            case PoolLabel::STATE_RESERVE:
                // Demotion or revival: the label leaves its cohort slot.
                $label->cohort_id = null;
                $label->slot_role = null;
                $label->activated_at = null;
                $label->rotation_due_at = null;
                if ($from === PoolLabel::STATE_QUARANTINED) {
                    $label->quarantined_at = null;
                    $label->quarantine_reason = null;
                }
                break;
        }
        $label->save();

        PoolLabelEvent::create([
            'label_id' => $label->id,
            'event' => $this->eventFor($from, $to),
            'from_state' => $from,
            'to_state' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'payload' => $payload ?: null,
            'created_at' => $at,
        ]);

        return $label;
    }

    private function eventFor(string $from, string $to): string
    {
        return match ([$from, $to]) {
            [PoolLabel::STATE_RESERVE, PoolLabel::STATE_ACTIVE] => PoolLabelEvent::EVENT_ACTIVATED,
            [PoolLabel::STATE_ACTIVE, PoolLabel::STATE_RESERVE] => PoolLabelEvent::EVENT_DEMOTED_TO_RESERVE,
            [PoolLabel::STATE_QUARANTINED, PoolLabel::STATE_RESERVE] => PoolLabelEvent::EVENT_REVIVED_TO_RESERVE,
            [PoolLabel::STATE_QUARANTINED, PoolLabel::STATE_RETIRED] => PoolLabelEvent::EVENT_RETIRED,
            default => PoolLabelEvent::EVENT_QUARANTINED,
        };
    }
}
