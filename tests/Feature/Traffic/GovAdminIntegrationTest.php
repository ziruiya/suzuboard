<?php

namespace Tests\Feature\Traffic;

use App\Models\Server;
use App\Models\User;
use App\Services\GovSpeedEnforcementService;
use App\Services\GovUsageService;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

class GovAdminIntegrationTest extends TestCase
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

    public function test_exempt_plan_user_over_threshold_is_never_limited(): void
    {
        $user = $this->user(1);
        $this->usage($user, $this->now - 30, 21474836481);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);

        $this->assertSame(0, $summary['limited_new']);
        $this->assertDatabaseMissing('suzu_gov_speed_overrides', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('suzu_gov_speed_audit', ['user_id' => $user->id, 'event' => 'limited']);
    }

    /** R2/M-04: every exempt plan (1, 6, 7) is individually proven over threshold. */
    public function test_exempt_plans_6_and_7_over_threshold_are_never_limited(): void
    {
        // F-TP-22-09: the exempt set is exercised as a test-local value
        // only — production deployment configuration must not be quoted
        // in the repository. The code default is plan 1 only, so plans 6
        // and 7 are set explicitly here to prove each one individually.
        config()->set('gov.exempt_plan_ids', [1, 6, 7]);
        foreach ([6, 7] as $planId) {
            $user = $this->user($planId);
            $this->usage($user, $this->now - 30, 26843545600); // 25 GiB verified

            $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);

            $this->assertSame(0, $summary['limited_new'], "plan {$planId} must stay exempt");
            $this->assertDatabaseMissing('suzu_gov_speed_overrides', ['user_id' => $user->id]);
        }
    }

    public function test_limit_user_refuses_exempt_user(): void
    {
        $user = $this->user(1);
        $this->usage($user, $this->now - 30, 21474836481);

        $this->assertFalse(app(GovSpeedEnforcementService::class)->limitUser($user->id, $this->now));
        $this->assertDatabaseMissing('suzu_gov_speed_overrides', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('suzu_gov_speed_audit', ['user_id' => $user->id]);
    }

    public function test_non_exempt_control_still_limited(): void
    {
        $user = $this->user(5);
        $this->usage($user, $this->now - 30, 21474836481);

        $summary = app(GovSpeedEnforcementService::class)->evaluate($this->now);

        $this->assertSame(1, $summary['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'LIMITED']);
        $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $user->id, 'event' => 'limited']);
    }

    public function test_existing_limit_released_when_user_becomes_exempt(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $node = $this->node([2]);
        $this->assertSame(102400, ServerService::getAvailableUsers($node)->firstWhere('id', $user->id)->speed_limit_bps);

        $user->forceFill(['plan_id' => 1])->save();
        $summary = $service->evaluate($this->now);
        $this->assertSame(1, $summary['released']);
        $this->assertSame(1, $summary['exempt_released']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'RELEASED']);
        $audit = DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'released_exempt')->first();
        $this->assertNotNull($audit);
        $this->assertSame('LIMITED', $audit->from_status);
        $this->assertSame('RELEASED', $audit->to_status);
        $this->assertSame(21474836481, (int) $audit->observed_24h_bytes);
        $this->assertSame(['reason' => 'exempt_plan', 'plan_id' => 1], json_decode($audit->detail, true));
        $this->assertGovLimitDetached($user, $node);
    }

    public function test_admin_release_releases_audits_and_detaches_bps(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $node = $this->node([2]);
        $this->assertSame(102400, ServerService::getAvailableUsers($node)->firstWhere('id', $user->id)->speed_limit_bps);
        $expiresAt = $this->now + 86400;

        $this->assertSame(['released' => true, 'suppressed_until' => $expiresAt], $service->releaseByAdmin($user->id, 99, 1, $this->now + 86400, $this->now));
        $this->assertDatabaseHas('suzu_gov_speed_overrides', [
            'user_id' => $user->id, 'status' => 'RELEASED', 'released_at' => $this->now,
            'evaluated_at' => $this->now, 'generation' => 1, 'expires_at' => $expiresAt,
        ]);
        $audit = DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'admin_released')->first();
        $this->assertNotNull($audit);
        $this->assertSame('LIMITED', $audit->from_status);
        $this->assertSame('RELEASED', $audit->to_status);
        $this->assertSame(1, (int) $audit->generation);
        $this->assertSame(21474836481, (int) $audit->observed_24h_bytes);
        $this->assertSame(['admin_id' => 99, 'suppressed_until' => $expiresAt, 'generation' => 1], json_decode($audit->detail, true));
        $this->assertGovLimitDetached($user, $node);
    }

    public function test_admin_release_suppresses_relimit_until_original_expiry(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $service->releaseByAdmin($user->id, 99, 1, $this->now + 86400, $this->now);
        $expiresAt = $this->now + 86400;

        $within = $this->now + 3600;
        $this->assertSame($expiresAt, $service->suppressionUntil($user->id, $within));
        $this->assertFalse($service->limitUser($user->id, $within));
        $this->assertSame(0, $this->evaluateAt($service, $within)['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'RELEASED', 'generation' => 1]);
        $this->assertSame(1, DB::table('suzu_gov_speed_audit')->where('event', 'limited')->count());

        $this->assertNull($service->suppressionUntil($user->id, $expiresAt));
        $this->usage($user, $expiresAt, 21474836481);
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt + 1)['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'LIMITED', 'generation' => 2]);
        $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $user->id, 'event' => 'limited', 'generation' => 2]);
    }

    public function test_natural_release_does_not_suppress(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $expiresAt = $this->now + 86400;
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt)['released']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $user->id, 'event' => 'released']);
        $this->assertNull($service->suppressionUntil($user->id, $expiresAt));

        $this->usage($user, $expiresAt + 1, 21474836481);
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt + 1)['limited_new']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $user->id, 'status' => 'LIMITED', 'generation' => 2]);
        $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $user->id, 'event' => 'limited', 'generation' => 2]);
    }

    public function test_admin_release_noop_when_not_limited(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $ordinary = $this->user();
        $released = $this->limitedUser($service);
        $service->releaseByAdmin($released->id, 99, 1, $this->now + 86400, $this->now);
        $before = DB::table('suzu_gov_speed_audit')->count();

        foreach ([$ordinary, $released] as $user) {
            $this->assertSame(['released' => false, 'reason' => 'not_limited'], $service->releaseByAdmin($user->id, 99, 1, $this->now + 86400, $this->now));
        }
        $this->assertDatabaseMissing('suzu_gov_speed_overrides', ['user_id' => $ordinary->id]);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $released->id, 'status' => 'RELEASED']);
        $this->assertDatabaseCount('suzu_gov_speed_audit', $before);
    }

    public function test_gov_endpoints_status_release_and_auth(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $limited = $this->limitedUser($service);
        $ordinary = $this->user();
        $exempt = $this->user(1);
        $admin = $this->user(1, ['is_admin' => 1]);
        Sanctum::actingAs($admin);

        $status = $this->uriBySuffix('user/govStatus');
        $release = $this->uriBySuffix('user/govRelease');
        $this->getJson($status . '?id=' . $limited->id)->assertOk()
            ->assertJsonPath('data.gov.status', 'LIMITED')->assertJsonPath('data.gov.limit_bps', 102400);
        $this->getJson($status . '?id=' . $ordinary->id)->assertOk()->assertJsonPath('data.gov', null);
        $this->getJson($status . '?id=' . $exempt->id)->assertOk()->assertJsonPath('data.exempt', true);
        $cycle = ['id' => $limited->id, 'generation' => 1, 'expires_at' => $this->now + 86400];
        $this->postJson($release, ['id' => $limited->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['generation', 'expires_at']);
        $this->postJson($release, $cycle)->assertOk()
            ->assertJsonPath('status', 'success')->assertJsonPath('data.released', true)
            ->assertJsonPath('data.suppressed_until', $cycle['expires_at']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $limited->id, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $limited->id, 'event' => 'admin_released']);
        $this->getJson($status . '?id=' . $limited->id)->assertOk()
            ->assertJsonPath('data.suppressed_until', $this->now + 86400);
        $this->getJson($status . '?id=999999')->assertStatus(400)->assertJsonPath('message', '用户不存在');
        $this->postJson($release, array_replace($cycle, ['id' => 999999]))->assertStatus(400)->assertJsonPath('status', 'fail');

        Sanctum::actingAs($ordinary);
        $this->getJson($status . '?id=' . $limited->id)->assertForbidden();
        $this->postJson($release, $cycle)->assertForbidden();
    }

    /** F-TP-22-10: the unauthenticated tier — no Sanctum identity at all. */
    public function test_gov_endpoints_reject_unauthenticated_requests(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $limited = $this->limitedUser($service);

        $status = $this->uriBySuffix('user/govStatus');
        $release = $this->uriBySuffix('user/govRelease');
        $cycle = ['id' => $limited->id, 'generation' => 1, 'expires_at' => $this->now + 86400];

        // Deliberately no Sanctum::actingAs(): a guest must be rejected
        // by the auth middleware, not merely fail an is_admin check that
        // only runs for logged-in users.
        $this->getJson($status . '?id=' . $limited->id)->assertForbidden();
        $this->postJson($release, $cycle)->assertForbidden();
        $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $limited->id, 'status' => 'LIMITED']);
        $this->assertDatabaseMissing('suzu_gov_speed_audit', ['user_id' => $limited->id, 'event' => 'admin_released']);
    }

    public function test_admin_release_rejects_a_naturally_released_and_recreated_cycle(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $expiresAt = $this->now + 86400;
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt)['released']);
        $this->usage($user, $expiresAt + 1, 21474836481);
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt + 1)['limited_new']);

        $this->travelTo(now()->setTimestamp($expiresAt + 1), function () use ($user, $expiresAt) {
            $this->assertStaleCycleRejected($user, 1, $expiresAt, 2);
        });
    }

    public function test_admin_release_rejects_old_expiry_after_same_generation_extension(): void
    {
        $service = app(GovSpeedEnforcementService::class);
        $user = $this->limitedUser($service);
        $expiresAt = $this->now + 86400;
        $this->usage($user, $expiresAt - 1, 21474836481);
        $this->assertSame(1, $this->evaluateAt($service, $expiresAt)['extended']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', [
            'user_id' => $user->id, 'generation' => 1, 'expires_at' => $expiresAt + 86400,
        ]);

        $this->travelTo(now()->setTimestamp($expiresAt), function () use ($user, $expiresAt) {
            $this->assertStaleCycleRejected($user, 1, $expiresAt, 1);
        });
    }

    public function test_expiry_rechecks_plan_after_bulk_exemption_lookup(): void
    {
        $service = new class extends GovSpeedEnforcementService {
            public function reevaluateExpired(object $snapshot, int $now): ?string
            {
                DB::table('v2_user')->where('id', $snapshot->user_id)->update(['plan_id' => 1]);
                return parent::reevaluateExpired($snapshot, $now);
            }
        };
        $user = $this->limitedUser($service);
        $expiresAt = $this->now + 86400;
        $this->usage($user, $expiresAt - 1, 21474836482);

        $summary = $this->evaluateAt($service, $expiresAt);
        $this->assertSame(1, $summary['released']);
        $this->assertSame(1, $summary['exempt_released']);
        $this->assertSame(0, $summary['extended']);
        $this->assertDatabaseHas('suzu_gov_speed_overrides', [
            'user_id' => $user->id, 'status' => 'RELEASED', 'expires_at' => $expiresAt,
            'released_at' => $expiresAt, 'evaluated_at' => $expiresAt,
        ]);
        $audit = DB::table('suzu_gov_speed_audit')->where('user_id', $user->id)->where('event', 'released_exempt')->first();
        $this->assertNotNull($audit);
        $this->assertSame('LIMITED', $audit->from_status);
        $this->assertSame('RELEASED', $audit->to_status);
        $this->assertSame(21474836481, (int) $audit->observed_24h_bytes);
        $this->assertSame(['reason' => 'exempt_plan', 'plan_id' => 1], json_decode($audit->detail, true));
    }

    private function assertStaleCycleRejected(User $user, int $generation, int $expiresAt, int $currentGeneration): void
    {
        Sanctum::actingAs($this->user(1, ['is_admin' => 1]));
        $overrides = DB::table('suzu_gov_speed_overrides')->where('user_id', $user->id);
        $before = $overrides->first();
        $this->postJson($this->uriBySuffix('user/govRelease'), [
            'id' => $user->id, 'generation' => $generation, 'expires_at' => $expiresAt,
        ])->assertStatus(409)->assertJsonPath('message', '状态已变化，请刷新后重试');
        $this->assertEquals($before, $overrides->first());
        $this->assertDatabaseHas('suzu_gov_speed_overrides', [
            'user_id' => $user->id, 'status' => 'LIMITED', 'generation' => $currentGeneration,
        ]);
        $this->assertDatabaseMissing('suzu_gov_speed_audit', [
            'user_id' => $user->id, 'event' => 'admin_released',
        ]);
    }

    public function test_admin_paths_send_no_notifications(): void
    {
        Notification::fake();
        Mail::fake();
        $service = app(GovSpeedEnforcementService::class);
        $manual = $this->limitedUser($service);
        $exempt = $this->limitedUser($service);

        $this->assertTrue($service->releaseByAdmin($manual->id, 99, 1, $this->now + 86400, $this->now)['released']);
        $exempt->forceFill(['plan_id' => 1])->save();
        $this->assertSame(1, $service->evaluate($this->now)['exempt_released']);
        foreach ([$manual->id => 'admin_released', $exempt->id => 'released_exempt'] as $id => $event) {
            $this->assertDatabaseHas('suzu_gov_speed_overrides', ['user_id' => $id, 'status' => 'RELEASED']);
            $this->assertDatabaseHas('suzu_gov_speed_audit', ['user_id' => $id, 'event' => $event]);
        }

        Notification::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('v2_notice')->count());
        $this->assertSame(0, DB::table('v2_mail_log')->count());
    }

    private function limitedUser(GovSpeedEnforcementService $service): User
    {
        $user = $this->user();
        $this->usage($user, $this->now - 30, 21474836481);
        $this->assertTrue($service->limitUser($user->id, $this->now));
        return $user;
    }

    private function evaluateAt(GovSpeedEnforcementService $service, int $now): array
    {
        DB::table('suzu_gov_projection_state')->where('id', 1)->update(['last_run_at' => $now]);
        return $service->evaluate($now);
    }

    private function assertGovLimitDetached(User $user, Server $node): void
    {
        $available = ServerService::getAvailableUsers($node)->firstWhere('id', $user->id);
        $this->assertNotNull($available);
        $this->assertFalse(isset($available->speed_limit_bps));
    }

    private function uriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route *{$suffix} is not registered");
    }

    private function projectorFresh(int $now): void
    {
        DB::table('suzu_gov_projection_state')->insert(['id' => 1, 'last_scanned_id' => 0, 'last_run_at' => $now]);
    }

    private function usage(User $user, int $collectedTo, int $bytes, int $nodeId = 11): void
    {
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user->id,
            'node_id' => $nodeId,
            'batch_identity' => hash('sha256', uniqid('g1-', true)),
            'collected_from' => $collectedTo - 300,
            'collected_to' => $collectedTo,
            'bytes_up' => 0,
            'bytes_down' => $bytes,
            'bytes_basis' => GovUsageService::BASIS_RAW,
            'accounted_at' => $collectedTo,
            'projected_at' => $collectedTo,
        ]);
    }

    private function user(int $planId = 5, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => uniqid('g1-') . '@example.com',
            'password' => bcrypt('fixture'),
            'uuid' => fake()->uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => 2,
            'plan_id' => $planId,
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
