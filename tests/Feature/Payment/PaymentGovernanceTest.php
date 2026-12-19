<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\V2\Admin\{OrderController, PaymentController};
use App\Models\{Order, OrderPaymentAttempt, Payment};
use App\Services\Payment\{PaymentEvents, PaymentSecretException, PaymentSecretStore};
use App\Services\PaymentService;
use App\Services\Plugin\{AbstractPlugin, PluginManager};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, DB, File, Http};

class PaymentGovernanceTest extends VerificationCase
{
    public function test_plugin_gate_even_when_reviewed(): void
    {
        $plugin = new class('epay') extends AbstractPlugin {
            public function notify($params): array
            {
                return ['trade_no' => $params['out_trade_no'], 'callback_no' => 'unverified'];
            }
        };
        $manager = app(PluginManager::class);
        (new \ReflectionProperty($manager, 'loadedPlugins'))->setValue($manager, ['epay' => $plugin]);
        $this->payment->update(['enable' => false]);
        $admin = new PaymentController();
        $request = Request::create('/', 'POST', ['id' => $this->payment->id]);
        $this->assertSame(400, $admin->show($request)->getStatusCode());
        $this->payment->update(['config' => ['verification_review_ref' => 'review-1']]);
        $this->assertSame(200, $admin->show($request)->getStatusCode());
        $this->notifyGateway()->assertStatus(400);
        Http::assertNothingSent();
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'NO_INDEPENDENT_VERIFICATION']);
        $this->expectException(\App\Exceptions\ApiException::class);
        (new PaymentService('EPay', $this->payment->id))->queryOrder('blocked');
    }

    public function test_reference_missing_never_falls_back(): void
    {
        $this->payment->update(['config' => ['key_secret_ref' => '../unknown', 'key' => 'old-test-value']]);
        try {
            new PaymentService('EPay', $this->payment->id);
            $this->fail('Reference must fail closed');
        } catch (PaymentSecretException) {
            $this->assertStringContainsString('[high]', end($this->alerts));
        }
    }

    public function test_fingerprint_rotation_and_write_only_key(): void
    {
        $base = storage_path('tmp/payment-' . bin2hex(random_bytes(6)));
        $original = storage_path();
        File::makeDirectory($base . '/secrets', 0700, true);
        $this->app->useStoragePath($base);
        config(['payment-secrets' => ['demo' => 'fiction.json', 'escape' => '../bad']]);
        admin_setting(['app_url' => 'https://example.test']);
        try {
            $controller = new PaymentController();
            $fetch = $controller->fetch()->getContent();
            $this->assertStringNotContainsString('epay-secret', $fetch);
            $this->assertStringContainsString(substr(hash('sha256', 'epay-secret'), 0, 8), $fetch);
            $this->assertSame('', (new PaymentService('EPay', $this->payment->id))->form()['key']['value']);
            foreach (['fictional-new', '', 'fictional-rotated'] as $key) {
                $res = $controller->save(Request::create('/', 'POST', [
                    'id' => $this->payment->id, 'payment' => 'EPay', 'name' => 'test',
                    'config' => ['key_secret_ref' => 'demo', 'key' => $key, 'pid' => '1001', 'url' => 'https://example.test'],
                ]));
                $this->assertSame(200, $res->getStatusCode());
                $this->assertArrayNotHasKey('key', $this->payment->fresh()->config);
            }
            $path = storage_path('secrets/fiction.json');
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(2, app(PaymentSecretStore::class)->read('demo')['version']);
            $fetch = $controller->fetch()->getContent();
            $this->assertStringNotContainsString('fictional-rotated', $fetch);
            $this->assertStringContainsString(substr(hash('sha256', 'fictional-rotated'), 0, 8), $fetch);
            $this->fact();
            Http::assertSent(fn ($request) => $request['key'] === 'fictional-rotated');
            file_put_contents($path, 'invalid');
            foreach (['demo', 'escape'] as $ref) {
                try {
                    app(PaymentSecretStore::class)->read($ref);
                    $this->fail('Malformed secret accepted');
                } catch (PaymentSecretException) {
                    $this->assertStringContainsString('[high]', end($this->alerts));
                }
            }
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($base);
        }
    }

    public function test_manual_note_and_monthly_split(): void
    {
        $controller = new OrderController();
        foreach ([null, '  '] as $note) {
            $request = Request::create('/', 'POST', ['trade_no' => $this->order->trade_no, 'note' => $note]);
            $this->assertSame(400, $controller->paid($request)->getStatusCode());
            $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        }
        $request->merge(['note' => 'test reconciliation']);
        $request->setUserResolver(fn () => $this->buyer);
        $this->assertSame(200, $controller->paid($request)->getStatusCode());
        $detail = json_decode(DB::table(PaymentEvents::TABLE)->where('verdict', 'MANUAL_PAID')->value('detail'), true);
        $this->assertSame($this->buyer->id, $detail['admin_id']);
        $this->order = $this->newOrder();
        $this->notifyGateway()->assertOk();
        $this->order = $this->newOrder();
        OrderPaymentAttempt::create(['order_id' => $this->order->id, 'payment_id' => $this->payment->id, 'payable_cents' => 3000]);
        $this->notifyGateway()->assertOk();
        $balance = $this->newOrder();
        $balance->forceFill(['status' => Order::STATUS_COMPLETED, 'paid_at' => time(), 'callback_no' => $balance->trade_no])->save();
        Artisan::call('payment:monthly-report ' . date('Y-m'));
        $output = Artisan::output();
        $this->assertStringContainsString('test reconciliation', $output);
        $this->assertStringContainsString('VERIFIED,VERIFIED_FALLBACK_ATTEMPT,MANUAL_PAID,E3', $output);
        $this->assertStringContainsString('1,1,1,1,0', $output);
    }
}
