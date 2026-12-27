<?php

namespace Tests\Feature\User;

use App\Models\BalanceLog;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Migrations\MigrationDestructiveGuardTest;
use Tests\TestCase;

class A015BalanceLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'a015-' . Str::random(10) . '@example.test',
            'password' => bcrypt('password'),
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

    public function test_idempotent_replay_does_not_double_credit_and_rejects_mismatched_replay(): void
    {
        $user = $this->makeUser(['balance' => 100]);
        $otherUser = $this->makeUser(['balance' => 50]);
        $service = new UserService();

        $this->assertTrue($service->addBalance($user->id, 300, 'admin_adjust', 'ticket-101', 'idem-key-101'));
        $this->assertTrue($service->addBalance($user->id, 300, 'admin_adjust', 'ticket-101', 'idem-key-101'));

        $this->assertSame(400, (int) $user->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('idempotency_key', 'idem-key-101')->count());

        // Mismatched delta or different user with same idempotency_key must not mutate balance.
        $this->assertFalse($service->addBalance($user->id, 500, 'admin_adjust', 'ticket-101', 'idem-key-101'));
        $this->assertFalse($service->addBalance($otherUser->id, 300, 'admin_adjust', 'ticket-101', 'idem-key-101'));

        $this->assertSame(400, (int) $user->fresh()->balance);
        $this->assertSame(50, (int) $otherUser->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('idempotency_key', 'idem-key-101')->count());
    }

    public function test_long_idempotency_key_truncation_remains_idempotent_and_null_keys_allow_multiple_rows(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $service = new UserService();

        $longKey = str_repeat('k', 220);
        $this->assertTrue($service->addBalance($user->id, 100, 'explicit_test', 'ref-1', $longKey));
        $this->assertTrue($service->addBalance($user->id, 100, 'explicit_test', 'ref-1', $longKey));

        $this->assertSame(100, (int) $user->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('user_id', $user->id)->count());

        // OPEN-1 adjudication (077 production semantics, chief
        // ruling): an over-long key is NOT truncated — it is stored
        // as its sha256 digest ('sha256:' . hash), so the stored
        // value is the digest of the full submitted key, and the
        // replay above still matched because the digest is
        // deterministic. Pin the actual stored value.
        $storedKey = BalanceLog::where('user_id', $user->id)->sole()->idempotency_key;
        $this->assertSame('sha256:' . hash('sha256', $longKey), $storedKey);

        // Two distinct long keys that differ only AFTER position
        // 191 stay DISTINCT under digest storage (the truncation
        // collision the 077 form abolished): the second key is a
        // fresh credit, not a replay — it lands its own row and
        // moves the balance, whatever the delta.
        $collidingKey = str_repeat('k', 191) . str_repeat('x', 29);
        $this->assertSame(220, strlen($collidingKey));
        $this->assertTrue($service->addBalance($user->id, 777, 'explicit_test', 'ref-collision', $collidingKey));
        $this->assertSame(877, (int) $user->fresh()->balance);
        $this->assertSame(2, BalanceLog::where('user_id', $user->id)->count());
        $this->assertSame('sha256:' . hash('sha256', $collidingKey),
            BalanceLog::where('user_id', $user->id)->orderByDesc('id')->first()->idempotency_key);

        // Explicit source_type without idempotency_key allows multiple nullable-key entries.
        $this->assertTrue($service->addBalance($user->id, 50, 'explicit_test', 'ref-2', null));
        $this->assertTrue($service->addBalance($user->id, 25, 'explicit_test', 'ref-3', null));
        $this->assertSame(952, (int) $user->fresh()->balance);
        $this->assertSame(4, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_unique_index_rejects_duplicate_non_null_idempotency_key(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        $service = new UserService();
        $this->assertTrue($service->addBalance($user->id, 100, 'topup', 'ref-uq', 'uq-key-1'));

        $exception = null;
        try {
            BalanceLog::forceCreate([
                'user_id' => $user->id,
                'delta' => 100,
                'balance_after' => 200,
                'source_type' => 'topup',
                'source_ref' => 'ref-uq',
                'idempotency_key' => 'uq-key-1',
            ]);
        } catch (QueryException $e) {
            $exception = $e;
        }
        $this->assertNotNull($exception, 'duplicate idempotency_key must be rejected');
        // F-TP-24-16: the rejection must be the unique constraint on
        // the idempotency_key column specifically - a QueryException
        // raised for any other reason (schema, defaults, NOT NULL)
        // must not satisfy this test, and the failed insert must
        // leave exactly the original row and balance behind.
        $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        $this->assertStringContainsString('suzu_balance_logs.idempotency_key', $exception->getMessage());
        $this->assertSame(1, BalanceLog::where('idempotency_key', 'uq-key-1')->count());
        $this->assertSame(100, (int) $user->fresh()->balance);
    }

    public function test_outer_transaction_rollback_rolls_back_both_balance_and_ledger(): void
    {
        $user = $this->makeUser(['balance' => 200]);
        $service = new UserService();

        try {
            DB::transaction(function () use ($service, $user): void {
                $this->assertTrue($service->addBalance($user->id, 500, 'order_refund', 'order-99', 'outer-rb-99'));
                throw new \RuntimeException('simulated outer failure');
            });
            $this->fail('Expected outer transaction exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated outer failure', $e->getMessage());
        }

        $this->assertSame(200, (int) $user->fresh()->balance);
        $this->assertSame(0, BalanceLog::where('idempotency_key', 'outer-rb-99')->count());
    }

    public function test_internal_ledger_failure_rolls_back_balance_without_partial_state(): void
    {
        $user = $this->makeUser(['balance' => 200]);
        $service = new UserService();

        // F-TP-24-17: the failing listener is disarmed via its own
        // flag instead of BalanceLog::flushEventListeners(), which
        // would silently remove EVERY listener on the model -
        // including ones registered by other code - and pollute
        // later tests in the same process. The sentinel listener
        // registered before it proves foreign listeners survive.
        $sentinelCalls = 0;
        BalanceLog::creating(function () use (&$sentinelCalls): void {
            $sentinelCalls++;
        });
        $armed = true;
        BalanceLog::creating(function () use (&$armed): void {
            if ($armed) {
                throw new \RuntimeException('simulated ledger failure');
            }
        });

        try {
            $service->addBalance($user->id, 500, 'order_refund', 'order-100', 'inner-fail-100');
            $this->fail('Expected internal ledger exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated ledger failure', $e->getMessage());
        } finally {
            $armed = false;
        }

        $this->assertSame(200, (int) $user->fresh()->balance);
        $this->assertSame(0, BalanceLog::where('idempotency_key', 'inner-fail-100')->count());

        // The disarmed listener must no longer throw, and the
        // sentinel must still fire: the model event wiring is
        // intact for the next test in this process.
        $this->assertTrue($service->addBalance($user->id, 10, 'order_refund', 'order-101', 'inner-ok-101'));
        $this->assertSame(210, (int) $user->fresh()->balance);
        $this->assertSame(1, BalanceLog::where('idempotency_key', 'inner-ok-101')->count());
        $this->assertGreaterThan(1, $sentinelCalls);
    }

    public function test_unidentified_caller_generates_unique_key_and_registers_caller_ref(): void
    {
        $user = $this->makeUser(['balance' => 50]);
        $service = new UserService();

        $this->assertTrue($service->addBalance($user->id, 120));
        $this->assertTrue($service->addBalance($user->id, -20));

        $logs = BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(150, (int) $user->fresh()->balance);

        foreach ($logs as $log) {
            $this->assertSame(BalanceLog::SOURCE_UNREGISTERED_CALLER, $log->source_type);
            $this->assertNotNull($log->idempotency_key);
            $this->assertStringStartsWith('auto:', $log->idempotency_key);
            $this->assertNotNull($log->source_ref);
            // F-TP-24-18: pin the traceability contract, not this
            // class name or the service exact format string. The
            // ref must carry a Class::method:line call-site shape,
            // and the recorded line must be a line of this file
            // that actually calls addBalance - i.e. the ref points
            // at the real call site, whichever class the caller
            // lives in.
            $this->assertMatchesRegularExpression('/^.+::\w+:\d+$/', (string) $log->source_ref);
            $lineNo = (int) substr((string) $log->source_ref, strrpos((string) $log->source_ref, ':') + 1);
            $sourceLines = file(__FILE__);
            $this->assertStringContainsString('addBalance', $sourceLines[$lineNo - 1] ?? '');
        }
        $this->assertNotSame($logs[0]->idempotency_key, $logs[1]->idempotency_key);
        $this->assertNotSame($logs[0]->source_ref, $logs[1]->source_ref);
    }

    public function test_insufficient_balance_returns_false_without_writing_ledger(): void
    {
        $user = $this->makeUser(['balance' => 100]);
        $service = new UserService();

        $this->assertFalse($service->addBalance($user->id, -150, 'purchase', 'order-overdraw', 'overdraw-1'));
        $this->assertSame(100, (int) $user->fresh()->balance);
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_migration_creates_opening_snapshots_for_existing_users_and_archives_non_destructively(): void
    {
        $migrationPath = database_path('migrations/2026_12_16_000003_create_suzu_balance_logs_table.php');
        $lines = file($migrationPath, FILE_IGNORE_NEW_LINES);
        // DB-06: non-destructiveness is checked here directly (literal
        // statement patterns written for this migration's contract), not
        // via another test class's scanner whose pattern list is the
        // oracle — and it is backed by the behavioural archive proof
        // below (down() archives the rows, asserted row by row).
        $code = implode("\n", $lines);
        foreach (['Schema::drop', 'dropColumn', '->delete(', '->truncate(', 'TRUNCATE TABLE', 'DELETE FROM'] as $needle) {
            $this->assertStringNotContainsString($needle, $code, "migration must not contain {$needle}");
        }

        $migration = require $migrationPath;

        // Seed pre-existing row in current table, then roll back via down() to verify archival.
        $preUser = $this->makeUser(['balance' => 77]);
        (new UserService())->addBalance($preUser->id, 23, 'pre_archive', 'ref-0', 'pre-arc-0');

        $migration->down();
        $this->assertFalse(Schema::hasTable('suzu_balance_logs'));
        $this->assertTrue(Schema::hasTable('suzu_balance_logs_arc_20261216000003'));
        $this->assertSame(1, DB::table('suzu_balance_logs_arc_20261216000003')->where('user_id', $preUser->id)->count());

        // Create existing users before up() runs (including commission_balance which must remain untouched).
        $uZero = $this->makeUser(['balance' => 0, 'commission_balance' => 500]);
        $uPos = $this->makeUser(['balance' => 1250, 'commission_balance' => 888]);
        $uHigh = $this->makeUser(['balance' => 9999, 'commission_balance' => 0]);

        $migration->up();
        $this->assertTrue(Schema::hasTable('suzu_balance_logs'));

        foreach ([$preUser->fresh(), $uZero, $uPos, $uHigh] as $u) {
            $snapshots = BalanceLog::where('user_id', $u->id)->get();
            $this->assertCount(1, $snapshots);
            $snap = $snapshots->first();
            $this->assertSame(BalanceLog::SOURCE_OPENING_SNAPSHOT, $snap->source_type);
            $this->assertSame((int) $u->balance, (int) $snap->delta);
            $this->assertSame((int) $u->balance, (int) $snap->balance_after);
            $this->assertSame('opening_snapshot:user:' . $u->id, $snap->idempotency_key);
        }

        // Verify ledger continuity from opening_snapshot across subsequent addBalance calls.
        $service = new UserService();
        $this->assertTrue($service->addBalance($uPos->id, 500, 'gift_card', 'gc-1', 'gc-1'));
        $this->assertTrue($service->addBalance($uPos->id, -200, 'order_spend', 'ord-1', 'ord-1'));
        $this->assertTrue($service->addBalance($uPos->id, 100, 'order_refund', 'ord-1', 'ord-1-ref'));

        $uPos->refresh();
        $this->assertSame(1650, (int) $uPos->balance);
        $this->assertSame(888, (int) $uPos->commission_balance);

        $rows = BalanceLog::where('user_id', $uPos->id)->orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame(1650, (int) $rows->sum('delta'));

        $running = 0;
        foreach ($rows as $row) {
            $running += (int) $row->delta;
            $this->assertSame($running, (int) $row->balance_after);
        }
        $this->assertSame((int) $uPos->balance, $running);
    }
}
