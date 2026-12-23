<?php

namespace Plugin\Mgate;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Utils\MoneyAmount;
use Curl\Curl;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['MGate'] = [
                    'name' => $this->getConfig('display_name', 'MGate'),
                    'icon' => $this->getConfig('icon', '🏛️'),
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
            'mgate_url' => [
                'label' => 'API地址',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate支付网关API地址'
            ],
            'mgate_app_id' => [
                'label' => 'APP ID',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用标识符'
            ],
            'mgate_app_secret' => [
                'label' => 'App Secret',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用密钥'
            ],
            'mgate_source_currency' => [
                'label' => '源货币',
                'type' => 'string',
                'description' => '默认CNY，源货币类型'
            ]
        ];
    }

    public function pay($order): array
    {
        $params = [
            'out_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url']
        ];

        if ($this->getConfig('mgate_source_currency')) {
            $params['source_currency'] = $this->getConfig('mgate_source_currency');
        }

        $params['app_id'] = $this->getConfig('mgate_app_id');
        ksort($params);
        $str = http_build_query($params) . $this->getConfig('mgate_app_secret');
        $params['sign'] = md5($str);

        $curl = new Curl();
        // F-G-01-43: no product-identifying User-Agent literal.
        // F-G-01-42: bound the gateway call (30s total / 5s connect)
        // and close the handle before any branch can throw, so an
        // error path can no longer leak it or hang indefinitely.
        $curl->setTimeout(30);
        $curl->setConnectTimeout(5);
        // SB-AUD-031: never disable TLS verification on a payment call.
        $curl->setOpt(CURLOPT_SSL_VERIFYPEER, true);
        $curl->setOpt(CURLOPT_SSL_VERIFYHOST, 2);
        $curl->post($this->getConfig('mgate_url') . '/v1/gateway/fetch', http_build_query($params));
        $result = $curl->response;
        $curlError = $curl->error;
        $curl->close();

        if (!$result) {
            throw new ApiException('网络异常');
        }

        if ($curlError) {
            if (isset($result->errors)) {
                $errors = (array) $result->errors;
                throw new ApiException($errors[array_keys($errors)[0]][0]);
            }
            if (isset($result->message)) {
                throw new ApiException($result->message);
            }
            throw new ApiException('未知错误');
        }

        // F-G-01-41: pay_url is dereferenced below; require it (and
        // trade_no) to be present and non-empty instead of returning
        // a null redirect with an undefined-property warning.
        if (!isset($result->data->trade_no)
            || !isset($result->data->pay_url)
            || !is_string($result->data->pay_url) || $result->data->pay_url === '') {
            throw new ApiException('接口请求失败');
        }

        return [
            'type' => 1,
            'data' => $result->data->pay_url
        ];
    }

    public function notify($params): array|bool
    {
        $secret = $this->getConfig('mgate_app_secret');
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

        $sign = $params['sign'];
        unset($params['sign']);
        ksort($params);
        reset($params);
        $str = http_build_query($params) . $secret;

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        // FIX-R2-P2-009 (F-G-01-38): a valid signature only proves the
        // shared secret; when several MGate applications share a gateway
        // (or a secret is reused), another application's successful
        // callback could complete this application's orders. The
        // callback's app_id must equal the configured mgate_app_id --
        // the same merchant-identity gate AlipayF2f/Epay/CoinPayments
        // already apply. app_id is part of the signed parameter set
        // (see pay()), so this check is over authenticated data.
        $configuredAppId = $this->getConfig('mgate_app_id');
        if ((!is_string($configuredAppId) && !is_int($configuredAppId))
            || (string) $configuredAppId === ''
            || (string) ($params['app_id'] ?? '') !== (string) $configuredAppId) {
            return false;
        }

        // SB-AUD-029: a valid signature proves origin, not payment. The
        // callback must explicitly report a successful final status;
        // anything else (missing, pending, failed) fails closed.
        $status = $params['status'] ?? $params['trade_status'] ?? null;
        $successStatuses = ['SUCCESS', 'TRADE_SUCCESS', 'PAID', 'COMPLETED', '1'];
        if ((!is_string($status) && !is_int($status))
            || !in_array(strtoupper((string) $status), $successStatuses, true)) {
            return false;
        }

        // SB-AUD-002/030: MGate denominates in integer cents (see pay());
        // report the echoed amount so the caller can reconcile it.
        $paidAmountCents = MoneyAmount::cents($params['total_amount'] ?? null);
        if ($paidAmountCents === null) {
            return false;
        }

        // FIX-R2-P2-009 (F-G-01-39): report the currency the gateway
        // actually settled in when the callback carries one, instead of
        // always asserting the locally configured source currency (which
        // made cross-currency settlements reconcile falsely as CNY).
        $callbackCurrency = $params['currency'] ?? $params['source_currency'] ?? $params['paid_currency'] ?? null;
        $currency = (is_string($callbackCurrency) && trim($callbackCurrency) !== '')
            ? strtoupper(trim($callbackCurrency))
            : ($this->getConfig('mgate_source_currency') ?: 'CNY');

        return [
            'trade_no' => $params['out_trade_no'],
            'callback_no' => $params['trade_no'],
            'paid_amount_cents' => $paidAmountCents,
            'paid_currency' => strtoupper((string) $currency)
        ];
    }
}