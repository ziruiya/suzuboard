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
