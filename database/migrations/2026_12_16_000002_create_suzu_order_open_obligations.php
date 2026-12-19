<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('suzu_order_open_obligations')) {
            Schema::create('suzu_order_open_obligations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->string('type', 48);
                $table->json('payload');
                $table->string('status', 16)->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamps();
                $table->timestamp('done_at')->nullable();

                $table->unique(['order_id', 'type'], 'suzu_ooo_order_type_uq');
                $table->index(['status', 'created_at'], 'suzu_ooo_status_created_idx');
                $table->index('order_id', 'suzu_ooo_order_idx');
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback (same pattern as e8105cd): archive the
        // obligation outbox table by rename instead of dropping rows, and
        // rename non-primary indexes so a subsequent up() can recreate them.
        $this->archiveTable('suzu_order_open_obligations');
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

    /** @return array{0: string, 1: int} archive table name and cycle ordinal */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261216000002';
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
