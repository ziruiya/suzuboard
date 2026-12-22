<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M13-M22-001 + M13-M22-002: spendable balance ledger (`suzu_balance_logs`).
 *
 * Scope & historical boundary:
 * - Only `v2_user.balance` is recorded here (`v2_user.commission_balance` stays
 *   in the `v2_commission_log` / `suzu_commission_withdrawals` domain).
 * - Pre-launch balance history cannot be reconstructed (上线前历史不可重构);
 *   every existing user receives one `opening_snapshot` row with
 *   `delta = balance_after = balance` so the ledger is self-consistent from the
 *   opening snapshot onward (流水自期初行起自洽).
 */
return new class extends Migration
{
    public function up(): void
    {
        $created = false;
        if (!Schema::hasTable('suzu_balance_logs')) {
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
            $created = true;
        }

        // F-D-04-16: the backfill is NOT gated on $created. If the
        // table already exists (a previous run created it but the
        // backfill was interrupted, or it was pre-created manually),
        // the missing opening_snapshot rows must still be written -
        // the unique idempotency_key + insertOrIgnore below make
        // re-running safe for users who already have their row.
        // ($created is retained only as creation bookkeeping.)
        //
        // F-D-04-17: the whole backfill runs inside ONE transaction,
        // so every chunk reads the same consistent snapshot of
        // v2_user.balance instead of each chunk observing a different
        // moment while live balance writes interleave with the
        // migration. On InnoDB (REPEATABLE READ) all chunk SELECTs
        // share the transaction's read view; on SQLite the write
        // transaction serialises concurrent writers.
        if (Schema::hasTable('v2_user')) {
            $now = time();
            DB::transaction(function () use ($now): void {
            DB::table('v2_user')
                ->select(['id', 'balance'])
                ->orderBy('id')
                ->chunkById(500, function ($users) use ($now): void {
                    $rows = [];
                    foreach ($users as $user) {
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
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback: archive ledger table by rename instead of
        // dropping rows, and rename secondary indexes so a subsequent up() can
        // recreate `suzu_balance_logs` cleanly.
        $this->archiveTable('suzu_balance_logs');
    }

    private function archiveTable(string $table): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        [$archive, $ordinal] = $this->archiveNameFor($table);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] ?? false) || empty($index['name'])) {
                continue;
            }
            $from = $index['name'];
            Schema::table($table, function (Blueprint $blueprint) use ($from, $ordinal) {
                $blueprint->renameIndex($from, $from . '_arc' . $ordinal);
            });
        }

        Schema::rename($table, $archive);
    }

    /** @return array{0: string, 1: int} */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261216000003';
        if (!Schema::hasTable($base)) {
            return [$base, 1];
        }
        for ($ordinal = 2; ; $ordinal++) {
            if (!Schema::hasTable($base . '_' . $ordinal)) {
                return [$base . '_' . $ordinal, $ordinal];
            }
        }
    }
};
