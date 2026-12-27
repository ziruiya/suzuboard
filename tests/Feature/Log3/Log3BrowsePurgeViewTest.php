<?php

namespace Tests\Feature\Log3;

use App\Models\User;
use App\Services\Log3\RetentionPurge;
use App\Services\TelegramService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Log3BrowsePurgeViewTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $this->travelTo($this->now);
    }

    private function dest(string $dest, int $kind = 0): int
    {
        return DB::table('browse_dests')->insertGetId(['dest' => $dest, 'kind' => $kind]);
    }

    private function fact(int $userId, int $hourTs, int $destId): void
    {
        DB::table('browse_facts')->insert([
            'user_id' => $userId, 'hour_ts' => $hourTs, 'dest_id' => $destId,
            'first_off' => 10, 'last_off' => 20,
        ]);
    }

    private function latestPurgeScope(): array
    {
        $row = DB::table('log3_access_audit')->where('actor_id', 'log3:purge-retention')
            ->orderByDesc('id')->first();

        return json_decode($row->scope, true);
    }

    // SS7 boundary: facts die strictly before the exact-moment cutoff;
    // the ingest ledger dies 24h later still; orphan destinations are
    // swept; stale staging is reaped and reported to the reconcile.
    public function test_purge_browse_scope_boundaries(): void
    {
        $cutoff = $this->now->timestamp - 30 * 86400; // retention default 30d (2026-12-16 ruling)
        $destOld = $this->dest('old.example');
        $destKept = $this->dest('kept.example');
        $destEdge = $this->dest('edge.example');
        $this->fact(42, $cutoff - 3600, $destOld);
        $this->fact(42, $cutoff, $destEdge);
        $this->fact(42, $cutoff + 3600, $destKept);

        DB::table('browse_ingest_log')->insert([
            ['node_id' => 7, 'hour_ts' => $cutoff - 86400 - 3600, 'row_count' => 1, 'payload_sha' => str_repeat('a', 64), 'received_at' => $this->now->timestamp],
            ['node_id' => 7, 'hour_ts' => $cutoff - 86400 + 3600, 'row_count' => 1, 'payload_sha' => str_repeat('b', 64), 'received_at' => $this->now->timestamp],
        ]);
        DB::table('browse_stage_parts')->insert([
            'node_id' => 7, 'hour_ts' => $cutoff - 3600, 'part_no' => 1, 'part_sha' => str_repeat('c', 64),
            'total_parts' => 2, 'total_rows' => 5, 'full_sha' => str_repeat('d', 64),
            'received_at' => $this->now->timestamp - 73 * 3600,
        ]);
        DB::table('browse_stage_rows')->insert([
            'node_id' => 7, 'hour_ts' => $cutoff - 3600, 'user_id' => 42, 'dest' => 'staged.example',
            'kind' => 0, 'first_off' => 0, 'last_off' => 1,
        ]);
        DB::table('browse_stage_parts')->insert([
            'node_id' => 7, 'hour_ts' => $cutoff + 3600, 'part_no' => 1, 'part_sha' => str_repeat('e', 64),
            'total_parts' => 2, 'total_rows' => 5, 'full_sha' => str_repeat('f', 64),
            'received_at' => $this->now->timestamp - 3600,
        ]);

        $result = app(RetentionPurge::class)->purge($this->now);

        $this->assertSame(1, $result['deleted']['browse_facts']);
        $this->assertSame(1, $result['deleted']['browse_ingest_log']);
        $this->assertSame(1, $result['deleted']['browse_dests']);
        $this->assertSame(1, $result['deleted']['browse_stage_parts']);
        $this->assertSame(1, $result['deleted']['browse_stage_rows']);
        $this->assertDatabaseHas('browse_facts', ['hour_ts' => $cutoff]);
        $this->assertDatabaseHas('browse_facts', ['hour_ts' => $cutoff + 3600]);
        $this->assertDatabaseMissing('browse_dests', ['dest' => 'old.example']);
        $this->assertDatabaseHas('browse_dests', ['dest' => 'kept.example']);
        $this->assertDatabaseHas('browse_stage_parts', ['hour_ts' => $cutoff + 3600]);

        $scope = $this->latestPurgeScope();
        $this->assertSame(
            [['node_id' => 7, 'hour_ts' => $cutoff - 3600]],
            $scope['reconcile']['stage_orphans'],
        );
    }

    // SS7.1: the expected grid diff produces gaps; a gap still open in
    // the next round escalates over the watcher channel; filling the
    // gap makes it disappear from the following round.
    public function test_reconcile_gaps_escalate_on_second_round_and_clear_when_filled(): void
    {
        config(['log3.browse_nodes' => [
            ['node_id' => 7, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
        $telegram = new class extends TelegramService {
            /** @var list<string> */
            public array $sent = [];

            public function __construct()
            {
            }

            public function sendMessageWithAdmin(string $message, bool $isStaff = false): void
            {
                $this->sent[] = $message;
            }
        };
        $this->app->instance(TelegramService::class, $telegram);

        // F-TP-08-01: the expected grid is recomputed here from the
        // documented reconcile rules (BrowseReconcile docblock: rolling
        // 48h window, 2h enablement grace, first accountable hour is the
        // later of the window start and the grace-shifted enablement,
        // hours counted only once fully ended) instead of pinning the
        // resulting counts as magic numbers coupled to the fixture's
        // enabled_at/now pair.
        $enabledAt = CarbonImmutable::parse('2026-12-08 00:00:00', 'UTC');
        $windowStart = $this->now->subHours(48)->timestamp;
        $firstHour = max(
            $windowStart - ($windowStart % 3600),
            (int) (floor(($enabledAt->timestamp + 7200) / 3600) * 3600),
        );
        $expectedGaps = [];
        for ($h = $firstHour; $h + 3600 <= $this->now->timestamp; $h += 3600) {
            $expectedGaps[] = ['node_id' => 7, 'hour_ts' => $h];
        }
        $expectedGapNodes24h = count(array_unique(array_column(array_filter(
            $expectedGaps,
            fn (array $gap): bool => $gap['hour_ts'] >= $this->now->timestamp - 86400,
        ), 'node_id')));

        $purge = app(RetentionPurge::class);
        $first = $purge->purge($this->now);
        $this->assertSame($expectedGaps, $first['reconcile']['gaps']);
        $this->assertSame(count($expectedGaps), $first['reconcile']['gap_count']);
        $this->assertSame($expectedGapNodes24h, $first['reconcile']['gap_nodes_24h']);
        $this->assertFalse($first['reconcile']['escalated']);
        $this->assertCount(0, $telegram->sent);

        $second = $purge->purge($this->now);
        $this->assertSame(count($expectedGaps), $second['reconcile']['gap_count']);
        $this->assertTrue($second['reconcile']['escalated']);
        $this->assertCount(1, $telegram->sent);
        $this->assertStringContainsString('node 7', $telegram->sent[0]);

        // Fill every expected hour; the next round is clean.
        $firstHour = CarbonImmutable::parse('2026-12-09T12:00:00Z')->timestamp;
        $rows = [];
        for ($h = $firstHour; $h + 3600 <= $this->now->timestamp; $h += 3600) {
            $rows[] = ['node_id' => 7, 'hour_ts' => $h, 'row_count' => 1,
                'payload_sha' => str_repeat('a', 64), 'received_at' => $this->now->timestamp];
        }
        DB::table('browse_ingest_log')->insert($rows);
        $third = $purge->purge($this->now);
        $this->assertSame(0, $third['reconcile']['gap_count']);
    }

    // F-TP-08-01 (grace branch): with a recently enabled node the 2h
    // enablement grace is the binding constraint on the first
    // accountable hour (in the long-enabled scenario above, the 48h
    // window start binds instead and the grace is unobservable).
    public function test_reconcile_grace_period_defers_accountability(): void
    {
        config(['log3.browse_nodes' => [
            ['node_id' => 7, 'enabled_at' => '2026-12-11 02:30:00'],
        ]]);
        $result = app(RetentionPurge::class)->purge($this->now);
        // First accountable hour = floor((02:30 + 2h) to the hour) =
        // 04:00; accountable hours are 04:00..11:00 inclusive = 8.
        $expected = [];
        for ($h = CarbonImmutable::parse('2026-12-11T04:00:00Z')->timestamp;
             $h + 3600 <= $this->now->timestamp; $h += 3600) {
            $expected[] = ['node_id' => 7, 'hour_ts' => $h];
        }
        $this->assertCount(8, $expected);
        $this->assertSame($expected, $result['reconcile']['gaps']);
        $this->assertSame(8, $result['reconcile']['gap_count']);
    }

    // P2-1 (review 2026-12-11): a dispute stays visible in the
    // reconcile segment until a genuine re-application lands AFTER
    // the dispute. The originally applied ingest_log row predates
    // the dispute by definition and must not clear it; a repair that
    // deletes the ledger row without a re-push must not clear it
    // either; a fresh dispute after a re-application reopens it.
    public function test_reconcile_disputes_stay_open_until_reapplied_after_dispute(): void
    {
        config(['log3.browse_nodes' => [
            ['node_id' => 7, 'enabled_at' => '2026-12-08 00:00:00'],
        ]]);
        $hour = CarbonImmutable::parse('2026-12-11T09:00:00Z')->timestamp;
        $appliedAt = $this->now->subHours(3)->timestamp;
        $disputeAt = $this->now->subHours(2);
        $reappliedAt = $this->now->subHour()->timestamp;

        $dispute = function (CarbonImmutable $at) use ($hour): void {
            DB::table('log3_access_audit')->insert([
                'actor_type' => 'agent', 'actor_id' => '1', 'action' => 'ingest',
                'target_type' => 'browse_hour', 'target_id' => '7:' . $hour,
                'scope' => json_encode(['outcome' => 'dispute', 'node_id' => 7]),
                'reason' => null, 'created_at' => $at->toDateTimeString(),
            ]);
        };
        $apply = function (int $receivedAt) use ($hour): void {
            DB::table('browse_ingest_log')->insert([
                'node_id' => 7, 'hour_ts' => $hour, 'row_count' => 1,
                'payload_sha' => str_repeat('a', 64), 'received_at' => $receivedAt,
            ]);
        };
        $purge = app(RetentionPurge::class);
        $open = [['node_id' => 7, 'hour_ts' => $hour]];

        // Applied, then disputed: the pre-dispute ledger row must not
        // clear the dispute.
        $apply($appliedAt);
        $dispute($disputeAt);
        $this->assertSame($open, $purge->purge($this->now)['reconcile']['disputes']);

        // Repair deletes the ledger row, but nothing is re-pushed
        // yet: still open.
        DB::table('browse_ingest_log')->where('node_id', 7)->where('hour_ts', $hour)->delete();
        $this->assertSame($open, $purge->purge($this->now)['reconcile']['disputes']);

        // Genuine re-application after the dispute clears it.
        $apply($reappliedAt);
        $this->assertSame([], $purge->purge($this->now)['reconcile']['disputes']);

        // A fresh dispute after that re-application reopens the hour.
        $dispute($this->now->subMinutes(30));
        $this->assertSame($open, $purge->purge($this->now)['reconcile']['disputes']);
    }

    // ---- View page (SS6) ----

    private function pageUrl(): string
    {
        return '/' . admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())) . '/suzu-browse-log';
    }

    private function makeAdmin(bool $whitelisted = true): User
    {
        // F-TP-08-02: fixture credentials are generated per run; no
        // deterministic credential-shaped strings live in the repo.
        $admin = User::forceCreate([
            'uuid' => 'browse-admin-' . ($whitelisted ? 'wl' : 'no'),
            'token' => 'fixture-' . bin2hex(random_bytes(16)),
            'email' => 'browse-admin-' . ($whitelisted ? 'wl' : 'no') . '@example.test',
            'password' => 'fixture-' . bin2hex(random_bytes(16)), 'is_admin' => 1,
        ]);
        Sanctum::actingAs($admin);
        if ($whitelisted) {
            DB::table('v2_settings')->updateOrInsert(
                ['name' => 'log3_investigation_admin_ids'],
                ['value' => (string) $admin->id],
            );
        }

        return $admin;
    }

    private function seedFacts(): User
    {
        $user = User::forceCreate([
            'uuid' => 'browse-user', 'token' => 'fixture-' . bin2hex(random_bytes(16)),
            'email' => 'watcher@example.test', 'password' => 'fixture-' . bin2hex(random_bytes(16)), 'is_admin' => 0,
        ]);
        $planId = DB::table('v2_plan')->insertGetId([
            'group_id' => 1, 'transfer_enable' => 100, 'name' => 'SVIP年付',
            'created_at' => $this->now->timestamp, 'updated_at' => $this->now->timestamp,
        ]);
        DB::table('v2_user')->where('id', $user->id)->update([
            'plan_id' => $planId, 'expired_at' => $this->now->addDays(30)->timestamp,
        ]);
        $destId = $this->dest('video.example');
        $ipDestId = $this->dest('203.0.113.7:8443', 1);
        // JST 2026-12-11 10:15:30-10:16:00 == UTC 01:15:30, hour 01:00Z.
        $hour = CarbonImmutable::parse('2026-12-11T01:00:00Z')->timestamp;
        $this->fact($user->id, $hour, $destId);
        DB::table('browse_facts')->where('dest_id', $destId)
            ->update(['first_off' => 930, 'last_off' => 960]);
        $this->fact($user->id, $hour, $ipDestId);

        return $user;
    }

    public function test_page_landing_renders_form_without_query(): void
    {
        $this->makeAdmin();
        // DB-06 rework: the layout stamps the uifix stylesheet with
        // UpdateService::getCurrentVersion(). Pin the page against the
        // checkout's own ground truth -- not via UpdateService (the
        // very service the page uses, F-TP-08-03).
        $head = trim((string) Process::path(base_path())->run('git rev-parse HEAD')->output());
        $this->assertNotSame('', $head);
        // Merge composition (F-P-33-12): UpdateService no longer derives
        // the stamp from today's date. It reports the externally stamped
        // commit date + HEAD hash when a CURRENT_VERSION_DATE stamp
        // exists, and otherwise falls back to the release version in
        // config/app.php. Derive the expectation from those same ground
        // truths read directly (git + the config file), never via the
        // service under test.
        $stampedDate = \Illuminate\Support\Facades\Cache::get(\App\Services\UpdateService::CACHE_VERSION_DATE);
        if (is_string($stampedDate) && $stampedDate !== '') {
            $expectedVersion = $stampedDate . '-' . substr($head, 0, 7);
        } else {
            $configSource = (string) file_get_contents(config_path('app.php'));
            $this->assertSame(1, preg_match("/'version'\\s*=>\\s*'([^']+)'/", $configSource, $m));
            $expectedVersion = $m[1];
        }
        $this->get($this->pageUrl())
            ->assertOk()
            ->assertSee('浏览记录')
            ->assertSee('访问理由')
            ->assertSee('/suzu-assets/suzu-uifix.css?v=' . $expectedVersion, false);
    }

    public function test_page_query_requires_reason(): void
    {
        $this->makeAdmin();
        $this->get($this->pageUrl() . '?submitted=1&from=2026-12-11&to=2026-12-11')
            ->assertOk()->assertSee('reason parameter is required', false);
        $this->assertDatabaseCount('log3_access_audit', 0);
    }

    public function test_page_query_denied_for_non_whitelisted_admin(): void
    {
        $this->makeAdmin(false);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'], ['value' => '999999']);
        // F-TP-08-04: seed rows the query would return if the gate were
        // bypassed, then pin the full rejection contract: 403, no view
        // audit row written, and no browse data in the response body.
        $this->seedFacts();
        $this->get($this->pageUrl() . '?submitted=1&reason=check&from=2026-12-11&to=2026-12-11')
            ->assertStatus(403)
            ->assertDontSee('video.example')
            ->assertDontSee('watcher@example.test')
            ->assertDontSee('203.0.113.7:8443');
        $this->assertDatabaseCount('log3_access_audit', 0);
    }

    public function test_page_query_returns_rows_and_writes_audit(): void
    {
        $this->makeAdmin();
        $user = $this->seedFacts();
        $response = $this->get($this->pageUrl() . '?submitted=1&reason=night+check&from=2026-12-11&to=2026-12-11');
        $response->assertOk()
            ->assertSee('video.example')
            ->assertSee('watcher@example.test')
            ->assertSee('203.0.113.7:8443')
            ->assertSee('无域名')
            ->assertDontSee('次数');
        $this->assertDatabaseHas('log3_access_audit', [
            'action' => 'view', 'target_type' => 'browse_log', 'reason' => 'night check',
        ]);

        // Destination keyword filter narrows to the matching dest only.
        $filtered = $this->get($this->pageUrl() . '?submitted=1&reason=night+check&from=2026-12-11&to=2026-12-11&dest=video');
        $filtered->assertOk()->assertSee('video.example')->assertDontSee('203.0.113.7:8443');
    }

    public function test_page_timeline_mode_groups_by_day_with_user_card(): void
    {
        $this->makeAdmin();
        $user = $this->seedFacts();
        $response = $this->get($this->pageUrl() . '?submitted=1&reason=night+check&from=2026-12-11&to=2026-12-11&user=' . $user->id);
        $response->assertOk()
            ->assertSee('SVIP年付')
            ->assertSee('2026-12-11 · 2 个目的地')->assertDontSee('次数')->assertDontSee(' · 共 ');
        $result = $response->viewData('result');
        $this->assertArrayNotHasKey('show_hits', $result);
        $day = $result['days']['2026-12-11'];
        $this->assertArrayNotHasKey('hits', $day);
        foreach ($day['rows'] as $row) {
            $this->assertObjectNotHasProperty('hits', $row);
        }
    }

    public function test_list_result_omits_counts(): void
    {
        $this->makeAdmin();
        $this->seedFacts();
        $response = $this->get($this->pageUrl() . '?submitted=1&reason=night+check&from=2026-12-11&to=2026-12-11');
        $response->assertOk()->assertSee('video.example')->assertDontSee('次数');
        $result = $response->viewData('result');
        $this->assertArrayNotHasKey('show_hits', $result);
        foreach ($result['rows'] as $row) {
            $this->assertObjectNotHasProperty('hits', $row);
        }
    }
}
