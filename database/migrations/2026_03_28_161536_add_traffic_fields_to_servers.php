<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R2-P2-003 (F-D-02-19): up() skips columns that already exist, so the
     * set of columns this migration actually created varies by environment.
     * The original down() dropped all three unconditionally and would have
     * destroyed pre-existing traffic columns (and their data) on rollback.
     * up() now records exactly which columns it created in a v2_settings
     * marker row, and down() drops only those. If the marker is missing
     * (this migration ran before the fix), down() refuses to guess and
     * fails closed instead of dropping columns it may not own.
     */
    private const CREATED_MARKER = 'migration_2026_03_28_traffic_fields_created';

    public function up(): void
    {
        $created = [];

        Schema::table('v2_server', function (Blueprint $table) use (&$created) {
            if (!Schema::hasColumn('v2_server', 'transfer_enable')) {
                $table->bigInteger('transfer_enable')
                    ->default(null)
                    ->nullable()
                    ->after('rate')
                    ->comment('Traffic limit , 0 or null=no limit');
                $created[] = 'transfer_enable';
            }
            if (!Schema::hasColumn('v2_server', 'u')) {
                $table->bigInteger('u')
                    ->default(0)
                    ->after('transfer_enable')
                    ->comment('upload traffic');
                $created[] = 'u';
            }
            if (!Schema::hasColumn('v2_server', 'd')) {
                $table->bigInteger('d')
                    ->default(0)
                    ->after('u')
                    ->comment('donwload traffic');
                $created[] = 'd';
            }
        });

        if (Schema::hasTable('v2_settings')) {
            DB::table('v2_settings')->updateOrInsert(
                ['name' => self::CREATED_MARKER],
                ['value' => json_encode($created)]
            );
        }
    }

    public function down(): void
    {
        $created = null;
        if (Schema::hasTable('v2_settings')) {
            $raw = DB::table('v2_settings')->where('name', self::CREATED_MARKER)->value('value');
            $decoded = $raw === null ? null : json_decode((string) $raw, true);
            $created = is_array($decoded) ? $decoded : null;
        }

        if ($created === null) {
            throw new RuntimeException(
                'Cannot roll back 2026_03_28_161536 safely: the record of which traffic columns this migration created is missing, and some of transfer_enable/u/d may predate it. Drop the columns manually after verifying ownership.'
            );
        }

        $droppable = array_values(array_filter(
            $created,
            fn ($column) => Schema::hasColumn('v2_server', $column)
        ));

        if ($droppable !== []) {
            Schema::table('v2_server', function (Blueprint $table) use ($droppable) {
                // migration-guard: exempt - down() drops only the columns up() recorded itself as creating in the CREATED_MARKER settings row; pre-existing columns are never dropped | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
                $table->dropColumn($droppable);
            });
        }

        if (Schema::hasTable('v2_settings')) {
            // migration-guard: exempt - down() removes only the ownership marker row this migration wrote in up() | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
            DB::table('v2_settings')->where('name', self::CREATED_MARKER)->delete();
        }
    }
};
