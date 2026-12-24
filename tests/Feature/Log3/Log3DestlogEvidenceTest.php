<?php

namespace Tests\Feature\Log3;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Log3\DestlogHash;
use App\Services\Log3\EntryMappingResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Events\QueryExecuted;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Log3DestlogEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private ServerMachine $machine;
    private Server $node;
    private object $mapping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        // F-TP-08-07: fixture credentials are generated per run; no
        // deterministic credential-shaped strings live in the repo.
        $this->machine = ServerMachine::query()->create([
            'name' => 'LOG3 fixture', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true,
        ]);
        $this->node = Server::query()->create([
            'name' => 'LOG3 node', 'type' => 'vless', 'host' => 'log3.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1,
            'enabled' => true, 'rate' => 1,
        ]);
        $this->node->forceFill(['machine_id' => $this->machine->id])->save();
        $this->mapping = app(EntryMappingResolver::class)->register([
            'mapping_version' => 'entry-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => $this->machine->id,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [$this->node->id]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
    }

    public function test_poll_is_machine_scoped_and_ingest_hash_and_ack_work(): void
    {
        $commandId = $this->issueFreeze('investigation-1');
        $other = ServerMachine::query()->create(['name' => 'other', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true]);
        DB::table('log3_freeze_commands')->insert([
            'event_ref' => 'investigation-other', 'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'entry-v1', 'machine_id' => $other->id, 'node_id' => 999,
            'user_ids' => json_encode([42]), 'window_start_utc' => '2026-12-02 11:00:00',
            'window_end_utc' => '2026-12-02 12:00:00', 'reason' => 'other', 'issued_by' => '1',
            'status' => 'pending', 'created_at' => now('UTC')->toDateTimeString(), 'updated_at' => now('UTC')->toDateTimeString(),
        ]);

        $response = $this->getJson('/api/v2/diagnostics/destlog/commands?machine_id=' . $this->machine->id
            . '&token=' . $this->machine->token);
        $response->assertOk()->assertJsonCount(1, 'commands');
        $this->assertSame($commandId, $response->json('commands.0.command_id'));
        $this->assertSame($this->node->id, $response->json('commands.0.node_id'));

        $row = $this->row('<tag>&example.test');
        $hash = DestlogHash::forRows([$row]);
        $payload = $this->slicePayload($commandId, [$row], $hash);
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJsonPath('hash_ok', true)
            ->assertJsonPath('existing_slice', false)
            ->assertJsonStructure(['slice_id', 'received_rows', 'hash_ok', 'existing_slice']);
        $this->assertDatabaseCount('log3_evidence_rows', 1);
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'ingest', 'actor_type' => 'agent']);

        $sliceId = DB::table('log3_evidence_slices')->value('id');
        $differentRow = $this->row('different-replay.example');
        $this->postJson('/api/v2/diagnostics/destlog/slices', $this->slicePayload($commandId, [$differentRow], $hash))
            ->assertOk()
            ->assertJson([
                'slice_id' => $sliceId,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => true,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 1);
        $this->assertDatabaseCount('log3_evidence_rows', 1);

        $this->postJson('/api/v2/diagnostics/destlog/commands/' . $commandId . '/ack', [
            'machine_id' => $this->machine->id, 'token' => $this->machine->token,
            'status' => 'uploaded', 'slice_id' => $sliceId,
        ])->assertOk()->assertJsonPath('status', 'uploaded');
        $this->assertDatabaseHas('log3_freeze_commands', ['id' => $commandId, 'status' => 'uploaded']);
    }

    public function test_machine_token_rejection_covers_poll_slices_and_ack(): void
    {
        $commandId = $this->issueFreeze('token-rejection');
        $other = ServerMachine::query()->create(['name' => 'other', 'token' => 'other-token', 'is_active' => true]);
        $row = $this->row('token-rejection.example');
        $validPayload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));

        // Poll: a wrong token, another machine's token, and a missing token
        // are all refused before any pending-command data is disclosed.
        $pollBase = '/api/v2/diagnostics/destlog/commands?machine_id=' . $this->machine->id;
        foreach (['&token=wrong-token', '&token=' . $other->token, ''] as $suffix) {
            $response = $this->getJson($pollBase . $suffix);
            $response->assertUnauthorized();
            $this->assertArrayNotHasKey('commands', $response->json());
            $this->assertStringNotContainsString('token-rejection', (string) $response->getContent());
        }

        // Slices: a wrong or missing token persists nothing and audits nothing.
        $wrongTokenPayload = $validPayload;
        $wrongTokenPayload['token'] = 'wrong-token';
        $this->postJson('/api/v2/diagnostics/destlog/slices', $wrongTokenPayload)->assertUnauthorized();
        $missingTokenPayload = $validPayload;
        unset($missingTokenPayload['token']);
        $this->postJson('/api/v2/diagnostics/destlog/slices', $missingTokenPayload)->assertUnauthorized();
        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
        $this->assertDatabaseCount('log3_access_audit', 0);

        // Ack: a wrong or missing token leaves the command pending and unaudited.
        $sliceId = $this->uploadSlice($commandId, 'token-rejection.example');
        $ackUrl = '/api/v2/diagnostics/destlog/commands/' . $commandId . '/ack';
        $this->postJson($ackUrl, [
            'machine_id' => $this->machine->id, 'token' => 'wrong-token',
            'status' => 'uploaded', 'slice_id' => $sliceId,
        ])->assertUnauthorized();
        $this->postJson($ackUrl, [
            'machine_id' => $this->machine->id,
            'status' => 'uploaded', 'slice_id' => $sliceId,
        ])->assertUnauthorized();
        $this->assertDatabaseHas('log3_freeze_commands', ['id' => $commandId, 'status' => 'pending']);
        $this->assertSame(0, DB::table('log3_access_audit')->where('action', 'ack')->count());

        // Control: the valid token still acks, proving the refusals above are
        // token decisions rather than a broken route.
        $this->ack($commandId, ['status' => 'uploaded', 'slice_id' => $sliceId])
            ->assertOk()->assertJsonPath('status', 'uploaded');
    }

    public function test_hash_and_row_count_mismatch_persist_nothing(): void
    {
        $commandId = $this->issueFreeze('negative');
        $row = $this->row('negative.example');
        $payload = $this->slicePayload($commandId, [$row], str_repeat('0', 64));
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);

        $hash = DestlogHash::forRows([$row]);
        $payload = $this->slicePayload($commandId, [$row], $hash);
        $payload['row_count'] = 2;
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 0);
    }

    public function test_go_html_escaping_is_included_in_hash(): void
    {
        $row = $this->row('<tag>&example.test');
        $hash = DestlogHash::forRows([$row]);
        $this->assertSame(64, strlen($hash));
        $canonical = sprintf(
            '[{"window_start_utc":"2026-12-02T11:00:00Z","node_id":%d,"user_id":123,"agent_generation":7,"dest_domain":"\\u003ctag\\u003e\\u0026example.test","dest_ip":"203.0.113.8","dest_port":443,"fact_source":"requested_domain","sessions":4,"established":3,"dial_fail":1,"bytes_up":100,"bytes_down":200,"evidence_quality":1,"overflow":false,"omitted_count":0,"category":""}]',
            $this->node->id,
        );
        $this->assertSame(hash('sha256', $canonical), $hash);
    }

    public function test_numeric_entry_mapping_version_is_canonicalized_as_a_json_integer(): void
    {
        $row = $this->row('version.example');
        $row['entry_mapping_version'] = 7;

        $canonical = sprintf(
            '[{"window_start_utc":"2026-12-02T11:00:00Z","node_id":%d,"user_id":123,"agent_generation":7,"entry_mapping_version":7,"dest_domain":"version.example","dest_ip":"203.0.113.8","dest_port":443,"fact_source":"requested_domain","sessions":4,"established":3,"dial_fail":1,"bytes_up":100,"bytes_down":200,"evidence_quality":1,"overflow":false,"omitted_count":0,"category":""}]',
            $this->node->id,
        );

        // F-TP-08-09: the hash comparison below is the real oracle (the
        // canonical string is an independent literal in this test); a
        // contains-assertion against that same literal was self-proving
        // and has been removed.
        $this->assertSame(hash('sha256', $canonical), DestlogHash::forRows([$row]));
    }

    public function test_empty_slice_ingest_succeeds_and_duplicate_returns_the_existing_slice(): void
    {
        $commandId = $this->issueFreeze('empty-and-duplicate');
        $emptyHash = hash('sha256', '[]');
        $emptyPayload = $this->slicePayload($commandId, [], $emptyHash);
        $first = $this->postJson('/api/v2/diagnostics/destlog/slices', $emptyPayload)
            ->assertOk()
            ->assertJson(['received_rows' => 0, 'hash_ok' => true, 'existing_slice' => false]);
        $sliceId = $first->json('slice_id');

        $this->postJson('/api/v2/diagnostics/destlog/slices', $emptyPayload)
            ->assertOk()
            ->assertJson([
                'slice_id' => $sliceId,
                'received_rows' => 0,
                'hash_ok' => true,
                'existing_slice' => true,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 1);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    public function test_upload_row_validation_and_command_scope_reject_without_persisting(): void
    {
        $commandId = $this->issueFreeze('invalid-rows');
        $valid = $this->row('valid.example');

        $foreignNode = $valid;
        $foreignNode['node_id'] = $this->node->id + 1;
        $this->assertRejectedRow($commandId, $foreignNode);

        $outsideWindow = $valid;
        $outsideWindow['window_start_utc'] = '2026-12-02T12:00:00Z';
        $this->assertRejectedRow($commandId, $outsideWindow);

        $missingField = $valid;
        unset($missingField['sessions']);
        $this->assertRejectedRow($commandId, $missingField);

        $invalidSource = $valid;
        $invalidSource['fact_source'] = 'unknown_source';
        $this->assertRejectedRow($commandId, $invalidSource);

        $outsideUsers = $valid;
        $outsideUsers['user_id'] = 999;
        $this->assertRejectedRow($commandId, $outsideUsers);

        $generationMismatch = $valid;
        $generationMismatch['agent_generation'] = 8;
        $this->assertRejectedRow($commandId, $generationMismatch);

        $invalidVersion = $valid;
        $invalidVersion['entry_mapping_version'] = 'entry-v1';
        $this->assertRejectedRow($commandId, $invalidVersion);

        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);

        // F-TP-08-10: every rejected row above differs from the valid
        // row in exactly one aspect, and all seven share one generic
        // failure response, so the rejections alone cannot show which
        // validator caught which row. Repair control: for each case,
        // the same row with only that one aspect restored (i.e. the
        // valid row) is accepted under a fresh command — proving each
        // rejection is attributable to the single mutated aspect and
        // not to a neighbouring validator catching it on the way past.
        foreach (['foreign-node', 'outside-window', 'missing-field', 'invalid-source',
                     'outside-users', 'generation-mismatch', 'invalid-version'] as $case) {
            $controlId = $this->issueFreeze('repair-control-' . $case);
            $this->postJson('/api/v2/diagnostics/destlog/slices',
                $this->slicePayload($controlId, [$valid], DestlogHash::forRows([$valid])))
                ->assertOk()
                ->assertJsonPath('hash_ok', true)
                ->assertJsonPath('existing_slice', false);
        }
        $this->assertDatabaseCount('log3_evidence_slices', 7);
        $this->assertDatabaseCount('log3_evidence_rows', 7);
    }

    public function test_payload_window_and_command_node_mapping_mismatches_reject_without_persisting(): void
    {
        $commandId = $this->issueFreeze('payload-window-mismatch');
        $row = $this->row('window-mismatch.example');
        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));
        $payload['window_start_utc'] = '2026-12-02T10:00:00Z';
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);

        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));
        $payload['window_start_utc'] = 'not-a-timestamp';
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);

        $invalidTimestampRow = $row;
        $invalidTimestampRow['window_start_utc'] = 'tomorrow';
        $this->assertRejectedRow($commandId, $invalidTimestampRow);

        $commandId = $this->issueFreeze('node-mapping-mismatch');
        DB::table('log3_entry_mappings')->where('id', $this->mapping->id)->update([
            'alias_set' => json_encode(['node_ids' => []], JSON_THROW_ON_ERROR),
        ]);
        DB::table('log3_freeze_commands')->where('id', $commandId)->update(['node_id' => $this->node->id + 1]);
        $row['node_id'] = $this->node->id + 1;
        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));
        $payload['node_id'] = $this->node->id + 1;
        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);

        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    public function test_mapping_machine_mismatch_rejects_even_when_alias_contains_command_node(): void
    {
        $commandId = $this->issueFreeze('machine-mapping-mismatch');
        $otherMachine = ServerMachine::query()->create([
            'name' => 'mapping machine mismatch', 'token' => 'fixture-' . bin2hex(random_bytes(16)), 'is_active' => true,
        ]);
        DB::table('log3_entry_mappings')->where('id', $this->mapping->id)->update([
            'machine_id' => $otherMachine->id,
        ]);
        $row = $this->row('machine-mismatch.example');
        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));

        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    public function test_out_of_range_integer_is_rejected_with_standard_ingest_failure(): void
    {
        $commandId = $this->issueFreeze('integer-overflow');
        $row = $this->row('overflow.example');
        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));
        $payload['agent_generation'] = 2147483648;

        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    public function test_negative_agent_generation_is_rejected_with_standard_ingest_failure(): void
    {
        $commandId = $this->issueFreeze('negative-agent-generation');
        $row = $this->row('negative-generation.example');
        $payload = $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row]));
        $payload['agent_generation'] = -1;

        $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()
            ->assertJson([
                'slice_id' => null,
                'received_rows' => 1,
                'hash_ok' => false,
                'existing_slice' => false,
            ]);
        $this->assertDatabaseCount('log3_evidence_slices', 0);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    public function test_evidence_schema_has_unique_command_and_integer_quality(): void
    {
        $indexes = Schema::getIndexes('log3_evidence_slices');
        $hasUniqueCommandId = collect($indexes)->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['command_id'],
        );

        $this->assertTrue($hasUniqueCommandId);
        $this->assertSame('integer', Schema::getColumnType('log3_evidence_rows', 'evidence_quality'));
    }

    public function test_ack_state_machine_rejects_invalid_transitions_and_slice_ownership(): void
    {
        $firstCommandId = $this->issueFreeze('ack-first');
        $secondCommandId = $this->issueFreeze('ack-second');
        $firstSlice = $this->uploadSlice($firstCommandId, 'ack-first.example');
        $secondSlice = $this->uploadSlice($secondCommandId, 'ack-second.example');

        $this->ack($firstCommandId, ['status' => 'uploaded'])->assertStatus(422);
        $this->ack($firstCommandId, ['status' => 'uploaded', 'slice_id' => $secondSlice])->assertStatus(422);
        $this->ack($firstCommandId, ['status' => 'failed'])->assertStatus(409);
        $this->ack($firstCommandId, ['status' => 'uploaded', 'slice_id' => $firstSlice])->assertOk();
        $this->ack($firstCommandId, ['status' => 'failed'])->assertStatus(409);

        $this->ack($secondCommandId, ['status' => 'failed', 'slice_id' => null])->assertStatus(409);
        $this->ack($secondCommandId, ['status' => 'failed'])->assertStatus(409);
        $this->assertSame(1, DB::table('log3_access_audit')->where('action', 'ack')->count());
    }

    public function test_issue_view_extend_delete_and_cleanup_audits_lifecycle(): void
    {
        $admin = User::forceCreate([
            'uuid' => 'log3-admin-uuid',
            'token' => 'fixture-' . bin2hex(random_bytes(16)),
            'email' => 'admin-log3@example.test', 'password' => 'fixture-' . bin2hex(random_bytes(16)), 'is_admin' => 1,
        ]);
        Sanctum::actingAs($admin);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $admin->id],
        );
        $base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu/log3';

        $this->postJson($base . '/freeze', [
            'entry_mapping_id' => $this->mapping->id, 'user_ids' => [123],
            'window_start_utc' => '2026-12-02T11:00:00Z', 'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => '', 'event_ref' => 'empty-reason',
        ])->assertStatus(422);
        $this->assertDatabaseCount('log3_freeze_commands', 0);

        $commandId = $this->issueFreezeAsAdmin($base);
        $row = $this->row('view.example');
        $hash = DestlogHash::forRows([$row]);
        $payload = $this->slicePayload($commandId, [$row], $hash);
        $sliceId = $this->postJson('/api/v2/diagnostics/destlog/slices', $payload)
            ->assertOk()->json('slice_id');

        $this->getJson($base . '/slices/' . $sliceId)->assertStatus(422);
        $this->withHeader('X-Log3-Reason', 'operator review')
            ->getJson($base . '/slices/' . $sliceId)
            ->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonStructure(['data' => ['slice', 'rows']]);
        $this->postJson($base . '/slices/' . $sliceId . '/extend', [
            'extension_hours' => 73, 'necessity_reason' => 'too much',
        ])->assertStatus(422);
        $this->postJson($base . '/slices/' . $sliceId . '/extend', [
            'extension_hours' => 48, 'necessity_reason' => 'investigation underway',
        ])->assertOk();
        $this->postJson($base . '/slices/' . $sliceId . '/extend', [
            'extension_hours' => 24, 'necessity_reason' => 'would shorten current expiry',
        ])->assertStatus(422);
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'extend']);

        $this->withHeader('X-Log3-Reason', 'done')
            ->deleteJson($base . '/slices/' . $sliceId)
            ->assertOk();
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'delete']);
        $this->assertDatabaseMissing('log3_evidence_rows', ['slice_id' => $sliceId]);
        $attempt = ['admin_id' => $admin->id, 'method' => 'DELETE', 'uri' => $base . '/slices/' . $sliceId];
        $this->assertDatabaseHas('v2_admin_audit_log', $attempt + ['response_status' => 200]);
        $this->deleteJson($attempt['uri'])->assertNotFound();
        $this->assertDatabaseHas('v2_admin_audit_log', $attempt + ['response_status' => 404]);
        $this->assertSame(1, DB::table('log3_access_audit')->where('action', 'delete')->count());
        $this->postJson($base . '/slices/' . $sliceId . '/extend', [
            'extension_hours' => 24, 'necessity_reason' => 'cannot resurrect',
        ])->assertNotFound();

        $expiredCommandId = $this->issueFreeze('expired-lifecycle');
        $expiredSliceId = DB::table('log3_evidence_slices')->insertGetId([
            'command_id' => $expiredCommandId, 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id, 'entry_mapping_version' => 'entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'row_count' => 0, 'sha256' => hash('sha256', '[]'), 'freeze_reason' => 'expired',
            'operator' => '1', 'received_at' => '2026-12-02 10:00:00',
            'expires_at' => '2026-12-02 12:00:00', 'deleted_at' => null,
        ]);
        $viewAuditCount = DB::table('log3_access_audit')->where('action', 'view')->count();
        $extendAuditCount = DB::table('log3_access_audit')->where('action', 'extend')->count();
        $this->withHeader('X-Log3-Reason', 'expired review')
            ->getJson($base . '/slices/' . $expiredSliceId)
            ->assertNotFound();
        $this->postJson($base . '/slices/' . $expiredSliceId . '/extend', [
            'extension_hours' => 24, 'necessity_reason' => 'cannot resurrect',
        ])->assertNotFound();
        $this->assertSame($viewAuditCount, DB::table('log3_access_audit')->where('action', 'view')->count());
        $this->assertSame($extendAuditCount, DB::table('log3_access_audit')->where('action', 'extend')->count());

        DB::table('log3_evidence_slices')->insert([
            'id' => 9001, 'command_id' => 9001, 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id, 'entry_mapping_version' => 'entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'row_count' => 1, 'sha256' => str_repeat('a', 64), 'freeze_reason' => 'cleanup',
            'operator' => '1', 'received_at' => '2026-12-02 10:00:00',
            'expires_at' => '2026-12-02 11:59:59', 'deleted_at' => null,
        ]);
        DB::table('log3_evidence_rows')->insert($this->storedRow(9001, 'expired.example'));
        DB::table('log3_evidence_slices')->insert([
            'id' => 9002, 'command_id' => 9002, 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id, 'entry_mapping_version' => 'entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'row_count' => 1, 'sha256' => str_repeat('b', 64), 'freeze_reason' => 'cleanup',
            'operator' => '1', 'received_at' => '2026-12-02 12:00:00',
            'expires_at' => '2026-12-03 12:00:00', 'deleted_at' => null,
        ]);
        DB::table('log3_evidence_rows')->insert($this->storedRow(9002, 'unexpired.example'));

        DB::table('log3_evidence_slices')->insert([
            'id' => 9003, 'command_id' => 9003, 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id, 'entry_mapping_version' => 'entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'row_count' => 1, 'sha256' => str_repeat('c', 64), 'freeze_reason' => 'cleanup',
            'operator' => '1', 'received_at' => '2026-12-02 10:00:00',
            'expires_at' => '2026-12-02 11:59:59', 'deleted_at' => null,
        ]);
        DB::table('log3_evidence_rows')->insert($this->storedRow(9003, 'extended.example'));

        // F-TP-08-11: the interleave fires on the cleanup's first
        // touch of the slices table, whatever statement shape that
        // touch takes. The previous trigger matched one specific
        // SELECT ... expires_at query shape, so a legitimate cleanup
        // refactor (different select list, chunked cursor) would have
        // silently disarmed the race fixture and failed this test for
        // a non-behavioural reason.
        $expiryWasExtended = false;
        DB::listen(function (QueryExecuted $query) use (&$expiryWasExtended): void {
            if (!$expiryWasExtended && str_contains(strtolower($query->sql), 'log3_evidence_slices')) {
                $expiryWasExtended = true;
                DB::table('log3_evidence_slices')->where('id', 9003)->update([
                    'expires_at' => '2026-12-05 12:00:00',
                ]);
            }
        });
        Artisan::call('log3:cleanup');
        $this->assertTrue($expiryWasExtended, 'test extended the selected slice before its delete transaction');
        $this->assertDatabaseMissing('log3_evidence_slices', ['id' => 9001]);
        $this->assertDatabaseMissing('log3_evidence_rows', ['slice_id' => 9001]);
        $this->assertDatabaseHas('log3_evidence_slices', ['id' => 9002]);
        $this->assertDatabaseHas('log3_evidence_rows', ['slice_id' => 9002]);
        $this->assertDatabaseHas('log3_evidence_slices', ['id' => 9003]);
        $this->assertDatabaseHas('log3_evidence_rows', ['slice_id' => 9003]);
        $this->assertDatabaseMissing('log3_access_audit', ['action' => 'cleanup', 'target_id' => '9003']);
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'cleanup', 'actor_type' => 'system']);
    }

    private function issueFreeze(string $eventRef): int
    {
        return DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => $eventRef, 'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'entry-v1', 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'user_ids' => json_encode([123]),
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'reason' => 'investigation', 'issued_by' => 'admin', 'status' => 'pending',
            'created_at' => now('UTC')->toDateTimeString(), 'updated_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function issueFreezeAsAdmin(string $base): int
    {
        $response = $this->postJson($base . '/freeze', [
            'entry_mapping_id' => $this->mapping->id, 'user_ids' => [123],
            'window_start_utc' => '2026-12-02T11:00:00Z', 'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => 'investigation', 'event_ref' => 'admin-investigation',
        ], ['X-Log3-Reason' => 'investigation']);
        $response->assertStatus(201);
        return (int) $response->json('data.command_id');
    }

    private function row(string $domain): array
    {
        return [
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'node_id' => $this->node->id,
            'user_id' => 123,
            'agent_generation' => 7,
            'dest_domain' => $domain,
            'dest_ip' => '203.0.113.8',
            'dest_port' => 443,
            'fact_source' => 'requested_domain',
            'sessions' => 4,
            'established' => 3,
            'dial_fail' => 1,
            'bytes_up' => 100,
            'bytes_down' => 200,
            'evidence_quality' => 1,
            'overflow' => false,
            'omitted_count' => 0,
            'category' => '',
        ];
    }

    private function slicePayload(int $commandId, array $rows, string $hash): array
    {
        return [
            'machine_id' => $this->machine->id,
            'token' => $this->machine->token,
            'command_id' => $commandId,
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id,
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'row_count' => count($rows),
            'sha256' => $hash,
            'rows' => $rows,
        ];
    }

    private function storedRow(int $sliceId, string $domain): array
    {
        $row = $this->row($domain);
        return array_merge($row, [
            'slice_id' => $sliceId,
            'window_start_utc' => '2026-12-02 11:00:00',
        ]);
    }

    private function assertRejectedRow(int $commandId, array $row): void
    {
        $response = $this->postJson('/api/v2/diagnostics/destlog/slices',
            $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row])));
        $response->assertOk()->assertJson([
            'slice_id' => null,
            'received_rows' => 1,
            'hash_ok' => false,
            'existing_slice' => false,
        ]);
    }

    private function uploadSlice(int $commandId, string $domain): int
    {
        $row = $this->row($domain);

        return (int) $this->postJson('/api/v2/diagnostics/destlog/slices',
            $this->slicePayload($commandId, [$row], DestlogHash::forRows([$row])))
            ->assertOk()
            ->json('slice_id');
    }

    private function ack(int $commandId, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v2/diagnostics/destlog/commands/' . $commandId . '/ack', [
            'machine_id' => $this->machine->id,
            'token' => $this->machine->token,
            ...$payload,
        ]);
    }
}
