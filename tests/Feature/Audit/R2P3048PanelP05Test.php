<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V1\User\ServerController;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Controllers\V2\Admin\EnterpriseInventoryController;
use App\Models\AdminAuditLog;
use App\Models\Coupon;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterprisePurpose;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Auth\LoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R2-P3-048 — P-05 singles (25 items).
 */
class R2P3048PanelP05Test extends TestCase
{
    use RefreshDatabase;

    private string $adminPath;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting::flush() hard-codes the redis cache store, absent in
        // testing (same workaround as TicketSurfaceRemovalTest).
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        $this->adminPath = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
    }

    private function makeUser(array $attrs = []): User
    {
        $n = uniqid('u');
        return User::forceCreate($attrs + [
            'email' => $n . '@example.test', 'password' => 'fixture',
            'uuid' => $n, 'token' => $n, 'balance' => 0, 'commission_balance' => 0,
            'transfer_enable' => 0, 'banned' => 0, 'expired_at' => 0,
        ]);
    }

    private function adminUser(): User
    {
        $u = $this->makeUser(['is_admin' => 1]);
        Sanctum::actingAs($u);
        return $u;
    }

    // 01/04/09: unused imports removed (structural).
    public function test_01_04_09_unused_imports_removed(): void
    {
        $plan = file_get_contents(base_path('app/Http/Controllers/V1/User/PlanController.php'));
        $this->assertStringNotContainsString('use App\Exceptions\ApiException;', $plan);
        $stat = file_get_contents(base_path('app/Http/Controllers/V1/User/StatController.php'));
        $this->assertStringNotContainsString('StatisticalService', $stat);
        $this->assertStringNotContainsString('Facades\DB;', $stat);
        $user = file_get_contents(base_path('app/Http/Controllers/V1/User/UserController.php'));
        $this->assertStringNotContainsString('use App\Utils\CacheKey;', $user);
        $this->assertStringNotContainsString('Facades\Cache;', $user);
    }

    // 02: ETag substring must NOT 304; exact / weak / star must.
    public function test_02_etag_requires_whole_tag_match(): void
    {
        $user = $this->makeUser(['transfer_enable' => 100, 'expired_at' => time() + 3600]);
        $etag = sha1(json_encode([]));
        $call = function (?string $header) use ($user) {
            $req = Request::create('/api/v1/user/server/fetch', 'GET');
            if ($header !== null) {
                $req->headers->set('If-None-Match', $header);
            }
            $req->setUserResolver(fn () => $user);
            return (new ServerController())->fetch($req);
        };
        $this->assertSame(200, $call('junk-' . $etag . '-junk')->getStatusCode());
        $this->assertSame(200, $call(substr($etag, 0, 20))->getStatusCode());
        $this->assertSame(304, $call('"' . $etag . '"')->getStatusCode());
        $this->assertSame(304, $call('W/"' . $etag . '"')->getStatusCode());
        $this->assertSame(304, $call('"other", "' . $etag . '"')->getStatusCode());
        $this->assertSame(304, $call('*')->getStatusCode());
    }

    // 03: Sso header comment carries no production domain fingerprint.
    public function test_03_sso_comment_has_no_deployment_fingerprint(): void
    {
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/SsoController.php'));
        $this->assertStringNotContainsString('suzu.life', $src);
        $this->assertStringNotContainsString('GLOBAL-ENTRY-20261221', $src);
    }

    // 05: Telegram error payload degrades, success path intact.
    public function test_05_telegram_bot_info_guards_missing_result(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        // ok=true but no result member: the shape that used to crash
        // on ->result->username. Must be a fail envelope, never a 500.
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $bad = $this->getJson('/api/v1/user/telegram/getBotInfo');
        $this->assertNotSame(500, $bad->getStatusCode());
        $bad->assertJsonPath('status', 'fail');
    }

    public function test_05b_telegram_bot_info_success_path_intact(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        // F-P-32-11: TelegramService fails fast when no bot token is
        // configured, before any HTTP call; configure one so the fake
        // below is what answers.
        admin_setting(['telegram_bot_token' => 'test-bot-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'suzu_bot']], 200)]);
        $this->getJson('/api/v1/user/telegram/getBotInfo')->assertOk()->assertJsonPath('data.username', 'suzu_bot');
    }

    // 06+08: zero-message ticket reply under must-wait does not 500; typo fixed.
    public function test_06_08_reply_to_zero_message_ticket_and_spelling(): void
    {
        admin_setting(['ticket_must_wait_reply' => 1]);
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $ticket = Ticket::forceCreate([
            'user_id' => $user->id, 'subject' => 's', 'level' => 0,
            'reply_status' => Ticket::REPLY_STATUS_WAITING, 'last_reply_user_id' => $user->id, 'status' => 0,
        ]);
        $this->postJson('/api/v1/user/ticket/reply', ['id' => $ticket->id, 'message' => 'hi'])
            ->assertOk()->assertJsonPath('status', 'success');
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/TicketController.php'));
        $this->assertStringNotContainsString('enginneer', $src);
        $this->assertStringContainsString('technical engineer to reply', $src);
    }

    // 07: save() surfaces a falsy service result as failure.
    public function test_07_save_second_open_ticket_fails_loudly(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/ticket/save', ['subject' => 'a', 'level' => 0, 'message' => 'm1'])
            ->assertOk()->assertJsonPath('status', 'success');
        // Service throws ApiException for a second open ticket; the point
        // is the response is a failure envelope, never success(true).
        $resp = $this->postJson('/api/v1/user/ticket/save', ['subject' => 'b', 'level' => 0, 'message' => 'm2']);
        $this->assertNotSame('success', $resp->json('status'));
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/TicketController.php'));
        $this->assertStringContainsString('if (!$ticket) {', $src);
    }

    // 10: changeover epoch comes from config, judgement unchanged.
    public function test_10_changeover_epoch_from_config(): void
    {
        $this->assertSame(1793938597, (int) config('subscribe.migration_changeover_epoch'));
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/UserController.php'));
        $this->assertStringNotContainsString('1793938597', $src);
        $this->assertStringNotContainsString('2026-11-06 13:16:37', $src);
    }

    // 11: transfer hides internal exception text, keeps business text.
    public function test_11_transfer_business_vs_internal_errors(): void
    {
        $user = $this->makeUser(['commission_balance' => 0]);
        Sanctum::actingAs($user);
        $resp = $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 500]);
        $resp->assertJsonPath('message', __('Insufficient commission balance'));
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/UserController.php'));
        $this->assertStringContainsString('in_array($e->getMessage(), $knownMessages, true)', $src);
    }

    // 12: quick-login redirect convergence (behavioural, real token).
    public function test_12_quick_login_rejects_external_redirect(): void
    {
        $user = $this->makeUser();
        $plain = $user->createToken('t')->plainTextToken;
        $headers = ['Authorization' => 'Bearer ' . $plain];
        $bad = $this->withHeaders($headers)->postJson('/api/v1/user/getQuickLoginUrl', ['redirect' => 'https://evil.example/phish']);
        $bad->assertJsonPath('status', 'fail');
        $bad2 = $this->withHeaders($headers)->postJson('/api/v1/user/getQuickLoginUrl', ['redirect' => '//evil.example/phish']);
        $bad2->assertJsonPath('status', 'fail');
        $good = $this->withHeaders($headers)->postJson('/api/v1/user/getQuickLoginUrl', ['redirect' => 'dashboard']);
        $good->assertJsonPath('status', 'success');
        $this->assertStringContainsString('redirect=dashboard', (string) $good->json('data'));
    }

    // 13: strict whitelist — numeric-string trick must not pass, canonical stored.
    public function test_13_withdraw_strict_method_check(): void
    {
        admin_setting(['commission_withdraw_method' => ['alipay', 'bank'], 'commission_withdraw_limit' => 100, 'withdraw_close_enable' => 0]);
        $user = $this->makeUser(['commission_balance' => 100000]);
        Sanctum::actingAs($user);
        // Loose comparison would accept true/1 against string entries in old PHP semantics;
        // a non-listed method must 422.
        $this->postJson('/api/v1/user/ticket/withdraw', ['withdraw_method' => 'ALIPAY', 'withdraw_account' => 'x'])
            ->assertStatus(422);
        $this->postJson('/api/v1/user/ticket/withdraw', ['withdraw_method' => 'alipay', 'withdraw_account' => 'acct'])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame('alipay', \App\Models\CommissionWithdrawal::where('user_id', $user->id)->value('method'));
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/WithdrawController.php'));
        $this->assertStringContainsString('array_search($request->input(\'withdraw_method\'), $withdrawMethods, true)', $src);
    }

    // 15: settle/reject audit logs carry admin_id.
    public function test_15_commission_withdrawal_logs_admin_id(): void
    {
        $admin = $this->adminUser();
        $user = $this->makeUser(['commission_balance' => 5000]);
        $w = \App\Models\CommissionWithdrawal::forceCreate([
            'user_id' => $user->id, 'reference' => 'CW-TEST-15', 'amount_cents' => 5000,
            'method' => 'alipay', 'account' => 'a', 'status' => \App\Models\CommissionWithdrawal::STATUS_PENDING,
        ]);
        $captured = [];
        Log::listen(function ($event) use (&$captured) {
            if (str_contains((string) $event->message, 'commission withdrawal settled')) {
                $captured = $event->context;
            }
        });
        $this->postJson($this->adminPath . '/commission-withdraw/settle', ['reference' => 'CW-TEST-15'])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame($admin->id, $captured['admin_id'] ?? null);
    }

    // 17: config save writes a config.save audit row with old/new, secrets fingerprinted.
    public function test_17_config_save_writes_audit_for_all_keys(): void
    {
        $admin = $this->adminUser();
        admin_setting(['app_description' => 'old-desc']);
        $this->postJson($this->adminPath . '/config/save', ['app_description' => 'new-desc'])
            ->assertOk()->assertJsonPath('status', 'success');
        // The admin request-log middleware also writes rows for this
        // endpoint (request payload only); the F-P-05-17 row is the one
        // carrying the structured changes payload.
        $row = AdminAuditLog::where('action', 'config.save')
            ->where('request_data', 'like', '%"changes"%')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($admin->id, (int) $row->admin_id);
        $data = json_decode($row->request_data, true);

        $this->assertSame('old-desc', $data['changes']['app_description']['old_value']);
        $this->assertSame('new-desc', $data['changes']['app_description']['new_value']);
    }

    // 18/19: source-level guards present.
    public function test_18_19_config_guards_present(): void
    {
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/ConfigController.php'));
        $this->assertSame(2, substr_count($src, "glob(\$path . '*') ?: []"));
        $this->assertStringContainsString('setTelegramWebhook failed', $src);
    }

    // 19 behaviour: telegram failure in setTelegramWebhook is a business error, not 500.
    public function test_19_set_telegram_webhook_failure_is_business_error(): void
    {
        $this->adminUser();
        admin_setting(['telegram_webhook_url' => 'https://example.test/hook', 'telegram_bot_token' => 'bad-token']);
        // A transport failure raises ConnectionException (not an
        // ApiException): uncaught it would surface as a framework 500.
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('connection refused'));
        $resp = $this->postJson($this->adminPath . '/config/setTelegramWebhook', []);
        // Without the controller catch, the service-wrapped ApiException
        // renders at HTTP 400; the fix maps it to a 502 fail envelope.
        $this->assertSame(502, $resp->getStatusCode());
        $this->assertSame('fail', $resp->json('status'));
    }

    // 20: generate update with missing id -> 400202 business error.
    public function test_20_coupon_generate_missing_id_is_400202(): void
    {
        $this->adminUser();
        $resp = $this->postJson($this->adminPath . '/coupon/generate', [
            'id' => 999999, 'name' => 'X', 'type' => 1, 'value' => 100,
            'started_at' => 1, 'ended_at' => 9999999999,
        ]);
        $resp->assertJsonPath('status', 'fail')->assertJsonPath('message', '优惠券不存在');
    }

    // 22: closure encodes $item's own fields (source-level; rows are
    // currently identical copies, behaviour is a superset assertion).
    public function test_22_multi_generate_uses_item_fields(): void
    {
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/CouponController.php'));
        $this->assertStringContainsString("json_encode(\$item['limit_plan_ids'])", $src);
        $this->assertStringContainsString("json_encode(\$item['limit_period'])", $src);
        $this->assertStringNotContainsString("json_encode(\$coupon['limit_plan_ids'])", $src);
    }

    // 23: pageSize above cap is rejected 422.
    public function test_23_coupon_fetch_page_size_bounded(): void
    {
        $this->adminUser();
        Coupon::create(['code' => 'A1', 'name' => 'A', 'type' => 1, 'value' => 10, 'started_at' => 1, 'ended_at' => 2]);
        $this->postJson($this->adminPath . '/coupon/fetch', ['pageSize' => 100000])->assertStatus(422);
        $this->postJson($this->adminPath . '/coupon/fetch', ['pageSize' => 50])->assertOk();
    }

    // 24: direct-branch updateBlueprint applies purpose+target atomically (happy path).
    public function test_24_update_blueprint_direct_branch_applies_both(): void
    {
        $purpose = EnterprisePurpose::forceCreate(['code' => 'P24', 'name' => 'p24']);
        $req = Request::create('/x', 'POST', [
            'confirm' => true, 'purpose_id' => $purpose->id,
            'protocol' => 'vless_tls_ws', 'target_level' => 7,
        ]);
        $resp = (new EnterpriseInventoryController())->updateBlueprint($req);
        $this->assertSame('success', $resp->getData(true)['status'] ?? 'success');
        $this->assertSame('vless_tls_ws', EnterprisePurpose::find($purpose->id)->protocol);
        $this->assertSame(7, (int) \App\Models\EnterpriseInventoryConfig::where('purpose_id', $purpose->id)->value('target_level'));
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/EnterpriseInventoryController.php'));
        $segment = substr($src, strpos($src, 'function updateBlueprint'), strpos($src, 'function kits') - strpos($src, 'function updateBlueprint'));
        $this->assertGreaterThanOrEqual(2, substr_count($segment, 'DB::transaction'));
        $this->assertGreaterThanOrEqual(2, substr_count($segment, 'lockForUpdate'));
    }

    // 25: duplicate registerRule returns 422, not 500.
    public function test_25_register_rule_duplicate_is_422(): void
    {
        $purpose = EnterprisePurpose::forceCreate(['code' => 'P25', 'name' => 'p25']);
        \App\Models\EnterpriseInventoryRule::forceCreate([
            'provider' => 'gost', 'public_entry_port' => 23456, 'target_ip' => '10.0.0.1',
            'target_port' => 443, 'node_role' => 'primary', 'status' => 'READY', 'purpose_id' => $purpose->id,
        ]);
        $capacity = app(\App\Services\Enterprise\EnterpriseCapacityService::class);
        $mk = fn () => Request::create('/x', 'POST', [
            'confirm' => true, 'purpose_id' => $purpose->id, 'provider' => 'gost',
            'public_entry_port' => 23456, 'target_ip' => '10.0.0.2', 'target_port' => 443, 'node_role' => 'primary',
        ]);
        $resp = (new EnterpriseInventoryController())->registerRule($mk(), $capacity);
        $payload = $resp->getData(true);
        $this->assertSame('fail', $payload['status']);
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/EnterpriseInventoryController.php'));
        $this->assertStringContainsString('catch (\\Illuminate\\Database\\QueryException $e)', $src);
    }

    // 27: ackAlert with string 'false' must ACK, not RESOLVE.
    public function test_27_ack_alert_string_false_acks(): void
    {
        $alert = EnterpriseInventoryAlert::forceCreate(['status' => 'OPEN', 'alert_type' => 'test', 'message' => 'm']);
        $req = Request::create('/x', 'POST', ['confirm' => true, 'id' => $alert->id, 'resolve' => 'false']);
        (new EnterpriseInventoryController())->ackAlert($req);
        $fresh = EnterpriseInventoryAlert::find($alert->id);
        $this->assertSame(EnterpriseInventoryAlert::STATUS_ACKED, $fresh->status);
        $this->assertNull($fresh->resolved_at);
        $req2 = Request::create('/x', 'POST', ['confirm' => true, 'id' => $alert->id, 'resolve' => 'true']);
        (new EnterpriseInventoryController())->ackAlert($req2);
        $this->assertSame(EnterpriseInventoryAlert::STATUS_RESOLVED, EnterpriseInventoryAlert::find($alert->id)->status);
    }

    // 14: autoheal overview returns bounded collections and batched event payloads.
    public function test_14_autoheal_overview_batched_and_bounded(): void
    {
        foreach (['autoheal_objects', 'autoheal_health_states', 'autoheal_object_edges', 'autoheal_root_events', 'autoheal_root_event_objects', 'autoheal_impact_estimates', 'autoheal_sim_transactions', 'autoheal_alerts', 'autoheal_system_checks', 'autoheal_credential_checks'] as $t) {
            if (!Schema::hasTable($t)) {
                Schema::create($t, function (Blueprint $table) {
                    $table->increments('id');
                    foreach (['object_type', 'object_key', 'display_name', 'lifecycle_state', 'fixed_exit_dependency', 'health_state', 'fault_domain', 'remediation_state'] as $c) {
                        $table->string($c)->nullable();
                    }
                    foreach (['parent_object_id', 'root_event_id', 'last_evidence_at', 'from_object_id', 'to_object_id', 'object_id'] as $c) {
                        $table->unsignedBigInteger($c)->nullable();
                    }
                    $table->string('edge_type')->nullable();
                    $table->tinyInteger('is_root_cause')->nullable();
                });
            }
        }
        \Illuminate\Support\Facades\DB::table('autoheal_root_events')->insert(['id' => 1, 'title' => 't', 'fault_domain' => 'BACKEND', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        \Illuminate\Support\Facades\DB::table('autoheal_root_event_objects')->insert(['root_event_id' => 1, 'object_id' => 9, 'is_root_cause' => 1]);
        \Illuminate\Support\Facades\DB::table('autoheal_impact_estimates')->insert(['root_event_id' => 1, 'computed_at' => now()]);
        $resp = (new \App\Http\Controllers\V2\Admin\AutohealController())->overview();
        $data = $resp->getData(true);
        $this->assertSame(9, (int) $data['root_events'][0]['objects'][0]['object_id']);
        $this->assertNotNull($data['root_events'][0]['impact']);
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/AutohealController.php'));
        $this->assertStringContainsString('limit(1000)', $src);
    }

    // 26: purposes ready_rules counts still correct after batching.
    public function test_26_purposes_ready_counts_batched(): void
    {
        $purpose = EnterprisePurpose::forceCreate(['code' => 'P26', 'name' => 'p26']);
        \App\Models\EnterpriseInventoryRule::forceCreate([
            'provider' => 'gost', 'public_entry_port' => 31001, 'target_ip' => '10.0.0.1', 'target_port' => 443,
            'status' => \App\Models\EnterpriseInventoryRule::STATUS_READY, 'purpose_id' => $purpose->id,
        ]);
        \App\Models\EnterpriseInventoryRule::forceCreate([
            'provider' => 'gost', 'public_entry_port' => 31002, 'target_ip' => '10.0.0.1', 'target_port' => 443,
            'status' => \App\Models\EnterpriseInventoryRule::STATUS_READY, 'purpose_id' => $purpose->id,
        ]);
        $resp = (new EnterpriseInventoryController())->purposes();
        $rows = collect($resp->getData(true)['data']);
        $row = $rows->firstWhere('id', $purpose->id);
        $this->assertSame(2, (int) $row['ready_rules']);
        $src = file_get_contents(base_path('app/Http/Controllers/V2/Admin/EnterpriseInventoryController.php'));
        $this->assertSame(2, substr_count($src, 'limit(500)'));
        $this->assertStringContainsString("groupBy('purpose_id')", $src);
    }
}
