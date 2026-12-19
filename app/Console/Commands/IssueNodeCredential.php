<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\NodeCredentialService;
use Illuminate\Console\Command;

/**
 * D-P1-01 rollout tool: issue or rotate a per-node credential.
 * Prints the plaintext exactly once; only its sha256 hash is stored.
 */
class IssueNodeCredential extends Command
{
    protected $signature = 'node:credential {server : Node id or code} {--rotate : Rotate an existing credential (24h grace for the previous one)}';

    protected $description = 'Issue or rotate the per-node agent credential (D-P1-01)';

    public function handle(): int
    {
        $node = Server::query()
            ->where('code', $this->argument('server'))
            ->orWhere('id', $this->argument('server'))
            ->first();
        if (!$node) {
            $this->error('Node not found');
            return self::FAILURE;
        }
        if (!empty($node->node_token_hash) && !$this->option('rotate')) {
            $this->error('Node already has a credential; use --rotate to replace it');
            return self::FAILURE;
        }
        $plain = NodeCredentialService::issue($node);
        $this->line("node_id={$node->id}");
        $this->line("credential={$plain}");
        $this->warn('Store this credential in the node agent config now; it is not recoverable.');
        return self::SUCCESS;
    }
}
