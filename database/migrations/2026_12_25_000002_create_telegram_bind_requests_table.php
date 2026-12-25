<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F-G-01-45 (wave7-t2a2-009): pending Telegram binding confirmations.
 * Bot-initiated binds land here first and take effect only after the
 * account owner approves them from an authenticated on-site session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bind_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('telegram_chat_id', 64);
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedInteger('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops the table created by up(); its rows are discarded on rollback by design | approval: wave7-t2a2-009 (F-G-01-45 stock registration)
        Schema::dropIfExists('telegram_bind_requests');
    }
};
