<?php

namespace Tests\Feature\Relay;

use App\Models\RelayAuditLog;
use App\Models\ServerMachine;
use App\Providers\RouteServiceProvider;
use App\Services\Relay\RelayRuleService;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

class Batch5AdminPagesTest extends RelayTestCase
{
    public function test_standalone_admin_pages_render_live_api_urls_after_secure_path_rename(): void
    {
        $this->getJson(route('suzu.relay.machines', absolute: false))->assertForbidden();

        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'batch5-renamed-admin']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->makeMachine('Relay disabled');

        foreach ([
            ['suzu-enterprise', 'enterprise', 'purposes'],
            ['suzu-relay', 'relay', 'machines'],
            ['suzu-machine-orders', 'machine-fulfillment', 'queue'],
        ] as [$page, $resource, $read]) {
            $base = "/api/v2/batch5-renamed-admin/suzu/{$resource}";
            $this->get("/batch5-renamed-admin/{$page}")->assertOk()
                ->assertSee('var base = "' . $base . '"', false)
                ->assertSee('SUZU_ACCESS_TOKEN')
                // F-TP-16-03: pin the definition AND the actual read of
                // the SUZU key in the shared token partial, not a bare
                // substring that a comment could satisfy.
                // DB-02 (b598d10) moved the credential to the httpOnly
                // suzu_auth_token cookie: the partial now reads the
                // suzu_auth_session cookie fingerprint and purges the
                // legacy localStorage keys - pin that shape instead of
                // the pre-DB-02 localStorage read.
                ->assertSee('function readAdminToken()', false)
                ->assertSee('suzu_auth_session=', false)
                ->assertSee("['access_token', 'SUZU_ACCESS_TOKEN', 'auth_data', 'XBOARD_ACCESS_TOKEN']", false)
                ->assertSee('localStorage.removeItem(k)', false)
                ->assertSee('readAdminToken()', false);
            $this->getJson("{$base}/{$read}")->assertOk()->assertJsonPath('status', 'success');
        }

        $this->getJson('/api/v2/batch5-renamed-admin/suzu/relay/machines')->assertOk()
            ->assertJsonFragment(['name' => 'Relay disabled', 'role' => 'relay', 'rule_count' => 0, 'relay_status' => 'DISABLED']);
    }

    public function test_machine_save_uses_role_service_and_preserves_omitted_role_behavior(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $url = dirname(route('admin.machine.set-role', absolute: false)) . '/save';

        $relayId = $this->postJson($url, ['name' => 'New relay', 'role' => 'relay'])
            ->assertOk()->assertJsonStructure(['data' => ['id', 'reveal_ticket', 'reveal_expires_in']])->json('data.id');
        $relay = ServerMachine::findOrFail($relayId);
        $this->assertSame('relay', $relay->role);
        $this->assertTrue(RelayAuditLog::query()->where('machine_id', $relayId)->where('action', 'machine.role')->exists());

        $landingId = $this->postJson($url, ['name' => 'New landing'])
            ->assertOk()->assertJsonStructure(['data' => ['id', 'reveal_ticket', 'reveal_expires_in']])->json('data.id');
        $landing = ServerMachine::findOrFail($landingId);
        $this->assertSame('landing', $landing->role);
        $this->makeNode($landing);
        $this->postJson($url, ['id' => $landingId, 'name' => 'Rejected name', 'role' => 'relay'])
            ->assertUnprocessable()->assertJsonPath('status', 'fail');
        $this->assertSame('landing', $landing->fresh()->role);
        $this->assertSame('New landing', $landing->fresh()->name);

        $relay = $this->enableRelay($relay);
        app(RelayRuleService::class)->create($relay, $this->manualRule());
        $this->postJson($url, ['id' => $relayId, 'name' => 'New relay', 'role' => 'landing'])
            ->assertUnprocessable()->assertJsonPath('status', 'fail');
        $this->assertSame('relay', $relay->fresh()->role);
        $this->postJson($url, ['id' => $relayId, 'name' => 'Edited relay'])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertSame('relay', $relay->fresh()->role);
        $this->assertSame('Edited relay', $relay->fresh()->name);
    }

    public function test_admin_apis_forbid_logged_in_non_admin_on_all_three_bases(): void
    {
        // F-TP-16-02: the three admin pages are shells whose data APIs
        // are the real admin gate. A logged-in NON-admin must be refused
        // by every base API. (Probe on this tree: the page shells
        // themselves render under the secret secure_path alone; the
        // gate that protects data is the API admin middleware.)
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'batch5-renamed-admin']);
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();

        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        foreach ([
            ['suzu-enterprise', 'enterprise', 'purposes'],
            ['suzu-relay', 'relay', 'machines'],
            ['suzu-machine-orders', 'machine-fulfillment', 'queue'],
        ] as [$page, $resource, $read]) {
            $base = "/api/v2/batch5-renamed-admin/suzu/{$resource}";
            $this->getJson("{$base}/{$read}")->assertForbidden();
        }
        // A write endpoint under the same gate must refuse non-admin too.
        $this->postJson('/api/v2/batch5-renamed-admin/suzu/relay/machines/toggle', [
            'machine_id' => 1, 'action' => 'enable', 'confirm' => true,
        ])->assertForbidden();
    }
}
