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
use PHPUnit\Framework\TestCase;

class SubscriptionUdpTest extends TestCase
{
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
            $this->assertSame($baseline, $exporter::$builder('test-password', $server + ['suzu_udp_enabled' => true]), $exporter);
            $this->assertSame(str_replace($flag . 'true', $flag . 'false', $baseline),
                $exporter::$builder('test-password', $server + ['suzu_udp_enabled' => false]), $exporter);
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
            $this->assertSame($baseline, $exporter::buildTrojan('test-password', $server + ['suzu_udp_enabled' => true]), $exporter);
            $this->assertSame(array_replace($baseline, ['udp' => false]),
                $exporter::buildTrojan('test-password', $server + ['suzu_udp_enabled' => false]), $exporter);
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
