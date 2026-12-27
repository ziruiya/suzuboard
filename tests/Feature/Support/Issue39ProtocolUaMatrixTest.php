<?php

namespace Tests\Feature\Support;

use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Support\ProtocolManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #39 regression: F-P-34-11 (6887eeb) changed
 * ProtocolManager::flagMatches from substring to boundary matching.
 * ClashMeta's $flags never contained the literal token "clashmeta"
 * (the old code hit it via the bare substring "meta"), so real
 * ClashMeta clients -- the bare "ClashMeta/..." UA and the ClashMi
 * compound UA that embeds "ClashMeta/1.19.0" as a delimited token --
 * fell through to the legacy Clash profile, which silently drops
 * every anytls node (the VIP group) and vless client-fingerprint.
 *
 * This suite pins, for every mainstream client UA shape, which
 * protocol profile it must land on, and proves end-to-end that the
 * ClashMi compound UA receives the full 36-node SVIP subscription
 * (9 anytls, vless with client-fingerprint) while the legacy
 * "Clash/..." UA keeps the legacy 27-node shape.
 */
class Issue39ProtocolUaMatrixTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        // Same environment shim as SubscribeFreshnessHeadersTest:
        // Setting::flush() hard-codes the redis cache store, which is
        // not usable in this environment; swap it for the array
        // driver. No assertion depends on this.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');

        $this->token = bin2hex(random_bytes(16));

        Plan::forceCreate([
            'id' => 5, 'group_id' => 2, 'transfer_enable' => 200,
            'name' => 'i39-svip', 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 99],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
        ]);

        // 429-equivalent: SVIP (plan 5) user.
        User::forceCreate([
            'email' => 'issue39@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => $this->token,
            'balance' => 0, 'commission_balance' => 0,
            'transfer_enable' => 1024 * 1024 * 1024,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'group_id' => 2, 'plan_id' => 5,
            'expired_at' => time() + 30 * 86400,
            'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);

        // Production-shaped fleet: A vless x9, B vless x9,
        // C trojan x9, VIP anytls x9 = 36 nodes, all visible to
        // group 2.
        $seq = 3900;
        $mk = function (string $type, string $name, array $settings) use (&$seq) {
            $seq++;
            DB::table('v2_server')->insert([
                'id' => $seq, 'type' => $type, 'name' => $name,
                'host' => 'h' . $seq . '.example.invalid', 'port' => '443', 'server_port' => 443,
                'group_ids' => json_encode(['2']),
                'protocol_settings' => json_encode($settings),
                'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
                'shard_id' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        for ($i = 1; $i <= 9; $i++) {
            $mk(Server::TYPE_VLESS, 'i39-a' . $i, [
                'network' => 'ws', 'tls' => 1,
                'tls_settings' => ['server_name' => 'a.example.invalid', 'allow_insecure' => false],
                'network_settings' => ['path' => '/', 'headers' => ['Host' => 'a.example.invalid']],
                'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            ]);
            $mk(Server::TYPE_VLESS, 'i39-b' . $i, [
                'network' => 'tcp', 'tls' => 1,
                'tls_settings' => ['server_name' => 'b.example.invalid', 'allow_insecure' => false],
                'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            ]);
            $mk(Server::TYPE_TROJAN, 'i39-c' . $i, [
                // Production C group shape: trojan over grpc. The
                // network key is load-bearing -- ClashMeta's strict
                // trojan network whitelist drops rows without one.
                'network' => 'grpc',
                'network_settings' => ['serviceName' => 'grpc-svc'],
                'tls' => 1,
                'tls_settings' => ['server_name' => 'c.example.invalid', 'allow_insecure' => false],
            ]);
            $mk(Server::TYPE_ANYTLS, 'i39-vip' . $i, [
                'tls' => ['server_name' => 'vip.example.invalid'],
            ]);
        }
    }

    // ---------------------------------------------------------------
    // UA -> profile matrix (flag passed exactly as ClientController
    // derives it: the lowercased User-Agent / flag parameter).
    // ---------------------------------------------------------------

    public static function uaMatrix(): array
    {
        return [
            'clashmeta bare' => ['ClashMeta/1.19.0', ClashMeta::class],
            'clashmi compound (patrol UA)' => ['ClashMi/1.0.0 platform/ios ClashMeta/1.19.0; mihomo/1.19.0', ClashMeta::class],
            'clashmi bare' => ['ClashMi/1.0.0', ClashMeta::class],
            'clash.meta dotted' => ['clash.meta', ClashMeta::class],
            'clash-meta dashed' => ['clash-meta/1.19.0', ClashMeta::class],
            'clash-verge' => ['clash-verge/2.0.0', ClashMeta::class],
            'clash verge rev words' => ['Clash Verge Rev', ClashMeta::class],
            'flclash' => ['FlClash/0.8.0', ClashMeta::class],
            'nekobox' => ['NekoBox/1.2.0', ClashMeta::class],
            'clashmetaforandroid' => ['ClashMetaForAndroid/2.10.0', ClashMeta::class],
            'clashx meta spaced token' => ['ClashX Meta/1.3.5', ClashMeta::class],
            'clashforandroid stays legacy' => ['ClashForAndroid/2.5.0', Clash::class],
            'clash legacy capital' => ['Clash/1.19.0', Clash::class],
            'clash legacy lower' => ['clash/1.19.0', Clash::class],
            'sing-box hyphen' => ['sing-box/1.14.10', SingBox::class],
            'singbox no hyphen' => ['singbox/1.14.10', SingBox::class],
            'hiddify to singbox' => ['HiddifyNext/2.0.0', SingBox::class],
            'shadowrocket' => ['Shadowrocket/2.2.0', Shadowrocket::class],
            'stash' => ['Stash/2.5.0', Stash::class],
            'surge' => ['Surge/5.0.0', Surge::class],
            'surfboard' => ['Surfboard/4.0.0', Surfboard::class],
            'loon' => ['Loon/3.0.0', Loon::class],
            'quantumult x encoded' => ['Quantumult%20X/1.4.0', QuantumultX::class],
            'v2rayn to general' => ['v2rayN/6.0', General::class],
            'sagernet to general' => ['SagerNet/0.8.0', General::class],
            'interior substring no hijack' => ['xclashmetax/1.0', null],
            'unrelated' => ['unrelated-client', null],
        ];
    }

    #[DataProvider('uaMatrix')]
    public function test_ua_lands_on_expected_profile(string $ua, ?string $expected): void
    {
        $manager = new ProtocolManager(app());
        // ClientController::getClientInfo lowercases the flag.
        $this->assertSame($expected, $manager->matchProtocolClassName(strtolower($ua)), 'UA: ' . $ua);
    }

    public function test_clashmeta_profile_admits_anytls(): void
    {
        $profile = new ClashMeta(
            user: [], servers: [], clientName: null, clientVersion: null
        );
        $this->assertContains(Server::TYPE_ANYTLS, $profile->allowedProtocols);
        // The legacy profile is the one that drops anytls; pin the
        // asymmetry that made this bug user-visible.
        $legacy = new Clash(user: [], servers: [], clientName: null, clientVersion: null);
        $this->assertNotContains(Server::TYPE_ANYTLS, $legacy->allowedProtocols);
    }

    // ---------------------------------------------------------------
    // End-to-end subscription rendering over HTTP.
    // ---------------------------------------------------------------

    private function subscribeWithUa(string $ua): string
    {
        $response = $this->call('GET', '/api/v1/client/subscribe', ['token' => $this->token], [], [], [
            'HTTP_USER_AGENT' => $ua,
        ]);
        $response->assertOk();
        return (string) $response->getContent();
    }

    private function proxyCounts(string $yamlBody): array
    {
        // The Clash template renders proxies in YAML flow style
        // ("- { name: ..., type: ... }"). Count fixture-scoped raw
        // markers in the body: fixture node names all carry the
        // i39- prefix, and "{ name: i39-" only occurs in the
        // proxies list itself (proxy-groups reference bare names).
        return [
            'total' => substr_count($yamlBody, '{ name: i39-'),
            'anytls' => substr_count($yamlBody, 'type: anytls'),
            'vless' => substr_count($yamlBody, 'type: vless'),
            'trojan' => substr_count($yamlBody, 'type: trojan'),
            'fingerprint' => substr_count($yamlBody, 'client-fingerprint:'),
        ];
    }

    public function test_clashmi_compound_ua_gets_full_svip_subscription(): void
    {
        $counts = $this->proxyCounts($this->subscribeWithUa('ClashMi/1.0.0 platform/ios ClashMeta/1.19.0; mihomo/1.19.0'));
        $this->assertSame(36, $counts['total']);
        $this->assertSame(9, $counts['anytls'], 'VIP anytls nodes must survive the ClashMeta profile');
        $this->assertSame(18, $counts['vless']);
        $this->assertSame(9, $counts['trojan']);
        $this->assertSame(18, $counts['fingerprint'], 'vless entries must carry client-fingerprint under ClashMeta');
    }

    public function test_clashmeta_bare_ua_gets_full_svip_subscription(): void
    {
        $counts = $this->proxyCounts($this->subscribeWithUa('ClashMeta/1.19.0'));
        $this->assertSame(36, $counts['total']);
        $this->assertSame(9, $counts['anytls']);
        $this->assertSame(18, $counts['fingerprint']);
    }

    public function test_legacy_clash_ua_keeps_legacy_shape(): void
    {
        $counts = $this->proxyCounts($this->subscribeWithUa('Clash/1.19.0'));
        $this->assertSame(27, $counts['total']);
        $this->assertSame(0, $counts['anytls'], 'legacy Clash profile drops anytls by design');
    }
}
