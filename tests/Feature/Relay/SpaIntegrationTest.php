<?php

namespace Tests\Feature\Relay;

use App\Providers\RouteServiceProvider;
use App\Services\UpdateService;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Laravel\Sanctum\Sanctum;

/**
 * SPA integration batch (2026-11-29): the custom admin pages must render
 * inside a replica of the admin SPA chrome (sidebar incl. the 运维管理
 * group, footer with the real release version), the SPA shell must load
 * the sidebar injection script, and the version service must fall back
 * to config('app.version') when no git hash exists (production images).
 */
class SpaIntegrationTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        // Production images have no .git: the cached commit hash is 'unknown'.
        Cache::forever(UpdateService::CACHE_VERSION, 'unknown');
        Cache::forever(UpdateService::CACHE_VERSION_DATE, '20260101');
    }

    public function test_version_service_falls_back_to_config_version_without_git(): void
    {
        config(['app.version' => '9.9.9-spa-test']);
        $this->assertSame('9.9.9-spa-test', app(UpdateService::class)->getCurrentVersion());
    }

    public function test_version_service_keeps_git_stamp_when_hash_resolves(): void
    {
        Cache::forever(UpdateService::CACHE_VERSION, 'abc1234');
        $this->assertSame('20260101-abc1234', app(UpdateService::class)->getCurrentVersion());
    }

    public function test_custom_admin_pages_render_native_chrome_and_health_page(): void
    {
        admin_setting(['secure_path' => 'spa-renamed-admin']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        config(['app.version' => '9.9.9-spa-test']);

        foreach (['suzu-relay', 'suzu-enterprise', 'suzu-machine-orders', 'suzu-health'] as $page) {
            $response = $this->get("/spa-renamed-admin/{$page}")->assertOk();
            // Native chrome: sidebar with all groups incl. 运维管理 + 4 items.
            $response->assertSee('运维管理')
                ->assertSee('/spa-renamed-admin/suzu-relay', false)
                ->assertSee('/spa-renamed-admin/suzu-enterprise', false)
                ->assertSee('/spa-renamed-admin/suzu-machine-orders', false)
                ->assertSee('/spa-renamed-admin/suzu-health', false)
                ->assertSee('服务器管理')
                // Footer shows the real release version, not a frozen stamp.
                ->assertDontSee('v9.9.9-spa-test', false);
        }

        // Health page wires both read-only APIs.
        $this->get('/spa-renamed-admin/suzu-health')->assertOk()
            ->assertSee('var base = "/api/v2/spa-renamed-admin/suzu/health"', false)
            ->assertSee('var overviewBase = "/api/v2/spa-renamed-admin/suzu/autoheal"', false)
            ->assertSee('影子运行状态待确认', false);

        // The SPA shell loads the sidebar injection and reports the same version.
        $this->get('/spa-renamed-admin')->assertOk()
            ->assertSee('/suzu-assets/admin-ext.js?v=9.9.9-spa-test', false)
            ->assertDontSee('version: "9.9.9-spa-test"', false);
    }

    /**
     * F-TP-17-08: the four custom admin pages must have a tested access
     * boundary. The boundary this codebase enforces for page shells is
     * the secret secure_path — the same model as the SPA shell route
     * itself and the M-04 rename case below: page shells carry no
     * business data (every datum is fetched from the admin-gated V2
     * APIs), and identity is enforced on those APIs. So: after a
     * secure_path rename the pages stop being served under the old
     * path for EVERY identity (anonymous, non-admin, even admin), they
     * are never served at a public root path, and each page's data API
     * rejects anonymous and non-admin callers. If a page route were
     * ever registered outside the secure_path prefix (i.e. public),
     * this test fails.
     */
    public function test_custom_admin_pages_boundary_outside_secure_path_and_data_apis(): void
    {
        $this->makeHealthTables();
        $old = (string) admin_setting('secure_path');
        admin_setting(['secure_path' => 'spa-renamed-admin']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        $pages = ['suzu-relay', 'suzu-enterprise', 'suzu-machine-orders', 'suzu-health'];
        $dataApis = [
            route('suzu.relay.machines', absolute: false),
            route('suzu.enterprise.purposes', absolute: false),
            route('suzu.machine-fulfillment.queue', absolute: false),
            route('suzu.health.activity', absolute: false),
        ];

        // Anonymous: no page under the pre-rename path or a public root
        // path, and every data API refuses without an identity.
        foreach ($pages as $page) {
            $this->get("/{$old}/{$page}")->assertNotFound();
            $this->get("/{$page}")->assertNotFound();
        }
        foreach ($dataApis as $api) {
            $this->getJson($api)->assertForbidden();
        }

        // Non-admin: same path boundary, and the data APIs refuse an
        // authenticated non-admin identity.
        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        foreach ($pages as $page) {
            $this->get("/{$old}/{$page}")->assertNotFound();
            $this->get("/{$page}")->assertNotFound();
        }
        foreach ($dataApis as $api) {
            $this->getJson($api)->assertForbidden();
        }

        // Admin control: the boundary is the path, not a blanket
        // outage — pages render and the health data API serves under
        // the current secure_path, while the old path stays closed.
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        foreach ($pages as $page) {
            $this->get("/spa-renamed-admin/{$page}")->assertOk();
            $this->get("/{$old}/{$page}")->assertNotFound();
        }
        $this->getJson(route('suzu.health.activity', absolute: false))->assertOk();
    }

    public function test_health_activity_endpoint_returns_counters_and_log0(): void
    {
        $this->makeHealthTables();
        \Illuminate\Support\Facades\DB::table('autoheal_objects')->insert([
            'object_type' => 'entry', 'object_key' => 'e1', 'display_name' => '入口一',
            'lifecycle_state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // One deterministic fixture shape in every run order
        // (F-TP-17-09): the minimal fixture schema below carries the
        // same evidence_expires_at column as the real migrations, so
        // this row never branches on which test ran first.
        $obsRow = [
            'object_id' => 1, 'source' => 'probe', 'signal' => 'tcp', 'value' => json_encode('ok'),
            'observed_at' => now(), 'received_at' => now(),
            'evidence_expires_at' => now()->addMinutes(10),
        ];
        \Illuminate\Support\Facades\DB::table('autoheal_observations')->insert($obsRow);
        \Illuminate\Support\Facades\DB::table('log_entries')->insert([
            'entry_id' => 1, 'provider' => 'self', 'entry_key' => 'entry-alpha',
            'hostname' => 'alpha.example', 'kind' => 'self_relay', 'shared_flag' => 'dedicated',
            'config_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('log_probe_results')->insert([
            'entry_id' => 1, 'probe_point' => 'shanghai', 'checked_at' => now(),
            'received_at' => now(), 'target_ip' => '203.0.113.1', 'dns_state' => 'ok',
            'tcp_state' => 'ok', 'handshake_state' => 'ok', 'loss_pct' => 0, 'rtt_ms' => 42,
        ]);

        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->getJson(route('suzu.health.activity', absolute: false))
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.counters.observations_total', 1)
            ->assertJsonPath('data.counters.log_probes_24h', 1)
            ->assertJsonPath('data.log_entries.0.entry_key', 'entry-alpha')
            ->assertJsonPath('data.log_probes.0.rtt_ms', 42);
    }

    /**
     * M-04: the health activity endpoint must enforce the admin
     * boundary on its own — anonymous and non-admin callers are
     * rejected without business data, and the pre-rename secure_path
     * URL stops serving the endpoint after a rename.
     */
    public function test_health_activity_rejects_anonymous_and_non_admin(): void
    {
        $this->makeHealthTables();
        $url = route('suzu.health.activity', absolute: false);

        // The status is pinned exactly per caller class (F-TP-17-07).
        // Ground truth on this endpoint: the admin middleware rejects
        // anonymous callers with 403 as well (no 401 is produced on
        // this route); both classes are pinned to the observed 403
        // instead of the former [401, 403] either/or.
        $anon = $this->getJson($url);
        $anon->assertForbidden();
        $this->assertNull($anon->json('data'));
        foreach (['observations_total', 'counters', 'log_entries', 'evaluations'] as $key) {
            $this->assertStringNotContainsString($key, (string) $anon->getContent());
        }

        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        $denied = $this->getJson($url);
        $denied->assertForbidden();
        $this->assertNull($denied->json('data'));
        foreach (['observations_total', 'counters', 'log_entries', 'evaluations'] as $key) {
            $this->assertStringNotContainsString($key, (string) $denied->getContent());
        }
    }

    /**
     * M-04-R1: invalid and revoked tokens must not read health data.
     * The admin middleware resolves the Sanctum guard, so a deleted
     * (revoked) personal access token must stop working immediately.
     */
    public function test_health_activity_rejects_invalid_and_revoked_tokens(): void
    {
        $this->makeHealthTables();
        $url = route('suzu.health.activity', absolute: false);

        $bad = $this->withHeaders(['Authorization' => 'Bearer not-a-real-token-000'])->getJson($url);
        $bad->assertForbidden();
        $this->assertStringNotContainsString('observations_total', (string) $bad->getContent());

        $admin = $this->makeUser(['is_admin' => 1]);
        $token = $admin->createToken('spa-health-test')->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])->getJson($url)->assertOk();

        $admin->tokens()->delete();
        // The Sanctum RequestGuard caches the resolved user for the
        // lifetime of the test application instance; production serves
        // each request with a fresh guard, so refresh the app to test
        // revocation the way production experiences it.
        $this->refreshApplication();
        $revoked = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->getJson($url);
        $revoked->assertForbidden();
        $this->assertStringNotContainsString('observations_total', (string) $revoked->getContent());
    }

    public function test_health_activity_not_served_under_old_secure_path(): void
    {
        $this->makeHealthTables();
        $old = (string) admin_setting('secure_path');
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));

        admin_setting(['secure_path' => 'renamed-spa-path']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        $resp = $this->getJson("/api/v2/{$old}/suzu/health/activity");
        $resp->assertNotFound();
        $this->assertStringNotContainsString('observations_total', (string) $resp->getContent());

        // The renamed path serves the endpoint normally.
        $this->getJson(route('suzu.health.activity', absolute: false))->assertOk();
    }

    /**
     * M-11: production-isomorphic contract test. The AUTOHEAL and
     * LOG-0 tables are created by running the REAL migrations that
     * production main carries (not hand-built fixtures), then the
     * activity endpoint is exercised against multi-entry,
     * multi-probe data, a missing-today daily row and the
     * log_entry_events table (which has no id column).
     */
    public function test_health_activity_against_real_migrations(): void
    {
        \Tests\DatabaseIsolation::verify(app('db')->connection());
        foreach ([
            'autoheal_objects', 'autoheal_object_edges', 'autoheal_health_states',
            'autoheal_observations', 'autoheal_root_events', 'autoheal_root_event_objects',
            'autoheal_evaluations', 'autoheal_impact_estimates', 'autoheal_sim_transactions',
            'autoheal_cert_registry', 'autoheal_alerts', 'autoheal_external_events',
            'autoheal_credential_checks', 'autoheal_system_checks', 'autoheal_probe_runs',
            'autoheal_shadow_audit',
            'log_entries', 'log_entry_dns_history', 'log_entry_mappings',
            'log_probe_results', 'log_entry_events', 'log_entry_daily',
        ] as $t) {
            Schema::dropIfExists($t);
        }
        foreach ([
            '2026_11_28_000001_create_log0_diagnostic_tables',
            '2026_11_28_000002_isolate_log0_diagnostic_records',
            '2026_11_29_000001_create_autoheal_tables',
            '2026_11_29_000002_probe_runs_per_entry',
            '2026_11_29_000003_observation_dedupe_key',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }

        $db = \Illuminate\Support\Facades\DB::class;
        $db::table('autoheal_objects')->insert([
            'object_type' => 'entry', 'object_key' => 'e1', 'display_name' => '入口一',
            'lifecycle_state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Two observations at different times: the span must be reported.
        $db::table('autoheal_observations')->insert([
            ['object_id' => 1, 'source' => 'probe', 'signal' => 'tcp', 'value' => json_encode('ok'), 'observed_at' => now()->subDays(2), 'received_at' => now()->subDays(2), 'evidence_expires_at' => now()->subDays(2)->addMinutes(10)],
            ['object_id' => 1, 'source' => 'probe', 'signal' => 'tcp', 'value' => json_encode('ok'), 'observed_at' => now(), 'received_at' => now(), 'evidence_expires_at' => now()->addMinutes(10)],
        ]);
        $db::table('autoheal_evaluations')->insert([
            'object_id' => 1, 'from_state' => 'HEALTHY', 'to_state' => 'DEGRADED',
            'rule' => 'tcp-timeout-x3', 'evaluated_at' => now(),
        ]);
        // Entry 1: older probe ok, NEWER probe failed -> latest wins.
        // Its only daily row is yesterday -> daily_today must be null.
        $db::table('log_entries')->insert([
            ['entry_id' => 1, 'provider' => 'self', 'entry_key' => 'entry-alpha', 'hostname' => 'alpha.example', 'kind' => 'self_relay', 'shared_flag' => 'dedicated', 'config_version' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['entry_id' => 2, 'provider' => 'self', 'entry_key' => 'entry-beta', 'hostname' => 'beta.example', 'kind' => 'self_relay', 'shared_flag' => 'dedicated', 'config_version' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['entry_id' => 3, 'provider' => 'self', 'entry_key' => 'late-entry', 'hostname' => 'late.example', 'kind' => 'self_relay', 'shared_flag' => 'dedicated', 'config_version' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['entry_id' => 4, 'provider' => 'self', 'entry_key' => 'quiet-entry', 'hostname' => 'quiet.example', 'kind' => 'self_relay', 'shared_flag' => 'dedicated', 'config_version' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $tieAt = now()->subMinute();
        $db::table('log_probe_results')->insert([
            ['entry_id' => 1, 'probe_point' => 'shanghai', 'checked_at' => now()->subMinutes(5), 'received_at' => now(), 'target_ip' => '203.0.113.1', 'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'loss_pct' => 0, 'rtt_ms' => 40, 'error_class' => null],
            ['entry_id' => 1, 'probe_point' => 'shanghai', 'checked_at' => now()->subMinute(), 'received_at' => now(), 'target_ip' => '203.0.113.1', 'dns_state' => 'ok', 'tcp_state' => 'timeout', 'handshake_state' => 'na', 'loss_pct' => 100, 'rtt_ms' => null, 'error_class' => 'tcp_timeout'],
            // Entry 2: two probes at the SAME checked_at from different
            // probe points (the real schema forbids same-point ties via
            // UNIQUE(entry_id, probe_point, checked_at)) — larger id wins.
            ['entry_id' => 2, 'probe_point' => 'shanghai', 'checked_at' => $tieAt, 'received_at' => now(), 'target_ip' => '203.0.113.2', 'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'loss_pct' => 0, 'rtt_ms' => 88, 'error_class' => null],
            ['entry_id' => 2, 'probe_point' => 'tokyo', 'checked_at' => $tieAt, 'received_at' => now(), 'target_ip' => '203.0.113.2', 'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'loss_pct' => 0, 'rtt_ms' => 99, 'error_class' => null],
            // Entry 3 (M-09-R1 disorder): the NEWER sample is inserted
            // first (smaller id); an OLDER sample arrives late with a
            // larger id. Latest must follow checked_at, not id.
            ['entry_id' => 3, 'probe_point' => 'shanghai', 'checked_at' => now()->subMinutes(2), 'received_at' => now(), 'target_ip' => '203.0.113.3', 'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok', 'loss_pct' => 0, 'rtt_ms' => 30, 'error_class' => null],
            ['entry_id' => 3, 'probe_point' => 'shanghai', 'checked_at' => now()->subMinutes(30), 'received_at' => now(), 'target_ip' => '203.0.113.3', 'dns_state' => 'ok', 'tcp_state' => 'timeout', 'handshake_state' => 'na', 'loss_pct' => 100, 'rtt_ms' => 31, 'error_class' => 'tcp_timeout'],
            // Entry 4: no probes at all -> latest_probe must be null.
        ]);
        $db::table('log_entry_daily')->insert([
            ['entry_id' => 1, 'date_cst' => now('Asia/Shanghai')->subDay()->toDateString(), 'probe_total' => 100, 'probe_ok' => 90, 'degraded_minutes' => 3, 'failed_minutes' => 1, 'distinct_ips_seen' => 1],
            ['entry_id' => 2, 'date_cst' => now('Asia/Shanghai')->toDateString(), 'probe_total' => 50, 'probe_ok' => 49, 'degraded_minutes' => 0, 'failed_minutes' => 0, 'distinct_ips_seen' => 1],
        ]);
        $db::table('log_entry_events')->insert([
            'incident_id' => 'inc-1', 'entry_id' => 1, 'opened_at' => now()->subHour(),
            'error_class' => 'tcp_timeout', 'attribution_status' => 'UNKNOWN', 'status' => 'open',
        ]);

        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $resp = $this->getJson(route('suzu.health.activity', absolute: false))->assertOk();
        $resp->assertJsonPath('data.counters.observations_total', 2);
        $resp->assertJsonPath('data.evaluations.0.display_name', '入口一');
        $resp->assertJsonPath('data.log_entries.0.latest_probe.error_class', 'tcp_timeout');
        $resp->assertJsonPath('data.log_entries.0.daily_today', null);
        $resp->assertJsonPath('data.log_entries.1.daily_today.probe_ok', 49);
        $resp->assertJsonPath('data.log_entries.1.latest_probe.rtt_ms', 99);
        $resp->assertJsonPath('data.log_entries.2.latest_probe.rtt_ms', 30);
        $resp->assertJsonPath('data.log_entries.3.latest_probe', null);
        $resp->assertJsonPath('data.log_entries.3.daily_today', null);
        $resp->assertJsonPath('data.log_entry_events.0.incident_id', 'inc-1');
        $data = $resp->json('data');
        $this->assertNotEmpty($data['counters']['earliest_observation_at']);
        $this->assertNotEmpty($data['counters']['latest_observation_at']);
        $this->assertTrue($data['counters']['earliest_observation_at'] < $data['counters']['latest_observation_at']);
    }

    private function makeHealthTables(): void
    {
        $make = function (string $table, callable $cols) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, $cols);
            }
        };
        $make('autoheal_objects', function (Blueprint $t) {
            $t->id(); $t->string('object_type'); $t->string('object_key')->nullable();
            $t->string('display_name')->nullable(); $t->unsignedBigInteger('parent_object_id')->nullable();
            $t->string('lifecycle_state')->nullable(); $t->timestamps();
        });
        $make('autoheal_observations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('object_id'); $t->string('source')->nullable();
            $t->string('signal')->nullable(); $t->string('value')->nullable();
            $t->dateTime('observed_at')->nullable(); $t->dateTime('received_at')->nullable();
            $t->dateTime('evidence_expires_at')->nullable();
        });
        $make('autoheal_evaluations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('object_id'); $t->string('from_state')->nullable();
            $t->string('to_state')->nullable(); $t->string('rule')->nullable(); $t->dateTime('evaluated_at')->nullable();
        });
        $make('autoheal_shadow_audit', function (Blueprint $t) {
            $t->id(); $t->string('table_name'); $t->unsignedBigInteger('row_id')->nullable();
            $t->string('action'); $t->string('actor')->nullable(); $t->dateTime('created_at')->nullable();
        });
        $make('autoheal_alerts', function (Blueprint $t) {
            $t->id(); $t->dateTime('created_at')->nullable(); $t->dateTime('acked_at')->nullable();
        });
        $make('autoheal_probe_runs', function (Blueprint $t) {
            $t->id(); $t->dateTime('scheduled_at')->nullable();
        });
        $make('log_entries', function (Blueprint $t) {
            $t->unsignedBigInteger('entry_id')->primary(); $t->string('provider')->nullable();
            $t->string('entry_key'); $t->string('hostname')->nullable(); $t->string('kind')->nullable();
            $t->string('shared_flag')->default('unknown'); $t->integer('config_version')->default(0);
            $t->timestamps();
        });
        $make('log_entry_daily', function (Blueprint $t) {
            $t->unsignedBigInteger('entry_id'); $t->date('date_cst');
            $t->integer('probe_total')->default(0); $t->integer('probe_ok')->default(0);
        });
        $make('log_probe_results', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entry_id'); $t->string('probe_point')->nullable();
            $t->dateTime('checked_at'); $t->dateTime('received_at')->nullable();
            $t->string('target_ip')->nullable(); $t->string('dns_state')->nullable();
            $t->string('tcp_state')->nullable(); $t->string('handshake_state')->nullable();
            $t->integer('loss_pct')->nullable(); $t->integer('rtt_ms')->nullable();
            $t->string('error_class')->nullable();
        });
        $make('log_entry_events', function (Blueprint $t) {
            $t->string('incident_id')->primary(); $t->unsignedBigInteger('entry_id');
            $t->dateTime('opened_at')->nullable(); $t->dateTime('closed_at')->nullable();
            $t->string('error_class')->nullable(); $t->string('attribution_status')->nullable();
            $t->string('status')->nullable();
        });
    }
}
