<?php

namespace App\Services\Log2;

use App\Services\Log1\Retention as Log1Retention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ForensicInbox
{
    public function refuse(): void
    {
        DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');
    }

    public function receive(array $report, CarbonImmutable $received, int $machineId): string
    {
        $identity = array_intersect_key($report, array_flip(['node_id', 'agent_generation', 'window_start_utc']));
        $digestPayload = array_diff_key($report, $identity, ['dropped_total' => true]);
        $digest = hash('sha256', json_encode($digestPayload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($report, $received, $identity, $digestPayload, $digest, $machineId) {
            $state = DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
            $inbox = DB::table('log_forensic_inbox');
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
                DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                return 'full';
            }

            $stored = $digestPayload;
            $mapping = $this->mappingAtIngest($report['node_id'], $report['window_start_utc']);
            $stored['forensic_rows'] = array_map(fn (array $row) => $row + $mapping, $report['forensic_rows']);
            $inbox->insert($identity + [
                'machine_id' => $machineId,
                'received_at' => $received->toDateTimeString(),
                'dropped_total' => $report['dropped_total'],
                'observed_connections' => $report['observed_connections'],
                'digest' => $digest,
                'report_rows' => json_encode($stored, JSON_THROW_ON_ERROR),
            ]);
            DB::table('log_forensic_state')->where('id', 1)->increment('pending_count');

            return 'accepted';
        }, 3);
    }

    public function drain(CarbonImmutable $now, int $limit): array
    {
        $counts = ['applied' => 0, 'superseded' => 0, 'expired' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $status = DB::transaction(function () use ($now) {
                DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
                $receipt = DB::table('log_forensic_inbox')->where('status', 'pending')
                    ->where('window_start_utc', '<=', $now->subMinutes(5)->toDateTimeString())
                    ->orderBy('window_start_utc')->orderBy('id')->first();
                if (!$receipt) {
                    return null;
                }

                $status = $this->apply($receipt, $now);
                DB::table('log_forensic_inbox')->where('id', $receipt->id)->update([
                    'status' => $status,
                    'report_rows' => null,
                ]);
                DB::table('log_forensic_state')->where('id', 1)->decrement('pending_count');
                if ($status === 'expired') {
                    DB::table('log_forensic_state')->where('id', 1)->increment('expired_reports');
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

    public static function coverageState(
        ?int $previousDroppedTotal,
        ?int $droppedTotal,
        int $observed,
        bool $hasPrevious,
        bool $consecutive,
        bool $sameGeneration,
    ): array {
        if (!$hasPrevious) {
            return ['dropped' => null, 'ratio' => null, 'state' => 'unknown_first'];
        }
        if (!$consecutive || !$sameGeneration || $previousDroppedTotal === null || $droppedTotal === null
            || $droppedTotal < $previousDroppedTotal) {
            return ['dropped' => null, 'ratio' => null, 'state' => 'unknown_reset'];
        }
        $dropped = $droppedTotal - $previousDroppedTotal;
        $denominator = $observed + $dropped;
        if ($denominator === 0) {
            return ['dropped' => $dropped, 'ratio' => null, 'state' => 'undefined_empty'];
        }

        return ['dropped' => $dropped, 'ratio' => round($observed / $denominator, 6), 'state' => 'measured'];
    }

    public static function evidenceQuality(?float $coverage, string $coverageState, int $observedSeconds,
        ?string $clockState, string $mappingConfidence, bool $sampled = false): string
    {
        $deductions = 0;
        if ($coverageState !== 'measured' || $coverage === null) {
            $deductions++;
        } elseif ($coverage < 0.95) {
            $deductions += 2;
        } elseif ($coverage < 0.99) {
            $deductions++;
        }
        if ($observedSeconds < 300) {
            $deductions++;
        }
        $deductions += match ($clockState) {
            'synced' => 0,
            'uncertain', null => 1,
            'degraded' => 2,
            default => 1,
        };
        $deductions += match ($mappingConfidence) {
            'VERIFIED_DIRECT', 'VERIFIED_RELAY' => 0,
            'MAPPED_UNIQUE', 'AMBIGUOUS' => 1,
            default => 1,
        };
        if ($sampled) {
            $deductions++;
        }
        $score = max(1, min(3, 3 - $deductions));

        return [3 => 'HIGH', 2 => 'MED', 1 => 'LOW'][$score];
    }

    private function apply(object $receipt, CarbonImmutable $now): string
    {
        $window = $receipt->window_start_utc;
        $node = (int) $receipt->node_id;
        $generation = (int) $receipt->agent_generation;
        if ($window < Log1Retention::cutoff($now, 3)->toDateTimeString()) {
            return 'expired';
        }

        $generations = DB::table('log_forensic_generations')->where('node_id', $node);
        $newer = (clone $generations)->where('agent_generation', '>', $generation);
        if ((clone $newer)->where('first_window_utc', '<=', $window)->exists()) {
            return 'superseded';
        }
        $upper = $newer->min('first_window_utc');
        $current = (clone $generations)->where('agent_generation', $generation)->value('first_window_utc');
        if ($current === null || $window < $current) {
            DB::table('log_forensic_generations')->updateOrInsert(
                ['node_id' => $node, 'agent_generation' => $generation],
                ['first_window_utc' => $window]
            );
            $old = DB::table('log_forensic_inbox')->where('node_id', $node)->where('status', 'applied')
                ->where('agent_generation', '<', $generation)->where('window_start_utc', '>=', $window);
            if ($upper !== null) {
                $old->where('window_start_utc', '<', $upper);
            }
            $oldWindows = (clone $old)->pluck('window_start_utc');
            $old->update(['status' => 'superseded']);
            if ($oldWindows->isNotEmpty()) {
                $rows = DB::table('log_user_node_forensic_5m')->where('node_id', $node)
                    ->whereIn('window_start_utc', $oldWindows);
                if ($upper !== null) {
                    $rows->where('window_start_utc', '<', $upper);
                }
                $rows->delete();
            }
        }

        $payload = json_decode($receipt->report_rows, true, 16, JSON_THROW_ON_ERROR);
        $coverage = $this->coverage($receipt);
        $slot = ['window_start_utc' => $window, 'node_id' => $node];
        DB::table('log_user_node_forensic_5m')->where($slot)->delete();
        $rows = [];
        foreach ($payload['forensic_rows'] as $row) {
            $observedSeconds = $this->observedSeconds($slot, $generation, $row['user_id']);
            $confidence = $row['mapping_confidence'];
            $quality = self::evidenceQuality(
                $coverage['ratio'],
                $coverage['state'],
                $observedSeconds,
                $payload['clock_sync_state'],
                $confidence
            );
            $rows[] = $slot + [
                'window_end_utc' => $payload['window_end_utc'],
                'user_id' => $row['user_id'],
                'agent_generation' => $generation,
                ...array_intersect_key($row, array_flip([
                    ...Schema::ESTIMATES, ...Schema::SHARES, ...Schema::HISTOGRAM, ...Schema::TAXONOMY,
                ])),
                'entry_mapping_id' => $row['entry_mapping_id'],
                'entry_mapping_version' => $row['entry_mapping_version'],
                'mapping_confidence' => $confidence,
                'clock_offset_ms' => $payload['clock_offset_ms'],
                'clock_sync_state' => $payload['clock_sync_state'],
                'observed_connections' => $receipt->observed_connections,
                'dropped_events_ref' => $coverage['dropped'],
                'coverage_ratio' => $coverage['ratio'] === null ? null : number_format($coverage['ratio'], 6, '.', ''),
                'coverage_state' => $coverage['state'],
                'evidence_quality' => $quality,
                'sampled' => false,
            ];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('log_user_node_forensic_5m')->insert($chunk);
        }

        return 'applied';
    }

    private function mappingAtIngest(int $nodeId, string $window): array
    {
        $matches = DB::table('log_entry_mappings as mappings')
            ->join('log_entries as entries', 'entries.entry_id', '=', 'mappings.entry_id')
            ->where('mappings.backend_node_id', $nodeId)
            ->where('mappings.valid_from', '<=', $window)
            ->where(fn ($query) => $query->whereNull('mappings.valid_to')->orWhere('mappings.valid_to', '>', $window))
            ->get(['mappings.mapping_id', 'mappings.mapping_confidence', 'entries.config_version']);
        if ($matches->count() !== 1) {
            return ['entry_mapping_id' => null, 'entry_mapping_version' => null, 'mapping_confidence' => 'AMBIGUOUS'];
        }

        $mapping = $matches->first();

        return [
            'entry_mapping_id' => $mapping->mapping_id,
            'entry_mapping_version' => $mapping->config_version,
            'mapping_confidence' => $mapping->mapping_confidence,
        ];
    }

    private function observedSeconds(array $slot, int $generation, int $userId): int
    {
        $activity = DB::table('log_user_node_activity_5m')->where($slot)
            ->where('user_id', $userId)->where('agent_generation', $generation)->first();
        if ($activity) {
            return (int) $activity->observed_seconds;
        }

        $receipt = DB::table('log_m1_inbox')->where('node_id', $slot['node_id'])
            ->where('window_start_utc', $slot['window_start_utc'])
            ->where('agent_generation', $generation)->whereNotNull('report_rows')->first();
        if (!$receipt) {
            return 0;
        }
        $payload = json_decode($receipt->report_rows, true, 16, JSON_THROW_ON_ERROR);
        foreach ($payload['user_node_rows'] ?? [] as $row) {
            if ((int) $row['user_id'] === $userId) {
                return (int) $row['observed_seconds'];
            }
        }

        return 0;
    }

    private function coverage(object $receipt): array
    {
        $previous = DB::table('log_forensic_inbox')->where('machine_id', $receipt->machine_id)
            ->where('window_start_utc', '<', $receipt->window_start_utc)->where('status', '!=', 'expired')
            ->orderByDesc('window_start_utc')->first();
        $hasPrevious = $previous !== null;
        $consecutive = $hasPrevious && CarbonImmutable::parse($previous->window_start_utc, 'UTC')
            ->addMinutes(5)->toDateTimeString() === $receipt->window_start_utc;
        $sameGeneration = $hasPrevious && (int) $previous->agent_generation === (int) $receipt->agent_generation;
        $coverage = self::coverageState(
            $previous ? (int) $previous->dropped_total : null,
            (int) $receipt->dropped_total,
            (int) $receipt->observed_connections,
            $hasPrevious,
            $consecutive,
            $sameGeneration
        );

        if ($coverage['state'] !== 'measured') {
            return $coverage;
        }

        $m1 = DB::table('log_m1_inbox')->where('node_id', $receipt->node_id)
            ->where('window_start_utc', $receipt->window_start_utc)->first();
        if (!$m1 || (int) $m1->agent_generation !== (int) $receipt->agent_generation) {
            return $coverage;
        }
        $m1Previous = DB::table('log_m1_inbox')->where('node_id', $receipt->node_id)
            ->where('window_start_utc', '<', $receipt->window_start_utc)
            ->where('agent_generation', $receipt->agent_generation)->orderByDesc('window_start_utc')->first();
        if (!$m1Previous || CarbonImmutable::parse($m1Previous->window_start_utc, 'UTC')
            ->addMinutes(5)->toDateTimeString() !== $receipt->window_start_utc
            || (int) $m1->dropped_total < (int) $m1Previous->dropped_total) {
            return $coverage;
        }
        $m1Dropped = (int) $m1->dropped_total - (int) $m1Previous->dropped_total;
        if ($m1Dropped !== $coverage['dropped']) {
            Log::warning('LOG-2 forensic/M1 dropped counter discrepancy; using conservative delta', [
                'node_id' => (int) $receipt->node_id,
                'window_start_utc' => $receipt->window_start_utc,
                'forensic_dropped' => $coverage['dropped'],
                'm1_dropped' => $m1Dropped,
            ]);
            $coverage['dropped'] = max($coverage['dropped'], $m1Dropped);
            $denominator = (int) $receipt->observed_connections + $coverage['dropped'];
            $coverage['ratio'] = $denominator === 0 ? null
                : round((int) $receipt->observed_connections / $denominator, 6);
            $coverage['state'] = $denominator === 0 ? 'undefined_empty' : 'measured';
        }

        return $coverage;
    }
}
