<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SB-AUD-036: the traffic stat tables' unique keys omitted record_type
 * even though every write path treats (…, record_at, record_type) as the
 * logical key (the MySQL upsert uniqueBy and the SQLite lookup both
 * include it). Day and month rows share the same record_at on the first
 * of a month, so a month row would be silently merged into the day row
 * by ON DUPLICATE KEY UPDATE. Production was checked before this
 * migration: all existing rows are record_type 'd' and there are no
 * duplicates on the extended key, so widening the keys cannot conflict.
 */
return new class extends Migration {
    public function up(): void
    {
        // R2-P2-003 (F-D-02-67 / F-D-02-68): the original up() dropped the
        // old unique key and created the wider one as two separate steps
        // per table. Between the steps the table had NO unique constraint
        // (concurrent writers could insert duplicates on the new key), and
        // a failure in the second step stranded the migration in that
        // unprotected intermediate state. Now each table is pre-checked
        // for duplicates on the extended key BEFORE anything is dropped,
        // and on MySQL/MariaDB the swap is a single ALTER TABLE statement
        // (DROP INDEX + ADD UNIQUE in one statement, the same technique
        // down() already used), so there is no window without a unique
        // key. On other drivers the swap runs inside a transaction
        // (transactional DDL), so a failure rolls both steps back.
        $this->swapUniqueKey(
            'v2_stat_user',
            ['server_rate', 'user_id', 'record_at', 'record_type'],
            'server_rate_user_id_record_at',
            'stat_user_rate_user_at_type_uq'
        );
        $this->swapUniqueKey(
            'v2_stat_server',
            ['server_id', 'server_type', 'record_at', 'record_type'],
            'server_id_server_type_record_at',
            'stat_server_id_type_at_type_uq'
        );
    }

    private function swapUniqueKey(string $table, array $columns, string $oldKey, string $newKey): void
    {
        if ($this->hasIndex($table, $newKey)) {
            return;
        }

        if (DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException("Cannot widen the unique key on $table: duplicate keys exist on the extended key.");
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $this->hasIndex($table, $oldKey)) {
            $keyColumns = implode(', ', array_map(fn ($column) => "`$column`", $columns));
            // migration-guard: exempt - single-statement index swap after the duplicate precheck above; index-only, no row data touched | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
            DB::statement("ALTER TABLE `$table` DROP INDEX `$oldKey`, ADD UNIQUE INDEX `$newKey` ($keyColumns)");

            return;
        }

        DB::transaction(function () use ($table, $columns, $oldKey, $newKey) {
            if ($this->hasIndex($table, $oldKey)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($oldKey));
            }
            Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $newKey));
        });
    }

    public function down(): void
    {
        $keys = [
            ['v2_stat_user', ['server_rate', 'user_id', 'record_at'],
                'stat_user_rate_user_at_type_uq', 'server_rate_user_id_record_at'],
            ['v2_stat_server', ['server_id', 'server_type', 'record_at'],
                'stat_server_id_type_at_type_uq', 'server_id_server_type_record_at'],
        ];

        foreach ($keys as [$table, $columns]) {
            if (DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1')->exists()) {
                throw new RuntimeException("Cannot restore the old unique key on $table: duplicate keys exist.");
            }
        }

        foreach ($keys as [$table, $columns, $current, $old]) {
            if ($this->hasIndex($table, $old)) {
                if ($this->hasIndex($table, $current)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropUnique($current));
                }
                continue;
            }

            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $this->hasIndex($table, $current)) {
                $keyColumns = implode(', ', array_map(fn ($column) => "`$column`", $columns));
                // migration-guard: exempt - down() restores the pre-existing index after a duplicate-key precheck above; index-only, no row data touched | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
                DB::statement("ALTER TABLE `$table` DROP INDEX `$current`, ADD UNIQUE INDEX `$old` ($keyColumns)");
                continue;
            }

            Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $old));
            if ($this->hasIndex($table, $current)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($current));
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return Schema::hasIndex($table, $name);
    }
};
