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
 *   - Schema::drop(...) / Schema::dropIfExists(...) / Schema::dropColumns(...)
 *   - ->dropColumn(...) / ->dropColumns(...) / ->dropConstrainedForeignId(...)
 *   - DB::delete('DELETE FROM ...') raw facade deletes
 *   - ->forceDelete() / ->Delete() (case variants) and Model::destroy(...)
 *   - ->truncate() / TRUNCATE TABLE
 *   - DB::statement(...) / DB::unprepared(...) whose SQL contains DROP,
 *     TRUNCATE or DELETE FROM
 *   - ->delete() on a query builder chain (added by FIX-P9, 2026-12-20:
 *     the 2026_11_27_000002 receipt-hash migration deletes runtime rows
 *     from a table it did not create in its down(), and the original
 *     detector could not see query-builder deletes at all)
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
 *
 * Legacy registry (FIX-P9): executed migration files are never rewritten,
 * so the three frozen files that already contain a query-builder
 * ->delete() cannot receive an in-file exemption note. Their exact lines
 * are registered in LEGACY_ROW_DELETE_LINES below with the verdict of
 * database/migrations/ROLLBACK-RISK-ASSESSMENT-P9.md. The registry is
 * keyed by file name AND line number AND exact line content: any drift
 * in a registered line, and any ->delete() anywhere else without an
 * in-file exemption, fails this test.
 */
class MigrationDestructiveGuardTest extends TestCase
{
    private const EXEMPTION_MARKER = "migration-guard: exempt -";

    /**
     * Frozen stock ->delete() lines, registered by FIX-P9.
     * Format: basename => [line number => exact trimmed line content].
     * Verdicts: ROLLBACK-RISK-ASSESSMENT-P9.md sections T1 / N1 / N2.
     */
    private const LEGACY_ROW_DELETE_LINES = [
        // T1 (true risk): down() deletes runtime rows from a table this
        // migration did not create. Registered as-is; operational ban on
        // unexported rollback is in the assessment.
        "2026_11_27_000002_add_receipt_hash_to_suzu_traffic_batches.php" => [
            18 => "DB::table('suzu_traffic_batches')->where('processor', 'batch_receipt')->delete();",
        ],
        // N1 (not a true risk): down() deletes only rows whose codes this
        // migration introduced, after reference checks that throw.
        "2026_11_24_000003_enterprise_model_a_sku_catalog.php" => [
            122 => "DB::table('suzu_enterprise_inventory_config')->whereIn('purpose_id', \$ids)->delete();",
            123 => "DB::table('suzu_enterprise_purpose')->whereIn('id', \$ids)->delete();",
        ],
        // N2 (not a true risk): up() seed step deletes source rows only
        // after copying them into the new table; down() writes them back
        // with verification before dropping its own table.
        "2025_07_27_000001_create_v2_subscribe_templates_table.php" => [
            133 => "->delete();",
        ],
    ];

