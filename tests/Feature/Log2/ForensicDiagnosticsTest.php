<?php

namespace Tests\Feature\Log2;

use App\Models\LogEntry;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log1\Retention;
use App\Services\Log2\ForensicInbox;
use App\Services\Log2\ForensicReport;
use App\Services\Log2\Schema as ForensicSchema;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ForensicDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v2/diagnostics/log1/ingest';
    private string $token;
    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01T12:00:00Z'));
        $this->token = 'fixture-' . bin2hex(random_bytes(16));
        $this->machine = ServerMachine::query()->create([
            'name' => 'LOG-2 fixture', 'token' => $this->token, 'is_active' => true,
        ]);
        $this->node = $this->newNode('LOG-2 fixture node', 901);
    }

    public function test_cv_01_single_shard_is_a_measured_complete_window(): void
    {
        $this->postJson(self::ROUTE, $this->report())->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertWindow(1, 1, '1.000000');
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00',
            'node_id' => $this->node->id, 'user_id' => 10,
            'coverage_state' => 'measured', 'coverage_ratio' => '1.000000',
        ]);
    }

    public function test_cv_02_two_of_three_applied_shards_remain_incomplete(): void
    {
        $this->queueShards(3, [1, 3]);
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertWindow(3, 2, '0.666667');
        $this->assertSame(2, DB::table('log_forensic_inbox')->where('status', 'applied')->count());
        $this->assertSame(2, DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->count());
        $this->assertSame('LOW', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->value('evidence_quality'), 'an incomplete shard set (2 of 3 applied) must score LOW');
    }

    public function test_cv_03_duplicate_shard_does_not_increase_any_count(): void
    {
        $shard = $this->report(shardIndex: 1, shardTotal: 2);
        $this->postJson(self::ROUTE, $shard)->assertAccepted();
        $this->postJson(self::ROUTE, $shard)->assertOk()->assertJsonPath('code', 'ALREADY_RECEIVED');
        $this->assertSame(1, (int) DB::table('log_forensic_windows')->value('received_shard_count'));

        $this->artisan('log2:drain')->assertSuccessful();
        $this->postJson(self::ROUTE, $shard)->assertOk()->assertJsonPath('code', 'ALREADY_RECEIVED');
        $this->assertWindow(2, 1, '0.500000');
    }

    public function test_cv_04_late_valid_shard_recomputes_all_window_rows(): void
    {
        $this->queueShards(3, [1, 2]);
        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertWindow(3, 2, '0.666667');

        $this->postJson(self::ROUTE, $this->report(shardIndex: 3, shardTotal: 3))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertWindow(3, 3, '1.000000');
        $facts = DB::table('log_user_node_forensic_5m')->where('window_start_utc', '2026-12-01 11:00:00')->get();
        $this->assertCount(3, $facts);
        foreach ($facts as $fact) {
            $this->assertSame('1.000000', number_format((float) $fact->coverage_ratio, 6, '.', ''));
            $this->assertSame('measured', $fact->coverage_state);
        }
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'window_start_utc' => '2026-12-01 11:00:00',
            'late_corrected' => 1,
        ]);
    }

    public function test_cv_05_entirely_missing_window_does_not_fabricate_zero_coverage(): void
    {
        $this->assertDatabaseCount('log_forensic_windows', 0);
        $this->assertDatabaseCount('log_user_node_forensic_5m', 0);
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=not_observed")
            ->assertSuccessful();
        $this->assertDatabaseCount('log_forensic_windows', 0);
    }

    public function test_cv_06_empty_window_receipt_is_applied_and_measured_complete(): void
    {
        $empty = $this->report(shardIndex: 1, shardTotal: 1, rows: []);
        $this->postJson(self::ROUTE, $empty)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertWindow(1, 1, '1.000000');
        $this->assertDatabaseCount('log_user_node_forensic_5m', 0);
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=supported forensic_windows=1")
            ->assertSuccessful();
    }

    public function test_x04_missing_window_gaps_come_from_receipt_timeline_not_user_rows(): void
    {
        $this->postJson(self::ROUTE, $this->report(time: '11:00', rows: []))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(time: '11:10', rows: []))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseCount('log_user_node_forensic_5m', 0);
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=supported forensic_windows=2 missing_windows=1")
            ->assertSuccessful();
    }

    public function test_cv_07_new_generation_replaces_the_whole_window_without_splicing(): void
    {
        $this->postJson(self::ROUTE, $this->report(generation: 7))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $newGeneration = $this->report(generation: 8, userId: 20);
        $newGeneration['carried_domain_unattributed_sessions'] = 9;
        $this->postJson(self::ROUTE, $newGeneration)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00', 'superseded_by_generation' => 8,
            'carried_domain_unattributed_sessions' => 7,
        ]);
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'agent_generation' => 8,
            'window_start_utc' => '2026-12-01 11:00:00', 'carried_domain_unattributed_sessions' => 9,
        ]);
        $this->assertDatabaseMissing('log_user_node_forensic_5m', [
            'node_id' => $this->node->id, 'agent_generation' => 7, 'user_id' => 10,
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'node_id' => $this->node->id, 'agent_generation' => 8, 'user_id' => 20,
            'coverage_ratio' => '1.000000',
        ]);
        $this->assertSame(1, DB::table('log_forensic_windows')->where('agent_generation', 8)
            ->whereNull('superseded_by_generation')->value('applied_shard_count'));
    }

    public function test_r2b_cross_shard_user_overlap_conflicts_and_pending_is_exact(): void
    {
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2, userId: 10))->assertAccepted();
        $overlap = $this->report(shardIndex: 2, shardTotal: 2, userId: 10);
        $overlap['forensic_rows'][0]['dest_port_est'] = 200.0;
        $this->postJson(self::ROUTE, $overlap)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertSame(1, (int) DB::table('log_forensic_windows')->value('applied_shard_count'));
        $this->assertSame(
            0,
            (int) DB::table('log_forensic_state')->where('id', 1)->value('pending_count'),
        );
        $this->assertSame(5.0, (float) DB::table('log_user_node_forensic_5m')->value('dest_ip_est_v4'));
        $this->assertSame(1, DB::table('log_forensic_inbox')->where('status', 'applied')->count());
        $this->assertSame(1, DB::table('log_forensic_inbox')->where('status', 'conflict')->count());
        $this->assertSame(0, DB::table('log_forensic_inbox')->where('status', 'pending')->count());
    }

    public function test_r3b_mixed_domain_targets_degrade_independently_of_ports(): void
    {
        $entry = $this->entry('r3b-domain-ip');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        foreach (['2026-12-01 11:00:00', '2026-12-01 11:05:00', '2026-12-01 11:10:00'] as $start) {
            DB::table('log_user_node_activity_5m')->insert($this->activityRow($start, 7));
        }
        $mixed = $this->report(time: '11:00');
        $mixed['carried_domain_unattributed_sessions'] = 0;
        $mixed['forensic_rows'][0]['dest_ip_est_v4'] = 10.0;
        $mixed['forensic_rows'][0]['dest_port_est'] = 443.0;
        $mixed['forensic_rows'][0]['domain_target_sessions'] = 100;
        $this->postJson(self::ROUTE, $mixed)->assertAccepted();

        $ipv4 = $this->report(time: '11:05');
        $ipv4['carried_domain_unattributed_sessions'] = 0;
        $ipv4['forensic_rows'][0]['dest_ip_est_v4'] = 10.0;
        $ipv4['forensic_rows'][0]['dest_ip_est_v6'] = null;
        $ipv4['forensic_rows'][0]['domain_target_sessions'] = 0;
        $this->postJson(self::ROUTE, $ipv4)->assertAccepted();

        $ipv6 = $this->report(time: '11:10');
        $ipv6['carried_domain_unattributed_sessions'] = 0;
        $ipv6['forensic_rows'][0]['dest_ip_est_v4'] = null;
        $ipv6['forensic_rows'][0]['dest_ip_est_v6'] = 10.0;
        $ipv6['forensic_rows'][0]['domain_target_sessions'] = 0;
        $this->postJson(self::ROUTE, $ipv6)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00',
            'domain_target_sessions' => 100,
        ]);
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->value('evidence_quality'));
        $this->assertSame('HIGH', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:05:00')->value('evidence_quality'));
        $this->assertSame('HIGH', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:10:00')->value('evidence_quality'));
    }

    public function test_r3b_recompute_preserves_domain_target_downgrade(): void
    {
        $entry = $this->entry('r3b-domain-recompute');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $mixed = $this->report(time: '11:00');
        $mixed['carried_domain_unattributed_sessions'] = 0;
        $mixed['forensic_rows'][0]['dest_ip_est_v4'] = 10.0;
        $mixed['forensic_rows'][0]['dest_port_est'] = 443.0;
        $mixed['forensic_rows'][0]['domain_target_sessions'] = 100;
        $this->postJson(self::ROUTE, $mixed)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $this->artisan('log2:reconcile')->assertSuccessful();

        $fact = DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->first();
        $this->assertSame(100, (int) $fact->domain_target_sessions);
        $this->assertSame('MED', $fact->evidence_quality);
    }

    public function test_r3b_double_staged_generations_are_both_not_authoritative(): void
    {
        foreach ([7, 8] as $generation) {
            DB::table('log_forensic_windows')->insert([
                'node_id' => $this->node->id,
                'agent_generation' => $generation,
                'window_start_utc' => '2026-12-01 11:00:00',
                'window_end_utc' => '2026-12-01 11:05:00',
                'machine_id' => $this->machine->id,
                'header_digest' => str_repeat('a', 64),
                'declared_shard_total' => 1,
                'received_shard_count' => 1,
                'applied_shard_count' => 0,
                'observed_connections' => 10,
                'dropped_total' => 0,
                'sketch_overflow_users' => 0,
                'mapping_confidence' => 'VERIFIED_DIRECT',
            ]);
        }
        $windows = DB::table('log_forensic_windows')->orderBy('agent_generation')->get();
        foreach ($windows as $window) {
            $this->assertFalse(ForensicInbox::isAuthoritativeWindow($window));
        }
    }

    public function test_p04_t5_reconcile_600_window_tail_has_value_assertions(): void
    {
        $base = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $rows = [];
        $facts = [];
        $m1Rows = [];
        for ($i = 0; $i < 600; $i++) {
            $start = $base->addMinutes(5 * $i)->format('Y-m-d H:i:s');
            $rows[] = [
                'node_id' => $this->node->id,
                'agent_generation' => 7,
                'window_start_utc' => $start,
                'window_end_utc' => CarbonImmutable::parse($start)->addMinutes(5)->format('Y-m-d H:i:s'),
                'machine_id' => $this->machine->id,
                'header_digest' => str_repeat('c', 64),
                'declared_shard_total' => 1,
                'received_shard_count' => 1,
                'applied_shard_count' => 1,
                'observed_connections' => 10,
                'dropped_total' => 0,
                'sketch_overflow_users' => 0,
                'mapping_confidence' => 'VERIFIED_DIRECT',
            ];
            $facts[] = $this->forensicFactRow($start);
            $m1Rows[] = [
                'node_id' => $this->node->id,
                'agent_generation' => 7,
                'window_start_utc' => $start,
                'received_at' => '2026-12-01 12:00:00',
                'digest' => str_repeat('d', 64),
                'dropped_total' => 0,
                'observed_connections' => 10,
                'report_rows' => json_encode(['user_node_rows' => [[
                    'user_id' => 10,
                    'observed_seconds' => 300,
                ]]], JSON_THROW_ON_ERROR),
                'status' => 'applied',
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('log_forensic_windows')->insert($chunk);
        }
        foreach (array_chunk($facts, 100) as $chunk) {
            DB::table('log_user_node_forensic_5m')->insert($chunk);
        }
        foreach (array_chunk($m1Rows, 100) as $chunk) {
            DB::table('log_m1_inbox')->insert($chunk);
        }

        // RD-07/P04-T5: the initial DB evidence_quality of every window must be
        // produced by the product scoring path (recompute -> factRow ->
        // evidenceQuality) from the valid M1 facts, never hand-written.
        // forensicFactRow() above still carries a placeholder value; the
        // recompute below overwrites fingerprint and quality for all 600
        // windows from the effective facts, and the read-backs assert the
        // product-produced values actually landed in the database.
        $inbox = app(ForensicInbox::class);
        $inbox->recomputeAffectedWindows($this->node->id, 7, $rows[0]['window_start_utc']);

        $tailStartForPreset = $rows[599]['window_start_utc'];
        $neighborStartForPreset = $rows[598]['window_start_utc'];
        $tailQualityBefore = DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $tailStartForPreset)->value('evidence_quality');
        $neighborQualityBefore = DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $neighborStartForPreset)->value('evidence_quality');
        // Product scoring of the preset facts: coverage measured/full,
        // observed_seconds=300, clock_sync_state absent (+1) -> MED.
        $this->assertSame('MED', $tailQualityBefore,
            'Tail window initial DB quality must be the product-produced MED, not a hand-written value.');
        $this->assertSame('MED', $neighborQualityBefore,
            'Neighbor window initial DB quality must be its real product-produced preset value.');

        $tail = $rows[599]['window_start_utc'];
        $tailBefore = DB::table('log_forensic_windows')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => $tail,
            'agent_generation' => 7,
        ]);
        $tailFingerprintBefore = $tailBefore->value('m1_fingerprint');
        $this->assertNotNull($tailFingerprintBefore);

        DB::table('log_m1_inbox')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => $tail,
            'agent_generation' => 7,
        ])->update([
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10,
                'observed_seconds' => 299,
            ]]], JSON_THROW_ON_ERROR),
        ]);

        $limit = 512;
        $this->artisan('log2:reconcile', ['--limit' => $limit])->assertSuccessful();
        $this->artisan('log2:reconcile', ['--limit' => $limit])->assertSuccessful();

        $cursor = DB::table('log_forensic_state')->where('id', 1)->first();
        $this->assertNotNull($cursor->reconcile_cursor_window_start_utc);
        $this->assertSame(
            600,
            (int) DB::table('log_forensic_windows')->where('applied_shard_count', '>', 0)->count(),
        );
        $this->assertNotSame(
            $tailFingerprintBefore,
            DB::table('log_forensic_windows')->where([
                'node_id' => $this->node->id,
                'window_start_utc' => $tail,
                'agent_generation' => 7,
            ])->value('m1_fingerprint'),
        );
        // Post-change deductions: carried +1, seconds<300 +1 -> LOW.
        $this->assertSame('LOW', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $tail)->value('evidence_quality'));
        // Neighbor window: quality unchanged, and equal to its real
        // product-produced preset value read back before the tail change.
        $this->assertSame($neighborQualityBefore, DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $rows[598]['window_start_utc'])->value('evidence_quality'));
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', $rows[598]['window_start_utc'])->value('evidence_quality'));
    }

    public function test_r3b_m1_fingerprint_changes_when_activity_identity_or_seconds_change(): void
    {
        $entry = $this->entry('r3b-fingerprint');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $first = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        DB::table('log_user_node_activity_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->update(['observed_seconds' => 299]);
        $second = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertNotSame($first, $second);

        DB::table('log_user_node_activity_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->update(['user_id' => 99]);
        $third = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertNotSame($second, $third);
    }

    public function test_p04_t1_fallback_effective_content_change_with_same_receipt_recomputes(): void
    {
        $this->mapping($this->entry('p04-t1'), '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        DB::table('log_m1_inbox')->insert([
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'received_at' => '2026-12-01 12:00:00',
            'digest' => str_repeat('1', 64),
            'dropped_total' => 1,
            'observed_connections' => 10,
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 300,
            ]]], JSON_THROW_ON_ERROR),
            'status' => 'applied',
        ]);
        $this->artisan('log2:reconcile')->assertSuccessful();
        // Before 299 change: carried +1 (300 seconds is sufficient) -> MED.
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('evidence_quality'));
        $before = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        $receiptId = (int) DB::table('log_m1_inbox')->value('id');
        DB::table('log_m1_inbox')->where('id', $receiptId)->update([
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 299,
            ]]], JSON_THROW_ON_ERROR),
        ]);
        $after = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertNotSame($before, $after);
        $this->assertSame('applied', DB::table('log_m1_inbox')->where('id', $receiptId)->value('status'));
        $this->artisan('log2:reconcile')->assertSuccessful();
        $this->assertSame($after, DB::table('log_forensic_windows')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('m1_fingerprint'));
        // Post-change deductions: carried +1, seconds<300 +1 -> LOW.
        $this->assertSame('LOW', DB::table('log_user_node_forensic_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('evidence_quality'));
    }

    public function test_p04_t2_no_evidence_is_distinct_from_legitimate_zero_seconds(): void
    {
        $this->mapping($this->entry('p04-t2'), '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        $withoutEvidence = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $fingerprintWithout = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        DB::table('log_m1_inbox')->insert([
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'received_at' => '2026-12-01 12:00:00',
            'digest' => str_repeat('2', 64),
            'dropped_total' => 1,
            'observed_connections' => 10,
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 0,
            ]]], JSON_THROW_ON_ERROR),
            'status' => 'applied',
        ]);
        $withZero = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $fingerprintWithZero = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');

        $this->assertFalse($withoutEvidence['by_user'][10]['evidence_present']);
        $this->assertTrue($withZero['by_user'][10]['evidence_present']);
        $this->assertSame(0, $withZero['by_user'][10]['observed_seconds']);
        $this->assertNotSame($fingerprintWithout, $fingerprintWithZero);
    }

    public function test_p04_t3_activity_fallback_switching_uses_correct_effective_facts(): void
    {
        $this->mapping($this->entry('p04-t3'), '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        DB::table('log_m1_inbox')->insert([
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'received_at' => '2026-12-01 12:00:00',
            'digest' => str_repeat('3', 64),
            'dropped_total' => 1,
            'observed_connections' => 10,
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 299,
            ]]], JSON_THROW_ON_ERROR),
            'status' => 'applied',
        ]);
        $fallback = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertSame(299, $fallback['by_user'][10]['observed_seconds']);

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $activity = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertSame(300, $activity['by_user'][10]['observed_seconds']);

        DB::table('log_user_node_activity_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->delete();
        $fallbackAgain = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertSame(299, $fallbackAgain['by_user'][10]['observed_seconds']);
    }

    public function test_p04_t4_concurrent_m1_change_preserves_one_snapshot_consistency(): void
    {
        // RD-07/P04-T4: driven through the real log2:reconcile entry. A
        // concurrent M1 change is injected at the snapshot seam: the trigger
        // fires when the reconcile recompute writes the fingerprint (i.e.
        // after the effective snapshot was taken, before fact rows are
        // rescored), rewriting the underlying M1 fact to observed_seconds=0.
        // Fingerprint and evidence_quality stored by that reconcile run must
        // both come from the pre-change snapshot (300 seconds), and the
        // injected change must be picked up only by the next reconcile round.
        $this->mapping($this->entry('p04-t4'), '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $windowBefore = DB::table('log_forensic_windows')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->first();
        $snapshotBefore = $inbox->effectiveM1Snapshot($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertSame(300, $snapshotBefore['by_user'][10]['observed_seconds']);
        $expectedFingerprint = $inbox->m1FingerprintFromSnapshot($windowBefore, $snapshotBefore);

        DB::statement("CREATE TRIGGER p04_t4_m1_seam BEFORE UPDATE OF m1_fingerprint ON log_forensic_windows
            BEGIN
                UPDATE log_user_node_activity_5m SET observed_seconds = 0
                WHERE node_id = NEW.node_id
                    AND window_start_utc = NEW.window_start_utc
                    AND agent_generation = NEW.agent_generation;
            END");
        try {
            $this->artisan('log2:reconcile')->assertSuccessful();
        } finally {
            DB::statement('DROP TRIGGER p04_t4_m1_seam');
        }

        // The seam injection really landed mid-reconcile.
        $this->assertSame(0, (int) DB::table('log_user_node_activity_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('observed_seconds'));
        // Fingerprint stored by that run is the pre-change snapshot's.
        $this->assertSame($expectedFingerprint, DB::table('log_forensic_windows')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('m1_fingerprint'));
        // Quality stored by that same run is also the pre-change snapshot's:
        // 300 seconds with carried deduction only -> MED. A quality computed
        // from the injected fact (0 seconds) would be LOW, and a fingerprint
        // computed from it would differ from $expectedFingerprint; either
        // mismatch proves fingerprint and quality came from different facts.
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('evidence_quality'));

        // The injected change is handled by the next reconcile round only.
        $this->artisan('log2:reconcile')->assertSuccessful();
        $convergedFingerprint = DB::table('log_forensic_windows')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('m1_fingerprint');
        $this->assertNotSame($expectedFingerprint, $convergedFingerprint);
        $this->assertSame(
            $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00'),
            $convergedFingerprint,
        );
        $this->assertSame('LOW', DB::table('log_user_node_forensic_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->value('evidence_quality'));
    }

    public function test_f3_t5_saturated_agent_wire_preserves_observed_counts_at_full_coverage(): void
    {
        $this->setUpRd2WireIngest();
        $files = glob(__DIR__ . '/../../Fixtures/Log2/Rd2B1/saturated-*.json.gz');
        $this->assertCount(5, $files);

        $countFields = ['domain_target_sessions', ...ForensicSchema::HISTOGRAM, ...ForensicSchema::TAXONOMY];
        $estimateFields = [...ForensicSchema::ESTIMATES, ...ForensicSchema::SHARES];
        $wireRows = [];
        foreach ($files as $index => $file) {
            $body = gzdecode(file_get_contents($file));
            $report = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($report['sketch_overflow_saturated']);
            $this->assertSame(count($files), $report['shard_total']);
            $this->assertSame($index + 1, $report['shard_index']);
            foreach ($report['forensic_rows'] as $row) {
                $this->assertArrayNotHasKey($row['user_id'], $wireRows);
                $wireRows[$row['user_id']] = $row;
            }
            $this->postRd2Wire($body)->assertAccepted()->assertJsonPath('code', 'QUEUED');
        }
        $this->artisan('log2:drain')->assertSuccessful();

        $identity = ['node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => '2026-01-01 00:00:00'];
        $this->assertDatabaseHas('log_forensic_windows', $identity + [
            'sketch_overflow_saturated' => true,
            'declared_shard_total' => count($files),
            'received_shard_count' => count($files),
            'applied_shard_count' => count($files),
            'coverage_state' => 'measured',
            'coverage_ratio' => 1,
        ]);

        $facts = DB::table('log_user_node_forensic_5m')->where($identity)->get()->keyBy('user_id');
        $this->assertCount(2049, $wireRows);
        $this->assertCount(count($wireRows), $facts);
        $wireTotal = 0;
        $storedTotal = 0;
        foreach ($wireRows as $userId => $row) {
            $this->assertArrayHasKey($userId, $facts->all());
            $fact = $facts[$userId];
            foreach ($estimateFields as $field) {
                $this->assertArrayNotHasKey($field, $row);
                $this->assertNull($fact->$field, "User {$userId}: {$field}");
            }
            foreach ($countFields as $field) {
                $this->assertSame($row[$field], (int) $fact->$field, "User {$userId}: {$field}");
                $wireTotal += $row[$field];
                $storedTotal += (int) $fact->$field;
            }
            $this->assertSame('measured', $fact->coverage_state);
            $this->assertSame(1.0, (float) $fact->coverage_ratio);
            $this->assertSame('LOW', $fact->evidence_quality);
        }
        $this->assertGreaterThan(0, $wireTotal);
        $this->assertSame($wireTotal, $storedTotal);
    }

    public function test_r2b_saturated_and_partial_ip_rows_degrade_quality_through_fact_row(): void
    {
        $entry = $this->entry('r2b-quality');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:05:00', 7));

        $saturated = $this->report(time: '11:00');
        $saturated['carried_domain_unattributed_sessions'] = 0;
        $saturated['sketch_overflow_saturated'] = true;
        $partial = $this->report(time: '11:05');
        $partial['carried_domain_unattributed_sessions'] = 0;
        $partial['forensic_rows'][0]['dest_ip_est_v6'] = null;
        $partial['forensic_rows'][0]['dest_ip_est_v4'] = 5.0;
        $partial['forensic_rows'][0]['dest_port_est'] = null;
        $this->postJson(self::ROUTE, $saturated)->assertAccepted();
        $this->postJson(self::ROUTE, $partial)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_forensic_windows', [
            'window_start_utc' => '2026-12-01 11:00:00', 'sketch_overflow_saturated' => 1,
        ]);
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->value('evidence_quality'));
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:05:00')->value('evidence_quality'));
    }

    public function test_r2b_m1_late_application_reconciles_stored_fact_quality(): void
    {
        $entry = $this->entry('r2b-reconcile');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00', 'evidence_quality' => 'LOW',
        ]);

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $this->artisan('log2:reconcile')->assertSuccessful();
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')->value('evidence_quality'), 'reconcile with M1 evidence present must lift the stored quality to MED exactly — HIGH would mean late evidence upgraded the fact');
    }

    public function test_r2b_authoritative_window_selection_across_generations(): void
    {
        $this->postJson(self::ROUTE, $this->report(time: '11:00', generation: 8))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        DB::table('log_forensic_generations')
            ->where('node_id', $this->node->id)->where('agent_generation', 8)->delete();
        $this->postJson(self::ROUTE, $this->report(time: '11:00', generation: 7))->assertAccepted();
        DB::table('log_forensic_generations')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 8,
            'first_window_utc' => '2026-12-01 11:00:00',
        ]);

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7, 'applied_shard_count' => 0,
        ]);
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 8, 'applied_shard_count' => 1,
        ]);
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=supported forensic_windows=1 missing_windows=0 unmapped_windows=1 coverage_absent_windows=0")
            ->assertSuccessful();

        DB::table('log_forensic_generations')
            ->where('node_id', $this->node->id)->where('agent_generation', 8)->delete();
        $this->artisan('log2:drain')->assertSuccessful();
        DB::table('log_forensic_generations')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 8,
            'first_window_utc' => '2026-12-01 11:00:00',
        ]);

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7, 'applied_shard_count' => 1,
        ]);
        $g2 = DB::table('log_forensic_windows')
            ->where('node_id', $this->node->id)
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 8)
            ->first();
        $g1 = DB::table('log_forensic_windows')
            ->where('node_id', $this->node->id)
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 7)
            ->first();
        $this->assertTrue(ForensicInbox::isAuthoritativeWindow($g2));
        $this->assertFalse(ForensicInbox::isAuthoritativeWindow($g1));
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=supported forensic_windows=1 missing_windows=0 unmapped_windows=1 coverage_absent_windows=0")
            ->assertSuccessful();
    }

    public function test_r2b_m1_generation_replacement_reconciles_b_only_quality(): void
    {
        $entry = $this->entry('r2b-generation-replacement');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');

        $this->postJson(self::ROUTE, $this->report(time: '11:00', generation: 7))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $this->artisan('log2:reconcile')->assertSuccessful();
        $aQuality = DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 7)->value('evidence_quality');

        $this->postJson(self::ROUTE, $this->report(time: '11:00', generation: 8))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $bOnlyQuality = ForensicInbox::evidenceQuality(
            1.0, 'measured', 0, 'synced', 'VERIFIED_DIRECT',
            m1Missing: true, appliedShards: 1, declaredShards: 1, carriedDomainMissing: true,
        );
        $this->artisan('log2:reconcile')->assertSuccessful();

        $this->assertSame('LOW', $bOnlyQuality);
        $this->assertSame($bOnlyQuality, DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 8)->value('evidence_quality'));
        $this->assertNotSame($aQuality, $bOnlyQuality);
    }

    public function test_r2b_m1_evidence_disappears_reconciles_missing_quality(): void
    {
        $entry = $this->entry('r2b-evidence-disappears');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 7));
        $this->artisan('log2:reconcile')->assertSuccessful();
        $this->assertSame('MED', DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 7)->value('evidence_quality'), 'with M1 evidence present the reconciled quality must be MED exactly');

        DB::table('log_user_node_activity_5m')->where([
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ])->delete();
        $this->artisan('log2:reconcile')->assertSuccessful();

        $m1MissingQuality = ForensicInbox::evidenceQuality(
            1.0, 'measured', 0, 'synced', 'VERIFIED_DIRECT',
            m1Missing: true, appliedShards: 1, declaredShards: 1, carriedDomainMissing: true,
        );
        $this->assertSame('LOW', $m1MissingQuality);
        $this->assertSame($m1MissingQuality, DB::table('log_user_node_forensic_5m')
            ->where('window_start_utc', '2026-12-01 11:00:00')
            ->where('agent_generation', 7)->value('evidence_quality'));
    }

    public function test_r2b_patrol_mapping_is_excluded_at_ingest(): void
    {
        $entry = $this->entry('r2b-patrol');
        $mappingId = DB::table('log_entry_mappings')->insertGetId([
            'entry_id' => $entry->entry_id, 'entry_ip' => '192.0.2.55', 'ingress_port' => null,
            'relay_rule_id' => null, 'backend_node_id' => $this->node->id, 'backend_port' => 443,
            'valid_from' => '2026-12-01 10:00:00', 'valid_to' => null,
            'provenance' => 'patrol-detection', 'mapping_confidence' => 'VERIFIED_DIRECT',
            'created_by' => 'test', 'created_at' => '2026-12-01 10:00:00',
        ], 'mapping_id');
        $this->postJson(self::ROUTE, $this->report())->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00',
            'entry_mapping_id' => null, 'mapping_confidence' => 'AMBIGUOUS',
        ]);
    }

    public function test_r2_p1_02_conflict_is_decided_before_generation_registration_deletes_anything(): void
    {
        // A real applied generation-6 window/fact for user 99 at 11:00.
        $this->postJson(self::ROUTE, $this->report(generation: 6, userId: 99))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'node_id' => $this->node->id, 'agent_generation' => 6, 'user_id' => 99,
            'window_start_utc' => '2026-12-01 11:00:00',
        ]);

        // Generation 8 is registered with a LATER first window (12:00), so a
        // generation-8 shard for 11:00 would run the generation-registration
        // block, which deletes generation<8 facts for the window. A
        // generation-8 fact for user 20 already exists at 11:00, so the
        // staged generation-8 shard below conflicts on user 20 and must
        // delete nothing (F-P-22-11).
        $window8 = (array) DB::table('log_forensic_windows')
            ->where('node_id', $this->node->id)->where('agent_generation', 6)->first();
        $window8['agent_generation'] = 8;
        DB::table('log_forensic_windows')->insert($window8);
        $fact8 = (array) DB::table('log_user_node_forensic_5m')
            ->where('node_id', $this->node->id)->where('agent_generation', 6)->first();
        $fact8['agent_generation'] = 8;
        $fact8['user_id'] = 20;
        DB::table('log_user_node_forensic_5m')->insert($fact8);
        DB::table('log_forensic_generations')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 8,
            'first_window_utc' => '2026-12-01 12:00:00',
        ]);
        DB::table('log_forensic_inbox')->insert([
            'machine_id' => $this->machine->id, 'node_id' => $this->node->id,
            'agent_generation' => 8, 'window_start_utc' => '2026-12-01 11:00:00',
            'shard_index' => 7, 'received_at' => '2026-12-01 11:30:00',
            'digest' => str_repeat('b', 64),
            'report_rows' => json_encode(['forensic_rows' => [['user_id' => 20]]]),
            'status' => 'pending',
        ]);
        DB::table('log_forensic_state')->where('id', 1)->update(['pending_count' => 1]);

        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_forensic_inbox', [
            'node_id' => $this->node->id, 'agent_generation' => 8, 'shard_index' => 7,
            'status' => 'conflict',
        ]);
        // Conflict means zero deletions: the generation-6 fact and window
        // survive and generation 8's first window is untouched.
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'node_id' => $this->node->id, 'agent_generation' => 6, 'user_id' => 99,
            'window_start_utc' => '2026-12-01 11:00:00',
        ]);
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'agent_generation' => 6,
            'window_start_utc' => '2026-12-01 11:00:00', 'superseded_by_generation' => null,
        ]);
        $this->assertSame('2026-12-01 12:00:00', DB::table('log_forensic_generations')
            ->where('node_id', $this->node->id)->where('agent_generation', 8)
            ->value('first_window_utc'));
    }

    public function test_cv_08_conflicting_shard_total_is_rejected_without_mutating_the_window(): void
    {
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(shardIndex: 2, shardTotal: 3))->assertConflict();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'declared_shard_total' => 2, 'received_shard_count' => 1,
        ]);
        $this->assertDatabaseCount('log_forensic_inbox', 1);
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    public function test_carried_domain_unattributed_sessions_is_persisted_as_window_metadata(): void
    {
        $this->postJson(self::ROUTE, $this->report())->assertAccepted();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'carried_domain_unattributed_sessions' => 7,
        ]);
    }

    public function test_carried_domain_unattributed_sessions_mismatch_conflicts_across_shards(): void
    {
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2))->assertAccepted();
        $second = $this->report(shardIndex: 2, shardTotal: 2);
        $second['carried_domain_unattributed_sessions'] = 8;
        $this->postJson(self::ROUTE, $second)->assertConflict();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id,
            'carried_domain_unattributed_sessions' => 7,
            'received_shard_count' => 1,
        ]);
        $this->assertDatabaseCount('log_forensic_inbox', 1);
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    public function test_carried_domain_unattributed_sessions_defaults_to_zero_when_absent(): void
    {
        $report = $this->report();
        unset($report['carried_domain_unattributed_sessions']);
        $this->postJson(self::ROUTE, $report)->assertAccepted();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'carried_domain_unattributed_sessions' => 0,
        ]);
    }

    public function test_pers_t15_dropped_counter_header_true_false_and_absent_are_consumed(): void
    {
        $trueReport = $this->report(time: '11:00');
        $trueReport['dropped_counter_base_unverified'] = true;
        $this->postJson(self::ROUTE, $trueReport)->assertAccepted();

        $falseReport = $this->report(time: '11:05');
        $falseReport['dropped_counter_base_unverified'] = false;
        $this->postJson(self::ROUTE, $falseReport)->assertAccepted();

        $absentReport = $this->report(time: '11:10');
        unset($absentReport['dropped_counter_base_unverified']);
        $this->postJson(self::ROUTE, $absentReport)->assertAccepted();

        $parsedTrue = ForensicReport::parse(
            json_decode(json_encode($trueReport), false),
            CarbonImmutable::parse('2026-12-01T12:00:00Z'),
        );
        $parsedFalse = ForensicReport::parse(
            json_decode(json_encode($falseReport), false),
            CarbonImmutable::parse('2026-12-01T12:00:00Z'),
        );
        $parsedAbsent = ForensicReport::parse(
            json_decode(json_encode($absentReport), false),
            CarbonImmutable::parse('2026-12-01T12:00:00Z'),
        );
        $this->assertTrue($parsedTrue['dropped_counter_base_unverified']);
        $this->assertFalse($parsedFalse['dropped_counter_base_unverified']);
        $this->assertArrayNotHasKey('dropped_counter_base_unverified', $parsedAbsent);
    }

    public function test_pers_t15_agent_wire_marker_states_have_distinct_ingest_digests(): void
    {
        $this->setUpRd2WireIngest();
        $marker = 'dropped_counter_base_unverified';
        $bodies = [];
        $digests = [];
        $identity = ['node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => '2026-01-01 00:00:00'];
        $receipt = $identity + ['shard_index' => 1, 'machine_id' => (int) $this->machine->id];
        // The receipt references the window whose immutable header digest governs admission.
        $headerDigest = DB::table('log_forensic_inbox as inbox')
            ->join('log_forensic_windows as window', function ($join) {
                $join->on('inbox.node_id', '=', 'window.node_id')
                    ->on('inbox.agent_generation', '=', 'window.agent_generation')
                    ->on('inbox.window_start_utc', '=', 'window.window_start_utc');
            })
            ->where('inbox.shard_index', 1)
            ->where('inbox.node_id', $this->node->id);

        $headers = [];
        foreach (['true' => true, 'false' => false, 'absent' => null] as $name => $value) {
            $body = file_get_contents(__DIR__ . "/../../Fixtures/Log2/Rd2B1/marker-{$name}.json");
            $bodies[$name] = $body;
            $parsed = ForensicReport::parse(json_decode($body, false, 512, JSON_THROW_ON_ERROR), CarbonImmutable::now('UTC'));
            if ($value === null) {
                $this->assertArrayNotHasKey($marker, $parsed);
            } else {
                $this->assertSame($value, $parsed[$marker]);
            }
            unset($parsed[$marker]);
            $headers[$name] = $parsed;
        }
        $this->assertSame($headers['true'], $headers['false']);
        $this->assertSame($headers['true'], $headers['absent']);

        foreach ($bodies as $name => $body) {
            DB::beginTransaction();
            try {
                $this->postRd2Wire($body)->assertAccepted()->assertJsonPath('code', 'QUEUED');
                $this->assertDatabaseHas('log_forensic_inbox', $receipt);
                $digest = (clone $headerDigest)->value('window.header_digest');
                $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $digest);
                $digests[$name] = $digest;

                $this->postRd2Wire($body)->assertOk()->assertJsonPath('code', 'ALREADY_RECEIVED');
                $this->assertDatabaseCount('log_forensic_inbox', 1);

                foreach (array_diff_key($bodies, [$name => true]) as $otherBody) {
                    $this->postRd2Wire($otherBody)->assertConflict()->assertJsonPath('code', 'REPORT_CONFLICT');
                    $this->assertDatabaseCount('log_forensic_inbox', 1);
                    $this->assertSame($digest, (clone $headerDigest)->value('window.header_digest'));
                }
                $this->assertDatabaseHas('log_forensic_state', ['id' => 1, 'pending_count' => 1, 'refused_reports' => 2]);
            } finally {
                DB::rollBack();
            }
        }
        $this->assertNotSame($digests['true'], $digests['false']);
        $this->assertNotSame($digests['true'], $digests['absent']);
        $this->assertNotSame($digests['false'], $digests['absent']);
    }

    private function setUpRd2WireIngest(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-01T00:10:00Z'));
    }

    private function postRd2Wire(string $body): TestResponse
    {
        // The recorded wire fixtures carry the ids/token of the machine and
        // node they were captured from; rebind them to this test's own
        // fixtures so the cases do not depend on autoincrement values.
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $decoded['machine_id'] = (int) $this->machine->id;
        $decoded['node_id'] = (int) $this->node->id;
        $decoded['token'] = $this->token;
        $body = json_encode($decoded, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return $this->call('POST', self::ROUTE, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: $body);
    }

    public function test_pers_t15_dropped_counter_header_non_bool_is_rejected(): void
    {
        $report = $this->report();
        $report['dropped_counter_base_unverified'] = 'true';
        $this->postJson(self::ROUTE, $report)->assertUnprocessable();
    }

    public function test_pers_t15_dropped_counter_header_cross_shard_disagreement_is_rejected(): void
    {
        $first = $this->report(shardIndex: 1, shardTotal: 2);
        $first['dropped_counter_base_unverified'] = true;
        $this->postJson(self::ROUTE, $first)->assertAccepted();

        $second = $this->report(shardIndex: 2, shardTotal: 2);
        $second['dropped_counter_base_unverified'] = false;
        $this->postJson(self::ROUTE, $second)->assertConflict();
    }

    public function test_x02_out_of_order_shards_incrementally_merge_all_user_facts(): void
    {
        foreach ([3, 1, 2] as $index) {
            $this->postJson(self::ROUTE, $this->report(
                shardIndex: $index, shardTotal: 3, userId: 20 + $index,
            ))->assertAccepted();
        }
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertWindow(3, 3, '1.000000');
        $this->assertSame(
            [21, 22, 23],
            DB::table('log_user_node_forensic_5m')->where('window_start_utc', '2026-12-01 11:00:00')
                ->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_x02_same_shard_index_with_a_different_digest_is_counted_and_refused(): void
    {
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2, userId: 99))->assertConflict();

        $this->assertSame(1, (int) DB::table('log_forensic_windows')->value('received_shard_count'));
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    public function test_cv_09_each_node_window_uses_its_own_shard_denominator(): void
    {
        $other = $this->newNode('second forensic node', 902);
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(node: $other, shardIndex: 1, shardTotal: 1))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id, 'declared_shard_total' => 2, 'applied_shard_count' => 1,
            'coverage_ratio' => '0.500000',
        ]);
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $other->id, 'declared_shard_total' => 1, 'applied_shard_count' => 1,
            'coverage_ratio' => '1.000000',
        ]);
    }

    public function test_cv_10_dropped_counter_changes_are_audit_only_not_coverage_inputs(): void
    {
        $first = $this->report(time: '11:00', dropped: 10);
        $this->postJson(self::ROUTE, $first)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $this->postJson(self::ROUTE, $this->report(time: '11:05', dropped: 12))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $before = DB::table('log_forensic_windows')->where('window_start_utc', '2026-12-01 11:05:00')
            ->value('coverage_ratio');

        $this->postJson(self::ROUTE, $this->report(time: '11:05', dropped: 20))->assertOk()
            ->assertJsonPath('code', 'ALREADY_RECEIVED');

        $this->assertSame($before, DB::table('log_forensic_windows')
            ->where('window_start_utc', '2026-12-01 11:05:00')->value('coverage_ratio'));
        $this->assertDatabaseHas('log_forensic_windows', [
            'window_start_utc' => '2026-12-01 11:05:00', 'dropped_events_ref' => null,
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:05:00', 'coverage_ratio' => $before,
        ]);
    }

    public function test_cv_11_received_but_not_applied_shards_do_not_enter_the_numerator(): void
    {
        $this->postJson(self::ROUTE, $this->report(shardIndex: 1, shardTotal: 2))->assertAccepted();
        $this->assertDatabaseHas('log_forensic_windows', [
            'received_shard_count' => 1, 'applied_shard_count' => 0,
            'coverage_state' => 'measured', 'coverage_ratio' => '0.000000',
        ]);
        $this->assertDatabaseCount('log_user_node_forensic_5m', 0);
    }

    public function test_cv_12_retention_expires_windows_receipts_and_generation_state_after_three_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30T12:00:00Z'));
        $this->postJson(self::ROUTE, $this->report(time: '11:00', day: '2026-11-27'))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(time: '11:00', day: '2026-11-29'))->assertAccepted();
        DB::table('log_forensic_generations')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 8, 'first_window_utc' => '2026-11-27 11:00:00',
        ]);
        app(\App\Services\Log1\Retention::class)->clean(
            CarbonImmutable::parse('2026-12-01T12:00:00Z'),
            fn () => null,
        );

        $this->assertSame(1, DB::table('log_forensic_inbox')->count());
        $this->assertSame(1, DB::table('log_forensic_windows')->count());
        $this->assertDatabaseHas('log_forensic_state', [
            'pending_count' => DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
            'expired_reports' => 1,
        ]);
        $this->assertDatabaseMissing('log_forensic_generations', [
            'node_id' => $this->node->id, 'agent_generation' => 8,
        ]);
    }

    public function test_cv_13_complete_delivery_does_not_hide_independent_evidence_defects(): void
    {
        $this->assertSame('MED', ForensicInbox::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            countsOnly: true, appliedShards: 1, declaredShards: 1,
        ), 'counts-only evidence deducts exactly one quality step: MED');
        $this->assertSame('LOW', ForensicInbox::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            targetIpMissing: true, lateCorrected: true, m1Missing: true, sketchOverflow: true,
            appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('LOW', ForensicInbox::evidenceQuality(
            0.999999, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            appliedShards: 2, declaredShards: 3,
        ));
        $this->assertSame('LOW', ForensicInbox::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            appliedShards: 1999999, declaredShards: 2000000,
        ), 'Integer shard equality, not the rounded ratio, determines completeness.');
    }

    public function test_p04_t6_reconcile_commit_failure_rolls_back_cursor_fingerprint_and_quality_and_rescans_no_skip(): void
    {
        // RD-07/P04-T6: a pre-commit failure is injected into the real
        // log2:reconcile transaction at the cursor-persistence step (the last
        // write of that transaction, after per-window recompute). Cursor,
        // fingerprint and quality must roll back together to their
        // pre-failure database values, and a rerun must revisit the failed
        // window (no skip) and converge to the correct values.
        $this->mapping($this->entry('p04-t6'), '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        $this->postJson(self::ROUTE, $this->report(time: '11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $inbox = app(ForensicInbox::class);

        DB::table('log_m1_inbox')->insert([
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00',
            'received_at' => '2026-12-01 12:00:00',
            'digest' => str_repeat('6', 64),
            'dropped_total' => 1,
            'observed_connections' => 10,
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 300,
            ]]], JSON_THROW_ON_ERROR),
            'status' => 'applied',
        ]);
        $this->artisan('log2:reconcile')->assertSuccessful();

        $windowKey = [
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'agent_generation' => 7,
        ];
        $qualityBefore = DB::table('log_user_node_forensic_5m')->where($windowKey)
            ->value('evidence_quality');
        // 300 seconds with carried deduction only -> MED.
        $this->assertSame('MED', $qualityBefore);
        $fingerprintBefore = DB::table('log_forensic_windows')->where($windowKey)
            ->value('m1_fingerprint');
        $this->assertNotNull($fingerprintBefore);
        $cursorBefore = DB::table('log_forensic_state')->where('id', 1)->first();
        $this->assertSame('2026-12-01 11:00:00', $cursorBefore->reconcile_cursor_window_start_utc);
        $this->assertSame($this->node->id, (int) $cursorBefore->reconcile_cursor_node_id);
        $this->assertSame(7, (int) $cursorBefore->reconcile_cursor_agent_generation);

        // Change only the tail fact: 300 -> 299 seconds must change both the
        // fingerprint and the quality (MED -> LOW) once reconcile commits.
        DB::table('log_m1_inbox')->where($windowKey)->update([
            'report_rows' => json_encode(['user_node_rows' => [[
                'user_id' => 10, 'observed_seconds' => 299,
            ]]], JSON_THROW_ON_ERROR),
        ]);
        $expectedFingerprintAfter = $inbox->m1Fingerprint($this->node->id, 7, '2026-12-01 11:00:00');
        $this->assertNotSame($fingerprintBefore, $expectedFingerprintAfter);

        DB::statement("CREATE TRIGGER p04_t6_cursor_abort BEFORE UPDATE ON log_forensic_state
            BEGIN SELECT RAISE(ABORT, 'injected reconcile commit failure'); END");
        try {
            try {
                Artisan::call('log2:reconcile');
                $this->fail('The injected pre-commit failure must abort the reconcile transaction.');
            } catch (\Illuminate\Database\QueryException) {
            }
        } finally {
            DB::statement('DROP TRIGGER p04_t6_cursor_abort');
        }

        // Joint rollback: all three read back at their pre-failure values.
        $cursorAfterFailure = DB::table('log_forensic_state')->where('id', 1)->first();
        $this->assertSame(
            $cursorBefore->reconcile_cursor_window_start_utc,
            $cursorAfterFailure->reconcile_cursor_window_start_utc,
        );
        $this->assertSame(
            (int) $cursorBefore->reconcile_cursor_node_id,
            (int) $cursorAfterFailure->reconcile_cursor_node_id,
        );
        $this->assertSame(
            (int) $cursorBefore->reconcile_cursor_agent_generation,
            (int) $cursorAfterFailure->reconcile_cursor_agent_generation,
        );
        $this->assertSame($fingerprintBefore, DB::table('log_forensic_windows')->where($windowKey)
            ->value('m1_fingerprint'));
        $this->assertSame($qualityBefore, DB::table('log_user_node_forensic_5m')->where($windowKey)
            ->value('evidence_quality'));

        // Rerun: the failed window is revisited (not skipped past the cursor)
        // and the stored values converge to the changed fact.
        $this->artisan('log2:reconcile')->assertSuccessful();
        $this->assertSame($expectedFingerprintAfter, DB::table('log_forensic_windows')->where($windowKey)
            ->value('m1_fingerprint'));
        $this->assertSame('LOW', DB::table('log_user_node_forensic_5m')->where($windowKey)
            ->value('evidence_quality'));
        $cursorConverged = DB::table('log_forensic_state')->where('id', 1)->first();
        $this->assertSame('2026-12-01 11:00:00', $cursorConverged->reconcile_cursor_window_start_utc);
        $this->assertSame($this->node->id, (int) $cursorConverged->reconcile_cursor_node_id);
        $this->assertSame(7, (int) $cursorConverged->reconcile_cursor_agent_generation);
    }

    public function test_x01_flat_histogram_is_required_and_nested_wire_form_is_rejected(): void
    {
        // R1-E supplies the actual Go payload fixture. This rejection assertion is not that fixture and does not close X-01.
        $report = $this->report();
        $row = $report['forensic_rows'][0];
        foreach (['port_web', 'port_dns', 'port_mail', 'port_other_low', 'port_high', 'port_udp_other'] as $field) {
            unset($row[$field]);
        }
        $row['port_category_histogram'] = [
            'web' => 4, 'dns' => 1, 'mail' => 0, 'other_low' => 0, 'high' => 5, 'udp_other' => 0,
        ];
        $report['forensic_rows'] = [$row];

        $this->expectException(ValidationException::class);
        ForensicReport::parse((object) json_decode(json_encode($report), false), CarbonImmutable::parse('2026-12-01T12:00:00Z'));
    }

    public function test_p01_mapping_version_uses_the_effective_mapping_row_and_uncertain_windows_are_ambiguous(): void
    {
        $entryA = $this->entry('mapping-a');
        $entryB = $this->entry('mapping-b');
        $mapA = $this->mapping($entryA, '2026-12-01 10:00:00', null, 'VERIFIED_RELAY');
        $this->mapping($entryA, '2026-12-01 11:05:00', '2026-12-01 11:10:00', 'VERIFIED_DIRECT');
        $this->mapping($entryB, '2026-12-01 11:05:00', '2026-12-01 11:10:00', 'VERIFIED_DIRECT');

        $this->postJson(self::ROUTE, $this->report())->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(time: '11:05'))->assertAccepted();
        DB::table('log_entries')->where('entry_id', $entryA->entry_id)->update(['config_version' => 99]);
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00',
            'entry_mapping_id' => $mapA,
            'entry_mapping_version' => $mapA . '@2026-12-01 10:00:00',
            'mapping_confidence' => 'VERIFIED_RELAY',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:05:00',
            'entry_mapping_id' => null, 'entry_mapping_version' => null,
            'mapping_confidence' => 'AMBIGUOUS',
        ]);
    }

    public function test_p02_quality_matrix_only_downgrades_and_null_estimates_are_never_high(): void
    {
        $quality = ForensicInbox::class;
        $this->assertSame('HIGH', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT', appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('LOW', $quality::evidenceQuality(
            0.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT', appliedShards: 1, declaredShards: 3,
        ));
        $this->assertSame('MED', $quality::evidenceQuality(
            null, 'unknown_no_basis', 300, 'synced', 'VERIFIED_DIRECT', appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('MED', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            targetIpMissing: true, appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('MED', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            lateCorrected: true, appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('MED', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            m1Missing: true, appliedShards: 1, declaredShards: 1,
        ));
        $this->assertSame('MED', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            sketchOverflow: true, appliedShards: 1, declaredShards: 1,
        ));
        $this->assertNotSame('HIGH', $quality::evidenceQuality(
            1.0, 'measured', 300, 'synced', 'VERIFIED_DIRECT',
            countsOnly: true, targetIpMissing: true, appliedShards: 1, declaredShards: 1,
        ), 'All estimates and shares NULL must never be HIGH.');
    }

    public function test_p02_m1_activity_from_a_different_generation_is_not_joined(): void
    {
        $entry = $this->entry('generation-guard');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        DB::table('log_user_node_activity_5m')->insert($this->activityRow('2026-12-01 11:00:00', 8));

        $this->postJson(self::ROUTE, $this->report(generation: 7))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_user_node_activity_5m', [
            'node_id' => $this->node->id, 'user_id' => 10, 'agent_generation' => 8,
            'window_start_utc' => '2026-12-01 11:00:00',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'node_id' => $this->node->id, 'user_id' => 10, 'agent_generation' => 7,
            'window_start_utc' => '2026-12-01 11:00:00', 'evidence_quality' => 'LOW',
        ]);
    }

    public function test_p02_sketch_overflow_header_downgrades_affected_fact_rows(): void
    {
        $entry = $this->entry('overflow-window');
        $this->mapping($entry, '2026-12-01 10:00:00', null, 'VERIFIED_DIRECT');
        foreach (['2026-12-01 11:00:00', '2026-12-01 11:05:00', '2026-12-01 11:10:00'] as $start) {
            DB::table('log_user_node_activity_5m')->insert($this->activityRow($start, 7));
        }
        $normal = $this->report(time: '11:00');
        $normal['carried_domain_unattributed_sessions'] = 0;
        $overflow = $this->report(time: '11:05');
        $overflow['carried_domain_unattributed_sessions'] = 0;
        $overflow['sketch_overflow_users'] = 1;
        $countsOnly = $this->report(time: '11:10');
        foreach ([...ForensicSchema::ESTIMATES, ...ForensicSchema::SHARES] as $field) {
            $countsOnly['forensic_rows'][0][$field] = null;
        }
        $this->postJson(self::ROUTE, $normal)->assertAccepted();
        $this->postJson(self::ROUTE, $overflow)->assertAccepted();
        $this->postJson(self::ROUTE, $countsOnly)->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00', 'evidence_quality' => 'HIGH',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:05:00', 'evidence_quality' => 'MED',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:10:00', 'evidence_quality' => 'LOW',
        ]);
    }

    public function test_p03_sqlite_receive_drain_retention_preserves_pending_receipt_invariant(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30T12:00:00Z'));
        $this->postJson(self::ROUTE, $this->report(time: '11:00', day: '2026-11-27'))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(time: '11:05', day: '2026-11-29'))->assertAccepted();
        $this->assertSame(
            (int) DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
            (int) DB::table('log_forensic_state')->where('id', 1)->value('pending_count'),
        );
        $this->artisan('log2:drain')->assertSuccessful();
        app(Retention::class)->clean(CarbonImmutable::parse('2026-12-01T12:00:00Z'), fn () => null);
        $this->assertSame(
            (int) DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
            (int) DB::table('log_forensic_state')->where('id', 1)->value('pending_count'),
        );
    }

    public function test_p04_late_counter_update_recomputes_audit_lineage_and_quality_atomically(): void
    {
        $this->postJson(self::ROUTE, $this->report(time: '11:00', dropped: 4))->assertAccepted();
        $this->postJson(self::ROUTE, $this->report(time: '11:05', dropped: 8))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $beforeRatio = DB::table('log_forensic_windows')->where('window_start_utc', '2026-12-01 11:05:00')
            ->value('coverage_ratio');
        $this->postJson(self::ROUTE, $this->report(time: '11:00', dropped: 10))->assertOk();

        $this->assertSame($beforeRatio, DB::table('log_forensic_windows')
            ->where('window_start_utc', '2026-12-01 11:05:00')->value('coverage_ratio'));
        $this->assertDatabaseHas('log_forensic_windows', [
            'window_start_utc' => '2026-12-01 11:05:00', 'dropped_events_ref' => null,
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00', 'evidence_quality' => 'LOW',
        ]);
    }

    public function test_p05_refusal_counts_require_auth_and_legacy_m1_survives_forensic_rollback(): void
    {
        $unknown = ['type' => 'diag.unknown.v1', 'machine_id' => $this->machine->id, 'token' => $this->token];
        $this->postJson(self::ROUTE, [...$unknown, 'token' => 'wrong'])->assertUnprocessable();
        $this->postJson(self::ROUTE, ['type' => 'diag.unknown.v1'])->assertUnprocessable();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 0]);

        $this->postJson(self::ROUTE, $unknown)->assertUnprocessable();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);

        $migrationFiles = glob(base_path('database/migrations/*_create_log2_forensic_tables.php'));
        $this->assertCount(1, $migrationFiles);
        $migration = require $migrationFiles[0];
        try {
            $migration->down();
            $this->postJson(self::ROUTE, $unknown)->assertUnprocessable();
            $this->postJson(self::ROUTE, $this->report())->assertStatus(503)
                ->assertJsonPath('code', 'DIAGNOSTIC_STORAGE_UNAVAILABLE');
            $this->assertFalse(Schema::hasTable('log_forensic_state'));
            $this->postJson(self::ROUTE, $this->m1Report())->assertAccepted();
            $migration->up();
        } finally {
            if (!Schema::hasTable('log_forensic_state')) {
                $migration->up();
            }
        }
        $this->postJson(self::ROUTE, $unknown)->assertUnprocessable();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    public function test_p05_machine_auth_rejects_missing_cross_machine_and_inactive_credentials(): void
    {
        $other = ServerMachine::query()->create([
            'name' => 'LOG-2 other fixture', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true,
        ]);

        $missing = $this->report(time: '11:05');
        unset($missing['token']);
        $this->postJson(self::ROUTE, $missing)->assertUnauthorized();

        $crossToken = $this->report(time: '11:05');
        $crossToken['token'] = $other->token;
        $this->postJson(self::ROUTE, $crossToken)->assertUnauthorized();

        $crossId = $this->report(time: '11:05');
        $crossId['machine_id'] = $other->id;
        $this->postJson(self::ROUTE, $crossId)->assertUnauthorized();

        $this->machine->forceFill(['is_active' => false])->save();
        $this->postJson(self::ROUTE, $this->report(time: '11:05'))->assertForbidden();

        $this->assertDatabaseCount('log_forensic_inbox', 0);
    }

    public function test_p05_authenticated_unknown_forensic_type_does_not_change_m1_response_semantics(): void
    {
        $this->postJson(self::ROUTE, ['type' => 'diag.unknown.v1'])->assertUnprocessable()
            ->assertExactJson(['ack' => false, 'code' => 'INVALID_REPORT']);
        $this->postJson(self::ROUTE, [
            'type' => 'diag.unknown.v1', 'machine_id' => $this->machine->id, 'token' => $this->token,
        ])->assertUnprocessable()->assertExactJson(['ack' => false, 'code' => 'INVALID_REPORT']);
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    public function test_p05_invalid_forensic_refusal_is_counted_only_after_machine_authentication(): void
    {
        $invalid = $this->report();
        unset($invalid['shard_total']);
        $this->postJson(self::ROUTE, [...$invalid, 'token' => 'wrong'])->assertUnauthorized();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 0]);

        $this->postJson(self::ROUTE, $invalid)->assertUnprocessable();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
    }

    private function report(
        string $time = '11:00',
        int $dropped = 1,
        int $observed = 10,
        string $day = '2026-12-01',
        int $generation = 7,
        int $shardIndex = 1,
        int $shardTotal = 1,
        ?array $rows = null,
        ?Server $node = null,
        int $userId = 10,
    ): array {
        $start = CarbonImmutable::parse("{$day}T{$time}:00Z");

        return [
            'type' => 'diag.forensic.v1', 'machine_id' => $this->machine->id, 'token' => $this->token,
            'node_id' => ($node ?? $this->node)->id, 'agent_generation' => $generation,
            'window_start_utc' => $start->format('Y-m-d\TH:i:s\Z'),
            'window_end_utc' => $start->addMinutes(5)->format('Y-m-d\TH:i:s\Z'),
            'shard_index' => $shardIndex, 'shard_total' => $shardTotal,
            'dropped_total' => $dropped, 'observed_connections' => $observed,
            'clock_offset_ms' => 25, 'clock_sync_state' => 'synced', 'sketch_overflow_users' => 0,
            'carried_domain_unattributed_sessions' => 7,
            'forensic_rows' => $rows ?? [$this->row($userId)],
        ];
    }

    private function queueShards(int $total, array $indices): void
    {
        foreach ($indices as $index) {
            $this->postJson(self::ROUTE, $this->report(
                shardIndex: $index, shardTotal: $total, userId: 10 + $index,
            ))->assertAccepted();
        }
    }

    private function row(int $userId = 10): array
    {
        return [
            'user_id' => $userId,
            'domain_target_sessions' => 0,
            'dest_ip_est_v4' => 5.0, 'dest_ip_est_v6' => null,
            'dest_prefix_est_v4' => 3.0, 'dest_prefix_est_v6' => null, 'dest_port_est' => 2.0,
            'dest_top1_share' => 0.5, 'dest_top5_share' => 0.9,
            'port_web' => 4, 'port_dns' => 1, 'port_mail' => 0, 'port_other_low' => 0,
            'port_high' => 5, 'port_udp_other' => 0,
            'taxonomy_dial_fail' => 1, 'taxonomy_policy_close' => 2,
            'taxonomy_established_close_undifferentiated' => 3,
        ];
    }

    private function forensicFactRow(string $windowStart): array
    {
        $row = $this->row();
        return [
            'window_start_utc' => $windowStart,
            'window_end_utc' => CarbonImmutable::parse($windowStart, 'UTC')->addMinutes(5)->toDateTimeString(),
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'domain_target_sessions' => 0,
            'entry_mapping_id' => null,
            'entry_mapping_version' => null,
            'mapping_confidence' => 'VERIFIED_DIRECT',
            'coverage_ratio' => '1.000000',
            'coverage_state' => 'measured',
            'evidence_quality' => 'HIGH',
            'sampled' => false,
        ] + $row;
    }

    private function m1Report(): array
    {
        $start = CarbonImmutable::parse('2026-12-01T11:00:00Z');

        return [
            'type' => 'diag.m1.v1', 'machine_id' => $this->machine->id, 'token' => $this->token,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => $start->format('Y-m-d\TH:i:s\Z'),
            'window_end_utc' => $start->addMinutes(5)->format('Y-m-d\TH:i:s\Z'),
            'dropped_total' => 1, 'observed_connections' => 0,
            'user_node_rows' => [], 'node_auth_rows' => [], 'category_rows' => [],
        ];
    }

    private function activityRow(string $windowStart, int $generation): array
    {
        return [
            'window_start_utc' => $windowStart,
            'window_end_utc' => CarbonImmutable::parse($windowStart, 'UTC')->addMinutes(5)->toDateTimeString(),
            'node_id' => $this->node->id, 'user_id' => 10, 'agent_generation' => $generation,
            'connections_opened' => 1, 'connections_closed' => 1, 'active_peak' => 1,
            'active_average' => '1.00', 'bytes_up' => 1, 'bytes_down' => 1,
            'short_connection_count' => 0, 'connect_error_count' => 0, 'observed_seconds' => 300,
            'sample_quality' => 'full', 'concurrent_source_count' => 1,
            'distinct_client_ip_count' => 1, 'client_ip_churn_count' => 0,
        ];
    }

    private function assertWindow(int $declared, int $applied, string $ratio): void
    {
        $this->assertDatabaseHas('log_forensic_windows', [
            'node_id' => $this->node->id,
            'window_start_utc' => '2026-12-01 11:00:00',
            'declared_shard_total' => $declared,
            'applied_shard_count' => $applied,
            'coverage_state' => 'measured',
            'coverage_ratio' => $ratio,
        ]);
    }

    private function newNode(string $name, int $sort): Server
    {
        return Server::query()->create([
            'name' => $name, 'type' => 'vless', 'host' => 'fixture.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => $sort, 'protocol_settings' => [], 'machine_id' => $this->machine->id,
        ]);
    }

    private function entry(string $key): LogEntry
    {
        return LogEntry::query()->create([
            'entry_key' => $key, 'provider' => 'fixture', 'kind' => 'direct',
            'created_at' => '2026-11-28 00:00:00', 'updated_at' => '2026-11-28 00:00:00',
        ]);
    }

    private function mapping(LogEntry $entry, string $from, ?string $to, string $confidence): int
    {
        return DB::table('log_entry_mappings')->insertGetId([
            'entry_id' => $entry->entry_id, 'entry_ip' => '192.0.2.1', 'ingress_port' => null,
            'relay_rule_id' => null, 'backend_node_id' => $this->node->id, 'backend_port' => 443,
            'valid_from' => $from, 'valid_to' => $to, 'provenance' => 'manual_check',
            'mapping_confidence' => $confidence, 'created_by' => 'test', 'created_at' => $from,
        ], 'mapping_id');
    }
}
