<?php

namespace Tests\Feature\Machine;

use App\Services\Cert\CentralCertIssuer;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-055 R-1 strengthening for F-P-17-14 (review §4): the
 * pre-existing R2P2055P17Test case only asserts the account key's
 * FINAL permissions (0600), which the baseline also reaches via its
 * post-write @chmod — it cannot discriminate the fix.
 *
 * This case discriminates the write mechanism itself: the fixed
 * implementation writes the key bytes to a same-directory temp file
 * (0600 before the bytes land) and rename()s it atomically into
 * place, while the baseline file_put_contents() writes straight to
 * the destination path. Pointing the destination at a BROKEN
 * symlink (target does not exist yet, so the loader's is_file()
 * check does not short-circuit) makes the difference observable:
 * a direct write follows the symlink and creates the target file
 * holding the key; an atomic rename replaces the symlink itself
 * and the target is never created. The baseline therefore FAILS
 * this test (verified by the rework), the fix passes.
 */
class R2P2055F14KeyWriteTest extends TestCase
{
    public function test_account_key_is_written_via_atomic_rename_not_through_the_destination_path(): void
    {
        $base = sys_get_temp_dir() . '/p17-f14-' . Str::random(8);
        mkdir($base, 0700, true);
        $dir = $base . '/keys';
        mkdir($dir, 0700, true);

        // Broken symlink: the target does not exist. If the key
        // bytes are written through the destination path, the write
        // follows the symlink and creates the target holding the key.
        $target = $base . '/elsewhere.txt';
        $path = $dir . '/acme-account.pem';
        symlink($target, $path);
        $this->assertFalse(file_exists($target));

        try {
            $m = new \ReflectionMethod(CentralCertIssuer::class, 'loadOrCreateAccountKey');
            $m->setAccessible(true);
            $pem = $m->invoke(null, $path);

            $this->assertStringContainsString('PRIVATE KEY', $pem);
            // The rename replaced the symlink with a real file...
            $this->assertFalse(is_link($path), 'F-P-17-14: the key must land via rename, replacing the destination entry itself');
            $this->assertSame($pem, file_get_contents($path));
            clearstatcache(true, $path);
            $this->assertSame(0600, fileperms($path) & 0777);
            // ...and nothing was ever written through the symlink.
            $this->assertFalse(file_exists($target), 'F-P-17-14: key bytes must not be written through the destination path (baseline direct write creates the symlink target holding the key)');
        } finally {
            @unlink($path);
            @unlink($target);
            @rmdir($dir);
            @rmdir($base);
        }
    }
}
