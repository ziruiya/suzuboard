<?php

namespace Tests\Feature\Subscribe;

use App\Models\User;
use App\Services\SubscribeUpdateIntervalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * SB-SUB-FRESH: every subscription response served over HTTP must forbid
 * cache reuse (`Cache-Control: no-store, ...`) and must advertise the
 * configured `profile-update-interval`, including formats whose protocol
 * class does not set the header itself (Shadowrocket, QuantumultX,
 * General, Loon, Surge, Surfboard). The header is applied centrally by
 * ClientController::subscribe().
 */
class SubscribeFreshnessHeadersTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        // Enabling change only (same pattern as TicketSurfaceRemovalTest):
        // Setting::flush() hard-codes the redis cache store, which does
        // not exist in this environment (no ext-redis); swap it for the
        // array driver so the suite can run at all. No assertion depends
        // on this.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        $this->token = bin2hex(random_bytes(16));

        SubscribeUpdateIntervalService::resetLastValid();
        try {
            Cache::store('redis')->forget('admin_settings');
            Cache::store('redis')->forget('subscribe_update_interval:last_valid_hours');
        } catch (\Throwable) {
        }

        User::forceCreate([
            'email' => 'freshness@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => $this->token,
            'balance' => 0, 'commission_balance' => 0,
            'transfer_enable' => 1024 * 1024 * 1024,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'expired_at' => time() + 30 * 86400,
            'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);

        admin_setting([SubscribeUpdateIntervalService::SETTING_KEY => 1]);
    }

    private function subscribeUrl(string $flag): string
    {
        return route('client.subscribe', ['token' => $this->token]) . '?flag=' . $flag;
    }

    public function test_shadowrocket_response_carries_interval_and_no_store(): void
    {
        $response = $this->get($this->subscribeUrl('shadowrocket'));
        $response->assertOk();
        $this->assertSame('1', $response->headers->get('profile-update-interval'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_quantumultx_and_general_responses_carry_interval_and_no_store(): void
    {
        foreach (['quantumultx', 'general'] as $flag) {
            $response = $this->get($this->subscribeUrl($flag));
            $response->assertOk();
            $this->assertSame('1', $response->headers->get('profile-update-interval'), $flag);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'), $flag);
        }
    }

    public function test_loon_surge_surfboard_responses_carry_interval_and_no_store(): void
    {
        // F-TP-21-16: the header comment names Loon, Surge and Surfboard
        // among the formats whose protocol class does not set the
        // freshness headers itself; the central layer must cover them
        // exactly like Shadowrocket / QuantumultX / General.
        foreach (['loon', 'surge', 'surfboard'] as $flag) {
            $response = $this->get($this->subscribeUrl($flag));
            $response->assertOk();
            $this->assertSame('1', $response->headers->get('profile-update-interval'), $flag);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'), $flag);
        }
    }

    public function test_clashmeta_keeps_its_own_interval_header_and_gains_no_store(): void
    {
        $response = $this->get($this->subscribeUrl('clashmeta'));
        $response->assertOk();
        $this->assertSame('1', $response->headers->get('profile-update-interval'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_interval_tracks_the_setting(): void
    {
        admin_setting([SubscribeUpdateIntervalService::SETTING_KEY => 3]);
        $this->app->forgetScopedInstances();

        $response = $this->get($this->subscribeUrl('shadowrocket'));
        $response->assertOk();
        $this->assertSame('3', $response->headers->get('profile-update-interval'));
    }
}
