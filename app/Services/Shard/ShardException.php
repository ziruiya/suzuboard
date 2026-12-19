<?php

namespace App\Services\Shard;

use RuntimeException;

/**
 * Shard fulfilment failure raised inside the order-open transaction.
 *
 * Throwing it rolls the whole open back (contract INV-11 case 1: no
 * partial entitlement, no partial attribution, no fake completed
 * state). OrderService::open() catches it AFTER the rollback and
 * persists a v2_shard_fulfillment_exception row as compensation
 * (INV-11 case 2 is covered by the shard:inspect rediscovery pass
 * if the process dies between rollback and compensation).
 *
 * The reason string is the exception-queue reason taxonomy of
 * design-final-20261218 §2.3, plus 'autosign_suspended' (B2 定死:
 * activated phase with shard_autosign_enabled=0 — the order is paid
 * and unfulfilled by operator decision, which none of the three
 * design reasons describes; contract §5 case table requires it to
 * land in the same queue).
 */
final class ShardException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : "shard fulfilment failed: {$reason}");
    }
}
