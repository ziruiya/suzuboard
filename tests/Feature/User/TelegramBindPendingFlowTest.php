<?php

namespace Tests\Feature\User;

use App\Http\Controllers\V1\User\TelegramController;
use App\Models\TelegramBindRequest;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__ . '/../../../plugins-core/Telegram/Plugin.php';

use Plugin\Telegram\Plugin;

/**
 * F-G-01-45 (wave7-t2a2-009): pending Telegram binding confirmation flow.
 * Verdict points: (1) bot /bind creates only a pending record with a
 * 10-minute expiry; (2) the binding takes effect only via the
 * authenticated on-site confirmation endpoint; (3) approval and
 * rejection are both notified through the bot; (4) the subscribe token
 * alone can never complete a binding.
 */
class TelegramBindPendingFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = 555777;

    private function makeUser(?string $token = null): User
    {
        return User::forceCreate([
            'email' => 'tgp-' . Str::random(8) . '@example.test',
            'password' => 'pass',
            'uuid' => (string) Str::uuid(),
            'token' => $token ?? bin2hex(random_bytes(16)),
            'telegram_id' => null,
        ]);
    }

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

    private function controllerRequest(User $user, array $params): Request
    {
        $request = Request::create('/telegram/bind', 'POST', $params);
        $request->setUserResolver(fn () => $user);
        return $request;
    }

    public function test_full_flow_bind_pending_then_onsite_approve_binds_and_notifies(): void
    {
        $user = $this->makeUser('tok-flow');
        $plugin = $this->makePlugin($captured);
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-flow'));

        // (4) + (1): token alone did not bind; a live pending record exists.
        $this->assertNull($user->fresh()->telegram_id);
        $record = TelegramBindRequest::where('user_id', $user->id)->first();
        $this->assertNotNull($record);
        $this->assertSame(TelegramBindRequest::STATUS_PENDING, $record->status);
        $this->assertTrue($record->isLive());

        // Bot notification of the outcome goes through TelegramService;
        // the controller constructs its own instance, so bind a mock
        // into the container is not possible - instead assert on state
        // and on the record, and stub the HTTP layer the service uses.
        admin_setting(['telegram_bot_token' => 'TEST-BOT-TOKEN-PLACEHOLDER']);
        \Illuminate\Support\Facades\Http::fake();

        $controller = new TelegramController();
        $response = $controller->bindApprove($this->controllerRequest($user, ['id' => $record->id]));
        $this->assertSame(200, $response->getStatusCode());

        // (2): approval from the authenticated session completes the bind.
        $this->assertSame(self::CHAT_ID, (int) $user->fresh()->telegram_id);
        $this->assertSame(TelegramBindRequest::STATUS_APPROVED, $record->fresh()->status);
        // (3): an outcome notification was attempted to the bot chat.
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_reject_marks_record_notifies_and_never_binds(): void
    {
        $user = $this->makeUser('tok-reject');
        $plugin = $this->makePlugin($captured);
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-reject'));
        $record = TelegramBindRequest::where('user_id', $user->id)->first();

        admin_setting(['telegram_bot_token' => 'TEST-BOT-TOKEN-PLACEHOLDER']);
        \Illuminate\Support\Facades\Http::fake();
        $controller = new TelegramController();
        $response = $controller->bindReject($this->controllerRequest($user, ['id' => $record->id]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($user->fresh()->telegram_id);
        $this->assertSame(TelegramBindRequest::STATUS_REJECTED, $record->fresh()->status);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_expired_record_cannot_be_approved(): void
    {
        $user = $this->makeUser();
        $record = TelegramBindRequest::create([
            'user_id' => $user->id,
            'telegram_chat_id' => (string) self::CHAT_ID,
            'status' => TelegramBindRequest::STATUS_PENDING,
            'expires_at' => time() - 1,
        ]);
        $controller = new TelegramController();
        $response = $controller->bindApprove($this->controllerRequest($user, ['id' => $record->id]));
        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNull($user->fresh()->telegram_id);
        $this->assertSame(TelegramBindRequest::STATUS_EXPIRED, $record->fresh()->status);
    }

    public function test_another_user_cannot_approve_someone_elses_record(): void
    {
        $owner = $this->makeUser();
        $intruder = $this->makeUser();
        $record = TelegramBindRequest::create([
            'user_id' => $owner->id,
            'telegram_chat_id' => (string) self::CHAT_ID,
            'status' => TelegramBindRequest::STATUS_PENDING,
            'expires_at' => time() + 600,
        ]);
        $controller = new TelegramController();
        $response = $controller->bindApprove($this->controllerRequest($intruder, ['id' => $record->id]));
        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNull($owner->fresh()->telegram_id);
        $this->assertNull($intruder->fresh()->telegram_id);
        $this->assertSame(TelegramBindRequest::STATUS_PENDING, $record->fresh()->status);
    }

    public function test_second_bind_supersedes_first_pending_record(): void
    {
        $user = $this->makeUser('tok-super');
        $plugin = $this->makePlugin($captured);
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID, 'tok-super'));
        $plugin->handleBindCommand($this->bindMsg(self::CHAT_ID + 1, 'tok-super'));

        $records = TelegramBindRequest::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $records);
        $this->assertSame(TelegramBindRequest::STATUS_SUPERSEDED, $records[0]->status);
        $this->assertSame(TelegramBindRequest::STATUS_PENDING, $records[1]->status);
        $this->assertSame((string) (self::CHAT_ID + 1), (string) $records[1]->telegram_chat_id);
    }

    public function test_pending_list_only_shows_live_records_of_the_caller(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        TelegramBindRequest::create(['user_id' => $user->id, 'telegram_chat_id' => '111', 'status' => 'pending', 'expires_at' => time() + 600]);
        TelegramBindRequest::create(['user_id' => $user->id, 'telegram_chat_id' => '222', 'status' => 'pending', 'expires_at' => time() - 5]);
        TelegramBindRequest::create(['user_id' => $other->id, 'telegram_chat_id' => '333', 'status' => 'pending', 'expires_at' => time() + 600]);

        $controller = new TelegramController();
        $response = $controller->bindPending($this->controllerRequest($user, []));
        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $list = $payload['data'] ?? $payload;
        $this->assertCount(1, $list);
        $this->assertSame('111', (string) $list[0]['telegram_chat_id']);
    }
}
