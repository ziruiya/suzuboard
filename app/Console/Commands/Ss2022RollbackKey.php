<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use Illuminate\Console\Command;

/**
 * D-P1-02 / BF A-route per-node rollback lever: clear a node's
 * stored random server key and reset its transition stage, so it
 * reverts to the legacy timestamp derivation at any stage.
 *
 * Because the agent projection and the subscription password both
 * resolve through ServerKeyResolver, clearing the stored key
 * reverts both outputs together — there is no half-flipped state.
 * The stage lives on the key-source node: passing a child node
 * rolls back its parent, and the command says so.
 *
 * This command exists for the transition window only; it becomes
 * useless (and must be removed) at closeout, when the legacy
 * derivation itself is deleted.
 */
class Ss2022RollbackKey extends Command
{
    protected $signature = 'ss2022:rollback-key {server : server id}';

    protected $description = 'D-P1-02: clear a node\'s stored SS2022 key and reset its transition stage, reverting it to the legacy derivation';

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
            $this->info("server {$server->id} takes its key from parent {$source->id}; rolling back the parent");
        }

        if (empty($source->getAttribute('ss2022_key'))
            && ServerKeyResolver::stage($source) === ServerKeyResolver::STAGE_UNSTAGED) {
            $this->warn("server {$source->id} carries no stored key; nothing to roll back");
            return self::SUCCESS;
        }
        $source->forceFill([
            'ss2022_key' => null,
            'ss2022_key_stage' => ServerKeyResolver::STAGE_UNSTAGED,
        ])->saveQuietly();
        $this->warn("server {$source->id}: stored key cleared and stage reset; node now resolves via the legacy derivation");
        return self::SUCCESS;
    }
}
