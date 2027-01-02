<?php

namespace Tests\Feature\Admin;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FIX-P10: admin filter/sort column names are whitelisted per controller.
 * Entries naming a non-whitelisted column are ignored (the request still
 * succeeds and returns the unfiltered set); whitelisted entries behave
 * exactly as before the fix.
 */
class AdminFilterWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        Sanctum::actingAs($this->createUser('admin', ['is_admin' => true]));
    }

    private function createUser(string $name, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => $name . '@example.test', 'password' => 'fixture',
            'uuid' => $name, 'token' => $name,
        ]);
    }

    public function test_user_fetch_accepts_page_size_500(): void
    {
        $this->postJson($this->admin . '/user/fetch', ['pageSize' => 500])->assertOk();
    }

    public function test_user_fetch_rejects_page_size_501_with_chinese_message(): void
    {
        $this->app->setLocale('zh-CN');

        $this->postJson($this->admin . '/user/fetch', ['pageSize' => 501])
            ->assertStatus(422)
            ->assertJsonPath('message', '每页数量 不能大于 500。');
    }

    public function test_coupon_fetch_accepts_page_size_500(): void
    {
        $this->postJson($this->admin . '/coupon/fetch', ['pageSize' => 500])->assertOk();
    }

    public function test_coupon_illegal_filter_and_sort_columns_are_ignored(): void
    {
        Coupon::create(['code' => 'ALPHA', 'name' => 'Alpha', 'type' => 1, 'value' => 10, 'started_at' => 1, 'ended_at' => 2]);
        Coupon::create(['code' => 'BETA', 'name' => 'Beta', 'type' => 1, 'value' => 20, 'started_at' => 1, 'ended_at' => 2]);
        $path = $this->admin . '/coupon/fetch';

        // Non-existent / non-whitelisted columns: ignored, both rows returned.
        $this->postJson($path, ['filter' => [['id' => 'not_a_column', 'value' => 'x']]])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($path, ['filter' => [['id' => 'code) OR 1=1 --', 'value' => 'x']]])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($path, ['sort' => [['id' => 'not_a_column', 'desc' => true]]])
            ->assertOk()->assertJsonPath('total', 2);
        // Malformed entries are ignored too.
        $this->postJson($path, ['filter' => [['value' => 'x'], 'oops']])
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_coupon_legal_filter_and_sort_behave_as_before(): void
    {
        Coupon::create(['code' => 'ALPHA', 'name' => 'Alpha', 'type' => 1, 'value' => 10, 'started_at' => 1, 'ended_at' => 2]);
        Coupon::create(['code' => 'BETA', 'name' => 'Beta', 'type' => 1, 'value' => 20, 'started_at' => 1, 'ended_at' => 2]);
        $path = $this->admin . '/coupon/fetch';

        $this->postJson($path, ['filter' => [['id' => 'code', 'value' => 'ALPHA']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'ALPHA');
        $this->postJson($path, ['filter' => [['id' => 'value', 'value' => [20]]]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'BETA');
        $this->postJson($path, ['sort' => [['id' => 'value', 'desc' => true]]])
            ->assertOk()->assertJsonPath('data.0.code', 'BETA');
        $this->postJson($path, ['sort' => [['id' => 'value', 'desc' => false]]])
            ->assertOk()->assertJsonPath('data.0.code', 'ALPHA');
    }

    public function test_order_illegal_filter_columns_are_ignored(): void
    {
        foreach ([1, 2] as $i) {
            Order::forceCreate([
                'invite_user_id' => null, 'user_id' => 1, 'plan_id' => 1,
                'type' => 1, 'period' => 'month_price', 'trade_no' => 'ord-' . $i,
                'total_amount' => 100 * $i,
            ]);
        }
        $path = $this->admin . '/order/fetch';

        $this->postJson($path, ['filter' => [['id' => 'not_a_column', 'value' => 'x']]])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($path, ['filter' => [['id' => 'user.password', 'value' => 'x']]])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($path, ['filter' => [['value' => 'x']]])
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_order_legal_filters_behave_as_before(): void
    {
        foreach ([1, 2] as $i) {
            Order::forceCreate([
                'invite_user_id' => null, 'user_id' => 1, 'plan_id' => 1,
                'type' => 1, 'period' => 'month_price', 'trade_no' => 'ord-' . $i,
                'total_amount' => 100 * $i, 'status' => $i,
            ]);
        }
        $path = $this->admin . '/order/fetch';

        $this->postJson($path, ['filter' => [['id' => 'trade_no', 'value' => 'ord-1']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.trade_no', 'ord-1');
        $this->postJson($path, ['filter' => [['id' => 'status', 'value' => 'eq:2']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.trade_no', 'ord-2');
        $this->postJson($path, ['filter' => [['id' => 'total_amount', 'value' => [100]]]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.trade_no', 'ord-1');
    }

    public function test_user_illegal_filter_columns_are_ignored_including_credentials(): void
    {
        $this->createUser('alpha');
        $this->createUser('beta');
        $path = $this->admin . '/user/fetch';

        // The probe value must match no fixture row: every fixture user has
        // password 'fixture', so filtering password='fixture' would return
        // total=3 whether the credential filter was ignored or applied.
        // A value present in no row makes the two outcomes distinguishable
        // (ignored -> total=3, applied -> total=0).
        foreach (['password', 'token', 'password_salt', 'not_a_column', 'invite_user.password', 'orders.id'] as $field) {
            $this->postJson($path, ['filter' => [['id' => $field, 'value' => 'r2p2079-no-such-value']]])
                ->assertOk()->assertJsonPath('total', 3);
        }
        $this->postJson($path, ['filter' => [['value' => 'x'], 'oops']])
            ->assertOk()->assertJsonPath('total', 3);
    }

    public function test_user_legal_filters_behave_as_before(): void
    {
        $alpha = $this->createUser('alpha');
        $this->createUser('beta', ['invite_user_id' => $alpha->id]);
        $path = $this->admin . '/user/fetch';

        $this->postJson($path, ['filter' => [['id' => 'email', 'value' => 'eq:alpha@example.test']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.email', 'alpha@example.test');
        $this->postJson($path, ['filter' => [['id' => 'invite_user.email', 'value' => 'eq:alpha@example.test']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.email', 'beta@example.test');
        $this->postJson($path, ['filter' => [['id' => 'email', 'value' => ['alpha@example.test', 'beta@example.test']]]])
            ->assertOk()->assertJsonPath('total', 2);
    }
}
