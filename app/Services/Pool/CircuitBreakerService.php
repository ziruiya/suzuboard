<?php

namespace App\Services\Pool;

use App\Models\PoolCircuitBreaker;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolSentinelSignal;
use Carbon\CarbonImmutable;

/**
 * Triple circuit breaker over automatic retirement (verdict 2.2).
 * Any trip freezes automatic retirement (globally for the cross-domain
 * breaker, per-domain for the two domain breakers) and defers pending
 * retirements to manual handling until an admin releases the freeze.
 *
 *  B1 DOMAIN_RETIRE_24H:        same domain, >= 3 retirements in 24h
 *  B2 CROSS_DOMAIN_DEAD_RATIO:  within 1h, > 30% of in-service names
 *                               dead across >= 2 distinct domains
 *  B3 DOMAIN_ANOMALY_10MIN:     same domain, >= 2 anomalous names in
 *                               10 minutes (sentinel ANOMALOUS or
 *                               CONFIRMED signals, distinct labels)
 */
final class CircuitBreakerService
{
    public function isFrozen(?int $domainId, ?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now();
        return PoolCircuitBreaker::query()
            ->whereNull('released_at')
            ->where(function ($q) use ($domainId) {
                $q->where('scope_type', PoolCircuitBreaker::SCOPE_GLOBAL);
                if ($domainId !== null) {
                    $q->orWhere(function ($q2) use ($domainId) {
                        $q2->where('scope_type', PoolCircuitBreaker::SCOPE_DOMAIN)
                            ->where('scope_id', $domainId);
                    });
                }
            })
            ->exists();
    }

    /**
     * Evaluate all breakers as if $candidate (a label about to be
     * quarantined) were retired at $at. Returns the breaker row when a
     * breaker trips (already persisted), or null when the retirement
     * may proceed automatically.
     */
    public function evaluateForRetirement(PoolLabel $candidate, CarbonImmutable $at, string $candidateReason = PoolLabel::REASON_SENTINEL_CONFIRMED): ?PoolCircuitBreaker
    {
        $domainId = $candidate->parent_domain_id;

        // B1: retirements already recorded for this domain in 24h.
        $retired24h = PoolLabelEvent::query()
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)
            ->where('created_at', '>=', $at->subHours(24))
            ->whereHas('label', fn ($q) => $q->where('parent_domain_id', $domainId))
            ->count();
        if ($retired24h >= PoolParams::BREAKER_DOMAIN_RETIRE_24H) {
            return $this->trip(PoolCircuitBreaker::SCOPE_DOMAIN, $domainId, PoolCircuitBreaker::REASON_DOMAIN_RETIRE_24H, [
                'retirements_24h' => $retired24h,
                'candidate_label_id' => $candidate->id,
            ], $at);
        }

        // B3: distinct anomalous names in this domain in 10 minutes.
        $anomalous = PoolSentinelSignal::query()
            ->whereIn('verdict', [PoolSentinelSignal::VERDICT_ANOMALOUS, PoolSentinelSignal::VERDICT_CONFIRMED])
            ->where('observed_at', '>=', $at->subMinutes(PoolParams::BREAKER_DOMAIN_ANOMALY_WINDOW_MINUTES))
            ->whereHas('label', fn ($q) => $q->where('parent_domain_id', $domainId))
            ->distinct()
            ->count('label_id');
        if ($anomalous >= PoolParams::BREAKER_DOMAIN_ANOMALY_COUNT) {
            return $this->trip(PoolCircuitBreaker::SCOPE_DOMAIN, $domainId, PoolCircuitBreaker::REASON_DOMAIN_ANOMALY_10MIN, [
                'anomalous_names_10min' => $anomalous,
                'candidate_label_id' => $candidate->id,
            ], $at);
        }

        // B2 (F-4, chief ruling): "dead" means judged dead by the
        // sentinel - only QUARANTINED events whose payload reason is
        // SENTINEL_CONFIRMED count (planned ROTATED_OUT rotations and
        // manual quarantines are not deaths). The denominator is the
        // in-service fleet at the window start: labels ACTIVE now plus
        // the names judged dead inside the window. The candidate is
        // still ACTIVE (already inside the ACTIVE count), so it enters
        // the numerator once and is never double-counted in the
        // denominator.
        $windowStart = $at->subMinutes(PoolParams::BREAKER_CROSS_WINDOW_MINUTES);
        $deadLabelIds = PoolLabelEvent::query()
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)
            ->where('created_at', '>=', $windowStart)
            ->where('payload->reason', PoolLabel::REASON_SENTINEL_CONFIRMED)
            ->pluck('label_id')
            ->unique()
            ->values();
        if ($candidateReason === PoolLabel::REASON_SENTINEL_CONFIRMED
            && !$deadLabelIds->contains($candidate->id)) {
            $deadLabelIds->push($candidate->id);
        }
        $deadDomains = PoolLabel::query()->whereIn('id', $deadLabelIds)->distinct()->count('parent_domain_id');
        $inService = PoolLabel::query()->where('state', PoolLabel::STATE_ACTIVE)->count()
            + $deadLabelIds->reject(fn ($id) => (int) $id === (int) $candidate->id)->count();
        if ($deadDomains >= PoolParams::BREAKER_CROSS_MIN_DOMAINS
            && $inService > 0
            && ($deadLabelIds->count() / $inService) > PoolParams::BREAKER_CROSS_DEAD_RATIO) {
            return $this->trip(PoolCircuitBreaker::SCOPE_GLOBAL, null, PoolCircuitBreaker::REASON_CROSS_DOMAIN_DEAD_RATIO, [
                'dead_in_window' => $deadLabelIds->count(),
                'dead_domains' => $deadDomains,
                'in_service' => $inService,
                'candidate_label_id' => $candidate->id,
            ], $at);
        }

        return null;
    }

    /**
     * Post-retirement evaluation: a retirement that lands the domain
     * exactly on the B1 threshold freezes the *next* automatic
     * retirement. evaluateForRetirement() already blocks at >= 3, so
     * this only needs to trip when the count has just reached it.
     */
    public function evaluateAfterRetirement(PoolLabel $label, CarbonImmutable $at): ?PoolCircuitBreaker
    {
        $retired24h = PoolLabelEvent::query()
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)
            ->where('created_at', '>=', $at->subHours(24))
            ->whereHas('label', fn ($q) => $q->where('parent_domain_id', $label->parent_domain_id))
            ->count();
        if ($retired24h >= PoolParams::BREAKER_DOMAIN_RETIRE_24H
            && !$this->isFrozen($label->parent_domain_id, $at)) {
            return $this->trip(PoolCircuitBreaker::SCOPE_DOMAIN, $label->parent_domain_id, PoolCircuitBreaker::REASON_DOMAIN_RETIRE_24H, [
                'retirements_24h' => $retired24h,
                'trigger_label_id' => $label->id,
            ], $at);
        }
        return null;
    }

    /** @param array<string, mixed> $detail */
    public function trip(string $scopeType, ?int $scopeId, string $reason, array $detail, CarbonImmutable $at): PoolCircuitBreaker
    {
        return PoolCircuitBreaker::forceCreate([
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'reason' => $reason,
            'detail' => $detail,
            'tripped_at' => $at,
        ]);
    }

    /** Manual release: only an admin may unfreeze automatic retirement. */
    public function release(PoolCircuitBreaker $breaker, int $adminId, ?CarbonImmutable $at = null): PoolCircuitBreaker
    {
        $breaker->released_at = $at ?? CarbonImmutable::now();
        $breaker->released_by = $adminId;
        $breaker->save();
        return $breaker;
    }
}
