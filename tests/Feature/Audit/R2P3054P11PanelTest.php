<?php

namespace Tests\Feature\Audit;

use App\Http\Requests\Admin\PlanSave;
use App\Http\Requests\Admin\PlanSort;
use App\Http\Requests\Admin\PlanUpdate;
use App\Http\Requests\Admin\ServerSave;
use App\Http\Requests\Admin\UserFetch;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate as AdminUserUpdate;
use App\Http\Requests\Guest\GuestSupportAccess;
use App\Http\Requests\Guest\GuestSupportCreate;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Staff\UserUpdate as StaffUserUpdate;
use App\Http\Requests\User\GiftCardCheckRequest;
use App\Http\Requests\User\OrderSave;
use App\Http\Requests\User\TicketSave;
use App\Http\Requests\User\TicketWithdraw;
use App\Http\Requests\User\UserUpdate as UserUserUpdate;
use App\Http\Resources\CommissionLogResource;
use App\Http\Resources\CouponResource;
use App\Http\Resources\NodeResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\PlanResource;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class R2P3054P11PanelTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;
    private function fails(FormRequest $r, array $data, string $key): bool
    {
        $req = $r::create('/', 'POST', $data);
        $rules = $req->rules();
        return Validator::make($data, $rules)->errors()->has($key);
    }

    private function passes(FormRequest $r, array $data, string $key): bool
    {
        $req = $r::create('/', 'POST', $data);
        return !Validator::make($data, $req->rules())->errors()->has($key);
    }

    public function test_01_reset_traffic_method_enum(): void
    {
        $base = ['name' => 'p', 'transfer_enable' => 1];
        $this->assertTrue($this->fails(new PlanSave, $base + ['reset_traffic_method' => 9], 'reset_traffic_method'));
        $this->assertTrue($this->passes(new PlanSave, $base + ['reset_traffic_method' => 2], 'reset_traffic_method'));
    }

    public function test_02_zero_price_kept_by_passed_validation(): void
    {
        $req = PlanSave::create('/', 'POST', ['prices' => ['month_price' => 0, 'year_price' => 10]]);
        $m = new \ReflectionMethod($req, 'passedValidation');
        $m->invoke($req);
        $this->assertSame(['month_price' => 0.0, 'year_price' => 10.0], $req->input('prices'));
    }

    public function test_03_tags_element_constraints(): void
    {
        $base = ['name' => 'p', 'transfer_enable' => 1];
        $this->assertTrue($this->fails(new PlanSave, $base + ['tags' => [['x']]], 'tags.0'));
        $this->assertTrue($this->passes(new PlanSave, $base + ['tags' => ['a']], 'tags.0'));
    }

    public function test_04_plan_sort_ids_integer_exists(): void
    {
        $plan = Plan::forceCreate(['name' => 'p', 'transfer_enable' => 1, 'prices' => [], 'created_at' => time(), 'updated_at' => time()]);
        $this->assertTrue($this->fails(new PlanSort, ['plan_ids' => ['abc']], 'plan_ids.0'));
        $this->assertTrue($this->fails(new PlanSort, ['plan_ids' => [999999]], 'plan_ids.0'));
        $this->assertTrue($this->passes(new PlanSort, ['plan_ids' => [$plan->id]], 'plan_ids.0'));
    }

    public function test_05_plan_update_requires_valid_id(): void
    {
        $this->assertTrue($this->fails(new PlanUpdate, [], 'id'));
        $this->assertTrue($this->passes(new PlanUpdate, ['id' => 1], 'show'));
    }

    public function test_07_server_rate_min_and_08_show_boolean_and_09_specific_key(): void
    {
        $base = ['type' => 'vmess', 'name' => 'n', 'host' => 'h', 'port' => '443', 'server_port' => '443',
            'protocol_settings' => ['tls' => 1, 'network' => 'tcp']];
        $this->assertTrue($this->fails(new ServerSave, $base + ['rate' => -1], 'rate'));
        $this->assertTrue($this->passes(new ServerSave, $base + ['rate' => 0], 'rate'));
        $this->assertTrue($this->fails(new ServerSave, $base + ['rate' => 1, 'show' => 'notbool'], 'show'));
        $rules = ServerSave::create('/', 'POST', $base)->rules();
        $this->assertArrayHasKey('specific_key', $rules);
        $this->assertArrayHasKey('spectific_key', $rules);
    }

    public function test_11_server_save_stale_message_keys_removed(): void
    {
        $msgs = (new ServerSave)->messages();
        foreach (['group_ids.required', 'networkSettings.array', 'ruleSettings.array', 'tlsSettings.array', 'dnsSettings.array'] as $k) {
            $this->assertArrayNotHasKey($k, $msgs);
        }
    }

    public function test_12_user_fetch_filter_bounds(): void
    {
        $row = ['key' => 'email', 'condition' => '=', 'value' => 'a@b.c'];
        $this->assertTrue($this->passes(new UserFetch, ['filter' => [$row]], 'filter'));
        $this->assertTrue($this->fails(new UserFetch, ['filter' => array_fill(0, 51, $row)], 'filter'));
        $long = $row; $long['value'] = str_repeat('x', 256);
        $this->assertTrue($this->fails(new UserFetch, ['filter' => [$long]], 'filter.0.value'));
    }

    public function test_14_generate_count_min(): void
    {
        $this->assertTrue($this->fails(new UserGenerate, ['generate_count' => -3, 'email_suffix' => 'x.com'], 'generate_count'));
        $this->assertTrue($this->fails(new UserGenerate, ['generate_count' => 0, 'email_suffix' => 'x.com'], 'generate_count'));
    }

    public function test_15_send_mail_string_max(): void
    {
        $this->assertTrue($this->fails(new UserSendMail, ['subject' => ['a'], 'content' => 'c'], 'subject'));
        $this->assertTrue($this->fails(new UserSendMail, ['subject' => str_repeat('s', 256), 'content' => 'c'], 'subject'));
    }

    public function test_16_admin_user_update_no_negatives(): void
    {
        foreach (['transfer_enable', 'balance', 'commission_balance'] as $f) {
            $this->assertTrue($this->fails(new AdminUserUpdate, ['id' => 1, $f => -5], $f), $f);
        }
        foreach (['u', 'd'] as $f) {
            $this->assertTrue($this->fails(new AdminUserUpdate, ['id' => 1, $f => -5], $f), $f);
        }
        $this->assertTrue($this->passes(new AdminUserUpdate, ['id' => 1, 'balance' => 0], 'balance'));
    }

    public function test_17_admin_user_update_message_keys_match_rules(): void
    {
        $msgs = (new AdminUserUpdate)->messages();
        foreach (['email.required', 'banned.in', 'is_admin.required', 'is_admin.in', 'is_staff.required', 'is_staff.in', 'balance.integer', 'commission_balance.integer'] as $k) {
            $this->assertArrayNotHasKey($k, $msgs);
        }
        $this->assertArrayHasKey('balance.numeric', $msgs);
        $this->assertArrayHasKey('banned.bool', $msgs);
    }

    public function test_18_19_guest_email_strict_and_normalized(): void
    {
        foreach ([new GuestSupportAccess, new GuestSupportCreate] as $r) {
            $rules = $r::create('/', 'POST', [])->rules();
            $this->assertStringContainsString('email:strict', $rules['email']);
            $this->assertStringContainsString('max:64', $rules['email']);
            $this->assertTrue(in_array(\App\Http\Requests\Concerns\NormalizesEmail::class, class_uses_recursive($r)));
        }
        $long = str_repeat('a', 60) . '@example.com';
        $this->assertTrue($this->fails(new GuestSupportAccess, ['email' => $long, 'email_code' => '123456'], 'email'));
    }

    public function test_20_22_23_30_password_min_wording(): void
    {
        foreach ([\App\Http\Requests\Passport\AuthForget::class, \App\Http\Requests\Passport\AuthRegister::class] as $c) {
            $this->assertSame('Password must be at least 8 characters', (new $c)->messages()['password.min']);
        }
        $this->assertSame('Password must be at least 8 characters', (new \App\Http\Requests\User\UserChangePassword)->messages()['new_password.min']);
    }

    public function test_21_login_accepts_short_legacy_password(): void
    {
        $this->assertTrue($this->passes(new AuthLogin, ['email' => 'a@b.com', 'password' => 'short'], 'password'));
        $this->assertArrayNotHasKey('password.min', (new AuthLogin)->messages());
    }

    public function test_25_staff_user_update_no_negative_traffic(): void
    {
        $base = ['email' => 'a@b.com', 'banned' => 0];
        $this->assertTrue($this->fails(new StaffUserUpdate, $base + ['transfer_enable' => -1], 'transfer_enable'));
        $this->assertTrue($this->fails(new StaffUserUpdate, $base + ['u' => -1], 'u'));
        $this->assertTrue($this->fails(new StaffUserUpdate, $base + ['d' => -1], 'd'));
    }

    public function test_26_gift_card_check_requires_code(): void
    {
        $this->assertTrue($this->fails(new GiftCardCheckRequest, [], 'code'));
        $this->assertTrue($this->fails(new GiftCardCheckRequest, ['code' => 'short'], 'code'));
        $this->assertTrue($this->passes(new GiftCardCheckRequest, ['code' => '12345678'], 'code'));
    }

    public function test_27_order_save_plan_exists(): void
    {
        $this->assertTrue($this->fails(new OrderSave, ['plan_id' => 'x', 'period' => 'month_price'], 'plan_id'));
        $this->assertTrue($this->fails(new OrderSave, ['plan_id' => 999999, 'period' => 'month_price'], 'plan_id'));
    }

    public function test_28_ticket_save_string_max(): void
    {
        $this->assertTrue($this->fails(new TicketSave, ['subject' => ['a'], 'level' => 0, 'message' => 'm'], 'subject'));
        $this->assertTrue($this->fails(new TicketSave, ['subject' => str_repeat('s', 256), 'level' => 0, 'message' => 'm'], 'subject'));
    }

    public function test_29_withdraw_string_max(): void
    {
        $this->assertTrue($this->fails(new TicketWithdraw, ['withdraw_method' => ['a'], 'withdraw_account' => 'x'], 'withdraw_method'));
        $this->assertTrue($this->fails(new TicketWithdraw, ['withdraw_method' => 'alipay', 'withdraw_account' => str_repeat('a', 256)], 'withdraw_account'));
    }

    public function test_31_user_update_message_keys(): void
    {
        $msgs = (new UserUserUpdate)->messages();
        $this->assertArrayHasKey('remind_expire.in', $msgs);
        $this->assertArrayHasKey('remind_traffic.in', $msgs);
        $this->assertArrayNotHasKey('show.in', $msgs);
    }

    public function test_32_commission_log_resource_renamed(): void
    {
        $this->assertTrue(class_exists(CommissionLogResource::class));
        $this->assertFalse(class_exists('App\Http\Resources\ComissionLogResource'));
    }

    public function test_33_34_coupon_resource_whitelist(): void
    {
        $coupon = new Coupon(['id' => 1, 'code' => 'C1', 'name' => 'n', 'type' => 1, 'value' => 100,
            'show' => true, 'limit_use' => null, 'limit_use_with_user' => null,
            'started_at' => 1, 'ended_at' => 2, 'created_at' => 1, 'updated_at' => 2]);
        $coupon->forceFill(['limit_plan_ids' => null, 'limit_period' => null]);
        $coupon->setAttribute('secret_internal', 'LEAK');
        $out = (new CouponResource($coupon))->toArray(request());
        $this->assertArrayNotHasKey('secret_internal', $out);
        $this->assertSame('C1', $out['code']);
        $this->assertArrayHasKey('limit_plan_ids', $out);
        $src = file_get_contents(app_path('Http/Resources/CouponResource.php'));
        $this->assertStringNotContainsString('CouponService', $src);
        $this->assertStringNotContainsString('use App\Models\Coupon;', $src);
    }

    public function test_36_knowledge_resource_indentation(): void
    {
        $src = file_get_contents(app_path('Http/Resources/KnowledgeResource.php'));
        foreach (explode("\n", $src) as $line) {
            if (str_starts_with(ltrim($line), '*')) continue;
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            $this->assertSame(0, $indent % 4, "line not 4-space indented: $line");
        }
    }

    public function test_37_node_resource_no_cache_key(): void
    {
        $out = (new NodeResource(['id' => 1, 'type' => 'vmess', 'name' => 'n', 'rate' => 1, 'tags' => [], 'is_online' => true, 'cache_key' => 'SECRET', 'last_check_at' => 1]))->toArray(request());
        $this->assertArrayNotHasKey('cache_key', $out);
    }

    public function test_38_order_resource_whitelist(): void
    {
        $order = new Order(); $order->forceFill(['id' => 1, 'user_id' => 2, 'plan_id' => 3, 'trade_no' => 'T1', 'total_amount' => 100, 'status' => 0, 'period' => 'month_price']);
        $order->setAttribute('callback_no', 'LEAK');
        $order->setAttribute('future_internal', 'LEAK');
        $out = (new OrderResource($order))->toArray(request());
        $this->assertArrayNotHasKey('callback_no', $out);
        $this->assertArrayNotHasKey('future_internal', $out);
        $this->assertSame('T1', $out['trade_no']);
    }

    public function test_39_plan_resource_rounds_prices(): void
    {
        $plan = new Plan(['id' => 1, 'name' => 'p', 'prices' => [Plan::PERIOD_MONTHLY => 19.99]]);
        $out = (new PlanResource($plan))->toArray(request());
        $this->assertSame(1999, $out['month_price']);
    }

    public function test_40_42_43_44_route_shapes(): void
    {
        // F-P-11-40 premise check: guest abuse convergence lives in the
        // controllers (IP rate limiters with the API fail format), which
        // GuestSupportTest pins behaviourally; a route-level throttle
        // would pre-empt that format, so no route change is made.
        $support = file_get_contents(app_path('Http/Controllers/V1/Guest/SupportController.php'));
        $this->assertStringContainsString('Too many requests', $support);
        $comm = file_get_contents(app_path('Http/Controllers/V1/Guest/CommController.php'));
        $this->assertStringContainsString('Too many requests', $comm);
        $server = file_get_contents(app_path('Http/Routes/V1/ServerRoute.php'));
        $this->assertStringNotContainsString('DeepbworkController', $server);
        $user = file_get_contents(app_path('Http/Routes/V1/UserRoute.php'));
        $this->assertStringContainsString('->post(\'/invite/save\'', $user);
        $this->assertStringContainsString('->post(\'/resetSecurity\'', $user);
        $this->assertStringNotContainsString("match(['GET', 'POST'], '/resetSecurity'", $user);
    }
}
