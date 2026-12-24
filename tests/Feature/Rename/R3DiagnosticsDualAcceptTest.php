<?php

namespace Tests\Feature\Rename;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log3\BrowseHash;
use App\Services\Log3\DestlogHash;
use App\Services\Log3\EntryMappingResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R-3 rename dual-accept (panel side): the four node diagnostics report
 * groups were renamed log1->logs, autoheal->health, browse-log->browse,
 * destlog->dest. For the three groups whose old paths are live, old and
 * new paths must both be accepted by the same handler with identical
 * auth behaviour. The autoheal group is the exception: it was stopped
 * by user order on 2026-12-10 and stays stopped.
 * REWRITE NOTE (merge adjudication, 2026-12-21): e1b0abb enabled the
 * renamed successor diagnostics/health/ingest on the same
 * AutohealIngestController; that would have revived autoheal acceptance
 * under the new name, so the successor registration is merged in
 * disabled (commented) form only, and this group asserts BOTH the old
 * and the renamed path stay stopped (404, nothing stored).
 */
class R3DiagnosticsDualAcceptTest extends TestCase
{
    use RefreshDatabase;

    // Generated per run (F-TP-17-11): no credential-shaped constant lives in the repo.
    private string $token;
    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = 'r3-' . Str::random(32);
        $this->machine = ServerMachine::query()->create([
            'name' => 'R3 fixture machine', 'token' => $this->token, 'is_active' => true,
        ]);
        $this->node = Server::query()->create([
            'name' => 'R3 fixture node', 'type' => 'vless', 'host' => 'r3.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1,
            'enabled' => true, 'rate' => 1, 'sort' => 977,
        ]);
        $this->node->forceFill(['machine_id' => $this->machine->id])->save();
    }

    // ---- log1 -> logs -------------------------------------------------

    private function log1Report(string $time): array
    {
        $start = CarbonImmutable::parse("2026-11-29T{$time}:00Z");
        return [
            'type' => 'diag.m1.v1', 'machine_id' => $this->machine->id, 'token' => $this->token,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => $start->format('Y-m-d\TH:i:s\Z'),
            'window_end_utc' => $start->addMinutes(5)->format('Y-m-d\TH:i:s\Z'),
            'dropped_total' => 3, 'observed_connections' => 8,
            'user_node_rows' => [], 'node_auth_rows' => [], 'category_rows' => [],
        ];
    }

    public function test_log1_and_logs_paths_both_accept_with_same_auth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
        DB::table('log_m1_state')->where('id', 1)->update(['started_at' => '2026-11-25 00:00:00']);

        foreach (['/api/v2/diagnostics/log1/ingest', '/api/v2/diagnostics/logs/ingest'] as $path) {
            $this->postJson($path, [...$this->log1Report('11:00'), 'token' => 'wrong'])
                ->assertUnauthorized()
                ->assertExactJson(['ack' => false, 'code' => 'INVALID_MACHINE']);
        }
        $this->postJson('/api/v2/diagnostics/log1/ingest', $this->log1Report('11:00'))
            ->assertAccepted()->assertExactJson(['ack' => true, 'code' => 'QUEUED']);
        $this->postJson('/api/v2/diagnostics/logs/ingest', $this->log1Report('11:05'))
            ->assertAccepted()->assertExactJson(['ack' => true, 'code' => 'QUEUED']);
        $this->assertDatabaseCount('log_m1_inbox', 2);
    }

    // ---- autoheal -> health -------------------------------------------

    public function test_autoheal_and_health_paths_both_stay_stopped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
        $payload = [
            'machine_id' => $this->machine->id, 'token' => $this->token,
            'reports' => [[
                'observed_at' => '2026-11-29T12:00:00Z',
                'instance' => ['alive' => true, 'applied_version' => 3, 'generation' => 1],
                'metering_age_seconds' => 42,
            ]],
        ];

        // REWRITE (merge adjudication, 2026-12-21): e1b0abb asserted the
        // renamed health path accepts (401 on a wrong token, then 202
        // RECORDED with 2 rows in autoheal_observations) and only the old
        // autoheal path 404s. Enabling health on the same handler revives
        // the autoheal ingest stopped on 2026-12-10, so the expectation
        // is inverted: BOTH paths stay stopped. No route is registered
        // for either path, so no auth check ever runs: valid and invalid
        // reports alike get 404 and nothing is written.
        foreach (['/api/v2/diagnostics/autoheal/ingest', '/api/v2/diagnostics/health/ingest'] as $path) {
            $this->postJson($path, $payload)->assertNotFound();
            $this->postJson($path, [...$payload, 'token' => 'wrong'])->assertNotFound();
        }
        $this->assertDatabaseCount('autoheal_observations', 0);
    }

    // ---- browse-log -> browse ------------------------------------------

    private function browseBatch(int $hour, array $rows): array
    {
        return [
            'machine_id' => $this->machine->id, 'token' => $this->token,
            'node_id' => $this->node->id, 'hour_start_utc' => $hour,
            'part_no' => 1, 'total_parts' => 1, 'total_rows' => count($rows),
            'full_sha256' => BrowseHash::forRows($rows),
            'part_sha256' => BrowseHash::forRows($rows),
            'rows' => $rows,
        ];
    }

    public function test_browse_log_and_browse_paths_both_accept_with_same_auth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11T12:00:00Z'));
        config(['log3.browse_nodes' => [
            ['node_id' => $this->node->id, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
        $row = ['u' => 42, 'd' => 'a.example', 'k' => 0, 'f' => 60, 'l' => 120];
        $hour9 = CarbonImmutable::parse('2026-12-11T09:00:00Z')->timestamp;
        $hour10 = CarbonImmutable::parse('2026-12-11T10:00:00Z')->timestamp;

        foreach (['/api/v2/diagnostics/browse-log/batches', '/api/v2/diagnostics/browse/batches'] as $path) {
            $this->postJson($path, [...$this->browseBatch($hour9, [$row]), 'token' => 'wrong'])
                ->assertUnauthorized();
        }
        $this->postJson('/api/v2/diagnostics/browse-log/batches', $this->browseBatch($hour9, [$row]))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->postJson('/api/v2/diagnostics/browse/batches', $this->browseBatch($hour10, [$row]))
            ->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseCount('browse_facts', 2);
    }

    // ---- destlog -> dest ------------------------------------------------

    public function test_destlog_and_dest_paths_both_accept_with_same_auth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        $mapping = app(EntryMappingResolver::class)->register([
            'mapping_version' => 'entry-v1', 'entry_kind' => 'relay_machine',
            'machine_id' => $this->machine->id, 'group_key' => 'A',
            'alias_set' => ['node_ids' => [$this->node->id]],
            'effective_from' => '2026-12-01 09:00:00', 'effective_to' => null,
        ]);
        $issueFreeze = fn (string $ref): int => DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => $ref, 'entry_mapping_id' => $mapping->id,
            'entry_mapping_version' => 'entry-v1', 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'user_ids' => json_encode([123]),
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'reason' => 'investigation', 'issued_by' => 'admin', 'status' => 'pending',
            'created_at' => now('UTC')->toDateTimeString(), 'updated_at' => now('UTC')->toDateTimeString(),
        ]);
        $row = [
            'window_start_utc' => '2026-12-02T11:00:00Z', 'node_id' => $this->node->id,
            'user_id' => 123, 'agent_generation' => 7, 'dest_domain' => 'dest.example',
            'dest_ip' => '203.0.113.8', 'dest_port' => 443, 'fact_source' => 'requested_domain',
            'sessions' => 4, 'established' => 3, 'dial_fail' => 1, 'bytes_up' => 100,
            'bytes_down' => 200, 'evidence_quality' => 1, 'overflow' => false,
            'omitted_count' => 0, 'category' => '',
        ];
        $slicePayload = fn (int $commandId): array => [
            'machine_id' => $this->machine->id, 'token' => $this->token,
            'command_id' => $commandId, 'node_id' => $this->node->id, 'agent_generation' => 7,
            'entry_mapping_id' => $mapping->id,
            'window_start_utc' => '2026-12-02T11:00:00Z', 'window_end_utc' => '2026-12-02T12:00:00Z',
            'row_count' => 1, 'sha256' => DestlogHash::forRows([$row]), 'rows' => [$row],
        ];

        $oldId = $issueFreeze('r3-old');
        $newId = $issueFreeze('r3-new');

        // Positive pulls use header transport (proven by
        // AuthTransportTest); the query-string credential form is
        // not enshrined as a supported contract (F-TP-17-12).
        $destHeaders = ['X-Machine-Id' => (string) $this->machine->id, 'X-Machine-Token' => $this->token];
        foreach (['/api/v2/diagnostics/destlog/commands', '/api/v2/diagnostics/dest/commands'] as $path) {
            $this->getJson($path . '?machine_id=' . $this->machine->id . '&token=wrong')
                ->assertUnauthorized();
            $this->getJson($path, $destHeaders)
                ->assertOk()->assertJsonCount(2, 'commands');
        }

        // Write side must reject a wrong token on both prefixes (F-TP-17-13).
        foreach (['/api/v2/diagnostics/destlog/slices', '/api/v2/diagnostics/dest/slices'] as $slicePath) {
            $this->postJson($slicePath, [...$slicePayload($oldId), 'token' => 'wrong'])
                ->assertUnauthorized();
        }
        foreach (['/api/v2/diagnostics/destlog/commands/', '/api/v2/diagnostics/dest/commands/'] as $ackBase) {
            $this->postJson($ackBase . $oldId . '/ack', [
                'machine_id' => $this->machine->id, 'token' => 'wrong',
                'status' => 'uploaded', 'slice_id' => 1,
            ])->assertUnauthorized();
        }
        $this->assertDatabaseCount('log3_evidence_slices', 0);

        // Write side: slices + ack on the old prefix, slices + ack on the new.
        $oldSlice = $this->postJson('/api/v2/diagnostics/destlog/slices', $slicePayload($oldId))
            ->assertOk()->assertJsonPath('hash_ok', true)->json('slice_id');
        $this->postJson('/api/v2/diagnostics/destlog/commands/' . $oldId . '/ack', [
            'machine_id' => $this->machine->id, 'token' => $this->token,
            'status' => 'uploaded', 'slice_id' => $oldSlice,
        ])->assertOk()->assertJsonPath('status', 'uploaded');

        $newSlice = $this->postJson('/api/v2/diagnostics/dest/slices', $slicePayload($newId))
            ->assertOk()->assertJsonPath('hash_ok', true)->json('slice_id');
        $this->postJson('/api/v2/diagnostics/dest/commands/' . $newId . '/ack', [
            'machine_id' => $this->machine->id, 'token' => $this->token,
            'status' => 'uploaded', 'slice_id' => $newSlice,
        ])->assertOk()->assertJsonPath('status', 'uploaded');

        $this->assertDatabaseCount('log3_evidence_slices', 2);
    }
}
