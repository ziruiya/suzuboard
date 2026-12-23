<?php

namespace Tests\Feature\Migrations;

use Tests\TestCase;

/**
 * R2-P3-003 / F-D-01-04 + F-D-01-05: static contract for
 * database/autoheal-p09-grants.sql.
 *
 * - F-D-01-04: CREATE USER IF NOT EXISTS alone never rotates an
 *   existing account's password; the script must pair each CREATE
 *   with an ALTER USER using the same substituted token, and the
 *   header must say so instead of hiding behind the word
 *   "idempotent".
 * - F-D-01-05: internal environment fingerprints (machine names,
 *   operator-local paths) must not ship inside the SQL file.
 */
class R2P3003GrantsSqlTest extends TestCase
{
    private function sql(): string
    {
        return file_get_contents(database_path('autoheal-p09-grants.sql'));
    }

    public function test_rerun_rotates_passwords_via_alter_user_for_both_identities(): void
    {
        $sql = $this->sql();

        $this->assertSame(2, substr_count($sql, "ALTER USER 'autoheal"));
        $this->assertStringContainsString(
            "ALTER USER 'autoheal_runtime'@'__APP_HOST__'\n    IDENTIFIED BY '__AUTOHEAL_RUNTIME_PASSWORD__';",
            $sql
        );
        $this->assertStringContainsString(
            "ALTER USER 'autoheal_maintenance'@'__APP_HOST__'\n    IDENTIFIED BY '__AUTOHEAL_MAINTENANCE_PASSWORD__';",
            $sql
        );
        // The header must state the rotation semantics, not just
        // claim blanket idempotency.
        $this->assertStringContainsString('does NOT rotate', $sql);
        $this->assertStringContainsString('rotation path', $sql);
    }

    public function test_no_internal_environment_fingerprints_in_grants_sql(): void
    {
        $sql = $this->sql();

        $this->assertStringNotContainsString('UMIDORI', $sql);
        $this->assertStringNotContainsString('/root/gpt-preplan', $sql);
        $this->assertStringNotContainsString('release-1129', $sql);
        $this->assertStringNotContainsString('~/release', $sql);
    }
}
