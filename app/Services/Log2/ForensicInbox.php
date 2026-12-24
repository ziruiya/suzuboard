<?php

namespace App\Services\Log2;

use App\Services\Log1\Retention as Log1Retention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class ForensicInbox
{
    public function refuse(): void
    {
        if (!DatabaseSchema::hasTable('log_forensic_state')) {
            return;
        }

        DB::transaction(function () {
            DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
            DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');
        }, 3);
    }

    public function receive(array $report, CarbonImmutable $received, int $machineId): string
    {
        $identity = array_intersect_key($report, array_flip([
            'node_id', 'agent_generation', 'window_start_utc', 'shard_index',
        ]));
        $digestPayload = array_diff_key($report, $identity, ['dropped_total' => true, 'token' => true, 'machine_id' => true]);
        $digest = hash('sha256', json_encode($digestPayload, JSON_THROW_ON_ERROR));
        $mapping = $this->mappingAtIngest(
            (int) $report['node_id'],
            $report['window_start_utc'],
            $report['window_end_utc'],
        );
        $header = [
            'window_end_utc' => $report['window_end_utc'],
            'machine_id' => $machineId,
            'shard_total' => $report['shard_total'],
            'observed_connections' => $report['observed_connections'],
            'carried_domain_unattributed_sessions' => $report['carried_domain_unattributed_sessions'],
            'sketch_overflow_users' => $report['sketch_overflow_users'],
            'sketch_overflow_saturated' => $report['sketch_overflow_saturated'],
            'clock_offset_ms' => $report['clock_offset_ms'],
            'clock_sync_state' => $report['clock_sync_state'],
        ];
        if (array_key_exists('dropped_counter_base_unverified', $report)) {
            $header['dropped_counter_base_unverified'] = $report['dropped_counter_base_unverified'];
        }
        $headerDigest = hash('sha256', json_encode($header, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use (
            $report, $received, $identity, $digest, $machineId, $header, $headerDigest, $mapping
        ) {
            $state = DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
            $windowQuery = DB::table('log_forensic_windows')->where([
                'node_id' => $report['node_id'],
                'window_start_utc' => $report['window_start_utc'],
                'agent_generation' => $report['agent_generation'],
            ]);
            $window = (clone $windowQuery)->lockForUpdate()->first();

            if ($window && ((int) $window->declared_shard_total !== $report['shard_total']
                || !hash_equals($window->header_digest, $headerDigest))) {
                DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                return 'conflict';
            }

            $inbox = DB::table('log_forensic_inbox');
            $existing = (clone $inbox)->where($identity)->lockForUpdate()->first();
            if ($existing) {
                if (!$window) {
                    DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                    return 'conflict';
                }
                if (!hash_equals($existing->digest, $digest)) {
                    DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                    return 'conflict';
                }
                if ($window->superseded_by_generation !== null) {
                    return 'repeat';
                }

                $windowDropChanged = $report['dropped_total'] > (int) $window->dropped_total;
                if ($windowDropChanged) {
                    $windowQuery->update([
                        'dropped_total' => $report['dropped_total'],
                        'late_corrected' => (bool) $window->applied_shard_count || $window->late_corrected,
                    ]);
                    $updatedWindow = $windowQuery->first();
                    if ((int) $updatedWindow->applied_shard_count > 0) {
                        $this->recomputeAffectedWindows(
                            (int) $updatedWindow->node_id,
                            (int) $updatedWindow->agent_generation,
                            $updatedWindow->window_start_utc,
                        );
                    }
                }

                return 'repeat';
            }

            $supersededGeneration = DB::table('log_forensic_generations')->where('node_id', $report['node_id'])
                ->where('agent_generation', '>', $report['agent_generation'])
                ->where('first_window_utc', '<=', $report['window_start_utc'])->exists();
            if (($window && $window->superseded_by_generation !== null) || $supersededGeneration) {
                DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                return 'conflict';
            }

            if ($state->pending_count >= config('log1.max_pending')) {
                DB::table('log_forensic_state')->where('id', 1)->increment('refused_reports');

                return 'full';
            }

            if (!$window) {
                $windowQuery->insert([
                    'node_id' => $report['node_id'],
                    'agent_generation' => $report['agent_generation'],
                    'window_start_utc' => $report['window_start_utc'],
                    'window_end_utc' => $header['window_end_utc'],
                    'machine_id' => $machineId,
                    'header_digest' => $headerDigest,
                    'declared_shard_total' => $report['shard_total'],
                    'received_shard_count' => 0,
                    'applied_shard_count' => 0,
                    'coverage_ratio' => '0.000000',
                    'coverage_state' => 'measured',
                    'observed_connections' => $report['observed_connections'],
                    'carried_domain_unattributed_sessions' => $report['carried_domain_unattributed_sessions'],
                    'dropped_total' => $report['dropped_total'],
                    'sketch_overflow_users' => $report['sketch_overflow_users'],
                    'sketch_overflow_saturated' => $report['sketch_overflow_saturated'],
                    'dropped_counter_base_unverified' => $report['dropped_counter_base_unverified'] ?? null,
                    'clock_offset_ms' => $report['clock_offset_ms'],
                    'clock_sync_state' => $report['clock_sync_state'],
                    'entry_mapping_id' => $mapping['entry_mapping_id'],
                    'entry_mapping_version' => $mapping['entry_mapping_version'],
                    'mapping_confidence' => $mapping['mapping_confidence'],
                ]);
            } elseif ($report['dropped_total'] > (int) $window->dropped_total) {
                $windowQuery->update(['dropped_total' => $report['dropped_total']]);
                $window = $windowQuery->first();
            }

            $stored = ['forensic_rows' => $report['forensic_rows']];
            $inbox->insert($identity + [
                'machine_id' => $machineId,
                'received_at' => $received->toDateTimeString(),
                'digest' => $digest,
                'report_rows' => json_encode($stored, JSON_THROW_ON_ERROR),
            ]);
            $windowQuery->increment('received_shard_count');
            $window = $windowQuery->first();
            if ((int) $window->applied_shard_count > 0) {
                $windowQuery->update(['late_corrected' => true]);
                $this->recomputeAffectedWindows(
                    (int) $window->node_id,
                    (int) $window->agent_generation,
                    $window->window_start_utc,
                );
            }
            DB::table('log_forensic_state')->where('id', 1)->increment('pending_count');

            return 'accepted';
        }, 3);
    }

    public function drain(CarbonImmutable $now, int $limit): array
    {
        $counts = ['applied' => 0, 'superseded' => 0, 'expired' => 0, 'conflict' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $status = DB::transaction(function () use ($now) {
                DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
                $candidate = DB::table('log_forensic_inbox')->where('status', 'pending')
                    ->where('window_start_utc', '<=', $now->subMinutes(5)->toDateTimeString())
                    ->orderBy('window_start_utc')->orderBy('node_id')->orderBy('agent_generation')
                    ->orderBy('shard_index')->first();
                if (!$candidate) {
                    return null;
                }
                DB::table('log_forensic_windows')->where([
                    'node_id' => $candidate->node_id,
                    'window_start_utc' => $candidate->window_start_utc,
                    'agent_generation' => $candidate->agent_generation,
                ])->lockForUpdate()->first();
                $receipt = DB::table('log_forensic_inbox')->where('id', $candidate->id)
                    ->lockForUpdate()->first();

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

    public static function evidenceQuality(
        ?float $coverage,
        string $coverageState,
        int $observedSeconds,
        ?string $clockState,
        string $mappingConfidence,
        bool $sampled = false,
        bool $countsOnly = false,
        bool $targetIpMissing = false,
        bool $lateCorrected = false,
        bool $m1Missing = false,
        bool $sketchOverflow = false,
        ?int $appliedShards = null,
        ?int $declaredShards = null,
        bool $carriedDomainMissing = false,
        bool $partialIpMissing = false,
        bool $sketchOverflowSaturated = false,
    ): string {
        $deductions = 0;
        if ($coverageState !== 'measured' || $coverage === null) {
            $deductions++;
        } elseif ($appliedShards !== null && $declaredShards !== null) {
            if ($appliedShards < $declaredShards) {
                $deductions += 2;
            }
        } else {
            $deductions += $coverage < 1.0 ? 2 : 0;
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
            default => 1,
        };
        foreach ([
            $sampled, $countsOnly, $targetIpMissing, $lateCorrected, $m1Missing,
            $sketchOverflow, $carriedDomainMissing, $sketchOverflowSaturated,
        ] as $missing) {
            if ($missing) {
                $deductions++;
            }
        }
        // IP-unavailability signals use one partial-IP dimension; do not stack
        // target-IP missing and domain-target attribution for the same deduction.
        if ($partialIpMissing && !$targetIpMissing) {
            $deductions++;
        }
        $score = max(1, min(3, 3 - $deductions));

        return [3 => 'HIGH', 2 => 'MED', 1 => 'LOW'][$score];
    }

    private function apply(object $receipt, CarbonImmutable $now): string
    {
        $windowStart = $receipt->window_start_utc;
        $node = (int) $receipt->node_id;
        $generation = (int) $receipt->agent_generation;
        if ($windowStart < Log1Retention::cutoff($now, 3)->toDateTimeString()) {
            return 'expired';
        }

        $generations = DB::table('log_forensic_generations')->where('node_id', $node);
        $newer = (clone $generations)->where('agent_generation', '>', $generation);
        if ((clone $newer)->where('first_window_utc', '<=', $windowStart)->exists()) {
            return 'superseded';
        }

        // Conflict detection must precede any mutation (F-P-22-11): the
        // generation-registration block below deletes old-generation facts
        // for this window, so an incoming-user conflict has to be decided
        // here, before it runs -- a conflict must delete nothing. The
        // identical check after the window lock stays as a backstop.
        $payload = json_decode($receipt->report_rows, true, 16, JSON_THROW_ON_ERROR);
        $incomingUserIds = array_map(
            static fn (array $row): int => (int) $row['user_id'],
            $payload['forensic_rows'],
        );
        if ($incomingUserIds && DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $windowStart)
            ->where('node_id', $node)
            ->where('agent_generation', $generation)
            ->whereIn('user_id', $incomingUserIds)
            ->exists()) {
            return 'conflict';
        }
        $upper = $newer->min('first_window_utc');
        $current = (clone $generations)->where('agent_generation', $generation)->value('first_window_utc');
        if ($current === null || $windowStart < $current) {
            DB::table('log_forensic_generations')->updateOrInsert(
                ['node_id' => $node, 'agent_generation' => $generation],
                ['first_window_utc' => $windowStart]
            );
            $oldWindowsQuery = DB::table('log_forensic_windows')->where('node_id', $node)
                ->where('agent_generation', '<', $generation)->where('window_start_utc', '>=', $windowStart)
                ->whereNull('superseded_by_generation');
            if ($upper !== null) {
                $oldWindowsQuery->where('window_start_utc', '<', $upper);
            }
            $oldWindows = (clone $oldWindowsQuery)->pluck('window_start_utc')->unique();
            $oldWindowsQuery->update([
                'superseded_by_generation' => $generation,
                'superseded_at' => $now->toDateTimeString(),
            ]);
            if ($oldWindows->isNotEmpty()) {
                // Generation replacement is whole-window; normal shard application only upserts.
                DB::table('log_user_node_forensic_5m')->where('node_id', $node)
                    ->where('agent_generation', '<', $generation)
                    ->whereIn('window_start_utc', $oldWindows)->delete();
                DB::table('log_forensic_inbox')->where('node_id', $node)->where('status', 'applied')
                    ->where('agent_generation', '<', $generation)->whereIn('window_start_utc', $oldWindows)
                    ->update(['status' => 'superseded']);
            }
        }

        $windowQuery = DB::table('log_forensic_windows')->where([
            'node_id' => $node, 'window_start_utc' => $windowStart, 'agent_generation' => $generation,
        ]);
        $window = (clone $windowQuery)->lockForUpdate()->first();
        if (!$window || $window->superseded_by_generation !== null) {
            return 'superseded';
        }

        $payload = json_decode($receipt->report_rows, true, 16, JSON_THROW_ON_ERROR);
        $incomingUserIds = array_map(
            static fn (array $row): int => (int) $row['user_id'],
            $payload['forensic_rows'],
        );
        // Same-generation duplicate guard. Cross-generation replacement is
        // NOT decided here: it is governed above by the generations registry
        // (a shard whose generation is superseded returns 'superseded'), and
        // the pinned authoritative-window flow (ForensicDiagnosticsTest
        // test_r2b_authoritative_window_selection_across_generations) requires
        // a non-superseded generation to be able to land over a deregistered
        // generation's fact via the (window, node, user) upsert. Widening this
        // pre-check to all generations breaks that pinned flow; the receipt's
        // F-P-22-12 alignment question is registered for chief-review ruling
        // in the build note instead of being hard-changed here.
        if ($incomingUserIds && DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $windowStart)
            ->where('node_id', $node)
            ->where('agent_generation', $generation)
            ->whereIn('user_id', $incomingUserIds)
            ->exists()) {
            return 'conflict';
        }
        $windowQuery->increment('applied_shard_count');
        $window = $windowQuery->first();
        $coverage = $this->coverageForWindow($window);
        $m1Snapshot = $this->effectiveM1Snapshot($node, $generation, $windowStart);

        $rows = [];
        foreach ($payload['forensic_rows'] as $row) {
            $rows[] = $this->factRow($row, $window, $coverage, $m1Snapshot);
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('log_user_node_forensic_5m')->upsert(
                $chunk,
                ['window_start_utc', 'node_id', 'user_id'],
                [
                    'window_end_utc', 'agent_generation', ...Schema::ESTIMATES, ...Schema::SHARES,
                    ...Schema::HISTOGRAM, ...Schema::TAXONOMY, 'domain_target_sessions',
                    'entry_mapping_id', 'entry_mapping_version',
                    'mapping_confidence', 'coverage_ratio', 'coverage_state', 'evidence_quality', 'sampled',
                ]
            );
        }
        $this->recomputeAffectedWindows($node, $generation, $windowStart);

        return 'applied';
    }

    private function factRow(array $row, object $window, array $coverage, ?array $m1Snapshot = null): array
    {
        $slot = [
            'window_start_utc' => $window->window_start_utc,
            'node_id' => (int) $window->node_id,
        ];
        $m1Snapshot ??= $this->effectiveM1Snapshot(
            (int) $window->node_id,
            (int) $window->agent_generation,
            $window->window_start_utc,
        );
        $evidence = $m1Snapshot['by_user'][(int) $row['user_id']]
            ?? ['evidence_present' => false, 'observed_seconds' => 0];
        $observedSeconds = $evidence['observed_seconds'];
        $m1Missing = !$evidence['evidence_present'];
        $estimates = array_intersect_key($row, array_flip([...Schema::ESTIMATES, ...Schema::SHARES]));
        $countsOnly = count(array_filter($estimates, fn ($value) => $value !== null)) === 0;
        $targetIpMissing = $row['dest_ip_est_v4'] === null && $row['dest_ip_est_v6'] === null;
        $domainTargetSessions = (int) ($row['domain_target_sessions'] ?? 0);
        $familyXor = (($row['dest_ip_est_v4'] === null) XOR ($row['dest_ip_est_v6'] === null));
        $partialIpMissing = $domainTargetSessions > 0
            || (
                $familyXor
                && $row['dest_port_est'] === null
                && (
                    $row['dest_ip_est_v4'] !== null
                    || $row['dest_ip_est_v6'] !== null
                    || $row['dest_top1_share'] !== null
                    || $row['dest_top5_share'] !== null
                )
            );
        $quality = self::evidenceQuality(
            $coverage['ratio'],
            $coverage['state'],
            $observedSeconds,
            $window->clock_sync_state,
            $window->mapping_confidence,
            false,
            $countsOnly,
            $targetIpMissing,
            (bool) $window->late_corrected,
            $m1Missing,
            (int) $window->sketch_overflow_users > 0 || (bool) $window->sketch_overflow_saturated,
            (int) $window->applied_shard_count,
            $window->declared_shard_total === null ? null : (int) $window->declared_shard_total,
            (int) $window->carried_domain_unattributed_sessions > 0,
            $partialIpMissing,
        );

        return $slot + [
            'window_end_utc' => $window->window_end_utc,
            'user_id' => $row['user_id'],
            'agent_generation' => (int) $window->agent_generation,
        ] + array_intersect_key($row, array_flip([
            ...Schema::ESTIMATES, ...Schema::SHARES, ...Schema::HISTOGRAM, ...Schema::TAXONOMY,
        ])) + [
            'domain_target_sessions' => $domainTargetSessions,
            'entry_mapping_id' => $window->entry_mapping_id,
            'entry_mapping_version' => $window->entry_mapping_version,
            'mapping_confidence' => $window->mapping_confidence,
            'coverage_ratio' => $coverage['ratio'] === null ? null : number_format($coverage['ratio'], 6, '.', ''),
            'coverage_state' => $coverage['state'],
            'evidence_quality' => $quality,
            'sampled' => false,
        ];
    }

    public function recomputeAffectedWindows(
        int $node,
        int $generation,
        string $from,
        bool $windowOnly = false,
        ?array $snapshots = null,
    ): void
    {
        $windows = DB::table('log_forensic_windows')->where('node_id', $node)
            ->where('agent_generation', $generation)->where('window_start_utc', '>=', $from)
            ->when($windowOnly, fn ($query) => $query->where('window_start_utc', $from))
            ->whereNull('superseded_by_generation')->orderBy('window_start_utc')->get();
        foreach ($windows as $window) {
            // One transaction per window and chunked fact handling: a late
            // shard can no longer leave a window half-recomputed, and fact
            // rows are loaded/updated in bounded chunks instead of all at once.
            DB::transaction(function () use ($node, $generation, $window, $snapshots) {
                $window = DB::table('log_forensic_windows')->where([
                    'node_id' => $node,
                    'window_start_utc' => $window->window_start_utc,
                    'agent_generation' => $generation,
                ])->lockForUpdate()->first();
                if (!$window) {
                    return;
                }
                $m1Snapshot = ($snapshots !== null && isset($snapshots[$window->window_start_utc]))
                    ? $snapshots[$window->window_start_utc]
                    : $this->effectiveM1Snapshot($node, $generation, $window->window_start_utc);
                $coverage = $this->coverageForWindow($window);
                $fingerprint = $this->m1FingerprintFromSnapshot($window, $m1Snapshot);
                DB::table('log_forensic_windows')->where([
                    'node_id' => $node,
                    'window_start_utc' => $window->window_start_utc,
                    'agent_generation' => $generation,
                ])->update([
                    'coverage_ratio' => $coverage['ratio'] === null ? null : number_format($coverage['ratio'], 6, '.', ''),
                    'coverage_state' => $coverage['state'],
                    'm1_fingerprint' => $fingerprint,
                ]);
                $fresh = DB::table('log_forensic_windows')->where([
                    'node_id' => $node,
                    'window_start_utc' => $window->window_start_utc,
                    'agent_generation' => $generation,
                ])->first();
                $slot = ['window_start_utc' => $fresh->window_start_utc, 'node_id' => $node];
                DB::table('log_user_node_forensic_5m')->where($slot)
                    ->where('agent_generation', $generation)->orderBy('user_id')
                    ->chunk(100, function ($facts) use ($slot, $generation, $fresh, $coverage, $m1Snapshot) {
                        foreach ($facts as $fact) {
                            $row = (array) $fact;
                            unset($row['window_start_utc'], $row['node_id'], $row['window_end_utc'], $row['user_id'],
                                $row['agent_generation'], $row['entry_mapping_id'], $row['entry_mapping_version'],
                                $row['mapping_confidence'], $row['coverage_ratio'],
                                $row['coverage_state'], $row['evidence_quality'], $row['sampled']);
                            $updated = $this->factRow(
                                $row + ['user_id' => (int) $fact->user_id],
                                $fresh,
                                $coverage,
                                $m1Snapshot,
                            );
                            DB::table('log_user_node_forensic_5m')->where($slot)->where('user_id', $fact->user_id)
                                ->where('agent_generation', $generation)->update([
                                    'coverage_ratio' => $updated['coverage_ratio'],
                                    'coverage_state' => $updated['coverage_state'],
                                    'evidence_quality' => $updated['evidence_quality'],
                                ]);
                        }
                    });
            }, 3);
        }
    }

    private function coverageForWindow(object $window): array
    {
        if ($window->declared_shard_total === null || (int) $window->declared_shard_total < 1) {
            return ['ratio' => null, 'state' => 'unknown_no_basis'];
        }
        if ($window->agent_generation === null) {
            return ['ratio' => null, 'state' => 'unknown_generation'];
        }
        $declared = (int) $window->declared_shard_total;
        $applied = min($declared, (int) $window->applied_shard_count);

        return [
            'ratio' => $applied / $declared,
            'state' => 'measured',
        ];
    }

    // dropped_events_ref is no longer written: there is no boot/instance identity
    // or persistent counter token that could prove a reference value (ex-stub removed).

    private function mappingAtIngest(int $nodeId, string $windowStart, string $windowEnd): array
    {
        $matches = DB::table('log_entry_mappings')
            ->where('backend_node_id', $nodeId)
            ->where('provenance', '!=', 'patrol-detection')
            ->where('valid_from', '<', $windowEnd)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>', $windowStart))
            ->orderBy('valid_from')->get([
                'mapping_id', 'mapping_confidence', 'valid_from', 'valid_to',
            ]);
        if ($matches->count() !== 1) {
            return ['entry_mapping_id' => null, 'entry_mapping_version' => null, 'mapping_confidence' => 'AMBIGUOUS'];
        }
        $mapping = $matches->first();
        if ($mapping->valid_from > $windowStart
            || ($mapping->valid_to !== null && $mapping->valid_to < $windowEnd)) {
            return ['entry_mapping_id' => null, 'entry_mapping_version' => null, 'mapping_confidence' => 'AMBIGUOUS'];
        }

        return [
            'entry_mapping_id' => $mapping->mapping_id,
            'entry_mapping_version' => $mapping->mapping_id . '@' . $mapping->valid_from,
            'mapping_confidence' => $mapping->mapping_confidence,
        ];
    }

    public static function isAuthoritativeWindow(object $window): bool
    {
        $siblings = DB::table('log_forensic_windows')
            ->where('node_id', $window->node_id)
            ->where('window_start_utc', $window->window_start_utc)
            ->whereNull('superseded_by_generation')
            ->where('agent_generation', '!=', $window->agent_generation)
            ->get(['agent_generation', 'applied_shard_count']);
        if ((int) $window->applied_shard_count === 0) {
            return $siblings->isEmpty();
        }
        foreach ($siblings as $sibling) {
            if ((int) $sibling->applied_shard_count === 0) {
                continue;
            }
            if ((int) $sibling->agent_generation > (int) $window->agent_generation) {
                return false;
            }
        }
        return true;
    }

    public function m1Fingerprint(int $node, int $generation, string $windowStart): string
    {
        $snapshot = $this->effectiveM1Snapshot($node, $generation, $windowStart);
        return $this->m1FingerprintFromSnapshot((object) [
            'node_id' => $node,
            'window_start_utc' => $windowStart,
            'agent_generation' => $generation,
        ], $snapshot);
    }

    public function m1FingerprintFromSnapshot(object $window, array $snapshot): string
    {
        return hash('sha256', json_encode([
            'window_identity' => [
                'node_id' => (int) $window->node_id,
                'window_start_utc' => $window->window_start_utc,
                'agent_generation' => (int) $window->agent_generation,
            ],
            'effective_m1_evidence' => $snapshot['ordered'],
            'generation_context' => $snapshot['generations'],
        ], JSON_THROW_ON_ERROR));
    }

    public function effectiveM1Snapshot(int $node, int $generation, string $windowStart): array
    {
        $slot = ['node_id' => $node, 'window_start_utc' => $windowStart];
        $byUser = [];

        $activityRows = DB::table('log_user_node_activity_5m')
            ->where($slot)->where('agent_generation', $generation)
            ->orderBy('user_id')->get(['user_id', 'observed_seconds']);
        foreach ($activityRows as $row) {
            $byUser[(int) $row->user_id] = [
                'evidence_present' => true,
                'observed_seconds' => (int) $row->observed_seconds,
            ];
        }

        // F-P-22-13: only applied M1 reports are effective evidence (the
        // same rule as Rollups::users()). Pending/superseded/expired reports
        // must not establish evidence_present, evidence_quality or the
        // m1 fingerprint.
        $fallbackRows = DB::table('log_m1_inbox')
            ->where($slot)->where('agent_generation', $generation)
            ->where('status', 'applied')
            ->whereNotNull('report_rows')->orderBy('id')->get(['id', 'status', 'report_rows']);
        $receipts = [];
        foreach ($fallbackRows as $receipt) {
            $receipts[] = ['id' => (int) $receipt->id, 'status' => (string) $receipt->status];
            $payload = json_decode($receipt->report_rows, true, 16, JSON_THROW_ON_ERROR);
            foreach ($payload['user_node_rows'] ?? [] as $row) {
                $userId = (int) $row['user_id'];
                if (!array_key_exists($userId, $byUser)) {
                    $byUser[$userId] = [
                        'evidence_present' => true,
                        'observed_seconds' => (int) $row['observed_seconds'],
                    ];
                }
            }
        }

        $factUserIds = DB::table('log_user_node_forensic_5m')
            ->where($slot)->where('agent_generation', $generation)
            ->orderBy('user_id')->pluck('user_id')->map(fn ($value) => (int) $value)->all();
        foreach ($factUserIds as $userId) {
            if (!array_key_exists($userId, $byUser)) {
                $byUser[$userId] = ['evidence_present' => false, 'observed_seconds' => 0];
            }
        }

        ksort($byUser, SORT_NUMERIC);
        $ordered = [];
        foreach ($byUser as $userId => $evidence) {
            $ordered[] = [
                'user_id' => $userId,
                'evidence_present' => $evidence['evidence_present'],
                'observed_seconds' => $evidence['observed_seconds'],
            ];
        }

        $generations = DB::table('log_user_node_activity_5m')->where($slot)
            ->pluck('agent_generation')->merge(
                DB::table('log_m1_inbox')->where($slot)->whereNotNull('report_rows')
                    ->pluck('agent_generation')
            )->map(fn ($value) => (int) $value)->unique()->sort()->values()->all();

        return [
            'by_user' => $byUser,
            'ordered' => $ordered,
            'generations' => $generations,
            'receipts' => $receipts,
        ];
    }
}
