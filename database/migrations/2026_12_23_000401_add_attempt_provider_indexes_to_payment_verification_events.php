<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-007 / F-D-04-14: forward compensation for
 * 2026_12_15_000001_create_payment_verification_tables (executed
 * migration, never edited).
 *
 * Defect: suzu_payment_verification_events.attempt_id and
 * provider_id carry no index, so reconciliation lookups by payment
 * attempt or by provider scan the whole append-only evidence table.
 *
 * Compensation: add one plain index per column, forward only. Both
 * columns stay nullable; no row is read, written or transformed.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: none - index install only.
 * 2. Assertions before drop: up() drops nothing.
 * 3. down() backfill: down() drops only the two indexes this same
 *    migration installed (index-only, destroys no data); schema
 *    returns exactly to the pre-compensation state.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_payment_verification_events';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (!Schema::hasIndex(self::TABLE, 'payment_events_attempt_idx')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('attempt_id', 'payment_events_attempt_idx');
            });
        }
        if (!Schema::hasIndex(self::TABLE, 'payment_events_provider_idx')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('provider_id', 'payment_events_provider_idx');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (Schema::hasIndex(self::TABLE, 'payment_events_provider_idx')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex('payment_events_provider_idx');
            });
        }
        if (Schema::hasIndex(self::TABLE, 'payment_events_attempt_idx')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex('payment_events_attempt_idx');
            });
        }
    }
};
