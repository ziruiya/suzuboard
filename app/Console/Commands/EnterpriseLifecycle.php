<?php

namespace App\Console\Commands;

use App\Services\Enterprise\EnterpriseLifecycleService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\Enterprise\EnterpriseRelayKitBuilderService;
use Illuminate\Console\Command;

class EnterpriseLifecycle extends Command
{
    protected $signature = 'suzu:enterprise-lifecycle';
    protected $description = 'Enterprise inventory lifecycle: hold timeouts, expiry grace, waiting queue drain and escalation';

    public function handle(
        EnterpriseLifecycleService $lifecycle,
        EnterpriseReplenishmentService $replenishment,
        EnterpriseRelayKitBuilderService $relayBuilder,
    ): int
    {
        // Each stage is isolated: one failing stage must not starve the
        // later stages (waiting-queue drain / escalation) of this run.
        $failed = [];
        $run = function (string $stage, callable $fn) use (&$failed) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                $failed[] = $stage;
                \Illuminate\Support\Facades\Log::error('enterprise lifecycle stage failed', ['stage' => $stage, 'exception' => $e]);
                $this->error("stage {$stage} failed: {$e->getMessage()}");
                return null;
            }
        };
        $released = $run('releaseExpiredHolds', fn () => $lifecycle->releaseExpiredHolds());
        $graced = $run('expireAssignedKits', fn () => $lifecycle->expireAssignedKits());
        $quarantined = $run('quarantineStaleGraceKits', fn () => $lifecycle->quarantineStaleGraceKits());
        $run('replenishAll', fn () => $replenishment->replenishAll());
        $relayOutcomes = $run('advanceInFlightKits', fn () => json_encode($relayBuilder->advanceInFlightKits(), JSON_THROW_ON_ERROR));
        $drained = $run('drainWaitingIntents', fn () => $lifecycle->drainWaitingIntents());
        $escalated = $run('escalateWaitingIntents', fn () => $lifecycle->escalateWaitingIntents());
        $this->info('holds released: ' . ($released ?? 'error') . ', grace: ' . ($graced ?? 'error') . ', quarantined: ' . ($quarantined ?? 'error')
            . ', waiting assigned: ' . ($drained ?? 'error') . ', escalated: ' . ($escalated ?? 'error') . ', relay advancement: ' . ($relayOutcomes ?? 'error'));
        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
