<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-12: forward compensation for
 * 2026_11_28_000001_create_log0_diagnostic_tables (executed
 * migration, never edited).
 *
 * Defect: log_entry_mappings.created_by is a free string(64) with
 * no foreign key or enum; the creator attribution of a mapping can
 * be filled with any name, so audit attribution is forgeable.
 *
 * Compensation (same pattern as R2-P3-005/F-D-02-62): the table
 * gains structured actor columns - actor_type string(16) nullable
 * and actor_id unsignedBigInteger nullable. created_by cannot be
 * FK-bound because its live values are composite labels
 * ('admin:{id}' from Log0Controller, 'patrol-detection' from the
 * patrol path in Log0\Mappings), so the structured pair is added
 * alongside it and both live write paths are wired in this batch:
 * Log0Controller passes ('admin', authenticated id) and the patrol
 * candidate path passes ('system', null). Existing rows keep NULL:
 * pre-compensation attribution stays honestly unknown instead of
 * being backfilled with a fabricated actor.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; two new nullable
 *    columns only, existing rows untouched.
 * 2. Assertions before drop: up() has no destructive statement.
 *    down() drops only the two columns this migration itself
 *    added (guarded by hasColumn), with the exemption note below.
 * 3. down() backfill: the columns hold no data before this
 *    migration exists; dropping them on rollback discards only
 *    values written after this migration ran, which is the
 *    documented rollback semantics for compensation-added audit
 *    columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('log_entry_mappings')) {
            return;
        }

        Schema::table('log_entry_mappings', function (Blueprint $table) {
            if (!Schema::hasColumn('log_entry_mappings', 'actor_type')) {
                $table->string('actor_type', 16)->nullable()->after('created_by');
            }
            if (!Schema::hasColumn('log_entry_mappings', 'actor_id')) {
                $table->unsignedBigInteger('actor_id')->nullable()->after('actor_type');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('log_entry_mappings')) {
            return;
        }

        Schema::table('log_entry_mappings', function (Blueprint $table) {
            if (Schema::hasColumn('log_entry_mappings', 'actor_id')) {
                // migration-guard: exempt - down() rollback drops column actor_id added by this same migration's up(); values written since are discarded on rollback by design | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
                $table->dropColumn('actor_id');
            }
            if (Schema::hasColumn('log_entry_mappings', 'actor_type')) {
                // migration-guard: exempt - down() rollback drops column actor_type added by this same migration's up(); values written since are discarded on rollback by design | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
                $table->dropColumn('actor_type');
            }
        });
    }
};
