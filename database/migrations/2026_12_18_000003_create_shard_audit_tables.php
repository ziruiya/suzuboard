<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B1 (design-final-20261218 §2.3): audit / process / exception tables.
 *
 * v2_user_shard_log - one row per attribution change.
 *   reason ∈ auto_assign | trial_grant | admin_move | backfill | shard_close | repair
 *   Uniqueness (contract C14, design §2.3): ONLY the combination
 *   (order_id, reason='auto_assign') is unique. Implemented as a stored
 *   generated column auto_assign_order_id = CASE WHEN reason='auto_assign'
 *   THEN order_id ELSE NULL END with a unique index on it. NULLs never
 *   collide in a unique index (MySQL 5.7 and SQLite), so rows with another
 *   reason, or with order_id NULL, are never blocked.
 * v2_shard_move - shard move process record (prepared/committed/converged/failed).
 * v2_shard_fulfillment_exception - pending-fulfilment exception queue
 *   (reason no_candidate|attribution_missing|group_unavailable,
 *    state open|resolved|refunded).
 *
 * Timestamps are unsigned int unix time, matching the existing tables.
 * This batch only creates the tables; no business code writes to them except
 * shard:backfill (reason=backfill rows in v2_user_shard_log).
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none: no rows are copied or transformed.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - non-destructive: each table is archived by rename (audit rows
 *    kept verbatim; INV-07 / C24 forbid deleting audit tables on rollback).
 */
return new class extends Migration
{
    private const TABLES = ['v2_user_shard_log', 'v2_shard_move', 'v2_shard_fulfillment_exception'];

    public function up(): void
    {
        if (!Schema::hasTable('v2_user_shard_log')) {
            Schema::create('v2_user_shard_log', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('from_shard_id')->nullable();
                $table->unsignedBigInteger('to_shard_id')->nullable();
                $table->unsignedTinyInteger('from_kind');
                $table->unsignedTinyInteger('to_kind');
                $table->string('reason', 32);
                $table->unsignedBigInteger('order_id')->nullable();
                $table->string('actor', 64);
                $table->unsignedInteger('created_at');
                $table->unsignedBigInteger('auto_assign_order_id')->nullable()
                    ->storedAs("CASE WHEN reason = 'auto_assign' THEN order_id ELSE NULL END");
                $table->unique('auto_assign_order_id', 'uniq_shard_log_auto_assign_order');
                $table->index(['user_id', 'id'], 'idx_shard_log_user');
                $table->index('order_id', 'idx_shard_log_order');
            });
        }

        if (!Schema::hasTable('v2_shard_move')) {
            Schema::create('v2_shard_move', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('from_shard_id')->nullable();
                $table->unsignedBigInteger('to_shard_id');
                // prepared | committed | converged | failed (design §7.1)
                $table->string('state', 16)->default('prepared');
                $table->unsignedInteger('prepared_at')->nullable();
                $table->unsignedInteger('committed_at')->nullable();
                $table->unsignedInteger('converged_at')->nullable();
                $table->string('failure_reason', 255)->nullable();
                $table->string('actor', 64);
                $table->index(['user_id', 'state'], 'idx_shard_move_user_state');
                $table->index('state', 'idx_shard_move_state');
            });
        }

        if (!Schema::hasTable('v2_shard_fulfillment_exception')) {
            Schema::create('v2_shard_fulfillment_exception', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('user_id');
                // no_candidate | attribution_missing | group_unavailable (design §2.3)
                $table->string('reason', 32);
                // open | resolved | refunded
                $table->string('state', 16)->default('open');
                $table->string('handler', 64)->nullable();
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('resolved_at')->nullable();
                $table->index('order_id', 'idx_shard_exc_order');
                $table->index(['state', 'created_at'], 'idx_shard_exc_state');
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback (INV-07 / C24): archive by rename.
        foreach (array_reverse(self::TABLES) as $table) {
            $this->archiveTable($table);
        }
    }

    private function archiveTable(string $table): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        [$archive, $ordinal] = $this->archiveNameFor($table);
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] ?? false) || empty($index['name'])) {
                continue;
            }
            $from = $index['name'];
            Schema::table($table, function (Blueprint $blueprint) use ($from, $ordinal) {
                $blueprint->renameIndex($from, $from . '_arc' . $ordinal);
            });
        }
        Schema::rename($table, $archive);
    }

    /** @return array{0: string, 1: int} */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261218000003';
        if (!Schema::hasTable($base)) {
            return [$base, 1];
        }
        for ($ordinal = 2; ; $ordinal++) {
            if (!Schema::hasTable($base . '_' . $ordinal)) {
                return [$base . '_' . $ordinal, $ordinal];
            }
        }
    }
};
