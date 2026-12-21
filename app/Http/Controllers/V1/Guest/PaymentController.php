<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Payment\{PaymentEvents, PaymentSource, PaymentVerdict, VerifiedPaymentFact};
use App\Services\Plugin\HookManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            $gateway = new PaymentService($method, null, $uuid);
            $verify = $gateway->notify($request->input());
            $provider = ['provider_id' => $gateway->identity()['id']];
            if (!$verify) {
                try {
                    PaymentEvents::append(null, PaymentSource::CALLBACK_QUERY,
                        PaymentVerdict::REJECTED_SIGNATURE->value, [], $provider, $request->input());
                } catch (\Throwable) {
                    Log::error('Could not record payment signature failure');
                }
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            HookManager::call('payment.notify.verified', $verify);
            if (!$gateway->supportsIndependentVerification()) {
                PaymentEvents::append(is_array($verify) ? Order::where('trade_no', $verify['trade_no'] ?? null)->value('id') : null,
                    PaymentSource::CALLBACK_QUERY, 'NO_INDEPENDENT_VERIFICATION',
                    ['kind' => 'unsupported_plugin'], $provider, $request->input());
                return $this->fail([400, 'Independent verification unavailable']);
            }
            if (!is_array($verify) || !$this->handle($gateway, $verify + $request->only('type'))) {
                return $this->fail([400, 'handle error']);
            }
            return $verify['custom_result'] ?? 'success';
        } catch (\Throwable $e) {
            Log::error('Payment notification failed', ['exception' => $e::class]);
            return $this->fail([500, 'fail']);
        }
    }

    /**
     * Browser return landing for gateway payments (RETURN-20261221).
     *
     * The gateway sends the buyer's browser here after payment, with
     * its signed result parameters in the query string. Those
     * parameters grant nothing: entitlement is decided exclusively by
     * the notify path with independent verification. This endpoint
     * only makes the landing visible in our logs and hands the
     * browser a clean SPA order-page URL on the very origin the
     * request arrived on (the distribution name the user paid from).
     */
    public function paymentReturn($method, $uuid, $tradeNo, Request $request)
    {
        Log::info('payment return landing', [
            'method' => $method,
            'trade_no' => $tradeNo,
            'host' => $request->getHost(),
        ]);
        $target = '/#/dashboard';
        if (is_string($tradeNo) && preg_match('/^[A-Za-z0-9]{1,64}$/', $tradeNo)) {
            $target = '/#/order/' . $tradeNo;
        }
        return redirect()->away($request->getSchemeAndHttpHost() . $target);
    }

    private function handle(PaymentService $gateway, array $verify): bool
    {
        $order = Order::where('trade_no', $verify['trade_no'])->first();
        if (!$order) {
            Log::warning('payment notify order not found', [
                'trade_no' => $verify['trade_no'], 'callback_no' => $verify['callback_no'],
                'payment_id' => $gateway->identity()['id'],
            ]);
            PaymentEvents::append(null, PaymentSource::CALLBACK_QUERY,
                PaymentVerdict::REJECTED_ORDER_BINDING->value, [], ['provider_id' => $gateway->identity()['id']], $verify);
            return false;
        }
        $fact = VerifiedPaymentFact::query($order, $gateway, PaymentSource::CALLBACK_QUERY, $verify);
        $service = new OrderService($order);
        $result = $service->applyVerifiedPayment($fact);
        if ($result === OrderService::PAYMENT_APPLIED) {
            HookManager::call('payment.notify.success', $service->order);
        }
        return $result !== OrderService::PAYMENT_FAILED;
    }
}
