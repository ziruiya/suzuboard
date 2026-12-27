<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\Payment\PaymentSecretStore;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function getPaymentMethods()
    {
        $methods = [];

        $pluginMethods = PaymentService::getAllPaymentMethodNames();
        $methods = array_merge($methods, $pluginMethods);

        return $this->success(array_unique($methods));
    }

    private function supports(string $method): bool
    {
        try {
            return (new PaymentService($method))->supportsIndependentVerification();
        } catch (ApiException) {
            return false;
        }
    }

    private function reviewed(string $method, array $config): bool
    {
        $ref = $config['verification_review_ref'] ?? null;
        return $this->supports($method) || (is_string($ref) && trim($ref) !== '');
    }

    public function fetch()
    {
        $payments = Payment::orderBy('sort', 'ASC')->get()->makeVisible('config');
        foreach ($payments as $k => $v) {
            // F-P-07-17: the per-payment 'Payment config read' info log
            // was removed — one line per payment per list view was log
            // noise with no audit value (reads of secret material are
            // covered by the fingerprint-only exposure below).
            $config = PaymentSecretStore::config($v->config ?? []);
            $referenced = array_key_exists('key_secret_ref', $config);
            $secret = $referenced ? app(PaymentSecretStore::class)->read($config['key_secret_ref']) : $config;
            // FIX-P4 (F-P-06-101): redact EVERY secret-bearing field,
            // not just the one literally named 'key'. Each gateway
            // plugin names its credentials differently (private_key,
            // *_ipn_secret, *_api_key, *_webhook_key, *_app_secret,
            // token, password, ...); all of them are stripped
            // recursively before the config reaches the admin frontend.
            // Only the derived 'key' fingerprint metadata below is
            // exposed, exactly as before.
            $config = $this->redactConfigSecrets($config, $this->visibleConfigFields($v->payment, $v->id));
            $config['key_fingerprint'] = isset($secret['key']) ? substr(hash('sha256', $secret['key']), 0, 8) : null;
            $config['key_version'] = $referenced ? ($secret['version'] ?? null) : null;
            $config['key_source'] = $referenced ? 'secret_ref' : 'db';
            $v->config = $config;
            $v->supports_independent_verification = $this->supports($v->payment);
            $notifyUrl = url("/api/v1/guest/payment/notify/{$v->payment}/{$v->uuid}");
            if ($v->notify_domain) {
                $parseUrl = parse_url($notifyUrl);
                $notifyUrl = $v->notify_domain . $parseUrl['path'];
            }
            $payments[$k]['notify_url'] = $notifyUrl;
        }
        return $this->success($payments);
    }

    /**
     * FIX-P4 (F-P-06-101): fragments that mark a payment-config field
     * as secret-bearing, whatever the plugin named it. Matching is on
     * the lowercased field name and recurses into nested config arrays.
     */
    private const SECRET_FIELD_FRAGMENTS = [
        'key', 'secret', 'token', 'password', 'passwd', 'pwd', 'pass',
        'private', 'credential', 'auth', 'hmac', 'seed', 'mnemonic',
        'cert', 'sign', 'dsn', 'webhook',
    ];

    /**
     * FIX-P7 (F-P-07-14): non-secret config fields that may reach the
     * admin frontend. The previous fragment blacklist alone left the
     * completeness of redaction to each plugin's naming habits: a
     * credential named pwd / pass / cert / sign / dsn / webhook (no
     * _key/_secret suffix) survived it untouched. Redaction is now
     * default-deny at the top level — a field is visible only when it
     * is listed here or declared by the gateway plugin's own form()
     * (see visibleConfigFields()) — and the fragment list (extended
     * with the names above) still wins over the allowlist at every
     * nesting level, so a declared-but-secret field stays stripped.
     */
    private const NON_SECRET_CONFIG_FIELDS = [
        'url', 'pid', 'type', 'app_id', 'product_name',
        'btcpay_url', 'btcpay_storeid',
        'coinpayments_merchant_id', 'coinpayments_currency',
        'coinbase_url',
        'mgate_url', 'mgate_app_id', 'mgate_source_currency',
        'merchant_id', 'store_id', 'currency', 'source_currency',
        'verification_review_ref',
    ];

    private function visibleConfigFields(string $method, mixed $id): array
    {
        $fields = self::NON_SECRET_CONFIG_FIELDS;
        try {
            // form() keys are the plugin's declared config schema; its
            // values are discarded here, only the field names are used.
            foreach ((new PaymentService($method, $id))->form() as $field => $_) {
                $fields[] = strtolower((string) $field);
            }
        } catch (\Throwable) {
            // Unknown/unloadable gateway: fall back to the static list.
        }
        return array_values(array_unique($fields));
    }

    private function redactConfigSecrets(array $config, ?array $visibleFields = null): array
    {
        foreach ($config as $field => $value) {
            if (is_string($field)) {
                // F-P-07-15: match whole name TOKENS (split on
                // non-alphanumerics), not raw substrings — substring
                // matching also deleted legitimate non-secret fields
                // whose names merely contain a fragment ('author'
                // contains 'auth', 'monkey' contains 'key'), and the
                // frontend would then persist the loss on re-save.
                $tokens = preg_split('/[^a-z0-9]+/', strtolower($field)) ?: [];
                if (array_intersect($tokens, self::SECRET_FIELD_FRAGMENTS)) {
                    unset($config[$field]);
                    continue;
                }
                if ($visibleFields !== null && !in_array($field, $visibleFields, true)) {
                    unset($config[$field]);
                    continue;
                }
            }
            if (is_array($value)) {
                $config[$field] = $this->redactConfigSecrets($value);
            }
        }
        return $config;
    }

    public function getPaymentForm(Request $request)
    {
        try {
            $paymentService = new PaymentService($request->input('payment'), $request->input('id'));
            return $this->success(collect($paymentService->form()));
        } catch (\Exception $e) {
            return $this->fail([400, '支付方式不存在或未启用']);
        }
    }

    public function show(Request $request)
    {
        // F-P-07-16: toggling a payment method follows the same
        // confirm + audit convention as RelayController writes.
        if (!$request->boolean('confirm')) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $payment = Payment::find($request->input('id'));
        if (!$payment)
            return $this->fail([400202, '支付方式不存在']);
        if (!$payment->enable && !$this->reviewed($payment->payment, PaymentSecretStore::config($payment->config ?? []))) {
            return $this->fail([400, '支付插件未通过独立查单评审']);
        }
        $payment->enable = !$payment->enable;
        if (!$payment->save())
            return $this->fail([500, '保存失败']);
        Log::info('payment.enable_toggled', [
            'admin_id' => $request->user()?->id,
            'payment_id' => $payment->id,
            'enable' => (bool) $payment->enable,
        ]);
        return $this->success(true);
    }

    public function save(Request $request)
    {
        if (!admin_setting('app_url')) {
            return $this->fail([400, '请在站点配置中配置站点地址']);
        }
        $params = $request->validate([
            'name' => 'required',
            'icon' => 'nullable',
            'payment' => 'required|string',
            'config' => 'required',
            'enable' => 'sometimes|boolean',
            'notify_domain' => 'nullable|url',
            'handling_fee_fixed' => 'nullable|integer',
            'handling_fee_percent' => 'nullable|numeric|between:0,100'
        ], [
            'name.required' => '显示名称不能为空',
            'payment.required' => '网关参数不能为空',
            'config.required' => '配置参数不能为空',
            'notify_domain.url' => '自定义通知域名格式有误',
            'handling_fee_fixed.integer' => '固定手续费格式有误',
            'handling_fee_percent.between' => '百分比手续费范围须在0-100之间'
        ]);
        $payment = $request->input('id') ? Payment::find($request->input('id')) : new Payment();
        if (!$payment) {
            return $this->fail([400202, '支付方式不存在']);
        }
        if (!$payment->exists) {
            $params['uuid'] = Helper::randomChar(8);
        }
        try {
            $config = PaymentSecretStore::config($params['config']);
            $old = PaymentSecretStore::config($payment->config ?? []);
        } catch (\InvalidArgumentException) {
            return $this->fail([400, '配置参数有误']);
        }
        $params['enable'] = $params['enable'] ?? $payment->enable ?? false;
        if ($params['enable'] && !$this->reviewed($params['payment'], $config)) {
            return $this->fail([400, '支付插件未通过独立查单评审']);
        }
        $key = $config['key'] ?? '';
        if (!is_string($key)) {
            return $this->fail([400, '密钥格式有误']);
        }
        unset($config['key_fingerprint'], $config['key_source'], $config['key_version'], $config['key']);
        if (array_key_exists('key_secret_ref', $old)) {
            $config['key_secret_ref'] = $old['key_secret_ref'];
        }
        if (array_key_exists('key_secret_ref', $config)) {
            $store = app(PaymentSecretStore::class);
            if (trim($key) !== '') {
                $store->rotate($config['key_secret_ref'], $key);
            } else {
                $store->read($config['key_secret_ref']);
            }
        } elseif (trim($key) !== '' || isset($old['key'])) {
            $config['key'] = trim($key) !== '' ? $key : $old['key'];
        }
        $params['config'] = $config;
        try {
            $payment->fill($params);
            // D-P1-19: config (gateway credentials), enable and uuid are
            // not mass-assignable on Payment; this admin save path is
            // their service layer, so write them via forceFill.
            $sensitive = ['config' => $params['config'], 'enable' => $params['enable']];
            if (isset($params['uuid'])) {
                $sensitive['uuid'] = $params['uuid'];
            }
            $saved = $payment->forceFill($sensitive)->save();
        } catch (\Throwable $e) {
            Log::error('Payment config persistence failed', ['payment_id' => $payment->id, 'exception' => $e::class]);
            $saved = false;
        }
        if (!$saved) {
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        // F-P-07-16: confirm gate + audit log, same convention as show().
        if (!$request->boolean('confirm')) {
            return $this->fail([422, 'write operations require confirm=true']);
        }
        $payment = Payment::find($request->input('id'));
        if (!$payment)
            return $this->fail([400202, '支付方式不存在']);
        // F-P-07-18: refuse to orphan historical orders — their
        // payment_id would dangle with no way to resolve the method.
        if (Order::where('payment_id', $payment->id)->exists()) {
            return $this->fail([400201, '该支付方式已被订单使用，无法删除']);
        }
        $deleted = $payment->delete();
        if ($deleted) {
            Log::info('payment.deleted', [
                'admin_id' => $request->user()?->id,
                'payment_id' => $payment->id,
                'payment' => $payment->payment,
            ]);
        }
        return $this->success($deleted);
    }


    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ], [
            'ids.required' => '参数有误',
            'ids.array' => '参数有误'
        ]);
        try {
            DB::transaction(function () use ($params): void {
                foreach ($params['ids'] as $position => $id) {
                    if (!is_int($position) || !(is_int($id) || (is_string($id) && ctype_digit($id)))) {
                        throw new ApiException('参数有误');
                    }
                    $record = Payment::query()->lockForUpdate()->find($id);
                    if (!$record) {
                        throw new ApiException('参数有误');
                    }
                    if (!$record->update(['sort' => $position + 1])) {
                        throw new \RuntimeException('保存失败');
                    }
                }
            });
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }
}
