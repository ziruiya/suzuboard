<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P2-060 / F-P-22-22: browse_dests dictionary key becomes (dest, kind).
 *
 * The original table (2026_12_11_000001) carries UNIQUE(dest) only, while
 * BrowseLogIngest::apply() keyed its cache and lookup by dest alone: the
 * same dest string under the other kind merged facts into whichever
 * dictionary row came first, irreversibly. The ingest lookup is now
 * (dest, kind); the schema must allow one dictionary row per (dest, kind)
 * pair or the second kind could never be stored.
 *
 * The unique index keeps its original name (browse_dests_dest_unique)
 * with wider columns, so the archive-by-rename rollback of the original
 * migration renames it exactly as before. up() touches no row data.
 * down() follows the migrations README checklist Q3: before re-adding
 * the narrower UNIQUE(dest) it prechecks for dest values stored under
 * more than one kind and aborts BEFORE any DDL if rollback would have
 * to destroy dictionary rows to succeed.
 */
return new class extends Migration
{
    private const UNIQUE = 'browse_dests_dest_unique';

    public function up(): void
    {
        if (!Schema::hasTable('browse_dests')) {
            return;
        }
        $index = collect(Schema::getIndexes('browse_dests'))
            ->firstWhere('name', self::UNIQUE);
        if ($index && ($index['columns'] ?? []) === ['dest', 'kind']) {
            return; // already widened
        }
        if ($index) {
            Schema::table('browse_dests', function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
            });
        }
        Schema::table('browse_dests', function (Blueprint $table) {
            $table->unique(['dest', 'kind'], self::UNIQUE);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('browse_dests')) {
            return;
        }
        $duplicates = DB::table('browse_dests')
            ->selectRaw('dest, COUNT(*) as dup_count')
            ->groupBy('dest')->havingRaw('COUNT(*) > 1')
            ->limit(10)->get();
        if ($duplicates->isNotEmpty()) {
            $summary = $duplicates
                ->map(fn ($row) => $row->dest . ' x' . $row->dup_count)->implode(', ');
            throw new RuntimeException(
                'R2-P2-060 rollback guard: cannot restore UNIQUE(dest) on browse_dests - '
                . 'dest values exist under multiple kinds (' . $summary . '). '
                . 'No DDL has been executed. Resolve the multi-kind dictionary rows first, '
                . 'or correct the state with a forward migration instead of rolling back.'
            );
        }
        $index = collect(Schema::getIndexes('browse_dests'))
            ->firstWhere('name', self::UNIQUE);
        if ($index && ($index['columns'] ?? []) === ['dest']) {
            return; // already narrow
        }
        if ($index) {
            Schema::table('browse_dests', function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
            });
        }
        Schema::table('browse_dests', function (Blueprint $table) {
            $table->unique('dest', self::UNIQUE);
        });
    }
};
