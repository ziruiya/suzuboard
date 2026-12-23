<?php

namespace Plugin\AlipayF2f;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Utils\MoneyAmount;
use Illuminate\Support\Facades\Log;
use Plugin\AlipayF2f\library\AlipayF2F;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['AlipayF2F'] = [
                    'name' => $this->getConfig('display_name', '支付宝当面付'),
                    'icon' => $this->getConfig('icon', '💙'),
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
            'app_id' => [
                'label' => '支付宝APPID',
                'type' => 'string',
                'required' => true,
                'description' => '支付宝开放平台应用的APPID'
            ],
            'private_key' => [
                'label' => '支付宝私钥',
                'type' => 'text',
                'required' => true,
                'description' => '应用私钥，用于签名'
            ],
            'public_key' => [
                'label' => '支付宝公钥',
                'type' => 'text',
                'required' => true,
                'description' => '支付宝公钥，用于验签'
            ],
            'seller_id' => [
                'label' => '支付宝商家UID(seller_id)',
                'type' => 'string',
                'description' => '可选；配置后回调将校验 seller_id 与此值一致（商户身份校验）'
            ],
            'product_name' => [
                'label' => '自定义商品名称',
                'type' => 'string',
                'description' => '将会体现在支付宝账单中'
            ]
        ];
    }

    public function pay($order): array
    {
        try {
            $gateway = new AlipayF2F();
            $gateway->setMethod('alipay.trade.precreate');
            $gateway->setAppId($this->getConfig('app_id'));
            $gateway->setPrivateKey($this->getConfig('private_key'));
            $gateway->setAlipayPublicKey($this->getConfig('public_key'));
            $gateway->setNotifyUrl($order['notify_url']);
            $gateway->setBizContent([
                'subject' => $this->getConfig('product_name') ?? (admin_setting('app_name', 'Suzu') . ' - 订阅'),
                'out_trade_no' => $order['trade_no'],
                // FIX-R2-P2-009 (F-G-01-01): format from integer cents
                // directly; float division could emit >2 decimals or a
                // last-digit drift against the order amount.
                'total_amount' => sprintf('%d.%02d', intdiv((int) $order['total_amount'], 100), ((int) $order['total_amount']) % 100)
            ]);
            $gateway->send();
            return [
                'type' => 0,
                'data' => $gateway->getQrCodeUrl()
            ];
        } catch (\Throwable $e) {
            // F-G-01-05: gateway error text (sub_msg etc.) is internal
            // detail; log it, but answer the caller with a generic
            // failure instead of relaying the gateway's message.
            Log::error($e);
            throw new ApiException('支付宝支付请求失败，请稍后重试');
        }
    }

    public function notify($params): array|bool
    {
        // F-G-01-03: reject malformed callbacks before reading any key,
        // so unsigned/garbage input cannot raise undefined-key warnings
        // or steer the return path. No entitlement is granted here; the
        // RSA verification below remains the only trust gate.
        if (!is_array($params)
            || !isset($params['trade_status']) || !is_string($params['trade_status'])) {
            return false;
        }
        // FIX-R2-P2-009 (F-G-01-02): TRADE_FINISHED is Alipay's other
        // successful final state for face-to-face payments; rejecting it
        // left genuinely paid orders uncompleted forever.
        if (!in_array($params['trade_status'], ['TRADE_SUCCESS', 'TRADE_FINISHED'], true))
            return false;

        $gateway = new AlipayF2F();
        $gateway->setAppId($this->getConfig('app_id'));
        $gateway->setPrivateKey($this->getConfig('private_key'));
        $gateway->setAlipayPublicKey($this->getConfig('public_key'));

        try {
            if ($gateway->verify($params)) {
                // D-P1-14: the Alipay platform public key that verified
                // this signature is shared by every merchant, so a
                // genuine Alipay signature alone does not prove the
                // payment was made to THIS app. Force the callback's
                // app_id to equal the configured app_id (and seller_id
                // too, when one is configured); any mismatch fails
                // closed. Latent defect: AlipayF2f is not enabled in
                // production and its callback is unreachable there;
                // this check is a hard gate before any future
                // enablement of AlipayF2f.
                $configuredAppId = $this->getConfig('app_id');
                if (!is_string($configuredAppId) && !is_int($configuredAppId)) {
                    return false;
                }
                if ((string) ($params['app_id'] ?? '') !== (string) $configuredAppId) {
                    return false;
                }
                $configuredSellerId = $this->getConfig('seller_id');
                if ($configuredSellerId !== null && (string) $configuredSellerId !== ''
                    && (string) ($params['seller_id'] ?? '') !== (string) $configuredSellerId) {
                    return false;
                }
                // SB-AUD-002/030: report the RSA-verified paid amount so
                // the caller can reconcile it against the order total; a
                // verified callback without a well-formed amount fails
                // closed.
                // F-G-01-03: the order references are read only after
                // verification, and only when present and non-empty.
                if (empty($params['out_trade_no']) || empty($params['trade_no'])) {
                    return false;
                }
                $paidAmountCents = MoneyAmount::majorToCents($params['total_amount'] ?? null);
                if ($paidAmountCents === null) {
                    return false;
                }
                return [
                    'trade_no' => $params['out_trade_no'],
                    'callback_no' => $params['trade_no'],
                    'paid_amount_cents' => $paidAmountCents,
                    'paid_currency' => 'CNY'
                ];
            } else {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
    }
}