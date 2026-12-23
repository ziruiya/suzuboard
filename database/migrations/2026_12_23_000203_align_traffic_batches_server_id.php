<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-005 / F-D-02-72: forward compensation for
 * 2026_11_25_000004_create_suzu_traffic_batches (executed migration,
 * never edited).
 *
 * Defect: suzu_traffic_batches.server_id was created as a signed
 * integer while the referenced primary key v2_server.id is bigint
 * unsigned (`$table->id()` in 2025_01_05_131425_create_v2_server_table).
 * The narrower signed column overflows / implicitly converts for
 * large referenced ids and cannot carry a foreign key of matching
 * type.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; one in-place column
 *    type change (signed integer -> bigint unsigned). Every stored
 *    value that fits the old signed integer type keeps its exact
 *    value; read/write semantics are unchanged.
 * 2. Assertions before drop: no destructive statement. up()
 *    prechecks for negative values (unrepresentable in the unsigned
 *    target) and throws BEFORE any DDL; down() prechecks for values
 *    above the signed integer maximum and throws BEFORE any DDL.
 * 3. down() backfill: down() restores the signed integer type only
 *    when every stored value fits; otherwise it throws and the
 *    rollback is blocked until those rows are handled operationally.
 * 4. Ownership: this migration creates no object; it alters a column
 *    owned by the 2026_11_25_000004 migration, which is exactly the
 *    forward-compensation pattern for an executed migration.
 *
 * Foreign keys are intentionally NOT added: suzu_traffic_batches is
 * a short-lived claim/inbox ledger whose rows are pruned after 48
 * hours (see the 2026_11_25_000004 header) and must not block or
 * cascade on v2_server deletion; no v2_* table in the stock schema
 * carries an FK. Referential integrity stays with the application
 * layer. FK adoption is a separate owner decision, registered in
 * the R2-P3-005 build note.
 *
 * Note on sqlite: the test driver stores integer and bigint in the
 * same integer affinity, so the type change itself is only fully
 * observable on MySQL; the precheck gates and value round trips are
 * what the test suite pins. Post-deploy MySQL readback of the column
 * type is part of the deployment checklist in the build note.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_traffic_batches')
            || !Schema::hasColumn('suzu_traffic_batches', 'server_id')) {
            return;
        }

        $negative = DB::table('suzu_traffic_batches')->where('server_id', '<', 0)->count();
        if ($negative > 0) {
            throw new RuntimeException(
                "R2-P3-005/F-D-02-72: cannot widen suzu_traffic_batches.server_id to bigint unsigned - "
                . "{$negative} row(s) hold negative values. Resolve them operationally first; no DDL has been executed for this column."
            );
        }

        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('server_id')->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('suzu_traffic_batches')
            || !Schema::hasColumn('suzu_traffic_batches', 'server_id')) {
            return;
        }

        $overflow = DB::table('suzu_traffic_batches')->where('server_id', '>', 2147483647)->count();
        if ($overflow > 0) {
            throw new RuntimeException(
                "R2-P3-005/F-D-02-72: cannot restore suzu_traffic_batches.server_id to signed integer - "
                . "{$overflow} row(s) exceed the signed integer maximum. Resolve them operationally first; no DDL has been executed for this column."
            );
        }

        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->integer('server_id')->change();
        });
    }
};
