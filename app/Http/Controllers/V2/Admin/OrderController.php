<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderAssign;
use App\Http\Requests\Admin\OrderUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\UserService;
use App\Traits\AdminFilterWhitelist;
use App\Utils\AdminSorting;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    use AdminFilterWhitelist;

    // FIX-P10: v2_order columns open to admin filtering (sorting is
    // already whitelisted by AdminSorting against the table schema).
    // Credential-free table; list follows the base migration plus the
    // columns added by later migrations (enterprise/machine/topup/
    // snapshot/human-service, refund_amount renamed to surplus_credit).
    private const FILTERABLE_COLUMNS = [
        'id', 'invite_user_id', 'user_id', 'plan_id', 'coupon_id',
        'payment_id', 'type', 'period', 'trade_no', 'callback_no',
        'total_amount', 'handling_amount', 'discount_amount',
        'surplus_amount', 'surplus_credit', 'balance_amount',
        'surplus_order_ids', 'status', 'commission_status',
        'commission_balance', 'actual_commission_balance', 'paid_at',
        'enterprise_purpose_code', 'enterprise_kit_id',
        'machine_region_code', 'human_service', 'topup_portions',
        'plan_snapshot', 'created_at', 'updated_at',
    ];

    public function detail(Request $request)
    {
        $order = Order::with(['user', 'plan', 'commission_log', 'invite_user'])->find($request->input('id'));
        if (!$order)
            return $this->fail([400202, '订单不存在']);
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        $order['period'] = PlanService::getLegacyPeriod((string) $order->period);
        return $this->success($order);
    }

    public function fetch(Request $request)
    {
        // F-P-07-09: pagination inputs are clamped before they reach
        // paginate() — a huge pageSize must not load the whole table
        // and non-numeric / negative values must not hit paginator
        // exception paths.
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = (int) $request->input('pageSize', 10);
        $pageSize = $pageSize >= 1 ? min($pageSize, 100) : 10;
        $orderModel = Order::with('plan:id,name');

        if ($request->boolean('is_commission')) {
            $orderModel->whereNotNull('invite_user_id')
                ->whereNotIn('status', [0, 2])
                ->where('commission_balance', '>', 0);
        }

        $this->applyFiltersAndSorts($request, $orderModel);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $paginatedResults */
        $paginatedResults = $orderModel
            ->latest('created_at')
            ->paginate(
                perPage: $pageSize,
                page: $current
            );

        $paginatedResults->getCollection()->transform(function ($order) {
            $orderArray = $order->toArray();
            $orderArray['period'] = PlanService::getLegacyPeriod((string) $order->period);
            return $orderArray;
        });

        return $this->paginate($paginatedResults);
    }

    private function applyFiltersAndSorts(Request $request, Builder $builder): void
    {
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    private function applyFilters(Request $request, Builder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        collect($request->input('filter'))->each(function ($filter) use ($builder) {
            if (!is_array($filter)
                || !$this->isWhitelistedFilterColumn($filter['id'] ?? null, self::FILTERABLE_COLUMNS)
                || !array_key_exists('value', $filter)) {
                return;
            }
            $field = $filter['id'];
            $value = $filter['value'];

            $builder->where(function ($query) use ($field, $value) {
                $this->buildFilterQuery($query, $field, $value);
            });
        });
    }

    private function buildFilterQuery(Builder $query, string $field, mixed $value): void
    {
        // Handle array values for 'in' operations
        if (is_array($value)) {
            $query->whereIn($field, $value);
            return;
        }

        // Handle operator-based filtering
        if (!is_string($value) || !str_contains($value, ':')) {
            $query->where($field, 'like', "%{$value}%");
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);
        $operator = strtolower($operator);

        if ($operator === 'null' || $operator === 'notnull') {
            if ($operator === 'null') {
                $query->whereNull($field);
            } else {
                $query->whereNotNull($field);
            }
            return;
        }

        // Convert numeric strings to appropriate type
        if (is_numeric($filterValue)) {
            $filterValue = strpos($filterValue, '.') !== false
                ? (float) $filterValue
                : (int) $filterValue;
        }

        // F-P-07-13: an unrecognised operator prefix is NOT silently
        // downgraded to a like-match on the stripped remainder (that
        // quietly changed the filter's meaning, e.g. an order-number
        // fragment matching unrelated rows). The whole value is then
        // treated as the literal search string it was written as.
        if (!in_array($operator, ['eq', 'gt', 'gte', 'lt', 'lte', 'like', 'notlike'], true)) {
            $query->where($field, 'like', "%{$value}%");
            return;
        }

        // Apply operator
        $query->where($field, match ($operator) {
            'eq' => '=',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            'like' => 'like',
            'notlike' => 'not like',
        }, match ($operator) {
            'like', 'notlike' => "%{$filterValue}%",
            default => $filterValue
        });
    }

    private function applySorting(Request $request, Builder $builder): void
    {
        $sorts = AdminSorting::normalize(
            $request->input('sort', []),
            $request->input('sort_type', 'DESC'),
            $builder->getModel()
        );

        foreach ($sorts as [$field, $direction]) {
            $builder->orderBy($field, $direction);
        }
    }

    public function paid(Request $request)
    {
        $note = $request->input('note');
        if (!is_string($note) || trim($note) === '') {
            return $this->fail([400, '请填写人工补单备注']);
        }
        // FIX-P7 (F-P-07-10): the status check and the money-moving
        // service call must be atomic. Previously the order was read
        // without a lock and checked outside any transaction, so two
        // concurrent requests (manual paid vs cancel, or two manual
        // paids) could both pass the status check and race to write.
        // Mirror update(): transaction + lockForUpdate + re-check of
        // the status on the locked row before touching OrderService.
        try {
            return DB::transaction(function () use ($request, $note) {
                $order = Order::where('trade_no', $request->input('trade_no'))
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    return $this->fail([400202, '订单不存在']);
                }
                if ((int) $order->status !== 0)
                    return $this->fail([400, '只能对待支付的订单进行操作']);

                $orderService = new OrderService($order);
                // SB-MONEY-004: callback_no carries a unique index (AUD-040), so
                // the constant 'manual_operation' made every manual confirmation
                // after the first one fail. Manual receipts get a per-order
                // identifier instead.
                if ($orderService->applyPayment('manual_operation_' . $order->trade_no, null, [
                    'note' => trim($note), 'admin_id' => $request->user()?->id,
                ]) !== OrderService::PAYMENT_APPLIED) {
                    return $this->fail([500, '更新失败']);
                }
                return $this->success(true);
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '更新失败']);
        }
    }

    public function cancel(Request $request)
    {
        // FIX-P7 (F-P-07-10): same atomicity contract as paid() above —
        // transaction + lockForUpdate + status re-check on the locked
        // row, so a concurrent paid() cannot interleave between the
        // check and OrderService::cancel().
        try {
            return DB::transaction(function () use ($request) {
                $order = Order::where('trade_no', $request->input('trade_no'))
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    return $this->fail([400202, '订单不存在']);
                }
                if ((int) $order->status !== 0)
                    return $this->fail([400, '只能对待支付的订单进行操作']);

                $orderService = new OrderService($order);
                if (!$orderService->cancel()) {
                    return $this->fail([400, '更新失败']);
                }
                return $this->success(true);
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '更新失败']);
        }
    }

    public function update(OrderUpdate $request)
    {
        $params = $request->only([
            'commission_status'
        ]);

        try {
            return DB::transaction(function () use ($request, $params) {
                $order = Order::where('trade_no', $request->input('trade_no'))
                    ->lockForUpdate()
                    ->first();
                if (!$order) {
                    return $this->fail([400202, '订单不存在']);
                }

                // SB-MONEY-005: commission_status drives real payouts, so its
                // transitions are constrained. A paid-out order is final (it
                // could previously be re-queued and paid a second time), and
                // only a completed order may enter the payout queue (unpaid or
                // cancelled orders could previously be queued and paid).
                if (isset($params['commission_status'])) {
                    if ((int) $order->commission_status === 2) {
                        return $this->fail([400, '佣金已发放，不可再变更状态']);
                    }
                    if ((int) $params['commission_status'] === 1
                        && (int) $order->status !== Order::STATUS_COMPLETED) {
                        return $this->fail([400, '只有已完成订单可以进入佣金发放队列']);
                    }
                }

                // D-P1-19: commission_status is not mass-assignable; this
                // admin-only transition writes it via forceFill().
                $order->forceFill($params)->save();

                return $this->success(true);
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '更新失败']);
        }
    }

    public function assign(OrderAssign $request)
    {
        $plan = Plan::find($request->input('plan_id'));
        $user = User::byEmail($request->input('email'))->first();

        if (!$user) {
            return $this->fail([400202, '该用户不存在']);
        }

        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        $userService = new UserService();
        if ($userService->isNotCompleteOrderByUserId($user->id)) {
            return $this->fail([400, '该用户还有待支付的订单，无法分配']);
        }

        try {
            DB::beginTransaction();
            $order = new Order();
            $orderService = new OrderService($order);
            $order->user_id = $user->id;
            $order->plan_id = $plan->id;
            $period = $request->input('period');
            // F-P-07-11: convert once and judge the converted value
            // directly below; re-running getPeriodKey() on the already
            // converted key silently breaks the reset-traffic check if
            // the conversion is ever non-idempotent.
            $order->period = PlanService::getPeriodKey((string) $period);
            $order->trade_no = Helper::guid();
            $order->total_amount = $request->input('total_amount');

            if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
                $order->type = Order::TYPE_RESET_TRAFFIC;
            } else if ($user->plan_id !== NULL && $order->plan_id !== $user->plan_id) {
                $order->type = Order::TYPE_UPGRADE;
            } else if ($user->expired_at > time() && $order->plan_id == $user->plan_id) {
                $order->type = Order::TYPE_RENEWAL;
            } else {
                $order->type = Order::TYPE_NEW_PURCHASE;
            }

            $orderService->setInvite($user);

            if (!$order->save()) {
                DB::rollBack();
                return $this->fail([500, '订单创建失败']);
            }

            // SB-MONEY-012: run the same fulfilment initialization as
            // user checkout (enterprise purpose + kit hold, machine
            // region + fulfilment record). Without it an admin-created
            // business order could be paid and completed while no
            // delivery record existed at all.
            $orderService->initializeBusinessEntitlements(
                $order,
                $plan,
                $user,
                $request->input('enterprise_purpose'),
                $request->input('machine_region')
            );

            DB::commit();
        } catch (\App\Exceptions\ApiException $e) {
            DB::rollBack();
            return $this->fail([400, $e->getMessage()]);
        } catch (\Exception $e) {
            // F-P-07-12: every other method in this controller funnels
            // failures through fail(); a raw rethrow made the error
            // surface depend on the exception type (framework 500 +
            // stack). Log it and return the same controlled shape.
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '订单创建失败']);
        }

        return $this->success($order->trade_no);
    }
}
