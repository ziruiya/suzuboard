<?php

namespace Tests\Feature\SuzuEndpoint;

use App\Exceptions\SuzuEndpointException;
use App\Models\Server;
use App\Models\SuzuEndpointBinding;
use App\Models\SuzuEndpointChange;
use App\Models\SuzuEndpointContract;
use App\Services\SuzuDnsCutoverService;
use App\Services\SuzuEndpointContractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * R2-P2-069 (audit P-31, P2 singles): F-P-31-32 / 33 / 36.
 */
class R2P2069DnsContractFixTest extends TestCase
{
    use RefreshDatabase;

    private SuzuDnsCutoverService $dns;
    private SuzuEndpointBinding $binding;

    private const RECORD_URL = 'https://api.cloudflare.com/client/v4/zones/zone-1/dns_records/rec-1';
    private const OLD_IP = '192.0.2.10';
    private const NEW_IP = '198.51.100.20';
    private const THIRD_IP = '203.0.113.30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = app(SuzuDnsCutoverService::class);
        config()->set('suzu_endpoint.cloudflare.api_token', 'test-token');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        config()->set('suzu_endpoint.cloudflare.timeout', 15);

        $contract = SuzuEndpointContract::create([
            'logical_node_id' => 999,
            'version' => 1,
            'legacy_hostname' => 'node.example.test',
            'client_port' => 8443,
            'server_port' => 8443,
            'protocol' => 'vless',
            'transport' => 'tcp',
            'auth_namespace' => 'user-uuid',
            'contract_hash' => hash('sha256', 'fixture'),
            'status' => 'active',
        ]);
        $this->binding = SuzuEndpointBinding::create([
            'contract_id' => $contract->id,
            'entry_mode' => 'dns',
            'dns_zone_id' => 'zone-1',
            'dns_record_id' => 'rec-1',
            'current_entry_ip' => self::OLD_IP,
            'health_status' => 'passed',
            'revision' => 3,
        ]);
    }

    private function fakeSequence(array $steps): void
    {
        $sequence = Http::sequence();
        foreach ($steps as $content) {
            $sequence->push(['success' => true, 'result' => ['id' => 'rec-1', 'content' => $content]], 200);
        }
        Http::fake([self::RECORD_URL => $sequence]);
    }

    // F-P-31-32: lock TTL must outlive 3 serial calls at the configured timeout.
    public function test_binding_lock_ttl_covers_worst_case(): void
    {
        config()->set('suzu_endpoint.cloudflare.timeout', 15);
        $this->assertGreaterThanOrEqual(45, $this->dns->bindingLockTtlSeconds());
        config()->set('suzu_endpoint.cloudflare.timeout', 30);
        $this->assertGreaterThanOrEqual(90, $this->dns->bindingLockTtlSeconds());
        $this->assertSame(120, $this->dns->bindingLockTtlSeconds());
    }

    // F-P-31-33: rolling back a SUPERSEDED cutover must be refused and
    // must not touch DNS.
    public function test_rollback_of_superseded_cutover_is_refused(): void
    {
        $this->fakeSequence([self::OLD_IP, self::NEW_IP, self::NEW_IP, self::NEW_IP, self::THIRD_IP, self::THIRD_IP]);
        $first = $this->dns->cutover($this->binding, self::NEW_IP, 3, 1);
        $second = $this->dns->cutover($this->binding->fresh(), self::THIRD_IP, 4, 1);
        $this->assertSame(self::THIRD_IP, $this->binding->fresh()->current_entry_ip);
        Http::assertSentCount(6);

        try {
            $this->dns->rollback($first['change'], 5, 1);
            $this->fail('rollback of a superseded cutover must be refused');
        } catch (SuzuEndpointException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        Http::assertSentCount(6);
        $this->assertSame(self::THIRD_IP, $this->binding->fresh()->current_entry_ip);
        $this->assertSame(5, $this->binding->fresh()->revision);
    }

    // F-P-31-33: double rollback with a stale model copy must be refused
    // by the fresh in-lock re-check, before any API call.
    public function test_double_rollback_with_stale_copy_is_refused(): void
    {
        $this->fakeSequence([self::OLD_IP, self::NEW_IP, self::NEW_IP, self::NEW_IP, self::OLD_IP, self::OLD_IP]);
        $cut = $this->dns->cutover($this->binding, self::NEW_IP, 3, 1);
        $staleCopy = $cut['change']; // rollback_status still 'none' on this copy after rollback

        $rb = $this->dns->rollback($cut['change'], 4, 1);
        $this->assertSame(self::OLD_IP, $this->binding->fresh()->current_entry_ip);
        $this->assertSame(SuzuEndpointChange::ROLLBACK_DONE, $cut['change']->fresh()->rollback_status);

        Http::assertSentCount(6);
        try {
            $this->dns->rollback($staleCopy, 5, 1);
            $this->fail('second rollback via a stale copy must be refused');
        } catch (SuzuEndpointException $e) {
            $this->assertStringContainsString('already been rolled back', $e->getMessage());
        }
        Http::assertSentCount(6);
    }

    // F-P-31-36: latest read is inside the locked transaction; sequential
    // snapshots still produce a single ACTIVE chain 1 -> 2.
    public function test_snapshot_latest_read_is_locked_inside_transaction(): void
    {
        $src = file_get_contents(app_path('Services/SuzuEndpointContractService.php'));
        $body = substr($src, strpos($src, 'function snapshotFromServer'));
        $body = substr($body, 0, strpos($body, 'function verifyIntegrity'));
        $txPos = strpos($body, 'DB::transaction');
        $latestPos = strpos($body, 'orderByDesc');
        $lockPos = strpos($body, '->lockForUpdate()');
        $this->assertNotFalse($txPos);
        $this->assertNotFalse($lockPos, 'snapshot must lock the latest contract row');
        $this->assertTrue($txPos < $latestPos && $latestPos < $lockPos,
            'latest read must be inside the transaction and locked (tx < read < lock)');
    }

    public function test_snapshot_versions_chain_without_fork(): void
    {
        $server = Server::forceCreate([
            'type' => 'vless', 'name' => 'p31-node', 'host' => 'node.example.test',
            'port' => '8443', 'server_port' => 8443, 'group_ids' => json_encode(['1']),
            'rate' => 1, 'show' => 1, 'enabled' => 1,
            'protocol_settings' => ['network' => 'tcp'],
        ]);
        $svc = app(SuzuEndpointContractService::class);
        $r1 = $svc->snapshotFromServer($server);
        $this->assertTrue($r1['created']);
        $this->assertSame(1, $r1['contract']->version);

        $r2 = $svc->snapshotFromServer($server->fresh());
        $this->assertFalse($r2['created'], 'unchanged snapshot must be idempotent');

        $server->host = 'drifted.example.test';
        $server->save();
        $r3 = $svc->snapshotFromServer($server->fresh());
        $this->assertTrue($r3['created']);
        $this->assertSame(2, $r3['contract']->version);
        $this->assertSame(1, SuzuEndpointContract::where('logical_node_id', $server->id)
            ->where('status', SuzuEndpointContract::STATUS_ACTIVE)->count());
    }
}
