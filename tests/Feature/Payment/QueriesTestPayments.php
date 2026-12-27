<?php

namespace Tests\Feature\Payment;

use App\Models\{Order, OrderPaymentAttempt, Payment, Plugin};
use App\Services\{OrderService, PaymentService};
use App\Services\Payment\{PaymentSource, PaymentSecretStore, VerifiedPaymentFact};
use App\Services\Plugin\PluginManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

trait QueriesTestPayments
{
    /**
     * F-TP-14-28: gateway selection must follow the test's intent, not
     * database insertion order. An explicit id wins, then the order's
     * own payment_id, then a single unambiguous gateway row; anything
     * else fails loudly instead of silently testing the wrong gateway.
     */
    private function resolveGateway(?int $paymentId, Order $order): Payment
    {
        if ($paymentId !== null) {
            return Payment::findOrFail($paymentId);
        }
        if ($order->payment_id) {
            return Payment::findOrFail($order->payment_id);
        }
        $ids = Payment::query()->pluck('id')->all();
        if (count($ids) !== 1) {
            throw new \LogicException(
                'QueriesTestPayments: gateway selection is ambiguous (' . count($ids)
                . ' gateways, order has no payment_id); pass an explicit payment id.'
            );
        }
        return Payment::findOrFail($ids[0]);
    }

    private function fakeQuery(Order $order, array $params, ?int $paymentId = null): void
    {
        $payment = Payment::firstOrFail();
        if ($order->exists) {
            OrderPaymentAttempt::firstOrCreate(['order_id' => $order->id, 'payment_id' => $this->resolveGateway($paymentId, $order)->id],
                ['payable_cents' => $order->total_amount + $order->handling_amount]);
        }
        $this->expectQueryFor($payment, $order->trade_no);
        if (!$this->queryFaked) {
            $this->queryFaked = true;
            Http::fake(function (Request $request) {
                if ($mismatch = $this->validateQueryRequest($request)) {
                    return $this->queryMismatchResponse($mismatch);
                }
                // Simultaneous callbacks can observe distinct upstream receipts.
                $params = $this->responses[request()->input('trade_no')] ?? $this->lastResponse;
                return Http::response(['code' => 1, 'status' => '1'] + $params);
            });
        }
        $this->responses[$params['trade_no']] = $this->lastResponse = $params;
    }

    private bool $queryFaked = false;
    private array $responses = [];
    private array $lastResponse = [];

    // F-TP-14-27: the fake upstream must not replay a "paid" response
    // unconditionally. The EPay query request is constructed by production
    // code (Plugin::queryOrder) as GET {config url}/api.php with
    // act=order, pid, key and out_trade_no; if any of those is wrong the
    // real upstream would not return this order's paid receipt, so the
    // fake answers "not found" instead. Expectations are derived from the
    // gateway's stored config (the same source PaymentService reads), not
    // from the request under test, so a construction regression in the
    // plugin (wrong pid/key/order number, wrong endpoint) now fails the
    // positive verification cases instead of passing silently.
    private array $expectedQuery = [];
    private array $expectedOutTradeNos = [];
    private array $queryRequestMismatches = [];

    private function expectQueryFor(Payment $payment, string $outTradeNo): void
    {
        $config = PaymentSecretStore::config($payment->makeVisible('config')->toArray()['config'] ?? []);
        $key = $config['key'] ?? null;
        if (isset($config['key_secret_ref'])) {
            $key = app(PaymentSecretStore::class)->read($config['key_secret_ref'])['key'] ?? null;
        }
        $this->expectedQuery = [
            'pid' => (string) ($config['pid'] ?? ''),
            'key' => $key === null ? null : (string) $key,
            'url' => (string) ($config['url'] ?? ''),
        ];
        $this->expectedOutTradeNos[$outTradeNo] = true;
    }

