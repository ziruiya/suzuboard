<?php

namespace Tests\Unit\Services;

use App\Services\ThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-P11 (F-P-31-3): theme deletion must not accept path separators
 * or dot segments that escape the theme directories.
 */
class P11ThemeGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_delete_rejects_traversal_names(): void
    {
        $service = new ThemeService();
        foreach (['../secret', '..', 'a/b', 'a\\b', '', '.hidden'] as $name) {
            try {
                $service->delete($name);
                $this->fail("delete('{$name}') must be rejected");
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
        }
    }

    public function test_cleanup_rejects_traversal_names(): void
    {
        $service = new ThemeService();
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid theme name');
        $service->cleanupThemeFiles('../../etc');
    }

    public function test_delete_rejects_extended_traversal_variants(): void
    {
        // F-TP-26-20: bypass shapes beyond the basic list - absolute
        // paths, URL-encoded dots, mid-path traversal, trailing slash,
        // whitespace and NUL bytes must all hit the same guard.
        $service = new ThemeService();
        foreach (['/etc/passwd', '%2e%2e%2fetc', 'a/../b', 'theme/', 'a b', "bad\0name", '..\\..\\windows'] as $name) {
            try {
                $service->delete($name);
                $this->fail('delete() must reject ' . json_encode($name));
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
            try {
                $service->cleanupThemeFiles($name);
                $this->fail('cleanupThemeFiles() must reject ' . json_encode($name));
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
        }
    }

    public function test_rejected_traversal_never_touches_files_outside_the_theme_roots(): void
    {
        // F-TP-26-19: the guard must fire BEFORE any filesystem effect.
        // Sentinels sit exactly where '../<name>' would land from both
        // roots (storage/theme for delete(), public/theme for cleanup);
        // a guard that deletes first and throws later fails here.
        $service = new ThemeService();
        $deleteSentinel = base_path('storage/theme-guard-sentinel-111');
        $cleanupSentinel = public_path('theme-guard-sentinel-111');
        foreach ([$deleteSentinel, $cleanupSentinel] as $dir) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
            \Illuminate\Support\Facades\File::put($dir . '/keep.txt', 'keep');
        }

        try {
            try {
                $service->delete('../theme-guard-sentinel-111');
                $this->fail('delete() must reject the traversal name');
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }
            try {
                $service->cleanupThemeFiles('../theme-guard-sentinel-111');
                $this->fail('cleanupThemeFiles() must reject the traversal name');
            } catch (\Exception $e) {
                $this->assertSame('Invalid theme name', $e->getMessage());
            }

            $this->assertSame('keep', \Illuminate\Support\Facades\File::get($deleteSentinel . '/keep.txt'));
            $this->assertSame('keep', \Illuminate\Support\Facades\File::get($cleanupSentinel . '/keep.txt'));
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($deleteSentinel);
            \Illuminate\Support\Facades\File::deleteDirectory($cleanupSentinel);
        }
    }

    public function test_delete_of_missing_plain_name_still_reports_not_found(): void
    {
        $service = new ThemeService();
        try {
            $service->delete('no-such-theme-xyz');
            $this->fail('missing theme must throw');
        } catch (\Exception $e) {
            $this->assertSame('Theme not found', $e->getMessage());
        }
    }
}
