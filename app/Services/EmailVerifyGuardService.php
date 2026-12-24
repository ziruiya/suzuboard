<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Send budgets and anomaly protection for verification email. */
class EmailVerifyGuardService
{
    public const SETTING_DOMAIN_LIMIT = 'app_email_verify_domain_limit';
    public const SETTING_GLOBAL_LIMIT = 'app_email_verify_global_limit';
    public const SETTING_ANOMALY_THRESHOLD = 'app_email_verify_anomaly_threshold';
    public const SETTING_ANOMALY_WINDOW = 'app_email_verify_anomaly_window_seconds';

    /** Per email domain, per hour. Observed peak: ~4/hour across ALL domains. */
    public const DEFAULT_DOMAIN_LIMIT = 30;

    /** Whole site, per hour. Observed peak: 4/hour. */
    public const DEFAULT_GLOBAL_LIMIT = 200;

    public const DEFAULT_ANOMALY_THRESHOLD = 120;
    public const DEFAULT_ANOMALY_WINDOW = 600;

    public const AUDIT_ACTION_AUTO_FLIP = 'security.app_captcha_auto_flip';
    public const AUDIT_ACTION_AUTO_RECOVER = 'security.app_captcha_auto_recover';

    /** Settings remembering an automatic flip so it can be undone. */
    public const SETTING_AUTO_FLIP_PREVIOUS_MODE = 'app_email_verify_auto_flip_previous_mode';
    public const SETTING_AUTO_FLIP_AT = 'app_email_verify_auto_flip_at';

    public function __construct(private AppRateLimitService $rateLimit)
    {
    }

    public function domainLimit(): int
    {
        return $this->positiveSetting(self::SETTING_DOMAIN_LIMIT, self::DEFAULT_DOMAIN_LIMIT);
    }

    public function globalLimit(): int
    {
        return $this->positiveSetting(self::SETTING_GLOBAL_LIMIT, self::DEFAULT_GLOBAL_LIMIT);
    }

    public function anomalyThreshold(): int
    {
        return $this->positiveSetting(self::SETTING_ANOMALY_THRESHOLD, self::DEFAULT_ANOMALY_THRESHOLD);
    }

    public function anomalyWindow(): int
    {
        return $this->positiveSetting(self::SETTING_ANOMALY_WINDOW, self::DEFAULT_ANOMALY_WINDOW);
    }

    public function reserveSend(string $email): bool
    {
        // F-P-18-05: domain = part after the LAST '@'. An address with no
        // '@' (or an empty domain) must not collapse every invalid address
        // into one shared empty-domain bucket: fall back to a per-address
        // bucket so the domain limit still applies per distinct input.
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : substr($email, $at + 1);
        if ($domain === '') {
            $domain = 'invalid-' . hash('sha256', strtolower($email));
        }
        $global = CacheKey::get('APP_EMAIL_VERIFY_GLOBAL_RATE_LIMIT', 'ALL');

        return $this->rateLimit->reserve($global, [
            $global => $this->globalLimit(),
            CacheKey::get('APP_EMAIL_VERIFY_DOMAIN_RATE_LIMIT', $domain) => $this->domainLimit(),
        ], 3600);
    }

    public function recordSend(string $ip): void
    {
        $this->recordAttemptAndDetectAnomaly($ip);
    }

    public function recordAttemptAndDetectAnomaly(string $ip): void
    {
        $window = $this->anomalyWindow();
        $threshold = $this->anomalyThreshold();

        // F-P-18-06: an automatic flip is no longer one-way. Once the
        // anomaly window has elapsed since the flip, the mode recorded
        // before the flip is restored (lazily, on the next attempt).
        $this->recoverAutoFlipIfExpired($window);

        $count = $this->rateLimit->hit('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', 'ALL', $window);
        if ($count < 0) {
            Log::warning('AUD-001 anomaly count unknown (rate-limit lock timeout)');
            return;
        }
        // F-P-18-06: the triggering IP now participates in the decision.
        // A flip requires this IP alone to have reached the threshold as
        // well as the global counter; diffuse volume whose final hit comes
        // from a low-count IP no longer flips the whole site.
        $ipCount = $this->rateLimit->hit('APP_EMAIL_VERIFY_ANOMALY_RATE_LIMIT', $ip, $window);
        if ($count < $threshold || $ipCount < $threshold) {
            return;
        }

        try {
            Cache::lock(self::AUDIT_ACTION_AUTO_FLIP, 10)
                ->block(1, fn () => $this->flipToTurnstile($ip, $window, $count, $threshold, $ipCount));
        } catch (LockTimeoutException) {
            Log::warning('AUD-001 auto-flip lock timed out');
        }
    }

