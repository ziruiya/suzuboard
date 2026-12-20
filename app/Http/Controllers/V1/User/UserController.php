<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\UserChangePassword;
use App\Http\Requests\User\UserTransfer;
use App\Http\Requests\User\UserUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Services\SubscriptionTokenService;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    protected $loginService;

    public function __construct(
        LoginService $loginService
    ) {
        $this->loginService = $loginService;
    }

    public function getActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->getSessions());
    }

    public function removeActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->removeSession($request->input('session_id')));
    }

    public function checkLogin(Request $request)
    {
        $data = [
            'is_login' => $request->user()?->id ? true : false
        ];
        if ($request->user()?->is_admin) {
            $data['is_admin'] = true;
        }
        return $this->success($data);
    }

    public function changePassword(UserChangePassword $request)
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $passwordHash = password_hash($request->input('new_password'), PASSWORD_DEFAULT);
        $saved = (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion(
            function (User $lockedUser) use ($request, $passwordHash): bool {
                if (!Helper::multiPasswordVerify(
                    $lockedUser->password_algo,
                    $lockedUser->password_salt,
                    $request->input('old_password'),
                    $lockedUser->password
                )) {
                    throw new \App\Exceptions\ApiException(__('The old password is wrong'), 400);
                }

                return $lockedUser->forceFill([
                    'password' => $passwordHash,
                    'password_algo' => null,
                    'password_salt' => null,
                ])->save();
            },
            isset($currentToken->id) ? (int) $currentToken->id : null
        );
        if (!$saved) {
            return $this->fail([400, __('Save failed')]);
        }

        return $this->success(true);
    }

    public function info(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
                'email',
                'transfer_enable',
                'last_login_at',
                'created_at',
                'banned',
                'remind_expire',
                'remind_traffic',
                'expired_at',
                'balance',
                'commission_balance',
                'plan_id',
                'discount',
                'commission_rate',
                'telegram_id',
                'uuid'
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        // D-P1-21: uuid is hidden at the model level; this endpoint serves
        // only the authenticated owner, who may see their own uuid.
        $user->makeVisible('uuid');
        $user['avatar_url'] = ''; // FIX-G1 (M-4418): never derive an external avatar URL from the email hash; empty lets the client render its local default.
        return $this->success($user);
    }

    public function getStat(Request $request)
    {
        $stat = [
            Order::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            Ticket::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            User::where('invite_user_id', $request->user()->id)
                ->count()
        ];
        return $this->success($stat);
    }

    public function getSubscribe(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
                'plan_id',
                'token',
                'expired_at',
                'u',
                'd',
                'transfer_enable',
                'email',
                'uuid',
                'device_limit',
                'speed_limit',
                'next_reset_at',
                'prev_token_expires_at',
                'token_migrated_at',
                'created_at'
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        // D-P1-21: token/uuid are hidden at the model level; this endpoint
        // serves only the authenticated owner, who may see their own
        // subscription token and uuid.
        $user->makeVisible(['token', 'uuid']);
        // subtoken-grace V1.0 (R-11): grace state for the subscribe page —
        // server-side expiry is the truth for the countdown. The prev token
        // itself is never exposed (not selected here, $hidden on the model).
        $prevExpiresAt = $user->prev_token_expires_at ? (int) $user->prev_token_expires_at : null;
        $graceActive = $prevExpiresAt !== null && $prevExpiresAt > time();
        $user['token_grace'] = [
            'active' => $graceActive,
            'expires_at' => $graceActive ? $prevExpiresAt : null,
            'seconds_left' => $graceActive ? $prevExpiresAt - time() : 0,
        ];
        // SG-05-R1 (R-13 admin row): an admin-executed reset must be
        // visible to the user at next login, not only via email. (The
        // authenticated user carries the id; the select() above does not.)
        $user['token_notice'] = app(SubscriptionTokenService::class)->adminResetNotice($request->user());
        // 2026-12-05 migration-card fix: the migration prompt's judgement.
        // A user still "needs migration" only while no rotation through
        // SubscriptionTokenService has ever issued their current link
        // (token_migrated_at empty) AND the account predates the subscribe
        // address change announced 2026-11-06 13:16:37 JST (epoch
        // 1793938597) - accounts created after the announcement received
        // the new address from day one. A missing/zero created_at is
        // treated as pre-announcement (prompt shows: the safe direction).
        $migratedAt = $user->token_migrated_at ? (int) $user->token_migrated_at : null;
        $createdRaw = $user->created_at;
        $createdAt = $createdRaw ? (is_numeric($createdRaw) ? (int) $createdRaw : (int) $createdRaw->getTimestamp()) : 0;
        $user['token_migration'] = [
            'needed' => $migratedAt === null && $createdAt < 1793938597,
            'migrated_at' => $migratedAt,
        ];
        if ($user->plan_id) {
            $user['plan'] = Plan::find($user->plan_id);
            if (!$user['plan']) {
                return $this->fail([400, __('Subscription plan does not exist')]);
            }
        }
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
        $userService = new UserService();
        $user['reset_day'] = $userService->getResetDay($user);
        $user = HookManager::filter('user.subscribe.response', $user);
        return $this->success($user);
    }

    public function resetSecurity(Request $request)
    {
        $password = $request->input('password');
        if (!is_string($password) || $password === '' ||
            !\Illuminate\Support\Facades\Hash::check($password, $request->user()->password)) {
            return $this->fail([422, __('Invalid password')]);
        }

        // subtoken-grace V1.0 (R-01): dual mode. `mode=grace` is the explicit
        // opt-in 平滑迁移 (old token keeps pulling for 7 days); anything else
        // — including no parameter, which is what the stock SPA sends — is
        // 安全重置, the default, with the old token dying immediately.
        $mode = $request->input('mode') === SubscriptionTokenService::MODE_GRACE
            ? SubscriptionTokenService::MODE_GRACE
            : SubscriptionTokenService::MODE_SECURE;
        try {
            $user = app(SubscriptionTokenService::class)->resetForUser($request->user(), $mode);
        } catch (\Exception $e) {
            return $this->fail([400, __('Reset failed')]);
        }
        return $this->success([
            'subscribe_url' => Helper::getSubscribeUrl($user->token),
            'client_update_notice' => $mode === SubscriptionTokenService::MODE_GRACE
                ? '请立即在客户端更新订阅链接。旧链接仅可用于拉取订阅，7 天后失效。'
                : '请立即在客户端更新订阅链接。旧链接已立即失效。',
        ]);
    }

    /**
     * subtoken-grace V1.0 (R-10): 「立即停用旧链接」 — clears only the prev
     * slot; the current token and UUID stay untouched. Idempotent.
     */
    public function revokePrevToken(Request $request)
    {
        $cleared = app(SubscriptionTokenService::class)
            ->revokePrev($request->user(), 'user', $request->user()->id);
        return $this->success(['revoked' => $cleared]);
    }

    public function update(UserUpdate $request)
    {
        $updateData = $request->only([
            'remind_expire',
            'remind_traffic'
        ]);

        $user = $request->user();
        try {
            $user->update($updateData);
        } catch (\Exception $e) {
            return $this->fail([400, __('Save failed')]);
        }

        return $this->success(true);
    }

    public function transfer(UserTransfer $request)
    {
        $amount = $request->input('transfer_amount');
        try {
            DB::transaction(function () use ($request, $amount) {
                $user = User::lockForUpdate()->find($request->user()->id);
                if (!$user) {
                    throw new \Exception(__('The user does not exist'));
                }
                // SB-MONEY-016: commission frozen by a pending
                // withdrawal request is not transferable — moving it
                // into the spendable balance while a payout is
                // pending would spend the same commission twice.
                if ($amount > \App\Models\CommissionWithdrawal::availableCommission($user)) {
                    throw new \Exception(__('Insufficient commission balance'));
                }
                $user->commission_balance -= $amount;
                $user->balance += $amount;
                if (!$user->save()) {
                    throw new \Exception(__('Transfer failed'));
                }
            });
        } catch (\Exception $e) {
            return $this->fail([400, $e->getMessage()]);
        }
        return $this->success(true);
    }

    public function getQuickLoginUrl(Request $request)
    {
        $user = $request->user();

        $session = $user->currentAccessToken();
        if (!$session instanceof PersonalAccessToken || !$session->exists) {
            return $this->fail([401, __('Unauthenticated')]);
        }

        $url = $this->loginService->generateQuickLoginUrl($user, $request->input('redirect'), (int) $session->id);
        return $this->success($url);
    }
}
