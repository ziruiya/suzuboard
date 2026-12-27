<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SubscriptionUdpTest extends TestCase
{
    /**
     * Order-dependence disposition (fix-round2 rework R6): this class
     * extends the plain PHPUnit TestCase, but the YAML builders it drives
     * construct protocol objects whose AbstractProtocol constructor runs
     * HookManager::filter(), which resolves through the App facade --
     * with no facade root the class errors standalone ("A facade root
     * has not been set") and only passed in mixed runs because an
     * earlier Feature test had left a booted application's facade root
     * behind. HookManager only needs a container (an empty one yields
     * no registered filters, so filter() returns its input unchanged),
     * so give the facade a bare container for this class and clear it
     * afterwards; the class is then green in any execution order.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        // The App facade's accessor is the 'app' binding itself; a bare
        // container does not self-bind the way Application does.
        $container->instance('app', $container);
        $container->instance(Container::class, $container);
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    /** F-TP-25-45: array_merge (not union) so an override always wins,
     *  even if server() later grows a suzu_udp_enabled default. */
    private function withUdp(array $server, bool $enabled): array
    {
        return array_merge($server, ['suzu_udp_enabled' => $enabled]);
    }

    public function test_text_exporters_honor_profile_udp_and_preserve_legacy_bytes(): void
    {
        foreach ([
            [Loon::class, 'buildVless', 'udp=', 'Node=VLESS,node.example.test,443,test-password,alterId=0,udp=true,over-tls=true,skip-cert-verify=false,transport=tcp'],
            [Surge::class, 'buildTrojan', 'udp-relay=', 'Node = trojan,node.example.test,443,password=test-password,tfo=true,udp-relay=true'],
            [Surfboard::class, 'buildTrojan', 'udp-relay=', 'Node=trojan,node.example.test,443,password=test-password,tfo=true,udp-relay=true'],
            [QuantumultX::class, 'buildTrojan', 'udp-relay=', 'trojan=node.example.test:443,password=test-password,over-tls=true,tls-verification=true,fast-open=true,udp-relay=true,tag=Node'],
        ] as [$exporter, $builder, $flag, $baseline]) {
            $server = $this->server();
            $baseline .= "\r\n";
            $this->assertSame($baseline, $exporter::$builder('test-password', $server), $exporter);
            $this->assertSame($baseline, $exporter::$builder('test-password', $this->withUdp($server, true)), $exporter);
            $this->assertSame(str_replace($flag . 'true', $flag . 'false', $baseline),
                $exporter::$builder('test-password', $this->withUdp($server, false)), $exporter);
        }
    }

    public function test_yaml_exporters_honor_profile_udp_and_preserve_legacy_fields(): void
    {
        $baseline = [
            'name' => 'Node', 'type' => 'trojan', 'server' => 'node.example.test', 'port' => 443,
            'password' => 'test-password', 'udp' => true, 'skip-cert-verify' => false, 'network' => 'tcp',
        ];
        foreach ([Clash::class, ClashMeta::class, Stash::class] as $exporter) {
            $server = $this->server();
            $this->assertSame($baseline, $exporter::buildTrojan('test-password', $server), $exporter);
            $this->assertSame($baseline, $exporter::buildTrojan('test-password', $this->withUdp($server, true)), $exporter);
            $this->assertSame(array_replace($baseline, ['udp' => false]),
                $exporter::buildTrojan('test-password', $this->withUdp($server, false)), $exporter);
        }
    }

    public function test_yaml_vmess_and_vless_builders_honor_profile_udp(): void
    {
        // F-TP-25-46: UDP coverage beyond Trojan — the VMess/VLESS YAML
        // builders of the Clash family must honour the same switch.
        $uuid = '00000000-0000-0000-0000-000000000001';
        foreach ([Clash::class, ClashMeta::class, Stash::class] as $exporter) {
            $vmessServer = $this->server();
            $vmessServer['type'] = \App\Models\Server::TYPE_VMESS;
            $vmessServer['protocol_settings'] = ['tls' => 0, 'network' => 'tcp'];
            $vmess = $exporter::buildVmess($uuid, $this->withUdp($vmessServer, false));
            $this->assertSame(false, $vmess['udp'] ?? null, $exporter . ' buildVmess must honour suzu_udp_enabled=false');
            $vmessOn = $exporter::buildVmess($uuid, $this->withUdp($vmessServer, true));
            $this->assertSame(true, $vmessOn['udp'] ?? null, $exporter . ' buildVmess must honour suzu_udp_enabled=true');

            $vlessServer = $this->server();
            $vlessServer['type'] = \App\Models\Server::TYPE_VLESS;
            $vlessServer['protocol_settings'] = ['tls' => 0, 'network' => 'tcp'];
            // Stash::buildVless is an instance method; the others are static.
            $buildVless = $exporter === Stash::class
                ? fn ($pw, $srv) => (new Stash([], []))->buildVless($pw, $srv)
                : fn ($pw, $srv) => $exporter::buildVless($pw, $srv);
            $vless = $buildVless($uuid, $this->withUdp($vlessServer, false));
            $this->assertSame(false, $vless['udp'] ?? null, $exporter . ' buildVless must honour suzu_udp_enabled=false');
            $vlessOn = $buildVless($uuid, $this->withUdp($vlessServer, true));
            $this->assertSame(true, $vlessOn['udp'] ?? null, $exporter . ' buildVless must honour suzu_udp_enabled=true');
        }
    }

    private function server(): array
    {
        return [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_TROJAN, 'protocol_settings' => ['tls' => 1, 'network' => 'tcp'],
        ];
    }
}
