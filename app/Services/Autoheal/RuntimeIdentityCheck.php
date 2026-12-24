<?php

namespace App\Services\Autoheal;

use Illuminate\Support\Facades\DB;

/**
 * P-09 dedicated runtime-identity verification (WS-P09EVID).
 *
 * Independent of SystemChecks (owned by WS-ENGINE): this check proves
 * that the AUTOHEAL runtime actually executes as the dedicated
 * least-privilege identity provisioned by
 * database/autoheal-p09-grants.sql, per the frozen 2026-11-30 matrix
 * and the GRANT-01..GRANT-10 evidence set.
 *
 * Verdicts:
 * - ok   : the `autoheal` connection's CURRENT_USER() is the expected
 *          dedicated user, differs from the default (panel) connection
 *          user, and its SHOW GRANTS contain no write privilege
 *          outside autoheal_* tables, no DELETE anywhere, and no
 *          global ALL PRIVILEGES / GRANT OPTION.
 * - fail : the dedicated identity is not in effect — including the
 *          fallback case where the autoheal connection resolves to
 *          the same user as the panel connection, the expected user
 *          is not configured, or grants exceed the frozen matrix.
 * - unknown: the grant set could not be read back (e.g. non-MySQL
 *          driver in a test environment); never reported as ok.
 */
class RuntimeIdentityCheck
{
    public const STATUS_OK = 'ok';
    public const STATUS_FAIL = 'fail';
    public const STATUS_UNKNOWN = 'unknown';

    /** Expected dedicated username (without host part). */
    public static function expectedUser(): string
    {
        return (string) (config('database.connections.autoheal.username') ?: '');
    }

    /**
     * @return array{status:string, detail:array}
     */
    public function verify(): array
    {
        $expected = self::expectedUser();
        $detail = ['expected_user' => $expected !== '' ? $expected : null];

        try {
            $defaultUser = (string) (DB::connection()->getConfig('username') ?? '');
            // Inspect the dedicated connection itself, never the
            // AutohealDb availability fallback.
            $conn = DB::connection(AutohealDb::CONNECTION);
            $detail['driver'] = $conn->getDriverName();
            if ($conn->getDriverName() !== 'mysql') {
                $detail['note'] = 'grant readback requires MySQL; identity not verifiable on this driver';
                return ['status' => self::STATUS_UNKNOWN, 'detail' => $detail];
            }

            $currentUser = (string) ($conn->selectOne('SELECT CURRENT_USER() AS u')->u ?? '');
            $detail['current_user'] = $currentUser;
            // F-P-16-13: the host part of CURRENT_USER() is part of the
            // identity - 'user'@'%' and 'user'@'localhost' are different
            // permission surfaces. It is recorded and judged, never
            // silently truncated away (see identityMismatch()).
            $detail['current_user_host'] = self::hostPart($currentUser);

            if ($expected === '') {
                $detail['reason'] = 'AUTOHEAL_DB_USERNAME is not configured; dedicated identity not in effect';
                return ['status' => self::STATUS_FAIL, 'detail' => $detail];
            }
            $mismatch = self::identityMismatch($currentUser, $expected);
            if ($mismatch !== null) {
                $detail['reason'] = $mismatch;
                return ['status' => self::STATUS_FAIL, 'detail' => $detail];
            }
            if ($expected === $defaultUser) {
                $detail['reason'] = 'dedicated identity is identical to the panel identity (fallback in effect)';
                return ['status' => self::STATUS_FAIL, 'detail' => $detail];
            }

            $rows = $conn->select('SHOW GRANTS FOR CURRENT_USER()');
            $grants = [];
            foreach ($rows as $row) {
                $vals = array_values((array) $row);
                if ($vals) {
                    $grants[] = (string) $vals[0];
                }
            }
            $detail['grants'] = array_slice($grants, 0, 32);

            $violations = self::grantViolations($grants);
            $detail['violations'] = $violations;
            if ($violations !== []) {
                $detail['reason'] = 'grants exceed the frozen least-privilege matrix';
                return ['status' => self::STATUS_FAIL, 'detail' => $detail];
            }

            // R-04: this 'ok' is CONNECTION-LAYER evidence only (the
            // p09_dedicated_identity row keeps exactly this scope). It
            // does not prove credential/process isolation (O-06), the
            // four-identity duty separation, full V18, or the H1
            // identity precondition - see SystemChecks::runP09(),
            // which reports the layered status
            // 'dedicated_connection_verified' with status 'warning'.
            $detail['scope'] = 'connection_only';
            $detail['note'] = 'dedicated least-privilege runtime identity verified against live grants (connection layer only; credential/process isolation O-06 unproven, four-identity duty separation incomplete, V18 PARTIAL, H1 identity precondition unmet)';
            return ['status' => self::STATUS_OK, 'detail' => $detail];
        } catch (\Throwable $e) {
            $detail['error'] = $e->getMessage();
            return ['status' => self::STATUS_UNKNOWN, 'detail' => $detail];
        }
    }

