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
 * from recreating the live indexes). This replaces the former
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
