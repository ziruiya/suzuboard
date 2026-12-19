<?php

namespace Tests\Feature\Migrations;

use Tests\TestCase;

/**
 * Migration destructive-operation guard (batch J2, D-P1-23 prevention).
 *
 * D-P1-23: the 2025_01_05 server-unification migration copied five legacy
 * server tables into v2_server but silently dropped the excludes/ips
 * access-control columns, then dropped the legacy tables; down() could not
 * bring the data back either. The loss was silent and permanent.
 *
 * This static guard scans every file in database/migrations and fails when
 * a destructive statement has no explicit exemption note. A statement is
 * destructive when it is one of:
 *   - Schema::drop(...) / Schema::dropIfExists(...)
 *   - ->dropColumn(...) / ->dropConstrainedForeignId(...)
 *   - ->truncate() / TRUNCATE TABLE
 *   - DB::statement(...) / DB::unprepared(...) whose SQL contains DROP,
 *     TRUNCATE or DELETE FROM
 *
 * Index-only operations (dropUnique/dropIndex/dropForeign) are deliberately
 * out of scope: they destroy no row data. Their rollback risk (rebuilding a
 * narrow unique key over duplicate data) is covered by the migration author
 * checklist in database/migrations/README.md instead.
 *
 * Exemption: put a comment line containing "migration-guard: exempt -"
 * followed by the reason and an approval reference within the 3 lines
 * directly above the destructive statement. Stock exemptions registered by
 * batch J2 carry "approval: PENDING-OWNER" and are listed in the J2 review
 * package; a new migration must carry a real approval reference instead.
 */
class MigrationDestructiveGuardTest extends TestCase
{
    private const EXEMPTION_MARKER = "migration-guard: exempt";

    public function test_every_migration_file_is_scanned(): void
    {
        $files = glob(database_path("migrations/*.php"));
        $this->assertNotEmpty($files, "no migration files found - guard would be vacuous");
        $this->assertGreaterThanOrEqual(100, count($files));
    }

    public function test_no_unexempted_destructive_statement_in_any_migration(): void
    {
        $violations = [];
        foreach (glob(database_path("migrations/*.php")) as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            foreach (self::findDestructiveLines($lines) as $lineNo) {
                if (!self::hasExemptionAbove($lines, $lineNo)) {
                    $violations[] = basename($file) . ":" . $lineNo . ": " . trim($lines[$lineNo - 1]);
                }
            }
        }
        $this->assertSame([], $violations, "Destructive migration statements without a migration-guard exemption note:\n" . implode("\n", $violations));
    }

    public function test_detector_flags_unannotated_drop(): void
    {
        $lines = explode("\n", "Schema::dropIfExists(\x27v2_server\x27);");
        $this->assertSame([1], self::findDestructiveLines($lines));
        $this->assertFalse(self::hasExemptionAbove($lines, 1));
    }

    public function test_detector_accepts_annotated_drop(): void
    {
        $code = "// migration-guard: exempt - down() rollback drops the table created by up() | approval: TEST\n"
            . "Schema::dropIfExists(\x27v2_server\x27);";
        $lines = explode("\n", $code);
        $this->assertSame([2], self::findDestructiveLines($lines));
        $this->assertTrue(self::hasExemptionAbove($lines, 2));
    }

    public function test_detector_flags_raw_destructive_statement_and_drop_column(): void
    {
        $lines = explode("\n", "DB::statement(\x27DROP TABLE legacy_backup\x27);\n\$table->dropColumn(\x27ips\x27);");
        $this->assertSame([1, 2], self::findDestructiveLines($lines));
    }

    public function test_detector_ignores_index_only_operations_and_comments(): void
    {
        $code = "// Schema::dropIfExists(\x27mentioned_in_a_comment\x27);\n"
            . "\$table->dropUnique(\x27some_unique\x27);\n"
            . "\$table->dropIndex(\x27some_index\x27);";
        $this->assertSame([], self::findDestructiveLines(explode("\n", $code)));
    }

    /**
     * @param  string[] $lines
     * @return int[] 1-based line numbers of destructive statements
     */
    public static function findDestructiveLines(array $lines): array
    {
        $hits = [];
        $count = count($lines);
        foreach ($lines as $i => $line) {
            $lineNo = $i + 1;
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, "//") || str_starts_with($trimmed, "*") || str_starts_with($trimmed, "/*")) {
                continue;
            }
            if (preg_match("/Schema::drop(IfExists)?\s*\(/", $line)
                || preg_match("/->dropColumn\s*\(|->dropConstrainedForeignId\s*\(/", $line)
                || preg_match("/->truncate\s*\(|TRUNCATE\s+TABLE/i", $line)) {
                $hits[] = $lineNo;
                continue;
            }
            if (preg_match("/DB::(statement|unprepared)\s*\(/", $line)) {
                $buffer = $line;
                for ($j = $i + 1; $j < $count && strpos($buffer, ";") === false && $j <= $i + 15; $j++) {
                    $buffer .= "\n" . $lines[$j];
                }
                if (preg_match("/\bDROP\b|\bTRUNCATE\b|DELETE\s+FROM/i", $buffer)) {
                    $hits[] = $lineNo;
                }
            }
        }
        return $hits;
    }

    /** @param string[] $lines */
    public static function hasExemptionAbove(array $lines, int $lineNo): bool
    {
        for ($k = $lineNo - 2; $k >= max(0, $lineNo - 4); $k--) {
            if (str_contains($lines[$k], self::EXEMPTION_MARKER)) {
                return true;
            }
        }
        return false;
    }
}
