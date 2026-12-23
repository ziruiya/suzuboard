<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-005 / F-D-02-62: forward compensation for
 * 2026_11_25_000001_create_suzu_relay_tables (executed migration,
 * never edited).
 *
 * Defect: suzu_relay_config_outbox carries only created_by (an id),
 * with no actor_type, so who published a relay config version - an
 * admin or the system - is indistinguishable in the audit trail
 * (sibling audit table suzu_relay_audit_logs in the same migration
 * does carry actor_type).
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no row copy; one new nullable column.
 *    Existing rows keep actor_type = NULL, which honestly records
 *    "actor kind unknown for pre-compensation rows" - no default is
 *    backfilled, because a fabricated default would misattribute
 *    history (the exact failure F-D-02-61 flagged for relay audit
 *    logs defaulting to 'admin'). From this migration on,
 *    RelayConfigService passes its $actorType into the outbox row
 *    on both the publish and rollback-republish write paths.
 * 2. Assertions before drop: up() has no destructive statement.
 *    down() drops only the column this migration itself added
 *    (guarded by hasColumn), with the exemption note below.
 * 3. down() backfill: the column holds no data before this migration
 *    exists; dropping it on rollback discards only values written
 *    after this migration ran, which is the documented rollback
 *    semantics for a compensation-added audit column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_relay_config_outbox')
            || Schema::hasColumn('suzu_relay_config_outbox', 'actor_type')) {
            return;
        }

        Schema::table('suzu_relay_config_outbox', function (Blueprint $table) {
            // Same shape as suzu_relay_revocations.actor_type (2026_11_25_000007):
            // string(16), nullable, no default.
            $table->string('actor_type', 16)->nullable()->after('created_by');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('suzu_relay_config_outbox')
            || !Schema::hasColumn('suzu_relay_config_outbox', 'actor_type')) {
            return;
        }

        Schema::table('suzu_relay_config_outbox', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column actor_type added by this same migration's up(); values written since are discarded on rollback by design | approval: R2-P3-005 build note (fix-round2 batch, 2026-12-23)
            $table->dropColumn('actor_type');
        });
    }
};
