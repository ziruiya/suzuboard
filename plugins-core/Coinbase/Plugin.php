<?php

namespace Plugin\Coinbase;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Utils\MoneyAmount;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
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
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', $order['total_amount'] / 100),
                'currency' => 'CNY'
            ],
            'metadata' => [
                "outTradeNo" => $order['trade_no'],
            ],
        ];

        // D-P1-13: Coinbase Commerce is a JSON API. The previous
        // form-encoded body (http_build_query flattens the nested
        // local_price/metadata arrays) could never create the
        // intended fixed-price charge.
        $params_string = json_encode($params);
        if ($params_string === false) {
            throw new ApiException("error!");
        }
        $ret_raw = $this->curlPost($this->getConfig('coinbase_url'), $params_string);
        $ret = @json_decode($ret_raw, true);

        // D-P1-13: do not trust a response that does not carry the
        // fixed local price this charge was created with.
        $local = $ret['data']['pricing']['local'] ?? null;
        if (empty($ret['data']['hosted_url'])
            || !is_array($local)
            || !isset($local['amount']) || !isset($local['currency'])) {
            throw new ApiException("error!");
        }
        // FIX-P11 (F-G-01-86): the returned charge must be priced exactly
        // at this order's amount in CNY; a gateway response quoting any
        // other amount or currency is not this order's charge.
        if (strtoupper((string) $local['currency']) !== 'CNY'
            || MoneyAmount::majorToCents($local['amount']) !== (int) $order['total_amount']) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['data']['hosted_url'],
        ];
    }

    public function notify($params): array
    {
        // FIX-R2-P2-009 (F-G-01-26): Coinbase signs the raw body byte
        // for byte; trim() here made legitimate webhooks whose payload
        // carries leading/trailing whitespace fail verification.
        $payload = request()->getContent();
        $json_param = json_decode($payload, true);

        $headerName = 'X-Cc-Webhook-Signature';
        $headers = getallheaders();
        $signatureHeader = isset($headers[$headerName]) ? $headers[$headerName] : '';
        // F-G-01-25 (R2-P1-06): an empty/unconfigured webhook key makes the
        // HMAC publicly recomputable, so anyone could forge a webhook.
        // Reject before computing the HMAC (same guard as Epay/Mgate).
        $webhookKey = $this->getConfig('coinbase_webhook_key');
        if (!is_string($webhookKey) || trim($webhookKey) === '') {
            throw new ApiException('Coinbase webhook key is not configured', 400);
        }

        $computedSignature = \hash_hmac('sha256', $payload, $webhookKey);

        if (!$this->hashEqual($signatureHeader, $computedSignature)) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        // SB-AUD-004: a signed webhook proves origin, not settlement.
        // Only a final charge event may complete an order; created /
        // pending / delayed / failed events fail closed (Coinbase keeps
        // retrying, and the final event completes the order later).
        $eventType = $json_param['event']['type'] ?? null;
        if (!in_array($eventType, ['charge:confirmed', 'charge:resolved'], true)) {
            throw new ApiException('charge is not in a final paid state', 400);
        }

        $out_trade_no = $json_param['event']['data']['metadata']['outTradeNo'] ?? null;
        // FIX-R2-P2-009 (F-G-01-27): callback_no must be a stable key
        // for the CHARGE, not the event id: charge:confirmed and
        // charge:resolved are different events (different ids) for the
        // same charge, so event-id keying defeated the caller's
        // callback_no idempotency/replay dedup. The charge id
        // (event.data.id, falling back to its code) is identical for
        // every event of that charge.
        $pay_trade_no = $json_param['event']['data']['id'] ?? $json_param['event']['data']['code'] ?? null;
        if (!is_string($out_trade_no) || $out_trade_no === '' || !is_string($pay_trade_no) || $pay_trade_no === '') {
            throw new ApiException('charge payload is incomplete', 400);
        }

        // SB-AUD-002/030: charges are created in CNY (see pay()); report
        // the charged local amount for reconciliation against the order.
        $local = $json_param['event']['data']['pricing']['local'] ?? null;
        if (!is_array($local)
            || strtoupper((string) ($local['currency'] ?? '')) !== 'CNY') {
            throw new ApiException('charge amount is not reconcilable', 400);
        }
        // FIX-P11 (F-G-01-91/93): pricing.local is the amount ASKED, not
        // the amount RECEIVED. A charge:resolved event in particular can
        // settle for less than the charge price. When the event carries
        // payment entries, report the sum actually received in confirmed
        // CNY payments; a resolved event without payment evidence cannot
        // prove receipt and fails closed.
        $payments = $json_param['event']['data']['payments'] ?? null;
        if (is_array($payments) && $payments !== []) {
            $paidAmountCents = 0;
            foreach ($payments as $payment) {
                if (!is_array($payment)
                    || strtoupper((string) ($payment['status'] ?? '')) !== 'CONFIRMED') {
                    continue;
                }
                $value = $payment['value']['local'] ?? null;
                $cents = MoneyAmount::majorToCents(is_array($value) ? ($value['amount'] ?? null) : null);
                if ($cents === null
                    || strtoupper((string) ($value['currency'] ?? '')) !== 'CNY') {
                    throw new ApiException('charge amount is not reconcilable', 400);
                }
                $paidAmountCents += $cents;
            }
            if ($paidAmountCents <= 0) {
                throw new ApiException('charge amount is not reconcilable', 400);
            }
        } else {
            // FIX-R2-P2-009 (F-G-01-28): previously a charge:confirmed
            // event without payment entries fell back to pricing.local
            // (the amount ASKED) as if it were the amount RECEIVED.
            // Without confirmed payment evidence neither final event
            // type can prove receipt; fail closed for both.
            throw new ApiException('charge amount is not reconcilable', 400);
        }

        return [
            'trade_no' => $out_trade_no,
            'callback_no' => $pay_trade_no,
            'paid_amount_cents' => $paidAmountCents,
            'paid_currency' => 'CNY'
        ];
    }

    private function curlPost($url, $params = false)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        curl_setopt(
            $ch,
            CURLOPT_HTTPHEADER,
            array('Content-Type: application/json', 'X-CC-Api-Key:' . $this->getConfig('coinbase_api_key'), 'X-CC-Version: 2018-03-22')
        );
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

    private function hashEqual($str1, $str2)
    {
        if (function_exists('hash_equals')) {
            return \hash_equals($str1, $str2);
        }

        if (strlen($str1) != strlen($str2)) {
            return false;
        } else {
            $res = $str1 ^ $str2;
            $ret = 0;

            for ($i = strlen($res) - 1; $i >= 0; $i--) {
                $ret |= ord($res[$i]);
            }
            return !$ret;
        }
    }
} 