    private function flipToTurnstile(string $ip, int $window, int $count, int $threshold, int $ipCount): void
    {
        // Reload settings after acquiring the lock to see any preceding flip.
        app()->forgetInstance(Setting::class);
        $mode = CaptchaService::appCaptchaMode();
        if ($mode === 'turnstile') {
            return;
        }

        // Application write path: flushes the settings cache (raw SQL would not).
        // F-P-18-06: remember the pre-flip mode and flip time so the flip
        // can be automatically reverted after the anomaly window.
        admin_setting([
            'app_captcha_mode' => 'turnstile',
            self::SETTING_AUTO_FLIP_PREVIOUS_MODE => $mode,
            self::SETTING_AUTO_FLIP_AT => now()->getTimestamp(),
        ]);

        try {
            AdminAuditLog::insert([
                'admin_id' => 0,
                'action' => self::AUDIT_ACTION_AUTO_FLIP,
                'method' => 'SYSTEM',
                'uri' => '/api/v1/passport/comm/sendEmailVerify',
                'request_data' => json_encode([
                    'key' => 'app_captcha_mode',
                    'old_value' => $mode,
                    'new_value' => 'turnstile',
                    'window_seconds' => $window,
                    'window_count' => $count,
                    'threshold' => $threshold,
                    'trigger_ip' => $ip,
                    'result' => 'applied',
                ], JSON_UNESCAPED_UNICODE),
                'ip' => $ip,
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AUD-001 auto-flip audit write failed: ' . $e->getMessage());
        }

        Log::warning('AUD-001 anomaly tripwire: app_captcha_mode flipped to turnstile', [
            'old_mode' => $mode,
            'window_seconds' => $window,
            'window_count' => $count,
            'ip_count' => $ipCount,
            'threshold' => $threshold,
            'trigger_ip' => $ip,
        ]);
    }

    private function recoverAutoFlipIfExpired(int $window): void
    {
        $previous = admin_setting(self::SETTING_AUTO_FLIP_PREVIOUS_MODE);
        $flippedAt = (int) admin_setting(self::SETTING_AUTO_FLIP_AT, 0);
        if (!is_string($previous) || $previous === '' || $flippedAt <= 0) {
            return;
        }
        if (now()->getTimestamp() - $flippedAt < $window) {
            return;
        }

        app()->forgetInstance(Setting::class);
        $mode = CaptchaService::appCaptchaMode();
        // Clear the marker either way: if an admin already changed the
        // mode, their choice stands and nothing is restored.
        admin_setting([
            self::SETTING_AUTO_FLIP_PREVIOUS_MODE => '',
            self::SETTING_AUTO_FLIP_AT => 0,
        ]);
        if ($mode !== 'turnstile') {
            return;
        }

        admin_setting(['app_captcha_mode' => $previous]);

        try {
            AdminAuditLog::insert([
                'admin_id' => 0,
                'action' => self::AUDIT_ACTION_AUTO_RECOVER,
                'method' => 'SYSTEM',
                'uri' => '/api/v1/passport/comm/sendEmailVerify',
                'request_data' => json_encode([
                    'key' => 'app_captcha_mode',
                    'old_value' => 'turnstile',
                    'new_value' => $previous,
                    'window_seconds' => $window,
                    'result' => 'restored',
                ], JSON_UNESCAPED_UNICODE),
                'ip' => '',
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AUD-001 auto-recover audit write failed: ' . $e->getMessage());
        }

        Log::warning('AUD-001 anomaly tripwire: app_captcha_mode auto-restored', [
            'restored_mode' => $previous,
            'window_seconds' => $window,
        ]);
    }

    private function positiveSetting(string $key, int $default): int
    {
        $value = admin_setting($key, $default);
        $value = is_numeric($value) ? (int) $value : 0;
        return $value > 0 ? $value : $default;
    }
}
