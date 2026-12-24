<?php

namespace Tests\Feature\Audit;

use App\Jobs\SendEmailJob;
use App\Models\Coupon;
use App\Models\Knowledge;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelBTest extends TestCase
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

    public function test_order_null_filters_and_sort_forms(): void
    {
        foreach ([null, 15, 20] as $index => $inviter) {
            Order::forceCreate([
                'invite_user_id' => $inviter, 'user_id' => 1, 'plan_id' => 1,
                'type' => 1, 'period' => 'month_price', 'trade_no' => 'order-' . $index,
                'total_amount' => 100 - $index,
            ]);
        }

        $path = $this->admin . '/order/fetch';
        $this->postJson($path, [
            'filter' => [['id' => 'invite_user_id', 'value' => 'NULL:ignored']],
        ])->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.trade_no', 'order-0');

        $this->postJson($path, [
            'filter' => [['id' => 'invite_user_id', 'value' => 'notnull:']],
            'sort' => [['id' => 'total_amount', 'desc' => false]],
        ])->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.trade_no', 'order-2');

        $this->postJson($path, ['sort' => 'total_amount', 'sort_type' => 'DESC'])
            ->assertOk()->assertJsonPath('data.0.trade_no', 'order-0');
    }

    public function test_coupon_update_returns_success_and_distinct_errors(): void
    {
        $coupon = Coupon::create([
            'code' => 'fixture', 'name' => 'Fixture', 'type' => 1, 'value' => 10,
            'started_at' => 1, 'ended_at' => 2,
        ]);
        $path = $this->admin . '/coupon/update';

        $this->postJson($path, ['id' => $coupon->id, 'show' => true])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertTrue($coupon->refresh()->show);

        $level = DB::transactionLevel();
        $this->postJson($path, ['id' => $coupon->id + 1, 'show' => true])
            ->assertBadRequest()->assertJsonPath('message', '优惠券不存在');
        $this->assertSame($level, DB::transactionLevel());

        Event::listen('eloquent.updated: ' . Coupon::class, static function () {
            throw new \RuntimeException('Fixture save failure');
        });
        $this->postJson($path, ['id' => $coupon->id, 'show' => false])
            ->assertStatus(500)->assertJsonPath('message', '保存失败');
        $this->assertSame($level, DB::transactionLevel());
        $this->assertTrue($coupon->refresh()->show);
    }

    public function test_user_fetch_preserves_sort_order_and_computed_field(): void
    {
        $this->createUser('alpha', ['u' => 10]);
        $this->createUser('zeta', ['d' => 20]);

        $this->postJson($this->admin . '/user/fetch', [
            'sort' => [['id' => 'total_used', 'desc' => true], ['id' => 'email', 'desc' => false]],
        ])->assertOk()->assertJsonPath('data.0.email', 'zeta@example.test');

        $this->postJson($this->admin . '/user/fetch', ['sort' => 'email', 'sort_type' => 'ASC'])
            ->assertOk()->assertJsonPath('data.0.email', 'admin@example.test');
    }

    public function test_filtered_bulk_actions_accept_both_sort_forms(): void
    {
        Bus::fake();
        $first = $this->createUser('first');
        $second = $this->createUser('second');
        $payload = [
            'scope' => 'filtered',
            'filter' => [['id' => 'email', 'value' => 'eq:' . $first->email]],
            'subject' => 'Fixture', 'content' => 'Fixture',
        ];

        foreach ([
            ['sort' => 'email', 'sort_type' => 'ASC'],
            ['sort' => [['id' => 'email', 'desc' => false]]],
            [],
        ] as $sort) {
            $this->postJson($this->admin . '/user/sendMail', $payload + $sort)
                ->assertOk()->assertJsonPath('data', true);
            $this->postJson($this->admin . '/user/ban', $payload + $sort)
                ->assertOk()->assertJsonPath('data', true);
        }

        Bus::assertDispatchedTimes(SendEmailJob::class, 3);
        $this->assertTrue((bool) $first->refresh()->banned);
        $this->assertFalse((bool) $second->refresh()->banned);
    }

    public function test_all_sorting_entry_points_return_controlled_parameter_errors(): void
    {
        foreach (['order/fetch', 'user/fetch', 'user/dumpCSV', 'user/sendMail', 'user/ban'] as $endpoint) {
            foreach ([
                ['sort' => 'unknown_column'],
                ['sort' => ['email']],
                ['sort' => [['id' => 'id', 'desc' => false], ['id' => 'unknown_column', 'desc' => true]]],
                ['sort' => [['id' => 'id', 'desc' => 'invalid']]],
                ['sort' => 'id', 'sort_type' => 'invalid'],
            ] as $sort) {
                $this->postJson($this->admin . '/' . $endpoint, $sort + [
                    'scope' => 'filtered', 'subject' => 'Fixture', 'content' => 'Fixture',
                ])->assertBadRequest()->assertJsonPath('message', '排序参数有误');
            }
        }
    }

    public static function sortableRecords(): array
    {
        return [
            'knowledge' => ['knowledge', Knowledge::class, [
                'language' => 'en-US', 'category' => 'Fixture', 'title' => 'Fixture', 'body' => 'Fixture',
            ]],
            'payment' => ['payment', Payment::class, [
                'uuid' => 'fixture', 'payment' => 'Stripe', 'name' => 'Fixture', 'config' => [],
            ]],
            'plan' => ['plan', Plan::class, [
                'group_id' => 1, 'transfer_enable' => 1, 'name' => 'Fixture',
            ]],
        ];
    }

    #[DataProvider('sortableRecords')]
    public function test_missing_final_sort_id_rolls_back_prior_writes(string $endpoint, string $model, array $attributes): void
    {
        $first = $model::forceCreate($attributes + ['sort' => 10]);
        $second = $model::forceCreate($attributes + ['sort' => 20]);
        $before = [$first->refresh()->getRawOriginal(), $second->refresh()->getRawOriginal()];
        $writes = [];
        Event::listen('eloquent.updated: ' . $model, static function ($record) use (&$writes) {
            $writes[$record->id] = $record->fresh()->sort;
        });

        $path = $this->admin . '/' . $endpoint . '/sort';
        $this->postJson($path, ['ids' => [$second->id, $first->id, $second->id + 1]])
            ->assertBadRequest()->assertJsonPath('message', '参数有误');
        $this->assertSame([$second->id => 1, $first->id => 2], $writes);
        $this->assertSame($before, [$first->refresh()->getRawOriginal(), $second->refresh()->getRawOriginal()]);

        $this->postJson($path, ['ids' => [(string) $second->id, $first->id]])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertSame(2, $first->refresh()->sort);
        $this->assertSame(1, $second->refresh()->sort);
    }

    private function createUser(string $name, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => $name . '@example.test', 'password' => 'fixture',
            'uuid' => $name, 'token' => $name,
        ]);
    }
}
