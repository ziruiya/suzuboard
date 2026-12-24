<?php

namespace Tests\Feature\Shard;

use Tests\TestCase;

/**
 * Shard static guard (design §3.4 / INV-01): v2_user.shard_id /
 * shard_kind may only be WRITTEN from two places in app/:
 *
 *   - App\Services\Shard\ShardAttributionService (the unique
 *     attribution entry; writeAttribution)
 *   - App\Console\Commands\ShardBackfill::applyUsers (the B1
 *     one-time backfill, the INV-10 controlled exception, already
 *     registered in the B1 chief review)
 *   - App\Services\Shard\ShardBackfillClassifier is whitelisted as
 *     part of the same B1 exception: it is a PURE classifier that
 *     only RETURNS classification arrays for applyUsers to consume;
 *     it contains no DB access at all (verifiable by grep: no DB::,
 *     no save/update calls in the file).
 *
 * Any other production-code write of either field fails this test.
 * Read-only references (comparisons, filters, docblocks, casts)
 * are not writes and are not matched.
 *
 * B3 addition: App\Console\Commands\ShardCompare (the C16
 * three-way comparison tool) is exempt from the ARRAY-PAYLOAD rule
 * only: its 'shard_id' => / 'shard_kind' => keys are JSON field
 * names in the frozen baseline file it writes, not DB write
 * payloads. All other write rules (property assignment, update/
 * fill payloads, direct SQL) still apply to it, and
 * test_shard_compare_tool_never_writes_user_shard_fields pins the
 * property that the tool contains no user-row write call at all.
 *
 * B4 addition: the shard admin surface files (ADMIN_FIELD_FILES)
 * are exempt from the property-assignment and array-payload rules
 * ONLY: they legitimately write v2_server.shard_id /
 * v2_server_machine.shard_id (design §8.1 assignment operations)
 * and emit 'shard_id' => keys in API response payloads — neither
 * is a user-attribution write. The query-builder-update and
 * direct-SQL rules still apply to them, and
 * test_shard_admin_files_never_write_user_attribution pins the
 * property that they contain no user-attribution write of any
 * shape (no shard_kind write, no v2_user table access, no audit
 * row creation): user attribution stays behind
 * ShardAttributionService alone.
 *
 * R2-P2-094 (F-TP-20-27/28/29): the scanner no longer works line
 * by line. It scans each file's full content and, in addition to
 * the original single-line shapes, detects:
 *   - write-call payloads split across lines (->update([ ... ])
 *     whose argument spans multiple lines),
 *   - payloads assembled in a variable first ($data = ['shard_id'
 *     => ...]; ... ->update($data)) and subscript assembly
 *     ($data['shard_id'] = ...),
 *   - dynamically concatenated field keys ('shard' . '_id',
 *     'shard_' . 'id'),
 *   - raw SQL split across lines / string concatenation (the
 *     UPDATE/INSERT and the shard column may sit in different
 *     fragments of the same statement).
 * The admin-surface pin additionally covers shard_id single-field
 * writes on user receivers ($user->shard_id = ..., $user->update(
 * [... 'shard_id' ...]), User::...->update(... shard_id ...)).
 * A positive-control test feeds known write samples through the
 * scanner and asserts the scanned-file count is non-trivial, so a
 * silently empty scan can no longer fake a green guard.
 */
class ShardStaticGuardTest extends TestCase
{
    private const WHITELIST = [
        'app/Services/Shard/ShardAttributionService.php',
        'app/Console/Commands/ShardBackfill.php',
        'app/Services/Shard/ShardBackfillClassifier.php',
    ];

    /** Files exempt from the array-payload rule only (see header). */
    private const ARRAY_PAYLOAD_EXEMPT = [
        'app/Console/Commands/ShardCompare.php',
    ];

    /** B4 admin surface files exempt from the property + array rules (see header). */
    private const ADMIN_FIELD_FILES = [
        'app/Services/Shard/ShardAdminService.php',
        'app/Http/Controllers/V2/Admin/ShardController.php',
    ];

