<?php

namespace App\Services;

use App\Services\Archive\SafeZipExtractor;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Http\UploadedFile;
use Exception;

class ThemeService
{
    private const SYSTEM_THEME_DIR = 'theme/';
    private const USER_THEME_DIR = '/storage/theme/';
    private const CONFIG_FILE = 'config.json';
    private const SETTING_PREFIX = 'theme_';
    private const SYSTEM_THEMES = ['suzu'];

    public function __construct()
    {
        $this->registerThemeViewPaths();
    }

    /**
     * Register theme view paths
     */
    private function registerThemeViewPaths(): void
    {
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            View::addNamespace('theme', $systemPath);
        }

        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            View::prependNamespace('theme', $userPath);
        }
    }

    /**
     * Get theme view path
     */
    public function getThemeViewPath(string $theme): ?string
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }
        return $themePath . '/dashboard.blade.php';
    }

    /**
     * Get all available themes
     */
    public function getList(): array
    {
        $themes = [];

        // 获取系统主题
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            $themes = $this->getThemesFromPath($systemPath, false);
        }

        // 获取用户主题
        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            $themes = array_merge($themes, $this->getThemesFromPath($userPath, true));
        }

        return $themes;
    }

    /**
     * Get themes from specified path
     */
    private function getThemesFromPath(string $path, bool $canDelete): array
    {
        return collect(File::directories($path))
            ->mapWithKeys(function ($dir) use ($canDelete) {
                $name = basename($dir);
                if (
                    !File::exists($dir . '/' . self::CONFIG_FILE) ||
                    !File::exists($dir . '/dashboard.blade.php')
                ) {
                    return [];
                }
                // F-P-32-19: read the config from the directory that
                // was actually enumerated, not by name through
                // getThemePath() — a same-named system theme would
                // otherwise shadow the user theme's config in the list.
                $config = $this->readConfigFromDirectory($dir);
                if (!$config) {
                    return [];
                }

                $config['can_delete'] = $canDelete && $name !== admin_setting('current_theme');
                $config['is_system'] = !$canDelete;
                return [$name => $config];
            })->toArray();
    }

    /**
     * Upload new theme
     */
    public function upload(UploadedFile $file): bool
    {
        $extractor = app(SafeZipExtractor::class);
        $userThemePath = base_path(self::USER_THEME_DIR);

        return $extractor->stage($file->path(), $userThemePath, function (string $contents, array $paths) use ($extractor, $userThemePath) {
            $configFile = collect($paths)
                ->search(fn ($directory, $path) => !$directory && basename((string) $path) === self::CONFIG_FILE);
            if ($configFile === false) {
                throw new Exception('Theme config file not found');
            }

            $configFile = $contents . '/' . $configFile;
            $source = dirname($configFile);
            $config = json_decode(File::get($configFile), true);
            // F-P-32-16: a scalar JSON document is not a theme config;
            // indexing it with a string key would raise a TypeError
            // instead of the controlled 'Invalid theme name' outcome.
            if (!is_array($config)) {
                throw new Exception('Invalid theme config');
            }
            $name = $config['name'] ?? null;
            if (!is_string($name) || !preg_match('/\A[A-Za-z0-9_-]+\z/', $name)) {
                throw new Exception('Invalid theme name');
            }

            $systemPath = base_path(self::SYSTEM_THEME_DIR . $name);
            if (in_array($name, self::SYSTEM_THEMES, true) || is_link($systemPath) || file_exists($systemPath)) {
                throw new Exception('Cannot upload theme with same name as system theme');
            }

            if (!is_file($source . '/dashboard.blade.php')) {
                throw new Exception('Missing required theme file: dashboard.blade.php');
            }

            $newVersion = $config['version'] ?? '0.0.0';
            if (!is_string($newVersion)) {
                throw new Exception('Invalid theme version');
            }
            $defaults = $this->configDefaults($config);

            $target = $userThemePath . $name;
            if (is_link($target)) {
                throw new Exception('Invalid theme installation path');
            }
            $upgrade = file_exists($target);
            if ($upgrade) {
                $oldConfigFile = $target . '/' . self::CONFIG_FILE;
                if (!is_file($oldConfigFile) || is_link($oldConfigFile)) {
                    throw new Exception('Existing theme missing config file');
                }
                $oldConfig = json_decode(File::get($oldConfigFile), true);
                if (($oldConfig['name'] ?? null) !== $name) {
                    throw new Exception('Theme installation path belongs to another theme');
                }
                $oldVersion = $oldConfig['version'] ?? '0.0.0';
                if (!is_string($oldVersion) || version_compare($newVersion, $oldVersion, '<=')) {
                    throw new Exception('Theme exists and not a newer version');
                }
                $defaults = array_merge($defaults, admin_setting(self::SETTING_PREFIX . $name) ?? []);
            }

            return $extractor->publish($source, $target, $upgrade, $contents, function () use ($name, $defaults, $upgrade) {
                admin_setting([self::SETTING_PREFIX . $name => $defaults]);
                if ($upgrade) {
                    $this->cleanupThemeFiles($name);
                }
                return true;
            });
        });
    }

    /**
     * Switch theme
     */
    public function switch(string|null $theme): bool
    {
        if ($theme === null) {
            return true;
        }
        $this->assertValidThemeName($theme);

        $currentTheme = admin_setting('current_theme');

        try {
            $themePath = $this->getThemePath($theme);
            if (!$themePath) {
                throw new Exception('Theme not found');
            }

            if (!File::exists($this->getThemeViewPath($theme))) {
                throw new Exception('Theme view file not found');
            }

            if ($currentTheme && $currentTheme !== $theme) {
                $this->cleanupThemeFiles($currentTheme);
            }

            // F-P-32-18: clear the target's previous public copy first,
            // otherwise files deleted from the new theme version keep
            // being served from public/theme/<theme>.
            $targetPath = public_path('theme/' . $theme);
            if (File::exists($targetPath)) {
                File::deleteDirectory($targetPath);
            }
            if (!File::copyDirectory($themePath, $targetPath)) {
                throw new Exception('Failed to copy theme files');
            }

            admin_setting(['current_theme' => $theme]);
            return true;

        } catch (Exception $e) {
            Log::error('Theme switch failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * FIX-P11 (F-P-31-3): a theme identifier is a single directory name.
     * Anything containing separators or dot segments would let delete()
     * and cleanupThemeFiles() escape the theme directories and delete
     * arbitrary paths. F-P-32-13: the same guard now also gates switch()
     * and getThemePath() - previously switch() copied whatever directory
     * getThemePath() resolved (including paths outside the theme roots)
     * into the public web root and enabled it as the current theme.
     */
    private function assertValidThemeName(string $theme): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $theme)) {
            throw new Exception('Invalid theme name');
        }
    }

    /**
     * Delete theme
     */
    public function delete(string $theme): bool
    {
        $this->assertValidThemeName($theme);
        try {
            if (in_array($theme, self::SYSTEM_THEMES)) {
                throw new Exception('System theme cannot be deleted');
            }

            if ($theme === admin_setting('current_theme')) {
                throw new Exception('Current theme cannot be deleted');
            }

            $themePath = base_path(self::USER_THEME_DIR . $theme);
            if (!File::exists($themePath)) {
                throw new Exception('Theme not found');
            }

            $this->cleanupThemeFiles($theme);
            // F-P-32-17: only clear the stored setting once the
            // directory is actually gone; a failed delete must not
            // fork the setting from the filesystem state.
            if (!File::deleteDirectory($themePath)) {
                throw new Exception('Failed to delete theme directory');
            }
            admin_setting([self::SETTING_PREFIX . $theme => null]);
            return true;

        } catch (Exception $e) {
            Log::error('Theme deletion failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Check if theme exists
     */
    public function exists(string $theme): bool
    {
        return $this->getThemePath($theme) !== null;
    }

    /**
     * Get theme path
     */
    public function getThemePath(string $theme): ?string
    {
        // F-P-32-14 (extending the FIX-P11 name guard to every path
        // consumer): an unvalidated name, a symlinked theme directory,
        // or a directory whose real path escapes the theme roots must
        // never be resolved as a theme path — exists(), getConfig(),
        // updateConfig() and readConfigFile() all build on this.
        $this->assertValidThemeName($theme);

        foreach ([
            base_path(self::SYSTEM_THEME_DIR),
            base_path(self::USER_THEME_DIR),
        ] as $rootPath) {
            $candidate = $rootPath . $theme;
            if (is_link($candidate) || !File::exists($candidate)) {
                continue;
            }
            $realRoot = realpath($rootPath);
            $realCandidate = realpath($candidate);
            if ($realRoot === false || $realCandidate === false
                || !str_starts_with($realCandidate, rtrim($realRoot, '/') . '/')) {
                continue;
            }
            return $candidate;
        }

        return null;
    }

    /**
     * Get theme config
     */
    public function getConfig(string $theme): ?array
    {
        $config = $this->getStoredConfig($theme);
        if ($config !== null && array_key_exists('custom_html', $config)) {
            $config['custom_html'] = app(CustomHtmlSanitizer::class)->sanitize($config['custom_html']);
        }

        return $config;
    }

    private function getStoredConfig(string $theme): ?array
    {
        $config = admin_setting(self::SETTING_PREFIX . $theme);
        if ($config === null) {
            $this->initConfig($theme);
            $config = admin_setting(self::SETTING_PREFIX . $theme);
        }
        return $config;
    }

    /**
     * Update theme config
     */
    public function updateConfig(string $theme, array $config): bool
    {
        try {
            if (!$this->getThemePath($theme)) {
                throw new Exception('Theme not found');
            }

            $schema = $this->readConfigFile($theme);
            if (!$schema) {
                throw new Exception('Invalid theme config file');
            }

            $validFields = collect($schema['configs'] ?? [])->pluck('field_name')->toArray();
            $validConfig = collect($config)
                ->only($validFields)
                ->toArray();

            if (array_key_exists('custom_html', $validConfig)) {
                $validConfig['custom_html'] = app(CustomHtmlSanitizer::class)->sanitize($validConfig['custom_html']);
            }

            $currentConfig = $this->getStoredConfig($theme) ?? [];
            $newConfig = array_merge($currentConfig, $validConfig);

            admin_setting([self::SETTING_PREFIX . $theme => $newConfig]);
            return true;

        } catch (Exception $e) {
            Log::error('Config update failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Read theme config file
     */
    private function readConfigFile(string $theme): ?array
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }

        $file = $themePath . '/' . self::CONFIG_FILE;
        return File::exists($file) ? $this->decodeConfig(File::get($file)) : null;
    }

    private function readConfigFromDirectory(string $dir): ?array
    {
        $file = $dir . '/' . self::CONFIG_FILE;
        return File::exists($file) ? $this->decodeConfig(File::get($file)) : null;
    }

    /**
     * F-P-32-15: json_decode(..., true) can yield a scalar for a
     * scalar JSON document; the ?array return type would turn that
     * into a TypeError instead of the callers' "invalid config" path.
     */
    private function decodeConfig(string $contents): ?array
    {
        $decoded = json_decode($contents, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Clean up theme files including public directory
     */
    public function cleanupThemeFiles(string $theme): void
    {
        $this->assertValidThemeName($theme);
        try {
            $publicThemePath = public_path('theme/' . $theme);
            if (File::exists($publicThemePath)) {
                File::deleteDirectory($publicThemePath);
                Log::info('Cleaned up public theme files', ['theme' => $theme, 'path' => $publicThemePath]);
            }

            $cacheKey = "theme_{$theme}_assets";
            if (cache()->has($cacheKey)) {
                cache()->forget($cacheKey);
                Log::info('Cleaned up theme cache', ['theme' => $theme, 'cache_key' => $cacheKey]);
            }

        } catch (Exception $e) {
            Log::warning('Failed to cleanup theme files', [
                'theme' => $theme,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Force refresh current theme public files
     */
    public function refreshCurrentTheme(): bool
    {
        try {
            $currentTheme = admin_setting('current_theme');
            if (!$currentTheme) {
                return false;
            }

            $this->cleanupThemeFiles($currentTheme);

            $themePath = $this->getThemePath($currentTheme);
            if (!$themePath) {
                throw new Exception('Current theme path not found');
            }

            $targetPath = public_path('theme/' . $currentTheme);
            if (!File::copyDirectory($themePath, $targetPath)) {
                throw new Exception('Failed to copy theme files');
            }

            Log::info('Refreshed current theme files', ['theme' => $currentTheme]);
            return true;

        } catch (Exception $e) {
            Log::error('Failed to refresh current theme', [
                'theme' => $currentTheme,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    private function configDefaults(array $config): array
    {
        $fields = $config['configs'] ?? [];
        if (!is_array($fields)) {
            throw new Exception('Invalid theme configuration fields');
        }

        $defaults = [];
        foreach ($fields as $field) {
            if (!is_string($field['field_name'] ?? null) && !is_int($field['field_name'] ?? null)) {
                throw new Exception('Invalid theme configuration field name');
            }
            $defaults[$field['field_name']] = $field['default_value'] ?? '';
        }
        if (array_key_exists('custom_html', $defaults)) {
            $defaults['custom_html'] = app(CustomHtmlSanitizer::class)->sanitize($defaults['custom_html']);
        }

        return $defaults;
    }

    /**
     * Initialize theme config
     */
    private function initConfig(string $theme): void
    {
        $config = $this->readConfigFile($theme);
        if (!$config) {
            return;
        }

        admin_setting([self::SETTING_PREFIX . $theme => $this->configDefaults($config)]);
    }
}
