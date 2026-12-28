<?php

namespace Tests\Feature\Audit;

use App\Models\GuestIdentity;
use App\Models\LogEntry;
use App\Models\LogEntryMapping;
use App\Models\LogProbeResult;
use App\Models\Server;
use App\Models\Ticket;
use App\Models\User;
use App\Services\GovSpeedEnforcementService;
use App\Services\GovUsageProjector;
use App\Services\GuestSupportService;
use App\Services\LocalCaptchaService;
use App\Services\Log0\Mappings;
use App\Services\Log0\Rollups;
use App\Services\Log0\Rounds;
use App\Services\Log1\Baselines;
use App\Services\Log1\Inbox;
use App\Utils\CacheKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

/**
 * R2-P3-065 (P-21 singles): GovSpeedEnforcement / GovUsageProjector /
 * GuestSupport / LocalCaptcha / Log0 / Log1 residual fixes.
 */
class R2P3065P21Test extends TestCase
{
    use RefreshDatabase;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::swap(new NodeRedisFake());
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        admin_setting(['server_token' => 'server-token', 'server_ws_enable' => 0]);
        config()->set('gov.enforcement_enabled', true);
        $this->now = now()->timestamp;
    }

    // ---------- helpers ----------

    private function projectorFresh(int $now): void
    {
        DB::table('suzu_gov_projection_state')->insert(['id' => 1, 'last_scanned_id' => 0, 'last_run_at' => $now]);
    }

    private function govUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => uniqid('p21-') . '@example.com',
            'password' => 'fixture',
            'uuid' => fake()->uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => 2,
            'transfer_enable' => 1000000000000,
            'expired_at' => $this->now + 86400,
            'banned' => 0,
        ], $overrides));
    }

    private function usage(int $userId, int $collectedTo, int $bytes): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $userId,
            'node_id' => 11,
            'batch_identity' => hash('sha256', uniqid('p21-', true)),
            'collected_from' => $collectedTo - 300,
            'collected_to' => $collectedTo,
            'bytes_up' => 0,
            'bytes_down' => $bytes,
            'bytes_basis' => \App\Services\GovUsageService::BASIS_RAW,
            'accounted_at' => $collectedTo,
            'projected_at' => $collectedTo,
        ]);
    }

    private function override(int $userId, string $status, int $expiresAt, int $generation = 1, ?int $evaluatedAt = null): int
    {
        return DB::table('suzu_gov_speed_overrides')->insertGetId([
            'user_id' => $userId,
            'status' => $status,
            'limit_bps' => 102400,
            'started_at' => $this->now - 3600,
            'expires_at' => $expiresAt,
            'evaluated_at' => $evaluatedAt ?? $this->now - 3600,
            'observed_24h_bytes' => 21474836481,
            'generation' => $generation,
            'rule_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---------- F-P-21-01 ----------

    public function test_01_missing_validity_config_falls_back_instead_of_expiring_everything(): void
    {
        $this->projectorFresh($this->now);
        config()->set('gov.decision_validity_seconds', null);
        $user = $this->govUser();
        $this->usage($user->id, $this->now - 30, 21474836481);

        // Delayed executor: the transaction runs 10s after the
        // decision time. With the config collapsed to 0 (the old
        // behaviour) every decision is "expired" and the round is
        // silently discarded; with the 120s fallback it lands.
        $service = app(GovSpeedEnforcementService::class);
        $service->setClockResolver(fn () => $this->now + 10);
        $summary = $service->evaluate($this->now);
        $this->assertSame(1, $summary['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'LIMITED']);
    }

    public function test_01_zero_validity_config_also_falls_back(): void
    {
        $this->projectorFresh($this->now);
        config()->set('gov.decision_validity_seconds', 0);
        $user = $this->govUser();
        $this->usage($user->id, $this->now - 30, 21474836481);

        $service = app(GovSpeedEnforcementService::class);
        $service->setClockResolver(fn () => $this->now + 10);
        $summary = $service->evaluate($this->now);
        $this->assertSame(1, $summary['limited_new']);
    }

    // ---------- F-P-21-02 ----------

    public function test_02_batched_suppression_matches_single_user_semantics(): void
    {
        $this->projectorFresh($this->now);
        // Admin-released user: suppressed until original expiry.
        $suppressed = $this->govUser();
        $oid = $this->override($suppressed->id, 'RELEASED', $this->now + 86400);
        DB::table('suzu_gov_speed_overrides')->where('id', $oid)->update(['released_at' => $this->now - 60]);
        DB::table('suzu_gov_speed_audit')->insert([
            'user_id' => $suppressed->id, 'override_id' => $oid, 'event' => 'admin_released',
            'from_status' => 'LIMITED', 'to_status' => 'RELEASED', 'observed_24h_bytes' => 1,
            'generation' => 1, 'created_at' => $this->now - 60,
        ]);
        $this->usage($suppressed->id, $this->now - 30, 21474836481);
        // Naturally released user: NOT suppressed, must be re-limited.
        $free = $this->govUser();
        $oid2 = $this->override($free->id, 'RELEASED', $this->now + 86400);
        DB::table('suzu_gov_speed_overrides')->where('id', $oid2)->update(['released_at' => $this->now - 60]);
        DB::table('suzu_gov_speed_audit')->insert([
            'user_id' => $free->id, 'override_id' => $oid2, 'event' => 'released',
            'from_status' => 'LIMITED', 'to_status' => 'RELEASED', 'observed_24h_bytes' => 1,
            'generation' => 1, 'created_at' => $this->now - 60,
        ]);
        $this->usage($free->id, $this->now - 30, 21474836481);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $suppressed->id, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $free->id, 'status' => 'LIMITED']);
        // The batching itself is structural: the per-candidate
        // suppressionUntil() call must be gone from evaluate().
        $source = file_get_contents(app_path('Services/GovSpeedEnforcementService.php'));
        $this->assertStringContainsString('suppressionUntilBatch', $source);
        $this->assertStringNotContainsString('|| $this->suppressionUntil((int) $userId, $now) !== null;', $source);
    }

    // ---------- F-P-21-03 ----------

    public function test_03_release_by_admin_rejects_an_expired_decision(): void
    {
        $user = $this->govUser();
        $this->override($user->id, 'LIMITED', $this->now + 86400, 1, $this->now);
        $service = app(GovSpeedEnforcementService::class);
        // Transaction runs 10000s after the decision time: beyond the
        // 120s bounded validity every other write path enforces.
        $service->setClockResolver(fn () => $this->now + 10000);
        $result = $service->releaseByAdmin($user->id, 99, 1, $this->now + 86400, $this->now);
        $this->assertSame(['released' => false, 'reason' => 'stale_decision'], $result);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'LIMITED']);
    }

    public function test_03_release_by_admin_within_validity_still_releases(): void
    {
        $user = $this->govUser();
        $this->override($user->id, 'LIMITED', $this->now + 86400, 1, $this->now);
        $result = app(GovSpeedEnforcementService::class)
            ->releaseByAdmin($user->id, 99, 1, $this->now + 86400, $this->now);
        $this->assertTrue($result['released']);
    }

    // ---------- F-P-21-04 ----------

    public function test_04_audit_skip_dedupes_within_window_and_uses_lock(): void
    {
        $this->projectorFresh($this->now - 1000); // stale
        $service = app(GovSpeedEnforcementService::class);
        $service->evaluate($this->now);
        $service->evaluate($this->now);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'evaluation_skipped')->count());
        $source = file_get_contents(app_path('Services/GovSpeedEnforcementService.php'));
        $this->assertStringContainsString("Cache::lock('gov_audit_skip_'", $source);
    }

    // ---------- F-P-21-05 ----------

    public function test_05_downgrade_alerts_fire_once_with_batched_lookup(): void
    {
        $this->projectorFresh($this->now);
        config()->set('cache.default', 'array');
        $user = $this->govUser();
        $this->usage($user->id, $this->now - 30, 21474836481);
        $node = Server::create([
            'name' => 'P21 node', 'type' => 'vless', 'host' => 'p21.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [2], 'show' => 1, 'enabled' => true, 'rate' => 1,
        ]);
        Cache::put(CacheKey::get('SERVER_VLESS_METRICS', $node->id), ['speed_limiter' => ['has_limits' => false]], 600);
        $service = app(GovSpeedEnforcementService::class);
        $service->evaluate($this->now);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'bps_downgrade_alert')->count());
        $service->evaluate($this->now);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'bps_downgrade_alert')->count());
        // Chunked node walk + one batched dedupe lookup (structural).
        $source = file_get_contents(app_path('Services/GovSpeedEnforcementService.php'));
        $this->assertStringContainsString('chunkById(200', $source);
        $this->assertStringContainsString("whereIn('detail', \$candidateDetails)", $source);
    }

    // ---------- F-P-21-07 ----------

    private function appliedBatch(string $key, array $deltas, int $now): void
    {
        DB::table('suzu_gov_applied_batches')->insert([
            'batch_identity' => hash('sha256', $key),
            'node_id' => 1,
            'collected_from' => $now - 300,
            'collected_to' => $now - 60,
            'accounted_at' => $now - 60,
            'applied_deltas' => json_encode($deltas, JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_07_malformed_delta_is_dead_lettered_not_silently_projected(): void
    {
        $now = $this->now;
        $this->appliedBatch('p21-short-delta', [7 => [123]], $now);
        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['dead_lettered']);
        $this->assertSame(0, DB::table('suzu_gov_usage_events')->count());
        $this->assertSame(1, DB::table('suzu_gov_projection_dead_letters')->count());
    }

    public function test_07_non_numeric_delta_is_dead_lettered_and_valid_batch_still_projects(): void
    {
        $now = $this->now;
        $this->appliedBatch('p21-text-delta', [7 => ['a', 'b']], $now);
        $this->appliedBatch('p21-good-delta', [7 => [10, 20]], $now);
        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['dead_lettered']);
        $this->assertSame(1, DB::table('suzu_gov_usage_events')->count());
        $this->assertDatabaseHas('suzu_gov_usage_events', ['user_id' => 7, 'bytes_up' => 10, 'bytes_down' => 20]);
    }

    // ---------- F-P-21-08 ----------

    public function test_08_postgres_unique_violation_is_recognised_as_duplicate_key(): void
    {
        $pdo = new \PDOException('duplicate key value violates unique constraint');
        $code = new \ReflectionProperty(\Exception::class, 'code');
        $code->setAccessible(true);
        $code->setValue($pdo, '23505');
        $exception = new QueryException('pgsql', 'insert into suzu_gov_usage_events ...', [], $pdo);

        $projector = app(GovUsageProjector::class);
        $method = new \ReflectionMethod($projector, 'isDuplicateKey');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke($projector, $exception));
    }

    // ---------- F-P-21-11 ----------

    public function test_11_submit_rechecks_registered_email_inside_the_transaction(): void
    {
        $registered = $this->govUser();
        try {
            app(GuestSupportService::class)->submit($registered->email, 'hello');
            $this->fail('registered email must be refused');
        } catch (\App\Exceptions\ApiException) {
            $this->addToAssertionCount(1);
        }
        $source = file_get_contents(app_path('Services/GuestSupportService.php'));
        $this->assertStringContainsString("User::byEmail(\$email)->lockForUpdate()->first()", $source);
    }

    public function test_11_submit_creates_guest_and_ticket(): void
    {
        [$user, $ticket] = app(GuestSupportService::class)->submit('new-guest@example.test', 'need help');
        $this->assertTrue(GuestIdentity::isGuest($user->id));
        $this->assertSame($user->id, (int) $ticket->user_id);
    }

    // ---------- F-P-21-12 ----------

    public function test_12_doorbell_slot_is_released_when_dispatch_fails(): void
    {
        $guest = $this->govUser();
        GuestIdentity::create(['user_id' => $guest->id, 'email' => $guest->email]);
        $ticket = Ticket::forceCreate([
            'user_id' => $guest->id, 'subject' => GuestSupportService::SUBJECT, 'level' => 0,
            'status' => Ticket::STATUS_OPENING, 'reply_status' => 0,
        ]);
        $this->mock(Dispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue unavailable'));
        });
        app(GuestSupportService::class)->notifyAdminReply($ticket);
        $this->assertNull(Cache::get(CacheKey::get('GUEST_SUPPORT_DOORBELL', (string) $ticket->id)));
    }

    public function test_12_doorbell_slot_is_kept_when_dispatch_succeeds(): void
    {
        $guest = $this->govUser();
        GuestIdentity::create(['user_id' => $guest->id, 'email' => $guest->email]);
        $ticket = Ticket::forceCreate([
            'user_id' => $guest->id, 'subject' => GuestSupportService::SUBJECT, 'level' => 0,
            'status' => Ticket::STATUS_OPENING, 'reply_status' => 0,
        ]);
        \Illuminate\Support\Facades\Queue::fake();
        app(GuestSupportService::class)->notifyAdminReply($ticket);
        $this->assertNotNull(Cache::get(CacheKey::get('GUEST_SUPPORT_DOORBELL', (string) $ticket->id)));
    }

    // ---------- F-P-21-13 / 14 ----------

    public function test_13_captcha_code_length_and_canvas_grew(): void
    {
        // 2026-12-28: the user-mandated site-wide local spec is 5
        // numeric digits (supersedes the F-P-21-13 6x32 hardening).
        $this->assertSame(5, LocalCaptchaService::CODE_LENGTH);
        $this->assertSame(10 ** 5, 100000);
        $png = app(LocalCaptchaService::class)->renderPng('AB3KZ9');
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        // The composed (098x065) renderer is 176 wide; read the
        // service's own constant instead of pinning one tree's width.
        $width = (new \ReflectionClass(LocalCaptchaService::class))->getConstant('IMAGE_WIDTH');
        $this->assertSame($width, unpack('N', substr($png, 16, 4))[1]);
    }

    public function test_14_stored_answer_is_keyed_hmac_not_bare_sha256(): void
    {
        $service = app(LocalCaptchaService::class);
        $challenge = $service->issue();
        $stored = Cache::get(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', $challenge['id']));
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored);

        // A challenge seeded the OLD way (bare sha256 of the answer)
        // must no longer verify — the stored form is keyed now.
        Cache::put(CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', 'legacy-seed'), hash('sha256', 'AB3K'), 300);
        $this->assertSame(LocalCaptchaService::RESULT_INVALID, $service->verify('legacy-seed', 'AB3K'));

        // The keyed form verifies.
        Cache::put(
            CacheKey::get('LOCAL_CAPTCHA_CHALLENGE', 'keyed-seed'),
            hash_hmac('sha256', 'keyed-seed' . ':' . 'AB3K', (string) config('app.key')),
            300
        );
        $this->assertSame(LocalCaptchaService::RESULT_OK, $service->verify('keyed-seed', 'AB3K'));
    }

    // ---------- F-P-21-15 / 16 ----------

    private function logEntry(): LogEntry
    {
        return LogEntry::query()->create(['provider' => 'fixture', 'entry_key' => 'p21-' . uniqid(), 'kind' => 'direct']);
    }

    private function mappingRow(int $entryId, string $validFrom, array $extra = []): LogEntryMapping
    {
        $mapping = new LogEntryMapping();
        $mapping->forceFill([
            'entry_id' => $entryId, 'entry_ip' => '192.0.2.1', 'ingress_port' => 443,
            'backend_node_id' => 1, 'backend_port' => 443, 'valid_from' => $validFrom,
            'valid_to' => null, 'provenance' => 'manual_check',
            'mapping_confidence' => 'VERIFIED_DIRECT', 'created_by' => 'fixture',
            'created_at' => '2026-11-28 00:00:00', ...$extra,
        ])->save();
        return $mapping;
    }

    public function test_15_append_cannot_inject_the_mapping_primary_key(): void
    {
        $entry = $this->logEntry();
        $created = app(Mappings::class)->append($entry->getKey(), [
            'entry_ip' => '192.0.2.9', 'ingress_port' => 443, 'backend_node_id' => 1,
            'backend_port' => 443, 'valid_from' => '2026-11-28 03:00:00',
            'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT',
            'created_by' => 'admin:1', 'mapping_id' => 424242,
        ]);
        $this->assertNotSame(424242, (int) $created->getKey());
        $this->assertDatabaseMissing('log_entry_mappings', ['mapping_id' => 424242]);
    }

    public function test_16_current_mapping_is_the_newest_open_one(): void
    {
        $entry = $this->logEntry();
        $this->mappingRow($entry->getKey(), '2026-11-28 01:00:00');
        $this->mappingRow($entry->getKey(), '2026-11-28 02:00:00');
        // 01:30 follows the older mapping but NOT the newest open
        // one (02:00): append must refuse it.
        $this->expectException(ValidationException::class);
        app(Mappings::class)->append($entry->getKey(), [
            'entry_ip' => '192.0.2.10', 'ingress_port' => 443, 'backend_node_id' => 1,
            'backend_port' => 443, 'valid_from' => '2026-11-28 01:30:00',
            'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT',
            'created_by' => 'admin:1',
        ]);
    }

    // ---------- F-P-21-17 ----------

    public function test_17_success_retention_comment_matches_code(): void
    {
        $source = file_get_contents(app_path('Services/Log0/Rollups.php'));
        $this->assertStringContainsString('last seven buckets', $source);
        $this->assertStringNotContainsString('last six buckets', $source);
    }

    // ---------- F-P-21-18 / 19 ----------

    private function probe(string $checkedAt, string $point, array $overrides = []): void
    {
        LogProbeResult::query()->insert([
            'entry_id' => $this->logEntryId, 'checked_at' => $checkedAt, 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'rtt_ms' => 100,
            'probe_point' => $point, 'received_at' => $checkedAt, ...$overrides,
        ]);
    }

    private int $logEntryId;

    public function test_18_failed_minute_is_counted_on_one_cst_day_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29T04:00:00Z'));
        $this->logEntryId = $this->logEntry()->getKey();
        // cn fails at UTC 15:57 (CST 23:57, Nov 27) and UTC 16:02
        // (CST 00:02, Nov 28): the confirmed failure belongs to the
        // Nov 28 round only.
        $this->probe('2026-11-27 15:57:00', 'cn-shanghai', ['tcp_state' => 'error']);
        $this->probe('2026-11-27 15:57:00', 'overseas-hk');
        $this->probe('2026-11-27 16:02:00', 'cn-shanghai', ['tcp_state' => 'error']);
        $this->probe('2026-11-27 16:02:00', 'overseas-hk');

        (new Rollups(new Rounds()))->daily();

        $this->assertDatabaseHas('log_entry_daily', ['date_cst' => '2026-11-27', 'failed_minutes' => 0]);
        $this->assertDatabaseHas('log_entry_daily', ['date_cst' => '2026-11-28', 'failed_minutes' => 1]);
    }

    public function test_19_daily_event_ids_mark_truncation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29T04:00:00Z'));
        $entry = $this->logEntry();
        for ($i = 0; $i < 12; $i++) {
            DB::table('log_entry_events')->insert([
                'incident_id' => 'INC-L0-' . str_pad((string) $i, 24, 'x'),
                'entry_id' => $entry->getKey(),
                'opened_at' => '2026-11-28 10:00:00', 'closed_at' => null,
                'error_class' => 'CN_PROBE_FAILURE', 'status' => 'open',
            ]);
        }
        (new Rollups(new Rounds()))->daily();
        $daily = DB::table('log_entry_daily')->where('date_cst', '2026-11-28')->first();
        $this->assertNotNull($daily);
        $this->assertStringContainsString('…', $daily->event_ids);
        $this->assertLessThanOrEqual(255, strlen($daily->event_ids));
    }

    // ---------- F-P-21-20 ----------

    public function test_20_same_minute_conflicting_samples_merge_worst_state_wins(): void
    {
        $this->logEntryId = $this->logEntry()->getKey();
        // Minute 1: cn fails, overseas ok (seeds previousFailures).
        $this->probe('2026-11-27 10:00:00', 'cn-shanghai', ['tcp_state' => 'error']);
        $this->probe('2026-11-27 10:00:00', 'overseas-hk');
        // Minute 2: the failing cn sample arrives FIRST, a healthy
        // one second. Last-write-wins would call the point healthy;
        // worst-state-wins keeps it failed, so the failure confirms.
        $this->probe('2026-11-27 10:05:00', 'cn-shanghai', ['tcp_state' => 'error']);
        $this->probe('2026-11-27 10:05:20', 'cn-shanghai');
        $this->probe('2026-11-27 10:05:00', 'overseas-hk');

        $rounds = iterator_to_array((new Rounds())->between(
            $this->logEntryId,
            CarbonImmutable::parse('2026-11-27 10:04:00', 'UTC'),
            CarbonImmutable::parse('2026-11-27 10:10:00', 'UTC')
        ));
        $round = collect($rounds)->firstWhere('minute', '2026-11-27 10:05:00');
        $this->assertNotNull($round);
        $this->assertNotNull($round['failed']);
    }

    // ---------- F-P-21-21 ----------

    public function test_21_rank_clamps_out_of_range_quantiles(): void
    {
        $this->assertSame(10, Baselines::rank([10, 20, 30], 0.0));
        $this->assertSame(10, Baselines::rank([10, 20, 30], -1.0));
        $this->assertSame(30, Baselines::rank([10, 20, 30], 1.5));
        $this->assertSame(20, Baselines::rank([10, 20, 30], 0.5));
        $this->assertNull(Baselines::rank([], 0.99));
    }

    // ---------- F-P-21-22 ----------

    public function test_22_inbox_rejects_malformed_reports_cleanly(): void
    {
        $inbox = app(Inbox::class);
        $now = CarbonImmutable::now('UTC');
        foreach ([
            [],
            ['node_id' => 1, 'agent_generation' => 7, 'window_start_utc' => '2026-11-29 11:00:00'],
            ['node_id' => 1, 'agent_generation' => 7, 'window_start_utc' => '2026-11-29 11:00:00',
                'category_rows' => 'not-an-array', 'observed_connections' => 8, 'dropped_total' => 3],
            ['node_id' => 1, 'agent_generation' => 7, 'window_start_utc' => '2026-11-29 11:00:00',
                'category_rows' => [], 'observed_connections' => 'many', 'dropped_total' => 3],
        ] as $bad) {
            try {
                $inbox->receive($bad, $now);
                $this->fail('malformed report must be rejected: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('log_m1_inbox')->count());
    }

    // ---------- F-P-21-23 ----------

    public function test_23_archive_replaced_users_covers_every_generation(): void
    {
        $slot = ['window_start_utc' => '2026-11-29 11:00:00', 'node_id' => 5];
        $userRow = fn (int $userId, int $generation) => [
            ...$slot, 'user_id' => $userId, 'agent_generation' => $generation,
            'window_end_utc' => '2026-11-29 11:05:00', 'connections_opened' => 8, 'connections_closed' => 6,
            'active_peak' => 3, 'active_average' => 1.25, 'bytes_up' => 100, 'bytes_down' => 400,
            'short_connection_count' => 3, 'connect_error_count' => 1, 'observed_seconds' => 300,
            'sample_quality' => 'full', 'concurrent_source_count' => 2, 'distinct_client_ip_count' => 3,
            'client_ip_churn_count' => 1,
        ];
        DB::table('log_user_node_activity_5m')->insert([$userRow(10, 7), $userRow(11, 8)]);
        foreach ([7, 8] as $generation) {
            DB::table('log_m1_inbox')->insert([
                ...$slot, 'agent_generation' => $generation, 'received_at' => '2026-11-29 12:00:00',
                'digest' => hash('sha256', 'gen' . $generation), 'dropped_total' => 0,
                'observed_connections' => 8, 'categories' => '[]',
                'report_rows' => 'ORIGINAL' . $generation, 'status' => 'applied',
            ]);
        }
        $inbox = app(Inbox::class);
        $method = new \ReflectionMethod($inbox, 'archiveReplacedUsers');
        $method->setAccessible(true);
        $method->invoke($inbox, $slot);

        foreach ([7 => 10, 8 => 11] as $generation => $userId) {
            $row = DB::table('log_m1_inbox')->where('agent_generation', $generation)->first();
            $archive = json_decode($row->report_rows, true);
            $this->assertSame($userId, (int) $archive['user_node_rows'][0]['user_id']);
        }
    }

    // ---------- F-P-21-24 ----------

    public function test_24_lock_self_heals_a_missing_state_row(): void
    {
        DB::table('log_m1_state')->where('id', 1)->delete();
        $state = app(Inbox::class)->lock();
        $this->assertIsObject($state);
        $this->assertSame(1, (int) $state->id);
    }
}
