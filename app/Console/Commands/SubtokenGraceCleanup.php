<?php

namespace App\Console\Commands;

use App\Services\SubscriptionTokenService;
use Illuminate\Console\Command;

/**
 * subtoken-grace V1.0 (R-20/R-18): daily physical cleanup for the prev-token
 * grace slot — clears naturally-expired prev values with conditional atomic
 * updates (audited as prev_expired), prunes security events past 180 days
 * and pull aggregates past 30 days. Expiry is judged in real time by the
 * auth layer, so this job is housekeeping only, never a safety mechanism.
 */
class SubtokenGraceCleanup extends Command
{
    protected $signature = 'suzu:subtoken-grace-cleanup';
    protected $description = '订阅 token 宽限：清理到期 prev 与过期审计/聚合记录';

    public function handle(SubscriptionTokenService $service): int
    {
        $summary = $service->cleanupExpired();
        foreach (['expired_cleared', 'events_deleted', 'stats_deleted'] as $key) {
            if (!isset($summary[$key]) || !is_numeric($summary[$key])) {
                $this->error("subtoken-grace cleanup: summary is missing a numeric '{$key}' count; refusing to report success on a drifted service contract");
                return self::FAILURE;
            }
        }
        $this->info(sprintf(
            'subtoken-grace cleanup: expired_cleared=%d events_deleted=%d stats_deleted=%d',
            $summary['expired_cleared'],
            $summary['events_deleted'],
            $summary['stats_deleted']
        ));
        return self::SUCCESS;
    }
}
