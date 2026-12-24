<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V1\Client\ClientController;
use ReflectionMethod;
use Tests\TestCase;

class R2P3046PanelP04Test extends TestCase
{
    private function src(string $rel): string
    {
        return file_get_contents(base_path('app/Http/Controllers/V1/' . $rel));
    }

    public function test_01_client_uses_imported_guard(): void
    {
        $s = $this->src('Client/ClientController.php');
        $this->assertStringContainsString('use App\Services\Shard\ShardDeliveryGuard;', $s);
        $this->assertStringNotContainsString('\App\Services\Shard\ShardDeliveryGuard', $s);
    }

    public function test_03_filter_keywords_per_keyword_cap(): void
    {
        $m = new ReflectionMethod(ClientController::class, 'parseFilterKeywords');
        $m->setAccessible(true);
        $c = new ClientController();
        // multi-keyword string longer than 20 chars in total is kept
        $this->assertSame(['alpha', 'beta', 'gamma'], $m->invoke($c, 'alpha|beta|gamma'));
        // a single over-long keyword is dropped, others survive
        $this->assertSame(['ok'], $m->invoke($c, 'ok|' . str_repeat('x', 21)));
        $this->assertNull($m->invoke($c, str_repeat('x', 21)));
        $this->assertNull($m->invoke($c, null));
    }

    public function test_04_info_node_is_unconnectable_and_flagged(): void
    {
        $m = new ReflectionMethod(ClientController::class, 'infoNode');
        $m->setAccessible(true);
        $c = new ClientController();
        $node = $m->invoke($c, [['name' => 'real', 'host' => 'real.example', 'server_port' => 443, 'uuid' => 'abc']], '剩余流量：1GB');
        $this->assertSame('info.invalid', $node['host']);
        $this->assertSame(0, $node['server_port']);
        $this->assertSame('00000000-0000-0000-0000-000000000000', $node['uuid']);
        $this->assertTrue($node['subscribe_info']);
        $this->assertSame('剩余流量：1GB', $node['name']);
    }

    public function test_02_reject_count_excludes_types_excluded(): void
    {
        $s = $this->src('Client/ClientController.php');
        $this->assertStringContainsString('count($afterTypes) - count($serversFiltered)', $s);
        $this->assertStringContainsString("filterServers(\$servers, \$requestedTypes, null)", $s);
    }

    public function test_05_guest_config_suffix_always_array(): void
    {
        $s = $this->src('Guest/CommController.php');
        $this->assertStringContainsString(': [],', $s);
        $this->assertStringNotContainsString(": 0,\n            'is_captcha'", $s);
    }

    public function test_07_08_09_payment_return_hardening(): void
    {
        $s = $this->src('Guest/PaymentController.php');
        // F-P-04-07 is FROZEN: arrival-host fallback stays verbatim
        // per the pinned RETURN-HOSTFIX contract (see build note).
        $this->assertStringContainsString('F-P-04-07 FROZEN', $s);
        $this->assertStringContainsString('PAYMENT_RETURN_RATE_LIMIT', $s);
        $this->assertStringContainsString("'callback_no' => \$verify['callback_no'] ?? null", $s);
    }

    public function test_10_plan_controller_residue_removed(): void
    {
        $s = $this->src('Guest/PlanController.php');
        $this->assertStringNotContainsString('use Auth;', $s);
        $this->assertStringContainsString('public function fetch()', $s);
    }

    public function test_11_support_per_email_budget(): void
    {
        $s = $this->src('Guest/SupportController.php');
        $this->assertStringContainsString('GUEST_SUPPORT_EMAIL_RATE_LIMIT', $s);
        $this->assertSame(2, substr_count($s, 'withinEmailBudget($email)'));
    }

    public function test_12_13_14_15_telegram_hardening(): void
    {
        $s = $this->src('Guest/TelegramController.php');
        $this->assertStringContainsString('X-Telegram-Bot-Api-Secret-Token', $s);
        $this->assertStringNotContainsString('sendMessage($msg->chat_id, $e->getMessage())', $s);
        $this->assertStringContainsString("isset(\$message['chat']['id'], \$message['message_id'], \$message['chat']['type'])", $s);
        $this->assertStringContainsString("Cache::remember('telegram_bot_name', 3600", $s);
        // processBotName is inside the try block: try { ... processBotName ... HookManager before
        $tryPos = strpos($s, "try {\n            // F-P-04-15");
        $this->assertNotFalse($tryPos);
        $this->assertGreaterThan($tryPos, strpos($s, 'processBotName($msg);'));
    }

