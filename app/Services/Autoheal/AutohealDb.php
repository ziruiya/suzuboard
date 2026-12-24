<?php

namespace App\Services\Autoheal;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
 * With AUTOHEAL_DEDICATED_IDENTITY enabled, routing fails closed:
 * runtime requires its dedicated identity, and maintenance requires
 * either the maintenance or runtime identity. Missing identities throw
 * RuntimeException as required by the route. With the mode disabled,
 * the availability fallback uses the default connection and
 * RuntimeIdentityCheck reports FAIL when runtime is unconfigured.
 */
class AutohealDb
{
    public const CONNECTION = 'autoheal';

    public const MAINTENANCE_CONNECTION = 'autoheal_maintenance';

    public static function connection(): ConnectionInterface
    {
        if (!self::dedicatedConfigured()) {
            if (config('autoheal.dedicated_identity_mode')) {
                throw new \RuntimeException('Autoheal dedicated runtime identity is not configured.');
            }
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
     * Resolution order:
     * - maintenance identity configured -> the maintenance connection;
     * - else, when the dedicated runtime identity is configured, the
     *   runtime connection itself: it holds no DELETE grant, so the
     *   delete fails closed and visibly instead of borrowing panel
     *   privileges;
     * - else connection() applies the mode: fail closed or use the
     *   documented availability fallback.
     */
    public static function maintenanceConnection(): ConnectionInterface
    {
        if (self::maintenanceConfigured()) {
            return DB::connection(self::MAINTENANCE_CONNECTION);
        }
        // F-P-15-24: make the remaining resolution explicit instead of
        // hiding it inside connection(). With a dedicated runtime
        // identity configured, maintenance inherits it - it holds no
        // DELETE grant, so DELETE paths fail closed and visibly. Only
        // when neither identity exists does the documented availability
        // fallback hand out the default (full-privilege) connection, and
        // that case is now logged so the residual privilege surface is
        // observable rather than silent. Dedicated-identity mode still
        // throws inside connection() before any fallback can happen.
        if (!self::dedicatedConfigured() && !config('autoheal.dedicated_identity_mode')) {
            Log::warning('Autoheal maintenance connection fell back to the default connection: no dedicated maintenance or runtime identity is configured.');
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
