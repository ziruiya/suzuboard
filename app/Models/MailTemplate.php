<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailTemplate extends Model
{
    protected $table = 'v2_mail_templates';
    // F-P-13-18 checked and rejected: v2_mail_templates was created
    // with standard datetime timestamps() columns (migration
    // 2026_04_20_000001), NOT the integer unix columns of the older
    // v2_* tables, so the default date format is correct here and a
    // $dateFormat of 'U' would corrupt reads/writes.

    protected $fillable = ['name', 'subject', 'content'];

    // F-P-25-07: any model-level write/delete invalidates the send-path
    // template cache (MailService caches lookups, including the 'none'
    // sentinel, for 3600s). The admin controller already forgets on its
    // own paths; this hook covers every other mutation path as well.
    protected static function booted(): void
    {
        $forget = static function (MailTemplate $template): void {
            \Illuminate\Support\Facades\Cache::forget("mail_template:{$template->name}");
        };
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Template definitions: required/optional vars and default content.
     */
    public const TEMPLATES = [
        'verify' => [
            'label' => '邮箱验证码',
            'required_vars' => ['code'],
            'optional_vars' => ['name', 'url', 'expires_text', 'expires_text_en', 'ttl_minutes'],
        ],
        'resetSubscription' => [
            'label' => '订阅重置通知',
            'required_vars' => ['content'],
            'optional_vars' => ['name', 'url', 'content_en', 'variant', 'grace_days'],
        ],
        'machine' => [
            'label' => '独享整机履约通知',
            'required_vars' => ['content'],
            'optional_vars' => ['name', 'url', 'content_en', 'region_name', 'status'],
        ],
        'notify' => [
            'label' => '站点通知',
            'required_vars' => ['content'],
            'optional_vars' => ['name', 'url'],
        ],
        'remindExpire' => [
            'label' => '到期提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url', 'expired_at'],
        ],
        'remindTraffic' => [
            'label' => '流量提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url', 'used', 'total', 'percent'],
        ],
        'mailLogin' => [
            'label' => '邮件登录',
            'required_vars' => ['link'],
            'optional_vars' => ['name', 'url', 'expires_text', 'expires_text_en', 'ttl_minutes'],
        ],
    ];

    /**
     * Get template metadata (vars, label) for a given template name.
     */
    public static function getMeta(string $name): ?array
    {
        return self::TEMPLATES[$name] ?? null;
    }

    /**
     * Get all template names.
     */
    public static function getNames(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /**
     * Validate that required placeholders are present in the content.
     */
    public static function validateContent(string $name, string $content): array
    {
        $meta = self::getMeta($name);
        if (!$meta) {
            return ["Unknown template: {$name}"];
        }

        $errors = [];
        foreach ($meta['required_vars'] as $var) {
            if (strpos($content, '{{' . $var . '}}') === false) {
                $errors[] = "缺少必要占位符: {{{$var}}}";
            }
        }
        return $errors;
    }
}
