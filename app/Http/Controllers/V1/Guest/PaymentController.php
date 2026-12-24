<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Services\AppRateLimitService;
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
     * parameters grant nothing and are never even read here:
     * entitlement is decided exclusively by the notify path with
     * independent verification. This endpoint only makes the landing
     * visible in our logs and renders a standalone result page.
     *
     * RETURN-HOSTFIX-20261221: the page's home-button base is the
     * checkout origin recorded on the payment attempt (see
     * PaymentService::rememberReturnOrigin), NOT the arrival host —
     * requests fronted by the Bunny zones arrive with a pinned Host
     * header naming a fronting distribution name, so the arrival
     * host would send buyers to a name they did not pay from. The
     * recorded origin is used only when it is bound to THIS payment
     * instance (the uuid must resolve to the attempt's payment) and
     * passes the strict
     * origin shape check; any doubt falls back to the arrival host,
     * which is the correct behaviour for directly-served names.
     *
     * RETURN-PAGE-20261221 (user direction): the landing no longer
     * 302-bounces into the SPA. It renders a standalone result page
     * whose state comes ONLY from the order row read server-side:
     * paid -> "付款成功"; not yet confirmed (the notify can lag a
     * few seconds) -> "正在确认付款结果" with a meta-refresh while
     * the order is still pending. A prominent "返回主页" button
     * links to the home page of the name the buyer paid from.
     */
    public function paymentReturn($method, $uuid, $tradeNo, Request $request)
    {
        $validTradeNo = is_string($tradeNo) && preg_match('/^[A-Za-z0-9]{1,64}$/', $tradeNo);
        // F-P-04-08: bound the unauthenticated order-status oracle:
        // per-IP+trade_no budget (auto-refresh of a pending order
        // stays well inside it).
        if ($validTradeNo && !app(AppRateLimitService::class)->attempt(
            'PAYMENT_RETURN_RATE_LIMIT', (string) $request->ip() . '|' . $tradeNo, 600, 3600)) {
            return response('Too Many Requests', 429)->header('Content-Type', 'text/plain');
        }
        $origin = $validTradeNo ? $this->storedReturnOrigin($uuid, $tradeNo) : null;
        // F-P-04-07: never build the home link from the request Host
        // header when no stored origin exists; fall back to the
        // configured app origin, else a relative home link.
        $base = $origin ?? $this->configuredOrigin() ?? '';
        $order = $validTradeNo ? Order::where('trade_no', $tradeNo)->first() : null;
        $paid = $order !== null && (!empty($order->paid_at) || in_array(
            (int) $order->status,
            [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED],
            true
        ));
        Log::info('payment return landing', [
            'method' => $method,
            'trade_no' => $tradeNo,
            'host' => $request->getHost(),
            'origin_source' => $origin !== null ? 'checkout' : 'arrival',
            'order_state' => $paid ? 'paid' : 'confirming',
        ]);
        $autoRefresh = !$paid && $order !== null
            && (int) $order->status === Order::STATUS_PENDING;
        return response($this->paymentResultHtml($base . '/', $paid, $autoRefresh), 200)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache');
    }

    /**
     * RETURN-PAGE-20261221: the standalone payment result page.
     * Server-rendered, no SPA assets: a status mark, one line of
     * copy and the home button. $homeUrl is an origin + '/' that has
     * already passed the stored-origin check or is the arrival host.
     */
    private function paymentResultHtml(string $homeUrl, bool $paid, bool $autoRefresh): string
    {
        $home = e($homeUrl);
        $refresh = $autoRefresh ? '<meta http-equiv="refresh" content="5">' : '';
        if ($paid) {
            $markClass = 'paid';
            $mark = '✓';
            $heading = '付款成功';
            $note = '您的订单已确认，请返回主页查看订单状态。';
        } else {
            $markClass = 'pending';
            $mark = '…';
            $heading = '正在确认付款结果';
            $note = '我们正在与支付渠道确认这笔付款，确认完成后订单会自动生效。如已完成付款，请稍候片刻，本页会自动刷新；也可以返回主页查看订单状态。';
        }
        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{$refresh}
<title>付款结果</title>
<style>
  body { margin: 0; background: #f7f7f8; font-family: -apple-system, "PingFang SC", "Microsoft YaHei", sans-serif; color: #1a1a1a; }
  .card { max-width: 420px; margin: 12vh auto 0; background: #fff; border-radius: 14px; padding: 40px 28px 32px; text-align: center; box-shadow: 0 2px 16px rgba(0,0,0,.06); }
  .mark { width: 72px; height: 72px; margin: 0 auto 20px; border-radius: 50%; font-size: 36px; line-height: 72px; color: #fff; }
  .mark.paid { background: #F39800; }
  .mark.pending { background: #c8c8cc; }
  h1 { font-size: 26px; margin: 0 0 12px; }
  p { font-size: 15px; line-height: 1.6; color: #555; margin: 0 0 28px; }
  a.home { display: block; background: #F39800; color: #201609; font-size: 17px; font-weight: 700; text-decoration: none; padding: 14px 0; border-radius: 10px; }
</style>
</head>
<body>
  <main class="card">
    <div class="mark {$markClass}">{$mark}</div>
    <h1>{$heading}</h1>
    <p>{$note}</p>
    <a class="home" href="{$home}">返回主页</a>
  </main>
</body>
</html>
HTML;
    }

    /**
     * RETURN-HOSTFIX-20261221: look up the checkout origin recorded
     * for this exact payment attempt. The uuid in the path must
     * resolve to the payment instance that issued the attempt — a
     * forged uuid resolves to nothing, another payment's uuid
     * resolves to a different payment id and matches no attempt, and
     * both fall back to null (arrival host). The recorded value is
     * returned verbatim only if it passes the strict origin check.
     */
    private function configuredOrigin(): ?string
    {
        foreach ([admin_setting('app_url'), config('app.url')] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $parts = parse_url($candidate);
                if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
                    return $parts['scheme'] . '://' . $parts['host']
                        . (isset($parts['port']) ? ':' . $parts['port'] : '');
                }
            }
        }
        return null;
    }

    private function storedReturnOrigin($uuid, string $tradeNo): ?string
    {
        try {
            if (!is_string($uuid) || $uuid === '') {
                return null;
            }
            $paymentId = Payment::where('uuid', $uuid)->value('id');
            if (!$paymentId) {
                return null;
            }
            $orderId = Order::where('trade_no', $tradeNo)->value('id');
            if (!$orderId) {
                return null;
            }
            $origin = OrderPaymentAttempt::where('order_id', $orderId)
                ->where('payment_id', $paymentId)
                ->whereNotNull('return_origin')
                ->latest('id')
                ->value('return_origin');
            return OrderPaymentAttempt::isValidReturnOrigin($origin) ? $origin : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function handle(PaymentService $gateway, array $verify): bool
    {
        $order = Order::where('trade_no', $verify['trade_no'])->first();
        if (!$order) {
            Log::warning('payment notify order not found', [
                'trade_no' => $verify['trade_no'] ?? null, 'callback_no' => $verify['callback_no'] ?? null,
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
