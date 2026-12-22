<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Backfill default utls for legacy vless reality nodes after the uTLS refactor.
return new class extends Migration
{
    /**
     * R2-P2-003 (F-D-02-28): the original down() was an empty no-op, so a
     * security/fingerprint-relevant change (uTLS force-enabled on every
     * legacy vless reality node) could never be rolled back even though
     * the migration reported a successful rollback. up() now snapshots the
     * original protocol_settings of every row it touches into a backup
     * table first, and down() restores exactly those rows from the
     * snapshot. If the snapshot is missing (this migration ran before the
     * fix), down() fails closed instead of pretending to roll back.
     */
    private const BACKUP_TABLE = 'migration_backup_2026_04_19_utls';

    public function up(): void
    {
        if (!Schema::hasTable('v2_server')) {
            return;
        }

        if (!Schema::hasTable(self::BACKUP_TABLE)) {
            Schema::create(self::BACKUP_TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('server_id')->primary();
                $table->text('protocol_settings')->nullable();
            });
        }

        DB::table('v2_server')
            ->where('type', 'vless')
            ->orderBy('id')
            ->chunkById(200, function ($servers) {
                foreach ($servers as $server) {
                    $settings = json_decode($server->protocol_settings ?? '', true);
                    if (!is_array($settings) || (int) ($settings['tls'] ?? 0) != 2) {
                        continue;
                    }

                    $existing = $settings['utls'] ?? null;
                    if (is_array($existing) && ($existing['enabled'] ?? false) === true) {
                        continue;
                    }

                    $settings['utls'] = [
                        'enabled' => true,
                        'fingerprint' => is_array($existing) && !empty($existing['fingerprint'])
                            ? $existing['fingerprint']
                            : 'chrome',
                    ];

                    $encoded = json_encode($settings);
                    if ($encoded === false) {
                        throw new RuntimeException("Failed to encode protocol_settings for server {$server->id}; utls backfill aborted before touching this row.");
                    }

                    DB::transaction(function () use ($server, $encoded) {
                        DB::table(self::BACKUP_TABLE)->insertOrIgnore([
                            'server_id' => $server->id,
                            'protocol_settings' => $server->protocol_settings,
                        ]);
                        DB::table('v2_server')
                            ->where('id', $server->id)
                            ->update(['protocol_settings' => $encoded]);
                    });
                }
            });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::BACKUP_TABLE)) {
            throw new RuntimeException(
                'Cannot roll back the utls backfill: its pre-change snapshot table is missing (the migration ran before the R2-P2-003 fix, or the snapshot was removed). Restore protocol_settings from a database backup instead of running a no-op rollback.'
            );
        }

        DB::table(self::BACKUP_TABLE)->orderBy('server_id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                DB::table('v2_server')
                    ->where('id', $row->server_id)
                    ->update(['protocol_settings' => $row->protocol_settings]);
            }
        }, 'server_id');

        // migration-guard: exempt - down() drops the snapshot table created by this migration's up() after every snapshotted row has been restored from it | approval: R2-P2-003 (round2 fix pipeline, 2026-12-22)
        Schema::dropIfExists(self::BACKUP_TABLE);
    }
};
