<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\GuestIdentity;
use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Services\AppRateLimitService;
use App\Services\CaptchaService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Support\Setting;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class RegisterService
{
    /**
     * 验证用户注册请求
     *
     * @param Request $request 请求对象
     * @return array [是否通过, 错误消息]
     */
    public function validateRegister(Request $request): array
    {
        if (!app(Setting::class)->isAvailable()) {
            return [false, [503, __('Registration temporarily unavailable')]];
        }

        // Compensating per-IP rate limit for this endpoint (hourly window)
        if (!app(AppRateLimitService::class)->attempt('APP_REGISTER_IP_RATE_LIMIT', (string) $request->ip(), 50)) {
            return [
                false,
                [
                    429,
                    __('Register frequently, please try again after :minute minute', [
                        'minute' => 60
                    ])
                ]
            ];
        }

        $emailIdentity = User::normalizeEmail((string) $request->input('email'));

        // 检查IP注册限制
        if ((int) admin_setting('register_limit_by_ip_enable', 0)) {
            $registerCountByIP = Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip())) ?? 0;
            if ((int) $registerCountByIP >= (int) admin_setting('register_limit_count', 3)) {
                return [
                    false,
                    [
                        429,
                        __('Register frequently, please try again after :minute minute', [
                            'minute' => admin_setting('register_limit_expire', 60)
                        ])
                    ]
                ];
            }
        }

        // 检查验证码
        $captchaService = app(CaptchaService::class);
        [$captchaValid, $captchaError] = $captchaService->verify($request);
        if (!$captchaValid) {
            return [false, $captchaError];
        }

        // 检查邮箱白名单
        if ((int) admin_setting('email_whitelist_enable', 0)) {
            if (
                !Helper::emailSuffixVerify(
                    $request->input('email'),
                    admin_setting('email_whitelist_suffix', Dict::emailWhitelistSuffixDefault())
                )
            ) {
                return [false, [400, __('Email suffix is not in the Whitelist')]];
            }
        }

        // 检查Gmail限制: only Gmail domains (gmail.com / googlemail.com)
        // treat "." / "+" in the local part as aliases. Other domains are
        // not Gmail aliases, so dotted / plus addresses there are allowed.
        // The domain is the part after the final "@", matched exactly
        // (case-insensitively); subdomains such as mail.gmail.com do not match.
        if ((int) admin_setting('email_gmail_limit_enable', 0)) {
            $email = (string) $request->input('email');
            $prefix = explode('@', $email)[0];
            $atPosition = strrpos($email, '@');
            $domain = $atPosition === false ? '' : strtolower(substr($email, $atPosition + 1));
            if (in_array($domain, ['gmail.com', 'googlemail.com'], true)
                && (strpos($prefix, '.') !== false || strpos($prefix, '+') !== false)) {
                return [false, [400, __('Gmail alias is not supported')]];
            }
        }

        // 检查是否关闭注册
        if ((int) admin_setting('stop_register', 0)) {
            return [false, [400, __('Registration has closed')]];
        }

        // 检查邀请码要求
        if ((int) admin_setting('invite_force', 0)) {
            if (empty($request->input('invite_code'))) {
                return [false, [422, __('You must use the invitation code to register')]];
            }
        }

        // 检查邮箱验证
        if ((int) admin_setting('email_verify', 0)) {
            $emailCode = $request->input('email_code');
            if (!is_scalar($emailCode) || !preg_match('/^\d{6}$/', (string) $emailCode)) {
                return [false, [422, __('Email verification code cannot be empty')]];
            }

            $cachedEmailCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $emailIdentity));
            if ($cachedEmailCode === null || !hash_equals((string) $cachedEmailCode, (string) $emailCode)) {
                return [false, [400, __('Incorrect email verification code')]];
            }
        }

        // 检查邮箱是否存在
        $exist = User::byEmail($emailIdentity)->first();
        if ($exist) {
            // Guest-support conversion (2026-12-18): an email that only
            // holds a guest identity may still register for real, but
            // ONLY with a valid email verification code for that
            // mailbox — even when the email_verify switch is off.
            // Without a valid code the historical behaviour is
            // unchanged, so a guest identity can never be claimed by
            // someone who does not control the mailbox.
            if (!GuestIdentity::isGuest($exist->id) || !$this->hasValidEmailCode($request, $emailIdentity)) {
                return [false, [400201, __('Email already exists')]];
            }
        }

        return [true, null];
    }

    /**
     * Whether the request carries the currently cached 6-digit email
     * verification code for the given (normalized) email.
     */
    private function hasValidEmailCode(Request $request, string $emailIdentity): bool
    {
        $emailCode = $request->input('email_code');
        if (!is_scalar($emailCode) || !preg_match('/^\d{6}$/', (string) $emailCode)) {
            return false;
        }
        $cachedEmailCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $emailIdentity));
        return $cachedEmailCode !== null && hash_equals((string) $cachedEmailCode, (string) $emailCode);
    }

    /**
     * 处理邀请码
     *
     * @param string $inviteCode 邀请码
     * @return int|null 邀请人ID
     */
    public function handleInviteCode(string $inviteCode): int|null
    {
        // D-P1-11: the claim is a single conditional UPDATE, so two
        // concurrent claims of the same code cannot both succeed: only
        // the caller whose UPDATE flips status UNUSED -> USED (affected
        // rows === 1) owns the code. This method must run inside the
        // caller's transaction (register() wraps claim + user creation
        // in one DB::transaction), so a later failure rolls the claim
        // back and the code is not burned.
        $inviteCodeModel = InviteCode::where('code', $inviteCode)->first();

        if (!$inviteCodeModel) {
            if ((int) admin_setting('invite_force', 0)) {
                throw new ApiException(__('Invalid invitation code'));
            }
            return null;
        }

        if ((int) admin_setting('invite_never_expire', 0)) {
            // Never-expire codes are not consumed, but a code that is
            // already USED is still not claimable (pre-fix semantics).
            if ((int) $inviteCodeModel->status !== InviteCode::STATUS_UNUSED) {
                if ((int) admin_setting('invite_force', 0)) {
                    throw new ApiException(__('Invalid invitation code'));
                }
                return null;
            }
            return $inviteCodeModel->user_id;
        }

        $affected = InviteCode::where('id', $inviteCodeModel->id)
            ->where('status', InviteCode::STATUS_UNUSED)
            ->update(['status' => InviteCode::STATUS_USED]);

        if ($affected !== 1) {
            if ((int) admin_setting('invite_force', 0)) {
                throw new ApiException(__('Invalid invitation code'));
            }
            return null;
        }

        return $inviteCodeModel->user_id;
    }



    /**
     * 注册用户
     *
     * @param Request $request 请求对象
     * @return array [成功状态, 用户对象或错误信息, 成功时的认证版本]
     */
    public function register(Request $request): array
    {
        // 验证注册数据
        [$valid, $error] = $this->validateRegister($request);
        if (!$valid) {
            return [false, $error];
        }

        $email = User::normalizeEmail((string) $request->input('email'));
        $password = $request->input('password');
        $inviteCode = $request->input('invite_code');

        // F-P-15-20: hook listeners receive only the fields the
        // notification needs. The previous payload was the whole Request,
        // exposing the plaintext password and email_code to every plugin
        // listening on this hook.
        HookManager::call('user.register.before', [
            'email' => $email,
            'invite_code' => $inviteCode,
            'ip' => (string) $request->ip(),
        ]);

        // D-P1-11: invite-code claim and user creation run in ONE
        // transaction. If creation fails for any reason the claim rolls
        // back with it, so a failed registration never burns the code;
        // and the claim itself is an atomic conditional UPDATE, so two
        // concurrent registrations cannot both consume the same code.
        $userService = app(UserService::class);
        try {
            $user = DB::transaction(function () use ($userService, $email, $password, $inviteCode) {
                $inviteUserId = null;
                if ($inviteCode) {
                    $inviteUserId = $this->handleInviteCode($inviteCode);
                }

                // Guest-support conversion: validateRegister has
                // established that an existing row for this email is a
                // guest identity claimed with a valid email code. Set
                // the password on that very account — tickets and
                // history stay attached — and drop the guest marker.
                $existing = User::byEmail($email)->lockForUpdate()->first();
                if ($existing && GuestIdentity::isGuest($existing->id)) {
                    $existing->password = Hash::make($password);
                    if ($inviteUserId) {
                        $existing->invite_user_id = $inviteUserId;
                    }
                    $existing->save();
                    GuestIdentity::where('user_id', $existing->id)->delete();
                    return $existing;
                }

                // SG-04-R2-R1-R1: creation + INSERT run inside one
                // rotation-guard transaction (nested here as a savepoint
                // of the outer claim transaction).
                return $userService->createUserPersisted([
                    'email' => $email,
                    'password' => $password,
                    'invite_user_id' => $inviteUserId,
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (User::byEmail($email)->exists()) {
                return [false, [400201, __('Email already exists')]];
            }

            throw $exception;
        }

        $authVersion = (int) $user->auth_version;
        HookManager::call('user.register.after', $user);

        // 清除邮箱验证码 (also after a guest conversion, where the code
        // was the claim ticket even with email_verify off)
        if ((int) admin_setting('email_verify', 0) || preg_match('/^\d{6}$/', (string) $request->input('email_code'))) {
            Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        }

        // 更新最近登录时间
        $user->last_login_at = time();
        $user->save();

        // 更新IP注册计数
        if ((int) admin_setting('register_limit_by_ip_enable', 0)) {
            // F-P-15-21: atomic add-then-increment (same pattern as
            // AppRateLimitService::increment). The previous get +1 put
            // read-modify-write let concurrent registrations overwrite
            // each other and under-count towards the per-IP cap.
            $registerIpKey = CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip());
            Cache::add($registerIpKey, 0, (int) admin_setting('register_limit_expire', 60) * 60);
            Cache::increment($registerIpKey);
        }

        return [true, $user, $authVersion];
    }
}