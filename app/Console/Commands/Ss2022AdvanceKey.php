<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use Illuminate\Console\Command;

/**
 * BF A-route transition tool: advance one node's SS2022 key
 * transition by exactly one stage.
 *
 *   1 -> 2: the subscription password and the projection's
 *     server_key start resolving to the stored random key. The
 *     legacy key stays in server_keys, so clients that have not
 *     refreshed their subscription keep working. Only advance once
 *     the node's agent is verified to dual-accept (runbook gate).
 *   2 -> 3: the legacy key is retired for this node; only the
 *     stored key is advertised or issued. Only advance after the
 *     dual-accept window has covered at least one full
 *     subscription-refresh cycle (runbook gate).
 *
 * F-BFA-2: the 1 -> 2 flip additionally requires the explicit
 * --confirm-dual-verified flag, attesting that runbook step 2
 * (real-client dual-connect verification) passed for this node.
 * Without the flag the command refuses and changes nothing. The
 * 2 -> 3 close needs no flag: it retires no key material that a
 * client could still be using beyond the accepted list.
 *
 * The stage lives on the key-source node: passing a child node
 * advances its parent, and the command says so. Skipping a stage,
 * going backwards, or advancing a node without a stored key is
 * refused — backwards moves are ss2022:rollback-key's job.
 */
class Ss2022AdvanceKey extends Command
{
    protected $signature = 'ss2022:advance-key {server : server id} {--to= : target stage (current stage + 1)} {--confirm-dual-verified : required for 1->2: attest that runbook step 2 (real-client dual-connect verification: legacy password and stored-key password both connect) has passed for this node}';

    protected $description = 'BF A-route: advance a node\'s SS2022 key transition by one stage (1->2 subscription flip, 2->3 legacy retirement)';

    public function handle(): int
    {
        $server = Server::find((int) $this->argument('server'));
        if (!$server) {
            $this->error('server not found');
            return self::FAILURE;
        }
        if ($server->type !== Server::TYPE_SHADOWSOCKS) {
            $this->error("server {$server->id} is not a shadowsocks node");
            return self::FAILURE;
        }

        $source = ServerKeyResolver::sourceNode($server);
        if ($source->id !== $server->id) {
            $this->info("server {$server->id} takes its key from parent {$source->id}; advancing the parent");
        }

        if (empty($source->getAttribute('ss2022_key'))) {
            $this->error("server {$source->id} carries no stored key; run ss2022:backfill-keys first");
            return self::FAILURE;
        }

        $current = ServerKeyResolver::stage($source);
        $target = $this->option('to') !== null ? (int) $this->option('to') : $current + 1;
        $allowed = [
            ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY => ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED,
            ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED => ServerKeyResolver::STAGE_CLOSED,
        ];
        if (($allowed[$current] ?? null) !== $target) {
            $this->error("cannot advance server {$source->id} from stage {$current} to stage {$target}; stages move one step at a time (1->2, then 2->3) and only inside the dual-accept window");
            return self::FAILURE;
        }

        if ($current === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY
            && $target === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED
            && !$this->option('confirm-dual-verified')) {
            $this->error("server {$source->id}: refusing to advance 1->2 without --confirm-dual-verified; first complete rolling-runbook step 2 (real-client dual-connect verification: the legacy password AND the stored-key password must both connect), then re-run with --confirm-dual-verified");
            return self::FAILURE;
        }

        $source->forceFill(['ss2022_key_stage' => $target])->saveQuietly();
        if ($target === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED) {
            $this->info("server {$source->id}: stage 2 — subscription now issues the stored key; the legacy key remains accepted during the refresh window");
        } else {
            $this->info("server {$source->id}: stage 3 — transition closed; only the stored key is accepted and issued");
        }
        return self::SUCCESS;
    }
}
