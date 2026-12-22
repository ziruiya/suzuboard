<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/**
 * SB-ENT-INV-01 API surface: admin inventory endpoints + the member-center
 * lines endpoint (D05 shape, no secrets).
 */
class EnterpriseApiTest extends EnterpriseTestCase
{
    private function uriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            // Segment-boundary match only (F-TP-03-14): a route whose
            // URI merely ends with the same characters (e.g. a longer
            // unrelated suffix) must not satisfy the lookup.
            if ($route->uri() === $suffix || str_ends_with($route->uri(), '/' . $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route *{$suffix} is not registered");
    }

    /** All write endpoints of the admin enterprise surface (POST). */
    private function writeEndpointSuffixes(): array
    {
        return [
            'suzu/enterprise/kits/build',
            'suzu/enterprise/kits/confirm-rules',
            'suzu/enterprise/kits/verify',
            'suzu/enterprise/kits/rebuild',
            'suzu/enterprise/kits/revoke',
            'suzu/enterprise/kits/register-legacy',
        ];
    }

    public function test_routes_are_registered(): void
    {
        // F-TP-03-14: registration must pin the full route contract —
        // HTTP method, middleware group and controller action — not
        // just a URI suffix. A write endpoint re-registered as GET, or
        // moved out of the admin middleware group, fails here.
        $contract = [
            // suffix => [method, middleware needle, controller action]
            'suzu/enterprise/purposes' => ['GET', 'admin', 'purposes'],
            'suzu/enterprise/kits' => ['GET', 'admin', 'kits'],
            'suzu/enterprise/kit' => ['GET', 'admin', 'kit'],
            'suzu/enterprise/kits/build' => ['POST', 'admin', 'build'],
            'suzu/enterprise/kits/confirm-rules' => ['POST', 'admin', 'confirmRules'],
            'suzu/enterprise/kits/verify' => ['POST', 'admin', 'verify'],
            'suzu/enterprise/kits/rebuild' => ['POST', 'admin', 'rebuild'],
            'suzu/enterprise/kits/revoke' => ['POST', 'admin', 'revoke'],
            'suzu/enterprise/kits/register-legacy' => ['POST', 'admin', 'registerLegacy'],
            'suzu/enterprise/alerts' => ['GET', 'admin', 'alerts'],
            'suzu/enterprise/intents' => ['GET', 'admin', 'intents'],
            'user/enterprise/lines' => ['GET', 'user', 'lines'],
        ];
        $routes = collect(Route::getRoutes());
        foreach ($contract as $suffix => [$method, $middleware, $action]) {
            $matches = $routes->filter(
                fn($r) => $r->uri() === $suffix || str_ends_with($r->uri(), '/' . $suffix)
            );
            $this->assertCount(1, $matches, "route {$suffix} must be registered exactly once");
            $route = $matches->first();
            $this->assertContains($method, $route->methods(), "route {$suffix} must accept {$method}");
            if ($method === 'GET') {
                $this->assertNotContains('POST', $route->methods(), "route {$suffix} must not accept POST");
            } else {
                $this->assertNotContains('GET', $route->methods(), "route {$suffix} must not accept GET");
            }
            $this->assertContains(
                $middleware,
                $route->gatherMiddleware(),
                "route {$suffix} must sit in the {$middleware} middleware group"
            );
            $this->assertStringEndsWith('@' . $action, $route->getActionName(), "route {$suffix} must dispatch to {$action}()");
        }
        // suzu/enterprise/rules is the one URI with two registrations:
        // GET rules (list) and POST registerRule (write). Both must sit
        // in the admin group and neither may accept the other's method
        // on the wrong action.
        $rulesMatches = $routes->filter(
            fn($r) => $r->uri() === 'suzu/enterprise/rules' || str_ends_with($r->uri(), '/suzu/enterprise/rules')
        );
        $this->assertCount(2, $rulesMatches, 'route suzu/enterprise/rules must have exactly its GET and POST registrations');
        $byAction = $rulesMatches->keyBy(fn($r) => $r->getActionName());
        $listRoute = collect($byAction->keys())->first(fn($a) => str_ends_with($a, '@rules'));
        $writeRoute = collect($byAction->keys())->first(fn($a) => str_ends_with($a, '@registerRule'));
        $this->assertNotNull($listRoute, 'GET rules action must be registered');
        $this->assertNotNull($writeRoute, 'POST registerRule action must be registered');
        $this->assertContains('GET', $byAction[$listRoute]->methods());
        $this->assertNotContains('POST', $byAction[$listRoute]->methods());
        $this->assertContains('admin', $byAction[$listRoute]->gatherMiddleware());
        $this->assertContains('POST', $byAction[$writeRoute]->methods());
        $this->assertNotContains('GET', $byAction[$writeRoute]->methods());
        $this->assertContains('admin', $byAction[$writeRoute]->gatherMiddleware());
    }

    public function test_write_endpoints_require_confirm_for_admin(): void
    {
        // F-TP-03-15: every write endpoint enforces confirm=true for an
        // admin caller, not only kits/build.
        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        Sanctum::actingAs($admin);
        foreach ($this->writeEndpointSuffixes() as $suffix) {
            $response = $this->postJson($this->uriBySuffix($suffix), [
                'purpose_id' => $this->purpose->id,
            ]);
            $response->assertStatus(422);
            $this->assertSame('fail', $response->json('status'), "write endpoint {$suffix} without confirm must be refused");
        }
    }

    public function test_write_endpoints_reject_non_admin(): void
    {
        // F-TP-03-15: a non-admin must not reach ANY write endpoint,
        // even with confirm=true supplied.
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        foreach ($this->writeEndpointSuffixes() as $suffix) {
            $response = $this->postJson($this->uriBySuffix($suffix), [
                'purpose_id' => $this->purpose->id,
                'confirm' => true,
            ]);
            $response->assertForbidden();
        }
        // Read endpoints are admin-only too (beyond the kits GET
        // already covered by test_admin_api_rejects_non_admin).
        foreach (['suzu/enterprise/purposes', 'suzu/enterprise/rules', 'suzu/enterprise/alerts', 'suzu/enterprise/intents'] as $suffix) {
            $this->getJson($this->uriBySuffix($suffix))->assertForbidden();
        }
    }

    public function test_enterprise_endpoints_reject_unauthenticated(): void
    {
        // F-TP-03-15: no acting user at all — every admin enterprise
        // endpoint (reads and writes) and the member lines endpoint
        // must refuse the call.
        foreach ($this->writeEndpointSuffixes() as $suffix) {
            $this->postJson($this->uriBySuffix($suffix), [
                'purpose_id' => $this->purpose->id,
                'confirm' => true,
            ])->assertForbidden();
        }
        foreach (['suzu/enterprise/purposes', 'suzu/enterprise/kits', 'suzu/enterprise/rules', 'suzu/enterprise/alerts', 'suzu/enterprise/intents'] as $suffix) {
            $this->getJson($this->uriBySuffix($suffix))->assertForbidden();
        }
        $this->getJson($this->uriBySuffix('user/enterprise/lines'))->assertForbidden();
    }

    public function test_admin_api_requires_admin_and_confirm_for_writes(): void
    {
        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        Sanctum::actingAs($admin);

        $purposes = $this->getJson($this->uriBySuffix('suzu/enterprise/purposes'));
        $purposes->assertOk();
        $codes = collect($purposes->json('data'))->pluck('code');
        $this->assertContains('JP_TIKTOK', $codes);

        // Write without confirm=true is refused (endpoint-module convention).
        $refused = $this->postJson($this->uriBySuffix('suzu/enterprise/kits/build'), [
            'purpose_id' => $this->purpose->id,
        ]);
        $refused->assertStatus(422);
        $this->assertSame('fail', $refused->json('status'));

        $kits = $this->getJson($this->uriBySuffix('suzu/enterprise/kits'));
        $kits->assertOk();
        $this->assertSame([], $kits->json('data'));
    }

    public function test_admin_api_rejects_non_admin(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $response = $this->getJson($this->uriBySuffix('suzu/enterprise/kits'));
        $response->assertForbidden();
    }

    public function test_user_lines_endpoint_shape_and_no_secrets(): void
    {
        $kit = $this->buildReadyKit();
        $this->registerRulePair();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        (new OrderService($order))->paid('CB-API', ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']);

        Sanctum::actingAs($user->fresh());
        $response = $this->getJson($this->uriBySuffix('user/enterprise/lines'));
        $response->assertOk();
        $data = $response->json('data');
        $this->assertTrue($data['has_enterprise']);
        $this->assertSame('日本-TikTok用', $data['purpose_name']);
        $this->assertSame('ent-jp-tiktok-001.ent.example.com', $data['primary']['entry_address']);
        $this->assertNotEmpty($data['primary']['entry_port']);
        $this->assertArrayHasKey('transfer_remaining', $data);
        $this->assertArrayHasKey('device_limit', $data);

        $raw = $response->getContent();
        // F-TP-03-16: the no-secrets oracle is structural, not a
        // three-string blacklist. (a) The payload's key set is pinned
        // to the documented D05 allowlist at every depth — any new
        // field (token, secret, auth_data, relay credential, another
        // user's uuid under any name) fails here until it is
        // deliberately allowlisted. (b) Concrete secret VALUES held by
        // the fixtures must not appear anywhere in the raw body.
        $keys = [];
        $collectKeys = function ($node) use (&$collectKeys, &$keys) {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    if (is_string($k)) {
                        $keys[] = $k;
                    }
                    $collectKeys($v);
                }
            }
        };
        $collectKeys($response->json());
        sort($keys);
        // Multiset: primary and backup repeat the node keys, and the
        // success envelope repeats 'status' beside data.status.
        $expectedKeys = [
            'backup', 'data', 'device_limit', 'entry_address', 'entry_address',
            'entry_port', 'entry_port', 'error', 'expired_at', 'has_enterprise',
            'message', 'name', 'name', 'plan_name', 'primary', 'purpose_code',
            'purpose_name', 'region_code', 'region_name', 'status', 'status',
            'transfer_enable', 'transfer_remaining', 'transfer_used',
            'usage_code', 'usage_name',
        ];
        sort($expectedKeys);
        $this->assertSame($expectedKeys, $keys, 'lines payload keys must match the D05 allowlist exactly');
        foreach ([
            $user->uuid,
            $user->token,
            $user->password,
            $this->machine->token,
            'DUMMY-PRIVATE-KEY-FOR-TESTS-ONLY-0000000000',
        ] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $raw, 'secret value must never be exposed');
        }
        $other = $this->makeUser();
        $this->assertStringNotContainsString($other->uuid, $raw, 'another user uuid must never be exposed');
        $this->assertStringNotContainsString($other->token, $raw, 'another user token must never be exposed');
        $this->assertSame(EnterpriseInventoryKit::STATUS_ASSIGNED, $kit->fresh()->status);
    }

    public function test_user_lines_endpoint_for_plain_user(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $response = $this->getJson($this->uriBySuffix('user/enterprise/lines'));
        $response->assertOk();
        $this->assertFalse($response->json('data.has_enterprise'));
    }
}
