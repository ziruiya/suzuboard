<?php

namespace App\Services\Machine;

use App\Models\MachineFulfillment;

/**
 * Fulfilment machines are exclusive to their fulfilment for their entire
 * lifetime, including after reclaim. Call locked guards only inside a
 * transaction that already holds the ServerMachine row lock. Lock order is
 * always machine row first, then purpose/fulfilment rows; never reverse it.
 */
class MachineExclusivityGuard
{
    /**
     * Lock-order evidence map:
     * provision adoption/creation — machine row, then fulfilment row
     * backfillIp — machine row, then fulfilment row
     * deliver/assignWithinOpen — machine row (when present), then fulfilment/user rows
     * suspend/resume — machine row (when present), then fulfilment row
     * reclaimStep — machine row (when present), then fulfilment row
     * recordUserChoice — machine row (if external resource), then fulfilment row
     * confirmRegionRetirement — fulfilment row first only to resolve ownership, then machine row, then fulfilment row
     */
    public static function ownerFulfillmentId(int $machineId): ?int
    {
        // F-P-23-19: take row locks on the fulfilment rows read here so the
        // check itself participates in the lock order when the caller runs
        // inside a transaction (outside one the clause is a no-op and the
        // documented caller contract still applies).
        $id = MachineFulfillment::where('machine_id', $machineId)
            ->orderBy('id')
            ->lockForUpdate()
            ->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        // F-P-23-20: push the retired-id match into the JSON column query
        // instead of loading and scanning every fulfilment row in PHP.
        $retiredId = MachineFulfillment::whereNotNull('retired_machine_ids')
            ->whereJsonContains('retired_machine_ids', $machineId)
            ->orderBy('id')
            ->lockForUpdate()
            ->value('id');
        if ($retiredId !== null) {
            return (int) $retiredId;
        }
        // Storage written before the array cast (plain JSON strings of
        // numbers) is not matched by every driver's JSON-contains; keep a
        // narrowed fallback scan only over rows whose JSON text mentions
        // the id, so behaviour for legacy rows is unchanged.
        foreach (MachineFulfillment::whereNotNull('retired_machine_ids')
            ->where('retired_machine_ids', 'like', '%' . $machineId . '%')
            ->orderBy('id')->lockForUpdate()->get(['id', 'retired_machine_ids']) as $fulfillment) {
            $retired = $fulfillment->retired_machine_ids;
            if (is_string($retired)) {
                $decoded = json_decode($retired, true);
                $retired = is_array($decoded) ? $decoded : [];
            }
            if (is_array($retired) && in_array($machineId, array_map('intval', $retired), true)) {
                return (int) $fulfillment->id;
            }
        }

        return null;
    }

    public static function assertNotFulfillmentMachine(int $machineId, string $context): void
    {
        $fulfillmentId = self::ownerFulfillmentId($machineId);
        if ($fulfillmentId !== null) {
            throw new \InvalidArgumentException(
                "machine {$machineId} belongs to fulfilment {$fulfillmentId}; {$context} cannot use it"
            );
        }
    }

    public static function errorFor(int $machineId): ?string
    {
        $fulfillmentId = self::ownerFulfillmentId($machineId);

        return $fulfillmentId === null
            ? null
            : "machine {$machineId} belongs to fulfilment {$fulfillmentId} and cannot be assigned to enterprise inventory";
    }
}
