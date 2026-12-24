<?php

namespace App\Observers;

use App\Models\Plan;
use App\Models\User;
use App\Services\TrafficResetService;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlanObserver
{
    /**
     * reset user  next_reset_at
     */
    public function updated(Plan $plan): void
    {
        // AUD-037: `updated` fires after the model has been persisted and
        // its original attributes synced, so isDirty() is always false
        // here and the reset below could never run. wasChanged() is the
        // post-save check.
        if (!$plan->wasChanged('reset_traffic_method')) {
            return;
        }
        $trafficResetService = app(TrafficResetService::class);
        $failures = [];
        $processed = 0;
        User::where('plan_id', $plan->id)
            ->where('banned', 0)
            ->where(function ($query) {
                $query->where('expired_at', '>', time())
                    ->orWhereNull('expired_at');
            })
            ->lazyById(500)
            ->each(function (User $user) use ($trafficResetService, &$failures, &$processed) {
                // F-P-14-26: one user's failure must not silently abort
                // the remaining users; collect and report at the end.
                try {
                    $nextResetTime = $trafficResetService->calculateNextResetTime($user);
                    // D-P1-18: next_reset_at is not mass-assignable; this is
                    // a system-internal write, so it uses forceFill().
                    $user->forceFill([
                        'next_reset_at' => $nextResetTime?->timestamp,
                    ])->save();
                    $processed++;
                } catch (Throwable $e) {
                    $failures[] = ['user_id' => $user->id, 'error' => $e->getMessage()];
                }
            });
        if ($failures !== []) {
            Log::warning('PlanObserver: next_reset_at recalculation incomplete', [
                'plan_id' => $plan->id,
                'processed' => $processed,
                'failed' => count($failures),
                'failures' => $failures,
            ]);
        }
    }
}

