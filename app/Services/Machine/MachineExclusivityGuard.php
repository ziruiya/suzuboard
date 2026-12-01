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
     * F-01f lock-order evidence map:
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
        $id = MachineFulfillment::where('machine_id', $machineId)
            ->orderBy('id')
            ->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        foreach (MachineFulfillment::whereNotNull('retired_machine_ids')->orderBy('id')->get(['id', 'retired_machine_ids']) as $fulfillment) {
            $retired = is_array($fulfillment->retired_machine_ids) ? $fulfillment->retired_machine_ids : [];
            if (in_array($machineId, array_map('intval', $retired), true)) {
                $id = $fulfillment->id;
                break;
            }
        }

        return $id === null ? null : (int) $id;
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
