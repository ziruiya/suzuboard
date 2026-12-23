<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-28: forward compensation for
 * 2025_01_10_152139_add_device_limit_column (executed migration,
 * never edited).
 *
 * Defect: the same business quantity device_limit was created as
 * unsignedInteger on v2_plan but signed integer on v2_user, so the
 * two tables disagree on the value domain (negative values and the
 * upper bound are handled differently). A device limit is a count
 * and can never be negative; this migration aligns v2_user to the
 * v2_plan definition (unsignedInteger, nullable).
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; one in-place column
 *    type change. Existing non-negative values are unchanged.
 * 2. Assertions before drop: no destructive statement. up()
 *    prechecks for negative values and throws BEFORE any DDL -
 *    silently clamping a negative limit would rewrite user data.
 * 3. down() backfill: down() restores the signed integer type; every
 *    value representable as unsignedInteger is representable as
 *    signed integer only up to 2147483647, so down() prechecks for
 *    values above that and throws BEFORE any DDL.
 * 4. Ownership: this migration creates no object; it alters one
 *    column owned by the 2025_01_10 migration (forward compensation).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'device_limit')) {
            return;
        }

        $negatives = DB::table('v2_user')->where('device_limit', '<', 0)->count();
        if ($negatives > 0) {
            throw new RuntimeException(
                "R2-P3-003/F-D-01-28: {$negatives} v2_user rows have a negative device_limit; "
                . 'the unsigned domain cannot represent them. Resolve them operationally first; '
                . 'no DDL has been executed.'
            );
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->unsignedInteger('device_limit')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'device_limit')) {
            return;
        }

        $overflow = DB::table('v2_user')->where('device_limit', '>', 2147483647)->count();
        if ($overflow > 0) {
            throw new RuntimeException(
                "R2-P3-003/F-D-01-28: {$overflow} v2_user rows have device_limit above the signed "
                . 'integer range; restoring the signed type would overflow. Resolve them '
                . 'operationally first; no DDL has been executed.'
            );
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->integer('device_limit')->nullable()->change();
        });
    }
};
