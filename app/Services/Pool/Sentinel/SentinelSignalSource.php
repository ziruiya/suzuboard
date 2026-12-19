<?php

namespace App\Services\Pool\Sentinel;

/**
 * Pull-side source of sentinel signals.
 *
 * The production binding reads the sentinel's persisted state (its
 * state.json rounds) and maps each tracked name to a SentinelSignal;
 * that binding lives with the sentinel deployment, not in S2. Any
 * implementation must yield signals in observed-at order and must not
 * invent verdicts for names the sentinel did not observe.
 */
interface SentinelSignalSource
{
    /** @return iterable<SentinelSignal> */
    public function fetchSignals(): iterable;
}
