<?php

namespace Tests\Feature\Audit;

use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\InviteCode;
use App\Models\LogEntry;
use App\Models\LogEntryDaily;
use App\Models\LogEntryDnsHistory;
use App\Models\LogEntryEvent;
use App\Models\LogEntryMapping;
use App\Models\LogProbeResult;
use App\Models\MachineFulfillment;
use App\Models\MailTemplate;
use App\Models\Order;
use App\Models\OrderOpenObligation;
use App\Models\OrderPaymentAttempt;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\PoolCircuitBreaker;
use App\Models\PoolLabelEvent;
use App\Models\RelayRevocation;
use App\Models\RelayRule;
use App\Models\RelayTrafficBatch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-057 (P-13 singles): model-layer findings F-P-13-01/02/06/07/
 * 08/09/10/11/12/13/14/15/16/17/18/19/20/22/24/25/26/27/28/29/31/32/
 * 33/34/35/36/37.
 */
class R2P3057P13ModelTest extends TestCase
{
    use RefreshDatabase;

    // F-P-13-01 / F-P-13-02: dead import and duplicate relation removed.
    public function test_gift_card_template_has_no_dead_import_or_duplicate_stats_relation(): void
    {
        $src = file_get_contents(app_path('Models/GiftCardTemplate.php'));
        $this->assertStringNotContainsString('DotAccessData', $src);
        $this->assertFalse(method_exists(GiftCardTemplate::class, 'stats'));
        $this->assertTrue(method_exists(GiftCardTemplate::class, 'usages'));
    }

    // F-P-13-06: mystery draw must come from a CSPRNG and still land on
    // exactly one configured tier.
    public function test_mystery_draw_uses_csprng_and_picks_a_tier(): void
    {
        // php_strip_whitespace drops comments: the merged model
        // legitimately mentions mt_rand( in an explanatory comment
        // (the PHP 8 ValueError note); the ban is on CALLING it.
        $src = php_strip_whitespace(app_path('Models/GiftCardTemplate.php'));
        $this->assertStringNotContainsString('mt_rand(', $src);
        $this->assertStringContainsString('random_int', $src);

        $template = new GiftCardTemplate();
        $template->type = GiftCardTemplate::TYPE_MYSTERY;
        $template->rewards = [
            'random_rewards' => [
                ['weight' => 1, 'balance' => 100],
                ['weight' => 1, 'balance' => 200],
            ],
        ];
        for ($i = 0; $i < 20; $i++) {
            $actual = $template->calculateActualRewards(new User());
            $this->assertContains($actual['balance'], [100, 200]);
            $this->assertArrayNotHasKey('weight', $actual);
        }
    }

