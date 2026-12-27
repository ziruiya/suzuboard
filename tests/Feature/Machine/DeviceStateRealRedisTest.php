<?php

namespace Tests\Feature\Machine;

use App\Models\User;
use App\Services\DeviceStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * F-P-18-01 regression, real-Redis edition.
 *
 * Every other device-state test swaps in Tests\Support\NodeRedisFake, which
 * re-implements the production Lua scripts in PHP and never executes the
 * Lua text. That is how R2-P3-062 could paste a getNodeDevices freshness
 * predicate (fields[i + 1] / now / ttl -- none of which exist in the
 * reportDevices HKEYS loop) into reportDevices and stay green everywhere:
 * the fake implements the baseline semantics, the Lua was never run.
 * The R2-P2-056 review already flagged the gap ("Lua SCAN not run on a
 * real Redis on the Mac; deployment smoke item"). This class closes it:
 * no fake, a real server, the real scripts.
 *
 * Skips when no real Redis is reachable, like other environment-bound
 * tests in this repo skip on missing extensions.
 */
class DeviceStateRealRedisTest extends TestCase
{
    use RefreshDatabase;

    private const NODE = 777001;
    private const PEER = 777002;
    private const TTL = 300;

    private \Redis $raw;
    private string $prefix;
    /** @var int[] */
    private array $userIds = [];
    private DeviceStateService $devices;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis unavailable');
        }
        $host = (string) config('database.redis.default.host', '127.0.0.1');
        $port = (int) config('database.redis.default.port', 6379);
        $db = (int) config('database.redis.default.database', 0);
        $this->raw = new \Redis();
        try {
            if (!$this->raw->connect($host, $port, 1.5)) {
                $this->markTestSkipped('real Redis unreachable');
            }
            $this->raw->select($db);
            $this->raw->ping();
        } catch (\Throwable) {
            $this->markTestSkipped('real Redis unreachable');
        }
        // Raw client must address keys exactly as the Lua script does:
        // no client-side prefixing on this side.
        $this->raw->setOption(\Redis::OPT_PREFIX, '');

        $this->prefix = (string) config('database.redis.options.prefix', '');
        $this->devices = app(DeviceStateService::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $uid) {
            $this->raw->del($this->prefix . 'user_devices:' . $uid);
            $this->raw->del($this->prefix . 'device:db_throttle:' . $uid);
        }
        parent::tearDown();
    }

    private function makeUser(array $overrides = []): User
    {
        $user = User::forceCreate(array_merge([
            'email' => 'realredis-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
        $this->userIds[] = $user->id;
        return $user;
    }

    private function key(int $uid): string
    {
        return $this->prefix . 'user_devices:' . $uid;
    }

    public function test_complete_report_replaces_node_snapshot_on_real_redis(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser(['online_count' => 2]);
        $c = $this->makeUser(['online_count' => 1]);
        $now = time();
        $stale = (string) ($now - self::TTL - 600);

        // A: one stale field of NODE that the new report drops, one stale
        // field of NODE that the report carries again, one fresh field of
        // PEER that must survive byte-identical.
        $this->raw->hMSet($this->key($a->id), [
            self::NODE . ':203.0.113.9' => $stale,
            self::NODE . ':198.51.100.23' => $stale,
            self::PEER . ':203.0.113.10' => (string) $now,
        ]);
        // B: not in the report at all. Its fresh NODE field must still be
        // deleted (a complete report replaces the node's whole snapshot),
        // its PEER field must survive.
        $this->raw->hMSet($this->key($b->id), [
            self::NODE . ':203.0.113.11' => (string) $now,
            self::PEER . ':203.0.113.12' => (string) $now,
        ]);
        // C: no NODE fields, not in the report -- fully untouched.
        $this->raw->hMSet($this->key($c->id), [
            self::PEER . ':203.0.113.13' => (string) $now,
        ]);

        $before = time();
        $this->devices->reportDevices(self::NODE, [
            $a->id => ['198.51.100.23', '198.51.100.24'],
        ], true);
        $after = time();

        $hashA = $this->raw->hGetAll($this->key($a->id));
        $this->assertArrayNotHasKey(self::NODE . ':203.0.113.9', $hashA, 'stale dropped field of the reporting node must be cleaned');
        $this->assertArrayHasKey(self::NODE . ':198.51.100.23', $hashA, 'reported field must be present');
        $this->assertArrayHasKey(self::NODE . ':198.51.100.24', $hashA);
        $refreshed = (int) $hashA[self::NODE . ':198.51.100.23'];
        $this->assertGreaterThanOrEqual($before, $refreshed, 'reported field must be re-stamped with the report time');
        $this->assertLessThanOrEqual($after, $refreshed);
        $this->assertSame((string) $now, $hashA[self::PEER . ':203.0.113.10'], 'other node field must survive untouched');

        $hashB = $this->raw->hGetAll($this->key($b->id));
        $this->assertArrayNotHasKey(self::NODE . ':203.0.113.11', $hashB, 'complete snapshot replaces the node snapshot even for users absent from the report');
        $this->assertSame((string) $now, $hashB[self::PEER . ':203.0.113.12']);

        // TTL per the reviewed contract: the write loop EXPIREs keys of
        // reported users (with >= 1 IP) to TTL; unreported keys get none.
        $ttlA = $this->raw->ttl($this->key($a->id));
        $this->assertGreaterThan(0, $ttlA);
        $this->assertLessThanOrEqual(self::TTL, $ttlA);
        $this->assertSame(-1, $this->raw->ttl($this->key($b->id)), 'unreported user key must not gain a TTL from the write loop');
        $this->assertSame(-1, $this->raw->ttl($this->key($c->id)));

        // The service's own read path sees exactly the new snapshot.
        $nodeDevices = $this->devices->getNodeDevices(self::NODE);
        $this->assertEqualsCanonicalizing(['198.51.100.23', '198.51.100.24'], $nodeDevices[$a->id] ?? []);
        $this->assertArrayNotHasKey($b->id, $nodeDevices);

        // Affected users got their DB counters refreshed through
        // notifyUpdate; the untouched user did not change.
        $this->assertSame(3, (int) $a->fresh()->online_count, 'A: 2 reported IPs + 1 surviving peer IP');
        $this->assertSame(1, (int) $b->fresh()->online_count, 'B: only the peer IP remains');
        $this->assertSame(1, (int) $c->fresh()->online_count);
    }

    public function test_legacy_report_never_deletes_on_real_redis(): void
    {
        $d = $this->makeUser();
        $stale = (string) (time() - self::TTL - 600);
        $this->raw->hMSet($this->key($d->id), [
            self::NODE . ':203.0.113.21' => $stale,
        ]);

        $this->devices->reportDevices(self::NODE, [
            $d->id => ['198.51.100.30'],
        ], false);

        $hash = $this->raw->hGetAll($this->key($d->id));
        $this->assertSame($stale, $hash[self::NODE . ':203.0.113.21'] ?? null, 'legacy (incomplete) reports must not authorize deletions');
        $this->assertArrayHasKey(self::NODE . ':198.51.100.30', $hash);
    }

    public function test_eval_failure_logs_with_context_and_throws_explicitly(): void
    {
        $e = $this->makeUser();
        // Data-poison injection against the real server: a string sitting
        // where the script expects a hash makes HKEYS fail inside the Lua
        // cleanup branch, so eval returns false -- the exact production
        // failure shape of 2026-12-28, produced end-to-end.
        $this->raw->set($this->key($e->id), 'not-a-hash');

        Log::spy();
        $thrown = null;
        try {
            $this->devices->reportDevices(self::NODE, [
                $e->id => ['198.51.100.40'],
            ], true);
        } catch (\Throwable $t) {
            $thrown = $t;
        }

        $this->assertInstanceOf(\RuntimeException::class, $thrown, 'eval failure must surface as the explicit guard exception, not the masked foreach error');
        $this->assertStringContainsString('redis script failed', $thrown->getMessage());
        Log::shouldHaveReceived('error')
            ->with('device state report: redis script failed', Mockery::on(
                fn ($ctx) => ($ctx['node_id'] ?? null) === self::NODE
                    && ($ctx['complete'] ?? null) === true
                    && ($ctx['script'] ?? null) === 'reportDevices complete-cleanup+write'
            ))
            ->once();
        // The failed script is atomic: nothing was written.
        $this->assertSame('not-a-hash', $this->raw->get($this->key($e->id)));
    }
}
