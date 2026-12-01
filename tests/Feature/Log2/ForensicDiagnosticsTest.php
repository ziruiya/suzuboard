<?php

namespace Tests\Feature\Log2;

use App\Models\LogEntry;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log1\Retention;
use App\Services\Log2\ForensicInbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ForensicDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v2/diagnostics/log1/ingest';
    private const TOKEN = 'log2-fixture-token';
    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01T12:00:00Z'));
        $this->machine = ServerMachine::query()->create([
            'name' => 'LOG-2 fixture', 'token' => self::TOKEN, 'is_active' => true,
        ]);
        $this->node = Server::query()->create([
            'name' => 'LOG-2 fixture node', 'type' => 'vless', 'host' => 'fixture.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 901, 'protocol_settings' => [], 'machine_id' => $this->machine->id,
        ]);
    }

    public function test_migration_creates_and_drops_forensic_tables_with_scalar_fields(): void
    {
        $migration = require base_path('database/migrations/2026_12_01_000003_create_log2_forensic_tables.php');
        $columns = Schema::getColumnListing('log_user_node_forensic_5m');
        $this->assertContains('port_udp_other', $columns);
        $this->assertContains('taxonomy_established_close_undifferentiated', $columns);
        $this->assertNotContains('histogram', $columns);

        $migration->down();
        $this->assertFalse(Schema::hasTable('log_user_node_forensic_5m'));
        $this->assertFalse(Schema::hasTable('log_forensic_inbox'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('log_user_node_forensic_5m'));
        $this->assertTrue(Schema::hasTable('log_forensic_inbox'));
    }

    public function test_ingest_is_idempotent_handles_out_of_order_and_late_reports_and_rejects_unknown_versions(): void
    {
        $later = $this->report('11:05', dropped: 4);
        $earlier = $this->report('11:00', dropped: 2);
        $this->postJson(self::ROUTE, $later)->assertAccepted();
        $this->postJson(self::ROUTE, $later)->assertOk()->assertJsonPath('code', 'ALREADY_RECEIVED');
        $this->postJson(self::ROUTE, [...$later, 'observed_connections' => 8])->assertConflict();
        $this->postJson(self::ROUTE, [...$later, 'dropped_total' => 5])->assertOk()->assertJsonPath('code', 'ALREADY_RECEIVED');
        $this->postJson(self::ROUTE, $earlier)->assertAccepted();

        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_forensic_inbox', [
            'window_start_utc' => '2026-12-01 11:00:00', 'status' => 'applied',
        ]);
        $this->assertDatabaseHas('log_forensic_inbox', [
            'window_start_utc' => '2026-12-01 11:05:00', 'status' => 'applied',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00', 'coverage_state' => 'unknown_first',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:05:00', 'coverage_state' => 'measured',
            'dropped_events_ref' => 3,
        ]);

        $this->postJson(self::ROUTE, $this->report('11:10', day: '2026-12-01'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $this->assertDatabaseHas('log_forensic_inbox', [
            'window_start_utc' => '2026-12-01 11:10:00', 'status' => 'applied',
        ]);
        $this->postJson(self::ROUTE, [...$this->report('11:15'), 'type' => 'diag.forensic.v2'])->assertUnprocessable();
        $this->assertDatabaseHas('log_forensic_state', ['refused_reports' => 1]);
        $this->assertDatabaseCount('log_m1_inbox', 0);

        $tooLate = $this->report('11:00', day: '2026-11-20');
        $this->postJson(self::ROUTE, $tooLate)->assertUnprocessable();
        $this->assertDatabaseCount('log_m1_inbox', 0);
    }

    public function test_mapping_four_state_join_is_frozen_at_ingest(): void
    {
        $entryA = $this->entry('mapping-a');
        $entryB = $this->entry('mapping-b');
        $mapA = $this->mapping($entryA, '2026-12-01 11:05:00', '2026-12-01 11:10:00', 'VERIFIED_RELAY');
        $this->mapping($entryA, '2026-12-01 11:10:00', '2026-12-01 11:15:00', 'VERIFIED_DIRECT');
        $this->mapping($entryB, '2026-12-01 11:10:00', '2026-12-01 11:15:00', 'MAPPED_UNIQUE');
        $this->mapping($entryA, '2026-12-01 11:15:00', '2026-12-01 11:15:00', 'VERIFIED_DIRECT');

        foreach (['11:00', '11:05', '11:10', '11:15'] as $minute) {
            $this->postJson(self::ROUTE, $this->report($minute))->assertAccepted();
        }
        DB::table('log_entry_mappings')->where('mapping_id', $mapA)->update(['mapping_confidence' => 'MAPPED_UNIQUE']);
        DB::table('log_entries')->where('entry_id', $entryA->entry_id)->update(['config_version' => 99]);
        $this->artisan('log2:drain')->assertSuccessful();

        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:00:00', 'entry_mapping_id' => null,
            'entry_mapping_version' => null, 'mapping_confidence' => 'AMBIGUOUS',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:05:00', 'entry_mapping_id' => $mapA,
            'entry_mapping_version' => 1, 'mapping_confidence' => 'VERIFIED_RELAY',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:10:00', 'entry_mapping_id' => null,
            'mapping_confidence' => 'AMBIGUOUS',
        ]);
        $this->assertDatabaseHas('log_user_node_forensic_5m', [
            'window_start_utc' => '2026-12-01 11:15:00', 'entry_mapping_id' => null,
            'mapping_confidence' => 'AMBIGUOUS',
        ]);
    }

    public function test_coverage_four_states_include_known_zero_partial_and_empty_denominator(): void
    {
        $cases = [
            ['11:00', 1, 10],
            ['11:05', 1, 10],
            ['11:10', 3, 7],
            ['11:15', 4, 0],
            ['11:20', 4, 0],
            ['11:30', 5, 0],
        ];
        foreach ($cases as [$minute, $dropped, $observed]) {
            $this->postJson(self::ROUTE, $this->report($minute, dropped: $dropped, observed: $observed))->assertAccepted();
        }
        $this->artisan('log2:drain')->assertSuccessful();

        foreach ([
            ['11:00', 'unknown_first', null, null],
            ['11:05', 'measured', 0, '1.000000'],
            ['11:10', 'measured', 2, '0.777778'],
            ['11:15', 'measured', 1, '0.000000'],
            ['11:20', 'undefined_empty', 0, null],
            ['11:30', 'unknown_reset', null, null],
        ] as [$minute, $state, $drops, $ratio]) {
            $this->assertDatabaseHas('log_user_node_forensic_5m', [
                'window_start_utc' => "2026-12-01 {$minute}:00",
                'coverage_state' => $state,
                'dropped_events_ref' => $drops,
                'coverage_ratio' => $ratio,
            ]);
        }
    }

    public function test_evidence_quality_rules_and_retention_registry_readback(): void
    {
        $quality = ForensicInbox::class;
        $this->assertSame('HIGH', $quality::evidenceQuality(0.99, 'measured', 300, 'synced', 'VERIFIED_DIRECT'));
        $this->assertSame('MED', $quality::evidenceQuality(0.98, 'measured', 300, 'synced', 'VERIFIED_DIRECT'));
        $this->assertSame('LOW', $quality::evidenceQuality(0.94, 'measured', 300, 'synced', 'VERIFIED_DIRECT'));
        $this->assertSame('LOW', $quality::evidenceQuality(null, 'unknown_first', 150, 'degraded', 'AMBIGUOUS', true));
        $this->assertSame('LOW', $quality::evidenceQuality(1.0, 'measured', 300, 'uncertain', 'MAPPED_UNIQUE'));

        $this->assertSame(['window_start_utc', 3], Retention::partitionsRegistry()['log_user_node_forensic_5m']);
        $this->postJson(self::ROUTE, $this->report('11:00'))->assertAccepted();
        $this->artisan('log2:drain')->assertSuccessful();
        $unobservedNode = Server::query()->create([
            'name' => 'LOG-2 fixture node without traffic', 'type' => 'vless', 'host' => 'no-traffic.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 902, 'protocol_settings' => [], 'machine_id' => $this->machine->id,
        ]);
        $before = DB::table('log_forensic_inbox')->count();
        $this->artisan('log2:mapping-coverage')
            ->expectsOutputToContain("node_id={$this->node->id} log2_capability=supported")
            ->expectsOutputToContain("node_id={$unobservedNode->id} log2_capability=not_observed")
            ->assertSuccessful();
        $this->assertSame($before, DB::table('log_forensic_inbox')->count());
    }

    private function report(string $time, int $dropped = 1, int $observed = 10, string $day = '2026-12-01'): array
    {
        $start = CarbonImmutable::parse("{$day}T{$time}:00Z");

        return [
            'type' => 'diag.forensic.v1', 'machine_id' => $this->machine->id, 'token' => self::TOKEN,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => $start->format('Y-m-d\TH:i:s\Z'),
            'window_end_utc' => $start->addMinutes(5)->format('Y-m-d\TH:i:s\Z'),
            'dropped_total' => $dropped, 'observed_connections' => $observed,
            'clock_offset_ms' => 25, 'clock_sync_state' => 'synced', 'sketch_overflow_users' => 0,
            'forensic_rows' => [$this->row()],
        ];
    }

    private function row(int $userId = 10): array
    {
        return [
            'user_id' => $userId,
            'dest_ip_est_v4' => 5.0, 'dest_ip_est_v6' => null,
            'dest_prefix_est_v4' => 3.0, 'dest_prefix_est_v6' => null, 'dest_port_est' => 2.0,
            'dest_top1_share' => 0.5, 'dest_top5_share' => 0.9,
            'port_web' => 4, 'port_dns' => 1, 'port_mail' => 0, 'port_other_low' => 0,
            'port_high' => 5, 'port_udp_other' => 0,
            'taxonomy_dial_fail' => 1, 'taxonomy_policy_close' => 2,
            'taxonomy_established_close_undifferentiated' => 3,
        ];
    }

    private function entry(string $key): LogEntry
    {
        return LogEntry::query()->create([
            'entry_key' => $key, 'provider' => 'fixture', 'kind' => 'direct',
            'created_at' => '2026-11-28 00:00:00', 'updated_at' => '2026-11-28 00:00:00',
        ]);
    }

    private function mapping(LogEntry $entry, string $from, string $to, string $confidence): int
    {
        return DB::table('log_entry_mappings')->insertGetId([
            'entry_id' => $entry->entry_id, 'entry_ip' => '192.0.2.1', 'ingress_port' => null,
            'relay_rule_id' => null, 'backend_node_id' => $this->node->id, 'backend_port' => 443,
            'valid_from' => $from, 'valid_to' => $to, 'provenance' => 'manual_check',
            'mapping_confidence' => $confidence, 'created_by' => 'test', 'created_at' => $from,
        ], 'mapping_id');
    }
}
