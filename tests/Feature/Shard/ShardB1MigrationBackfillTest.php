<?php

namespace Tests\Feature\Shard;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Shard B1: migrations (schema, idempotent row 1, phase-state key, C14 unique
 * constraint, non-destructive down) and the shard:backfill command
 * (classification, dry-run read-only, audit rows, re-entrancy, never
 * overwriting existing attribution, plan NULL left pending).
 */
class ShardB1MigrationBackfillTest extends TestCase
{
    use RefreshDatabase;

    private string $lineFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lineFile = tempnam(sys_get_temp_dir(), 'b1lines');
    }

    protected function tearDown(): void
    {
        @unlink($this->lineFile);
        parent::tearDown();
    }

    private function migration(string $name): Migration
    {
        return require database_path("migrations/{$name}.php");
    }

    public function test_schema_columns_indexes_and_seed_rows(): void
    {
        foreach (['v2_server_shard', 'v2_user_shard_log', 'v2_shard_move', 'v2_shard_fulfillment_exception'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasColumns('v2_user', ['shard_id', 'shard_kind']));
        $this->assertTrue(Schema::hasColumns('v2_server', ['shard_id']));
        $this->assertTrue(Schema::hasColumns('v2_server_machine', ['shard_id', 'carries_enterprise']));
        $this->assertTrue(Schema::hasIndex('v2_user', 'idx_user_shard'));
        $this->assertTrue(Schema::hasIndex('v2_server', 'idx_server_shard_show'));
        $this->assertTrue(Schema::hasIndex('v2_user_shard_log', 'uniq_shard_log_auto_assign_order', 'unique'));

        $row = DB::table('v2_server_shard')->get();
        $this->assertCount(1, $row);
        $this->assertSame(1, (int) $row[0]->id);
        $this->assertSame('g1', $row[0]->code);
        $this->assertSame(1, (int) $row[0]->status);
        $this->assertNull($row[0]->capacity);
        $this->assertNull($row[0]->subscribe_hosts);

        $this->assertSame(['not_activated'], DB::table('v2_settings')->where('name', 'shard_activation_state')->pluck('value')->all());
    }

    public function test_new_user_columns_default_to_unassigned(): void
    {
        $id = $this->user(3, 1);
        $u = DB::table('v2_user')->find($id);
        $this->assertNull($u->shard_id);
        $this->assertSame(0, (int) $u->shard_kind);
    }

    public function test_row_one_and_phase_state_are_idempotent_and_never_overwritten(): void
    {
        DB::table('v2_server_shard')->where('id', 1)->update(['name' => 'renamed by admin', 'status' => 2]);
        DB::table('v2_settings')->where('name', 'shard_activation_state')->update(['value' => 'activated']);

        $this->migration('2026_12_18_000001_create_v2_server_shard_table')->up();
        $this->migration('2026_12_18_000004_add_shard_activation_state_setting')->up();
        $this->migration('2026_12_18_000002_add_shard_columns_to_user_server_machine')->up();

        $this->assertSame(1, DB::table('v2_server_shard')->count());
        $this->assertSame('renamed by admin', DB::table('v2_server_shard')->value('name'));
        $this->assertSame(2, (int) DB::table('v2_server_shard')->value('status'));
        $this->assertSame(['activated'], DB::table('v2_settings')->where('name', 'shard_activation_state')->pluck('value')->all());
    }

    public function test_unique_constraint_only_blocks_duplicate_auto_assign_per_order(): void
    {
        // ① same order, two auto_assign -> second rejected
        $this->log('auto_assign', 100);
        $this->assertRejected(fn () => $this->log('auto_assign', 100));
        // ② different orders auto_assign -> ok
        $this->log('auto_assign', 101);
        // ③ several order_id NULL rows of other reasons -> ok
        foreach (['backfill', 'backfill', 'admin_move', 'admin_move', 'repair', 'repair'] as $r) {
            $this->log($r, null);
        }
        // ④ same order with auto_assign and repair -> ok
        $this->log('repair', 100);
        // ⑤ same order, two repair -> ok
        $this->log('repair', 102);
        $this->log('repair', 102);
        $this->assertSame(11, DB::table('v2_user_shard_log')->count());
    }

    public function test_down_archives_audit_tables_and_up_recreates(): void
    {
        $this->log('backfill', null);
        $m = $this->migration('2026_12_18_000003_create_shard_audit_tables');
        $m->down();
        $this->assertFalse(Schema::hasTable('v2_user_shard_log'));
        $this->assertSame(1, DB::table('v2_user_shard_log_arc_20261218000003')->count());
        $m->up();
        $this->assertTrue(Schema::hasTable('v2_user_shard_log'));
        $this->log('auto_assign', 7);
        $this->assertRejected(fn () => $this->log('auto_assign', 7));
    }

    public function test_backfill_dry_run_writes_nothing_and_run_classifies(): void
    {
        $fx = $this->fixture();

        $this->assertSame(0, Artisan::call('shard:backfill', ['--dry-run' => true, '--line-ids-file' => $this->lineFile]));
        $report = Artisan::output();
        $this->assertStringContainsString('DRY-RUN', $report);
        $this->assertSame(0, DB::table('v2_user')->whereNotNull('shard_id')->count());
        $this->assertSame(0, DB::table('v2_user_shard_log')->count());
        $this->assertSame(0, DB::table('v2_server')->whereNotNull('shard_id')->count());
        $this->assertSame(0, DB::table('v2_server_machine')->whereNotNull('shard_id')->count());

        $this->assertSame(0, Artisan::call('shard:backfill', ['--line-ids-file' => $this->lineFile, '--actor' => 'b1-test-operator', '--force' => true]));
        $this->assertKind($fx['admin'], 1, 1);
        $this->assertKind($fx['paid3'], 1, 1);
        $this->assertKind($fx['paid5'], 1, 1);
        $this->assertKind($fx['paid3_expired'], 1, 1);
        $this->assertKind($fx['trial'], 1, 2);
        $this->assertKind($fx['legacy'], 1, 3);
        $this->assertKind($fx['ent6'], null, 0);
        $this->assertKind($fx['plan_null_g8'], null, 0);
        $this->assertKind($fx['plan_null_empty'], null, 0);
        $this->assertKind($fx['paid3_g8'], 1, 1);
        $this->assertKind($fx['paid3_empty'], 1, 1);
        $this->assertSame(8, (int) DB::table('v2_user')->find($fx['paid3_g8'])->group_id, 'group_id never changed');
        $this->assertNull(DB::table('v2_user')->find($fx['paid3_empty'])->group_id);

        $logs = DB::table('v2_user_shard_log')->get();
        $this->assertCount(8, $logs);
        foreach ($logs as $l) {
            $this->assertSame('backfill', $l->reason);
            $this->assertNull($l->order_id);
            $this->assertSame('b1-test-operator', $l->actor);
            $this->assertNull($l->from_shard_id);
            $this->assertSame(0, (int) $l->from_kind);
            $this->assertSame(1, (int) $l->to_shard_id);
        }
        $this->assertSame(0, DB::table('v2_user_shard_log')->whereIn('user_id', [$fx['ent6'], $fx['plan_null_g8'], $fx['plan_null_empty']])->count());

        // B3 disposition (chief-review-b1 item 4 discharged in B3):
        // fixture server 15 mirrors the stock retired line node and
        // now classifies S_LINE -> shard 1; 118 stays NULL (excluded
        // staging), so the NULL set is {52, 70, 118}.
        $this->assertSame([1, 2, 15], DB::table('v2_server')->where('shard_id', 1)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, DB::table('v2_server')->whereNull('shard_id')->count());
        $this->assertSame(2, DB::table('v2_server_machine')->where('shard_id', 1)->count());
        $this->assertSame(1, (int) DB::table('v2_server_machine')->find($fx['m_ent'])->carries_enterprise);
        $this->assertSame(0, (int) DB::table('v2_server_machine')->find($fx['m_plain'])->carries_enterprise);
    }

    public function test_backfill_rerun_is_zero_change_and_never_overwrites(): void
    {
        $fx = $this->fixture();
        $moved = $this->user(3, 1, ['shard_id' => 2, 'shard_kind' => 1]);
        $formal = $this->user(3, 1, ['shard_id' => 1, 'shard_kind' => 1]);
        $tempOnly = $this->user(5, 2, ['shard_id' => null, 'shard_kind' => 2]);

        Artisan::call('shard:backfill', ['--line-ids-file' => $this->lineFile, '--actor' => 'b1-test-operator', '--force' => true]);
        $snapshot = $this->snapshot();
        $logCount = DB::table('v2_user_shard_log')->count();

        $this->assertSame(0, Artisan::call('shard:backfill', ['--line-ids-file' => $this->lineFile, '--actor' => 'b1-test-operator', '--force' => true]));
        $this->assertStringContainsString('users changed=0 audit_rows_written=0', Artisan::output());
        $this->assertSame($snapshot, $this->snapshot());
        $this->assertSame($logCount, DB::table('v2_user_shard_log')->count());

        $this->assertKind($moved, 2, 1);
        $this->assertKind($formal, 1, 1);
        $this->assertKind($tempOnly, null, 2);
        $this->assertKind($fx['ent6'], null, 0);
        $this->assertSame(0, DB::table('v2_user_shard_log')->whereIn('user_id', [$moved, $formal, $tempOnly])->count());
    }

    public function test_backfill_refuses_conflicting_line_set_and_missing_file(): void
    {
        $fx = $this->fixture();
        file_put_contents($this->lineFile, "1,2,{$fx['s_ent']}\n");
        $this->assertSame(1, Artisan::call('shard:backfill', ['--line-ids-file' => $this->lineFile, '--actor' => 'b1-test-operator', '--force' => true]));
        $this->assertSame(1, Artisan::call('shard:backfill', ['--dry-run' => true]));
        $this->assertSame(0, DB::table('v2_user')->whereNotNull('shard_id')->count());
        $this->assertSame(0, DB::table('v2_server')->whereNotNull('shard_id')->count());
    }

    // ---- fixtures ---------------------------------------------------------

    private function fixture(): array
    {
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => '基础套餐', 'created_at' => time(), 'updated_at' => time()],
            ['id' => 2, 'name' => '高级套餐', 'created_at' => time(), 'updated_at' => time()],
            ['id' => 5, 'name' => '企业专用', 'created_at' => time(), 'updated_at' => time()],
            ['id' => 8, 'name' => '[FIXTURE] ENT-GROUP-#008', 'created_at' => time(), 'updated_at' => time()],
        ]);
        DB::table('v2_plan')->insert([
            'id' => 6, 'group_id' => 5, 'name' => 'ent', 'transfer_enable' => 1, 'show' => 0, 'sell' => 0,
            'renew' => 1, 'created_at' => time(), 'updated_at' => time(),
        ]);
        $mEnt = $this->machine();
        $mPlain = $this->machine();
        DB::table('suzu_enterprise_inventory_kits')->insert($this->kitRow(8));

        $ids = [
            'admin' => $this->user(1, 2),
            'paid3' => $this->user(3, 1),
            'paid5' => $this->user(5, 2),
            'paid3_expired' => $this->user(3, 1, ['expired_at' => time() - 86400]),
            'trial' => $this->user(4, 1, ['expired_at' => time() - 10]),
            'legacy' => $this->user(2, 1),
            'ent6' => $this->user(6, 5),
            'plan_null_g8' => $this->user(null, 8),
            'plan_null_empty' => $this->user(null, null),
            'paid3_g8' => $this->user(3, 8),
            'paid3_empty' => $this->user(3, null),
            'm_ent' => $mEnt,
            'm_plain' => $mPlain,
        ];
        $this->server(1, ['3', '2', '1'], $mPlain);
        $this->server(2, ['2'], $mEnt);
        $this->server(15, ['2'], $mPlain, 0);
        $this->server(52, ['2'], $mPlain, 1, 0);
        $this->server(70, ['8'], $mEnt, 1, 0);
        $this->server(118, [], null, 0, 0);
        $ids['s_ent'] = 70;
        file_put_contents($this->lineFile, "# test line set\n1,2\n");
        return $ids;
    }

    private function user(?int $plan, ?int $group, array $extra = []): int
    {
        static $n = 0;
        $n++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "b1-{$n}-" . uniqid() . '@example.invalid',
            'password' => bcrypt('x'),
            'uuid' => sprintf('00000000-0000-0000-0000-%012d', $n) . substr(uniqid(), -2),
            'token' => substr(md5(uniqid('', true)), 0, 32),
            'plan_id' => $plan,
            'group_id' => $group,
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
    }

    private function machine(): int
    {
        return (int) DB::table('v2_server_machine')->insertGetId([
            'name' => 'b1-m-' . uniqid(),
            'token' => substr(md5(uniqid('', true)), 0, 32),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function server(int $id, array $groups, ?int $machine, int $enabled = 1, int $show = 1): void
    {
        DB::table('v2_server')->insert([
            'id' => $id, 'type' => 'vless', 'name' => "b1-s-{$id}", 'host' => 'example.invalid', 'port' => '443',
            'server_port' => 443, 'group_ids' => json_encode($groups), 'rate' => 1, 'show' => $show,
            'enabled' => $enabled, 'machine_id' => $machine, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function kitRow(int $group): array
    {
        // purpose_id is a real column of the kits table (enterprise
        // inventory migration): assert it exists instead of adapting
        // to its absence, which would let a migration that dropped
        // the column pass this whole suite unnoticed.
        $this->assertTrue(
            Schema::hasColumn('suzu_enterprise_inventory_kits', 'purpose_id'),
            'suzu_enterprise_inventory_kits.purpose_id must exist'
        );
        return ['stock_group_id' => $group, 'sequence' => 1, 'status' => 'stock',
            'purpose_id' => 1, 'created_at' => now(), 'updated_at' => now()];
    }

    private function log(string $reason, ?int $orderId): void
    {
        DB::table('v2_user_shard_log')->insert([
            'user_id' => 1, 'from_shard_id' => null, 'to_shard_id' => 1, 'from_kind' => 0, 'to_kind' => 1,
            'reason' => $reason, 'order_id' => $orderId, 'actor' => 'system', 'created_at' => time(),
        ]);
    }

    private function assertRejected(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected the unique constraint to reject the insert');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
    }

    private function assertKind(int $userId, ?int $shard, int $kind): void
    {
        $u = DB::table('v2_user')->find($userId);
        $this->assertSame($shard, $u->shard_id === null ? null : (int) $u->shard_id, "user {$userId} shard_id");
        $this->assertSame($kind, (int) $u->shard_kind, "user {$userId} shard_kind");
    }

    private function snapshot(): array
    {
        return [
            DB::table('v2_user')->orderBy('id')->get(['id', 'shard_id', 'shard_kind', 'group_id', 'plan_id'])->map(fn ($r) => (array) $r)->all(),
            DB::table('v2_server')->orderBy('id')->get(['id', 'shard_id'])->map(fn ($r) => (array) $r)->all(),
            DB::table('v2_server_machine')->orderBy('id')->get(['id', 'shard_id', 'carries_enterprise'])->map(fn ($r) => (array) $r)->all(),
        ];
    }
}
