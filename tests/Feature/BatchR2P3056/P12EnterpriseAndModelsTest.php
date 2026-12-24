<?php

namespace Tests\Feature\BatchR2P3056;

use App\Jobs\EnterpriseDeliveryVerifyJob;
use App\Models\AdminAuditLog;
use App\Models\AdminTotpCredential;
use App\Models\AdminTotpRecoveryCode;
use App\Models\CommissionLog;
use App\Models\CommissionWithdrawal;
use App\Models\Coupon;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterprisePurpose;
use App\Models\GiftCardCode;
use App\Models\User;
use App\Services\Auth\TotpService;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Enterprise\EnterpriseTestCase;
use Tests\TestCase;

/**
 * R2-P3-056 (P-12 singles): enterprise + model-layer regressions for
 * F-P-12-09/23/24/25/26/27/28/30/32/35/39/40/41.
 */
class P12EnterpriseAndModelsTest extends EnterpriseTestCase
{
    public function test_delivery_job_tolerates_health_result_without_ok_key(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        $healthMock = \Mockery::mock(EnterpriseInventoryHealthService::class);
        // No 'ok' key at all: previously an undefined-key ErrorException.
        $healthMock->shouldReceive('verifyDelivery')->andReturn(['checks' => []]);

        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1))->handle($healthMock);

        // Treated as a failure result: retry chain advances, intent stays RESERVED.
        Queue::assertPushed(EnterpriseDeliveryVerifyJob::class, fn ($job) => $job->attempt === 2);
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $intent->fresh()->status);
    }

    public function test_kit_status_guard_scoped_bypass_blocks_unregistered_kit(): void
    {
        $kitA = $this->buildReadyKit();
        $kitB = $this->buildReadyKit();
        $thrown = false;
        EnterpriseInventoryKit::bypassStatusGuardFor($kitA);
        try {
            EnterpriseInventoryKit::withoutStatusGuard(function () use ($kitA, $kitB) {
                $kitA->status = EnterpriseInventoryKit::STATUS_HELD;
                $kitA->save();
                // A different kit changed inside the same window must NOT pass.
                $kitB->status = EnterpriseInventoryKit::STATUS_HELD;
                $kitB->save();
            });
        } catch (\RuntimeException $e) {
            $thrown = true;
        } finally {
            EnterpriseInventoryKit::clearStatusGuardBypassFor($kitA);
        }
        $this->assertTrue($thrown, 'unregistered kit must be blocked even inside a bypass window');
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kitA->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kitB->fresh()->status);
    }

    public function test_purpose_blueprint_complete_fails_loudly_on_malformed_evaluator_result(): void
    {
        $stub = \Mockery::mock(\App\Services\Enterprise\EnterpriseBlueprintEvaluator::class);
        $stub->shouldReceive('evaluate')->andReturn(['unexpected' => []]);
        $this->app->instance(\App\Services\Enterprise\EnterpriseBlueprintEvaluator::class, $stub);
        $this->expectException(\UnexpectedValueException::class);
        $this->purpose->blueprintComplete();
    }
}
