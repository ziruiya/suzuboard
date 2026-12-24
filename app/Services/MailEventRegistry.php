<?php

namespace App\Services;

/**
 * F2-E / M-1: single registry for every outbound mail event.
 *
 * Call sites pass an event_key plus business variables; subjects and
 * fixed body copy live here (and in the Blade templates), never as
 * literals at call sites. Subjects are bilingual single-line pairs:
 * "{app_name} {zh} / {en}". The registry is the completeness source
 * guarded by Tests\Feature\Mail\MailEventRegistryTest.
 */
class MailEventRegistry
{
    public const EVENTS = [
        'email_verify' => [
            'template' => 'verify',
            'category' => 'transactional',
            'subject_zh' => '邮箱验证码',
            'subject_en' => 'Email Verification Code',
            'vars' => ['name', 'code', 'url', 'expires_text', 'expires_text_en', 'ttl_minutes'],
        ],
        'mail_login' => [
            'template' => 'mailLogin',
            'category' => 'transactional',
            'subject_zh' => '登录链接',
            'subject_en' => 'Login Link',
            'vars' => ['name', 'link', 'url', 'expires_text', 'expires_text_en', 'ttl_minutes'],
        ],
        'subscription_reset_admin' => [
            'template' => 'resetSubscription',
            'category' => 'transactional',
            'subject_zh' => '订阅链接已重置',
            'subject_en' => 'Subscription Link Reset',
            'vars' => ['name', 'url', 'variant', 'content', 'content_en'],
            'content_zh' => '您的订阅链接已由管理员重置，旧链接已立即失效。请登录网站，在订阅页面复制最新链接，并把各设备上保存的订阅地址换成新地址。',
            'content_en' => 'Your subscription link was reset by an administrator and the old link is no longer valid. Please sign in, copy the latest link from the subscription page, and update the subscription address saved on each of your devices.',
        ],
        'subscription_reset_security' => [
            'template' => 'resetSubscription',
            'category' => 'transactional',
            'subject_zh' => '订阅链接已重置',
            'subject_en' => 'Subscription Link Reset',
            'vars' => ['name', 'url', 'variant', 'content', 'content_en'],
            'content_zh' => '您的订阅链接已完成安全重置，旧链接已立即失效。请登录网站，在订阅页面复制最新链接，并把各设备上保存的订阅地址换成新地址。',
            'content_en' => 'Your subscription link has been securely reset and the old link is no longer valid. Please sign in, copy the latest link from the subscription page, and update the subscription address saved on each of your devices.',
        ],
        'subscription_reset_grace' => [
            'template' => 'resetSubscription',
            'category' => 'transactional',
            'subject_zh' => '订阅链接已重置',
            'subject_en' => 'Subscription Link Reset',
            'vars' => ['name', 'url', 'variant', 'content', 'content_en', 'grace_days'],
            'content_zh' => '您的订阅链接已完成平滑迁移：新链接已经生效，旧链接将在 {grace_days} 天内继续有效，期间仍可获取最新连接配置。请在 {grace_days} 天内把各设备上保存的订阅地址换成新地址（只刷新旧地址不够）。如果旧链接已经泄露，请立即改用「安全重置」。',
            'content_en' => 'Your subscription link has been migrated smoothly: the new link is already active, and the old link will keep working for {grace_days} days, during which it still receives the latest configuration. Please update the subscription address saved on each of your devices within {grace_days} days (refreshing the old address is not enough). If the old link has been leaked, use Secure Reset immediately.',
        ],
        'remind_expire' => [
            'template' => 'remindExpire',
            'category' => 'notice',
            'subject_zh' => '服务即将到期',
            'subject_en' => 'Service Expiring Soon',
            'vars' => ['name', 'url', 'expired_at'],
        ],
        'remind_traffic' => [
            'template' => 'remindTraffic',
            'category' => 'notice',
            'subject_zh' => '流量使用提醒',
            'subject_en' => 'Traffic Usage Alert',
            'vars' => ['name', 'url', 'used', 'total', 'percent'],
        ],
        'guest_support_reply' => [
            'template' => 'notify',
            'category' => 'notice',
            'subject_zh' => '客服回复通知',
            'subject_en' => 'Support Reply Notification',
            'vars' => ['name', 'url'],
            'content_zh' => '客服已回复您的留言。如需查看回复，请回到网站，打开客服浮窗并完成邮箱验证。',
            'content_en' => 'Support has replied to your message. To read the reply, please return to the website, open the support widget and verify your email.',
        ],
        'machine_overdue_3h' => [
            'template' => 'machine',
            'category' => 'notice',
            'subject_zh' => '您的独享整机部署进度说明',
            'subject_en' => 'Dedicated Machine Deployment Progress',
            'vars' => ['name', 'url', 'region_name', 'status', 'content', 'content_en'],
            'content_zh' => "您购买的「业务套餐-独享整机」正在部署中。\n所选地区：{region_name}。目前已超过原定的 3 小时交付目标，仍在处理中，给您带来不便十分抱歉。\n本套餐合同交付期限为付款确认后 72 小时内，本次为提前进度说明。\n您可以选择：\n1）继续等待原地区部署：我们会继续为您采购部署，最长再等待 24 小时，期间每 6 小时向您同步一次进度；\n2）免费改选其他地区：可改选当前可供应的其他地区，费用不变。\n请登录网站，在首页「我的订阅」中作出选择；如未选择，我们会继续按原地区推进并同步进度。",
            'content_en' => "Your Business Plan - Dedicated Machine is being deployed.\nSelected region: {region_name}. It has passed the original 3-hour delivery target and is still being processed. We apologize for the inconvenience.\nThe contractual delivery deadline for this plan is within 72 hours after payment confirmation; this notice is an early progress update.\nYou may choose:\n1) Keep waiting for the original region: we will continue procurement and deployment, for up to another 24 hours, with progress updates every 6 hours;\n2) Switch to another region free of charge: you may switch to another region currently in supply at no extra cost.\nPlease sign in and make your choice under \"My Subscriptions\" on the homepage; if you do not choose, we will continue with the original region and keep you updated.",
        ],
        'machine_overdue_72h' => [
            'template' => 'machine',
            'category' => 'notice',
            'subject_zh' => '您的独享整机交付进度说明',
            'subject_en' => 'Dedicated Machine Delivery Progress',
            'vars' => ['name', 'url', 'region_name', 'status', 'content', 'content_en'],
            'content_zh' => "您购买的「业务套餐-独享整机」已超过付款确认后 72 小时的合同交付期限，我们未能按期完成交付，谨向您致歉。\n您可以选择：\n1）继续等待原地区部署；\n2）免费改选其他当前可供应地区。\n本站全部套餐一经购买不设退款，本套餐同样适用；不设退款不影响我们继续完成交付的责任。\n在交付完成前，我们会每 6 小时向您同步一次进度。\n请登录网站，在首页「我的订阅」中作出选择。",
            'content_en' => "Your Business Plan - Dedicated Machine has passed the contractual delivery deadline of 72 hours after payment confirmation, and we were unable to deliver on time. We sincerely apologize.\nYou may choose:\n1) Keep waiting for deployment in the original region;\n2) Switch free of charge to another region currently in supply.\nAll plans on this site are non-refundable once purchased, and this plan is no exception; the no-refund policy does not affect our obligation to complete delivery.\nUntil delivery is complete, we will send you a progress update every 6 hours.\nPlease sign in and make your choice under \"My Subscriptions\" on the homepage.",
        ],
        'machine_progress' => [
            'template' => 'machine',
            'category' => 'notice',
            'subject_zh' => '您的独享整机部署进度更新',
            'subject_en' => 'Dedicated Machine Deployment Update',
            'vars' => ['name', 'url', 'region_name', 'status', 'content', 'content_en'],
            'content_zh' => "您的「业务套餐-独享整机」（地区：{region_name}）部署进度更新：当前状态为「{status}」，我们仍在继续处理。\n如需改选其他可供应地区，可在首页「我的订阅」中操作。",
            'content_en' => "Deployment update for your Business Plan - Dedicated Machine (region: {region_name}): the current status is \"{status}\", and we are still working on it.\nIf you would like to switch to another region in supply, you can do so under \"My Subscriptions\" on the homepage.",
        ],
        'machine_delivered' => [
            'template' => 'machine',
            'category' => 'notice',
            'subject_zh' => '您的独享整机已交付',
            'subject_en' => 'Your Dedicated Machine Has Been Delivered',
            'vars' => ['name', 'url', 'region_name', 'status', 'content', 'content_en'],
            'content_zh' => "您的「业务套餐-独享整机」已交付完成。\n部署地区：{region_name}，专属 VPS 已上线，3 条专属线路与全部授权 VIP 线路均已开通。\n请在客户端更新订阅后使用。如需更换端口，可在首页「我的订阅」中使用「更换端口」（每 2 小时可更换一次）。",
            'content_en' => "Your Business Plan - Dedicated Machine has been delivered.\nDeployment region: {region_name}. Your dedicated VPS is online, and the 3 dedicated lines and all authorised VIP lines have been activated.\nPlease update your subscription in the client before use. To change the port, use \"Change Port\" under \"My Subscriptions\" on the homepage (available once every 2 hours).",
        ],
        'admin_mass' => [
            'template' => 'notify',
            'category' => 'admin',
            'subject_mode' => 'caller',
            'vars' => ['name', 'url', 'content', 'vars'],
            // Admin mass-mail placeholder set (mirrors Admin\UserController::sendMail).
            'mass_vars' => ['app.name', 'app.url', 'now', 'user.id', 'user.email', 'user.uuid', 'user.plan_name', 'user.expired_at', 'user.transfer_enable', 'user.transfer_used', 'user.transfer_left'],
        ],
        'admin_test' => [
            'template' => 'notify',
            'category' => 'admin',
            'subject_zh' => '测试邮件',
            'subject_en' => 'Test Email',
            'vars' => ['name', 'url', 'content'],
        ],
    ];

