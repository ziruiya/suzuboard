<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendEmailJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FIX2-P3 (P3-1 / P3-2):
 *  - scope='filtered' with no effective filter condition is equivalent
 *    to scope='all' and must be rejected with 422 on ban/sendMail/dumpCSV.
 *    An "effective" condition is exactly what applyFilters() consumes:
 *    a filter entry whose id is whitelisted and which carries a value.
 *    Sort/pagination parameters never count as filter conditions.
 *  - Credential columns (password, token, uuid, password_salt,
 *    remember_token, ...) must not be sortable through AdminSorting;
 *    they fail with the same ApiException('排序参数有误') as unknown
 *    columns, while ordinary columns keep sorting as before.
 */
class UserFilteredScopeAndSortingTest extends TestCase
{
    use RefreshDatabase;

    private string $adminPath;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminPath = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        $this->admin = $this->createUser('admin', ['is_admin' => true]);
        Sanctum::actingAs($this->admin);
    }

    public static function emptyFilterPayloads(): array
    {
        return [
            'no filter key' => [[]],
            'empty filter array' => [['filter' => []]],
            'unknown filter id' => [['filter' => [['id' => 'not_a_column', 'value' => 'x']]]],
            'credential filter id' => [['filter' => [['id' => 'password', 'value' => 'x']]]],
            'filter without value' => [['filter' => [['id' => 'email']]]],
            'malformed filter entry' => [['filter' => ['email']]],
            'sort only is not a filter' => [['sort' => [['id' => 'email', 'desc' => false]]]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyFilterPayloads')]
    public function test_filtered_scope_without_effective_filter_is_422_on_all_bulk_endpoints(array $extra): void
    {
        Bus::fake();
        $victim = $this->createUser('victim');

        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'filtered'] + $extra)
            ->assertStatus(422);
        $this->postJson($this->adminPath . '/user/sendMail', [
            'scope' => 'filtered', 'subject' => 'Fixture', 'content' => 'Fixture',
        ] + $extra)->assertStatus(422);
        $this->postJson($this->adminPath . '/user/dumpCSV', ['scope' => 'filtered'] + $extra)
            ->assertStatus(422);

        $this->assertFalse((bool) $victim->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_filtered_scope_with_real_filter_acts_only_on_subset(): void
    {
        Bus::fake();
        $first = $this->createUser('first');
        $second = $this->createUser('second');
        $filter = [['id' => 'email', 'value' => 'eq:' . $first->email]];

        $this->postJson($this->adminPath . '/user/sendMail', [
            'scope' => 'filtered', 'filter' => $filter,
            'subject' => 'Fixture', 'content' => 'Fixture',
        ])->assertOk()->assertJsonPath('data', true);
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);

        $response = $this->postJson($this->adminPath . '/user/dumpCSV', [
            'scope' => 'filtered', 'filter' => $filter,
        ]);
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString($first->email, $csv);
        $this->assertStringNotContainsString($second->email, $csv);

        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'filtered', 'filter' => $filter,
        ])->assertOk()->assertJsonPath('data', true);
        $this->assertTrue((bool) $first->refresh()->banned);
        $this->assertFalse((bool) $second->refresh()->banned);
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }

    public function test_filtered_scope_with_invalid_sort_still_returns_sort_error(): void
    {
        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'filtered', 'sort' => 'unknown_column',
        ])->assertBadRequest()->assertJsonPath('message', '排序参数有误');
    }

    public function test_explicit_all_scope_is_unchanged(): void
    {
        Bus::fake();
        $first = $this->createUser('first');
        $second = $this->createUser('second');

        $this->postJson($this->adminPath . '/user/sendMail', [
            'scope' => 'all', 'subject' => 'Fixture', 'content' => 'Fixture',
        ])->assertOk()->assertJsonPath('data', true);
        // admin + first + second
        Bus::assertDispatchedTimes(SendEmailJob::class, 3);

        $this->postJson($this->adminPath . '/user/ban', ['scope' => 'all'])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertTrue((bool) $first->refresh()->banned);
        $this->assertTrue((bool) $second->refresh()->banned);
        // F-TP-01-10 re-pinned per rereview verdict B (R2-P2-048,
        // F-P-09-16): same adjudicated semantics as F-TP-01-09 — the
        // bulk ban excludes admins and the operator, so the complete
        // affected set here is first + second and the acting admin
        // stays unbanned. (The sendMail scope 'all' count above,
        // which does include the admin, is outside verdict B and is
        // deliberately untouched.)
        $this->assertFalse((bool) $this->admin->refresh()->banned);
    }

    public static function credentialSortPayloads(): array
    {
        return [
            'password array form' => [['sort' => [['id' => 'password', 'desc' => false]]]],
            'password string form' => [['sort' => 'password', 'sort_type' => 'ASC']],
            'token' => [['sort' => [['id' => 'token', 'desc' => true]]]],
            'uuid' => [['sort' => [['id' => 'uuid', 'desc' => false]]]],
            'password_salt' => [['sort' => [['id' => 'password_salt', 'desc' => false]]]],
            'password_algo' => [['sort' => [['id' => 'password_algo', 'desc' => false]]]],
            'prev_token_hash' => [['sort' => [['id' => 'prev_token_hash', 'desc' => false]]]],
            'remember_token' => [['sort' => [['id' => 'remember_token', 'desc' => false]]]],
            'qualified password' => [['sort' => [['id' => 'v2_user.password', 'desc' => false]]]],
            'credential after legal column' => [['sort' => [['id' => 'email', 'desc' => false], ['id' => 'token', 'desc' => true]]]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('credentialSortPayloads')]
    public function test_credential_columns_are_not_sortable_on_user_fetch(array $payload): void
    {
        $this->createUser('victim');
        $this->postJson($this->adminPath . '/user/fetch', $payload)
            ->assertBadRequest()->assertJsonPath('message', '排序参数有误');
    }

    public function test_credential_sort_is_rejected_on_filtered_bulk_endpoint(): void
    {
        Bus::fake();
        $victim = $this->createUser('victim');
        $this->postJson($this->adminPath . '/user/ban', [
            'scope' => 'filtered',
            'filter' => [['id' => 'email', 'value' => 'eq:' . $victim->email]],
            'sort' => [['id' => 'password', 'desc' => false]],
        ])->assertBadRequest()->assertJsonPath('message', '排序参数有误');
        $this->assertFalse((bool) $victim->refresh()->banned);
    }

    public function test_ordinary_columns_remain_sortable(): void
    {
        $this->createUser('alpha');
        $this->createUser('zeta');

        $this->postJson($this->adminPath . '/user/fetch', ['sort' => 'email', 'sort_type' => 'ASC'])
            ->assertOk()->assertJsonPath('data.0.email', 'admin@example.test');
        $this->postJson($this->adminPath . '/user/fetch', [
            'sort' => [['id' => 'email', 'desc' => true]],
        ])->assertOk()->assertJsonPath('data.0.email', 'zeta@example.test');

        Order::forceCreate([
            'invite_user_id' => null, 'user_id' => 1, 'plan_id' => 1,
            'type' => 1, 'period' => 'month_price', 'trade_no' => 'order-low',
            'total_amount' => 10,
        ]);
        Order::forceCreate([
            'invite_user_id' => null, 'user_id' => 1, 'plan_id' => 1,
            'type' => 1, 'period' => 'month_price', 'trade_no' => 'order-high',
            'total_amount' => 99,
        ]);
        $this->postJson($this->adminPath . '/order/fetch', ['sort' => 'total_amount', 'sort_type' => 'DESC'])
            ->assertOk()->assertJsonPath('data.0.trade_no', 'order-high');
    }

    private function createUser(string $name, array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => $name . '@example.test', 'password' => 'fixture',
            'uuid' => $name, 'token' => $name,
        ]);
    }
}