    public function test_16_17_auth_hardening(): void
    {
        $s = $this->src('Passport/AuthController.php');
        $this->assertStringContainsString('urlencode((string) $token)', $s);
        $this->assertStringContainsString("Concurrent submission, please retry", $s);
    }

    public function test_18_19_passport_comm(): void
    {
        $s = $this->src('Passport/CommController.php');
        $this->assertStringContainsString("->increment('pv')", $s);
        $this->assertStringContainsString('INVITE_PV_IP_RATE_LIMIT', $s);
        $this->assertStringContainsString('Helper::emailSuffixVerify($email,', $s);
        $this->assertStringNotContainsString('Helper::emailSuffixVerify($inputEmail,', $s);
    }

    public function test_20_26_29_memory_bounded_everywhere(): void
    {
        foreach (['Server/ShadowsocksTidalabController.php', 'Server/TrojanTidalabController.php', 'Server/UniProxyController.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringNotContainsString("ini_set('memory_limit', -1)", $s, $f);
            $this->assertStringContainsString("ini_set('memory_limit', '512M')", $s, $f);
        }
    }

    public function test_21_22_23_shadowsocks_guards(): void
    {
        $s = $this->src('Server/ShadowsocksTidalabController.php');
        $this->assertSame(2, substr_count($s, "\$server->type !== 'shadowsocks'"));
        $this->assertStringContainsString('if (!is_array($data))', $s);
        $this->assertStringNotContainsString('use App\Exceptions\ApiException;', $s);
        $this->assertStringNotContainsString('use App\Models\ServerShadowsocks;', $s);
    }

    public function test_24_25_27_28_trojan_hardening(): void
    {
        $s = $this->src('Server/TrojanTidalabController.php');
        $this->assertStringNotContainsString('www.taobao.com', $s);
        $this->assertStringNotContainsString('domain.com', $s);
        $this->assertStringNotContainsString('/root/.cert/', $s);
        $this->assertStringContainsString("data_get(\$protocolSettings, 'cert_path'", $s);
        $this->assertStringContainsString('if (!is_array($data))', $s);
        $this->assertStringNotContainsString('use App\Exceptions\ApiException;', $s);
        $this->assertStringNotContainsString('use App\Models\ServerTrojan;', $s);
    }

    public function test_30_uniproxy_config_merge(): void
    {
        $s = $this->src('Server/UniProxyController.php');
        $this->assertStringContainsString("array_merge(\$snapshot['config'], ['state_revision' => \$snapshot['state_revision']])", $s);
        $this->assertStringNotContainsString("\$snapshot['config'] + ['state_revision'", $s);
    }

    public function test_31_business_plans_only_on_sale(): void
    {
        $s = $this->src('User/BusinessController.php');
        $this->assertStringContainsString("->where('show', 1)->where('sell', 1)", $s);
    }

    public function test_32_stripe_enable_and_key_guard(): void
    {
        $s = $this->src('User/CommController.php');
        $this->assertStringContainsString("->where('enable', 1)", $s);
        $this->assertStringContainsString("\$payment->config['stripe_pk_live'] ?? null", $s);
    }

    public function test_33_coupon_rate_limit(): void
    {
        $s = $this->src('User/CouponController.php');
        $this->assertStringContainsString('COUPON_CHECK_USER_RATE_LIMIT', $s);
    }

    public function test_34_giftcard_detail_masked(): void
    {
        $s = $this->src('User/GiftCardController.php');
        // history() and detail() now share the same masking expression
        $this->assertSame(2, substr_count($s, "substr(\$usage->code->code, 0, 8) . '****'"));
        $this->assertStringNotContainsString("'code' => \$usage->code->code ?? '',", $s);
    }

    public function test_35_invite_pagination_clamped(): void
    {
        $s = $this->src('User/InviteController.php');
        $this->assertStringContainsString('min(100, max(10, (int) $request->input(\'page_size\')))', $s);
        $this->assertStringContainsString('max(1, (int) $request->input(\'current\'))', $s);
    }

    public function test_36_37_38_knowledge(): void
    {
        $s = $this->src('User/KnowledgeController.php');
        $this->assertStringContainsString('fail([404, __(\'Article does not exist\')])', $s);
        $this->assertStringNotContainsString("->where('language', \$request->input('language'))\n            ->orderBy", $s);
        $this->assertStringContainsString('str_replace([\'\\\\\', \'%\', \'_\']', $s);
    }

    public function test_39_notice_pagination_validated(): void
    {
        $s = $this->src('User/NoticeController.php');
        $this->assertStringContainsString('max(1, (int) $request->input(\'current\'))', $s);
    }
}
