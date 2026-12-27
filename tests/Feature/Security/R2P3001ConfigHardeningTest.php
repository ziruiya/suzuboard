<?php

namespace Tests\Feature\Security;

use App\Services\ApiContractRegistry;
use App\Utils\Dict;
use Tests\TestCase;

/**
 * R2-P3-001 (wave3 singles C-01): config hardening / fingerprint batch.
 * Each test pins one finding's post-fix contract value-for-value.
 */
class R2P3001ConfigHardeningTest extends TestCase
{
    private function source(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }

    public function test_f_c_01_01_key_content_is_conditional_not_a_plain_response_field(): void
    {
        $registry = app(ApiContractRegistry::class);
        foreach (['uniproxy.config', 'uniproxy.v2.config'] as $name) {
            $entry = $registry->find($name);
            $this->assertNotNull($entry, $name);
            $this->assertNotContains('cert_config.key_content', $entry['response_fields'], $name);
            $conditional = collect($entry['conditional_fields'] ?? []);
            $match = $conditional->firstWhere('field', 'cert_config.key_content');
            $this->assertNotNull($match, $name);
            $this->assertStringContainsString('node-bound', $match['condition']);
        }
        $this->assertSame([], $registry->validate());
    }

    public function test_f_c_01_03_app_defaults_come_from_env_with_legacy_fallbacks(): void
    {
        // Semantic preservation: with no env set, values equal the old defaults.
        $this->assertSame('Asia/Shanghai', config('app.timezone'));
        $this->assertSame('zh-CN', config('app.locale'));
        $this->assertSame('zh-CN', config('app.fallback_locale'));
        $this->assertSame('zh-CN', config('app.faker_locale'));
        $src = $this->source('config/app.php');
        $this->assertStringContainsString("env('APP_TIMEZONE'", $src);
        $this->assertStringContainsString("env('APP_LOCALE'", $src);
        $this->assertStringContainsString("env('APP_FALLBACK_LOCALE'", $src);
        $this->assertStringContainsString("env('APP_FAKER_LOCALE'", $src);
    }

    public function test_f_c_01_04_patrol_user_id_is_not_hardcoded(): void
    {
        $this->assertNull(config('autoheal.patrol_user_id'));
        $src = $this->source('config/autoheal.php');
        $this->assertStringContainsString("env('AUTOHEAL_PATROL_USER_ID')", $src);
        $this->assertDoesNotMatchRegularExpression("/'patrol_user_id'\s*=>\s*\d+/", $src);
    }

    public function test_f_c_01_06_cors_has_no_wildcards(): void
    {
        $this->assertSame([], config('cors.allowed_origins'));
        $this->assertNotContains('*', config('cors.allowed_methods'));
        $this->assertNotContains('*', config('cors.allowed_headers'));
        $this->assertSame(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], config('cors.allowed_methods'));
        $this->assertFalse(config('cors.supports_credentials'));
        $this->assertStringNotContainsString("'*'", $this->source('config/cors.php'));
    }

    public function test_f_c_01_07_debugbar_is_off_by_default_and_sensitive_collectors_stay_off(): void
    {
        $this->assertFalse(config('debugbar.enabled'));
        $this->assertFalse(config('debugbar.collectors.phpinfo'));
        $this->assertFalse(config('debugbar.collectors.session'));
        $this->assertFalse(config('debugbar.options.db.with_params'));
    }

    public function test_f_c_01_08_dict_defaults_preserved_and_env_overridable(): void
    {
        $this->assertSame(
            ['gmail.com', 'qq.com', '163.com', 'yahoo.com', 'sina.com', '126.com', 'outlook.com', 'yeah.net', 'foxmail.com'],
            Dict::emailWhitelistSuffixDefault()
        );
        $this->assertSame(['支付宝', 'USDT', 'Paypal'], Dict::withdrawMethodWhitelistDefault());
        $src = $this->source('config/dict.php');
        $this->assertStringContainsString('DICT_EMAIL_WHITELIST_SUFFIXES', $src);
        $this->assertStringContainsString('DICT_WITHDRAW_METHODS', $src);
    }

    public function test_f_c_01_11_and_12_horizon_dead_import_removed_and_local_supervisor_renamed(): void
    {
        $src = $this->source('config/horizon.php');
        $this->assertStringNotContainsString('Linfo', $src);
        $this->assertStringNotContainsString("'Xboard'", $src);
        $local = config('horizon.environments.local');
        $this->assertSame(['supervisor-local'], array_keys($local));
        $this->assertContains('order_handle', $local['supervisor-local']['queue']);
        // Production supervisors were already renamed in an earlier batch; unchanged.
        $this->assertSame(['data-pipeline', 'business', 'notification'], array_keys(config('horizon.environments.production')));
    }

    public function test_f_c_01_13_mail_uses_modern_mailers_structure_in_sync_with_legacy_keys(): void
    {
        $this->assertSame('array', config('mail.default')); // phpunit.xml: MAIL_MAILER=array
        $this->assertSame(config('mail.default'), config('mail.driver'));
        $this->assertSame('smtp', config('mail.mailers.smtp.transport'));
        $this->assertSame(config('mail.host'), config('mail.mailers.smtp.host'));
        $this->assertSame((int) config('mail.port'), config('mail.mailers.smtp.port'));
        $this->assertSame(config('mail.encryption'), config('mail.mailers.smtp.encryption'));
        $this->assertSame('array', config('mail.mailers.array.transport'));
        $this->assertSame('log', config('mail.mailers.log.transport'));
        $this->assertStringContainsString('mail.mailers.smtp.host', $this->source('app/Services/MailService.php'));
    }

    public function test_f_c_01_14_payment_secrets_comment_no_longer_describes_the_secret_store(): void
    {
        $src = $this->source('config/payment-secrets.php');
        $this->assertStringNotContainsString('M14', $src);
        $this->assertStringNotContainsString('merchant key lives', $src);
        $this->assertStringNotContainsString('user-authorized', $src);
        // Compatibility: stored payment configuration resolves this reference
        // name, so the mapping itself is preserved value-for-value. The
        // reference was renamed by the F-C-01-14 coordinated data + host-file
        // migration (deployment window step 8): the mapping now resolves
        // value-for-value under the new name, and the merchant-identifying
        // former name and path no longer appear in this file.
        $this->assertSame('payments/ref_01.json', config('payment-secrets.ext_pay_ref_01'));
        $this->assertNull(config('payment-secrets.cilipay_pid1002'));
        $this->assertStringNotContainsString('cilipay_pid1002', $src);
        $this->assertStringNotContainsString('pid1002.json', $src);
    }
}
