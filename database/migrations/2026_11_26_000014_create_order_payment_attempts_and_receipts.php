<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SB-MONEY-015: bind gateway payments to the checkout attempt that
 * produced them, and keep a durable record of receipts that cannot
 * be applied to an order.
 *
 * Attempts: every checkout used to overwrite the order's payment_id /
 * handling_amount in place and re-issue the same trade_no to the
 * gateway, so a callback could only ever be reconciled against the
 * LATEST quote — a customer who paid the first gateway's link after
 * re-checking-out with a second method saw the real payment rejected
 * on amount, and two successful payments left the second one
 * acknowledged with its transaction number recorded nowhere. Each
 * checkout now snapshots its quote (payment, handling fee, payable
 * total) as an attempt row; callbacks reconcile against the attempt
 * issued by their own payment instance as well as the order's
 * current quote.
 *
 * Receipts: a verified callback carrying a DIFFERENT transaction
 * number for an order that is already paid is a second real payment.
 * It is written here (unique callback_no) for manual reconciliation
 * instead of being acknowledged into oblivion.
 *
 * MySQL 5.7 self-check: plain columns + short indexes — no 5.7
 * concerns. Idempotent guards mirror the batch-2/3 migrations.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('suzu_order_payment_attempts')) {
            Schema::create('suzu_order_payment_attempts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->bigInteger('handling_amount')->default(0);
                $table->bigInteger('payable_cents');
                // F-D-03-05: a gateway transaction number binds exactly
                // one attempt, mirroring the receipts table below. NULL
                // stays repeatable (attempts that never got a callback),
                // matching MySQL/SQLite unique-index semantics.
                $table->string('callback_no', 191)->nullable()->unique('suzu_attempts_callback_no_unique');
                $table->bigInteger('created_at')->nullable();
                $table->bigInteger('updated_at')->nullable();
            });
        }
        if (!Schema::hasTable('suzu_order_receipts')) {
            Schema::create('suzu_order_receipts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id')->index();
                $table->string('callback_no', 191)->unique();
                $table->bigInteger('paid_amount_cents')->nullable();
                $table->string('paid_currency', 8)->nullable();
                $table->string('note', 255)->nullable();
                $table->bigInteger('created_at')->nullable();
                $table->bigInteger('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback with reconciliation gate (approval: 主线 G2 裁决①：资金核对门＋改名归档非破坏化 / A01-8 work order, 2026-12-16).
        $receiptsTable = 'suzu_order_receipts';
        $attemptsTable = 'suzu_order_payment_attempts';

        $hasReceipts = Schema::hasTable($receiptsTable);
        $hasAttempts = Schema::hasTable($attemptsTable);
        if (!$hasReceipts && !$hasAttempts) {
            return;
        }

        $receiptCount = $hasReceipts ? DB::table($receiptsTable)->count() : 0;
        $callbackAttemptCount = $hasAttempts
            ? DB::table($attemptsTable)->whereNotNull('callback_no')->count()
            : 0;

        if ($receiptCount > 0 || $callbackAttemptCount > 0) {
            throw new \RuntimeException(
                "DB22B-005 rollback aborted: {$receiptsTable} has {$receiptCount} row(s) and {$attemptsTable} has {$callbackAttemptCount} row(s) with non-null callback_no; 先完成对账处置再回滚。"
            );
        }

        $this->archiveTable($receiptsTable);
        $this->archiveTable($attemptsTable);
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
        $base = $table . '_arc_20261126000014';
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
