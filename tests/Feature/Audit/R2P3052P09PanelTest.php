<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\ThemeController;
use App\Http\Controllers\V2\Admin\TrafficResetController;
use App\Http\Controllers\V2\Admin\UpdateController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Http\Controllers\V2\Client\AppController;
use App\Http\Controllers\V2\Diagnostics\Log3BrowseController;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TotpTestCase;

class R2P3052P09PanelTest extends TotpTestCase
{
    // ---------- Theme ----------
    public function test_theme_upload_error_does_not_leak_exception_message(): void
    {
        $service = $this->mock(ThemeService::class);
        $service->shouldReceive('upload')->andThrow(new \RuntimeException('SECRET_PATH_/var/www/private'));
        $controller = new ThemeController($service);
        $zip = tempnam(sys_get_temp_dir(), 'z') . '.zip';
        $za = new \ZipArchive();
        $za->open($zip, \ZipArchive::CREATE);
        $za->addFromString('a.txt', 'x');
        $za->close();
        $request = Request::create('/x', 'POST', [], [], ['file' => new UploadedFile($zip, 'theme.zip', 'application/zip', null, true)]);
        try {
            $controller->upload($request);
            $this->fail('expected ApiException');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertStringNotContainsString('SECRET_PATH', $e->getMessage());
        }
    }

    public function test_theme_name_validation_rejects_path_segments(): void
    {
        $service = $this->mock(ThemeService::class);
        $calls = 0;
        $service->shouldReceive('delete')->andReturnUsing(function () use (&$calls) {
            $calls++;
        });
        $controller = new ThemeController($service);
        try {
            $controller->delete(Request::create('/x', 'POST', ['name' => '../evil']));
            $this->fail('expected ValidationException');
        } catch (ValidationException) {
            $this->assertSame(0, $calls);
        }
    }

    public function test_theme_name_validation_accepts_plain_name(): void
    {
        $service = $this->mock(ThemeService::class);
        $service->shouldReceive('delete')->once()->with('my-theme_1.2');
        $controller = new ThemeController($service);
        $controller->delete(Request::create('/x', 'POST', ['name' => 'my-theme_1.2']));
        $this->addToAssertionCount(1);
    }

