<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\ServerShard;
use App\Models\Setting;
use App\Models\User;
use App\Services\ServerService;
use App\Services\Shard\ShardCompareExpectation;
use App\Services\Shard\ShardEnterpriseGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * shard:compare — the B3 three-way authorisation comparison tool
 * (contract §3 B3 / C16).
 *
 * Three sides:
 *  1. frozen baseline: captured with the PRE-CHANGE logic by
 *     `capture` before any predicate work landed (never recomputed
 *     from the new logic);
 *  2. actual: the CURRENT ServerService::getAvailableServers result
 *     for every user, produced by `verify`;
 *  3. expected: the design-sanctioned disposition per user from
 *     ShardCompareExpectation (§1.2/§3.5/§5.1, 修-1).
 *
 * Acceptance: unexpected differences = 0. A baseline-vs-actual
 * difference is expected only when side 3 names a design basis for
 * exactly that outcome (serve-baseline vs reject).
 *
 * The tool is read-only except for `verify --boundary=on|off`, which
 * temporarily sets the shard_boundary_enabled settings row so both
 * switch states can be exercised. That write is guarded: it is only
 * allowed when SHARD_COMPARE_REPLICA is truthy (i.e. the tool is
 * running against an isolated replica), the actor and the original
 * value are logged, and the original value is restored when the run
 * ends. It never touches any other state.
 */
class ShardCompare extends Command
{
    protected $signature = 'shard:compare
        {action : capture|verify}
        {--baseline= : baseline JSON file (required for verify; target for capture)}
        {--boundary= : on|off — set shard_boundary_enabled for this verify run (replica only)}';

    protected $description = '组别分片 B3 三方授权集合比对（冻结基线／新谓词实际／设计分类处置）';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        $file = (string) ($this->option('baseline') ?? '');
        if ($file === '') {
            $this->error('--baseline is required');
            return self::FAILURE;
        }

