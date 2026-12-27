<?php

namespace Tests;

use App\Models\AdminTotpCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

abstract class TotpTestCase extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        \Mockery::close();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        try {
            DB::purge();
            DB::disconnect();
        } catch (\Throwable $e) {
            // F-TP-25-21: never swallow silently — a failed connection
            // cleanup must leave a visible trace next to its root cause.
            fwrite(STDERR, 'TotpTestCase setUp cleanup failed: ' . $e->getMessage() . PHP_EOL);
        }
        gc_collect_cycles();

        parent::setUp();
        Cache::flush();
    }

    protected function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'ta-auth-' . uniqid() . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0, // F-TP-25-20: least privilege by default; admin tests opt in explicitly
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    protected function enroll(User $user): AdminTotpCredential
    {
        return AdminTotpCredential::forceCreate([
            'user_id' => $user->id,
            'secret_encrypted' => Crypt::encryptString('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'),
            'enabled' => true,
            'confirmed_at' => now()->timestamp,
        ]);
    }
}
