<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V1\User\ServerController;
use App\Http\Controllers\V2\Admin\GiftCardController;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Middleware\RequestLog;
use App\Models\AdminAuditLog;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Protocols\ClashMeta;
use App\Services\MailService;
use App\Services\ServerService;
use App\Services\ThemeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Machine\MachineTestCase;

class PanelETest extends MachineTestCase
{
    public function test_theme_save_and_legacy_render_share_the_html_allowlist(): void
    {
        $safe = '<h2>Maintenance</h2><p><strong>Friday</strong> <a href="/status">Status</a>'
            . '<img src="https://example.test/logo.png" alt="Logo" /></p>';
        $unsafe = $safe . '<iframe src="https://example.test"></iframe><script>script-marker</script>'
            . '<a href="javascript:void(0)" onclick="void(0)">Link</a><img src="data:image/png;base64,AAAA" />';
        $theme = app(ThemeService::class);
        admin_setting(['theme_suzu' => ['custom_html' => $unsafe]]);

        $render = $theme->getConfig('suzu')['custom_html'];
        $this->assertSame($safe . '<a>Link</a><img />', $render);
        $this->assertSame($unsafe, admin_setting('theme_suzu')['custom_html']);
        $this->assertTrue($theme->updateConfig('suzu', ['custom_html' => $unsafe]));
        $this->assertSame($render, admin_setting('theme_suzu')['custom_html']);
        $this->assertSame($render, $theme->getConfig('suzu')['custom_html']);
    }

    public function test_both_notify_views_render_plain_text_and_line_breaks(): void
    {
        foreach (['default', 'classic'] as $theme) {
            $html = view("mail.{$theme}.notify", [
                'name' => 'Suzu',
                'url' => 'https://example.test',
                'content' => "<b>A & B</b>\nSecond line",
            ])->render();

            $this->assertStringContainsString("&lt;b&gt;A &amp; B&lt;/b&gt;<br />\nSecond line", $html);
            $this->assertStringNotContainsString('<b>A & B</b>', $html);
        }
    }

    public function test_notify_mail_service_passes_unescaped_text_to_the_blade_template(): void
    {
        Mail::shouldReceive('send')->once()->with(
            'mail.default.notify',
            Mockery::on(fn (array $values) => $values['content'] === '<b>A & B</b>'),
            Mockery::type(\Closure::class),
        );

        $sent = MailService::sendEmail([
            'email' => 'user@example.test',
            'subject' => 'Notice',
            'template_name' => 'notify',
            'template_value' => ['content' => '<b>A & B</b>', 'content_mode' => 'text'],
        ]);

        $this->assertNull($sent['error']);
    }

