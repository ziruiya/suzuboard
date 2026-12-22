<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-P8 (F-G-01-174): enforce one-to-one Telegram binding at the schema
 * level by adding a UNIQUE index on `v2_user.telegram_id`.
 *
 * Stock data may already contain duplicate telegram_id values (the same
 * Telegram chat bound to several accounts). up() therefore performs a
 * deterministic de-duplication BEFORE creating the index:
 *   - rows are scanned in ascending `id` order;
 *   - the earliest binding (smallest user id) for each telegram_id wins;
 *   - every later duplicate has its telegram_id set to NULL.
 * NULL telegram_id values are unaffected (a unique index permits any
 * number of NULLs on both MySQL and SQLite).
 *
 * The migration is idempotent: re-running up() finds no duplicates left
 * to clear and skips index creation when the index already exists.
 * down() only drops the index added here; it does not (and cannot)
 * restore telegram_id values cleared by the de-duplication.
 *
 * F-D-04-40: the de-duplication is destructive to production binding
 * data, so before any telegram_id is nulled, every cleared binding is
 * preserved in the audit table `v2_user_telegram_dedup_audit`
 * (user_id, telegram_id, kept_user_id, created_at) and a warning with
 * the cleared user ids is logged. The audit rows make the operation
 * auditable and manually reversible (re-bind from the audit table);
 * down() intentionally does not auto-restore, because a binding may
 * legitimately have been re-created since.
 */
return new class extends Migration
{
    private const INDEX_NAME = 'v2_user_telegram_id_unique';

    public function up(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'telegram_id')) {
            return;
        }

        $this->deduplicateTelegramIds();

        if (!$this->hasTelegramIdUniqueIndex()) {
            $this->dropMismatchedNamedIndex();
            Schema::table('v2_user', function (Blueprint $table) {
                $table->unique('telegram_id', self::INDEX_NAME);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user') || !Schema::hasColumn('v2_user', 'telegram_id')) {
            return;
        }

        foreach (Schema::getIndexes('v2_user') as $index) {
            if (($index['name'] ?? null) === self::INDEX_NAME && !empty($index['unique'])) {
                Schema::table('v2_user', function (Blueprint $table) {
                    $table->dropUnique(self::INDEX_NAME);
                });
                break;
            }
        }
    }

    /**
     * Deterministic de-duplication: keep the smallest user id per
     * telegram_id, null out all later duplicates.
     */
    private function deduplicateTelegramIds(): void
    {
        $seen = [];
        $duplicateIds = [];

        $rows = DB::table('v2_user')
            ->whereNotNull('telegram_id')
            ->orderBy('id')
            ->select(['id', 'telegram_id'])
            ->get();

        foreach ($rows as $row) {
            $key = (string) $row->telegram_id;
            if (isset($seen[$key])) {
                $duplicateIds[] = (int) $row->id;
            } else {
                $seen[$key] = (int) $row->id;
            }
        }

        if ($duplicateIds !== []) {
            // F-D-04-40: preserve every binding about to be cleared in
            // the audit table BEFORE nulling, and log the cleared set.
            $this->ensureDedupAuditTable();
            $now = time();
            $auditRows = [];
            foreach ($rows as $row) {
                if (in_array((int) $row->id, $duplicateIds, true)) {
                    $auditRows[] = [
                        'user_id' => (int) $row->id,
                        'telegram_id' => (string) $row->telegram_id,
                        'kept_user_id' => $seen[(string) $row->telegram_id],
                        'created_at' => $now,
                    ];
                }
            }
            if ($auditRows !== []) {
                DB::table('v2_user_telegram_dedup_audit')->insert($auditRows);
            }
            Log::warning(
                'FIX-P8 telegram_id de-duplication cleared duplicate bindings before adding the unique index; '
                . 'cleared user_ids preserved in v2_user_telegram_dedup_audit.',
                ['cleared_user_ids' => $duplicateIds]
            );

            DB::table('v2_user')
                ->whereIn('id', $duplicateIds)
                ->update(['telegram_id' => null]);
        }
    }

    private function ensureDedupAuditTable(): void
    {
        if (Schema::hasTable('v2_user_telegram_dedup_audit')) {
            return;
        }
        Schema::create('v2_user_telegram_dedup_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->string('telegram_id', 191);
            $table->unsignedBigInteger('kept_user_id');
            $table->bigInteger('created_at');
            $table->index('user_id', 'v2_user_tg_dedup_audit_user_idx');
        });
    }

    private function hasTelegramIdUniqueIndex(): bool
    {
        foreach (Schema::getIndexes('v2_user') as $index) {
            // F-D-04-41: the canonical name only counts when the index
            // actually IS unique over exactly telegram_id - a same-name
            // non-unique (or wrong-column) index must not let up() skip
            // creating the real constraint.
            if (($index['name'] ?? null) === self::INDEX_NAME
                && !empty($index['unique'])
                && ($index['columns'] ?? null) === ['telegram_id']) {
                return true;
            }
            // Any pre-existing unique index covering exactly telegram_id
            // also satisfies the constraint; do not create a second one.
            if (!empty($index['unique']) && ($index['columns'] ?? null) === ['telegram_id']) {
                return true;
            }
        }
        return false;
    }

    /**
     * F-D-04-41: drop a same-name index that does not satisfy the
     * constraint so up() can create the real unique index under the
     * canonical name instead of colliding with the impostor.
     */
    private function dropMismatchedNamedIndex(): void
    {
        foreach (Schema::getIndexes('v2_user') as $index) {
            if (($index['name'] ?? null) !== self::INDEX_NAME) {
                continue;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? null) === ['telegram_id']) {
                return; // genuine constraint - nothing to drop
            }
            $isUnique = !empty($index['unique']);
            Schema::table('v2_user', function (Blueprint $table) use ($isUnique) {
                if ($isUnique) {
                    $table->dropUnique(self::INDEX_NAME);
                } else {
                    $table->dropIndex(self::INDEX_NAME);
                }
            });
            return;
        }
    }
};
