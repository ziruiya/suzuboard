<?php

namespace Tests\Feature\Audit;

use App\Http\Kernel;
use App\Http\Middleware\Client;
use App\Http\Middleware\Language;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RequestLog;
use App\Http\Middleware\TrustProxies;
use App\Http\Requests\Admin\ConfigSave;
use App\Http\Requests\Admin\CouponGenerate;
use App\Http\Requests\Admin\KnowledgeCategorySave;
use App\Http\Requests\Admin\KnowledgeCategorySort;
use App\Http\Requests\Admin\KnowledgeSave;
use App\Http\Requests\Admin\KnowledgeSort;
use App\Http\Requests\Admin\MailSend;
use App\Http\Requests\Admin\NoticeSave;
use App\Http\Requests\Admin\OrderAssign;
use App\Http\Requests\Admin\OrderFetch;
use App\Http\Requests\Admin\OrderUpdate;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Log3\DestlogHash;
use App\Services\Log3\EntryMappingResolver;
use App\WebSocket\NodeWorker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * R2-P3-053 (P-10 singles, 37 ids): Log3Destlog / Machine / Relay /
 * Server controllers, Kernel + middleware, Admin FormRequests.
 */
class R2P3053P10PanelTest extends TestCase
{
    use RefreshDatabase;

