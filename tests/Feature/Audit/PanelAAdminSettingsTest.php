<?php

namespace Tests\Feature\Audit;

use App\Models\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelAAdminSettingsTest extends TestCase
{
    private const OLD_TOKEN = '100:old-test-token';
    private const NEW_TOKEN = '200:new-test-token';
    private const WEBHOOK = '/api/v1/guest/telegram/webhook';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        // DB-08 rework (F-TP-01-13): the former stand-in routes are
        // gone. Every call below goes through the real admin
        // route group (secure_path prefix + 'admin' + 'log' middleware,
        // see adminPath()) with a Sanctum administrator, matching the
        // conversion already applied to ModelGuardedAllowListTest.

        $admin = new User();
        $admin->forceFill(['id' => 900001, 'email' => 'panel-a-admin@example.test', 'is_admin' => 1, 'banned' => 0]);
        Sanctum::actingAs($admin);

        (require database_path('migrations/2025_01_18_140511_create_plugins_table.php'))->up();

        Schema::create('v2_user', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->unsignedInteger('invite_user_id')->nullable();
            $table->string('remarks')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });
        DB::table('v2_user')->insert([
            ['id' => 1, 'email' => 'user@example.com', 'invite_user_id' => 2],
            ['id' => 2, 'email' => 'old@example.com', 'invite_user_id' => null],
            ['id' => 3, 'email' => 'new@example.com', 'invite_user_id' => null],
        ]);

        Schema::create('v2_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->timestamps();
        });
        Schema::create('v2_subscribe_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('content')->nullable();
            $table->timestamps();
        });
        // Settings still persist through the real model, with a test-local cache store.
        Cache::extend('panel-a-array', fn () => Cache::repository(new ArrayStore()));
        config([
            'cache.stores.redis' => ['driver' => 'panel-a-array'],
            'suzu.telegram_bot_token' => null,
            'suzu.telegram_webhook_url' => 'https://panel.example',
        ]);
        admin_setting(['telegram_bot_token' => self::OLD_TOKEN]);
    }

    private function adminPath(string $path): string
    {
        // The secure_path segment is read back from the registered
        // routes (same approach as PanelETest::adminBase), so a rotated
        // app.key or renamed secure_path cannot silently stale it.
        foreach (Route::getRoutes() as $route) {
            if (preg_match('#^api/v2/([^/]+)/config/fetch$#', $route->uri(), $m)) {
                return '/api/v2/' . $m[1] . $path;
            }
        }
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    public function test_panel_a_routes_reject_anonymous_and_non_admin_callers(): void
    {
        // Drop the administrator identity installed in setUp.
        $this->app->make('auth')->forgetGuards();
        $this->getJson($this->adminPath('/config/fetch') . '?key=email')->assertForbidden();
        $this->postJson($this->adminPath('/config/save'), ['app_name' => 'x'])->assertForbidden();

        $nonAdmin = new User();
        $nonAdmin->forceFill(['id' => 900002, 'email' => 'panel-a-user@example.test', 'is_admin' => 0, 'banned' => 0]);
        Sanctum::actingAs($nonAdmin);
        $this->getJson($this->adminPath('/config/fetch') . '?key=email')->assertForbidden();
        $this->postJson($this->adminPath('/user/update'), ['id' => 1, 'remarks' => 'nope'])->assertForbidden();
    }

    #[DataProvider('inviteInputs')]
    public function test_admin_update_invite_states(array $input, int $status, ?int $inviter): void
    {
        $this->postJson($this->adminPath('/user/update'), ['id' => 1, 'remarks' => 'updated'] + $input)->assertStatus($status);

        $this->assertDatabaseHas('v2_user', [
            'id' => 1,
            'invite_user_id' => $inviter,
            'remarks' => $status === 200 ? 'updated' : null,
        ]);
    }

    public static function inviteInputs(): iterable
    {
        yield 'absent' => [[], 200, 2];
        yield 'empty string' => [['invite_user_email' => ''], 200, null];
        yield 'null' => [['invite_user_email' => null], 200, null];
        yield 'valid email' => [['invite_user_email' => 'NEW@example.com'], 200, 3];
        yield 'unknown email' => [['invite_user_email' => 'missing@example.com'], 422, 2];
        yield 'malformed email' => [['invite_user_email' => 'no-email'], 422, 2];
        yield 'invalid type' => [['invite_user_email' => []], 422, 2];
        yield 'self invite' => [['invite_user_email' => 'user@example.com'], 422, 2];
    }

    public function test_new_token_is_used_for_registration_then_save_and_receiver(): void
    {
        $this->fakeTelegram(self::NEW_TOKEN);
        $response = $this->postJson($this->adminPath('/config/setTelegramWebhook'), ['telegram_bot_token' => self::NEW_TOKEN])
            ->assertOk()->assertJsonPath('data.success', true);
        // FIX2-P1: response must not contain the full webhook URL,
        // the stored secret, or any md5(bot_token) derivation.
        $response->assertJsonMissingPath('data.webhook_url');
        $secret = Setting::where('name', 'telegram_webhook_secret')->value('value');
        $this->assertIsString($secret);
        $this->assertSame(64, strlen($secret));
        $this->assertTrue(ctype_xdigit($secret));
        $this->assertNotSame(md5(self::NEW_TOKEN), $secret);
        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertStringNotContainsString(md5(self::NEW_TOKEN), $response->getContent());
        $url = 'https://panel.example' . self::WEBHOOK . '?access_token=' . $secret;
        $this->assertWebhookSent(self::NEW_TOKEN, $url);

        $this->assertSame(self::OLD_TOKEN, Setting::where('name', 'telegram_bot_token')->value('value'));
        $this->postJson($this->adminPath('/config/save'), ['telegram_bot_token' => self::NEW_TOKEN])->assertOk();
        $this->assertSame(self::NEW_TOKEN, Setting::where('name', 'telegram_bot_token')->value('value'));
        // Bot token change must not rotate the webhook secret.
        $this->assertSame($secret, Setting::where('name', 'telegram_webhook_secret')->value('value'));
        $this->postJson($url)->assertOk();
        $this->postJson(self::WEBHOOK . '?access_token=' . md5(self::NEW_TOKEN))->assertUnauthorized();
        $this->postJson(self::WEBHOOK . '?access_token=' . md5(self::OLD_TOKEN))->assertUnauthorized();
    }

    public function test_omitted_webhook_token_uses_stored_token(): void
    {
        $this->fakeTelegram(self::OLD_TOKEN);
        $response = $this->postJson($this->adminPath('/config/setTelegramWebhook'))->assertOk();
        $response->assertJsonMissingPath('data.webhook_url');
        $secret = Setting::where('name', 'telegram_webhook_secret')->value('value');
        $this->assertIsString($secret);
        $this->assertNotSame(md5(self::OLD_TOKEN), $secret);
        $url = 'https://panel.example' . self::WEBHOOK . '?access_token=' . $secret;
        $this->assertWebhookSent(self::OLD_TOKEN, $url);
        // A second registration reuses the same secret (no rotation).
        $this->postJson($this->adminPath('/config/setTelegramWebhook'))->assertOk();
        $this->assertSame($secret, Setting::where('name', 'telegram_webhook_secret')->value('value'));
    }

    public function test_fetch_redacts_secret_config_keys(): void
    {
        admin_setting([
            'email_password' => 'mail-secret-value',
            'recaptcha_v3_secret_key' => 'recaptcha-secret-value',
            'turnstile_secret_key' => 'turnstile-secret-value',
        ]);

        $email = $this->getJson($this->adminPath('/config/fetch') . '?key=email')->assertOk();
        $email->assertJsonMissingPath('data.email.email_password');
        $email->assertJsonPath('data.email.email_password_set', true);
        $email->assertJsonPath('data.email.email_password_fingerprint', substr(hash('sha256', 'mail-secret-value'), 0, 8));
        $this->assertStringNotContainsString('mail-secret-value', $email->getContent());

        $safe = $this->getJson($this->adminPath('/config/fetch') . '?key=safe')->assertOk();
        $safe->assertJsonMissingPath('data.safe.recaptcha_v3_secret_key');
        $safe->assertJsonMissingPath('data.safe.turnstile_secret_key');
        $safe->assertJsonPath('data.safe.recaptcha_v3_secret_key_set', true);
        $safe->assertJsonPath('data.safe.recaptcha_v3_secret_key_fingerprint', substr(hash('sha256', 'recaptcha-secret-value'), 0, 8));
        $safe->assertJsonPath('data.safe.turnstile_secret_key_set', true);
        $safe->assertJsonPath('data.safe.turnstile_secret_key_fingerprint', substr(hash('sha256', 'turnstile-secret-value'), 0, 8));
        $this->assertStringNotContainsString('recaptcha-secret-value', $safe->getContent());
        $this->assertStringNotContainsString('turnstile-secret-value', $safe->getContent());

        $all = $this->getJson($this->adminPath('/config/fetch'))->assertOk();
        $this->assertStringNotContainsString('mail-secret-value', $all->getContent());
        $this->assertStringNotContainsString('recaptcha-secret-value', $all->getContent());
        $this->assertStringNotContainsString('turnstile-secret-value', $all->getContent());
    }

    public function test_fetch_reports_unset_secrets_as_not_set(): void
    {
        $email = $this->getJson($this->adminPath('/config/fetch') . '?key=email')->assertOk();
        $email->assertJsonMissingPath('data.email.email_password');
        $email->assertJsonPath('data.email.email_password_set', false);
        $email->assertJsonPath('data.email.email_password_fingerprint', null);
    }

    public function test_save_empty_or_fingerprint_placeholder_does_not_overwrite_secrets(): void
    {
        admin_setting([
            'email_password' => 'mail-secret-value',
            'recaptcha_v3_secret_key' => 'recaptcha-secret-value',
            'turnstile_secret_key' => 'turnstile-secret-value',
        ]);

        $this->postJson($this->adminPath('/config/save'), [
            'email_password' => '',
            'recaptcha_v3_secret_key' => '',
            'turnstile_secret_key' => '',
        ])->assertOk();
        $this->assertSame('mail-secret-value', Setting::where('name', 'email_password')->value('value'));
        $this->assertSame('recaptcha-secret-value', Setting::where('name', 'recaptcha_v3_secret_key')->value('value'));
        $this->assertSame('turnstile-secret-value', Setting::where('name', 'turnstile_secret_key')->value('value'));

        $this->postJson($this->adminPath('/config/save'), [
            'email_password' => substr(hash('sha256', 'mail-secret-value'), 0, 8),
            'recaptcha_v3_secret_key' => substr(hash('sha256', 'recaptcha-secret-value'), 0, 8),
            'turnstile_secret_key' => substr(hash('sha256', 'turnstile-secret-value'), 0, 8),
        ])->assertOk();
        $this->assertSame('mail-secret-value', Setting::where('name', 'email_password')->value('value'));
        $this->assertSame('recaptcha-secret-value', Setting::where('name', 'recaptcha_v3_secret_key')->value('value'));
        $this->assertSame('turnstile-secret-value', Setting::where('name', 'turnstile_secret_key')->value('value'));

        // A genuine new value still saves.
        $this->postJson($this->adminPath('/config/save'), ['email_password' => 'new-mail-secret'])->assertOk();
        $this->assertSame('new-mail-secret', Setting::where('name', 'email_password')->value('value'));
    }

    public function test_empty_effective_webhook_token_is_rejected(): void
    {
        Http::fake();
        $this->postJson($this->adminPath('/config/setTelegramWebhook'), ['telegram_bot_token' => ''])->assertUnprocessable();

        admin_setting(['telegram_bot_token' => '']);
        $this->postJson($this->adminPath('/config/setTelegramWebhook'))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_remote_registration_failure_is_reported(): void
    {
        $this->fakeTelegram(self::NEW_TOKEN, false);

        // F-P-05-19 (merged form): a Telegram-side failure surfaces
        // as a 502 business error (upstream failure), not the old
        // tree's 400; the stored token must remain untouched either
        // way - that is the contract this test protects.
        $this->postJson($this->adminPath('/config/setTelegramWebhook'), ['telegram_bot_token' => self::NEW_TOKEN])
            ->assertStatus(502);
        $this->assertSame(self::OLD_TOKEN, Setting::where('name', 'telegram_bot_token')->value('value'));
    }

    private function fakeTelegram(string $token, bool $registered = true): void
    {
        Http::preventStrayRequests();
        Http::fake([
            "https://api.telegram.org/bot{$token}/getMe*" => Http::response(['ok' => true]),
            "https://api.telegram.org/bot{$token}/setWebhook*" => Http::response(['ok' => true, 'result' => $registered]),
            "https://api.telegram.org/bot{$token}/setMyCommands*" => Http::response(['ok' => true]),
        ]);
    }

    private function assertWebhookSent(string $token, string $url): void
    {
        // F-P-32-08 (merged form): TelegramService POSTs a JSON body -
        // parameters (including the webhook URL) must not travel in
        // the URL query string. The pin therefore reads the body.
        Http::assertSent(function (Request $request) use ($token, $url) {
            return $request->url() === "https://api.telegram.org/bot{$token}/setWebhook"
                && ($request->data()['url'] ?? null) === $url;
        });
    }
}
