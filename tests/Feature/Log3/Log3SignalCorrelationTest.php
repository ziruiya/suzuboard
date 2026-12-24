<?php

namespace Tests\Feature\Log3;

use App\Services\Log3\EntryMappingResolver;
use App\Services\Log3\InvestigationQuery;
use App\Services\Log3\SignalCorrelator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class Log3SignalCorrelationTest extends TestCase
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
            'alias_set' => ['node_ids' => [901]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
    }

    public function test_signal_thresholds_and_full_context_keys_feed_l1_l2_and_gov_share(): void
    {
        $this->addWindow('2026-12-01 10:00:00', $this->fact(10, 1, 10, 0.30));
        $this->addWindow('2026-12-01 10:05:00', $this->fact(10, 1, 10, 0.30));
        $this->addWindow('2026-12-01 11:00:00', $this->fact(10, 50, 200, 0.80));

        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $end = $start->addMinutes(5);
        $this->addGovUsage(10, $start, $end, 500);
        $this->addGovUsage(11, $start, $end, 500);

        $events = app(SignalCorrelator::class)->correlate(
            (int) $this->mapping->id,
            $start,
            $end,
        );
        $triggered = array_filter($events, function (array $event): bool {
            $metrics = json_decode($event['values']['metrics'], true, 16, JSON_THROW_ON_ERROR);

            return (bool) ($metrics['triggered'] ?? false);
        });
        $this->assertCount(4, $triggered);
        $this->assertSame(['S2', 'S3', 'S5', 'S5'], collect($triggered)
            ->map(fn (array $event) => $event['values']['signal_kind'])->sort()->values()->all());
        $s2 = collect($triggered)->first(fn (array $event) => $event['values']['signal_kind'] === 'S2');
        $s2Metrics = json_decode($s2['values']['metrics'], true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame([
            'node_id' => 901,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'forensic_entry_mapping_version' => '55@2026-12-01 09:00:00',
        ], $s2Metrics['source_contexts'][0]);

        $l1 = app(InvestigationQuery::class)->l1((int) $this->mapping->id, $start, $end);
        $this->assertSame(1, $l1['impact']['user_count']);
        $this->assertSame(['S2' => 1, 'S3' => 1, 'S5' => 2], $l1['impact']['signal_composition']);

        $l2 = app(InvestigationQuery::class)->l2((int) $this->mapping->id, $start, $end);
        $this->assertCount(1, $l2['rows']);
        $this->assertSame(10, $l2['rows'][0]['subject_user_id']);
        $this->assertEqualsWithDelta(0.5, $l2['rows'][0]['flow_share'], 0.0001);
        $this->assertEqualsWithDelta(50.0, $l2['rows'][0]['deviation_multiple'], 0.0001);
    }

    public function test_missing_baseline_is_recorded_without_trigger_and_quality_only_downgrades(): void
    {
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $this->addWindow('2026-12-01 11:00:00', $this->fact(10, 50, 200, 0.80));

        $events = app(SignalCorrelator::class)->correlate(
            (int) $this->mapping->id,
            $start,
            $start->addMinutes(5),
        );
        $this->assertNotEmpty($events);
        // F-TP-08-14: pin the full evaluation set for the no-baseline
        // case (count and signal_kind multiset, ground-truth probed
        // against the correlator), not only the per-event flags — a
        // correlator that dropped or duplicated one kind would
        // otherwise stay green here.
        $this->assertCount(4, $events);
        $this->assertSame(['S2', 'S3', 'S5', 'S5'], collect($events)
            ->map(fn (array $event) => $event['values']['signal_kind'])->sort()->values()->all());
        foreach ($events as $event) {
            $metrics = json_decode($event['values']['metrics'], true, 16, JSON_THROW_ON_ERROR);
            $this->assertTrue($metrics['baseline_absent']);
            $this->assertFalse($metrics['triggered']);
            $this->assertSame('MED', $event['values']['evidence_quality']);
        }
        $this->assertSame(0, app(InvestigationQuery::class)
            ->l1((int) $this->mapping->id, $start, $start->addMinutes(5))['impact']['user_count']);
    }

    public function test_unresolved_or_overlapping_mappings_are_persisted_as_ambiguous(): void
    {
        $start = '2026-12-01 11:00:00';
        $missing = $this->mappings->resolve(999, $start, 7, 10);
        $this->assertNull($missing['mapping']);
        $this->assertSame('no_mapping', $missing['reason']);

        // R2-P2-060 / F-P-22-29: register() now refuses overlapping
        // mappings, so the pre-existing (legacy) overlap this test needs
        // is seeded directly, exactly as pre-guard data would stand.
        // Assertions below are unchanged.
        $overlap = $this->legacyOverlap();
        $ambiguous = $this->mappings->resolve(901, $start, 7, 10);
        $this->assertNull($ambiguous['mapping']);
        $this->assertSame('multiple_mappings', $ambiguous['reason']);
        $this->assertContains((int) $this->mapping->id, $ambiguous['candidate_mapping_ids']);
        $this->assertDatabaseHas('log3_ambiguous_entries', [
            'node_id' => 901,
            'window_start_utc' => $start,
            'reason' => 'multiple_mappings',
        ]);
        // The isolation property is not "two inserts got different PKs"
        // (always true) but that the overlap is its own registration and
        // resolve() names BOTH mappings as the ambiguity candidates.
        $this->assertSame('entry-v2', $overlap->mapping_version);
        $this->assertSame('B', $overlap->group_key);
        $this->assertEqualsCanonicalizing(
            [(int) $this->mapping->id, (int) $overlap->id],
            array_map('intval', $ambiguous['candidate_mapping_ids'])
        );
    }

    public function test_retired_mapping_keeps_its_historical_effective_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        $this->assertTrue($this->mappings->retire((int) $this->mapping->id));

        $historical = $this->mappings->resolve(901, '2026-12-01 11:00:00', 7);
        $future = $this->mappings->resolve(901, '2026-12-02 12:00:00', 7);

        $this->assertSame((int) $this->mapping->id, (int) $historical['mapping']->id);
        $this->assertNull($future['mapping']);
        $this->assertSame('no_mapping', $future['reason']);
    }

    public function test_ambiguous_user_is_not_ranked_in_l2(): void
    {
        // R2-P2-060 / F-P-22-29: register() now refuses overlapping
        // mappings, so the pre-existing (legacy) overlap this test needs
        // is seeded directly, exactly as pre-guard data would stand.
        // Assertions below are unchanged.
        $overlap = $this->legacyOverlap();
        $this->addWindow(
            '2026-12-01 11:00:00',
            $this->fact(10, 50, 200, 0.80),
        );
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $l2 = app(InvestigationQuery::class)->l2((int) $this->mapping->id, $start, $start->addMinutes(5));

        $this->assertSame([], $l2['rows']);
        $this->assertCount(1, $l2['ambiguous_users']);
        $this->assertSame('AMBIGUOUS', $l2['ambiguous_users'][0]['association_status']);
        $this->assertSame('multiple_mappings', $l2['ambiguous_users'][0]['reason']);
        $this->assertSame(901, (int) $l2['ambiguous_users'][0]['node_id']);
        $this->assertSame(10, (int) $l2['ambiguous_users'][0]['subject_user_id']);
        $this->assertSame('entry-v2', $overlap->mapping_version);
    }

    public function test_investigation_routes_use_the_existing_admin_middleware(): void
    {
        $route = Route::getRoutes()->getByName('log3.entry-mappings');
        $this->assertNotNull($route);
        $this->assertContains('admin', $route->gatherMiddleware());
        $this->assertContains('log', $route->gatherMiddleware());

        // F-TP-08-16: every route in the suzu/log3 group (investigation
        // controller and workbench controller alike) must carry the
        // same protection stack — the parent admin group middleware
        // (admin, log) plus the group's own log3.investigation gate.
        // Checking only the one named route left every other route's
        // middleware unverified.
        $log3Routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($candidate): bool => str_contains($candidate->uri(), 'suzu/log3'));
        $this->assertGreaterThanOrEqual(20, $log3Routes->count());
        foreach ($log3Routes as $candidate) {
            $middleware = $candidate->gatherMiddleware();
            $label = implode(',', $candidate->methods()) . ' ' . $candidate->uri();
            $this->assertContains('admin', $middleware, $label);
            $this->assertContains('log', $middleware, $label);
            $this->assertContains('log3.investigation', $middleware, $label);
        }
    }


    private function legacyOverlap(): object
    {
        $id = DB::table('log3_entry_mappings')->insertGetId([
            'mapping_version' => 'entry-v2',
            'entry_kind' => 'seller_entry',
            'machine_id' => null,
            'group_key' => 'B',
            'alias_set' => json_encode(['node_ids' => [901]]),
            'effective_from' => '2026-12-01 10:00:00',
            'effective_to' => null,
            'status' => 'active',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);

        return DB::table('log3_entry_mappings')->where('id', $id)->first();
    }

    private function addWindow(string $windowStart, array $fact): void
    {
        $start = CarbonImmutable::parse($windowStart, 'UTC');
        DB::table('log_forensic_windows')->insert([
            'node_id' => 901,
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
            'node_id' => 901,
            'user_id' => $fact['user_id'],
            'agent_generation' => 7,
            'dest_ip_est_v4' => $fact['destinations'],
            'dest_ip_est_v6' => null,
            'dest_prefix_est_v4' => $fact['destinations'],
            'dest_prefix_est_v6' => null,
            'dest_port_est' => $fact['ports'],
            'dest_top1_share' => $fact['top1'],
            'dest_top5_share' => 0.9,
            'port_web' => 1,
            'port_dns' => 0,
            'port_mail' => 0,
            'port_other_low' => 0,
            'port_high' => 1,
            'port_udp_other' => 0,
            'taxonomy_dial_fail' => $fact['fails'],
            'taxonomy_policy_close' => $fact['attempts'] - $fact['fails'],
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

    private function fact(int $userId, int $fails, float $destinations, float $top1): array
    {
        return [
            'user_id' => $userId,
            'fails' => $fails,
            'attempts' => 100,
            'destinations' => $destinations,
            'ports' => $destinations >= 100 ? 20 : 2,
            'top1' => $top1,
        ];
    }

    private function addGovUsage(int $userId, CarbonImmutable $from, CarbonImmutable $to, int $bytes): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $userId,
            'node_id' => 901,
            'batch_identity' => 'log3-' . $userId . '-' . $from->timestamp,
            'collected_from' => $from->timestamp,
            'collected_to' => $to->timestamp,
            'bytes_up' => $bytes,
            'bytes_down' => 0,
            'accounted_at' => $to->timestamp,
            'projected_at' => $to->timestamp,
        ]);
    }
}
