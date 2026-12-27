<?php

namespace Tests\Feature\User;

use App\Http\Controllers\V1\User\UserController as V1UserController;
use App\Http\Controllers\V2\Admin\UserController as AdminUserController;
use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\NodeStateSnapshot;
use App\Services\NodeSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Feature\Enterprise\EnterpriseTestCase;
use Tests\Support\NodeRedisFake;

/**
 * D-P1-21 / D-P1-22 regression coverage.
 *
 * D-P1-21: User::$hidden must keep the live subscription token, the node
 * credential uuid and the password salt/algo out of every serialized
 * payload, including nested relations (invite_user). Owner-only endpoints
 * (V1 info / getSubscribe) opt back in via makeVisible for the owner only.
 *
 * D-P1-22: deleting a user whose group_id is empty must still dispatch the
 * node deprovisioning job, and the job must remove that user from every
 * node group.
 */
class UserSerializationP1FixTest extends EnterpriseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        // Same environmental workaround as AuditTailFixesTest: the Setting
        // singleton hardcodes the redis cache store in some paths.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeCredentialUser(array $overrides = []): User
    {
        return $this->makeUser(array_merge([
            'token' => 'sub-token-' . Str::random(24),
            'uuid' => (string) Str::uuid(),
            'password_salt' => 'salt-' . Str::random(12),
            'password_algo' => 'md5salt',
        ], $overrides));
    }

    // -----------------------------------------------------------------
    // D-P1-21: model serialization
    // -----------------------------------------------------------------

    public function test_serialized_user_hides_live_credentials(): void
    {
        $user = $this->makeCredentialUser();

        $array = $user->toArray();
        foreach (['token', 'uuid', 'password_salt', 'password_algo', 'password', 'prev_token_hash'] as $key) {
            $this->assertArrayNotHasKey($key, $array, "serialized user must not contain {$key}");
        }

        $json = json_encode($array);
        $this->assertStringNotContainsString($user->token, $json);
        $this->assertStringNotContainsString($user->uuid, $json);
        $this->assertStringNotContainsString($user->password_salt, $json);

        // Attribute access is unaffected: internal consumers (subscribe URL
        // builders, node user lists built from explicit selects) keep working.
        $this->assertNotEmpty($user->token);
        $this->assertNotEmpty($user->uuid);
    }

    public function test_nested_invite_user_does_not_leak_credentials(): void
    {
        $inviter = $this->makeCredentialUser();
        $invitee = $this->makeCredentialUser(['invite_user_id' => $inviter->id]);

        $array = $invitee->load('invite_user')->toArray();

        $this->assertArrayHasKey('invite_user', $array);
        foreach (['token', 'uuid', 'password_salt', 'password_algo', 'password', 'prev_token_hash'] as $key) {
            $this->assertArrayNotHasKey($key, $array['invite_user'], "nested invite_user must not contain {$key}");
        }
        $json = json_encode($array);
        $this->assertStringNotContainsString($inviter->token, $json);
        $this->assertStringNotContainsString($inviter->uuid, $json);
    }

    public function test_admin_user_detail_does_not_leak_inviter_credentials(): void
    {
        $inviter = $this->makeCredentialUser();
        $invitee = $this->makeCredentialUser(['invite_user_id' => $inviter->id]);

        // DB-08: through the real admin route + 'admin' middleware.
        \Laravel\Sanctum\Sanctum::actingAs($this->makeCredentialUser(['is_admin' => 1]));
        $response = $this->getJson($this->adminPath('/user/getUserInfoById') . '?id=' . $invitee->id);
        $response->assertOk();
        $payload = json_decode($response->getContent(), true);
        $data = $payload['data'] ?? $payload;

        foreach (['token', 'uuid', 'password_salt', 'password_algo'] as $key) {
            $this->assertArrayNotHasKey($key, $data, "admin detail must not contain {$key}");
            $this->assertArrayNotHasKey($key, $data['invite_user'] ?? [], "admin detail invite_user must not contain {$key}");
        }
        $json = $response->getContent();
        $this->assertStringNotContainsString($inviter->token, $json);
        $this->assertStringNotContainsString($inviter->uuid, $json);
        $this->assertStringNotContainsString($invitee->token, $json);
        $this->assertStringNotContainsString($invitee->uuid, $json);
    }

    public function test_admin_user_detail_route_rejects_anonymous_and_non_admin(): void
    {
        $invitee = $this->makeCredentialUser();
        $url = $this->adminPath('/user/getUserInfoById') . '?id=' . $invitee->id;
        $this->getJson($url)->assertForbidden();
        \Laravel\Sanctum\Sanctum::actingAs($this->makeCredentialUser());
        $this->getJson($url)->assertForbidden();
    }

    private function adminPath(string $path): string
    {
        // This class rotates config(app.key) in setUp after routes were
        // registered; read the secure_path segment from the route table.
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (preg_match('#^api/v2/([^/]+)/config/fetch$#', $route->uri(), $m)) {
                return '/api/v2/' . $m[1] . $path;
            }
        }
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    public function test_admin_transform_keeps_subscribe_url_without_token_field(): void
    {
        $user = $this->makeCredentialUser();

        $data = AdminUserController::transformUserData($user);

        $this->assertArrayNotHasKey('token', $data);
        $this->assertArrayNotHasKey('uuid', $data);
        $this->assertArrayHasKey('subscribe_url', $data);
        $this->assertStringContainsString($user->token, $data['subscribe_url']);
    }

    // -----------------------------------------------------------------
    // D-P1-21: owner-only endpoints keep working via makeVisible
    // -----------------------------------------------------------------

    public function test_owner_info_endpoint_still_returns_own_uuid_but_no_token(): void
    {
        $user = $this->makeCredentialUser();

        $request = Request::create('/api/v1/user/info', 'GET');
        $request->setUserResolver(fn () => $user);
        $response = app(V1UserController::class)->info($request);
        $payload = json_decode($response->getContent(), true);
        $data = $payload['data'] ?? $payload;

        $this->assertSame($user->uuid, $data['uuid'] ?? null);
        $this->assertArrayNotHasKey('token', $data);
    }

    public function test_owner_subscribe_endpoint_still_returns_own_token_and_uuid(): void
    {
        $user = $this->makeCredentialUser();

        $request = Request::create('/api/v1/user/getSubscribe', 'GET');
        $request->setUserResolver(fn () => $user);
        $response = app(V1UserController::class)->getSubscribe($request);
        $payload = json_decode($response->getContent(), true);
        $data = $payload['data'] ?? $payload;

        $this->assertSame($user->token, $data['token'] ?? null);
        $this->assertSame($user->uuid, $data['uuid'] ?? null);
        $this->assertStringContainsString($user->token, $data['subscribe_url'] ?? '');
    }

    public function test_owner_endpoints_never_return_another_users_credentials(): void
    {
        // F-TP-25-13: the resolver user is the only identity these endpoints
        // may expose; asking "for" another user (id parameter) must still
        // return the caller's own data, never the other user's credentials.
        $owner = $this->makeCredentialUser();
        $other = $this->makeCredentialUser();

        $request = Request::create('/api/v1/user/info', 'GET', ['id' => $owner->id]);
        $request->setUserResolver(fn () => $other);
        $response = app(V1UserController::class)->info($request);
        $json = $response->getContent();
        $this->assertStringNotContainsString($owner->uuid, $json);
        $this->assertStringNotContainsString($owner->token, $json);
        $payload = json_decode($json, true);
        $this->assertSame($other->uuid, ($payload['data'] ?? $payload)['uuid'] ?? null);

        $request = Request::create('/api/v1/user/getSubscribe', 'GET', ['id' => $owner->id]);
        $request->setUserResolver(fn () => $other);
        $response = app(V1UserController::class)->getSubscribe($request);
        $json = $response->getContent();
        $this->assertStringNotContainsString($owner->token, $json);
        $this->assertStringNotContainsString($owner->uuid, $json);
        $payload = json_decode($json, true);
        $this->assertSame($other->token, ($payload['data'] ?? $payload)['token'] ?? null);
    }

    // -----------------------------------------------------------------
    // D-P1-22: deletion deprovisioning
    // -----------------------------------------------------------------

    public function test_deleting_groupless_user_dispatches_deleted_sync_job(): void
    {
        Bus::fake([NodeUserSyncJob::class]);

        $user = $this->makeCredentialUser(['group_id' => null]);
        $id = $user->id;
        $user->delete();
        DB::commit(); // fire the observer's afterCommit dispatch

        Bus::assertDispatched(NodeUserSyncJob::class, function ($job) use ($id) {
            // F-TP-25-14: read constructor state by position, not by private
            // property name, so a behaviour-preserving rename cannot false-red.
            $values = array_map(
                fn (\ReflectionProperty $p) => tap($p, fn ($q) => $q->setAccessible(true))->getValue($job),
                array_values(array_filter(
                    (new \ReflectionClass($job))->getProperties(),
                    fn (\ReflectionProperty $p) => $p->isPrivate() && $p->getDeclaringClass()->getName() === $job::class
                ))
            );
            return ($values[0] ?? null) === $id
                && ($values[1] ?? null) === 'deleted'
                && ($values[2] ?? null) === null;
        });
    }

    public function test_deleting_grouped_user_dispatches_deleted_sync_job_with_group(): void
    {
        Bus::fake([NodeUserSyncJob::class]);

        $user = $this->makeCredentialUser(['group_id' => $this->ordinaryGroup->id]);
        $id = $user->id;
        $groupId = $this->ordinaryGroup->id;
        $user->delete();
        DB::commit(); // fire the observer's afterCommit dispatch

        Bus::assertDispatched(NodeUserSyncJob::class, function ($job) use ($id, $groupId) {
            $values = array_map(
                fn (\ReflectionProperty $p) => tap($p, fn ($q) => $q->setAccessible(true))->getValue($job),
                array_values(array_filter(
                    (new \ReflectionClass($job))->getProperties(),
                    fn (\ReflectionProperty $p) => $p->isPrivate() && $p->getDeclaringClass()->getName() === $job::class
                ))
            );
            return ($values[0] ?? null) === $id
                && ($values[1] ?? null) === 'deleted'
                && ($values[2] ?? null) === $groupId;
        });
    }

    public function test_node_redis_fake_honours_setex_ttl(): void
    {
        // F-TP-25-17: the fake must model expiry — a key written with a
        // non-positive TTL is already expired on the next read, a live
        // key reads back normally.
        $fake = new NodeRedisFake();
        $fake->setex('expired-key', 0, 'stale');
        $this->assertFalse($fake->get('expired-key'), 'setex with TTL 0 must read back as expired');
        $fake->setex('live-key', 3600, 'fresh');
        $this->assertSame('fresh', $fake->get('live-key'));
    }

    public function test_node_redis_fake_hgetall_uses_one_key_rule(): void
    {
        // F-TP-25-18: data written under the bare key and data written
        // under the config-prefixed key must both be reachable through
        // hgetall with the bare key — one key rule for all methods.
        $fake = new NodeRedisFake();
        $fake->hashes['bare-key'] = ['f' => 'bare'];
        $this->assertSame(['f' => 'bare'], $fake->hgetall('bare-key'));
        $prefix = (string) config('database.redis.options.prefix', '');
        $fake->hashes[$prefix . 'prefixed-key'] = ['f' => 'prefixed'];
        $this->assertSame(['f' => 'prefixed'], $fake->hgetall('prefixed-key'));
        $this->assertSame('bare', $fake->hget('bare-key', 'f'));
    }

    public function test_deleted_job_without_group_removes_user_from_all_node_groups(): void
    {
        $serverA = $this->makePlainServer([(string) $this->ordinaryGroup->id]);
        $serverB = $this->makePlainServer([(string) $this->vipGroup->id]);

        $redis = new NodeRedisFake();
        Redis::swap($redis);

        // Precondition (F-TP-25-15): user 999002 must actually be present
        // in BOTH nodes' users snapshots before the job runs, otherwise a
        // post-job "user is gone" assertion is vacuous. The user is seeded
        // as an available user of the ordinary group first (materializing
        // server A's snapshot), then moved to the VIP group (materializing
        // server B's snapshot). A groupless deleted user's uuid may sit in
        // any node group, so both snapshots legitimately held it.
        $user = $this->makeCredentialUser([
            'id' => 999002,
            'group_id' => $this->ordinaryGroup->id,
            'transfer_enable' => 100000000,
            'expired_at' => time() + 86400,
        ]);
        $snapshotA = NodeSyncService::snapshot($serverA->id, 'sync.users');
        $this->assertContains(999002, array_column($snapshotA['users'] ?? [], 'id'),
            'precondition: server A snapshot must contain user 999002 before deletion');

        DB::table('v2_user')->where('id', 999002)->update(['group_id' => $this->vipGroup->id]);
        $snapshotB = NodeSyncService::snapshot($serverB->id, 'sync.users');
        $this->assertContains(999002, array_column($snapshotB['users'] ?? [], 'id'),
            'precondition: server B snapshot must contain user 999002 before deletion');

        // The mirrored per-node users payloads (what nodes actually
        // receive) at revision 1 likewise contain the user on both nodes.
        foreach ([$serverA, $serverB] as $server) {
            $mirroredBefore = $redis->values["node:users_snapshot:{$server->id}:1"] ?? null;
            $this->assertNotNull($mirroredBefore, "precondition: node {$server->id} must have a revision-1 users mirror");
            $this->assertContains(999002, array_column(json_decode($mirroredBefore, true)['users'] ?? [], 'id'),
                "precondition: node {$server->id} revision-1 mirror must contain user 999002");
        }

        // The deletion itself: the row is gone by the time the job runs
        // (removed via the query builder so no model observer re-dispatches).
        DB::table('v2_user')->where('id', 999002)->delete();

        (new NodeUserSyncJob(999002, 'deleted', null))->handle();

        // Entity assertions on the artifacts the job itself produced.
        // These read the Redis fake directly on purpose:
        // NodeSyncService::snapshot()/currentRevision() recompute the
        // snapshot from the DB and re-mirror it on every read, so going
        // through them would mask an implementation that only bumps the
        // revision without ever pushing a snapshot without the user.
        foreach ([$serverA, $serverB] as $server) {
            $revision = $redis->values[NodeStateSnapshot::key($server->id, 'users')] ?? null;
            $this->assertEquals(2, $revision,
                "node {$server->id} users revision must advance to 2 (precondition snapshot 1 + removal)");

            $mirroredAfter = $redis->values["node:users_snapshot:{$server->id}:2"] ?? null;
            $this->assertNotNull($mirroredAfter,
                "node {$server->id} must have received a revision-2 users mirror from the job (a revision bump alone produces none)");
            $this->assertNotContains(999002, array_column(json_decode($mirroredAfter, true)['users'] ?? [], 'id'),
                "node {$server->id} revision-2 users mirror must no longer contain user 999002");
            $this->assertStringNotContainsString($user->uuid, $mirroredAfter,
                "node {$server->id} revision-2 users mirror must no longer contain user 999002's uuid");
        }

        // The revision-bump assertions of the original test, kept at the
        // new expected value: the precondition snapshots consumed
        // revision 1 on both nodes, so the removal lands at revision 2.
        $this->assertSame(2, NodeSyncService::currentRevision($serverA->id, 'sync.users'));
        $this->assertSame(2, NodeSyncService::currentRevision($serverB->id, 'sync.users'));
    }
}
