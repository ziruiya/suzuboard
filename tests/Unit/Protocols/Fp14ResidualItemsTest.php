<?php

namespace Tests\Unit\Protocols;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\Shadowrocket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * FP-14 residual items (fingerprint council verdict 2026-12-18, batch E).
 *
 * Item 1: Shadowrocket STATUS line copy neutralisation — decorative copy
 *         only; the structural fields (↑/↓/TOT/Expires numeric slots) must
 *         stay position-for-position isomorphic with the legacy line.
 * Item 2: Clash external-controller secret — verified absent from every
 *         built-in template and builder (2026-12-18 code + live samples);
 *         pinned here so a fixed fleet-wide secret can never regress in.
 */
class Fp14ResidualItemsTest extends TestCase
{
    // Isolation: the Clash-family build path reads the v2_subscribe_templates
    // table via subscribe_template(); this class must build its own schema
    // instead of borrowing a table created by an earlier suite in the same
    // process (full-suite runs exposed the missing table, 2026-12-19).
    use RefreshDatabase;

    private function shadowrocketFirstLine(array $user): string
    {
        $response = (new Shadowrocket($user, []))->handle();
        $decoded = base64_decode($response->getContent(), true);
        $this->assertNotFalse($decoded);
        return strtok($decoded, "\r\n");
    }

    private function statusUser(): array
    {
        $gib = 1024 * 1024 * 1024;
        return [
            'u' => (int) round(0.27 * $gib),
            'd' => (int) round(1.03 * $gib),
            'transfer_enable' => 200 * $gib,
            // F-TP-25-43: pin the instant in UTC so the rendered date does
            // not depend on the host default timezone.
            'expired_at' => (new \DateTimeImmutable('2029-11-03 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(),
        ];
    }

    public function test_status_line_uses_neutral_copy(): void
    {
        $line = $this->shadowrocketFirstLine($this->statusUser());
        $this->assertSame('STATUS=↑:0.27GB,↓:1.03GB,TOT:200GB Expires:2029-11-03', $line);
        $this->assertStringNotContainsString('🚀', $line);
        $this->assertStringNotContainsString('💡', $line);
    }

    public function test_status_line_numeric_slots_isomorphic_with_legacy(): void
    {
        $line = $this->shadowrocketFirstLine($this->statusUser());
        // Legacy line for the same account values (pre-FP-14 sample).
        $legacy = 'STATUS=🚀↑:0.27GB,↓:1.03GB,TOT:200GB💡Expires:2029-11-03';
        // Skeleton = line with the copy layer removed (decorative emoji in
        // the legacy line, separator space in the new line). The structural
        // fields and numeric slots must be byte-identical after this.
        $skeleton = static fn (string $s): string => str_replace(['🚀', '💡', ' '], '', $s);
        $this->assertSame($skeleton($legacy), $skeleton($line));
        // Numeric slots must be extractable at the documented positions.
        $pattern = '/^STATUS=↑:(?<upload>[\d.]+)GB,↓:(?<download>[\d.]+)GB,TOT:(?<total>[\d.]+)GB Expires:(?<expires>\d{4}-\d{2}-\d{2}|N\/A)$/u';
        $this->assertMatchesRegularExpression($pattern, $line);
        preg_match($pattern, $line, $m);
        $this->assertSame('0.27', $m['upload']);
        $this->assertSame('1.03', $m['download']);
        $this->assertSame('200', $m['total']);
        $this->assertSame('2029-11-03', $m['expires']);
    }

    public function test_status_line_without_expiry_still_parses(): void
    {
        $user = $this->statusUser();
        $user['expired_at'] = null;
        $line = $this->shadowrocketFirstLine($user);
        $this->assertSame('STATUS=↑:0.27GB,↓:1.03GB,TOT:200GB Expires:N/A', $line);
    }

    public function test_clash_family_output_has_no_external_controller_secret(): void
    {
        $user = ['u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => 0];
        foreach ([Clash::class, ClashMeta::class] as $protocol) {
            $response = (new $protocol($user, []))->handle();
            $config = Yaml::parse($response->getContent());
            $this->assertIsArray($config);
            $this->assertSame('127.0.0.1:9090', $config['external-controller']);
            $this->assertArrayNotHasKey('secret', $config, $protocol . ' must not emit a fleet-wide external-controller secret');
        }
    }

    public function test_clash_family_output_with_nodes_has_no_secret_at_any_depth(): void
    {
        // F-TP-25-42: with real nodes rendered into proxies, no 'secret'
        // key may appear at ANY depth of the output (top level, proxy
        // entries, groups) — the empty-node output alone cannot prove it.
        $user = ['u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => 0];
        $server = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => \App\Models\Server::TYPE_TROJAN,
            'password' => 'test-password',
            'protocol_settings' => ['tls' => 1, 'network' => 'tcp'],
        ];
        foreach ([Clash::class, ClashMeta::class] as $protocol) {
            $response = (new $protocol($user, [$server]))->handle();
            $config = Yaml::parse($response->getContent());
            $this->assertIsArray($config);
            $this->assertNotEmpty($config['proxies'] ?? [], $protocol . ' fixture must render at least one proxy');
            $keys = [];
            $walk = function ($node) use (&$walk, &$keys) {
                if (is_array($node)) {
                    foreach ($node as $k => $v) {
                        $keys[] = (string) $k;
                        $walk($v);
                    }
                }
            };
            $walk($config);
            $this->assertNotContains('secret', $keys, $protocol . ' must not emit a secret key at any depth');
        }
    }
}
