<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolSentinelSignal;
use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\Sentinel\SentinelSignalSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Ingests sentinel signals into the registry and drives the
 * retirement chain. Confirmation requires CONFIRMED verdicts in
 * PoolParams::SENTINEL_CONFIRM_ROUNDS *consecutive* rounds: the count
 * walks back from the newest signal and stops at the first round that
 * is not CONFIRMED (HEALTHY or ANOMALOUS alike break the chain -
 * Filing-6 option (a), chief review). Duplicate (label, round)
 * signals are ignored, so a source may safely re-send a whole round.
 */
final class SentinelSignalIngestor
{
    public const RESULT_RECORDED = 'RECORDED';
    public const RESULT_DUPLICATE = 'DUPLICATE';
    public const RESULT_UNKNOWN_LABEL = 'UNKNOWN_LABEL';
    public const RESULT_CONFIRMED_RETIREMENT = 'CONFIRMED_RETIREMENT';
    public const RESULT_CONFIRMED_DEFERRED = 'CONFIRMED_DEFERRED';
    /** F-P-28-27: the confirmation chain fired but the label was
     *  already quarantined/retired — distinct from a breaker deferral
     *  so callers' statistics/alerts are not polluted. */
    public const RESULT_CONFIRMED_NOT_APPLICABLE = 'CONFIRMED_NOT_APPLICABLE';

    public function __construct(
        private readonly RetirementService $retirement,
    ) {
    }

    public function ingest(SentinelSignal $signal): string
    {
        $label = PoolLabel::query()->where('fqdn', $signal->fqdn)->first();
        if ($label === null) {
            // Not a pool name (canary / legacy names share the sentinel):
            // the registry takes no action on names it does not own.
            return self::RESULT_UNKNOWN_LABEL;
        }

        // F-P-28-25 + F-P-28-26: the dedup check, the signal write and
        // the retirement confirmation it may trigger are ONE
        // transaction. The label row is locked first, so concurrent
        // deliveries of the same round serialize: the loser re-checks
        // dedup against the committed row and returns DUPLICATE
        // instead of dying on the (label_id, round_key) unique index
        // mid-ingest. And because the signal row and confirmRetirement
        // commit or roll back together, a failed or interrupted
        // retirement can no longer leave a recorded CONFIRMED round
        // whose replay is swallowed as a duplicate while the label
        // stays ACTIVE — the round is simply not recorded and a
        // re-delivery drives the chain again.
        try {
            return DB::transaction(function () use ($label, $signal) {
                PoolLabel::query()->whereKey($label->id)->lockForUpdate()->first();

                $exists = PoolSentinelSignal::query()
                    ->where('label_id', $label->id)
                    ->where('round_key', $signal->roundKey)
                    ->exists();
                if ($exists) {
                    return self::RESULT_DUPLICATE;
                }

                PoolSentinelSignal::create([
                    'label_id' => $label->id,
                    'fqdn' => $signal->fqdn,
                    'verdict' => $signal->verdict,
                    'round_key' => $signal->roundKey,
                    'observed_at' => $signal->observedAt,
                    'created_at' => $signal->observedAt,
                ]);

                if ($signal->verdict !== SentinelSignal::VERDICT_CONFIRMED) {
                    return self::RESULT_RECORDED;
                }

                if ($this->consecutiveConfirmedRounds($label) < PoolParams::SENTINEL_CONFIRM_ROUNDS) {
                    return self::RESULT_RECORDED;
                }

                $result = $this->retirement->confirmRetirement($label, $signal->observedAt, PoolLabel::REASON_SENTINEL_CONFIRMED, CarbonImmutable::now());

                // F-P-28-27: keep the three retirement outcomes distinguishable
                // at this boundary — NOT_APPLICABLE (already quarantined or
                // retired) is not a deferral and must not be counted as one.
                return match ($result) {
                    RetirementService::RESULT_QUARANTINED => self::RESULT_CONFIRMED_RETIREMENT,
                    RetirementService::RESULT_NOT_APPLICABLE => self::RESULT_CONFIRMED_NOT_APPLICABLE,
                    default => self::RESULT_CONFIRMED_DEFERRED,
                };
            });
        } catch (QueryException $e) {
            // Belt and braces for engines where a racing duplicate
            // still reaches the unique index: a duplicate round is a
            // DUPLICATE result, never a failed ingest.
            if (PoolSentinelSignal::query()
                ->where('label_id', $label->id)
                ->where('round_key', $signal->roundKey)
                ->exists()) {
                return self::RESULT_DUPLICATE;
            }
            throw $e;
        }
    }

    /** @return list<string> per-signal ingest results, in source order */
    public function ingestFromSource(SentinelSignalSource $source): array
    {
        $results = [];
        foreach ($source->fetchSignals() as $signal) {
            $results[] = $this->ingest($signal);
        }
        return $results;
    }

    private function consecutiveConfirmedRounds(PoolLabel $label): int
    {
        // F-P-28-28: bounded walk — the chain only ever needs to
        // count up to SENTINEL_CONFIRM_ROUNDS consecutive CONFIRMED
        // rounds before the first non-CONFIRMED row, and dedupe makes
        // rows unique per round, so a generous multiple of the
        // required count is an exact bound for the comparison this
        // count feeds. Loading the label's entire signal history on
        // every ingest made per-ingest cost grow without limit.
        $signals = PoolSentinelSignal::query()
            ->where('label_id', $label->id)
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit(PoolParams::SENTINEL_CONFIRM_ROUNDS * 50)
            ->get(['verdict', 'round_key']);

        $rounds = [];
        foreach ($signals as $row) {
            // Filing-6 (chief review, option (a)): ANY non-CONFIRMED
            // round breaks the consecutive-confirmation chain, not
            // just HEALTHY - an ANOMALOUS round between two CONFIRMED
            // rounds means the confirmations were not consecutive.
            if ($row->verdict !== PoolSentinelSignal::VERDICT_CONFIRMED) {
                break;
            }
            $rounds[$row->round_key] = true;
        }
        return count($rounds);
    }
}