    public function test_gift_card_pagination_serializes_mapped_items(): void
    {
        $user = $this->makeUser(['email' => 'buyer-private@example.test']);
        $template = GiftCardTemplate::create([
            'name' => 'Welcome', 'type' => 1, 'rewards' => [], 'admin_id' => $user->id, 'sort' => 1,
        ]);
        GiftCardTemplate::create([
            'name' => 'Later', 'type' => 1, 'rewards' => [], 'admin_id' => $user->id, 'sort' => 2,
        ]);
        GiftCardCode::create([
            'template_id' => $template->id, 'code' => 'PANEL-E-USED', 'user_id' => $user->id,
            'status' => GiftCardCode::STATUS_USED,
        ]);

        // DB-08: templates/codes are now exercised through the real
        // admin route group (secure_path + 'admin' middleware) with a
        // Sanctum administrator, not by invoking the controller directly.
        $admin = $this->makeUser(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $adminBase = $this->adminBase();
        $request = Request::create('/', 'GET', ['per_page' => 1]);
        $templates = $this->getJson($adminBase . '/gift-card/templates?per_page=1')->assertOk()->json();
        $this->assertSame(2, $templates['total']);
        $this->assertSame(1, $templates['current_page']);
        $this->assertSame(1, $templates['per_page']);
        $this->assertSame(2, $templates['last_page']);
        $this->assertSame(1, $templates['data'][0]['codes_count']);
        $this->assertSame(0, $templates['data'][0]['used_count']);
        $this->assertSame($template->type_name, $templates['data'][0]['type_name']);

        $response = $this->getJson($adminBase . '/gift-card/codes?per_page=1')->assertOk();
        $codes = $response->json();
        $this->assertSame(1, $codes['total']);
        $this->assertSame('buy***@***', $codes['data'][0]['user_email']);
        $this->assertSame('Welcome', $codes['data'][0]['template_name']);
        $this->assertArrayNotHasKey('user', $codes['data'][0]);
        $this->assertStringNotContainsString($user->email, $response->getContent());
    }

    public function test_gift_card_admin_routes_reject_anonymous_and_non_admin(): void
    {
        $adminBase = $this->adminBase();
        $this->getJson($adminBase . '/gift-card/templates')->assertForbidden();
        $this->getJson($adminBase . '/gift-card/codes')->assertForbidden();

        Sanctum::actingAs($this->makeUser());
        $this->getJson($adminBase . '/gift-card/templates')->assertForbidden();
    }

    private function adminBase(): string
    {
        // See Plan7ExclusivityGuardTest::adminPath - the secure_path
        // segment is read from the registered routes because
        // MachineTestCase rotates config(app.key) after registration.
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (preg_match('#^api/v2/([^/]+)/config/fetch$#', $route->uri(), $m)) {
                return '/api/v2/' . $m[1];
            }
        }
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        );
    }

    public function test_only_authorized_node_config_delivers_protocol_private_keys(): void
    {
        $marker = 'PANEL-E-PRIVATE-KEY-MARKER';
        $node = $this->vipServer;
        $settings = $node->protocol_settings;
        $settings['reality_settings']['private_key'] = $marker;
        $settings['tls_settings']['ech'] = ['key' => $marker, 'key_path' => '/etc/ech.key'];
        $settings['encryption'] = ['enabled' => true, 'encryption' => 'public', 'decryption' => $marker];
        $node->update(['protocol_settings' => $settings]);

        $model = clone $node;
        $model->password = 'PANEL-E-PASSWORD';
        $this->assertStringNotContainsString($marker, $model->toJson());
        $this->assertArrayNotHasKey('password', $model->toArray());
        $this->assertSame('public', data_get($model->toArray(), 'protocol_settings.encryption.encryption'));

        $admin = $this->makeUser(['is_admin' => true]);
        $request = Request::create('/api/v2/panel/server/manage/save', 'POST', ['protocol_settings' => $settings]);
        $request->setUserResolver(fn () => $admin);
        $response = app(RequestLog::class)->handle($request, fn () => response()->noContent());
        $this->assertSame(204, $response->getStatusCode());
        $logged = AdminAuditLog::where('admin_id', $admin->id)->value('request_data');
        $this->assertNotNull($logged);
        $this->assertStringNotContainsString($marker, $logged);

        $nodes = app(ManageController::class)->getNodes(Request::create('/'));
        $this->assertStringNotContainsString($marker, $nodes->getContent());
        $this->assertStringContainsString('public_key', $nodes->getContent());

        $user = $this->makeUser(['group_id' => $this->vipGroup->id, 'transfer_enable' => 1024, 'expired_at' => null]);
        $clientRequest = Request::create('/');
        $clientRequest->setUserResolver(fn () => $user);
        $client = app(ServerController::class)->fetch($clientRequest);
        $this->assertSame($node->id, $client->getOriginalContent()['data']->resolve($clientRequest)[0]['id']);
        $this->assertStringNotContainsString($marker, $client->getContent());
        $servers = ServerService::getAvailableServers($user);
        $this->assertCount(1, $servers);
        $this->assertSame($user->uuid, $servers[0]['password']);
        $this->assertStringNotContainsString($marker, json_encode($servers, JSON_THROW_ON_ERROR));
        $subscription = (new ClashMeta($user, $servers))->handle();
        $this->assertStringNotContainsString($marker, $subscription->getContent());

        $query = ['machine_id' => $this->vipMachine->id, 'node_id' => $node->id];
        $path = '/api/v2/server/config?';
        $denied = $this->getJson($path . http_build_query($query + ['token' => 'invalid']));
        $denied->assertUnauthorized();
        $this->assertStringNotContainsString($marker, $denied->getContent());
        $this->getJson($path . http_build_query($query + ['token' => $this->vipMachine->token]))
            ->assertOk()
            ->assertJsonPath('tls_settings.private_key', $marker)
            ->assertJsonPath('decryption', $marker);

        $settings['tls'] = 1;
        $node->update(['protocol_settings' => $settings]);
        $this->getJson($path . http_build_query($query + ['token' => $this->vipMachine->token]))
            ->assertOk()
            ->assertJsonPath('tls_settings.ech.key', $marker);
    }
}
