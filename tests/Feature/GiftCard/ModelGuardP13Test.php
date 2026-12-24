<?php

namespace Tests\Feature\GiftCard;

use App\Models\GiftCardTemplate;
use App\Models\GiftCardUsage;
use App\Models\Payment;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-052 (P-13): F-P-13-04 / F-P-13-05 / F-P-13-23 / F-P-13-30.
 */
class ModelGuardP13Test extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::forceCreate([
            'email' => 'p13-' . Str::random(10) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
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
        ]);
    }

    private function makeTemplate(array $overrides = []): GiftCardTemplate
    {
        return GiftCardTemplate::create(array_merge([
            'name' => 'P13 Template ' . Str::random(6),
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'admin_id' => 1,
            'rewards' => ['balance' => 100],
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    // F-P-13-04: cooldown leg must not TypeError on the Carbon created_at
    // and must actually enforce the cooldown window.
    public function test_cooldown_enforced_without_type_error(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate(['limits' => ['cooldown_hours' => 2]]);
        GiftCardUsage::forceCreate([
            'code_id' => 1,
            'template_id' => $template->id,
            'user_id' => $user->id,
            'rewards_given' => [],
            'created_at' => time() - 60,
        ]);
        $this->assertFalse($template->checkUsageLimit($user));
    }

    public function test_cooldown_expired_allows(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate(['limits' => ['cooldown_hours' => 1]]);
        GiftCardUsage::forceCreate([
            'code_id' => 1,
            'template_id' => $template->id,
            'user_id' => $user->id,
            'rewards_given' => [],
            'created_at' => time() - 7200,
        ]);
        $this->assertTrue($template->checkUsageLimit($user));
    }

    // F-P-13-05: malformed random_rewards must not crash the draw.
    public function test_mystery_empty_random_rewards_does_not_crash(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate([
            'type' => GiftCardTemplate::TYPE_MYSTERY,
            'rewards' => ['balance' => 5, 'random_rewards' => []],
        ]);
        $rewards = $template->calculateActualRewards($user);
        $this->assertSame(5, $rewards['balance']);
    }

    public function test_mystery_zero_and_missing_weights_do_not_crash(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate([
            'type' => GiftCardTemplate::TYPE_MYSTERY,
            'rewards' => ['balance' => 5, 'random_rewards' => [
                ['balance' => 10, 'weight' => 0],
                ['balance' => 20],
                ['balance' => 30, 'weight' => -3],
            ]],
        ]);
        $rewards = $template->calculateActualRewards($user);
        $this->assertSame(5, $rewards['balance']);
    }

    public function test_mystery_valid_weights_grant_one_reward(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate([
            'type' => GiftCardTemplate::TYPE_MYSTERY,
            'rewards' => ['random_rewards' => [
                ['balance' => 10, 'weight' => 1],
                ['balance' => 20, 'weight' => 1],
            ]],
        ]);
        $rewards = $template->calculateActualRewards($user);
        $this->assertContains($rewards['balance'], [10, 20]);
        $this->assertArrayNotHasKey('weight', $rewards);
    }

    public function test_mystery_invalid_entries_are_skipped(): void
    {
        $user = $this->makeUser();
        $template = $this->makeTemplate([
            'type' => GiftCardTemplate::TYPE_MYSTERY,
            'rewards' => ['random_rewards' => [
                ['balance' => 99],
                ['balance' => 7, 'weight' => 5],
            ]],
        ]);
        $rewards = $template->calculateActualRewards($user);
        $this->assertSame(7, $rewards['balance']);
    }

    // F-P-13-23: Payment config/enable/uuid are not mass-assignable.
    public function test_payment_sensitive_fields_not_mass_assignable(): void
    {
        $payment = new Payment();
        $payment->fill([
            'name' => 'P13',
            'payment' => 'EPay',
            'config' => ['key' => 'should-not-stick'],
            'enable' => true,
            'uuid' => 'injected-uuid',
        ]);
        $this->assertSame('P13', $payment->name);
        $this->assertNull($payment->config);
        $this->assertFalse((bool) $payment->enable);
        $this->assertNotSame('injected-uuid', $payment->uuid);

        $payment->forceFill(['config' => ['key' => 'via-service'], 'enable' => true, 'uuid' => 'svc-uuid'])->save();
        $fresh = $payment->fresh();
        $this->assertSame(['key' => 'via-service'], $fresh->config);
        $this->assertTrue((bool) $fresh->enable);
        $this->assertSame('svc-uuid', $fresh->uuid);
    }

    // F-P-13-30: Plugin code/type/config/is_enabled are not mass-assignable.
    public function test_plugin_sensitive_fields_not_mass_assignable(): void
    {
        $plugin = new Plugin();
        $plugin->fill([
            'name' => 'P13 Plugin',
            'version' => '1.0.0',
            'code' => 'injected_code',
            'type' => Plugin::TYPE_PAYMENT,
            'config' => '{"key":"should-not-stick"}',
            'is_enabled' => true,
        ]);
        $this->assertSame('P13 Plugin', $plugin->name);
        $this->assertNull($plugin->code);
        $this->assertNull($plugin->type);
        $this->assertNull($plugin->config);
        $this->assertFalse((bool) $plugin->is_enabled);

        $plugin->forceFill([
            'code' => 'svc_code',
            'type' => Plugin::TYPE_PAYMENT,
            'config' => '{"key":"via-service"}',
            'is_enabled' => true,
        ])->save();
        $fresh = $plugin->fresh();
        $this->assertSame('svc_code', $fresh->code);
        $this->assertSame(Plugin::TYPE_PAYMENT, $fresh->type);
        $this->assertSame('{"key":"via-service"}', $fresh->config);
        $this->assertTrue((bool) $fresh->is_enabled);
    }
}
