<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Utils\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\Payment\PaymentVerdict as V;

final readonly class VerifiedPaymentFact
{
    public string $currency_contract;
    public string $verification_id;
    public int $verified_at;
    public int $provider_id;

    private function __construct(
        public int $order_id,
        public ?int $attempt_id,
        public ?string $merchant_id,
        public ?string $upstream_trade_no,
        public ?string $channel_type,
        public ?int $amount_cents,
        public PaymentSource $source,
        public V $verdict,
        public string $raw_digest,
        public array $detail,
        private string $tradeNo,
        private array $identity,
        public bool $legacyWould,
    ) {
        $this->currency_contract = 'CNY';
        $this->verification_id = (string) Str::uuid();
        $this->verified_at = time();
        $this->provider_id = $identity['id'];
    }

    public static function query(Order $order, PaymentService $gateway, PaymentSource $source,
        array $callback = []): self
    {
        $identity = $gateway->identity();
        $attempts = OrderPaymentAttempt::where('order_id', $order->id)->latest('id')->get();
        $raw = $gateway->queryOrder($order->trade_no);
        [$verdict, $attempt, $count] = self::evaluate($order, $identity, $raw, $callback, $attempts);
        $detail = [
            'query_pid' => $identity['pid'], 'reported_txn' => $callback['callback_no'] ?? null,
            'currency_source' => 'contract',
        ];
        if ($count > 1) {
            $detail['ambiguous_attempts'] = $count;
        }
        if ($verdict === V::REJECTED_UNPAID) {
            // DUP-UPSTREAM-20261224: the out_trade_no query returns only
            // the FIRST upstream order the gateway created for this
            // merchant order number. A buyer who re-entered checkout may
            // have paid a LATER sibling instead (order 709: the first
            // upstream order stayed unpaid, the second was paid, and
            // every verification kept re-reading the first). Before
            // letting REJECTED_UNPAID stand, probe every sibling
            // upstream order this order has ever surfaced.
            [$raw, $verdict, $attempt, $probe] = self::probeSiblingUpstreamOrders(
                $order, $gateway, $identity, $raw, $callback, $attempts);
            $detail += $probe;
            if (isset($probe['ambiguous_attempts'])) {
                $detail['ambiguous_attempts'] = $probe['ambiguous_attempts'];
            }
        }
        $field = static fn ($key) => is_string($raw[$key] ?? null) && strlen($raw[$key]) <= 191
            ? $raw[$key] : null;
        $detail['api_trade_no'] = $field('api_trade_no');
        $digest = PaymentEvents::digest($raw ?? ['order' => $order->trade_no, 'provider' => $identity['id']]);
        $legacy = $callback['paid_amount_cents'] ?? null;
        $would = (int) $order->status === Order::STATUS_PENDING && ($callback['paid_currency'] ?? null) === 'CNY' && $legacy !== null
            && ($legacy === (int) $order->total_amount + (int) $order->handling_amount
                || $attempts->contains('payable_cents', $legacy));
        return new self($order->id, $attempt?->id, $field('pid'), $field('trade_no'), $field('type'),
            MoneyAmount::majorToCents($raw['money'] ?? null), $source, $verdict,
            $digest, $detail, $order->trade_no, $identity, $would);
    }

    /**
     * The full identity/binding/amount ladder for ONE upstream record.
     *
     * @return array{0: V, 1: ?OrderPaymentAttempt, 2: int}
     */
    private static function evaluate(Order $order, array $identity, ?array $raw, array $callback, $attempts): array
    {
        $field = static fn ($key) => is_string($raw[$key] ?? null) && strlen($raw[$key]) <= 191
            ? $raw[$key] : null;
        $txn = $field('trade_no');
        $pid = $field('pid');
        $type = $field('type');
        $amount = MoneyAmount::majorToCents($raw['money'] ?? null);
        $verdict = match (true) {
            ($raw['code'] ?? null) === -1 => V::REJECTED_NOT_FOUND,
            ($raw['code'] ?? null) !== 1 => V::UNVERIFIED_PENDING,
            ($raw['status'] ?? null) !== '1' => V::REJECTED_UNPAID,
            trim($txn ?? '') === '' => V::UNVERIFIED_PENDING,
            ($raw['out_trade_no'] ?? null) !== $order->trade_no => V::REJECTED_ORDER_BINDING,
            !$pid || $pid !== $identity['pid'] || strlen($identity['id'] . ':' . $pid) > 64 => V::REJECTED_MERCHANT,
            !$type || ($identity['type'] !== '' && $identity['type'] !== $type)
                || (array_key_exists('type', $callback) && $callback['type'] !== $type) => V::REJECTED_CHANNEL,
            default => null,
        };
        if ($verdict) {
            return [$verdict, null, 0];
        }
        return self::matchQuote($attempts, $identity + ['channel' => $type], $amount);
    }

    /**
     * DUP-UPSTREAM-20261224: probe the sibling upstream orders of one
     * panel order after the out_trade_no query answered "unpaid".
     * Candidates are the upstream trade_nos this order has surfaced:
     * this callback's claimed trade_no, trade_nos named by earlier
     * verification events (queried or callback-reported), attempt
     * callback numbers and settled txn bindings. A sibling counts only
     * if the gateway's own record binds it back to THIS order
     * (out_trade_no match) — a foreign or unknown trade_no is ignored,
     * never allowed to move the verdict either way. A bound PAID
     * sibling must pass the full ladder: a pass verifies the payment
     * on that sibling; a hard identity/channel/amount failure replaces
     * the verdict with that reject (fail closed). Only when every
     * sibling is unpaid, not found or unqueryable does the primary
     * REJECTED_UNPAID stand.
     *
     * @return array{0: ?array, 1: V, 2: ?OrderPaymentAttempt, 3: array}
     */
    private static function probeSiblingUpstreamOrders(Order $order, PaymentService $gateway,
        array $identity, ?array $primaryRaw, array $callback, $attempts): array
    {
        $primaryTxn = is_string($primaryRaw['trade_no'] ?? null) ? $primaryRaw['trade_no'] : null;
        $candidates = self::siblingTradeNos($order, $callback, $primaryTxn);
        if ($candidates === []) {
            return [$primaryRaw, V::REJECTED_UNPAID, null, []];
        }
        $checked = [];
        foreach ($candidates as $candidate) {
            try {
                $raw = $gateway->queryOrderByTradeNo($candidate);
            } catch (\Throwable) {
                $raw = null;
            }
            if (!is_array($raw)) {
                $checked[$candidate] = 'query_failed';
                continue;
            }
            if (($raw['out_trade_no'] ?? null) !== $order->trade_no) {
                $checked[$candidate] = 'binding_mismatch';
                continue;
            }
            [$verdict, $attempt, $count] = self::evaluate($order, $identity, $raw, $callback, $attempts);
            $checked[$candidate] = $verdict->value;
            if (in_array($verdict, [V::VERIFIED, V::VERIFIED_FALLBACK_ATTEMPT], true)) {
                $detail = ['upstream_siblings_checked' => $checked,
                    'verified_via_upstream_trade_no' => $candidate];
                if ($count > 1) {
                    $detail['ambiguous_attempts'] = $count;
                }
                return [$raw, $verdict, $attempt, $detail];
            }
            if (($raw['status'] ?? null) === '1' && in_array($verdict,
                [V::REJECTED_MERCHANT, V::REJECTED_CHANNEL, V::REJECTED_AMOUNT], true)) {
                return [$raw, $verdict, $attempt, ['upstream_siblings_checked' => $checked,
                    'rejected_via_upstream_trade_no' => $candidate]];
            }
        }
        return [$primaryRaw, V::REJECTED_UNPAID, null,
            ['upstream_siblings_checked' => $checked]];
    }

    /** @return list<string> */
    private static function siblingTradeNos(Order $order, array $callback, ?string $exclude): array
    {
        $found = [];
        $add = static function ($value) use (&$found, $exclude): void {
            if (is_string($value) && $value !== '' && strlen($value) <= 191 && $value !== $exclude) {
                $found[$value] = true;
            }
        };
        $add($callback['callback_no'] ?? null);
        foreach (OrderPaymentAttempt::where('order_id', $order->id)
            ->whereNotNull('callback_no')->pluck('callback_no') as $txn) {
            $add($txn);
        }
        foreach (DB::table(PaymentEvents::TABLE)->where('order_id', $order->id)
            ->get(['upstream_trade_no', 'detail']) as $event) {
            $add($event->upstream_trade_no);
            $detail = is_string($event->detail) ? json_decode($event->detail, true) : null;
            $add(is_array($detail) ? ($detail['reported_txn'] ?? null) : null);
        }
        foreach (DB::table(PaymentEvents::BINDINGS)->where('order_id', $order->id)
            ->pluck('upstream_trade_no') as $txn) {
            $add($txn);
        }
        return array_slice(array_keys($found), 0, 8);
    }

    private static function matchQuote($attempts, array $identity, ?int $amount): array
    {
        $own = $attempts->where('payment_id', $identity['id']);
        if ($own->isEmpty()) {
            return [V::REJECTED_ORDER_BINDING, null, 0];
        }
        $matches = $own->filter(fn ($row) => (int) $row->payable_cents === $amount);
        if ($amount === null || $matches->isEmpty()) {
            return [V::REJECTED_AMOUNT, null, 0];
        }
        // Two instances of the same merchant/channel share a query namespace.
        $others = $attempts->filter(fn ($row) => (int) $row->payable_cents === $amount)->where('payment_id', '!=', $identity['id']);
        $providers = Payment::whereIn('id', $others->pluck('payment_id'))->get();
        if ($providers->count() !== $others->pluck('payment_id')->unique()->count()) {
            return [V::UNVERIFIED_PENDING, null, 0];
        }
        foreach ($providers as $other) {
            $config = PaymentSecretStore::config($other->config);
            if ($other->payment === $identity['payment'] && (string) ($config['pid'] ?? '') === $identity['pid']
                && (empty($config['type']) || $config['type'] === $identity['channel'])) {
                return [V::UNVERIFIED_PENDING, null, 0];
            }
        }
        $verdict = $matches->first()->id === $attempts->first()->id ? V::VERIFIED : V::VERIFIED_FALLBACK_ATTEMPT;
        return [$verdict, $matches->first(), $matches->count()];
    }

    public function recheck(Order $order): V
    {
        if ($this->order_id !== $order->id || $this->tradeNo !== $order->trade_no) {
            return V::REJECTED_ORDER_BINDING;
        }
        if (!in_array($this->verdict, [V::VERIFIED, V::VERIFIED_FALLBACK_ATTEMPT], true)) {
            return $this->verdict;
        }
        $row = Payment::whereKey($this->provider_id)->sharedLock()->first();
        if (!$row || $row->uuid !== $this->identity['uuid'] || $row->payment !== $this->identity['payment']) {
            return V::REJECTED_ORDER_BINDING;
        }
        $config = PaymentSecretStore::config($row->config);
        if ((string) ($config['pid'] ?? '') !== $this->merchant_id || ($config['url'] ?? null) !== $this->identity['url']) {
            return V::REJECTED_MERCHANT;
        }
        if (!empty($config['type']) && $config['type'] !== $this->channel_type) {
            return V::REJECTED_CHANNEL;
        }
        $attempts = OrderPaymentAttempt::where('order_id', $order->id)->latest('id')->lockForUpdate()->get();
        [$verdict, $attempt] = self::matchQuote($attempts, $this->identity + ['channel' => $this->channel_type], $this->amount_cents);
        return $attempt && $attempt->id !== $this->attempt_id ? V::UNVERIFIED_PENDING : $verdict;
    }
}
