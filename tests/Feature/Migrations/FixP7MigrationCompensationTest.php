<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * FIX-P7 migration compensation drills (isolated sqlite :memory: only,
 * via RefreshDatabase - never a real database).
 *
 * - F-D-04-44: the compensation migration must backfill opening_snapshot
 *   rows even when suzu_balance_logs already exists (the original
 *   failure scenario), must be idempotent on re-run, and its down() is
 *   a documented no-op (irreversible by design).
 * - F-D-03-49: the guard migration must repair a half-rolled-back
 *   index state, be idempotent, and its down() must abort BEFORE any
 *   DDL when (provider, public_entry_port) duplicates make restoring
 *   the legacy unique impossible.
 */
class FixP7MigrationCompensationTest extends TestCase
{
    use RefreshDatabase;

    private function balanceCompensation(): Migration
    {
        return require database_path('migrations/2026_12_20_000001_backfill_suzu_balance_logs_opening_snapshots.php');
    }

    private function relayGuard(): Migration
    {
        return require database_path('migrations/2026_12_20_000002_guard_ent_r2_relay_bindings_rollback_unique.php');
    }

    private function makeUser(int $balance): int
    {
        return (int) DB::table('v2_user')->insertGetId([
            'email' => 'p7-' . Str::random(10) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => $balance,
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
        ]);
    }

    private function openingRowCount(int $userId): int
    {
        return DB::table('suzu_balance_logs')
            ->where('user_id', $userId)
            ->where('source_type', 'opening_snapshot')
            ->count();
    }

    public function test_balance_backfill_repairs_preexisting_table_with_missing_opening_rows_and_is_idempotent(): void
    {
        // Original F-D-04-44 failure scenario: the table already exists
        // (RefreshDatabase ran the original migration, which created it
        // while v2_user was still empty, so no opening rows exist).
        $this->assertTrue(Schema::hasTable('suzu_balance_logs'));

        $rich = $this->makeUser(12345);
        $zero = $this->makeUser(0);
        $this->assertSame(0, $this->openingRowCount($rich));
        $this->assertSame(0, $this->openingRowCount($zero));

        $migration = $this->balanceCompensation();

        // up() #1: fills the missing opening rows unconditionally.
        $migration->up();
        $this->assertSame(1, $this->openingRowCount($rich));
        $this->assertSame(1, $this->openingRowCount($zero));
        $row = DB::table('suzu_balance_logs')
            ->where('user_id', $rich)
            ->where('source_type', 'opening_snapshot')
            ->first();
        $this->assertSame(12345, (int) $row->delta);
        $this->assertSame(12345, (int) $row->balance_after);
        $this->assertSame('opening_snapshot:user:' . $rich, $row->idempotency_key);
        $this->assertSame('v2_user:' . $rich, $row->source_ref);

        // A user created after the first run is picked up by the next.
        $late = $this->makeUser(777);

        // up() #2: idempotent for existing rows, fills only the new one.
        $migration->up();
        $this->assertSame(1, $this->openingRowCount($rich));
        $this->assertSame(1, $this->openingRowCount($zero));
        $this->assertSame(1, $this->openingRowCount($late));
        $this->assertSame(3, DB::table('suzu_balance_logs')->where('source_type', 'opening_snapshot')->count());

        // down(): documented no-op (irreversible by design) - rows stay.
        $migration->down();
        $this->assertSame(3, DB::table('suzu_balance_logs')->where('source_type', 'opening_snapshot')->count());
    }

    public function test_balance_backfill_preserves_self_generated_opening_row_after_balance_moves(): void
    {
        // F-TP-10-33: rows created by the compensation migration's own
        // first up() must survive a later balance change + second up()
        // verbatim (not just pre-existing rows from the original migration).
        $userId = $this->makeUser(4242);
        $migration = $this->balanceCompensation();
        $migration->up();
        $this->assertSame(1, $this->openingRowCount($userId));

        DB::table('v2_user')->where('id', $userId)->update(['balance' => 9999]);
        $migration->up();

        $this->assertSame(1, $this->openingRowCount($userId));
        $row = DB::table('suzu_balance_logs')->where('user_id', $userId)->first();
        $this->assertSame(4242, (int) $row->delta);
        $this->assertSame(4242, (int) $row->balance_after);
    }

