<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\ServerKeyResolver;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * FIX-P1: the legacy timestamp-derived SS2022 key is fenced in.
 *
 *  - the stored random key is preferred and is the only key
 *    material ever generated (no new path derives from created_at);
 *  - the legacy derivation is consulted only on the acceptance
 *    side, behind the ss2022.accept_legacy_key switch;
 *  - the switch defaults OFF (R2-P1-01); legacy acceptance needs
 *    an explicit opt-in (env SS2022_ACCEPT_LEGACY_KEY=true or the
 *    config value set to true) for a bounded migration window;
 *  - with the switch OFF the legacy key is rejected everywhere:
 *    never in acceptedKeys(), never issued by effectiveKey();
 *  - ss2022:backfill-keys supports --dry-run (writes nothing) and
 *    is idempotent (re-runs never rotate an existing stored key).
 */
class Ss2022LegacySwitchTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_switch_defaults_off_and_legacy_is_rejected(): void
    {
        // R2-P1-01 (F-C-02-13 / F-P-29-22): the config default and
        // the resolver fallback are both OFF now.
        $this->assertFalse(config('ss2022.accept_legacy_key'));
        $this->assertFalse(ServerKeyResolver::legacyKeyAccepted());

        $node = $this->makeLegacyNode();
        $this->assertSame([], ServerKeyResolver::acceptedKeys($node));
        $this->assertNull(ServerKeyResolver::effectiveKey($node));
    }

    public function test_switch_explicitly_on_and_legacy_still_verifies(): void
    {
        config(['ss2022.accept_legacy_key' => true]);
        $this->assertTrue(ServerKeyResolver::legacyKeyAccepted());

        $node = $this->makeLegacyNode();
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame([$this->legacyKey($node)], ServerKeyResolver::acceptedKeys($node));
    }

    public function test_rollback_key_requires_confirm_flag(): void
    {
        // R6/F7: the rollback tool lives inside the transition window -
        // with the switch at its new default (off) it refuses before the
        // confirm-flag gate is ever reached. This test's subject is the
        // flag, so the window is opened explicitly.
        config(['ss2022.accept_legacy_key' => true]);
        $node = $this->makeSsNode();
        $key = $node->ss2022_key;
        $stage = ServerKeyResolver::stage($node);
        $this->assertNotEmpty($key);

        // Without the guard flag (F-P-03-09): refusal, no change,
        // and the output names only a fingerprint, never the key.
        $this->assertSame(1, Artisan::call('ss2022:rollback-key', ['server' => $node->id]));
        $output = Artisan::output();
        $this->assertStringContainsString('--confirm-clear-stored-key', $output);
        $this->assertStringContainsString(substr(hash('sha256', (string) $key), 0, 12), $output);
        $this->assertStringNotContainsString((string) $key, $output);
        $node = $node->refresh();
        $this->assertSame($key, $node->ss2022_key);
        $this->assertSame($stage, ServerKeyResolver::stage($node));

        // With the flag: the stored key is cleared and stage reset.
        $this->assertSame(0, Artisan::call('ss2022:rollback-key', [
            'server' => $node->id,
            '--confirm-clear-stored-key' => true,
        ]));
        $node = $node->refresh();
        $this->assertEmpty($node->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($node));
    }

    public function test_stored_key_is_preferred_over_legacy(): void
    {
        // R6/F7: the legacy reference value below comes from
        // Helper::getServerKey, whose derivation is gated behind the
        // switch (merged contract); open it for the reference only.
        // The node is born-closed, so acceptance stays stored-only.
        config(['ss2022.accept_legacy_key' => true]);
        $node = $this->makeSsNode();
        $this->assertNotEmpty($node->ss2022_key);
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertNotSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));
    }

    public function test_switch_off_rejects_legacy_for_unbackfilled_node(): void
    {
        config(['ss2022.accept_legacy_key' => false]);
        $this->assertFalse(ServerKeyResolver::legacyKeyAccepted());

        $node = $this->makeLegacyNode();
        $this->assertSame([], ServerKeyResolver::acceptedKeys($node));
        $this->assertNull(ServerKeyResolver::effectiveKey($node));
    }

    public function test_switch_off_rejects_legacy_during_dual_stages(): void
    {
        // The dual-stage window presupposes the explicit opt-in.
        config(['ss2022.accept_legacy_key' => true]);
        $node = $this->makeLegacyNode();
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($node));

        // Switch on (explicit opt-in): stage 1 still issues legacy
        // and dual-accepts both keys.
        $this->assertSame($this->legacyKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame(
            [$this->legacyKey($node), $this->storedKey($node)],
            ServerKeyResolver::acceptedKeys($node)
        );

        // Switch off: legacy is neither issued nor accepted, even
        // mid-transition; the stored key takes over immediately.
        config(['ss2022.accept_legacy_key' => false]);
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));

        // Stage 2 behaves the same with the switch off.
        config(['ss2022.accept_legacy_key' => true]);
        $this->assertSame(0, Artisan::call('ss2022:advance-key', [
            'server' => $node->id,
            '--confirm-dual-verified' => true,
        ]));
        $node = $node->refresh();
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_STORED, ServerKeyResolver::stage($node));
        $this->assertSame(
            [$this->storedKey($node), $this->legacyKey($node)],
            ServerKeyResolver::acceptedKeys($node)
        );
        config(['ss2022.accept_legacy_key' => false]);
        $this->assertSame([$this->storedKey($node)], ServerKeyResolver::acceptedKeys($node));
        $this->assertSame($this->storedKey($node), ServerKeyResolver::effectiveKey($node));
    }

    public function test_new_key_generation_never_produces_timestamp_derivation(): void
    {
        // R6/F7: reference derivation is switch-gated; open the window
        // to compute the legacy values this test compares against.
        config(['ss2022.accept_legacy_key' => true]);
        $legacy = Helper::getServerKey(self::TS, 32);
        $seen = [];
        for ($i = 0; $i < 8; $i++) {
            $generated = ServerKeyResolver::generateStoredKey();
            $this->assertNotSame($legacy, $generated);
            $raw = base64_decode($generated, true);
            $this->assertNotFalse($raw);
            $this->assertSame(32, strlen($raw));
            $seen[] = $generated;
        }
        $this->assertSame(count($seen), count(array_unique($seen)), 'generated keys must be random, not derived');

        // A freshly created node's stored key is not the timestamp
        // derivation of its own creation time either.
        $node = $this->makeSsNode();
        $this->assertNotSame($this->legacyKey($node), $this->storedKey($node));
        $this->assertNotSame(Helper::getServerKey($node->created_at, 32), $node->ss2022_key);
    }

    public function test_backfill_dry_run_writes_nothing_and_real_run_is_idempotent(): void
    {
        $legacy = $this->makeLegacyNode();
        $born = $this->makeSsNode();
        $bornKey = $born->ss2022_key;

        // Dry-run: reports, writes nothing.
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('dry-run', $output);
        $this->assertStringContainsString("server {$legacy->id}", $output);
        $legacyAfterDry = $legacy->refresh();
        $this->assertEmpty($legacyAfterDry->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_UNSTAGED, ServerKeyResolver::stage($legacyAfterDry));
        $this->assertSame($bornKey, $born->refresh()->ss2022_key);

        // Real run: legacy node gets a stored key at stage 1; the
        // already-keyed node is untouched.
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));
        $legacy = $legacy->refresh();
        $this->assertNotEmpty($legacy->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($legacy));
        $firstKey = $legacy->ss2022_key;
        $this->assertSame($bornKey, $born->refresh()->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_CLOSED, ServerKeyResolver::stage($born->refresh()));

        // Second real run: idempotent — no rotation, no stage move.
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys'));
        $legacy = $legacy->refresh();
        $this->assertSame($firstKey, $legacy->ss2022_key);
        $this->assertSame(ServerKeyResolver::STAGE_DUAL_SUBSCRIPTION_LEGACY, ServerKeyResolver::stage($legacy));

        // Dry-run after backfill also changes nothing.
        $this->assertSame(0, Artisan::call('ss2022:backfill-keys', ['--dry-run' => true]));
        $this->assertSame($firstKey, $legacy->refresh()->ss2022_key);
    }

    public function test_key_derivation_known_answer_vectors(): void
    {
        // R6/F7: the legacy KAT below derives through the switch-gated
        // helper; open the window explicitly (the vectors are frozen
        // literals and do not change).
        config(['ss2022.accept_legacy_key' => true]);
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
