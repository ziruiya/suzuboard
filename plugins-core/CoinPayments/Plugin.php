<?php

namespace Plugin\CoinPayments;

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
                $methods['CoinPayments'] = [
                    'name' => $this->getConfig('display_name', 'CoinPayments'),
                    'icon' => $this->getConfig('icon', '💰'),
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
            'coinpayments_merchant_id' => [
                'label' => 'Merchant ID',
                'type' => 'string',
                'required' => true,
                'description' => '商户 ID，填写您在 Account Settings 中得到的 ID'
            ],
            'coinpayments_ipn_secret' => [
                'label' => 'IPN Secret',
                'type' => 'string',
                'required' => true,
                'description' => '通知密钥，填写您在 Merchant Settings 中自行设置的值'
            ],
            'coinpayments_currency' => [
                'label' => '货币代码',
                'type' => 'string',
                'required' => true,
                'description' => '填写您的货币代码（大写），建议与 Merchant Settings 中的值相同'
            ]
        ];
    }

    public function pay($order): array
    {
        $params = [
            'cmd' => '_pay_simple',
            'reset' => 1,
            'merchant' => $this->getConfig('coinpayments_merchant_id'),
            'item_name' => $order['trade_no'],
            'item_number' => $order['trade_no'],
            'want_shipping' => 0,
            'currency' => $this->getConfig('coinpayments_currency'),
            'amountf' => sprintf('%.2f', $order['total_amount'] / 100),
            // F-G-01-24: return the payer to the order return page
            // itself, not the site root (path and query were dropped).
            'success_url' => $order['return_url'],
            'cancel_url' => $order['return_url'],
            'ipn_url' => $order['notify_url']
        ];

        $params_string = http_build_query($params);

        return [
            'type' => 1,
            'data' => 'https://www.coinpayments.net/index.php?' . $params_string
        ];
    }

    public function notify($params): array|string
    {
        // FIX-R2-P2-009 (F-G-01-21): strict comparison; the loose != let
        // PHP type juggling equate numeric-string merchant ids such as
        // '0e123' with '0'.
        if (!isset($params['merchant']) || (string) $params['merchant'] !== trim((string) $this->getConfig('coinpayments_merchant_id'))) {
            throw new ApiException('No or incorrect Merchant ID passed');
        }

        $headers = getallheaders();

        // FIX-R2-P2-009 (F-G-01-20): CoinPayments signs the RAW POST body
        // byte for byte. The previous code re-serialized the parsed
        // params (ksort + http_build_query + stripslashes), so any IPN
        // whose original field order/encoding differed failed
        // verification, and re-serialization created normalization
        // collisions. Verify against the raw body exactly as received;
        // without a raw body there is nothing byte-faithful to verify.
        $request = request()->getContent();
        if (!is_string($request) || $request === '') {
            throw new ApiException('HMAC signature does not match', 400);
        }

        $headerName = 'Hmac';
        $signHeader = isset($headers[$headerName]) ? $headers[$headerName] : '';

        // F-G-01-19 (R2-P1-06): an empty/unconfigured IPN secret makes the
        // HMAC publicly recomputable, so anyone could forge an IPN.
        // Reject before computing the HMAC (same guard as Epay/Mgate).
        $ipnSecret = $this->getConfig('coinpayments_ipn_secret');
        if (!is_string($ipnSecret) || trim($ipnSecret) === '') {
            throw new ApiException('CoinPayments IPN secret is not configured', 400);
        }

        $hmac = hash_hmac("sha512", $request, trim($ipnSecret));

        if (!hash_equals($hmac, $signHeader)) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        // F-G-01-22: a status-less IPN is malformed, not "pending";
        // acknowledging it as pending could stop the sender retrying
        // the real notification.
        if (!isset($params['status']) || !is_numeric($params['status'])) {
            throw new ApiException('IPN status missing', 400);
        }
        $status = $params['status'];
        if ($status >= 100 || $status == 2) {
            // SB-MONEY-003 (AUD-002/030 recurrence): a success IPN must
            // carry a verifiable amount. Previously the paid fields
            // were simply omitted whenever the denomination could not
            // be reconciled, and the generic handler treats missing
            // fields as "nothing to check" — the order completed
            // without any provable receipt. Fail closed instead:
            // without a verifiable amount and currency, the success
            // is not acknowledged.
            // FIX-P4 (F-G-01-62/39): pay() charges the order total in
            // the CONFIGURED currency, so a success IPN is reconcilable
            // whenever currency1 is exactly that configured currency --
            // CNY is not special. A currency1 that differs from the
            // configuration (e.g. a crypto settlement currency) still
            // fails closed, as does a missing amount.
            $configuredCurrency = strtoupper(trim((string) $this->getConfig('coinpayments_currency')));
            $paidCurrency = strtoupper((string) ($params['currency1'] ?? ''));
            $paidAmountCents = null;
            if ($configuredCurrency !== '' && $paidCurrency === $configuredCurrency) {
                $paidAmountCents = MoneyAmount::majorToCents($params['amount1'] ?? null);
            }
            if ($paidAmountCents === null) {
                throw new ApiException('CoinPayments IPN amount cannot be reconciled to the configured currency');
            }
            // F-G-01-23: the success branch dereferences both order
            // references; a signed IPN missing them fails closed here
            // instead of entering completion with null identifiers.
            if (empty($params['item_number']) || empty($params['txn_id'])) {
                throw new ApiException('IPN order reference missing', 400);
            }
            return [
                'trade_no' => $params['item_number'],
                'callback_no' => $params['txn_id'],
                'custom_result' => 'IPN OK',
                'paid_amount_cents' => $paidAmountCents,
                'paid_currency' => $paidCurrency,
            ];
        } else if ($status < 0) {
            throw new ApiException('Payment Timed Out or Error');
        } else {
            return 'IPN OK: pending';
        }
    }
} 