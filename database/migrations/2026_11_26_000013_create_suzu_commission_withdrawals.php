<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SB-MONEY-016: commission withdrawal requests become structured,
 * freezable records. Previously a withdrawal was just a ticket: the
 * amount was never recorded, the commission was never frozen, so the
 * same commission could be requested twice, or transferred into the
 * spendable balance while a payout was pending, and the balance the
 * admin eventually paid against could have changed arbitrarily.
 *
 * One row per request: amount frozen at request time, unique
 * reference quoted on the ticket, explicit status lifecycle
 * (pending -> paid | rejected). The user's spendable commission is
 * commission_balance minus the sum of pending rows; settlement
 * (paid) deducts the frozen amount from commission_balance, and
 * rejection simply releases the freeze.
 *
 * MySQL 5.7 self-check: plain columns + two short indexes — no 5.7
 * concerns. Idempotent guard mirrors the batch-2/3 migrations.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('suzu_commission_withdrawals')) {
            return;
        }
        // F-D-03-03: a withdrawal amount must be strictly positive.
        // unsigned removes the negative range at the type level and the
        // CHECK pins amount_cents > 0 (enforced by SQLite and MySQL
        // 8.0.16+; MySQL 5.7 parses but does not enforce CHECK, where
        // the unsigned type still blocks negative amounts). SQLite
        // cannot add a CHECK by ALTER, so its CREATE carries the
        // constraint inline (same pattern as the LOG-3 workbench
        // migration's SQLite rebuilds).
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE TABLE suzu_commission_withdrawals (
                id integer primary key autoincrement not null,
                user_id integer not null,
                reference varchar not null,
                amount_cents integer not null,
                method varchar not null,
                account varchar not null,
                ticket_id integer,
                status varchar not null default \'pending\',
                created_at integer,
                updated_at integer,
                CHECK (amount_cents > 0)
            )');
            DB::statement('CREATE UNIQUE INDEX suzu_commission_withdrawals_reference_unique ON suzu_commission_withdrawals (reference)');
            DB::statement('CREATE INDEX suzu_commission_withdrawals_user_id_index ON suzu_commission_withdrawals (user_id)');
            DB::statement('CREATE INDEX suzu_commission_withdrawals_status_index ON suzu_commission_withdrawals (status)');
            return;
        }
        Schema::create('suzu_commission_withdrawals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->index();
            $table->string('reference', 64)->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->string('method', 64);
            $table->string('account', 255);
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->bigInteger('created_at')->nullable();
            $table->bigInteger('updated_at')->nullable();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE suzu_commission_withdrawals ADD CONSTRAINT suzu_commission_withdrawals_amount_positive CHECK (amount_cents > 0)');
        }
    }

    public function down(): void
    {
        // Non-destructive rollback with fund gate (approval: 主线 G2 裁决①：资金核对门＋改名归档非破坏化 / A01-8 work order, 2026-12-16).
        $table = 'suzu_commission_withdrawals';
        if (!Schema::hasTable($table)) {
            return;
        }

        $pendingCount = DB::table($table)
            ->where('status', 'pending')
            ->count();
        if ($pendingCount > 0) {
            throw new \RuntimeException(
                "DB22B-004 rollback aborted: {$pendingCount} pending row(s) remain in {$table}; 先结算/驳回全部待处理提现再回滚。"
            );
        }

        $this->archiveTable($table);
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

    /** @return array{0: string, 1: int} archive table name and cycle ordinal */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261126000013';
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
