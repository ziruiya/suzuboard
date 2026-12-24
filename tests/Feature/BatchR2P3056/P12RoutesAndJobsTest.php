<?php

namespace Tests\Feature\BatchR2P3056;

use App\Jobs\NodeUserSyncJob;
use App\Jobs\PollPaymentVerificationJob;
use App\Jobs\SendEmailJob;
use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\TrafficPendingCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * R2-P3-056 (P-12 singles): route-form, job-guard and traffic-accounting
 * regressions for F-P-12-02/03/04/05/07/09..22 (09 lives in the
 * enterprise test file).
 */
class P12RoutesAndJobsTest extends TestCase
{
    use RefreshDatabase;

    private function routeUris(): array
    {
        return collect(Route::getRoutes())->map(fn ($r) => $r->uri())->all();
    }

    public function test_legacy_log3_prefixes_registered_by_default(): void
    {
        $uris = $this->routeUris();
        $this->assertContains('api/v2/diagnostics/browse-log/batches', $uris);
        $this->assertContains('api/v2/diagnostics/browse/batches', $uris);
        $this->assertContains('api/v2/diagnostics/destlog/commands', $uris);
        $this->assertContains('api/v2/diagnostics/dest/commands', $uris);
    }

    public function test_legacy_log3_prefixes_can_be_retired_by_config(): void
    {
        config(['log3.legacy_prefixes_enabled' => false]);
        $router = new \Illuminate\Routing\Router($this->app['events'], $this->app);
        (new \App\Http\Routes\V2\Log3BrowseRoute())->map($router);
        (new \App\Http\Routes\V2\Log3DestlogRoute())->map($router);
        $uris = collect($router->getRoutes())->map(fn ($r) => $r->uri())->all();
        $this->assertNotContains('diagnostics/browse-log/batches', $uris);
        $this->assertNotContains('diagnostics/destlog/commands', $uris);
        $this->assertContains('diagnostics/browse/batches', $uris);
        $this->assertContains('diagnostics/dest/commands', $uris);
    }

    public function test_reset_security_is_post_only_on_v1_and_v2(): void
    {
        foreach (['api/v1/user/resetSecurity', 'api/v2/user/resetSecurity'] as $uri) {
            $route = collect(Route::getRoutes())->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertContains('POST', $route->methods());
            $this->assertNotContains('GET', $route->methods());
        }
    }

    public function test_token2login_accepts_post_and_passport_endpoints_are_throttled(): void
    {
        foreach (['api/v1/passport/auth/token2Login', 'api/v2/passport/auth/token2Login'] as $uri) {
            $methods = collect(Route::getRoutes())
                ->filter(fn ($r) => $r->uri() === $uri)
                ->flatMap(fn ($r) => $r->methods())->unique()->all();
            $this->assertContains('GET', $methods, $uri);
            $this->assertContains('POST', $methods, $uri);
        }
        foreach (['api/v1/passport/auth/login' => 'throttle:30,1',
                     'api/v2/passport/auth/login' => 'throttle:30,1',
                     'api/v1/passport/comm/sendEmailVerify' => 'throttle:10,1',
                     'api/v2/passport/comm/sendEmailVerify' => 'throttle:10,1',
                     'api/v1/passport/auth/forget' => 'throttle:10,1',
                     'api/v2/passport/auth/forget' => 'throttle:10,1'] as $uri => $mw) {
            $route = collect(Route::getRoutes())->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertContains($mw, $route->gatherMiddleware(), $uri);
        }
    }

    public function test_node_user_sync_unknown_action_is_logged_not_silent(): void
    {
        Log::spy();
        (new NodeUserSyncJob(123, 'updatted'))->handle();
        Log::shouldHaveReceived('warning')
            ->with('NodeUserSyncJob: unknown action dropped', \Mockery::on(
                fn ($ctx) => ($ctx['action'] ?? null) === 'updatted' && ($ctx['user_id'] ?? null) === 123
            ));
    }

    public function test_node_user_sync_updated_for_deleted_user_without_group_converges(): void
    {
        // Must not throw and must take the remove-from-all-groups path
        // (same as 'deleted'); with no servers it is a no-op.
        (new NodeUserSyncJob(999001, 'updated', null))->handle();
        $this->addToAssertionCount(1);
    }

    public function test_send_email_job_payload_is_minimised(): void
    {
        $job = new SendEmailJob([
            'email' => 'a@example.com',
            'event_key' => 'email_verify',
            'template_name' => 'verify',
            'template_value' => ['code' => 123456, 'password' => 'should-not-persist'],
            'auth_data' => 'should-not-persist',
            'token' => 'should-not-persist',
        ]);
        $params = (function () {
            return $this->params;
        })->call($job);
        $this->assertArrayNotHasKey('auth_data', $params);
        $this->assertArrayNotHasKey('token', $params);
        $this->assertArrayNotHasKey('password', $params['template_value']);
        $this->assertSame(123456, $params['template_value']['code']);
    }

