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
 * R2-P2-005 (D-04 singles) migration-hardening drills.
 * Isolated sqlite :memory: only, via RefreshDatabase.
 */
class R2P2005MigrationGuardsTest extends TestCase
{
    use RefreshDatabase;

    private function mig(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    private function makeUser(int $balance = 0, ?string $telegramId = null): int
    {
        $id = (int) DB::table('v2_user')->insertGetId([
            'email' => 'r2p2005-' . Str::random(10) . '@example.test',
            'password' => 'password',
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
        if ($telegramId !== null) {
            DB::table('v2_user')->where('id', $id)->update(['telegram_id' => $telegramId]);
        }
        return $id;
    }

    private function indexByName(string $table, string $name): ?array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name) {
                return $index;
            }
        }
        return null;
    }

    public function test_column_add_migrations_are_idempotent_and_complete_partial_state(): void
    {
        // F-D-04-02/03/09: full state already applied by RefreshDatabase;
        // re-running each up() must be a no-op, and a partially applied
        // state (one column dropped) must be completed by re-running.
        $nodeToken = $this->mig('2026_12_10_000001_add_node_token_hash_to_v2_server.php');
        $nodeToken->up();
        Schema::table('v2_server', fn (Blueprint $t) => $t->dropColumn('node_token_prev_expires_at'));
        $this->assertFalse(Schema::hasColumn('v2_server', 'node_token_prev_expires_at'));
        $nodeToken->up();
        $this->assertTrue(Schema::hasColumn('v2_server', 'node_token_prev_expires_at'));
        $this->assertTrue(Schema::hasColumn('v2_server', 'node_token_hash'));

        $ssKey = $this->mig('2026_12_10_000001_add_ss2022_key_to_v2_server_table.php');
        $ssKey->up();
        $this->assertTrue(Schema::hasColumn('v2_server', 'ss2022_key'));

        $ssStage = $this->mig('2026_12_12_000001_add_ss2022_key_stage_to_v2_server_table.php');
        $ssStage->up();
        $this->assertTrue(Schema::hasColumn('v2_server', 'ss2022_key_stage'));
    }

    public function test_dead_letters_guard_fk_restrict_and_missing_parent_abort(): void
    {
        $m = $this->mig('2026_12_10_000001_create_suzu_gov_projection_dead_letters_table.php');
        // F-D-04-05: already exists -> no-op.
        $m->up();
        $this->assertTrue(Schema::hasTable('suzu_gov_projection_dead_letters'));

        Schema::drop('suzu_gov_projection_dead_letters');
        $m->up();
        $this->assertTrue(Schema::hasTable('suzu_gov_projection_dead_letters'));
        // F-D-04-06: FK must be RESTRICT, not CASCADE.
        $fks = DB::select("PRAGMA foreign_key_list('suzu_gov_projection_dead_letters')");
        $this->assertNotEmpty($fks);
        $this->assertSame('RESTRICT', strtoupper((string) $fks[0]->on_delete));

        // Missing FK parent -> loud abort, no table created.
        Schema::drop('suzu_gov_projection_dead_letters');
        Schema::drop('suzu_gov_applied_batches');
        try {
            $m->up();
            $this->fail('up() must abort when suzu_gov_applied_batches is missing');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('suzu_gov_applied_batches', $e->getMessage());
        }
        $this->assertFalse(Schema::hasTable('suzu_gov_projection_dead_letters'));
    }

