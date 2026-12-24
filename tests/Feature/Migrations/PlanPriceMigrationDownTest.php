<?php

namespace Tests\Feature\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

/**
 * D-P1-24: down() of 2025_01_04_optimize_plan_table must restore integer
 * cent prices losslessly: a period absent from the prices JSON must come
 * back as NULL (never 0), and a price with fractional cents in major
 * units (e.g. 19.99) must come back as the exact integer cents (1999),
 * not a float-truncated 1998.
 *
 * Isolation note: this suite's default sqlite connection is a shared
 * file-backed database whose schema other test classes depend on, so
 * this test runs the migration against its own throwaway sqlite file
 * connection and never touches the shared v2_plan table.
 */
class PlanPriceMigrationDownTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/panel_test_plan_price_down_' . bin2hex(random_bytes(8)) . '.sqlite';
        touch($this->dbPath);
        config(['database.connections.plan_price_down' => [
            'driver' => 'sqlite',
            'database' => $this->dbPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => 'plan_price_down']);
        DB::purge('plan_price_down');

        // DB-06: build the PRE-up schema (legacy price columns, as in
        // 2023_03_19_000000_create_v2_tables) and run the real up() so the
        // post-up shape under test is produced by the migration itself,
        // not by a hand-built mirror of what up() is assumed to leave.
        Schema::create('v2_plan', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('group_id');
            $table->integer('transfer_enable');
            $table->string('name')->nullable();
            $table->integer('speed_limit')->nullable();
            $table->boolean('show')->default(false);
            $table->integer('month_price')->nullable();
            $table->integer('quarter_price')->nullable();
            $table->integer('half_year_price')->nullable();
            $table->integer('year_price')->nullable();
            $table->integer('two_year_price')->nullable();
            $table->integer('three_year_price')->nullable();
            $table->integer('onetime_price')->nullable();
            $table->integer('reset_price')->nullable();
            $table->integer('reset_traffic_method')->nullable();
            $table->integer('capacity_limit')->nullable();
        });
        $this->migration()->up();
    }

    protected function tearDown(): void
    {
        try {
            Schema::dropIfExists('v2_plan');
            DB::disconnect('plan_price_down');
            @unlink($this->dbPath);
        } finally {
            parent::tearDown();
        }
    }

    private function migration()
    {
        return require database_path('migrations/2025_01_04_optimize_plan_table.php');
    }

    private function insertPlan(?array $prices): int
    {
        return DB::table('v2_plan')->insertGetId([
            'name' => 'plan',
            'prices' => $prices === null ? null : json_encode($prices),
            'sell' => 1,
            'group_id' => 1,
            'transfer_enable' => 1024,
            'speed_limit' => 0,
            'reset_traffic_method' => 0,
            'capacity_limit' => 0,
        ]);
    }

    public function test_missing_periods_restore_as_null_not_zero(): void
    {
        $id = $this->insertPlan(['monthly' => 9.99]);

        $this->migration()->down();

        $row = DB::table('v2_plan')->where('id', $id)->first();
        // F-TP-11-06: no (int) cast - the restored value must BE an int,
        // not merely castable to one.
        $this->assertSame(999, $row->month_price);
        $this->assertNull($row->quarter_price);
        $this->assertNull($row->half_year_price);
        $this->assertNull($row->year_price);
        $this->assertNull($row->two_year_price);
        $this->assertNull($row->three_year_price);
        $this->assertNull($row->onetime_price);
        $this->assertNull($row->reset_price);
    }

    public function test_null_prices_restore_all_null(): void
    {
        $id = $this->insertPlan(null);

        $this->migration()->down();

        $row = DB::table('v2_plan')->where('id', $id)->first();
        foreach (['month_price', 'quarter_price', 'half_year_price', 'year_price', 'two_year_price', 'three_year_price', 'onetime_price', 'reset_price'] as $column) {
            $this->assertNull($row->{$column}, "$column must stay null");
        }
    }

    public function test_fractional_prices_round_trip_without_losing_cents(): void
    {
        // Values as up() stored them: integer cents / 100 as JSON numbers.
        // Several of these lose a cent under (int)($v * 100) truncation
        // (e.g. 19.99 * 100 === 1998.9999999999998).
        $id = $this->insertPlan([
            'monthly' => 999 / 100,
            'quarterly' => 1999 / 100,
            'half_yearly' => 2999 / 100,
            'yearly' => 10995 / 100,
            'two_yearly' => 29 / 100,
            'three_yearly' => 888 / 100,
            'onetime' => 499 / 100,
            'reset_traffic' => 100 / 100,
        ]);

        $this->migration()->down();

        $row = DB::table('v2_plan')->where('id', $id)->first();
        // F-TP-11-06: strict type+value, no (int) casts (see above).
        $this->assertSame(999, $row->month_price);
        $this->assertSame(1999, $row->quarter_price);
        $this->assertSame(2999, $row->half_year_price);
        $this->assertSame(10995, $row->year_price);
        $this->assertSame(29, $row->two_year_price);
        $this->assertSame(888, $row->three_year_price);
        $this->assertSame(499, $row->onetime_price);
        $this->assertSame(100, $row->reset_price);
    }

    public function test_zero_price_period_restores_zero_not_null(): void
    {
        // F-TP-11-07: a period explicitly priced at 0 in the prices JSON is
        // a real (free) price, not a missing period: down() must restore
        // integer 0, never NULL.
        $id = $this->insertPlan(['monthly' => 0, 'yearly' => 0, 'onetime' => 0]);

        $this->migration()->down();

        $row = DB::table('v2_plan')->where('id', $id)->first();
        $this->assertSame(0, $row->month_price);
        $this->assertSame(0, $row->year_price);
        $this->assertSame(0, $row->onetime_price);
        $this->assertNull($row->quarter_price);
        $this->assertNull($row->half_year_price);
        $this->assertNull($row->reset_price);
    }
}
