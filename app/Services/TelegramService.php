<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected PendingRequest $http;
    protected string $apiUrl;
    protected string $botToken = '';

    public function __construct(?string $token = null)
    {
        $botToken = $token ?? admin_setting('telegram_bot_token');
        // F-P-32-11: a missing token is a configuration error and must
        // be distinguishable from a Telegram API failure — but the
        // check lives in request(), not here: the service is resolved
        // through DI in contexts that never call the API (webhook
        // secret validation, default-plugin installation), and a
        // constructor throw turned those into unrelated 400/failure
        // outcomes (full-suite pairing evidence, R2-P3-076).
        $this->botToken = is_string($botToken) ? $botToken : '';
        $this->apiUrl = "https://api.telegram.org/bot{$botToken}/";

        $this->http = Http::timeout(30)
            ->retry(3, 1000)
            ->withHeaders([
                'Accept' => 'application/json',
            ]);
    }

    public function sendMessage(int $chatId, string $text, string $parseMode = ''): void
    {
        $text = $this->escapeForParseMode($text, $parseMode);

        $this->request('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode ?: null,
        ]);
    }

    /**
     * F-P-32-10: escape every character the active parse mode treats
     * as markup, case-insensitively. Previously only '_' was escaped
     * and only for the exact lowercase string 'markdown', so
     * MarkdownV2 texts containing * [ . ! etc. were rejected by
     * Telegram or rendered corruptly.
     */
    private function escapeForParseMode(string $text, string $parseMode): string
    {
        $chars = match (strtolower($parseMode)) {
            'markdownv2' => ['\\', '_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'],
            'markdown' => ['\\', '_', '*', '`', '['],
            default => [],
        };
        $map = [];
        foreach ($chars as $char) {
            $map[$char] = '\\' . $char;
        }
        // strtr with a map never re-scans its own replacements, so the
        // backslash entry cannot double-escape the prefixes added for
        // the other characters.
        return $map === [] ? $text : strtr($text, $map);
    }

    public function approveChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('approveChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('declineChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function getMe(): object
    {
        return $this->request('getMe');
    }

    public function setWebhook(string $url): object
    {
        $result = $this->request('setWebhook', ['url' => $url]);
        if (($result->result ?? null) !== true) {
            throw new ApiException('Telegram Webhook 注册失败');
        }
        return $result;
    }

    /**
     * 注册 Bot 命令列表
     */
    public function registerBotCommands(): void
    {
        try {
            $commands = HookManager::filter('telegram.bot.commands', []);

            if (empty($commands)) {
                Log::warning('没有找到任何 Telegram Bot 命令');
                return;
            }

            $this->request('setMyCommands', [
                'commands' => json_encode($commands),
                'scope' => json_encode(['type' => 'default'])
            ]);

            Log::info('Telegram Bot 命令注册成功', [
                'commands_count' => count($commands),
                'commands' => $commands
            ]);

        } catch (\Exception $e) {
            Log::error('Telegram Bot 命令注册失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * 获取当前注册的命令列表
     */
    public function getMyCommands(): object
    {
        return $this->request('getMyCommands');
    }

    /**
     * 删除所有命令
     */
    public function deleteMyCommands(): object
    {
        return $this->request('deleteMyCommands');
    }

    public function sendMessageWithAdmin(string $message, bool $isStaff = false): void
    {
        $query = User::where('telegram_id', '!=', null);
        $query->where(
            fn($q) => $q->where('is_admin', 1)
                ->when($isStaff, fn($q) => $q->orWhere('is_staff', 1))
        );
        $users = $query->get();
        foreach ($users as $user) {
            SendTelegramJob::dispatch($user->telegram_id, $message);
        }
    }

    protected function request(string $method, array $params = []): object
    {
        // F-P-32-11: configuration errors surface here, at call time.
        if (trim($this->botToken) === '') {
            throw new ApiException('Telegram bot token is not configured');
        }
        try {
            // F-P-32-08: POST with a JSON body — parameters (including
            // message text) must not travel in the URL query string,
            // where proxy/gateway access logs retain them and long
            // messages can exceed URL length limits.
            $response = $this->http->post($this->apiUrl . $method, $params);

            if (!$response->successful()) {
                throw new ApiException("HTTP 请求失败: {$response->status()}");
            }

            $data = $response->object();

            if (!isset($data->ok)) {
                throw new ApiException('无效的 Telegram API 响应');
            }

            if (!$data->ok) {
                $description = $data->description ?? '未知错误';
                throw new ApiException("Telegram API 错误: {$description}");
            }

            return $data;

        } catch (ApiException $e) {
            // F-P-32-12: an ApiException raised above already carries
            // its precise meaning; do not re-wrap it under a second
            // generic prefix.
            // F-P-32-09: never log $params — sendMessage params carry
            // the full message text.
            Log::error('Telegram API 请求失败', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Exception $e) {
            Log::error('Telegram API 请求失败', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);

            throw new ApiException("Telegram 服务错误: {$e->getMessage()}");
        }
    }
}
