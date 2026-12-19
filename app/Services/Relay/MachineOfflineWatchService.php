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
                $offline = $machine->last_seen_at !== null && $machine->last_seen_at < $cutoff->timestamp;
                $alert = $offline && $this->observe($machine->id, 'machine.offline_alert',
                    'last_seen_at=' . $machine->last_seen_at);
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
