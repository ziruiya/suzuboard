<?php

namespace Tests\Feature\Audit;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterprisePurpose;
use App\Models\Order;
use App\Models\Server;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\EmailVerifyGuardService;
use App\Services\Endpoint\PhpNativeProbes;
use App\Services\Endpoint\SingBoxProbe;
use App\Services\Enterprise\CloudflareEnterpriseDnsService;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseBlueprintAlertService;
use App\Services\Enterprise\EnterpriseBlueprintEvaluator;
use App\Services\Enterprise\EnterpriseCapacityService;
use App\Services\Enterprise\EnterpriseGroupMembershipService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\Feature\Enterprise\EnterpriseTestCase;

class R2P3062P18Test extends EnterpriseTestCase
{
    // ---------- DeviceState (03, 04) ----------

    public function test_03_report_devices_drops_invalid_ips(): void
    {
        $captured = null;
        Redis::shouldReceive('eval')->once()->andReturnUsing(function (...$args) use (&$captured) {
            $captured = json_decode($args[4], true);
            return [];
        });
        app(DeviceStateService::class)->reportDevices(7, [
            42 => ['1.2.3.4', 'not-an-ip', '999.1.1.1', '2001:db8::1', '5.6.7.8:1234'],
        ], false);
        $this->assertSame(['1.2.3.4', '2001:db8::1', '5.6.7.8'], array_values($captured[42]));
    }

    public function test_04_get_node_devices_filters_expired_fields(): void
    {
        // F-P-18-01 (composed form): getNodeDevices runs a Lua script
        // (SCAN + HGETALL + TTL filter) via Redis::eval and returns a
        // flat [uid, ip, ...] list. For the fixture hash
        // {'7:1.2.3.4' => now, '7:9.9.9.9' => now-100000} on key
        // user_devices:42, the script yields only the fresh field.
        Redis::shouldReceive('eval')->once()->andReturn(['42', '1.2.3.4']);
        $result = app(DeviceStateService::class)->getNodeDevices(7);
        $this->assertSame([42 => ['1.2.3.4']], $result);
    }

    // ---------- EmailVerifyGuard (05) ----------

    public function test_05_invalid_addresses_get_per_address_domain_buckets(): void
    {
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        Cache::flush();
        admin_setting([EmailVerifyGuardService::SETTING_DOMAIN_LIMIT => 1]);
        $guard = app(EmailVerifyGuardService::class);
        $this->assertTrue($guard->reserveSend('not-an-email'));
        // Same invalid input shares its own bucket -> blocked at limit 1.
        $this->assertFalse($guard->reserveSend('not-an-email'));
        // A DIFFERENT invalid input must not be blocked by the first one's bucket.
        $this->assertTrue($guard->reserveSend('also-not-an-email'));
        // Normal domain extraction still uses the last '@'.
        $this->assertTrue($guard->reserveSend('a@b@shared.example'));
        $this->assertFalse($guard->reserveSend('c@shared.example'));
    }

    // ---------- Probes (07, 08, 09, 10, 12, 13) ----------

    public function test_07_08_09_10_12_13_probe_hardening(): void
    {
        $php = file_get_contents(app_path('Services/Endpoint/PhpNativeProbes.php'));
        $sing = file_get_contents(app_path('Services/Endpoint/SingBoxProbe.php'));
        // 07: explicit unverified marker
        $this->assertStringContainsString("'peer_verified' => false", $php);
        // 08/12: deployment fingerprint UA gone from both probe engines
        $this->assertStringNotContainsString('suzu-preflight', $php);
        $this->assertStringNotContainsString('suzu-preflight', $sing);
        // 10: umask-guarded write + verified write length
        $this->assertStringContainsString('umask(0077)', $sing);
        $this->assertStringContainsString('$written !== strlen($json)', $sing);
        // 11: retry wrapper present
        $this->assertStringContainsString('function runOnce', $sing);
        // 13: pipe draining present
        $this->assertStringContainsString('$drain()', $sing);

        // 09 behavioural: over-long check host is rejected with the real reason.
        $probes = new PhpNativeProbes(1, 1);
        $grpc = $probes->grpcGunCheck('127.0.0.1', 443, 'sni.example', 'svc', 'pw', str_repeat('a', 256) . '.example');
        $this->assertFalse($grpc['ok']);
        $this->assertStringContainsString('out of range', $grpc['detail']);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($pair[1], "HTTP/1.1 101 Switching Protocols\r\n\r\n");
        $ws = $probes->wsVlessCheck($pair[0], 'host.example', '/path', '123e4567-e89b-12d3-a456-426614174000', str_repeat('b', 256));
        $this->assertFalse($ws['ok']);
        $this->assertStringContainsString('out of range', $ws['detail']);
        fclose($pair[0]);
        fclose($pair[1]);
    }

