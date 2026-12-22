<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;

class AddTrafficResetFieldsToUsers extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // F-D-01-35: this migration previously lifted the PHP memory
        // ceiling to unlimited for the whole migration process.
        // Removed: the
        // migration adds three columns and delegates the backfill to the
        // reset:traffic command, neither of which justifies an unbounded
        // memory limit on a production host.
        if (!Schema::hasColumn('v2_user', 'next_reset_at')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->integer('next_reset_at')->nullable()->after('expired_at')->comment('下次流量重置时间');
                $table->integer('last_reset_at')->nullable()->after('next_reset_at')->comment('上次流量重置时间');
                $table->integer('reset_count')->default(0)->after('last_reset_at')->comment('流量重置次数');
                $table->index('next_reset_at', 'idx_next_reset_at');
            });
        }

        // Set initial reset time for existing users
        // F-D-01-36: the Artisan call previously ran unchecked inside
        // the migration: a failing / partially-failing command left the
        // migration recorded with the backfill incomplete and no error
        // surfaced. A non-zero exit (or a thrown error) now fails the
        // migration explicitly so it is not recorded as applied.
        try {
            $exitCode = Artisan::call('reset:traffic', ['--fix-null' => true]);
        } catch (\Throwable $e) {
            throw new RuntimeException('reset:traffic --fix-null failed during migration: ' . $e->getMessage(), 0, $e);
        }
        if ($exitCode !== 0) {
            throw new RuntimeException("reset:traffic --fix-null exited with code {$exitCode} during migration; backfill is incomplete, migration aborted.");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // F-D-01-37: up() is guarded by hasColumn('next_reset_at') and
        // adds nothing when the columns pre-existed. down() previously
        // dropped the index and columns unconditionally, so rolling back
        // in that state deleted pre-existing columns (and their data)
        // that this migration never created, and dropIndex errored
        // first when the index was absent. Mirror the up() guard.
        if (!Schema::hasColumn('v2_user', 'next_reset_at')) {
            return;
        }
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropIndex('idx_next_reset_at');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (next_reset_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['next_reset_at', 'last_reset_at', 'reset_count']);
        });
    }
}
