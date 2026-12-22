<?php

namespace App\Console;

use App\Services\Plugin\PluginManager;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        Cache::put(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), time());
        // statistics
        $schedule->command('xboard:statistics')->dailyAt('0:10')->onOneServer();
        // Shard B2 (design §4.3): daily shard inspection — illegal
        // attribution combinations, paid-unopened rediscovery
        // (INV-11) and open-exception SLA escalation. Report-only
        // until the B5 activation writes shard_activation_state.
        $schedule->command('shard:inspect')->dailyAt('0:40')->onOneServer();
        // check
        $schedule->command('check:order')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('payment:poll-pending')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        $schedule->command('check:commission')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:traffic-exceeded')->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();
        // reset
        $schedule->command('reset:traffic')->everyMinute()->onOneServer()->withoutOverlapping(10);
        $schedule->command('reset:log')->daily()->onOneServer();
        // send
        $schedule->command('send:remindMail', ['--force'])->dailyAt('11:30')->onOneServer();
        // subtoken-grace: daily prev-slot cleanup + audit/aggregate retention
        $schedule->command('suzu:subtoken-grace-cleanup')->dailyAt('03:15')->onOneServer()->withoutOverlapping(10);
        // BF-B: panel-central certificate issuance/renewal for centrally managed (new) nodes
        $schedule->command('certs:central-maintain')->dailyAt('03:35')->onOneServer()->withoutOverlapping(30);
        // horizon metrics
        $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
        // cleanup stale online_count (GC for Redis TTL expiration)
        $schedule->command('cleanup:online-status')->everyFiveMinutes()->onOneServer();
        // SB-ENT-INV-01 enterprise inventory: lifecycle every 10 minutes
        // (hold timeouts, expiry grace, waiting-queue drain/escalation);
        // stock health: light probe every 6h, full probe daily.
        $schedule->command('suzu:enterprise-lifecycle')->everyTenMinutes()->onOneServer()->withoutOverlapping(10);
        $schedule->command('suzu:enterprise-health', ['--mode' => 'light'])->everySixHours()->onOneServer()->withoutOverlapping(30);
        $schedule->command('suzu:enterprise-health', ['--mode' => 'full'])->dailyAt('04:30')->onOneServer()->withoutOverlapping(60);
        // SB-ENT blueprint activation (2026-12-04): evidence-driven
        // purpose-alert reconciliation; replenishment stays paused (action NONE).
        $schedule->command('enterprise:blueprint-evaluate')->hourly()->onOneServer()->withoutOverlapping(10);
        // SB-RELAY-01: relay config reconciliation every 5 minutes
        $schedule->command('suzu:relay-reconcile')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
        // SB-TA-B01: re-drive durably received traffic batches whose
        // accounting jobs never completed (durable-receipt protocol).
        $schedule->command('suzu:traffic-batch-reconcile')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
        $schedule->command('suzu:gov-project')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // SB-GOV G1: enforcement state machine; inert unless
        // gov.enforcement_enabled is turned on by an operator decision.
        $schedule->command('suzu:gov-enforce')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // AUD-035: re-push full user lists to nodes whose fire-and-forget
        // WS delta may have been missed while they were offline
        $schedule->command('suzu:node-resync')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // Business plans batch 3: dedicated-VPS fulfilment tick every 5
        // minutes (install detection, SLA stages, grace/reclaim, leases)
        $schedule->command('suzu:machine-fulfillment-tick')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
        // M13-M10-005: drain pending/retryable order open follow-up obligations
        $schedule->command('suzu:drain-order-open-obligations')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // deploy-window step10: the six every-minute LOG-3 maintenance invocations
        // (log0 events/candidates, log1 rollup/anomalies, log1:drain, log2:drain)
        // are routed through log3:run-locked, which serialises them on one shared
        // flock and runs them at nice 10; a contender that cannot take the lock
        // skips its round (exit 0 + log line) instead of piling up. Their former
        // per-command withoutOverlapping mutexes were per-command only (mutex name
        // = sha1(cron expression + command)) and are superseded by the shared flock.
        $schedule->command('log3:run-locked', ['log0:maintain events'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log3:run-locked', ['log0:maintain candidates'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log0:maintain daily')->dailyAt('00:20')->timezone('Asia/Shanghai')
            ->onOneServer()->withoutOverlapping(30)->runInBackground();
        $schedule->command('log0:maintain retention')->dailyAt('00:40')->timezone('Asia/Shanghai')
            ->onOneServer()->withoutOverlapping(30)->runInBackground();
        $schedule->command('log3:run-locked', ['log1:drain'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log3:run-locked', ['log2:drain'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log2:reconcile')->everyFiveMinutes()->onOneServer()->withoutOverlapping()->runInBackground();
        $schedule->command('log3:run-locked', ['log1:maintain rollup'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log3:run-locked', ['log1:maintain anomalies'])->everyMinute()->onOneServer()->runInBackground();
        $schedule->command('log1:maintain baseline')->dailyAt('00:10')->timezone('UTC')
            ->onOneServer()->withoutOverlapping()->runInBackground();
        $schedule->command('log1:maintain retention')->dailyAt('00:20')->timezone('UTC')
            ->onOneServer()->withoutOverlapping()->runInBackground();
        // LOG-3B: delete expired destination-evidence slices and audit cleanup.
        $schedule->command('log3:run-locked', ['log3:cleanup'])->everyFiveMinutes()->onOneServer()->runInBackground();
        // LOG-3 retention (2026-12-11 rule): purge per-user records older than
        // log3.retention_days (default 7); audited, batched by timestamp.
        $schedule->command('log3:purge-retention')->dailyAt('00:50')->timezone('UTC')
            ->onOneServer()->withoutOverlapping(30)->runInBackground();
        // SB-AUTOHEAL H0 (shadow, observe-only). P-06: staggered + capped.
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]         $schedule->command('autoheal:sync')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5)->runInBackground();
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]         $schedule->command('autoheal:evaluate')->everyMinute()->onOneServer()->withoutOverlapping(2)->runInBackground();
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]         $schedule->command('autoheal:maintain checks')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(5)->runInBackground();
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]         $schedule->command('autoheal:maintain cert')->dailyAt('01:10')->timezone('Asia/Shanghai')
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]             ->onOneServer()->withoutOverlapping(10)->runInBackground();
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]         $schedule->command('autoheal:maintain retention')->dailyAt('01:40')->timezone('Asia/Shanghai')
// [AUTOHEAL SHADOW STOPPED 2026-12-10 by user order]             ->onOneServer()->withoutOverlapping(10)->runInBackground();
        // backup Timing
        // if (env('ENABLE_AUTO_BACKUP_AND_UPDATE', false)) {
        //     $schedule->command('backup:database', ['true'])->daily()->onOneServer();
        // }
        app(PluginManager::class)->registerPluginSchedules($schedule);

    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        try {
            app(PluginManager::class)->initializeEnabledPlugins();
        } catch (\Throwable $e) {
            // F-P-03-35: plugin initialisation failures must never be
            // swallowed silently — a broken or malicious plugin left
            // the system running half-initialised with no trace in any
            // log. Log the failure (class + message) and continue
            // booting the core commands: a dead plugin must not take
            // the whole console down with it, but it must be visible.
            Log::error('plugin.initialise_failed', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
        }
        require base_path('routes/console.php');
    }
}
