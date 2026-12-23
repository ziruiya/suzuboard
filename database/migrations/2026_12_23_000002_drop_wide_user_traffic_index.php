<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-16: forward compensation for
 * 2023_12_12_212239_add_index_to_v2_user_table (executed migration,
 * never edited).
 *
 * Defect: that migration added one wide composite index
 * (u, d, expired_at, group_id, banned, transfer_enable) on v2_user.
 * u/d are the high-frequency traffic counters, so every traffic write
 * pays maintenance for a six-column index whose leading columns make
 * the trailing columns practically unusable for lookups.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no data copy; index-only change.
 *    Index drops destroy no row data (README guard section).
 * 2. Assertions before drop: none needed - dropping an index is
 *    reversible and loses no rows; existence is checked first so the
 *    migration is re-runnable.
 * 3. down() backfill: down() re-creates the exact same index, fully
 *    restoring the pre-migration schema.
 * 4. Ownership: down() drops/re-creates only the index this
 *    migration's up() removed/created.
 */
return new class extends Migration
{
    private const TABLE = 'v2_user';
    private const COLUMNS = ['u', 'd', 'expired_at', 'group_id', 'banned', 'transfer_enable'];
    private const INDEX = 'v2_user_u_d_expired_at_group_id_banned_transfer_enable_index';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $names = collect(Schema::getIndexes(self::TABLE))
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->all();

        if (in_array(self::INDEX, $names, true)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $names = collect(Schema::getIndexes(self::TABLE))
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->all();

        if (!in_array(self::INDEX, $names, true)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(self::COLUMNS, self::INDEX);
            });
        }
    }
};
