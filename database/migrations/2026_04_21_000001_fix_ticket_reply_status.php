<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R2-P2-003 (F-D-02-33 / F-D-02-34): the original up() swapped
     * reply_status 0<->1 with a bare UPDATE outside any transaction and
     * then changed the column default as a separate step. If the run died
     * between the swap and the default change (or was simply re-run), the
     * swap ran a second time and silently flipped every ticket back to
     * the old semantics.
     *
     * Now: the pre-swap value of every affected ticket is snapshotted
     * first, the swap only ever touches snapshotted rows, and the
     * presence of the snapshot makes the swap idempotent — a re-run sees
     * the snapshot and skips it. Tickets created after the snapshot are
     * never swapped (they are born under whichever default is in force
     * and are not part of the legacy population). down() restores the
     * exact snapshotted values instead of swapping a second time.
     * The swap and the snapshot run in one transaction; the default
     * change is DDL (implicit commit on MySQL) and stays a separate final
     * step, but because the swap is snapshot-scoped and idempotent, a
     * failure at that step can now be re-run safely.
     */
    private const BACKUP_TABLE = 'migration_backup_2026_04_21_ticket_reply_status';

    public function up(): void
    {
        // Add last_reply_user_id column if not exists
        if (!Schema::hasColumn('v2_ticket', 'last_reply_user_id')) {
            Schema::table('v2_ticket', function (Blueprint $table) {
                $table->integer('last_reply_user_id')->nullable()->after('reply_status');
            });
        }

        // The CREATE is DDL and must stay outside the transaction (MySQL
        // implicit-commits DDL, which would break the transaction commit);
        // only the data steps — snapshot + swap — are transactional.
        if (!Schema::hasTable(self::BACKUP_TABLE)) {
            Schema::create(self::BACKUP_TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('ticket_id')->primary();
                $table->integer('reply_status');
            });

            DB::transaction(function () {
                DB::table('v2_ticket')
                    ->select('id', 'reply_status')
                    ->whereIn('reply_status', [0, 1])
                    ->orderBy('id')
                    ->chunkById(500, function ($tickets) {
                        foreach ($tickets as $ticket) {
                            DB::table(self::BACKUP_TABLE)->insert([
                                'ticket_id' => $ticket->id,
                                'reply_status' => $ticket->reply_status,
                            ]);
                        }
                    });

                // Fix reply_status semantics: swap 0 and 1, snapshot rows only
                // Old: 0=admin replied, 1=user replied (inverted)
                // New: 0=待回复(waiting), 1=已回复(replied) — matches frontend expectations
                DB::statement(
                    'UPDATE v2_ticket SET reply_status = CASE WHEN reply_status = 0 THEN 1 WHEN reply_status = 1 THEN 0 END '
                    . 'WHERE id IN (SELECT ticket_id FROM ' . self::BACKUP_TABLE . ')'
                );
            });
        }

        // Fix default: new tickets should be "待回复" (0), not "已回复" (1)
        Schema::table('v2_ticket', function (Blueprint $table) {
            $table->integer('reply_status')->default(0)->comment('0:待回复 1:已回复')->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::BACKUP_TABLE)) {
            throw new RuntimeException(
                'Cannot roll back the reply_status fix: its pre-swap snapshot table is missing (the migration ran before the R2-P2-003 fix, or the snapshot was removed). Swapping again would corrupt ticket states; restore from a database backup instead.'
            );
        }

        DB::transaction(function () {
            DB::table(self::BACKUP_TABLE)->orderBy('ticket_id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('v2_ticket')
                        ->where('id', $row->ticket_id)
                        ->update(['reply_status' => $row->reply_status]);
                }
            }, 'ticket_id');
        });

        Schema::table('v2_ticket', function (Blueprint $table) {
            // Old semantics restored with the data above: 0=admin replied, 1=user replied.
            $table->integer('reply_status')->default(1)->comment('0:管理员已回复 1:用户已回复 (legacy semantics)')->change();
        });

        // migration-guard: exempt - down() drops the snapshot table created by this migration's up() after every snapshotted ticket has been restored from it | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
        Schema::dropIfExists(self::BACKUP_TABLE);

        // Note: last_reply_user_id column is intentionally kept to avoid dropping
        // a column that may have existed before this migration.
    }
};