    /** Boundary-safe shard field reference (does not match from_shard_id / to_shard_id). */
    private const FIELD = '(?<![A-Za-z0-9_])shard_(id|kind)(?![A-Za-z0-9_])';

    /** Dynamically concatenated field name: 'shard' . '_id' / 'shard_' . 'kind' etc. */
    private const DYNAMIC_FIELD = '(?:[\'"]shard[\'"]\s*\.\s*[\'"]_(?:id|kind)[\'"]|[\'"]shard_[\'"]\s*\.\s*[\'"](?:id|kind)[\'"])';

    public function test_no_shard_field_writes_outside_the_attribution_service(): void
    {
        $violations = [];
        $scanned = 0;
        foreach ($this->appPhpFiles() as $relative => $pathname) {
            if (in_array($relative, self::WHITELIST, true)) {
                continue;
            }
            $scanned++;
            foreach ($this->scanContent(
                (string) file_get_contents($pathname),
                in_array($relative, self::ARRAY_PAYLOAD_EXEMPT, true),
                in_array($relative, self::ADMIN_FIELD_FILES, true)
            ) as $hit) {
                $violations[] = $relative . ':' . $hit;
            }
        }
        $this->assertGreaterThan(0, $scanned, 'guard scanned no app/ PHP files at all');
        $this->assertSame([], $violations,
            "shard_id/shard_kind writes found outside the attribution service:\n" . implode("\n", $violations));
    }

    public function test_guard_scans_real_files_and_detects_known_write_samples(): void
    {
        // F-TP-20-29 positive controls: the scan must cover a real
        // file population, and every known write shape — including
        // the multi-line / variable / dynamic-key / split-SQL
        // bypass shapes of F-TP-20-27 — must be detected.
        $files = $this->appPhpFiles();
        $this->assertGreaterThan(100, count($files),
            'guard file population is implausibly small; the scan is not covering app/');
        foreach (array_merge(self::WHITELIST, self::ADMIN_FIELD_FILES, self::ARRAY_PAYLOAD_EXEMPT) as $rel) {
            $this->assertArrayHasKey($rel, $files, "expected production file missing from scan population: {$rel}");
        }

        $scan = new \ReflectionMethod($this, 'scanContent');
        $scan->setAccessible(true);
        $detect = fn (string $code, bool $arrayExempt = false, bool $adminExempt = false): array
            => $scan->invoke($this, $code, $arrayExempt, $adminExempt);

        $writeSamples = [
            'property assignment' => '<?php $user->shard_id = 3;',
            'array payload' => '<?php $x->forceCreate([\'shard_kind\' => 2]);',
            'same-line update' => '<?php $q->update([\'shard_id\' => 3]);',
            'multi-line update payload' => "<?php\n\$q->update([\n    'name' => 'x',\n    'shard_id' => 3,\n]);",
            'variable-assembled payload' => "<?php\n\$data = ['shard_id' => 3];\n\$user->update(\$data);",
            'subscript-assembled payload' => "<?php\n\$data = [];\n\$data['shard_kind'] = 2;\n\$user->fill(\$data);",
            'dynamic concatenated key' => '<?php $x->update([\'shard\' . \'_id\' => 3]);',
            'dynamic concatenated key (suffix)' => '<?php $x->update([\'shard_\' . \'id\' => 3]);',
            'same-line raw SQL' => '<?php DB::statement("UPDATE v2_user SET shard_id = 3 WHERE id = 1");',
            'split raw SQL' => "<?php\nDB::statement(\n    'UPDATE v2_user SET '\n    . 'shard_id = 3 '\n    . 'WHERE id = 1'\n);",
            'multi-line insert SQL' => "<?php\n\$sql = 'INSERT INTO v2_user (id,\n shard_kind) VALUES (1, 2)';",
        ];
        foreach ($writeSamples as $label => $code) {
            $this->assertNotSame([], $detect($code), "guard failed to detect write sample: {$label}");
        }

        // Read-only shapes must stay clean (no false positives):
        $readSamples = [
            'where filter' => '<?php $n = User::where(\'shard_id\', 3)->count();',
            'comparison' => '<?php if ($user->shard_id === 3) { echo 1; }',
            'unrelated update then later read' => "<?php\n\$s->update(['name' => 'x']);\n\$n = \$s->shard_id;",
            'from_shard_id payload on a move' => '<?php $m->update([\'from_shard_id\' => 1, \'to_shard_id\' => 2]);',
        ];
        foreach ($readSamples as $label => $code) {
            $this->assertSame([], $detect($code), "guard false-positive on read sample: {$label}");
        }
        // Admin-exempt shapes: server property assignment and
        // response payload keys are legitimate on the admin surface.
        $this->assertSame([], $detect('<?php $server->shard_id = 3;', false, true),
            'admin surface must stay exempt from the property rule for server receivers');
        $this->assertSame([], $detect('<?php return [\'shard_id\' => $server->shard_id];', false, true),
            'admin surface must stay exempt from the array-payload rule');
        // ...but the call-payload and SQL rules still bind it:
        $this->assertNotSame([], $detect('<?php $q->update([\'shard_id\' => 3]);', false, true),
            'admin exemption must not cover update() payloads');
    }

