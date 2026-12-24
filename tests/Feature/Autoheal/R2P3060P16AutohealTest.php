<?php

namespace Tests\Feature\Autoheal;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Autoheal\ImpactEstimator;
use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\PanelSignals;
use App\Services\Autoheal\RuntimeIdentityCheck;
use App\Services\Autoheal\ShadowAudit;
use App\Services\Autoheal\SimTransactions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * R2-P3-060 (P-16 singles): F-P-16-01..11, 13..18, 20, 21, 23..26.
 * F-P-16-22 is not in this batch (no code change; see build report).
 * F-P-16-23 is a partial fix + contract-conflict registration (the
 * absent-field case stays valid per the HealthIngest optional-clock
 * contract; the present-but-invalid case is closed and pinned here).
 */
class R2P3060P16AutohealTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;
    private JudgementEngine $engine;
    private ObjectRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        config(['autoheal.retired_ips' => []]);
        $this->now = CarbonImmutable::parse('2026-11-29T12:00:00Z');
        $this->travelTo($this->now);
        $this->engine = JudgementEngine::fromConfig();
        $this->registry = new ObjectRegistry();
        DB::table('v2_user')->insert([
            'id' => (int) config('autoheal.patrol_user_id'), 'email' => 'patrol@example.invalid',
            'password' => 'x', 'uuid' => '00000000-0000-0000-0000-000000000429',
            'token' => str_repeat('p', 32), 'banned' => 0, 'expired_at' => 0,
            'created_at' => $this->now->timestamp, 'updated_at' => $this->now->timestamp,
        ]);
    }

    private function object(string $type, string $key, array $attrs = []): int
    {
        return $this->registry->upsertObject($type, $key, $attrs);
    }

    private function m1Row(int $nodeId, int $userId): void
    {
        $row = array_fill_keys(Schema::getColumnListing('log_user_node_activity_5m'), 0);
        $row['window_start_utc'] = $this->now->toDateTimeString();
        $row['window_end_utc'] = $this->now->addMinutes(5)->toDateTimeString();
        $row['node_id'] = $nodeId;
        $row['user_id'] = $userId;
        $row['agent_generation'] = 1;
        $row['sample_quality'] = 'full';
        DB::table('log_user_node_activity_5m')->insert($row);
    }

    private function rootEvent(string $firstSeen): int
    {
        return ShadowAudit::insert('autoheal_root_events', [
            'title' => 'fixture', 'fault_domain' => 'BACKEND', 'status' => 'OPEN',
            'first_seen_at' => $firstSeen, 'last_seen_at' => $firstSeen,
        ], 'test');
    }

    // ---------- F-P-16-01 / 02: ImpactEstimator ----------

    public function test_f01_missing_root_event_marks_m1_unknown_not_fabricated_anchor(): void
    {
        // Fresh M1 data for node 1 at $now: with a fabricated $now anchor
        // the old code reported a fully computed estimate for an event
        // that does not exist.
        $this->m1Row(1, 42);
        (new ImpactEstimator())->estimate(999999, [1], $this->now);
        $row = DB::table('autoheal_impact_estimates')->where('root_event_id', 999999)->first();
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->unknown);
        $this->assertNull($row->current_active_users);
        $this->assertNull($row->pre_fault_active_users);
    }

    public function test_f01_f02_real_event_still_computes_current_caliber(): void
    {
        $this->m1Row(1, 42);
        $eventId = $this->rootEvent($this->now->toDateTimeString());
        (new ImpactEstimator())->estimate($eventId, [1], $this->now);
        $row = DB::table('autoheal_impact_estimates')->where('root_event_id', $eventId)->first();
        $this->assertFalse((bool) $row->unknown);
        $this->assertSame(1, (int) $row->current_active_users);
    }

    // ---------- F-P-16-03 / 04 / 05 / 06: ObjectRegistry ----------

    private function seedEntryWithMapping(): array
    {
        $machine = ServerMachine::query()->create(['name' => 'm1', 'token' => 'tok1', 'is_active' => true]);
        $node = Server::query()->create([
            'name' => 'backend node', 'type' => 'vless', 'host' => '10.0.0.9', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 991, 'protocol_settings' => [], 'machine_id' => $machine->id,
        ]);
        $entryId = DB::table('log_entries')->insertGetId([
            'provider' => 'prov', 'entry_key' => 'entry-1', 'hostname' => 'entry.example.test',
            'kind' => 'direct', 'shared_flag' => 'dedicated', 'config_version' => 1, 'note' => null,
            'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
        ], 'entry_id');
        DB::table('log_entry_mappings')->insert([
            'entry_id' => $entryId, 'entry_ip' => '10.0.0.1', 'ingress_port' => 443,
            'relay_rule_id' => null, 'backend_node_id' => $node->id, 'backend_port' => 443,
            'valid_from' => $this->now->subDay()->toDateTimeString(), 'valid_to' => null,
            'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT',
            'created_by' => 'test', 'created_at' => $this->now->toDateTimeString(),
        ]);
        return [$entryId, $node];
    }

    public function test_f03_sync_resolves_mapping_and_backend_in_bulk(): void
    {
        [$entryId, $node] = $this->seedEntryWithMapping();
        // Two more mapped entries: per-entry querying would show up as
        // one mappings select per entry in the query log.
        foreach ([2, 3] as $n) {
            $eid = DB::table('log_entries')->insertGetId([
                'provider' => 'prov', 'entry_key' => 'entry-' . $n, 'hostname' => 'entry' . $n . '.example.test',
                'kind' => 'direct', 'shared_flag' => 'dedicated', 'config_version' => 1, 'note' => null,
                'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
            ], 'entry_id');
            DB::table('log_entry_mappings')->insert([
                'entry_id' => $eid, 'entry_ip' => '10.0.0.' . $n, 'ingress_port' => 443,
                'relay_rule_id' => null, 'backend_node_id' => $node->id, 'backend_port' => 443,
                'valid_from' => $this->now->subDay()->toDateTimeString(), 'valid_to' => null,
                'provenance' => 'manual_check', 'mapping_confidence' => 'MAPPED_UNIQUE',
                'created_by' => 'test', 'created_at' => $this->now->toDateTimeString(),
            ]);
        }
        $mappingSelects = 0;
        DB::listen(function ($query) use (&$mappingSelects) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "log_entry_mappings"')) {
                $mappingSelects++;
            }
        });
        $this->registry->syncFromSources();
        // Bulk per chunk: exactly ONE mappings select for all 3 entries
        // (the per-entry code this replaces issued one per entry).
        $this->assertSame(1, $mappingSelects);
        $entryObj = DB::table('autoheal_objects')->where('object_key', 'entry:' . $entryId)->first();
        $this->assertNotNull($entryObj);
        $meta = json_decode($entryObj->metadata, true);
        $this->assertSame('VERIFIED_DIRECT', $meta['mapping_confidence']);
        $inbound = DB::table('autoheal_objects')->where('object_key', 'inbound:' . $node->id)->first();
        $edge = DB::table('autoheal_object_edges')->where('from_object_id', $entryObj->id)
            ->where('to_object_id', $inbound->id)->where('edge_type', 'depends_on')->exists();
        $this->assertTrue($edge);
        // Registered expectation comes from the bulk-loaded backend node.
        $alias = DB::table('autoheal_objects')->where('object_key', 'dns_alias:entry.example.test')->first();
        $this->assertSame('10.0.0.9', json_decode($alias->metadata, true)['registered_expectation']);
    }

    public function test_f04_sync_survives_missing_mappings_table(): void
    {
        $this->seedEntryWithMapping();
        Schema::drop('log_entry_mappings');
        $this->registry->syncFromSources();
        $entryObj = DB::table('autoheal_objects')->where('object_type', 'entry')->first();
        $this->assertNull(json_decode($entryObj->metadata, true)['mapping_confidence']);
    }

    public function test_f05_stock_marker_comes_from_config(): void
    {
        config(['autoheal.stock_name_marker' => '[RESERVE]']);
        $this->assertSame('[RESERVE]', ObjectRegistry::stockNameMarker());
        $machine = ServerMachine::query()->create(['name' => 'm2', 'token' => 'tok2', 'is_active' => true]);
        Server::query()->create([
            'name' => '[RESERVE] pooled node', 'type' => 'vless', 'host' => 'r.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 992, 'protocol_settings' => [], 'machine_id' => $machine->id,
        ]);
        Server::query()->create([
            'name' => '[STOCK] legacy node', 'type' => 'vless', 'host' => 's.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 993, 'protocol_settings' => [], 'machine_id' => $machine->id,
        ]);
        $this->registry->syncFromSources();
        $reserve = DB::table('autoheal_objects')->where('display_name', '[RESERVE] pooled node')->first();
        $this->assertTrue(json_decode($reserve->metadata, true)['stock'] ?? false);
        $legacy = DB::table('autoheal_objects')->where('display_name', '[STOCK] legacy node')->first();
        $this->assertArrayNotHasKey('stock', json_decode($legacy->metadata, true) ?: []);
    }

    public function test_f06_invalid_existing_metadata_json_is_logged_not_silently_dropped(): void
    {
        Log::spy();
        $id = $this->object('machine', 'machine:f06', ['metadata' => ['keep' => 1]]);
        DB::table('autoheal_objects')->where('id', $id)->update(['metadata' => '{not json']);
        $this->registry->upsertObject('machine', 'machine:f06', ['metadata' => ['fresh' => 2]]);
        Log::shouldHaveReceived('warning')
            ->with('autoheal.registry.metadata_invalid_json', \Mockery::on(fn ($ctx) => ($ctx['object_id'] ?? null) === $id))
            ->once();
        $meta = json_decode(DB::table('autoheal_objects')->find($id)->metadata, true);
        $this->assertSame(['fresh' => 2], $meta);
    }

    // ---------- F-P-16-07 / 08 / 09 / 10 / 11: PanelSignals ----------

    private function signals(): PanelSignals
    {
        config(['autoheal.subscription_domains' => ['sub.example.test']]);
        return new PanelSignals($this->engine);
    }

    private function reachObservation(): array
    {
        $row = DB::table('autoheal_observations')->where('signal', 'panel.subscription_reach')
            ->orderByDesc('id')->first();
        $this->assertNotNull($row);
        return json_decode($row->value, true);
    }

    public function test_f07_f08_reach_404_is_not_ok_and_ua_comes_from_config(): void
    {
        config(['autoheal.probe_user_agent' => 'ProbeAgent/2.0 (test)']);
        $seenUa = null;
        Http::fake(function ($request) use (&$seenUa) {
            $seenUa = $request->header('User-Agent')[0] ?? null;
            return Http::response('gone', 404);
        });
        $this->signals()->collect($this->now);
        $this->assertSame('ProbeAgent/2.0 (test)', $seenUa);
        $value = $this->reachObservation();
        $this->assertFalse($value['ok']);
        $this->assertSame(404, $value['status']);
    }

    public function test_f08_reach_200_is_ok(): void
    {
        Http::fake(fn () => Http::response('ok', 200));
        $this->signals()->collect($this->now);
        $value = $this->reachObservation();
        $this->assertTrue($value['ok']);
        $this->assertSame(200, $value['status']);
    }

    public function test_f09_extract_ips_includes_aaaa_answers(): void
    {
        $ips = PanelSignals::extractIps([
            ['type' => 'A', 'ip' => '192.0.2.1'],
            ['type' => 'AAAA', 'ipv6' => '2001:db8::1'],
            ['type' => 'CNAME', 'target' => 'elsewhere.example.test'],
        ]);
        $this->assertSame(['192.0.2.1', '2001:db8::1'], $ips);
        $this->assertSame([], PanelSignals::extractIps(false));
    }

    public function test_f10_cert_scan_uses_injected_engine(): void
    {
        $engine = new class (config('autoheal')) extends JudgementEngine {
            public array $alerts = [];

            public function alert(?int $objectId, string $kind, string $message, string $severity = 'warning', ?int $rootEventId = null): void
            {
                $this->alerts[] = [$objectId, $kind, $severity];
            }
        };
        DB::table('autoheal_cert_registry')->insert([
            'domain' => 'cert.example.test', 'expires_at' => $this->now->addDays(5)->toDateTimeString(),
            'source' => 'registry', 'last_checked_at' => $this->now->toDateTimeString(),
            'updated_at' => $this->now->toDateTimeString(),
        ]);
        $signals = new PanelSignals($engine);
        $this->assertSame(1, $signals->certScan($this->now));
        $this->assertCount(1, $engine->alerts);
        $this->assertSame('cert_expiry_7d', $engine->alerts[0][1]);
        $this->assertSame('critical', $engine->alerts[0][2]);
    }

    public function test_f11_timeout_classification_covers_curl_error_28_wordings(): void
    {
        $this->assertSame('timeout', PanelSignals::classifyReachError(
            new \RuntimeException('cURL error 28: Connection timeout after 5000 milliseconds')));
        $this->assertSame('timeout', PanelSignals::classifyReachError(
            new \RuntimeException('cURL error 28: Operation timed out after 5001 milliseconds')));
        $this->assertSame('timeout', PanelSignals::classifyReachError(
            new \RuntimeException('Timeout was reached')));
        $this->assertSame('connect_error', PanelSignals::classifyReachError(
            new \RuntimeException('cURL error 7: Failed to connect to host')));
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException(
            'cURL error 28: Connection timeout after 5000 milliseconds'));
        $this->signals()->collect($this->now);
        $this->assertSame('timeout', $this->reachObservation()['error_class']);
    }

    // ---------- F-P-16-13 / 14: RuntimeIdentityCheck ----------

    public function test_f13_identity_mismatch_judges_the_host_part(): void
    {
        $this->assertNull(RuntimeIdentityCheck::identityMismatch('autoheal_runtime@172.18.0.1', 'autoheal_runtime'));
        $this->assertNull(RuntimeIdentityCheck::identityMismatch('autoheal_runtime@localhost', 'autoheal_runtime'));
        $wild = RuntimeIdentityCheck::identityMismatch('autoheal_runtime@%', 'autoheal_runtime');
        $this->assertNotNull($wild);
        $this->assertStringContainsString('wildcard-host', $wild);
        $this->assertNotNull(RuntimeIdentityCheck::identityMismatch('panel@172.18.0.1', 'autoheal_runtime'));
        $this->assertSame('autoheal_runtime', RuntimeIdentityCheck::userPart('autoheal_runtime@%'));
        $this->assertSame('%', RuntimeIdentityCheck::hostPart('autoheal_runtime@%'));
    }

    public function test_f14_grant_violations_cover_routine_execute_lock_privileges(): void
    {
        $v = RuntimeIdentityCheck::grantViolations([
            "GRANT EXECUTE ON `panel`.* TO 'autoheal_runtime'@'172.18.0.1'",
        ]);
        $this->assertTrue(collect($v)->contains(fn ($x) => str_contains($x, 'outside frozen matrix')));
        $v2 = RuntimeIdentityCheck::grantViolations([
            "GRANT LOCK TABLES, CREATE ROUTINE ON `panel`.* TO 'autoheal_runtime'@'172.18.0.1'",
        ]);
        $this->assertTrue(collect($v2)->contains(fn ($x) => str_contains($x, 'outside frozen matrix')));
        // Frozen matrix shape still passes clean.
        $this->assertSame([], RuntimeIdentityCheck::grantViolations([
            "GRANT USAGE ON *.* TO 'autoheal_runtime'@'172.18.0.1'",
            "GRANT SELECT, INSERT, UPDATE ON `panel`.`autoheal_objects` TO 'autoheal_runtime'@'172.18.0.1'",
        ]));
    }

    // ---------- F-P-16-15 / 16: ShadowAudit ----------

    public function test_f15_audit_table_itself_is_refused_by_every_write_facade(): void
    {
        foreach (['insert', 'insertIgnore', 'update', 'record', 'deleteWhere'] as $method) {
            try {
                match ($method) {
                    'insert' => ShadowAudit::insert('autoheal_shadow_audit', ['table_name' => 'x'], 'test'),
                    'insertIgnore' => ShadowAudit::insertIgnore('autoheal_shadow_audit', ['table_name' => 'x'], 'test'),
                    'update' => ShadowAudit::update('autoheal_shadow_audit', 1, ['table_name' => 'x'], 'test'),
                    'record' => ShadowAudit::record('autoheal_shadow_audit', 1, 'insert', 'test'),
                    'deleteWhere' => ShadowAudit::deleteWhere('autoheal_shadow_audit', fn ($q) => $q->where('id', 1), 'test'),
                };
                $this->fail("{$method} on the audit table was not refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('audit table itself', $e->getMessage());
            }
        }
        // The legitimate audit path still works: a normal audited insert
        // lands and is itself recorded.
        $id = ShadowAudit::insert('autoheal_external_events', [
            'object_id' => $this->object('machine', 'machine:f15'), 'event_type' => 'x', 'detail' => null,
            'detected_at' => $this->now->toDateTimeString(),
        ], 'test');
        $this->assertGreaterThan(0, $id);
        $this->assertDatabaseHas('autoheal_shadow_audit', [
            'table_name' => 'autoheal_external_events', 'action' => 'insert', 'actor' => 'test',
        ]);
    }

    public function test_f16_zero_row_update_writes_no_audit_row(): void
    {
        $id = $this->object('machine', 'machine:f16');
        $before = DB::table('autoheal_shadow_audit')->where('table_name', 'autoheal_objects')
            ->where('action', 'update')->count();
        ShadowAudit::update('autoheal_objects', 999999, ['display_name' => 'ghost'], 'test');
        $this->assertSame($before, DB::table('autoheal_shadow_audit')->where('table_name', 'autoheal_objects')
            ->where('action', 'update')->count());
        ShadowAudit::update('autoheal_objects', $id, ['display_name' => 'renamed'], 'test');
        $this->assertSame($before + 1, DB::table('autoheal_shadow_audit')->where('table_name', 'autoheal_objects')
            ->where('action', 'update')->count());
    }

    // ---------- F-P-16-17 / 18: SimTransactions ----------

    public function test_f17_ensure_survives_a_race_loser_insert(): void
    {
        $eventId = $this->rootEvent($this->now->toDateTimeString());
        $objectId = $this->object('machine', 'machine:f17');
        $key = 'sim:root:' . $eventId . ':OBSERVE_ONLY';
        $fired = false;
        DB::listen(function ($query) use (&$fired, $eventId, $objectId, $key) {
            if ($fired || !str_contains($query->sql, 'autoheal_sim_transactions') || !str_starts_with($query->sql, 'select')) {
                return;
            }
            $fired = true;
            // A concurrent cycle wins the race between our existence
            // check and our insert.
            DB::table('autoheal_sim_transactions')->insert([
                'action_class' => 'OBSERVE_ONLY', 'object_id' => $objectId, 'root_event_id' => $eventId,
                'mode' => 'SIMULATED', 'status' => 'PLANNED', 'idempotency_key' => $key,
                'expected_version' => null, 'payload' => '{}', 'result' => null,
                'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
            ]);
        });
        $id = SimTransactions::ensureForRootEvent($eventId, $objectId, 'OBSERVE_ONLY');
        $this->assertTrue($fired);
        $this->assertSame(1, DB::table('autoheal_sim_transactions')->where('idempotency_key', $key)->count());
        $winner = DB::table('autoheal_sim_transactions')->where('idempotency_key', $key)->first();
        $this->assertSame((int) $winner->id, $id);
    }

    public function test_f17_ensure_is_idempotent_on_repeat_calls(): void
    {
        $eventId = $this->rootEvent($this->now->toDateTimeString());
        $objectId = $this->object('machine', 'machine:f17b');
        $a = SimTransactions::ensureForRootEvent($eventId, $objectId, 'OBSERVE_ONLY');
        $b = SimTransactions::ensureForRootEvent($eventId, $objectId, 'OBSERVE_ONLY');
        $this->assertSame($a, $b);
        $this->assertSame(1, DB::table('autoheal_sim_transactions')->count());
    }

    public function test_f18_advance_requires_an_existing_root_event(): void
    {
        $objectId = $this->object('machine', 'machine:f18');
        $ghostTx = SimTransactions::ensureForRootEvent(999999, $objectId, 'OBSERVE_ONLY');
        $sim = new SimTransactions();
        $this->assertSame('PLANNED', $sim->advance($ghostTx, true));
        $this->assertSame('PLANNED', DB::table('autoheal_sim_transactions')->find($ghostTx)->status);

        $eventId = $this->rootEvent($this->now->toDateTimeString());
        $tx = SimTransactions::ensureForRootEvent($eventId, $objectId, 'OBSERVE_ONLY');
        $this->assertSame('VERIFYING', $sim->advance($tx, true));
        DB::table('autoheal_root_events')->where('id', $eventId)->update(['status' => 'RESOLVED']);
        $this->assertSame('DONE', $sim->advance($tx, true));
    }

    // ---------- F-P-16-20 / 21 / 23 / 24 / 25 / 26: JudgementEngine ----------

    public function test_f20_leg_dead_re_evaluation_does_not_re_transition(): void
    {
        $leg = $this->object('leg', 'leg:f20');
        $this->engine->recordObservation($leg, 'agent', 'agent.leg_check',
            ['ok' => false, 'consecutive_fails' => 3], $this->now);
        $this->assertSame('DOWN', $this->engine->evaluate($leg, $this->now));
        $evals = DB::table('autoheal_evaluations')->where('object_id', $leg)->count();
        $version = (int) DB::table('autoheal_health_states')->where('object_id', $leg)->value('version');
        $this->assertSame('DOWN', $this->engine->evaluate($leg, $this->now));
        $this->assertSame($evals, DB::table('autoheal_evaluations')->where('object_id', $leg)->count());
        $this->assertSame($version, (int) DB::table('autoheal_health_states')->where('object_id', $leg)->value('version'));
    }

    public function test_f20_control_plane_split_re_evaluation_does_not_re_transition(): void
    {
        $machine = $this->object('machine', 'machine:f20');
        for ($i = 0; $i < 2; $i++) {
            $this->engine->recordObservation($machine, 'agent', 'agent.instance',
                ['alive' => false], $this->now->addMinutes($i));
        }
        $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age',
            ['seconds' => 9999], $this->now->addMinute());
        $this->engine->recordObservation($machine, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'cn-shanghai'], $this->now->addMinute());
        $at = $this->now->addMinute();
        $this->assertSame('DEGRADED', $this->engine->evaluate($machine, $at));
        $evals = DB::table('autoheal_evaluations')->where('object_id', $machine)->count();
        $version = (int) DB::table('autoheal_health_states')->where('object_id', $machine)->value('version');
        $this->assertSame('DEGRADED', $this->engine->evaluate($machine, $at));
        $this->assertSame($evals, DB::table('autoheal_evaluations')->where('object_id', $machine)->count());
        $this->assertSame($version, (int) DB::table('autoheal_health_states')->where('object_id', $machine)->value('version'));
    }

    public function test_f21_dependency_walk_reports_truncation_and_backend_health_fails_closed(): void
    {
        $parent = null;
        $ids = [];
        for ($i = 0; $i < 70; $i++) {
            $parent = $this->object('machine', 'machine:chain' . $i, $parent ? ['parent_object_id' => $parent] : []);
            $ids[] = $parent;
        }
        $leaf = $ids[69];
        $walk = $this->engine->dependencyIdsWithTruncation($leaf);
        $this->assertTrue($walk['truncated']);
        $this->assertLessThan(70, count($walk['ids']));
        $leafObj = DB::table('autoheal_objects')->find($leaf);
        $this->assertSame('unknown', $this->engine->backendHealth($leafObj, $this->now));
        $small = $this->engine->dependencyIdsWithTruncation($ids[2]);
        $this->assertFalse($small['truncated']);
        $this->assertSame(3, count($small['ids']));
    }

    public function test_f23_present_but_invalid_clock_field_is_excluded_absent_field_stays_valid(): void
    {
        // Present but null: previously collapsed to offset 0 and judged.
        $a = $this->object('inbound', 'inbound:f23a');
        foreach ([0, 1] as $i) {
            $this->engine->recordObservation($a, 'agent', 'agent.instance',
                ['alive' => false, 'clock_offset_ms' => null], $this->now->addMinutes($i));
        }
        $this->assertNotSame('DOWN', $this->engine->evaluate($a, $this->now->addMinute()));
        // Present but non-numeric: same exclusion.
        $b = $this->object('inbound', 'inbound:f23b');
        foreach ([0, 1] as $i) {
            $this->engine->recordObservation($b, 'agent', 'agent.instance',
                ['alive' => false, 'clock_offset_ms' => 'unparseable'], $this->now->addMinutes($i));
        }
        $this->assertNotSame('DOWN', $this->engine->evaluate($b, $this->now->addMinute()));
        // Absent field: the HealthIngest optional-clock contract - the
        // evidence still judges (registered conflict, see build report).
        $c = $this->object('inbound', 'inbound:f23c');
        foreach ([0, 1] as $i) {
            $this->engine->recordObservation($c, 'agent', 'agent.instance',
                ['alive' => false], $this->now->addMinutes($i));
        }
        $this->assertSame('DOWN', $this->engine->evaluate($c, $this->now->addMinute()));
        // Present and healthy: judges normally.
        $d = $this->object('inbound', 'inbound:f23d');
        foreach ([0, 1] as $i) {
            $this->engine->recordObservation($d, 'agent', 'agent.instance',
                ['alive' => false, 'clock_offset_ms' => 100], $this->now->addMinutes($i));
        }
        $this->assertSame('DOWN', $this->engine->evaluate($d, $this->now->addMinute()));
    }

    public function test_f24_evidence_window_limit_is_configurable(): void
    {
        $id = $this->object('machine', 'machine:f24');
        $points = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8'];
        foreach ($points as $point) {
            for ($i = 0; $i < 10; $i++) {
                $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                    ['ok' => true, 'probe_point' => $point], $this->now->addMinutes($i));
            }
        }
        $rows = $this->engine->validObservations($id, 'probe.handshake', $this->now->addMinutes(9));
        $this->assertSame(80, count($rows));
    }

    public function test_f25_open_root_event_skips_member_without_health_state(): void
    {
        $root = $this->object('machine', 'machine:f25');
        $memberId = (int) DB::table('autoheal_objects')->insertGetId([
            'object_type' => 'inbound', 'object_key' => 'inbound:nostate', 'display_name' => 'no state',
            'parent_object_id' => null, 'machine_id' => null, 'node_id' => null, 'relay_rule_id' => null,
            'lifecycle_state' => 'ACTIVE', 'lifecycle_effective_at' => null, 'fixed_exit_dependency' => 0,
            'metadata' => null, 'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
        ]);
        $zeroIdUpdates = 0;
        DB::listen(function ($query) use (&$zeroIdUpdates) {
            if (str_contains($query->sql, 'autoheal_health_states') && str_starts_with($query->sql, 'update')
                && in_array(0, $query->bindings, true)) {
                $zeroIdUpdates++;
            }
        });
        $method = new \ReflectionMethod(JudgementEngine::class, 'openRootEvent');
        $method->setAccessible(true);
        $eventId = $method->invoke($this->engine, $root, [$root, $memberId], $this->now);
        $this->assertGreaterThan(0, $eventId);
        $this->assertSame(0, $zeroIdUpdates);
        $this->assertSame(0, DB::table('autoheal_shadow_audit')->where('table_name', 'autoheal_health_states')
            ->where('row_id', 0)->count());
        $this->assertSame($eventId, (int) DB::table('autoheal_health_states')
            ->where('object_id', $root)->value('root_event_id'));
    }

    public function test_f26_metering_ack_threshold_is_configurable(): void
    {
        $machine = $this->object('machine', 'machine:f26');
        $this->engine->recordObservation($machine, 'agent', 'agent.metering_age',
            ['seconds' => 100], $this->now);
        $this->engine->evaluate($machine, $this->now);
        $this->assertSame(0, DB::table('autoheal_alerts')->where('object_id', $machine)
            ->where('kind', 'metering_ack_timeout')->count());
        $strict = new JudgementEngine(array_merge(config('autoheal'), ['metering_ack_seconds' => 10]));
        $strict->evaluate($machine, $this->now);
        $this->assertSame(1, DB::table('autoheal_alerts')->where('object_id', $machine)
            ->where('kind', 'metering_ack_timeout')->count());
    }
}
