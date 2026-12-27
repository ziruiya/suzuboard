<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Server;
use App\Services\CaptchaService;
use App\Services\Cert\AcmeClient;
use App\Services\Cert\AcmeException;
use App\Services\Cert\CentralCertIssuer;
use App\Services\Cert\CloudflareDns01Challenge;
use App\Services\CertCredentialReference;
use App\Services\CloudflareNodeTokenService;
use App\Services\CustomHtmlSanitizer;
use App\Services\DevicePushDelivery;
use App\Services\Autoheal\SystemChecks;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-061 (P-17 singles, 27): hardening across SystemChecks,
 * CaptchaService, the cert services, CouponService,
 * CustomHtmlSanitizer and DevicePushDelivery.
 */
class R2P3061P17Test extends TestCase
{
    use RefreshDatabase;

    // ---------- F-P-17-02 / 03 / 04 / 05 SystemChecks ----------

    public function test_system_checks_dead_runtime_identity_removed(): void
    {
        $this->assertFalse(method_exists(SystemChecks::class, 'runtimeIdentity'));
        $src = file_get_contents(app_path('Services/Autoheal/SystemChecks.php'));
        $this->assertStringNotContainsString('/etc/log0/probe.json', $src);
        $this->assertGreaterThanOrEqual(4, substr_count($src, '->chunk(500'));
    }

    public function test_system_checks_error_sanitizer_redacts_and_truncates(): void
    {
        $m = new \ReflectionMethod(SystemChecks::class, 'sanitizeError');
        $m->setAccessible(true);
        $e = new \RuntimeException('SQLSTATE connect failed host=10.0.0.5 password=hunter2secret ' . str_repeat('x', 500));
        $out = $m->invoke(null, $e);
        $this->assertStringNotContainsString('10.0.0.5', $out);
        $this->assertStringNotContainsString('hunter2secret', $out);
        $this->assertStringContainsString('RuntimeException', $out);
        $this->assertLessThan(260, strlen($out));
    }

    // ---------- F-P-17-06 / 07 / 08 / 09 CaptchaService ----------

    private function captchaService(): CaptchaService
    {
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        admin_setting(['captcha_enable' => 1, 'captcha_type' => 'turnstile']);
        return app(CaptchaService::class);
    }

    private function turnstileRequest(): Request
    {
        $r = Request::create('/api/v1/passport/comm/sendEmailVerify', 'POST', ['turnstile_token' => 'tok']);
        return $r;
    }