    public function test_balance_backfill_preserves_preexisting_opening_row_verbatim(): void
    {
        $userId = $this->makeUser(500);
        // Simulate a row the ORIGINAL migration managed to insert before
        // its midway failure: same idempotency key, historical values.
        DB::table('suzu_balance_logs')->insert([
            'user_id' => $userId,
            'delta' => 500,
            'balance_after' => 500,
            'source_type' => 'opening_snapshot',
            'source_ref' => 'v2_user:' . $userId,
            'idempotency_key' => 'opening_snapshot:user:' . $userId,
            'created_at' => 1700000000,
        ]);
        // Balance moved on afterwards; compensation must not rewrite it.
        DB::table('v2_user')->where('id', $userId)->update(['balance' => 900]);

        $this->balanceCompensation()->up();

        $this->assertSame(1, $this->openingRowCount($userId));
        $row = DB::table('suzu_balance_logs')->where('user_id', $userId)->first();
        $this->assertSame(500, (int) $row->balance_after);
        $this->assertSame(1700000000, (int) $row->created_at);
    }

    private function insertInventoryRule(string $provider, int $port, ?string $role): int
    {
        return (int) DB::table('suzu_enterprise_inventory_rules')->insertGetId([
            'purpose_id' => null,
            'kit_id' => null,
            'node_role' => $role,
            'rule_slot' => 1,
            'public_entry_port' => $port,
            'target_ip' => '192.0.2.10',
            'target_port' => 443,
            'provider' => $provider,
            'provider_rule_ref' => null,
            'status' => 'READY',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function indexNames(string $table): array
    {
        return collect(Schema::getIndexes($table))
            ->map(fn (array $index) => $index['name'] ?? null)
            ->filter()
            ->values()
            ->all();
    }

    public function test_relay_guard_up_is_idempotent_and_repairs_half_rolled_back_state(): void
    {
        $table = 'suzu_enterprise_inventory_rules';
        // Post-ENT-R2 state delivered by RefreshDatabase.
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));
        $this->assertNotContains('ent_rules_provider_port_unique', $this->indexNames($table));

        $guard = $this->relayGuard();

        // up() twice on the healthy state: pure verification no-op.
        $guard->up();
        $guard->up();
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));

        // Simulate the F-D-03-49 half-rollback: the original down()
        // dropped ent_rules_entry_uniq and then failed to rebuild the
        // legacy unique, leaving NO entry unique.
        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->dropUnique('ent_rules_entry_uniq');
        });
        $this->assertNotContains('ent_rules_entry_uniq', $this->indexNames($table));

        // up() repairs the state; a second up() is again a no-op.
        $guard->up();
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));
        $guard->up();
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));
    }

    public function test_relay_guard_down_aborts_before_any_ddl_when_legacy_unique_cannot_be_restored(): void
    {
        $table = 'suzu_enterprise_inventory_rules';
        // Relay primary + backup legitimately share (provider, port),
        // distinguished only by role_key - allowed by ent_rules_entry_uniq.
        $this->insertInventoryRule('relay', 31001, 'primary');
        $this->insertInventoryRule('relay', 31001, 'backup');

        $guard = $this->relayGuard();

        try {
            $guard->down();
            $this->fail('down() must abort when (provider, port) duplicates exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('FIX-P7 guard', $e->getMessage());
            $this->assertStringContainsString('relay:31001', $e->getMessage());
        }

        // Nothing was executed: both indexes and all rows are untouched.
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));
        $this->assertNotContains('ent_rules_provider_port_unique', $this->indexNames($table));
        $this->assertSame(2, DB::table($table)->where('provider', 'relay')->where('public_entry_port', 31001)->count());

        // Once the conflicting rows are retired, down() lets the
        // rollback chain proceed (no-op for this migration itself).
        DB::table($table)->where('provider', 'relay')->delete();
        $guard->down();
        $this->assertContains('ent_rules_entry_uniq', $this->indexNames($table));
    }
}
