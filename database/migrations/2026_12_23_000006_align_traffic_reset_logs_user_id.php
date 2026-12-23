<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-34: forward compensation for
 * 2025_06_21_000002_create_traffic_reset_logs_table (executed
 * migration, never edited).
 *
 * Defect: v2_traffic_reset_logs.user_id was created as bigInteger
 * while v2_user.id is a signed integer (2023_03_19:
 * $table->integer('id', true)). The mismatched types make joins and
 * index comparisons between the log table and the user table
 * type-inconsistent. This migration aligns user_id to signed
 * integer, matching v2_user.id exactly.
 *
 * Foreign key: deliberately NOT added. Reset logs are historical
 * audit rows for traffic resets; a user can legitimately be deleted
 * while their reset history must persist. A foreign key would either
 * block user deletion or cascade-erase the audit history. The
 * finding's type mismatch is fixed; referential enforcement stays
 * with the application, as it is for the rest of the v2_* schema
 * (no stock v2_* table declares foreign keys).
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; one in-place column
 *    type change. Every value inside the signed-integer range is
 *    preserved exactly.
 * 2. Assertions before drop: no destructive statement. up()
 *    prechecks for values outside the signed-integer range and
 *    throws BEFORE any DDL instead of overflowing mid-change.
 * 3. down() backfill: down() restores bigInteger; every value
 *    representable as signed integer is representable as bigInteger,
 *    so the rollback is lossless by construction.
 * 4. Ownership: this migration creates no object; it alters one
 *    column owned by the 2025_06_21_000002 migration (forward
 *    compensation).
 */
return new class extends Migration
{
    private const TABLE = 'v2_traffic_reset_logs';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'user_id')) {
            return;
        }

        $outOfRange = DB::table(self::TABLE)
            ->where(fn ($query) => $query->where('user_id', '>', 2147483647)->orWhere('user_id', '<', -2147483648))
            ->count();

        if ($outOfRange > 0) {
            throw new RuntimeException(
                "R2-P3-003/F-D-01-34: {$outOfRange} v2_traffic_reset_logs rows have user_id outside "
                . 'the signed integer range of v2_user.id. Resolve them operationally first; '
                . 'no DDL has been executed.'
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->integer('user_id')->comment('用户ID')->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'user_id')) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->bigInteger('user_id')->comment('用户ID')->change();
        });
    }
};
