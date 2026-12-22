<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // F-D-04-12: per-table guards - if the first create committed
        // and the second failed (MySQL DDL auto-commits), re-running
        // must skip the existing table instead of failing on it.
        if (!Schema::hasTable('admin_totp_credentials')) {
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
        }

        if (!Schema::hasTable('admin_totp_recovery_codes')) {
            Schema::create('admin_totp_recovery_codes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->char('code_hash', 64);
                $table->unsignedInteger('used_at')->nullable();
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('updated_at');
            });
        }
    }

    public function down(): void
    {
        // F-D-04-13: non-destructive rollback, mirroring the archive
        // convention of the payment/ledger migrations in this tree.
        // These tables hold every administrator's MFA credential
        // (secret_encrypted) and recovery-code hashes; dropping them
        // on rollback would irreversibly lock all admins out of MFA
        // with no archive to restore from. Archive by rename instead
        // (indexes renamed alongside - index names are
        // database-global on some drivers, so leaving them would
        // block a later up() from recreating the live indexes).
        // Discarding an archive afterwards is a separate, explicitly
        // approved operation that this migration never performs.
        $this->archiveTable('admin_totp_recovery_codes');
        $this->archiveTable('admin_totp_credentials');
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

    /** @return array{0: string, 1: int} archive table name and its cycle ordinal */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261215000001';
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
