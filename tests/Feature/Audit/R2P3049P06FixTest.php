<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\MachineFulfillmentController;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Knowledge;
use App\Models\MachineFulfillment;
use App\Models\User;
use App\Services\Machine\MachineFulfillmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * R2-P3-049 (P-06 singles): GiftCard 03/04/05/06, Knowledge 09/10/11,
 * MachineFulfillment 30/31.
 */
class R2P3049P06FixTest extends TestCase
{
    use RefreshDatabase;

    private string $admin;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
        $this->adminUser = User::forceCreate([
            'email' => 'r2p3049-admin@example.test', 'password' => 'fixture',
            'uuid' => 'r2p3049-admin', 'token' => 'r2p3049-admin', 'is_admin' => 1,
        ]);
        Sanctum::actingAs($this->adminUser);
        config(['cache.default' => 'array']);
    }

    private function makeTemplate(array $overrides = []): GiftCardTemplate
    {
        return GiftCardTemplate::forceCreate(array_merge([
            'name' => 'tpl-' . bin2hex(random_bytes(3)),
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'rewards' => ['balance' => 100],
            'admin_id' => $this->adminUser->id,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeCode(int $templateId, string $batchId = 'batch-r2p3049'): GiftCardCode
    {
        return GiftCardCode::forceCreate([
            'template_id' => $templateId,
            'code' => 'GC' . strtoupper(bin2hex(random_bytes(6))),
            'batch_id' => $batchId,
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    // ---------- F-P-06-03: export filename sanitisation ----------

    public function test_export_codes_filename_strips_header_breaking_characters(): void
    {
        $template = $this->makeTemplate();
        $evil = 'b"ad' . "\r\n" . 'X-Injected: 1';
        $this->makeCode($template->id, $evil);

        $response = $this->get($this->admin . '/gift-card/export-codes?batch_id=' . urlencode($evil));
        $response->assertOk();
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        // Only the opening/closing quotes of the filename itself may remain.
        $this->assertSame(2, substr_count($disposition, '"'));
        $this->assertStringContainsString('gift_cards_b_ad__X-Injected__1.txt', $disposition);
    }

    // ---------- F-P-06-04: templates list aggregates counts ----------

    public function test_templates_list_uses_aggregate_counts_not_per_row_queries(): void
    {
        $templates = collect(range(1, 3))->map(fn () => $this->makeTemplate());
        foreach ($templates as $i => $template) {
            $this->makeCode($template->id);
            $this->makeCode($template->id);
            GiftCardUsage::forceCreate([
                'code_id' => $this->makeCode($template->id)->id,
                'template_id' => $template->id,
                'user_id' => $this->adminUser->id,
                'rewards_given' => [],
                'created_at' => time(),
            ]);
        }

        DB::enableQueryLog();
        $response = $this->getJson($this->admin . '/gift-card/templates?per_page=15');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $response->assertOk();
        $rows = collect($response->json('data.data') ?? $response->json('data') ?? []);
        $first = $rows->firstWhere('id', $templates[0]->id);
        $this->assertSame(3, (int) $first['codes_count']);
        $this->assertSame(1, (int) $first['used_count']);
        $perRowCounts = array_filter($queries, static fn (string $q): bool =>
            (bool) preg_match('/count\(\*\) as aggregate from "v2_gift_card_(code|usage)"/', $q));
        $this->assertCount(0, $perRowCounts, 'per-template count queries remain: ' . json_encode($perRowCounts));
    }

    // ---------- F-P-06-05: usages email masking ----------

    public function test_usages_masks_user_email_like_other_surfaces(): void
    {
        $template = $this->makeTemplate();
        $user = User::forceCreate([
            'email' => 'someone@example.test', 'password' => 'fixture',
            'uuid' => 'r2p3049-user', 'token' => 'r2p3049-user', 'is_admin' => 0,
        ]);
        $code = $this->makeCode($template->id);
        GiftCardUsage::forceCreate([
            'code_id' => $code->id,
            'template_id' => $template->id,
            'user_id' => $user->id,
            'rewards_given' => [],
            'created_at' => time(),
        ]);

        $response = $this->getJson($this->admin . '/gift-card/usages');
        $response->assertOk();
        $emails = collect($response->json('data.data') ?? $response->json('data') ?? [])->pluck('user_email');
        $this->assertTrue($emails->contains('som***@***'), 'masked email missing: ' . $emails->toJson());
        $this->assertFalse($emails->contains('someone@example.test'));
    }

    // ---------- F-P-06-06: nested config validation ----------

    public function test_create_template_rejects_malformed_nested_config(): void
    {
        $base = ['name' => 'bad', 'type' => 1];
        $this->postJson($this->admin . '/gift-card/create-template',
            $base + ['rewards' => ['balance' => -5]])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/create-template',
            $base + ['rewards' => ['invite_reward_rate' => 1.5]])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/create-template',
            $base + ['rewards' => ['plan_id' => 0]])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/create-template',
            $base + ['rewards' => ['balance' => 100], 'conditions' => ['allowed_plans' => ['abc']]])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/create-template',
            $base + ['rewards' => ['balance' => 100], 'limits' => ['max_use_per_user' => 0]])->assertUnprocessable();
        $this->assertSame(0, GiftCardTemplate::count());

        $this->postJson($this->admin . '/gift-card/create-template', [
            'name' => 'good', 'type' => 1,
            'rewards' => ['balance' => 100, 'invite_reward_rate' => 0.2, 'expire_days' => 30],
            'conditions' => ['new_user_only' => true, 'allowed_plans' => [1, 2]],
            'limits' => ['max_use_per_user' => 3, 'cooldown_hours' => 24],
        ])->assertOk();
        $this->assertSame(1, GiftCardTemplate::count());
    }

    public function test_update_template_rejects_malformed_nested_config(): void
    {
        $template = $this->makeTemplate();
        $this->postJson($this->admin . '/gift-card/update-template', [
            'id' => $template->id, 'rewards' => ['expire_days' => -1],
        ])->assertUnprocessable();
        $this->postJson($this->admin . '/gift-card/update-template', [
            'id' => $template->id, 'rewards' => ['expire_days' => 30],
        ])->assertOk();
    }

    // ---------- F-P-06-09: update-branch failure wording ----------

    public function test_knowledge_save_update_failure_says_update_not_create(): void
    {
        Knowledge::forceCreate([
            'category' => 'faq', 'language' => 'zh-CN', 'title' => 't', 'body' => 'b',
            'created_at' => time(), 'updated_at' => time(),
        ]);
        // Force the update branch into its catch block.
        Schema::drop('v2_knowledge');
        $response = $this->postJson($this->admin . '/knowledge/save', [
            'id' => 1, 'category' => 'faq', 'language' => 'zh-CN', 'title' => 't2', 'body' => 'b2',
        ]);
        $response->assertStatus(500)->assertJsonPath('message', '更新失败');
    }

    // ---------- F-P-06-10: getCategory distinct ----------

    public function test_knowledge_get_category_returns_distinct_names(): void
    {
        foreach (['faq', 'faq', 'guide', 'faq'] as $i => $category) {
            Knowledge::forceCreate([
                'category' => $category, 'language' => 'zh-CN', 'title' => 't' . $i, 'body' => 'b',
                'created_at' => time(), 'updated_at' => time(),
            ]);
        }
        DB::enableQueryLog();
        $response = $this->getJson($this->admin . '/knowledge/getCategory');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $response->assertOk();
        $data = $response->json('data');
        sort($data);
        $this->assertSame(['faq', 'guide'], $data);
        // The old implementation loaded every column of the whole table;
        // the fix must select only the category column, distinctly.
        $fullLoads = array_filter($queries, static fn (string $q): bool =>
            (bool) preg_match('/select \* from "v2_knowledge"/', $q));
        $this->assertCount(0, $fullLoads, 'getCategory still loads the whole table: ' . json_encode($fullLoads));
        $distinct = array_filter($queries, static fn (string $q): bool =>
            str_contains($q, 'distinct') && str_contains($q, '"category"'));
        $this->assertNotCount(0, $distinct, 'no distinct category query seen: ' . json_encode($queries));
    }

    // ---------- F-P-06-11: dead import removed (structural) ----------

    public function test_knowledge_controller_has_no_dead_sort_import(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/V2/Admin/KnowledgeController.php'));
        $this->assertStringNotContainsString('KnowledgeSort', $source);
    }

    // ---------- F-P-06-30 / 31: MachineFulfillment mutate guards ----------

    private function makeFulfilment(): MachineFulfillment
    {
        return MachineFulfillment::forceCreate([
            'order_id' => 91001, 'user_id' => $this->adminUser->id, 'plan_id' => 1,
            'region_code' => 'HK', 'region_name' => '香港', 'status' => 'PAID_PENDING_PURCHASE',
        ]);
    }

    private function fulfilmentRequest(?User $user): Request
    {
        $request = Request::create('/machine-fulfillment', 'POST', ['confirm' => true]);
        $request->setUserResolver(static fn () => $user);
        return $request;
    }

    public function test_mutate_logs_and_answers_controlled_500_on_service_type_error(): void
    {
        $f = $this->makeFulfilment();
        $service = Mockery::mock(MachineFulfillmentService::class);
        $service->shouldReceive('startPurchase')->andThrow(new \TypeError('synthetic type error'));
        $this->app->instance(MachineFulfillmentService::class, $service);

        $controller = $this->app->make(MachineFulfillmentController::class);
        $response = $controller->startPurchase($this->fulfilmentRequest($this->adminUser), $f->id);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('操作失败', $response->getData(true)['message'] ?? null);
    }

    public function test_mutate_rejects_null_actor_before_service(): void
    {
        $f = $this->makeFulfilment();
        $service = Mockery::mock(MachineFulfillmentService::class);
        $service->shouldNotReceive('startPurchase');
        $this->app->instance(MachineFulfillmentService::class, $service);

        $controller = $this->app->make(MachineFulfillmentController::class);
        $response = $controller->startPurchase($this->fulfilmentRequest(null), $f->id);
        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_mutate_with_actor_and_healthy_service_still_succeeds(): void
    {
        $f = $this->makeFulfilment();
        $service = Mockery::mock(MachineFulfillmentService::class);
        $service->shouldReceive('startPurchase')->andReturn($f);
        $this->app->instance(MachineFulfillmentService::class, $service);

        $controller = $this->app->make(MachineFulfillmentController::class);
        $response = $controller->startPurchase($this->fulfilmentRequest($this->adminUser), $f->id);
        $this->assertSame(200, $response->getStatusCode());
    }
}
