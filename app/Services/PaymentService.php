<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Services\Payment\PaymentSecretStore;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;

class PaymentService
{
    public $method;
    protected $config;
    protected $payment;
    protected $pluginManager;
    protected ?string $configuredMethod = null;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->pluginManager = app(PluginManager::class);

        if ($method === 'temp') {
            return;
        }

        if ($id) {
            $paymentModel = Payment::find($id);
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }
        if ($uuid) {
            $paymentModel = Payment::where('uuid', $uuid)->first();
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }

        $this->config = [];
        if (isset($payment)) {
            $this->configuredMethod = $payment['payment'];
            $this->config = PaymentSecretStore::config($payment['config']);
            if (array_key_exists('key_secret_ref', $this->config)) {
                $this->config['key'] = app(PaymentSecretStore::class)->read($this->config['key_secret_ref'])['key'];
            }
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'] ?? '';
        }

        $paymentMethods = $this->getAvailablePaymentMethods();
        if (isset($paymentMethods[$this->method])) {
            $pluginCode = $paymentMethods[$this->method]['plugin_code'];
            $paymentPlugins = $this->pluginManager->getEnabledPaymentPlugins();
            foreach ($paymentPlugins as $plugin) {
                if ($plugin->getPluginCode() === $pluginCode) {
                    $this->payment = clone $plugin;
                    $this->payment->setConfig($this->config);
                    return;
                }
            }
        }

        throw new ApiException('payment method is unavailable');
    }

    public function supportsIndependentVerification(): bool
    {
        return $this->payment && $this->payment->supportsIndependentVerification();
    }

    public function queryOrder(string $tradeNo): ?array
    {
        if (!$this->supportsIndependentVerification() || $this->configuredMethod !== $this->method) {
            throw new ApiException('Independent verification unavailable');
        }
        return $this->payment->queryOrder($tradeNo);
    }

    public function queryOrderByTradeNo(string $tradeNo): ?array
    {
        if (!$this->supportsIndependentVerification() || $this->configuredMethod !== $this->method) {
            throw new ApiException('Independent verification unavailable');
        }
        return $this->payment->queryOrderByTradeNo($tradeNo);
    }

    public function identity(): array
    {
        return [
            'id' => $this->config['id'], 'uuid' => $this->config['uuid'], 'payment' => $this->method,
            'pid' => (string) ($this->config['pid'] ?? ''), 'type' => (string) ($this->config['type'] ?? ''),
            'url' => $this->config['url'] ?? null,
        ];
    }

    public function notify($params)
    {
        // Forms may preview another plugin; callbacks must use the configured verifier.
        if ($this->configuredMethod !== $this->method) {
            throw new ApiException('payment method mismatch');
        }
        if (!$this->config['enable'])
            throw new ApiException('gate is not enable');
        return $this->payment->notify($params);
    }

    public function pay($order)
    {
        // custom notify domain name
        $notifyUrl = url("/api/v1/guest/payment/notify/{$this->method}/{$this->config['uuid']}");
        if ($this->config['notify_domain']) {
            $parseUrl = parse_url($notifyUrl);
            $notifyUrl = $this->config['notify_domain'] . $parseUrl['path'];
        }

        // RETURN-20261221: the browser return must land on a server
        // endpoint, not the SPA hash route. The gateway appends its
        // signed return parameters to return_url; on a '#/...' URL
        // they fell inside the fragment, where no server ever sees
        // them and the landing left no trace in our logs. The
        // endpoint (Guest PaymentController::paymentReturn) grants
        // nothing -- it renders a standalone result page whose home
        // button points at the origin the user paid from.
        $returnPath = "/api/v1/guest/payment/return/{$this->method}/{$this->config['uuid']}/{$order['trade_no']}";
        // RETURN-HOSTFIX-20261221: remember the checkout origin on
        // this checkout's attempt row. The return landing cannot
        // trust the arrival Host (Bunny zones pin OriginHostHeader),
        // so it reads the origin back from the attempt instead.
        $returnOrigin = rtrim(source_base_url(''), '/');
        $this->rememberReturnOrigin($order['trade_no'] ?? null, $returnOrigin);

        return $this->payment->pay([
            'notify_url' => $notifyUrl,
            'return_url' => $returnOrigin . $returnPath,
            'trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'user_id' => $order['user_id'],
            'stripe_token' => $order['stripe_token']
        ]);
    }

    /**
     * RETURN-HOSTFIX-20261221: persist the checkout origin on the
     * latest attempt row issued for this order by this payment
     * instance (the row checkout() created just before calling
     * pay()). Best-effort by design: a failure here must never break
     * the payment itself — the return landing then falls back to the
     * arrival host, exactly the pre-fix behaviour.
     */
    private function rememberReturnOrigin($tradeNo, string $origin): void
    {
        try {
            if (!is_string($tradeNo) || $tradeNo === '') {
                return;
            }
            if (!OrderPaymentAttempt::isValidReturnOrigin($origin)) {
                return;
            }
            $orderId = Order::where('trade_no', $tradeNo)->value('id');
            if (!$orderId) {
                return;
            }
            $attempt = OrderPaymentAttempt::where('order_id', $orderId)
                ->where('payment_id', $this->config['id'] ?? null)
                ->latest('id')
                ->first();
            if ($attempt) {
                $attempt->return_origin = $origin;
                $attempt->save();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('payment return origin not recorded', [
                'exception' => $e::class,
            ]);
        }
    }

    public function form()
    {
        $form = $this->payment->form();
        $result = [];
        foreach ($form as $key => $field) {
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
                'description' => $field['description'] ?? '',
                'value' => $key === 'key' ? '' : ($this->config[$key] ?? $field['default'] ?? ''),
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();

        return array_keys($methods);
    }
}
