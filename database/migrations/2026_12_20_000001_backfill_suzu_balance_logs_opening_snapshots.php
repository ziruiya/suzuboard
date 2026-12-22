<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-P7 / F-D-04-44: compensation migration for the opening-snapshot
 * backfill in 2026_12_16_000003_create_suzu_balance_logs_table.
 *
 * Defect being compensated (original migration is historical and MUST NOT
 * be edited): its up() only ran the opening_snapshot backfill when the
 * table had been created by that very run ($created flag). If table
 * creation succeeded but the chunked backfill failed midway, the
 * migration was never recorded, and on re-run Schema::hasTable() was
 * true, $created stayed false, the backfill was skipped entirely and
 * the migration was recorded as successful - the missing opening rows
 * were lost permanently.
 *
 * This migration therefore runs the backfill UNCONDITIONALLY (whenever
 * both tables exist), relying on the same idempotency design as the
 * original: one row per user with
 * idempotency_key = 'opening_snapshot:user:{id}' protected by the
 * unique index suzu_balance_logs_idempotency_uq, inserted with
 * insertOrIgnore semantics. Users who already have their opening row
 * are skipped by the database; users whose row is missing get exactly
 * one. Running this migration any number of times is a no-op after the
 * first successful run.
 *
 * Copy field reconciliation (checklist Q1):
 *   v2_user.id      -> suzu_balance_logs.user_id
 *   v2_user.balance -> suzu_balance_logs.delta AND balance_after
 *                      (opening snapshot semantics, identical to the
 *                      original migration: delta = balance_after =
 *                      balance at snapshot time)
 *   (constant)      -> source_type = 'opening_snapshot'
 *   (derived)       -> source_ref = 'v2_user:{id}'
 *   (derived)       -> idempotency_key = 'opening_snapshot:user:{id}'
 *   (now)           -> created_at = time()
 * No source column is dropped; nothing is deleted or overwritten.
 *
 * KNOWN LIMITATION (stated, not hidden): for a user whose opening row
 * is missing, `balance` is read at compensation time. If the user's
 * balance changed between the original migration and this one, the
 * snapshot captures the current balance, not the historical one - the
 * historical value is unrecoverable from the ledger itself. The row
 * still restores ledger self-consistency from the snapshot onward,
 * which is the invariant the original migration promised.
 *
 * F-D-04-43: that limitation used to hide a worse defect - for a user
 * who already had post-launch ledger rows but no opening row, adding
 * an opening row with delta = current full balance makes the ledger's
 * delta-sum double-count (the existing rows already sum towards that
 * same balance). up() therefore now SKIPS any user who already has
 * ANY suzu_balance_logs row: such a ledger has already started and
 * cannot be re-based by appending a synthetic opening row; repairing
 * it needs a case-by-case reconciliation, not this backfill. Only
 * users with a completely empty ledger (the original defect's actual
 * victims: table created, backfill never ran) receive an opening row,
 * for whom delta = balance_after = balance is exactly consistent.
 * Skipped user ids are logged so the residual set is auditable.
 *
 * down(): IRREVERSIBLE BY DESIGN, explicitly. Compensation rows are
 * indistinguishable from rows inserted by the original migration (same
 * idempotency_key by design - a different key would create duplicate
 * opening rows). Deleting 'opening_snapshot' rows in down() would
 * destroy rows the original migration legitimately created and break
 * ledger self-consistency, so down() is a documented no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_balance_logs')) {
            // Defensive: the original migration may never have run at
            // all. Recreate the table with the identical schema so the
            // backfill below has its target; the original migration's
            // own hasTable guard keeps a later run of it safe.
            Schema::create('suzu_balance_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->bigInteger('delta');
                $table->bigInteger('balance_after');
                $table->string('source_type', 64);
                $table->string('source_ref', 191)->nullable();
                $table->string('idempotency_key', 191)->nullable();
                $table->bigInteger('created_at');

                $table->index(['user_id', 'id'], 'suzu_balance_logs_user_id_idx');
                $table->unique('idempotency_key', 'suzu_balance_logs_idempotency_uq');
            });
        }

        if (!Schema::hasTable('v2_user')) {
            return;
        }

        // Backfill for users with an EMPTY ledger only - this is the
        // whole point of the compensation. No $created-style gate.
        // F-D-04-43: users who already have any ledger row are
        // skipped (see header) so their delta-sum is never
        // double-counted by a synthetic opening row.
        $now = time();
        $skippedUserIds = [];
        DB::table('v2_user')
            ->select(['id', 'balance'])
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($now, &$skippedUserIds): void {
                $chunkIds = $users->map(fn ($user) => (int) $user->id)->all();
                $usersWithLedgerRows = DB::table('suzu_balance_logs')
                    ->whereIn('user_id', $chunkIds)
                    ->distinct()
                    ->pluck('user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $rows = [];
                foreach ($users as $user) {
                    if (in_array((int) $user->id, $usersWithLedgerRows, true)) {
                        $skippedUserIds[] = (int) $user->id;
                        continue;
                    }
                    $bal = (int) ($user->balance ?? 0);
                    $rows[] = [
                        'user_id' => (int) $user->id,
                        'delta' => $bal,
                        'balance_after' => $bal,
                        'source_type' => 'opening_snapshot',
                        'source_ref' => 'v2_user:' . (int) $user->id,
                        'idempotency_key' => 'opening_snapshot:user:' . (int) $user->id,
                        'created_at' => $now,
                    ];
                }
                if ($rows !== []) {
                    DB::table('suzu_balance_logs')->insertOrIgnore($rows);
                }
            }, 'id');
        if ($skippedUserIds !== []) {
            \Illuminate\Support\Facades\Log::warning(
                'F-D-04-43 opening-snapshot backfill skipped users who already have suzu_balance_logs rows; '
                . 'appending a synthetic opening row would double-count their ledger delta-sum. '
                . 'These users need case-by-case reconciliation.',
                ['skipped_user_ids' => $skippedUserIds]
            );
        }
    }

    public function down(): void
    {
        // Documented no-op - see the header: this compensation is
        // irreversible by design because its rows share the original
        // migration's idempotency keys and cannot be told apart from
        // rows the original migration inserted itself. Removing opening
        // snapshots would corrupt the ledger; a forward migration is
        // the only safe correction path.
    }
};
