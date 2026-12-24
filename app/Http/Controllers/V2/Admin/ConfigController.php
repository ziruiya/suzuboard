<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestLog;
use App\Http\Requests\Admin\ConfigSave;
use App\Models\AdminAuditLog;
use App\Models\SubscribeTemplate;
use App\Services\SubscribeUpdateIntervalService;
use App\Services\MailService;
use App\Services\TelegramService;
use App\Services\ThemeService;
use App\Utils\Dict;
use Illuminate\Http\Request;

class ConfigController extends Controller
{


    public function getEmailTemplate()
    {
        $path = resource_path('views/mail/');
        // F-P-05-18: glob() returns false when the directory is
        // missing/unreadable; normalise to an empty list.
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*') ?: []);
        return $this->success($files);
    }

    public function getThemeTemplate()
    {
        $path = public_path('theme/');
        // F-P-05-18: glob() false guard (see getEmailTemplate()).
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*') ?: []);
        return $this->success($files);
    }

    public function testSendMail(Request $request)
    {
        $mailLog = MailService::sendEmail([
            'email' => $request->user()->email,
            'event_key' => 'admin_test',
            'template_name' => 'notify',
            'template_value' => [
                'name' => admin_setting('app_name', 'Suzu'),
                'content' => 'Suzu 测试邮件 / Suzu Test Email',
                'url' => admin_setting('app_url')
            ]
        ]);
        return response([
            'data' => $mailLog,
        ]);
    }
    public function setTelegramWebhook(Request $request)
    {
        $hookUrl = $this->resolveTelegramWebhookUrl();
        if (blank($hookUrl)) {
            return $this->fail([422, 'Telegram Webhook地址未配置']);
        }
        $token = $request->has('telegram_bot_token')
            ? $request->input('telegram_bot_token')
            : admin_setting('telegram_bot_token');
        if (!is_string($token) || trim($token) === '') {
            return $this->fail([422, 'Telegram Bot Token 未配置']);
        }

        // FIX2-P1 (P3-4): webhook credential is an independent strong
        // random secret, never derived from the bot token. It is
        // generated once and stored; changing the bot token does not
        // rotate it. The full webhook URL (which embeds the secret)
        // is sent only to Telegram and is never returned to the admin
        // frontend - only a masked form is reported.
        $webhookSecret = admin_setting('telegram_webhook_secret');
        if (!is_string($webhookSecret) || trim($webhookSecret) === '') {
            $webhookSecret = bin2hex(random_bytes(32));
            admin_setting(['telegram_webhook_secret' => $webhookSecret]);
        }
        $hookUrl .= '?' . http_build_query(['access_token' => $webhookSecret]);
        $telegramService = new TelegramService($token);
        // F-P-05-19: an invalid token or a Telegram-side error must
        // surface as a business error, not an unhandled framework 500.
        // Note the webhook secret above is already persisted at this
        // point; it is generated once and reused, so a retry after
        // fixing the token continues with the same secret.
        try {
            $telegramService->getMe();
            $telegramService->setWebhook(url: $hookUrl);
            $telegramService->registerBotCommands();
        } catch (\Throwable $e) {
            \Log::warning('setTelegramWebhook failed', ['exception_type' => $e::class]);
            return $this->fail([502, 'Telegram 服务调用失败，请检查 Bot Token 后重试']);
        }
        $maskedUrl = strtok($hookUrl, '?') . '?access_token=********';
        return $this->success([
            'success' => true,
            'webhook_url_masked' => $maskedUrl,
            'webhook_base_url' => $this->getTelegramWebhookBaseUrl(),
        ]);
    }