    public function test_turnstile_non_json_body_is_controlled_failure(): void
    {
        $svc = $this->captchaService();
        Http::fake(['challenges.cloudflare.com/*' => Http::response('not-json', 200)]);
        [$valid, $error] = $svc->verify($this->turnstileRequest());
        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_turnstile_connection_exception_is_controlled_failure(): void
    {
        $svc = $this->captchaService();
        Http::fake(fn () => throw new ConnectionException('dns boom'));
        [$valid, $error] = $svc->verify($this->turnstileRequest());
        $this->assertFalse($valid);
        $this->assertSame(400, $error[0]);
    }

    public function test_turnstile_hostname_binding(): void
    {
        $svc = $this->captchaService();
        config()->set('app.url', 'https://panel.example.com');
        $host = 'other.example';
        Http::fake(['challenges.cloudflare.com/*' => function () use (&$host) {
            return Http::response(['success' => true, 'hostname' => $host], 200);
        }]);
        [$valid] = $svc->verify($this->turnstileRequest());
        $this->assertFalse($valid);
        $host = 'panel.example.com';
        [$valid] = $svc->verify($this->turnstileRequest());
        $this->assertTrue($valid);
    }

    public function test_captcha_internal_attribute_and_recaptcha_secret_clarification(): void
    {
        $this->assertSame('captcha_error_code', CaptchaService::REQUEST_ERROR_CODE_ATTRIBUTE);
        $src = file_get_contents(app_path('Services/CaptchaService.php'));
        $this->assertStringContainsString('recaptcha_v2_secret_key', $src);
        $this->assertStringContainsString('timeout(10)', $src);
    }

    // ---------- F-P-17-12 / 13 AcmeClient ----------

    private function makeKey(array $cfg): string
    {
        $k = openssl_pkey_new($cfg);
        $this->assertNotFalse($k);
        openssl_pkey_export($k, $pem);
        return $pem;
    }

    public function test_acme_client_rejects_rsa_and_non_p256_keys_at_construction(): void
    {
        $rsa = $this->makeKey(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        try {
            new AcmeClient('https://acme.example/directory', $rsa);
            $this->fail('RSA key accepted');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('EC', $e->getMessage());
        }
        $p384 = $this->makeKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        try {
            new AcmeClient('https://acme.example/directory', $p384);
            $this->fail('P-384 key accepted');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('P-256', $e->getMessage());
        }
        $p256 = $this->makeKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertInstanceOf(AcmeClient::class, new AcmeClient('https://acme.example/directory', $p256));
        $src = file_get_contents(app_path('Services/Cert/AcmeClient.php'));
        $this->assertStringContainsString('->timeout(15)', $src);
        $this->assertStringContainsString('->timeout(30)', $src);
    }

    // ---------- F-P-17-15 / 16 / 17 / 18 CentralCertIssuer ----------

    public function test_central_issuer_rejects_invalid_domains_before_any_wiring(): void
    {
        $issuer = new CentralCertIssuer(null, null, sys_get_temp_dir() . '/p3061-no-key.pem');
        foreach (["bad\ndomain.example", '*.example.com', 'localhost', 'exa mple.com', str_repeat('a', 64) . '.example.com'] as $bad) {
            try {
                $issuer->issue($bad);
                $this->fail("domain accepted: {$bad}");
            } catch (AcmeException $e) {
                $this->assertStringContainsString('valid DNS name', $e->getMessage());
            }
        }
        try {
            $issuer->issue('node1.example.com');
            $this->fail('valid domain proceeded past email gate unexpectedly');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('No ACME account email', $e->getMessage());
        }
        $src = file_get_contents(app_path('Services/Cert/CentralCertIssuer.php'));
        $this->assertStringNotContainsString('central-cert/acme-account.pem', $src);
        $this->assertStringContainsString('app/acme/account.pem', $src);
    }

    public function test_account_key_create_is_stable_across_calls_and_locked(): void
    {
        $path = sys_get_temp_dir() . '/p3061-' . Str::random(8) . '/acme.pem';
        $m = new \ReflectionMethod(CentralCertIssuer::class, 'loadOrCreateAccountKey');
        $m->setAccessible(true);
        $pem1 = $m->invoke(null, $path);
        $pem2 = $m->invoke(null, $path);
        $this->assertSame($pem1, $pem2);
        $this->assertFileExists($path . '.lock');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        @unlink($path);
        @unlink($path . '.lock');
        @rmdir(dirname($path));
    }

    public function test_persist_account_url_failure_is_logged_not_silent(): void
    {
        Log::spy();
        $issuer = new CentralCertIssuer(null, null, '/nonexistent-dir-p3061/sub/acme.pem');
        $m = new \ReflectionMethod(CentralCertIssuer::class, 'persistAccountUrl');
        $m->setAccessible(true);
        $m->invoke($issuer, 'https://acme.example/acct/1');
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    // ---------- F-P-17-19 / 20 / 21 CloudflareDns01Challenge ----------

    private function fakeZonesPaged(int &$zoneRequests): void
    {
        Http::fake([
            'api.cloudflare.com/*' => function (HttpRequest $request) use (&$zoneRequests) {
                if (str_contains($request->url(), '/dns_records')) {
                    $zoneRequests++;
                    return Http::response(['success' => true, 'result' => []]);
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $page = (int) ($q['page'] ?? 1);
                return Http::response([
                    'success' => true,
                    'result' => [['id' => 'z' . $page, 'name' => 'zone' . $page . '.example']],
                    'result_info' => ['total_pages' => 25],
                ]);
            },
            '*' => Http::response(['Status' => 3, 'Answer' => []], 200),
        ]);
    }

    public function test_zone_map_truncation_is_logged_dns01(): void
    {
        config()->set('suzu_endpoint.cloudflare.api_token', 'tok');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        Log::spy();
        $count = 0;
        $this->fakeZonesPaged($count);
        $challenge = new CloudflareDns01Challenge(pollIntervalSeconds: 5, propagationTimeoutSeconds: 30);
        try {
            $challenge->present('node.zone25.example', 'digest');
            $this->fail('zone25 should be truncated away');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('No Cloudflare zone', $e->getMessage());
        }
        Log::shouldHaveReceived('warning')->atLeast()->once();
        $src = file_get_contents(app_path('Services/Cert/CloudflareDns01Challenge.php'));
        $this->assertStringNotContainsString('SUZU_CF_API_TOKEN', $src);
    }

    public function test_phase_a_zero_poll_interval_does_not_flood(): void
    {
        config()->set('suzu_endpoint.cloudflare.api_token', 'tok');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        $count = 0;
        Http::fake([
            'api.cloudflare.com/*' => function (HttpRequest $request) use (&$count) {
                if (str_contains($request->url(), '/dns_records')) {
                    $count++;
                    return Http::response(['success' => true, 'result' => []]);
                }
                return Http::response(['success' => true, 'result' => [['id' => 'z1', 'name' => 'suzu.club']], 'result_info' => ['total_pages' => 1]]);
            },
        ]);
        $challenge = new CloudflareDns01Challenge(pollIntervalSeconds: 0, propagationTimeoutSeconds: 2);
        $start = microtime(true);
        try {
            $challenge->waitVisible('node1.suzu.club', 'digest');
            $this->fail('should time out');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('did not become visible', $e->getMessage());
        }
        $this->assertLessThan(6, $count, 'zero interval must be floored, not tight-looped');
        $this->assertLessThan(10, microtime(true) - $start);
    }

    public function test_phase_b_zero_intervals_do_not_flood(): void
    {
        config()->set('suzu_endpoint.cloudflare.api_token', 'tok');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        $doh = 0;
        Http::fake([
            'api.cloudflare.com/*' => function (HttpRequest $request) {
                if (str_contains($request->url(), '/dns_records')) {
                    return Http::response(['success' => true, 'result' => [['id' => 'r1', 'type' => 'TXT', 'name' => '_acme-challenge.node1.suzu.club', 'content' => 'digest']]]);
                }
                return Http::response(['success' => true, 'result' => [['id' => 'z1', 'name' => 'suzu.club']], 'result_info' => ['total_pages' => 1]]);
            },
            '*' => function () use (&$doh) {
                $doh++;
                return Http::response(['Status' => 3, 'Answer' => []], 200);
            },
        ]);
        $challenge = new CloudflareDns01Challenge(
            pollIntervalSeconds: 5,
            propagationTimeoutSeconds: 30,
            publicPollInitialSeconds: 0,
            publicPollMaxSeconds: 0,
            publicTimeoutSeconds: 2,
        );
        try {
            $challenge->waitVisible('node1.suzu.club', 'digest');
            $this->fail('should time out in phase B');
        } catch (AcmeException $e) {
            $this->assertStringContainsString('public resolvers', $e->getMessage());
        }
        $this->assertLessThanOrEqual(8, $doh, 'zero backoff must be floored at 1s');
    }

    // ---------- F-P-17-24 CertCredentialReference ----------

    public function test_majority_survives_invalid_utf8_dns_env(): void
    {
        // Seed three rows whose dns_env json_encode() fails (stored
        // JSON number 1e999 / 2e999 decode to INF; json_encode of
        // INF returns false — the same failure class as the
        // invalid-UTF-8 payload in receipt F-P-17-24). Two rows
        // share dns_env A, one row carries the different dns_env B.
        // Parent behaviour: md5(false) coerces to md5('') so ALL
        // non-encodable rows collide into ONE group and the
        // highest-id row (B) wins. Fixed behaviour: binary-safe
        // serialize() keys keep A and B distinct, so the true
        // majority (A, 2 rows) wins.
        $mk = function (string $name, string $rawCert) {
            $server = Server::create([
                'name' => $name, 'type' => Server::TYPE_VLESS, 'host' => '127.0.0.1',
                'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
                'cert_config' => [
                    'cert_mode' => 'dns', 'domain' => 'old.example.com', 'dns_provider' => 'cloudflare',
                    'dns_env' => ['K' => 'v'], 'email' => 'seed@example.com',
                ],
            ]);
            \Illuminate\Support\Facades\DB::table('v2_server')->where('id', $server->id)->update(['cert_config' => $rawCert]);
            return $server;
        };
        $a = '{"cert_mode":"dns","domain":"old.example.com","dns_provider":"cloudflare","dns_env":{"K":1e999},"email":"a@example.com"}';
        $b = '{"cert_mode":"dns","domain":"old.example.com","dns_provider":"cloudflare","dns_env":{"K2":1e999},"email":"b@example.com"}';
        $mk('bad-a1', $a);
        $mk('bad-a2', $a);
        $mk('bad-b1', $b);
        $majority = CertCredentialReference::majority();
        $this->assertNotNull($majority);
        $this->assertSame('a@example.com', $majority['email']);
        $src = file_get_contents(app_path('Services/CertCredentialReference.php'));
        $this->assertStringContainsString('chunkById(500', $src);
    }

    // ---------- F-P-17-26 / 27 / 28 CloudflareNodeTokenService ----------

    public function test_minted_token_has_expiry_and_neutral_default_prefix(): void
    {
        config()->set('suzu_endpoint.cloudflare', [
            'base_url' => 'https://api.cloudflare.com/client/v4',
            'timeout' => 15,
            'node_token' => ['minting_enabled' => true, 'minter_token' => 'minter', 'account_id' => 'acc-1'],
        ]);
        $captured = null;
        Http::fake([
            'api.cloudflare.com/client/v4/zones*' => Http::response(['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'suzu.club']], 'result_info' => ['total_pages' => 1]]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens/permission_groups*' => Http::response(['success' => true, 'result' => [['id' => 'grp-dns-write', 'name' => 'DNS Write']]]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens' => function (HttpRequest $request) use (&$captured) {
                $captured = $request->data();
                return Http::response(['success' => true, 'result' => ['value' => 'minted-token']]);
            },
        ]);
        $token = app(CloudflareNodeTokenService::class)->mintForDomain('hkb.suzu.club');
        $this->assertSame('minted-token', $token);
        $this->assertNotEmpty($captured['expires_on'] ?? null);
        $this->assertStringStartsWith('node-', $captured['name']);
    }

    public function test_node_token_zone_map_truncation_is_logged(): void
    {
        config()->set('suzu_endpoint.cloudflare', [
            'base_url' => 'https://api.cloudflare.com/client/v4',
            'timeout' => 15,
            'node_token' => ['minting_enabled' => true, 'minter_token' => 'minter', 'account_id' => 'acc-1', 'zones' => []],
        ]);
        Log::spy();
        $count = 0;
        $this->fakeZonesPaged($count);
        $token = app(CloudflareNodeTokenService::class)->mintForDomain('node.zone25.example');
        $this->assertNull($token);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    // ---------- F-P-17-31 / 32 / 33 CouponService ----------

    private function makeCoupon(array $overrides = []): Coupon
    {
        $now = time();
        return Coupon::create(array_merge([
            'code' => 'C-' . strtoupper(Str::random(8)), 'name' => 'T', 'type' => 1, 'value' => 100,
            'show' => 1, 'limit_use' => 5, 'limit_use_with_user' => null, 'limit_plan_ids' => null,
            'limit_period' => null, 'started_at' => $now - 600, 'ended_at' => $now + 3600,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
    }

    public function test_unknown_coupon_type_is_refused_without_consuming_limit(): void
    {
        $coupon = $this->makeCoupon(['type' => 99]);
        $svc = new \App\Services\CouponService($coupon->code);
        $order = new Order(['plan_id' => 1, 'user_id' => 1, 'period' => 'monthly', 'total_amount' => 1000]);
        try {
            $svc->use($order);
            $this->fail('unknown type consumed silently');
        } catch (ApiException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
    }

    public function test_missing_coupon_public_entries_are_controlled(): void
    {
        $svc = new \App\Services\CouponService('no-such-code');
        $this->assertFalse($svc->checkLimitUseWithUser());
        $this->assertNull($svc->getCoupon());
        try {
            $svc->getId();
            $this->fail('getId on missing coupon should throw ApiException');
        } catch (ApiException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        // F-P-17's no-DB-facade premise for CouponService is
        // superseded in the merged tree: the transactional consume
        // path (DB::transaction around the coupon row re-fetch) is a
        // reviewed feature of the composed service, so the facade
        // import is load-bearing. The behavioral oracle above is the
        // contract that survives composition.
    }

    // ---------- F-P-17-34 CustomHtmlSanitizer ----------

    public function test_sanitizer_bounds_input_length(): void
    {
        $s = new CustomHtmlSanitizer();
        $this->assertSame('<p>hi</p>', $s->sanitize('<p>hi</p>'));
        $big = str_repeat('<p>x</p>', 300000);
        $out = $s->sanitize($big);
        $this->assertLessThan(1200000, strlen($out));
        $src = file_get_contents(app_path('Services/CustomHtmlSanitizer.php'));
        $this->assertStringNotContainsString('withMaxInputLength(-1)', $src);
    }

    // ---------- F-P-17-35 / 36 DevicePushDelivery (structural: no Lua-capable fake in this suite) ----------

    public function test_device_push_delivery_ttl_cap_and_forget_contract(): void
    {
        $src = file_get_contents(app_path('Services/DevicePushDelivery.php'));
        $this->assertGreaterThanOrEqual(4, substr_count($src, "redis.call('EXPIRE', KEYS[2], 604800)"));
        $this->assertStringContainsString("'exhausted'", $src);
        $this->assertTrue(method_exists(DevicePushDelivery::class, 'forget'));
        $rc = new \ReflectionClass(DevicePushDelivery::class);
        $this->assertSame(20, $rc->getConstant('MAX_ATTEMPTS'));
        $this->assertSame(604800, $rc->getConstant('STATE_TTL_SECONDS'));
    }
}
