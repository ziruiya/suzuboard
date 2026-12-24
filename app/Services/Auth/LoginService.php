<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\AppRateLimitService;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

class LoginService
{
    /**
     * F-P-15-15: bcrypt hash of a throwaway string, verified (and always
     * rejected) on the unknown-email path so both login failure paths pay
     * a comparable password-hash cost and response timing does not reveal
     * whether the email is registered.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$h31sWr0qdQhsZ7ceUxuDPu4/41SvrJY6ccoDyBxzSaqkfDLo32AP6';

    /**
     * 处理用户登录
     *
     * @param string $email 用户邮箱
     * @param string $password 用户密码
     * @return array [成功状态, 用户对象或错误信息, 成功时的认证版本]
     */
    public function login(string $email, string $password, ?string $ip = null): array
    {
        $email = User::normalizeEmail($email);
        $ip = $ip !== null && $ip !== '' ? $ip : 'unknown';
        $rateLimit = app(AppRateLimitService::class);

        // D-P1-10: the password-error budget is keyed by email+IP (so an
        // attacker who knows a victim's email cannot lock the account from
        // a different network), with an additional coarse per-IP cap (so a
        // single source cannot spray failures across many accounts).
        // The gate is a pure CHECK here: nothing is recorded before the
        // password is verified. Only failed verifications are recorded
        // (see below); a successful verification clears the email+IP counter.
        $limitMinutes = (int) admin_setting('password_limit_expire', 60);
        $decaySeconds = 60 * max(1, $limitMinutes);
        $maxPerEmailIp = max(1, (int) admin_setting('password_limit_count', 5));
        $maxPerIp = max(1, (int) admin_setting('password_limit_ip_count', 50));
        $emailIpKey = CacheKey::get('PASSWORD_ERROR_LIMIT', $email . '|' . $ip);
        $ipKey = CacheKey::get('PASSWORD_ERROR_LIMIT_IP', $ip);
        $limits = [$emailIpKey => $maxPerEmailIp, $ipKey => $maxPerIp];
        $scope = 'PASSWORD_ERROR_LIMIT:' . hash('sha256', $email . '|' . $ip);
        $limitEnabled = (bool) (int) admin_setting('password_limit_enable', true);
        if ($limitEnabled && !$rateLimit->peek($scope, $limits)) {
            return [false, [429, __('There are too many password errors, please try again after :minute minutes.', [
                'minute' => $limitMinutes,
            ])]];
        }

        $recordFailure = function () use ($rateLimit, $scope, $limits, $decaySeconds, $limitEnabled): void {
            if ($limitEnabled) {
                $rateLimit->reserve($scope, $limits, $decaySeconds);
            }
        };

        // 查找用户
        $user = User::byEmail($email)->first();
        if (!$user) {
            Helper::multiPasswordVerify(null, null, $password, self::DUMMY_PASSWORD_HASH);
            $recordFailure();
            return [false, [400, __('Incorrect email or password')]];
        }

        // 验证密码
        if (
            !Helper::multiPasswordVerify(
                $user->password_algo,
                $user->password_salt,
                $password,
                $user->password
            )
        ) {
            $recordFailure();
            return [false, [400, __('Incorrect email or password')]];
        }

        // Password verified: success never consumes the budget and any
        // earlier failures for this email+IP pair are forgiven. The
        // coarse per-IP counter is deliberately NOT cleared, so one
        // success cannot launder a spraying source's failure history.
        if ($limitEnabled) {
            $rateLimit->clear([$emailIpKey]);
        }

        $authVersion = (int) $user->auth_version;

        // 检查账户状态
        if ($user->banned) {
            return [false, [400, __('Your account has been suspended')]];
        }

        // 更新最后登录时间
        $user->last_login_at = time();
        $user->save();

        HookManager::call('user.login.after', $user);
        return [true, $user, $authVersion];
    }

    /**
     * 处理密码重置
     *
     * @param string $email 用户邮箱
     * @param string $emailCode 邮箱验证码
     * @param string $password 新密码
     * @return array [成功状态, 结果或错误信息]
     */
    public function resetPassword(string $email, string $emailCode, string $password, ?string $ip = null): array
    {
        $email = User::normalizeEmail($email);
        $ip = $ip !== null && $ip !== '' ? $ip : 'unknown';

        // F-P-15-16: the reset budget follows the login() principle stated
        // above (never lock an account by email alone): the tight budget
        // is keyed by email+IP, with a coarse per-IP cap against spraying
        // one source across many accounts. Previously the key was the
        // email alone, so anyone knowing a victim's email could exhaust
        // the victim's reset budget from anywhere.
        $emailIpKey = CacheKey::get('FORGET_REQUEST_LIMIT', $email . '|' . $ip);
        $ipKey = CacheKey::get('FORGET_REQUEST_LIMIT_IP', $ip);
        $reserved = app(AppRateLimitService::class)->reserve(
            'FORGET_REQUEST_LIMIT:' . hash('sha256', $email . '|' . $ip),
            [$emailIpKey => 3, $ipKey => 30],
            300
        );
        if (!$reserved) {
            return [false, [429, __('Reset failed, Please try again later')]];
        }

        // 验证邮箱验证码
        $cachedEmailCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if ($cachedEmailCode === null || !hash_equals((string) $cachedEmailCode, $emailCode)) {
            return [false, [400, __('Incorrect email verification code')]];
        }

        // 查找用户
        $user = User::byEmail($email)->first();
        if (!$user) {
            return [false, [400, __('This email is not registered in the system')]];
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $saved = (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion(
            fn (User $lockedUser) => $lockedUser->forceFill([
                'password' => $passwordHash,
                'password_algo' => null,
                'password_salt' => null,
            ])->save()
        );

        if (!$saved) {
            return [false, [500, __('Reset failed')]];
        }

        // F-P-15-17: consume the verification code at the commit point,
        // before the after-hook runs - a throwing hook listener must not
        // leave a still-valid code behind for a second reset.
        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));

        HookManager::call('user.password.reset.after', $user->refresh());

        return [true, true];
    }


    /**
     * 生成临时登录令牌和快速登录URL
     *
     * @param User $user 用户对象
     * @param string $redirect 重定向路径
     * @return string|null 快速登录URL
     */
    public function generateQuickLoginUrl(User $user, ?string $redirect, int $sessionId): ?string
    {
        if (!$user->exists || $sessionId <= 0) {
            return null;
        }

        $code = Helper::guid();
        $key = CacheKey::get('TEMP_TOKEN', $code);

        // SB-TA-012: bind the ticket to the issuing session and the
        // account's current auth version (see MailLinkService).
        Cache::put($key, MailLinkService::ticketPayload($user, $sessionId), 60);

        $redirect = $redirect ?: 'dashboard';
        $loginRedirect = '/#/login?verify=' . $code . '&redirect=' . rawurlencode($redirect);

        if (admin_setting('app_url')) {
            $url = admin_setting('app_url') . $loginRedirect;
        } else {
            $url = url($loginRedirect);
        }

        return $url;
    }
}