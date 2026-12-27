<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\V2\Admin\UserController as AdminUserController;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * D-P1-18/19/20: User, Order, Setting and SubscribeTemplate mass
 * assignment is an explicit $fillable allow-list. Privileged/financial
 * fields must be unreachable from a request-shaped payload, while the
 * legitimate admin/system flows (which now write through forceFill /
 * forceCreate / explicit assignment) keep working.
 */
class ModelGuardedAllowListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The settings/template layers hard-code Cache::store('redis');
        // point that store at an in-memory array driver for tests.
        Cache::extend('array-redis', fn () => Cache::repository(new ArrayStore()));
        config(['cache.stores.redis.driver' => 'array-redis']);
        $this->app->make('cache')->forgetDriver('redis');

        // DB-08: the former unauthenticated /test-admin/* stand-in
        // routes are gone; every call below goes to the real admin
        // route group (secure_path prefix + 'admin' middleware) with
        // a Sanctum administrator.
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    public function test_real_admin_routes_reject_anonymous_and_non_admin(): void
    {
        $this->app->make('auth')->forgetGuards();
        $this->postJson($this->adminPath('/user/generate'), [])->assertForbidden();
        $this->postJson($this->adminPath('/config/save'), [])->assertForbidden();
        Sanctum::actingAs($this->makeUser());
        $this->postJson($this->adminPath('/user/update'), [])->assertForbidden();
        $this->postJson($this->adminPath('/order/update'), [])->assertForbidden();
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::forceCreate(array_replace([
            'transfer_enable' => 200,
            'name' => 'Guarded test plan',
            'group_id' => 1,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ], $overrides));
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_replace([
            'email' => 'guarded-' . Str::uuid() . '@example.test',
            'password' => bcrypt('test-password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
        ], $overrides));
    }

    // ---------- D-P1-18: User ----------

    public function test_user_fill_blocks_privileged_and_financial_fields(): void
    {
        $user = new User();
        $user->fill([
            'id' => 42,
            'email' => 'profile@example.test',
            'remarks' => 'a note',
            'remind_expire' => 1,
            'remind_traffic' => 0,
            'is_admin' => 1,
            'is_staff' => 1,
            'balance' => 99900,
            'commission_balance' => 500,
            'token' => 'pwned-token',
            'uuid' => 'pwned-uuid',
            'password' => 'plaintext',
            'plan_id' => 7,
            'group_id' => 3,
            'transfer_enable' => 123456,
            'expired_at' => 9999999999,
            'banned' => 1,
        ]);

        // Profile-class fields are fillable.
        $this->assertSame('profile@example.test', $user->email);
        $this->assertSame('a note', $user->remarks);
        $this->assertTrue($user->remind_expire);

        // Everything privileged/financial is silently refused.
        foreach (['id', 'is_admin', 'is_staff', 'balance', 'commission_balance', 'token', 'uuid', 'password', 'plan_id', 'group_id', 'transfer_enable', 'expired_at', 'banned'] as $field) {
            $this->assertNull($user->getAttribute($field), "User::\$fillable must not admit '{$field}'");
        }
    }

    public function test_user_update_with_request_payload_cannot_raise_privileges_or_balance(): void
    {
        $user = $this->makeUser();

        $user->update([
            'email' => 'changed@example.test',
            'is_admin' => 1,
            'balance' => 77700,
            'token' => 'pwned-token',
        ]);

        $fresh = $user->fresh();
        $this->assertSame('changed@example.test', $fresh->email);
        $this->assertFalse((bool) $fresh->is_admin);
        $this->assertSame(0, (int) $fresh->balance);
        $this->assertNotSame('pwned-token', $fresh->token);
    }

    public function test_admin_generate_creates_user_with_plan(): void
    {
        $plan = $this->makePlan();

        $response = $this->postJson($this->adminPath('/user/generate'), [
            'email_prefix' => 'guardedgen',
            'email_suffix' => 'example.test',
            'plan_id' => $plan->id,
            'expired_at' => time() + 30 * 86400,
        ]);

        $response->assertOk();
        $created = User::byEmail('guardedgen@example.test')->first();
        $this->assertNotNull($created, 'admin generate must still create the user');
        $this->assertSame($plan->id, (int) $created->plan_id);
        $this->assertNotEmpty($created->token);
        $this->assertNotEmpty($created->uuid);
        $this->assertFalse((bool) $created->is_admin);
    }

    public function test_admin_update_user_applies_privileged_fields_through_forcefill_path(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();

        $response = $this->postJson($this->adminPath('/user/update'), [
            'id' => $user->id,
            'email' => 'adminedited@example.test',
            'balance' => 50,
            'is_admin' => 1,
            'plan_id' => $plan->id,
            'expired_at' => time() + 10 * 86400,
        ]);

        $response->assertOk();
        $fresh = $user->fresh();
        $this->assertSame('adminedited@example.test', $fresh->email);
        $this->assertSame(5000, (int) $fresh->balance, 'admin balance edit (yuan -> cents) must still apply');
        $this->assertTrue((bool) $fresh->is_admin);
        $this->assertSame($plan->id, (int) $fresh->plan_id);
        $this->assertSame($user->id, $fresh->id, 'the lookup id must never be rewritten by the update payload');
    }

    public function test_admin_set_invite_user_persists_relation_and_commission_attribution_reads_it(): void
    {
        $plan = $this->makePlan();
        $parent = $this->makeUser();
        $child = $this->makeUser();
        $this->assertNull($child->invite_user_id);

        // R-1 regression: the endpoint must actually persist
        // invite_user_id (it is not on the User $fillable allow-list,
        // so a plain instance update() silently discarded it).
        $response = $this->postJson($this->adminPath('/user/setInviteUser'), [
            'id' => $child->id,
            'invite_user_id' => $parent->id,
        ]);
        $response->assertOk();
        $this->assertSame($parent->id, (int) $child->fresh()->invite_user_id,
            'setInviteUser must persist invite_user_id to the database');

        // Commission attribution (OrderService::setInvite, run inside
        // createFromRequest) must read the relation back and stamp it
        // onto the child's order.
        $order = OrderService::createFromRequest($child->fresh(), $plan, 'month_price')->refresh();
        $this->assertSame($parent->id, (int) $order->invite_user_id,
            'commission attribution must read the persisted invite_user_id');

        // Clearing the inviter through the same endpoint persists too.
        $response = $this->postJson($this->adminPath('/user/setInviteUser'), [
            'id' => $child->id,
            'invite_user_id' => null,
        ]);
        $response->assertOk();
        $this->assertNull($child->fresh()->invite_user_id,
            'setInviteUser must persist clearing invite_user_id');
    }

    // ---------- D-P1-19: Order ----------

    public function test_order_fill_blocks_status_amounts_and_commission_fields(): void
    {
        $order = new Order();
        $order->fill([
            'id' => 42,
            'user_id' => 9,
            'plan_id' => 5,
            'period' => 'monthly',
            'coupon_id' => 3,
            'trade_no' => 'pwned-trade-no',
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1,
            'handling_amount' => 0,
            'balance_amount' => 0,
            'discount_amount' => 0,
            'paid_at' => time(),
            'callback_no' => 'pwned-callback',
            'commission_status' => 1,
            'commission_balance' => 100,
        ]);

        $this->assertSame(5, $order->plan_id);
        $this->assertSame('monthly', $order->period);
        $this->assertSame(3, $order->coupon_id);

        foreach (['id', 'user_id', 'trade_no', 'status', 'total_amount', 'handling_amount', 'balance_amount', 'discount_amount', 'paid_at', 'callback_no', 'commission_status', 'commission_balance'] as $field) {
            $this->assertNull($order->getAttribute($field), "Order::\$fillable must not admit '{$field}'");
        }
    }

    public function test_order_service_creation_and_admin_order_update_still_work(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();

        // User checkout creation path (OrderService computes amounts).
        $order = OrderService::createFromRequest($user, $plan, 'month_price')->refresh();
        $this->assertSame($user->id, (int) $order->user_id);
        $this->assertSame($plan->id, (int) $order->plan_id);
        $this->assertSame(2900, (int) $order->total_amount);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->status);
        $this->assertNotEmpty($order->trade_no);

        // Admin order operation: queue a completed order for commission payout.
        $order->forceFill(['status' => Order::STATUS_COMPLETED])->save();
        $response = $this->postJson($this->adminPath('/order/update'), [
            'trade_no' => $order->trade_no,
            'commission_status' => 1,
        ]);
        $response->assertOk();
        $this->assertSame(1, (int) $order->fresh()->commission_status);
    }

    // ---------- D-P1-20: Setting & SubscribeTemplate ----------

    public function test_setting_create_blocks_client_supplied_id(): void
    {
        $maxIdBefore = (int) Setting::max('id');
        $setting = Setting::create([
            'id' => 999,
            'name' => 'guarded_key',
            'value' => 'v1',
            'group' => 'guarded_group',
        ]);

        // The id must be the next server-side auto-increment value, not
        // merely "not 999": no row may exist under the client id, and
        // the persisted row (found by name) carries the generated id.
        $this->assertSame($maxIdBefore + 1, (int) $setting->id);
        $this->assertDatabaseMissing('v2_settings', ['id' => 999]);
        $this->assertSame((int) $setting->id, (int) DB::table('v2_settings')->where('name', 'guarded_key')->value('id'));
        $this->assertSame('guarded_key', $setting->name);
        $this->assertSame('v1', DB::table('v2_settings')->where('name', 'guarded_key')->value('value'));
        $this->assertSame('guarded_group', DB::table('v2_settings')->where('name', 'guarded_key')->value('group'));

        // The internal createOrUpdate path keeps working on the allow-list.
        Setting::createOrUpdate('guarded_key', 'v2');
        $this->assertSame('v2', DB::table('v2_settings')->where('name', 'guarded_key')->value('value'));
    }

    public function test_subscribe_template_create_blocks_client_supplied_id(): void
    {
        $maxIdBefore = (int) SubscribeTemplate::max('id');
        $template = SubscribeTemplate::create([
            'id' => 999,
            'name' => 'guarded_tpl',
            'content' => 'content-1',
        ]);

        $this->assertSame($maxIdBefore + 1, (int) $template->id);
        $this->assertDatabaseMissing('v2_subscribe_templates', ['id' => 999]);
        $this->assertSame((int) $template->id, (int) DB::table('v2_subscribe_templates')->where('name', 'guarded_tpl')->value('id'));
        $this->assertSame('content-1', DB::table('v2_subscribe_templates')->where('name', 'guarded_tpl')->value('content'));

        SubscribeTemplate::setContent('guarded_tpl', 'content-2');
        $this->assertSame('content-2', DB::table('v2_subscribe_templates')->where('name', 'guarded_tpl')->value('content'));
    }

    public function test_config_save_persists_settings_and_subscribe_template(): void
    {
        $response = $this->postJson($this->adminPath('/config/save'), [
            'app_name' => 'Guarded Panel',
            'subscribe_template_clash' => 'proxies: []',
        ]);

        $response->assertOk();
        $this->assertSame('Guarded Panel', DB::table('v2_settings')->where('name', 'app_name')->value('value'));
        $this->assertSame('proxies: []', DB::table('v2_subscribe_templates')->where('name', 'clash')->value('content'));
    }
}
