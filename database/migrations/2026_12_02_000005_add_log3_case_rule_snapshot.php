<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('log3_investigation_cases', function (Blueprint $table): void {
            $table->json('rule_set_snapshot')->nullable();
            $table->string('rule_version', 191)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('log3_investigation_cases')->whereNotNull('rule_set_snapshot')->exists()) {
            throw new \RuntimeException(
                'Refusing to roll back LOG-3 rule snapshots: investigation case snapshot history exists.'
            );
        }

        // F-D-03-35: up() widened rule_version to 191; narrowing it back
        // to 96 would fail in strict mode (or silently truncate rule
        // version identifiers in non-strict mode) for any value that
        // outgrew the old width. Refuse before the change() runs.
        $overlong = DB::table('log3_investigation_cases')
            ->whereNotNull('rule_version')
            ->whereRaw('LENGTH(rule_version) > 96')
            ->count();
        if ($overlong > 0) {
            throw new \RuntimeException(
                "F-D-03-35 rollback aborted: {$overlong} investigation case(s) carry rule_version values longer than 96 characters; "
                . 'narrowing the column back to 96 would fail or truncate them. Resolve those values first.'
            );
        }

        Schema::table('log3_investigation_cases', function (Blueprint $table): void {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (rule_set_snapshot); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('rule_set_snapshot');
            $table->string('rule_version', 96)->nullable()->change();
        });
    }
};
