<?php

namespace Tests\Feature\Mail;

use App\Services\MailEventRegistry;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * F2-E / M-1 guards: the event registry is complete (12 user-facing
 * events + 2 admin events), every event has bilingual subjects and an
 * existing Blade template, rendered snapshots carry the same-source
 * business numbers, and no mail surface carries the upstream brand.
 */
class MailEventRegistryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    public function test_registry_covers_all_events_with_bilingual_subjects_and_templates(): void
    {
        $events = MailEventRegistry::EVENTS;
        $userEvents = array_filter($events, fn ($e) => ($e['category'] ?? '') !== 'admin');
        $this->assertCount(12, $userEvents, 'expected the 12 user-facing events of the F2-E inventory');
        $this->assertArrayHasKey('admin_mass', $events);
        $this->assertArrayHasKey('admin_test', $events);
        $adminEvents = array_filter($events, fn ($e) => ($e['category'] ?? '') === 'admin');
        $this->assertCount(2, $adminEvents, 'expected exactly the 2 admin events of the F2-E inventory');

        foreach ($events as $key => $event) {
            $template = $event['template'] ?? null;
            $this->assertNotEmpty($template, "{$key} has no template");
            $this->assertFileExists(
                resource_path("views/mail/default/{$template}.blade.php"),
                "{$key} template {$template} is missing"
            );
            if (($event['subject_mode'] ?? null) !== 'caller') {
                $this->assertNotEmpty($event['subject_zh'] ?? null, "{$key} missing zh subject");
                $this->assertNotEmpty($event['subject_en'] ?? null, "{$key} missing en subject");
                $subject = MailEventRegistry::subjectFor($key, 'Suzu');
                $this->assertStringContainsString($event['subject_zh'], $subject);
                $this->assertStringContainsString($event['subject_en'], $subject);
            }
        }
    }

    public function test_all_event_subjects_are_pinned_literally(): void
    {
        // DB-06 golden: every non-caller event's composed subject is
        // pinned to a literal, so a wrong subject string in the registry
        // fails here (the loop test only checks the registry against
        // itself). Format: 'Suzu ' . subject_zh . ' / ' . subject_en.
        $expected = [
            'email_verify' => 'Suzu 邮箱验证码 / Email Verification Code',
            'mail_login' => 'Suzu 登录链接 / Login Link',
            'subscription_reset_admin' => 'Suzu 订阅链接已重置 / Subscription Link Reset',
            'subscription_reset_security' => 'Suzu 订阅链接已重置 / Subscription Link Reset',
            'subscription_reset_grace' => 'Suzu 订阅链接已重置 / Subscription Link Reset',
            'remind_expire' => 'Suzu 服务即将到期 / Service Expiring Soon',
            'remind_traffic' => 'Suzu 流量使用提醒 / Traffic Usage Alert',
            'guest_support_reply' => 'Suzu 客服回复通知 / Support Reply Notification',
            'machine_overdue_3h' => 'Suzu 您的独享整机部署进度说明 / Dedicated Machine Deployment Progress',
            'machine_overdue_72h' => 'Suzu 您的独享整机交付进度说明 / Dedicated Machine Delivery Progress',
            'machine_progress' => 'Suzu 您的独享整机部署进度更新 / Dedicated Machine Deployment Update',
            'machine_delivered' => 'Suzu 您的独享整机已交付 / Your Dedicated Machine Has Been Delivered',
            'admin_test' => 'Suzu 测试邮件 / Test Email',
        ];
        foreach ($expected as $key => $subject) {
            $this->assertSame($subject, MailEventRegistry::subjectFor($key, 'Suzu'), $key);
        }
    }

    public function test_contract_subjects(): void
    {
        $this->assertSame('Suzu 邮箱验证码 / Email Verification Code', MailEventRegistry::subjectFor('email_verify', 'Suzu'));
        $this->assertSame('Suzu 登录链接 / Login Link', MailEventRegistry::subjectFor('mail_login', 'Suzu'));
        $this->assertSame('Suzu 订阅链接已重置 / Subscription Link Reset', MailEventRegistry::subjectFor('subscription_reset_security', 'Suzu'));
        $this->assertSame('Suzu 服务即将到期 / Service Expiring Soon', MailEventRegistry::subjectFor('remind_expire', 'Suzu'));
        $this->assertSame('Suzu 流量使用提醒 / Traffic Usage Alert', MailEventRegistry::subjectFor('remind_traffic', 'Suzu'));
        $this->assertSame('Suzu 客服回复通知 / Support Reply Notification', MailEventRegistry::subjectFor('guest_support_reply', 'Suzu'));
    }

    public function test_rendered_snapshots_carry_business_values(): void
    {
        $verify = view('mail.default.verify', [
            'name' => 'Suzu', 'code' => '654321', 'url' => 'https://example.com',
            'expires_text' => '5 分钟 / 5 minutes',
        ])->render();
        $this->assertStringContainsString('654321', $verify);
        $this->assertStringContainsString('5 分钟', $verify);
        $this->assertStringContainsString('Email Verification Code', $verify);

        $login = view('mail.default.mailLogin', [
            'name' => 'Suzu', 'link' => 'https://example.com/#/login?verify=abc', 'url' => 'https://example.com',
            'expires_text' => '5 分钟 / 5 minutes',
        ])->render();
        $this->assertStringContainsString('仅可使用一次', $login);
        $this->assertStringContainsString('https://example.com/#/login?verify=abc', $login);

        $traffic = view('mail.default.remindTraffic', [
            'name' => 'Suzu', 'url' => 'https://example.com',
            'used' => '160 GB', 'total' => '200 GB', 'percent' => 80,
        ])->render();
        $this->assertStringContainsString('80%', $traffic);
        $this->assertStringContainsString('160 GB', $traffic);
        $this->assertStringContainsString('200 GB', $traffic);
        $this->assertStringNotContainsString('本月', $traffic);

        $expire = view('mail.default.remindExpire', [
            'name' => 'Suzu', 'url' => 'https://example.com', 'expired_at' => '2026-12-20 10:00',
        ])->render();
        $this->assertStringContainsString('2026-12-20 10:00', $expire);

        $doorbell = view('mail.default.notify', [
            'name' => 'Suzu', 'url' => 'https://example.com',
            'content' => MailEventRegistry::contentFor('guest_support_reply', 'zh'),
            'content_en' => MailEventRegistry::contentFor('guest_support_reply', 'en'),
        ])->render();
        $this->assertStringContainsString('客服已回复您的留言', $doorbell);
        $this->assertStringContainsString('Support has replied to your message', $doorbell);
    }

    public function test_reset_subscription_variants_and_r13(): void
    {
        foreach (['subscription_reset_admin' => 'admin_reset', 'subscription_reset_security' => 'security_reset', 'subscription_reset_grace' => 'grace_migration'] as $key => $variant) {
            $vars = ['grace_days' => 7];
            $html = view('mail.default.resetSubscription', [
                'name' => 'Suzu', 'url' => 'https://example.com', 'variant' => $variant,
                'content' => MailEventRegistry::contentFor($key, 'zh', $vars),
                'content_en' => MailEventRegistry::contentFor($key, 'en', $vars),
            ])->render();
            // R-13: no subscription link, token or credential material.
            $this->assertStringNotContainsString('/s/', $html);
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $html);
            if ($key === 'subscription_reset_grace') {
                $this->assertStringContainsString('7 天', $html);
            }
        }
    }

    public function test_machine_copy_keeps_contract_wording_and_structured_vars(): void
    {
        $vars = ['region_name' => '东京', 'status' => '部署中'];
        $zh = MailEventRegistry::contentFor('machine_overdue_72h', 'zh', $vars);
        $this->assertStringContainsString('72 小时', $zh);
        $this->assertStringContainsString('不设退款', $zh);
        $progress = MailEventRegistry::contentFor('machine_progress', 'zh', $vars);
        $this->assertStringContainsString('东京', $progress);
        $this->assertStringContainsString('部署中', $progress);
    }

    public function test_no_upstream_brand_on_mail_surfaces(): void
    {
        // F-TP-10-17: both upstream product names are banned, not only
        // 'xboard' — a 'v2board' remnant must fail this test too.
        foreach (['xboard', 'v2board'] as $brand) {
            foreach (glob(resource_path('views/mail/default/*.blade.php')) as $file) {
                $this->assertStringNotContainsString($brand, strtolower(file_get_contents($file)), $file);
            }
            $registry = file_get_contents(app_path('Services/MailEventRegistry.php'));
            $this->assertStringNotContainsString($brand, strtolower($registry));
        }
    }

    public function test_send_email_resolves_event_key_subject_and_template(): void
    {
        Mail::fake();
        $log = MailService::sendEmail([
            'email' => 'guest@example.com',
            'event_key' => 'guest_support_reply',
            'template_value' => ['name' => 'Suzu', 'url' => 'https://example.com'],
        ]);
        $this->assertSame(
            MailEventRegistry::subjectFor('guest_support_reply', admin_setting('app_name', 'Suzu')),
            $log['subject']
        );
        $this->assertSame('mail.default.notify', $log['template_name']);
        $this->assertNull($log['error']);
    }
}
