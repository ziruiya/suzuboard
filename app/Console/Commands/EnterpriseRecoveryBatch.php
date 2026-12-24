<?php

namespace App\Console\Commands;

use App\Services\Enterprise\EnterpriseKitRecoveryService;
use Illuminate\Console\Command;

/**
 * ENT-R1 one-time batch entry: register HEALTH_FAILURE sources for the
 * frozen whitelist kits 1-24 from per-kit evidence references. The
 * evidence file is a JSON object mapping kit id (as string) to the
 * evidence reference for that kit (log ids / report reference /
 * reviewer). Idempotent per batch id: re-running the same batch id
 * prints the stored audit results without touching any kit.
 *
 * ENT-R1-R1 M-2: evidence is mandatory — a run whose evidence file
 * lacks a non-blank reference for any listed kit refuses before any
 * write (there is no placeholder stamping anymore), and --dry-run
 * computes the outcomes with every write rolled back, which is the
 * only form of this command allowed against production data before
 * the real registration run.
 *
 * F-P-19-19: NEW registrations are closed by default — the service
 * refuses unless suzu_enterprise.recovery_batch_registration_enabled
 * is explicitly enabled (and the batch id allowlisted, when one is
 * configured). Re-running an already-registered batch id stays a
 * read-only replay of its stored results.
 */
class EnterpriseRecoveryBatch extends Command
{
    protected $signature = 'enterprise:recovery-batch {batch_id} {--evidence=} {--admin=} {--kits=} {--dry-run}';
    protected $description = 'Register quarantine sources for frozen-whitelist kits (ENT-R1)';

    public function handle(EnterpriseKitRecoveryService $recovery): int
    {
        $evidence = [];
        if ($path = $this->option('evidence')) {
            $raw = file_get_contents((string) $path);
            $decoded = $raw === false ? null : json_decode($raw, true);
            if (!is_array($decoded)) {
                $this->error('Evidence file must be a JSON object mapping kit id to evidence reference');
                return self::FAILURE;
            }
            foreach ($decoded as $kitId => $ref) {
                if (!is_scalar($ref)) {
                    $this->error("Evidence reference for kit {$kitId} must be a scalar string");
                    return self::FAILURE;
                }
                $evidence[(int) $kitId] = (string) $ref;
            }
        }
        $kitIds = EnterpriseKitRecoveryService::FROZEN_KIT_IDS;
        if ($kits = $this->option('kits')) {
            $kitIds = array_values(array_unique(array_map('intval', explode(',', (string) $kits))));
            // F-P-01-27: the command layer itself must refuse kit ids
            // outside the frozen whitelist (previously --kits was
            // passed through unchecked here and only the service
            // layer happened to re-verify). Fail before any service
            // call so the CLI contract matches its docblock.
            $outside = array_diff($kitIds, EnterpriseKitRecoveryService::FROZEN_KIT_IDS);
            if ($outside !== []) {
                $this->error('Kit ids outside the frozen whitelist: ' . implode(',', $outside));
                return self::FAILURE;
            }
        }
        $admin = $this->option('admin');
        if ($admin !== null && filter_var($admin, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('--admin must be a positive admin user ID.');
            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        try {
            $results = $recovery->registerBatch(
                (string) $this->argument('batch_id'),
                $kitIds,
                $evidence,
                $admin !== null ? (int) $admin : null,
                $dryRun
            );
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        foreach ($results as $row) {
            $this->line("kit {$row['kit_id']}: {$row['outcome']} (was {$row['original_status']}/" . ($row['original_source'] ?? 'null') . ')');
        }
        if ($dryRun) {
            $this->line('DRY-RUN: all writes rolled back, nothing was registered');
        }
        return self::SUCCESS;
    }
}
