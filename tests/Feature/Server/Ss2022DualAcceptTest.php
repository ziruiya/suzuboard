<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeConfigProjection;
use App\Services\ServerKeyResolver;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * BF A-route: the SS2022 key transition is staged dual-accept, not
 * the original D-P1-02 atomic flip.
 *
 *   backfill -> stage 1: the agent projection advertises BOTH keys
 *     while the subscription password still carries the legacy key,
 *     so nothing changes for users yet;
 *   advance  -> stage 2: the subscription password flips to the
 *     stored random key while the legacy key stays accepted, so
 *     un-refreshed clients keep working;
 *   advance  -> stage 3: the legacy key is retired for the node.
 *
 * Nodes born after D-P1-02 start at stage 3: they never had a
 * legacy key on the wire and must never be dual-opened.
 */
class Ss2022DualAcceptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // R2-P1-01: legacy acceptance now defaults OFF; this suite
        // exercises the dual-accept migration window, so it opts in
        // explicitly (the production default stays closed).
        config(['ss2022.accept_legacy_key' => true]);
    }

    private const TS = '2026-01-02 03:04:05';
    private const CIPHER = '2022-blake3-aes-256-gcm';

    private function makeSsNode(array $extra = []): Server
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
            'protocol_settings' => ['cipher' => self::CIPHER],
        ], $extra));
        $server->forceFill(['created_at' => self::TS])->saveQuietly();
        return $server->refresh();
    }

    /** Turn a born-closed node back into a pre-D-P1-02 legacy node. */
    private function makeLegacyNode(array $extra = []): Server
    {
        $node = $this->makeSsNode($extra);
        $node->forceFill([
            'ss2022_key' => null,
            'ss2022_key_stage' => ServerKeyResolver::STAGE_UNSTAGED,
        ])->saveQuietly();
        return $node->refresh();
    }

    private function legacyKey(Server $node): string
    {
        return Helper::getServerKey($node->created_at, 32);
    }

    private function storedKey(Server $node): string
    {
        return base64_encode(substr((string) base64_decode($node->ss2022_key, true), 0, 32));
    }

    private function makeUser(): User
    {
        $user = new User();
        $user->forceFill(['uuid' => '0f4b8c7a-1234-4abc-9def-0123456789ab']);
        return $user;
    }

    public function test_new_node_is_born_closed_with_no_legacy_key_accepted(): void
    {
        $node = $this->makeSsNode();
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($node));
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));
        $this->assertNotContains($this->legacyKey($node), ServerKeyResolver::acceptedKeys($node));
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));

        $projection = NodeConfigProjection::project($node);
        $this->assertSame($this->storedKey($node), $projection['server_key']);
        $this->assertSame([$this->storedKey($node)], $projection['server_keys']);
    }

    public function test_stage1_backfill_advertises_both_keys_but_subscription_stays_legacy(): void
    {
        $node = $this->makeLegacyNode();
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame([$this->legacyKey($node)], ServerKeyResolver::acceptedKeys($node));

        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));
        $node = $node->refresh();

        $this->assertNotEmpty($node->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));

        // Both keys are advertised to the agent, legacy first...
        $this->assertSame(
            [$this->legacyKey($node), $this->storedKey($node)],
            ServerKeyResolver::acceptedKeys($node)
        );
        $projection = NodeConfigProjection::project($node);
        $this->assertSame([$this->legacyKey($node), $this->storedKey($node)], $projection['server_keys']);

        // ...but nothing has changed for users yet.
        $this->assertSame($this->legacyKey($node), $projection['server_key']);
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame(
            $this->legacyKey($node),
            explode(':', $node->generateServerPassword($this->makeUser()))[0]
        );
    }

    public function test_stage2_flips_subscription_to_stored_key_while_legacy_stays_accepted(): void
    {
        $node = $this->makeLegacyNode();
        Artisan::call('ss2022:backfill-keys');
        $node = $node->refresh();

        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-dual-verified' => true,
        ]));
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($node));

        // Refreshed subscriptions get the random key...
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame(
            $this->storedKey($node),
            explode(':', $node->generateServerPassword($this->makeUser()))[0]
        );
        $projection = NodeConfigProjection::project($node);
        $this->assertSame($this->storedKey($node), $projection['server_key']);

        // ...and un-refreshed clients keep working: the legacy key
        // is still in the agent's acceptance list.
        $this->assertSame(
            [$this->storedKey($node), $this->legacyKey($node)],
            $projection['server_keys']
        );
    }

    public function test_stage3_retires_the_legacy_key(): void
    {
        $node = $this->makeLegacyNode();
        Artisan::call('ss2022:backfill-keys');
        Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-dual-verified' => true,
        ]);
        // F-P-03-05 (R2-P2-043): the 2->3 close now requires its own
        // attestation plus a verifiable full refresh cycle in stage 2.
        $node->refresh()->forceFill(['ss2022_stage2_at' => time() - 90000])->saveQuietly();
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-refresh-cycle-elapsed' => true,
        ]));
        $node = $node->refresh();

        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($node));
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));
    }

    public function test_advance_refuses_skips_backwards_and_unkeyed_nodes(): void
    {
        // Born closed: nothing to advance.
        $born = $this->makeSsNode();
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', ['server' => $born->id]));
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($born->refresh()));

        // No stored key: backfill must come first.
        $legacy = $this->makeLegacyNode();
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', ['server' => $legacy->id]));
        $legacy = $legacy->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($legacy));
        $this->assertEmpty($legacy->ss2022_key);

        // Stage skipping (1 -> 3) is refused.
        Artisan::call('ss2022:backfill-keys');
        $legacy = $legacy->refresh();
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $legacy->id,
            '--to' => ServerKeyResolver::STAGE_CLOSED,
        ]));
        $this->assertSame(
            ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY,
            ServerKeyResolver::stage($legacy->refresh())
        );
    }

    public function test_rollback_from_stage2_reverts_key_and_stage(): void
    {
        $node = $this->makeLegacyNode();
        Artisan::call('ss2022:backfill-keys');
        Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-dual-verified' => true,
        ]);
        $node = $node->refresh();
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));

        $this->assertSame(0, Artisan::call('ss2022:rollback-key', ['server' => $node->id, '--confirm-clear-stored-key' => true]));
        $node = $node->refresh();
        $this->assertEmpty($node->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($node));
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame([$this->legacyKey($node)], ServerKeyResolver::acceptedKeys($node));
    }

    public function test_backfill_never_reopens_or_rotates_a_born_closed_node(): void
    {
        $born = $this->makeSsNode();
        $key = $born->ss2022_key;

        Artisan::call('ss2022:backfill-keys');
        $born = $born->refresh();
        $this->assertSame($key, $born->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($born));
    }

    public function test_child_node_follows_its_parents_stage_and_keys(): void
    {
        $parent = $this->makeLegacyNode();
        $child = $this->makeLegacyNode(['parent_id' => $parent->id]);

        Artisan::call('ss2022:backfill-keys');
        $parent = $parent->refresh();
        $child = $child->refresh();

        // Stage and keys are the parent's: the child has no
        // transition of its own.
        $this->assertSame(
            ServerKeyResolver::acceptedKeys($parent),
            ServerKeyResolver::acceptedKeys($child)
        );
        $this->assertCount(2, ServerKeyResolver::acceptedKeys($child));
        $this->assertSame($this->legacyKey($parent), ServerKeyResolver::effectiveKey($child));

        // Advancing via the child advances the parent.
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $child->id,
            '--confirm-dual-verified' => true,
        ]));
        $parent = $parent->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($parent));
        $this->assertSame($this->storedKey($parent), ServerKeyResolver::effectiveKey($child->refresh()));
    }

    public function test_unmigrated_legacy_node_is_unaffected(): void
    {
        $node = $this->makeLegacyNode();
        $projection = NodeConfigProjection::project($node);
        $this->assertSame($this->legacyKey($node), $projection['server_key']);
        $this->assertSame([$this->legacyKey($node)], $projection['server_keys']);
        $this->assertSame(
            $this->legacyKey($node),
            explode(':', $node->generateServerPassword($this->makeUser()))[0]
        );
    }

    public function test_advance_to_stage2_requires_dual_verified_confirmation(): void
    {
        $node = $this->makeLegacyNode();
        Artisan::call('ss2022:backfill-keys');
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));

        // F-BFA-2: without the attestation the command refuses and
        // nothing moves — stage and subscription key are unchanged.
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', ['server' => $node->id]));
        $this->assertStringContainsString('--confirm-dual-verified', Artisan::output());
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));

        // With the attestation the same advance goes through.
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-dual-verified' => true,
        ]));
        $this->assertSame(
            ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED,
            ServerKeyResolver::stage($node->refresh())
        );

        // F-P-03-05 (R2-P2-043) supersedes the old asymmetry this
        // test used to assert: 2->3 DOES retire key material (the
        // legacy key stops being accepted), so it now requires its
        // own attestation (--confirm-refresh-cycle-elapsed) and a
        // verifiable full refresh cycle spent in stage 2.
        $this->assertNotSame(0, Artisan::call('ss2022:advance-key', ['server' => $node->id]));
        $this->assertSame(
            ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED,
            ServerKeyResolver::stage($node->refresh())
        );
        $node->forceFill(['ss2022_stage2_at' => time() - 90000])->saveQuietly();
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-refresh-cycle-elapsed' => true,
        ]));
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($node->refresh()));
    }

    public function test_backfill_lands_key_and_stage_in_a_single_write(): void
    {
        $node = $this->makeLegacyNode();

        // F-BFA-1: exactly one UPDATE against v2_server for the
        // backfilled node — key and stage travel in the same write,
        // so no crash can strand the node at "key written, stage 0".
        $updates = [];
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower($query->sql), 'update')
                && str_contains($query->sql, 'v2_server')) {
                $updates[] = $query;
            }
        });
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));

        $this->assertCount(1, $updates);
        $node = $node->refresh();
        // The one write must itself carry both fields together -- a
        // count alone cannot distinguish that from a write that set
        // only one of them.
        $this->assertStringContainsString('ss2022_key', $updates[0]->sql);
        $this->assertStringContainsString('ss2022_key_stage', $updates[0]->sql);
        $this->assertContains($node->ss2022_key, $updates[0]->bindings);
        $this->assertContains(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, $updates[0]->bindings);
        $this->assertNotEmpty($node->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));
    }

    public function test_keyed_stage0_leftover_recovers_via_rollback_then_backfill(): void
    {
        // The pre-F-BFA-1 failure mode, hand-built: a stored key at
        // stage 0 behaves like the old atomic flip (stored key only),
        // and backfill skips the node because it already has a key.
        $node = $this->makeLegacyNode();
        $node->forceFill([
            'ss2022_key' => ServerKeyResolver::generateStoredKey(),
        ])->saveQuietly();
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($node));
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));

        Artisan::call('ss2022:backfill-keys');
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($node->refresh()));

        // Runbook disposal path: roll back (clear key, stage 0),
        // then re-run backfill — the node lands at stage 1 with both
        // keys accepted.
        $this->assertSame(0, Artisan::call('ss2022:rollback-key', ['server' => $node->id, '--confirm-clear-stored-key' => true]));
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));
        $this->assertCount(2, ServerKeyResolver::acceptedKeys($node));
    }

    public function test_key_derivation_known_answer_vectors(): void
    {
        // DB-06 golden vectors (computed independently of Helper and of
        // the resolver's normalization code, frozen as literals):
        // DB-06 rework: production legacyKey feeds Helper::getServerKey
        // the Server model's created_at, and the model casts created_at
        // to a Unix timestamp int (Server $casts 'created_at' =>
        // 'timestamp') -- the derivation input is the int, NOT the
        // 'Y-m-d H:i:s' string. For the fixture TS the int is 1767294245
        // (app tz Asia/Shanghai) and md5('1767294245') =
        // 153b40df6e9ab77446e50f47f44906c7 (verified with two independent
        // tools), so the frozen legacy key is base64 of that hex prefix.
        $node = $this->makeSsNode();
        $this->assertSame(1767294245, $node->created_at);
        $this->assertSame('MTUzYjQwZGY2ZTlhYjc3NDQ2ZTUwZjQ3ZjQ0OTA2Yzc=', $this->legacyKey($node));
        // Stored-key normalization: a 48-byte stored key truncates to its
        // first 32 bytes, re-encoded.
        $node->forceFill(['ss2022_key' => 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8gISIjJCUmJygpKissLS4v'])->saveQuietly();
        $this->assertSame('AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=', $this->storedKey($node->refresh()));
    }
}
