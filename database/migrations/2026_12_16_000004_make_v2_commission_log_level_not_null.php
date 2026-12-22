<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DB22B-001 (A01-8 structural track): enforce NOT NULL on
 * `v2_commission_log.level` while preserving the existing composite
 * unique index `v2_commission_log_trade_level_unique(trade_no, level)`.
 *
 * Precheck (no backfill, never overwrites existing level values):
 * aborts loudly before altering the column if any row has NULL level,
 * an out-of-range level (outside 0..2), or a duplicate (trade_no, level).
 */
return new class extends Migration {
    private const INDEX_NAME = 'v2_commission_log_trade_level_unique';

    public function up(): void
    {
        if (!Schema::hasTable('v2_commission_log') || !Schema::hasColumn('v2_commission_log', 'level')) {
            return;
        }

        $this->assertValidExistingLevels();

        Schema::table('v2_commission_log', function (Blueprint $table) {
            $table->unsignedTinyInteger('level')->nullable(false)->change();
        });

        if (!$this->hasTradeLevelUnique()) {
            $this->dropMismatchedNamedIndex();
            Schema::table('v2_commission_log', function (Blueprint $table) {
                $table->unique(['trade_no', 'level'], self::INDEX_NAME);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_commission_log') || !Schema::hasColumn('v2_commission_log', 'level')) {
            return;
        }

        Schema::table('v2_commission_log', function (Blueprint $table) {
            // migration-guard: exempt - down() restores v2_commission_log.level to nullable (schema-only, zero row loss) | approval: A01-8 work order (主线 G2 裁决④, 2026-12-16)
            $table->unsignedTinyInteger('level')->nullable()->change();
        });
    }

    private function assertValidExistingLevels(): void
    {
        $nullCount = DB::table('v2_commission_log')
            ->whereNull('level')
            ->count();
        if ($nullCount > 0) {
            throw new \RuntimeException(
                "DB22B-001 aborted: v2_commission_log contains {$nullCount} row(s) with NULL level — resolve before enforcing NOT NULL."
            );
        }

        $outOfRangeCount = DB::table('v2_commission_log')
            ->where(function ($query) {
                $query->where('level', '<', 0)
                    ->orWhere('level', '>', 2);
            })
            ->count();
        if ($outOfRangeCount > 0) {
            throw new \RuntimeException(
                "DB22B-001 aborted: v2_commission_log contains {$outOfRangeCount} row(s) with level outside 0..2 — audit recorded levels before enforcing NOT NULL."
            );
        }

        $duplicates = DB::table('v2_commission_log')
            ->select('trade_no', 'level')
            ->groupBy('trade_no', 'level')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        if ($duplicates->isNotEmpty()) {
            $sample = $duplicates
                ->map(fn ($row) => $row->trade_no . ':' . $row->level)
                ->implode(', ');
            throw new \RuntimeException(
                'DB22B-001 aborted: duplicate (trade_no, level) rows exist in v2_commission_log: '
                . $sample
                . ' — audit historical duplicates before enforcing NOT NULL.'
            );
        }
    }

    private function hasTradeLevelUnique(): bool
    {
        // F-D-04-18: a same-name index only counts when it actually
        // IS the unique constraint over exactly (trade_no, level).
        // A non-unique or wrong-column index carrying this name must
        // not let up() skip creating the real constraint.
        return collect(Schema::getIndexes('v2_commission_log'))
            ->contains(fn ($index) => ($index['name'] ?? null) === self::INDEX_NAME
                && !empty($index['unique'])
                && ($index['columns'] ?? null) === ['trade_no', 'level']);
    }

    /**
     * F-D-04-18: drop a same-name index that does not satisfy the
     * constraint (non-unique or wrong columns) so up() can create
     * the real unique index under the canonical name instead of
     * colliding with the impostor.
     */
    private function dropMismatchedNamedIndex(): void
    {
        foreach (Schema::getIndexes('v2_commission_log') as $index) {
            if (($index['name'] ?? null) !== self::INDEX_NAME) {
                continue;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? null) === ['trade_no', 'level']) {
                return; // genuine constraint - nothing to drop
            }
            $isUnique = !empty($index['unique']);
            Schema::table('v2_commission_log', function (Blueprint $table) use ($isUnique) {
                if ($isUnique) {
                    $table->dropUnique(self::INDEX_NAME);
                } else {
                    $table->dropIndex(self::INDEX_NAME);
                }
            });
            return;
        }
    }
};
