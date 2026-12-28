<?php

namespace App\Http\Requests\Admin;

use App\Rules\SingBoxTemplate;
use Illuminate\Foundation\Http\FormRequest;

class ConfigSave extends FormRequest
{
    const RULES = [
        // invite & commission
        'invite_force' => '',
        'invite_commission' => 'integer|nullable|min:0|max:100',
        'invite_gen_limit' => 'integer|nullable',
        'invite_never_expire' => '',
        'commission_first_time_enable' => '',
        'commission_auto_check_enable' => '',
        'commission_withdraw_limit' => 'nullable|numeric',
        'commission_withdraw_method' => 'nullable|array',
        'withdraw_close_enable' => '',
        'commission_distribution_enable' => '',
        'commission_distribution_l1' => 'nullable|numeric|min:0|max:100',
        'commission_distribution_l2' => 'nullable|numeric|min:0|max:100',
        'commission_distribution_l3' => 'nullable|numeric|min:0|max:100',
        // site
        'logo' => 'nullable|url',
        'force_https' => '',
        'stop_register' => '',
        'app_name' => '',
        'app_description' => '',
        'app_url' => 'nullable|url',
        'subscribe_url' => 'nullable|url',
        'try_out_enable' => '',
        'try_out_plan_id' => 'integer',
        'try_out_hour' => 'numeric',
        'tos_url' => 'nullable|url',
        'currency' => '',
        'currency_symbol' => '',
        'ticket_must_wait_reply' => '',
        // subscribe
        'plan_change_enable' => '',
        'reset_traffic_method' => 'in:0,1,2,3,4',
        'surplus_enable' => '',
        'new_order_event_id' => '',
        'renew_order_event_id' => '',
        'change_order_event_id' => '',
        'show_info_to_server_enable' => '',
        'show_protocol_to_server_enable' => '',
        'subscribe_path' => '',
        'subscribe_update_interval_hours' => 'integer|min:1|max:72',
        // server
        'server_token' => 'nullable|min:16',
        'server_pull_interval' => 'integer',
        'server_push_interval' => 'integer',
        'device_limit_mode' => 'integer',
        'server_ws_enable' => 'boolean',
        'server_ws_url' => 'nullable|url',
        // frontend
        'frontend_theme' => '',
        'frontend_theme_sidebar' => 'nullable|in:dark,light',
        'frontend_theme_header' => 'nullable|in:dark,light',
        'frontend_theme_color' => 'nullable|in:default,darkblue,black,green',
        'frontend_background_url' => 'nullable|url',
        // email
        'email_host' => 'nullable|string|max:255',
        'email_port' => 'nullable|integer|min:1|max:65535',
        'email_username' => 'nullable|string|max:255',
        'email_password' => 'nullable|string|max:255',
        'email_encryption' => 'nullable|string|max:32',
        'email_from_address' => 'nullable|email|max:255',
        'remind_mail_enable' => '',
        // telegram
        'telegram_bot_enable' => '',
        'telegram_bot_token' => 'nullable|string|max:255',
        'telegram_webhook_url' => 'nullable|url',
        'telegram_discuss_id' => '',
        'telegram_channel_id' => '',
        'telegram_discuss_link' => 'nullable|url',
        // support bridge
        'support_bridge_bot_token' => 'nullable|string|max:255',
        'support_bridge_chat_id' => 'nullable|integer',
        // app
        'windows_version' => 'nullable|string|max:64',
        'windows_download_url' => 'nullable|url|max:2048',
        'macos_version' => 'nullable|string|max:64',
        'macos_download_url' => 'nullable|url|max:2048',
        'android_version' => 'nullable|string|max:64',
        'android_download_url' => 'nullable|url|max:2048',
        // safe
        'email_whitelist_enable' => 'boolean',
        'email_whitelist_suffix' => 'nullable|array',
        'email_gmail_limit_enable' => 'boolean',
        'captcha_enable' => 'boolean',
        'captcha_type' => 'in:recaptcha,turnstile,recaptcha-v3,local',
        'recaptcha_enable' => 'boolean',
        'recaptcha_key' => 'nullable|string|max:255',
        'recaptcha_site_key' => 'nullable|string|max:255',
        'recaptcha_v3_secret_key' => 'nullable|string|max:255',
        'recaptcha_v3_site_key' => 'nullable|string|max:255',
        'recaptcha_v3_score_threshold' => 'numeric|min:0|max:1',
        'turnstile_secret_key' => 'nullable|string|max:255',
        'turnstile_site_key' => 'nullable|string|max:255',
        'email_verify' => 'bool',
        'safe_mode_enable' => 'boolean',
        'register_limit_by_ip_enable' => 'boolean',
        'register_limit_count' => 'integer',
        'register_limit_expire' => 'integer',
        'secure_path' => 'min:8|regex:/^[\w-]*$/',
        'password_limit_enable' => 'boolean',
        'password_limit_count' => 'integer',
        'password_limit_expire' => 'integer',
        'default_remind_expire' => 'boolean',
        'default_remind_traffic' => 'boolean',
        'subscribe_template_singbox' => 'nullable',
        'subscribe_template_clash' => 'nullable',
        'subscribe_template_clashmeta' => 'nullable',
        'subscribe_template_stash' => 'nullable',
        'subscribe_template_surge' => 'nullable',
        'subscribe_template_surfboard' => 'nullable'
    ];
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return array_replace(self::RULES, [
            'subscribe_template_singbox' => ['nullable', new SingBoxTemplate()],
        ]);
    }

    /**
     * F-P-10-28: the three distribution tiers are percentages of one
     * commission — individually bounded (0..100 above) and their sum
     * must not exceed 100.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $sum = 0.0;
            $seen = false;
            foreach (['commission_distribution_l1', 'commission_distribution_l2', 'commission_distribution_l3'] as $field) {
                $value = $this->input($field);
                if ($value !== null && $value !== '' && is_numeric($value)) {
                    $sum += (float) $value;
                    $seen = true;
                }
            }
            if ($seen && $sum > 100.0) {
                $validator->errors()->add('commission_distribution_l1', '三级分销比例合计不能超过100%');
            }
        });
    }

    public function messages()
    {
        // illiteracy prompt
        return [
            'app_url.url' => '站点URL格式不正确，必须携带http(s)://',
            'subscribe_url.url' => '订阅URL格式不正确，必须携带http(s)://',
            'server_token.min' => '通讯密钥长度必须大于16位',
            'tos_url.url' => '服务条款URL格式不正确，必须携带http(s)://',
            'telegram_webhook_url.url' => 'Telegram Webhook地址格式不正确，必须携带http(s)://',
            'telegram_discuss_link.url' => 'Telegram群组地址必须为URL格式，必须携带http(s)://',
            'logo.url' => 'LOGO URL格式不正确，必须携带https(s)://',
            'secure_path.min' => '后台路径长度最小为8位',
            'secure_path.regex' => '后台路径只能为字母或数字',
            'captcha_type.in' => '人机验证类型只能选择 recaptcha、turnstile、recaptcha-v3 或 local',
            'subscribe_update_interval_hours.integer' => '订阅自动更新间隔必须为整数（小时）',
            'subscribe_update_interval_hours.min' => '订阅自动更新间隔不能小于1小时',
            'subscribe_update_interval_hours.max' => '订阅自动更新间隔不能大于72小时',
            'recaptcha_v3_score_threshold.numeric' => 'reCAPTCHA v3 分数阈值必须为数字',
            'recaptcha_v3_score_threshold.min' => 'reCAPTCHA v3 分数阈值不能小于0',
            'recaptcha_v3_score_threshold.max' => 'reCAPTCHA v3 分数阈值不能大于1'
        ];
    }
}
