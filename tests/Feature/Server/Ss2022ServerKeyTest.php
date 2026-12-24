<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeConfigProjection;
use App\Services\ServerKeyResolver;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * D-P1-02: SS2022 server keys are per-node random secrets, resolved
 * through one place (ServerKeyResolver) so the agent projection and
 * the subscription password can never disagree again — including
 * the two ways they disagreed before: child nodes (parent vs own
 * created_at) and the chacha20-poly1305 cipher (projection null).
 *
 * The legacy timestamp derivation survives only as the resolver's
 * fallback for nodes without a stored key — the transition window.
 */
class Ss2022ServerKeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // R2-P1-01: legacy acceptance now defaults OFF; parts of
        // this suite exercise the legacy fallback / transition
        // window, so it opts in explicitly.
        config(['ss2022.accept_legacy_key' => true]);
    }

    private const TS = '2026-01-02 03:04:05';

    private function makeSsNode(string $cipher, array $extra = []): Server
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
        $server->forceFill(['created_at' => self::TS])->saveQuietly();
        return $server->refresh();
    }

    private function clearStoredKey(Server $server): Server
    {
        $server->forceFill(['ss2022_key' => null])->saveQuietly();
        return $server->refresh();
    }

    public function test_new_ss_node_is_born_with_a_stored_key(): void
    {
        $node = $this->makeSsNode('2022-blake3-aes-256-gcm');
        $this->assertNotEmpty($node->ss2022_key);
        $this->assertSame(32, strlen((string) base64_decode($node->ss2022_key, true)));

        $vmess = Server::create([
            'name' => 'vmess-node', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
        $this->assertEmpty($vmess->ss2022_key);
    }

    public function test_nodes_created_in_the_same_second_get_different_keys(): void
    {
        $a = $this->makeSsNode('2022-blake3-aes-256-gcm');
        $b = $this->makeSsNode('2022-blake3-aes-256-gcm');
        // created_at is cast to a unix timestamp int in this model;
        // pin each node to the fixture timestamp independently
        // (1767294245 = '2026-01-02 03:04:05' Asia/Shanghai) instead
        // of asserting the two fixture values against each other.
        $this->assertSame(1767294245, $a->created_at);
        $this->assertSame(1767294245, $b->created_at);
        $this->assertNotSame($a->ss2022_key, $b->ss2022_key);

        $keyA = ServerKeyResolver::effectiveKey($a);
        $keyB = ServerKeyResolver::effectiveKey($b);
        $this->assertNotSame($keyA, $keyB);
        // Neither key can be recomputed from the public creation time.
        $this->assertNotSame(Helper::getServerKey($a->created_at, 32), $keyA);
        $this->assertNotSame(Helper::getServerKey($b->created_at, 32), $keyB);
    }

    public function test_effective_key_sizes_and_all_outputs_agree_per_cipher(): void
    {
        $user = new User();
        $user->forceFill(['uuid' => '0f4b8c7a-1234-4abc-9def-0123456789ab']);

        foreach (['2022-blake3-aes-128-gcm' => 16, '2022-blake3-aes-256-gcm' => 32, '2022-blake3-chacha20-poly1305' => 32] as $cipher => $size) {
            $node = $this->makeSsNode($cipher);
            $key = ServerKeyResolver::effectiveKey($node);
            $this->assertNotNull($key, $cipher);
            $this->assertSame($size, strlen((string) base64_decode($key, true)), $cipher);

            // The agent projection and the subscription password agree.
            $projection = NodeConfigProjection::project($node);
            $this->assertSame($key, $projection['server_key'], $cipher);
            $password = $node->generateServerPassword($user);
            $this->assertSame($key, explode(':', $password)[0], $cipher);
            // The model accessor agrees too.
            $this->assertSame($key, $node->server_key, $cipher);
        }
    }

    public function test_chacha20_projection_is_no_longer_null(): void
    {
        $node = $this->makeSsNode('2022-blake3-chacha20-poly1305');
        $projection = NodeConfigProjection::project($node);
        $this->assertNotNull($projection['server_key']);
        $this->assertSame(32, strlen((string) base64_decode($projection['server_key'], true)));
    }

    public function test_child_node_resolves_through_its_parent_in_both_modes(): void
    {
        $parent = $this->makeSsNode('2022-blake3-aes-256-gcm');
        $child = $this->makeSsNode('2022-blake3-aes-256-gcm', ['parent_id' => $parent->id]);
        $child->forceFill(['created_at' => '2026-06-07 08:09:10'])->saveQuietly();
        $child = $child->refresh();

        // Random mode: the child's own stored key is irrelevant; the
        // parent is the key source (the parent's server instance is
        // what actually runs).
        $this->assertNotSame($child->ss2022_key, $parent->ss2022_key);
        $this->assertSame(ServerKeyResolver::effectiveKey($parent), ServerKeyResolver::effectiveKey($child));
        $this->assertSame(
            ServerKeyResolver::effectiveKey($parent),
            NodeConfigProjection::project($child)['server_key']
        );

        // Legacy mode (both keys cleared): derivation is taken from
        // the PARENT's created_at on both outputs — before the
        // resolver, the projection derived from the child's own
        // created_at and the two sides disagreed.
        $parent = $this->clearStoredKey($parent);
        $child = $this->clearStoredKey($child);
        $legacy = Helper::getServerKey($parent->created_at, 32);
        $this->assertSame($legacy, ServerKeyResolver::effectiveKey($child));
        $this->assertSame($legacy, NodeConfigProjection::project($child)['server_key']);
        $this->assertNotSame(Helper::getServerKey($child->created_at, 32), $legacy);
    }

    public function test_legacy_fallback_matches_the_old_formula_until_backfilled(): void
    {
        $node = $this->clearStoredKey($this->makeSsNode('2022-blake3-aes-128-gcm'));
        // Known vector, derived independently of the implementation:
        // the legacy formula is base64_encode(substr(md5((string)
        // $created_at), 0, 16)); this fixture's created_at is the unix
        // timestamp 1767294245 ('2026-01-02 03:04:05' Asia/Shanghai),
        // whose md5 hex digest starts 153b40df6e9ab774, giving the
        // literal below. Pinning the literal -- instead of calling
        // Helper::getServerKey, the very function the resolver
        // delegates to -- means a formula change can no longer move
        // both sides of the assertion at once.
        $this->assertSame(1767294245, $node->created_at);
        $this->assertSame('MTUzYjQwZGY2ZTlhYjc3NA==', ServerKeyResolver::effectiveKey($node));
    }

    public function test_backfill_command_is_idempotent_and_rollback_reverts(): void
    {
        $a = $this->clearStoredKey($this->makeSsNode('2022-blake3-aes-256-gcm'));
        $b = $this->clearStoredKey($this->makeSsNode('2022-blake3-aes-128-gcm'));

        Artisan::call('ss2022:backfill-keys');
        $a = $a->refresh();
        $b = $b->refresh();
        $this->assertNotEmpty($a->ss2022_key);
        $this->assertNotEmpty($b->ss2022_key);
        $firstA = $a->ss2022_key;

        Artisan::call('ss2022:backfill-keys');
        $this->assertSame($firstA, $a->refresh()->ss2022_key, 'backfill must never rotate an existing key');

        Artisan::call('ss2022:rollback-key', ['server' => $a->id, '--confirm-clear-stored-key' => true]);
        $a = $a->refresh();
        $this->assertEmpty($a->ss2022_key);
        $this->assertSame(
            Helper::getServerKey($a->created_at, 32),
            ServerKeyResolver::effectiveKey($a),
            'a rolled-back node resolves via the legacy derivation again'
        );
    }

    public function test_stored_key_is_never_serialized(): void
    {
        $node = $this->makeSsNode('2022-blake3-aes-256-gcm');
        $this->assertArrayNotHasKey('ss2022_key', $node->toArray());
    }

    public function test_non_2022_ciphers_have_no_server_key(): void
    {
        $node = $this->makeSsNode('aes-256-gcm');
        $this->assertNull(ServerKeyResolver::effectiveKey($node));
        $this->assertNull(NodeConfigProjection::project($node)['server_key']);
    }
}
