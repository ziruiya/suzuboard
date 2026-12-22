<?php

namespace Tests\Feature\Log3;

use App\Services\Log3\BrowseReconcile;
use App\Services\Log3\EntryMappingResolver;
use App\Services\Log3\InvestigationQuery;
use App\Services\Log3\RetentionPurge;
use App\Services\Log3\SignalCorrelator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-061 regression tests for findings F-P-23-01, 02, 07, 09, 12.
 */
class Log3FixR2P2061Test extends TestCase
{
    use RefreshDatabase;

    private EntryMappingResolver $mappings;
    private object $mapping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mappings = app(EntryMappingResolver::class);
        $this->mapping = $this->mappings->register([
            'mapping_version' => 'entry-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => 81,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [901, 902]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
    }

    // F-P-23-01: GOV bytes must be allocated per node+window, not per window
    // only. The same user on two nodes in one window must not be credited
    // with the cross-node total on each of his rows.
    public function test_l2_gov_bytes_are_per_node_not_per_window(): void
    {
        $this->addWindow(901, '2026-12-01 11:00:00', 10);
        $this->addWindow(902, '2026-12-01 11:00:00', 10);
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $end = $start->addMinutes(5);
        $this->addGovUsage(901, 10, $start, $end, 300);
        $this->addGovUsage(902, 10, $start, $end, 100);
        $this->addGovUsage(902, 11, $start, $end, 100);

        $l2 = app(InvestigationQuery::class)->l2((int) $this->mapping->id, $start, $end);
        $this->assertCount(2, $l2['rows']);
        $byNode = collect($l2['rows'])->keyBy('node_id');
        $this->assertEqualsWithDelta(300.0, $byNode[901]['flow_bytes'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $byNode[901]['flow_share'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $byNode[902]['flow_bytes'], 0.0001);
        $this->assertEqualsWithDelta(0.5, $byNode[902]['flow_share'], 0.0001);
    }

    // F-P-23-02: govUsage() must resolve mappings with the same forensic
    // hints forensicRows() passes, so the two paths cannot resolve the same
    // window to different mappings. EntryMappingResolver is final and the
    // hints only travel in the resolve() call itself, so the call-site
    // contract is asserted on the source of the govUsage() method.
    public function test_gov_usage_passes_the_same_forensic_hints_as_forensic_rows(): void
    {
        $source = file_get_contents(app_path('Services/Log3/InvestigationQuery.php'));
        $govUsage = substr($source, strpos($source, 'function govUsage'));
        $govUsage = substr($govUsage, 0, strpos($govUsage, 'private function eventMetrics'));
        $this->assertStringContainsString("'forensic_entry_mapping_id' => \$window->entry_mapping_id", $govUsage);
        $this->assertStringContainsString("'forensic_entry_mapping_version' => \$window->entry_mapping_version", $govUsage);
    }

    // F-P-23-07: the "no live evidence slice" guard must be re-checked by
    // the delete itself. A slice inserted between selection and deletion
    // (simulated by a query listener firing on the selection query) must
    // keep the freeze command alive.
    public function test_freeze_command_survives_slice_created_between_selection_and_delete(): void
    {
        $now = CarbonImmutable::parse('2026-12-11T00:00:00Z');
        $this->travelTo($now);
        $freezeId = DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => 'f-race',
            'entry_mapping_id' => 1,
            'entry_mapping_version' => 'entry-v1',
            'machine_id' => 1,
            'node_id' => 1,
            'user_ids' => json_encode([42]),
            'window_start_utc' => $now->subDays(31)->subHour()->toDateTimeString(),
            'window_end_utc' => $now->subDays(31)->toDateTimeString(),
            'reason' => 'race test',
            'issued_by' => 'tester',
            'status' => 'uploaded',
            'created_at' => $now->subDays(31)->toDateTimeString(),
            'updated_at' => $now->subDays(31)->toDateTimeString(),
        ]);

        $fired = false;
        DB::listen(function ($query) use (&$fired, $freezeId, $now): void {
            if ($fired) {
                return;
            }
            $sql = strtolower($query->sql);
            if (str_starts_with(trim($sql), 'select')
                && str_contains($sql, 'log3_freeze_commands')
                && str_contains($sql, 'not exists')) {
                $fired = true;
                DB::table('log3_evidence_slices')->insert([
                    'command_id' => $freezeId,
                    'machine_id' => 1,
                    'node_id' => 1,
                    'agent_generation' => 1,
                    'entry_mapping_id' => 1,
                    'entry_mapping_version' => 'entry-v1',
                    'window_start_utc' => $now->subDays(31)->subHour()->toDateTimeString(),
                    'window_end_utc' => $now->subDays(31)->toDateTimeString(),
                    'row_count' => 3,
                    'sha256' => str_repeat('b', 64),
                    'freeze_reason' => 'race test',
                    'operator' => 'tester',
                    'received_at' => $now->subDays(31)->toDateTimeString(),
                    'expires_at' => $now->addDays(10)->toDateTimeString(),
                ]);
            }
        });

        app(RetentionPurge::class)->purge($now);

        $this->assertTrue($fired, 'selection query for freeze commands was not observed');
        $this->assertTrue(
            DB::table('log3_freeze_commands')->where('id', $freezeId)->exists(),
            'freeze command was deleted although a live slice appeared before the delete ran',
        );
    }

    // F-P-23-09: a reconcile() failure after deletions must not skip the
    // audit row for the records already destroyed; the failure still
    // propagates to the caller after auditing.
    public function test_audit_row_is_written_even_when_reconcile_throws(): void
    {
        $now = CarbonImmutable::parse('2026-12-11T00:00:00Z');
        $this->travelTo($now);
        DB::table('log3_ambiguous_entries')->insert([
            'observation_key' => str_pad('audit-race', 64, '0'),
            'node_id' => 1,
            'agent_generation' => 1,
            'subject_user_id' => 42,
            'entry_identifier' => 'entry-audit-race',
            'window_start_utc' => $now->subDays(31)->toDateTimeString(),
            'reason' => 'unresolved',
            'original_association_key' => json_encode(['k' => 'audit-race']),
            'created_at' => $now->subDays(31)->toDateTimeString(),
        ]);
        $this->app->instance(BrowseReconcile::class, new class extends BrowseReconcile
        {
            public function reconcile(CarbonImmutable $now, array $stageOrphans = []): array
            {
                throw new \RuntimeException('reconcile boom');
            }
        });

        try {
            app(RetentionPurge::class)->purge($now);
            $this->fail('purge() must propagate the reconcile failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('reconcile boom', $e->getMessage());
        }

        $this->assertSame(0, DB::table('log3_ambiguous_entries')->count());
        $audit = DB::table('log3_access_audit')->where('actor_id', 'log3:purge-retention')->get();
        $this->assertCount(1, $audit);
        $scope = json_decode($audit->first()->scope, true);
        $this->assertSame(1, $scope['deleted']['log3_ambiguous_entries']);
        $this->assertSame('reconcile boom', $scope['reconcile_error']);
    }

    // F-P-23-12: a non-positive baseline window must fail closed instead of
    // silently marking every event baseline_absent, and pre-existing events
    // must not be deleted.
    public function test_correlate_rejects_non_positive_baseline_hours(): void
    {
        config(['log3.baseline_hours' => 0]);
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $this->seedSignalEvent($start);
        $this->addWindow(901, '2026-12-01 11:00:00', 10);

        try {
            app(SignalCorrelator::class)->correlate((int) $this->mapping->id, $start, $start->addMinutes(5));
            $this->fail('correlate() must reject baseline_hours=0');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('baseline_hours', $e->getMessage());
        }
        $this->assertSame(1, DB::table('log3_signal_events')->count());
    }

    // F-P-23-12: missing signal thresholds must fail closed instead of
    // degrading to zero thresholds that trigger every signal.
    public function test_correlate_rejects_missing_signal_thresholds(): void
    {
        config(['log3.signal_thresholds' => null]);
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $this->seedSignalEvent($start);
        $this->addWindow(901, '2026-12-01 11:00:00', 10);

        try {
            app(SignalCorrelator::class)->correlate((int) $this->mapping->id, $start, $start->addMinutes(5));
            $this->fail('correlate() must reject missing signal_thresholds');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('signal_thresholds', $e->getMessage());
        }
        $this->assertSame(1, DB::table('log3_signal_events')->count());
    }

    private function seedSignalEvent(CarbonImmutable $windowStart): void
    {
        DB::table('log3_signal_events')->insert([
            'event_key' => str_repeat('c', 64),
            'entry_mapping_id' => (int) $this->mapping->id,
            'mapping_version' => 'entry-v1',
            'window_start_utc' => $windowStart->toDateTimeString(),
            'signal_kind' => 'S2',
            'subject_user_id' => 42,
            'metrics' => json_encode(['x' => 1]),
            'evidence_quality' => 'HIGH',
            'created_at' => $windowStart->toDateTimeString(),
        ]);
    }

    private function addWindow(int $nodeId, string $windowStart, int $userId): void
    {
        $start = CarbonImmutable::parse($windowStart, 'UTC');
        DB::table('log_forensic_windows')->insert([
            'node_id' => $nodeId,
            'agent_generation' => 7,
            'window_start_utc' => $start->toDateTimeString(),
            'window_end_utc' => $start->addMinutes(5)->toDateTimeString(),
            'machine_id' => 81,
            'header_digest' => str_repeat('a', 64),
            'declared_shard_total' => 1,
            'received_shard_count' => 1,
            'applied_shard_count' => 1,
            'coverage_ratio' => '1.000000',
            'coverage_state' => 'measured',
            'observed_connections' => 100,
            'carried_domain_unattributed_sessions' => 0,
            'dropped_total' => 0,
            'sketch_overflow_users' => 0,
            'sketch_overflow_saturated' => false,
            'mapping_confidence' => 'VERIFIED_DIRECT',
        ]);
        DB::table('log_user_node_forensic_5m')->insert([
            'window_start_utc' => $start->toDateTimeString(),
            'window_end_utc' => $start->addMinutes(5)->toDateTimeString(),
            'node_id' => $nodeId,
            'user_id' => $userId,
            'agent_generation' => 7,
            'dest_ip_est_v4' => 10,
            'dest_ip_est_v6' => null,
            'dest_prefix_est_v4' => 10,
            'dest_prefix_est_v6' => null,
            'dest_port_est' => 2,
            'dest_top1_share' => 0.30,
            'dest_top5_share' => 0.9,
            'port_web' => 1,
            'port_dns' => 0,
            'port_mail' => 0,
            'port_other_low' => 0,
            'port_high' => 1,
            'port_udp_other' => 0,
            'taxonomy_dial_fail' => 1,
            'taxonomy_policy_close' => 99,
            'taxonomy_established_close_undifferentiated' => 0,
            'domain_target_sessions' => 0,
            'entry_mapping_id' => 55,
            'entry_mapping_version' => '55@2026-12-01 09:00:00',
            'mapping_confidence' => 'VERIFIED_DIRECT',
            'coverage_ratio' => '1.000000',
            'coverage_state' => 'measured',
            'evidence_quality' => 'HIGH',
            'sampled' => false,
        ]);
    }

    private function addGovUsage(int $nodeId, int $userId, CarbonImmutable $from, CarbonImmutable $to, int $bytes): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $userId,
            'node_id' => $nodeId,
            'batch_identity' => 'r2p2061-' . $nodeId . '-' . $userId . '-' . $from->timestamp,
            'collected_from' => $from->timestamp,
            'collected_to' => $to->timestamp,
            'bytes_up' => $bytes,
            'bytes_down' => 0,
            'accounted_at' => $to->timestamp,
            'projected_at' => $to->timestamp,
        ]);
    }
}