    /**
     * FIX2-P1 (P2-1): secret-bearing config keys that must never be
     * returned in plaintext by fetch(). Mirrors the FIX-P4
     * PaymentController口径: only a set-marker plus an 8-char
     * sha256 fingerprint is exposed.
     */
    private const SECRET_CONFIG_KEYS = [
        'email_password',
        'recaptcha_v3_secret_key',
        'turnstile_secret_key',
        // R2-P2-044 (F-P-05-16): node communication credential, Telegram
        // bot credential and support-bridge bot credential are equally
        // secret-bearing; fetch() must never return them in plaintext
        // and save() must treat their fingerprint as "unchanged".
        'server_token',
        'telegram_bot_token',
        // F-V-02-04: support-bridge Telegram bot token is a full bot credential;
        // fetch() must expose only set-marker + fingerprint, save() treats
        // empty/fingerprint as unchanged (existing SECRET handling above).
        'support_bridge_bot_token',
    ];

    public function fetch(Request $request)
    {
        $key = $request->input('key');
        $configMappings = $this->redactSecretConfig($this->getConfigMappings());
        if ($key && isset($configMappings[$key])) {
            return $this->success([$key => $configMappings[$key]]);
        }

        return $this->success($configMappings);
    }

    private function redactSecretConfig(array $mappings): array
    {
        foreach ($mappings as $group => $values) {
            if (!is_array($values)) {
                continue;
            }
            foreach (self::SECRET_CONFIG_KEYS as $secretKey) {
                if (!array_key_exists($secretKey, $values)) {
                    continue;
                }
                $secret = $values[$secretKey];
                unset($mappings[$group][$secretKey]);
                $isSet = is_string($secret) && $secret !== '';
                $mappings[$group][$secretKey . '_set'] = $isSet;
                $mappings[$group][$secretKey . '_fingerprint'] = $isSet
                    ? substr(hash('sha256', $secret), 0, 8)
                    : null;
            }
        }
        return $mappings;
    }

    private function isSecretFingerprintPlaceholder(string $key, mixed $value): bool
    {
        if (!in_array($key, self::SECRET_CONFIG_KEYS, true) || !is_string($value)) {
            return false;
        }
        $existing = admin_setting($key);
        if (!is_string($existing) || $existing === '') {
            return false;
        }
        return hash_equals(substr(hash('sha256', $existing), 0, 8), $value);
    }

