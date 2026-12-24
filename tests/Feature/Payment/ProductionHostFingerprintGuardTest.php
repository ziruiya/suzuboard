<?php

namespace Tests\Feature\Payment;

use Tests\TestCase;

/**
 * DA-05 guard: the production distribution name must not be written
 * into source or test comments (or anywhere else in the codebase).
 * The literal is assembled at runtime so this guard does not itself
 * reintroduce the fingerprint it scans for.
 */
class ProductionHostFingerprintGuardTest extends TestCase
{
    public function test_production_distribution_name_literal_is_absent_from_codebase(): void
    {
        $needle = 's1' . '.' . 'suzu' . '.' . 'party';
        $roots = ['app', 'config', 'database', 'routes', 'tests'];
        $offenders = [];

        foreach ($roots as $root) {
            $dir = base_path($root);
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                    $offenders[] = str_replace(base_path() . '/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders, 'Production distribution name literal found in: ' . implode(', ', $offenders));
    }
}
