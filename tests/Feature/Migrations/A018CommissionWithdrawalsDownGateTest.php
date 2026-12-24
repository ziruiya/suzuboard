<?php

namespace Tests\Feature\Migrations;

use App\Models\CommissionWithdrawal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * DB22B-004 (A01-8, 口径 D8-3): verifies 2026_11_26_000013 down() refuses
 * rollback when pending withdrawals exist, archives by rename (non-destructive)
 * once pending=0, stays no-op when absent, and supports down()->up()->down().
 */
class A018CommissionWithdrawalsDownGateTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'suzu_commission_withdrawals';
    private const ARCHIVE_BASE = 'suzu_commission_withdrawals_arc_20261126000013';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_26_000013_create_suzu_commission_withdrawals.php');
    }

    private function insertWithdrawal(string $reference, string $status, int $userId = 101): int
    {
        return (int) DB::table(self::TABLE)->insertGetId([
            'user_id' => $userId,
            'reference' => $reference,
            'amount_cents' => 5000,
            'method' => 'usdt',
            'account' => 'T-ADDR-' . $reference,
            'ticket_id' => null,
            'status' => $status,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_down_refuses_when_pending_rows_exist_and_archives_non_destructively_after_clearing(): void
    {
        $migrationPath = database_path('migrations/2026_11_26_000013_create_suzu_commission_withdrawals.php');
        $this->assertSame([], MigrationDestructiveGuardTest::findDestructiveLines(file($migrationPath, FILE_IGNORE_NEW_LINES)));
        // F-TP-10-24: no marker-string grep - the behavioural gate below
        // (refusal with pending rows, archival after clearing) is the oracle.

        $migration = $this->migration();

        $paidId = $this->insertWithdrawal('WD-PAID-1', 'paid');
        $pendingId = $this->insertWithdrawal('WD-PENDING-1', 'pending');

        try {
            $migration->down();
            $this->fail('down() must abort when pending withdrawals exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 pending', $e->getMessage());
            $this->assertStringContainsString('先结算/驳回全部待处理提现再回滚', $e->getMessage());
        }

        // Table and both rows must remain untouched.
        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertFalse(Schema::hasTable(self::ARCHIVE_BASE));
        $this->assertSame(2, DB::table(self::TABLE)->count());
        $this->assertSame('pending', DB::table(self::TABLE)->where('id', $pendingId)->value('status'));

        // Settle pending row -> pending=0, historical rows preserved.
        DB::table(self::TABLE)->where('id', $pendingId)->update(['status' => 'paid']);
        $migration->down();

        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertTrue(Schema::hasTable(self::ARCHIVE_BASE));
        $this->assertSame(2, DB::table(self::ARCHIVE_BASE)->count());
        $this->assertSame('WD-PAID-1', DB::table(self::ARCHIVE_BASE)->where('id', $paidId)->value('reference'));
        $this->assertSame('WD-PENDING-1', DB::table(self::ARCHIVE_BASE)->where('id', $pendingId)->value('reference'));

        // Repeated down() when table does not exist is a no-op.
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertFalse(Schema::hasTable(self::ARCHIVE_BASE . '_2'));

        // Subsequent up() recreates clean live table and second down() archives to _2 without overwriting _1.
        $migration->up();
        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertSame(0, DB::table(self::TABLE)->count());
        $this->insertWithdrawal('WD-REJECTED-2', 'rejected');

        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertTrue(Schema::hasTable(self::ARCHIVE_BASE . '_2'));
        $this->assertSame(1, DB::table(self::ARCHIVE_BASE . '_2')->count());
        $this->assertSame(2, DB::table(self::ARCHIVE_BASE)->count());
    }

    public function test_status_universe_is_closed_so_the_gate_cannot_silently_miss_a_status(): void
    {
        // F-TP-10-25: the gate's promise ("refuse rollback while any
        // unsettled withdrawal exists") is only meaningful against the
        // complete status lifecycle. Pin that lifecycle here: if a fourth
        // status is ever added to the model, this test fails and the new
        // status must get explicit gate coverage below instead of
        // slipping through down() unexamined.
        // Enumerate the model's STATUS_* constants by reflection rather
        // than naming the three known ones: naming them would mirror the
        // expectation from the same source and a fourth constant would
        // pass unnoticed.
        $statuses = [];
        foreach ((new \ReflectionClass(CommissionWithdrawal::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'STATUS_')) {
                $statuses[] = $value;
            }
        }
        sort($statuses);
        $this->assertSame(['paid', 'pending', 'rejected'], $statuses);
    }

    public function test_gate_decision_for_each_status_in_isolation(): void
    {
        // F-TP-10-25: each status alone in the table — pending must block
        // down() with the row untouched; each terminal status (paid,
        // rejected) must let down() archive the row intact.
        $migration = $this->migration();

        $pendingId = $this->insertWithdrawal('WD-ISO-PENDING', 'pending');
        try {
            $migration->down();
            $this->fail('down() must abort when the only row is pending');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 pending', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertSame('pending', DB::table(self::TABLE)->where('id', $pendingId)->value('status'));
        DB::table(self::TABLE)->where('id', $pendingId)->update(['status' => 'paid']);

        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertSame('WD-ISO-PENDING', DB::table(self::ARCHIVE_BASE)->where('id', $pendingId)->value('reference'));

        $migration->up();
        $rejectedId = $this->insertWithdrawal('WD-ISO-REJECTED', 'rejected');
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertSame('WD-ISO-REJECTED', DB::table(self::ARCHIVE_BASE . '_2')->where('id', $rejectedId)->value('reference'));
    }
}