    /**
     * 获取配置映射数据
     * 
     * @return array 配置映射数组
     */
    private function getConfigMappings(): array
    {
        return [
            'invite' => [
                'invite_force' => (bool) admin_setting('invite_force', 0),
                'invite_commission' => admin_setting('invite_commission', 10),
                'invite_gen_limit' => admin_setting('invite_gen_limit', 5),
                'invite_never_expire' => (bool) admin_setting('invite_never_expire', 0),
                'commission_first_time_enable' => (bool) admin_setting('commission_first_time_enable', 1),
                'commission_auto_check_enable' => (bool) admin_setting('commission_auto_check_enable', 1),
                'commission_withdraw_limit' => admin_setting('commission_withdraw_limit', 100),
                'commission_withdraw_method' => admin_setting('commission_withdraw_method', Dict::withdrawMethodWhitelistDefault()),
                'withdraw_close_enable' => (bool) admin_setting('withdraw_close_enable', 0),
                'commission_distribution_enable' => (bool) admin_setting('commission_distribution_enable', 0),
                'commission_distribution_l1' => admin_setting('commission_distribution_l1'),
                'commission_distribution_l2' => admin_setting('commission_distribution_l2'),
                'commission_distribution_l3' => admin_setting('commission_distribution_l3')
            ],
            'site' => [
                'logo' => admin_setting('logo'),
                'force_https' => (int) admin_setting('force_https', 0),
                'stop_register' => (int) admin_setting('stop_register', 0),
                'app_name' => admin_setting('app_name', 'Suzu'),
                'app_description' => admin_setting('app_description', ''),
                'app_url' => admin_setting('app_url'),
                'subscribe_url' => admin_setting('subscribe_url'),
                'try_out_plan_id' => (int) admin_setting('try_out_plan_id', 0),
                'try_out_hour' => (int) admin_setting('try_out_hour', 1),
                'tos_url' => admin_setting('tos_url'),
                'currency' => admin_setting('currency', 'CNY'),
                'currency_symbol' => admin_setting('currency_symbol', '¥'),
                'ticket_must_wait_reply' => (bool) admin_setting('ticket_must_wait_reply', 0),
            ],
            'subscribe' => [
                'plan_change_enable' => (bool) admin_setting('plan_change_enable', 1),
                'reset_traffic_method' => (int) admin_setting('reset_traffic_method', 0),
                'surplus_enable' => (bool) admin_setting('surplus_enable', 1),
                'new_order_event_id' => (int) admin_setting('new_order_event_id', 0),
                'renew_order_event_id' => (int) admin_setting('renew_order_event_id', 0),
                'change_order_event_id' => (int) admin_setting('change_order_event_id', 0),
                'show_info_to_server_enable' => (bool) admin_setting('show_info_to_server_enable', 0),
                'show_protocol_to_server_enable' => (bool) admin_setting('show_protocol_to_server_enable', 0),
                'default_remind_expire' => (bool) admin_setting('default_remind_expire', 1),
                'default_remind_traffic' => (bool) admin_setting('default_remind_traffic', 1),
                'subscribe_path' => admin_setting('subscribe_path', 's'),
                'subscribe_update_interval_hours' => app(SubscribeUpdateIntervalService::class)->hours(),
            ],
            'frontend' => [
                'frontend_theme' => admin_setting('frontend_theme', 'suzu'),
                'frontend_theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
                'frontend_theme_header' => admin_setting('frontend_theme_header', 'dark'),
                'frontend_theme_color' => admin_setting('frontend_theme_color', 'default'),
                'frontend_background_url' => admin_setting('frontend_background_url'),
            ],
            'server' => [
                'server_token' => admin_setting('server_token'),
                'server_pull_interval' => admin_setting('server_pull_interval', 60),
                'server_push_interval' => admin_setting('server_push_interval', 60),
                'device_limit_mode' => (int) admin_setting('device_limit_mode', 0),
                'server_ws_enable' => (bool) admin_setting('server_ws_enable', 1),
                'server_ws_url' => admin_setting('server_ws_url', ''),
            ],
            'email' => [
                'email_host' => admin_setting('email_host'),
                'email_port' => admin_setting('email_port'),
                'email_username' => admin_setting('email_username'),
                'email_password' => admin_setting('email_password'),
                'email_encryption' => admin_setting('email_encryption'),
                'email_from_address' => admin_setting('email_from_address'),
                'remind_mail_enable' => (bool) admin_setting('remind_mail_enable', false),
            ],
            'telegram' => [
                'telegram_bot_enable' => (bool) admin_setting('telegram_bot_enable', 0),
                'telegram_bot_token' => admin_setting('telegram_bot_token'),
                'telegram_webhook_url' => admin_setting('telegram_webhook_url'),
                'telegram_discuss_link' => admin_setting('telegram_discuss_link')
            ],
            'app' => [
                'windows_version' => admin_setting('windows_version', ''),
                'windows_download_url' => admin_setting('windows_download_url', ''),
                'macos_version' => admin_setting('macos_version', ''),
                'macos_download_url' => admin_setting('macos_download_url', ''),
                'android_version' => admin_setting('android_version', ''),
                'android_download_url' => admin_setting('android_download_url', '')
            ],
            'safe' => [
                'email_verify' => (bool) admin_setting('email_verify', 0),
                'safe_mode_enable' => (bool) admin_setting('safe_mode_enable', 0),
                'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())),
                'email_whitelist_enable' => (bool) admin_setting('email_whitelist_enable', 0),
                'email_whitelist_suffix' => admin_setting('email_whitelist_suffix', Dict::emailWhitelistSuffixDefault()),
                'email_gmail_limit_enable' => (bool) admin_setting('email_gmail_limit_enable', 0),
                'captcha_enable' => (bool) admin_setting('captcha_enable', 0),
                'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
                'recaptcha_key' => admin_setting('recaptcha_key', ''),
                'recaptcha_site_key' => admin_setting('recaptcha_site_key', ''),
                'recaptcha_v3_secret_key' => admin_setting('recaptcha_v3_secret_key', ''),
                'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key', ''),
                'recaptcha_v3_score_threshold' => admin_setting('recaptcha_v3_score_threshold', 0.5),
                'turnstile_secret_key' => admin_setting('turnstile_secret_key', ''),
                'turnstile_site_key' => admin_setting('turnstile_site_key', ''),
                'register_limit_by_ip_enable' => (bool) admin_setting('register_limit_by_ip_enable', 0),
                'register_limit_count' => admin_setting('register_limit_count', 3),
                'register_limit_expire' => admin_setting('register_limit_expire', 60),
                'password_limit_enable' => (bool) admin_setting('password_limit_enable', 1),
                'password_limit_count' => admin_setting('password_limit_count', 5),
                'password_limit_expire' => admin_setting('password_limit_expire', 60),
                // 保持向后兼容
                'recaptcha_enable' => (bool) admin_setting('captcha_enable', 0)
            ],
            'support_bridge' => [
                'support_bridge_bot_token' => admin_setting('support_bridge_bot_token', ''),
                'support_bridge_chat_id' => admin_setting('support_bridge_chat_id', ''),
            ],
            'subscribe_template' => [
                'subscribe_template_singbox' => $this->formatTemplateContent(
                    subscribe_template('singbox') ?? '',
                    'json'
                ),
                'subscribe_template_clash' => subscribe_template('clash') ?? '',
                'subscribe_template_clashmeta' => subscribe_template('clashmeta') ?? '',
                'subscribe_template_stash' => subscribe_template('stash') ?? '',
                'subscribe_template_surge' => subscribe_template('surge') ?? '',
                'subscribe_template_surfboard' => subscribe_template('surfboard') ?? ''
            ]
        ];
    }

    public function save(ConfigSave $request)
    {
        $data = $request->validated();

        // SB-SUB-INTERVAL v1.0: capture the effective interval before the
        // save so the change can be audited with old/new values. Invalid
        // values never reach this point (ConfigSave validation rejects
        // them and the running value stays untouched).
        $intervalOldValue = null;
        if (array_key_exists(SubscribeUpdateIntervalService::SETTING_KEY, $data)) {
            $intervalOldValue = app(SubscribeUpdateIntervalService::class)->hours();
        }


        // FIX2-P1 (P2-1): an empty value or the fetch() fingerprint
        // placeholder for a secret key means "unchanged" - it must
        // never overwrite the stored secret.
        foreach (self::SECRET_CONFIG_KEYS as $secretKey) {
            if (!array_key_exists($secretKey, $data)) {
                continue;
            }
            $value = $data[$secretKey];
            if ($value === null
                || (is_string($value) && trim($value) === '')
                || $this->isSecretFingerprintPlaceholder($secretKey, $value)) {
                unset($data[$secretKey]);
            }
        }

        $templateKeys = [
            'subscribe_template_singbox' => 'singbox',
            'subscribe_template_clash' => 'clash',
            'subscribe_template_clashmeta' => 'clashmeta',
            'subscribe_template_stash' => 'stash',
            'subscribe_template_surge' => 'surge',
            'subscribe_template_surfboard' => 'surfboard',
        ];

        // F-P-05-17: pre-save snapshot for the audit insert below
        // (taken after secret-placeholder filtering, before any write).
        $auditOldValues = [];
        foreach ($data as $auditKey => $auditValue) {
            $auditOldValues[$auditKey] = admin_setting($auditKey);
        }

        foreach ($data as $k => $v) {
            if (isset($templateKeys[$k])) {
                SubscribeTemplate::setContent($templateKeys[$k], $v);
                continue;
            }
            if ($k == 'frontend_theme') {
                $themeService = app(ThemeService::class);
                $themeService->switch($v);
            }
            admin_setting([$k => $v]);
        }

        // F-P-05-17: one audit row per save() covering every changed
        // key with old/new values; secret-bearing keys are fingerprinted.
        try {
            $changes = [];
            foreach ($data as $auditKey => $auditValue) {
                $old = $auditOldValues[$auditKey] ?? null;
                if ($old === $auditValue) {
                    continue;
                }
                if (in_array($auditKey, self::SECRET_CONFIG_KEYS, true)) {
                    $changes[$auditKey] = [
                        'old_fingerprint' => is_string($old) && $old !== '' ? substr(hash('sha256', $old), 0, 8) : null,
                        'new_fingerprint' => is_string($auditValue) && $auditValue !== '' ? substr(hash('sha256', (string) $auditValue), 0, 8) : null,
                    ];
                } else {
                    $changes[$auditKey] = ['old_value' => $old, 'new_value' => $auditValue];
                }
            }
            if ($changes !== []) {
                AdminAuditLog::insert([
                    'admin_id' => $request->user()?->id,
                    'action' => 'config.save',
                    'method' => $request->method(),
                    'uri' => app(RequestLog::class)->sanitizeUri($request->getRequestUri()),
                    'request_data' => json_encode(['changes' => $changes], JSON_UNESCAPED_UNICODE),
                    'ip' => $request->getClientIp(),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('Config save audit write failed', ['exception_type' => $e::class]);
        }

        if ($intervalOldValue !== null) {
            try {
                AdminAuditLog::insert([
                    'admin_id' => $request->user()?->id,
                    'action' => 'config.subscribe_update_interval',
                    'method' => $request->method(),
                    'uri' => app(RequestLog::class)->sanitizeUri($request->getRequestUri()),
                    'request_data' => json_encode([
                        'key' => SubscribeUpdateIntervalService::SETTING_KEY,
                        'old_value' => $intervalOldValue,
                        'new_value' => (int) $data[SubscribeUpdateIntervalService::SETTING_KEY],
                        'result' => 'applied',
                    ], JSON_UNESCAPED_UNICODE),
                    'ip' => $request->getClientIp(),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            } catch (\Throwable $e) {
                \Log::warning('Subscribe interval audit write failed', ['exception_type' => $e::class]);
            }
        }

        return $this->success(true);
    }

    /**
     * 格式化模板内容
     * 
     * @param mixed $content 模板内容
     * @param string $format 输出格式 (json|string)
     * @return string 格式化后的内容
     */
    private function formatTemplateContent(mixed $content, string $format = 'string'): string
    {
        return match ($format) {
            'json' => match (true) {
                    is_array($content) => json_encode(
                        value: $content,
                        flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),

                    is_string($content) && str($content)->isJson() => rescue(
                        callback: fn() => json_encode(
                            value: json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR),
                            flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        ),
                        rescue: $content,
                        report: false
                    ),

                    default => str($content)->toString()
                },

            default => str($content)->toString()
        };
    }

    private function getTelegramWebhookBaseUrl(): ?string
    {
        $customUrl = trim((string) admin_setting('telegram_webhook_url', ''));
        if ($customUrl !== '') {
            return rtrim($customUrl, '/');
        }

        $appUrl = trim((string) admin_setting('app_url', ''));
        if ($appUrl !== '') {
            return rtrim($appUrl, '/');
        }

        return null;
    }

    private function resolveTelegramWebhookUrl(): ?string
    {
        $baseUrl = $this->getTelegramWebhookBaseUrl();
        if (!$baseUrl) {
            return null;
        }

        if (str_contains($baseUrl, '/api/v1/guest/telegram/webhook')) {
            return $baseUrl;
        }

        return $baseUrl . '/api/v1/guest/telegram/webhook';
    }
}
