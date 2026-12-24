<?php

namespace Tests\Feature\Log3;

use App\Http\Controllers\V2\Admin\Log3WorkbenchController;
use App\Models\User;
use App\Services\Log3\EntryMappingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * R2-P3-049 (P-06 singles): Log3Investigation 19/20/21/22 and
 * Log3Workbench 23/24/25/26/27/28.
 */
class R2P3049Log3FixTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private object $mapping;
    private int $eventId;
    private string $base;
    private array $reason = ['X-Log3-Reason' => 'r2p3049 check'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::forceCreate([
            'uuid' => 'r2p3049-log3-admin',
            'token' => 'r2p3049-log3-admin-token',
            'email' => 'r2p3049-log3-admin@example.test',
            'password' => 'x',
            'is_admin' => 1,
        ]);
        Sanctum::actingAs($this->admin);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $this->admin->id],
        );
        $this->base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu/log3';
        config(['cache.default' => 'array']);

        $this->mapping = app(EntryMappingResolver::class)->register([
            'mapping_version' => 'r3049-entry-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => 1,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [101]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
        $this->eventId = (int) DB::table('log3_signal_events')->insertGetId([
            'event_key' => str_repeat('c', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'r3049-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S2',
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
        // Second signal kind for the same subject so user-level
        // adjudication is allowed (mirrors Log3WorkbenchTest).
        DB::table('log3_signal_events')->insert([
            'event_key' => str_repeat('d', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'r3049-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S5',
            'subject_user_id' => 42,
            'metrics' => json_encode(['triggered' => true]),
            'evidence_quality' => 'MED',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function mappingPayload(array $overrides = []): array
    {
        return array_merge([
            'mapping_version' => 'r3049-entry-v2',
            'entry_kind' => 'relay_machine',
            'machine_id' => 2,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [102]],
            'effective_from' => '2026-12-01T09:00:00Z',
            'effective_to' => null,
        ], $overrides);
    }

    // ---------- F-P-06-19: storeMapping window order ----------

    public function test_store_mapping_rejects_effective_to_before_from(): void
    {
        $this->postJson($this->base . '/entry-mappings', $this->mappingPayload([
            'effective_from' => '2026-12-02T09:00:00Z',
            'effective_to' => '2026-12-01T09:00:00Z',
        ]), $this->reason)->assertUnprocessable();
        $this->assertDatabaseMissing('log3_entry_mappings', ['mapping_version' => 'r3049-entry-v2']);
    }

    public function test_store_mapping_accepts_ordered_window(): void
    {
        $this->postJson($this->base . '/entry-mappings', $this->mappingPayload([
            'effective_from' => '2026-12-01T09:00:00Z',
            'effective_to' => '2026-12-03T09:00:00Z',
        ]), $this->reason)->assertCreated();
    }

    // ---------- F-P-06-21: issueFreeze user_ids cap ----------

    public function test_issue_freeze_rejects_oversized_user_id_list(): void
    {
        $this->postJson($this->base . '/freeze', [
            'entry_mapping_id' => $this->mapping->id,
            'user_ids' => range(1, 1001),
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => 'oversize probe',
            'event_ref' => 'event-oversize',
        ], $this->reason)->assertUnprocessable();
        $this->assertDatabaseCount('log3_freeze_commands', 0);
    }

    public function test_issue_freeze_with_small_user_list_still_works(): void
    {
        $this->postJson($this->base . '/freeze', [
            'entry_mapping_id' => $this->mapping->id,
            'user_ids' => [42],
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => 'legit freeze',
            'event_ref' => 'event-small',
        ], $this->reason)->assertCreated();
    }

    // ---------- F-P-06-22: corrupt alias_set is a validation error ----------

    public function test_issue_freeze_with_corrupt_alias_set_returns_422_not_500(): void
    {
        $corruptId = (int) DB::table('log3_entry_mappings')->insertGetId([
            'mapping_version' => 'r3049-corrupt',
            'entry_kind' => 'relay_machine',
            'machine_id' => 1,
            'group_key' => 'A',
            'alias_set' => '{not-json',
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
            'status' => 'active',
            'created_at' => now('UTC')->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]);
        $this->postJson($this->base . '/freeze', [
            'entry_mapping_id' => $corruptId,
            'user_ids' => [42],
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'reason' => 'corrupt probe',
            'event_ref' => 'event-corrupt',
        ], $this->reason)->assertUnprocessable();
    }

    // ---------- F-P-06-20: viewSlice row cap ----------

    public function test_view_slice_caps_rows_and_reports_total(): void
    {
        $now = now('UTC');
        $sliceId = (int) DB::table('log3_evidence_slices')->insertGetId([
            'command_id' => 777001,
            'machine_id' => 1,
            'node_id' => 101,
            'agent_generation' => 1,
            'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'r3049-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'window_end_utc' => '2026-12-02 12:00:00',
            'row_count' => 1005,
            'sha256' => str_repeat('e', 64),
            'freeze_reason' => 'cap probe',
            'operator' => 'test',
            'received_at' => $now->toDateTimeString(),
            'expires_at' => $now->copy()->addHours(24)->toDateTimeString(),
        ]);
        $rows = [];
        for ($i = 0; $i < 1005; $i++) {
            $rows[] = [
                'slice_id' => $sliceId,
                'window_start_utc' => '2026-12-02 11:00:00',
                'node_id' => 101,
                'user_id' => 42,
                'agent_generation' => 1,
                'dest_domain' => 'cap.example',
                'dest_ip' => null,
                'dest_port' => 443,
                'fact_source' => 'requested_domain',
                'sessions' => 1,
                'established' => 1,
                'dial_fail' => 0,
                'bytes_up' => 1,
                'bytes_down' => 1,
                'evidence_quality' => 2,
            ];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('log3_evidence_rows')->insert($chunk);
        }

        $response = $this->getJson($this->base . '/slices/' . $sliceId, $this->reason);
        $response->assertOk();
        $this->assertCount(1000, $response->json('data.rows'));
        $this->assertSame(1005, $response->json('data.row_total'));
        $this->assertTrue($response->json('data.rows_truncated'));
    }

    // ---------- F-P-06-23: auditQuery wildcard escaping ----------

    public function test_audit_query_event_filter_escapes_like_wildcards(): void
    {
        $seed = function (string $targetId): void {
            DB::table('log3_access_audit')->insert([
                'actor_type' => 'admin', 'actor_id' => (string) $this->admin->id,
                'action' => 'view', 'target_type' => 'probe', 'target_id' => $targetId,
                'scope' => '{}', 'reason' => 'seed',
                'created_at' => now('UTC')->toDateTimeString(),
            ]);
        };
        $seed('case-100%_x');
        $seed('case-100ZZx');

        $response = $this->getJson($this->base . '/audit?' . http_build_query(['event' => '100%_x']), $this->reason);
        $response->assertOk();
        $targets = collect($response->json('data'))->pluck('target_id')
            ->filter(static fn ($t) => str_starts_with((string) $t, 'case-'))->values();
        $this->assertSame(['case-100%_x'], $targets->all());
    }

    // ---------- F-P-06-24: list endpoints are bounded ----------

    public function test_list_cases_and_rules_are_capped(): void
    {
        $caseRows = [];
        for ($i = 0; $i < 205; $i++) {
            $caseRows[] = [
                'event_id' => 900000 + $i,
                'event_key' => str_repeat('f', 60) . sprintf('%04d', $i),
                'entry_mapping_id' => $this->mapping->id,
                'mapping_version' => 'r3049-entry-v1',
                'subject_user_id' => null,
                'window_start_utc' => '2026-12-02 11:00:00',
                'state' => 'open',
                'reason' => 'cap probe',
                'opened_by' => (string) $this->admin->id,
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ];
        }
        foreach (array_chunk($caseRows, 100) as $chunk) {
            DB::table('log3_investigation_cases')->insert($chunk);
        }
        $response = $this->getJson($this->base . '/cases', $this->reason);
        $response->assertOk();
        $this->assertCount(200, $response->json('data'));

        $ruleRows = [];
        for ($v = 1; $v <= 205; $v++) {
            $ruleRows[] = [
                'name' => 'cap-rule', 'match_type' => 'domain_suffix', 'match_value' => 'cap.example',
                'rule_version' => $v, 'basis' => 'cap probe', 'active' => $v === 205,
                'created_at' => now('UTC')->toDateTimeString(),
                'updated_at' => now('UTC')->toDateTimeString(),
            ];
        }
        foreach (array_chunk($ruleRows, 100) as $chunk) {
            DB::table('log3_category_rule_versions')->insert($chunk);
        }
        $response = $this->getJson($this->base . '/rules', $this->reason);
        $response->assertOk();
        $this->assertCount(200, $response->json('data'));
    }

    // ---------- F-P-06-25 / 26: adjudication attribution + close guard ----------

    private function insertRule(string $name, int $version = 1): int
    {
        return (int) DB::table('log3_category_rule_versions')->insertGetId([
            'name' => $name, 'match_type' => 'domain_suffix', 'match_value' => strtolower($name) . '.example',
            'rule_version' => $version, 'basis' => 'probe', 'active' => true,
            'created_at' => now('UTC')->toDateTimeString(),
            'updated_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function caseInAdjudication(): int
    {
        $response = $this->postJson($this->base . '/cases/open', ['event_id' => $this->eventId], $this->reason);
        $response->assertCreated();
        $caseId = (int) $response->json('data.id');
        $this->postJson($this->base . '/cases/' . $caseId . '/state',
            ['state' => 'evidence-gathering'], $this->reason)->assertOk();
        $this->postJson($this->base . '/cases/' . $caseId . '/state',
            ['state' => 'adjudication'], $this->reason)->assertOk();
        return $caseId;
    }

    public function test_adjudicate_with_multiple_rule_names_leaves_version_label_unset(): void
    {
        $this->insertRule('AlphaRule');
        $this->insertRule('BetaRule');
        $caseId = $this->caseInAdjudication();
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate',
            ['conclusion' => 'temporal_correlation'], $this->reason)->assertOk();
        $case = DB::table('log3_investigation_cases')->where('id', $caseId)->first();
        $this->assertNull($case->rule_version);
        $this->assertNull($case->rule_version_id);
        $this->assertCount(2, json_decode((string) $case->rule_set_snapshot, true));
    }

    public function test_adjudicate_with_single_rule_name_keeps_version_label(): void
    {
        $ruleId = $this->insertRule('AlphaRule');
        $caseId = $this->caseInAdjudication();
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate',
            ['conclusion' => 'temporal_correlation'], $this->reason)->assertOk();
        $case = DB::table('log3_investigation_cases')->where('id', $caseId)->first();
        $this->assertSame('AlphaRule@1', $case->rule_version);
        $this->assertSame($ruleId, (int) $case->rule_version_id);
    }

    public function test_closing_a_case_requires_a_non_empty_reason(): void
    {
        $this->insertRule('AlphaRule');
        $caseId = $this->caseInAdjudication();
        $this->postJson($this->base . '/cases/' . $caseId . '/adjudicate',
            ['conclusion' => 'temporal_correlation'], $this->reason)->assertOk();

        $this->postJson($this->base . '/cases/' . $caseId . '/state',
            ['state' => 'closed', 'closed_reason' => '   '], $this->reason)->assertUnprocessable();
        $this->assertSame('adjudication',
            DB::table('log3_investigation_cases')->where('id', $caseId)->value('state'));

        $this->postJson($this->base . '/cases/' . $caseId . '/state',
            ['state' => 'closed', 'closed_reason' => 'evidence reviewed'], $this->reason)->assertOk();
        $this->assertSame('evidence reviewed',
            DB::table('log3_investigation_cases')->where('id', $caseId)->value('closed_reason'));
    }

    // ---------- F-P-06-27: audit() actor/reason guards ----------

    public function test_workbench_audit_refuses_missing_actor_or_reason(): void
    {
        $controller = new Log3WorkbenchController();
        $audit = new \ReflectionMethod($controller, 'audit');
        $audit->setAccessible(true);

        // No authenticated user at all: swap in an auth manager whose
        // id() is null (the RequestGuard cannot be set to a null user).
        $realAuth = $this->app['auth'];
        $fakeAuth = \Mockery::mock(\Illuminate\Contracts\Auth\Factory::class);
        $fakeAuth->shouldReceive('id')->andReturnNull();
        $this->app->instance('auth', $fakeAuth);
        try {
            $audit->invoke($controller, 'view', 'probe', '1', [], 'some reason');
            $this->fail('expected 401 abort for missing actor');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        } finally {
            $this->app->instance('auth', $realAuth);
        }
        $this->assertDatabaseCount('log3_access_audit', 0);

        // Authenticated, but the reason is blank.
        Sanctum::actingAs($this->admin);
        $request = Request::create('/probe', 'GET');
        try {
            $audit->invoke($controller, 'view', 'probe', '1', [], $request);
            $this->fail('expected validation failure for missing reason');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $this->assertDatabaseCount('log3_access_audit', 0);
    }

    // ---------- F-P-06-28: corrupt event metrics degrade, not 500 ----------

    public function test_l3_with_corrupt_event_metrics_still_answers(): void
    {
        $corruptId = (int) DB::table('log3_signal_events')->insertGetId([
            'event_key' => str_repeat('9', 64),
            'entry_mapping_id' => $this->mapping->id,
            'mapping_version' => 'r3049-entry-v1',
            'window_start_utc' => '2026-12-02 11:00:00',
            'signal_kind' => 'S2',
            'subject_user_id' => null,
            'metrics' => '{broken-json',
            'evidence_quality' => 'LOW',
            'created_at' => now('UTC')->toDateTimeString(),
        ]);
        $response = $this->getJson($this->base . '/investigations/events/' . $corruptId . '/l3', $this->reason);
        $response->assertOk();
        $this->assertNull($response->json('data.event.metrics'));
        $this->assertSame($corruptId, $response->json('data.event.id'));
    }
}