    public function test_poll_payment_job_missing_payment_row_returns_without_exception(): void
    {
        $user = User::forceCreate([
            'email' => 'p12poll@example.com', 'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32),
        ]);
        $order = Order::forceCreate(['user_id' => $user->id, 'trade_no' => 'P12POLL1', 'status' => Order::STATUS_PENDING, 'type' => 1, 'total_amount' => 100, 'plan_id' => 1, 'period' => 'monthly']);
        OrderPaymentAttempt::forceCreate(['order_id' => $order->id, 'payment_id' => 999999, 'payable_cents' => 100]);
        // Previously: Payment::findOrFail threw ModelNotFoundException and
        // failed() fired the "Polling exhausted" high-severity alert.
        (new PollPaymentVerificationJob($order->id))->handle();
        $this->addToAssertionCount(1);
    }

    public function test_stat_server_job_skips_malformed_rows_with_warning(): void
    {
        Log::spy();
        $server = Server::query()->create([
            'name' => 'p12', 'type' => 'vless', 'host' => 'p12.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'rate' => 1, 'sort' => 1,
        ]);
        $job = new StatServerJob(['id' => $server->id, 'rate' => 1], [[100, 200], [300]], 'vless', 'd', null, null, null, strtotime('2026-11-20 10:00:00'));
        $job->handle();
        $stat = StatServer::where('server_id', $server->id)->first();
        $this->assertSame(100, (int) $stat->u);
        $this->assertSame(200, (int) $stat->d);
        Log::shouldHaveReceived('warning')->with('StatServerJob: malformed traffic row skipped', \Mockery::any());
    }

    public function test_stat_user_job_defaults_missing_rate_to_one(): void
    {
        $user = User::forceCreate([
            'email' => 'p12stat@example.com', 'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32),
        ]);
        $server = Server::query()->create([
            'name' => 'p12b', 'type' => 'vless', 'host' => 'p12b.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'rate' => 1, 'sort' => 2,
        ]);
        // No 'rate' key at all: previously the whole batch died on an
        // undefined-key ErrorException.
        (new StatUserJob(['id' => $server->id, 'type' => 'vless'], [$user->id => [100, 200]], 'vless', 'd', null, null, null, strtotime('2026-11-20 10:00:00')))->handle();
        $stat = StatUser::where('user_id', $user->id)->first();
        $this->assertNotNull($stat);
        $this->assertSame(100, (int) $stat->u);
        $this->assertSame(200, (int) $stat->d);
    }

    public function test_stat_user_job_plugin_mirror_failure_rolls_back_batch(): void
    {
        $user = User::forceCreate([
            'email' => 'p12plug@example.com', 'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32),
        ]);
        $server = Server::query()->create([
            'name' => 'p12c', 'type' => 'http', 'host' => 'p12c.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'rate' => 1, 'sort' => 3,
        ]);
        // The mirror table has no migration in this codebase; create a
        // broken stand-in (missing the u/d columns the upsert writes) so
        // processPluginStat fails. Previously the failure was swallowed
        // and the main stat committed anyway.
        \Illuminate\Support\Facades\Schema::create('v2_stat_plugin', function ($table) {
            $table->increments('id');
            $table->unsignedBigInteger('user_id');
        });
        $thrown = false;
        try {
            (new StatUserJob(['id' => $server->id, 'rate' => 1, 'type' => 'http'], [$user->id => [100, 200]], 'http', 'd', null, null, null, strtotime('2026-11-20 10:00:00')))->handle();
        } catch (\Throwable $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'mirror failure must propagate');
        $this->assertSame(0, StatUser::where('user_id', $user->id)->count(), 'batch must roll back with the mirror');
    }

    public function test_traffic_fetch_truncates_and_only_checks_charged_users(): void
    {
        $user = User::forceCreate([
            'email' => 'p12fetch@example.com', 'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32),
            'u' => 0, 'd' => 0, 'last_reset_at' => null,
        ]);
        $skipped = User::forceCreate([
            'email' => 'p12skip@example.com', 'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => \Illuminate\Support\Str::random(32),
            'u' => 0, 'd' => 0, 'last_reset_at' => 2000,
        ]);
        $job = new TrafficFetchJob(
            ['id' => 1, 'rate' => 1.5],
            [$user->id => [101, 201], $skipped->id => [500, 500]],
            'vless',
            1500,
            null, null, null,
            1000, // collectedFrom
            1500  // collectedTo <= skipped.last_reset_at (2000) -> previous period
        );
        $job->handle();
        $fresh = $user->fresh();
        // intval(101*1.5)=151, intval(201*1.5)=301 — one rounding rule with StatUserJob.
        $this->assertSame(151, (int) $fresh->u);
        $this->assertSame(301, (int) $fresh->d);
        $this->assertSame(0, (int) $skipped->fresh()->u);
        $checked = TrafficPendingCheck::query()->pluck('user_id')->all();
        $this->assertContains($user->id, $checked);
        $this->assertNotContains($skipped->id, $checked);
    }
}
