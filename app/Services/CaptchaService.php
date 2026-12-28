<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use ReCaptcha\ReCaptcha;

class CaptchaService
{
    /**
     * App captcha modes (runtime setting app_captcha_mode).
     *
     * D-P1-09 behaviour matrix (post-fix). A client-supplied header such
     * as X-Suzu-App NEVER lowers verification strength; it can only
     * select an equal-or-stricter challenge:
     *   turnstile : every client (web or app) runs the standard
     *               captcha_enable/captcha_type flow below.
     *   exempt    : LEGACY value, kept parseable so stored settings and
     *               the config endpoint keep working, but it no longer
     *               exempts anyone: behaviour is identical to turnstile
     *               for every client, with or without the app header.
     *   local     : requests carrying the app header must solve the
     *               self-hosted image captcha (LocalCaptchaService,
     *               AUD-001), enforced even when captcha_enable=0;
     *               requests without the header keep the standard web
     *               flow. The header therefore only ever ADDS a
     *               challenge, never removes one.
     *
     * Independently of the App mode above, the web flow honours
     * captcha_type local (2026-12-28 site-wide switch away from
     * Cloudflare Turnstile): with captcha_enable=1 every web request
     * must solve the same self-hosted image captcha, and no Turnstile
     * siteverify call is made in that configuration.
     */
    public const APP_CAPTCHA_MODES = ['turnstile', 'exempt', 'local'];

    public const APP_CAPTCHA_MODE_DEFAULT = 'turnstile';

    /**
     * Machine-readable local-captcha error codes. On a local failure the
     * code is attached to the request and surfaced to the client as
     * data.captcha_error_code (see errorDataFor()).
     * APP_CAPTCHA_REQUIRED = the request carried no captcha fields at
     * all (an old App version): the client maps it to an update prompt.
     */
    public const ERR_APP_CAPTCHA_REQUIRED = 'APP_CAPTCHA_REQUIRED';
    public const ERR_CAPTCHA_INVALID = 'CAPTCHA_INVALID';
    public const ERR_CAPTCHA_EXPIRED = 'CAPTCHA_EXPIRED';

    /** Request attribute that carries the machine error code. */
    public const REQUEST_ERROR_CODE_ATTRIBUTE = 'captcha_error_code';

    /**
     * Response data carrying the machine error code of a failed local
     * verification, or null when the failure has no machine code.
     *
     * @return array{captcha_error_code: string}|null
     */
    public static function errorDataFor(Request $request): ?array
    {
        $code = $request->attributes->get(self::REQUEST_ERROR_CODE_ATTRIBUTE);
        return is_string($code) && $code !== ''
            ? ['captcha_error_code' => $code]
            : null;
    }

    /**
     * Whether a self-hosted image captcha challenge may be issued at
     * all: true in the App local mode, and - since the 2026-12-28
     * site-wide switch - whenever the web flow is enabled with
     * captcha_type local. The guest challenge endpoint gates on
     * this so the web client can fetch challenges while the App
     * channel keeps its existing behaviour.
     */
    public static function localCaptchaAvailable(): bool
    {
        if (self::appCaptchaMode() === 'local') {
            return true;
        }

        return (int) admin_setting('captcha_enable', 0) === 1
            && admin_setting('captcha_type', 'recaptcha') === 'local';
    }

    /**
     * Current App captcha mode. Single source of truth is the runtime
     * setting app_captcha_mode; a missing or invalid value falls back
     * to 'turnstile'.
     */
    public static function appCaptchaMode(): string
    {
        $mode = admin_setting('app_captcha_mode', self::APP_CAPTCHA_MODE_DEFAULT);
        return is_string($mode) && in_array($mode, self::APP_CAPTCHA_MODES, true)
            ? $mode
            : self::APP_CAPTCHA_MODE_DEFAULT;
    }

    /**
     * D-P1-09: there is no app exemption any more. The X-Suzu-App header
     * is client self-report and must never lower verification strength,
     * so this always returns false. The method is kept because callers
     * and tests reference it; the 'exempt' mode value now behaves
     * exactly like 'turnstile'.
     */
    public static function isAppCaptchaExempt(Request $request): bool
    {
        return false;
    }
    /**
     * 验证人机验证码
     *
     * @param Request $request 请求对象
     * @return array [是否通过, 错误消息]
     */
    public function verify(Request $request): array
    {
        // D-P1-09: no exemption channel exists. Formerly, mode 'exempt'
        // plus the self-reported X-Suzu-App header skipped verification
        // entirely; that branch is deleted. 'exempt' now falls through
        // to the same enforced verification as every other mode.

        // Local channel (AUD-001): in local mode, App clients prove
        // humanity with the self-hosted image captcha instead of
        // Turnstile. This branch is deliberately ahead of the
        // captcha_enable gate: selecting local mode is itself the
        // decision to enforce a captcha on App clients. Requests
        // without the App header never enter this branch and keep
        // the web flow below in every mode.
        if (self::appCaptchaMode() === 'local' && $request->header('X-Suzu-App') === '1') {
            return $this->verifyLocal($request);
        }

        if (!(int) admin_setting('captcha_enable', 0)) {
            return [true, null];
        }

        $captchaType = admin_setting('captcha_type', 'recaptcha');

        return match ($captchaType) {
            // Site-wide local switch (2026-12-28): captcha_type local
            // routes EVERY client (web included, no app header needed)
            // through the self-hosted image captcha, so no request in
            // this configuration ever reaches the Turnstile siteverify
            // call below.
            'local' => $this->verifyLocal($request, false),
            'turnstile' => $this->verifyTurnstile($request),
            'recaptcha-v3' => $this->verifyRecaptchaV3($request),
            'recaptcha' => $this->verifyRecaptcha($request),
            default => [false, [400, __('Invalid captcha type')]]
        };
    }

