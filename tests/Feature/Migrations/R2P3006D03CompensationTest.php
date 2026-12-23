<?php

namespace Tests\Feature\Migrations;

use App\Models\CommissionWithdrawal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-006 (audit batch D-03) compensation drills - isolated
 * sqlite :memory: only, via RefreshDatabase; never a real database.
 *
 * - F-D-03-04: withdrawal account is encrypted at rest (backfill +
 *   model cast), decrypts via the model, and down() restores
 *   plaintext before shrinking the column.
 * - F-D-03-12: log_entry_mappings gains structured actor columns
 *   and both live write paths are wired to fill them.
 * - F-D-03-14: relay conflict identity unique includes
 *   first_digest; payload_digest is indexed; down() refuses while
 *   rows that the narrower legacy key cannot represent exist.
 * - F-D-03-16 / F-D-03-20 / F-D-03-31: the three CHECK installs
 *   (sqlite trigger form) reject violating writes, accept the
 *   legitimate value sets, and lift cleanly on down().
 */
class R2P3006D03CompensationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    // ---------- F-D-03-04 ----------

    public function test_withdrawal_account_encrypted_at_rest_and_roundtrips(): void
    {
        $migration = $this->migration('2026_12_23_000301_encrypt_commission_withdrawal_account.php');

        $id = (int) DB::table('suzu_commission_withdrawals')->insertGetId([
            'user_id' => 101, 'reference' => 'CW-LEGACY-1', 'amount_cents' => 5000,
            'method' => 'usdt', 'account' => 'T-LEGACY-ACCOUNT-1', 'ticket_id' => null,
            'status' => 'pending', 'created_at' => time(), 'updated_at' => time(),
        ]);

        // Backfill pass (up() is re-runnable): plaintext becomes ciphertext.
        $migration->up();
        $raw = (string) DB::table('suzu_commission_withdrawals')->where('id', $id)->value('account');
        $this->assertNotSame('T-LEGACY-ACCOUNT-1', $raw);
        $this->assertSame('T-LEGACY-ACCOUNT-1', Crypt::decryptString($raw));
        $this->assertSame('T-LEGACY-ACCOUNT-1', CommissionWithdrawal::find($id)->account);

        // Idempotent: a second pass leaves the ciphertext untouched.
        $migration->up();
        $this->assertSame($raw, (string) DB::table('suzu_commission_withdrawals')->where('id', $id)->value('account'));

        // New writes through the model are encrypted by the cast.
        $created = CommissionWithdrawal::create([
            'user_id' => 102, 'reference' => 'CW-NEW-1', 'amount_cents' => 100,
            'method' => 'usdt', 'account' => 'T-NEW-ACCOUNT-9', 'status' => 'pending',
        ]);
        $rawNew = (string) DB::table('suzu_commission_withdrawals')->where('id', $created->id)->value('account');
        $this->assertNotSame('T-NEW-ACCOUNT-9', $rawNew);
        $this->assertSame('T-NEW-ACCOUNT-9', Crypt::decryptString($rawNew));

        // down() restores plaintext in place; up() re-encrypts.
        $migration->down();
        $this->assertSame('T-LEGACY-ACCOUNT-1', (string) DB::table('suzu_commission_withdrawals')->where('id', $id)->value('account'));
        $this->assertSame('T-NEW-ACCOUNT-9', (string) DB::table('suzu_commission_withdrawals')->where('id', $created->id)->value('account'));
        $migration->up();
        $this->assertSame('T-LEGACY-ACCOUNT-1', CommissionWithdrawal::find($id)->account);
    }

    // ---------- F-D-03-12 ----------

    public function test_log_entry_mappings_actor_columns_and_wiring(): void
    {
        $migration = $this->migration('2026_12_23_000302_add_actor_columns_to_log_entry_mappings.php');

        $this->assertTrue(Schema::hasColumn('log_entry_mappings', 'actor_type'));
        $this->assertTrue(Schema::hasColumn('log_entry_mappings', 'actor_id'));

        $entryId = (int) DB::table('log_entries')->insertGetId([
            'provider' => 'p', 'entry_key' => 'k1', 'kind' => 'direct',
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        DB::table('log_entry_mappings')->insert([
            'entry_id' => $entryId, 'entry_ip' => '192.0.2.1', 'backend_node_id' => 7,
            'backend_port' => 443, 'valid_from' => '2026-12-01 00:00:00',
            'provenance' => 'manual_check', 'mapping_confidence' => 'MAPPED_UNIQUE',
            'created_by' => 'admin:42', 'actor_type' => 'admin', 'actor_id' => 42,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $row = DB::table('log_entry_mappings')->where('entry_id', $entryId)->first();
        $this->assertSame('admin', $row->actor_type);
        $this->assertSame(42, (int) $row->actor_id);

        // Both live write paths fill the structured pair.
        $controller = file_get_contents(app_path('Http/Controllers/V2/Admin/Log0Controller.php'));
        $this->assertStringContainsString("\$data['actor_type'] = 'admin';", $controller);
        $this->assertStringContainsString("\$data['actor_id'] = Auth::guard('sanctum')->id();", $controller);
        $mappings = file_get_contents(app_path('Services/Log0/Mappings.php'));
        $this->assertStringContainsString("'actor_type' => 'system',", $mappings);

        // down() drops only the added columns; up() restores them and
        // pre-compensation rows honestly stay NULL.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('log_entry_mappings', 'actor_type'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('log_entry_mappings', 'actor_type'));
        $this->assertNull(DB::table('log_entry_mappings')->where('entry_id', $entryId)->value('actor_type'));
    }

    // ---------- F-D-03-14 ----------

    private function insertConflict(int $receiptId, string $first, string $conflicting): void
    {
        DB::table('suzu_relay_traffic_conflicts')->insert([
            'receipt_id' => $receiptId, 'machine_id' => 1, 'rule_id' => 2,
            'batch_id' => 'b1', 'first_digest' => $first, 'conflicting_digest' => $conflicting,
            'count' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_relay_conflict_identity_includes_first_digest(): void
    {
        $migration = $this->migration('2026_12_23_000303_widen_relay_traffic_conflict_identity.php');
        $f1 = str_repeat('a', 64);
        $f2 = str_repeat('b', 64);
        $c = str_repeat('c', 64);

        // Same receipt + conflicting digest, different first digest:
        // two distinct conflict rows are now representable.
        $this->insertConflict(1, $f1, $c);
        $this->insertConflict(1, $f2, $c);
        $this->assertSame(2, DB::table('suzu_relay_traffic_conflicts')->count());

        // The exact triple still dedupes.
        try {
            $this->insertConflict(1, $f1, $c);
            $this->fail('exact identity triple must violate the widened unique');
        } catch (QueryException) {
            $this->assertSame(2, DB::table('suzu_relay_traffic_conflicts')->count());
        }

        $this->assertTrue(
            collect(Schema::getIndexes('suzu_relay_traffic_batches'))->contains('name', 'relay_batches_payload_digest_idx')
        );
        $service = file_get_contents(app_path('Services/Relay/RelayTrafficService.php'));
        $this->assertStringContainsString("'first_digest' => \$first, 'conflicting_digest'", $service);

        // down() refuses while rows exist that the legacy narrower
        // unique cannot represent; after merging, it restores it.
        try {
            $migration->down();
            $this->fail('down() must abort while multiple first_digest rows share the legacy key');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('F-D-03-14', $e->getMessage());
        }
        DB::table('suzu_relay_traffic_conflicts')->where('first_digest', $f2)->delete();
        $migration->down();
        try {
            $this->insertConflict(1, $f2, $c);
            $this->fail('legacy unique must reject a second first_digest for the same legacy key');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('suzu_relay_traffic_conflicts')->count());
        }
        $migration->up();
    }

    // ---------- F-D-03-16 ----------

    private function insertGovEvent(int $up, int $down): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => 5, 'node_id' => 3, 'batch_identity' => 'batch-' . uniqid(),
            'collected_from' => 100, 'collected_to' => 200,
            'bytes_up' => $up, 'bytes_down' => $down,
            'accounted_at' => 200, 'projected_at' => 200,
        ]);
    }

    public function test_gov_usage_bytes_check_rejects_negative(): void
    {
        $migration = $this->migration('2026_12_23_000304_check_gov_usage_bytes_nonnegative.php');

        $this->insertGovEvent(10, 20);
        try {
            $this->insertGovEvent(-1, 0);
            $this->fail('negative bytes_up must be rejected');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('suzu_gov_usage_events')->count());
        }
        try {
            DB::table('suzu_gov_usage_events')->update(['bytes_down' => -5]);
            $this->fail('negative bytes_down via update must be rejected');
        } catch (QueryException) {
            $this->assertSame(20, (int) DB::table('suzu_gov_usage_events')->value('bytes_down'));
        }

        $migration->down();
        $this->insertGovEvent(-1, 0);
        $this->assertSame(2, DB::table('suzu_gov_usage_events')->count());
        DB::table('suzu_gov_usage_events')->where('bytes_up', '<', 0)->delete();
        $migration->up();
    }

    // ---------- F-D-03-20 ----------

    private function insertAttempt(string $outcome): void
    {
        DB::table('suzu_enterprise_recovery_attempts')->insert([
            'kit_id' => 9, 'episode_id' => 'ep-' . uniqid(), 'round_no' => 1,
            'started_at' => '2026-12-01 00:00:00', 'outcome' => $outcome,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_recovery_outcome_check_uses_live_value_set(): void
    {
        $migration = $this->migration('2026_12_23_000305_check_recovery_attempt_outcome_values.php');

        $this->insertAttempt('PENDING');
        // DEFERRED is a live outcome (EnterpriseRecoveryAttempt::
        // OUTCOME_DEFERRED) that the audit receipt's value list missed.
        $this->insertAttempt('DEFERRED');
        try {
            $this->insertAttempt('BOGUS');
            $this->fail('out-of-set outcome must be rejected');
        } catch (QueryException) {
            $this->assertSame(2, DB::table('suzu_enterprise_recovery_attempts')->count());
        }

        $migration->down();
        $this->insertAttempt('BOGUS');
        $this->assertSame(3, DB::table('suzu_enterprise_recovery_attempts')->count());
        DB::table('suzu_enterprise_recovery_attempts')->where('outcome', 'BOGUS')->delete();
        $migration->up();
    }

    // ---------- F-D-03-31 ----------

    private function insertAudit(string $actorType, ?string $actorId): void
    {
        DB::table('log3_access_audit')->insert([
            'actor_type' => $actorType, 'actor_id' => $actorId, 'action' => 'view',
            'target_type' => 'slice', 'target_id' => '1',
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    public function test_log3_admin_actor_check(): void
    {
        $migration = $this->migration('2026_12_23_000306_check_log3_admin_actor_present.php');

        $this->insertAudit('admin', '7');
        $this->insertAudit('system', null);
        $this->insertAudit('agent', '3');
        foreach ([null, ''] as $missing) {
            try {
                $this->insertAudit('admin', $missing);
                $this->fail('admin row without actor_id must be rejected');
            } catch (QueryException) {
                $this->assertSame(3, DB::table('log3_access_audit')->count());
            }
        }

        $migration->down();
        $this->insertAudit('admin', null);
        $this->assertSame(4, DB::table('log3_access_audit')->count());
        DB::table('log3_access_audit')->where('actor_type', 'admin')->whereNull('actor_id')->delete();
        $migration->up();
    }
};
