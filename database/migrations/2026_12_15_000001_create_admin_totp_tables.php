<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_totp_credentials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->text('secret_encrypted');
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('confirmed_at')->nullable();
            $table->unsignedBigInteger('last_used_step')->nullable();
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('updated_at');
        });

        Schema::create('admin_totp_recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('code_hash', 64);
            $table->unsignedInteger('used_at')->nullable();
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('updated_at');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops only the tables created by this migration's up() | approval: deploy-window-20261217 step6 merge (cross-batch guard reconciliation)
        Schema::dropIfExists('admin_totp_recovery_codes');
        // migration-guard: exempt - down() rollback drops only the tables created by this migration's up() | approval: deploy-window-20261217 step6 merge (cross-batch guard reconciliation)
        Schema::dropIfExists('admin_totp_credentials');
    }
};