    public static function get(string $eventKey): ?array
    {
        return self::EVENTS[$eventKey] ?? null;
    }

    public static function templateFor(string $eventKey): ?string
    {
        return self::EVENTS[$eventKey]['template'] ?? null;
    }

    /** Bilingual single-line subject: "{app} {zh} / {en}". */
    public static function subjectFor(string $eventKey, ?string $appName = null): string
    {
        $event = self::get($eventKey);
        if (!$event || ($event['subject_mode'] ?? null) === 'caller') {
            return '';
        }
        $appName ??= admin_setting('app_name', 'Suzu');
        return $appName . ' ' . $event['subject_zh'] . ' / ' . $event['subject_en'];
    }

    /** Render a registered fixed body copy with {var} placeholders. */
    public static function contentFor(string $eventKey, string $lang, array $vars = []): ?string
    {
        $event = self::get($eventKey);
        if (!$event) {
            return null;
        }
        $text = $event['content_' . $lang] ?? null;
        if ($text === null) {
            return null;
        }
        // F-P-25-01: single-pass replacement (strtr never rescans text it
        // has inserted), so a business value that itself contains a later
        // variable's {key} literal is rendered verbatim, not substituted
        // a second time; the result no longer depends on $vars order.
        $map = [];
        foreach ($vars as $key => $value) {
            $map['{' . $key . '}'] = (string) $value;
        }
        return strtr($text, $map);
    }
}
