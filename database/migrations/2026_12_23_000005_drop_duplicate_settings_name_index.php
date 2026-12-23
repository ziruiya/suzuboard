<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-32: forward compensation for
 * 2025_06_21_000001_optimize_v2_settings_table (executed migration,
 * never edited).
 *
 * Defect: that migration added a plain index idx_setting_name on
 * v2_settings.name, but name has carried a UNIQUE index since the
 * table was created (2023_08_14). A plain index on the same single
 * column adds write amplification and no read capability the unique
 * index does not already provide.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no data copy; index-only change.
 * 2. Assertions before drop: index drops destroy no row data;
 *    existence is checked first so the migration is re-runnable.
 *    The unique index on name is NOT touched.
 * 3. down() backfill: down() re-creates idx_setting_name, restoring
 *    the pre-migration schema exactly.
 * 4. Ownership: down() only re-creates what up() dropped here.
 */
return new class extends Migration
{
    private const TABLE = 'v2_settings';
    private const INDEX = 'idx_setting_name';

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
                $table->index('name', self::INDEX);
            });
        }
    }
};
