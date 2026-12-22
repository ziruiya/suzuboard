<?php

namespace App\Console\Commands;

use App\Services\OpsRegistryService;
use Illuminate\Console\Command;

/**
 * BRC Phase 1 (spec A3-3): ops:export-sentinel {path}
 * Export the sentinel truth JSON (full hosts[] + version + exported_at)
 * for the sentinel side to consume.
 */
class OpsExportSentinel extends Command
{
    protected $signature = 'ops:export-sentinel {path : output JSON path}';
    protected $description = 'Export the ops registry hosts truth JSON for the domain sentinel';

    public function handle(OpsRegistryService $service): int
    {
        $export = $service->sentinelExport();
        $path = (string) $this->argument('path');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $this->error("cannot create directory: {$dir}");
            return self::FAILURE;
        }
        // F-P-02-07: a failed write (disk full / permissions) must not be
        // reported as a successful export - the sentinel side would keep
        // running on the stale truth file with nobody knowing.
        if (@file_put_contents($path, json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) {
            $this->error("failed to write sentinel export: {$path}");
            return self::FAILURE;
        }
        $this->info("sentinel truth exported: {$path} (registry v{$export['version']}, " . count($export['hosts']) . ' hosts)');
        return self::SUCCESS;
    }
}