    // ---------- Totp 05 ----------
    public function test_totp_setup_is_rate_limited(): void
    {
        // F-TP-25-20: admin endpoints need an explicit admin opt-in;
        // the F-P-09-05 setup rate limit guards the ADMIN totp setup.
        $user = $this->makeUser(['is_admin' => 1]);
        Sanctum::actingAs($user);
        $base = dirname(route('totp.setup', [], false));
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("$base/setup")->assertOk();
        }
        $this->postJson("$base/setup")->assertStatus(429);
    }

    // ---------- TrafficReset ----------
    public function test_traffic_logs_per_page_capped_at_100(): void
    {
        $controller = app(TrafficResetController::class);
        $this->expectException(ValidationException::class);
        $controller->logs(Request::create('/x', 'GET', ['per_page' => 10000]));
    }

    public function test_traffic_logs_email_like_is_escaped(): void
    {
        $bindings = [];
        DB::listen(function ($q) use (&$bindings) {
            foreach ($q->bindings as $b) {
                if (is_string($b) && str_contains($b, '%')) {
                    $bindings[] = $b;
                }
            }
        });
        $controller = app(TrafficResetController::class);
        $controller->logs(Request::create('/x', 'GET', ['user_email' => 'a%b_c']));
        $this->assertContains('%a\%b\_c%', $bindings);
    }

    // ---------- Update 09/10 ----------
    public function test_update_execute_requires_actor_and_audits(): void
    {
        $service = $this->mock(UpdateService::class);
        $service->shouldReceive('executeUpdate')->andReturn(['success' => true, 'message' => 'ok']);
        $controller = new UpdateController($service);
        Log::spy();
        $anon = $controller->executeUpdate(Request::create('/x', 'POST'));
        $this->assertSame(401, $anon->getStatusCode());
        $user = $this->makeUser();
        $request = Request::create('/x', 'POST');
        $request->setUserResolver(fn () => $user);
        $controller->executeUpdate($request);
        Log::shouldHaveReceived('info')->with('admin.update.execute', \Mockery::on(fn ($c) => (int) $c['actor_id'] === (int) $user->id));
        $this->addToAssertionCount(1);
    }

    // ---------- User ----------
    public function test_reset_secret_validates_id(): void
    {
        $controller = app(UserController::class);
        $this->expectException(ValidationException::class);
        $controller->resetSecret(Request::create('/x', 'POST', []));
    }

    public function test_reset_secret_failure_is_not_success(): void
    {
        $user = $this->makeUser();
        $failing = $this->mock(\App\Services\SubscriptionTokenService::class);
        $failing->shouldReceive('resetForAdmin')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(\App\Services\SubscriptionTokenService::class, $failing);
        $controller = app(UserController::class);
        $request = Request::create('/x', 'POST', ['id' => $user->id]);
        $request->setUserResolver(fn () => $user);
        $response = $controller->resetSecret($request);
        $this->assertSame(500, $response->getStatusCode());
    }

    public function test_fetch_page_size_capped(): void
    {
        $controller = app(UserController::class);
        $this->expectException(ValidationException::class);
        $controller->fetch(Request::create('/x', 'GET', ['pageSize' => 100000]));
    }

    public function test_filter_like_wildcards_escaped(): void
    {
        $controller = app(UserController::class);
        $method = new \ReflectionMethod($controller, 'buildFilterQuery');
        $method->setAccessible(true);
        $query = User::query();
        $method->invoke($controller, $query, 'email', 'a%b_c@example.com');
        $this->assertContains('%a\%b\_c@example.com%', $query->getBindings());
    }

    public function test_set_invite_user_depth_cap(): void
    {
        $prev = null;
        $first = null;
        for ($i = 0; $i < 105; $i++) {
            $u = $this->makeUser();
            if ($prev) {
                $u->forceFill(['invite_user_id' => $prev->id])->save();
            } else {
                $first = $u;
            }
            $prev = $u;
        }
        $target = $this->makeUser();
        $controller = app(UserController::class);
        $response = $controller->setInviteUser(Request::create('/x', 'POST', [
            'id' => $target->id, 'invite_user_id' => $prev->id,
        ]));
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_generate_without_params_is_error_not_null(): void
    {
        $controller = app(UserController::class);
        $request = \App\Http\Requests\Admin\UserGenerate::create('/x', 'POST', []);
        $response = $controller->generate($request);
        $this->assertNotNull($response);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_multi_generate_with_prefix_happy_path(): void
    {
        $admin = $this->makeUser();
        $request = \App\Http\Requests\Admin\UserGenerate::create('/x', 'POST', [
            'email_prefix' => 'batch' . uniqid(), 'email_suffix' => 'example.com', 'generate_count' => 2,
        ]);
        $request->setUserResolver(fn () => $admin);
        $controller = app(UserController::class);
        $response = $controller->generate($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, User::where('email', 'like', '%_1@example.com')->count() + User::where('email', 'like', '%_2@example.com')->count());
    }

    public function test_multi_generate_random_creates_unique_users(): void
    {
        $admin = $this->makeUser();
        $request = \App\Http\Requests\Admin\UserGenerate::create('/x', 'POST', [
            'email_suffix' => 'example.com', 'generate_count' => 3,
        ]);
        $request->setUserResolver(fn () => $admin);
        $controller = app(UserController::class);
        $before = User::count();
        $response = $controller->generate($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($before + 3, User::count());
    }

    public function test_dump_csv_streams_and_audits(): void
    {
        $admin = $this->makeUser();
        $target = $this->makeUser();
        Log::spy();
        $controller = app(UserController::class);
        $request = Request::create('/x', 'POST', ['scope' => 'selected', 'user_ids' => [$target->id]]);
        $request->setUserResolver(fn () => $admin);
        $response = $controller->dumpCSV($request);
        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
        $this->assertStringContainsString($target->email, $content);
        Log::shouldHaveReceived('info')->with('admin.user.dump_csv', \Mockery::any());
        $this->addToAssertionCount(1);
    }

    public function test_destroy_blockers_tolerate_missing_optional_tables(): void
    {
        $user = $this->makeUser();
        DB::statement('DROP TABLE IF EXISTS suzu_order_receipts');
        $controller = app(UserController::class);
        $method = new \ReflectionMethod($controller, 'collectDestroyBlockers');
        $method->setAccessible(true);
        $reasons = $method->invoke($controller, $user);
        $this->assertIsArray($reasons);
    }

    // ---------- App ----------
    public function test_app_config_omits_threshold_and_placeholder_defaults(): void
    {
        $controller = new AppController();
        $response = $controller->getConfig(Request::create('/x', 'GET'));
        $data = json_decode($response->getContent(), true)['data'];
        $this->assertArrayNotHasKey('recaptcha_v3_score_threshold', $data['security_config']);
        $this->assertSame('', $data['app_info']['app_url']);
        $this->assertSame([], $data['server_config']['fallback_servers']);
    }

    public function test_app_version_without_user_agent_has_no_deprecation(): void
    {
        $controller = new AppController();
        $deprecations = [];
        set_error_handler(function ($no, $str) use (&$deprecations) {
            $deprecations[] = $str;
            return true;
        }, E_DEPRECATED);
        try {
            $request = Request::create('/x', 'GET');
            $request->headers->remove('user-agent');
            $controller->getVersion($request);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $deprecations);
    }

    // ---------- Diagnostics ----------
    public function test_log3_missing_machine_attribute_is_401_not_500(): void
    {
        $controller = new Log3BrowseController();
        $response = $controller->ingest(Request::create('/x', 'POST', []), app(\App\Services\Log3\BrowseLogIngest::class));
        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_log3_rows_cap_applies_to_repair_only_payload(): void
    {
        $machine = ServerMachine::query()->create(['name' => 'm', 'token' => 't', 'is_active' => true]);
        $request = Request::create('/x', 'POST', [
            'machine_id' => $machine->id, 'node_id' => 1,
            'rows' => array_fill(0, 1001, ['x' => 1]),
        ]);
        $request->attributes->set('machine_info', $machine);
        $controller = new Log3BrowseController();
        $response = $controller->ingest($request, app(\App\Services\Log3\BrowseLogIngest::class));
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_log1_m1_authenticates_before_parse(): void
    {
        $machine = ServerMachine::query()->create(['name' => 'm1', 'token' => 'good-token', 'is_active' => true]);
        $body = json_encode(['type' => 'diag.m1.v1', 'machine_id' => $machine->id, 'token' => 'WRONG', 'garbage' => true]);
        $request = Request::create('/api/v2/diagnostics/log1/ingest', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $response = $this->call('POST', '/api/v2/diagnostics/log1/ingest', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('INVALID_MACHINE', $response->getContent());
    }

    public function test_autoheal_missing_config_does_not_reject_everything(): void
    {
        // Direct controller call (the HTTP route is disabled in this
        // build, per AutohealH0Test): with a missing body-limit config
        // the old (int) cast made the limit 0 and every non-empty body
        // was rejected 413; now it must fall through to machine auth.
        config(['autoheal.ingest_max_body_bytes' => null]);
        $body = json_encode(['machine_id' => 999999, 'token' => 'nope', 'observations' => []]);
        $request = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $response = app(\App\Http\Controllers\V2\Diagnostics\AutohealIngestController::class)($request);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('INVALID_MACHINE', $response->getContent());
    }

    public function test_autoheal_rate_limit_per_machine(): void
    {
        $machine = ServerMachine::query()->create(['name' => 'ah-rl', 'token' => 'ah-rl-token', 'is_active' => true]);
        Cache::put('autoheal_ingest:' . $machine->id, 120, now()->addMinute());
        $body = json_encode(['machine_id' => $machine->id, 'token' => 'ah-rl-token', 'observations' => []]);
        $request = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $response = app(\App\Http\Controllers\V2\Diagnostics\AutohealIngestController::class)($request);
        $this->assertSame(429, $response->getStatusCode());
    }


    // ---------- Log0 33/34 ----------
    public function test_log0_dns_history_merge_and_counter_failure_not_503(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-28T04:00:00Z'));
        $counterPath = sys_get_temp_dir() . '/log0-p3052-' . bin2hex(random_bytes(6));
        config(['log0.probe_keys.cn-shanghai' => 'log0-fixture-secret', 'log0.counter_path' => $counterPath]);
        $entry = \App\Models\LogEntry::query()->create(['provider' => 'fixture', 'entry_key' => 'p3052-entry', 'kind' => 'direct']);
        $headers = ['Authorization' => 'Bearer log0-fixture-secret', 'X-Log0-Probe' => 'cn-shanghai'];
        $sample = fn (string $at, int $rtt) => [
            'entry_id' => $entry->getKey(), 'checked_at' => $at, 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'rtt_ms' => $rtt,
            'resolutions' => [['resolver' => 'alidns', 'resolved_ip' => '192.0.2.10']],
        ];
        $ingest = '/api/v2/diagnostics/log0/ingest';
        $this->postJson($ingest, ['result' => $sample('2026-11-28T02:02:00Z', 100), 'dropped_total' => 1], $headers)->assertOk();
        $this->postJson($ingest, ['result' => $sample('2026-11-28T02:03:00Z', 101), 'dropped_total' => 1], $headers)->assertOk();
        $this->postJson($ingest, ['result' => $sample('2026-11-28T02:01:00Z', 102), 'dropped_total' => 1], $headers)->assertOk();
        $history = \App\Models\LogEntryDnsHistory::query()->sole();
        $this->assertSame('2026-11-28 02:01:00', (string) $history->first_seen_at);
        $this->assertSame('2026-11-28 02:03:00', (string) $history->last_seen_at);

        // F-P-09-33: break the counter store (path is a regular file);
        // the sample is stored, so the ack must stay 200, not 503.
        $filePath = sys_get_temp_dir() . '/log0-p3052-file-' . bin2hex(random_bytes(6));
        file_put_contents($filePath, 'not-a-dir');
        config(['log0.counter_path' => $filePath]);
        $this->postJson($ingest, ['result' => $sample('2026-11-28T02:04:00Z', 103), 'dropped_total' => 9], $headers)
            ->assertOk()->assertExactJson(['ack' => true]);
        $this->assertSame(4, \App\Models\LogProbeResult::query()->count());
    }

    // ---------- Structural (registered as structural, not behavioural) ----------
    public function test_structural_dead_imports_and_code_removed(): void
    {
        $base = dirname(__DIR__, 3);
        $user = file_get_contents($base . '/app/Http/Controllers/V2/Admin/UserController.php');
        $this->assertStringNotContainsString('NodeSyncService', $user);
        $this->assertStringNotContainsString("ini_set('memory_limit', '-1')", $user);
        $update = file_get_contents($base . '/app/Http/Controllers/V2/Admin/UpdateController.php');
        $this->assertStringNotContainsString('use Illuminate\Http\Request;', $update);
        $app = file_get_contents($base . '/app/Http/Controllers/V2/Client/AppController.php');
        foreach (['ServerService', 'UserService', 'Facades\File', 'Yaml\Yaml', '$config = $config ?? []'] as $dead) {
            $this->assertStringNotContainsString($dead, $app);
        }
        $log0 = file_get_contents($base . '/app/Http/Controllers/V2/Diagnostics/Log0IngestController.php');
        $this->assertStringNotContainsString('getPdo()->quote', $log0);
        $traffic = file_get_contents($base . '/app/Http/Controllers/V2/Admin/TrafficResetController.php');
        $this->assertStringNotContainsString('max:10000', $traffic);
    }
}
