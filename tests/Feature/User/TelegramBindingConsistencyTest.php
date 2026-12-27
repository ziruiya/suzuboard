<?php

namespace Tests\Feature\User;

use App\Http\Controllers\V1\User\TelegramController;
use App\Models\User;
use App\Services\TelegramService;
use App\Services\UserService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__ . '/../../../plugins-core/Telegram/Plugin.php';

use Plugin\Telegram\Plugin;

/**
 * FIX-P8: Telegram binding consistency.
 *
 *  - F-G-01-174: one telegram_id must bind at most one account, and one
 *    account at most one telegram_id; conflicts are rejected explicitly.
 *  - F-P-04-31: the V1 user unbind endpoint must actually clear the
 *    binding (it previously queried a non-existent `user_id` column and
 *    wrote nothing).
 *  - The unique-index migration must deterministically de-duplicate
 *    stock duplicates (earliest binding wins) and be idempotent.
 */
class TelegramBindingConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX_NAME = 'v2_user_telegram_id_unique';
    private const CHAT_ID = 555001;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_20_000001_add_unique_index_to_v2_user_telegram_id.php');
    }

    private function makeUser(?int $telegramId = null, ?string $token = null): User
    {
        return User::forceCreate([
            'email' => 'tg-' . Str::random(8) . '@example.test',
            'password' => bcrypt('pass'),
            'uuid' => (string) Str::uuid(),
            'token' => $token ?? bin2hex(random_bytes(16)),
            'telegram_id' => $telegramId,
        ]);
    }

    /** @return array{0: Plugin, 1: array<int, string>} plugin + captured messages by reference */
    private function makePlugin(&$captured): Plugin
    {
        $captured = [];
        $service = $this->createMock(TelegramService::class);
        $service->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text) use (&$captured) {
                $captured[] = $text;
            });

        $plugin = new Plugin('Telegram');
        $prop = new \ReflectionProperty(Plugin::class, 'telegramService');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $service);
        return $plugin;
    }

    private function bindMsg(int $chatId, string $token): object
    {
        return (object) [
            'command' => '/bind',
            'args' => ['https://example.test/subscribe?token=' . $token],
            'chat_id' => $chatId,
            'message_id' => 1,
            'message_type' => 'message',
            'text' => '/bind',
            'is_private' => true,
        ];
    }

    /** Dialect-tolerant unique-violation check (F-TP-25-07/-10): SQLite
     * says "UNIQUE constraint failed: v2_user.telegram_id", MySQL says
     * "Duplicate entry ... for key 'v2_user_telegram_id_unique'". Either
     * proves the telegram_id unique constraint fired; any other
     * QueryException (connection, unrelated constraint) must not pass. */
    private function assertTelegramUniqueViolation(\Throwable $e): void
    {
        $this->assertInstanceOf(QueryException::class, $e);
        $msg = $e->getMessage();
        $this->assertTrue(
            (str_contains($msg, 'UNIQUE') && str_contains($msg, 'telegram_id'))
            || str_contains($msg, 'Duplicate entry'),
            'exception must be the telegram_id unique violation, got: ' . $msg
        );
    }

    private function hasTelegramUniqueIndex(): bool
    {
        return collect(Schema::getIndexes('v2_user'))
            ->contains(fn (array $index) => ($index['name'] ?? null) === self::INDEX_NAME
                && !empty($index['unique']));
    }

    // -----------------------------------------------------------------
    // Binding conflicts (F-G-01-174)
    // -----------------------------------------------------------------

    public function test_bind_succeeds_for_unbound_pair(): void
    {
        // F-G-01-45 (wave7-t2a2-009) RE-JUDGEMENT: this test previously
        // asserted that /bind writes telegram_id immediately - i.e. it
        // locked in the audited defect itself (a leaked subscribe token
        // completing a binding with no second factor). Under the verdict
        // flow, /bind only creates a pending confirmation record; the
        // binding takes effect on authenticated on-site approval (covered
        // end-to-end by TelegramBindPendingFlowTest).
        $user = $this->makeUser(null, 'tok-free-user');
        $plugin = $this->makePlugin($captured);

        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-free-user'));

        $this->assertNull($user->fresh()->telegram_id, 'token alone must not complete a binding');
        $this->assertNotContains('绑定成功', $captured);
        $pending = \App\Models\TelegramBindRequest::where('user_id', $user->id)
            ->where('status', \App\Models\TelegramBindRequest::STATUS_PENDING)
            ->first();
        $this->assertNotNull($pending, 'a pending confirmation record must exist');
        $this->assertSame((string) self::CHAT_ID, (string) $pending->telegram_chat_id);
        $this->assertGreaterThan(time(), (int) $pending->expires_at);
        $this->assertLessThanOrEqual(time() + \App\Models\TelegramBindRequest::TTL_SECONDS, (int) $pending->expires_at);
    }

    public function test_bind_rejected_when_telegram_already_bound_to_another_account(): void
    {
        $owner = $this->makeUser(self::CHAT_ID, bin2hex(random_bytes(16)));
        $otherToken = bin2hex(random_bytes(16));
        $other = $this->makeUser(null, $otherToken);
        $plugin = $this->makePlugin($captured);

        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, $otherToken));

        $this->assertNull($other->fresh()->telegram_id, 'conflicting bind must not write');
        $this->assertSame(self::CHAT_ID, (int) $owner->fresh()->telegram_id);
        // FIX-R2-P2-009 (F-G-01-44): generic failure message (see below).
        $this->assertContains('绑定失败：订阅地址无效或无法完成绑定，请核对后重试', $captured);
        $this->assertNotContains('绑定成功', $captured);
    }

    public function test_bind_rejected_when_account_already_bound_to_another_telegram(): void
    {
        $token = bin2hex(random_bytes(16));
        $user = $this->makeUser(999888, $token);
        $plugin = $this->makePlugin($captured);

        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, $token));

        $this->assertSame(999888, (int) $user->fresh()->telegram_id, 'existing binding must be preserved');
        // FIX-R2-P2-009 (F-G-01-44): the already-bound reply is now the
        // same generic failure message as an unknown token, so the bot
        // is no longer a token/binding enumeration oracle.
        $this->assertContains('绑定失败：订阅地址无效或无法完成绑定，请核对后重试', $captured);
        $this->assertNotContains('绑定成功', $captured);
    }

    // FIX-R2-P2-009 (F-G-01-44): unknown token and already-bound account
    // must be indistinguishable to the caller (no enumeration oracle).
    public function test_bind_failures_are_indistinguishable(): void
    {
        $bound = $this->makeUser(999888, 'tok-bound-user-2');
        $plugin = $this->makePlugin($captured);

        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-does-not-exist'));
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-bound-user-2'));

        $this->assertCount(2, $captured);
        $this->assertSame($captured[0], $captured[1]);
        $this->assertSame(999888, (int) $bound->fresh()->telegram_id);
    }

    // FIX-R2-P2-009 (F-G-01-44): bind attempts are rate limited per chat;
    // after the cap, even a valid token cannot bind from that chat.
    public function test_bind_attempts_are_rate_limited_per_chat(): void
    {
        $user = $this->makeUser(null, 'tok-rate-limited');
        $plugin = $this->makePlugin($captured);

        for ($i = 0; $i < 10; $i++) {
            $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-guess-' . $i));
        }
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-rate-limited'));

        $this->assertNull($user->fresh()->telegram_id, 'rate-limited chat must not bind even with a valid token');
        $this->assertNotContains('绑定成功', $captured);
    }

    public function test_unique_index_rejects_duplicate_telegram_id_at_db_level(): void
    {
        $this->assertTrue($this->hasTelegramUniqueIndex(), 'migration must have created the unique index');
        $this->makeUser(self::CHAT_ID);

        try {
            $this->makeUser(self::CHAT_ID);
            $this->fail('duplicate telegram_id must be rejected by the unique index');
        } catch (QueryException $e) {
            $this->assertTelegramUniqueViolation($e);
        }
    }

    public function test_admin_user_service_rejects_duplicate_telegram_id(): void
    {
        $this->makeUser(self::CHAT_ID);
        $countBefore = User::count();

        try {
            app(UserService::class)->createUser([
                'email' => 'dupe-' . Str::random(6) . '@example.test',
                'password' => 'secret-password',
                'telegram_id' => self::CHAT_ID,
            ]);
            $this->fail('duplicate telegram_id must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('/telegram/i', $e->getMessage());
        }
        // F-TP-25-06: rejection must not leave a partially-created row.
        $this->assertSame($countBefore, User::count(), 'rejected createUser must not persist a user row');
        $this->assertSame(1, User::where('telegram_id', self::CHAT_ID)->count());
    }

    // -----------------------------------------------------------------
    // Unbind endpoint (F-P-04-31)
    // -----------------------------------------------------------------

    public function test_unbind_endpoint_actually_clears_binding(): void
    {
        $user = $this->makeUser(self::CHAT_ID);
        $other = $this->makeUser(777666);

        // DB-08: through the real /api/v1/user route + 'user' middleware.
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/user/telegram/unbind');

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $this->assertSame('success', $payload['status'] ?? null);
        $this->assertNull($user->fresh()->telegram_id, 'unbind must clear telegram_id');
        $this->assertSame(777666, (int) $other->fresh()->telegram_id, 'unbind must not touch other users');
    }

    public function test_unbind_endpoint_is_idempotent_when_not_bound(): void
    {
        $user = $this->makeUser(null);

        \Laravel\Sanctum\Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/user/telegram/unbind');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($user->fresh()->telegram_id);
    }

    public function test_unbind_route_rejects_anonymous_callers(): void
    {
        $this->postJson('/api/v1/user/telegram/unbind')->assertForbidden();
    }

    public function test_plugin_unbind_clears_only_the_callers_binding(): void
    {
        $user = $this->makeUser(self::CHAT_ID);
        $other = $this->makeUser(777666);
        $plugin = $this->makePlugin($captured);

        $msg = (object) [
            'command' => '/unbind',
            'args' => [],
            'chat_id' => self::CHAT_ID,
            'message_id' => 1,
            'message_type' => 'message',
            'text' => '/unbind',
            'is_private' => true,
        ];
        $plugin->handleUnbindCommand($msg);

        $this->assertNull($user->fresh()->telegram_id);
        $this->assertSame(777666, (int) $other->fresh()->telegram_id);
        $this->assertContains('解绑成功', $captured);
    }

    // -----------------------------------------------------------------
    // Migration: dedup + unique index + idempotency
    // -----------------------------------------------------------------

    public function test_migration_deduplicates_deterministically_and_is_idempotent(): void
    {
        $migration = $this->migration();

        // Start from the pre-migration schema: no unique index.
        $migration->down();
        $this->assertFalse($this->hasTelegramUniqueIndex());

        // Fixture with duplicates: telegram 424242 on three accounts,
        // telegram 313131 on two, plus one unique and one NULL row.
        $first = $this->makeUser(424242);
        $second = $this->makeUser(424242);
        $third = $this->makeUser(424242);
        // DB-06: give the duplicates created_at values in REVERSE id
        // order. If the migration's dedupe criterion were binding time
        // (created_at) the LAST-created row below would win; the
        // migration's actual deterministic criterion is smallest id, so
        // $first must win despite having the latest created_at.
        $base = time() - 10000;
        $first->forceFill(['created_at' => $base + 300])->saveQuietly();
        $second->forceFill(['created_at' => $base + 200])->saveQuietly();
        $third->forceFill(['created_at' => $base + 100])->saveQuietly();
        $solo = $this->makeUser(313131);
        $soloDup = $this->makeUser(313131);
        $unique = $this->makeUser(606060);
        $unbound = $this->makeUser(null);

        // F-TP-25-09: make id order and created_at order DISAGREE for the
        // 424242 group: the smallest-id row carries the LATEST created_at.
        // The migration contract is smallest-id-wins (see migration docblock);
        // a created_at-based dedup would keep $second instead and fail here.
        $base = 1_700_000_000;
        DB::table('v2_user')->where('id', $first->id)->update(['created_at' => $base + 300]);
        DB::table('v2_user')->where('id', $second->id)->update(['created_at' => $base + 100]);
        DB::table('v2_user')->where('id', $third->id)->update(['created_at' => $base + 200]);

        $migration->up();

        // Smallest id wins (the migration's criterion, proven distinct
        // from created_at by the reversed fixture above); later
        // duplicates are nulled.
        $this->assertSame(424242, (int) $first->fresh()->telegram_id);
        $this->assertNull($second->fresh()->telegram_id);
        $this->assertNull($third->fresh()->telegram_id);
        $this->assertSame(313131, (int) $solo->fresh()->telegram_id);
        $this->assertNull($soloDup->fresh()->telegram_id);
        $this->assertSame(606060, (int) $unique->fresh()->telegram_id);
        $this->assertNull($unbound->fresh()->telegram_id);
        $this->assertTrue($this->hasTelegramUniqueIndex());

        // The constraint is live after the migration.
        try {
            $this->makeUser(424242);
            $this->fail('duplicate telegram_id insert must be rejected after migration');
        } catch (QueryException $e) {
            $this->assertTelegramUniqueViolation($e);
        }

        // Re-running up() is a no-op: same winners, index still present.
        $migration->up();
        $this->assertSame(424242, (int) $first->fresh()->telegram_id);
        $this->assertNull($second->fresh()->telegram_id);
        $this->assertTrue($this->hasTelegramUniqueIndex());

        // down() drops only the index, never the (de-duplicated) data.
        $migration->down();
        $this->assertFalse($this->hasTelegramUniqueIndex());
        $this->assertSame(424242, (int) $first->fresh()->telegram_id);
        $this->assertNull($second->fresh()->telegram_id);

        // And up() can be applied again after a rollback.
        $migration->up();
        $this->assertTrue($this->hasTelegramUniqueIndex());
    }
}
