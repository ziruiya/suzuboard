<?php

namespace App\Services\Autoheal;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * P-09 (WS-P09EVID): single routing point for AUTOHEAL's own tables.
 *
 * Every read/write of an autoheal_* table from the AUTOHEAL runtime
 * (services, console commands, LOG-0 ingest) goes through the
 * dedicated `autoheal` database connection, whose credentials are the
 * least-privilege autoheal_runtime identity provisioned by
 * database/autoheal-p09-grants.sql (frozen matrix, 2026-11-30).
 *
 * Panel business tables (v2_*, log_*, suzu_*) are NOT routed here:
 * those reads stay on the default connection, unchanged.
 *
 * Availability fallback (documented in the grants script, section 6):
 * when AUTOHEAL_DB_USERNAME is not configured, routing falls back to
 * the default connection so the panel keeps working — but
 * RuntimeIdentityCheck then reports FAIL. Fallback is an availability
 * state, never a silent privilege claim: the dedicated identity is
 * "in effect" only when the check verifies it against live grants.
 */
class AutohealDb
{
    public const CONNECTION = 'autoheal';

    public const MAINTENANCE_CONNECTION = 'autoheal_maintenance';

    public static function connection(): ConnectionInterface
    {
        $username = config('database.connections.autoheal.username');
        if ($username === null || $username === '') {
            return DB::connection();
        }
        return DB::connection(self::CONNECTION);
    }

    /** True when the dedicated identity is configured (not fallback). */
    public static function dedicatedConfigured(): bool
    {
        $username = config('database.connections.autoheal.username');
        return $username !== null && $username !== '';
    }

    /** Query builder for an autoheal_* table on the dedicated connection. */
    public static function table(string $table)
    {
        ShadowAudit::assertAutohealTable($table);
        return self::connection()->table($table);
    }

    /** Transaction bound to the dedicated connection. */
    public static function transaction(callable $callback, int $attempts = 1)
    {
        return self::connection()->transaction($callback, $attempts);
    }

    public static function pdo(): \PDO
    {
        return self::connection()->getPdo();
    }

    /** True when the dedicated maintenance identity is configured. */
    public static function maintenanceConfigured(): bool
    {
        $username = config('database.connections.autoheal_maintenance.username');
        return $username !== null && $username !== '';
    }

    /**
     * R-03 routing for DELETE-bearing maintenance paths (retention
     * cleanup in SystemChecks::retention(), registry edge
     * reconciliation in ObjectRegistry::syncEdges() - the latter runs
     * inside the SCHEDULED autoheal:sync, so it is a runtime-reachable
     * path that must never execute DELETE as autoheal_runtime).
     *
     * Resolution order, never silently the panel identity:
     * - maintenance identity configured -> the maintenance connection;
     * - else, when the dedicated runtime identity is configured, the
     *   runtime connection itself: it holds no DELETE grant, so the
     *   delete fails closed and visibly instead of borrowing panel
     *   privileges;
     * - else (no dedicated identity provisioned at all, e.g. tests)
     *   the documented availability fallback of connection().
     */
    public static function maintenanceConnection(): ConnectionInterface
    {
        if (self::maintenanceConfigured()) {
            return DB::connection(self::MAINTENANCE_CONNECTION);
        }
        if (self::dedicatedConfigured()) {
            return DB::connection(self::CONNECTION);
        }
        return self::connection();
    }

    /** Query builder for an autoheal_* table on the maintenance connection. */
    public static function maintenanceTable(string $table)
    {
        ShadowAudit::assertAutohealTable($table);
        return self::maintenanceConnection()->table($table);
    }

    /** Transaction bound to the maintenance connection. */
    public static function maintenanceTransaction(callable $callback, int $attempts = 1)
    {
        return self::maintenanceConnection()->transaction($callback, $attempts);
    }
}
