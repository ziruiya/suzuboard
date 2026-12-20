<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        if ($this->hasTelegramIdUniqueIndex()) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropUnique(self::INDEX_NAME);
            });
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
            DB::table('v2_user')
                ->whereIn('id', $duplicateIds)
                ->update(['telegram_id' => null]);
        }
    }

    private function hasTelegramIdUniqueIndex(): bool
    {
        foreach (Schema::getIndexes('v2_user') as $index) {
            if (($index['name'] ?? null) === self::INDEX_NAME) {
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
};
