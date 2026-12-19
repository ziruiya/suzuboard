<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * deploy-window step10 (2026-12-17 incident follow-up):
 *
 * Serialising wrapper for the seven LOG-3 maintenance invocations —
 * the six every-minute jobs that used to start simultaneously on the
 * 2-core panel host (log0:maintain events, log0:maintain candidates,
 * log1:maintain rollup, log1:maintain anomalies, log1:drain,
 * log2:drain) and saturated it (load 6.25, nginx upstream timeouts,
 * site-wide 502/504 for ~5 minutes), plus log3:cleanup (every five
 * minutes, added by the F-R10-01 follow-up micro-batch).
 *
 * All seven are routed through this command by app/Console/Kernel.php.
 * The wrapper:
 *   1. takes one shared flock(LOCK_EX|LOCK_NB) on
 *      storage/logs/log3-maintain.lock — if the lock is held, this
 *      invocation is skipped for this round: it logs one line and
 *      exits SUCCESS (0). It never queues and never waits.
 *   2. lowers its own scheduling priority with proc_nice(10); the
 *      wrapped command runs in-process via Artisan::call(), so it
 *      inherits the lowered priority.
 *   3. runs the wrapped command unchanged and returns its exit code.
 *
 * The lock is an OS flock on a file inside the panel container's own
 * filesystem (storage/logs), so every scheduler-spawned process in
 * that container sees the same lock, and the OS releases it
 * automatically if the holder is killed — there is no stale-lock
 * window (unlike the cache-based schedule mutex, whose default
 * expiry for the drain commands was 1440 minutes).
 *
 * Only the seven allowlisted invocations may be wrapped; the daily
 * log0/log1 maintenance tasks are deliberately NOT routed here.
 */
class Log3RunLocked extends Command
{
    protected $signature = 'log3:run-locked {inner : Allowlisted LOG-3 maintenance invocation}';

    protected $description = 'Run one LOG-3 maintenance invocation under the shared LOG-3 flock at nice 10';

    /** @var string[] */
    private const ALLOWED = [
        'log0:maintain events',
        'log0:maintain candidates',
        'log1:maintain rollup',
        'log1:maintain anomalies',
        'log1:drain',
        'log2:drain',
        'log3:cleanup',
    ];

    public function handle(): int
    {
        $inner = trim((string) $this->argument('inner'));

        if (!in_array($inner, self::ALLOWED, true)) {
            $this->error("log3:run-locked refused non-allowlisted invocation: {$inner}");

            return self::INVALID;
        }

        $lockPath = storage_path('logs/log3-maintain.lock');
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            // Cannot even open the lock file: fail closed for this round
            // (log + FAILURE) rather than running unserialised.
            Log::warning("log3-maintain skipped: cannot open lock file {$lockPath} for '{$inner}'");
            $this->warn("log3-maintain skipped: cannot open lock file for '{$inner}'");

            return self::FAILURE;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            Log::info("log3-maintain skipped due to lock: '{$inner}'");
            $this->line("log3-maintain skipped due to lock: '{$inner}'");
            fclose($handle);

            return self::SUCCESS;
        }

        try {
            if (function_exists('proc_nice')) {
                // Relative increment: scheduler processes start at nice 0,
                // so this lands the execution at nice 10.
                @proc_nice(10);
            }

            $exitCode = Artisan::call($inner);
            $output = trim(Artisan::output());
            if ($output !== '') {
                $this->line($output);
            }

            return $exitCode;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
