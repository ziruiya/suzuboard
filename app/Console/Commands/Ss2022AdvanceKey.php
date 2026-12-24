<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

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
 * Without the flag the command refuses and changes nothing.
 *
 * F-P-03-05: the 2 -> 3 close DOES retire key material — the legacy
 * key stops being accepted, so any client that has not refreshed
 * its subscription since stage 2 is cut off. It therefore requires
 * its own explicit attestation, --confirm-refresh-cycle-elapsed,
 * asserting the checkable precondition the runbook gate names: the
 * dual-accept window has covered at least one full subscription-
 * refresh cycle, and the node has actually spent time in stage 2
 * (its stage-2 entry timestamp, recorded on the 1 -> 2 flip, must
 * be at least one refresh cycle — 24h — in the past). Without the
 * flag, or with a too-young stage 2, the command refuses and
 * changes nothing.
 *
 * The stage lives on the key-source node: passing a child node
 * advances its parent, and the command says so. Skipping a stage,
 * going backwards, or advancing a node without a stored key is
 * refused — backwards moves are ss2022:rollback-key's job.
 */
class Ss2022AdvanceKey extends Command
{
    /** Minimum verifiable dwell in stage 2 before 2->3 may close: one full subscription-refresh cycle. */
    private const MIN_STAGE2_DWELL_SECONDS = 86400;

    protected $signature = 'ss2022:advance-key {server : server id} {--to= : target stage (current stage + 1)} {--confirm-dual-verified : required for 1->2: attest that runbook step 2 (real-client dual-connect verification: legacy password and stored-key password both connect) has passed for this node} {--confirm-refresh-cycle-elapsed : required for 2->3: attest that the dual-accept window has covered at least one full subscription-refresh cycle for this node}';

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

        if ($current === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED
            && $target === ServerKeyResolver::STAGE_CLOSED) {
            if (!$this->option('confirm-refresh-cycle-elapsed')) {
                $this->error("server {$source->id}: refusing to advance 2->3 without --confirm-refresh-cycle-elapsed; retiring the legacy key cuts off every client that has not refreshed since stage 2 — first let the dual-accept window cover at least one full subscription-refresh cycle, then re-run with --confirm-refresh-cycle-elapsed");
                return self::FAILURE;
            }
            $stage2Since = (int) ($source->getAttribute('ss2022_stage2_at') ?? 0);
            if ($stage2Since <= 0 || time() - $stage2Since < self::MIN_STAGE2_DWELL_SECONDS) {
                $this->error("server {$source->id}: refusing to advance 2->3; the node has not verifiably spent a full subscription-refresh cycle (24h) in stage 2" . ($stage2Since > 0 ? ' (stage 2 entered ' . (time() - $stage2Since) . 's ago)' : ' (no stage-2 entry timestamp recorded)'));
                return self::FAILURE;
            }
        }

        $update = ['ss2022_key_stage' => $target];
        if ($target === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED) {
            $update['ss2022_stage2_at'] = time();
        }
        // F-P-03-06: conditional update on the stage read above — a
        // concurrent run that already moved the stage makes this write
        // affect 0 rows instead of silently overwriting its decision.
        $updated = $source->newQuery()
            ->where('id', $source->id)
            ->where('ss2022_key_stage', $source->getAttribute('ss2022_key_stage'))
            ->update($update);
        if ($updated !== 1) {
            $this->error("server {$source->id}: stage changed concurrently (expected {$current}); refusing to overwrite, re-run to re-read the current stage");
            return self::FAILURE;
        }
        $source->forceFill($update);
        Log::info('ss2022.advance_key', [
            'server_id' => (int) $source->id,
            'from_stage' => $current,
            'to_stage' => $target,
        ]);
        if ($target === ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED) {
            $this->info("server {$source->id}: stage 2 — subscription now issues the stored key; the legacy key remains accepted during the refresh window");
        } else {
            $this->info("server {$source->id}: stage 3 — transition closed; only the stored key is accepted and issued");
        }
        return self::SUCCESS;
    }
}
