<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\AppRateLimitService;
use App\Services\CaptchaService;
use App\Services\LocalCaptchaService;
use App\Services\OpsRegistryService;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;

class CommController extends Controller
{
    public function config()
    {
        $appCaptchaMode = CaptchaService::appCaptchaMode();
        $data = [
            'tos_url' => $this->tosUrl(),
            'is_email_verify' => (int) admin_setting('email_verify', 0) ? 1 : 0,
            'is_invite_force' => (int) admin_setting('invite_force', 0) ? 1 : 0,
            // F-P-04-05: always an array (suffix list or empty), never
            // an int 0 in the disabled case.
            'email_whitelist_suffix' => (int) admin_setting('email_whitelist_enable', 0)
                ? Helper::getEmailSuffix()
                : [],
            'is_captcha' => (int) admin_setting('captcha_enable', 0) ? 1 : 0,
            'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
            'recaptcha_site_key' => admin_setting('recaptcha_site_key'),
            'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key'),
            'recaptcha_v3_score_threshold' => admin_setting('recaptcha_v3_score_threshold', 0.5),
            'turnstile_site_key' => admin_setting('turnstile_site_key'),
            // App captcha mode: app_captcha_mode is the source of truth,
            // app_captcha_exempt is a derived view (1 only in exempt mode)
            'app_captcha_mode' => $appCaptchaMode,
            'app_captcha_exempt' => $appCaptchaMode === 'exempt' ? 1 : 0,
            'app_description' => admin_setting('app_description'),
            // BRC Phase 1 (spec A4-1): app_url / logo are read from the
            // ops registry (single canonical source); ops:publish keeps
            // the v2_settings keys synced to the same effective values,
            // and any registry failure falls back to those settings with
            // the failure logged by the service.
            'app_url' => $this->opsValue(fn (OpsRegistryService $ops) => $ops->appUrl(), 'app_url'),
            'logo' => $this->opsValue(fn (OpsRegistryService $ops) => $ops->logoUrl(), 'logo'),
            // 保持向后兼容
            'is_recaptcha' => (int) admin_setting('captcha_enable', 0) ? 1 : 0,
        ];

        $data = HookManager::filter('guest_comm_config', $data);

        return $this->success($data);
    }

    /**
     * FP-09 batch D: tos_url is an admin-configurable setting
     * (ConfigSave validates it as nullable|url) with no terms page
     * behind it yet, so production carries an empty string. The web
     * frontend builds the register-page terms link directly from this
     * value (theme/suzu umi.js: href={tos_url}, block gated on its
     * truthiness), so an empty string is a dead-link shape. Normalize
     * empty/whitespace to null at the delivery layer: the key stays in
     * the payload (contract unchanged), consumers see an unambiguous
     * "no terms configured" value, and a real URL configured later in
     * the admin panel passes through untouched.
     */
    private function tosUrl(): ?string
    {
        $tosUrl = trim((string) admin_setting('tos_url', ''));

        return $tosUrl !== '' ? $tosUrl : null;
    }

    private function opsValue(callable $reader, string $settingKey)
    {
        try {
            return $reader(app(OpsRegistryService::class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[ops-registry] guest comm config fallback to admin_setting', [
                'key' => $settingKey,
                'error' => $e->getMessage(),
            ]);
            return admin_setting($settingKey);
        }
    }

    /**
     * Issue a self-hosted image captcha challenge (AUD-001 local mode).
     * The answer is stored server-side only; the response carries the
     * challenge id and the PNG as a base64 data URI.
     */
    public function captcha(Request $request, AppRateLimitService $rateLimit)
    {
        // Issuable in the App local mode and, since the 2026-12-28
        // site-wide switch, whenever the web flow runs captcha_type
        // local (see CaptchaService::localCaptchaAvailable()).
        if (!CaptchaService::localCaptchaAvailable()) {
            return $this->fail([404, __('Local captcha is unavailable')]);
        }

        $global = CacheKey::get('LOCAL_CAPTCHA_GLOBAL_RATE_LIMIT', 'ALL');
        if (!$rateLimit->reserve($global, [
            $global => LocalCaptchaService::CHALLENGE_GLOBAL_LIMIT,
            CacheKey::get('LOCAL_CAPTCHA_IP_RATE_LIMIT', (string) $request->ip()) => LocalCaptchaService::CHALLENGE_IP_LIMIT,
        ], 60)) {
            return $this->fail([429, __('Too many requests')]);
        }

        $challenge = app(LocalCaptchaService::class)->issue();

        return $this->success([
            'captcha_id' => $challenge['id'],
            'captcha_image' => $challenge['image'],
            'expires_in' => $challenge['expires_in'],
        ]);
    }
}
