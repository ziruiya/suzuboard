<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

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
    protected $signature = 'ss2022:rollback-key {server : server id} {--confirm-clear-stored-key : required (F-P-03-09): attest you intend to clear the stored random key and revert this node to the legacy derivation}';

    protected $description = 'D-P1-02: clear a node\'s stored SS2022 key and reset its transition stage, reverting it to the legacy derivation';

    public function handle(): int
    {
        // F-P-03-10: transition-window expiry self-check. This lever only
        // exists while the legacy derivation is still accepted; once the
        // deployment window closes the transition (ss2022.accept_legacy_key
        // off), rolling back would strand the node on a derivation that is
        // no longer issued or accepted, so the command disables itself.
        if (!(bool) config('ss2022.accept_legacy_key', true)) {
            $this->error('ss2022 transition window is closed (ss2022.accept_legacy_key is off); this rollback tool is expired and must be removed at closeout — refusing to run');
            return self::FAILURE;
        }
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
        // F-P-03-09 guard: clearing the stored random key is
        // destructive, so it needs an explicit confirmation flag -
        // the same pattern Ss2022AdvanceKey uses for its 1->2 flip.
        // Before anything is cleared, show and log a fingerprint of
        // the key that would be cleared (never the key itself): the
        // log line is the pre-clear backup/audit record.
        $stage = ServerKeyResolver::stage($source);
        $fingerprint = substr(hash('sha256', (string) $source->getAttribute('ss2022_key')), 0, 12);
        if (!$this->option('confirm-clear-stored-key')) {
            $this->error("server {$source->id}: refusing to clear the stored key without --confirm-clear-stored-key; would clear stored key fingerprint sha256:{$fingerprint} at stage {$stage} and reset the stage. Nothing was changed. Re-run with --confirm-clear-stored-key to proceed.");
            return self::FAILURE;
        }
        Log::warning('ss2022:rollback-key clearing stored key (pre-clear fingerprint record)', [
            'server_id' => $source->id,
            'stage' => $stage,
            'stored_key_fingerprint' => 'sha256:' . $fingerprint,
        ]);
        $this->warn("server {$source->id}: clearing stored key fingerprint sha256:{$fingerprint} (stage {$stage})");
        $source->forceFill([
            'ss2022_key' => null,
            'ss2022_key_stage' => ServerKeyResolver::STAGE_UNSTAGED,
        ])->saveQuietly();
        $this->warn("server {$source->id}: stored key cleared (was sha256:{$fingerprint}) and stage reset; node now resolves via the legacy derivation");
        return self::SUCCESS;
    }
}
