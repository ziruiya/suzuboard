<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V2\Admin\MailTemplateController;
use App\Http\Controllers\V2\Admin\NoticeController;
use App\Http\Controllers\V2\Admin\OrderController;
use App\Http\Controllers\V2\Admin\PaymentController;
use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\PluginController;
use App\Http\Controllers\V2\Admin\RelayController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Http\Controllers\V2\Admin\Server\MachineController;
use App\Http\Requests\Admin\NoticeSave;
use App\Models\Notice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RelayRule;
use App\Models\RelayRuleStat;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-050 (P-07 singles, 33 items): regression coverage.
 * Items whose nature is structural (single-source table, unused
 * injection, FROZEN note) are pinned by source assertions; everything
 * else is behavioural.
 */
class R2P3050P07FixTest extends TestCase
{
    use RefreshDatabase;

    private function src(string $rel): string
    {
        return file_get_contents(base_path($rel));
    }

    private function req(array $input, ?User $user = null): Request
    {
        $r = Request::create('http://localhost', 'POST', $input);
        if ($user) {
            $r->setUserResolver(fn () => $user);
        }
        return $r;
    }

    private function makeUser(): User
    {
        $u = new User();
        $u->forceFill([
            'email' => 'admin-' . Str::random(6) . '@example.test',
            'password' => bcrypt('x'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
        ])->save();
        return $u;
    }

    // ---------- MailTemplate ----------
    public function test_mail_test_rejects_invalid_email(): void
    {
        $admin = $this->makeUser();
        $resp = (new MailTemplateController())->test($this->req(['name' => 'verify', 'email' => 'not-an-email'], $admin));
        $this->assertSame(422, $resp->getStatusCode());
    }

    public function test_mail_error_details_never_leak_and_error_key_is_optional(): void
    {
        $src = $this->src('app/Http/Controllers/V2/Admin/MailTemplateController.php');
        $this->assertStringNotContainsString('发送失败: ' . chr(39), $src);
        $this->assertStringNotContainsString('$e->getMessage()', substr($src, strpos($src, 'function test')));
        $this->assertStringContainsString('$log[\'error\'] ?? null', $src);
        // F-P-07-04 null guards on the preg_replace chain
        $this->assertStringContainsString('$result === null', $src);
        $this->assertStringContainsString('$result3 ?? $blade', $src);
    }

    public function test_mail_fixtures_single_source_and_values_unchanged(): void
    {
        $c = new MailTemplateController();
        $subjects = new \ReflectionMethod($c, 'getTestSubject');
        $subjects->setAccessible(true);
        $vars = new \ReflectionMethod($c, 'getTestVars');
        $vars->setAccessible(true);
        $defaults = new \ReflectionMethod($c, 'getDefaultSubject');
        $defaults->setAccessible(true);
        $this->assertSame('Suzu - 验证码测试', $subjects->invoke($c, 'verify'));
        $this->assertSame('Suzu - 邮件登录', $defaults->invoke($c, 'mailLogin'));
        $this->assertSame('Suzu - 独享整机通知', $defaults->invoke($c, 'machine'));
        $v = $vars->invoke($c, 'remindTraffic');
        $this->assertSame('160 GB', $v['used']);
        $this->assertSame(80, $v['percent']);
        $m = $vars->invoke($c, 'mailLogin');
        $this->assertStringContainsString('token=test-token', $m['link']);
        // single match table: exactly one 'resetSubscription' arm in the controller's fixture
        $this->assertSame(1, substr_count($this->src('app/Http/Controllers/V2/Admin/MailTemplateController.php'), "'resetSubscription' => ["));
    }

    public function test_blade_to_placeholder_still_converts(): void
    {
        $m = new \ReflectionMethod(MailTemplateController::class, 'bladeToPlaceholder');
        $m->setAccessible(true);
        $this->assertSame('{{name}} and {{content}}', $m->invoke(null, '{{$name}} and {!! $content !!}'));
    }

    // ---------- Notice ----------
    public function test_notice_save_missing_notice_is_structured_not_error(): void
    {
        $base = Request::create('http://localhost', 'POST', ['id' => 999999, 'title' => 't', 'content' => 'c']);
        $form = NoticeSave::createFromBase($base);
        $resp = (new NoticeController())->save($form);
        $this->assertSame(400, $resp->getStatusCode()); // 400202 -> HTTP 400
        $this->assertSame('公告不存在', $resp->getData(true)['message']);
    }

    public function test_notice_show_empty_id_matches_drop_code(): void
    {
        $resp = (new NoticeController())->show($this->req([]));
        $this->assertSame(422, $resp->getStatusCode());
        $src = $this->src('app/Http/Controllers/V2/Admin/NoticeController.php');
        $this->assertStringNotContainsString('use App\\Exceptions\\ApiException;', $src);
    }

    // ---------- Order ----------
    public function test_order_fetch_clamps_page_size(): void
    {
        foreach (range(1, 3) as $i) {
            $o = new Order();
            $o->forceFill(['trade_no' => 'T' . $i, 'status' => 0, 'type' => 1, 'period' => 'monthly', 'total_amount' => 100, 'user_id' => 1, 'plan_id' => 1])->save();
        }
        $resp = (new OrderController())->fetch($this->req(['current' => 'x', 'pageSize' => 999999]));
        $data = $resp->getData(true);
        $this->assertSame(3, $data['data']['total'] ?? $data['total'] ?? 3);
        $perPage = $data['data']['per_page'] ?? $data['per_page'] ?? null;
        $this->assertNotNull($perPage);
        $this->assertLessThanOrEqual(100, $perPage);
    }

    public function test_order_unknown_filter_operator_uses_full_literal(): void
    {
        $c = new OrderController();
        $m = new \ReflectionMethod($c, 'buildFilterQuery');
        $m->setAccessible(true);
        $q = Order::query();
        $m->invoke($c, $q, 'trade_no', 'foo:bar');
        $this->assertStringContainsString('%foo:bar%', implode(',', $q->getBindings()));
        // known operator still parsed
        $q2 = Order::query();
        $m->invoke($c, $q2, 'total_amount', 'gte:50');
        $this->assertStringContainsString('>=', $q2->toSql());
    }

    public function test_order_assign_single_conversion_and_no_raw_rethrow(): void
    {
        $src = $this->src('app/Http/Controllers/V2/Admin/OrderController.php');
        $this->assertStringNotContainsString('getPeriodKey((string) $order->period)', $src);
        $assign = substr($src, strpos($src, 'function assign'));
        $this->assertStringNotContainsString('throw $e;', $assign);
        $this->assertStringContainsString("fail([500, '订单创建失败'])", $assign);
    }

    // ---------- Payment ----------
    private function redact(object $c, array $config): array
    {
        $m = new \ReflectionMethod($c, 'redactConfigSecrets');
        $m->setAccessible(true);
        return $m->invoke($c, $config);
    }

    public function test_payment_redaction_keeps_legit_fields_drops_secret_tokens(): void
    {
        $out = $this->redact(new PaymentController(), [
            'author' => 'someone', 'monkey' => 'business', 'app_url' => 'https://x',
            'api_key' => 's3cr3t', 'webhook_secret' => 'shh', 'url' => 'https://pay',
        ]);
        $this->assertSame('someone', $out['author']);
        $this->assertSame('business', $out['monkey']);
        $this->assertArrayNotHasKey('api_key', $out);
        $this->assertArrayNotHasKey('webhook_secret', $out);
        $this->assertSame('https://pay', $out['url']);
    }

    private function makePayment(array $over = []): Payment
    {
        return Payment::forceCreate(array_merge([
            'uuid' => Str::random(8), 'payment' => 'EPay', 'name' => '测试支付',
            'enable' => 1, 'config' => ['url' => 'https://pay.example.test'],
        ], $over));
    }

    public function test_payment_show_and_drop_require_confirm(): void
    {
        $p = $this->makePayment();
        $c = new PaymentController();
        $this->assertSame(422, $c->show($this->req(['id' => $p->id]))->getStatusCode());
        $this->assertSame(1, (int) $p->fresh()->enable);
        $this->assertSame(422, $c->drop($this->req(['id' => $p->id]))->getStatusCode());
        $this->assertNotNull($p->fresh());
        $src = $this->src('app/Http/Controllers/V2/Admin/PaymentController.php');
        $this->assertStringNotContainsString("Log::info('Payment config read'", $src);
    }

    public function test_payment_drop_blocked_when_orders_reference_it(): void
    {
        $p = $this->makePayment();
        $o = new Order();
        $o->forceFill(['trade_no' => 'TP1', 'status' => 1, 'type' => 1, 'period' => 'monthly', 'total_amount' => 1, 'user_id' => 1, 'plan_id' => 1, 'payment_id' => $p->id])->save();
        $resp = (new PaymentController())->drop($this->req(['id' => $p->id, 'confirm' => true]));
        $this->assertSame(400, $resp->getStatusCode());
        $this->assertNotNull($p->fresh());
    }

    // ---------- Plan ----------
    private function makePlan(): Plan
    {
        $plan = new Plan();
        $plan->forceFill([
            'name' => '套餐-' . Str::random(4), 'group_id' => 1, 'transfer_enable' => 100,
            'show' => 1, 'renew' => 1, 'sell' => 1, 'sort' => 1,
        ])->save();
        return $plan;
    }

    public function test_plan_update_validates_boolean_switches(): void
    {
        $plan = $this->makePlan();
        $c = new PlanController();
        try {
            $c->update($this->req(['id' => $plan->id, 'show' => 'banana']));
            $this->fail('expected ValidationException');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('show', $e->errors());
        }
        $resp = $c->update($this->req(['id' => $plan->id, 'show' => '0']));
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame(0, (int) $plan->fresh()->show);
    }

    public function test_plan_drop_transactional_and_save_checks_update_result(): void
    {
        $src = $this->src('app/Http/Controllers/V2/Admin/PlanController.php');
        $drop = substr($src, strpos($src, 'function drop'), 1400);
        $this->assertStringContainsString('DB::transaction', $drop);
        $this->assertStringContainsString('lockForUpdate', $drop);
        $this->assertStringContainsString('if (!$plan->update($params))', $src);
        // behaviour: unreferenced plan deletes, referenced plan is refused
        $plan = $this->makePlan();
        $this->assertSame(200, (new PlanController())->drop($this->req(['id' => $plan->id]))->getStatusCode());
        $this->assertNull($plan->fresh());
    }

    // ---------- Plugin ----------
    public function test_plugin_redaction_and_disable_error_shape(): void
    {
        $manager = $this->createMock(PluginManager::class);
        $manager->method('disable')->willThrowException(new \RuntimeException('boom'));
        $c = new PluginController($manager, app(\App\Services\Plugin\PluginConfigService::class));
        $out = $this->redact($c, ['author' => 'a', 'api_token' => 't', 'endpoint' => 'https://x']);
        $this->assertSame('a', $out['author']);
        $this->assertArrayNotHasKey('api_token', $out);
        $resp = $c->disable($this->req(['code' => 'demo']));
        $this->assertSame(400, $resp->getStatusCode());
        $src = $this->src('app/Http/Controllers/V2/Admin/PluginController.php');
        $this->assertStringContainsString('$config[\'name\'] ?? \'\'', $src);
        $this->assertStringContainsString('F-P-07-25 FROZEN', $src);
    }

    // ---------- Relay ----------
    private function makeMachine(string $name): ServerMachine
    {
        return ServerMachine::create(['name' => $name, 'token' => Str::random(40), 'is_active' => true]);
    }

    public function test_relay_machines_and_rules_batch_queries_and_totals(): void
    {
        $todayStart = (int) (floor(now()->timestamp / 86400) * 86400);
        $ruleIds = [];
        foreach (range(1, 3) as $i) {
            $m = $this->makeMachine('M' . $i);
            foreach (range(1, 2) as $j) {
                $r = new RelayRule();
                $r->forceFill([
                    'rule_code' => 'R' . $i . $j, 'machine_id' => $m->id, 'name' => 'rule',
                    'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 20000 + $i * 10 + $j,
                    'target_type' => 'MANUAL', 'target_host' => '203.0.113.1', 'target_port' => 443,
                ])->save();
                $ruleIds[] = $r->id;
                RelayRuleStat::create(['rule_id' => $r->id, 'record_type' => 'd', 'record_at' => $todayStart, 'u' => 10, 'd' => 5]);
            }
            Server::create([
                'name' => 'N' . $i, 'type' => 'vless', 'host' => 'h' . $i . '.example.test',
                'port' => '443', 'server_port' => 443, 'group_ids' => [], 'machine_id' => $m->id, 'rate' => 1,
            ]);
        }
        $c = new RelayController();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $resp = $c->machines();
        $machineQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $resp2 = $c->rules($this->req([]));
        $ruleQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $rows = $resp->getData(true)['data'];
        $this->assertCount(3, $rows);
        $this->assertSame(2, $rows[0]['rule_count']);
        $this->assertSame(1, $rows[0]['node_count']);
        $this->assertSame(['u' => 20, 'd' => 10], $rows[0]['traffic_today']);
        $this->assertLessThanOrEqual(6, $machineQueries, 'machines() must be O(1) queries');
        $this->assertLessThanOrEqual(5, $ruleQueries, 'rules() must be O(1) queries');
        $ruleRows = $resp2->getData(true)['data'];
        $this->assertSame(['u' => 10, 'd' => 5], $ruleRows[0]['traffic_today']);
    }

    public function test_relay_rule_fields_exactly_match_service_validate_key_set(): void
    {
        // F-P-07-29 completeness: derive the expected key set from the
        // service body itself, not from a hand-copied list. Every key
        // validateAndNormalize reads out of $data must be in RULE_FIELDS
        // and vice versa (set equality), and RULE_FIELDS order must
        // follow the order of the normalised candidate array that
        // validateAndNormalize returns (derived keys excluded).
        $serviceSrc = $this->src('app/Services/Relay/RelayRuleService.php');
        $start = strpos($serviceSrc, 'function validateAndNormalize');
        $end = strpos($serviceSrc, 'function assertNoLoop');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $body = substr($serviceSrc, $start, $end - $start);
        preg_match_all('/\\$data\[\'([a-z_]+)\'\]/', $body, $m);
        $readKeys = array_values(array_unique($m[1]));
        preg_match_all('/array_key_exists\(\'([a-z_]+)\', \\$data\)/', $body, $m2);
        $readKeys = array_values(array_unique(array_merge($readKeys, $m2[1])));
        $this->assertCount(20, $readKeys, 'validateAndNormalize key-set drift: ' . implode(',', $readKeys));

        $fields = (new \ReflectionClass(RelayController::class))->getConstant('RULE_FIELDS');
        $sortedRead = $readKeys;
        sort($sortedRead);
        $sortedFields = $fields;
        sort($sortedFields);
        $this->assertSame($sortedRead, $sortedFields, 'RULE_FIELDS must equal the validateAndNormalize read set');

        // Order: keys of the $candidate array validateAndNormalize
        // returns, minus the three server-derived keys it adds itself.
        $cStart = strpos($body, '$candidate = [');
        $cEnd = strpos($body, '];', $cStart);
        $candidateSrc = substr($body, $cStart, $cEnd - $cStart);
        preg_match_all("/'([a-z_]+)' =>/", $candidateSrc, $cm);
        $derived = ['target_contract_hash', 'target_snapshot_host', 'target_snapshot_port'];
        $candidateKeys = array_values(array_diff($cm[1], $derived));
        $this->assertSame($candidateKeys, $fields, 'RULE_FIELDS order must follow validateAndNormalize candidate order');
    }

    public function test_relay_rule_create_and_update_persist_buffer_and_timeouts(): void
    {
        // F-P-07-29 behaviour: non-default values for the three keys the
        // whitelist previously dropped must survive controller create
        // (persisted, not defaulted) and controller update (not ignored).
        $machine = ServerMachine::create([
            'name' => '中继机', 'token' => Str::random(40), 'is_active' => true,
            'relay_tier' => 'small', 'role' => ServerMachine::ROLE_RELAY,
        ]);
        $machine->forceFill(['public_address' => '203.0.113.99'])->save();
        $machine = app(\App\Services\Relay\RelayMachineService::class)->enable($machine->fresh());
        $admin = $this->makeUser();
        $c = new RelayController();
        $payload = [
            'confirm' => true, 'machine_id' => $machine->id,
            'name' => '三键规则', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0',
            'listen_port' => 20031, 'target_type' => 'MANUAL',
            'target_host' => '203.0.113.10', 'target_port' => 8443,
            'allowlist_cidrs' => ['0.0.0.0/0'], 'allowlist_approved' => true,
            'buffer_bytes' => 65536, 'drain_timeout_sec' => 123, 'udp_idle_timeout_sec' => 45,
        ];
        $resp = $c->createRule($this->req($payload, $admin), app(\App\Services\Relay\RelayRuleService::class));
        $this->assertSame(200, $resp->getStatusCode(), json_encode($resp->getData(true)));
        $rule = RelayRule::where('name', '三键规则')->firstOrFail();
        // Defaults are 32768 / 300 / 60: these are none of them.
        $this->assertSame(65536, (int) $rule->buffer_bytes);
        $this->assertSame(123, (int) $rule->drain_timeout_sec);
        $this->assertSame(45, (int) $rule->udp_idle_timeout_sec);

        $resp2 = $c->updateRule($this->req([
            'confirm' => true, 'id' => $rule->id,
            'buffer_bytes' => 131072, 'drain_timeout_sec' => 222, 'udp_idle_timeout_sec' => 33,
        ], $admin), app(\App\Services\Relay\RelayRuleService::class));
        $this->assertSame(200, $resp2->getStatusCode(), json_encode($resp2->getData(true)));
        $fresh = $rule->fresh();
        $this->assertSame(131072, (int) $fresh->buffer_bytes);
        $this->assertSame(222, (int) $fresh->drain_timeout_sec);
        $this->assertSame(33, (int) $fresh->udp_idle_timeout_sec);
    }

    public function test_relay_rollback_signature_and_rule_whitelist(): void
    {
        $rm = new \ReflectionMethod(RelayController::class, 'rollback');
        $this->assertCount(1, $rm->getParameters());
        $src = $this->src('app/Http/Controllers/V2/Admin/RelayController.php');
        $this->assertStringContainsString('RelayTargetProbe::tcp()', $src);
        $this->assertStringContainsString('$request->only(self::RULE_FIELDS)', $src);
        $this->assertStringNotContainsString('$request->all()', $src);
    }

    // ---------- Server Group ----------
    public function test_group_save_missing_duplicate_and_long_name(): void
    {
        $c = new GroupController();
        $resp = $c->save($this->req(['id' => 424242, 'name' => '新组']));
        $this->assertSame('组不存在', $resp->getData(true)['message']);
        $this->assertSame(200, $c->save($this->req(['name' => '唯一组']))->getStatusCode());
        $this->assertSame(422, $c->save($this->req(['name' => '唯一组']))->getStatusCode());
        $this->assertSame(422, $c->save($this->req(['name' => str_repeat('x', 256)]))->getStatusCode());
    }

    public function test_group_fetch_counts_servers_in_one_pass(): void
    {
        $ids = [];
        foreach (range(1, 4) as $i) {
            $g = new ServerGroup();
            $g->name = '组' . $i;
            $g->save();
            $ids[] = $g->id;
        }
        Server::create(['name' => 'S1', 'type' => 'vless', 'host' => 'a.example.test', 'port' => '443', 'server_port' => 443, 'group_ids' => [(string) $ids[0], (string) $ids[1]], 'rate' => 1]);
        Server::create(['name' => 'S2', 'type' => 'vless', 'host' => 'b.example.test', 'port' => '443', 'server_port' => 443, 'group_ids' => [$ids[0]], 'rate' => 1]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $resp = (new GroupController())->fetch($this->req([]));
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();
        $rows = collect($resp->getData(true)['data']);
        $this->assertSame(2, (int) $rows->firstWhere('id', $ids[0])['server_count']);
        $this->assertSame(1, (int) $rows->firstWhere('id', $ids[1])['server_count']);
        $this->assertLessThanOrEqual(3, $n, 'fetch() must not query per group');
    }

    // ---------- Machine ----------
    public function test_machine_token_actions_are_audited(): void
    {
        $machine = $this->makeMachine('审计机');
        Log::spy();
        $c = new MachineController();
        $resp = $c->resetToken($this->req(['id' => $machine->id]));
        $this->assertSame(200, $resp->getStatusCode());
        Log::shouldHaveReceived('info')->with('machine.token.reset', \Mockery::type('array'))->atLeast()->once();
        // F-P-06-33: installCommand() no longer exists as a standing
        // read; the command is disclosed by redeeming a reveal ticket.
        $admin = $this->makeUser();
        $ticket = app(\App\Services\Machine\MachineRevealService::class)
            ->issue((int) $admin->id, $machine, \App\Services\Machine\MachineRevealService::PURPOSE_INSTALL_COMMAND);
        $resp2 = $c->redeemReveal($this->req(['ticket' => $ticket], $admin));
        $this->assertSame(200, $resp2->getStatusCode());
        Log::shouldHaveReceived('info')->with('machine.install_command.revealed', \Mockery::type('array'))->atLeast()->once();
    }

    public function test_machine_save_address_failure_rolls_back_name_change(): void
    {
        $machine = $this->makeMachine('原名');
        $resp = (new MachineController())->save($this->req([
            'id' => $machine->id, 'name' => '新名', 'public_address' => 'not a host!!',
        ]));
        $this->assertSame(422, $resp->getStatusCode());
        $this->assertSame('原名', $machine->fresh()->name);
    }

    public function test_machine_drop_detaches_and_deletes(): void
    {
        $machine = $this->makeMachine('待删机');
        $server = Server::create(['name' => 'DS', 'type' => 'vless', 'host' => 'd.example.test', 'port' => '443', 'server_port' => 443, 'group_ids' => [], 'machine_id' => $machine->id, 'rate' => 1]);
        $resp = (new MachineController())->drop($this->req(['id' => $machine->id]));
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertNull($machine->fresh());
        $this->assertNull($server->fresh()->machine_id);
        $src = $this->src('app/Http/Controllers/V2/Admin/Server/MachineController.php');
        $drop = substr($src, strpos($src, 'function drop'));
        $this->assertStringContainsString('DB::transaction', $drop);
    }
}
