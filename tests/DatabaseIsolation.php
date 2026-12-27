<?php

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use PDO;
use PHPUnit\Framework\SkippedWithMessageException;
use PDOStatement;
use RuntimeException;

final class DatabaseIsolation
{
    public static function install(Application $app): void
    {
        // config/database.php wraps even the SQLite memory sentinel in base_path().
        if ($app['config']['database.connections.sqlite.database'] === $app->basePath(':memory:')) {
            $app['config']['database.connections.sqlite.database'] = ':memory:';
            $app['db']->purge('sqlite');
        }

        // Include already resolved connections and later named connections / purges.
        $protect = static function (Connection $connection): void {
            $connection->beforeExecuting(static function (string $sql) use ($connection): void {
                // Verify every statement, reads included: a SELECT against a
                // non-test database leaks production data just as a write
                // corrupts it, and SELECT ... INTO / locking reads mutate.
                self::verify($connection);
            });
            // F-TP-01-02: the beforeExecuting hook only sees statements issued
            // through the Connection itself. Statements run directly on the
            // PDO handle (getPdo()->exec()/query()/prepare()) bypass it, so
            // swap the handle for a guarded subclass that verifies first.
            self::guardPdo($connection);
        };
        foreach ($app['db']->getConnections() as $connection) {
            $protect($connection);
        }
        $app['events']->listen(ConnectionEstablished::class,
            static fn (ConnectionEstablished $event) => $protect($event->connection));
    }

    public static function verify(Connection $connection): void
    {
        // Inspect the live writer directly, without re-entering beforeExecuting.
        // beforeExecuting callbacks fire before Laravel reconnects a missing
        // connection, so after DB::disconnect() (e.g. the first write in a
        // forked child process) the PDO is still null here; reconnect first
        // instead of dereferencing null.
        $pdo = $connection->getPdo();
        if ($pdo === null) {
            // Merge combination (DB-09 x R2-P2-079): with no live PDO,
            // first verify the configured target (079: fail-closed,
            // same criteria -- never reconnect towards an unverified
            // target), then reconnect (DB-09: fork/disconnect cycles
            // leave PDO null on the first write) and fall through to
            // the live-PDO verification below.
            self::verifyConfiguredTarget($connection);
            $connection->reconnect();
            $pdo = $connection->getPdo();
            if ($pdo === null) {
                return;
            }
        }
        self::verifyPdo($pdo);
    }

