<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\OrderSave;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Enterprise\EnterpriseSkuCatalog;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PlanService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3',
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
            'page_size' => 'nullable|integer|min:1|max:100',
        ]);
        // F-P-04-42: this endpoint previously returned the user's entire
        // order history in one unbounded get(). The live client already
        // pages (current=1&pageSize=100, see the storefront drive script);
        // honour and bound those parameters instead of ignoring them.
        $current = (int) $request->input('current', 1);
        $pageSize = (int) ($request->input('pageSize') ?? $request->input('page_size') ?? 100);
        $orders = Order::with('plan')
            ->where('user_id', $request->user()->id)
            ->when($request->input('status') !== null, function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->orderBy('created_at', 'DESC')
            ->forPage($current, $pageSize)
            ->get();

        return $this->success(OrderResource::collection($orders));
    }

    public function detail(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
        ]);
        $order = Order::with(['payment', 'plan'])
            ->where('user_id', $request->user()->id)
            ->where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        $order['try_out_plan_id'] = (int) admin_setting('try_out_plan_id');
        if (!$order->plan) {
            return $this->fail([400, __('Subscription plan does not exist')]);
        }
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->where('user_id', $order->user_id)->get();
        }
        return $this->success(OrderResource::make($order));
    }

    public function save(OrderSave $request)
    {
        $request->validate([
            'plan_id' => 'required|exists:App\Models\Plan,id',
            'period' => 'required|string'
        ]);

        $user = User::findOrFail($request->user()->id);
        $userService = app(UserService::class);

        if ($userService->isNotCompleteOrderByUserId($user->id)) {
            throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
        }

        $plan = Plan::findOrFail($request->input('plan_id'));
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $request->input('period'));

        // Model A (D06): the purchase page selects region -> usage in two
        // levels; the pair composes exactly one SKU code. An explicit
        // enterprise_purpose code (older clients) still wins when present.
        $purposeCode = $request->input('enterprise_purpose');
        if (!$purposeCode) {
            $purposeCode = EnterpriseSkuCatalog::compose(
                $request->input('enterprise_region'),
                $request->input('enterprise_usage')
            );
        }

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            $request->input('period'),
            $request->input('coupon_code'),
            $purposeCode,
            $request->input('machine_region'),
            $request->boolean('human_service')
        );

        return $this->success($order->trade_no);
    }

    // F-P-04-40: this controller previously carried a second,
    // divergent copy of the coupon application logic (use() plus a
    // coupon_id write on an unsaved order). It had no callers — the
    // one live path is OrderService::applyCoupon() during creation —
    // and, like the balance copy removed below, a future caller would
    // have re-introduced a forked money path, so it is deleted.

    // BALANCE-CAP-20261221: this controller previously carried a
    // second, divergent copy of the creation-time balance deduction
    // (deduct-at-creation semantics). It was uncalled dead code and a
    // money-path landmine — a future caller would have re-introduced
    // the exact defect this batch removes — so it is deleted. The one
    // balance path is OrderService::applyBalanceSplit() at creation
    // plus OrderService::settleBalanceAtCheckout() at checkout.

    public function checkout(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        $method = $request->input('method');
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->where('status', 0)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        if ($order->total_amount < 0) {
            return $this->fail([400, __('Order amount is invalid')]);
        }
        // Shard B2 payment-time precheck (contract §5 rules 1-2):
        // an unpaid order whose buyer would need a new attribution
        // must re-pass the candidate precheck before any money moves
        // — if every qualified shard lost eligibility since creation,
        // payment is refused here. An order's mere existence never
        // widens its payment eligibility; buyers with a formal
        // attribution are unaffected.
        $checkoutPlan = \App\Models\Plan::find($order->plan_id);
        if ($checkoutPlan && !app(\App\Services\Shard\ShardAttributionService::class)
            ->precheckPurchasable($request->user(), $checkoutPlan, time())) {
            return $this->fail([400, '该套餐已售罄，暂时无法支付']);
        }
        // BALANCE-CAP-20261221: settle the recorded balance portion
        // against the user's CURRENT balance before any fulfilment or
        // gateway step. Settlement re-caps the split (any shortfall
        // moves to the gateway side) and deducts atomically; it is
        // idempotent across repeated checkouts. If settlement fails,
        // the checkout fails closed — no free process, no gateway
        // quote on unsettled balance.
        $orderService = new OrderService($order);
        if (!$orderService->settleBalanceAtCheckout()) {
            return $this->fail([400, __('Request failed, please try again later')]);
        }
        $order = $order->fresh() ?? $order;
        // free process
        if ($order->total_amount <= 0) {
            $orderService = new OrderService($order);
            if (!$orderService->paid($order->trade_no))
                return $this->fail([400, '支付失败']);
            return response([
                'type' => -1,
                'data' => true
            ]);
        }
        $payment = Payment::find($method);
        if (!$payment || !$payment->enable) {
            return $this->fail([400, __('Payment method is not available')]);
        }
        $paymentService = new PaymentService($payment->payment, $payment->id);
        $order->handling_amount = NULL;
        if ($payment->handling_fee_fixed || $payment->handling_fee_percent) {
            $order->handling_amount = (int) round(($order->total_amount * ($payment->handling_fee_percent / 100)) + $payment->handling_fee_fixed);
        }
        $order->payment_id = $method;
        // SB-MONEY-015: persist this checkout's quote as a payment
        // attempt in the same transaction as the order update. A
        // later re-checkout overwrites the order's fields, but the
        // attempt rows keep every issued quote, so a callback for an
        // earlier attempt can still be reconciled against what that
        // gateway was actually told to charge.
        try {
            DB::transaction(function () use ($order, $method) {
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order payment method.');
                }
                // DUP-UPSTREAM-20261224 (order 709): every checkout used
                // to mint a fresh attempt, and each attempt's pay URL
                // made the gateway open a NEW upstream order for the
                // same out_trade_no — a buyer re-entering checkout a few
                // times left several upstream orders behind, only one
                // of which they actually paid. When this payment
                // instance's latest attempt for the order already
                // carries the identical quote, reuse it: re-issuing the
                // same quote must not mint another attempt. A changed
                // quote (method or payable) still records a new
                // attempt, exactly as SB-MONEY-015 requires.
                $payable = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
                $latest = \App\Models\OrderPaymentAttempt::where('order_id', $order->id)
                    ->where('payment_id', $method)
                    ->latest('id')
                    ->first();
                if (!$latest || (int) $latest->payable_cents !== $payable
                    || (int) $latest->handling_amount !== (int) ($order->handling_amount ?? 0)) {
                    \App\Models\OrderPaymentAttempt::create([
                        'order_id' => $order->id,
                        'payment_id' => $method,
                        'handling_amount' => (int) ($order->handling_amount ?? 0),
                        'payable_cents' => $payable,
                    ]);
                }
            });
        } catch (\Exception $e) {
            return $this->fail([400, __('Request failed, please try again later')]);
        }
        $result = $paymentService->pay([
            'trade_no' => $tradeNo,
            'total_amount' => isset($order->handling_amount) ? ($order->total_amount + $order->handling_amount) : $order->total_amount,
            'user_id' => $order->user_id,
            'stripe_token' => $request->input('token')
        ]);
        return response([
            'type' => $result['type'],
            'data' => $result['data']
        ]);
    }

    public function check(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        return $this->success($order->status);
    }

    public function getPaymentMethod()
    {
        $methods = Payment::select([
            'id',
            'name',
            'payment',
            'icon',
            'handling_fee_fixed',
            'handling_fee_percent'
        ])
            ->where('enable', 1)
            ->orderBy('sort', 'ASC')
            ->get();

        return $this->success($methods);
    }

    public function cancel(Request $request)
    {
        if (empty($request->input('trade_no'))) {
            return $this->fail([422, __('Invalid parameter')]);
        }
        $order = Order::where('trade_no', $request->input('trade_no'))
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        if ($order->status !== 0) {
            return $this->fail([400, __('You can only cancel pending orders')]);
        }
        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            return $this->fail([400, __('Cancel failed')]);
        }
        return $this->success(true);
    }
}
