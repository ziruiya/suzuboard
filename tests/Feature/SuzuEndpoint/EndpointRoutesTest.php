<?php

namespace Tests\Feature\SuzuEndpoint;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EndpointRoutesTest extends TestCase
{
    public function test_suzu_endpoint_admin_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes());
        // F-TP-22-07: registration alone is not protection — each of these
        // high-risk management endpoints must also be bound to its exact
        // HTTP method and sit behind the admin auth middleware. A route
        // re-registered on the wrong method or without 'admin' must fail.
        $expected = [
            'suzu/endpoint/contracts' => 'GET',
            'suzu/endpoint/contract' => 'GET',
            'suzu/endpoint/snapshot' => 'POST',
            'suzu/endpoint/binding' => 'GET',
            'suzu/endpoint/preflight' => 'POST',
            'suzu/endpoint/cutover' => 'POST',
            'suzu/endpoint/rollback' => 'POST',
            'suzu/endpoint/changes' => 'GET',
        ];
        foreach ($expected as $suffix => $method) {
            $route = $routes->first(fn ($route) => str_ends_with($route->uri(), $suffix));
            $this->assertNotNull($route, "route {$suffix} is not registered");
            $this->assertContains(
                $method,
                $route->methods(),
                "route {$suffix} must be registered for {$method}"
            );
            $this->assertContains(
                'admin',
                $route->gatherMiddleware(),
                "route {$suffix} must be behind the admin auth middleware"
            );
        }
    }
}
