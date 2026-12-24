<?php

namespace Tests\Feature\AuditR2;

use App\Models\LogEntry;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Log1\Report;
use App\Services\Log1\Retention;
use App\Services\Log1\Rollups;
use App\Services\Log1\Schema as Log1Schema;
use App\Services\Log2\ForensicInbox;
use App\Services\Log2\ForensicReport;
use App\Services\Log3\BrowseHash;
use App\Services\Log3\BrowseLogIngest;
use App\Services\Log3\BrowseReconcile;
use App\Services\Log3\DestlogHash;
use App\Services\Log3\EntryMappingResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class R2P3066P22Test extends TestCase
{
    use RefreshDatabase;

    private ServerMachine $machine;
    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01T12:00:00Z'));
        $this->machine = ServerMachine::query()->create(['name' => 'P22 fixture', 'token' => 'p22-token', 'is_active' => true]);
        $this->node = Server::query()->create([
            'name' => 'P22 node', 'type' => 'vless', 'host' => 'p22.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1, 'sort' => 977,
        ]);
        $this->node->forceFill(['machine_id' => $this->machine->id])->save();
    }

    private function entryId(): int
    {
        return (int) LogEntry::query()->create([
            'entry_key' => 'p22-' . uniqid(), 'provider' => 'fixture', 'kind' => 'direct',
            'created_at' => '2026-11-28 00:00:00', 'updated_at' => '2026-11-28 00:00:00',
        ])->entry_id;
    }

    private function userRow(int $id): array
    {
        return [
            'user_id' => $id, 'connections_opened' => 8, 'connections_closed' => 6, 'active_peak' => 3,
            'active_average' => 1.25, 'bytes_up' => 100, 'bytes_down' => 400, 'short_connection_count' => 3,
            'connect_error_count' => 1, 'observed_seconds' => 300, 'sample_quality' => 'full',
            'concurrent_source_count' => 2, 'distinct_client_ip_count' => 3, 'client_ip_churn_count' => 1,
        ];
    }

    private function m1Body(array $users, array $auth): array
    {
        return [
            'type' => 'diag.m1.v1', 'machine_id' => 1, 'token' => 't', 'node_id' => 5, 'agent_generation' => 7,
            'window_start_utc' => '2026-12-01T11:00:00Z', 'window_end_utc' => '2026-12-01T11:05:00Z',
            'dropped_total' => 0, 'observed_connections' => 0,
            'user_node_rows' => $users, 'node_auth_rows' => $auth, 'category_rows' => [],
        ];
    }

    public function test_f01_user_rows_sorted_numerically(): void
    {
        config(['log1.max_users' => 100]);
        $parsed = Report::parse(json_decode(json_encode($this->m1Body([$this->userRow(10), $this->userRow(2), $this->userRow(1)], []))),
            CarbonImmutable::parse('2026-12-01T12:00:00Z'));
        $this->assertSame([1, 2, 10], array_column($parsed['user_node_rows'], 'user_id'));
    }

    public function test_f02_auth_row_limit_is_derived_from_type_and_result_tables(): void
    {
        $combos = [];
        foreach ([...Server::VALID_TYPES, ...array_keys(Server::TYPE_ALIASES)] as $proto) {
            foreach (Log1Schema::RESULTS as $result) {
                $combos[] = ['inbound_protocol' => $proto, 'result_class' => $result, 'auth_rejected_count' => 0, 'connections_total' => 1];
            }
        }
        $this->assertSame(78, count($combos));
        $parsed = Report::parse(json_decode(json_encode($this->m1Body([], $combos))), CarbonImmutable::parse('2026-12-01T12:00:00Z'));
        $this->assertCount(78, $parsed['node_auth_rows']);
        $combos[] = $combos[0];
        try {
            Report::parse(json_decode(json_encode($this->m1Body([], $combos))), CarbonImmutable::parse('2026-12-01T12:00:00Z'));
            $this->fail('79 rows must be rejected by the derived limit');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Invalid node_auth_rows list', json_encode($e->errors()));
        }
    }

    public function test_f04_clean_is_locked_on_non_mysql_drivers(): void
    {
        $lock = Cache::lock('log1:retention:' . sha1(DB::getDatabaseName()), 60);
        $this->assertTrue($lock->acquire());
        try {
            $this->expectException(\RuntimeException::class);
            (new Retention)->clean(CarbonImmutable::now('UTC'), fn () => null);
        } finally {
            $lock->release();
        }
    }

    public function test_f05_status_reports_missing_state_row(): void
    {
        DB::table('log_m1_state')->where('id', 1)->delete();
        $lines = [];
        (new Retention)->status(function ($line) use (&$lines) { $lines[] = $line; });
        $this->assertStringContainsString('missing', implode("\n", $lines));
    }

    public function test_f08_mapping_must_cover_the_whole_window(): void
    {
        $window = '2026-12-01 11:00:00';
        $insert = function (?string $validTo) {
            DB::table('log_entry_mappings')->insert([
                'entry_id' => $this->entryId(), 'backend_node_id' => $this->node->id, 'backend_port' => 443,
                'entry_ip' => '192.0.2.1', 'valid_from' => '2026-12-01 10:00:00', 'valid_to' => $validTo,
                'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT', 'created_by' => 'fixture', 'created_at' => '2026-12-01 10:00:00',
            ]);
        };
        $insert('2026-12-01 11:02:00'); // expires mid-window
        $this->assertTrue(Rollups::mapping($window)->isEmpty());
        DB::table('log_entry_mappings')->delete();
        $insert('2026-12-01 11:05:00'); // covers exactly to window end
        $this->assertCount(1, Rollups::mapping($window));
    }

    public function test_f09_category_rows_are_whitelisted_before_insert(): void
    {
        $window = '2026-12-01 11:00:00';
        DB::table('log_entry_mappings')->insert([
            'entry_id' => $this->entryId(), 'backend_node_id' => $this->node->id, 'backend_port' => 443,
            'entry_ip' => '192.0.2.1', 'valid_from' => '2026-12-01 10:00:00', 'valid_to' => null,
            'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT', 'created_by' => 'fixture', 'created_at' => '2026-12-01 10:00:00',
        ]);
        DB::table('log_m1_inbox')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => $window,
            'received_at' => '2026-12-01 11:06:00', 'digest' => str_repeat('a', 64), 'dropped_total' => 0,
            'observed_connections' => 0, 'status' => 'applied',
            'categories' => json_encode([['category' => 'meta', 'connections' => 1, 'bytes_up' => 2, 'bytes_down' => 3,
                'active_users_estimate' => 1, 'asn_table_version' => 1, 'evil_column' => 'x']]),
        ]);
        $rollups = app(Rollups::class);
        $m = new \ReflectionMethod($rollups, 'entries');
        $m->setAccessible(true);
        $m->invoke($rollups, $window);
        $this->assertDatabaseHas('log_entry_category_5m', ['window_start_utc' => $window, 'category' => 'meta', 'connections' => 1]);
    }

    private function forensicBody(array $overrides = []): array
    {
        return array_merge([
            'type' => 'diag.forensic.v1', 'machine_id' => $this->machine->id, 'token' => 'tok-a',
            'node_id' => $this->node->id, 'agent_generation' => 7,
            'window_start_utc' => '2026-12-01T11:00:00Z', 'window_end_utc' => '2026-12-01T11:05:00Z',
            'shard_index' => 1, 'shard_total' => 1, 'dropped_total' => 1, 'observed_connections' => 1,
            'clock_offset_ms' => 1, 'clock_sync_state' => 'synced', 'sketch_overflow_users' => 0,
            'carried_domain_unattributed_sessions' => 0,
            'forensic_rows' => [[
                'user_id' => 10, 'domain_target_sessions' => 0,
                'dest_ip_est_v4' => 5, 'dest_ip_est_v6' => null, 'dest_prefix_est_v4' => null, 'dest_prefix_est_v6' => null,
                'dest_port_est' => null, 'dest_top1_share' => null, 'dest_top5_share' => null,
                'port_web' => 0, 'port_dns' => 0, 'port_mail' => 0, 'port_other_low' => 0, 'port_high' => 0, 'port_udp_other' => 0,
                'taxonomy_dial_fail' => 0, 'taxonomy_policy_close' => 0, 'taxonomy_established_close_undifferentiated' => 0,
            ]],
        ], $overrides);
    }

    private function parseForensic(array $body): array
    {
        return ForensicReport::parse(json_decode(json_encode($body)), CarbonImmutable::parse('2026-12-01T12:00:00Z'));
    }

    public function test_f10_digest_ignores_token_and_machine_id_and_f14_flag_is_persisted(): void
    {
        $inbox = app(ForensicInbox::class);
        $first = $this->parseForensic($this->forensicBody(['dropped_counter_base_unverified' => true]));
        $this->assertSame('accepted', $inbox->receive($first, CarbonImmutable::parse('2026-12-01T12:00:00Z'), $this->machine->id));
        $this->assertDatabaseHas('log_forensic_windows', ['node_id' => $this->node->id, 'dropped_counter_base_unverified' => 1]);
        $rotated = $this->parseForensic($this->forensicBody(['dropped_counter_base_unverified' => true, 'token' => 'tok-b', 'machine_id' => 999]));
        $this->assertSame('repeat', $inbox->receive($rotated, CarbonImmutable::parse('2026-12-01T12:00:00Z'), $this->machine->id));
    }

    public function test_f12_same_generation_fact_is_a_conflict(): void
    {
        $window = '2026-12-01 11:00:00';
        DB::table('log_forensic_windows')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => $window,
            'window_end_utc' => '2026-12-01 11:05:00', 'machine_id' => $this->machine->id,
            'header_digest' => str_repeat('a', 64), 'declared_shard_total' => 1, 'received_shard_count' => 1,
            'applied_shard_count' => 0, 'coverage_ratio' => '0.000000', 'coverage_state' => 'measured',
            'observed_connections' => 0, 'dropped_total' => 0, 'sketch_overflow_users' => 0, 'mapping_confidence' => 'AMBIGUOUS',
        ]);
        $row = $this->forensicBody()['forensic_rows'][0];
        DB::table('log_forensic_inbox')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => $window,
            'machine_id' => $this->machine->id, 'shard_index' => 1, 'received_at' => $window,
            'digest' => str_repeat('b', 64), 'report_rows' => json_encode(['forensic_rows' => [$row]]), 'status' => 'pending',
        ]);
        DB::table('log_forensic_state')->where('id', 1)->update(['pending_count' => 1]);
        DB::table('log_user_node_forensic_5m')->insert([
            'window_start_utc' => $window, 'window_end_utc' => '2026-12-01 11:05:00', 'node_id' => $this->node->id,
            'user_id' => 10, 'agent_generation' => 7, 'domain_target_sessions' => 0,
            'mapping_confidence' => 'AMBIGUOUS', 'coverage_state' => 'measured', 'evidence_quality' => 'LOW', 'sampled' => false,
            'port_web' => 0, 'port_dns' => 0, 'port_mail' => 0, 'port_other_low' => 0, 'port_high' => 0, 'port_udp_other' => 0,
            'taxonomy_dial_fail' => 0, 'taxonomy_policy_close' => 0, 'taxonomy_established_close_undifferentiated' => 0,
        ]);
        $counts = app(ForensicInbox::class)->drain(CarbonImmutable::parse('2026-12-01T12:00:00Z'), 1);
        $this->assertSame(1, $counts['conflict']);
        $this->assertSame(7, (int) DB::table('log_user_node_forensic_5m')->value('agent_generation'));
    }

    public function test_f17_integer_estimates_keep_integer_form(): void
    {
        $parsed = $this->parseForensic($this->forensicBody());
        $this->assertSame(5, $parsed['forensic_rows'][0]['dest_ip_est_v4']);
    }

    public function test_f15_f16_recompute_keeps_dropped_ref_and_recomputes(): void
    {
        $window = '2026-12-01 11:00:00';
        DB::table('log_forensic_windows')->insert([
            'node_id' => $this->node->id, 'agent_generation' => 7, 'window_start_utc' => $window,
            'window_end_utc' => '2026-12-01 11:05:00', 'machine_id' => $this->machine->id,
            'header_digest' => str_repeat('a', 64), 'declared_shard_total' => 1, 'received_shard_count' => 1,
            'applied_shard_count' => 1, 'coverage_ratio' => '1.000000', 'coverage_state' => 'measured',
            'observed_connections' => 0, 'dropped_total' => 0, 'dropped_events_ref' => 42, 'sketch_overflow_users' => 0,
            'mapping_confidence' => 'AMBIGUOUS',
        ]);
        DB::table('log_user_node_forensic_5m')->insert([
            'window_start_utc' => $window, 'window_end_utc' => '2026-12-01 11:05:00', 'node_id' => $this->node->id,
            'user_id' => 10, 'agent_generation' => 7, 'domain_target_sessions' => 0,
            'mapping_confidence' => 'AMBIGUOUS', 'coverage_state' => 'measured', 'evidence_quality' => 'LOW', 'sampled' => false,
            'port_web' => 0, 'port_dns' => 0, 'port_mail' => 0, 'port_other_low' => 0, 'port_high' => 0, 'port_udp_other' => 0,
            'taxonomy_dial_fail' => 0, 'taxonomy_policy_close' => 0, 'taxonomy_established_close_undifferentiated' => 0,
        ]);
        app(ForensicInbox::class)->recomputeAffectedWindows($this->node->id, 7, $window);
        $this->assertSame(42, (int) DB::table('log_forensic_windows')->value('dropped_events_ref'));
        $this->assertNotNull(DB::table('log_forensic_windows')->value('m1_fingerprint'));
    }

    public function test_f18_f19_browse_hash_full_sort_and_injective_rendering(): void
    {
        $a = [['u' => 1, 'd' => 'x.test', 'k' => 0, 'f' => 5, 'l' => 9], ['u' => 1, 'd' => 'x.test', 'k' => 0, 'f' => 1, 'l' => 2]];
        $b = array_reverse($a);
        $this->assertSame(BrowseHash::forRows($a), BrowseHash::forRows($b));
        // Two different row sets that render identically under the old rule.
        $set1 = [['u' => 1, 'd' => "a|2|0|3", 'k' => 0, 'f' => 0, 'l' => 0]];
        $set2 = [['u' => 1, 'd' => 'a', 'k' => 2, 'f' => 0, 'l' => 0], ];
        // set2 has different k semantics; use the newline collision instead:
        $setA = [['u' => 1, 'd' => "a\n2|b", 'k' => 0, 'f' => 0, 'l' => 0]];
        $setB = [['u' => 1, 'd' => 'a', 'k' => 0, 'f' => 0, 'l' => 0], ['u' => 2, 'd' => 'b', 'k' => 0, 'f' => 0, 'l' => 0]];
        $this->assertNotSame(BrowseHash::forRows($setA), BrowseHash::forRows($setB));
        $this->assertNotSame(BrowseHash::forRows($set1), BrowseHash::forRows([['u' => 1, 'd' => 'a', 'k' => 0, 'f' => 0, 'l' => 0]]));
    }

    public function test_f23_missing_sha_keys_are_a_clean_mismatch(): void
    {
        config(['log3.browse_nodes' => [['node_id' => $this->node->id, 'enabled_at' => '2026-11-01 00:00:00']]]);
        $payload = [
            'node_id' => $this->node->id, 'hour_start_utc' => CarbonImmutable::parse('2026-12-01T09:00:00Z')->timestamp,
            'part_no' => 1, 'total_parts' => 1, 'total_rows' => 0, 'rows' => [],
        ];
        $result = app(BrowseLogIngest::class)->handle($this->machine, $payload);
        $this->assertSame(422, $result['status']);
        $this->assertSame('part_sha_mismatch', $result['body']['reason']);
    }

    public function test_f24_repair_report_is_capped_and_hours_validated(): void
    {
        config(['log3.browse_nodes' => [['node_id' => $this->node->id, 'enabled_at' => '2026-11-01 00:00:00']]]);
        $hour = CarbonImmutable::parse('2026-12-01T09:00:00Z')->timestamp;
        DB::table('browse_repair_requests')->insert(['node_id' => $this->node->id, 'hour_ts' => $hour, 'created_at' => '2026-12-01 10:00:00']);
        $tooMany = app(BrowseLogIngest::class)->handle($this->machine, [
            'node_id' => $this->node->id, 'repair_unavailable' => range(1, BrowseLogIngest::MAX_REPAIR_UNAVAILABLE_HOURS + 1),
        ]);
        $this->assertSame(422, $tooMany['status']);
        $this->assertDatabaseCount('browse_repair_requests', 1);
        // Unaligned hour must not delete; aligned sealed hour must.
        app(BrowseLogIngest::class)->handle($this->machine, ['node_id' => $this->node->id, 'repair_unavailable' => [$hour + 60]]);
        $this->assertDatabaseCount('browse_repair_requests', 1);
        app(BrowseLogIngest::class)->handle($this->machine, ['node_id' => $this->node->id, 'repair_unavailable' => [$hour]]);
        $this->assertDatabaseCount('browse_repair_requests', 0);
    }

    public function test_f25_old_disputes_stay_open_and_f26_failed_escalation_is_not_reported(): void
    {
        $now = CarbonImmutable::parse('2026-12-01T12:00:00Z');
        $old = $now->subDays(10);
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'agent', 'actor_id' => '1', 'action' => 'ingest', 'target_type' => 'browse_hour',
            'target_id' => $this->node->id . ':' . $now->subHours(3)->timestamp,
            'scope' => json_encode(['outcome' => 'dispute']), 'reason' => null, 'created_at' => $old->toDateTimeString(),
        ]);
        $reconcile = new BrowseReconcile;
        $m = new \ReflectionMethod($reconcile, 'openDisputes');
        $m->setAccessible(true);
        $open = $m->invoke($reconcile, $now);
        $this->assertCount(1, $open);
    }

    public function test_f27_f28_destlog_hash_is_order_independent_and_strict(): void
    {
        $row = [
            'window_start_utc' => '2026-12-01T11:00:00Z', 'node_id' => 1, 'user_id' => 2, 'agent_generation' => 3,
            'dest_domain' => 'a.test', 'dest_ip' => '192.0.2.1', 'dest_port' => 443, 'fact_source' => 'sni_observed',
            'sessions' => 1, 'established' => 1, 'dial_fail' => 0, 'bytes_up' => 1, 'bytes_down' => 2,
            'evidence_quality' => 1, 'overflow' => false, 'omitted_count' => 0, 'category' => '',
        ];
        $row2 = array_merge($row, ['dest_domain' => 'b.test', 'user_id' => 3]);
        $this->assertSame(DestlogHash::forRows([$row, $row2]), DestlogHash::forRows([$row2, $row]));
        $missing = $row;
        unset($missing['sessions']);
        $explicitZero = array_merge($row, ['sessions' => 0]);
        $this->assertNotSame(DestlogHash::forRows([$missing]), DestlogHash::forRows([$explicitZero]));
    }

    public function test_f28_non_array_row_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DestlogHash::forRows(['nope']);
    }

    public function test_f30_f31_f32_f33_entry_mapping_resolver(): void
    {
        $resolver = app(EntryMappingResolver::class);
        $base = [
            'entry_kind' => 'relay_machine', 'group_key' => 'A', 'mapping_version' => 'v1',
            'alias_set' => ['node_ids' => [$this->node->id]], 'effective_from' => '2026-12-01 09:00:00', 'effective_to' => null,
        ];
        $mapping = $resolver->register($base);
        $resolved = $resolver->resolve($this->node->id, '2026-12-01 10:00:00');
        $this->assertSame((int) $mapping->id, (int) $resolved['mapping']->id);
        // Corrupt alias_set row must be skipped, not fatal.
        DB::table('log3_entry_mappings')->insert([
            'mapping_version' => 'bad', 'entry_kind' => 'relay_machine', 'group_key' => 'A', 'alias_set' => '{corrupt',
            'effective_from' => '2026-12-01 09:00:00', 'effective_to' => null, 'status' => 'active',
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
        $resolved2 = $resolver->resolve($this->node->id, '2026-12-01 10:00:00');
        $this->assertSame((int) $mapping->id, (int) $resolved2['mapping']->id);
        // Relative time strings are rejected.
        try {
            $resolver->register(array_merge($base, ['mapping_version' => 'v2', 'effective_from' => 'tomorrow']));
            $this->fail('relative time must be rejected');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        // recordAmbiguous preserves first created_at.
        $resolver->recordAmbiguous($this->node->id, '2026-12-01 10:00:00', 'no_mapping', 7, 11, ['k' => 'v']);
        $first = DB::table('log3_ambiguous_entries')->value('created_at');
        $this->travelTo(CarbonImmutable::parse('2026-12-01T13:00:00Z'));
        $resolver->recordAmbiguous($this->node->id, '2026-12-01 10:00:00', 'no_mapping', 7, 11, ['k' => 'v']);
        $this->assertSame($first, DB::table('log3_ambiguous_entries')->value('created_at'));
        $this->assertDatabaseCount('log3_ambiguous_entries', 1);
    }

    public function test_f26_escalate_reports_delivery_failure(): void
    {
        $failing = new class extends \App\Services\TelegramService {
            public function __construct() {}
            public function sendMessageWithAdmin(string $message, bool $isStaff = false): void { throw new \RuntimeException('telegram down'); }
        };
        $this->app->instance(\App\Services\TelegramService::class, $failing);
        $reconcile = new BrowseReconcile;
        $m = new \ReflectionMethod($reconcile, 'escalate');
        $m->setAccessible(true);
        $this->assertFalse($m->invoke($reconcile, [['node_id' => 1, 'hour_ts' => 1767229200]]));
        $ok = new class extends \App\Services\TelegramService {
            public function __construct() {}
            public function sendMessageWithAdmin(string $message, bool $isStaff = false): void {}
        };
        $this->app->instance(\App\Services\TelegramService::class, $ok);
        $this->assertTrue($m->invoke($reconcile, [['node_id' => 1, 'hour_ts' => 1767229200]]));
    }
}
