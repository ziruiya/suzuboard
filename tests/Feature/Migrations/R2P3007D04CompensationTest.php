<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-007 (audit batch D-04) compensation drills - isolated
 * sqlite :memory: only, via RefreshDatabase; never a real database.
 *
 * - F-D-04-14: payment verification events gain attempt/provider indexes.
 * - F-D-04-39: at most one RUNNING mint batch per parent domain (schema).
 * - F-D-04-38: at most one ACTIVE cohort membership per user (schema),
 *   historical left rows stay legal.
 * - F-D-04-24: v2_shard_move gains created_at, backfilled from the
 *   earliest lifecycle timestamp; the service stamps new rows.
 * - F-D-04-25..32: the shard-settings cache re-flush migration runs
 *   its up()/down() without throwing even with no Redis reachable,
 *   and logs failures instead of swallowing them (source pin).
 * - F-D-04-50: DatabaseSeeder no longer carries the commented-out
 *   UsersTableSeeder call (source pin).
 */
class R2P3007D04CompensationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    // ---------- F-D-04-14 ----------

    public function test_payment_verification_events_attempt_provider_indexes(): void
    {
        $migration = $this->migration('2026_12_23_000401_add_attempt_provider_indexes_to_payment_verification_events.php');

        $this->assertTrue(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_attempt_idx'));
        $this->assertTrue(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_provider_idx'));

        $migration->down();
        $this->assertFalse(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_attempt_idx'));
        $this->assertFalse(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_provider_idx'));

        $migration->up();
        $this->assertTrue(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_attempt_idx'));
        // Idempotent re-run.
        $migration->up();
        $this->assertTrue(Schema::hasIndex('suzu_payment_verification_events', 'payment_events_provider_idx'));
    }

    // ---------- F-D-04-39 ----------

    public function test_mint_batches_single_running_per_domain_enforced(): void
    {
        $migration = $this->migration('2026_12_23_000402_enforce_single_running_mint_batch_per_domain.php');

        $insert = fn (int $domain, string $status) => DB::table('pool_mint_batches')->insert([
            'parent_domain_id' => $domain, 'requested_count' => 5, 'minted_count' => 0,
            'status' => $status, 'started_at' => '2026-12-20 00:00:00',
            'created_at' => '2026-12-20 00:00:00', 'updated_at' => '2026-12-20 00:00:00',
        ]);

        $insert(1, 'RUNNING');
        $insert(1, 'COMPLETED');
        $insert(2, 'RUNNING');

        $rejected = false;
        try {
            $insert(1, 'RUNNING');
        } catch (QueryException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'second RUNNING batch for the same domain must be rejected');

        // down() lifts the constraint; up() refuses while duplicates exist.
        $migration->down();
        $insert(1, 'RUNNING');
        $threw = false;
        try {
            $migration->up();
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'F-D-04-39');
        }
        $this->assertTrue($threw, 'up() must abort on pre-existing duplicate RUNNING batches');
        $running = DB::table('pool_mint_batches')->where('parent_domain_id', 1)->where('status', 'RUNNING')->pluck('id');
        DB::table('pool_mint_batches')->where('id', $running->last())->delete();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('pool_mint_batches', 'running_parent_domain_id'));
    }

    // ---------- F-D-04-38 ----------

    public function test_cohort_members_single_active_membership_enforced(): void
    {
        $migration = $this->migration('2026_12_23_000403_enforce_single_active_cohort_membership.php');

        $insert = fn (int $cohort, int $user, ?string $leftAt) => DB::table('pool_cohort_members')->insert([
            'cohort_id' => $cohort, 'user_id' => $user, 'joined_at' => '2026-12-20 00:00:00',
            'left_at' => $leftAt, 'created_at' => '2026-12-20 00:00:00', 'updated_at' => '2026-12-20 00:00:00',
        ]);

        $insert(1, 7, null);
        $insert(1, 7, '2026-12-21 00:00:00'); // historical left row for same pair: legal

        $rejected = false;
        try {
            $insert(2, 7, null); // second ACTIVE membership, another cohort
        } catch (QueryException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'second active membership for the same user must be rejected');

        // After leaving, a fresh active membership is legal again.
        DB::table('pool_cohort_members')->where('user_id', 7)->whereNull('left_at')
            ->update(['left_at' => '2026-12-22 00:00:00']);
        $insert(2, 7, null);
        $this->assertSame(1, DB::table('pool_cohort_members')->where('user_id', 7)->whereNull('left_at')->count());

        // down() lifts, up() precheck refuses on duplicates.
        $migration->down();
        $insert(3, 7, null);
        $threw = false;
        try {
            $migration->up();
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'F-D-04-38');
        }
        $this->assertTrue($threw, 'up() must abort on pre-existing duplicate active memberships');
    }

    // ---------- F-D-04-24 ----------

    public function test_shard_move_created_at_backfill_and_service_stamp(): void
    {
        $migration = $this->migration('2026_12_23_000404_add_created_at_to_v2_shard_move.php');

        $this->assertTrue(Schema::hasColumn('v2_shard_move', 'created_at'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('v2_shard_move', 'created_at'));

        $base = ['user_id' => 5, 'from_shard_id' => 1, 'to_shard_id' => 2, 'state' => 'prepared', 'actor' => 'system'];
        DB::table('v2_shard_move')->insert($base + ['prepared_at' => 111, 'committed_at' => 222, 'converged_at' => null]);
        DB::table('v2_shard_move')->insert($base + ['prepared_at' => null, 'committed_at' => 333, 'converged_at' => null]);
        DB::table('v2_shard_move')->insert($base + ['prepared_at' => null, 'committed_at' => null, 'converged_at' => null]);

        $migration->up();
        $values = DB::table('v2_shard_move')->orderBy('id')->pluck('created_at')->all();
        $this->assertSame([111, 333, null], array_map(fn ($v) => $v === null ? null : (int) $v, $values));

        // Idempotent: a service-stamped value is never overwritten.
        DB::table('v2_shard_move')->where('id', 1)->update(['created_at' => 999]);
        $migration->up();
        $this->assertSame(999, (int) DB::table('v2_shard_move')->where('id', 1)->value('created_at'));

        $service = file_get_contents(app_path('Services/Shard/ShardMoveService.php'));
        $this->assertStringContainsString('$move->created_at = time();', $service);
    }

    // ---------- F-D-04-25..32 ----------

    public function test_shard_settings_cache_reflush_logs_instead_of_swallowing(): void
    {
        $migration = $this->migration('2026_12_23_000405_reflush_shard_settings_cache_with_logging.php');

        // No Redis is reachable in the test environment: up()/down()
        // must complete (the failure is logged, not thrown, and not
        // silently swallowed either - see the source pins below).
        $migration->up();
        $migration->down();
        $this->assertTrue(true);

        $source = file_get_contents(database_path('migrations/2026_12_23_000405_reflush_shard_settings_cache_with_logging.php'));
        $this->assertStringContainsString('Log::warning(', $source);
        $this->assertStringContainsString("'exception' => \$e::class", $source);
    }

    // ---------- F-D-04-50 ----------

    public function test_database_seeder_has_no_commented_dead_call(): void
    {
        $source = file_get_contents(database_path('seeders/DatabaseSeeder.php'));
        $this->assertStringNotContainsString('UsersTableSeeder', $source);
    }
}
