<?php

namespace Tests\Feature\Passport;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AppRateLimitService;
use App\Services\Auth\LoginService;
use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthIssuanceMysqlTest extends TestCase
{
    private const SECOND_CONNECTION = 'panel_a_second';

    // Credentials are generated per run (see setUp) so that no fixed,
    // guessable password string is archived in the repository.
    private string $password;
    private string $newPassword;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->password = 'pw-' . bin2hex(random_bytes(12));
        $this->newPassword = 'pw-' . bin2hex(random_bytes(12));

        // DB-09 gate: explicit skip locally, hard failure in CI /
        // dedicated runs (ci/run-dedicated-concurrency.sh, MySQL 8.0
        // suite). Requires the isolated PANEL-A MySQL 8.0 test database.
        \Tests\DatabaseIsolation::requireMysqlVersion('PANEL_A_MYSQL', '8.0.');
        \Tests\DatabaseIsolation::requirePcntl('AuthIssuanceMysqlTest');
        config([
            'database.connections.' . self::SECOND_CONNECTION => config('database.connections.mysql'),
            'suzu.password_limit_enable' => false,
        ]);
        // The rate limiter is stubbed open, but the stub carries a
        // call expectation: if LoginService ever stops consulting the
        // limiter, Mockery close-out fails the test instead of the
        // interaction silently having zero coverage.
        $this->mock(AppRateLimitService::class)->shouldReceive('attempt')
            ->atLeast()->once()->andReturn(true);

        $this->user = User::forceCreate([
            'email' => 'panel-a-' . bin2hex(random_bytes(8)) . '@example.test',
            'password' => password_hash($this->password, PASSWORD_DEFAULT),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
        ]);

        $this->assertNotSame(
            (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
            (int) DB::connection(self::SECOND_CONNECTION)->selectOne('SELECT CONNECTION_ID() AS id')->id
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            $this->user->tokens()->delete();
            $this->user->delete();
            DB::purge(self::SECOND_CONNECTION);
        }
        parent::tearDown();
    }

    public function test_issuance_holding_user_lock_is_followed_by_revocation(): void
    {
        [$issuer, $version] = $this->authenticate($this->password);
        DB::disconnect();
        DB::disconnect(self::SECOND_CONNECTION);
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_timeout($parent, 10);
        stream_set_timeout($child, 10);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);

        if ($pid === 0) {
            fclose($parent);
            try {
                $connection = DB::connection(self::SECOND_CONNECTION);
                $connection->statement('SET SESSION innodb_lock_wait_timeout = 10');
                $user = User::on(self::SECOND_CONNECTION)->findOrFail($issuer->id);
                fwrite($child, $connection->selectOne('SELECT CONNECTION_ID() AS id')->id . "\n");
                if (fgets($child) !== "go\n") {
                    throw new \RuntimeException('Missing issuance barrier.');
                }
                (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion();
                fwrite($child, "committed\n");
                exit(0);
            } catch (\Throwable $error) {
                fwrite($child, $error->getMessage() . "\n");
                exit(1);
            }
        }

        fclose($child);
        try {
            $workerId = (int) fgets($parent);
            $this->assertGreaterThan(0, $workerId);
            DB::transaction(function () use ($issuer, $version, $parent, $workerId) {
                $issued = (new AuthService($issuer))->generateAuthData($version);
                $this->assertNotNull(AuthService::findAccessTokenByBearerToken($issued['auth_data']));
                fwrite($parent, "go\n");
                $this->waitForUserRowLock($workerId);
            });
            $this->assertSame("committed\n", fgets($parent));
            $this->assertSame(0, $issuer->tokens()->count());
            $this->assertSame($version + 1, (int) $issuer->fresh()->auth_version);
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }

        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    public function test_revocation_commits_before_previously_authenticated_issuance(): void
    {
        [$issuer, $version] = $this->authenticate($this->password);
        $this->assertTrue($this->revokeOnSecondConnection());

        $this->assertIssuanceDenied($issuer, $version);
    }

    public function test_password_reset_commits_before_previously_authenticated_issuance(): void
    {
        [$issuer, $version] = $this->authenticate($this->password);
        $this->resetOnSecondConnection();

        $this->assertIssuanceDenied($issuer, $version);
    }

    public function test_banned_account_cannot_authenticate_or_issue(): void
    {
        [$issuer, $version] = $this->authenticate($this->password);
        $this->assertTrue($this->revokeOnSecondConnection(
            fn (User $lockedUser) => $lockedUser->forceFill(['banned' => 1])->save()
        ));
        [$success] = app(LoginService::class)->login($this->user->email, $this->password);
        $this->assertFalse($success);

        $this->assertIssuanceDenied($issuer, $version);
    }

    public function test_new_password_can_issue_after_revocation(): void
    {
        $this->resetOnSecondConnection();
        [$issuer, $version] = $this->authenticate($this->newPassword);
        $issued = (new AuthService($issuer))->generateAuthData($version);

        $this->assertNotNull(AuthService::findAccessTokenByBearerToken($issued['auth_data']));
        $this->assertSame(1, $issuer->tokens()->count());
    }

    public function test_password_reset_rejects_wrong_verification_code(): void
    {
        $email = $this->user->email;
        $correctCode = (string) random_int(100000, 999999);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), $correctCode);
        $wrongCode = $correctCode === '000000' ? '000001' : '000000';

        [$resetOk] = app(LoginService::class)->resetPassword($email, $wrongCode, $this->newPassword);
        $this->assertFalse($resetOk, 'A wrong verification code must not reset the password.');

        // The old password still authenticates and the new one does not:
        // the rejected reset changed nothing.
        [$oldOk] = app(LoginService::class)->login($email, $this->password);
        $this->assertTrue($oldOk);
        [$newOk] = app(LoginService::class)->login($email, $this->newPassword);
        $this->assertFalse($newOk);
        $this->assertSame(0, $this->user->tokens()->count());
    }

    private function authenticate(string $password): array
    {
        [$success, $user, $version] = app(LoginService::class)->login($this->user->email, $password);
        $this->assertTrue($success);

        return [$user, $version];
    }

    private function revokeOnSecondConnection(?callable $change = null): bool
    {
        $user = User::on(self::SECOND_CONNECTION)->findOrFail($this->user->id);

        return (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion($change);
    }

    private function resetOnSecondConnection(): void
    {
        $email = $this->user->email;
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), '123456');
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND_CONNECTION);
        try {
            $this->assertSame([true, true], app(LoginService::class)->resetPassword(
                $email,
                '123456',
                $this->newPassword
            ));
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    private function assertIssuanceDenied(User $user, int $authVersion): void
    {
        try {
            (new AuthService($user))->generateAuthData($authVersion);
            $this->fail('Issuance should have been denied.');
        } catch (ApiException $exception) {
            $this->assertSame(403, $exception->getCode());
        }
        $this->assertSame(0, $user->tokens()->count());
    }

    private function waitForUserRowLock(int $workerId): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $waiting = DB::selectOne(
                "SELECT 1 FROM performance_schema.data_lock_waits AS waits
                 JOIN performance_schema.threads AS worker ON worker.THREAD_ID = waits.REQUESTING_THREAD_ID
                 JOIN performance_schema.data_locks AS locks ON locks.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                 WHERE worker.PROCESSLIST_ID = ? AND locks.OBJECT_SCHEMA = DATABASE()
                     AND locks.OBJECT_NAME = ? LIMIT 1",
                // The user table name comes from the model, so a table
                // rename cannot silently turn this probe into a
                // never-matching wait that misreports the race timing.
                [$workerId, (new User())->getTable()]
            );
            if ($waiting !== null) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        $this->fail('The revoker did not wait on the user row.');
    }
}
