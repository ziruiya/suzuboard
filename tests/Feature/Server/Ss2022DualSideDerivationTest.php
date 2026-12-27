<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\ServerKeyResolver;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * G-03 / F-N-13-30 / F-N-16-25: panel side of the SS2022 dual-side
 * derivation. The node kernels (xboard-node 4076f6c) derive each
 * user's SS2022 password as
 *   base64(SHA-256(ServerKey . ":" . UUID)[:userKeySize])
 * with ServerKey the string NodeConfigProjection hands them
 * (ServerKeyResolver::effectiveKey); the panel must issue the
 * identical value from Server::generateServerPassword().
 *
 * The expected values below were computed independently of both
 * codebases (Python hashlib) and cross-checked against the
 * wave7-t2c chief-review sample (ServerKey "base64serverkey==",
 * UUID aaaaaaaa-1111-2222-3333-444444444444, keySize 16 =>
 * 3nBBurzVR/ANqCJZjYFfug==). A byte-level reconciliation against
 * the node implementation itself is recorded in the merge log
 * (G-03 sample table).
 */
class Ss2022DualSideDerivationTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string, string, int, string}> */
    public static function derivationVectors(): array
    {
        return [
            'chief-review vector at 16' => ['base64serverkey==', 'aaaaaaaa-1111-2222-3333-444444444444', 16, '3nBBurzVR/ANqCJZjYFfug=='],
            'chief-review inputs at 32' => ['base64serverkey==', 'aaaaaaaa-1111-2222-3333-444444444444', 32, '3nBBurzVR/ANqCJZjYFfus98pT8jgyrgBJETGCpemic='],
            'tail-differing uuid at 16' => ['base64serverkey==', 'aaaaaaaa-1111-2222-9999-999999999999', 16, 'b0ZsVFS2xFJeX+IoH3Irqw=='],
            'stored-shaped server key, uuid3, at 16' => ['AQEBAQEBAQEBAQEBAQEBAQ==', '0f4b8c7a-1234-4abc-9def-0123456789ab', 16, 'kf1SN4gihkeDPlYMxQ654A=='],
            'stored-shaped server key, uuid3, at 32' => ['AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=', '0f4b8c7a-1234-4abc-9def-0123456789ab', 32, '3TsfyC98Gm/uIHpriascwTTx/3nAuCF5t1IgKJxUGwQ='],
        ];
    }

    #[DataProvider('derivationVectors')]
    public function test_helper_derivation_matches_independent_vectors(string $serverKey, string $uuid, int $size, string $expected): void
    {
        $this->assertSame($expected, Helper::ss2022UserKey($serverKey, $uuid, $size));
    }

    public function test_tail_differing_uuids_no_longer_collide(): void
    {
        $a = Helper::ss2022UserKey('base64serverkey==', 'aaaaaaaa-1111-2222-3333-444444444444', 16);
        $b = Helper::ss2022UserKey('base64serverkey==', 'aaaaaaaa-1111-2222-9999-999999999999', 16);
        $this->assertNotSame($a, $b);
    }

    public function test_raw_uuid_truncation_is_not_produced(): void
    {
        $uuid = 'aaaaaaaa-1111-2222-3333-444444444444';
        $derived = Helper::ss2022UserKey('base64serverkey==', $uuid, 16);
        $this->assertNotSame(Helper::uuidToBase64($uuid, 16), $derived);
    }

    private function makeSsNode(string $cipher, string $storedRaw, array $extra = []): Server
    {
        $server = Server::create(array_merge([
            'name' => 'ss-node',
            'type' => Server::TYPE_SHADOWSOCKS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_id' => [1],
            'enabled' => true,
            'protocol_settings' => ['cipher' => $cipher],
        ], $extra));
        // Pin the stored key so effectiveKey is a known string:
        // storedKey() base64-decodes the stored value and re-encodes
        // its first serverKeySize bytes.
        $server->forceFill(['ss2022_key' => base64_encode($storedRaw)])->saveQuietly();
        return $server->refresh();
    }

    private function makeUser(string $uuid): User
    {
        $user = new User();
        $user->forceFill(['uuid' => $uuid]);
        return $user;
    }

    public function test_generate_server_password_aes128_matches_decided_formula(): void
    {
        $node = $this->makeSsNode('2022-blake3-aes-128-gcm', str_repeat("\x01", 32));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQ==', ServerKeyResolver::effectiveKey($node));
        $password = $node->generateServerPassword($this->makeUser('0f4b8c7a-1234-4abc-9def-0123456789ab'));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQ==:kf1SN4gihkeDPlYMxQ654A==', $password);
    }

    public function test_generate_server_password_aes256_matches_decided_formula(): void
    {
        $node = $this->makeSsNode('2022-blake3-aes-256-gcm', str_repeat("\x01", 32));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=', ServerKeyResolver::effectiveKey($node));
        $password = $node->generateServerPassword($this->makeUser('0f4b8c7a-1234-4abc-9def-0123456789ab'));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=:3TsfyC98Gm/uIHpriascwTTx/3nAuCF5t1IgKJxUGwQ=', $password);
    }

    public function test_generate_server_password_chacha_matches_decided_formula(): void
    {
        $node = $this->makeSsNode('2022-blake3-chacha20-poly1305', str_repeat("\x01", 32));
        $password = $node->generateServerPassword($this->makeUser('aaaaaaaa-1111-2222-3333-444444444444'));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=:BeG5x1rfG++Aass1wAk/ok5jI8Tk6RJ2A91QS7yysYQ=', $password);
    }

    public function test_child_node_derives_from_parent_key_source(): void
    {
        $parent = $this->makeSsNode('2022-blake3-aes-128-gcm', str_repeat("\x01", 32));
        $child = $this->makeSsNode('2022-blake3-aes-128-gcm', str_repeat("\x02", 32), ['parent_id' => $parent->id]);
        $user = $this->makeUser('0f4b8c7a-1234-4abc-9def-0123456789ab');
        $this->assertSame($parent->generateServerPassword($user), $child->generateServerPassword($user));
        $this->assertSame('AQEBAQEBAQEBAQEBAQEBAQ==:kf1SN4gihkeDPlYMxQ654A==', $child->generateServerPassword($user));
    }

    public function test_non_ss2022_paths_still_return_the_uuid(): void
    {
        $user = $this->makeUser('0f4b8c7a-1234-4abc-9def-0123456789ab');
        $vmess = Server::create([
            'name' => 'vmess-node', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
        $this->assertSame($user->uuid, $vmess->generateServerPassword($user));

        $legacyCipher = $this->makeSsNode('aes-256-gcm', str_repeat("\x01", 32));
        $this->assertSame($user->uuid, $legacyCipher->generateServerPassword($user));
    }
}
