<?php

namespace App\Console\Commands;

use App\Services\Enterprise\EnterpriseRelayMigrationService;
use Illuminate\Console\Command;

/**
 * ENT-R2 executor entry. Runs the own-relay entry migration in phases.
 *
 * GPT R1 rework notes:
 *  - The frozen kit set (1-24) lives in the service and CANNOT be
 *    widened from the CLI (M-01) — there is deliberately no
 *    --expect-kits option anymore.
 *  - Phase order is enforced by service-level gates (M-02): asking
 *    for a later phase without its prerequisites fails inside the
 *    service, whatever order the CLI is invoked with.
 *  - Mutual exclusion (GPT R2 M-05-R1): a real run holds a MySQL
 *    named lock (GET_LOCK) on the process's own connection for the
 *    WHOLE execution, however long it takes — there is no TTL that
 *    could expire mid-run, and the lock dies with the connection if
 *    the process dies. Non-MySQL environments (tests/dev) fall back
 *    to a process-held flock with the same no-TTL semantics (an
 *    earlier 1800-second cache lock could expire mid-run, F-P-01-31).
 *    Dry runs are read-only and take no lock; they
 *    print a coherent full plan because every phase derives its plan
 *    from the same frozen set.
 */
class EnterpriseRelayMigrate extends Command
{
    protected $signature = 'enterprise:relay-migrate {--phase=all} {--batch=} {--ack-timeout=600} {--dry-run}';
    protected $description = 'Migrate enterprise kits 1-24 entries to own SB-RELAY machines (ENT-R2)';

    public function handle(EnterpriseRelayMigrationService $migration): int
    {
        if ((int) $this->option('ack-timeout') < 1) {
            $this->error('--ack-timeout must be at least 1 second.');
            return self::FAILURE;
        }
        $batch = (string) ($this->option('batch') ?: EnterpriseRelayMigrationService::BATCH_DEFAULT);
        $dry = (bool) $this->option('dry-run');
        $phase = (string) $this->option('phase');
        $phases = $phase === 'all'
            ? ['capacity', 'bindings', 'rules', 'ack', 'sync', 'snapshots', 'dns', 'verify']
            : array_map('trim', explode(',', $phase));

        // F-P-01-30: validate the ENTIRE phase list up front. An
        // invalid phase previously surfaced only in the match
        // default arm after every earlier phase had really executed,
        // leaving a half-finished migration behind a late failure.
        $knownPhases = ['capacity', 'bindings', 'rules', 'ack', 'sync', 'snapshots', 'dns', 'verify'];
        $unknownPhases = array_diff($phases, $knownPhases);
        if ($unknownPhases !== []) {
            $this->error('unknown phase(s): ' . implode(',', $unknownPhases) . '; nothing was executed');
            return self::FAILURE;
        }

        $lock = null;
        $mysqlLock = false;
        $lockOwnerId = null;
        if (!$dry) {
            if (\Illuminate\Support\Facades\DB::connection()->getDriverName() === 'mysql') {
                $row = \Illuminate\Support\Facades\DB::selectOne("SELECT GET_LOCK('enterprise:relay-migrate', 0) AS locked");
                if ((int) ($row->locked ?? 0) !== 1) {
                    $this->error('another relay migration executor is running (GET_LOCK held); refusing to start');
                    return self::FAILURE;
                }
                $mysqlLock = true;
                // The connection id that OWNS the named lock. The lock
                // is bound to this connection: if the connection drops,
                // MySQL releases the lock, and any silent reconnect gets
                // a DIFFERENT connection id — so comparing against this
                // captured id is what forbids a reconnected executor
                // from continuing to write (GPT R4 M-05-R3).
                $lockOwnerId = (int) \Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS me')->me;
            } else {
                // F-P-01-31: the fallback must honour the same no-TTL
                // invariant as the MySQL named lock above (see the
                // class docblock: held for the WHOLE execution, dies
                // with the process). A process-held flock has no
                // expiry; the previous 1800-second cache lock could
                // expire mid-migration and admit a second executor.
                $lockPath = storage_path('app/enterprise-relay-migrate.lock');
                if (!is_dir(dirname($lockPath))) {
                    mkdir(dirname($lockPath), 0755, true);
                }
                $lockHandle = fopen($lockPath, 'c');
                if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
                    $this->error('another relay migration executor is running (mutex held); refusing to start');
                    return self::FAILURE;
                }
                $lock = $lockHandle;
            }
        }
        // GPT R3 M-05-R2 + R4 M-05-R3: ownership is re-verified against
        // the ORIGINAL lock-owning connection id — before every phase
        // AND, via the service's external-write guard, immediately
        // before every external write inside a phase (relay rule
        // create, Cloudflare create/delete). A dropped connection
        // releases the lock and a reconnect changes CONNECTION_ID, so
        // a lock-losing executor fails this check at its very next
        // write instead of racing a second executor.
        $assertLockHeld = function (string $what) use (&$lockOwnerId): void {
            $guard = \Illuminate\Support\Facades\DB::selectOne(
                "SELECT IS_USED_LOCK('enterprise:relay-migrate') AS owner, CONNECTION_ID() AS me"
            );
            if ((int) ($guard->owner ?? 0) !== (int) $lockOwnerId || (int) ($guard->me ?? -1) !== (int) $lockOwnerId) {
                throw new \RuntimeException('migration lock lost (connection changed or lock released); aborting before ' . $what);
            }
        };
        if ($mysqlLock) {
            $migration->setExternalWriteGuard($assertLockHeld);
        }
        try {
            foreach ($phases as $p) {
                if ($mysqlLock) {
                    $assertLockHeld('phase ' . $p);
                }
                $this->info("== phase: {$p} == batch={$batch}" . ($dry ? ' (dry-run)' : ''));
                $summary = match ($p) {
                    'capacity' => $migration->phaseCapacity($batch, $dry),
                    'bindings' => $migration->phaseBindings($batch, $dry),
                    'rules' => $migration->phaseRules($batch, $dry),
                    'ack' => $migration->phaseAck($batch, (int) $this->option('ack-timeout'), 10, $dry),
                    'sync' => $migration->phaseSync($batch, $dry),
                    'snapshots' => $migration->phaseSnapshots($batch, $dry),
                    'dns' => $migration->phaseDns($batch, $dry),
                    'verify' => $migration->phaseVerify(),
                    default => throw new \RuntimeException("unknown phase: {$p}"),
                };
                $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES));
                if ($p === 'verify' && empty($summary['ok']) && !$dry) {
                    $this->error('verify reported problems: ' . json_encode($summary['problems'] ?? [], JSON_UNESCAPED_SLASHES));
                    return self::FAILURE;
                }
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            if ($mysqlLock) {
                \Illuminate\Support\Facades\DB::selectOne("SELECT RELEASE_LOCK('enterprise:relay-migrate') AS released");
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        return self::SUCCESS;
    }
}
