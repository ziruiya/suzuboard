<?php

namespace Plugin\Epay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Utils\MoneyAmount;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function supportsIndependentVerification(): bool
    {
        return true;
    }

    public function queryOrder(string $outTradeNo): ?array
    {
        return $this->queryUpstream(['out_trade_no' => $outTradeNo]);
    }

    public function queryOrderByTradeNo(string $tradeNo): ?array
    {
        return $this->queryUpstream(['trade_no' => $tradeNo]);
    }

    /**
     * DUP-UPSTREAM-20261224: one gateway order query, addressed either
     * by our out_trade_no or by the gateway's own trade_no. The
     * out_trade_no form returns only ONE upstream order (the first the
     * gateway created for that merchant order number); when a buyer
     * re-entered checkout, later upstream orders for the same
     * out_trade_no are only reachable by their own trade_no.
     */
    private function queryUpstream(array $selector): ?array
    {
        // FIX-P11 (F-G-01-105): this call carries the merchant key. Over a
        // plain http gateway URL the key would travel unencrypted, so the
        // independent-verification call fails closed unless the configured
        // gateway uses https. (The browser pay() redirect never carries
        // the key itself, only its md5 signature.)
        if (!str_starts_with(strtolower(trim((string) $this->getConfig('url'))), 'https://')) {
            return null;
        }
        try {
            // Never follow a redirect carrying merchant credentials or log request URLs.
            // QUERY-TRANSPORT-20261228 (reverts the transport half of
            // FIX-R2-P2-009 / F-G-01-32): the deployed epay build reads
            // act/pid/key from the query string ONLY -- POST-body
            // parameters are invisible to it. Production proof
            // (2026-12-28, cilipay gateway): the form-POST form is
            // answered {"code":-5,"No Act!"} for every query; moving
            // only act into the query string yields -3 merchant-not-
            // found (pid unseen), adding pid but not key yields -3
            // key-error, and the full GET form answers normally. The
            // F-G-01-32 concern (merchant key appearing in gateway /
            // intermediary URL logs) is recorded and accepted for this
            // one call: the gateway protocol offers no other channel
            // -- without the key in the query string it cannot
            // authenticate the query at all, and independent
            // verification failing on every order is the worse failure.
            $response = \Illuminate\Support\Facades\Http::connectTimeout(2)->timeout(5)
                ->withoutRedirecting()->get(rtrim($this->getConfig('url'), '/') . '/api.php', [
                    'act' => 'order',
                    'pid' => $this->getConfig('pid'),
                    'key' => $this->getConfig('key'),
                ] + $selector);
            $body = $response->successful() ? $response->json() : null;
            return is_array($body) ? $body : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['EPay'] = [
                    'name' => $this->getConfig('display_name', '易支付'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'url' => [
                'label' => '支付网关地址',
                'type' => 'string',
                'required' => true,
                'description' => '请填写完整的支付网关地址；独立查单会发送通信密钥，必须使用 https 地址'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'key' => [
                'label' => '通信密钥',
                'type' => 'string',
                'required' => true,
                'description' => '请填写通信密钥'
            ],
            'type' => [
                'label' => '支付类型',
                'type' => 'string',
                'description' => '支付类型，如: alipay, wxpay, qqpay 等，可自定义'
            ],
        ];
    }

    /**
     * FIX-R2-P2-009 (F-G-01-33/34): the Epay sign string is the sorted
     * parameters joined as raw `k=v` pairs with `&`. The previous
     * construction -- stripslashes(urldecode(http_build_query(...))) --
     * round-tripped values through URL encoding, corrupting any value
     * containing %, +, backslashes, & or = so the locally built string
     * diverged from the gateway's canonical string.
     */
    private function buildSignString(array $params): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }
        return implode('&', $pairs);
    }

    public function pay($order): array
    {
        $params = [
            // F-G-01-36: two-decimal string, matching the other
            // plugins; the raw float division could serialize with
            // more than two decimals and be rejected by the gateway.
            'money' => sprintf('%.2f', $order['total_amount'] / 100),
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->getConfig('pid')
        ];

        if ($paymentType = $this->getConfig('type')) {
            $params['type'] = $paymentType;
        }

        $str = $this->buildSignString($params) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        return [
            'type' => 1,
            'data' => $this->getConfig('url') . '/submit.php?' . http_build_query($params)
        ];
    }

    public function notify($params): array|bool
    {
        $secret = $this->getConfig('key');
        if (!is_string($secret) || trim($secret) === '' || !is_array($params)) {
            return false;
        }
        foreach ($params as $value) {
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
        }
        if (!is_string($params['sign'] ?? null)
            || !is_string($params['out_trade_no'] ?? null) || trim($params['out_trade_no']) === ''
            || !is_string($params['trade_no'] ?? null) || trim($params['trade_no']) === '') {
            return false;
        }
        $pid = $this->getConfig('pid');
        if ((!is_string($pid) && !is_int($pid)) || trim((string) $pid) === ''
            || (string) ($params['pid'] ?? '') !== (string) $pid
            || ($params['trade_status'] ?? null) !== 'TRADE_SUCCESS'
            || ($params['sign_type'] ?? 'MD5') !== 'MD5') {
            return false;
        }

        $sign = $params['sign'];
        unset($params['sign'], $params['sign_type']);
        $str = $this->buildSignString($params) . $secret;

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        // SB-AUD-002/030: the signed callback carries the paid amount in
        // `money` (major units). Report it in integer cents so the caller
        // can reconcile it against the order total; a callback without a
        // well-formed amount fails closed.
        $paidAmountCents = MoneyAmount::majorToCents($params['money'] ?? null);
        if ($paidAmountCents === null) {
            return false;
        }

        return [
            'trade_no' => $params['out_trade_no'],
            'callback_no' => $params['trade_no'],
            'paid_amount_cents' => $paidAmountCents,
            'paid_currency' => 'CNY'
        ];
    }
}