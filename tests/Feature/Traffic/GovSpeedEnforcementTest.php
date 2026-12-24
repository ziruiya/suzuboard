<?php

namespace Tests\Feature\Traffic;

use App\Models\Server;
use App\Models\User;
use App\Services\GovSpeedEnforcementService;
use App\Services\GovUsageService;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

/**
 * SB-GOV G1 acceptance: Q5 items G1-G9 plus the Q2 freshness budget
 * and the old-agent downgrade alert. All fixtures are isolated test
 * accounts and synthetic usage events; no production user is ever
 * pushed over the threshold (red line).
 */
class GovSpeedEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::swap(new NodeRedisFake());
        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        admin_setting(['server_token' => 'server-token', 'server_ws_enable' => 0]);

        config()->set('gov.enforcement_enabled', true);
        $this->now = now()->timestamp;
        $this->projectorFresh($this->now);
    }

    public function test_master_switch_off_is_inert(): void
    {
        config()->set('gov.enforcement_enabled', false);
        $user = $this->user();
        $this->usage($user, $this->now - 60, 21474836481);

        // F-TP-22-13: decode the JSON payload and assert the field, so a
        // legitimate change to key order/spacing/extra fields in the
        // command output does not produce a false failure.
        $exitCode = Artisan::call('suzu:gov-enforce');
        $this->assertSame(0, $exitCode);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertSame('disabled', $report['status'] ?? null);
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->count());
        $users = ServerService::getAvailableUsers($this->node([$user->group_id ?? 2]));
        $this->assertFalse(isset($users->first()->speed_limit_bps));
    }

    /** G1 + G3: rolling window edges, strict-greater threshold, cross-node sums. */
    public function test_over_threshold_creates_limited_override(): void
    {
        $user = $this->user(['speed_limit' => 10]);
        // Inside the window edge (now-86399) counts; outside (now-86401) does not.
        $this->usage($user, $this->now - 86399, 12000000000, nodeId: 11);
        $this->usage($user, $this->now - 30, 9474836481, nodeId: 12);
        $this->usage($user, $this->now - 86401, 999999999999, nodeId: 11);
        // Exactly at the threshold must not trigger (strictly greater only).
        $exact = $this->user();
        $this->usage($exact, $this->now - 30, 21474836480);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['limited_new']);

        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('LIMITED', $row->status);
        $this->assertSame(102400, (int) $row->limit_bps);
        $this->assertSame($this->now, (int) $row->started_at);
        $this->assertSame($this->now + 86400, (int) $row->expires_at);
        $this->assertSame(21474836481, (int) $row->observed_24h_bytes);
        $this->assertSame(1, (int) $row->generation);
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->where('user_id', $exact->id)->count());
        $this->assertSame('limited', DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->value('event'));
        // G5 first half: the plan speed on the user row is never written.
        $this->assertSame(10, (int) DB::table('v2_user')->where('id', $user->id)->value('speed_limit'));

        // Re-evaluation is idempotent: no duplicate limit, no generation bump.
        $again = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(0, $again['limited_new']);
        $this->assertSame(1, (int) DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->value('generation'));
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'limited')->count());
    }

    /** G4 + G5: assembly attaches min(governance, plan) as speed_limit_bps. */
    public function test_sync_assembly_attaches_effective_bps(): void
    {
        $user = $this->user(['speed_limit' => 1]); // 1 Mbps = 125000 B/s > 102400
        $this->usage($user, $this->now - 30, 21474836481);
        app(GovSpeedEnforcementService::class)->evaluate($this->now);

        $users = ServerService::getAvailableUsers($this->node([2]));
        $entry = $users->firstWhere('id', $user->id);
        $this->assertNotNull($entry);
        $this->assertSame(102400, $entry->speed_limit_bps);
        $this->assertSame(1, (int) $entry->speed_limit);

        $plain = $this->user();
        $users = ServerService::getAvailableUsers($this->node([2]));
        $this->assertFalse(isset($users->firstWhere('id', $plain->id)->speed_limit_bps));
    }

    /** G6: expiry with the window back under the threshold releases. */
    public function test_expiry_releases_when_window_under_threshold(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 90000, 21474836481);
        $this->override($user, $this->now - 86400, $this->now - 10);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['released']);
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame('RELEASED', $row->status);
        $this->assertSame($this->now, (int) $row->released_at);
        $this->assertSame('released', DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->value('event'));

        $users = ServerService::getAvailableUsers($this->node([2]));
        $this->assertFalse(isset($users->firstWhere('id', $user->id)->speed_limit_bps));
    }

    /**
     * R2 (GPT M-02) negative case: 30 GiB of UNVERIFIED bytes (the old
     * multiplied fallback at rate x2 over 15 GiB real) must not limit.
     */
    public function test_unverified_bytes_never_limit(): void
    {
        $user = $this->user();
        $this->usageUnverified($user, $this->now - 60, 32212254720);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(0, $summary['limited_new']);
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->count());
    }

    /** R2 (GPT M-02): only the verified side of a mixed window counts. */
    public function test_only_verified_bytes_count_toward_the_threshold(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 60, 16106127360);          // 15 GiB verified
        $this->usageUnverified($user, $this->now - 60, 32212254720); // 30 GiB unverified

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(0, $summary['limited_new']);

        $this->usage($user, $this->now - 30, 6442450944); // +6 GiB verified = 21 GiB
        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['limited_new']);
    }

    /** R2/M-04: overrides created under rule v2 carry rule_version 2. */
    public function test_new_override_records_rule_version_2(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 60, 21474836481);

        app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->rule_version);
    }

    /**
     * R2/M-04: a v1-era override expiring under v2 is decided on verified
     * totals only — unverified bytes must not extend it.
     */
    public function test_v1_override_expiry_uses_verified_totals_only(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 60, 5368709120);            // 5 GiB verified
        $this->usageUnverified($user, $this->now - 60, 32212254720); // 30 GiB unverified
        $this->override($user, $this->now - 86400, $this->now - 10); // rule_version 1, expired

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['released']);
        $this->assertSame(0, $summary['extended']);
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame('RELEASED', $row->status);
        $this->assertSame('released', DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->value('event'));
    }

    /** G7: expiry while still over extends seamlessly by whole periods. */
    public function test_expiry_extends_without_recovery_gap(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 30, 30737418241);
        $oldExpiry = $this->now - 90000; // 2.5 periods stale: missed rounds converge
        $this->override($user, $oldExpiry - 86400, $oldExpiry);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['extended']);
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame('LIMITED', $row->status);
        $this->assertGreaterThan($this->now, (int) $row->expires_at);
        $this->assertSame(0, ((int) $row->expires_at - $oldExpiry) % 86400);
        $this->assertSame('extended', DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->value('event'));
    }

    /** During LIMITED, rechecks never move the expiry. */
    public function test_recheck_during_limited_never_extends(): void
    {
        $user = $this->user();
        $this->usage($user, $this->now - 30, 30737418241);
        $this->override($user, $this->now - 3600, $this->now + 82800);

        app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame($this->now + 82800, (int) DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->value('expires_at'));
        $this->assertSame(0, DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'extended')->count());
    }

    /** Q2: stale projection -> fail-open skip, audited once per dedupe window. */
    public function test_stale_projection_skips_evaluation_fail_open(): void
    {
        DB::table('suzu_gov_projection_state')->where('id', 1)->update(['last_run_at' => $this->now - 1000]);
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        $service = app(GovSpeedEnforcementService::class);
        $summary = $service->evaluate($this->now);
        $this->assertSame('skipped', $summary['status']);
        $this->assertSame('projector_stale', $summary['reason']);
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->count());
        $service->evaluate($this->now);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'evaluation_skipped')->count());
    }

    /** Q2: old unprojected backlog -> fail-open skip. */
    public function test_old_backlog_skips_evaluation_fail_open(): void
    {
        DB::table('suzu_gov_applied_batches')->insert([
            'batch_identity' => hash('sha256', 'backlog-fixture'),
            'node_id' => 11,
            'collected_from' => $this->now - 20000,
            'collected_to' => $this->now - 10000,
            'accounted_at' => $this->now - 10000,
            'applied_deltas' => '{}',
        ]);
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame('skipped', $summary['status']);
        $this->assertSame('projector_backlog', $summary['reason']);
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->count());
    }

    /** G9: enforcement emits no user-facing notification of any kind. */
    public function test_enforcement_sends_no_notifications(): void
    {
        Notification::fake();
        Mail::fake();
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        app(GovSpeedEnforcementService::class)->evaluate($this->now);

        Notification::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('v2_notice')->count());
        $this->assertSame(0, DB::table('v2_mail_log')->count());
    }

    /** Downgrade alert: online node without the bps capability marker. */
    public function test_downgrade_alert_for_old_agent_node(): void
    {
        config()->set('cache.default', 'array');
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);
        $node = $this->node([2]);

        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_METRICS', $node->id), ['speed_limiter' => ['has_limits' => false]], 600);
        app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'bps_downgrade_alert')->count());

        // A capable agent reporting the marker raises no alert.
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_METRICS', $node->id), ['speed_limiter' => ['bps_supported' => true]], 600);
        DB::table('suzu_gov_speed_audit')->where('event', 'bps_downgrade_alert')->delete();
        app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(0, DB::table('suzu_gov_speed_audit')->where('event', 'bps_downgrade_alert')->count());
    }

    /**
     * G1-R1 P0-02: an expired override whose re-evaluation has not run
     * yet (or was Q2-skipped) must keep governing at assembly — the
     * only exit from LIMITED is the state machine's own decision.
     */
    public function test_expired_undecided_override_still_governs_assembly(): void
    {
        $user = $this->user(['speed_limit' => 1]);
        $this->usage($user, $this->now - 90000, 21474836481); // outside the window by decision time
        $this->override($user, $this->now - 86410, $this->now - 10); // expired 10s ago, undecided

        // No evaluate() has run since expiry: assembly must NOT fall
        // back to the plan speed.
        $users = ServerService::getAvailableUsers($this->node([2]));
        $this->assertSame(102400, $users->firstWhere('id', $user->id)->speed_limit_bps);

        // A Q2-skipped round leaves the decision — and the limit —
        // in place.
        DB::table('suzu_gov_projection_state')->where('id', 1)->update(['last_run_at' => $this->now - 1000]);
        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame('skipped', $summary['status']);
        $users = ServerService::getAvailableUsers($this->node([2]));
        $this->assertSame(102400, $users->firstWhere('id', $user->id)->speed_limit_bps);

        // Once a trusted round actually decides release, assembly
        // stops attaching.
        DB::table('suzu_gov_projection_state')->where('id', 1)->update(['last_run_at' => $this->now]);
        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);
        $this->assertSame(1, $summary['released']);
        $users = ServerService::getAvailableUsers($this->node([2]));
        $this->assertFalse(isset($users->firstWhere('id', $user->id)->speed_limit_bps));
    }

    /**
     * G1-R1 P0-03: writes based on a stale generation snapshot are
     * discarded — an old executor must never refresh or re-decide a
     * row that a newer generation has taken over.
     */
    public function test_stale_generation_writes_are_discarded(): void
    {
        $service = app(GovSpeedEnforcementService::class);

        // Refresh leg: snapshot gen 1, then executor B moves the row
        // to generation 2.
        $user = $this->user();
        $this->override($user, $this->now - 3600, $this->now + 82800);
        $snapshot = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->update([
            'generation' => 2,
            'expires_at' => $this->now + 80000,
            'observed_24h_bytes' => 555,
        ]);
        $this->assertFalse($service->refreshLimited($snapshot, 999999999, $this->now));
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame(555, (int) $row->observed_24h_bytes);
        $this->assertSame(2, (int) $row->generation);

        // Expiry leg: snapshot of an expired gen-1 row; B has already
        // released and re-limited the user as generation 2 with a
        // fresh expiry. The stale expiry decision must not touch it.
        $user2 = $this->user();
        $this->override($user2, $this->now - 90000, $this->now - 10);
        $snapshot2 = DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->first();
        DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->update([
            'generation' => 2,
            'started_at' => $this->now - 100,
            'expires_at' => $this->now + 86300,
        ]);
        $this->assertNull($service->reevaluateExpired($snapshot2, $this->now));
        $row2 = DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->first();
        $this->assertSame('LIMITED', $row2->status);
        $this->assertSame($this->now + 86300, (int) $row2->expires_at);
        $this->assertSame(0, DB::table('suzu_gov_speed_audit')->where('user_id', $user2->id)->count());
    }

    /**
     * G1-R1 P0-03: creating a limitation twice for the same user
     * yields exactly one row and one 'limited' audit entry.
     */
    public function test_duplicate_creation_yields_single_limited_audit(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        $this->assertTrue($service->limitUser($user->id, $this->now));
        $this->assertFalse($service->limitUser($user->id, $this->now));
        $this->assertSame(1, DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'limited')->count());
    }

    /**
     * G1-R2 P0-03-R1 residual A: within one generation, a refresh
     * based on a pre-refresh snapshot (older evaluated_at) must not
     * overwrite the newer observation — the (generation, expires_at,
     * evaluated_at) compare-and-swap rejects it.
     */
    public function test_same_generation_stale_refresh_is_discarded(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->user();
        $this->override($user, $this->now - 3600, $this->now + 82800);
        $staleSnapshot = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();

        // Executor B refreshes first, advancing evaluated_at.
        $this->assertTrue($service->refreshLimited($staleSnapshot, 222, $this->now));
        // Executor A still holds the pre-refresh snapshot: its older
        // observation must be discarded.
        $this->assertFalse($service->refreshLimited($staleSnapshot, 111, $this->now));
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame(222, (int) $row->observed_24h_bytes);
        $this->assertSame($this->now, (int) $row->evaluated_at);
    }

    /**
     * G1-R2 P0-03-R1 residual B: limitUser re-verifies the trigger
     * inside its transaction — an over-threshold conclusion that has
     * aged out of the rolling window creates nothing.
     */
    public function test_limit_user_reverifies_trigger_inside_transaction(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        // At a later decision time the usage has left the window:
        // the stale conclusion must not create a limitation.
        $this->assertFalse($service->limitUser($user->id, $this->now + 90000));
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->count());

        // At the original decision time the trigger is live.
        $this->assertTrue($service->limitUser($user->id, $this->now));
        $this->assertSame(1, DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->count());
    }

    /**
     * G1-R3 P0-03-R2 (monotonicity): an executor that reads its
     * snapshot AFTER a newer executor committed passes the
     * (generation, expires_at, evaluated_at) CAS, yet holds an older
     * decision time. Its writes must be discarded — evaluated_at
     * never moves backwards, on the refresh leg and on the
     * re-creation leg alike.
     */
    public function test_decision_time_never_moves_evaluated_at_backwards(): void
    {
        $service = app(GovSpeedEnforcementService::class);

        // Refresh leg: B refreshes at $now; A then takes a FRESH
        // snapshot (the post-B row, so its CAS would pass) but
        // decides with an older decision time.
        $user = $this->user();
        $this->override($user, $this->now - 3600, $this->now + 82800);
        $snapshotB = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertTrue($service->refreshLimited($snapshotB, 222, $this->now));
        $snapshotA = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertFalse($service->refreshLimited($snapshotA, 111, $this->now - 1800));
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame(222, (int) $row->observed_24h_bytes);
        $this->assertSame($this->now, (int) $row->evaluated_at);

        // Re-creation leg: the row was released by a decision at
        // $now; an older executor whose stale window still shows
        // the user over threshold must not re-limit carrying an
        // older decision time.
        $user2 = $this->user();
        $this->usage($user2, $this->now - 1830, 21474836481);
        $this->assertTrue($service->limitUser($user2->id, $this->now));
        DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->update([
            'status' => 'RELEASED',
            'released_at' => $this->now,
            'evaluated_at' => $this->now,
        ]);
        $this->assertFalse($service->limitUser($user2->id, $this->now - 1800));
        $row2 = DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->first();
        $this->assertSame('RELEASED', $row2->status);
        $this->assertSame(1, (int) $row2->generation);
        $this->assertSame($this->now, (int) $row2->evaluated_at);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('user_id', $user2->id)->where('event', 'limited')->count());
    }

    /**
     * G1-R3 P0-03-R2 (bounded decision validity): an executor whose
     * transaction only runs after its decision's validity window has
     * expired is discarded — nothing is created or re-decided on an
     * old window anchor. A fresh round at the current time decides
     * normally.
     */
    public function test_expired_decision_round_is_discarded(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);

        // The executor decided at $now, but its transaction only
        // runs 10000s later (injected clock): the round is expired.
        $service->setClockResolver(fn () => $this->now + 10000);
        $this->assertFalse($service->limitUser($user->id, $this->now));
        $this->assertSame(0, DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->count());

        // A fresh round deciding at the current time lands.
        $this->assertTrue($service->limitUser($user->id, $this->now + 10000));
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id)->first();
        $this->assertSame($this->now + 10000, (int) $row->evaluated_at);

        // Expiry leg: a stale re-evaluation of an expired row is
        // discarded the same way; a fresh one decides.
        $user2 = $this->user();
        $this->override($user2, $this->now - 90000, $this->now - 10);
        $snapshot = DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->first();
        $this->assertNull($service->reevaluateExpired($snapshot, $this->now));
        $row2 = DB::table('suzu_gov_speed_overrides')->where('user_id', $user2->id)->first();
        $this->assertSame('LIMITED', $row2->status);
        $this->assertSame($this->now - 10, (int) $row2->expires_at);
        $service->setClockResolver(null);
        $this->assertSame('released', $service->reevaluateExpired($snapshot, $this->now));
    }

    private function projectorFresh(int $now): void
    {
        DB::table('suzu_gov_projection_state')->insert(['id' => 1, 'last_scanned_id' => 0, 'last_run_at' => $now]);
    }

    private function usage(User $user, int $collectedTo, int $bytes, int $nodeId = 11): void
    {
        $this->usageWithBasis($user, $collectedTo, $bytes, GovUsageService::BASIS_RAW, $nodeId);
    }

    /** R2 (GPT M-02): unverified amounts — the fallback/legacy byte basis. */
    private function usageUnverified(User $user, int $collectedTo, int $bytes, int $nodeId = 11): void
    {
        $this->usageWithBasis($user, $collectedTo, $bytes, GovUsageService::BASIS_UNVERIFIED, $nodeId);
    }

    private function usageWithBasis(User $user, int $collectedTo, int $bytes, int $basis, int $nodeId = 11): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user->id,
            'node_id' => $nodeId,
            'batch_identity' => hash('sha256', uniqid('g1-', true)),
            'collected_from' => $collectedTo - 300,
            'collected_to' => $collectedTo,
            'bytes_up' => 0,
            'bytes_down' => $bytes,
            'bytes_basis' => $basis,
            'accounted_at' => $collectedTo,
            'projected_at' => $collectedTo,
        ]);
    }

    private function override(User $user, int $startedAt, int $expiresAt): void
    {
        DB::table('suzu_gov_speed_overrides')->insert([
            'user_id' => $user->id,
            'status' => 'LIMITED',
            'limit_bps' => 102400,
            'started_at' => $startedAt,
            'expires_at' => $expiresAt,
            'evaluated_at' => $startedAt,
            'observed_24h_bytes' => 21474836481,
            'generation' => 1,
            'rule_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function user(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => uniqid('g1-') . '@example.com',
            'password' => bcrypt('fixture'),
            'uuid' => fake()->uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => 2,
            'transfer_enable' => 1000000000000,
            'expired_at' => $this->now + 86400,
            'banned' => 0,
        ], $overrides));
    }

    private function node(array $groupIds): Server
    {
        return Server::create([
            'name' => 'G1 fixture node',
            'type' => 'vless',
            'host' => 'g1.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => $groupIds,
            'show' => 1,
            'enabled' => true,
            'rate' => 1,
        ]);
    }
}
