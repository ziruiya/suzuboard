<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

/**
 * BrowseLog repair (design v2 SS5.3): for one applied hour, delete the
 * merged facts and the ingest fingerprint ledger, then register a
 * re-export request per reporting node. Requests ride the next ingest
 * ack back to each agent, which re-exports the sealed hour from its
 * ring; facts are rebuilt from all nodes' re-pushes. Only possible
 * inside the ring window (min(72h, capacity)); a node whose ring has
 * rolled past the hour reports it unrepairable and the request is
 * cleared with an audit trail.
 */
class Log3BrowseRepairHour extends Command
{
    protected $signature = 'log3:browse-repair-hour
        {hour : UTC hour start: epoch seconds or "Y-m-d H:00" / ISO-8601}
        {--by= : operator identity recorded in the audit row}
        {--reason= : why this hour is being rebuilt}
        {--force : Required: actually delete the hour\'s merged facts and ingest fingerprint ledger}';

    protected $description = 'Rebuild one BrowseLog hour: drop merged facts and request re-export from every reporting node';

    public function handle(): int
    {
        $hourTs = $this->parseHour((string) $this->argument('hour'));
        if ($hourTs === null) {
            $this->error('hour must be hour-aligned (epoch seconds or a UTC hour string)');

            return self::FAILURE;
        }
        if (!DatabaseSchema::hasTable('browse_ingest_log')) {
            $this->error('browse tables are not installed');

            return self::FAILURE;
        }

        $nodes = DB::table('browse_ingest_log')->where('hour_ts', $hourTs)
            ->orderBy('node_id')->pluck('node_id')
            ->map(static fn ($n): int => (int) $n)->all();
        if ($nodes === []) {
            $this->info("browse hour {$hourTs}: no applied data, nothing to repair");

            return self::SUCCESS;
        }

        if (!$this->option('force')) {
            $facts = DB::table('browse_facts')->where('hour_ts', $hourTs)->count();
            $this->error("refusing to repair browse hour {$hourTs} without --force: it would delete {$facts} merged fact rows and the ingest fingerprint ledger for " . count($nodes) . ' node(s); nothing was deleted');

            return self::FAILURE;
        }

        $by = (string) ($this->option('by') ?: 'cli');
        $reason = $this->option('reason') ? (string) $this->option('reason') : null;
        $now = CarbonImmutable::now('UTC');
        $factsDeleted = 0;
        DB::transaction(function () use ($hourTs, $nodes, $now, $by, $reason, &$factsDeleted): void {
            $factsDeleted = DB::table('browse_facts')->where('hour_ts', $hourTs)->delete();
            DB::table('browse_ingest_log')->where('hour_ts', $hourTs)->delete();
            foreach ($nodes as $nodeId) {
                DB::table('browse_repair_requests')->insertOrIgnore([
                    'node_id' => $nodeId, 'hour_ts' => $hourTs,
                    'created_at' => $now->timestamp,
                ]);
            }
            DB::table('log3_access_audit')->insert([
                'actor_type' => 'operator',
                'actor_id' => $by,
                'action' => 'delete',
                'target_type' => 'browse_hour',
                'target_id' => (string) $hourTs,
                'scope' => json_encode([
                    'repair' => true, 'hour_ts' => $hourTs,
                    'nodes' => $nodes, 'facts_deleted' => $factsDeleted,
                ], JSON_THROW_ON_ERROR),
                'reason' => $reason,
                'created_at' => $now->toDateTimeString(),
            ]);
        });

        $ageHours = (int) (($now->timestamp - $hourTs) / 3600);
        foreach ($nodes as $nodeId) {
            $this->info("node {$nodeId}: re-export requested for hour {$hourTs}");
        }
        $this->info("browse hour {$hourTs}: deleted {$factsDeleted} merged fact rows across " . count($nodes) . ' node(s); '
            . 'rebuild completes as agents re-export (ring window min(72h, capacity); hour age ' . $ageHours . 'h)');
        if ($ageHours >= 72) {
            $this->warn('hour is at or beyond the nominal 72h ring window: some nodes may report it unrepairable');
        }

        return self::SUCCESS;
    }

    private function parseHour(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            $epoch = (int) $raw;

            return $epoch % 3600 === 0 ? $epoch : null;
        }
        try {
            $parsed = CarbonImmutable::parse($raw, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
        if ($parsed->minute !== 0 || $parsed->second !== 0) {
            return null;
        }

        return $parsed->timestamp;
    }
}
