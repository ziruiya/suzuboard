<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use App\Services\CaptchaService;
use App\Services\DeviceStateService;
use App\Services\EmailVerifyGuardService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

/**
 * R2-P2-056 / P-18: F-P-18-01 (blocking KEYS scans), F-P-18-02 (dead
 * DB throttle), F-P-18-06 (global-only captcha auto-flip, no recovery).
 */
class R2P2056P18FixTest extends TestCase
{
    use RefreshDatabase;

    private NodeRedisFake $redis;
    private DeviceStateService $devices;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
        Cache::flush();

        $this->redis = new NodeRedisFake();
        Redis::swap($this->redis);
        $this->devices = app(DeviceStateService::class);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'dev-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    public function test_no_blocking_keys_command_remains_in_device_state_service(): void
    {
        $source = file_get_contents(app_path('Services/DeviceStateService.php'));
        $this->assertStringNotContainsString("redis.call('KEYS'", $source);
        $this->assertStringNotContainsString('Redis::keys(', $source);
        $this->assertStringContainsString("redis.call('SCAN'", $source);
    }

    public function test_get_node_devices_returns_only_that_nodes_fields(): void
    {
        $one = $this->makeUser();
        $two = $this->makeUser();
        $prefix = config('database.redis.options.prefix', '') . 'user_devices:';
        $now = (string) time();
        $this->redis->hashes[$prefix . $one->id] = ['7:192.0.2.1' => $now, '8:192.0.2.9' => $now];
        $this->redis->hashes[$prefix . $two->id] = ['7:192.0.2.2' => $now];

        $this->assertSame([
            $one->id => ['192.0.2.1'],
            $two->id => ['192.0.2.2'],
        ], $this->devices->getNodeDevices(7));
        $this->assertSame([$one->id => ['192.0.2.9']], $this->devices->getNodeDevices(8));
        $this->assertSame([], $this->devices->getNodeDevices(99));
    }

    public function test_notify_update_throttles_repeat_writes_but_persists_count_changes(): void
    {
        $user = $this->makeUser();
        $prefix = config('database.redis.options.prefix', '') . 'user_devices:';
        $now = (string) time();
        $this->redis->hashes[$prefix . $user->id] = ['7:192.0.2.1' => $now];

        $this->devices->notifyUpdate($user->id);
        $first = $user->fresh();
        $this->assertSame(1, $first->online_count);
        $firstStamp = $first->last_online_at;

        // Same count inside the throttle window: no second DB write.
        $this->travel(3)->seconds();
        $this->devices->notifyUpdate($user->id);
        $this->assertSame($firstStamp, (string) $user->fresh()->last_online_at);

        // A changed count is persisted even inside the window.
        $this->redis->hashes[$prefix . $user->id]['7:192.0.2.2'] = (string) time();
        $this->devices->notifyUpdate($user->id);
        $this->assertSame(2, $user->fresh()->online_count);

        // After the window the throttle reopens and refreshes again.
        $before = (string) $user->fresh()->last_online_at;
        $this->travel(11)->seconds();
        // Simulate Redis TTL expiry of the throttle key.
        unset($this->redis->values["device:db_throttle:{$user->id}"]);
        $this->devices->notifyUpdate($user->id);
        $this->assertNotSame($before, (string) $user->fresh()->last_online_at);
    }

    public function test_single_low_count_ip_cannot_flip_captcha_mode_on_global_volume_alone(): void
    {
        admin_setting([
            EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 3,
            EmailVerifyGuardService::SETTING_ANOMALY_WINDOW => 600,
            'app_captcha_mode' => 'local',
        ]);
        $guard = app(EmailVerifyGuardService::class);

        // Three distinct IPs reach the global threshold together; no
        // single IP reaches it, so the site must not flip.
        $guard->recordAttemptAndDetectAnomaly('192.0.2.1');
        $guard->recordAttemptAndDetectAnomaly('192.0.2.2');
        $guard->recordAttemptAndDetectAnomaly('192.0.2.3');
        $this->assertSame('local', CaptchaService::appCaptchaMode());
        $this->assertDatabaseMissing('v2_admin_audit_log', [
            'action' => EmailVerifyGuardService::AUDIT_ACTION_AUTO_FLIP,
        ]);
    }

    public function test_auto_flip_auto_recovers_after_window_and_writes_recovery_audit(): void
    {
        admin_setting([
            EmailVerifyGuardService::SETTING_ANOMALY_THRESHOLD => 2,
            EmailVerifyGuardService::SETTING_ANOMALY_WINDOW => 90,
            'app_captcha_mode' => 'local',
        ]);
        $guard = app(EmailVerifyGuardService::class);

        $guard->recordAttemptAndDetectAnomaly('192.0.2.10');
        $guard->recordAttemptAndDetectAnomaly('192.0.2.10');
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());

        // Still inside the window: no recovery yet.
        $guard->recordAttemptAndDetectAnomaly('192.0.2.11');
        $this->assertSame('turnstile', CaptchaService::appCaptchaMode());

        // Window elapsed: the next attempt restores the pre-flip mode.
        $this->travel(91)->seconds();
        $guard->recordAttemptAndDetectAnomaly('192.0.2.11');
        $this->assertSame('local', CaptchaService::appCaptchaMode());
        $this->assertDatabaseHas('v2_admin_audit_log', [
            'action' => EmailVerifyGuardService::AUDIT_ACTION_AUTO_RECOVER,
        ]);
    }
}