    // F-P-13-07: createRecord must persist the caller-supplied IP.
    public function test_gift_card_usage_create_record_persists_ip_address(): void
    {
        $user = User::forceCreate([
            'email' => 'p13-57-' . Str::random(8) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'commission_balance' => 0, 'transfer_enable' => 0,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $code = GiftCardCode::forceCreate([
            'template_id' => 1, 'code' => 'P13-57-' . Str::random(8),
            'status' => 1, 'created_at' => time(), 'updated_at' => time(),
        ]);
        $usage = GiftCardUsage::createRecord($code, $user, ['balance' => 5], [
            'ip_address' => '203.0.113.9',
            'user_agent' => 'p13-57-test',
        ]);
        $this->assertSame('203.0.113.9', $usage->fresh()->ip_address);
    }

    // F-P-13-08: InviteCode mass assignment works with the explicit list.
    public function test_invite_code_create_works(): void
    {
        $code = InviteCode::create([
            'user_id' => 7, 'code' => str_repeat('a', 32), 'status' => 0, 'pv' => 3,
        ]);
        $this->assertSame(3, (int) $code->fresh()->pv);
        $this->assertSame(7, (int) $code->fresh()->user_id);
    }

    // F-P-13-09: non-strict datetime strings are read as UTC instants.
    public function test_log_entry_as_date_time_reads_all_string_forms_as_utc(): void
    {
        $model = new LogEntry();
        $method = new \ReflectionMethod(LogEntry::class, 'asDateTime');
        $method->setAccessible(true);

        $iso = $method->invoke($model, '2026-01-02T05:04:05+02:00');
        $this->assertInstanceOf(Carbon::class, $iso);
        $this->assertSame('2026-01-02 03:04:05', $iso->copy()->utc()->format('Y-m-d H:i:s'));

        $micro = $method->invoke($model, '2026-01-02 03:04:05.5');
        $this->assertSame('UTC', $micro->tzName);
        $this->assertSame('2026-01-02 03:04:05', $micro->format('Y-m-d H:i:s'));

        $strict = $method->invoke($model, '2026-01-02 03:04:05');
        $this->assertSame('UTC', $strict->tzName);
    }

    // F-P-13-10/11/12/13/15/16: log models accept mass assignment for
    // their real columns (previously the fully-guarded default threw).
    public function test_log_models_have_explicit_fillable(): void
    {
        $daily = (new LogEntryDaily())->fill([
            'entry_id' => 1, 'date_cst' => '2026-01-02', 'probe_total' => 10, 'probe_ok' => 9,
            'degraded_minutes' => 1, 'failed_minutes' => 0, 'distinct_ips_seen' => 4, 'event_ids' => 'INC-1',
        ]);
        $this->assertSame(10, $daily->probe_total);
        $this->assertNull((new LogEntryDaily())->getKeyName());

        $dns = (new LogEntryDnsHistory())->fill([
            'entry_id' => 1, 'resolved_ip' => '192.0.2.1', 'ip_family' => 'v4',
            'resolver' => 'cf', 'source' => 'probe',
        ]);
        $this->assertSame('192.0.2.1', $dns->resolved_ip);

        $event = (new LogEntryEvent())->fill([
            'incident_id' => 'INC-9', 'entry_id' => 1, 'error_class' => 'DNS_CHANGED', 'status' => 'open',
        ]);
        $this->assertSame('INC-9', $event->incident_id);

        $mapping = (new LogEntryMapping())->fill([
            'entry_id' => 1, 'entry_ip' => '192.0.2.2', 'backend_node_id' => 3,
            'backend_port' => 443, 'provenance' => 'manual_check',
        ]);
        $this->assertSame('manual_check', $mapping->provenance);

        $probe = (new LogProbeResult())->fill([
            'entry_id' => 1, 'probe_point' => 'jp', 'target_ip' => '192.0.2.3', 'dns_state' => 'ok',
        ]);
        $this->assertSame('ok', $probe->dns_state);
    }

    // F-P-13-14: confirmed() must not silently drop NULL-provenance rows.
    public function test_log_entry_mapping_confirmed_scope_includes_null_provenance(): void
    {
        $sql = LogEntryMapping::query()->confirmed()->toSql();
        $this->assertStringContainsStringIgnoringCase('provenance', $sql);
        $this->assertMatchesRegularExpression('/provenance[^\n]*is null/i', $sql);
    }

    // F-P-13-17: fulfilment status/clocks are not mass-assignable.
    public function test_machine_fulfillment_mass_assignment_is_narrowed(): void
    {
        $f = (new MachineFulfillment())->fill([
            'region_code' => 'JP',
            'status' => MachineFulfillment::STATUS_DELIVERED,
            'paid_at' => '2026-01-01 00:00:00',
            'delivered_at' => '2026-01-02 00:00:00',
            'sla_overdue' => true,
        ]);
        $this->assertSame('JP', $f->region_code);
        $this->assertArrayNotHasKey('status', $f->getAttributes());
        $this->assertArrayNotHasKey('paid_at', $f->getAttributes());
        $this->assertArrayNotHasKey('delivered_at', $f->getAttributes());
        $this->assertArrayNotHasKey('sla_overdue', $f->getAttributes());
        $f->forceFill(['status' => MachineFulfillment::STATUS_DELIVERED]);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->status);
    }

    // F-P-13-18 / F-P-13-29: both tables use standard datetime
    // timestamps(); the models must keep the default date format
    // (the audit premise of integer unix columns does not hold).
    public function test_mail_template_and_plugin_keep_datetime_timestamps(): void
    {
        $this->assertSame('Y-m-d H:i:s', (new MailTemplate())->getDateFormat());
        $this->assertSame('Y-m-d H:i:s', (new Plugin())->getDateFormat());
        $tpl = MailTemplate::create(['name' => 'verify', 'subject' => 's', 'content' => 'c']);
        $this->assertInstanceOf(Carbon::class, $tpl->fresh()->created_at);
        $plugin = Plugin::forceCreate([
            'name' => 'P13-57', 'code' => 'p13_57_' . Str::random(6), 'version' => '1.0.0',
            'type' => 'feature', 'is_enabled' => false,
        ]);
        $this->assertInstanceOf(Carbon::class, $plugin->fresh()->created_at);
    }

    // F-P-13-19: snapshot fallback is explicitly flagged.
    public function test_snapshot_plan_flags_missing_snapshot(): void
    {
        $order = new Order();
        $order->plan_id = 42;
        $order->plan_snapshot = null;
        $plan = $order->snapshotPlan();
        $this->assertTrue($plan->getAttribute('plan_snapshot_missing'));
        $this->assertSame(0, (int) $plan->transfer_enable);

        $order->plan_snapshot = ['transfer_enable' => 1024, 'group_id' => 3];
        $plan = $order->snapshotPlan();
        $this->assertFalse($plan->getAttribute('plan_snapshot_missing'));
        $this->assertSame(1024, (int) $plan->transfer_enable);
    }

    // F-P-13-20: DONE obligations are never due; FAILED stay retryable.
    public function test_obligation_due_only_for_retryable_states(): void
    {
        $done = new OrderOpenObligation();
        $done->status = OrderOpenObligation::STATUS_DONE;
        $done->attempts = 0;
        $this->assertFalse($done->isDueForRetry());

        $pending = new OrderOpenObligation();
        $pending->status = OrderOpenObligation::STATUS_PENDING;
        $pending->attempts = 0;
        $this->assertTrue($pending->isDueForRetry());

        $failed = new OrderOpenObligation();
        $failed->status = OrderOpenObligation::STATUS_FAILED;
        $failed->attempts = 0;
        $this->assertTrue($failed->isDueForRetry());
    }

    // F-P-13-22: return origins must be https public distribution names.
    public function test_return_origin_validation_is_hardened(): void
    {
        $this->assertTrue(OrderPaymentAttempt::isValidReturnOrigin('https://dist.example.com'));
        $this->assertTrue(OrderPaymentAttempt::isValidReturnOrigin('https://dist.example.com:8443'));
        $this->assertFalse(OrderPaymentAttempt::isValidReturnOrigin('http://dist.example.com'));
        $this->assertFalse(OrderPaymentAttempt::isValidReturnOrigin('https://localhost'));
        $this->assertFalse(OrderPaymentAttempt::isValidReturnOrigin('https://intranet'));
        $this->assertFalse(OrderPaymentAttempt::isValidReturnOrigin('https://127.0.0.1'));
        $this->assertFalse(OrderPaymentAttempt::isValidReturnOrigin('https://192.168.0.5'));
    }

    // F-P-13-24/25/26/27: Plan cleanups and cast alignment.
    public function test_plan_cleanups(): void
    {
        $src = file_get_contents(app_path('Models/Plan.php'));
        $this->assertStringNotContainsString('use Carbon\\Carbon;', $src);
        $this->assertFalse(method_exists(Plan::class, 'order'));
        $this->assertTrue(method_exists(Plan::class, 'orders'));

        $methods = Plan::getResetTrafficMethods();
        $this->assertCount(6, $methods);
        $this->assertSame('跟随系统设置', $methods[Plan::RESET_TRAFFIC_FOLLOW_SYSTEM]);

        $plan = (new Plan())->fill(['sell' => 1]);
        $this->assertTrue($plan->sell);
    }

    // F-P-13-28: Plugin dead Log import removed.
    public function test_plugin_has_no_dead_log_import(): void
    {
        $src = file_get_contents(app_path('Models/Plugin.php'));
        $this->assertStringNotContainsString('Facades\\Log', $src);
    }

    // F-P-13-31: breaker release fields are not mass-assignable.
    public function test_pool_circuit_breaker_mass_assignment_is_narrowed(): void
    {
        $b = (new PoolCircuitBreaker())->fill([
            'scope_type' => PoolCircuitBreaker::SCOPE_GLOBAL,
            'reason' => PoolCircuitBreaker::REASON_MANUAL,
            'tripped_at' => '2026-01-01 00:00:00',
            'released_at' => '2026-01-02 00:00:00',
            'detail' => ['x' => 1],
        ]);
        $this->assertSame(PoolCircuitBreaker::SCOPE_GLOBAL, $b->scope_type);
        $this->assertArrayNotHasKey('tripped_at', $b->getAttributes());
        $this->assertArrayNotHasKey('released_at', $b->getAttributes());
        $this->assertArrayNotHasKey('detail', $b->getAttributes());
    }

    // F-P-13-32: constant value matches its name.
    public function test_pool_label_event_constant_value_matches_name(): void
    {
        $this->assertSame('RETIREMENT_DEFERRED', PoolLabelEvent::EVENT_RETIREMENT_DEFERRED);
    }

    // F-P-13-33/34: record() is idempotent, and confirmed_at is not
    // mass-assignable.
    public function test_relay_revocation_record_is_idempotent_and_confirmed_at_guarded(): void
    {
        $first = RelayRevocation::record(99057, 'RL990570', null, RelayRevocation::REASON_DELETED, 3);
        $second = RelayRevocation::record(99057, 'RL990570', null, RelayRevocation::REASON_DISABLED, 0);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, RelayRevocation::where('machine_id', 99057)->count());
        $this->assertSame(RelayRevocation::REASON_DELETED, $second->reason);

        $r = (new RelayRevocation())->fill([
            'machine_id' => 1, 'rule_code' => 'RL000001',
            'confirmed_at' => '2026-01-01 00:00:00',
        ]);
        $this->assertSame(1, (int) $r->machine_id);
        $this->assertArrayNotHasKey('confirmed_at', $r->getAttributes());
    }

