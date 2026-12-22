<?php

namespace Tests\Feature\Log1;

use App\Services\Log1\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use PDO;
use ReflectionProperty;
use Tests\TestCase;

/**
 * R2-P2-060 / F-P-22-03: Retention::provision() must heal half-partitioned
 * tables (missing p_future, missing trailing daily partitions) instead of
 * skipping any table that has at least one partition.
 *
 * The MySQL-only path is exercised through a recording MySqlConnection
 * backed by an in-memory SQLite PDO with an ATTACHed information_schema,
 * so the exact ALTER statements provision() would issue are captured.
 */
class R2P2060RetentionProvisionTest extends TestCase
{
    private object $connection;
    private array $tables = [
        'log_user_node_activity_5m', 'log_node_auth_5m', 'log_entry_activity_5m',
        'log_entry_category_5m', 'log_user_node_hourly', 'log_entry_category_hourly',
        'log_anomaly_marks', 'log_user_node_forensic_5m',
    ];
    private string $target = 'log_user_node_activity_5m';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23T12:00:00Z'));

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->sqliteCreateFunction('DATABASE', static fn () => 'paneltest');
        $pdo->sqliteCreateFunction('schema', static fn () => 'paneltest');
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.PARTITIONS (
            TABLE_SCHEMA TEXT, TABLE_NAME TEXT, PARTITION_NAME TEXT, PARTITION_ORDINAL_POSITION INTEGER)');
        $pdo->exec('CREATE TABLE information_schema.TABLES (
            TABLE_SCHEMA TEXT, TABLE_NAME TEXT, TABLE_TYPE TEXT)');
        foreach ($this->tables as $table) {
            $pdo->exec("INSERT INTO information_schema.TABLES VALUES ('paneltest', '$table', 'BASE TABLE')");
        }

        $this->connection = new class($pdo, 'paneltest', '', ['driver' => 'mysql', 'database' => 'paneltest']) extends MySqlConnection {
            /** @var list<string> */
            public array $statements = [];

            public function getDriverName()
            {
                return 'mysql';
            }

            public function statement($query, $bindings = [])
            {
                $this->statements[] = $query;

                return true;
            }
        };
        $manager = app('db');
        $property = new ReflectionProperty($manager, 'connections');
        $property->setAccessible(true);
        $connections = $property->getValue($manager);
        $connections['recording'] = $this->connection;
        $property->setValue($manager, $connections);
        config(['database.default' => 'recording']);
        DB::setDefaultConnection('recording');
    }

    /** @param list<string> $names */
    private function seedPartitions(string $table, array $names): void
    {
        $pdo = $this->connection->getPdo();
        foreach ($names as $i => $name) {
            $pdo->exec("INSERT INTO information_schema.PARTITIONS VALUES ('paneltest', '$table', '$name', " . ($i + 1) . ')');
        }
    }

    /** @return list<string> daily partition names 2026-12-16 .. $lastDay */
    private function dailies(string $lastDay): array
    {
        $names = [];
        for ($day = CarbonImmutable::parse('2026-12-16'); $day->lte(CarbonImmutable::parse($lastDay)); $day = $day->addDay()) {
            $names[] = $day->format('\pYmd');
        }

        return $names;
    }

    private function statementsFor(string $table): array
    {
        return array_values(array_filter(
            $this->connection->statements,
            static fn (string $sql) => str_contains($sql, "`$table`"),
        ));
    }

    public function test_missing_p_future_is_appended_to_a_half_partitioned_table(): void
    {
        $this->seedPartitions($this->target, $this->dailies('2026-12-26'));

        Retention::provision();

        $statements = $this->statementsFor($this->target);
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('ADD PARTITION (PARTITION p_future VALUES LESS THAN (MAXVALUE))', $statements[0]);
    }

    public function test_missing_trailing_daily_partitions_are_reorganized_into_p_future(): void
    {
        $this->seedPartitions($this->target, [...$this->dailies('2026-12-24'), 'p_future']);

        Retention::provision();

        $statements = $this->statementsFor($this->target);
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('REORGANIZE PARTITION p_future INTO', $statements[0]);
        $this->assertStringContainsString('PARTITION p20261225', $statements[0]);
        $this->assertStringContainsString('PARTITION p20261226', $statements[0]);
        $this->assertStringContainsString('PARTITION p_future VALUES LESS THAN (MAXVALUE)', $statements[0]);
    }

    public function test_complete_partition_layout_is_left_untouched(): void
    {
        $this->seedPartitions($this->target, [...$this->dailies('2026-12-26'), 'p_future']);

        Retention::provision();

        $this->assertSame([], $this->statementsFor($this->target));
    }

    public function test_unpartitioned_table_still_gets_the_full_initial_layout(): void
    {
        Retention::provision();

        $statements = $this->statementsFor($this->target);
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('PARTITION BY RANGE COLUMNS', $statements[0]);
        $this->assertStringContainsString('PARTITION p_future VALUES LESS THAN (MAXVALUE)', $statements[0]);
    }
}
