<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficTopupService;
use Illuminate\Http\Request;

/**
 * 追加流量 (traffic topup, SPEC TRAFFIC-TOPUP-20261208 §6;
 * TOPUP-PAID-20261212 for the purchase action).
 *
 * status/claim answer with the service's status block inside the
 * standard success envelope — purchasable / cap_reached /
 * ineligible are business states, not HTTP errors. Only a missing
 * user follows the existing fail() convention (same as
 * UserController::info). claim is the retired free claim: it stays
 * registered for contract compatibility and always answers with
 * the 'disabled' verdict.
 *
 * purchase creates a TYPE_TRAFFIC_TOPUP order and returns its
 * trade_no; payment then runs through the ordinary order checkout
 * (POST /user/order/checkout) and the grant lands when the paid
 * order opens. Business refusals (ineligible, cap exceeded, an
 * unpaid order already open) surface as ApiException from
 * OrderService::createTopupOrder(), exactly like plan purchases.
 */
class TrafficTopupController extends Controller
{
    public function status(Request $request, TrafficTopupService $service)
    {
        $user = $this->freshUser($request);
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        return $this->success($service->status($user));
    }

    public function claim(Request $request, TrafficTopupService $service)
    {
        $user = $this->freshUser($request);
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        $result = $service->claim($user);
        // R2 (M-06): the user vanished between the auth lookup and
        // the service's row lock — a failure, not a business state.
        if ($result === null) {
            return $this->fail([400, __('The user does not exist')]);
        }
        return $this->success($result);
    }

    public function purchase(Request $request)
    {
        $request->validate([
            'portions' => 'required|integer|min:1|max:'
                . TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE,
        ]);
        $user = $this->freshUser($request);
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        $order = OrderService::createTopupOrder(
            $user,
            (int) $request->input('portions')
        );
        return $this->success([
            'trade_no' => $order->trade_no,
            'total_amount' => (int) $order->total_amount,
            'balance_amount' => (int) ($order->balance_amount ?? 0),
            'portions' => (int) $order->topup_portions,
            'amount_bytes' => (int) $order->topup_portions * TrafficTopupService::AMOUNT_BYTES,
        ]);
    }

    private function freshUser(Request $request): ?User
    {
        $authUser = $request->user();
        if (!$authUser) {
            return null;
        }
        return User::find($authUser->id);
    }
}
