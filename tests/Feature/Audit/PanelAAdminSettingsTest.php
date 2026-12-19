<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Models\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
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

        Route::post('/test-panel-a/user', [UserController::class, 'update']);
        Route::post('/test-panel-a/webhook', [ConfigController::class, 'setTelegramWebhook']);
        Route::post('/test-panel-a/save', [ConfigController::class, 'save']);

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
        // Settings still persist through the real model, with a test-local cache store.
        Cache::extend('panel-a-array', fn () => Cache::repository(new ArrayStore()));
        config([
            'cache.stores.redis' => ['driver' => 'panel-a-array'],
            'v2board.telegram_bot_token' => null,
            'v2board.telegram_webhook_url' => 'https://panel.example',
        ]);
        admin_setting(['telegram_bot_token' => self::OLD_TOKEN]);
    }

    #[DataProvider('inviteInputs')]
    public function test_admin_update_invite_states(array $input, int $status, ?int $inviter): void
    {
        $this->postJson('/test-panel-a/user', ['id' => 1, 'remarks' => 'updated'] + $input)->assertStatus($status);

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
        $url = $this->postJson('/test-panel-a/webhook', ['telegram_bot_token' => self::NEW_TOKEN])
            ->assertOk()->assertJsonPath('data.success', true)->json('data.webhook_url');
        $this->assertSame('https://panel.example' . self::WEBHOOK . '?access_token=' . md5(self::NEW_TOKEN), $url);
        $this->assertWebhookSent(self::NEW_TOKEN, $url);

        $this->assertSame(self::OLD_TOKEN, Setting::where('name', 'telegram_bot_token')->value('value'));
        $this->postJson('/test-panel-a/save', ['telegram_bot_token' => self::NEW_TOKEN])->assertOk();
        $this->assertSame(self::NEW_TOKEN, Setting::where('name', 'telegram_bot_token')->value('value'));
        $this->postJson($url)->assertOk();
        $this->postJson(self::WEBHOOK . '?access_token=' . md5(self::OLD_TOKEN))->assertUnauthorized();
    }

    public function test_omitted_webhook_token_uses_stored_token(): void
    {
        $this->fakeTelegram(self::OLD_TOKEN);
        $url = $this->postJson('/test-panel-a/webhook')->assertOk()->json('data.webhook_url');
        $this->assertSame('https://panel.example' . self::WEBHOOK . '?access_token=' . md5(self::OLD_TOKEN), $url);
        $this->assertWebhookSent(self::OLD_TOKEN, $url);
    }

    public function test_empty_effective_webhook_token_is_rejected(): void
    {
        Http::fake();
        $this->postJson('/test-panel-a/webhook', ['telegram_bot_token' => ''])->assertUnprocessable();

        admin_setting(['telegram_bot_token' => '']);
        $this->postJson('/test-panel-a/webhook')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_remote_registration_failure_is_reported(): void
    {
        $this->fakeTelegram(self::NEW_TOKEN, false);

        $this->postJson('/test-panel-a/webhook', ['telegram_bot_token' => self::NEW_TOKEN])
            ->assertStatus(400);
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
        Http::assertSent(function (Request $request) use ($token, $url) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            return str_starts_with($request->url(), "https://api.telegram.org/bot{$token}/setWebhook?")
                && ($query['url'] ?? null) === $url;
        });
    }
}
