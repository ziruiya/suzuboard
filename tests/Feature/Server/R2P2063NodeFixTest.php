<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\NodeConfigProjection;
use App\Services\NodeCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * R2-P2-063 (P-25 singles):
 *  F-P-25-08 — NodeConfigProjection must degrade to null/0 defaults when
 *              protocol_settings keys are missing/null/non-array, never
 *              throw a warning/TypeError that aborts the whole batch.
 *  F-P-25-11 — NodeCredentialService::verifyGlobal must fail closed at
 *              this layer when the global token is unconfigured/empty
 *              or the submitted token is empty.
 */
class R2P2063NodeFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        admin_setting([
            'server_token' => 'global-token',
            'server_ws_enable' => 0,
        ]);
        Bus::fake();
    }

    private function node(string $type, mixed $settings): Server
    {
        // Bypass the Server model's protocol_settings accessor/mutator,
        // which normalizes settings against per-type defaults: the audit
        // finding is about the projection layer itself, which must stay
        // controlled for ANY settings shape it is handed (legacy rows,
        // types without a configuration map, future callers).
        $server = new class extends Server {
            public mixed $rawSettings = null;

            public function getProtocolSettingsAttribute($value)
            {
                return $this->rawSettings;
            }
        };
        $server->forceFill([
            'name' => 'fix-node',
            'type' => $type,
            'host' => 'node.example.test',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
        ]);
        $server->rawSettings = $settings;
        return $server;
    }

    public function test_projection_survives_null_protocol_settings_for_all_protocols(): void
    {
        foreach (['vmess', 'trojan', 'vless', 'hysteria', 'tuic', 'anytls', 'naive', 'http', 'mieru'] as $type) {
            $out = NodeConfigProjection::project($this->node($type, null));
            $this->assertIsArray($out, $type);
            $this->assertSame($type, $out['protocol'], $type);
        }
    }

    public function test_projection_survives_empty_protocol_settings(): void
    {
        $vmess = NodeConfigProjection::project($this->node('vmess', []));
        $this->assertSame(0, $vmess['tls']);
        $this->assertNull($vmess['tls_settings']);

        $hysteria = NodeConfigProjection::project($this->node('hysteria', []));
        $this->assertSame(0, $hysteria['version']);
        $this->assertNull($hysteria['server_name']);
        $this->assertSame(0, $hysteria['up_mbps']);
        $this->assertSame(0, $hysteria['down_mbps']);
        $this->assertNull($hysteria['tls_settings']);

        $tuic = NodeConfigProjection::project($this->node('tuic', []));
        $this->assertNull($tuic['server_name']);
        $this->assertNull($tuic['congestion_control']);

        $anytls = NodeConfigProjection::project($this->node('anytls', []));
        $this->assertNull($anytls['padding_scheme']);

        $mieru = NodeConfigProjection::project($this->node('mieru', []));
        $this->assertNull($mieru['traffic_pattern']);
        $this->assertSame('TCP', $mieru['transport']);
    }

    public function test_projection_survives_partial_and_malformed_substructures(): void
    {
        // hysteria v2 with tls present but bandwidth/obfs missing entirely
        $out = NodeConfigProjection::project($this->node('hysteria', [
            'version' => 2,
            'tls' => ['server_name' => 'hy.example.test'],
        ]));
        $this->assertSame('hy.example.test', $out['server_name']);
        $this->assertSame(0, $out['up_mbps']);
        $this->assertArrayHasKey('obfs', $out);
        $this->assertNull($out['obfs']);
        $this->assertNull($out['obfs-password']);

        // vless with tls=2 but reality_settings missing, tls_settings a string
        $out = NodeConfigProjection::project($this->node('vless', [
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'tls_settings' => 'not-an-array',
        ]));
        $this->assertNull($out['tls_settings']);
        $this->assertSame('xtls-rprx-vision', $out['flow']);

        // trojan with tls_settings scalar instead of array
        $out = NodeConfigProjection::project($this->node('trojan', [
            'tls' => 1,
            'tls_settings' => 'bad',
        ]));
        $this->assertNull($out['tls_settings']);
        $this->assertNull($out['server_name']);

        // vmess with tls_settings scalar
        $out = NodeConfigProjection::project($this->node('vmess', ['tls' => 1, 'tls_settings' => 42]));
        $this->assertSame(1, $out['tls']);
        $this->assertNull($out['tls_settings']);
    }

    public function test_projection_socks_survives_scalar_tls_settings(): void
    {
        // F-P-25-08 rework: socks branch must guard tls_settings with arr()
        // like naive/http -- scalar shapes degrade to null, never TypeError.
        $out = NodeConfigProjection::project($this->node('socks', [
            'tls' => 1,
            'tls_settings' => 'bad',
        ]));
        $this->assertSame('socks', $out['protocol']);
        $this->assertSame(1, $out['tls']);
        $this->assertNull($out['tls_settings']);

        $out = NodeConfigProjection::project($this->node('socks', [
            'tls' => 1,
            'tls_settings' => 42,
        ]));
        $this->assertNull($out['tls_settings']);
    }

    public function test_projection_valid_settings_unchanged(): void
    {
        $out = NodeConfigProjection::project($this->node('hysteria', [
            'version' => 2,
            'tls' => ['server_name' => 'hy.example.test', 'allow_insecure' => false],
            'bandwidth' => ['up' => 100, 'down' => 200],
            'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'pw'],
        ]));
        $this->assertSame('hy.example.test', $out['server_name']);
        $this->assertSame(100, $out['up_mbps']);
        $this->assertSame(200, $out['down_mbps']);
        $this->assertSame('salamander', $out['obfs']);
        $this->assertSame('pw', $out['obfs-password']);
    }

    public function test_verify_global_fails_closed_on_empty_submission(): void
    {
        $this->assertFalse(NodeCredentialService::verifyGlobal(''));
        $this->assertFalse(NodeCredentialService::verifyGlobal(null));
        $this->assertFalse(NodeCredentialService::verifyGlobal(0));
        $this->assertSame('invalid', NodeCredentialService::classify(null, ''));
        $this->assertSame('invalid', NodeCredentialService::classify(null, null));
    }

    public function test_verify_global_fails_closed_when_token_unconfigured(): void
    {
        admin_setting(['server_token' => '']);
        $this->assertFalse(NodeCredentialService::verifyGlobal(''));
        $this->assertFalse(NodeCredentialService::verifyGlobal('anything'));
        $this->assertSame('invalid', NodeCredentialService::classify(null, ''));
    }

    public function test_verify_global_positive_control(): void
    {
        $this->assertTrue(NodeCredentialService::verifyGlobal('global-token'));
        $this->assertFalse(NodeCredentialService::verifyGlobal('wrong-token'));
        $this->assertSame('handshake', NodeCredentialService::classify(null, 'global-token'));
    }
}
