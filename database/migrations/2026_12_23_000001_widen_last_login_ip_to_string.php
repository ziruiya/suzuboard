<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-003 / F-D-01-09: forward compensation for
 * 2023_03_19_000000_create_v2_tables (executed migration, never edited).
 *
 * Defect: v2_user.last_login_ip was created as integer, which can only
 * hold an IPv4 address packed as a number. IPv6 addresses and textual
 * IP representations cannot be stored, so the audit/risk field is
 * structurally crippled. No application code writes the column today
 * (verified: only the admin field whitelist reads it), so widening it
 * is semantics-preserving for every existing row: integer values
 * convert to their decimal text form.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; one in-place column type
 *    change (integer -> varchar(45), 45 = max IPv6 text length).
 * 2. Assertions before drop: no destructive statement. down()
 *    prechecks for non-integer values and throws BEFORE any DDL.
 * 3. down() backfill: down() restores the integer type only when every
 *    stored value is a plain signed-integer literal; if any textual
 *    IP (e.g. an IPv6 address) has been stored, down() throws and the
 *    rollback is blocked until those values are handled operationally.
 * 4. Ownership: this migration creates no object; it alters one column
 *    owned by the 2023_03_19 migration, which is exactly the forward-
 *    compensation pattern for an executed migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'last_login_ip')) {
            return;
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->string('last_login_ip', 45)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'last_login_ip')) {
            return;
        }

        // Precheck BEFORE any DDL (README checklist Q3): a textual IP
        // cannot survive the trip back to integer. Abort loudly instead
        // of truncating or failing halfway through the DDL.
        $offenders = DB::table('v2_user')
            ->whereNotNull('last_login_ip')
            ->pluck('last_login_ip')
            ->filter(fn ($value) => !preg_match('/^-?\d{1,10}$/', (string) $value)
                || (int) $value < -2147483648 || (int) $value > 2147483647)
            ->take(10)
            ->values();

        if ($offenders->isNotEmpty()) {
            throw new RuntimeException(
                'R2-P3-003/F-D-01-09: cannot roll back last_login_ip to integer - '
                . 'non-integer values are stored (e.g. ' . $offenders->implode(', ') . '). '
                . 'Handle those rows operationally first; no DDL has been executed.'
            );
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->integer('last_login_ip')->nullable()->change();
        });
    }
};
