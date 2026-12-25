<?php

namespace Tests\Feature\Enterprise;

use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/**
 * Wave7 T2B (R2-P2-081 residual, plan-external): coverage-matrix
 * completion for the enterprise admin endpoints the original matrix
 * missed — POST purposes/blueprint, POST rules, POST alerts/ack and
 * GET kit / lines / lines/buyers / lines/ids. Same matrix shape as
 * EnterpriseApiTest: route registered, non-admin refused, writes
 * require confirm=true, admin reads succeed.
 */
class EnterpriseApiCoverageMatrixTest extends EnterpriseTestCase
{
    private function routeBySuffix(string $method, string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array($method, $route->methods(), true) && str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route {$method} *{$suffix} is not registered");
    }

    public function test_residual_routes_are_registered_with_methods(): void
    {
        foreach ([
            ['POST', 'suzu/enterprise/purposes/blueprint'],
            ['POST', 'suzu/enterprise/rules'],
            ['POST', 'suzu/enterprise/alerts/ack'],
            ['GET', 'suzu/enterprise/kit'],
            ['GET', 'suzu/enterprise/lines'],
            ['GET', 'suzu/enterprise/lines/buyers'],
            ['GET', 'suzu/enterprise/lines/ids'],
        ] as [$method, $suffix]) {
            $this->routeBySuffix($method, $suffix);
            $this->addToAssertionCount(1);
        }
    }

    public function test_residual_write_endpoints_require_admin_and_confirm(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        foreach (['suzu/enterprise/purposes/blueprint', 'suzu/enterprise/rules', 'suzu/enterprise/alerts/ack'] as $suffix) {
            $this->postJson($this->routeBySuffix('POST', $suffix), [])->assertForbidden();
        }

        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        Sanctum::actingAs($admin);
        foreach (['suzu/enterprise/purposes/blueprint', 'suzu/enterprise/rules', 'suzu/enterprise/alerts/ack'] as $suffix) {
            $response = $this->postJson($this->routeBySuffix('POST', $suffix), []);
            $response->assertStatus(422);
            $this->assertSame('fail', $response->json('status'));
        }
    }

    public function test_residual_read_endpoints_require_admin_and_serve_admin(): void
    {
        $kit = $this->buildReadyKit();

        $user = $this->makeUser();
        Sanctum::actingAs($user);
        foreach (['suzu/enterprise/kit', 'suzu/enterprise/lines', 'suzu/enterprise/lines/buyers', 'suzu/enterprise/lines/ids'] as $suffix) {
            $this->getJson($this->routeBySuffix('GET', $suffix))->assertForbidden();
        }

        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        Sanctum::actingAs($admin);
        $this->getJson($this->routeBySuffix('GET', 'suzu/enterprise/kit') . '?id=' . $kit->id)->assertOk();
        $this->getJson($this->routeBySuffix('GET', 'suzu/enterprise/lines'))->assertOk();
        $buyers = $this->getJson($this->routeBySuffix('GET', 'suzu/enterprise/lines/buyers'));
        $buyers->assertOk();
        $this->assertIsArray($buyers->json('data.buyers'));
        $ids = $this->getJson($this->routeBySuffix('GET', 'suzu/enterprise/lines/ids'));
        $ids->assertOk();
        $this->assertIsArray($ids->json('data.enterprise_server_ids'));
    }
}
