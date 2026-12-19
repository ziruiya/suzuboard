<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use Illuminate\Console\Command;

/**
 * D-P1-02 / BF A-route transition tool, step 1: give every existing
 * shadowsocks node a stored random server key and open its
 * dual-accept window (stage 1).
 *
 * Writing the key at stage 1 changes NOTHING for users: the
 * subscription password and the projection's server_key keep
 * resolving to the legacy derivation, while the projection's
 * server_keys list starts advertising both keys so the agent can
 * pick the new one up and be verified against both. The flip to
 * the stored key happens per node via ss2022:advance-key.
 *
 * Idempotent: nodes that already carry a key are skipped with
 * their stage untouched — in particular, nodes born after D-P1-02
 * sit at stage 3 (closed) and must never be re-opened by a
 * backfill run. Re-running never rotates a key.
 */
class Ss2022BackfillKeys extends Command
{
    protected $signature = 'ss2022:backfill-keys';

    protected $description = 'D-P1-02: generate stored random SS2022 server keys for nodes that lack one and open their dual-accept window (stage 1)';

    public function handle(): int
    {
        $written = 0;
        $skipped = 0;
        Server::where('type', Server::TYPE_SHADOWSOCKS)
            ->orderBy('id')
            ->each(function (Server $server) use (&$written, &$skipped) {
                // F-BFA-1: the key and stage 1 land in a single
                // write, so a crash can no longer strand a node at
                // "key written, stage 0" (see ServerKeyResolver).
                if (ServerKeyResolver::ensureStoredKey($server, ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY)) {
                    $written++;
                    $this->info("server {$server->id}: stored key generated, dual-accept window opened (stage 1)");
                } else {
                    $skipped++;
                }
            });
        $this->info("ss2022 backfill done: {$written} written, {$skipped} already keyed");
        return self::SUCCESS;
    }
}
