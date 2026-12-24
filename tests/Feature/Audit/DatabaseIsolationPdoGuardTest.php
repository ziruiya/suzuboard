<?php

namespace Tests\Feature\Audit;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\GuardedPdo;
use Tests\TestCase;

/**
 * F-TP-01-02: statements executed directly on the PDO handle returned by
 * getPdo() bypass the Connection beforeExecuting hook. The isolation guard
 * therefore swaps in Tests\GuardedPdo, whose exec()/query()/prepare() run
 * DatabaseIsolation::verify() first: a direct PDO statement against a
 * non-test database must be refused exactly like a Connection statement.
 */
class DatabaseIsolationPdoGuardTest extends TestCase
{
    private function probeConnection(string $name): \Illuminate\Database\Connection
    {
        $file = sys_get_temp_dir() . '/production_like_' . $name . '.sqlite';
        @unlink($file);
        touch($file);
        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $file,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        return DB::connection($name);
    }

    public function test_direct_pdo_exec_on_non_test_database_is_refused(): void
    {
        $pdo = $this->probeConnection('isolation_probe_exec')->getPdo();
        $this->assertInstanceOf(GuardedPdo::class, $pdo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing non-test SQLite database');
        $pdo->exec('CREATE TABLE leaked (id INTEGER)');
    }

    public function test_direct_pdo_query_on_non_test_database_is_refused(): void
    {
        $pdo = $this->probeConnection('isolation_probe_query')->getPdo();
        $this->assertInstanceOf(GuardedPdo::class, $pdo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing non-test SQLite database');
        $pdo->query('SELECT 1');
    }

    public function test_direct_pdo_prepare_on_non_test_database_is_refused(): void
    {
        $pdo = $this->probeConnection('isolation_probe_prepare')->getPdo();
        $this->assertInstanceOf(GuardedPdo::class, $pdo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing non-test SQLite database');
        $pdo->prepare('SELECT 1');
    }

    public function test_direct_pdo_statements_on_the_test_database_still_work(): void
    {
        $pdo = DB::connection()->getPdo();
        $this->assertInstanceOf(GuardedPdo::class, $pdo);
        $this->assertSame(1, (int) $pdo->query('SELECT 1')->fetchColumn());
        $statement = $pdo->prepare('SELECT 2');
        $statement->execute();
        $this->assertSame(2, (int) $statement->fetchColumn());
    }
}
