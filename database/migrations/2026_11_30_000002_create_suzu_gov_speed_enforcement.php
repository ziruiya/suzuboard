<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SB-GOV G1: the governance speed override is the enforcement
        // source of truth. User.speed_limit is never overwritten; the
        // effective limit is computed at sync assembly time as the
        // minimum of governance, plan and other lawful limits.
        Schema::create('suzu_gov_speed_overrides', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('status', 16)->default('NORMAL'); // NORMAL | LIMITED | RELEASED
            $table->unsignedBigInteger('limit_bps')->default(0);
            $table->integer('started_at')->nullable();
            $table->integer('expires_at')->nullable();
            $table->integer('released_at')->nullable();
            $table->integer('evaluated_at')->nullable();
            $table->unsignedBigInteger('observed_24h_bytes')->default(0);
            $table->unsignedBigInteger('generation')->default(0);
            $table->integer('rule_version')->default(1);
            $table->timestamps();
            $table->index(['status', 'expires_at'], 'suzu_gov_override_status_idx');
        });

        // Internal audit only. Never surfaced to users; no user-side
        // notification of any kind is emitted by the enforcement loop.
        Schema::create('suzu_gov_speed_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('override_id')->nullable();
            $table->string('event', 32); // limited | extended | released | evaluation_skipped | bps_downgrade_alert
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->unsignedBigInteger('observed_24h_bytes')->nullable();
            $table->unsignedBigInteger('generation')->nullable();
            // F-D-03-26: attribute every enforcement event to its actor
            // so the audit trail is answerable. All current writers are
            // the automated enforcement loop, hence the 'system' default;
            // a future admin-driven action records ('admin', <id>).
            $table->string('actor_type', 16)->default('system');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('detail')->nullable();
            $table->integer('created_at');
            $table->index(['user_id', 'created_at'], 'suzu_gov_audit_user_idx');
            $table->index(['event', 'created_at'], 'suzu_gov_audit_event_idx');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_speed_audit' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_speed_audit');
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_speed_overrides' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_speed_overrides');
    }
};
