<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\V2\Admin\{OrderController, PaymentController};
use App\Models\{Order, OrderPaymentAttempt, Payment, User};
use App\Services\Payment\{PaymentEvents, PaymentSecretException, PaymentSecretStore};
use App\Services\PaymentService;
use App\Services\Plugin\{AbstractPlugin, PluginManager};
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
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
        $this->payment->forceFill(['enable' => false])->save();
        // DB-08: payment admin endpoints via the real admin route +
        // 'admin' middleware with a Sanctum administrator (created by
        // actingAdmin() below); direct controller calls are gone.
        // R2-P3-050 (F-P-07-16) contract sync: show now requires
        // confirm=true like every other admin write; opt in below.
        $this->actingAdmin();
        $this->assertSame(400, $this->postJson($this->adminPath('/payment/show'), ['id' => $this->payment->id, 'confirm' => true])->getStatusCode());
        $this->payment->forceFill(['config' => ['verification_review_ref' => 'review-1']])->save();
        $this->assertSame(200, $this->postJson($this->adminPath('/payment/show'), ['id' => $this->payment->id, 'confirm' => true])->getStatusCode());
        $this->notifyGateway()->assertStatus(400);
        Http::assertNothingSent();
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'NO_INDEPENDENT_VERIFICATION']);
        $this->expectException(\App\Exceptions\ApiException::class);
        (new PaymentService('EPay', $this->payment->id))->queryOrder('blocked');
    }

    public function test_reference_missing_never_falls_back(): void
    {
        $this->payment->forceFill(['config' => ['key_secret_ref' => '../unknown', 'key' => 'old-test-value']])->save();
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
            $this->actingAdmin();
            $fetch = $this->getJson($this->adminPath('/payment/fetch'))->assertOk()->getContent();
            $this->assertStringNotContainsString($this->epayGatewayKey(), $fetch);
            $this->assertStringContainsString(substr(hash('sha256', $this->epayGatewayKey()), 0, 8), $fetch);
            $this->assertSame('', (new PaymentService('EPay', $this->payment->id))->form()['key']['value']);
            $versionAfterFirstSave = null;
            foreach (['fictional-new', '', 'fictional-rotated'] as $key) {
                $res = $this->postJson($this->adminPath('/payment/save'), [
                    'id' => $this->payment->id, 'payment' => 'EPay', 'name' => 'test',
                    'config' => ['key_secret_ref' => 'demo', 'key' => $key, 'pid' => '1001', 'url' => 'https://example.test'],
                ]);
                $this->assertSame(200, $res->getStatusCode());
                $this->assertArrayNotHasKey('key', $this->payment->fresh()->config);
                // F-TP-14-06: pin the rotation semantics relatively --
                // a non-empty save rotates exactly once, an empty save
                // keeps the stored key and does not rotate -- instead of
                // the absolute version number, whose starting value is a
                // secret-store counting detail.
                $stored = app(PaymentSecretStore::class)->read('demo');
                if ($key === 'fictional-new') {
                    $versionAfterFirstSave = $stored['version'];
                } elseif ($key === '') {
                    $this->assertSame('fictional-new', $stored['key']);
                    $this->assertSame($versionAfterFirstSave, $stored['version']);
                } else {
                    $this->assertSame('fictional-rotated', $stored['key']);
                    $this->assertSame($versionAfterFirstSave + 1, $stored['version']);
                }
            }
            $path = storage_path('secrets/fiction.json');
            $this->assertSame(0600, fileperms($path) & 0777);
            $fetch = $this->getJson($this->adminPath('/payment/fetch'))->assertOk()->getContent();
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

    private ?\App\Models\User $adminUser = null;

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    private function actingAdmin(): \App\Models\User
    {
        if ($this->adminUser === null) {
            $this->adminUser = $this->makeUser([
                'email' => 'gov-admin-' . uniqid() . '@example.com',
                'uuid' => '00000000-0000-0000-0000-' . bin2hex(random_bytes(6)),
                'token' => bin2hex(random_bytes(16)),
                'is_admin' => 1,
            ]);
        }
        Sanctum::actingAs($this->adminUser);
        return $this->adminUser;
    }

    public function test_admin_payment_and_paid_routes_reject_non_admin_and_anonymous(): void
    {
        // DB-08 regression: previously this file demonstrated a
        // non-admin buyer completing manual paid() by direct call.
        // Through the real route the same identity must be rejected.
        $this->postJson($this->adminPath('/payment/show'), ['id' => $this->payment->id])->assertForbidden();
        $this->postJson($this->adminPath('/order/paid'), ['trade_no' => $this->order->trade_no, 'note' => 'x'])->assertForbidden();
        Sanctum::actingAs($this->buyer);
        $this->postJson($this->adminPath('/payment/show'), ['id' => $this->payment->id])->assertForbidden();
        $this->postJson($this->adminPath('/order/paid'), ['trade_no' => $this->order->trade_no, 'note' => 'x'])->assertForbidden();
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
    }

    public function test_manual_note_and_monthly_split(): void
    {
        $admin = $this->actingAdmin();
        foreach ([null, '  '] as $note) {
            $this->assertSame(400, $this->postJson($this->adminPath('/order/paid'), ['trade_no' => $this->order->trade_no, 'note' => $note])->getStatusCode());
            $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        }
        $this->assertSame(200, $this->postJson($this->adminPath('/order/paid'), ['trade_no' => $this->order->trade_no, 'note' => 'test reconciliation'])->getStatusCode());
        $detail = json_decode(DB::table(PaymentEvents::TABLE)->where('verdict', 'MANUAL_PAID')->value('detail'), true);
        $this->assertSame($admin->id, $detail['admin_id']);
        $this->order = $this->newOrder();
        $this->notifyGateway()->assertOk();
        $this->order = $this->newOrder();
        OrderPaymentAttempt::create(['order_id' => $this->order->id, 'payment_id' => $this->payment->id, 'payable_cents' => 3000]);
        // R3 adjudication (test-side pin): the fallback scenario is
        // "the paid amount matches an EARLIER attempt, not the latest
        // one". The DB-06 fake derives its amount from the latest
        // attempt, which would silently re-aim this scenario at the
        // 3000 attempt and classify VERIFIED; pin the upstream amount
        // to the original attempt's 29.00 (the baseline fake's frozen
        // amount) via the reply override the fake honours first.
        $this->reply = ['money' => '29.00'];
        $this->notifyGateway()->assertOk();
        $this->reply = [];
        $balance = $this->newOrder();
        $balance->forceFill(['status' => Order::STATUS_COMPLETED, 'paid_at' => time(), 'callback_no' => $balance->trade_no])->save();
        Artisan::call('payment:monthly-report ' . date('Y-m'));
        $output = Artisan::output();
        $this->assertStringContainsString('test reconciliation', $output);
        // F-TP-14-05: decode the totals through the report's own header
        // row instead of pinning the two literal CSV lines. Column order
        // and additional columns are presentation details; the per-verdict
        // counts are the reconciliation semantics being pinned.
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        $totals = [];
        foreach ($lines as $i => $line) {
            $cells = str_getcsv($line);
            if (in_array('VERIFIED', $cells, true) && in_array('MANUAL_PAID', $cells, true)) {
                $counts = str_getcsv($lines[$i + 1] ?? '');
                $totals = array_combine($cells, array_map('intval', $counts));
                break;
            }
        }
        $expected = ['VERIFIED' => 1, 'VERIFIED_FALLBACK_ATTEMPT' => 1, 'MANUAL_PAID' => 1, 'E3' => 1, 'UNKNOWN' => 0];
        $actual = array_intersect_key($totals, $expected);
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    public function test_fixture_make_user_creates_distinct_users_without_overrides(): void
    {
        // F-TP-14-03 regression: setUp already created one bare user
        // ($this->buyer); two more bare calls must not collide on the
        // unique email/uuid/token columns.
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->assertNotSame($a->email, $b->email);
        $this->assertNotSame($a->uuid, $b->uuid);
        $this->assertNotSame($a->token, $b->token);
        $this->assertSame(3, User::count());
    }
}
