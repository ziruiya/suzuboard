<?php

namespace Tests\Feature\Traffic;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DB-10 (F-TP-23-01 / -08 / -15 / -23, F-TP-24-09): the setUp()
 * connection cleanup in these suites used to sit in an empty
 * catch (\Throwable) block, so a failed DB::purge()/disconnect()
 * was silently swallowed and later failures surfaced far from
 * their root cause. The prescription is that the catch must leave
 * a visible trace carrying the exception message.
 *
 * Behavior-level proof that purge() can fail is not obtainable
 * from inside these suites (purge runs before the application is
 * bootstrapped, so the failure mode cannot be staged through the
 * framework); per the F-TP-25-21 precedent in R2-P3-110 the fix is
 * a STDERR trace in the catch block. This test therefore pins the
 * source contract for each named file: the catch block guarding
 * DB::purge()/DB::disconnect() must be non-empty, must write to
 * STDERR, must include the caught exception's message, and must
 * identify the suite it belongs to. Reverting any file to the old
 * empty catch makes this test fail (verified by mutation).
 */
class Db10SetupCleanupVisibilityTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function cleanupFiles(): array
    {
        return [
            'F-TP-23-01 TrafficBatchInboxTest' => ['tests/Feature/Traffic/TrafficBatchInboxTest.php', 'TrafficBatchInboxTest'],
            'F-TP-23-08 TrafficBatchProtocolTest' => ['tests/Feature/Traffic/TrafficBatchProtocolTest.php', 'TrafficBatchProtocolTest'],
            'F-TP-23-15 TrafficConsistencyTest' => ['tests/Feature/Traffic/TrafficConsistencyTest.php', 'TrafficConsistencyTest'],
            'F-TP-23-23 TrafficP2FixTest' => ['tests/Feature/Traffic/TrafficP2FixTest.php', 'TrafficP2FixTest'],
            'F-TP-24-09 TrafficTopupTest' => ['tests/Feature/Traffic/TrafficTopupTest.php', 'TrafficTopupTest'],
        ];
    }

    #[DataProvider('cleanupFiles')]
    public function test_setup_purge_catch_leaves_visible_trace(string $relativePath, string $className): void
    {
        $path = dirname(__DIR__, 3) . '/' . $relativePath;
        $this->assertFileExists($path);
        $source = (string) file_get_contents($path);

        $purgePos = strpos($source, 'DB::purge()');
        $this->assertNotFalse($purgePos, $relativePath . ': DB::purge() not found');

        $catchPos = strpos($source, 'catch (\\Throwable $e)', $purgePos);
        $this->assertNotFalse($catchPos, $relativePath . ': no Throwable catch guarding purge');

        $openBrace = strpos($source, '{', $catchPos);
        $this->assertNotFalse($openBrace);
        $depth = 0;
        $closeBrace = null;
        $length = strlen($source);
        for ($i = $openBrace; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $closeBrace = $i;
                    break;
                }
            }
        }
        $this->assertNotNull($closeBrace, $relativePath . ': catch block not closed');
        $block = substr($source, $openBrace + 1, $closeBrace - $openBrace - 1);

        // Strip comments so a commented-out trace cannot fake compliance.
        $code = (string) preg_replace('#//[^\n]*#', '', $block);
        $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);
        $this->assertNotSame('', trim($code), $relativePath . ': catch block is empty (silent swallow)');
        $this->assertStringContainsString('fwrite(STDERR', $code, $relativePath . ': catch must write a visible STDERR trace');
        $this->assertStringContainsString('$e->getMessage()', $code, $relativePath . ': trace must carry the root-cause message');
        $this->assertStringContainsString($className . ' setUp cleanup failed', $code, $relativePath . ': trace must identify its suite');
    }
}
