<?php

namespace App\Console\Commands;

use App\Services\Shard\ShardActivationService;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Console\Command;

/**
 * shard:activate — the INV-14 final switch sequence, executable form.
 *
 * Runs ONLY inside a go-live window whose operator has already
 * paused new order acceptance (the --confirm-writes-paused flag is
 * the recorded attestation of that window step; the command refuses
 * to run without it). Sequence (contract section 3 stage rules /
 * INV-14):
 *
 *   1. final catch-up: shard:backfill re-run (idempotent by design;
 *      never overwrites an existing attribution) reconciles every
 *      compatibility-phase business change into the attribution
 *      tables;
 *   2. gate: illegal attribution combinations (inspect classes
 *      A/C/F/G) must read zero;
 *   3. write: activation state = activated, and the three switches
 *      set to 1 (autosign, boundary, move) - the design 5.3
 *      activated-phase semantics;
 *   4. live read-back of all four values, printed for the window
 *      record; the operator then resumes writes and runs the
 *      post-activation acceptance pulls.
 *
 * The command refuses to run twice: the activation transition is
 * one-way (design 3.6), and a rollback afterwards is a code
 * rollback under activated semantics, not a re-run of this command.
 */
class ShardActivate extends Command
{
    protected $signature = 'shard:activate
        {--line-ids-file= : Backfill line-id file (the pre-migration 429 pull set), as for shard:backfill}
        {--actor= : Operator identity recorded in the audit log}
        {--confirm-writes-paused : Attest that new order acceptance is paused for the switch window}';

    protected $description = 'Shard B5: INV-14 activation sequence (catch-up, gate, state + switches, read-back)';

    public function handle(ShardActivationService $activation, ShardPhaseService $phase): int
    {
        // F-P-02-34: the activation is one-way and its audit rows are
        // only as trustworthy as the actor string. Require an explicit
        // operator identity in a strict format instead of defaulting
        // to 'console' or accepting arbitrary strings (same standard
        // as pool:breaker-release's explicit --admin).
        $actor = (string) ($this->option('actor') ?: '');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,63}$/', $actor) !== 1) {
            $this->error('REFUSED: --actor=<operator> is required and must match [A-Za-z0-9][A-Za-z0-9_.:@-]{0,63} (no default, no free-form names).');
            return self::FAILURE;
        }
        if (!$this->option('confirm-writes-paused')) {
            $this->error('REFUSED: the INV-14 sequence starts from paused writes; re-run with --confirm-writes-paused once the window has paused new order acceptance.');
            return self::FAILURE;
        }
        if ($activation->isActivated()) {
            $this->error('REFUSED: already activated (one-way transition, design 3.6).');
            return self::FAILURE;
        }
        $lineFile = (string) ($this->option('line-ids-file') ?: '');
        if ($lineFile === '') {
            $this->error('REFUSED: --line-ids-file is required (same input as shard:backfill).');
            return self::FAILURE;
        }

        $this->info('== step 1: final catch-up backfill');
        // F-P-02-36 impact chain: shard:backfill now requires an explicit
        // --actor and --force/confirmation for non-dry-run writes. This
        // command has already taken the operator's --actor and the
        // --confirm-writes-paused attestation above, so it forwards both
        // to the internal catch-up call instead of failing the gate.
        $code = $this->call('shard:backfill', ['--line-ids-file' => $lineFile, '--actor' => $actor, '--force' => true]);
        if ($code !== self::SUCCESS) {
            $this->error('ABORT: catch-up backfill failed; activation state untouched.');
            return self::FAILURE;
        }

        $this->info('== step 2: illegal-attribution gate (inspect A/C/F/G)');
        $counts = $activation->illegalAttributionCounts();
        foreach ($counts as $class => $n) {
            $this->info("  class {$class} = {$n}");
        }
        if (array_sum($counts) !== 0) {
            $this->error('ABORT: illegal attributions remain after catch-up; activation state untouched.');
            return self::FAILURE;
        }

        $this->info('== step 3: write activation state + three switches');
        // FIX-P11 (F-P-02-27): the four writes are one atomic step. A
        // failure halfway used to leave a half-activated state that the
        // one-way guard then refused to re-run; inside a transaction a
        // failed step 3 rolls back completely and the command stays
        // retryable.
        //
        // F-P-02-35: the step-2 gate count and the step-3 writes are
        // now one atomic unit: the gate is re-counted INSIDE the same
        // transaction, immediately before the writes, and any illegal
        // attribution aborts the transaction. An attribution created
        // between the step-2 printout and the write can no longer slip
        // past the gate into the activated state. (The step-1 catch-up
        // stays outside: it is a separate idempotent command whose own
        // writes are never-overwrite by design.)
        // R4 (P11, DB-05/088 verdict): a step-3 crash must surface AS
        // a crash — the transaction still rolls every write back, but
        // the exception propagates instead of being folded into a
        // graceful FAILURE return that a caller could mistake for a
        // clean, retryable refusal. (Steps 1-2 keep their graceful
        // ABORT returns: those are refusals, not crashes.)
        \Illuminate\Support\Facades\DB::transaction(function () use ($activation, $phase, $actor) {
            $recount = $activation->illegalAttributionCounts();
            if (array_sum($recount) !== 0) {
                throw new \RuntimeException('gate re-check found illegal attributions: ' . json_encode($recount));
            }
            $activation->markActivated($actor);
            $phase->setAutosignEnabled(true, $actor);
            $phase->setBoundaryEnabled(true, $actor);
            $phase->setMoveEnabled(true, $actor);
        });

        $this->info('== step 4: live read-back');
        $this->info('  shard_activation_state = ' . $phase->activationState());
        $this->info('  shard_autosign_enabled = ' . ($phase->autosignEnabled() ? '1' : '0'));
        $this->info('  shard_boundary_enabled = ' . ($phase->boundaryEnabled() ? '1' : '0'));
        $this->info('  shard_move_enabled     = ' . ($phase->moveEnabled() ? '1' : '0'));
        $ok = $phase->isActivated() && $phase->autosignEnabled()
            && $phase->boundaryEnabled() && $phase->moveEnabled();
        $this->info($ok
            ? 'ACTIVATED: resume writes and run the post-activation acceptance pulls.'
            : 'WARNING: read-back does not show the full activated state; investigate before resuming writes.');
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
