<?php

namespace App\Services\Pool\Sentinel;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One sentinel observation of one pool name in one sentinel round.
 *
 * This DTO is the contract between the sentinel (哨兵) and the pool
 * registry. The sentinel keeps its own detection logic; the registry
 * only consumes verdicts. Verdict vocabulary mirrors the sentinel's
 * persisted states:
 *  - CONFIRMED  the name is confirmed polluted/dead
 *               (sentinel: DNS_INJECTION_CONFIRMED and equivalents)
 *  - ANOMALOUS  the name shows an anomaly short of confirmation
 *  - HEALTHY    the name was observed healthy this round
 *
 * roundKey uniquely identifies the sentinel round (e.g. its round
 * timestamp); signals are deduplicated on (label, roundKey), and the
 * retirement chain counts *consecutive rounds*, so a source must emit
 * exactly one signal per name per round.
 */
final class SentinelSignal
{
    public const VERDICT_CONFIRMED = 'CONFIRMED';
    public const VERDICT_ANOMALOUS = 'ANOMALOUS';
    public const VERDICT_HEALTHY = 'HEALTHY';

    public function __construct(
        public readonly string $fqdn,
        public readonly string $verdict,
        public readonly string $roundKey,
        public readonly CarbonImmutable $observedAt,
    ) {
        // F-P-28-20: enforce the contract this class documents — the
        // verdict vocabulary and non-empty identity fields. An
        // arbitrary verdict string would otherwise be persisted
        // verbatim and silently break the consecutive-round chain
        // logic downstream; an empty fqdn/roundKey corrupts the
        // (label, round) dedupe the whole chain relies on.
        if (!in_array($verdict, [self::VERDICT_CONFIRMED, self::VERDICT_ANOMALOUS, self::VERDICT_HEALTHY], true)) {
            throw new InvalidArgumentException("SentinelSignal: unknown verdict '{$verdict}'");
        }
        if (trim($fqdn) === '') {
            throw new InvalidArgumentException('SentinelSignal: fqdn must not be empty');
        }
        if (trim($roundKey) === '') {
            throw new InvalidArgumentException('SentinelSignal: roundKey must not be empty');
        }
    }
}