    // F-P-13-35: the port guard's coverage is documented honestly
    // (structural pin — the guard itself is covered by Relay suites).
    public function test_relay_rule_guard_comment_states_real_coverage(): void
    {
        $src = file_get_contents(app_path('Models/RelayRule.php'));
        $this->assertStringContainsString('does NOT cover query-builder', $src);
    }

    // F-P-13-36: rule access-control fields are not mass-assignable.
    public function test_relay_rule_mass_assignment_is_narrowed(): void
    {
        $rule = (new RelayRule())->fill([
            'name' => 'r1',
            'listen_port' => 20001,
            'enabled' => true,
            'status' => RelayRule::STATUS_APPLIED,
            'allowlist_approved' => true,
            'allowlist_cidrs' => ['0.0.0.0/0'],
        ]);
        $this->assertSame('r1', $rule->name);
        $this->assertArrayNotHasKey('enabled', $rule->getAttributes());
        $this->assertArrayNotHasKey('status', $rule->getAttributes());
        $this->assertArrayNotHasKey('allowlist_approved', $rule->getAttributes());
        $this->assertArrayNotHasKey('allowlist_cidrs', $rule->getAttributes());
    }

    // F-P-13-37: traffic batches are immutable through the model.
    public function test_relay_traffic_batch_is_immutable(): void
    {
        $batch = RelayTrafficBatch::forceCreate([
            'batch_id' => 'm1:r1:b1:1',
            'machine_id' => 1,
            'rule_id' => 1,
            'boot_id' => 'b1',
            'seq' => 1,
            'period_start' => 100,
            'period_end' => 200,
            'bytes_in' => 10,
            'bytes_out' => 20,
            'created_at' => now(),
        ]);
        try {
            $batch->bytes_in = 999;
            $batch->save();
            $this->fail('updating an immutable batch must throw');
        } catch (\LogicException) {
            $this->assertSame(10, (int) $batch->fresh()->bytes_in);
        }
        try {
            $batch->delete();
            $this->fail('deleting an immutable batch must throw');
        } catch (\LogicException) {
            $this->assertSame(1, RelayTrafficBatch::count());
        }
    }
}
