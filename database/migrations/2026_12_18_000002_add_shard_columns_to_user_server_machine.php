<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B1 (design-final-20261218 §2.2): attribution columns.
 *
 *   v2_user.shard_id            bigint unsigned NULL
 *   v2_user.shard_kind          tinyint unsigned NOT NULL DEFAULT 0
 *                               (0未分配 1正式 2临时 3遗留), idx_user_shard(shard_id, shard_kind)
 *   v2_server.shard_id          bigint unsigned NULL, idx_server_shard_show(shard_id, show)
 *   v2_server_machine.shard_id  bigint unsigned NULL (physical placement)
 *   v2_server_machine.carries_enterprise tinyint unsigned NOT NULL DEFAULT 0
 *
 * All new columns start empty (NULL / 0); values are only written by the
 * controlled backfill command (shard:backfill, INV-10 exception). No foreign
 * keys (repository style has none).
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none: no rows are copied or transformed.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally a no-op: these columns carry customer
 *    attribution, and INV-07 / design §11.2 forbid dropping shard columns as
 *    a rollback means. Old code ignores the extra columns (design §11.2
 *    stage A: "shard 相关表列可保留不删（留着无害）"); up() is re-runnable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('v2_user')) {
            if (!Schema::hasColumn('v2_user', 'shard_id')) {
                Schema::table('v2_user', function (Blueprint $table) {
                    $table->unsignedBigInteger('shard_id')->nullable();
                });
            }
            if (!Schema::hasColumn('v2_user', 'shard_kind')) {
                Schema::table('v2_user', function (Blueprint $table) {
                    $table->unsignedTinyInteger('shard_kind')->default(0);
                });
            }
            if (!Schema::hasIndex('v2_user', 'idx_user_shard')) {
                Schema::table('v2_user', function (Blueprint $table) {
                    $table->index(['shard_id', 'shard_kind'], 'idx_user_shard');
                });
            }
        }

        if (Schema::hasTable('v2_server')) {
            if (!Schema::hasColumn('v2_server', 'shard_id')) {
                Schema::table('v2_server', function (Blueprint $table) {
                    $table->unsignedBigInteger('shard_id')->nullable();
                });
            }
            if (!Schema::hasIndex('v2_server', 'idx_server_shard_show')) {
                Schema::table('v2_server', function (Blueprint $table) {
                    $table->index(['shard_id', 'show'], 'idx_server_shard_show');
                });
            }
        }

        if (Schema::hasTable('v2_server_machine')) {
            if (!Schema::hasColumn('v2_server_machine', 'shard_id')) {
                Schema::table('v2_server_machine', function (Blueprint $table) {
                    $table->unsignedBigInteger('shard_id')->nullable();
                });
            }
            if (!Schema::hasColumn('v2_server_machine', 'carries_enterprise')) {
                Schema::table('v2_server_machine', function (Blueprint $table) {
                    $table->unsignedTinyInteger('carries_enterprise')->default(0);
                });
            }
        }
    }

    public function down(): void
    {
        // Intentionally empty: attribution columns are retained on rollback
        // (INV-07: never drop shard columns as a rollback means).
    }
};