    public function test_multi_table_creates_complete_after_partial_failure(): void
    {
        // F-D-04-08: drop two of six, re-run completes the set; re-run again is a no-op.
        Schema::drop('browse_stage_rows');
        Schema::drop('browse_facts');
        $log3 = $this->mig('2026_12_11_000001_create_log3_browse_tables.php');
        $log3->up();
        foreach (['browse_dests', 'browse_facts', 'browse_ingest_log', 'browse_stage_parts', 'browse_stage_rows', 'browse_repair_requests'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $log3->up();

        // F-D-04-37: same for the pool registry (nine tables).
        Schema::drop('pool_labels');
        Schema::drop('pool_cohorts');
        $pool = $this->mig('2026_12_19_000001_create_pool_registry_tables.php');
        $pool->up();
        foreach (['pool_parent_domains', 'pool_cohorts', 'pool_cohort_members', 'pool_labels', 'pool_label_events', 'pool_sentinel_signals', 'pool_circuit_breakers', 'pool_work_orders', 'pool_mint_batches'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $pool->up();
    }

    public function test_totp_up_idempotent_and_down_archives_instead_of_dropping(): void
    {
        $m = $this->mig('2026_12_15_000001_create_admin_totp_tables.php');
        $m->up(); // F-D-04-12 no-op re-run

        DB::table('admin_totp_credentials')->insert([
            'user_id' => 1,
            'secret_encrypted' => 'ciphertext',
            'enabled' => 1,
            'confirmed_at' => 1700000000,
            'last_used_step' => null,
            'created_at' => 1700000000,
            'updated_at' => 1700000000,
        ]);

        // F-D-04-13: down() archives; credentials survive verbatim.
        $m->down();
        $this->assertFalse(Schema::hasTable('admin_totp_credentials'));
        $this->assertTrue(Schema::hasTable('admin_totp_credentials_arc_20261215000001'));
        $this->assertSame('ciphertext', DB::table('admin_totp_credentials_arc_20261215000001')->value('secret_encrypted'));

        // up() recreates live tables; a second down() uses ordinal 2.
        $m->up();
        $this->assertTrue(Schema::hasTable('admin_totp_credentials'));
        $m->down();
        $this->assertTrue(Schema::hasTable('admin_totp_credentials_arc_20261215000001_2'));
    }

    public function test_balance_logs_backfill_runs_when_table_preexists(): void
    {
        // F-D-04-16: table exists (RefreshDatabase created it) but the
        // user was created afterwards, so no opening row exists. The
        // old $created gate would skip the backfill forever.
        $user = $this->makeUser(4242);
        $this->assertSame(0, DB::table('suzu_balance_logs')->where('user_id', $user)->count());

        $m = $this->mig('2026_12_16_000003_create_suzu_balance_logs_table.php');
        $m->up();
        $row = DB::table('suzu_balance_logs')->where('user_id', $user)->where('source_type', 'opening_snapshot')->first();
        $this->assertNotNull($row);
        $this->assertSame(4242, (int) $row->delta);
        $this->assertSame(4242, (int) $row->balance_after);

        // Re-run: still exactly one opening row (idempotency key).
        $m->up();
        $this->assertSame(1, DB::table('suzu_balance_logs')->where('user_id', $user)->where('source_type', 'opening_snapshot')->count());
    }

    public function test_commission_unique_check_rejects_same_name_non_unique_index(): void
    {
        $table = 'v2_commission_log';
        // Replace the genuine unique with a same-name NON-unique impostor.
        Schema::table($table, fn (Blueprint $t) => $t->dropUnique('v2_commission_log_trade_level_unique'));
        Schema::table($table, fn (Blueprint $t) => $t->index(['trade_no', 'level'], 'v2_commission_log_trade_level_unique'));
        $impostor = $this->indexByName($table, 'v2_commission_log_trade_level_unique');
        $this->assertNotNull($impostor);
        $this->assertEmpty($impostor['unique']);

        $this->mig('2026_12_16_000004_make_v2_commission_log_level_not_null.php')->up();

        $fixed = $this->indexByName($table, 'v2_commission_log_trade_level_unique');
        $this->assertNotNull($fixed);
        $this->assertNotEmpty($fixed['unique']);
        $this->assertSame(['trade_no', 'level'], $fixed['columns']);
    }

    public function test_guest_identity_down_archives_with_ordinals_and_frees_index_names(): void
    {
        $m = $this->mig('2026_12_18_000001_create_v2_guest_identity_table.php');
        DB::table('v2_guest_identity')->insert([
            'user_id' => 9, 'email' => 'guest@example.test', 'created_at' => 1, 'updated_at' => 1,
        ]);
        $m->down();
        $this->assertTrue(Schema::hasTable('v2_guest_identity_arc_20261218000001'));
        $this->assertSame(1, DB::table('v2_guest_identity_arc_20261218000001')->count());
        // Original index names were renamed away on the archive.
        $archiveIndexNames = collect(Schema::getIndexes('v2_guest_identity_arc_20261218000001'))->pluck('name')->all();
        $this->assertNotContains('v2_guest_identity_user_uq', $archiveIndexNames);
        $this->assertNotContains('v2_guest_identity_email_idx', $archiveIndexNames);

        // Second cycle: up() recreates (index names free), down() uses ordinal 2 instead of failing.
        $m->up();
        $this->assertTrue(Schema::hasTable('v2_guest_identity'));
        $m->down();
        $this->assertTrue(Schema::hasTable('v2_guest_identity_arc_20261218000001_2'));
    }

    public function test_telegram_dedup_audits_cleared_bindings_and_impostor_index_is_replaced(): void
    {
        $table = 'v2_user';
        // F-D-04-41 setup: replace genuine unique with same-name non-unique impostor.
        Schema::table($table, fn (Blueprint $t) => $t->dropUnique('v2_user_telegram_id_unique'));
        Schema::table($table, fn (Blueprint $t) => $t->index('telegram_id', 'v2_user_telegram_id_unique'));

        $keeper = $this->makeUser(0, '555001');
        $dup = $this->makeUser(0, '555001');
        $solo = $this->makeUser(0, '777001');

        $this->mig('2026_12_20_000001_add_unique_index_to_v2_user_telegram_id.php')->up();

        // Constraint really landed as UNIQUE over telegram_id.
        $idx = $this->indexByName($table, 'v2_user_telegram_id_unique');
        $this->assertNotNull($idx);
        $this->assertNotEmpty($idx['unique']);
        $this->assertSame(['telegram_id'], $idx['columns']);

        // Earliest binding kept, duplicate nulled, solo untouched.
        $this->assertSame('555001', (string) DB::table($table)->where('id', $keeper)->value('telegram_id'));
        $this->assertNull(DB::table($table)->where('id', $dup)->value('telegram_id'));
        $this->assertSame('777001', (string) DB::table($table)->where('id', $solo)->value('telegram_id'));

        // F-D-04-40: the cleared binding is preserved in the audit table.
        $this->assertTrue(Schema::hasTable('v2_user_telegram_dedup_audit'));
        $audit = DB::table('v2_user_telegram_dedup_audit')->where('user_id', $dup)->first();
        $this->assertNotNull($audit);
        $this->assertSame('555001', (string) $audit->telegram_id);
        $this->assertSame($keeper, (int) $audit->kept_user_id);
    }

    public function test_backfill_skips_users_with_existing_ledger_rows(): void
    {
        // F-D-04-43: user whose ledger already started (a real row, no
        // opening row) must NOT get a synthetic opening row.
        $started = $this->makeUser(1000);
        DB::table('suzu_balance_logs')->insert([
            'user_id' => $started,
            'delta' => 300,
            'balance_after' => 1000,
            'source_type' => 'payment_credit',
            'source_ref' => 'order:1',
            'idempotency_key' => 'payment_credit:order:1',
            'created_at' => time(),
        ]);
        $empty = $this->makeUser(2000);

        $this->mig('2026_12_20_000001_backfill_suzu_balance_logs_opening_snapshots.php')->up();

        $this->assertSame(0, DB::table('suzu_balance_logs')->where('user_id', $started)->where('source_type', 'opening_snapshot')->count());
        $this->assertSame(300, (int) DB::table('suzu_balance_logs')->where('user_id', $started)->sum('delta'));
        $this->assertSame(1, DB::table('suzu_balance_logs')->where('user_id', $empty)->where('source_type', 'opening_snapshot')->count());
        $this->assertSame(2000, (int) DB::table('suzu_balance_logs')->where('user_id', $empty)->sum('delta'));
    }

    public function test_relay_guard_replaces_same_name_non_unique_impostor(): void
    {
        $table = 'suzu_enterprise_inventory_rules';
        Schema::table($table, fn (Blueprint $t) => $t->dropUnique('ent_rules_entry_uniq'));
        Schema::table($table, fn (Blueprint $t) => $t->index('provider', 'ent_rules_entry_uniq'));
        $impostor = $this->indexByName($table, 'ent_rules_entry_uniq');
        $this->assertNotNull($impostor);
        $this->assertEmpty($impostor['unique']);

        $this->mig('2026_12_20_000002_guard_ent_r2_relay_bindings_rollback_unique.php')->up();

        $fixed = $this->indexByName($table, 'ent_rules_entry_uniq');
        $this->assertNotNull($fixed);
        $this->assertNotEmpty($fixed['unique']);
        $this->assertSame(['provider', 'public_entry_port', 'role_key'], $fixed['columns']);
    }

    public function test_migrations_table_seeder_is_idempotent(): void
    {
        // F-D-04-51/52: running the seeder twice must not fail on
        // hard-coded ids and must leave exactly one row per name.
        // R2-P2-C-DB-12 renamed the seeder class/file to
        // LegacyMigrationsTableSeeder (upstream-fingerprint cleanup);
        // the production caller (MigrateFromV2b) uses the new name and
        // the seeder body is the F-D-04-51/52 one this test targets.
        $seeder = new \Database\Seeders\LegacyMigrationsTableSeeder();
        $seeder->run();
        $seeder->run();
        $names = [
            '2019_08_19_000000_create_failed_jobs_table',
            '2023_08_07_205816_create_v2_commission_log_table',
            '2023_08_07_205816_create_v2_user_table',
        ];
        foreach ($names as $name) {
            $this->assertSame(1, DB::table('migrations')->where('migration', $name)->count(), $name);
        }
        $total = DB::table('migrations')->where('migration', 'like', '2023_08_07_205816_%')->count();
        $this->assertSame(23, $total);
    }
}
