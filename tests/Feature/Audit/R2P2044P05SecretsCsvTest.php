<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\CouponController;
use App\Models\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * R2-P2-044 regression tests.
 * F-P-05-16: server_token / telegram_bot_token / support_bridge_bot_token
 *   must be redacted by Config fetch() like the other secret keys, and
 *   save() must treat empty/fingerprint values as "unchanged".
 * F-P-05-21: Coupon multiGenerate CSV must be properly quoted/escaped,
 *   formula-injection neutralized, and returned as a download response.
 */
class R2P2044P05SecretsCsvTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Route::post('/test-r2p2044/fetch', [ConfigController::class, 'fetch']);
        Route::post('/test-r2p2044/save', [ConfigController::class, 'save']);
        Route::post('/test-r2p2044/coupon-generate', [CouponController::class, 'generate']);

        (require database_path('migrations/2025_01_18_140511_create_plugins_table.php'))->up();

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
        Schema::create('v2_coupon', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->integer('type')->nullable();
            $table->integer('value')->nullable();
            $table->integer('show')->nullable();
            $table->integer('limit_use')->nullable();
            $table->integer('limit_use_with_user')->nullable();
            $table->text('limit_plan_ids')->nullable();
            $table->text('limit_period')->nullable();
            $table->integer('started_at')->nullable();
            $table->integer('ended_at')->nullable();
            $table->integer('created_at')->nullable();
            $table->integer('updated_at')->nullable();
        });

        // Mac test env has no ext-redis: point the hardcoded 'redis' cache
        // store used by Setting::flush() at an array store (same trick as
        // PanelAAdminSettingsTest, plus forgetDriver so the already
        // resolved PhpRedis store is dropped).
        Cache::extend('r2p2044-array', fn () => Cache::repository(new ArrayStore()));
        config(['cache.stores.redis' => ['driver' => 'r2p2044-array']]);
        if (method_exists(app('cache'), 'forgetDriver')) {
            app('cache')->forgetDriver('redis');
        }
    }

    public function test_fetch_redacts_the_three_additional_secret_keys(): void
    {
        admin_setting([
            'server_token' => 'server-token-secret-abcdef',
            'telegram_bot_token' => 'telegram-bot-token-secret',
            'support_bridge_bot_token' => 'support-bridge-token-secret',
        ]);

        $server = $this->postJson('/test-r2p2044/fetch', ['key' => 'server'])->assertOk();
        $server->assertJsonMissingPath('data.server.server_token');
        $server->assertJsonPath('data.server.server_token_set', true);
        $server->assertJsonPath('data.server.server_token_fingerprint', substr(hash('sha256', 'server-token-secret-abcdef'), 0, 8));
        $this->assertStringNotContainsString('server-token-secret-abcdef', $server->getContent());

        $telegram = $this->postJson('/test-r2p2044/fetch', ['key' => 'telegram'])->assertOk();
        $telegram->assertJsonMissingPath('data.telegram.telegram_bot_token');
        $telegram->assertJsonPath('data.telegram.telegram_bot_token_set', true);
        $telegram->assertJsonPath('data.telegram.telegram_bot_token_fingerprint', substr(hash('sha256', 'telegram-bot-token-secret'), 0, 8));
        $this->assertStringNotContainsString('telegram-bot-token-secret', $telegram->getContent());

        $bridge = $this->postJson('/test-r2p2044/fetch', ['key' => 'support_bridge'])->assertOk();
        $bridge->assertJsonMissingPath('data.support_bridge.support_bridge_bot_token');
        $bridge->assertJsonPath('data.support_bridge.support_bridge_bot_token_set', true);
        $bridge->assertJsonPath('data.support_bridge.support_bridge_bot_token_fingerprint', substr(hash('sha256', 'support-bridge-token-secret'), 0, 8));
        $this->assertStringNotContainsString('support-bridge-token-secret', $bridge->getContent());

        $all = $this->postJson('/test-r2p2044/fetch')->assertOk();
        $this->assertStringNotContainsString('server-token-secret-abcdef', $all->getContent());
        $this->assertStringNotContainsString('telegram-bot-token-secret', $all->getContent());
        $this->assertStringNotContainsString('support-bridge-token-secret', $all->getContent());
    }

    public function test_fetch_reports_unset_additional_secrets_as_not_set(): void
    {
        $server = $this->postJson('/test-r2p2044/fetch', ['key' => 'server'])->assertOk();
        $server->assertJsonMissingPath('data.server.server_token');
        $server->assertJsonPath('data.server.server_token_set', false);
        $server->assertJsonPath('data.server.server_token_fingerprint', null);
    }

    public function test_save_empty_or_fingerprint_does_not_overwrite_additional_secrets(): void
    {
        admin_setting([
            'server_token' => 'server-token-secret-abcdef',
            'telegram_bot_token' => 'telegram-bot-token-secret',
            'support_bridge_bot_token' => 'support-bridge-token-secret',
        ]);

        $this->postJson('/test-r2p2044/save', [
            'server_token' => '',
            'telegram_bot_token' => '',
            'support_bridge_bot_token' => '',
        ])->assertOk();
        $this->assertSame('server-token-secret-abcdef', Setting::where('name', 'server_token')->value('value'));
        $this->assertSame('telegram-bot-token-secret', Setting::where('name', 'telegram_bot_token')->value('value'));
        $this->assertSame('support-bridge-token-secret', Setting::where('name', 'support_bridge_bot_token')->value('value'));

        $this->postJson('/test-r2p2044/save', [
            'telegram_bot_token' => substr(hash('sha256', 'telegram-bot-token-secret'), 0, 8),
            'support_bridge_bot_token' => substr(hash('sha256', 'support-bridge-token-secret'), 0, 8),
        ])->assertOk();
        $this->assertSame('telegram-bot-token-secret', Setting::where('name', 'telegram_bot_token')->value('value'));
        $this->assertSame('support-bridge-token-secret', Setting::where('name', 'support_bridge_bot_token')->value('value'));

        // A genuine new value still saves.
        $this->postJson('/test-r2p2044/save', ['server_token' => 'brand-new-server-token-999'])->assertOk();
        $this->assertSame('brand-new-server-token-999', Setting::where('name', 'server_token')->value('value'));
    }

    public function test_multi_generate_csv_quotes_escapes_and_neutralizes_formulas(): void
    {
        $evilName = "=2+5,\"evil\"\nnext-line";
        $response = $this->postJson('/test-r2p2044/coupon-generate', [
            'generate_count' => 2,
            'name' => $evilName,
            'type' => 1,
            'value' => 500,
            'started_at' => 1700000000,
            'ended_at' => 1800000000,
            'limit_use' => 3,
            'limit_plan_ids' => [1, 2],
        ])->assertOk();

        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertDatabaseCount('v2_coupon', 2);

        $rows = $this->parseCsv($response->getContent());
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertCount(9, $row, 'every CSV row must keep exactly 9 columns');
        }
        $this->assertSame('名称', $rows[0][0]);
        // Formula prefix neutralized with a leading single quote; the
        // embedded comma/quote/newline survive as one single field.
        $this->assertSame("'" . $evilName, $rows[1][0]);
        $this->assertSame("'" . $evilName, $rows[2][0]);
        $this->assertSame('1/2', $rows[1][6]);
    }

    public function test_multi_generate_csv_preserves_plain_name_with_comma(): void
    {
        $response = $this->postJson('/test-r2p2044/coupon-generate', [
            'generate_count' => 1,
            'name' => '普通券,含逗号',
            'type' => 2,
            'value' => 20,
            'started_at' => 1700000000,
            'ended_at' => 1800000000,
        ])->assertOk();

        $rows = $this->parseCsv($response->getContent());
        $this->assertCount(2, $rows);
        $this->assertCount(9, $rows[1]);
        $this->assertSame('普通券,含逗号', $rows[1][0]);
        $this->assertSame('比例', $rows[1][1]);
    }

    public function test_multi_generate_csv_neutralizes_each_formula_prefix(): void
    {
        foreach (['+plus', '-minus', '@at', '=eq'] as $name) {
            DB::table('v2_coupon')->delete();
            $response = $this->postJson('/test-r2p2044/coupon-generate', [
                'generate_count' => 1,
                'name' => $name,
                'type' => 1,
                'value' => 100,
                'started_at' => 1700000000,
                'ended_at' => 1800000000,
            ])->assertOk();
            $rows = $this->parseCsv($response->getContent());
            $this->assertSame("'" . $name, $rows[1][0], "prefix for {$name}");
        }
    }

    private function parseCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        return $rows;
    }
}
