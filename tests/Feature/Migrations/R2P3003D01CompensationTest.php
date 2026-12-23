<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-003 / D-01 compensation drills (isolated sqlite :memory: only,
 * via RefreshDatabase - never a real database).
 *
 * Each 2026_12_23_00000x migration is the forward fix for one D-01 P3
 * finding whose original migration is already executed and must not
 * be edited. These tests pin the post-chain schema state, the
 * up()/down() round trips, and the fail-loud prechecks.
 */
class R2P3003D01CompensationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    private function indexNames(string $table): array
    {
        return collect(Schema::getIndexes($table))
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->all();
    }

    private function makeUser(array $overrides = []): int
    {
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => 'p3003-' . Str::random(10) . '@example.test',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeOrder(string $period): int
    {
        return (int) DB::table('v2_order')->insertGetId([
            'user_id' => 1,
            'plan_id' => 1,
            'type' => 1,
            'period' => $period,
            'trade_no' => 'p3003-' . Str::random(16),
            'total_amount' => 100,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_f_d_01_09_last_login_ip_is_text_and_down_refuses_text_values(): void
    {
        // Post-chain state: the compensation migration widened the column.
        $this->assertSame('varchar', Schema::getColumnType('v2_user', 'last_login_ip'));

        $user = $this->makeUser();
        DB::table('v2_user')->where('id', $user)->update(['last_login_ip' => '2001:db8::1']);

        $migration = $this->migration('2026_12_23_000001_widen_last_login_ip_to_string.php');

        // A stored IPv6 address must block the rollback BEFORE any DDL.
        try {
            $migration->down();
            $this->fail('down() accepted a textual IP for the integer rollback');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-01-09', $e->getMessage());
        }
        $this->assertSame('varchar', Schema::getColumnType('v2_user', 'last_login_ip'));

        // Numeric values round-trip cleanly.
        DB::table('v2_user')->where('id', $user)->update(['last_login_ip' => '2130706433']);
        $migration->down();
        $this->assertSame('integer', Schema::getColumnType('v2_user', 'last_login_ip'));
        $migration->up();
        $this->assertSame('varchar', Schema::getColumnType('v2_user', 'last_login_ip'));
    }

    public function test_f_d_01_16_wide_user_index_is_dropped_and_down_restores_it(): void
    {
        $wide = 'v2_user_u_d_expired_at_group_id_banned_transfer_enable_index';
        $this->assertNotContains($wide, $this->indexNames('v2_user'));

        $migration = $this->migration('2026_12_23_000002_drop_wide_user_traffic_index.php');
        $migration->down();
        $this->assertContains($wide, $this->indexNames('v2_user'));
        $migration->up();
        $this->assertNotContains($wide, $this->indexNames('v2_user'));
    }

    public function test_f_d_01_28_device_limit_up_refuses_negative_values(): void
    {
        $user = $this->makeUser();
        DB::table('v2_user')->where('id', $user)->update(['device_limit' => -5]);

        $migration = $this->migration('2026_12_23_000003_align_user_device_limit_unsigned.php');
        try {
            $migration->up();
            $this->fail('up() accepted a negative device_limit for the unsigned change');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-01-28', $e->getMessage());
        }

        DB::table('v2_user')->where('id', $user)->update(['device_limit' => 5]);
        $migration->up();
        $migration->down();
        $migration->up();
        $this->assertSame(5, (int) DB::table('v2_user')->where('id', $user)->value('device_limit'));
    }

    public function test_f_d_01_31_stat_server_duplicate_indexes_are_dropped_and_down_restores_them(): void
    {
        $names = $this->indexNames('v2_stat_server');
        // Originals from the create-table migration stay.
        $this->assertContains('server_id', $names);
        $this->assertContains('record_at', $names);
        $this->assertContains('stat_server_id_type_at_type_uq', $names);
        // The 2025_01_15 duplicates are gone.
        $this->assertNotContains('v2_stat_server_server_id_index', $names);
        $this->assertNotContains('v2_stat_server_record_at_index', $names);

        $migration = $this->migration('2026_12_23_000004_drop_duplicate_stat_server_indexes.php');
        $migration->down();
        $names = $this->indexNames('v2_stat_server');
        $this->assertContains('v2_stat_server_server_id_index', $names);
        $this->assertContains('v2_stat_server_record_at_index', $names);
        $migration->up();
        $names = $this->indexNames('v2_stat_server');
        $this->assertNotContains('v2_stat_server_server_id_index', $names);
        $this->assertNotContains('v2_stat_server_record_at_index', $names);
    }

    public function test_f_d_01_32_settings_duplicate_name_index_is_dropped_and_down_restores_it(): void
    {
        $this->assertNotContains('idx_setting_name', $this->indexNames('v2_settings'));

        // The unique index on name (the one that makes idx_setting_name
        // redundant) must still be there.
        $hasUniqueOnName = collect(Schema::getIndexes('v2_settings'))
            ->contains(fn (array $index) => ($index['unique'] ?? false) && ($index['columns'] ?? []) === ['name']);
        $this->assertTrue($hasUniqueOnName);

        $migration = $this->migration('2026_12_23_000005_drop_duplicate_settings_name_index.php');
        $migration->down();
        $this->assertContains('idx_setting_name', $this->indexNames('v2_settings'));
        $migration->up();
        $this->assertNotContains('idx_setting_name', $this->indexNames('v2_settings'));
    }

    public function test_f_d_01_34_reset_log_user_id_up_refuses_out_of_range_values(): void
    {
        DB::table('v2_traffic_reset_logs')->insert([
            'user_id' => 2147483648,
            'reset_type' => 'manual',
            'reset_time' => now(),
            'trigger_source' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = $this->migration('2026_12_23_000006_align_traffic_reset_logs_user_id.php');
        try {
            $migration->up();
            $this->fail('up() accepted an out-of-range user_id for the integer change');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-01-34', $e->getMessage());
        }

        DB::table('v2_traffic_reset_logs')->where('user_id', 2147483648)->update(['user_id' => 42]);
        $migration->up();
        $migration->down();
        $migration->up();
        $this->assertSame(42, (int) DB::table('v2_traffic_reset_logs')->value('user_id'));
    }

    public function test_f_d_01_30_period_gate_throws_on_unconverted_values(): void
    {
        $migration = $this->migration('2026_12_23_000007_assert_order_period_values_converted.php');

        // Clean chain state passes, including the traffic_topup marker.
        $this->makeOrder('monthly');
        $this->makeOrder('traffic_topup');
        $migration->up();

        // A legacy price-field name (what the 2025_01_13 conversion was
        // supposed to eliminate) must trip the gate loudly.
        $dirty = $this->makeOrder('month_price');
        try {
            $migration->up();
            $this->fail('gate accepted an unconverted legacy period value');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-01-30', $e->getMessage());
            $this->assertStringContainsString('month_price', $e->getMessage());
        }

        DB::table('v2_order')->where('id', $dirty)->update(['period' => 'monthly']);
        $migration->up();
        $migration->down(); // documented no-op, must not throw
        $this->assertSame(3, DB::table('v2_order')->count());
    }
}
