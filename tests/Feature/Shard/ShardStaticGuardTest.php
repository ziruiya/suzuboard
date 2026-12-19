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

    public function test_no_shard_field_writes_outside_the_attribution_service(): void
    {
        $root = base_path('app');
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
            if (in_array($relative, self::WHITELIST, true)) {
                continue;
            }
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if ($this->isWrite(
                    $line,
                    in_array($relative, self::ARRAY_PAYLOAD_EXEMPT, true),
                    in_array($relative, self::ADMIN_FIELD_FILES, true)
                )) {
                    $violations[] = $relative . ':' . ($i + 1) . ' ' . trim($line);
                }
            }
        }
        $this->assertSame([], $violations,
            "shard_id/shard_kind writes found outside the attribution service:\n" . implode("\n", $violations));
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
        foreach (['User::query()->update', '->update([', 'forceCreate', '->save()'] as $needle) {
            $this->assertStringNotContainsString($needle, $code, "ShardCompare must stay read-only for user data ({$needle})");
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

    private function isWrite(string $line, bool $arrayPayloadExempt = false, bool $adminFieldExempt = false): bool
    {
        // Property assignment: ->shard_id = / ->shard_kind =
        if (!$adminFieldExempt && preg_match('/->\s*shard_(id|kind)\s*=[^=>]/', $line)) {
            return true;
        }
        // Array payload carrying the field (forceCreate/update/fill data).
        if (!$arrayPayloadExempt && !$adminFieldExempt && preg_match('/[\'"]shard_(id|kind)[\'"]\s*=>/', $line)) {
            return true;
        }
        // Query-builder style update with the field on the same line.
        if (preg_match('/(->update\s*\(|->fill\s*\(|forceFill\s*\().*shard_(id|kind)/', $line)) {
            return true;
        }
        // Direct SQL touching the columns.
        if (preg_match('/(UPDATE\s+\S*v2_user|INSERT\s+INTO\s+\S*v2_user).*shard_(id|kind)/i', $line)) {
            return true;
        }
        return false;
    }
}
