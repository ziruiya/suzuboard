<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 订阅链接迁移宽限 (subtoken-grace V1.0, R-02/R-16/R-17/R-18).
 *
 * - v2_user gains a single previous-generation token slot
 *   (prev_token_hash + prev_token_expires_at, unix seconds UTC). No
 *   history pool (R-03/R-09).
 * - F-D-03-25: the slot stores only the SHA-256 hex digest of the
 *   previous token, never the token itself. The previous token is a
 *   live credential until its grace expiry; storing it in plaintext
 *   meant one database/backup leak exposed two generations of valid
 *   subscribe credentials at once. Resolution hashes the presented
 *   token and compares digests (SubscriptionTokenService).
 * - suzu_token_security_events: reset/revoke/expire audit trail, 180d
 *   retention (R-18). NEVER stores plaintext tokens or subscribe URLs (R-17).
 * - suzu_prev_token_pull_stats: per-user per-day aggregate pull counts for
 *   prev tokens, 30d retention (R-16/R-18). No per-request rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->char('prev_token_hash', 64)->nullable()->after('token');
            $table->unsignedInteger('prev_token_expires_at')->nullable()->after('prev_token_hash');
            $table->index('prev_token_hash', 'v2_user_prev_token_hash_idx');
        });

        Schema::create('suzu_token_security_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->string('event_type', 32);
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('mode', 16)->nullable();
            $table->unsignedInteger('prev_expires_at')->nullable();
            $table->string('reason', 64)->nullable();
            $table->string('result', 16);
            $table->string('request_id', 64)->nullable();
            $table->unsignedInteger('created_at');
            $table->index(['user_id', 'created_at'], 'suzu_token_events_user_time_idx');
            $table->index('created_at', 'suzu_token_events_time_idx');
        });

        Schema::create('suzu_prev_token_pull_stats', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->date('stat_date');
            $table->unsignedInteger('pull_count')->default(0);
            $table->unsignedInteger('updated_at');
            $table->unique(['user_id', 'stat_date'], 'suzu_prev_pull_user_date_uq');
            $table->index('stat_date', 'suzu_prev_pull_date_idx');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'suzu_prev_token_pull_stats' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_prev_token_pull_stats');
        // migration-guard: exempt - down() rollback drops table 'suzu_token_security_events' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_token_security_events');
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropIndex('v2_user_prev_token_hash_idx');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (prev_token_hash); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['prev_token_hash', 'prev_token_expires_at']);
        });
    }
};
