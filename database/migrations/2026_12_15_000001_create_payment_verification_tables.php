<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('suzu_payment_verification_events')) {
            Schema::create('suzu_payment_verification_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('verification_id')->index();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->unsignedBigInteger('attempt_id')->nullable();
                $table->unsignedBigInteger('provider_id')->nullable();
                $table->string('merchant_id')->nullable();
                $table->string('upstream_trade_no', 191)->nullable()->index();
                $table->string('channel_type')->nullable();
                $table->bigInteger('amount_cents')->nullable();
                $table->string('currency_contract', 8)->nullable();
                $table->string('source', 32);
                $table->string('verdict', 48)->nullable();
                $table->char('raw_digest', 64);
                $table->json('detail')->nullable();
                $table->bigInteger('verified_at');
                $table->bigInteger('created_at');
                $table->bigInteger('updated_at');
                $table->index(['verdict', 'verified_at'], 'payment_verdict_time');
                $table->index(['order_id', 'source', 'verdict'], 'payment_order_source');
            });
        }
        if (!Schema::hasTable('suzu_payment_txn_bindings')) {
            Schema::create('suzu_payment_txn_bindings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('namespace', 64);
                $table->string('upstream_trade_no', 191);
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('attempt_id')->nullable();
                $table->uuid('verification_id');
                $table->bigInteger('created_at');
                $table->bigInteger('updated_at');
                $table->unique(['namespace', 'upstream_trade_no'], 'payment_namespace_txn');
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback (review item F-PAY-1): the tables created
        // by up() hold append-only verification evidence and transaction
        // bindings, so down() archives each table by rename instead of
        // destroying it. Rows survive a rollback verbatim under the
        // archived table names, with indexes renamed alongside (index
        // names are database-global on some drivers, so leaving them
        // would block a later up() from recreating the live indexes).
        // Discarding an archive afterwards is a separate, explicitly
        // approved operation that this migration never performs. This
        // replaces the former destructive down() and its
        // "approval: PENDING-OWNER" exemption note, which is no longer
        // needed because nothing is destroyed here.
        $this->archiveTable('suzu_payment_txn_bindings');
        $this->archiveTable('suzu_payment_verification_events');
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