    public static function verifyPdo(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $databases = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($databases as $database) {
                $file = $database['file'];
                if ($file !== '' && (dirname($file) !== realpath(sys_get_temp_dir())
                    || !preg_match('/\Apanel_test_[a-zA-Z0-9_-]+\.sqlite\z/', basename($file)))) {
                    throw new RuntimeException("Refusing non-test SQLite database: $file");
                }
            }
            return;
        }
        if ($driver === 'mysql') {
            $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (preg_match('/\Apanel_test_[a-z0-9_]+\z/', $name)) {
                return;
            }
            throw new RuntimeException("Refusing MySQL database '$name': expected panel_test_<id>.");
        }
        throw new RuntimeException("Refusing unverified test database driver: $driver");
    }

    private static function verifyConfiguredTarget(Connection $connection): void
    {
        $driver = (string) $connection->getConfig('driver');
        $database = (string) $connection->getConfig('database');
        if ($driver === 'sqlite') {
            if ($database === ':memory:'
                || (realpath(dirname($database)) === realpath(sys_get_temp_dir())
                    && preg_match('/\Apanel_test_[a-zA-Z0-9_-]+\.sqlite\z/', basename($database)))) {
                return;
            }
            throw new RuntimeException("Refusing non-test SQLite database: $database");
        }
        if ($driver === 'mysql') {
            if (preg_match('/\Apanel_test_[a-z0-9_]+\z/', $database)) {
                return;
            }
            throw new RuntimeException("Refusing MySQL database '$database': expected panel_test_<id>.");
        }
        throw new RuntimeException("Refusing unverified test database driver: $driver");
    }

    private static function guardPdo(Connection $connection): void
    {
        // Laravel resolves PDOs lazily: the connection may still hold the
        // connector closure instead of a live PDO. Never force creation
        // here (an unreachable MySQL target must stay a lazy failure, not
        // an isolation-guard side effect); wrap the closure so the PDO is
        // guarded the moment it materialises.
        $raw = (new \ReflectionProperty(Connection::class, 'pdo'))->getValue($connection);
        if ($raw instanceof \Closure) {
            $connection->setPdo(static function () use ($raw, $connection) {
                $pdo = $raw();

                return $pdo instanceof PDO ? self::wrapPdo($connection, $pdo) ?? $pdo : $pdo;
            });

            return;
        }
        if ($raw instanceof PDO) {
            $wrapped = self::wrapPdo($connection, $raw);
            if ($wrapped !== null) {
                $connection->setPdo($wrapped);
            }
        }
    }

    private static function wrapPdo(Connection $connection, PDO $pdo): ?GuardedPdo
    {
        if ($pdo instanceof GuardedPdo || $pdo->inTransaction()) {
            return null;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $file = '';
            foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
                if ($database['name'] === 'main') {
                    $file = (string) $database['file'];
                    break;
                }
            }
            $guarded = new GuardedPdo(
                $file === '' ? 'sqlite::memory:' : 'sqlite:' . $file,
                null,
                null,
                null,
                $connection,
            );
        } elseif ($driver === 'mysql') {
            $config = $connection->getConfig();
            $dsn = !empty($config['unix_socket'])
                ? 'mysql:unix_socket=' . $config['unix_socket'] . ';dbname=' . $config['database']
                : 'mysql:host=' . $config['host'] . ';port=' . ($config['port'] ?? 3306) . ';dbname=' . $config['database'];
            if (!empty($config['charset'])) {
                $dsn .= ';charset=' . $config['charset'];
            }
            $guarded = new GuardedPdo($dsn, $config['username'] ?? null, $config['password'] ?? null, $config['options'] ?? null, $connection);
        } else {
            return null;
        }
        $guarded->setAttribute(PDO::ATTR_ERRMODE, $pdo->getAttribute(PDO::ATTR_ERRMODE));

        return $guarded;
    }

    public static function requireMysql(string $authorization): void
    {
        self::requireMysqlVersion($authorization, '5.7.');
    }

    /**
     * DB-09 gate: a capability-gated suite must never silently vanish.
     * When the authorising environment variable is absent the case is
     * skipped with an explicit, greppable reason in local runs, and is a
     * hard failure wherever the dedicated suites are required (CI, or
     * PANEL_TEST_REQUIRE_CONCURRENCY=1) so a green run there is proof
     * the cases actually executed.
     */
    public static function requireMysqlVersion(string $authorization, ?string $versionPrefix): void
    {
        if (getenv($authorization) !== '1') {
            self::unavailable("Dedicated MySQL suite not authorised: set $authorization=1 against an isolated panel_test_* database.");
        }
        $connection = app('db')->connection();
        self::verify($connection);
        $pdo = $connection->getPdo();
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || ($versionPrefix !== null && !str_starts_with($version, $versionPrefix))) {
            throw new RuntimeException('Refusing race: isolated MySQL ' . ($versionPrefix ?? '') . " required, got {$version}.");
        }
    }

    public static function requirePcntl(string $suite): void
    {
        if (!function_exists('pcntl_fork')) {
            self::unavailable("$suite requires the pcntl extension for its multi-process race cases.");
        }
    }

    public static function concurrencyRequired(): bool
    {
        $ci = getenv('CI');
        if (is_string($ci) && $ci !== '' && $ci !== '0' && strtolower($ci) !== 'false') {
            return true;
        }

        return getenv('PANEL_TEST_REQUIRE_CONCURRENCY') === '1';
    }

    public static function unavailable(string $message): void
    {
        if (self::concurrencyRequired()) {
            throw new RuntimeException($message . ' This environment requires the dedicated concurrency suites (CI / PANEL_TEST_REQUIRE_CONCURRENCY=1); refusing to skip.');
        }

        throw new SkippedWithMessageException($message . ' Run it via phpunit.dedicated.xml / ci/run-dedicated-concurrency.sh.');
    }
}

/**
 * PDO handle whose direct statement entry points (exec / query / prepare)
 * run DatabaseIsolation::verify() first, closing the getPdo() bypass of the
 * Connection beforeExecuting hook (F-TP-01-02). verify() itself reads the
 * PDO, so a re-entrancy flag keeps its own internal queries from recursing.
 */
final class GuardedPdo extends PDO
{
    private bool $verifying = false;

    public function __construct(string $dsn, ?string $username, ?string $password, ?array $options, private Connection $connection)
    {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->verifyBeforeDirectStatement();

        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->verifyBeforeDirectStatement();

        return $fetchMode === null && $fetchModeArgs === []
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->verifyBeforeDirectStatement();

        return parent::prepare($query, $options);
    }

    private function verifyBeforeDirectStatement(): void
    {
        if ($this->verifying) {
            return;
        }
        $this->verifying = true;
        try {
            // Verify this handle itself, not the Connection it was first
            // attached to: framework refreshes may re-home the PDO onto a
            // new Connection instance (restoreInMemoryDatabase).
            DatabaseIsolation::verifyPdo($this);
        } finally {
            $this->verifying = false;
        }
    }
}
