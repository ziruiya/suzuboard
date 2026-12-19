<?php

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use PDO;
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
                // Keep ordinary read-only tests independent of the scratch DB marker.
                if (!preg_match('/\A\s*select\b[^;]*;?\s*\z/i', $sql)) {
                    self::verify($connection);
                }
            });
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
        $pdo = $connection->getPdo();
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

    public static function requireMysql(string $authorization): void
    {
        if (getenv($authorization) !== '1') {
            throw new RuntimeException("Refusing MySQL race: requires $authorization=1.");
        }
        $connection = app('db')->connection();
        self::verify($connection);
        $pdo = $connection->getPdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || !str_starts_with((string) $pdo->query('SELECT VERSION()')->fetchColumn(), '5.7.')) {
            throw new RuntimeException('Refusing race: isolated MySQL 5.7 required.');
        }
    }
}
