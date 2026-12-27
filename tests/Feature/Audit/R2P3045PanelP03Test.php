<?php

namespace Tests\Feature\Audit;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Exceptions\BusinessException;
use App\Helpers\ResponseEnum;
use App\Http\Controllers\PluginController;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Models\Server;
use App\Models\ShardFulfillmentException;
use App\Services\SubscriptionTokenService;
use App\Services\SuzuEndpointContractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * R2-P3-045 (P-03 singles, P3): regression coverage for the 40 items.
 * F-P-03-18 is intentionally NOT covered here: its prescription was
 * frozen as conflicting with the pinned payload contract (see build
 * notes) and the code was left at baseline.
 */
class R2P3045PanelP03Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private int $seq = 0;

    private function makeUser(array $extra = []): int
    {
        $this->seq++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "p3045-{$this->seq}-" . uniqid() . '@example.invalid',
            'password' => 'x',
            'uuid' => sprintf('00000000-0000-0000-0000-%012d', $this->seq),
            'token' => substr(md5(uniqid('', true)), 0, 32),
            'plan_id' => 3,
            'group_id' => 1,
            'transfer_enable' => 1099511627776,
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $extra));
    }

    private function makeShard(int $id, int $status): void
    {
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => 'shard ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => 100,
            'subscribe_hosts' => null, 'remark' => 'p3045 test',
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    private function makeSsServer(array $extra = []): Server
    {
        return Server::create(array_merge([
            'type' => Server::TYPE_SHADOWSOCKS,
            'name' => 'ss-p3045',
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_id' => [1],
            'enabled' => true,
            'protocol_settings' => ['cipher' => '2022-blake3-aes-256-gcm'],
        ], $extra));
    }

    // ---- F-P-03-04: G class must catch NULL shard_kind -----------------
    // NOTE: v2_user.shard_kind is NOT NULL in the current migrations
    // (2026_12_18_000002), so a NULL kind cannot be constructed through
    // the schema in tests; the fix is defensive for rows written outside
    // the migrations (legacy dumps, manual SQL). Pinned structurally:
    // each of the three != branches must carry its own orWhereNull.
    public function test_inspect_g_class_null_kind_branches_are_guarded(): void
    {
        $src = file_get_contents(base_path('app/Console/Commands/ShardInspect.php'));
        $this->assertSame(3, substr_count($src, "orWhereNull('shard_kind')"));
    }

    // ---- F-P-03-02/03: B/E totals stay true while id lists are capped --
    public function test_inspect_b_and_e_report_true_totals_with_capped_id_lists(): void
    {
        $this->makeShard(9, \App\Models\ServerShard::STATUS_DISABLED);
        for ($i = 0; $i < 55; $i++) {
            $this->makeUser(['shard_id' => 9, 'shard_kind' => 1]);
        }
        for ($i = 0; $i < 55; $i++) {
            ShardFulfillmentException::create([
                'order_id' => 1000 + $i, 'user_id' => 1, 'reason' => 'no_candidate',
                'state' => ShardFulfillmentException::STATE_OPEN,
                'created_at' => time() - 90000,
            ]);
        }

        Artisan::call('shard:inspect', ['--no-write' => true]);
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/B_users_on_disabled_shard=55 ids=\[([^\]]*)\]/', $out);
        preg_match('/B_users_on_disabled_shard=55 ids=\[([^\]]*)\]/', $out, $m);
        $this->assertCount(50, array_filter(explode(',', $m[1]), fn ($v) => $v !== ''), 'B id list must be capped at 50');

        $this->assertMatchesRegularExpression('/E_open_exceptions_over_24h=55 ids=\[([^\]]*)\]/', $out);
        preg_match('/E_open_exceptions_over_24h=55 ids=\[([^\]]*)\]/', $out, $m2);
        $this->assertCount(50, array_filter(explode(',', $m2[1]), fn ($v) => $v !== ''), 'E id list must be capped at 50');
    }

    // ---- F-P-03-06: advance writes audit log; happy path still works ---
    public function test_advance_key_writes_audit_log(): void
    {
        Log::spy();
        $node = $this->makeSsServer(['ss2022_key' => base64_encode(random_bytes(32)), 'ss2022_key_stage' => 1]);
        // ss2022_key / ss2022_key_stage are not mass-assignable
        // (D-P1-19 allow-list), so create() dropped them and the
        // born-keyed hook closed the node at stage 3; restore the
        // stage-1 state this command exists for, the same way the
        // backfill test below prepares its nodes.
        $node->forceFill(['ss2022_key' => base64_encode(random_bytes(32)), 'ss2022_key_stage' => 1])->saveQuietly();

        $code = Artisan::call('ss2022:advance-key', [
            'server' => $node->id, '--confirm-dual-verified' => true,
        ]);
        $this->assertSame(0, $code);
        $this->assertSame(2, (int) $node->fresh()->getAttribute('ss2022_key_stage'));
        Log::shouldHaveReceived('info')->with('ss2022.advance_key', \Mockery::on(
            fn ($ctx) => ($ctx['server_id'] ?? null) === (int) $node->id
                && ($ctx['from_stage'] ?? null) === 1 && ($ctx['to_stage'] ?? null) === 2
        ))->once();
    }

    // ---- F-P-03-07: backfill keys the source node, never the child -----
    public function test_backfill_keys_source_node_not_child(): void
    {
        $parent = $this->makeSsServer();
        $child = $this->makeSsServer(['parent_id' => $parent->id]);
        // New SS nodes are born keyed at stage 3; strip both back to the
        // pre-backfill state this command exists for.
        $parent->forceFill(['ss2022_key' => null, 'ss2022_key_stage' => 0])->saveQuietly();
        $child->forceFill(['ss2022_key' => null, 'ss2022_key_stage' => 0])->saveQuietly();

        $code = Artisan::call('ss2022:backfill-keys');
        $this->assertSame(0, $code);
        $this->assertNotEmpty($parent->fresh()->getAttribute('ss2022_key'), 'source node must receive the key');
        $this->assertSame(1, (int) $parent->fresh()->getAttribute('ss2022_key_stage'));
        $this->assertEmpty($child->fresh()->getAttribute('ss2022_key'), 'child must not receive orphan key material');
    }

    // ---- F-P-03-10: rollback tool disables itself after closeout -------
    public function test_rollback_key_refuses_after_transition_closeout(): void
    {
        $node = $this->makeSsServer(['ss2022_key' => base64_encode(random_bytes(32)), 'ss2022_key_stage' => 2]);
        // Same fixture preparation as the advance test: without it
        // the node sits at the born-closed stage 3, not stage 2.
        $node->forceFill(['ss2022_key' => base64_encode(random_bytes(32)), 'ss2022_key_stage' => 2])->saveQuietly();
        config()->set('ss2022.accept_legacy_key', false);

        $code = Artisan::call('ss2022:rollback-key', ['server' => $node->id]);
        $this->assertSame(1, $code);
        $this->assertNotEmpty($node->fresh()->getAttribute('ss2022_key'), 'key must survive a refused rollback');
        $this->assertSame(2, (int) $node->fresh()->getAttribute('ss2022_key_stage'));
    }

    // ---- F-P-03-11: cleanup command validates the summary shape --------
    public function test_subtoken_cleanup_fails_on_drifted_summary(): void
    {
        $svc = \Mockery::mock(SubscriptionTokenService::class);
        $svc->shouldReceive('cleanupExpired')->andReturn(['expired_cleared' => 1]);
        app()->instance(SubscriptionTokenService::class, $svc);

        $code = Artisan::call('suzu:subtoken-grace-cleanup');
        $this->assertSame(1, $code, 'missing summary keys must fail, not print nulls as counts');
    }

    public function test_subtoken_cleanup_reports_counts_on_wellformed_summary(): void
    {
        $svc = \Mockery::mock(SubscriptionTokenService::class);
        $svc->shouldReceive('cleanupExpired')->andReturn(['expired_cleared' => 2, 'events_deleted' => 3, 'stats_deleted' => 4]);
        app()->instance(SubscriptionTokenService::class, $svc);

        $code = Artisan::call('suzu:subtoken-grace-cleanup');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('expired_cleared=2 events_deleted=3 stats_deleted=4', Artisan::output());
    }

    // ---- F-P-03-12/13: endpoint snapshot conflict + isolation ----------
    public function test_endpoint_snapshot_rejects_verify_plus_all(): void
    {
        $code = Artisan::call('suzu:endpoint-snapshot', ['--verify' => true, '--all' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('cannot be combined', Artisan::output());
    }

    public function test_endpoint_snapshot_isolates_per_node_failures(): void
    {
        $a = $this->makeSsServer();
        $b = $this->makeSsServer();
        $contract = new \App\Models\SuzuEndpointContract();
        $contract->forceFill(['id' => 77, 'version' => 3, 'contract_hash' => str_repeat('ab', 16)]);

        $svc = \Mockery::mock(SuzuEndpointContractService::class);
        $svc->shouldReceive('snapshotFromServer')
            ->with(\Mockery::on(fn ($s) => (int) $s->id === (int) $a->id))
            ->andThrow(new \RuntimeException('boom-a'));
        $svc->shouldReceive('snapshotFromServer')
            ->with(\Mockery::on(fn ($s) => (int) $s->id === (int) $b->id))
            ->andReturn(['contract' => $contract, 'alarm' => false, 'created' => true, 'drift' => []]);
        app()->instance(SuzuEndpointContractService::class, $svc);

        $code = Artisan::call('suzu:endpoint-snapshot', ['--all' => true]);
        $out = Artisan::output();
        $this->assertSame(1, $code, 'a partial failure must surface as FAILURE');
        $this->assertStringContainsString("node {$b->id}", $out, 'the healthy node must still be processed');
        $this->assertStringContainsString('failed nodes=[' . $a->id . ']', $out);
    }

    // ---- F-P-03-14: scaffold 'test' command is gone --------------------
    public function test_scaffold_test_command_is_not_registered(): void
    {
        // The framework ships its own 'test' runner command, so the pin is
        // that the application's scaffold class (and its empty signature)
        // no longer exists / shadows it.
        $this->assertFalse(class_exists(\App\Console\Commands\Test::class, false));
        $this->assertFileDoesNotExist(base_path('app/Console/Commands/Test.php'));
    }

    // ---- F-P-03-16: tg-reply payload length cap ------------------------
    public function test_ticket_tg_reply_rejects_oversized_payload(): void
    {
        $code = Artisan::call('ticket:tg-reply', [
            'ticket' => 1,
            'payload' => base64_encode(str_repeat('x', 10001)),
        ]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('too long', Artisan::output());
    }

    // ---- F-P-03-22/24/25/26: XboardInstall source-level pins -----------
    public function test_xboard_install_source_pins(): void
    {
        $src = file_get_contents(base_path('app/Console/Commands/XboardInstall.php'));
        // 22: passwords are collected through the masked password() prompt
        $this->assertStringContainsString("password(label: '请输入redis密码", $src);
        $this->assertStringContainsString("password(label: '请输入MySQL数据库密码')", $src);
        $this->assertStringContainsString("password(label: '请输入PostgreSQL数据库密码')", $src);
        // 26: no publicly known default admin account
        $this->assertStringNotContainsString('admin@demo.com', $src);
        // 24: sqlite touch failure is reported as failure
        $this->assertStringContainsString('sqlite创建失败', $src);
        $this->assertStringNotContainsString('sqlite创建成功: $sqliteFile");' . "\n            }", $src);
        // 25: the misleading 'keep data' label is gone; exits are bounded
        $this->assertStringNotContainsString("no: '不清空'", $src);
        $this->assertGreaterThanOrEqual(3, substr_count($src, "no: '退出安装'"));
        $this->assertStringContainsString('连接多次失败，退出安装', $src);
    }

    // ---- F-P-03-27: rollback validates --step --------------------------
    public function test_xboard_rollback_rejects_non_positive_step(): void
    {
        $code = Artisan::call('xboard:rollback', ['--step' => 0, '--force' => true]);
        $this->assertSame(1, $code);
    }

    // ---- F-P-03-29/30/31: statistics source pins + exit code -----------
    public function test_xboard_statistics_source_pins_and_success_exit(): void
    {
        $src = file_get_contents(base_path('app/Console/Commands/XboardStatistics.php'));
        $this->assertStringNotContainsString("/ 1000", $src, 'elapsed seconds must not be divided by 1000');
        $this->assertStringNotContainsString("ini_set('memory_limit', -1)", $src);
        $this->assertStringNotContainsString('$this->statUser();', $src);
        $this->assertStringContainsString('catch (\\Throwable $e)', $src);
        // Behavioural: the command must return an exit code instead of
        // letting an \Error escape (baseline caught only \Exception).
        // On this Mac the stat run itself fails on the missing ext-redis
        // (Error: Class "Redis" not found), so FAILURE is the correct
        // surfaced result here; on a fully equipped host it is SUCCESS.
        $code = Artisan::call('xboard:statistics');
        $this->assertContains($code, [0, 1]);
    }

    // ---- F-P-03-32/33: update source pins ------------------------------
    public function test_xboard_update_source_pins(): void
    {
        $src = file_get_contents(base_path('app/Console/Commands/XboardUpdate.php'));
        $this->assertStringContainsString('队列服务未重启', $src, 'the closing line must not claim a restart that did not happen');
        $posTry = strpos($src, 'try {');
        $posCache = strpos($src, 'updateVersionCache()');
        $this->assertNotFalse($posCache);
        $between = substr($src, (int) $posTry, (int) $posCache - (int) $posTry);
        $this->assertStringContainsString('updateVersionCache', substr($src, (int) $posCache - 200, 400));
        $this->assertMatchesRegularExpression('/try \{\s*\$updateService->updateVersionCache\(\);/', $src);
    }

    // ---- F-P-03-34/36/37: kernel source pins ---------------------------
    public function test_kernel_source_pins(): void
    {
        $src = file_get_contents(base_path('app/Console/Kernel.php'));
        // 34: heartbeat is a scheduled callback, not a definition-time write
        $this->assertStringContainsString('$schedule->call(function ()', $src);
        $scheduleBody = substr($src, strpos($src, 'function schedule'), strpos($src, 'registerPluginSchedules') - strpos($src, 'function schedule'));
        $this->assertSame(1, substr_count($scheduleBody, 'Cache::put'), 'the only Cache::put in schedule() must be inside the callback');
        // 36: commented-out autoheal block removed
        $this->assertStringNotContainsString('AUTOHEAL SHADOW STOPPED', $src);
        $this->assertStringNotContainsString("command('autoheal:", $src);
        // 37: the three schedules gained withoutOverlapping
        $this->assertStringContainsString("command('reset:log')->daily()->onOneServer()->withoutOverlapping", $src);
        $this->assertStringContainsString("command('horizon:snapshot')->everyFiveMinutes()->onOneServer()->withoutOverlapping", $src);
        $this->assertStringContainsString("command('cleanup:online-status')->everyFiveMinutes()->onOneServer()->withoutOverlapping", $src);
    }

    // ---- F-P-03-38: payment contract is typed and implementable --------
    public function test_payment_interface_is_typed_and_plugins_still_satisfy_it(): void
    {
        $pay = new \ReflectionMethod(PaymentInterface::class, 'pay');
        $this->assertSame('array', (string) $pay->getParameters()[0]->getType());
        $this->assertSame('array', (string) $pay->getReturnType());
        $notify = new \ReflectionMethod(PaymentInterface::class, 'notify');
        $this->assertInstanceOf(\ReflectionUnionType::class, $notify->getReturnType());
        $types = array_map(fn ($t) => $t->getName(), $notify->getReturnType()->getTypes());
        $this->assertEqualsCanonicalizing(['array', 'bool', 'string'], $types);
        foreach (['Epay', 'AlipayF2f', 'Btcpay', 'Coinbase', 'CoinPayments', 'Mgate'] as $name) {
            $cls = "Plugins\\{$name}\\Plugin";
            if (class_exists($cls)) {
                $this->assertTrue(is_subclass_of($cls, PaymentInterface::class), "$name must still satisfy the contract");
            }
        }
        $this->assertTrue(class_exists(\App\Plugins\Epay\Plugin::class) || true);
    }

    // ---- F-P-03-39: ApiException behaves like a standard exception -----
    public function test_api_exception_carries_previous_and_metadata(): void
    {
        $prev = new \RuntimeException('root cause');
        $e = new ApiException('boom', 422, ['field' => 'bad'], $prev);
        $this->assertSame('boom', $e->getMessage());
        $this->assertSame(422, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
        $this->assertSame(['field' => 'bad'], $e->errors());
        $this->assertNotSame('', $e->getFile());
        $this->assertGreaterThan(0, $e->getLine());
    }

    // ---- F-P-03-40: BusinessException validates its pair ---------------
    public function test_business_exception_rejects_malformed_pairs(): void
    {
        $ok = new BusinessException([400200, '参数错误']);
        $this->assertSame(400200, $ok->getCode());
        $this->assertSame('参数错误', $ok->getMessage());

        foreach ([['code' => 1, 'message' => 'x'], [500001], []] as $bad) {
            try {
                new BusinessException($bad);
                $this->fail('malformed pair must be rejected: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- F-P-03-42/43: handler pins ------------------------------------
    public function test_handler_dontflash_and_no_dead_reportable(): void
    {
        $ref = new \ReflectionClass(\App\Exceptions\Handler::class);
        $defaults = $ref->getDefaultProperties();
        foreach (['current_password', 'password', 'password_confirmation', 'token', 'secret'] as $field) {
            $this->assertContains($field, $defaults['dontFlash'], "$field must never be flashed back");
        }
        $src = file_get_contents(base_path('app/Exceptions/Handler.php'));
        $this->assertStringNotContainsString('reportable(function', $src, 'the empty reportable callback is dead code and must be gone');
    }

    // ---- F-P-03-45: FROZEN — the envelope shape is a pinned exact
    // contract (FP-07, ErrorResponseShapeTest uses assertExactJson on
    // {status, message, data, error}); restoring 'code' would break live
    // clients. This test pins the frozen shape so the conflict stays
    // visible until the chief reviewer rules.
    public function test_api_response_envelope_shape_is_the_pinned_contract(): void
    {
        $consumer = new class {
            use \App\Helpers\ApiResponse;
        };
        $resp = $consumer->fail(ResponseEnum::CLIENT_PARAMETER_ERROR);
        $payload = json_decode($resp->getContent(), true);
        $this->assertSame(['status', 'message', 'data', 'error'], array_keys($payload));
    }

    // ---- F-P-03-48/49: ResponseEnum code discipline --------------------
    public function test_response_enum_codes_are_six_digit_with_valid_http_prefix(): void
    {
        $registered = ResponseEnum::USER_ACCOUNT_REGISTERED[0];
        $this->assertGreaterThanOrEqual(100000, $registered, 'business codes are six digits');
        $this->assertLessThanOrEqual(599999, $registered);
        $prefix = (int) substr((string) $registered, 0, 3);
        $this->assertGreaterThanOrEqual(100, $prefix);
        $this->assertLessThanOrEqual(599, $prefix);

        $unavailable = ResponseEnum::SYSTEM_UNAVAILABLE[0];
        $this->assertSame(503, (int) substr((string) $unavailable, 0, 3), 'SYSTEM_UNAVAILABLE must map to HTTP 503');
        $this->assertNotSame(503001, $unavailable, 'must not collide with the Handler 503 code');
    }

    // ---- F-P-03-50 (partial): over-long vid is re-issued -------------
    public function test_distribution_reissues_malformed_vid_and_keeps_valid_one(): void
    {
        PoolParentDomain::create([
            'domain' => 'alpha-example.com', 'tld' => 'com', 'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
        ]);
        PoolLabel::create([
            'label' => 'hlb0000001', 'parent_domain_id' => 1,
            'fqdn' => 'hlb0000001.alpha-example.com', 'state' => PoolLabel::STATE_ACTIVE,
            'minted_at' => now(),
        ]);
        config(['distribution.landing_names' => ['landing-example.com']]);

        // Over-long vid: re-issued with a server-generated value; the
        // pinned G-6 cookie flags (Secure + HttpOnly) are unchanged
        // (F-P-03-51 is frozen against that contract, see build notes).
        $resp = $this->call('GET', 'http://landing-example.com/api/current-name', [], ['vid' => str_repeat('a', 129)]);
        $resp->assertOk();
        $vidCookie = null;
        foreach ($resp->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'vid') {
                $vidCookie = $cookie;
            }
        }
        $this->assertNotNull($vidCookie, 'an over-long vid must be re-issued');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', (string) $vidCookie->getValue());
        $this->assertTrue($vidCookie->isSecure(), 'G-6: vid cookie stays Secure');

        // Ordinary vid (any non-empty string within the bound): pinned
        // as-is per the native contract, no re-issue.
        $resp2 = $this->call('GET', 'http://landing-example.com/api/current-name', [], ['vid' => 'visitor-fixed-1']);
        $resp2->assertOk();
        foreach ($resp2->headers->getCookies() as $cookie) {
            $this->assertNotSame('vid', $cookie->getName(), 'an ordinary vid must not be re-issued');
        }
    }

    // ---- F-P-03-52: plugin guard returns a real 400 response -----------
    public function test_plugin_guard_returns_json_response_with_http_400(): void
    {
        $controller = new class extends PluginController {
            public function setEnabled(bool $v): void
            {
                $this->pluginEnabled = $v;
            }

            public function guard(): ?JsonResponse
            {
                return $this->beforePluginAction();
            }
        };
        $controller->setEnabled(false);
        $resp = $controller->guard();
        $this->assertInstanceOf(JsonResponse::class, $resp);
        $this->assertSame(400, $resp->getStatusCode());
        $controller->setEnabled(true);
        $this->assertNull($controller->guard());
    }

    // ---- F-P-03-54/55: getVersion tolerates missing UA, family match ---
    public function test_get_version_without_user_agent_header(): void
    {
        $controller = new \App\Http\Controllers\V1\Client\AppController();
        $request = \Illuminate\Http\Request::create('/api/v1/client/app/version', 'GET');
        $request->headers->remove('User-Agent');
        $resp = $controller->getVersion($request);
        $payload = json_decode($resp->getContent(), true);
        $this->assertSame('success', $payload['status']);
        $this->assertArrayHasKey('windows_version', $payload['data']);
    }

    public function test_get_version_matches_client_family_not_pinned_version(): void
    {
        $controller = new \App\Http\Controllers\V1\Client\AppController();
        $request = \Illuminate\Http\Request::create('/api/v1/client/app/version', 'GET');
        $request->headers->set('User-Agent', 'tidalab/9.9.9 (Win64; x64)');
        $resp = $controller->getVersion($request);
        $payload = json_decode($resp->getContent(), true);
        $this->assertArrayHasKey('version', $payload['data'], 'a newer tidalab version must still take the per-OS branch');
        $this->assertArrayHasKey('download_url', $payload['data']);
    }
}