    public function test_shard_compare_tool_never_writes_user_shard_fields(): void
    {
        $file = base_path('app/Console/Commands/ShardCompare.php');
        $code = file_get_contents($file);
        // The tool may write its baseline JSON file and the boundary
        // SETTING row; it must never write a user/server/machine row.
        $this->assertDoesNotMatchRegularExpression('/->\s*shard_(id|kind)\s*=[^=>]/', $code);
        $this->assertDoesNotMatchRegularExpression('/(UPDATE\s+\S*v2_user|INSERT\s+INTO\s+\S*v2_user)/i', $code);
        $this->assertStringNotContainsString("DB::table('v2_user')", $code);
        $this->assertStringNotContainsString('forceCreate', $code,
            'ShardCompare must stay read-only for user data (forceCreate)');
        foreach ([
            '/User::query\(\)\s*->\s*update\b/',
            '/->\s*update\s*\(\s*\[/',
            '/->\s*fill\s*\(\s*\[/',
            '/->\s*save\s*\(\s*\)/',
        ] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $code,
                "ShardCompare must stay read-only for user data ({$pattern})");
        }
    }

    public function test_shard_admin_files_never_write_user_attribution(): void
    {
        foreach (self::ADMIN_FIELD_FILES as $relative) {
            $code = file_get_contents(base_path($relative));
            // shard_kind exists only on v2_user: any write-shaped
            // mention in these files would be a user-attribution write.
            $this->assertDoesNotMatchRegularExpression('/->\s*shard_kind\s*=[^=>]/', $code,
                "{$relative} must not write shard_kind");
            // No query-builder access to the user table, no audit-row
            // creation, no attribution-entry calls that write users.
            $this->assertStringNotContainsString("DB::table('v2_user')", $code,
                "{$relative} must not touch v2_user via the query builder");
            $this->assertStringNotContainsString('UserShardLog::create', $code,
                "{$relative} must not create attribution audit rows");
            $this->assertStringNotContainsString('writeAttribution', $code,
                "{$relative} must not reach into the attribution writer");
            $this->assertDoesNotMatchRegularExpression('/User::query\(\)->update/', $code,
                "{$relative} must not mass-update users");
            // F-TP-20-28: shard_id is the other half of the
            // attribution pair. A single-field shard_id write on a
            // USER receiver must be pinned just like shard_kind:
            // $user->shard_id = ..., $user->update/fill(... shard_id
            // ...), User::...->update(... shard_id ...), and the
            // query builder on v2_user under any quoting.
            $this->assertDoesNotMatchRegularExpression(
                '/\$\w*[Uu]ser\w*\s*->\s*shard_(id|kind)\s*=[^=>]/', $code,
                "{$relative} must not assign shard_id/shard_kind on a user receiver");
            $this->assertDoesNotMatchRegularExpression(
                '/\$\w*[Uu]ser\w*\s*->\s*(?:update|fill|forceFill)\s*\([^;]*?' . self::FIELD . '/s', $code,
                "{$relative} must not update/fill a user with a shard field payload");
            $this->assertDoesNotMatchRegularExpression(
                '/DB::table\(\s*[\'"]v2_user[\'"]\s*\)/', $code,
                "{$relative} must not touch v2_user via the query builder (any quoting)");
            foreach ($this->statements($code) as $statement) {
                if (str_contains($statement, 'User::')
                    && preg_match('/->\s*(?:update|fill|forceFill)\s*\(/', $statement)
                    && preg_match('/' . self::FIELD . '/', $statement)) {
                    $this->fail("{$relative} must not mass-update users with a shard field: " . trim($statement));
                }
            }
        }
        // The service file builds no response payloads, so a
        // 'shard_kind' => key there could only be a write payload.
        // (The controller legitimately emits 'shard_kind' as a
        // read-only JSON response key; the write shapes above are
        // what is pinned for it.)
        $service = file_get_contents(base_path('app/Services/Shard/ShardAdminService.php'));
        $this->assertDoesNotMatchRegularExpression('/[\'\"]shard_kind[\'\"]\s*=>/', $service,
            'ShardAdminService must not carry shard_kind in a payload');
    }

    public function test_whitelist_classifier_is_pure_no_db_access(): void
    {
        // The header promises ShardBackfillClassifier is a PURE
        // classifier with no DB access at all; the main guard skips
        // whitelisted files wholesale, so pin that promise directly.
        $code = file_get_contents(base_path('app/Services/Shard/ShardBackfillClassifier.php'));
        foreach (['DB::', '::query(', 'forceCreate', 'forceFill'] as $needle) {
            $this->assertStringNotContainsString($needle, $code,
                "ShardBackfillClassifier must stay a pure classifier ({$needle})");
        }
        foreach (['/->\s*save\s*\(/', '/->\s*update\s*\(/', '/->\s*insert\s*\(/',
                  '/->\s*delete\s*\(/', '/->\s*fill\s*\(/'] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $code,
                "ShardBackfillClassifier must not write ({$pattern})");
        }
    }


    /**
     * @return array<string, string> relative path => pathname for every PHP
     * file under app/ and database/ (R2-P3-105 F-TP-20-31: the scan
     * population also covers database/, adapted onto the R2-P2-094
     * content-scan structure per the 105 merge verdict).
     */
    private function appPhpFiles(): array
    {
        $files = [];
        foreach (['app', 'database'] as $scanRoot) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($scanRoot), \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                $files[$relative] = $file->getPathname();
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * Scan one file's full content for shard-field write shapes.
     *
     * @return list<string> hits formatted as "<line> [<rule>] <excerpt>"
     */
    private function scanContent(string $code, bool $arrayPayloadExempt = false, bool $adminFieldExempt = false): array
    {
        $hits = [];
        $add = function (int $offset, string $rule) use (&$hits, $code): void {
            $line = substr_count(substr($code, 0, $offset), "\n") + 1;
            $excerpt = trim((string) strtok(substr($code, $offset, 120), "\n"));
            $hits[] = $line . ' [' . $rule . '] ' . $excerpt;
        };

        // Property assignment: ->shard_id = / ->shard_kind =
        if (!$adminFieldExempt && preg_match_all('/->\s*shard_(id|kind)\s*=[^=>]/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [, $off]) {
                $add($off, 'property-assignment');
            }
        }
        // Array payload carrying the field (forceCreate/update/fill data).
        if (!$arrayPayloadExempt && !$adminFieldExempt
            && preg_match_all('/[\'"]shard_(id|kind)[\'"]\s*=>/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [, $off]) {
                $add($off, 'array-payload');
            }
        }
        // Dynamically concatenated field names evade the literal
        // key rules above; they are a write shape in ANY file.
        if (preg_match_all('/' . self::DYNAMIC_FIELD . '/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [, $off]) {
                $add($off, 'dynamic-field-key');
            }
        }
        // Write calls whose (possibly multi-line) argument carries
        // the field — balanced-paren argument extraction, so a
        // field mentioned AFTER the call cannot false-positive.
        $payloadVars = $this->payloadVariables($code);
        if (preg_match_all('/(?:->\s*(update|fill|create|insert|updateOrCreate|firstOrCreate)\s*\(|forceFill\s*\(|forceCreate\s*\()/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$text, $off]) {
                $open = $off + strlen($text) - 1;
                $arg = $this->balanced($code, $open, '(', ')');
                if ($arg === null) {
                    continue;
                }
                if (preg_match('/' . self::FIELD . '/', $arg)
                    || preg_match('/' . self::DYNAMIC_FIELD . '/', $arg)) {
                    $add($off, 'write-call-payload');
                    continue;
                }
                foreach ($payloadVars as $var) {
                    if (preg_match('/' . preg_quote($var, '/') . '(?![A-Za-z0-9_])/', $arg)) {
                        $add($off, 'variable-payload');
                        break;
                    }
                }
            }
        }
        // Direct SQL touching the columns, per statement, so the
        // verb and the column may sit on different lines or in
        // concatenated fragments of the same statement.
        $pos = 0;
        foreach ($this->statements($code) as $statement) {
            $at = strpos($code, $statement, $pos);
            $pos = $at === false ? $pos : $at + strlen($statement);
            if (preg_match('/(UPDATE\s+\S*v2_user|INSERT\s+INTO\s+\S*v2_user)/i', $statement)
                && preg_match('/' . self::FIELD . '/', $statement)) {
                $add($at === false ? 0 : $at, 'raw-sql');
            }
        }
        return $hits;
    }

    /**
     * Variables assembled (array literal or subscript assignment)
     * carrying a shard field key, for the variable-payload rule.
     *
     * @return list<string> variable names including the leading $
     */
    private function payloadVariables(string $code): array
    {
        $vars = [];
        if (preg_match_all('/(\$\w+)\s*=\s*\[/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $idx => [$text, $off]) {
                $open = $off + strlen($text) - 1;
                $body = $this->balanced($code, $open, '[', ']');
                if ($body !== null
                    && (preg_match('/[\'"]shard_(id|kind)[\'"]\s*=>/', $body)
                        || preg_match('/' . self::DYNAMIC_FIELD . '/', $body))) {
                    $vars[] = $m[1][$idx][0];
                }
            }
        }
        if (preg_match_all('/(\$\w+)\s*\[\s*[\'"]shard_(id|kind)[\'"]\s*\]\s*=[^=>]/', $code, $m)) {
            foreach ($m[1] as $var) {
                $vars[] = $var;
            }
        }
        return array_values(array_unique($vars));
    }

    /** Content inside the balanced $open/$close pair starting at $start (index of the opening char), or null. */
    private function balanced(string $code, int $start, string $open, string $close): ?string
    {
        $depth = 0;
        $len = strlen($code);
        for ($i = $start; $i < $len; $i++) {
            if ($code[$i] === $open) {
                $depth++;
            } elseif ($code[$i] === $close) {
                $depth--;
                if ($depth === 0) {
                    return substr($code, $start + 1, $i - $start - 1);
                }
            }
        }
        return null;
    }

    /** @return list<string> statements split on ';' (naive, sufficient for shape pinning) */
    private function statements(string $code): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $code)), fn ($s) => $s !== ''));
    }
}
