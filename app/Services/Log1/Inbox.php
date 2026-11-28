<?php

namespace App\Services\Log1;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class Inbox
{
    public function receive(array $report, CarbonImmutable $received): string
    {
        $identity = array_intersect_key($report, array_flip(['node_id', 'agent_generation', 'window_start_utc']));
        $payload = array_diff_key($report, $identity, ['dropped_total' => true, 'observed_connections' => true, 'category_rows' => true]);
        $categories = json_encode($report['category_rows'], JSON_THROW_ON_ERROR);
        $payload = json_encode($payload, JSON_THROW_ON_ERROR);
        // A retry may carry a newer cumulative drop counter.
        $digest = hash('sha256', $payload . "\n" . $categories . "\n" . $report['observed_connections']);

        return DB::transaction(function () use ($report, $received, $identity, $payload, $categories, $digest) {
            $state = $this->lock();
            $inbox = DB::table('log_m1_inbox');
            $existing = (clone $inbox)->where($identity)->first();
            if ($existing) {
                if (!hash_equals($existing->digest, $digest)) {
                    return 'conflict';
                }
                $inbox->where('id', $existing->id)->where('dropped_total', '<', $report['dropped_total'])
                    ->update(['dropped_total' => $report['dropped_total']]);

                return 'repeat';
            }
            if ($state->pending_count >= config('log1.max_pending')) {
                DB::table('log_m1_state')->where('id', 1)->increment('refused_reports');

                return 'full';
            }

            $inbox->insert($identity + [
                'received_at' => $received->toDateTimeString(),
                'dropped_total' => $report['dropped_total'],
                'observed_connections' => $report['observed_connections'],
                'digest' => $digest,
                'categories' => $categories,
                'report_rows' => $payload,
            ]);
            DB::table('log_m1_state')->where('id', 1)->increment('pending_count');

            return 'accepted';
        }, 3);
    }

    public function drain(CarbonImmutable $now, int $limit): array
    {
        $counts = ['applied' => 0, 'superseded' => 0, 'expired' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $status = DB::transaction(function () use ($now) {
                $this->lock();
                $receipt = DB::table('log_m1_inbox')->where('status', 'pending')
                    ->where('window_start_utc', '<=', $now->subMinutes(5)->toDateTimeString())
                    ->orderBy('id')->first();
                if (!$receipt) {
                    return null;
                }

                $status = $this->apply($receipt, $now);
                $updates = [
                    'status' => $status, 'rollup_pending' => $status === 'applied', 'report_rows' => null,
                ];
                if ($status === 'expired') {
                    $updates['categories'] = null;
                }
                if ($status === 'superseded') {
                    $archive = json_decode($receipt->report_rows, true, 8, JSON_THROW_ON_ERROR);
                    unset($archive['node_auth_rows']);
                    if ($archive['user_node_rows']) {
                        $updates['report_rows'] = json_encode($archive, JSON_THROW_ON_ERROR);
                    }
                }
                DB::table('log_m1_inbox')->where('id', $receipt->id)->update($updates);
                $state = DB::table('log_m1_state')->where('id', 1);
                $state->decrement('pending_count');
                if ($status === 'expired') {
                    $state->increment('expired_reports');
                }

                return $status;
            }, 3);
            if ($status === null) {
                break;
            }
            $counts[$status]++;
        }

        return $counts;
    }

    private function apply(object $receipt, CarbonImmutable $now): string
    {
        $window = $receipt->window_start_utc;
        $node = $receipt->node_id;
        $generation = $receipt->agent_generation;
        if ($window < Retention::cutoff($now, 7)->toDateTimeString()) {
            return 'expired';
        }

        $generations = DB::table('log_m1_generations')->where('node_id', $node);
        $newer = (clone $generations)->where('agent_generation', '>', $generation);
        if ((clone $newer)->where('first_window_utc', '<=', $window)->exists()) {
            return 'superseded';
        }
        $upper = $newer->min('first_window_utc');
        $current = (clone $generations)->where('agent_generation', $generation)->value('first_window_utc');
        if ($current === null || $window < $current) {
            DB::table('log_m1_generations')->updateOrInsert(
                ['node_id' => $node, 'agent_generation' => $generation],
                ['first_window_utc' => $window]
            );
            DB::table('log_m1_inbox')->where('node_id', $node)->where('status', 'applied')
                ->where('agent_generation', '<', $generation)->where('window_start_utc', '>=', $window)
                ->when($upper !== null, fn ($query) => $query->where('window_start_utc', '<', $upper))
                ->update(['status' => 'superseded', 'rollup_pending' => true]);
        }

        // The required primary key has one raw slot per user and window.
        $payload = json_decode($receipt->report_rows, true, 8, JSON_THROW_ON_ERROR);
        $slot = ['window_start_utc' => $window, 'node_id' => $node];
        $this->archiveReplacedUsers($slot);
        foreach ([
            'log_user_node_activity_5m' => [$payload['user_node_rows'], [
                'agent_generation' => $generation, 'window_end_utc' => $payload['window_end_utc'],
            ]],
            'log_node_auth_5m' => [$payload['node_auth_rows'], []],
        ] as $table => [$rows, $extra]) {
            DB::table($table)->where($slot)->delete();
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table($table)->insert(array_map(fn ($row) => $slot + $extra + $row, $chunk));
            }
        }

        return 'applied';
    }

    private function archiveReplacedUsers(array $slot): void
    {
        $prior = DB::table('log_user_node_activity_5m')->where($slot)->orderBy('user_id')->get();
        if ($prior->isEmpty()) {
            return;
        }
        $first = $prior->first();
        $rows = $prior->map(fn ($row) => array_diff_key((array) $row, $slot, [
            'window_end_utc' => true, 'agent_generation' => true,
        ]));
        DB::table('log_m1_inbox')->where($slot)->where('agent_generation', $first->agent_generation)
            ->update(['report_rows' => json_encode([
                'window_end_utc' => $first->window_end_utc, 'user_node_rows' => $rows,
            ], JSON_THROW_ON_ERROR)]);
    }

    public function lock(): object
    {
        return DB::table('log_m1_state')->where('id', 1)->lockForUpdate()->first();
    }
}
