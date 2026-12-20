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
