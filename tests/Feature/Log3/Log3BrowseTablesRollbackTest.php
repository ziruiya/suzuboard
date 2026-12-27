<?php

namespace Tests\Feature\Log3;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LOG-3 browse tables migration (2026_12_11_000001): down() must never
 * destroy the rows up() created tables for. Same ruling as the payment
 * batch down() fix (F-PAY-1): a rollback archives each of the six tables
 * by rename ("<table>_arc_20261211000001", numeric suffix when taken)
 * with rows intact and indexes renamed alongside (index names are
 * database-global on SQLite, so leaving them would block a later up()
 * from recreating the live indexes). Scope note (F-TP-08-06): this
 * suite runs on SQLite only; on production MySQL index names are
 * per-table, so the rename-collision semantics asserted here have no
 * MySQL coverage — test_driver_scope_is_explicit below makes any
 * non-SQLite run visibly incomplete instead of silently green, and a
 * MySQL rollback/re-migrate run remains a separate environment task.
 * This replaces the former
 * drop-based down() whose six drops carried no migration-guard
 * exemption and kept MigrationDestructiveGuardTest red.
 */
class Log3BrowseTablesRollbackTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'browse_dests',
        'browse_facts',
        'browse_ingest_log',
        'browse_stage_parts',
        'browse_stage_rows',
        'browse_repair_requests',
    ];

    private const ARCHIVE_SUFFIX = '_arc_20261211000001';
    private const HOUR = 1765756800; // hour aligned

    public function test_driver_scope_is_explicit(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestIncomplete(
                'F-TP-08-06: browse rollback index-rename assertions are SQLite-scoped; '
                . 'MySQL per-table index namespace semantics need a dedicated MySQL run.'
            );
        }
        $this->assertSame('sqlite', DB::connection()->getDriverName());
    }

    /**
     * The full non-primary index inventory the migration defines, per
     * table. The four tables not named in the original assertions
     * (F-TP-08-05) define no secondary indexes at all — only their
     * composite primary keys — so for them the inventory is the
     * primary key itself (name, columns), asserted verbatim.
     *
     * @return array<string, list<array{name: string, columns: list<string>, unique: bool, primary: bool}>>
     */
    private function expectedIndexes(string $suffix = '', bool $widened = true): array
    {
        return [
            'browse_dests' => [
                // F-P-22-22 (R2-P2-060) widened the dictionary key to
                // (dest, kind) under the same index name. That widening
                // is owned by the 2026_12_23 migration; this migration's
                // own up() recreates the (dest) form ($widened = false).
                ['name' => 'browse_dests_dest_unique' . $suffix, 'columns' => $widened ? ['dest', 'kind'] : ['dest'], 'unique' => true, 'primary' => false],
            ],
            'browse_facts' => [
                ['name' => 'browse_facts_dest_hour_idx' . $suffix, 'columns' => ['dest_id', 'hour_ts'], 'unique' => false, 'primary' => false],
            ],
            'browse_ingest_log' => [],
            'browse_stage_parts' => [],
            'browse_stage_rows' => [],
            'browse_repair_requests' => [],
        ];
    }

    /** @return array<string, list<string>> primary-key columns per table, in key order */
    private function expectedPrimaryColumns(): array
    {
        return [
            'browse_dests' => ['id'],
            'browse_facts' => ['user_id', 'hour_ts', 'dest_id'],
            'browse_ingest_log' => ['node_id', 'hour_ts'],
            'browse_stage_parts' => ['node_id', 'hour_ts', 'part_no'],
            'browse_stage_rows' => ['node_id', 'hour_ts', 'user_id', 'dest', 'kind'],
            'browse_repair_requests' => ['node_id', 'hour_ts'],
        ];
    }

    private function assertIndexInventory(string $table, string $base, string $suffix = '', bool $widened = true): void
    {
        $indexes = collect(Schema::getIndexes($table));
        $nonPrimary = $indexes->where('primary', false)
            ->map(fn (array $index): array => [
                'name' => $index['name'],
                'columns' => array_values($index['columns']),
                'unique' => (bool) $index['unique'],
                'primary' => false,
            ])->sortBy('name')->values()->all();
        $expected = collect($this->expectedIndexes($suffix, $widened)[$base] ?? [])
            ->sortBy('name')->values()->all();
        $this->assertSame($expected, $nonPrimary, $table . ' non-primary index inventory');

        $primary = $indexes->firstWhere('primary', true);
        $this->assertNotNull($primary, $table . ' primary key present');
        $this->assertSame(
            $this->expectedPrimaryColumns()[$base],
            array_values($primary['columns']),
            $table . ' primary key columns',
        );
    }

    private function loadMigration(): object
    {
        return require database_path(
            'migrations/2026_12_11_000001_create_log3_browse_tables.php'
        );
    }

    private function seedRows(string $dest): void
    {
        $destId = DB::table('browse_dests')->insertGetId([
            'dest' => $dest,
            'kind' => 0,
        ]);
        DB::table('browse_facts')->insert([
            'user_id' => 429,
            'hour_ts' => self::HOUR,
            'dest_id' => $destId,
            'first_off' => 10,
            'last_off' => 20,
            'hits' => 3,
        ]);
        DB::table('browse_ingest_log')->insert([
            'node_id' => 7,
            'hour_ts' => self::HOUR,
            'row_count' => 1,
            'payload_sha' => str_repeat('b', 64),
            'received_at' => self::HOUR + 60,
        ]);
        DB::table('browse_stage_parts')->insert([
            'node_id' => 7,
            'hour_ts' => self::HOUR,
            'part_no' => 0,
            'part_sha' => str_repeat('c', 64),
            'total_parts' => 1,
            'total_rows' => 1,
            'full_sha' => str_repeat('d', 64),
            'received_at' => self::HOUR + 60,
        ]);
        DB::table('browse_stage_rows')->insert([
            'node_id' => 7,
            'hour_ts' => self::HOUR,
            'user_id' => 429,
            'dest' => $dest,
            'kind' => 0,
            'first_off' => 10,
            'last_off' => 20,
            'hits' => 3,
        ]);
        DB::table('browse_repair_requests')->insert([
            'node_id' => 7,
            'hour_ts' => self::HOUR,
            'created_at' => self::HOUR + 120,
        ]);
    }

    public function test_down_archives_all_six_tables_with_rows_and_indexes_intact(): void
    {
        $this->seedRows('example.com');

        $this->loadMigration()->down();

        foreach (self::TABLES as $table) {
            $archive = $table . self::ARCHIVE_SUFFIX;
            $this->assertFalse(Schema::hasTable($table), $table . ' should be gone after down()');
            $this->assertTrue(Schema::hasTable($archive), $archive . ' should exist after down()');
            $this->assertSame(1, DB::table($archive)->count(), $archive . ' should hold the seeded row');
        }

        $fact = DB::table('browse_facts' . self::ARCHIVE_SUFFIX)->first();
        $this->assertSame(429, (int) $fact->user_id);
        $this->assertSame(3, (int) $fact->hits);
        $this->assertSame(self::HOUR, (int) $fact->hour_ts);

        $dest = DB::table('browse_dests' . self::ARCHIVE_SUFFIX)->first();
        $this->assertSame('example.com', $dest->dest);

        $ingest = DB::table('browse_ingest_log' . self::ARCHIVE_SUFFIX)->first();
        $this->assertSame(str_repeat('b', 64), $ingest->payload_sha);

        // The dest dictionary's unique key survives the rollback, renamed
        // alongside its table ("_arc1" for the first archive cycle).
        $unique = collect(Schema::getIndexes('browse_dests' . self::ARCHIVE_SUFFIX))
            ->firstWhere('name', 'browse_dests_dest_unique_arc1');
        $this->assertNotNull($unique);
        $this->assertTrue($unique['unique']);

        // The facts table's secondary index is renamed alongside too, so
        // it cannot collide with the live index a later up() recreates.
        $idx = collect(Schema::getIndexes('browse_facts' . self::ARCHIVE_SUFFIX))
            ->firstWhere('name', 'browse_facts_dest_hour_idx_arc1');
        $this->assertNotNull($idx);

        // The composite primary key itself is untouched by the rename.
        $primary = collect(Schema::getIndexes('browse_facts' . self::ARCHIVE_SUFFIX))
            ->firstWhere('primary', true);
        $this->assertNotNull($primary);

        // F-TP-08-05: the remaining four tables' indexes are asserted
        // too — their complete inventory (primary key only, per the
        // migration definition) must survive the archiving rename.
        foreach (self::TABLES as $table) {
            $this->assertIndexInventory($table . self::ARCHIVE_SUFFIX, $table, '_arc1');
        }
    }

    public function test_down_is_a_noop_when_tables_are_already_archived(): void
    {
        $this->seedRows('example.com');
        $migration = $this->loadMigration();

        $migration->down();
        $this->assertTrue(Schema::hasTable('browse_facts' . self::ARCHIVE_SUFFIX));

        // A repeated rollback (or a rollback on a database that never
        // migrated up) must not fail and must not touch the archives.
        $migration->down();

        foreach (self::TABLES as $table) {
            $this->assertSame(1, DB::table($table . self::ARCHIVE_SUFFIX)->count());
        }
    }

    public function test_up_recreates_live_tables_after_an_archiving_down(): void
    {
        $this->seedRows('example.com');
        $migration = $this->loadMigration();

        $migration->down();
        $migration->up();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table . ' should be recreated by up()');
            $this->assertSame(0, DB::table($table)->count(), $table . ' should restart empty');
            // The archived rows are untouched by the re-migration.
            $this->assertSame(1, DB::table($table . self::ARCHIVE_SUFFIX)->count());
        }

        // The recreated live tables carry their original index names
        // again (this is what the index rename in down() makes possible
        // on drivers with a global index namespace).
        $unique = collect(Schema::getIndexes('browse_dests'))
            ->firstWhere('name', 'browse_dests_dest_unique');
        $this->assertNotNull($unique);
        $idx = collect(Schema::getIndexes('browse_facts'))
            ->firstWhere('name', 'browse_facts_dest_hour_idx');
        $this->assertNotNull($idx);

        // F-TP-08-05: after up() the full index inventory of all six
        // live tables matches the migration definition again -- this
        // migration's own definition, so browse_dests is back to the
        // (dest) key; the (dest, kind) widening is re-applied by the
        // later 2026_12_23 migration, not by this up().
        foreach (self::TABLES as $table) {
            $this->assertIndexInventory($table, $table, '', false);
        }
    }

    public function test_a_second_rollback_cycle_uses_a_suffixed_archive_name(): void
    {
        $migration = $this->loadMigration();

        $this->seedRows('first.example');
        $migration->down();
        $migration->up();
        $this->seedRows('second.example');
        $migration->down();

        $this->assertFalse(Schema::hasTable('browse_dests'));
        $first = DB::table('browse_dests' . self::ARCHIVE_SUFFIX)->pluck('dest')->all();
        $second = DB::table('browse_dests' . self::ARCHIVE_SUFFIX . '_2')->pluck('dest')->all();
        $this->assertSame(['first.example'], $first);
        $this->assertSame(['second.example'], $second);

        // The second cycle's indexes carry the matching "_arc2" suffix.
        $unique = collect(Schema::getIndexes('browse_dests' . self::ARCHIVE_SUFFIX . '_2'))
            ->firstWhere('name', 'browse_dests_dest_unique_arc2');
        $this->assertNotNull($unique);
    }
}
