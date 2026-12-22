<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\NodeCredentialService;
use Illuminate\Console\Command;

/**
 * D-P1-01 rollout tool: issue or rotate a per-node credential.
 * The plaintext is written exactly once to a 0600 file (never to
 * stdout, F-P-01-36); only its sha256 hash is stored server-side.
 */
class IssueNodeCredential extends Command
{
    protected $signature = 'node:credential {server : Node id or code} {--rotate : Rotate an existing credential (24h grace for the previous one)} {--out= : Write the one-time credential file to this path instead of storage/app/node-credentials/}';

    protected $description = 'Issue or rotate the per-node agent credential (D-P1-01)';

    public function handle(): int
    {
        // F-P-01-35: an exact code match takes priority over the id
        // interpretation. The previous orWhere()->first() with no
        // ordering could select the WRONG node when one node's code
        // happened to equal another node's id, issuing a credential
        // for a node the operator never named.
        $node = Server::query()->where('code', $this->argument('server'))->first();
        if (!$node && ctype_digit((string) $this->argument('server'))) {
            $node = Server::query()->where('id', (int) $this->argument('server'))->first();
        }
        if (!$node) {
            $this->error('Node not found');
            return self::FAILURE;
        }
        if (!empty($node->node_token_hash) && !$this->option('rotate')) {
            $this->error('Node already has a credential; use --rotate to replace it');
            return self::FAILURE;
        }
        $plain = NodeCredentialService::issue($node);
        // F-P-01-36: do NOT print the plaintext to stdout — console
        // output is captured by schedulers and log pipelines, leaving
        // plaintext copies that defeat the hash-only storage design.
        // Write it once to a 0600 file and print only the path plus
        // the sha256 fingerprint (same value class as the stored hash).
        $path = $this->option('out')
            ?: storage_path('app/node-credentials/node-' . $node->id . '-' . now()->format('YmdHis') . '.txt');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            $this->error('Cannot create credential directory: ' . $dir);
            return self::FAILURE;
        }
        $fh = fopen($path, 'xb');
        if ($fh === false || fwrite($fh, $plain) !== strlen($plain) || !fclose($fh)) {
            $this->error('Cannot write credential file: ' . $path);
            return self::FAILURE;
        }
        chmod($path, 0600);
        $this->line("node_id={$node->id}");
        $this->line("credential_file={$path}");
        $this->line('credential_sha256=' . hash('sha256', $plain));
        $this->warn('Credential is in the file above (0600) and nowhere on stdout; move it into the node agent config now and delete the file — it is not recoverable.');
        return self::SUCCESS;
    }
}