        return match ($action) {
            'capture' => $this->capture($file),
            'verify' => $this->verify($file),
            default => $this->invalidAction($action),
        };
    }

    private function invalidAction(string $action): int
    {
        $this->error("unknown action: {$action}");
        return self::FAILURE;
    }

    /** @return array<int, array<string, mixed>> user id => snapshot row */
    private function snapshotAll(): array
    {
        $rows = [];
        $serversById = Server::query()->get(['id', 'group_ids'])->keyBy('id');
        // F-P-02-42: stream users by id instead of hydrating the whole
        // table at once; the snapshot array itself is the command's
        // output and is built incrementally.
        User::query()->orderBy('id')->lazyById(500)->each(function (User $user) use (&$rows, $serversById) {
            $servers = ServerService::getAvailableServers($user);
            $ids = [];
            $basis = [];
            foreach ($servers as $server) {
                $id = (int) $server['id'];
                $ids[] = $id;
                $groups = $serversById->get($id)?->group_ids ?? [];
                $basis[$id] = array_map('intval', array_values((array) $groups));
            }
            sort($ids);
            $rows[(int) $user->id] = [
                'user_id' => (int) $user->id,
                'plan_id' => $user->plan_id === null ? null : (int) $user->plan_id,
                'group_id' => $user->group_id === null ? null : (int) $user->group_id,
                'shard_id' => $user->shard_id === null ? null : (int) $user->shard_id,
                'shard_kind' => (int) $user->shard_kind,
                'server_ids' => $ids,
                'server_group_basis' => $basis,
            ];
        });
        return $rows;
    }

    private function capture(string $file): int
    {
        $rows = $this->snapshotAll();
        $payload = [
            'captured_at' => date('c'),
            'boundary_setting' => Setting::where('name', 'shard_boundary_enabled')->value('value'),
            'users' => array_values($rows),
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($file, $json . PHP_EOL);
        $this->info(sprintf('captured %d users -> %s (sha256 %s)', count($rows), $file, hash('sha256', $json)));
        return self::SUCCESS;
    }

    private function verify(string $file): int
    {
        $boundary = $this->option('boundary');
        if ($boundary === null) {
            return $this->runVerify($file);
        }
        if (!in_array($boundary, ['on', 'off'], true)) {
            $this->error('--boundary must be on|off');
            return self::FAILURE;
        }
        if (!filter_var(env('SHARD_COMPARE_REPLICA'), FILTER_VALIDATE_BOOLEAN)) {
            $this->error('--boundary writes the shard_boundary_enabled setting and is only allowed against an isolated replica (set SHARD_COMPARE_REPLICA=1 in the replica environment); refusing to write');
            return self::FAILURE;
        }

        $existing = Setting::query()->where('name', 'shard_boundary_enabled')->first();
        $existed = $existing !== null;
        $original = $existed ? (string) $existing->value : null;
        $applied = $boundary === 'on' ? '1' : '0';
        Setting::query()->updateOrCreate(
            ['name' => 'shard_boundary_enabled'],
            ['value' => $applied]
        );
        Log::info('shard:compare boundary override', [
            'actor' => getenv('USER') ?: 'unknown',
            'boundary' => $boundary,
            'original_value' => $original,
            'applied_value' => $applied,
            'restored_after_run' => true,
        ]);
        $this->info("shard_boundary_enabled temporarily set to {$applied} for this run; the original value will be restored when the run ends");
        try {
            return $this->runVerify($file);
        } finally {
            if ($existed) {
                Setting::query()->updateOrCreate(
                    ['name' => 'shard_boundary_enabled'],
                    ['value' => $original]
                );
            } else {
                Setting::query()->where('name', 'shard_boundary_enabled')->delete();
            }
            Log::info('shard:compare boundary restored', [
                'actor' => getenv('USER') ?: 'unknown',
                'restored_value' => $original,
            ]);
        }
    }

    private function runVerify(string $file): int
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            $this->error("baseline not readable: {$file}");
            return self::FAILURE;
        }
        $baseline = [];
        foreach ((json_decode($raw, true)['users'] ?? []) as $row) {
            $baseline[(int) $row['user_id']] = $row;
        }

        $actual = $this->snapshotAll();
        $shardStatuses = ServerShard::query()->pluck('status', 'id')
            ->map(fn ($s) => (int) $s)->all();

        $unexpected = [];
        $expectedDiffs = [];
        $same = 0;
        $allIds = array_unique(array_merge(array_keys($baseline), array_keys($actual)));
        sort($allIds);
        foreach ($allIds as $uid) {
            $base = $baseline[$uid] ?? null;
            $act = $actual[$uid] ?? null;
            if ($base === null || $act === null) {
                $unexpected[] = ['user_id' => $uid, 'kind' => 'user_presence', 'basis' => 'user exists on one side only'];
                continue;
            }
            $baseIds = $base['server_ids'];
            $actIds = $act['server_ids'];
            if ($baseIds === $actIds) {
                $same++;
                continue;
            }
            // F-P-30-30: form 1 (enterprise stock group) is decided
            // by the structured enterprise group set, not by the
            // group id's numeric range.
            $expect = ShardCompareExpectation::classify(
                $act['plan_id'], $act['group_id'], $act['shard_id'], $act['shard_kind'], $shardStatuses,
                app(ShardEnterpriseGuard::class)->enterpriseGroupIds()
            );
            $added = array_values(array_diff($actIds, $baseIds));
            $removed = array_values(array_diff($baseIds, $actIds));
            // A difference is expected only when side 3 sanctions
            // exactly this outcome: a REJECT disposition realised as
            // an empty actual set. SERVE_BASELINE admits no difference.
            $isExpected = $expect['disposition'] === ShardCompareExpectation::REJECT && $actIds === [];
            $entry = [
                'user_id' => $uid,
                'plan_id' => $act['plan_id'],
                'group_id' => $act['group_id'],
                'shard_id' => $act['shard_id'],
                'shard_kind' => $act['shard_kind'],
                'added' => $added,
                'removed' => $removed,
                'disposition' => $expect['disposition'],
                'basis' => $expect['basis'],
            ];
            if ($isExpected) {
                $expectedDiffs[] = $entry;
            } else {
                $unexpected[] = $entry;
            }
        }

        $this->info(sprintf(
            'users=%d identical=%d expected_diffs=%d unexpected_diffs=%d',
            count($allIds), $same, count($expectedDiffs), count($unexpected)
        ));
        foreach ($expectedDiffs as $e) {
            $this->line('EXPECTED-DIFF ' . json_encode($e, JSON_UNESCAPED_SLASHES));
        }
        foreach ($unexpected as $e) {
            $this->line('UNEXPECTED-DIFF ' . json_encode($e, JSON_UNESCAPED_SLASHES));
        }
        return $unexpected === [] ? self::SUCCESS : self::FAILURE;
    }
}
