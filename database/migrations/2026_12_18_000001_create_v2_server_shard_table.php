<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B1 (design-final-20261218 §2.1): shard registry table v2_server_shard
 * plus the explicit row id=1 (组别 1, the group that serves all current users).
 *
 * Row 1 values (BRIEF-B1 §1.1-2): code=g1, status=1 (接客中 - the only value
 * consistent with reality under the §3.5 behaviour matrix), capacity=NULL
 * (未标定; calibration is a B5 activation prerequisite, F27), subscribe_hosts=NULL.
 * The insert is idempotent: it never creates a second row and never
 * overwrites an existing row 1 / code g1 (admins may later rename it).
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none: no rows are copied or transformed.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - non-destructive: the table is archived by rename (rows kept
 *    verbatim, INV-07 forbids dropping shard tables as a rollback means).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_server_shard')) {
            Schema::create('v2_server_shard', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 64);
                $table->string('code', 32)->unique('uniq_server_shard_code');
                // 0=筹备中 1=接客中 2=只出不进 3=已停用 (design §3.5)
                $table->tinyInteger('status')->default(0);
                $table->unsignedInteger('capacity')->nullable();
                $table->json('subscribe_hosts')->nullable();
                $table->string('remark', 255)->nullable();
                $table->unsignedInteger('created_at');
                $table->unsignedInteger('updated_at');
            });
        }

        $exists = DB::table('v2_server_shard')
            ->where('id', 1)
            ->orWhere('code', 'g1')
            ->exists();
        if (!$exists) {
            $now = time();
            DB::table('v2_server_shard')->insert([
                'id' => 1,
                'name' => '组别 1',
                'code' => 'g1',
                'status' => 1,
                'capacity' => null,
                'subscribe_hosts' => null,
                'remark' => 'initial row: shard B1 migration 2026_12_18_000001 (existing service group)',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Non-destructive rollback (INV-07 / design §11.2): archive by rename,
        // rows survive verbatim. Discarding the archive is a separate,
        // explicitly approved operation that this migration never performs.
        if (!Schema::hasTable('v2_server_shard')) {
            return;
        }
        [$archive, $ordinal] = $this->archiveNameFor('v2_server_shard');
        foreach (Schema::getIndexes('v2_server_shard') as $index) {
            if (($index['primary'] ?? false) || empty($index['name'])) {
                continue;
            }
            $from = $index['name'];
            Schema::table('v2_server_shard', function (Blueprint $blueprint) use ($from, $ordinal) {
                $blueprint->renameIndex($from, $from . '_arc' . $ordinal);
            });
        }
        Schema::rename('v2_server_shard', $archive);
    }

    /** @return array{0: string, 1: int} */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261218000001';
        if (!Schema::hasTable($base)) {
            return [$base, 1];
        }
        for ($ordinal = 2; ; $ordinal++) {
            if (!Schema::hasTable($base . '_' . $ordinal)) {
                return [$base . '_' . $ordinal, $ordinal];
            }
        }
    }
};