    /** Username part of a MySQL 'user'@'host' account string. */
    public static function userPart(string $account): string
    {
        $user = strstr($account, '@', true);
        return $user === false ? $account : $user;
    }

    /** Host part of a MySQL 'user'@'host' account string ('' when absent). */
    public static function hostPart(string $account): string
    {
        $at = strpos($account, '@');
        return $at === false ? '' : substr($account, $at + 1);
    }

    /**
     * Identity comparison for CURRENT_USER() against the expected
     * dedicated username, separated for unit testing. Returns a
     * human-readable mismatch reason, or null when the identity matches.
     * F-P-16-13: a wildcard host ('%') never matches - the frozen P-09
     * matrix provisions the runtime identity host-scoped to the app
     * host (__APP_HOST__ in database/autoheal-p09-grants.sql), so an
     * account usable from ANY host is a materially broader identity
     * than the one provisioned, even when the username matches.
     */
    public static function identityMismatch(string $currentUser, string $expectedUser): ?string
    {
        if (self::userPart($currentUser) !== $expectedUser) {
            return 'autoheal connection executes as an unexpected user';
        }
        if (self::hostPart($currentUser) === '%') {
            return 'autoheal connection executes as a wildcard-host account; the frozen identity is host-scoped';
        }
        return null;
    }

    /**
     * Pure grant-set audit, separated for unit testing.
     * Returns a list of human-readable violations; empty = compliant.
     *
     * @param string[] $grants raw SHOW GRANTS lines
     * @return string[]
     */
    public static function grantViolations(array $grants): array
    {
        $violations = [];
        foreach ($grants as $g) {
            if (str_contains($g, 'GRANT OPTION')) {
                $violations[] = 'GRANT OPTION present';
            }
            if (preg_match('/\bALL PRIVILEGES\b/', $g)) {
                $violations[] = 'ALL PRIVILEGES present';
            }
            if (preg_match('/\b(CREATE|ALTER|DROP|INDEX|REFERENCES|CREATE VIEW|TRIGGER|EVENT)\b/', $g)) {
                $violations[] = 'DDL privilege present';
            }
            // F-P-16-14: the frozen matrix grants the runtime identity
            // SELECT/INSERT/UPDATE on autoheal_* tables only - routine,
            // execution, lock and server-admin privileges are outside
            // it and must fail this check, not slip past an incomplete
            // blacklist. (CREATE/ALTER ROUTINE are also caught by the
            // DDL pattern above; they are named here so the violation
            // is reported in matrix terms as well.)
            if (preg_match('/\b(EXECUTE|CREATE ROUTINE|ALTER ROUTINE|LOCK TABLES|SUPER|CREATE USER)\b/', $g)) {
                $violations[] = 'routine/execute/lock/admin privilege outside frozen matrix present';
            }
            if (preg_match('/\bDELETE\b/', $g)) {
                $violations[] = 'DELETE present (runtime identity must never delete)';
            }
            // Any INSERT/UPDATE grant whose target is not an autoheal_* table.
            // F-P-16-12: judge ONLY the privilege + ON-target segment of
            // the grant line (everything before the TO '<grantee>' clause).
            // The grantee username/host must never participate in the
            // match: a dedicated username such as 'autoheal_runtime'
            // itself contains 'autoheal_', so a whole-line substring
            // check made every INSERT/UPDATE row look like an
            // autoheal_* table grant and let out-of-scope writes pass.
            if (preg_match('/\b(INSERT|UPDATE)\b/', $g)) {
                $head = $g;
                if (preg_match('/^(.+?)\s+TO\s+[\'"]/', $g, $m)) {
                    $head = $m[1];
                }
                $table = null;
                if (preg_match('/\bON\s+(.+)$/i', $head, $m2)) {
                    $parts = explode('.', trim($m2[1]));
                    $table = trim((string) end($parts), " \t`\"'");
                }
                if ($table === null || !str_starts_with($table, 'autoheal_')) {
                    $violations[] = 'write privilege outside autoheal_* tables';
                }
            }
            if (preg_match('/ON \*\.\*/', $g) && !preg_match('/\bUSAGE\b/', $g)) {
                $violations[] = 'global-scope grant present';
            }
        }
        return array_values(array_unique($violations));
    }
}
