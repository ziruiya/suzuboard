<?php

namespace Tests\Feature\Audit;

use App\Models\Plugin;
use App\Services\Plugin\PluginManager;
use App\Services\ThemeService;
use App\Support\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class PanelAArchiveUploadTest extends TestCase
{
    private string $sandbox;
    private string $originalBasePath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach ([
            '2025_01_18_140511_create_plugins_table.php',
            '2025_07_26_000001_add_type_to_plugins_table.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        $this->sandbox = storage_path('framework/testing/panel-a-' . bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($this->sandbox);
        $this->originalBasePath = $this->app->basePath();
        $this->app->setBasePath($this->sandbox);
        $this->app->instance(PluginManager::class, new PluginManager());
    }

    protected function tearDown(): void
    {
        // F-TP-01-16: restore the application root before deleting the
        // sandbox; otherwise the framework's own teardown would keep
        // resolving paths under a directory that no longer exists.
        if (isset($this->originalBasePath)) {
            $this->app->setBasePath($this->originalBasePath);
        }
        if (isset($this->sandbox)) {
            File::deleteDirectory($this->sandbox);
        }
        parent::tearDown();
    }

    public function test_normal_plugin_upload_and_install(): void
    {
        $manager = app(PluginManager::class);
        $archive = $this->package('plugin');
        config(['plugin_trust.pinned_digests' => ['panel_a_example' => hash_file('sha256', $archive->path())]]);
        $this->assertTrue($manager->upload($archive));
        $this->assertFileExists($this->sandbox . '/plugins/PanelAExample/Plugin.php');
        $this->assertTrue($manager->install('panel_a_example'));
        $this->assertSame('2.0.0', Plugin::where('code', 'panel_a_example')->firstOrFail()->version);
        $this->assertSame([], File::glob($this->sandbox . '/plugins/.upload-*'));
    }

    public function test_plugin_upload_without_pinned_digest_is_refused(): void
    {
        $manager = app(PluginManager::class);
        try {
            $manager->upload($this->package('plugin'));
            $this->fail('Upload should have failed');
        } catch (\Exception $exception) {
            $this->assertSame('插件包未通过信任校验：摘要未登记或与登记摘要不匹配', $exception->getMessage());
        }
        $this->assertFileDoesNotExist($this->sandbox . '/plugins/PanelAExample/Plugin.php');
    }

    public function test_plugin_upload_with_wrong_pinned_digest_is_refused(): void
    {
        $manager = app(PluginManager::class);
        $archive = $this->package('plugin');
        config(['plugin_trust.pinned_digests' => ['panel_a_example' => str_repeat('0', 64)]]);
        try {
            $manager->upload($archive);
            $this->fail('Upload should have failed');
        } catch (\Exception $exception) {
            $this->assertSame('插件包未通过信任校验：摘要未登记或与登记摘要不匹配', $exception->getMessage());
        }
        $this->assertFileDoesNotExist($this->sandbox . '/plugins/PanelAExample/Plugin.php');
    }

    public function test_normal_theme_upload_and_upgrade_preserve_settings(): void
    {
        $this->mock(Setting::class, function ($settings) {
            $settings->shouldReceive('save')->once()->with(['theme_panel_a_example' => ['color' => 'blue']]);
            $settings->shouldReceive('get')->with('theme_panel_a_example')->andReturn(['color' => 'green']);
            $settings->shouldReceive('save')->once()->with(['theme_panel_a_example' => ['color' => 'green']]);
        });

        $theme = app(ThemeService::class);
        $this->assertTrue($theme->upload($this->package('theme', '1.0.0')));
        $this->assertSame('1.0.0', File::get($theme->getThemeViewPath('panel_a_example')));
        $this->assertTrue($theme->upload($this->package('theme')));
        $this->assertSame('2.0.0', File::get($theme->getThemeViewPath('panel_a_example')));
        $this->assertSame([], File::glob($this->sandbox . '/storage/theme/.upload-*'));
    }

    #[DataProvider('unsafeEntries')]
    public function test_unsafe_archive_metadata_rejects_entire_package(
        string $kind,
        ?string $name,
        ?int $type,
        ?int $size,
        string $reason,
    ): void {
        $file = $this->package($kind);
        $target = $this->existingInstall($kind);

        // Keep the fixture archive inert. Override the metadata returned by the ZIP reader
        // for its final entry and exercise the real upload, staging and extraction paths.
        $this->app->instance(ZipArchive::class, new class ($name, $type, $size) extends ZipArchive {
            public function __construct(
                private ?string $testName,
                private ?int $testType,
                private ?int $testSize,
            ) {
            }

            public function statIndex(int $index, int $flags = 0): array|false
            {
                $stat = parent::statIndex($index, $flags);
                if ($index === $this->numFiles - 1) {
                    $stat['name'] = $this->testName ?? $stat['name'];
                    $stat['size'] = $this->testSize ?? $stat['size'];
                }
                return $stat;
            }

            public function getExternalAttributesIndex(int $index, &$opsys, &$attr, int $flags = 0): bool
            {
                $result = parent::getExternalAttributesIndex($index, $opsys, $attr, $flags);
                if ($index === $this->numFiles - 1 && $this->testType !== null) {
                    $opsys = ZipArchive::OPSYS_UNIX;
                    $attr = $this->testType << 16;
                }
                return $result;
            }
        });

        $this->assertRejected($kind, $file, $target, $reason);
    }

    public static function unsafeEntries(): iterable
    {
        foreach (['plugin', 'theme'] as $kind) {
            yield "$kind traversal" => [$kind, 'package\\..\\outside.txt', null, null, 'Invalid ZIP entry path'];
            yield "$kind traversal forward slash" => [$kind, 'package/../outside.txt', null, null, 'Invalid ZIP entry path'];
            yield "$kind traversal forward slash root" => [$kind, '../outside.txt', null, null, 'Invalid ZIP entry path'];
            yield "$kind absolute path" => [$kind, '/outside.txt', null, null, 'Invalid ZIP entry path'];
            yield "$kind absolute windows path" => [$kind, 'C:/outside.txt', null, null, 'Invalid ZIP entry path'];
            yield "$kind symlink" => [$kind, null, 0120000, null, 'Unsupported ZIP entry type'];
            yield "$kind duplicate" => [$kind, 'package\\.\\config.json', null, null, 'Conflicting ZIP entry paths'];
            yield "$kind conflict" => [$kind, 'package/config.json/child', null, null, 'Conflicting ZIP entry paths'];
            yield "$kind oversize" => [$kind, null, null, 33 * 1024 * 1024, 'ZIP entry size exceeds package limits'];
        }
    }

    #[DataProvider('invalidPackageIds')]
    public function test_invalid_package_identifier_is_rejected(string $kind, string $id, string $reason): void
    {
        $this->assertRejected($kind, $this->package($kind, id: $id), $this->existingInstall($kind), $reason);
    }

    public static function invalidPackageIds(): iterable
    {
        yield 'plugin' => ['plugin', 'invalid name', '插件配置文件格式错误'];
        yield 'theme' => ['theme', 'invalid name', 'Invalid theme name'];
    }

    public function test_real_symlink_entry_is_rejected_by_upload(): void
    {
        // F-TP-01-15: unlike the metadata-faked dataset above, this archive
        // carries a genuine symlink entry (unix file-type bits in the
        // external attributes, as a real archiver writes them) and goes
        // through the unmocked ZipArchive reader.
        $target = $this->existingInstall('plugin');
        $path = $this->sandbox . '/real-symlink.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('package/config.json', json_encode($this->packageConfig('plugin', '2.0.0', 'panel_a_example')));
        $zip->addFromString('package/Plugin.php', '<?php // fixture');
        $zip->addFromString('package/link.txt', '/etc/passwd');
        $this->assertTrue($zip->setExternalAttributesName('package/link.txt', ZipArchive::OPSYS_UNIX, (0120000 | 0777) << 16));
        $this->assertTrue($zip->close());

        $this->assertRejected('plugin', new UploadedFile($path, 'package.zip', test: true), $target, 'Unsupported ZIP entry type');
    }

    public function test_real_forward_slash_traversal_entry_is_rejected_by_upload(): void
    {
        // F-TP-01-15: a real '../' entry stored in the archive (not a faked
        // statIndex name) must be refused by the genuine extraction path.
        $target = $this->existingInstall('plugin');
        $path = $this->sandbox . '/real-traversal.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('package/config.json', json_encode($this->packageConfig('plugin', '2.0.0', 'panel_a_example')));
        $zip->addFromString('package/Plugin.php', '<?php // fixture');
        $zip->addFromString('package/../../outside.txt', 'escaped');
        $this->assertTrue($zip->close());

        $this->assertRejected('plugin', new UploadedFile($path, 'package.zip', test: true), $target, 'Invalid ZIP entry path');
        $this->assertFileDoesNotExist($this->sandbox . '/outside.txt');
    }

    public function test_plugin_cannot_upgrade_another_code_with_the_same_directory_name(): void
    {
        $file = $this->package('plugin', id: 'panel-a-example');
        $this->assertRejected('plugin', $file, $this->existingInstall('plugin'), '插件安装路径已由其他插件使用');
    }

    public function test_failed_theme_upgrade_restores_previous_install(): void
    {
        $this->mock(Setting::class, function ($settings) {
            $settings->shouldReceive('get')->with('theme_panel_a_example')->andReturn([]);
            $settings->shouldReceive('save')->once()->andThrow(new RuntimeException('Settings unavailable'));
        });

        $this->assertRejected('theme', $this->package('theme'), $this->existingInstall('theme'), 'Settings unavailable');
    }

    private function assertRejected(string $kind, UploadedFile $file, string $target, string $reason): void
    {
        $config = File::get($target . '/config.json');
        try {
            ($kind === 'plugin' ? app(PluginManager::class) : app(ThemeService::class))->upload($file);
            $this->fail('Upload should have failed');
        } catch (\Exception $exception) {
            $this->assertSame($reason, $exception->getMessage());
        }
        $this->assertSame('original', File::get($target . '/marker.txt'));
        $this->assertSame($config, File::get($target . '/config.json'));
        $this->assertSame([], File::glob(dirname($target) . '/.upload-*'));
    }

    private function existingInstall(string $kind): string
    {
        $target = $this->sandbox . ($kind === 'plugin' ? '/plugins/PanelAExample' : '/storage/theme/panel_a_example');
        File::ensureDirectoryExists($target);
        File::put($target . '/config.json', json_encode($this->packageConfig($kind, '1.0.0', 'panel_a_example')));
        File::put($target . '/marker.txt', 'original');
        return $target;
    }

    private function package(string $kind, string $version = '2.0.0', string $id = 'panel_a_example'): UploadedFile
    {
        $path = $this->sandbox . '/' . $kind . '-' . $version . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('package/config.json', json_encode($this->packageConfig($kind, $version, $id)));
        if ($kind === 'plugin') {
            $zip->addFromString('package/Plugin.php', <<<'PLUGIN'
                <?php
                namespace Plugin\PanelAExample;
                class Plugin extends \App\Services\Plugin\AbstractPlugin {}
                PLUGIN);
        } else {
            $zip->addFromString('package/dashboard.blade.php', $version);
        }
        $zip->addFromString('package/asset.txt', 'asset');
        $this->assertTrue($zip->close());
        return new UploadedFile($path, 'package.zip', test: true);
    }

    private function packageConfig(string $kind, string $version, string $id): array
    {
        return $kind === 'plugin'
            ? ['code' => $id, 'name' => 'Example', 'version' => $version, 'description' => 'Test', 'author' => 'Test']
            : ['name' => $id, 'version' => $version, 'configs' => [['field_name' => 'color', 'default_value' => 'blue']]];
    }
}
