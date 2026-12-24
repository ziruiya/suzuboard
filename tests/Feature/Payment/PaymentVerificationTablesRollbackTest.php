<?php

namespace Tests\Feature\Payment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F-PAY-1: migration 2026_12_15_000001 creates the append-only payment
 * verification evidence table and the transaction binding table. Its
 * down() must never destroy their rows: a rollback archives both tables
 * by rename ("<table>_arc_20261215000001", numeric suffix when taken)
 * with rows intact and indexes renamed alongside. This replaces the
 * former drop-based down() that hid behind an
 * "approval: PENDING-OWNER" exemption note.
 */
class PaymentVerificationTablesRollbackTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS = 'suzu_payment_verification_events';
    private const BINDINGS = 'suzu_payment_txn_bindings';
    private const EVENTS_ARCHIVE = 'suzu_payment_verification_events_arc_20261215000001';
    private const BINDINGS_ARCHIVE = 'suzu_payment_txn_bindings_arc_20261215000001';

    private function loadMigration(): object
    {
        return require database_path(
            'migrations/2026_12_15_000001_create_payment_verification_tables.php'
        );
    }

    private function insertEvent(string $tradeNo, string $verdict = 'VERIFIED_PAID'): void
    {
        DB::table(self::EVENTS)->insert([
            'verification_id' => (string) Str::uuid(),
            'order_id' => 101,
            'attempt_id' => 55,
            'provider_id' => 7,
            'merchant_id' => '1002',
            'upstream_trade_no' => $tradeNo,
            'channel_type' => 'alipay',
            'amount_cents' => 2900,
            'currency_contract' => 'CNY',
            'source' => 'QUERY',
            'verdict' => $verdict,
            'raw_digest' => str_repeat('a', 64),
            'detail' => json_encode(['case' => 'rollback']),
            'verified_at' => 1765760400,
            'created_at' => 1765760400,
            'updated_at' => 1765760400,
        ]);
    }

    private function insertBinding(string $tradeNo): void
    {
        DB::table(self::BINDINGS)->insert([
            'namespace' => '3:1002',
            'upstream_trade_no' => $tradeNo,
            'order_id' => 101,
            'attempt_id' => 55,
            'verification_id' => (string) Str::uuid(),
            'created_at' => 1765760400,
            'updated_at' => 1765760400,
        ]);
    }

    public function test_down_archives_both_tables_with_rows_and_indexes_intact(): void
    {
        $this->insertEvent('TRADE-A');
        $this->insertEvent('TRADE-B', 'REJECTED_SIGNATURE');
        $this->insertBinding('TRADE-A');

        $this->loadMigration()->down();

        $this->assertFalse(Schema::hasTable(self::EVENTS));
        $this->assertFalse(Schema::hasTable(self::BINDINGS));
        $this->assertTrue(Schema::hasTable(self::EVENTS_ARCHIVE));
        $this->assertTrue(Schema::hasTable(self::BINDINGS_ARCHIVE));

        $events = DB::table(self::EVENTS_ARCHIVE)->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame('TRADE-A', $events[0]->upstream_trade_no);
        $this->assertSame('VERIFIED_PAID', $events[0]->verdict);
        $this->assertSame(2900, (int) $events[0]->amount_cents);
        $this->assertSame('TRADE-B', $events[1]->upstream_trade_no);
        $this->assertSame('REJECTED_SIGNATURE', $events[1]->verdict);

        $bindings = DB::table(self::BINDINGS_ARCHIVE)->get();
        $this->assertCount(1, $bindings);
        $this->assertSame('3:1002', $bindings[0]->namespace);
        $this->assertSame('TRADE-A', $bindings[0]->upstream_trade_no);

        // The binding table's unique key survives the rollback, renamed
        // alongside its table ("_arc1" for the first archive cycle), so
        // an archived binding still cannot be duplicated in the archive.
        $unique = collect(Schema::getIndexes(self::BINDINGS_ARCHIVE))
            ->firstWhere('name', 'payment_namespace_txn_arc1');
        $this->assertNotNull($unique);
        $this->assertTrue($unique['unique']);
    }

    public function test_down_is_a_noop_when_tables_are_already_archived(): void
    {
        $this->insertEvent('TRADE-A');
        $this->insertBinding('TRADE-A');
        $migration = $this->loadMigration();

        $migration->down();
        $this->assertTrue(Schema::hasTable(self::EVENTS_ARCHIVE));

        // A repeated rollback (or a rollback on a database that never
        // migrated up) must not fail and must not touch the archive.
        $migration->down();

        $this->assertTrue(Schema::hasTable(self::EVENTS_ARCHIVE));
        $this->assertSame(1, DB::table(self::EVENTS_ARCHIVE)->count());
        // F-TP-14-26: the no-op promise covers BOTH archives and the
        // archived rows' content, not only the events row count.
        $this->assertTrue(Schema::hasTable(self::BINDINGS_ARCHIVE));
        $this->assertSame(1, DB::table(self::BINDINGS_ARCHIVE)->count());
        $event = DB::table(self::EVENTS_ARCHIVE)->first();
        $this->assertSame('TRADE-A', $event->upstream_trade_no);
        $this->assertSame('VERIFIED_PAID', $event->verdict);
        $this->assertSame(2900, (int) $event->amount_cents);
        $this->assertSame('CNY', $event->currency_contract);
        $binding = DB::table(self::BINDINGS_ARCHIVE)->first();
        $this->assertSame('3:1002', $binding->namespace);
        $this->assertSame('TRADE-A', $binding->upstream_trade_no);
        $this->assertSame(101, (int) $binding->order_id);
    }

    public function test_up_recreates_live_tables_after_an_archiving_down(): void
    {
        $this->insertEvent('TRADE-A');
        $this->insertBinding('TRADE-A');
        $migration = $this->loadMigration();

        $migration->down();
        $migration->up();

        $this->assertTrue(Schema::hasTable(self::EVENTS));
        $this->assertTrue(Schema::hasTable(self::BINDINGS));
        $this->assertSame(0, DB::table(self::EVENTS)->count());
        $this->assertSame(0, DB::table(self::BINDINGS)->count());

        // The archived evidence is untouched by the re-migration.
        $this->assertSame(1, DB::table(self::EVENTS_ARCHIVE)->count());
        $this->assertSame(1, DB::table(self::BINDINGS_ARCHIVE)->count());
    }

    public function test_a_second_rollback_cycle_uses_a_suffixed_archive_name(): void
    {
        $migration = $this->loadMigration();

        $this->insertEvent('TRADE-FIRST');
        $this->insertBinding('TRADE-FIRST');
        $migration->down();
        $migration->up();
        $this->insertEvent('TRADE-SECOND');
        $this->insertBinding('TRADE-SECOND');
        $migration->down();

        $this->assertFalse(Schema::hasTable(self::EVENTS));
        $first = DB::table(self::EVENTS_ARCHIVE)->pluck('upstream_trade_no')->all();
        $second = DB::table(self::EVENTS_ARCHIVE . '_2')->pluck('upstream_trade_no')->all();
        $this->assertSame(['TRADE-FIRST'], $first);
        $this->assertSame(['TRADE-SECOND'], $second);
        // F-TP-14-25: the second cycle must archive the bindings table
        // under its own suffixed name too, rows intact, with the unique
        // index renamed alongside ("_arc2" for the second cycle).
        $this->assertFalse(Schema::hasTable(self::BINDINGS));
        $bindingsFirst = DB::table(self::BINDINGS_ARCHIVE)->pluck('upstream_trade_no')->all();
        $bindingsSecond = DB::table(self::BINDINGS_ARCHIVE . '_2')->pluck('upstream_trade_no')->all();
        $this->assertSame(['TRADE-FIRST'], $bindingsFirst);
        $this->assertSame(['TRADE-SECOND'], $bindingsSecond);
        $unique = collect(Schema::getIndexes(self::BINDINGS_ARCHIVE . '_2'))
            ->firstWhere('name', 'payment_namespace_txn_arc2');
        $this->assertNotNull($unique);
        $this->assertTrue($unique['unique']);
    }
}