    private function validateQueryRequest(Request $request): ?string
    {
        $data = $request->data();
        $problems = [];
        if (($data['act'] ?? null) !== 'order') {
            $problems[] = 'act';
        }
        if (!isset($data['pid']) || (string) $data['pid'] !== $this->expectedQuery['pid']) {
            $problems[] = 'pid';
        }
        if ($this->expectedQuery['key'] === null
            ? isset($data['key'])
            : (!isset($data['key']) || (string) $data['key'] !== $this->expectedQuery['key'])) {
            $problems[] = 'key';
        }
        if (!isset($data['out_trade_no']) || !isset($this->expectedOutTradeNos[(string) $data['out_trade_no']])) {
            $problems[] = 'out_trade_no';
        }
        if (strtok($request->url(), '?') !== rtrim($this->expectedQuery['url'], '/') . '/api.php') {
            $problems[] = 'url';
        }
        if ($problems === []) {
            return null;
        }
        $mismatch = implode(',', $problems);
        $this->queryRequestMismatches[] = $mismatch;
        return $mismatch;
    }

    private function queryMismatchResponse(string $mismatch)
    {
        // Mirror a real upstream refusing the malformed query: no paid
        // receipt is issued, so VerifiedPaymentFact lands on
        // REJECTED_NOT_FOUND and the order cannot complete.
        return Http::response(['code' => -1, 'status' => '0',
            'msg' => 'fake upstream rejected query request: ' . $mismatch]);
    }

    private function callHandle(Order $order, string $callbackNo, array $verify, ?int $paymentId = null): bool
    {
        $payment = $this->resolveGateway($paymentId, $order);
        // F-TP-14-29: only substitute the fixture config when the stored
        // config lacks the keys the query path needs; a complete stored
        // config must be exercised as stored, otherwise config parsing
        // regressions are invisible to every callHandle-driven test.
        $stored = is_array($payment->config) ? $payment->config : [];
        if (!isset($stored['pid'], $stored['url'], $stored['key'])) {
            $payment->config = ['pid' => '1001', 'type' => 'alipay', 'url' => 'https://example.test', 'key' => 'fiction'];
            $payment->save();
        }
        // R3 (F3/F5 adjudication): the expected query must be derived
        // from the EFFECTIVE config the query path will use. Snapshotting
        // it before the substitution above read the pre-substitution
        // (possibly empty) stored config, so every callHandle case whose
        // gateway row carried an incomplete config failed validation
        // with pid/key/url mismatches against a correctly built request.
        $this->expectQueryFor($payment, $order->trade_no);
        OrderPaymentAttempt::firstOrCreate(['order_id' => $order->id, 'payment_id' => $payment->id],
            ['payable_cents' => $order->total_amount + $order->handling_amount]);
        if (!$this->queryFaked) {
            Plugin::forceCreate(['name' => 'EPay', 'code' => 'epay', 'version' => '1.0.0',
                'is_enabled' => true, 'type' => Plugin::TYPE_PAYMENT]);
            $manager = app(PluginManager::class);
            (new \ReflectionProperty($manager, 'pluginsInitialized'))->setValue($manager, false);
            $manager->initializeEnabledPlugins();
            Http::fake(function (Request $request) {
                if ($mismatch = $this->validateQueryRequest($request)) {
                    return $this->queryMismatchResponse($mismatch);
                }
                return Http::response($this->lastResponse);
            });
            $this->queryFaked = true;
        }
        $this->lastResponse = [
            'code' => 1, 'status' => '1', 'pid' => '1001', 'type' => 'alipay',
            'trade_no' => $callbackNo, 'out_trade_no' => $order->trade_no,
            'money' => isset($verify['paid_amount_cents']) ? number_format($verify['paid_amount_cents'] / 100, 2, '.', '') : null,
        ];
        $fact = VerifiedPaymentFact::query($order, new PaymentService('EPay', $payment->id),
            PaymentSource::CALLBACK_QUERY, $verify);
        try {
            return (new OrderService($order))->applyVerifiedPayment($fact) !== OrderService::PAYMENT_FAILED;
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'Receipt save rejected') {
                throw $e;
            }
            return false;
        }
    }
}
