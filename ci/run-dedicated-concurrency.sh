#!/usr/bin/env bash
# DB-09 dedicated concurrency suites.
#
# Runs every environment-gated real-concurrency case against throwaway
# MySQL 5.7 / MySQL 8.0 servers and the local pcntl/Redis cases, with
# PANEL_TEST_REQUIRE_CONCURRENCY=1 (via phpunit.dedicated.xml) so a
# missing capability fails the run instead of skipping silently.
#
# Expected environment (defaults match the CI "concurrency" job):
#   DB57_HOST DB57_PORT   MySQL 5.7 server  (default 127.0.0.1:3357)
#   DB80_HOST DB80_PORT   MySQL 8.0 server  (default 127.0.0.1:3380)
#   DB_USER DB_PASS       credentials with CREATE DATABASE privilege
#                         (default root/root; password via env only)
#   REDIS_SERVER          redis-server binary for the NodeWS cases
#                         (default: redis-server from PATH; the test
#                         self-provisions a throwaway instance)
#
# The servers must be throwaway: this script creates panel_test_*
# databases and migrates them. It never touches a production database
# (DatabaseIsolation refuses any MySQL database not named panel_test_*).
set -euo pipefail
cd "$(dirname "$0")/.."

DB57_HOST=${DB57_HOST:-127.0.0.1}
DB57_PORT=${DB57_PORT:-3357}
DB80_HOST=${DB80_HOST:-127.0.0.1}
DB80_PORT=${DB80_PORT:-3380}
DB_USER=${DB_USER:-root}
DB_PASS=${DB_PASS:-root}
export DB57_HOST DB57_PORT DB80_HOST DB80_PORT DB_USER DB_PASS

export APP_ENV=testing
export APP_KEY=${APP_KEY:-base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=}
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
export MAIL_MAILER=array BCRYPT_ROUNDS=4 TELESCOPE_ENABLED=false

echo "== Waiting for MySQL 5.7 / 8.0 and creating panel_test_* databases =="
php <<'PHP'
<?php
$servers = [
    [getenv('DB57_HOST'), (int) getenv('DB57_PORT'), ['panel_test_p7', 'panel_test_b2', 'panel_test_b5', 'panel_test_invite', 'panel_test_panelb']],
    [getenv('DB80_HOST'), (int) getenv('DB80_PORT'), ['panel_test_a', 'panel_test_gov']],
];
foreach ($servers as [$host, $port, $databases]) {
    $deadline = time() + 180;
    $pdo = null;
    while (time() < $deadline) {
        try {
            $pdo = new PDO("mysql:host={$host};port={$port}", getenv('DB_USER'), getenv('DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            break;
        } catch (Throwable) {
            sleep(3);
        }
    }
    if ($pdo === null) {
        fwrite(STDERR, "MySQL at {$host}:{$port} did not become ready\n");
        exit(1);
    }
    foreach ($databases as $database) {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    echo "ready: {$host}:{$port} " . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";
}
PHP

mysql_env() { # $1=host $2=port $3=database
    echo "DB_CONNECTION=mysql DB_HOST=$1 DB_PORT=$2 DB_DATABASE=$3 DB_USERNAME=$DB_USER DB_PASSWORD=$DB_PASS"
}

echo "== Migrating the non-RefreshDatabase MySQL suites =="
env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_invite) php artisan migrate --force >/dev/null
env $(mysql_env "$DB80_HOST" "$DB80_PORT" panel_test_a) php artisan migrate --force >/dev/null

run() { # $1=label; rest = command
    local label=$1; shift
    echo "== $label =="
    "$@"
}

echo "== MySQL 5.7 suites =="
run "Plan7LaunchCapMysqlRaceTest" env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_p7) \
    P7_MYSQL_RACE=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter Plan7LaunchCapMysqlRaceTest
run "ShardB2MysqlConcurrencyTest" env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_b2) \
    SHARD_B2_MYSQL_CONCURRENCY=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter ShardB2MysqlConcurrencyTest
run "ShardB5MysqlConcurrencyTest" env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_b5) \
    SHARD_B5_MYSQL_CONCURRENCY=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter ShardB5MysqlConcurrencyTest
run "InviteGenerationMysqlTest" env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_invite) \
    PANEL_D_MYSQL=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter InviteGenerationMysqlTest
run "AuditPanelBMigrationRollbackTest" env $(mysql_env "$DB57_HOST" "$DB57_PORT" panel_test_panelb) \
    PANELB_MYSQL_MIGRATIONS=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter AuditPanelBMigrationRollbackTest

echo "== MySQL 8.0 suites =="
run "AuthIssuanceMysqlTest" env $(mysql_env "$DB80_HOST" "$DB80_PORT" panel_test_a) \
    PANEL_A_MYSQL=1 php vendor/bin/phpunit -c phpunit.dedicated.xml --filter AuthIssuanceMysqlTest
run "GovUsageProjectionTest (production driver)" env $(mysql_env "$DB80_HOST" "$DB80_PORT" panel_test_gov) \
    php vendor/bin/phpunit -c phpunit.dedicated.xml --filter GovUsageProjectionTest

echo "== Local multi-process suites (default phpunit.xml, concurrency required) =="
export PANEL_TEST_REQUIRE_CONCURRENCY=1
run "NodeWebSocketDeliveryTest" php vendor/bin/phpunit tests/Feature/Machine/NodeWebSocketDeliveryTest.php
run "A015AdminOrderUpdateRaceTest" php vendor/bin/phpunit tests/Feature/Order/A015AdminOrderUpdateRaceTest.php
run "A015BalanceConcurrencyTest" php vendor/bin/phpunit tests/Feature/User/A015BalanceConcurrencyTest.php

echo "== All dedicated concurrency suites passed =="
