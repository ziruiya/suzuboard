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
 *
 * FIX-P1: --dry-run reports, per node, what a real run would do
 * and writes nothing; every node is logged either way (written /
 * would-write / already keyed) so a run leaves a complete
 * per-node record for the deployment window.
 */
class Ss2022BackfillKeys extends Command
{
    protected $signature = 'ss2022:backfill-keys {--dry-run : report per node what would change, without writing anything}';

    protected $description = 'D-P1-02: generate stored random SS2022 server keys for nodes that lack one and open their dual-accept window (stage 1)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $written = 0;
        $skipped = 0;
        $failed = 0;
        $seenSources = [];
        Server::where('type', Server::TYPE_SHADOWSOCKS)
            ->orderBy('id')
            ->each(function (Server $server) use (&$written, &$skipped, &$failed, $dryRun, &$seenSources) {
                // F-P-03-07: keys live on the key-source node — a child
                // node resolves through its parent, so writing the
                // child would strand orphan key material the resolver
                // never reads. Normalise first, then dedupe per source.
                $source = ServerKeyResolver::sourceNode($server);
                if (isset($seenSources[$source->id])) {
                    return;
                }
                $seenSources[$source->id] = true;
                if ($source->id !== $server->id) {
                    $this->info("server {$server->id}: takes its key from parent {$source->id}; processing the parent");
                }
                $existing = $source->getAttribute('ss2022_key');
                if (is_string($existing) && $existing !== '') {
                    $skipped++;
                    $this->info("server {$source->id}: already keyed, skipped");
                    return;
                }
                if ($dryRun) {
                    $written++;
                    $this->info("server {$source->id}: [dry-run] would generate stored key and open dual-accept window (stage 1)");
                    return;
                }
                // F-BFA-1: the key and stage 1 land in a single
                // write, so a crash can no longer strand a node at
                // "key written, stage 0" (see ServerKeyResolver).
                if (ServerKeyResolver::ensureStoredKey($source, ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY)) {
                    $written++;
                    $this->info("server {$source->id}: stored key generated, dual-accept window opened (stage 1)");
                } else {
                    // F-P-03-08: the already-keyed case was handled
                    // above, so a false here is a genuine write failure
                    // and must not be reported as an idempotent skip.
                    $failed++;
                    $this->error("server {$source->id}: failed to write stored key");
                }
            });
        if ($dryRun) {
            $this->info("ss2022 backfill dry-run done: {$written} would be written, {$skipped} already keyed; nothing was written");
        } else {
            $this->info("ss2022 backfill done: {$written} written, {$skipped} already keyed, {$failed} failed");
        }
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
