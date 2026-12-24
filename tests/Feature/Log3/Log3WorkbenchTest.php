<?php

namespace Tests\Feature\Log3;

use App\Models\User;
use App\Services\Log3\EntryMappingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Log3WorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private object $mapping;
    private int $eventId;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        // F-TP-08-17: fixture credentials are generated per run; no
        // deterministic credential-shaped strings live in the repo.
        $this->admin = User::forceCreate([
            'uuid' => 'log3c-admin',
            'token' => 'fixture-' . bin2hex(random_bytes(16)),
            'email' => 'log3c-admin@example.test',
            'password' => 'fixture-' . bin2hex(random_bytes(16)),
            'is_admin' => 1,
        ]);
        Sanctum::actingAs($this->admin);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $this->admin->id],
        );
        $this->base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu/log3';

        $this->mapping = app(EntryMappingResolver::class)->register([
            'mapping_version' => 'c3-entry-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => 1,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [101]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
        $this->eventId = (int) DB::table('log3_signal_events')->insertGetId([
            'event_key' => str_repeat('a', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'c3-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S2',
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    public function test_permission_denied_without_gate_and_reason_is_required(): void
    {
        DB::table('v2_settings')->where('name', 'log3_investigation_admin_ids')->update(['value' => '']);
        $this->getJson($this->base . '/entry-mappings')->assertStatus(403);

        DB::table('v2_settings')->where('name', 'log3_investigation_admin_ids')
            ->update(['value' => (string) $this->admin->id]);
        $this->getJson($this->base . '/freeze/status')->assertStatus(422);
    }

    public function test_confirmed_cause_requires_external_evidence_and_enum_rejects_other_types(): void
    {
        $caseId = $this->openCase();
        DB::table('log3_signal_events')->insert([
            'event_key' => str_repeat('b', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'c3-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S5',
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
        $this->advanceCaseToAdjudication($caseId);
        $headers = ['X-Log3-Reason' => 'classification review'];
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'confirmed_cause',
            'external_evidence_ref' => '',
        ], $headers)->assertStatus(422);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'causation_by_guess',
        ], $headers)->assertStatus(422);
    }

    public function test_single_signal_user_level_attribution_is_rejected(): void
    {
        $caseId = $this->openCase();
        $this->addSignalEvent('S5', 'c3-entry-v2');
        $this->advanceCaseToAdjudication($caseId);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'behavioral_anomaly',
        ], ['X-Log3-Reason' => 'single signal check'])->assertStatus(422);
    }

    public function test_duplicate_case_open_returns_the_existing_case(): void
    {
        $first = $this->postJson($this->base . '/cases/open', [
            'event_id' => $this->eventId,
        ], ['X-Log3-Reason' => 'open investigation'])->assertCreated();
        $second = $this->postJson($this->base . '/cases/open', [
            'event_id' => $this->eventId,
        ], ['X-Log3-Reason' => 'retry investigation'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('log3_investigation_cases', 1);
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'adjudicate',
            'target_type' => 'investigation-case',
            'target_id' => (string) $first->json('data.id'),
            'reason' => 'retry investigation',
        ]);
    }

    public function test_closed_case_rejects_stale_transitions_and_adjudication(): void
    {
        $this->addSignalEvent('S5', 'c3-entry-v1');
        $caseId = $this->openCase();
        $this->advanceCaseToAdjudication($caseId);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'temporal_correlation',
        ], ['X-Log3-Reason' => 'record adjudication'])->assertOk();
        $this->postJson($this->base . '/cases/' . $caseId . '/state', [
            'state' => 'closed',
            'closed_reason' => 'finalized',
        ], ['X-Log3-Reason' => 'close case'])->assertOk();

        $before = DB::table('log3_investigation_cases')->where('id', $caseId)->first();
        $this->postJson($this->base . '/cases/' . $caseId . '/state', [
            'state' => 'evidence-gathering',
        ], ['X-Log3-Reason' => 'stale transition'])->assertStatus(422);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'external_block_evidence',
            'external_evidence_ref' => 'new-ref',
        ], ['X-Log3-Reason' => 'stale adjudication'])->assertStatus(422);

        $after = DB::table('log3_investigation_cases')->where('id', $caseId)->first();
        $this->assertSame($before->state, $after->state);
        $this->assertSame($before->conclusion, $after->conclusion);
        $this->assertSame($before->external_evidence_ref, $after->external_evidence_ref);
        $this->assertSame($before->rule_set_snapshot, $after->rule_set_snapshot);
    }

    public function test_rule_edit_creates_new_version_and_supersedes_the_old_one(): void
    {
        $created = $this->postJson($this->base . '/rules', [
            'name' => 'mail-risk',
            'match_type' => 'domain_suffix',
            'match_value' => '.example.test',
            'basis' => 'reviewed sample',
            'false_positive_notes' => 'shared mail',
        ], ['X-Log3-Reason' => 'create rule'])->assertStatus(201);
        $oldId = (int) $created->json('data.id');
        $this->postJson($this->base . '/rules/' . $oldId . '/update', [
            'match_type' => 'domain_suffix',
            'match_value' => '.new.example.test',
            'basis' => 'updated evidence',
            'false_positive_notes' => 'updated false-positive review',
        ], ['X-Log3-Reason' => 'edit rule'])->assertStatus(201);
        $this->assertDatabaseCount('log3_category_rule_versions', 2);
        $this->assertDatabaseHas('log3_category_rule_versions', ['id' => $oldId, 'rule_version' => 1, 'active' => false]);
        $this->assertDatabaseHas('log3_category_rule_versions', ['name' => 'mail-risk', 'rule_version' => 2, 'active' => true]);
        $this->assertSame(1, DB::table('log3_category_rule_versions')->where('name', 'mail-risk')->where('active', true)->count());
    }

    public function test_freeze_issue_from_workbench_api_and_audit_view_freeze_actions(): void
    {
        $reason = ['X-Log3-Reason' => 'workbench freeze'];
        $this->postJson($this->base . '/freeze', [
            'entry_mapping_id' => $this->mapping->id,
            'user_ids' => [42],
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => 'workbench freeze',
            'event_ref' => 'event-' . $this->eventId,
        ], $reason)->assertStatus(201);
        $this->assertDatabaseHas('log3_freeze_commands', ['event_ref' => 'event-' . $this->eventId, 'status' => 'pending']);
        $this->getJson($this->base . '/freeze/status', $reason)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'issued')
            ->assertJsonPath('data.0.pinned', false);
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'issue', 'reason' => 'workbench freeze']);
        $this->assertDatabaseHas('log3_access_audit', ['action' => 'view', 'target_type' => 'freeze-status']);
    }

    public function test_uploaded_freeze_status_survives_physical_slice_cleanup(): void
    {
        $sliceId = $this->createBoundSlice($this->eventId);
        DB::table('log3_evidence_slices')->where('id', $sliceId)->delete();

        $this->getJson($this->base . '/freeze/status', ['X-Log3-Reason' => 'verify cleaned slice'])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'uploaded_expired')
            ->assertJsonPath('data.0.slice_id', $sliceId);
    }

    public function test_adjudication_writes_audit_row(): void
    {
        DB::table('log3_signal_events')->insert([
            'event_key' => str_repeat('c', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'c3-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S5',
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
        $caseId = $this->openCase();
        $this->advanceCaseToAdjudication($caseId);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'temporal_correlation',
        ], ['X-Log3-Reason' => 'record adjudication'])->assertOk();
        $this->assertDatabaseHas('log3_investigation_cases', [
            'id' => $caseId,
            'conclusion' => 'temporal_correlation',
        ]);
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'adjudicate',
            'target_type' => 'investigation-case',
            'target_id' => (string) $caseId,
            'reason' => 'record adjudication',
        ]);
        $case = DB::table('log3_investigation_cases')->where('id', $caseId)->first();
        $this->assertSame([], json_decode((string) $case->rule_set_snapshot, true, 16, JSON_THROW_ON_ERROR));
    }

    public function test_l3_rejects_a_slice_bound_to_another_event(): void
    {
        $otherEventId = $this->addSignalEvent('S3', 'c3-entry-v1', '2026-12-02 11:00:00');
        $this->createBoundSlice($otherEventId);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'event-scoped evidence',
        ])->assertOk();

        $this->assertFalse($response->json('data.slice_available'));
        $this->assertSame('no_live_slice_bound_to_this_event', $response->json('data.reason'));
    }

    public function test_l3_requires_freeze_command_to_cover_event_subject(): void
    {
        $sliceId = $this->createBoundSlice($this->eventId);
        DB::table('log3_freeze_commands')->where('event_ref', 'event-' . $this->eventId)
            ->update(['user_ids' => json_encode([7])]);

        $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'subject-bound evidence',
        ])->assertOk()->assertJsonPath('data.slice_available', false);

        DB::table('log3_freeze_commands')->where('event_ref', 'event-' . $this->eventId)
            ->update(['user_ids' => json_encode([42])]);
        $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'subject-bound evidence',
        ])->assertOk()->assertJsonPath('data.slice_id', $sliceId);
    }

    public function test_l3_empty_slice_has_no_evidence_and_none_quality(): void
    {
        $sliceId = $this->createBoundSlice($this->eventId, false);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'empty evidence check',
        ])->assertOk();

        $this->assertSame($sliceId, $response->json('data.slice_id'));
        $this->assertFalse($response->json('data.evidence_present'));
        $this->assertSame('NONE', $response->json('data.evidence_quality'));
        $this->assertSame('not_reported', $response->json('data.coverage.agent_ring_coverage'));
        $this->assertArrayHasKey('panel_copy_expires_at', $response->json('data.coverage'));
    }

    public function test_l3_maps_destlog_quality_scale_for_bound_slice_rows(): void
    {
        $sliceId = $this->createBoundSlice($this->eventId, true, ['evidence_quality' => 1]);
        $headers = ['X-Log3-Reason' => 'destlog quality mapping'];

        $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', $headers)
            ->assertOk()
            ->assertJsonPath('data.slice_id', $sliceId)
            ->assertJsonPath('data.evidence_quality', 'HIGH');

        DB::table('log3_evidence_rows')->where('slice_id', $sliceId)->update(['evidence_quality' => 0]);

        $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', $headers)
            ->assertOk()
            ->assertJsonPath('data.slice_id', $sliceId)
            ->assertJsonPath('data.evidence_quality', 'LOW');
    }

    public function test_l3_uses_half_open_slice_window_boundaries(): void
    {
        $sliceId = $this->createBoundSlice($this->eventId);
        DB::table('log3_evidence_slices')->where('id', $sliceId)->update([
            'window_start_utc' => '2026-12-02 10:55:00',
            'window_end_utc' => '2026-12-02 11:00:00',
        ]);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'half-open window check',
        ])->assertOk();

        $this->assertFalse($response->json('data.slice_available'));

        // F-TP-08-19: the left side is closed — an event exactly at
        // the slice window_start is inside the window and the slice
        // must be available. (The seeded event sits at 11:00:00, the
        // start of the window set here.)
        DB::table('log3_evidence_slices')->where('id', $sliceId)->update([
            'window_start_utc' => '2026-12-02 11:00:00',
            'window_end_utc' => '2026-12-02 11:05:00',
        ]);
        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'half-open window check, left edge',
        ])->assertOk();

        $this->assertTrue($response->json('data.slice_available'));
        $this->assertSame($sliceId, $response->json('data.slice_id'));
    }

    public function test_domain_suffix_does_not_match_an_unrelated_label_suffix(): void
    {
        $this->createRule('example-domain', 'domain_suffix', '.example.com');
        $sliceId = $this->createBoundSlice($this->eventId, true, [
            'dest_domain' => 'notexample.com',
            'category' => 'fallback-category',
        ]);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'suffix boundary check',
        ])->assertOk();

        $this->assertSame($sliceId, $response->json('data.slice_id'));
        $this->assertSame(
            'fallback-category',
            $response->json('data.facts_by_source.requested_domain.0.resolved_category'),
        );
        $this->assertDatabaseHas('log3_category_rule_versions', ['name' => 'example-domain', 'match_value' => 'example.com']);
    }

    public function test_cidr_prefix_longer_than_address_family_is_rejected(): void
    {
        $this->postJson($this->base . '/rules', [
            'name' => 'invalid-cidr',
            'match_type' => 'ip_cidr',
            'match_value' => '192.0.2.0/33',
            'basis' => 'must reject overlong prefixes',
        ], ['X-Log3-Reason' => 'validate cidr'])->assertStatus(422);

        $this->assertDatabaseMissing('log3_category_rule_versions', ['name' => 'invalid-cidr']);
    }

    public function test_overlapping_rules_resolve_by_fixed_specificity_order(): void
    {
        $this->createRule('wide-domain', 'domain_suffix', 'example.test');
        $this->createRule('narrow-domain', 'domain_suffix', 'sub.example.test');
        $this->createRule('matching-ip', 'ip_cidr', '192.0.2.0/24');
        $this->createBoundSlice($this->eventId, true, [
            'dest_domain' => 'api.sub.example.test',
            'dest_ip' => '192.0.2.10',
        ]);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'rule precedence check',
        ])->assertOk();

        $this->assertSame(
            'narrow-domain',
            $response->json('data.facts_by_source.requested_domain.0.resolved_category'),
        );
    }

    public function test_adjudication_snapshots_every_active_rule_for_historical_resolution(): void
    {
        $ruleId = $this->createRule('snapshot-domain', 'domain_suffix', 'example.test');
        $this->createRule('snapshot-port', 'port', '443');
        $this->addSignalEvent('S5', 'c3-entry-v1');
        $caseId = $this->openCase();
        $this->advanceCaseToAdjudication($caseId);
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate', [
            'conclusion' => 'temporal_correlation',
        ], ['X-Log3-Reason' => 'snapshot rules'])->assertOk();

        $snapshot = json_decode(
            (string) DB::table('log3_investigation_cases')->where('id', $caseId)->value('rule_set_snapshot'),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
        $this->assertCount(2, $snapshot);
        $this->assertSame(
            ['id', 'name', 'rule_version', 'match_type', 'match_value'],
            array_keys($snapshot[0]),
        );
        $this->postJson($this->base . '/rules/' . $ruleId . '/update', [
            'match_type' => 'domain_suffix',
            'match_value' => 'elsewhere.test',
            'basis' => 'changed after case decision',
        ], ['X-Log3-Reason' => 'update after snapshot'])->assertCreated();
        $this->createBoundSlice($this->eventId, true, [
            'dest_domain' => 'api.example.test',
            'category' => 'fallback-category',
        ]);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'historical rule snapshot',
        ])->assertOk();

        $this->assertSame(
            'snapshot-domain',
            $response->json('data.facts_by_source.requested_domain.0.resolved_category'),
        );
    }

    public function test_malformed_stored_cidr_does_not_break_l3_resolution(): void
    {
        DB::table('log3_category_rule_versions')->insert([
            'name' => 'bad-stored-cidr',
            'match_type' => 'ip_cidr',
            'match_value' => '192.0.2.0/999',
            'rule_version' => 1,
            'basis' => 'legacy malformed value',
            'active' => true,
            'created_at' => now('UTC')->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]);
        $this->createBoundSlice($this->eventId, true, [
            'dest_domain' => null,
            'category' => 'fallback-category',
        ]);

        $response = $this->getJson($this->base . '/investigations/events/' . $this->eventId . '/l3', [
            'X-Log3-Reason' => 'malformed stored cidr',
        ])->assertOk();

        $this->assertSame(
            'fallback-category',
            $response->json('data.facts_by_source.requested_domain.0.resolved_category'),
        );
    }

    public function test_health_activity_includes_available_log3_patrol_data(): void
    {
        // F-TP-08-20: these two tables are hand-made because no
        // migration creates them in the test schema. Guard the
        // creation: the day a migration starts creating them for real,
        // this fixture must use the migrated tables instead of dying
        // on a duplicate-create (and the drop further down must be
        // revisited in the same change).
        if (!Schema::hasTable('server_machines')) {
            Schema::create('server_machines', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->dateTime('last_seen_at')->nullable();
                $table->boolean('is_active')->default(true);
            });
        }
        if (!Schema::hasTable('servers')) {
            Schema::create('servers', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('machine_id')->nullable();
            });
        }
        $machineId = DB::table('server_machines')->insertGetId([
            'last_seen_at' => now()->toDateTimeString(),
            'is_active' => true,
        ]);
        DB::table('servers')->insert(['machine_id' => $machineId]);

        DB::table('log_forensic_windows')->insert([
            'node_id' => 101,
            'agent_generation' => 1,
            'window_start_utc' => now('UTC')->subHour()->toDateTimeString(),
            'window_end_utc' => now('UTC')->toDateTimeString(),
            'machine_id' => $machineId,
            'header_digest' => str_repeat('a', 64),
            'declared_shard_total' => 2,
            'received_shard_count' => 1,
            'applied_shard_count' => 1,
            'coverage_ratio' => 0.5,
            'coverage_state' => 'measured',
            'observed_connections' => 4,
            'dropped_total' => 0,
            'sketch_overflow_users' => 0,
            'mapping_confidence' => 'VERIFIED_DIRECT',
        ]);
        DB::table('log3_evidence_slices')->insert([
            'command_id' => 701,
            'machine_id' => $machineId,
            'node_id' => 101,
            'agent_generation' => 1,
            'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'c3-entry-v1',
            'window_start_utc' => now('UTC')->subHour()->toDateTimeString(),
            'window_end_utc' => now('UTC')->toDateTimeString(),
            'row_count' => 3,
            'sha256' => str_repeat('b', 64),
            'freeze_reason' => 'patrol test',
            'operator' => 'admin',
            'received_at' => now('UTC')->toDateTimeString(),
            'expires_at' => now('UTC')->addDay()->toDateTimeString(),
        ]);
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'system',
            'action' => 'cleanup',
            'target_type' => 'evidence-slice',
            'target_id' => '701',
            'scope' => json_encode(['failure' => true]),
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
        Schema::drop('server_machines');

        $response = $this->getJson(route('suzu.health.activity', absolute: false));
        $response
            ->assertOk()
            ->assertJsonPath('data.log3.forensic_coverage_shortfalls.0.node_id', 101)
            ->assertJsonPath('data.log3.forensic_coverage_shortfalls_status', 'ok')
            ->assertJsonPath('data.log3.ring_coverage_status', 'not_reported')
            ->assertJsonPath('data.log3.slice_expiry_outcomes.0.action', 'cleanup')
            ->assertJsonPath('data.log3.slice_expiry_outcomes_status', 'ok')
            ->assertJsonPath('data.log3.slices.0.node_id', 101)
            ->assertJsonPath('data.log3.slices_status', 'ok')
            ->assertJsonPath('data.log3.anomalies.0.kind', 'forensic_coverage_shortfall')
            ->assertJsonPath('data.log3.anomalies_status', 'ok')
            ->assertJsonPath('data.log3.heartbeat_coverage_metadata_status', 'unknown');
        $this->assertNotEmpty($response->json('data.log3.anomalies'));
    }

    public function test_snapshot_migration_refuses_data_loss_then_allows_empty_rollback_and_reapply(): void
    {
        $defaultConnection = config('database.default');
        config([
            'database.connections.log3_snapshot_test' => array_merge(
                config('database.connections.sqlite'),
                ['database' => ':memory:'],
            ),
            'database.default' => 'log3_snapshot_test',
        ]);
        DB::purge('log3_snapshot_test');

        try {
            Schema::create('log3_investigation_cases', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('rule_version', 191)->nullable();
                $table->json('rule_set_snapshot')->nullable();
            });
            DB::table('log3_investigation_cases')->insert([
                'rule_version' => 'snapshot-rule-v1',
                'rule_set_snapshot' => json_encode([['id' => 1]]),
            ]);

            $migration = require database_path('migrations/2026_12_02_000005_add_log3_case_rule_snapshot.php');
            try {
                $migration->down();
                $this->fail('Expected snapshot rollback refusal.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('snapshot history exists', $exception->getMessage());
            }

            DB::table('log3_investigation_cases')->update(['rule_set_snapshot' => null]);
            $migration->down();
            $this->assertFalse(Schema::hasColumn('log3_investigation_cases', 'rule_set_snapshot'));
            $migration->up();
            $this->assertTrue(Schema::hasColumn('log3_investigation_cases', 'rule_set_snapshot'));
        } finally {
            config(['database.default' => $defaultConnection]);
            DB::purge('log3_snapshot_test');
        }
    }

    private function openCase(): int
    {
        $response = $this->postJson($this->base . '/cases/open', [
            'event_id' => $this->eventId,
        ], ['X-Log3-Reason' => 'open investigation']);
        $response->assertStatus(201);
        return (int) $response->json('data.id');
    }

    private int $eventKeySeq = 0;

    private function addSignalEvent(string $signalKind, string $mappingVersion, string $windowStart = '2026-12-02 11:00:00'): int
    {
        // F-TP-08-21: the event key is a deterministic function of the
        // event's own coordinates plus a per-test sequence number —
        // unique across calls, but replayable: the same test always
        // produces the same keys. (Previously a random_int suffix made
        // fixture data non-reproducible.)
        return (int) DB::table('log3_signal_events')->insertGetId([
            'event_key' => hash('sha256', $signalKind . $mappingVersion . $windowStart . '#' . $this->eventKeySeq++),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => $mappingVersion,
            'window_start_utc' => $windowStart,
            'signal_kind' => $signalKind,
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function createRule(string $name, string $matchType, string $matchValue): int
    {
        $response = $this->postJson($this->base . '/rules', [
            'name' => $name,
            'match_type' => $matchType,
            'match_value' => $matchValue,
            'basis' => 'test rule',
        ], ['X-Log3-Reason' => 'create test rule'])->assertCreated();

        return (int) $response->json('data.id');
    }

    private function createBoundSlice(int $eventId, bool $withRow = false, array $rowOverrides = []): int
    {
        $commandId = DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => 'event-' . $eventId,
            'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'c3-entry-v1',
            'machine_id' => 1,
            'node_id' => 101,
            'user_ids' => json_encode([42]),
            'window_start_utc' => '2026-12-02 11:00:00',
            'window_end_utc' => '2026-12-02 11:05:00',
            'reason' => 'test evidence',
            'issued_by' => 'admin',
            'status' => 'uploaded',
            'created_at' => now('UTC')->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]);
        $sliceId = DB::table('log3_evidence_slices')->insertGetId([
            'command_id' => $commandId,
            'machine_id' => 1,
            'node_id' => 101,
            'agent_generation' => 1,
            'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'c3-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'window_end_utc' => '2026-12-02 11:05:00',
            'row_count' => $withRow ? 1 : 0,
            'sha256' => str_repeat('d', 64),
            'freeze_reason' => 'test evidence',
            'operator' => 'test',
            'received_at' => now('UTC')->toDateTimeString(),
            'expires_at' => now('UTC')->addDay()->toDateTimeString(),
        ]);
        DB::table('log3_freeze_commands')->where('id', $commandId)->update(['slice_id' => $sliceId]);
        if ($withRow) {
            DB::table('log3_evidence_rows')->insert(array_merge([
                'slice_id' => $sliceId,
                'window_start_utc' => '2026-12-02 11:00:00',
                'node_id' => 101,
                'user_id' => 42,
                'agent_generation' => 1,
                'dest_domain' => 'api.example.test',
                'dest_ip' => '192.0.2.10',
                'dest_port' => 443,
                'fact_source' => 'requested_domain',
                'sessions' => 1,
                'established' => 1,
                'dial_fail' => 0,
                'bytes_up' => 10,
                'bytes_down' => 20,
                'evidence_quality' => 3,
                'overflow' => false,
                'omitted_count' => 0,
                'category' => '',
            ], $rowOverrides));
        }

        return (int) $sliceId;
    }

    private function advanceCaseToAdjudication(int $caseId): void
    {
        $headers = ['X-Log3-Reason' => 'case state review'];
        $this->postJson($this->base . '/cases/' . $caseId . '/state', [
            'state' => 'evidence-gathering',
        ], $headers)->assertOk();
        $this->postJson($this->base . '/cases/' . $caseId . '/state', [
            'state' => 'adjudication',
        ], $headers)->assertOk();
    }
}
