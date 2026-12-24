<?php

namespace Tests\Feature\Migrations;

use App\Console\Commands\CheckCommission;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * DB22B-001 (A01-8 structural track): verifies 2026_12_16_000004 enforces
 * NOT NULL on `v2_commission_log.level`, preserves `v2_commission_log_trade_level_unique`,
 * validates NULL / out-of-range / duplicate rows before altering, never
 * backfills or overwrites existing levels, and supports non-destructive down().
 */
class A018CommissionLogLevelNotNullMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX_NAME = 'v2_commission_log_trade_level_unique';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_16_000004_make_v2_commission_log_level_not_null.php');
    }

    private function isLevelNullable(): bool
    {
        $col = collect(Schema::getColumns('v2_commission_log'))
            ->first(fn (array $column) => ($column['name'] ?? null) === 'level');
        $this->assertNotNull($col, 'level column must exist on v2_commission_log');
        return (bool) ($col['nullable'] ?? false);
    }

    private function hasTradeLevelUnique(): bool
    {
        return collect(Schema::getIndexes('v2_commission_log'))
            ->contains(fn (array $index) => ($index['name'] ?? null) === self::INDEX_NAME);
    }

    private function insertCommissionRow(string $tradeNo, ?int $level, int $inviteUserId = 1, int $userId = 2): int
    {
        return (int) DB::table('v2_commission_log')->insertGetId([
            'invite_user_id' => $inviteUserId,
            'user_id' => $userId,
            'trade_no' => $tradeNo,
            'order_amount' => 1000,
            'get_amount' => 100,
            'level' => $level,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_migration_enforces_not_null_keeps_unique_index_and_allows_three_level_payouts(): void
    {
        $this->assertFalse($this->isLevelNullable(), 'After full migrate, level must be NOT NULL');
        $this->assertTrue($this->hasTradeLevelUnique(), 'Existing composite unique index must be preserved');

        // Structural rejection of level = NULL on post-migration schema.
        // F-TP-10-23: driver-agnostic oracle - the row must not land, and
        // the driver error must be a nullability error in either SQLite
        // or MySQL wording/codes.
        $nullTrade = 'T-NULL-REJECT-' . Str::random(6);
        try {
            $this->insertCommissionRow($nullTrade, null);
            $this->fail('Inserting level=NULL must be rejected at schema level');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression(
                '/NOT NULL|CANNOT BE NULL|1048|1364|DOESN.T HAVE A DEFAULT/i',
                $e->getMessage()
            );
        }
        $this->assertSame(0, DB::table('v2_commission_log')->where('trade_no', $nullTrade)->count());

        // Duplicate (trade_no, level) is still rejected by the preserved unique index.
        $dupTrade = 'T-DUP-REJECT-' . Str::random(6);
        $this->insertCommissionRow($dupTrade, 0);
        try {
            $this->insertCommissionRow($dupTrade, 0, 99, 2);
            $this->fail('Inserting duplicate (trade_no, level) must still be rejected');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression(
                '/UNIQUE|DUPLICATE|1062/i',
                $e->getMessage()
            );
        }
        $this->assertSame(1, DB::table('v2_commission_log')->where('trade_no', $dupTrade)->count());

        // Real 3-level commission payout via CheckCommission::payHandle still succeeds.
        config()->set('suzu.commission_distribution_enable', 1);
        config()->set('suzu.commission_distribution_l1', 50);
        config()->set('suzu.commission_distribution_l2', 30);
        config()->set('suzu.commission_distribution_l3', 20);
        config()->set('suzu.withdraw_close_enable', 0);

        $l3 = User::forceCreate([
            'email' => 'l3-' . Str::random(6) . '@example.test',
            'password' => bcrypt('pass'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]);
        $l2 = User::forceCreate([
            'email' => 'l2-' . Str::random(6) . '@example.test',
            'password' => bcrypt('pass'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'invite_user_id' => $l3->id,
        ]);
        $l1 = User::forceCreate([
            'email' => 'l1-' . Str::random(6) . '@example.test',
            'password' => bcrypt('pass'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'invite_user_id' => $l2->id,
        ]);
        $buyer = User::forceCreate([
            'email' => 'buyer-' . Str::random(6) . '@example.test',
            'password' => bcrypt('pass'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'invite_user_id' => $l1->id,
        ]);
        $plan = Plan::create([
            'name' => 'Commission 3L Plan',
            'transfer_enable' => 100,
            'show' => 1,
            'sell' => 1,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 1000],
        ]);
        $order = Order::forceCreate([
            'user_id' => $buyer->id,
            'invite_user_id' => $l1->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'T-3L-' . Str::upper(Str::random(8)),
            'total_amount' => 1000,
            'status' => Order::STATUS_COMPLETED,
            'commission_status' => 1,
            'commission_balance' => 1000,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $this->assertTrue((new CheckCommission())->payHandle($l1->id, $order));
        $levels = CommissionLog::where('trade_no', $order->trade_no)
            ->orderBy('level')
            ->pluck('get_amount', 'level')
            ->all();
        $this->assertSame([0 => 500, 1 => 300, 2 => 200], $levels);
    }

    public function test_up_aborts_loudly_on_null_row_and_does_not_backfill_or_overwrite(): void
    {
        $migration = $this->migration();
        $this->insertCommissionRow('T-PRESERVE-1', 2);

        $migration->down();
        $this->assertTrue($this->isLevelNullable(), 'down() must restore level to nullable');
        $this->assertSame(2, (int) DB::table('v2_commission_log')->where('trade_no', 'T-PRESERVE-1')->value('level'));

        // Insert a NULL row while column is nullable.
        $nullId = $this->insertCommissionRow('T-NULL-ROW', null);

        try {
            $migration->up();
            $this->fail('up() must abort loudly when NULL level rows exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('NULL', $e->getMessage());
        }

        // Column remains nullable and neither the NULL row nor existing level=2 row was modified.
        $this->assertTrue($this->isLevelNullable());
        $this->assertNull(DB::table('v2_commission_log')->where('id', $nullId)->value('level'));
        $this->assertSame(2, (int) DB::table('v2_commission_log')->where('trade_no', 'T-PRESERVE-1')->value('level'));

        // Remove the invalid NULL row and verify up() completes and preserves existing level=2 verbatim.
        DB::table('v2_commission_log')->where('id', $nullId)->delete();
        $migration->up();
        $this->assertFalse($this->isLevelNullable());
        $this->assertTrue($this->hasTradeLevelUnique());
        $this->assertSame(2, (int) DB::table('v2_commission_log')->where('trade_no', 'T-PRESERVE-1')->value('level'));
    }

    public function test_up_aborts_loudly_on_out_of_range_and_duplicate_levels(): void
    {
        $migration = $this->migration();
        $migration->down();

        // Out-of-range check (level = 3).
        $badRangeId = $this->insertCommissionRow('T-RANGE-ERR', 3);
        try {
            $migration->up();
            $this->fail('up() must abort loudly on level outside 0..2');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('0..2', $e->getMessage());
        }
        $this->assertTrue($this->isLevelNullable());
        DB::table('v2_commission_log')->where('id', $badRangeId)->delete();

        // Duplicate (trade_no, level) check (simulated if unique index was missing).
        Schema::table('v2_commission_log', function (Blueprint $table) {
            $table->dropUnique(self::INDEX_NAME);
        });
        $this->insertCommissionRow('T-DUP-PRECHECK', 1, 10, 20);
        $dupId = $this->insertCommissionRow('T-DUP-PRECHECK', 1, 11, 20);

        try {
            $migration->up();
            $this->fail('up() must abort loudly on duplicate (trade_no, level)');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('T-DUP-PRECHECK:1', $e->getMessage());
        }
        $this->assertTrue($this->isLevelNullable());

        DB::table('v2_commission_log')->where('id', $dupId)->delete();
        $migration->up();
        $this->assertFalse($this->isLevelNullable());
        $this->assertTrue($this->hasTradeLevelUnique(), 'up() recreates unique index if missing');
    }
}
