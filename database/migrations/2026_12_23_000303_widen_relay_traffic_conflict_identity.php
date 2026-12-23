<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-14: forward compensation for
 * 2026_11_28_000003_add_relay_traffic_conflicts (executed
 * migration, never edited).
 *
 * Defect: the conflict identity unique covered only
 * (receipt_id, conflicting_digest); first_digest was not part of
 * the key, so a second conflict row for the same receipt and
 * conflicting digest but a different first digest could not be
 * recorded distinctly (the writer's firstOrCreate folded it into
 * the first row and just incremented its count), and
 * payload_digest on suzu_relay_traffic_batches was nullable with
 * no index. Conflict dedupe was therefore incomplete.
 *
 * Compensation: the unique is widened to
 * (receipt_id, first_digest, conflicting_digest) under the same
 * index name, RelayTrafficService::observeConflict() includes
 * first_digest in its firstOrCreate identity to match, and
 * payload_digest gains a plain index. payload_digest stays
 * nullable on purpose: historical receipts predate the digest and
 * the service explicitly synthesises a comparison digest for
 * NULL rows (RelayTrafficService::observeConflict), so a NOT NULL
 * change would be false.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform; index-only
 *    changes plus the writer identity widening.
 * 2. Assertions before drop: index drops are not row-destructive
 *    (README guard scope), but both directions precheck for
 *    duplicates under the key they are about to install and throw
 *    BEFORE any DDL if the existing rows would violate it
 *    (README question 3, narrower-key rule).
 * 3. down() backfill: no values are rewritten in either direction;
 *    down() restores exactly the original unique after its
 *    duplicate precheck passes.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_relay_traffic_conflicts';

    private const BATCH_TABLE = 'suzu_relay_traffic_batches';

    private const UNIQUE = 'relay_traffic_conflict_identity';

    private const DIGEST_INDEX = 'relay_batches_payload_digest_idx';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            $duplicates = DB::table(self::TABLE)
                ->selectRaw('receipt_id, first_digest, conflicting_digest, COUNT(*) as row_count')
                ->groupBy('receipt_id', 'first_digest', 'conflicting_digest')
                ->having('row_count', '>', 1)
                ->count();
            if ($duplicates > 0) {
                throw new RuntimeException(
                    "R2-P3-006/F-D-03-14: {$duplicates} duplicate (receipt_id, first_digest, conflicting_digest) group(s) "
                    . 'already exist in suzu_relay_traffic_conflicts; merge them operationally before deploying. No schema has been changed.'
                );
            }

            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
                $table->unique(['receipt_id', 'first_digest', 'conflicting_digest'], self::UNIQUE);
            });
        }

        if (Schema::hasTable(self::BATCH_TABLE)
            && Schema::hasColumn(self::BATCH_TABLE, 'payload_digest')
            && !collect(Schema::getIndexes(self::BATCH_TABLE))->contains('name', self::DIGEST_INDEX)) {
            Schema::table(self::BATCH_TABLE, function (Blueprint $table) {
                $table->index('payload_digest', self::DIGEST_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            $duplicates = DB::table(self::TABLE)
                ->selectRaw('receipt_id, conflicting_digest, COUNT(*) as row_count')
                ->groupBy('receipt_id', 'conflicting_digest')
                ->having('row_count', '>', 1)
                ->count();
            if ($duplicates > 0) {
                throw new RuntimeException(
                    "R2-P3-006/F-D-03-14: rollback aborted - {$duplicates} (receipt_id, conflicting_digest) group(s) now hold "
                    . 'multiple first_digest rows; the original narrower unique cannot be restored until they are merged. No schema has been changed.'
                );
            }

            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
                $table->unique(['receipt_id', 'conflicting_digest'], self::UNIQUE);
            });
        }

        if (Schema::hasTable(self::BATCH_TABLE)
            && collect(Schema::getIndexes(self::BATCH_TABLE))->contains('name', self::DIGEST_INDEX)) {
            Schema::table(self::BATCH_TABLE, function (Blueprint $table) {
                $table->dropIndex(self::DIGEST_INDEX);
            });
        }
    }
};
