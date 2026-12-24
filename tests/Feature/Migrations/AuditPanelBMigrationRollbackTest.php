<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AuditPanelBMigrationRollbackTest extends TestCase
{
    private bool $settingsCreated = false;

    protected function setUp(): void
    {
        parent::setUp();

        // DB-09 gate: explicit skip locally, hard failure in CI /
        // dedicated runs (ci/run-dedicated-concurrency.sh, MySQL 5.7
        // suite). The helper asserts the mysql driver on a dedicated
        // panel_test_* database; any MySQL version is accepted, as
        // before.
        \Tests\DatabaseIsolation::requireMysqlVersion('PANELB_MYSQL_MIGRATIONS', null);

        $this->assertFalse(Schema::hasTable('v2_settings'));
        $this->assertFalse(Schema::hasTable('v2_subscribe_templates'));

        require_once database_path('migrations/2023_08_14_221234_create_v2_settings_table.php');
        require_once database_path('migrations/2025_06_21_000001_optimize_v2_settings_table.php');
        $this->settingsCreated = true;
        (new \CreateV2SettingsTable)->up();
        $this->migration('2023_11_19_205026_change_column_value_to_v2_settings_table')->up();
        (new \OptimizeV2SettingsTable)->up();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->settingsCreated) {
                Schema::dropIfExists('v2_subscribe_templates');
                Schema::dropIfExists('v2_settings');
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function settingScenarios(): iterable
    {
        foreach ([
            'H-13 captcha' => ['2026_11_22_000001_add_app_captcha_mode_setting', 'app_captcha_mode', 'turnstile', 'local'],
            'H-14 interval' => ['2026_11_24_000001_add_subscribe_update_interval_setting', 'subscribe_update_interval_hours', '6', '1'],
        ] as $label => $setting) {
            foreach (['pre-existing default', 'seeded default', 'admin changed', 'changed back to default'] as $scenario) {
                yield "$label $scenario" => [...$setting, $scenario];
            }
        }
    }

    #[DataProvider('settingScenarios')]
    public function test_setting_survives_rollback(
        string $file,
        string $key,
        string $default,
        string $changed,
        string $scenario,
    ): void {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        $settings = DB::table('v2_settings')->where('name', $key);
        if ($scenario === 'pre-existing default') {
            $settings->insert(['name' => $key, 'value' => $default]);
        }

        $migration = $this->migration($file);
        $migration->up();
        $this->assertSame($default, $settings->value('value'));
        if (in_array($scenario, ['admin changed', 'changed back to default'], true)) {
            $settings->update(['value' => $changed]);
        }
        if ($scenario === 'changed back to default') {
            $settings->update(['value' => $default]);
        }

        Cache::store('redis')->put('admin_settings', 'stale');
        $migration->down();
        $this->assertSame($scenario === 'admin changed' ? $changed : $default, $settings->value('value'));
        $this->assertFalse(Cache::store('redis')->has('admin_settings'));
    }

    public function test_templates_round_trip_and_second_down_is_idempotent(): void
    {
        $migration = $this->migration('2025_07_27_000001_create_v2_subscribe_templates_table');
        $expected = [
            'clash' => 'original clash', 'clashmeta' => '', 'singbox' => null,
            'stash' => 'original stash', 'surfboard' => 'original surfboard', 'surge' => 'original surge',
        ];
        foreach ($expected as $name => $content) {
            DB::table('v2_settings')->insert(['name' => "subscribe_template_{$name}", 'value' => $content]);
        }

        $migration->up();
        $templates = DB::table('v2_subscribe_templates')->orderBy('name');
        $this->assertSame($expected, $templates->pluck('content', 'name')->all());
        $this->assertSame(0, DB::table('v2_settings')->count());
        $templates->clone()->where('name', 'clash')->update(['content' => 'edited template']);
        $templates->insert(['name' => 'custom', 'content' => 'extra template']);
        $expected['clash'] = 'edited template';
        $expected['custom'] = 'extra template';
        ksort($expected);
        DB::table('v2_settings')->insert(['name' => 'subscribe_template_clash', 'value' => 'stale setting']);

        $migration->down();
        $this->assertFalse(Schema::hasTable('v2_subscribe_templates'));
        $settings = DB::table('v2_settings')->orderBy('name');
        $restored = array_combine(
            array_map(fn ($name) => "subscribe_template_{$name}", array_keys($expected)),
            array_values($expected),
        );
        $this->assertSame($restored, $settings->pluck('value', 'name')->all());

        $migration->down();
        $this->assertFalse(Schema::hasTable('v2_subscribe_templates'));
        $this->assertSame($restored, $settings->pluck('value', 'name')->all());

        $migration->up();
        $this->assertSame($expected, $templates->pluck('content', 'name')->all());
        $this->assertSame(0, $settings->count());
    }

    public static function writeBackFailures(): iterable
    {
        yield 'write throws' => ["SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected write-back failure'", QueryException::class, 'injected write-back failure'];
        yield 'verification mismatch' => ["SET NEW.value = 'injected content mismatch'", RuntimeException::class, 'failed verification'];
    }

    #[DataProvider('writeBackFailures')]
    public function test_failed_write_back_keeps_template_table(string $trigger, string $exception, string $message): void
    {
        $migration = $this->migration('2025_07_27_000001_create_v2_subscribe_templates_table');
        $migration->up();
        $templates = DB::table('v2_subscribe_templates')->orderBy('name');
        $original = $templates->get()->map(fn ($row) => (array) $row)->all();
        $this->assertCount(6, $original);
        DB::unprepared("CREATE TRIGGER panelb_write_back_failure BEFORE INSERT ON v2_settings FOR EACH ROW $trigger");

        try {
            $migration->down();
            $this->fail('Write-back unexpectedly succeeded.');
        } catch (RuntimeException $error) {
            $this->assertInstanceOf($exception, $error);
            $this->assertStringContainsString($message, $error->getMessage());
        }

        $this->assertTrue(Schema::hasTable('v2_subscribe_templates'));
        $this->assertSame($original, $templates->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame(0, DB::table('v2_settings')->count());
    }

    private function migration(string $file): Migration
    {
        return require database_path("migrations/$file.php");
    }
}