    // ---------- Cloudflare DNS (15) ----------

    private function cfService(): CloudflareEnterpriseDnsService
    {
        // This tree still reads credentials via env() (F-P-18-14's config()
        // move is a separate closed batch); set them for the HTTP path.
        // In the merged tree the F-P-18-14 config() move has landed
        // (DA-19): the service reads config('suzu_endpoint.cloudflare
        // .enterprise_*'), never env() at runtime. Feed credentials
        // through config as well (env writes below kept for any
        // env-era reader).
        config()->set('suzu_endpoint.cloudflare.enterprise_api_token', 'test-token');
        config()->set('suzu_endpoint.cloudflare.enterprise_zone_id', 'test-zone');
        putenv('SUZU_CF_API_TOKEN=test-token');
        putenv('SUZU_CF_ZONE_ID=test-zone');
        $_ENV['SUZU_CF_API_TOKEN'] = 'test-token';
        $_ENV['SUZU_CF_ZONE_ID'] = 'test-zone';
        $_SERVER['SUZU_CF_API_TOKEN'] = 'test-token';
        $_SERVER['SUZU_CF_ZONE_ID'] = 'test-zone';
        return app(CloudflareEnterpriseDnsService::class);
    }

    public function test_15a_cloudflare_get_failure_is_not_masked_as_create(): void
    {
        Http::fake(['*' => Http::response(['success' => false], 403)]);
        $this->assertFalse($this->cfService()->ensureAlias('a.example.test', 'target.example.test'));
        Http::assertSentCount(1); // GET only, no create attempt masking the error
    }

