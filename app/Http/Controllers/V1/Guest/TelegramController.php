<?php

namespace App\Http\Controllers\V1\Guest;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TelegramService;
use App\Services\UserService;
use Illuminate\Http\Request;

class TelegramController extends Controller
{
    protected ?object $msg = null;
    protected TelegramService $telegramService;
    protected UserService $userService;

    public function __construct(TelegramService $telegramService, UserService $userService)
    {
        $this->telegramService = $telegramService;
        $this->userService = $userService;
    }

    public function webhook(Request $request): void
    {
        // FIX2-P1 (P3-4): compare against the independent stored
        // webhook secret (telegram_webhook_secret), never a value
        // derived from the bot token. Missing stored secret is
        // fail-closed: every webhook call is rejected.
        $webhookSecret = admin_setting('telegram_webhook_secret');
        // F-P-04-12: prefer Telegram's official secret-token header;
        // the access_token parameter remains as a legacy fallback.
        $accessToken = $request->header('X-Telegram-Bot-Api-Secret-Token')
            ?? $request->input('access_token');
        if (!is_string($webhookSecret) || trim($webhookSecret) === ''
            || !is_string($accessToken) || !hash_equals($webhookSecret, $accessToken)) {
            throw new ApiException('access_token is error', 401);
        }

        $data = $request->json()->all();

        $this->formatMessage($data);
        $this->formatChatJoinRequest($data);
        $this->handle();
    }

    private function handle(): void
    {
        if (!$this->msg)
            return;
        $msg = $this->msg;
        try {
            // F-P-04-15: bot-name resolution (external getMe call) is
            // inside the try and cached, so its failure degrades to
            // the generic error path instead of a webhook 500/retry.
            $this->processBotName($msg);
            HookManager::call('telegram.message.before', [$msg]);
            $handled = HookManager::filter('telegram.message.handle', false, [$msg]);
            if (!$handled) {
                HookManager::call('telegram.message.unhandled', [$msg]);
            }
            HookManager::call('telegram.message.after', [$msg]);
        } catch (\Exception $e) {
            HookManager::call('telegram.message.error', [$msg, $e]);
            // F-P-04-13: never echo exception text (paths/SQL/config)
            // back to the chat; log it and send a generic notice.
            \Illuminate\Support\Facades\Log::error('telegram webhook handle failed', ['exception' => $e::class]);
            $this->telegramService->sendMessage($msg->chat_id, __('An error occurred while processing your message.'));
        }
    }

    private function processBotName(object $msg): void
    {
        $commandParts = explode('@', $msg->command);

        if (count($commandParts) === 2) {
            $botName = $this->getBotName();
            if ($commandParts[1] === $botName) {
                $msg->command = $commandParts[0];
            }
        }
    }

    private function getBotName(): string
    {
        // F-P-04-15: cache the bot name for an hour instead of a
        // live getMe call for every @ command.
        return \Illuminate\Support\Facades\Cache::remember('telegram_bot_name', 3600, function () {
            $response = $this->telegramService->getMe();
            return (string) ($response->result->username ?? '');
        });
    }

    private function formatMessage(array $data): void
    {
        if (!isset($data['message']['text']))
            return;

        $message = $data['message'];
        // F-P-04-14: shape guard — incomplete updates (channel posts,
        // edited messages) are ignored instead of raising warnings.
        if (!isset($message['chat']['id'], $message['message_id'], $message['chat']['type'])) {
            return;
        }
        $text = explode(' ', $message['text']);

        $this->msg = (object) [
            'command' => $text[0],
            'args' => array_slice($text, 1),
            'chat_id' => $message['chat']['id'],
            'message_id' => $message['message_id'],
            'message_type' => 'message',
            'text' => $message['text'],
            'is_private' => $message['chat']['type'] === 'private',
        ];

        if (isset($message['reply_to_message']['text'])) {
            $this->msg->message_type = 'reply_message';
            $this->msg->reply_text = $message['reply_to_message']['text'];
        }
    }

    private function formatChatJoinRequest(array $data): void
    {
        $joinRequest = $data['chat_join_request'] ?? null;
        if (!$joinRequest)
            return;

        $chatId = $joinRequest['chat']['id'] ?? null;
        $userId = $joinRequest['from']['id'] ?? null;

        if (!$chatId || !$userId)
            return;

        $user = User::where('telegram_id', $userId)->first();

        if (!$user) {
            $this->telegramService->declineChatJoinRequest($chatId, $userId);
            return;
        }

        if (!$this->userService->isAvailable($user)) {
            $this->telegramService->declineChatJoinRequest($chatId, $userId);
            return;
        }

        $this->telegramService->approveChatJoinRequest($chatId, $userId);
    }
}