    private ServerMachine $machine;
    private Server $node;
    private object $mapping;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        // Same environmental workaround as AuditTailFixesTest: the
        // Setting singleton hardcodes the redis cache store, which does
        // not exist in the test environment (no ext-redis on this Mac).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeLog3Fixtures(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
        $this->machine = ServerMachine::query()->create([
            'name' => 'P10 fixture', 'token' => 'p10-machine-token', 'is_active' => true,
        ]);
        $this->node = Server::query()->create([
            'name' => 'P10 node', 'type' => 'vless', 'host' => 'p10.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => 1,
            'enabled' => true, 'rate' => 1,
        ]);
        $this->node->forceFill(['machine_id' => $this->machine->id])->save();
        $this->mapping = app(EntryMappingResolver::class)->register([
            'mapping_version' => 'entry-v1',
            'entry_kind' => 'relay_machine',
            'machine_id' => $this->machine->id,
            'group_key' => 'A',
            'alias_set' => ['node_ids' => [$this->node->id]],
            'effective_from' => '2026-12-01 09:00:00',
            'effective_to' => null,
        ]);
    }

    private function issueFreeze(string $eventRef, string $userIds = '[123]'): int
    {
        return DB::table('log3_freeze_commands')->insertGetId([
            'event_ref' => $eventRef, 'entry_mapping_id' => $this->mapping->id,
            'entry_mapping_version' => 'entry-v1', 'machine_id' => $this->machine->id,
            'node_id' => $this->node->id, 'user_ids' => $userIds,
            'window_start_utc' => '2026-12-02 11:00:00', 'window_end_utc' => '2026-12-02 12:00:00',
            'reason' => 'investigation', 'issued_by' => 'admin', 'status' => 'pending',
            'created_at' => now('UTC')->toDateTimeString(), 'updated_at' => now('UTC')->toDateTimeString(),
        ]);
    }

    private function log3Row(array $overrides = []): array
    {
        return array_merge([
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'node_id' => $this->node->id,
            'user_id' => 123,
            'agent_generation' => 7,
            'dest_domain' => 'dest.example',
            'dest_ip' => '203.0.113.8',
            'dest_port' => 443,
            'fact_source' => 'requested_domain',
            'sessions' => 4,
            'established' => 3,
            'dial_fail' => 1,
            'bytes_up' => 100,
            'bytes_down' => 200,
            'evidence_quality' => 1,
            'overflow' => false,
            'omitted_count' => 0,
            'category' => '',
        ], $overrides);
    }

    private function slicePayload(int $commandId, array $rows): array
    {
        return [
            'machine_id' => $this->machine->id,
            'token' => $this->machine->token,
            'command_id' => $commandId,
            'node_id' => $this->node->id,
            'agent_generation' => 7,
            'entry_mapping_id' => $this->mapping->id,
            'window_start_utc' => '2026-12-02T11:00:00Z',
            'window_end_utc' => '2026-12-02T12:00:00Z',
            'row_count' => count($rows),
            'sha256' => DestlogHash::forRows($rows),
            'rows' => $rows,
        ];
    }

    // F-P-10-01: chunked insert — many rows, few INSERT statements.
    public function test_01_ingest_inserts_rows_in_chunks(): void
    {
        $this->makeLog3Fixtures();
        $commandId = $this->issueFreeze('chunked');
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $rows[] = $this->log3Row(['dest_domain' => "dest{$i}.example"]);
        }
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts): void {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'log3_evidence_rows')) {
                $inserts++;
            }
        });
        $this->postJson('/api/v2/diagnostics/destlog/slices', $this->slicePayload($commandId, $rows))
            ->assertOk()->assertJsonPath('hash_ok', true);
        $this->assertDatabaseCount('log3_evidence_rows', 12);
        $this->assertLessThanOrEqual(2, $inserts, 'evidence rows must be inserted in chunks, not one INSERT per row');
    }

    // F-P-10-02: ack detail bounded.
    public function test_02_ack_detail_has_max_length(): void
    {
        $this->makeLog3Fixtures();
        $commandId = $this->issueFreeze('ack-detail');
        $base = '/api/v2/diagnostics/destlog/commands/' . $commandId . '/ack';
        $auth = ['machine_id' => $this->machine->id, 'token' => $this->machine->token];
        $this->postJson($base, $auth + ['status' => 'failed', 'detail' => str_repeat('x', 2001)])
            ->assertStatus(422);
        $this->postJson($base, $auth + ['status' => 'failed', 'detail' => str_repeat('x', 200)])
            ->assertOk()->assertJsonPath('status', 'failed');
    }

    // F-P-10-03: corrupt stored user_ids degrades instead of 500.
    public function test_03_commands_degrades_on_corrupt_user_ids(): void
    {
        $this->makeLog3Fixtures();
        $this->issueFreeze('corrupt', 'not-json{');
        $response = $this->getJson('/api/v2/diagnostics/destlog/commands?machine_id=' . $this->machine->id
            . '&token=' . $this->machine->token);
        $response->assertOk()->assertJsonCount(1, 'commands');
        $this->assertSame([], $response->json('commands.0.user_ids'));
    }

    // F-P-10-04: dest_ip must be an IP literal.
    public function test_04_ingest_rejects_non_ip_dest_ip(): void
    {
        $this->makeLog3Fixtures();
        $commandId = $this->issueFreeze('bad-ip');
        $rows = [$this->log3Row(['dest_ip' => 'not-an-ip'])];
        $this->postJson('/api/v2/diagnostics/destlog/slices', $this->slicePayload($commandId, $rows))
            ->assertOk()->assertJsonPath('hash_ok', false);
        $this->assertDatabaseCount('log3_evidence_rows', 0);
    }

    private function makeMachine(): ServerMachine
    {
        return ServerMachine::create(['name' => 'm', 'token' => 'machine-token', 'is_active' => true]);
    }

    // F-P-10-05: status() authenticates before validating.
    public function test_05_machine_status_authenticates_first(): void
    {
        $machine = $this->makeMachine();
        // Wrong token + invalid payload: auth failure (403), not 422 —
        // the payload schema must not be probeable pre-auth.
        $this->postJson('/api/v2/server/machine/status', [
            'machine_id' => $machine->id, 'token' => 'wrong-token', 'cpu' => 'not-a-number',
        ])->assertStatus(403);
        // Valid credentials + invalid payload: validation still runs (422).
        $this->postJson('/api/v2/server/machine/status', [
            'machine_id' => $machine->id, 'token' => 'machine-token', 'cpu' => 'not-a-number',
        ])->assertStatus(422);
        // Valid credentials + valid payload succeeds.
        $this->postJson('/api/v2/server/machine/status', [
            'machine_id' => $machine->id, 'token' => 'machine-token',
            'cpu' => 10, 'mem' => ['total' => 100, 'used' => 50],
        ])->assertOk()->assertJson(['data' => true]);
    }

    // F-P-10-07: relay ack/traffic authenticate first and bound free text.
    public function test_07_relay_authenticates_first_and_bounds_fields(): void
    {
        $machine = $this->makeMachine();
        $this->postJson('/api/v2/server/machine/relay/ack', [
            'machine_id' => $machine->id, 'token' => 'wrong-token',
            'version' => 1, 'hash' => str_repeat('h', 500), 'applied' => true,
        ])->assertStatus(403);
        $this->postJson('/api/v2/server/machine/relay/ack', [
            'machine_id' => $machine->id, 'token' => 'machine-token',
            'version' => 1, 'hash' => str_repeat('h', 129), 'applied' => true,
        ])->assertStatus(422);
        $this->postJson('/api/v2/server/machine/relay/traffic', [
            'machine_id' => $machine->id, 'token' => 'machine-token',
            'batches' => [[
                'rule_code' => str_repeat('r', 129), 'boot_id' => 'b1', 'seq' => 0,
                'period_start' => 1, 'period_end' => 2, 'bytes_in' => 0, 'bytes_out' => 0,
            ]],
        ])->assertStatus(422);
    }

    // F-P-10-08: handshake ws_url prefers the configured app host.
    public function test_08_handshake_uses_configured_app_host_not_request_host(): void
    {
        admin_setting(['server_token' => 'server-token', 'server_ws_enable' => 1]);
        config()->set('app.url', 'https://panel.example.test');
        Cache::put(NodeWorker::HEARTBEAT_CACHE_KEY, time(), 60);
        $response = $this->postJson('/api/v2/server/handshake', ['token' => 'server-token']);
        $response->assertOk();
        $this->assertSame('ws://panel.example.test/ws', $response->json('websocket.ws_url'));
    }

    private function makeServerNode(): Server
    {
        return Server::create([
            'name' => 'test-node', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
    }

    // F-P-10-09: report() bounds payload segments at the HTTP entry.
    public function test_09_report_bounds_payload_segments(): void
    {
        admin_setting(['server_token' => 'server-token', 'server_ws_enable' => 0]);
        $server = $this->makeServerNode();
        $base = ['token' => 'server-token', 'node_id' => $server->id];
        $this->postJson('/api/v2/server/report', $base + ['traffic' => [123 => [1, 2, 3]]])
            ->assertStatus(422);
        $this->postJson('/api/v2/server/report', $base + ['status' => array_fill(0, 101, 1)])
            ->assertStatus(422);
        $this->postJson('/api/v2/server/report', $base + ['traffic' => [123 => [10, 20]]])
            ->assertOk()->assertJson(['data' => true]);
    }

    // F-P-10-10: kernel groups carry no commented-out stock stack.
    public function test_10_kernel_groups_have_no_commented_stock_stack(): void
    {
        $src = file_get_contents(app_path('Http/Kernel.php'));
        $section = $this->groupsSection($src);
        $this->assertStringNotContainsString('EncryptCookies', $section);
        $this->assertStringNotContainsString('StartSession', $section);
        $this->assertStringNotContainsString('ThrottleRequests', $section);
        $kernel = new Kernel($this->app, $this->app['router']);
        $groups = (new \ReflectionClass($kernel))->getProperty('middlewareGroups')->getValue($kernel);
        $this->assertSame([\App\Http\Middleware\ApplyRuntimeSettings::class], $groups['web']);
    }

    private function groupsSection(string $src): string
    {
        $start = strpos($src, 'protected $middlewareGroups');
        $end = strpos($src, 'protected $middlewareAliases');
        return substr($src, $start, $end - $start);
    }

    // F-P-10-11 / 19 / 25: dead imports removed; F-P-10-20: live-path note.
    public function test_11_19_20_25_dead_imports_and_live_note(): void
    {
        $admin = file_get_contents(app_path('Http/Middleware/Admin.php'));
        $this->assertStringNotContainsString('use App\Exceptions\ApiException;', $admin);
        $serverMw = file_get_contents(app_path('Http/Middleware/Server.php'));
        $this->assertStringNotContainsString('use App\Support\TokenMatcher;', $serverMw);
        $this->assertStringContainsString('still a LIVE path', $serverMw);
        $user = file_get_contents(app_path('Http/Middleware/User.php'));
        $this->assertStringNotContainsString('Facades\Cache', $user);
    }

    // F-P-10-12: redirectTo is a plain null (API panel).
    public function test_12_authenticate_redirect_to_is_null(): void
    {
        $mw = new \App\Http\Middleware\Authenticate($this->app['auth']);
        $method = new \ReflectionMethod($mw, 'redirectTo');
        $method->setAccessible(true);
        $request = Request::create('/api/test', 'GET');
        $this->assertNull($method->invoke($mw, $request));
    }

    // F-P-10-13: getVersion exclusion matches the exact route only.
    public function test_13_client_counts_routes_that_only_contain_getversion_substring(): void
    {
        $mw = new Client();
        $method = new \ReflectionMethod($mw, 'isSubscriptionDocumentRoute');
        $method->setAccessible(true);
        $mk = function (string $uri) {
            $request = Request::create('/' . $uri, 'GET');
            $route = new Route(['GET'], $uri, []);
            $request->setRouteResolver(fn () => $route);
            return $request;
        };
        $this->assertFalse($method->invoke($mw, $mk('app/getVersion')));
        $this->assertTrue($method->invoke($mw, $mk('app/getVersionExtra')));
        $this->assertTrue($method->invoke($mw, $mk('client/{token}')));
    }

    // F-P-10-14: unsupported Content-Language is ignored.
    public function test_14_language_middleware_whitelists_locales(): void
    {
        $mw = new Language();
        $run = function (?string $locale) use ($mw) {
            app()->setLocale('zh-CN');
            $request = Request::create('/', 'GET');
            if ($locale !== null) {
                $request->headers->set('Content-Language', $locale);
            }
            $mw->handle($request, fn () => response('ok'));
            return app()->getLocale();
        };
        $this->assertSame('en-US', $run('en-US'));
        $this->assertSame('zh-CN', $run('xx-INVALID'));
        $this->assertSame('zh-CN', $run('../../etc/passwd'));
    }

    // F-P-10-15+17+18: RequestLog masks reason, uses sanctum, survives bad UTF-8.
    public function test_15_17_18_request_log_masks_reason_and_survives_invalid_utf8(): void
    {
        $mw = new RequestLog();
        $uri = $mw->sanitizeUri('/api/v2/x?reason=top-secret-reason&foo=bar');
        $this->assertStringNotContainsString('top-secret-reason', $uri);
        $this->assertStringContainsString('foo=bar', $uri);

        $admin = User::forceCreate([
            'email' => 'admin-p10@example.test', 'password' => bcrypt('password'),
            'uuid' => \Illuminate\Support\Str::uuid()->toString(), 'token' => \Illuminate\Support\Str::random(32),
            'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 1, 'is_staff' => 0,
            'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
        ]);
        $request = Request::create('/api/v2/secure/user/update', 'POST', [
            'note' => "bad-\xB1\x31-utf8",
            'name' => 'kept',
        ]);
        $request->setUserResolver(fn () => $admin);
        $route = new Route(['POST'], 'api/v2/{secure}/user/update', []);
        $route->name('x.update');
        $request->setRouteResolver(fn () => $route);
        $mw->handle($request, fn () => response()->json(['ok' => true]));
        $row = DB::table('v2_admin_audit_log')->latest('id')->first();
        if ($row === null) {
            $row = DB::table('admin_audit_logs')->latest('id')->first();
        }
        $this->assertNotNull($row, 'audit row must be written');
        $this->assertIsString($row->request_data);
        $this->assertNotSame('', $row->request_data);
        $decoded = json_decode($row->request_data, true);
        $this->assertIsArray($decoded);
        $this->assertSame('kept', $decoded['name']);
    }

    // F-P-10-16: authenticated redirect no longer targets /home.
    public function test_16_redirect_if_authenticated_targets_root(): void
    {
        $user = new User(['email' => 'u@example.test']);
        Auth::guard('web')->setUser($user);
        $mw = new RedirectIfAuthenticated();
        $response = $mw->handle(Request::create('/', 'GET'), fn () => response('next'));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertContains($response->headers->get('Location'), ['http://localhost', 'http://localhost/']);
        $this->assertStringNotContainsString('/home', (string) $response->headers->get('Location'));
    }

    // F-P-10-21: ServerV2 classifies exactly once (structural).
    public function test_21_server_v2_classifies_once(): void
    {
        $src = file_get_contents(app_path('Http/Middleware/ServerV2.php'));
        $this->assertSame(1, substr_count($src, 'NodeCredentialService::classify'));
    }

    // F-P-10-23+24: TrustProxies degrades without the generated file and
    // no longer trusts whole private ranges or X-Forwarded-Host.
    public function test_23_24_trust_proxies_scope(): void
    {
        $mw = new TrustProxies();
        $ref = new \ReflectionClass($mw);
        $proxies = $ref->getProperty('proxies')->getValue($mw);
        $this->assertContains('127.0.0.0/8', $proxies);
        $this->assertContains('5.9.71.119/32', $proxies); // generated Bunny file merged
        $this->assertNotContains('10.0.0.0/8', $proxies);
        $this->assertNotContains('192.168.0.0/16', $proxies);
        $headers = $ref->getProperty('headers')->getValue($mw);
        $this->assertSame(0, $headers & Request::HEADER_X_FORWARDED_HOST);
        $this->assertNotSame(0, $headers & Request::HEADER_X_FORWARDED_FOR);
    }

    private function validateWith(object $formRequest, array $data): \Illuminate\Validation\Validator
    {
        $request = $formRequest::create('/', 'POST', $data);
        $this->app->instance('request', $request);
        // Rebind the form request's data by creating it from the request.
        $validator = Validator::make($data, $request->rules());
        if (method_exists($request, 'withValidator')) {
            $request->withValidator($validator);
        }
        return $validator;
    }

    // F-P-10-26: deployment-specific bot handle removed from source.
    public function test_26_config_save_has_no_deployment_fingerprint(): void
    {
        $src = file_get_contents(app_path('Http/Requests/Admin/ConfigSave.php'));
        $this->assertStringNotContainsString('suzucs_bot', $src);
        $this->assertStringNotContainsString('ticket-bridge', $src);
    }

    // F-P-10-27+28: ConfigSave credential fields typed; commission sums bounded.
    public function test_27_28_config_save_rules(): void
    {
        $rules = ConfigSave::RULES;
        $this->assertStringContainsString('integer', $rules['email_port']);
        $this->assertStringContainsString('url', $rules['windows_download_url']);
        $this->assertStringContainsString('string', $rules['telegram_bot_token']);
        $this->assertStringContainsString('url', $rules['subscribe_url']);

        $req = new ConfigSave();
        $v = $this->validateWith($req, ['commission_distribution_l1' => 60, 'commission_distribution_l2' => 50]);
        $this->assertTrue($v->fails(), 'distribution sum over 100 must fail');
        $v2 = $this->validateWith($req, ['commission_distribution_l1' => 60, 'commission_distribution_l2' => 40]);
        $this->assertFalse($v2->fails());
        $v3 = $this->validateWith($req, ['invite_commission' => -5]);
        $this->assertTrue($v3->fails());
        $v4 = $this->validateWith($req, ['email_port' => 'not-a-port']);
        $this->assertTrue($v4->fails());
    }

    // F-P-10-29: coupon bounds (money path).
    public function test_29_coupon_generate_bounds(): void
    {
        $mk = fn (array $data) => $this->validateWith(new CouponGenerate(), array_merge([
            'name' => 'c', 'type' => 1, 'value' => 100, 'started_at' => 100, 'ended_at' => 200,
        ], $data));
        $this->assertTrue($mk(['generate_count' => 0])->fails());
        $this->assertTrue($mk(['generate_count' => -3])->fails());
        $this->assertFalse($mk(['generate_count' => 5])->fails());
        $this->assertTrue($mk(['value' => -1])->fails());
        $this->assertTrue($mk(['type' => 2, 'value' => 101])->fails());
        $this->assertFalse($mk(['type' => 2, 'value' => 100])->fails());
        $this->assertTrue($mk(['ended_at' => 50])->fails());
        $this->assertTrue($mk(['limit_use' => -1])->fails());
    }

    // F-P-10-30..33: knowledge requests converge types.
    public function test_30_33_knowledge_requests(): void
    {
        $this->assertTrue($this->validateWith(new KnowledgeCategorySave(), ['name' => ['x'], 'language' => 'zh-CN'])->fails());
        $this->assertFalse($this->validateWith(new KnowledgeCategorySave(), ['name' => 'n', 'language' => 'zh-CN'])->fails());
        $this->assertTrue($this->validateWith(new KnowledgeCategorySort(), ['knowledge_category_ids' => ['a']])->fails());
        $this->assertFalse($this->validateWith(new KnowledgeCategorySort(), ['knowledge_category_ids' => [1, 2]])->fails());
        $this->assertTrue($this->validateWith(new KnowledgeSort(), ['knowledge_ids' => [0]])->fails());
        $this->assertFalse($this->validateWith(new KnowledgeSort(), ['knowledge_ids' => [3]])->fails());
        // category is a NAME string per the v2_knowledge schema.
        $this->assertFalse($this->validateWith(new KnowledgeSave(), [
            'category' => '入门', 'language' => 'zh-CN', 'title' => 't', 'body' => 'b',
        ])->fails());
        $this->assertTrue($this->validateWith(new KnowledgeSave(), [
            'category' => ['x'], 'language' => 'zh-CN', 'title' => 't', 'body' => 'b',
        ])->fails());
    }

    // F-P-10-34: mail receivers must be emails.
    public function test_34_mail_send_receivers_are_emails(): void
    {
        $base = ['type' => 1, 'subject' => 's', 'content' => 'c'];
        $this->assertTrue($this->validateWith(new MailSend(), $base + ['receiver' => ['not-an-email']])->fails());
        $this->assertFalse($this->validateWith(new MailSend(), $base + ['receiver' => ['a@example.test']])->fails());
        $this->assertTrue($this->validateWith(new MailSend(), array_merge($base, ['subject' => ['x']]))->fails());
    }

    // F-P-10-35: notice fields converge types.
    public function test_35_notice_save_types(): void
    {
        $this->assertTrue($this->validateWith(new NoticeSave(), ['title' => ['x'], 'content' => 'c'])->fails());
        $this->assertTrue($this->validateWith(new NoticeSave(), ['title' => 't', 'content' => 'c', 'tags' => [123]])->fails());
        $this->assertFalse($this->validateWith(new NoticeSave(), ['title' => 't', 'content' => 'c', 'tags' => ['a']])->fails());
    }

    // F-P-10-36: plan_id must exist (money-adjacent assign path).
    public function test_36_order_assign_plan_must_exist(): void
    {
        $plan = Plan::create([
            'group_id' => 1, 'transfer_enable' => 1024, 'name' => 'p', 'show' => 1, 'sort' => 1,
            'renew' => 1, 'content' => 'x', 'month_price' => 100,
        ]);
        $base = ['email' => 'a@example.test', 'total_amount' => 100, 'period' => 'month_price'];
        $this->assertTrue($this->validateWith(new OrderAssign(), $base + ['plan_id' => 999999])->fails());
        $this->assertFalse($this->validateWith(new OrderAssign(), $base + ['plan_id' => $plan->id])->fails());
        $this->assertTrue($this->validateWith(new OrderAssign(), $base + ['plan_id' => 'abc'])->fails());
    }

    // F-P-10-37: filter body + value bounded.
    public function test_37_order_fetch_filter_value_bounded(): void
    {
        $ok = ['filter' => [['key' => 'email', 'condition' => '=', 'value' => 'a@example.test']]];
        $this->assertFalse($this->validateWith(new OrderFetch(), $ok)->fails());
        $bad = ['filter' => [['key' => 'email', 'condition' => '=', 'value' => ['x']]]];
        $this->assertTrue($this->validateWith(new OrderFetch(), $bad)->fails());
        $long = ['filter' => [['key' => 'email', 'condition' => '=', 'value' => str_repeat('v', 256)]]];
        $this->assertTrue($this->validateWith(new OrderFetch(), $long)->fails());
        $notArray = ['filter' => 'nope'];
        $this->assertTrue($this->validateWith(new OrderFetch(), $notArray)->fails());
    }

    // F-P-10-38: empty update body no longer passes.
    public function test_38_order_update_requires_a_field(): void
    {
        $this->assertTrue($this->validateWith(new OrderUpdate(), [])->fails());
        $this->assertFalse($this->validateWith(new OrderUpdate(), ['status' => 1])->fails());
        $this->assertFalse($this->validateWith(new OrderUpdate(), ['commission_status' => 0])->fails());
    }
}
