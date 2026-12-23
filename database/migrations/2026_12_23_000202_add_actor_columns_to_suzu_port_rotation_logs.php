<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-005 / F-D-02-64: forward compensation for
 * 2026_11_25_000002_create_suzu_machine_fulfillment (executed
 * migration, never edited).
 *
 * Defect: suzu_port_rotation_logs has no actor_type / actor_id at
 * all. A port/machine rotation is a sensitive operation, yet the log
 * carried only user_id (the affected customer) and a free-text
 * detail, so the executing actor was not recorded as an audit field.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; two new nullable
 *    columns. Existing rows keep actor_type / actor_id = NULL
 *    ("not recorded at the time") - no value is fabricated for
 *    history. (For the record: the only write path in the current
 *    codebase is the customer self-service rotation,
 *    BusinessController -> PortRotationService::rotateForUser, so a
 *    legacy row's actor is derivable as ('user', user_id); the
 *    columns are still left NULL rather than rewritten.) From this
 *    migration on, PortRotationService writes actor_type='user' and
 *    actor_id=<user id> explicitly on every new log row.
 * 2. Assertions before drop: up() has no destructive statement.
 *    down() drops only the two columns this migration itself added
 *    (guarded by hasColumn), with the exemption note below.
 * 3. down() backfill: the columns hold no data before this migration
 *    exists; dropping them on rollback discards only values written
 *    after this migration ran, the documented rollback semantics
 *    for compensation-added audit columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_port_rotation_logs')) {
            return;
        }

        if (!Schema::hasColumn('suzu_port_rotation_logs', 'actor_type')) {
            Schema::table('suzu_port_rotation_logs', function (Blueprint $table) {
                // Same shape as suzu_relay_revocations.actor_type (2026_11_25_000007):
                // string(16), nullable, no default.
                $table->string('actor_type', 16)->nullable()->after('user_id');
            });
        }
        if (!Schema::hasColumn('suzu_port_rotation_logs', 'actor_id')) {
            Schema::table('suzu_port_rotation_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('actor_id')->nullable()->after('actor_type');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('suzu_port_rotation_logs')) {
            return;
        }

        $columns = [];
        foreach (['actor_id', 'actor_type'] as $column) {
            if (Schema::hasColumn('suzu_port_rotation_logs', $column)) {
                $columns[] = $column;
            }
        }
        if ($columns === []) {
            return;
        }

        Schema::table('suzu_port_rotation_logs', function (Blueprint $table) use ($columns) {
            // migration-guard: exempt - down() rollback drops columns actor_type/actor_id added by this same migration's up(); values written since are discarded on rollback by design | approval: R2-P3-005 build note (fix-round2 batch, 2026-12-23)
            $table->dropColumn($columns);
        });
    }
};
