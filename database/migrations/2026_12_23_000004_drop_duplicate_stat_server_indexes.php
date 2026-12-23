<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-31: forward compensation for
 * 2025_01_15_000002_add_stat_performance_indexes (executed migration,
 * never edited).
 *
 * Defect: that migration added default-named single-column indexes on
 * v2_stat_server.server_id and v2_stat_server.record_at, but the
 * create-table migration (2023_03_19) already indexes both columns
 * (explicitly named 'server_id' / 'record_at') and the table also has
 * the composite unique key (server_id, server_type, record_at). The
 * two 2025_01_15 indexes are pure duplicates: write amplification
 * with zero read benefit. Only those two duplicates are dropped;
 * every other index added by 2025_01_15 (u, d, and the other tables)
 * was not flagged and is left untouched.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no data copy; index-only change.
 * 2. Assertions before drop: index drops destroy no row data;
 *    existence is checked first so the migration is re-runnable.
 * 3. down() backfill: down() re-creates the two dropped indexes
 *    under their original default names, restoring the prior schema.
 * 4. Ownership: down() only re-creates what up() dropped here.
 */
return new class extends Migration
{
    private const TABLE = 'v2_stat_server';
    private const DUPLICATES = [
        'v2_stat_server_server_id_index' => 'server_id',
        'v2_stat_server_record_at_index' => 'record_at',
    ];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $names = collect(Schema::getIndexes(self::TABLE))
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->all();

        foreach (self::DUPLICATES as $name => $column) {
            if (in_array($name, $names, true)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($name) {
                    $table->dropIndex($name);
                });
            }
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

        foreach (self::DUPLICATES as $name => $column) {
            if (!in_array($name, $names, true)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column) {
                    $table->index($column);
                });
            }
        }
    }
};
