<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Utils\MoneyAmount;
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
        $raw = $gateway->queryOrder($order->trade_no);
        $digest = PaymentEvents::digest($raw ?? ['order' => $order->trade_no, 'provider' => $identity['id']]);
        $field = static fn ($key) => is_string($raw[$key] ?? null) && strlen($raw[$key]) <= 191
            ? $raw[$key] : null;
        $txn = $field('trade_no');
        $pid = $field('pid');
        $type = $field('type');
        $amount = MoneyAmount::majorToCents($raw['money'] ?? null);
        $detail = [
            'query_pid' => $identity['pid'], 'reported_txn' => $callback['callback_no'] ?? null,
            'currency_source' => 'contract', 'api_trade_no' => $field('api_trade_no'),
        ];
        $attempt = null;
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
        $attempts = OrderPaymentAttempt::where('order_id', $order->id)->latest('id')->get();
        if (!$verdict) {
            [$verdict, $attempt, $count] = self::matchQuote($attempts, $identity + ['channel' => $type], $amount);
            if ($count > 1) {
                $detail['ambiguous_attempts'] = $count;
            }
        }
        $legacy = $callback['paid_amount_cents'] ?? null;
        $would = (int) $order->status === Order::STATUS_PENDING && ($callback['paid_currency'] ?? null) === 'CNY' && $legacy !== null
            && ($legacy === (int) $order->total_amount + (int) $order->handling_amount
                || $attempts->contains('payable_cents', $legacy));
        return new self($order->id, $attempt?->id, $pid, $txn, $type, $amount, $source, $verdict,
            $digest, $detail, $order->trade_no, $identity, $would);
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
