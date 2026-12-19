<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit of AUTOHEAL's own writes (G1/G4 evidence).
 * M-01 rework: the autoheal_* table check runs BEFORE any database
 * write, and the business write + its audit row commit atomically.
 * A rejected table therefore produces zero database side effects.
 */
class ShadowAudit
{
    public static function assertAutohealTable(string $table): void
    {
        if (!str_starts_with($table, 'autoheal_')) {
            throw new \InvalidArgumentException("shadow audit refuses non-autoheal table: {$table}");
        }
    }

    public static function record(string $table, ?int $rowId, string $action, string $actor = 'autoheal'): void
    {
        self::assertAutohealTable($table);
        AutohealDb::table('autoheal_shadow_audit')->insert([
            'table_name' => $table,
            'row_id' => $rowId,
            'action' => $action,
            'actor' => $actor,
            'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
    }

    /** Insert into an autoheal table and audit it, atomically. */
    public static function insert(string $table, array $row, string $actor = 'autoheal'): int
    {
        self::assertAutohealTable($table);
        return AutohealDb::transaction(function () use ($table, $row, $actor) {
            $id = (int) AutohealDb::table($table)->insertGetId($row);
            self::record($table, $id, 'insert', $actor);
            return $id;
        });
    }

    /**
     * Insert-or-ignore for identity-carrying evidence (M-04-R2): the
     * row's dedupe_key unique index is the enforcement - a duplicate is
     * a database-level no-op, safe under concurrency. Returns the new
     * row id, or null when the row already existed. Only the successful
     * insert is audited.
     */
    public static function insertIgnore(string $table, array $row, string $actor = 'autoheal'): ?int
    {
        self::assertAutohealTable($table);
        return AutohealDb::transaction(function () use ($table, $row, $actor) {
            $inserted = AutohealDb::table($table)->insertOrIgnore($row);
            if (!$inserted) {
                return null;
            }
            $id = isset($row['dedupe_key'])
                ? (int) AutohealDb::table($table)->where('dedupe_key', $row['dedupe_key'])->value('id')
                : (int) AutohealDb::pdo()->lastInsertId();
            self::record($table, $id, 'insert', $actor);
            return $id;
        });
    }

    public static function update(string $table, int $id, array $row, string $actor = 'autoheal'): void
    {
        self::assertAutohealTable($table);
        AutohealDb::transaction(function () use ($table, $id, $row, $actor) {
            AutohealDb::table($table)->where('id', $id)->update($row);
            self::record($table, $id, 'update', $actor);
        });
    }

    /**
     * Audited bulk delete (retention / registry maintenance). Only
     * autoheal tables, checked first. R-03: the DELETE and its audit
     * row run on the MAINTENANCE connection (autoheal_maintenance
     * identity, frozen matrix 2026-11-30 section 2.3) - the runtime
     * identity holds no DELETE grant anywhere, and this path never
     * falls back to the panel identity (see
     * AutohealDb::maintenanceConnection()).
     */
    public static function deleteWhere(string $table, callable $scope, string $actor = 'autoheal'): int
    {
        self::assertAutohealTable($table);
        return AutohealDb::maintenanceTransaction(function () use ($table, $scope, $actor) {
            $q = AutohealDb::maintenanceTable($table);
            $scope($q);
            $n = $q->delete();
            if ($n > 0) {
                AutohealDb::maintenanceTable('autoheal_shadow_audit')->insert([
                    'table_name' => $table,
                    'row_id' => null,
                    'action' => 'delete_bulk',
                    'actor' => $actor,
                    'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                ]);
            }
            return $n;
        });
    }
}
