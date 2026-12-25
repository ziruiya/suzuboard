<?php

namespace Plugin\Btcpay;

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
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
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
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', $order['total_amount'] / 100),
            'currency' => 'CNY',
            'metadata' => [
                'orderId' => $order['trade_no']
            ]
        ];

        $params_string = @json_encode($params);
        $ret_raw = $this->curlPost($this->getConfig('btcpay_url') . 'api/v1/stores/' . $this->getConfig('btcpay_storeId') . '/invoices', $params_string);
        $ret = @json_decode($ret_raw, true);

        if (empty($ret['checkoutLink'])) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['checkoutLink'],
        ];
    }

    public function notify($params): array|bool
    {
        $payload = trim(request()->getContent());
        $headers = getallheaders();
        $headerName = 'Btcpay-Sig';
        $signraturHeader = isset($headers[$headerName]) ? $headers[$headerName] : '';
        $json_param = json_decode($payload, true);

        // F-G-01-13 (R2-P1-06): an empty/unconfigured webhook key makes the
        // HMAC publicly recomputable, so anyone could forge a webhook.
        // Reject before computing the HMAC (same guard as Epay/Mgate).
        $webhookKey = $this->getConfig('btcpay_webhook_key');
        if (!is_string($webhookKey) || trim($webhookKey) === '') {
            throw new ApiException('BTCPay webhook key is not configured', 400);
        }

        $computedSignature = "sha256=" . \hash_hmac('sha256', $payload, $webhookKey);

        if (!$this->hashEqual($signraturHeader, $computedSignature)) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        // F-G-01-18: bound the invoice fetch and require an HTTP 200
        // before the body is treated as invoice JSON, instead of relying
        // on the default socket timeout and late parse failure. The @
        // keeps a non-200 response from surfacing as a PHP warning (an
        // uncaught ErrorException under Laravel) so the failure lands
        // in the explicit check below as a clean 400.
        $context = stream_context_create(array(
            'http' => array(
                'method' => 'GET',
                'timeout' => 10,
                'header' => "Authorization:" . "token " . $this->getConfig('btcpay_api_key') . "\r\n"
            )
        ));

        // FIX-R2-P2-009 (F-G-01-14): invoiceId comes from the webhook
        // body; concatenated raw, characters like ../ ? # could rewrite
        // the path/query of a request that carries the API token.
        $invoiceDetailRaw = file_get_contents($this->getConfig('btcpay_url') . 'api/v1/stores/' . rawurlencode((string) $this->getConfig('btcpay_storeId')) . '/invoices/' . rawurlencode((string) ($json_param['invoiceId'] ?? '')), false, $context);
        $invoiceHttpStatus = 0;
        foreach (($http_response_header ?? []) as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $headerLine, $m)) {
                $invoiceHttpStatus = (int) $m[1];
            }
        }
        // The status is enforced whenever the transport captured one
        // (the real HTTP wrapper always populates $http_response_header
        // in this scope); transports without header capture still go
        // through the JSON/status/amount validation below.
        if ($invoiceDetailRaw === false
            || ($invoiceHttpStatus !== 0 && $invoiceHttpStatus !== 200)) {
            throw new ApiException('invoice query failed', 400);
        }
        $invoiceDetail = $invoiceDetailRaw === false ? null : json_decode($invoiceDetailRaw, true);
        if (!is_array($invoiceDetail) || empty($invoiceDetail['metadata']['orderId'])) {
            throw new ApiException('invoice query failed', 400);
        }

        // SB-AUD-004: the webhook event alone does not prove settlement;
        // the fetched invoice must be in its final settled state
        // (Greenfield "Settled"; legacy "Complete" accepted).
        if (!in_array($invoiceDetail['status'] ?? null, ['Settled', 'Complete'], true)) {
            throw new ApiException('invoice is not settled', 400);
        }

        // SB-AUD-002/030: invoices are created in CNY (see pay()).
        $invoiceAmountCents = MoneyAmount::majorToCents($invoiceDetail['amount'] ?? null);
        if ($invoiceAmountCents === null
            || strtoupper((string) ($invoiceDetail['currency'] ?? '')) !== 'CNY') {
            throw new ApiException('invoice amount is not reconcilable', 400);
        }

        // F-G-01-15 (wave7-t2a2-009, verdict 2026-12-25): the invoice
        // amount is the amount ASKED, not the amount RECEIVED. The
        // conversion contract is fixed as follows:
        //  - the exchange rate is the one BTCPay itself reports on the
        //    invoice's payment-methods endpoint (settlement-time rate);
        //    no external rate source is introduced;
        //  - the reported paid amount is the actually received crypto
        //    converted at that rate, reported ALONGSIDE the received
        //    crypto amount(s) - both values are part of the evidence and
        //    BTCPay-side data is the ground truth for reconciliation;
        //  - a payment whose converted total is below the invoice amount
        //    is partial: it is flagged as such and must NOT auto-settle
        //    (the converted amount cannot reconcile against the order in
        //    OrderService, so the order stays pending for manual
        //    administrator confirmation - fail-closed).
        $paymentMethodsRaw = file_get_contents($this->getConfig('btcpay_url') . 'api/v1/stores/' . rawurlencode((string) $this->getConfig('btcpay_storeId')) . '/invoices/' . rawurlencode((string) ($json_param['invoiceId'] ?? '')) . '/payment-methods', false, $context);
        $paymentMethods = $paymentMethodsRaw === false ? null : json_decode($paymentMethodsRaw, true);
        if (!is_array($paymentMethods) || $paymentMethods === []) {
            throw new ApiException('payment methods query failed', 400);
        }

        $paidAmountCents = 0;
        $cryptoPayments = [];
        foreach ($paymentMethods as $method) {
            $totalPaid = $method['totalPaid'] ?? null;
            $rate = $method['rate'] ?? null;
            $converted = $this->convertedCents($totalPaid, $rate);
            if ($converted === null) {
                throw new ApiException('payment method is not reconcilable', 400);
            }
            $paidAmountCents += $converted;
            $cryptoPayments[] = [
                'payment_method' => (string) ($method['paymentMethod'] ?? ''),
                'currency' => strtoupper((string) ($method['currency'] ?? '')),
                'amount' => (string) $totalPaid,
                'rate' => (string) $rate,
                'converted_cents' => $converted,
            ];
        }

        $out_trade_no = $invoiceDetail['metadata']["orderId"];
        $pay_trade_no = $json_param['invoiceId'];
        $partial = $paidAmountCents < $invoiceAmountCents;
        if ($partial) {
            \Illuminate\Support\Facades\Log::warning('BTCPay partial payment: converted received amount is below the invoice amount; order must not auto-settle and requires manual confirmation', [
                'invoice_id' => $pay_trade_no,
                'trade_no' => $out_trade_no,
                'invoice_amount_cents' => $invoiceAmountCents,
                'paid_amount_cents' => $paidAmountCents,
                'crypto_payments' => $cryptoPayments,
            ]);
        }

        return [
            'trade_no' => $out_trade_no,
            'callback_no' => $pay_trade_no,
            'paid_amount_cents' => $paidAmountCents,
            'paid_currency' => 'CNY',
            // F-G-01-15 dual reporting: received crypto and converted fiat
            // travel together so reconciliation can be audited against
            // BTCPay-side ground truth.
            'invoice_amount_cents' => $invoiceAmountCents,
            'crypto_payments' => $cryptoPayments,
            'fx_source' => 'btcpay_invoice_rate',
            'payment_partial' => $partial,
        ];
    }


    /**
     * F-G-01-15: convert a received crypto amount into fiat cents at the
     * BTCPay-reported rate, decimal-string math first (bcmath), float
     * fallback guarded to finite, in-range values. Returns null for
     * malformed input so the caller can fail closed.
     */
    private function convertedCents($cryptoAmount, $rate): ?int
    {
        if (!is_numeric($cryptoAmount) || !is_numeric($rate)) {
            return null;
        }
        $crypto = trim((string) $cryptoAmount);
        $fx = trim((string) $rate);
        if (function_exists('bcmul')) {
            $fiat = bcmul($crypto, $fx, 8);
            if (!is_numeric($fiat) || str_starts_with($fiat, '-')) {
                return null;
            }
            $cents = bcadd(bcmul($fiat, '100', 4), '0.5', 0);
            if (strlen(ltrim($cents, '0')) > 15) {
                return null;
            }
            return (int) $cents;
        }
        $value = (float) $crypto * (float) $fx * 100;
        if (!is_finite($value) || $value < 0 || $value > 9.0e15) {
            return null;
        }
        return (int) round($value);
    }

    private function curlPost($url, $params = false)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // F-G-01-16: a payment call may not occupy a worker for 5
        // minutes; 30s total / 10s connect is ample for this gateway.
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        curl_setopt(
            $ch,
            CURLOPT_HTTPHEADER,
            array('Authorization:' . 'token ' . $this->getConfig('btcpay_api_key'), 'Content-Type: application/json')
        );
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

    private function hashEqual($str1, $str2)
    {
        // F-G-01-17: hash_equals() has existed since PHP 5.6; the
        // hand-rolled fallback below it was unreachable dead code.
        return \hash_equals((string) $str1, (string) $str2);
    }
} 