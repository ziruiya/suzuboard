<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * BrowseLog (LOG-3 lite, design v2 §4.1): five narrow tables.
     * browse_facts is the only browsing data: one row = one user reached
     * one destination within one UTC hour. Destinations are dictionary
     * coded; no node, port (domain rows), byte, or fact-source columns
     * exist by design. browse_ingest_log is the applied-hour fingerprint
     * ledger (idempotency + reconcile source), browse_stage_* hold
     * in-flight multi-part uploads and are empty at steady state, and
     * browse_repair_requests carries operator repair orders until the
     * owning agent re-exports the hour or reports it unrepairable.
     */
    public function up(): void
    {
        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_dests')) {
        Schema::create('browse_dests', function (Blueprint $table) {
            $table->increments('id');
            $table->string('dest', 255);
            $table->unsignedTinyInteger('kind')->default(0); // 0=domain, 1=ip:port
            $table->unique('dest', 'browse_dests_dest_unique');
        });
        }

        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_facts')) {
        Schema::create('browse_facts', function (Blueprint $table) {
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('hour_ts'); // UTC epoch, hour aligned
            $table->unsignedInteger('dest_id');
            $table->unsignedSmallInteger('first_off'); // seconds into the hour
            $table->unsignedSmallInteger('last_off');
            $table->unsignedMediumInteger('hits')->default(1);
            $table->primary(['user_id', 'hour_ts', 'dest_id'], 'browse_facts_pk');
            $table->index(['dest_id', 'hour_ts'], 'browse_facts_dest_hour_idx');
        });
        }

        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_ingest_log')) {
        Schema::create('browse_ingest_log', function (Blueprint $table) {
            $table->integer('node_id');
            $table->unsignedInteger('hour_ts');
            $table->unsignedInteger('row_count'); // fingerprint part 1: applied lite rows
            $table->char('payload_sha', 64);      // fingerprint part 2: canonical row-set sha256
            $table->unsignedInteger('received_at'); // UTC epoch
            $table->primary(['node_id', 'hour_ts'], 'browse_ingest_log_pk');
        });
        }

        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_stage_parts')) {
        Schema::create('browse_stage_parts', function (Blueprint $table) {
            $table->integer('node_id');
            $table->unsignedInteger('hour_ts');
            $table->unsignedSmallInteger('part_no');
            $table->char('part_sha', 64);
            $table->unsignedSmallInteger('total_parts');
            $table->unsignedInteger('total_rows');
            $table->char('full_sha', 64);
            $table->unsignedInteger('received_at'); // UTC epoch
            $table->primary(['node_id', 'hour_ts', 'part_no'], 'browse_stage_parts_pk');
        });
        }

        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_stage_rows')) {
        Schema::create('browse_stage_rows', function (Blueprint $table) {
            $table->integer('node_id');
            $table->unsignedInteger('hour_ts');
            $table->unsignedInteger('user_id');
            $table->string('dest', 255); // raw string; dictionary resolved at apply time
            $table->unsignedTinyInteger('kind')->default(0);
            $table->unsignedSmallInteger('first_off');
            $table->unsignedSmallInteger('last_off');
            $table->unsignedMediumInteger('hits')->default(1);
            $table->primary(['node_id', 'hour_ts', 'user_id', 'dest', 'kind'], 'browse_stage_rows_pk');
        });
        }

        // F-D-04-08: per-table guard - a mid-up() failure leaves earlier tables
        // committed (MySQL DDL auto-commits); re-running must skip existing
        // tables and create only the missing rest.
        if (!Schema::hasTable('browse_repair_requests')) {
        Schema::create('browse_repair_requests', function (Blueprint $table) {
            $table->integer('node_id');
            $table->unsignedInteger('hour_ts');
            $table->unsignedInteger('created_at'); // UTC epoch
            $table->primary(['node_id', 'hour_ts'], 'browse_repair_requests_pk');
        });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback (same ruling as the payment batch
        // down() fix, F-PAY-1): the tables created by up() hold the
        // applied BrowseLog facts, the ingest fingerprint ledger and any
        // in-flight staging rows, so down() archives each table by
        // rename instead of destroying it. Rows survive a rollback
        // verbatim under the archived table names, with indexes renamed
        // alongside (index names are database-global on some drivers,
        // so leaving them would block a later up() from recreating the
        // live indexes). Discarding an archive afterwards is a separate,
        // explicitly approved operation that this migration never
        // performs. This replaces the former drop-based down(), whose
        // six drops carried no migration-guard exemption.
        $this->archiveTable('browse_repair_requests');
        $this->archiveTable('browse_stage_rows');
        $this->archiveTable('browse_stage_parts');
        $this->archiveTable('browse_ingest_log');
        $this->archiveTable('browse_facts');
        $this->archiveTable('browse_dests');
    }

    private function archiveTable(string $table): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        [$archive, $ordinal] = $this->archiveNameFor($table);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] ?? false) || empty($index['name'])) {
                continue;
            }
            $from = $index['name'];
            Schema::table($table, function (Blueprint $blueprint) use ($from, $ordinal) {
                $blueprint->renameIndex($from, $from . '_arc' . $ordinal);
            });
        }

        Schema::rename($table, $archive);
    }

    /** @return array{0: string, 1: int} archive table name and its cycle ordinal */
    private function archiveNameFor(string $table): array
    {
        $base = $table . '_arc_20261211000001';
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
