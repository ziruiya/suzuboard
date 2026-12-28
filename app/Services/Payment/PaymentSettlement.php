<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\OrderReceipt;
use App\Services\OrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Payment\PaymentVerdict as V;
use App\Services\Payment\PaymentReleaseState as State;

final class PaymentSettlement
{
    // Called exclusively under the order row lock. No network I/O here.
    public function settle(Order $order, VerifiedPaymentFact $fact): array
    {
        $state = app(PaymentReleaseStateService::class)->current(true);
        $verdict = $fact->recheck($order);
        $detail = ['state' => $state->value];
        if (in_array($state, [State::OBSERVATION, State::PREPARED], true)) {
            $detail['legacy_would'] = $fact->legacyWould;
        }
        $result = OrderService::PAYMENT_FAILED;
        if (in_array($verdict, [V::VERIFIED, V::VERIFIED_FALLBACK_ATTEMPT], true)) {
            $txn = $fact->upstream_trade_no;
            $key = ['namespace' => $fact->provider_id . ':' . $fact->merchant_id, 'upstream_trade_no' => $txn];
            $binding = DB::table(PaymentEvents::BINDINGS)->where($key)->lockForUpdate()->first();
            $receipt = OrderReceipt::where('callback_no', $txn)->lockForUpdate()->first();
            $other = Order::where('callback_no', $txn)->whereKeyNot($order->id)->lockForUpdate()->first();
            if ($other || ($binding && (int) $binding->order_id !== $order->id)
                || ($receipt && ((int) $receipt->order_id !== $order->id
                    || (int) $receipt->paid_amount_cents !== $fact->amount_cents || $receipt->paid_currency !== 'CNY'))) {
                $verdict = V::REJECTED_DUPLICATE_TXN;
            } elseif ($binding || $receipt || $order->callback_no === $txn) {
                $result = OrderService::PAYMENT_REPLAY;
            } elseif ($state === State::PAUSED_SAFE) {
                // R2-P3-070 (F-P-26-17, partial): the caller-facing
                // result stays PAYMENT_FAILED — that string is the
                // pinned gateway-retry contract (the notify endpoint
                // answers non-success while paused so the gateway /
                // poller retries after the state lifts; see the
                // release-state tests). The pause is distinguished
                // in the event ledger via detail.paused/result_kind
                // and in the alert path via the $paused tuple flag,
                // never by overloading the result string.
                $detail['paused'] = true;
                $detail['result_kind'] = 'paused_safe';
            } elseif ((int) $order->status !== Order::STATUS_PENDING) {
                // callback_no is the receipt ledger's key: the actual upstream transaction
                // obtained by query, never a synthesized polling callback identifier.
                $saved = OrderReceipt::create([
                    'order_id' => $order->id, 'callback_no' => $txn,
                    'paid_amount_cents' => $fact->amount_cents, 'paid_currency' => $fact->currency_contract,
                    'note' => 'Verified additional or late payment for manual reconciliation',
                ]);
                if (!$saved->exists) {
                    throw new \RuntimeException('Receipt save rejected');
                }
                $result = (int) $order->status === Order::STATUS_CANCELLED
                    ? OrderService::PAYMENT_CANCELLED : OrderService::PAYMENT_ALREADY_PAID;
            } else {
                $result = OrderService::PAYMENT_APPLIED;
            }
        }
        PaymentEvents::record($fact, $verdict, $detail + ['result' => $result]);
        if ($result === OrderService::PAYMENT_APPLIED) {
            DB::table(PaymentEvents::BINDINGS)->insert($key + [
                'order_id' => $order->id, 'attempt_id' => $fact->attempt_id,
                'verification_id' => $fact->verification_id, 'created_at' => time(), 'updated_at' => time(),
            ]);
            OrderPaymentAttempt::whereKey($fact->attempt_id)->update(['callback_no' => $txn]);
            $order->status = Order::STATUS_PROCESSING;
            $order->callback_no = $txn;
            $order->paid_at = time();
            if (!$order->save()) {
                throw new \RuntimeException('Payment save rejected');
            }
        }
        return [$result, $verdict, isset($detail['paused'])];
    }

    public function alert(Order $order, VerifiedPaymentFact $fact, string $result, V $verdict, bool $paused): void
    {
        $level = match (true) {
            $verdict === V::REJECTED_DUPLICATE_TXN,
            $verdict === V::REJECTED_NOT_FOUND && $fact->source === PaymentSource::CALLBACK_QUERY => 'critical',
            $paused, $result === OrderService::PAYMENT_CANCELLED => 'high',
            $result === OrderService::PAYMENT_ALREADY_PAID,
            $result === OrderService::PAYMENT_APPLIED && $verdict === V::VERIFIED_FALLBACK_ATTEMPT => 'medium',
            default => null,
        };
        if ($verdict === V::UNVERIFIED_PENDING) {
            $events = DB::table(PaymentEvents::TABLE)->where('verdict', $verdict->value);
            if ((clone $events)->where('order_id', $order->id)->count() >= 3
                || $events->where('verified_at', '>=', time() - 600)->count() >= 10) {
                $level = 'high';
            }
        }
        if ($level && $verdict === V::UNVERIFIED_PENDING) {
            // UNVERIFIED_PENDING is a standing condition, not an event:
            // once the threshold above is met it stays met on every
            // 5-minute poll, so without a cap the identical alert would
            // be re-sent indefinitely (2026-12-28 alert-spam incident,
            // orders 744/745). Cap it at one alert per order per 6
            // hours. The claim is atomic (Cache::add), so concurrent
            // settlers cannot both pass; other verdicts are not capped.
            if (!Cache::add('payalert:up:' . $order->id, 1, now()->addHours(6))) {
                return;
            }
        }
        if ($level) {
            $reason = $paused ? 'PAUSED_SAFE' : $result;
            $pid = $fact->merchant_id ?? $fact->detail['query_pid'];
            $txn = $fact->upstream_trade_no ?? $fact->detail['reported_txn'] ?? '-';
            app(PaymentSecurityAlertService::class)->send($level,
                "$reason {$verdict->value} order={$order->trade_no} merchant=$pid txn=$txn");
        }
    }
}
