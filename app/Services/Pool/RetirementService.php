<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolWorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Retirement chain (verdict 2.2):
 *
 *   sentinel CONFIRMED in 2 consecutive rounds
 *     -> label flips to QUARANTINED (registry flip = issuance block;
 *        targets: confirmation -> new issuance rejects name <= 5 min,
 *        confirmation -> distribution-list removal <= 15 min; the flip
 *        is synchronous inside signal ingestion, so both timestamps
 *        are the flip time and the SLA is met by construction)
 *     -> the cohort slot is backfilled from reserve stock on a parent
 *        domain distinct from the cohort's remaining labels
 *     -> after 72h the quarantine is reviewed: manual RETIRE, or
 *        manual REVIVE which demotes the label to RESERVE.
 *
 * If a circuit breaker is frozen (or trips on evaluation), the
 * retirement is deferred: the label keeps its state, a
 * MANUAL_RETIREMENT_REVIEW work order is opened, and an audit event
 * records the deferral. Automatic retirement never proceeds while
 * frozen.
 */
final class RetirementService
{
    public const RESULT_QUARANTINED = 'QUARANTINED';
    public const RESULT_DEFERRED_FROZEN = 'DEFERRED_FROZEN';
    public const RESULT_NOT_APPLICABLE = 'NOT_APPLICABLE';

    public function __construct(
        private readonly LabelStateMachine $stateMachine,
        private readonly CircuitBreakerService $breakers,
        private readonly CohortAssignmentService $cohorts,
        private readonly ?SubscribeUrlRenderer $renderer = null,
    ) {
    }

    /**
     * Apply a fully-confirmed (2 consecutive rounds) sentinel verdict.
     *
     * @return string one of the RESULT_* constants
     */
    public function confirmRetirement(PoolLabel $label, CarbonImmutable $confirmedAt, string $reason = PoolLabel::REASON_SENTINEL_CONFIRMED, ?CarbonImmutable $flippedAt = null): string
    {
        // F-3 (chief review): the whole chain - breaker deferral, the
        // state flip, the audit events, the cohort backfill and the
        // post-retirement breaker evaluation - runs in ONE database
        // transaction, as the class docblock has always claimed. Any
        // failure rolls the flip back instead of leaving a quarantined
        // but un-backfilled intermediate state. (The renderer's cache
        // invalidation below stays best-effort inside the transaction:
        // forgetting a cache entry early only costs a cache miss.)
        return DB::transaction(fn () => $this->confirmRetirementInTransaction($label, $confirmedAt, $reason, $flippedAt));
    }

