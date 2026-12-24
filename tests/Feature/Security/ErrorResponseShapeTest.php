<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * FP-07 (batch C): default error responses must converge on the
 * application's own shapes —
 *  - Web: own neutral error views (no framework default page traces).
 *  - API: own JSON envelope {status, message, data, error} with the
 *    same HTTP status codes as before, and no leaked internals.
 *  - Validation errors (422 {message, errors}) are an existing client
 *    contract and must keep their shape exactly.
 */
class ErrorResponseShapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_404_uses_own_error_view(): void
    {
        $response = $this->get('/definitely-not-here-fp07');

        $response->assertStatus(404);
        $response->assertSee('error-code', false);
        $response->assertSee('404');
        $response->assertDontSee('normalize.css');
        $response->assertDontSee('Laravel');
        $response->assertDontSee('Whoops');
    }

    public function test_web_403_uses_own_error_view(): void
    {
        Route::get('/fp07-forbidden', fn () => abort(403));

        $response = $this->get('/fp07-forbidden');

        $response->assertStatus(403);
        $response->assertSee('error-code', false);
        $response->assertDontSee('normalize.css');
        $response->assertDontSee('Laravel');
    }

    public function test_api_unmatched_route_returns_envelope_json_404(): void
    {
        // Plain GET without an Accept: application/json header: the
        // ForceJson route middleware never runs for unmatched routes,
        // which is exactly how the framework HTML page used to leak.
        $response = $this->get('/api/v1/bogus/nonexistent');

        $response->assertStatus(404);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertExactJson([
            'status' => 'fail',
            'message' => '没有找到该页面',
            'data' => null,
            'error' => null,
        ]);
    }

    public function test_api_uncaught_exception_returns_envelope_500_without_leaks(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/fp07-boom', function () {
            throw new RuntimeException('fp07-secret-marker SELECT * FROM secret_accounts WHERE token = abc');
        });

        $response = $this->get('/api/fp07-boom');

        $response->assertStatus(500);
        $response->assertExactJson([
            'status' => 'fail',
            'message' => '服务器错误',
            'data' => null,
            'error' => null,
        ]);
        $response->assertDontSee('fp07-secret-marker');
        $response->assertDontSee('RuntimeException');
        $response->assertDontSee('secret_accounts');
    }

    public function test_api_abort_message_contract_is_preserved(): void
    {
        // Machine-face controllers deliberately abort(403, 'Machine not
        // found or disabled'); that message is existing client contract
        // and must survive convergence onto the envelope.
        Route::get('/api/fp07-machine', fn () => abort(403, 'Machine not found or disabled'));

        $response = $this->get('/api/fp07-machine');

        $response->assertStatus(403);
        $response->assertExactJson([
            'status' => 'fail',
            'message' => 'Machine not found or disabled',
            'data' => null,
            'error' => null,
        ]);
    }

    public function test_login_validation_error_keeps_laravel_422_shape(): void
    {
        $response = $this->postJson('/api/v1/passport/auth/login', []);

        $response->assertStatus(422);
        $response->assertJsonStructure(['message', 'errors' => ['email', 'password']]);
        $this->assertArrayNotHasKey('status', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_uniproxy_config_without_params_keeps_laravel_422_shape(): void
    {
        $response = $this->getJson('/api/v1/server/UniProxy/config');

        $response->assertStatus(422);
        $response->assertJsonStructure(['message', 'errors' => ['token', 'node_id']]);
        $this->assertArrayNotHasKey('status', $response->json());
    }

    public function test_guest_config_success_envelope_unchanged(): void
    {
        $response = $this->getJson('/api/v1/guest/comm/config');

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonStructure(['status', 'message', 'data', 'error']);
    }

    public function test_subscribe_pull_still_works(): void
    {
        // The Setting/SubscribeTemplate path hardcodes the redis cache
        // store; back it with array so this test exercises the pull
        // itself on machines without the Redis extension (same swap
        // SpaIntegrationTest and AgentNodeVisibilityTest already make).
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        Bus::fake();
        $user = User::forceCreate([
            'email' => 'fp07-pull@example.test', 'password' => bcrypt('secret-password'),
            'uuid' => Str::uuid()->toString(), 'token' => bin2hex(random_bytes(16)),
            'transfer_enable' => 1024, 'expired_at' => time() + 864000,
            'u' => 0, 'd' => 0, 'banned' => 0,
        ]);

        $response = $this->get('/api/v1/client/subscribe?token=' . $user->token . '&flag=clash');
        $response->assertStatus(200);
        // Status alone proves nothing (F-TP-17-16): the body must be a
        // non-empty Clash document for this user, not an empty body, an
        // error envelope, or someone else's content.
        $body = (string) $response->getContent();
        $this->assertNotSame('', trim($body));
        $this->assertStringContainsString('mixed-port:', $body);
        $this->assertStringContainsString('proxies:', $body);
        $this->assertStringNotContainsString('"status":"fail"', $body);
    }
}
