<?php

namespace Tests\Feature\Log1;

use App\Models\LogEntry;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log0\Mappings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class DiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v2/diagnostics/log1/ingest';
    private string $token;
    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
        DB::table('log_m1_state')->where('id', 1)->update(['started_at' => '2026-11-25 00:00:00']);
        $this->token = Str::random(40);
        $this->machine = ServerMachine::query()->create(['name' => 'M1 fixture', 'token' => $this->token, 'is_active' => true]);
        $this->node = Server::query()->create([
            'name' => 'M1 fixture node', 'type' => 'vless', 'host' => 'fixture.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 902, 'protocol_settings' => [], 'machine_id' => $this->machine->id,
        ]);
    }

    public function test_report_reconciles_field_by_field_and_uses_an_independent_ack(): void
    {
        $user = $this->user();
        $auth = ['inbound_protocol' => 'vless', 'result_class' => 'policy_close', 'auth_rejected_count' => 4, 'connections_total' => 5];
        $report = $this->report(userRows: [$user], authRows: [$auth]);

        $this->postJson(self::ROUTE, [...$report, 'token' => 'wrong'])->assertUnauthorized();
        $this->postJson(self::ROUTE, [...$report, 'node_id' => $this->node->id + 1000])->assertForbidden();
        $otherMachine = ServerMachine::query()->create(['name' => 'M1 other fixture', 'token' => Str::random(40), 'is_active' => true]);
        $this->postJson(self::ROUTE, [...$report, 'machine_id' => $otherMachine->id,
            'token' => $otherMachine->token, 'node_id' => $this->node->id])->assertForbidden();
        $this->postJson(self::ROUTE, [...$report, 'user_node_rows' => [[...$user, 'source_ip' => '192.0.2.1']]])
            ->assertUnprocessable();
        $this->postJson(self::ROUTE, [...$report, 'category_rows' => [[
            ...$this->category('meta', 2, 3, 4), 'destination' => 'fixture.example.test',
        ]]])->assertUnprocessable();
        $this->postJson(self::ROUTE, $report)->assertAccepted()->assertExactJson(['ack' => true, 'code' => 'QUEUED']);
        $this->postJson(self::ROUTE, [...$report, 'dropped_total' => 17])->assertOk()
            ->assertExactJson(['ack' => true, 'code' => 'ALREADY_RECEIVED']);
        $this->postJson(self::ROUTE, [...$report, 'observed_connections' => 99])->assertConflict();
        $this->assertDatabaseCount('log_user_node_activity_5m', 0);
        $this->assertDatabaseCount('suzu_traffic_batches', 0);
        $this->assertDatabaseHas('log_m1_inbox', [
            'received_at' => '2026-11-29 12:00:00', 'dropped_total' => 17, 'observed_connections' => 8, 'status' => 'pending',
        ]);
        $this->assertStringNotContainsString($this->token, DB::table('log_m1_inbox')->value('report_rows'));

        $this->artisan('log1:drain')->assertSuccessful();
        $this->assertDatabaseCount('log_user_node_activity_5m', 1);
        $this->assertDatabaseHas('log_user_node_activity_5m', [
            ...$user, 'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => '2026-11-29 11:00:00', 'window_end_utc' => '2026-11-29 11:05:00',
        ]);
        $this->assertDatabaseHas('log_node_auth_5m', [
            ...$auth, 'node_id' => $this->node->id, 'window_start_utc' => '2026-11-29 11:00:00',
        ]);
        $this->assertDatabaseCount('log_m1_inbox', 1);
        $this->assertDatabaseCount('suzu_traffic_batches', 0);
        $this->assertNull($this->machine->fresh()->last_seen_at);
    }

    public function test_unauthenticated_rows_stay_at_node_dimension(): void
    {
        $auth = ['inbound_protocol' => 'vless', 'result_class' => 'policy_close', 'auth_rejected_count' => 5, 'connections_total' => 5];
        $report = $this->report(authRows: [$auth]);
        $this->postJson(self::ROUTE, [...$report, 'node_auth_rows' => [[...$auth, 'user_id' => 50]]])->assertUnprocessable();
        $this->postJson(self::ROUTE, $report)->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->assertDatabaseCount('log_node_auth_5m', 1);
        $this->assertNull(DB::table('log_m1_inbox')->value('report_rows'));
        foreach (['log_user_node_activity_5m', 'log_entry_activity_5m', 'log_user_node_hourly', 'log_entry_category_5m'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_late_generation_is_archived_and_cannot_restore_replaced_rollups(): void
    {
        $this->mapping();
        $this->postJson(self::ROUTE, $this->report('11:10', 7, [$this->user()]))->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->assertDatabaseCount('log_entry_activity_5m', 1);

        foreach ([['11:05', 8, 6], ['11:05', 7, 9], ['11:00', 7, 4], ['11:10', 6, 8], ['11:15', 8, 2]] as [$time, $generation, $opens]) {
            $this->postJson(self::ROUTE, $this->report($time, $generation, [
                [...$this->user(), 'connections_opened' => $opens, 'connect_error_count' => 0],
            ]))->assertAccepted();
        }
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->assertDatabaseHas('log_m1_inbox', ['agent_generation' => 7, 'window_start_utc' => '2026-11-29 11:05:00', 'status' => 'superseded']);
        $this->assertDatabaseHas('log_m1_inbox', ['agent_generation' => 7, 'window_start_utc' => '2026-11-29 11:10:00', 'status' => 'superseded']);
        $this->assertDatabaseMissing('log_entry_activity_5m', ['window_start_utc' => '2026-11-29 11:10:00']);
        $this->assertDatabaseHas('log_user_node_activity_5m', ['agent_generation' => 8, 'window_start_utc' => '2026-11-29 11:05:00', 'connections_opened' => 6]);
        $this->assertDatabaseHas('log_user_node_hourly', ['agent_generation' => 8, 'connections_opened' => 12]);

        $this->postJson(self::ROUTE, $this->report('11:10', 8, [$this->user()]))->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $receipt = DB::table('log_m1_inbox')->where('agent_generation', 7)
            ->where('window_start_utc', '2026-11-29 11:10:00')->first();
        $this->assertSame(8, (int) json_decode($receipt->report_rows, true)['user_node_rows'][0]['connections_opened']);
        $this->assertDatabaseHas('log_user_node_activity_5m', [
            'agent_generation' => 8, 'window_start_utc' => '2026-11-29 11:10:00', 'connections_opened' => 8,
        ]);
    }

    public function test_three_entry_windows_hourly_baseline_and_category_conservation(): void
    {
        [$entry, $first] = $this->mapping();
        $next = app(Mappings::class)->append($entry->entry_id, $this->mappingData('2026-11-29 11:10:00'));
        $early = $this->user();
        $second = [...$this->user(), 'connections_opened' => 4, 'active_average' => 2, 'observed_seconds' => 150,
            'sample_quality' => 'degraded', 'bytes_up' => 40, 'bytes_down' => 60];
        $other = [...$this->user(), 'user_id' => 11, 'connections_opened' => 2, 'connect_error_count' => 2,
            'bytes_up' => 5, 'bytes_down' => 10];
        foreach ([
            ['11:00', [$early], [$this->category('meta', 8, 100, 400)]],
            ['11:05', [$second, $other], [$this->category('meta', 4, 40, 60), $this->category('unclassified', 2, 5, 10)]],
            ['11:10', [$early], [$this->category('meta', 8, 100, 400, 2)]],
        ] as [$window, $users, $categories]) {
            $this->postJson(self::ROUTE, $this->report($window, userRows: $users, categories: $categories))->assertAccepted();
        }
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->assertDatabaseCount('log_entry_activity_5m', 3);
        foreach ([
            ['00', $first->mapping_id, 1, 8, 3, 100, 400, 0.125],
            ['05', $first->mapping_id, 2, 6, 6, 45, 70, 0.5],
            ['10', $next->mapping_id, 1, 8, 3, 100, 400, 0.125],
        ] as [$minute, $mapping, $users, $connections, $peak, $up, $down, $fail]) {
            $window = "2026-11-29 11:$minute:00";
            $this->assertDatabaseHas('log_entry_activity_5m', [
                'window_start_utc' => $window, 'entry_id' => $entry->entry_id, 'mapping_id' => $mapping,
                'active_users' => $users, 'connections_opened' => $connections, 'active_peak' => $peak,
                'bytes_up' => $up, 'bytes_down' => $down, 'fail_ratio' => $fail,
                'top5_conn_share' => 1, 'top5_bytes_share' => 1,
            ]);
            $categories = DB::table('log_entry_category_5m')->where('window_start_utc', $window)
                ->where('entry_id', $entry->entry_id)->where('mapping_id', $mapping);
            foreach (['connections' => $connections, 'bytes_up' => $up, 'bytes_down' => $down] as $metric => $total) {
                $this->assertSame($total, (int) $categories->sum($metric));
            }
        }
        $this->assertDatabaseHas('log_user_node_hourly', [
            'hour_start_utc' => '2026-11-29 11:00:00', 'node_id' => $this->node->id, 'user_id' => 10,
            'agent_generation' => 7, 'connections_opened' => 20, 'connections_closed' => 18,
            'active_peak' => 3, 'active_average' => 1.4, 'bytes_up' => 240, 'bytes_down' => 860,
            'short_connection_count' => 9, 'connect_error_count' => 3, 'observed_seconds' => 750,
            'sample_quality' => 'degraded', 'concurrent_source_count' => 2, 'distinct_client_ip_count' => 9, 'client_ip_churn_count' => 3,
        ]);
        $this->assertDatabaseHas('log_entry_category_hourly', [
            'hour_start_utc' => '2026-11-29 11:00:00', 'entry_id' => $entry->entry_id, 'category' => 'meta',
            'mapping_id' => null, 'asn_table_version' => null, 'connections' => 20,
            'bytes_up' => 240, 'bytes_down' => 860, 'active_users_estimate' => 1,
        ]);
        $this->artisan('log1:maintain baseline')->assertSuccessful();
        $this->assertDatabaseHas('log_baseline_quantiles', [
            'user_id' => 10, 'node_id' => $this->node->id, 'bucket' => 155, 'sample_windows' => 1,
            'p50_connections' => 20, 'p95_connections' => 20, 'p99_connections' => 20,
            'p50_bytes' => 1100, 'p95_bytes' => 1100, 'p99_bytes' => 1100,
            'computed_at' => '2026-11-29 12:00:00',
        ]);
    }

    public function test_short_connection_storm_is_observed_during_learning_and_marked_afterward(): void
    {
        Bus::fake();
        Mail::fake();
        Notification::fake();
        $before = $this->node->fresh()->getAttributes();
        $storm = [...$this->user(), 'connections_opened' => 100, 'connections_closed' => 100, 'short_connection_count' => 95];

        $this->postJson(self::ROUTE, $this->report(userRows: [$storm]))->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->artisan('log1:maintain anomalies')->assertSuccessful();
        $this->assertDatabaseHas('log_user_node_activity_5m', ['short_connection_count' => 95]);
        $this->assertDatabaseCount('log_anomaly_marks', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        $this->postJson(self::ROUTE, $this->report(userRows: [$storm], day: '2026-12-02'))->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->artisan('log1:maintain anomalies')->assertSuccessful();
        $this->assertDatabaseHas('log_anomaly_marks', [
            'rule_key' => 'short_connection_ratio', 'window_start_utc' => '2026-12-02 11:00:00',
            'subject_type' => 'user_node', 'subject_id' => $this->node->id . ':10', 'observed_value' => .95, 'baseline_value' => .80,
        ]);
        $this->assertDatabaseCount('log_anomaly_marks', 1);
        $this->assertDatabaseCount('suzu_traffic_batches', 0);
        $this->assertSame($before, $this->node->fresh()->getAttributes());
        Bus::assertNothingDispatched();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_all_rule_thresholds_use_comparable_windows_and_flag_only(): void
    {
        $this->mapping();
        $quiet = [...$this->user(), 'connections_opened' => 2, 'connect_error_count' => 0];
        foreach (['11:00', '11:05'] as $window) {
            $this->postJson(self::ROUTE, $this->report($window, userRows: [$quiet]))->assertAccepted();
        }
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->artisan('log1:maintain anomalies')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        $storm = [...$quiet, 'connections_opened' => 20, 'connections_closed' => 20, 'active_peak' => 9,
            'connect_error_count' => 11, 'short_connection_count' => 17, 'bytes_up' => 1600];
        foreach (['11:00', '11:05'] as $window) {
            $this->postJson(self::ROUTE, $this->report($window, userRows: [$storm], day: '2026-12-02'))->assertAccepted();
        }
        $this->artisan('log1:drain')->assertSuccessful();
        $this->artisan('log1:maintain rollup')->assertSuccessful();
        $this->artisan('log1:maintain anomalies')->assertSuccessful();
        $this->artisan('log1:maintain anomalies')->assertSuccessful();

        $marks = DB::table('log_anomaly_marks');
        $this->assertSame([
            'bytes_above_p99', 'concurrency_above_p99', 'connect_error_ratio',
            'connections_above_median', 'entry_user_concentration', 'short_connection_ratio',
        ], (clone $marks)->where('window_start_utc', '2026-12-02 11:05:00')->orderBy('rule_key')->pluck('rule_key')->all());
        $this->assertSame(4, (clone $marks)->where('window_start_utc', '2026-12-02 11:00:00')->count());
        $this->assertDatabaseCount('suzu_traffic_batches', 0);
    }

    public function test_cleanup_expires_old_windows_and_preserves_recent_windows(): void
    {
        $this->postJson(self::ROUTE, $this->report('11:00', userRows: [$this->user()]))->assertAccepted();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->postJson(self::ROUTE, $this->report('11:05', userRows: [$this->user()]))->assertAccepted();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T12:00:00Z'));
        $this->postJson(self::ROUTE, $this->report(userRows: [$this->user()], day: '2026-12-07'))->assertAccepted();
        $this->artisan('log1:maintain retention')->assertSuccessful();
        $this->assertDatabaseCount('log_m1_inbox', 1);
        $this->assertDatabaseCount('log_user_node_activity_5m', 0);
        $this->assertDatabaseHas('log_m1_state', ['pending_count' => 1, 'expired_reports' => 1, 'cleanup_status' => 'ok']);
        $this->artisan('log1:maintain status')->assertSuccessful();
        $this->artisan('log1:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_user_node_activity_5m', ['window_start_utc' => '2026-12-07 11:00:00']);
    }

    private function report(string $time = '11:00', int $generation = 7, array $userRows = [], array $authRows = [],
        array $categories = [], string $day = '2026-11-29'): array
    {
        $start = CarbonImmutable::parse("{$day}T{$time}:00Z");
        return [
            'type' => 'diag.m1.v1', 'machine_id' => $this->machine->id, 'token' => $this->token,
            'node_id' => $this->node->id, 'agent_generation' => $generation,
            'window_start_utc' => $start->format('Y-m-d\TH:i:s\Z'),
            'window_end_utc' => $start->addMinutes(5)->format('Y-m-d\TH:i:s\Z'),
            'dropped_total' => 3, 'observed_connections' => 8,
            'user_node_rows' => $userRows, 'node_auth_rows' => $authRows, 'category_rows' => $categories,
        ];
    }

    private function user(): array
    {
        return [
            'user_id' => 10, 'connections_opened' => 8, 'connections_closed' => 6,
            'active_peak' => 3, 'active_average' => 1.25, 'bytes_up' => 100, 'bytes_down' => 400,
            'short_connection_count' => 3, 'connect_error_count' => 1, 'observed_seconds' => 300,
            'sample_quality' => 'full', 'concurrent_source_count' => 2, 'distinct_client_ip_count' => 3,
            'client_ip_churn_count' => 1,
        ];
    }

    private function category(string $name, int $connections, int $up, int $down, int $version = 1): array
    {
        return [
            'category' => $name, 'connections' => $connections, 'bytes_up' => $up, 'bytes_down' => $down,
            'active_users_estimate' => 1, 'asn_table_version' => $version,
        ];
    }

    private function mapping(): array
    {
        $entry = LogEntry::query()->create([
            'entry_key' => 'm1-test', 'provider' => 'fixture', 'kind' => 'direct',
            'created_at' => '2026-11-28 00:00:00', 'updated_at' => '2026-11-28 00:00:00',
        ]);

        return [$entry, app(Mappings::class)->append($entry->entry_id, $this->mappingData('2026-11-28 00:00:00'))];
    }

    private function mappingData(string $from): array
    {
        return [
            'backend_node_id' => $this->node->id, 'backend_port' => 443, 'entry_ip' => '192.0.2.1',
            'valid_from' => $from, 'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT',
            'created_by' => 'fixture',
        ];
    }
}
