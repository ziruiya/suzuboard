<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for all database work. Of course
    | you may use many connections at once using the Database library.
    |
    */

    'default' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Here are each of the database connections setup for your application.
    | Of course, examples of configuring each database platform that is
    | supported by Laravel is shown below to make development simple.
    |
    |
    | All database work in Laravel is done through the PHP PDO facilities
    | so make sure you have the driver for your particular database of
    | choice installed on your machine before you begin development.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DATABASE_URL'),
            'database' => env('DB_DATABASE') ? base_path(env('DB_DATABASE')) : database_path('database.sqlite'),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => env('DB_BUSY_TIMEOUT', 30000),
            'journal_mode' => env('DB_JOURNAL_MODE', 'wal'),
            'synchronous' => env('DB_SYNCHRONOUS', 'normal'),
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => (extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                PDO::ATTR_PERSISTENT => false,
            ]) : []),
            'pool' => [
                'min_connections' => 1,
                'max_connections' => 10,
                'idle_timeout' => 60,
            ],
        ],

        'autoheal' => [
            'driver' => 'mysql',
            'url' => env('AUTOHEAL_DATABASE_URL'),
            'host' => env('AUTOHEAL_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('AUTOHEAL_DB_PORT', env('DB_PORT', '3306')),
            'database' => env('AUTOHEAL_DB_DATABASE', env('DB_DATABASE', 'forge')),
            // P-09: dedicated least-privilege identity (autoheal_runtime).
            // Deliberately NO fallback to DB_USERNAME/DB_PASSWORD: when
            // AUTOHEAL_DB_* is unset the identity check fails closed
            // instead of silently running as the panel identity.
            'username' => env('AUTOHEAL_DB_USERNAME'),
            'password' => env('AUTOHEAL_DB_PASSWORD'),
            'unix_socket' => env('AUTOHEAL_DB_SOCKET', env('DB_SOCKET', '')),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => (extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                PDO::ATTR_PERSISTENT => false,
            ]) : []),
        ],

        // R-03 (GPT SC review 2026-12-06): dedicated maintenance identity
        // (autoheal_maintenance, frozen matrix 2026-11-30 section 2.3).
        // Used ONLY for DELETE-bearing maintenance paths (retention
        // cleanup, registry edge reconciliation) via
        // AutohealDb::maintenanceTable()/maintenanceTransaction().
        // Deliberately NO fallback to DB_USERNAME/DB_PASSWORD: when
        // AUTOHEAL_MAINT_DB_* is unset the maintenance paths fail closed
        // instead of silently running as the panel identity.
        'autoheal_maintenance' => [
            'driver' => 'mysql',
            'url' => env('AUTOHEAL_MAINT_DATABASE_URL'),
            'host' => env('AUTOHEAL_MAINT_DB_HOST', env('AUTOHEAL_DB_HOST', env('DB_HOST', '127.0.0.1'))),
            'port' => env('AUTOHEAL_MAINT_DB_PORT', env('AUTOHEAL_DB_PORT', env('DB_PORT', '3306'))),
            'database' => env('AUTOHEAL_MAINT_DB_DATABASE', env('AUTOHEAL_DB_DATABASE', env('DB_DATABASE', 'forge'))),
            'username' => env('AUTOHEAL_MAINT_DB_USERNAME'),
            'password' => env('AUTOHEAL_MAINT_DB_PASSWORD'),
            'unix_socket' => env('AUTOHEAL_MAINT_DB_SOCKET', env('AUTOHEAL_DB_SOCKET', env('DB_SOCKET', ''))),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => (extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                PDO::ATTR_PERSISTENT => false,
            ]) : []),
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run in the database.
    |
    */

    'migrations' => 'migrations',

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as APC or Memcached. Laravel makes it easy to dig right in.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', 6379),
            'database' => env('REDIS_DB', 0),
            'persistent' => true, // 开启持久连接
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', 6379),
            'database' => env('REDIS_CACHE_DB', 1),
        ],

    ],

];
