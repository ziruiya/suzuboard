<?php

namespace App\Http\Controllers\V1\User;

use App\Helpers\ResponseEnum;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Http\Request;

class TelegramController extends Controller
{
    public function getBotInfo()
    {
        $telegramService = new TelegramService();
        $response = $telegramService->getMe();
        // F-P-05-05: getMe() may return an error-shaped payload (bot
        // unconfigured / token invalid / Telegram-side error) with no
        // result->username; degrade to a business error, not a 500.
        $username = $response->result->username ?? null;
        if (!is_string($username) || $username === '') {
            return $this->fail([503, __('Telegram bot is unavailable')]);
        }
        return $this->success(['username' => $username]);
    }

    /**
     * F-G-01-45 (wave7-t2a2-009): list this account's live pending
     * Telegram binding confirmations. Authenticated session only - the
     * subscribe token alone can neither see nor act on these records.
     */
    public function bindPending(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return $this->fail(ResponseEnum::CLIENT_HTTP_UNAUTHORIZED);
        }
        $records = \App\Models\TelegramBindRequest::where('user_id', $authUser->id)
            ->where('status', \App\Models\TelegramBindRequest::STATUS_PENDING)
            ->orderByDesc('id')
            ->get();
        $live = [];
        foreach ($records as $record) {
            if ($record->expireIfOverdue()) {
                continue;
            }
            $live[] = [
                'id' => (int) $record->id,
                'telegram_chat_id' => (string) $record->telegram_chat_id,
                'expires_at' => (int) $record->expires_at,
                'created_at' => is_numeric($record->created_at) ? (int) $record->created_at : $record->created_at?->timestamp,
            ];
        }
        return $this->success($live);
    }

    /**
     * F-G-01-45: approve a pending binding from the authenticated
     * on-site session. This is the ONLY path that writes users.telegram_id
     * from a bot-initiated bind. The bot is notified of the outcome.
     */
    public function bindApprove(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return $this->fail(ResponseEnum::CLIENT_HTTP_UNAUTHORIZED);
        }
        $params = $request->validate(['id' => 'required|integer']);
        $record = \App\Models\TelegramBindRequest::where('id', $params['id'])
            ->where('user_id', $authUser->id)
            ->first();
        if (!$record || $record->expireIfOverdue() || !$record->isLive()) {
            return $this->fail([400, __('Binding request is not pending')]);
        }

        $user = User::where('id', $authUser->id)->first();
        if (!$user || $user->telegram_id !== null) {
            return $this->fail([400, __('Account is already bound')]);
        }
        $conflict = User::where('telegram_id', $record->telegram_chat_id)
            ->where('id', '!=', $user->id)
            ->exists();
        if ($conflict) {
            return $this->fail([400, __('Telegram account is already bound to another account')]);
        }

        try {
            $affected = User::where('id', $user->id)
                ->whereNull('telegram_id')
                ->update(['telegram_id' => $record->telegram_chat_id]);
        } catch (\Illuminate\Database\QueryException $e) {
            return $this->fail(ResponseEnum::HTTP_ERROR);
        }
        if ($affected !== 1) {
            return $this->fail(ResponseEnum::HTTP_ERROR);
        }
        $record->forceFill(['status' => \App\Models\TelegramBindRequest::STATUS_APPROVED])->save();
        $user->telegram_id = $record->telegram_chat_id;

        \App\Services\Plugin\HookManager::call('user.telegram.bind.after', [$user]);
        $this->notifyBindOutcome($record->telegram_chat_id, '您的 Telegram 绑定已在网站确认，绑定已生效');
        return $this->success(true);
    }

    /** F-G-01-45: reject a pending binding; the bot is notified. */
    public function bindReject(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return $this->fail(ResponseEnum::CLIENT_HTTP_UNAUTHORIZED);
        }
        $params = $request->validate(['id' => 'required|integer']);
        $record = \App\Models\TelegramBindRequest::where('id', $params['id'])
            ->where('user_id', $authUser->id)
            ->first();
        if (!$record || $record->expireIfOverdue() || !$record->isLive()) {
            return $this->fail([400, __('Binding request is not pending')]);
        }
        $record->forceFill(['status' => \App\Models\TelegramBindRequest::STATUS_REJECTED])->save();
        $this->notifyBindOutcome($record->telegram_chat_id, '本次 Telegram 绑定请求已被账号持有人拒绝');
        return $this->success(true);
    }

    /** Bot notification of a confirmation outcome; never fails the decision. */
    private function notifyBindOutcome(string $chatId, string $message): void
    {
        try {
            (new TelegramService())->sendMessage((int) $chatId, $message);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Telegram bind outcome notification failed', [
                'exception_type' => $e::class,
            ]);
        }
    }

    /**
     * FIX-P8 (F-P-04-31): unbind the authenticated user's Telegram account.
     *
     * The previous implementation queried a non-existent `user_id` column
     * on the users table (real schema: primary key `id`, binding column
     * `telegram_id` on `v2_user`) and never wrote anything, so the endpoint
     * was completely inert. This version clears `telegram_id` on the
     * authenticated user's own row only, guarded by the value that was
     * read, so a concurrent re-bind to a different Telegram account is
     * never silently overwritten.
     */
    public function unbind(Request $request)
    {
        $authUser = $request->user();
        if (!$authUser) {
            return $this->fail(ResponseEnum::CLIENT_HTTP_UNAUTHORIZED);
        }

        $user = User::where('id', $authUser->id)->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }

        if ($user->telegram_id === null) {
            // Already unbound: unbind is idempotent.
            return $this->success(true);
        }

        $affected = User::where('id', $user->id)
            ->where('telegram_id', $user->telegram_id)
            ->update(['telegram_id' => null]);

        if ($affected !== 1) {
            return $this->fail(ResponseEnum::HTTP_ERROR);
        }

        return $this->success(true);
    }
}