    /**
     * Every .php file under database/migrations, recursively (F-TP-11-04):
     * a migration moved into a subdirectory must stay inside the scan.
     *
     * @return string[]
     */
    public static function migrationFiles(?string $base = null): array
    {
        $base ??= database_path("migrations");
        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($items as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), ".php")) {
                $files[] = $item->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    public function test_every_migration_file_is_scanned(): void
    {
        $files = self::migrationFiles();
        $this->assertNotEmpty($files, "no migration files found - guard would be vacuous");
        // Every top-level file the old non-recursive glob saw is still scanned.
        foreach (glob(database_path("migrations/*.php")) ?: [] as $topLevel) {
            $this->assertContains($topLevel, $files, "top-level migration missing from recursive scan: " . basename($topLevel));
        }
        // No fixed total threshold: the count follows the tree, so a legal
        // add/remove of a migration cannot turn this assertion red.
        $this->assertGreaterThanOrEqual(count(glob(database_path("migrations/*.php")) ?: []), count($files));
    }

    public function test_migration_scan_recurses_into_subdirectories(): void
    {
        $base = sys_get_temp_dir() . "/migration-guard-scan-" . bin2hex(random_bytes(6));
        mkdir($base . "/sub/deep", 0777, true);
        try {
            file_put_contents($base . "/a.php", "<?php // a");
            file_put_contents($base . "/sub/b.php", "<?php // b");
            file_put_contents($base . "/sub/deep/c.php", "<?php // c");
            file_put_contents($base . "/sub/ignored.txt", "not a migration");
            $found = array_map(
                fn (string $path) => str_replace($base . "/", "", $path),
                self::migrationFiles($base)
            );
            $this->assertSame(["a.php", "sub/b.php", "sub/deep/c.php"], $found);
        } finally {
            @unlink($base . "/a.php");
            @unlink($base . "/sub/b.php");
            @unlink($base . "/sub/deep/c.php");
            @unlink($base . "/sub/ignored.txt");
            @rmdir($base . "/sub/deep");
            @rmdir($base . "/sub");
            @rmdir($base);
        }
    }

    public function test_no_unexempted_destructive_statement_in_any_migration(): void
    {
        $violations = [];
        foreach (self::migrationFiles() as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            foreach (self::findDestructiveLines($lines) as $lineNo) {
                if (self::isRegisteredLegacyRowDelete(basename($file), $lineNo, $lines[$lineNo - 1])) {
                    continue;
                }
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
            if (preg_match("/Schema::drop(IfExists|Columns)?\s*\(/", $line)
                || preg_match("/->dropColumns?\s*\(|->dropConstrainedForeignId\s*\(/", $line)
                || preg_match("/->delete\s*\(/i", $line)
                || preg_match("/->forceDelete\s*\(/", $line)
                || preg_match("/::destroy\s*\(/", $line)
                || preg_match("/->truncate\s*\(|TRUNCATE\s+TABLE/i", $line)) {
                $hits[] = $lineNo;
                continue;
            }
            if (preg_match("/DB::(statement|unprepared|delete)\s*\(/", $line)) {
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

    public function test_detector_flags_multiline_statement_with_keyword_on_later_line(): void
    {
        // F-TP-11-03: the DB::statement buffer scan must see a destructive
        // keyword that only appears on a continuation line.
        $code = "DB::statement(\n"
            . "    'DELETE FROM legacy_backup\n"
            . "     WHERE created_at < 100');";
        $this->assertSame([1], self::findDestructiveLines(explode("\n", $code)));

        $code = "DB::unprepared(\n"
            . "    'DROP TABLE\n"
            . "     legacy_backup');";
        $this->assertSame([1], self::findDestructiveLines(explode("\n", $code)));
    }

    public function test_detector_ignores_multiline_benign_statement(): void
    {
        $code = "DB::statement(\n"
            . "    'SELECT * FROM v2_plan\n"
            . "     WHERE id = 1');";
        $this->assertSame([], self::findDestructiveLines(explode("\n", $code)));
    }

    public function test_detector_multiline_buffer_window_boundary(): void
    {
        // The buffer appends at most 15 lines past the DB::statement line:
        // a keyword on the 15th following line is still seen, one on the
        // 16th is outside the window (documented detector limit).
        $inside = ["DB::statement("];
        for ($k = 0; $k < 14; $k++) {
            $inside[] = "    'SELECT 1";
        }
        $inside[] = "     DROP TABLE legacy_backup');";
        $this->assertSame([1], self::findDestructiveLines($inside));

        $outside = ["DB::statement("];
        for ($k = 0; $k < 15; $k++) {
            $outside[] = "    'SELECT 1";
        }
        $outside[] = "     DROP TABLE legacy_backup');";
        $this->assertSame([], self::findDestructiveLines($outside));
    }

    public function test_detector_flags_unannotated_query_builder_delete(): void
    {
        $lines = explode("\n", "DB::table('suzu_traffic_batches')->where('processor', 'batch_receipt')->delete();");
        $this->assertSame([1], self::findDestructiveLines($lines));
        $this->assertFalse(self::hasExemptionAbove($lines, 1));
        $this->assertFalse(self::isRegisteredLegacyRowDelete("some_new_migration.php", 1, $lines[0]));
    }

    public function test_detector_accepts_annotated_query_builder_delete(): void
    {
        $code = "// migration-guard: exempt - down() deletes only rows inserted by this migration's up(), after reference checks | approval: TEST\n"
            . "DB::table('example_table')->whereIn('id', \$ids)->delete();";
        $lines = explode("\n", $code);
        $this->assertSame([2], self::findDestructiveLines($lines));
        $this->assertTrue(self::hasExemptionAbove($lines, 2));
    }

    public function test_legacy_row_delete_registry_matches_frozen_lines_only(): void
    {
        $file = "2026_11_27_000002_add_receipt_hash_to_suzu_traffic_batches.php";
        $registered = "DB::table('suzu_traffic_batches')->where('processor', 'batch_receipt')->delete();";
        $this->assertTrue(self::isRegisteredLegacyRowDelete($file, 18, $registered));
        // Same line at a different position, or with drifted content, is not registered.
        $this->assertFalse(self::isRegisteredLegacyRowDelete($file, 19, $registered));
        $this->assertFalse(self::isRegisteredLegacyRowDelete($file, 18, "DB::table('suzu_traffic_batches')->delete();"));
        $this->assertFalse(self::isRegisteredLegacyRowDelete("2027_01_01_000000_new_migration.php", 18, $registered));
    }

    public function test_detector_flags_plural_drop_columns_raw_delete_force_delete_and_destroy(): void
    {
        $code = "Schema::dropColumns('v2_server', ['ips']);\n"
            . "\$table->dropColumns(['ips', 'excludes']);\n"
            . "DB::delete('DELETE FROM v2_server WHERE id = 1');\n"
            . "\$order->forceDelete();\n"
            . "User::destroy([1, 2]);\n"
            . "\$model->Delete();";
        $this->assertSame([1, 2, 3, 4, 5, 6], self::findDestructiveLines(explode("\n", $code)));
    }

    public function test_exemption_requires_dash_reason_approval_and_comment_line(): void
    {
        $drop = "Schema::dropIfExists('v2_server');";
        // Marker without the " -" separator.
        $lines = explode("\n", "// migration-guard: exempt reason | approval: TEST\n" . $drop);
        $this->assertFalse(self::hasExemptionAbove($lines, 2));
        // Marker + reason but no approval reference.
        $lines = explode("\n", "// migration-guard: exempt - down() drops its own table\n" . $drop);
        $this->assertFalse(self::hasExemptionAbove($lines, 2));
        // Marker with empty approval reference.
        $lines = explode("\n", "// migration-guard: exempt - down() drops its own table | approval: \n" . $drop);
        $this->assertFalse(self::hasExemptionAbove($lines, 2));
        // Full marker embedded in a code/string line, not a comment.
        $lines = explode("\n", "\$note = 'migration-guard: exempt - fake | approval: TEST';\n" . $drop);
        $this->assertFalse(self::hasExemptionAbove($lines, 2));
        // Full contract on a comment line passes.
        $lines = explode("\n", "// migration-guard: exempt - down() drops its own table | approval: TEST\n" . $drop);
        $this->assertTrue(self::hasExemptionAbove($lines, 2));
    }

    public static function isRegisteredLegacyRowDelete(string $basename, int $lineNo, string $line): bool
    {
        $expected = self::LEGACY_ROW_DELETE_LINES[$basename][$lineNo] ?? null;

        return $expected !== null && trim($line) === $expected;
    }

    /** @param string[] $lines */
    public static function hasExemptionAbove(array $lines, int $lineNo): bool
    {
        for ($k = $lineNo - 2; $k >= max(0, $lineNo - 4); $k--) {
            $trimmed = ltrim($lines[$k]);
            // The exemption must live on a comment line: a marker embedded
            // in code or in a string literal is not a governance note.
            if (!str_starts_with($trimmed, "//") && !str_starts_with($trimmed, "*") && !str_starts_with($trimmed, "/*")) {
                continue;
            }
            $pos = strpos($lines[$k], self::EXEMPTION_MARKER);
            if ($pos === false) {
                continue;
            }
            // Header contract: "migration-guard: exempt - <reason> |
            // approval: <reference>". Marker alone, a missing reason or a
            // missing approval reference does not exempt anything.
            $rest = substr($lines[$k], $pos + strlen(self::EXEMPTION_MARKER));
            if (preg_match('/^\s*\S.*\|\s*approval:\s*\S/', $rest)) {
                return true;
            }
        }
        return false;
    }
}