    private function confirmRetirementInTransaction(PoolLabel $label, CarbonImmutable $confirmedAt, string $reason, ?CarbonImmutable $flippedAt): string
    {
        // SLA timestamps (Filing-7): $confirmedAt is the sentinel's
        // observation time and is stored as observed_at; the issuance
        // block / list removal timestamps record the actual flip
        // wall-clock ($flippedAt, supplied by the ingestion path as
        // "now"; direct callers who pass no flip time are performing
        // the flip at $confirmedAt in their own time frame).
        $flippedAt ??= $confirmedAt;
        // F-P-28-17: the state gate must judge the committed row, not
        // the caller's possibly stale in-memory model. Re-read the
        // label under lockForUpdate inside this transaction: two
        // concurrent confirmations of the same label (duplicate
        // sentinel delivery, manual + automatic in parallel) serialize
        // on the row lock, and the loser re-reads the flipped state
        // and returns NOT_APPLICABLE instead of double-running the
        // quarantine flip and the slot backfill.
        if ($label->id !== null) {
            $locked = PoolLabel::query()->whereKey($label->id)->lockForUpdate()->first();
            if ($locked !== null) {
                // Sync the caller's model to the locked row's committed
                // attributes: callers keep using their instance after
                // this call (e.g. reviewQuarantine() reads its state),
                // so the fresh truth must land on THAT model, not only
                // on the locked copy.
                $label->setRawAttributes($locked->getAttributes(), true);
            }
        }
        if (!in_array($label->state, [PoolLabel::STATE_ACTIVE, PoolLabel::STATE_RESERVE], true)) {
            return self::RESULT_NOT_APPLICABLE;
        }

        if ($this->breakers->isFrozen($label->parent_domain_id, $confirmedAt)
            || $this->breakers->evaluateForRetirement($label, $confirmedAt, $reason) !== null) {
            PoolWorkOrder::firstOrCreate(
                [
                    'type' => PoolWorkOrder::TYPE_MANUAL_RETIREMENT_REVIEW,
                    'label_id' => $label->id,
                    'status' => PoolWorkOrder::STATUS_OPEN,
                ],
                [
                    'parent_domain_id' => $label->parent_domain_id,
                    'payload' => ['reason' => $reason, 'confirmed_at' => $confirmedAt->toIso8601String()],
                ]
            );
            PoolLabelEvent::create([
                'label_id' => $label->id,
                'event' => PoolLabelEvent::EVENT_RETIREMENT_DEFERRED,
                'from_state' => $label->state,
                'to_state' => $label->state,
                'actor_type' => PoolLabelEvent::ACTOR_SENTINEL,
                'payload' => ['reason' => $reason, 'confirmed_at' => $confirmedAt->toIso8601String()],
                'created_at' => $confirmedAt,
            ]);
            return self::RESULT_DEFERRED_FROZEN;
        }

        $wasActive = $label->state === PoolLabel::STATE_ACTIVE;
        $cohortId = $label->cohort_id;
        $slotRole = $label->slot_role;
        // F-P-28-06 companion: the quarantine flip now vacates the
        // label's cohort slot on the row itself, so the cohort model
        // must be captured BEFORE the transition — afterwards
        // $label->cohort() resolves to null by design.
        $cohort = $label->cohort()->first();

        // F-P-28-18: the state machine is handed the FLIP time, not
        // the sentinel observation time — quarantined_at starts the
        // 72h review clock, and stamping it with the (earlier)
        // observation time would open the review before 72h of
        // actual quarantine have elapsed. The observation time stays
        // in the payload (observed_at / confirmed_at) per Filing-7.
        $this->stateMachine->transition($label, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SENTINEL, null, [
            'reason' => $reason,
            'confirmed_at' => $confirmedAt->toIso8601String(),
            // The registry flip happens in the same transaction as the
            // confirmation, so issuance rejection and list removal are
            // effective at the flip instant (SLA 5 / 15 minutes).
            // Filing-7: the sentinel observation time is kept apart
            // from the flip wall-clock; it no longer poses as the SLA
            // timestamps.
            'observed_at' => $confirmedAt->toIso8601String(),
            'issuance_blocked_at' => $flippedAt->toIso8601String(),
            'list_removed_at' => $flippedAt->toIso8601String(),
            'sla_issuance_reject_minutes' => PoolParams::SLA_ISSUANCE_REJECT_MINUTES,
            'sla_list_removal_minutes' => PoolParams::SLA_LIST_REMOVAL_MINUTES,
        ], $flippedAt);

        // S4 filing F2 wiring: the flip just landed — proactively drop
        // the cohort's cached subscribe primary so the quarantined
        // name stops being rendered immediately instead of only when
        // the <=60s cache TTL lapses (the TTL remains the bound when
        // no renderer is wired). Cache invalidation is best-effort:
        // it must never fail or roll back the retirement flip itself.
        if ($this->renderer !== null && $cohortId !== null) {
            try {
                $this->renderer->forgetCohort($cohortId);
            } catch (\Throwable) {
                // best-effort only; TTL <=60s still bounds staleness
            }
        }

        if ($wasActive && $cohortId !== null && $slotRole !== null) {
            if ($cohort !== null) {
                $replacement = $this->cohorts->backfillSlot($cohort, $slotRole, $confirmedAt, [$label->parent_domain_id]);
                if ($replacement === null) {
                    // F-3 (chief review): a failed backfill must never
                    // be a silent gap (the design note promises the
                    // replenishment layer surfaces it). Open (or reuse)
                    // a manual work order and write an audit event on
                    // the quarantined label, inside the same
                    // transaction as the flip.
                    PoolWorkOrder::firstOrCreate(
                        [
                            'type' => PoolWorkOrder::TYPE_BACKFILL_SHORTAGE,
                            'label_id' => $label->id,
                            'status' => PoolWorkOrder::STATUS_OPEN,
                        ],
                        [
                            'parent_domain_id' => $label->parent_domain_id,
                            'payload' => [
                                'cohort_id' => $cohortId,
                                'slot_role' => $slotRole,
                                'reason' => 'NO_ELIGIBLE_RESERVE',
                                'confirmed_at' => $confirmedAt->toIso8601String(),
                            ],
                        ]
                    );
                    PoolLabelEvent::create([
                        'label_id' => $label->id,
                        'event' => PoolLabelEvent::EVENT_BACKFILL_FAILED,
                        'from_state' => PoolLabel::STATE_QUARANTINED,
                        'to_state' => PoolLabel::STATE_QUARANTINED,
                        'actor_type' => PoolLabelEvent::ACTOR_SYSTEM,
                        'payload' => ['cohort_id' => $cohortId, 'slot_role' => $slotRole, 'reason' => 'NO_ELIGIBLE_RESERVE'],
                        'created_at' => $flippedAt,
                    ]);
                }
            }
        }

        $this->breakers->evaluateAfterRetirement($label, $confirmedAt);

        return self::RESULT_QUARANTINED;
    }

