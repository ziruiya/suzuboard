<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * DB22B-005 (A01-8, 口径 D8-3): verifies 2026_11_26_000014 down() refuses
 * rollback when suzu_order_receipts has any rows or suzu_order_payment_attempts
 * has rows with non-null callback_no, archives both tables non-destructively
 * when cleared, stays no-op when absent, and supports down()->up()->down().
 */
class A018OrderPaymentAttemptsAndReceiptsDownGateTest extends TestCase
{
    use RefreshDatabase;

    private const RECEIPTS = 'suzu_order_receipts';
    private const ATTEMPTS = 'suzu_order_payment_attempts';
    private const RECEIPTS_ARC = 'suzu_order_receipts_arc_20261126000014';
    private const ATTEMPTS_ARC = 'suzu_order_payment_attempts_arc_20261126000014';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_26_000014_create_order_payment_attempts_and_receipts.php');
    }

    private function insertAttempt(int $orderId, ?string $callbackNo): int
    {
        return (int) DB::table(self::ATTEMPTS)->insertGetId([
            'order_id' => $orderId,
            'payment_id' => 1,
            'handling_amount' => 0,
            'payable_cents' => 1000,
            'callback_no' => $callbackNo,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function insertReceipt(int $orderId, string $callbackNo): int
    {
        return (int) DB::table(self::RECEIPTS)->insertGetId([
            'order_id' => $orderId,
            'callback_no' => $callbackNo,
            'paid_amount_cents' => 1000,
            'paid_currency' => 'JPY',
            'note' => 'extra payment',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_down_refuses_when_receipts_or_callback_attempts_exist_and_archives_after_clearing(): void
    {
        $migrationPath = database_path('migrations/2026_11_26_000014_create_order_payment_attempts_and_receipts.php');
        $this->assertSame([], MigrationDestructiveGuardTest::findDestructiveLines(file($migrationPath, FILE_IGNORE_NEW_LINES)));
        // F-TP-10-26: no marker-string grep - the behavioural gate below
        // (per-table counts in the refusal message) is the oracle.

        $migration = $this->migration();

        // Seed an unpaid attempt (callback_no = null), a callback-matched attempt, and a receipt.
        $unpaidAttemptId = $this->insertAttempt(10, null);
        $paidAttemptId = $this->insertAttempt(10, 'CB-ATTEMPT-1');
        $receiptId = $this->insertReceipt(10, 'CB-RECEIPT-1');

        // Case 1: Both non-zero -> refused with both counts.
        try {
            $migration->down();
            $this->fail('down() must abort when receipts and callback_no attempts exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('suzu_order_receipts has 1 row(s)', $e->getMessage());
            $this->assertStringContainsString('suzu_order_payment_attempts has 1 row(s) with non-null callback_no', $e->getMessage());
            $this->assertStringContainsString('先完成对账处置再回滚', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(self::RECEIPTS));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS));
        $this->assertFalse(Schema::hasTable(self::RECEIPTS_ARC));
        $this->assertFalse(Schema::hasTable(self::ATTEMPTS_ARC));

        // Case 2: Clear receipts only -> still refused because paid attempt has non-null callback_no.
        DB::table(self::RECEIPTS)->where('id', $receiptId)->delete();
        try {
            $migration->down();
            $this->fail('down() must abort when callback_no attempts remain');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has 0 row(s)', $e->getMessage());
            $this->assertStringContainsString('has 1 row(s) with non-null callback_no', $e->getMessage());
            $this->assertStringContainsString('先完成对账处置再回滚', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(self::RECEIPTS));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS));

        // Case 3: Clear callback_no attempt (keep unpaid attempt with callback_no=null),
        // then test receipt-only refusal.
        DB::table(self::ATTEMPTS)->where('id', $paidAttemptId)->delete();
        $receiptId2 = $this->insertReceipt(11, 'CB-RECEIPT-2');
        try {
            $migration->down();
            $this->fail('down() must abort when receipts exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has 1 row(s)', $e->getMessage());
            $this->assertStringContainsString('has 0 row(s) with non-null callback_no', $e->getMessage());
            $this->assertStringContainsString('先完成对账处置再回滚', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(self::RECEIPTS));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS));

        // Case 4: Clear receipt -> gate passes; both tables renamed to archive with unpaid attempt row intact.
        DB::table(self::RECEIPTS)->where('id', $receiptId2)->delete();
        $migration->down();

        $this->assertFalse(Schema::hasTable(self::RECEIPTS));
        $this->assertFalse(Schema::hasTable(self::ATTEMPTS));
        $this->assertTrue(Schema::hasTable(self::RECEIPTS_ARC));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS_ARC));
        $this->assertSame(0, DB::table(self::RECEIPTS_ARC)->count());
        $this->assertSame(1, DB::table(self::ATTEMPTS_ARC)->count());
        $this->assertSame($unpaidAttemptId, (int) DB::table(self::ATTEMPTS_ARC)->value('id'));

        // Repeated down() when absent is a no-op.
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::RECEIPTS_ARC . '_2'));
        $this->assertFalse(Schema::hasTable(self::ATTEMPTS_ARC . '_2'));

        // Subsequent up() recreates clean tables and second down() archives to _2.
        $migration->up();
        $this->assertTrue(Schema::hasTable(self::RECEIPTS));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS));
        $this->insertAttempt(12, null);

        $migration->down();
        $this->assertFalse(Schema::hasTable(self::RECEIPTS));
        $this->assertFalse(Schema::hasTable(self::ATTEMPTS));
        $this->assertTrue(Schema::hasTable(self::RECEIPTS_ARC . '_2'));
        $this->assertTrue(Schema::hasTable(self::ATTEMPTS_ARC . '_2'));
        $this->assertSame(1, DB::table(self::ATTEMPTS_ARC . '_2')->count());
        $this->assertSame(1, DB::table(self::ATTEMPTS_ARC)->count());
    }
}
