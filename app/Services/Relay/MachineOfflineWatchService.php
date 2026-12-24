<?php

namespace App\Services\Relay;

use App\Models\RelayAuditLog;
use App\Models\RelayRevocation;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MachineOfflineWatchService
{
    /** Observation only. Never change agent state or confirm a revocation. */
    public function scan(): iterable
    {
        $cutoff = now()->subSeconds((int) admin_setting('relay_offline_alert_seconds', 900));
        $active = ServerMachine::where('is_active', true)->where('relay_enabled', true);
        foreach ((clone $active)->select('id')->lazyById() as $candidate) {
            // Serialize the throttle check and audit insert across concurrent runs.
            $row = DB::transaction(function () use ($active, $candidate, $cutoff) {
                $machine = (clone $active)->lockForUpdate()->find($candidate->id);
                if (!$machine) {
                    return null;
                }
                // F-P-28-31: ServerMachine casts last_seen_at to
                // integer (verified against the model), but the
                // comparison is written defensively — a value is
                // normalised to a unix timestamp first, so a future
                // cast change to datetime cannot silently turn this
                // into an object<int comparison that never fires.
                $lastSeenAt = self::asTimestamp($machine->last_seen_at);
                if ($lastSeenAt !== null) {
                    $offline = $lastSeenAt < $cutoff->timestamp;
                } else {
                    // F-P-28-30: never-seen machines (registered,
                    // active, relay-enabled, but no heartbeat ever
                    // arrived) are exactly what an offline watch
                    // exists to catch. They age from registration:
                    // once created_at is older than the cutoff, the
                    // machine is offline with last_seen_at=never.
                    $createdAt = self::asTimestamp($machine->created_at);
                    $offline = $createdAt !== null && $createdAt < $cutoff->timestamp;
                }
                $alert = $offline && $this->observe($machine->id, 'machine.offline_alert',
                    'last_seen_at=' . ($machine->last_seen_at ?? 'never'));
                $observations = 0;
                $overdue = RelayRevocation::where('machine_id', $machine->id)
                    ->whereNull('confirmed_at')->where('created_at', '<', $cutoff)->get();
                foreach ($overdue as $open) {
                    $detail = "revocation={$open->id} rule={$open->rule_code}";
                    if ($this->observe($machine->id, 'revocation.unconfirmed_overdue', $detail, $open)) {
                        $observations++;
                    }
                }
                return ['machine_id' => $machine->id, 'offline' => $offline, 'alert' => $alert,
                    'overdue' => $overdue->count(), 'observations' => $observations];
            });
            if ($row !== null) {
                if ($row['alert']) {
                    Log::warning('machine.offline_alert', $row);
                }
                yield $row;
            }
        }
    }

    /** Normalise an int timestamp / Carbon / date string to a unix timestamp. */
    private static function asTimestamp(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        $parsed = strtotime((string) $value);
        return $parsed === false ? null : $parsed;
    }

    private function observe(int $id, string $action, string $detail, ?RelayRevocation $open = null): bool
    {
        $latest = RelayAuditLog::where('machine_id', $id)->where('action', $action)
            ->when($open, fn ($query) => $query->where('detail', $detail))
            ->latest('created_at')->first();
        if ($latest && $latest->created_at->gt(now()->subHour())) {
            return false;
        }
        RelayAuditLog::record($id, $open?->rule_id, 'system', null, $action, $detail);
        return true;
    }
}
