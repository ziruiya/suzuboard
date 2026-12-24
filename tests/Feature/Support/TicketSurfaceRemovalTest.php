<?php

namespace Tests\Feature\Support;

use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * v1.4.57 ticket-surface removal.
 *
 * The ticket product surface (user close action, the whole admin ticket
 * desk, the check:ticket auto-close command) is gone; the consultation
 * transport behind the floating widget (save / fetch / reply) and the
 * support-bridge settings group stay alive.
 */
class TicketSurfaceRemovalTest extends TestCase
{
    use RefreshDatabase;

    private string $sp = 'support-test-admin';

    protected function setUp(): void
    {
        parent::setUp();
        // Same workaround as Batch5AdminPagesTest: Setting::flush()
        // hard-codes the redis cache store, which does not exist in the
        // testing environment.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        admin_setting(['secure_path' => $this->sp]);
        // Admin routes bind the secure path at registration time.
        Route::setRoutes(new RouteCollection());
        (new RouteServiceProvider($this->app))->map();
        Route::getRoutes()->refreshNameLookups();
    }

    private function makeUser(array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => Str::uuid() . '@example.test',
            'password' => bcrypt('test-password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
        ]);
    }

    public function test_user_ticket_close_route_is_gone(): void
    {
        Sanctum::actingAs($this->makeUser());
        $this->postJson('/api/v1/user/ticket/close', ['id' => 1])->assertNotFound();
    }

    public function test_admin_ticket_routes_are_gone(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->getJson("/api/v2/{$this->sp}/ticket/fetch")->assertNotFound();
        $this->postJson("/api/v2/{$this->sp}/ticket/reply", ['id' => 1, 'message' => 'x'])->assertNotFound();
        $this->postJson("/api/v2/{$this->sp}/ticket/close", ['id' => 1])->assertNotFound();
    }

    public function test_check_ticket_command_is_gone(): void
    {
        $this->assertArrayNotHasKey('check:ticket', Artisan::all());
        $this->assertArrayHasKey('ticket:tg-reply', Artisan::all());
    }

    public function test_consultation_transport_still_works(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => '在线咨询',
            'level' => 0,
            'message' => 'hello from the widget',
        ])->assertOk()->assertJsonPath('status', 'success');

        $list = $this->getJson('/api/v1/user/ticket/fetch')
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $list);
        $id = $list[0]['id'];

        $detail = $this->getJson('/api/v1/user/ticket/fetch?id=' . $id)
            ->assertOk()
            ->json('data');
        $this->assertSame('hello from the widget', $detail['message'][0]['message']);

        $this->postJson('/api/v1/user/ticket/reply', [
            'id' => $id,
            'message' => 'second message',
        ])->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_support_bridge_config_roundtrip(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));

        $before = $this->getJson("/api/v2/{$this->sp}/config/fetch?key=support_bridge")
            ->assertOk()
            ->json('data.support_bridge');
        // F-V-02-04: fetch must never return the plaintext token key.
        $this->assertArrayNotHasKey('support_bridge_bot_token', $before);
        $this->assertFalse($before['support_bridge_bot_token_set']);
        $this->assertNull($before['support_bridge_bot_token_fingerprint']);
        $this->assertSame('', $before['support_bridge_chat_id']);

        $this->postJson("/api/v2/{$this->sp}/config/save", [
            'support_bridge_bot_token' => 'TEST-BOT-TOKEN-PLACEHOLDER',
            'support_bridge_chat_id' => 111222333,
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->assertSame('TEST-BOT-TOKEN-PLACEHOLDER', admin_setting('support_bridge_bot_token'));
        $this->assertEquals(111222333, admin_setting('support_bridge_chat_id'));

        $after = $this->getJson("/api/v2/{$this->sp}/config/fetch?key=support_bridge")
            ->assertOk()
            ->json('data.support_bridge');
        // F-V-02-04: only set-marker + 8-char sha256 fingerprint are exposed.
        $this->assertArrayNotHasKey('support_bridge_bot_token', $after);
        $this->assertTrue($after['support_bridge_bot_token_set']);
        $this->assertSame(substr(hash('sha256', 'TEST-BOT-TOKEN-PLACEHOLDER'), 0, 8), $after['support_bridge_bot_token_fingerprint']);
        $this->assertEquals(111222333, $after['support_bridge_chat_id']);
    }

    public function test_support_bridge_config_rejects_non_integer_chat_id(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->postJson("/api/v2/{$this->sp}/config/save", [
            'support_bridge_chat_id' => 'not-a-number',
        ])->assertStatus(422);
    }

    public function test_support_bridge_token_is_write_only_on_save(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        admin_setting(['support_bridge_bot_token' => '123456:TEST-TOKEN']);

        // Saving the fingerprint placeholder (what a re-submitted form
        // could carry) must not overwrite the stored token.
        $fp = substr(hash('sha256', '123456:TEST-TOKEN'), 0, 8);
        $this->postJson("/api/v2/{$this->sp}/config/save", [
            'support_bridge_bot_token' => $fp,
        ])->assertOk();
        $this->assertSame('123456:TEST-TOKEN', admin_setting('support_bridge_bot_token'));

        // Saving an empty value must not clear the stored token either.
        $this->postJson("/api/v2/{$this->sp}/config/save", [
            'support_bridge_bot_token' => '',
        ])->assertOk();
        $this->assertSame('123456:TEST-TOKEN', admin_setting('support_bridge_bot_token'));

        // A genuinely new token still replaces the stored one.
        $this->postJson("/api/v2/{$this->sp}/config/save", [
            'support_bridge_bot_token' => '654321:NEW-TOKEN',
        ])->assertOk();
        $this->assertSame('654321:NEW-TOKEN', admin_setting('support_bridge_bot_token'));
    }

    public function test_support_bridge_page_renders_with_live_config_api_url(): void
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->get("/{$this->sp}/suzu-support")
            ->assertOk()
            ->assertSee('/api/v2/' . $this->sp . '/config', false)
            ->assertDontSee('工单管理');
    }
}