    /**
     * 验证本地图形验证码（local 模式，App 客户端）
     *
     * @param Request $request 请求对象
     * @return array [是否通过, 错误消息]
     */
    private function verifyLocal(Request $request, bool $appChannel = true): array
    {
        $captchaId = $request->input('captcha_id');
        $captchaAnswer = $request->input('captcha_answer');

        // No fields at all = an App version that predates local mode.
        // Give it a distinct machine code so the client can prompt for
        // an update instead of failing silently.
        if (!is_string($captchaId) || $captchaId === '' || !is_string($captchaAnswer) || $captchaAnswer === '') {
            if (!$appChannel) {
                // Web channel (captcha_type local): a request without
                // captcha fields simply has not solved the challenge.
                return $this->localFailure($request, self::ERR_CAPTCHA_INVALID, __('Please complete the captcha verification'));
            }
            // No fields at all = an App version that predates local mode.
            // Give it a distinct machine code so the client can prompt for
            // an update instead of failing silently.
            return $this->localFailure($request, self::ERR_APP_CAPTCHA_REQUIRED, __('Captcha required, please update the app to the latest version'));
        }

        $result = app(LocalCaptchaService::class)->verify($captchaId, $captchaAnswer);

        return match ($result) {
            LocalCaptchaService::RESULT_OK => [true, null],
            LocalCaptchaService::RESULT_INVALID => $this->localFailure($request, self::ERR_CAPTCHA_INVALID, __('Invalid code is incorrect')),
            default => $this->localFailure($request, self::ERR_CAPTCHA_EXPIRED, __('Captcha has expired, please refresh and try again')),
        };
    }

    /**
     * Build a local-mode failure and record its machine error code on
     * the request for the controller to surface as data.
     *
     * @return array [false, [状态码, 错误消息]]
     */
    private function localFailure(Request $request, string $code, string $message): array
    {
        $request->attributes->set(self::REQUEST_ERROR_CODE_ATTRIBUTE, $code);
        return [false, [400, $message]];
    }

    /**
     * 验证 Cloudflare Turnstile
     *
     * @param Request $request
     * @return array
     */
    private function verifyTurnstile(Request $request): array
    {
        $turnstileToken = $request->input('turnstile_token');
        if (!$turnstileToken) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        // F-P-17-06: a Turnstile outage (timeout / DNS / non-JSON or
        // empty body) is a controlled verification failure, never an
        // uncaught exception surfacing as a 500.
        try {
            $response = Http::timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => admin_setting('turnstile_secret_key'),
                'response' => $turnstileToken,
                'remoteip' => $request->ip()
            ]);
        } catch (\Throwable) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        $result = $response->json();
        if (!is_array($result) || empty($result['success'])) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        // F-P-17-07: bind the token to this panel. When Cloudflare
        // reports the hostname the token was solved on, it must be
        // this site's host — a token minted for another site sharing
        // the same secret does not pass here. (This panel's widget
        // sets no action/cdata, so there is no action value to bind;
        // hostname is the binding the response actually carries.)
        $expectedHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $hostname = $result['hostname'] ?? null;
        if (is_string($expectedHost) && $expectedHost !== ''
            && is_string($hostname) && $hostname !== ''
            && strcasecmp($hostname, $expectedHost) !== 0) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }

    /**
     * 验证 Google reCAPTCHA v3
     *
     * @param Request $request
     * @return array
     */
    private function verifyRecaptchaV3(Request $request): array
    {
        $recaptchaV3Token = $request->input('recaptcha_v3_token');
        if (!$recaptchaV3Token) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        $recaptcha = new ReCaptcha(admin_setting('recaptcha_v3_secret_key'));
        $recaptchaResp = $recaptcha->verify($recaptchaV3Token, $request->ip());

        if (!$recaptchaResp->isSuccess()) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        // 检查分数阈值（如果有的话）
        $score = $recaptchaResp->getScore();
        $threshold = admin_setting('recaptcha_v3_score_threshold', 0.5);
        if ($score < $threshold) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }

    /**
     * 验证 Google reCAPTCHA v2
     *
     * @param Request $request
     * @return array
     */
    private function verifyRecaptcha(Request $request): array
    {
        $recaptchaData = $request->input('recaptcha_data');
        if (!$recaptchaData) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        // F-P-17-08: the ReCaptcha constructor takes the v2 SECRET
        // key. Prefer the explicitly named setting; the legacy
        // 'recaptcha_key' setting has always fed this same
        // constructor, so it is the secret too — never the site key
        // (a site key stored here would fail every verification).
        $recaptchaSecret = admin_setting('recaptcha_v2_secret_key') ?: admin_setting('recaptcha_key');
        $recaptcha = new ReCaptcha($recaptchaSecret);
        $recaptchaResp = $recaptcha->verify($recaptchaData);

        if (!$recaptchaResp->isSuccess()) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }
} 