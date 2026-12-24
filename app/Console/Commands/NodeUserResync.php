<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class NodeUserResync extends Command
{
    protected $signature = 'suzu:node-resync';

    protected $description = 'Reconcile delivered node configuration and user revisions';

    public function handle(): int
    {
        // F-P-02-04: reconciliation failures must be visible to the
        // scheduler. Count them and surface any failure through the
        // exit code instead of unconditionally reporting SUCCESS.
        $attempted = 0;
        $failed = 0;
        foreach (Server::query()->select('id')->lazyById() as $node) {
            if (!NodeSyncService::isNodeOnline($node->id)) {
                continue;
            }

            foreach (['sync.config', 'sync.users'] as $event) {
                $attempted++;
                try {
                    NodeSyncService::reconcile($node->id, $event);
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('[NodeResync] Reconciliation failed', [
                        'node_id' => $node->id, 'event' => $event, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->info("node resync: attempted={$attempted} failed={$failed}");
        if ($failed > 0) {
            $this->error("node resync: {$failed} reconciliation(s) failed; see log for details.");
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
