<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P2-004 (module D-03, second-wave P2 tier 2): regression pins for
 * the 23 findings fixed in this batch. Each test invokes the migration
 * object directly against the fully migrated test schema, in the style
 * of CommissionLogLevelMigrationTest.
 */
class R2P2004MigrationFixTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): object
    {
        return require database_path('migrations/' . $file);
    }

    public function test_f_d_03_01_commission_level_migration_refuses_silent_skip_when_table_missing(): void
    {
        Schema::drop('v2_commission_log');
        $this->expectException(RuntimeException::class);
        $this->migration('2026_11_26_000012_add_level_to_v2_commission_log.php')->up();
    }

    public function test_f_d_03_03_withdrawal_amount_must_be_positive(): void
    {
        foreach ([0, -500] as $bad) {
            try {
                DB::table('suzu_commission_withdrawals')->insert([
                    'user_id' => 1, 'reference' => 'wd-bad-' . $bad, 'amount_cents' => $bad,
                    'method' => 'bank', 'account' => 'x', 'status' => 'pending',
                ]);
                $this->fail("amount_cents={$bad} was accepted");
            } catch (QueryException) {
            }
        }
        DB::table('suzu_commission_withdrawals')->insert([
            'user_id' => 1, 'reference' => 'wd-ok', 'amount_cents' => 100,
            'method' => 'bank', 'account' => 'x', 'status' => 'pending',
        ]);
        $this->assertSame(1, DB::table('suzu_commission_withdrawals')->count());
    }

    public function test_f_d_03_05_attempt_callback_no_is_unique_but_nulls_repeat(): void
    {
        $row = ['order_id' => 1, 'payment_id' => 1, 'handling_amount' => 0, 'payable_cents' => 100];
        DB::table('suzu_order_payment_attempts')->insert($row + ['callback_no' => 'txn-1']);
        try {
            DB::table('suzu_order_payment_attempts')->insert($row + ['callback_no' => 'txn-1']);
            $this->fail('duplicate callback_no on attempts was accepted');
        } catch (QueryException) {
        }
        DB::table('suzu_order_payment_attempts')->insert($row + ['callback_no' => null]);
        DB::table('suzu_order_payment_attempts')->insert($row + ['callback_no' => null]);
        $this->assertSame(3, DB::table('suzu_order_payment_attempts')->count());
    }

    public function test_f_d_03_06_pending_checks_down_gate(): void
    {
        $m = $this->migration('2026_11_26_000015_create_suzu_traffic_pending_checks.php');
        DB::table('suzu_traffic_pending_checks')->insert(['user_id' => 7, 'created_at' => 1, 'version' => 1]);
        try {
            $m->down();
            $this->fail('down() dropped a table with unconsumed check events');
        } catch (RuntimeException) {
        }
        $this->assertTrue(Schema::hasTable('suzu_traffic_pending_checks'));
        DB::table('suzu_traffic_pending_checks')->delete();
        $m->down();
        $this->assertFalse(Schema::hasTable('suzu_traffic_pending_checks'));
    }

    public function test_f_d_03_09_retry_down_refuses_to_resurrect_unrecoverable(): void
    {
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => str_repeat('a', 64), 'server_id' => 1, 'processor' => 'p',
            'created_at' => 1, 'status' => 'unrecoverable',
        ]);
        try {
            $this->migration('2026_11_27_000003_add_retry_schedule_to_suzu_traffic_batches.php')->down();
            $this->fail('down() proceeded over unrecoverable batches');
        } catch (RuntimeException) {
        }
        $this->assertSame('unrecoverable', DB::table('suzu_traffic_batches')->value('status'));
    }

    public function test_f_d_03_10_tombstone_key_allows_two_rule_ids_per_code(): void
    {
        $base = ['machine_id' => 1, 'rule_code' => 'R1', 'deleted_at' => 100];
        DB::table('suzu_relay_rule_tombstones')->insert($base + ['rule_id' => 10]);
        DB::table('suzu_relay_rule_tombstones')->insert($base + ['rule_id' => 11]);
        $this->assertSame(2, DB::table('suzu_relay_rule_tombstones')->count());
        $this->expectException(QueryException::class);
        DB::table('suzu_relay_rule_tombstones')->insert($base + ['rule_id' => 10]);
    }

    public function test_f_d_03_11_log0_down_gate(): void
    {
        DB::table('log_entries')->insert([
            'provider' => 'p', 'entry_key' => 'k1', 'kind' => 'direct',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        $this->expectException(RuntimeException::class);
        $this->migration('2026_11_28_000001_create_log0_diagnostic_tables.php')->down();
    }

    public function test_f_d_03_13_isolate_down_precheck_blocks_before_ddl(): void
    {
        DB::table('log_entries')->insert([
            'provider' => 'p', 'entry_key' => 'k1', 'kind' => 'direct',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        $entryId = DB::table('log_entries')->value('entry_id');
        foreach (['contract', 'manual_check'] as $prov) {
            DB::table('log_entry_mappings')->insert([
                'entry_id' => $entryId, 'entry_ip' => '127.0.0.1', 'backend_node_id' => 1,
                'backend_port' => 80, 'valid_from' => '2026-01-01 00:00:00',
                'provenance' => $prov, 'mapping_confidence' => 'MAPPED_UNIQUE',
                'created_by' => 'test', 'created_at' => '2026-01-01 00:00:00',
            ]);
        }
        try {
            $this->migration('2026_11_28_000002_isolate_log0_diagnostic_records.php')->down();
            $this->fail('down() proceeded over multi-provenance mappings');
        } catch (RuntimeException) {
        }
        // Nothing ran: the new unique and the added columns are all still there.
        $this->assertTrue(Schema::hasColumn('log_entry_mappings', 'provenance'));
        $this->assertTrue(Schema::hasColumn('log_probe_results', 'report_digest'));
    }

    public function test_f_d_03_15_gov_usage_down_gate(): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => 1, 'node_id' => 1, 'batch_identity' => 'b1',
            'collected_from' => 0, 'collected_to' => 1, 'bytes_up' => 1, 'bytes_down' => 1,
            'accounted_at' => 1, 'projected_at' => 1,
        ]);
        $this->expectException(RuntimeException::class);
        $this->migration('2026_11_28_000004_create_suzu_gov_usage_projection.php')->down();
    }

    public function test_f_d_03_23_probe_runs_entry_id_not_null_and_down_precheck(): void
    {
        $notNull = collect(DB::select("PRAGMA table_info(autoheal_probe_runs)"))
            ->firstWhere('name', 'entry_id');
        $this->assertSame(1, (int) $notNull->notnull, 'entry_id must be NOT NULL so the unique key constrains every row');

        foreach ([5, 6] as $entryId) {
            DB::table('autoheal_probe_runs')->insert([
                'probe_point' => 'p1', 'entry_id' => $entryId,
                'scheduled_at' => '2026-01-01 00:00:00', 'status' => 'planned',
            ]);
        }
        $this->expectException(RuntimeException::class);
        $this->migration('2026_11_29_000002_probe_runs_per_entry.php')->down();
    }

    public function test_f_d_03_25_prev_token_is_stored_only_as_hash(): void
    {
        $this->assertTrue(Schema::hasColumn('v2_user', 'prev_token_hash'));
        $this->assertFalse(Schema::hasColumn('v2_user', 'prev_token'));
    }

    public function test_f_d_03_26_speed_audit_has_actor_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('suzu_gov_speed_audit', 'actor_type'));
        $this->assertTrue(Schema::hasColumn('suzu_gov_speed_audit', 'actor_id'));
    }

    public function test_f_d_03_27_rotation_guard_up_is_reentrant_and_prechecks_duplicates(): void
    {
        $m = $this->migration('2026_11_30_000002_subtoken_rotation_guard.php');
        $m->up(); // already-applied state: must be a no-op, not a PK conflict
        $this->assertSame(1, DB::table('suzu_token_rotation_guard')->count());

        Schema::table('v2_user', fn ($t) => $t->dropUnique('v2_user_token_unique'));
        \App\Models\User::forceCreate([
            'email' => 'dup-a@example.test', 'password' => bcrypt('x'),
            'uuid' => '11111111-1111-4111-8111-111111111111', 'token' => 'dup-token-value',
        ]);
        \App\Models\User::forceCreate([
            'email' => 'dup-b@example.test', 'password' => bcrypt('x'),
            'uuid' => '22222222-2222-4222-8222-222222222222', 'token' => 'dup-token-value',
        ]);
        $this->expectException(RuntimeException::class);
        $m->up();
    }

    public function test_f_d_03_29_log3_signal_enums_are_frozen_literals(): void
    {
        $sql = (string) DB::table('sqlite_master')->where('name', 'log3_entry_mappings')->value('sql');
        foreach (['relay_machine', 'seller_entry', 'vx_provider'] as $kind) {
            $this->assertStringContainsString($kind, $sql);
        }
    }

    public function test_f_d_03_30_evidence_rows_carry_expiry(): void
    {
        $this->assertTrue(Schema::hasColumn('log3_evidence_rows', 'expires_at'));
    }

    public function test_f_d_03_32_sqlite_audit_rebuild_keeps_actor_type_check(): void
    {
        $sql = strtolower((string) DB::table('sqlite_master')->where('name', 'log3_access_audit')->value('sql'));
        $this->assertStringContainsString("check(actor_type in ('admin','agent','system','operator'))", $sql);
        $this->assertStringContainsString('adjudicate', $sql);
        // The check is live, not decorative: 'operator' (written by the
        // browse repair command) is accepted, an arbitrary value is not.
        $row = ['actor_id' => 't', 'action' => 'view', 'target_type' => 'x', 'target_id' => '1',
            'created_at' => '2026-01-01 00:00:00'];
        DB::table('log3_access_audit')->insert($row + ['actor_type' => 'operator']);
        $this->expectException(QueryException::class);
        DB::table('log3_access_audit')->insert($row + ['actor_type' => 'bogus']);
    }

    public function test_f_d_03_35_rule_snapshot_down_gate_on_overlong_rule_version(): void
    {
        DB::table('log3_investigation_cases')->insert([
            'event_id' => 1, 'event_key' => str_repeat('e', 64), 'entry_mapping_id' => 1,
            'mapping_version' => 'v1', 'window_start_utc' => '2026-01-01 00:00:00',
            'rule_version' => str_repeat('r', 100), 'reason' => 't', 'opened_by' => 'test',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        $this->expectException(RuntimeException::class);
        $this->migration('2026_12_02_000005_add_log3_case_rule_snapshot.php')->down();
    }

    public function test_f_d_03_37_corrections_down_refuses_to_rewrite_corrected_history(): void
    {
        DB::table('autoheal_root_events')->insert([
            'title' => 't', 'fault_domain' => 'BACKEND', 'status' => 'CORRECTED',
            'first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-01-01 00:00:00',
        ]);
        try {
            $this->migration('2026_12_06_000001_autoheal_sc02_corrections.php')->down();
            $this->fail('down() proceeded over CORRECTED rows');
        } catch (RuntimeException) {
        }
        $this->assertSame('CORRECTED', DB::table('autoheal_root_events')->value('status'));
        $this->assertTrue(Schema::hasTable('autoheal_corrections'));
    }
}