    /**
     * 72h quarantine review. REVIVE demotes to RESERVE (never straight
     * back to ACTIVE); RETIRE is terminal. Reviews before the 72h mark
     * are refused.
     */
    public function reviewQuarantine(PoolLabel $label, string $decision, int $adminId, ?CarbonImmutable $at = null): PoolLabel
    {
        $at ??= CarbonImmutable::now();
        // F-P-28-19: the state check, the 72h check and the flip run
        // in one transaction on a lockForUpdate re-read, so two
        // admins reviewing the same label concurrently cannot both
        // act on a stale in-memory state. A missing or unparseable
        // quarantined_at exits through InvalidPoolTransitionException
        // like every other refusal here, not a Carbon type/format
        // error.
        return DB::transaction(function () use ($label, $decision, $adminId, $at) {
            $locked = PoolLabel::query()->whereKey($label->id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new InvalidPoolTransitionException("pool label {$label->id}: label no longer exists");
            }
            $label->setRawAttributes($locked->getAttributes(), true);

            if ($label->state !== PoolLabel::STATE_QUARANTINED) {
                throw new InvalidPoolTransitionException("pool label {$label->id}: quarantine review requires QUARANTINED state");
            }
            if ($label->quarantined_at === null) {
                throw new InvalidPoolTransitionException("pool label {$label->id}: quarantined_at is missing; the 72h review clock cannot be established");
            }
            try {
                $reviewAt = CarbonImmutable::parse($label->quarantined_at)->addHours(PoolParams::QUARANTINE_REVIEW_HOURS);
            } catch (\Throwable) {
                throw new InvalidPoolTransitionException("pool label {$label->id}: quarantined_at is unparseable; the 72h review clock cannot be established");
            }
            if ($at->lessThan($reviewAt)) {
                throw new InvalidPoolTransitionException(
                    "pool label {$label->id}: quarantine review opens at {$reviewAt->toIso8601String()} (72h)"
                );
            }

            return match ($decision) {
                'REVIVE' => $this->stateMachine->transition($label, PoolLabel::STATE_RESERVE, PoolLabelEvent::ACTOR_ADMIN, $adminId, [
                    'review' => 'REVIVE',
                ], $at),
                'RETIRE' => $this->stateMachine->transition($label, PoolLabel::STATE_RETIRED, PoolLabelEvent::ACTOR_ADMIN, $adminId, [
                    'review' => 'RETIRE',
                ], $at),
                default => throw new InvalidPoolTransitionException("unknown quarantine review decision: {$decision}"),
            };
        });
    }
}
