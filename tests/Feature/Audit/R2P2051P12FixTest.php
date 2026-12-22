<?php

namespace Tests\Feature\Audit;

use App\Http\Middleware\Log1MachineAuth;
use App\Http\Middleware\ServerMachineAuth;
use App\Jobs\EnterpriseDeliveryVerifyJob;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseOrderIntent;
use App\Models\GiftCardCode;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Enterprise\EnterpriseTestCase;

/**
 * R2-P2-051 (panel P-12 singles): F-P-12-01, 06, 08, 29, 37, 38.
 */
class R2P2051P12FixTest extends EnterpriseTestCase
{
    // ---------- F-P-12-01 / F-P-12-06: route-layer machine auth ----------

    public function test_ingest_and_machine_routes_carry_machine_auth_middleware(): void
    {
        // Register the two route classes on a scratch router and
        // inspect the middleware they declare (enumerating the full
        // route table touches Redis-backed settings in this env).
        $router = new \Illuminate\Routing\Router($this->app['events'], $this->app);
        (new \App\Http\Routes\V2\Log1Route)->map($router);
        (new \App\Http\Routes\V2\ServerRoute)->map($router);
        $found = [];
        foreach ($router->getRoutes() as $route) {
            $uri = $route->uri();
            $mw = $route->gatherMiddleware();
            if (in_array($uri, ['diagnostics/log1/ingest', 'diagnostics/logs/ingest'], true)) {
                $this->assertContains(Log1MachineAuth::class, $mw, $uri . ' must carry Log1MachineAuth');
                $found[] = $uri;
            }
            if (str_starts_with($uri, 'server/machine')) {
                $this->assertContains(ServerMachineAuth::class, $mw, $uri . ' must carry ServerMachineAuth');
                $found[] = $uri;
            }
        }
        $this->assertGreaterThanOrEqual(7, count($found));
    }

    public function test_log1_ingest_without_credentials_is_rejected_at_route_layer(): void
    {
        foreach (['/api/v2/diagnostics/log1/ingest', '/api/v2/diagnostics/logs/ingest'] as $path) {
            $this->postJson($path, ['type' => 'diag.m1.v1'])
                ->assertUnauthorized()
                ->assertExactJson(['ack' => false, 'code' => 'INVALID_MACHINE']);
        }
    }

    public function test_server_machine_endpoints_reject_bad_token(): void
    {
        $machine = ServerMachine::create(['name' => 'r2051', 'token' => 'good-token', 'is_active' => true]);
        $this->postJson('/api/v2/server/machine/nodes', ['machine_id' => $machine->id, 'token' => 'wrong'])
            ->assertForbidden();
        $this->postJson('/api/v2/server/machine/nodes', ['machine_id' => $machine->id, 'token' => 'good-token'])
            ->assertOk();
    }

    // ---------- F-P-12-08: delivery verify job retry contract ----------

    public function test_delivery_verify_job_declares_retry_contract_and_failed_alerts(): void
    {
        $job = new EnterpriseDeliveryVerifyJob(1, 1);
        $this->assertSame(3, $job->tries);
        $this->assertGreaterThan(0, $job->timeout);
        $this->assertNotEmpty($job->backoff);

        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);

        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1))->failed(new \RuntimeException('probe boom'));
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)
            ->where('status', EnterpriseInventoryAlert::STATUS_OPEN)->count());

        // A completed delivery must not be flagged by a late failed().
        $intent->forceFill(['status' => EnterpriseOrderIntent::STATUS_DELIVERED])->save();
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1))->failed(new \RuntimeException('late boom'));
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)->count());
    }

    // ---------- F-P-12-29: one OPEN alert per (kit, purpose, type) ----------

    public function test_raise_is_idempotent_and_database_blocks_duplicate_open_alerts(): void
    {
        $a = EnterpriseInventoryAlert::raise(11, 22, EnterpriseInventoryAlert::TYPE_STOCK_LOW, 'first');
        $b = EnterpriseInventoryAlert::raise(11, 22, EnterpriseInventoryAlert::TYPE_STOCK_LOW, 'second');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', 22)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_STOCK_LOW)
            ->where('status', EnterpriseInventoryAlert::STATUS_OPEN)->count());

        // The generated key is set for OPEN rows and NULL once resolved.
        $this->assertNotNull(DB::table('suzu_enterprise_inventory_alerts')->where('id', $a->id)->value('open_unique_key'));
        $a->forceFill(['status' => EnterpriseInventoryAlert::STATUS_RESOLVED])->save();
        $this->assertNull(DB::table('suzu_enterprise_inventory_alerts')->where('id', $a->id)->value('open_unique_key'));

        // After resolution a fresh OPEN alert is allowed again.
        $c = EnterpriseInventoryAlert::raise(11, 22, EnterpriseInventoryAlert::TYPE_STOCK_LOW, 'third');
        $this->assertNotSame($a->id, $c->id);

        // The database itself rejects a second concurrent OPEN row.
        $this->expectException(\Illuminate\Database\QueryException::class);
        EnterpriseInventoryAlert::create([
            'purpose_id' => 11, 'kit_id' => 22,
            'alert_type' => EnterpriseInventoryAlert::TYPE_STOCK_LOW,
            'message' => 'duplicate', 'status' => EnterpriseInventoryAlert::STATUS_OPEN,
        ]);
    }

    // ---------- F-P-12-37: gift card status machine ----------

    public function test_used_code_is_not_available_and_multi_use_stays_open_until_exhausted(): void
    {
        $user = $this->makeUser();
        $code = GiftCardCode::create([
            'template_id' => 1, 'code' => 'GCR2051MULTI', 'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0, 'max_usage' => 2,
        ]);
        $this->assertTrue($code->isAvailable());
        $code->markAsUsed($user);
        $code = $code->fresh();
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $code->status, 'multi-use code must stay redeemable after first use');
        $this->assertTrue($code->isAvailable());
        $code->markAsUsed($user);
        $code = $code->fresh();
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $code->status);
        $this->assertFalse($code->isAvailable());

        $legacy = GiftCardCode::create([
            'template_id' => 1, 'code' => 'GCR2051LEGACY', 'status' => GiftCardCode::STATUS_USED,
            'usage_count' => 0, 'max_usage' => 2,
        ]);
        $this->assertFalse($legacy->isAvailable(), 'a USED code must never report available');
    }

    // ---------- F-P-12-38: gift card entropy ----------

    public function test_generated_codes_carry_128_bit_entropy_and_validate(): void
    {
        $probe = new class extends GiftCardCode {
            public static function rawBytes(): string
            {
                return static::codeRandomBytes();
            }
        };
        $this->assertSame(16, strlen($probe::rawBytes()));

        $code = GiftCardCode::generateCode();
        $this->assertMatchesRegularExpression('/\AGC[0-9A-F]{32}\z/', $code);
        $this->assertTrue(GiftCardCode::validateCodeFormat($code));

        $batchId = GiftCardCode::batchGenerate(1, 32, ['prefix' => 'PROMO-']);
        $codes = GiftCardCode::where('batch_id', $batchId)->pluck('code');
        $this->assertCount(32, $codes->unique());
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/\APROMO-[0-9A-F]{32}\z/', $c);
        }
    }
}
