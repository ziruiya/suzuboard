<?php

namespace App\Http\Controllers\V1\Passport;

use App\Helpers\ResponseEnum;
use App\Models\User;
use App\Models\AdminTotpCredential;
use App\Services\Auth\TotpService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Passport\AuthRegister;
use App\Services\AppRateLimitService;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Services\Auth\RegisterService;
use App\Services\AuthService;
use App\Support\AuthCookie;
use App\Services\CaptchaService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    protected MailLinkService $mailLinkService;
    protected RegisterService $registerService;
    protected LoginService $loginService;

    public function __construct(
        MailLinkService $mailLinkService,
        RegisterService $registerService,
        LoginService $loginService
    ) {
        $this->mailLinkService = $mailLinkService;
        $this->registerService = $registerService;
        $this->loginService = $loginService;
    }

    /**
     * 通过邮件链接登录
     */
    public function loginWithMailLink(Request $request)
    {
        if (is_string($email = $request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($email)]);
        }

        $params = $request->validate([
            'email' => 'required|email:strict|max:64',
            'redirect' => 'nullable'
        ]);

        [$success, $result] = $this->mailLinkService->handleMailLink(
            $params['email'],
            $request->input('redirect')
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success($result);
    }

    /**
     * 用户注册
     */
    public function register(AuthRegister $request)
    {
        $result = $this->registerService->register($request);
        [$success, $userOrError] = $result;

        if (!$success) {
            // Surface the local-captcha machine error code (AUD-001)
            // when registration failed on the captcha step; null otherwise.
            return $this->fail($userOrError, CaptchaService::errorDataFor($request));
        }

        [, , $authVersion] = $result;
        $authService = new AuthService($userOrError);
        return $this->successWithAuthCookie($request, $authService->generateAuthData($authVersion));
    }

    /**
     * 用户登录
     */
    public function login(AuthLogin $request)
    {
        if ((int) admin_setting('password_limit_enable', true)
            && !$this->reserveCredentialRequest($request, 'LOGIN')) {
            return $this->fail([429, __('Too many requests')]);
        }

        $email = $request->input('email');
        $password = $request->input('password');

        $result = $this->loginService->login($email, $password, (string) $request->ip());
        [$success, $userOrError] = $result;

        if (!$success) {
            return $this->fail($userOrError);
        }

        [, , $authVersion] = $result;
        if ($challenge = $this->challenge($userOrError, $authVersion)) {
            return $challenge;
        }
        $authService = new AuthService($userOrError);
        return $this->successWithAuthCookie($request, $authService->generateAuthData($authVersion));
    }

    private function challenge(User $user, int $version, ?int $sessionId = null)
    {
        if (!$user->is_admin || !AdminTotpCredential::whereUserId($user->id)->where('enabled', true)->exists()) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        Cache::put('totp_challenge:' . $token, [
            'user_id' => $user->id,
            'auth_version' => $version,
            'session_id' => $sessionId,
            'attempts' => 0,
            'expires_at' => now()->timestamp + 300,
        ], 300);

        return $this->success(['totp_required' => true, 'totp_challenge' => $token]);
    }

    public function loginTotp(Request $request, TotpService $totp)
    {
        $params = $request->validate([
            'totp_challenge' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'code' => 'required|string|max:64',
        ]);
        $key = 'totp_challenge:' . $params['totp_challenge'];
        $invalid = $this->fail([400, __('Invalid challenge or code')]);

        // F-P-04-17: a lock-contention failure is NOT an invalid
        // challenge: it returns a distinct retryable 429 below.
        $lockedResult = Cache::lock($key . ':lock', 30)->get(function () use ($key, $params, $totp, $invalid) {
            $ticket = Cache::get($key);
            if (!$ticket || $ticket['expires_at'] <= now()->timestamp) {
                return $invalid;
            }
            if ($ticket['attempts'] >= 5) {
                Cache::forget($key);
                return $this->fail([429, __('Too many requests')]);
            }

            return DB::transaction(function () use ($key, $ticket, $params, $totp, $invalid) {
                $user = User::lockForUpdate()->find($ticket['user_id']);
                $credential = AdminTotpCredential::whereUserId($ticket['user_id'])->where('enabled', true)
                    ->lockForUpdate()->first();
                if (!$user?->is_admin || !$credential || $user->banned || (int) $user->auth_version !== $ticket['auth_version']) {
                    Cache::forget($key);
                    return $invalid;
                }
                if (!$totp->verify($credential, $params['code']) && !$totp->consume($user, $params['code'])) {
                    $ticket['attempts']++;
                    Cache::put($key, $ticket, $ticket['expires_at'] - now()->timestamp);
                    Log::info('totp.login_challenge_failed', ['user_id' => $user->id]);
                    return $invalid;
                }

                Cache::forget($key);
                $data = (new AuthService($user))->generateAuthData($ticket['auth_version'], $ticket['session_id']);
                Log::info('totp.login_challenge_passed', ['user_id' => $user->id]);
                return $this->successWithAuthCookie(request(), $data);
            });
        });
        return $lockedResult ?: $this->fail([429, __('Concurrent submission, please retry')]);
    }

    /**
     * 通过token登录
     */
    public function token2Login(Request $request)
    {
        // 处理直接通过token重定向
        if ($token = $request->input('token')) {
            // F-P-04-16: urlencode both user inputs so & / # in the
            // redirect cannot inject or override fragment parameters.
            $redirect = '/#/login?verify=' . urlencode((string) $token)
                . '&redirect=' . urlencode((string) $request->input('redirect', 'dashboard'));

            return redirect()->to(
                admin_setting('app_url')
                ? admin_setting('app_url') . $redirect
                : url($redirect)
            );
        }

        // 处理通过验证码登录
        if ($verify = $request->input('verify')) {
            // F-P-11-41: redemption is POST-only. Over GET the single-use
            // code would sit in URLs, access logs and browser history;
            // the refusal happens BEFORE redemption, so a stray GET
            // never consumes the ticket. The token= hand-off above stays
            // GET: it redeems nothing and issues no credential.
            if ($request->isMethod('GET')) {
                return response()->json([
                    'message' => __('Invalid request')
                ], 400);
            }

            $ticket = $this->mailLinkService->redeemLoginTicket($verify);

            if (!$ticket) {
                return response()->json([
                    'message' => __('Token error')
                ], 400);
            }

            if ($challenge = $this->challenge($ticket['user'], $ticket['auth_version'], $ticket['session_id'])) {
                return $challenge;
            }

            $authService = new AuthService($ticket['user']);

            $data = $authService->generateAuthData($ticket['auth_version'], $ticket['session_id']);
            return AuthCookie::attach(response()->json(['data' => $data]), $request, $data);
        }

        return response()->json([
            'message' => __('Invalid request')
        ], 400);
    }

    /**
     * DB-02 (round2): every response that issues auth data also sets
     * the httpOnly session cookie (plus the JS-readable presence
     * fingerprint), so first-party clients never need to persist the
     * token in localStorage.
     */
    private function successWithAuthCookie(Request $request, array $data)
    {
        return AuthCookie::attach($this->success($data), $request, $data);
    }

    /**
     * DB-02 (round2): cookie logout. The token itself is NOT revoked
     * here - the pre-existing client-side logout never revoked it
     * either (it only dropped the local copy); this endpoint drops the
     * server-issued copies by expiring both cookies.
     */
    public function logout(Request $request)
    {
        return AuthCookie::forget($this->success(null), $request);
    }

    /**
     * 获取快速登录URL
     */
    public function getQuickLoginUrl(Request $request)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');

        if (!is_string($authorization) || $authorization === '') {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED
            ], 401);
        }

        $session = AuthService::findAccessTokenByBearerToken($authorization);
        $user = $session?->tokenable;

        if (!$user instanceof User) {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED_EXPIRED
            ], 401);
        }

        $url = $this->loginService->generateQuickLoginUrl(
            $user,
            $request->input('redirect'),
            (int) $session->id
        );
        return $this->success($url);
    }

    /**
     * 忘记密码处理
     */
    public function forget(AuthForget $request)
    {
        if (!$this->reserveCredentialRequest($request, 'RESET')) {
            return $this->fail([429, __('Too many requests')]);
        }

        [$success, $result] = $this->loginService->resetPassword(
            $request->input('email'),
            $request->input('email_code'),
            $request->input('password'),
            (string) $request->ip()
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success(true);
    }

    private function reserveCredentialRequest(Request $request, string $action): bool
    {
        $global = CacheKey::get($action . '_GLOBAL_RATE_LIMIT', 'ALL');
        return app(AppRateLimitService::class)->reserve($global, [
            $global => 600,
            CacheKey::get($action . '_IP_RATE_LIMIT', (string) $request->ip()) => 30,
        ], 60);
    }
}