    public function test_15b_cloudflare_non_cname_record_is_not_overwritten(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'result' => [
            ['id' => 'rec-a', 'type' => 'A', 'name' => 'a.example.test'],
        ]], 200)]);
        $this->assertFalse($this->cfService()->ensureAlias('a.example.test', 'target.example.test'));
        Http::assertSentCount(1); // no PUT over the A record
    }

    public function test_15c_cloudflare_existing_cname_is_updated(): void
    {
        Http::fake(fn ($request) => $request->method() === 'GET'
            ? Http::response(['success' => true, 'result' => [['id' => 'rec-c', 'type' => 'CNAME', 'name' => 'a.example.test']]], 200)
            : Http::response(['success' => true, 'result' => []], 200));
        $this->assertTrue($this->cfService()->ensureAlias('a.example.test', 'target.example.test'));
        Http::assertSentCount(2);
    }

    // ---------- Assignment (16, 17, 19, 20, 21, 18) ----------

    public function test_16_17_no_deployment_fingerprints_in_assignment_comments(): void
    {
        $src = file_get_contents(app_path('Services/Enterprise/EnterpriseAssignmentService.php'));
        $this->assertStringNotContainsString('group 5', $src);
        $this->assertStringNotContainsString('production kits 1', $src);
        // 21: no inline app() FQCN resolution of the machine service remains
        $this->assertStringNotContainsString('app(\\App\\Services\\Machine\\MachineFulfillmentService::class)', $src);
    }

    public function test_20_customer_label_contains_no_email(): void
    {
        $user = $this->makeUser(['email' => 'alice.secret@example.com']);
        $svc = app(EnterpriseAssignmentService::class);
        $m = new \ReflectionMethod($svc, 'customerLabel');
        $m->setAccessible(true);
        $label = $m->invoke($svc, $user);
        $this->assertSame('user' . $user->id, $label);
        $this->assertStringNotContainsString('alice', $label);
    }

    public function test_19_delivered_intent_backfills_kit_id(): void
    {
        $kit = EnterpriseInventoryKit::create([
            'purpose_id' => $this->purpose->id, 'sequence' => 99,
            'status' => EnterpriseInventoryKit::STATUS_ASSIGNED,
            'stock_group_id' => $this->templateGroup->id, 'current_contract_version' => 1,
        ]);
        $user = $this->makeUser(['enterprise_kit_id' => $kit->id, 'expired_at' => null]);
        $order = Order::forceCreate([
            'user_id' => $user->id, 'trade_no' => 'T19-' . uniqid(),
            'total_amount' => 0, 'status' => 1, 'plan_id' => $this->enterprisePlan->id, 'period' => 'month_price', 'type' => 1,
        ]);
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id, 'order_id' => $order->id, 'purpose_id' => $this->purpose->id,
            'status' => EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
        ]);
        app(EnterpriseAssignmentService::class)->assignWaitingIntent($intent);
        $intent->refresh();
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $intent->status);
        $this->assertSame($kit->id, $intent->kit_id);
    }

    public function test_18_pick_ready_kit_skips_stale_and_returns_fresh(): void
    {
        $mk = function (int $seq, $verifyExpires, $probeOk) {
            return EnterpriseInventoryKit::create([
                'purpose_id' => $this->purpose->id, 'sequence' => $seq,
                'status' => EnterpriseInventoryKit::STATUS_READY,
                'stock_group_id' => $this->makeGroup('Kit18-' . $seq)->id, 'current_contract_version' => 1,
                'verify_expires_at' => $verifyExpires, 'last_probe_ok_at' => $probeOk,
            ]);
        };
        $stale = $mk(81, now()->addDay(), now()->subHours(10));
        $fresh = $mk(82, now()->addDay(), now());
        $svc = app(EnterpriseAssignmentService::class);
        $m = new \ReflectionMethod($svc, 'pickReadyKit');
        $m->setAccessible(true);
        $picked = $m->invoke($svc, $this->purpose, true);
        $this->assertNotNull($picked);
        $this->assertSame($fresh->id, $picked->id);
    }

    // ---------- Blueprint alert dry-run (22) ----------

    public function test_22_dry_run_reports_would_raise_and_writes_nothing(): void
    {
        $svc = app(EnterpriseBlueprintAlertService::class);
        $dry = $svc->evaluateAlerts(true, $this->purpose->id);
        $this->assertSame('WOULD_RAISE', $dry[$this->purpose->id]['action']);
        $this->assertTrue($dry[$this->purpose->id]['dry_run']);
        $this->assertSame(0, EnterpriseInventoryAlert::count());
        $real = $svc->evaluateAlerts(false, $this->purpose->id);
        $this->assertSame('RAISED', $real[$this->purpose->id]['action']);
    }

    // ---------- Evaluator (23, 24, 25) ----------

    public function test_23_port_drift_uses_own_check_bit(): void
    {
        $src = file_get_contents(app_path('Services/Enterprise/EnterpriseBlueprintEvaluator.php'));
        $pos = strpos($src, "KIT_TARGET_PORT_DRIFT");
        $before = substr($src, max(0, $pos - 300), 300);
        $this->assertStringContainsString("\$checks['C-11'] = false", $before);
        $this->assertStringContainsString("'C-11' =>", $src);
    }

    public function test_25_purpose_migrated_query_count_is_constant(): void
    {
        for ($i = 0; $i < 5; $i++) {
            EnterpriseInventoryKit::create([
                'purpose_id' => $this->purpose->id, 'sequence' => 50 + $i,
                'status' => EnterpriseInventoryKit::STATUS_READY,
                'stock_group_id' => $this->makeGroup('Kit25-' . $i)->id, 'current_contract_version' => 1,
            ]);
        }
        $count = 0;
        DB::listen(function () use (&$count) { $count++; });
        EnterpriseBlueprintEvaluator::purposeMigrated($this->purpose);
        $this->assertLessThanOrEqual(3, $count, "purposeMigrated used {$count} queries for 5 kits");
    }

    // ---------- Capacity (26, 27, 28) ----------

    public function test_26_27_28_capacity_guard(): void
    {
        $src = file_get_contents(app_path('Services/Enterprise/EnterpriseCapacityService.php'));
        $this->assertStringNotContainsString('csmzzmb', $src);

        $svc = app(EnterpriseCapacityService::class);
        Config::set('suzu_enterprise.rule_capacity_warn_percent', 95);
        Config::set('suzu_enterprise.rule_capacity_stop_percent', 90);
        $this->assertSame(80, $svc->warnPercent());
        $this->assertSame(90, $svc->stopPercent());
        Config::set('suzu_enterprise.rule_capacity_warn_percent', 70);
        Config::set('suzu_enterprise.rule_capacity_stop_percent', 85);
        $this->assertSame(70, $svc->warnPercent());
        $this->assertSame(85, $svc->stopPercent());

        // 28: raise at stop, auto-resolve when occupancy falls back to ok.
        Config::set('suzu_enterprise.rule_capacity_warn_percent', 80);
        Config::set('suzu_enterprise.rule_capacity_stop_percent', 90);
        Config::set('suzu_enterprise.rule_capacity_total', 10);
        for ($i = 0; $i < 9; $i++) {
            EnterpriseInventoryRule::forceCreate([
                'purpose_id' => $this->purpose->id, 'provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
                'status' => EnterpriseInventoryRule::STATUS_READY,
                'target_ip' => '203.0.113.1', 'target_port' => 1000 + $i, 'public_entry_port' => 2000 + $i,
            ]);
        }
        $this->assertSame('stop', $svc->evaluate()['state']);
        $this->assertSame(1, EnterpriseInventoryAlert::where('alert_type', EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_STOP)
            ->where('status', EnterpriseInventoryAlert::STATUS_OPEN)->count());
        Config::set('suzu_enterprise.rule_capacity_total', 1000);
        $this->assertSame('ok', $svc->evaluate()['state']);
        $this->assertSame(0, EnterpriseInventoryAlert::where('status', EnterpriseInventoryAlert::STATUS_OPEN)
            ->whereIn('alert_type', [EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_STOP, EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_WARN])->count());
        $this->assertSame(1, EnterpriseInventoryAlert::where('alert_type', EnterpriseInventoryAlert::TYPE_RULE_CAPACITY_STOP)
            ->where('status', EnterpriseInventoryAlert::STATUS_RESOLVED)->count());
    }

    // ---------- Group membership (29, 30) ----------

    public function test_29_30_vip_membership_uses_settings_and_locked_scan(): void
    {
        $vipOnly = $this->makeVipServer();
        $shared = $this->makePlainServer([$this->vipGroup->id, $this->ordinaryGroup->id]);
        $kitGroup = $this->makeGroup('Kit group 29');
        $svc = app(EnterpriseGroupMembershipService::class);
        $changed = DB::transaction(fn () => $svc->addGroupToVipServers($kitGroup->id));
        $this->assertSame(1, $changed);
        $this->assertContains((string) $kitGroup->id, array_map('strval', $vipOnly->fresh()->group_ids));
        $this->assertNotContains((string) $kitGroup->id, array_map('strval', $shared->fresh()->group_ids));

        $src = file_get_contents(app_path('Services/Enterprise/EnterpriseGroupMembershipService.php'));
        $this->assertStringContainsString("admin_setting('enterprise_ordinary_group_id'", $src);
        $this->assertStringContainsString('lockForUpdate()', $src);
    }
}
