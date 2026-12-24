<?php

namespace Tests\Feature\Audit;

use App\Models\MachineFulfillment;
use App\Services\Log3\InvestigationQuery;
use App\Services\Log3\RetentionPurge;
use App\Services\Log3\SignalCorrelator;
use App\Services\Machine\MachineExclusivityGuard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class R2P3067P23Test extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $from;
    private CarbonImmutable $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->from = CarbonImmutable::parse('2026-12-10T00:00:00Z');
        $this->to = CarbonImmutable::parse('2026-12-11T00:00:00Z');
    }

    private function seedSignal(string $key, ?string $metrics): void
    {
        DB::table('log3_signal_events')->insert([
            'event_key' => str_pad($key, 64, '0'),
            'entry_mapping_id' => 1,
            'mapping_version' => 'v1',
            'window_start_utc' => '2026-12-10 01:00:00',
            'signal_kind' => 'S2',
            'subject_user_id' => 42,
            'metrics' => $metrics,
            'evidence_quality' => 'HIGH',
            'created_at' => '2026-12-10 01:00:00',
        ]);
    }

    // F-P-23-03: corrupt metrics row is skipped, valid row still returned.
    public function test_l1_skips_corrupt_metrics_row(): void
    {
        $this->seedSignal('good', json_encode(['triggered' => true]));
        $this->seedSignal('bad', '{"triggered":');
        $result = app(InvestigationQuery::class)->l1(1, $this->from, $this->to);
        $this->assertCount(1, $result['events']);
        $this->assertSame(1, $result['impact']['user_count']);
    }

    // F-P-23-04
    public function test_l1_and_l2_reject_non_positive_window(): void
    {
        $q = app(InvestigationQuery::class);
        foreach (['l1', 'l2'] as $m) {
            try {
                $q->{$m}(1, $this->to, $this->from);
                $this->fail("{$m} must reject from>=to");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('positive duration', $e->getMessage());
            }
        }
    }

    // F-P-23-05/06 structural: chunked l1, shared windows loader, GOV table constant.
    public function test_investigation_query_scale_and_table_constant_structure(): void
    {
        $src = file_get_contents(app_path('Services/Log3/InvestigationQuery.php'));
        $this->assertStringContainsString('->chunk(500', $src);
        $this->assertStringContainsString('authoritativeWindows', $src);
        $this->assertStringContainsString("GOV_USAGE_TABLE = 'suzu_gov_usage_events'", $src);
        $this->assertSame(1, substr_count($src, "DB::table('log_forensic_windows')"));
    }

    // F-P-23-10 🔴
    public function test_retention_days_illegal_value_throws_instead_of_clamping(): void
    {
        Config::set('log3.retention_days', 0);
        try {
            app(RetentionPurge::class)->days();
            $this->fail('days() must throw on 0');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('retention_days', $e->getMessage());
        }
        Config::set('log3.retention_days', 30);
        try {
            app(RetentionPurge::class)->purge(CarbonImmutable::parse('2026-12-11T00:00:00Z'), -3);
            $this->fail('purge() must throw on negative days');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('>= 1', $e->getMessage());
        }
    }

    // F-P-23-08/11 structural recheck + batched staging.
    public function test_retention_delete_rechecks_and_staging_is_batched(): void
    {
        $src = file_get_contents(app_path('Services/Log3/RetentionPurge.php'));
        $this->assertStringContainsString('whereNotExists', $src);
        $this->assertMatchesRegularExpression('/browse_stage_parts.*limit\(\$batch\)/s', $src);
    }

    // F-P-23-11 behaviour: stale staging orphans are still purged.
    public function test_staging_orphans_purged(): void
    {
        $now = CarbonImmutable::parse('2026-12-11T00:00:00Z');
        $old = $now->timestamp - 100 * 3600;
        DB::table('browse_stage_parts')->insert(['node_id' => 1, 'hour_ts' => 100, 'part_no' => 1, 'part_sha' => str_repeat('c', 64), 'total_parts' => 1, 'total_rows' => 1, 'full_sha' => str_repeat('d', 64), 'received_at' => $old]);
        DB::table('browse_stage_rows')->insert(['node_id' => 1, 'hour_ts' => 100, 'user_id' => 42, 'dest' => 'staged.example', 'kind' => 0, 'first_off' => 0, 'last_off' => 1]);
        $purge = app(RetentionPurge::class);
        $ref = new \ReflectionMethod($purge, 'purgeBrowse');
        $ref->setAccessible(true);
        $out = $ref->invoke($purge, $now, $now->subDays(30), 5000, null);
        $this->assertSame(1, $out['deleted']['browse_stage_parts']);
        $this->assertSame(0, DB::table('browse_stage_parts')->count());
    }

    private function correlator(): SignalCorrelator
    {
        return app(SignalCorrelator::class);
    }

    private function invoke(object $obj, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($obj, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($obj, $args);
    }

    // F-P-23-13
    public function test_worst_quality_normalises_unknown_to_low_without_warning(): void
    {
        $q = $this->invoke($this->correlator(), 'worstQuality', [['HIGH', 'WEIRD', 'MED']]);
        $this->assertSame('LOW', $q);
        $q2 = $this->invoke($this->correlator(), 'worstQuality', [['HIGH', 'MED']]);
        $this->assertSame('MED', $q2);
    }

    // F-P-23-14
    public function test_aggregate_facts_ports_use_max_not_sum(): void
    {
        $mk = fn (float $ports, float $dest) => ['fact' => (object) [
            'taxonomy_dial_fail' => 1, 'taxonomy_policy_close' => 0,
            'taxonomy_established_close_undifferentiated' => 0,
            'dest_ip_est_v4' => $dest, 'dest_ip_est_v6' => 0.0, 'dest_port_est' => $ports,
            'dest_top1_share' => null, 'evidence_quality' => 'HIGH',
            'entry_mapping_version' => 'v1', 'node_id' => 1, 'agent_generation' => 1,
            'window_start_utc' => '2026-12-10 01:00:00',
        ], 'version' => 'v1'];
        $agg = $this->invoke($this->correlator(), 'aggregateFacts', [[$mk(30.0, 10.0), $mk(50.0, 20.0)]]);
        $this->assertSame(50.0, $agg['distinct_ports']);
        $this->assertSame(20.0, $agg['distinct_destinations']);
    }

    // F-P-23-15
    public function test_s3_evaluation_observed_is_ports_and_deviation_null(): void
    {
        $mapping = (object) ['id' => 1, 'mapping_version' => 'v1'];
        $current = [
            'distinct_destinations' => 10.0, 'distinct_ips' => 300.0, 'distinct_ports' => 25.0,
            'fail_rate' => 0.9, 'top1_share' => null, 'attempts' => 10, 'fails' => 9,
            'evidence_quality' => 'HIGH', 'forensic_entry_mapping_versions' => [], 'source_contexts' => [],
        ];
        $ev = $this->invoke($this->correlator(), 'evaluation', [$mapping, '2026-12-10 01:00:00', 'S3', 42, $current, 0.5, false, true, 'user']);
        $metrics = json_decode($ev['values']['metrics'], true);
        $this->assertEquals(25.0, $metrics['observed_value']);
        $this->assertNull($metrics['deviation_multiple']);
    }

    // F-P-23-16: zero-median baselines are absent for S2 and S5 alike.
    public function test_zero_median_baseline_is_absent_for_s2_and_s5(): void
    {
        $mapping = (object) ['id' => 1, 'mapping_version' => 'v1'];
        $current = [
            'distinct_destinations' => 999.0, 'distinct_ips' => 999.0, 'distinct_ports' => 999.0,
            'fail_rate' => 0.99, 'top1_share' => 0.99, 'attempts' => 9999, 'fails' => 9900,
            'evidence_quality' => 'HIGH', 'forensic_entry_mapping_versions' => [], 'source_contexts' => [],
        ];
        $baseline = ['destinations' => 0.0, 'fail_rate' => 0.0, 'absent' => true];
        $events = $this->invoke($this->correlator(), 'userEvaluations', [$mapping, '2026-12-10 01:00:00', 42, $current, $baseline]);
        $this->assertCount(3, $events);
        foreach ($events as $ev) {
            $metrics = json_decode($ev['values']['metrics'], true);
            $this->assertTrue($metrics['baseline_absent'], $ev['values']['signal_kind']);
            $this->assertFalse($metrics['triggered'], $ev['values']['signal_kind']);
        }
    }

    // F-P-23-17 structural: streaming cursors.
    public function test_correlator_streams_with_cursors(): void
    {
        $src = file_get_contents(app_path('Services/Log3/SignalCorrelator.php'));
        $this->assertGreaterThanOrEqual(2, substr_count($src, '->cursor()'));
    }

    // F-P-23-19/20/21
    public function test_guard_retired_match_locks_and_no_internal_codename(): void
    {
        $f = MachineFulfillment::create([
            'order_id' => 99001, 'user_id' => 1, 'plan_id' => 1,
            'region_code' => 'JP', 'region_name' => 'Japan',
            'machine_id' => 9001, 'retired_machine_ids' => [777, 888], 'status' => 'DELIVERED',
        ]);
        $this->assertSame((int) $f->id, MachineExclusivityGuard::ownerFulfillmentId(888));
        $this->assertNull(MachineExclusivityGuard::ownerFulfillmentId(424242));
        $src = file_get_contents(app_path('Services/Machine/MachineExclusivityGuard.php'));
        $this->assertStringContainsString('whereJsonContains', $src);
        $this->assertStringContainsString('lockForUpdate', $src);
        $this->assertStringNotContainsString('F-01f', $src);
    }
}
