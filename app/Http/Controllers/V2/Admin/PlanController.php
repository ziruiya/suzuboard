<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Jobs\NodeUserSyncJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $plans = Plan::orderBy('sort', 'ASC')
            ->with([
                'group:id,name'
            ])
            ->withCount([
                'users',
                'users as active_users_count' => function ($query) {
                    $query->where(function ($q) {
                        $q->where('expired_at', '>', time())
                          ->orWhereNull('expired_at');
                    });
                }
            ])
            ->get();

        return $this->success($plans);
    }

    public function save(PlanSave $request)
    {
        $params = $request->validated();
        
        if ($request->input('id')) {
            $plan = Plan::find($request->input('id'));
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            
            DB::beginTransaction();
            try {
                if ($request->input('force_update')) {
                    $entitlements = [
                        'group_id' => $params['group_id'],
                        'transfer_enable' => $params['transfer_enable'] * 1073741824,
                        'speed_limit' => $params['speed_limit'],
                        'device_limit' => $params['device_limit'],
                    ];
                    $groupIds = [];
                    User::where('plan_id', $plan->id)
                        ->select('id', 'group_id')
                        ->lockForUpdate()
                        ->chunkById(500, function ($users) use ($entitlements, &$groupIds) {
                            foreach ($users as $user) {
                                if ($user->group_id !== null) {
                                    $groupIds[(int) $user->group_id] = true;
                                }
                            }
                            if ($entitlements['group_id'] !== null) {
                                $groupIds[(int) $entitlements['group_id']] = true;
                            }
                            User::whereKey($users->modelKeys())->update($entitlements);
                        });
                    if ($groupIds !== []) {
                        DB::afterCommit(fn () => NodeUserSyncJob::refreshGroups(array_keys($groupIds)));
                    }
                }
                // F-P-07-21: a failed update() (e.g. intercepted by a
                // model event) must not be reported as success.
                if (!$plan->update($params)) {
                    DB::rollBack();
                    return $this->fail([500, '保存失败']);
                }
                DB::commit();
                return $this->success(true);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }
        if (!Plan::create($params)) {
            return $this->fail([500, '创建失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        // F-P-07-20: the reference checks and the delete used to run
        // unguarded — a reference created between check and delete was
        // deleted over. All three steps now run in one transaction
        // with the plan row locked, so the check outcome still holds
        // at delete time.
        return DB::transaction(function () use ($request) {
            $plan = Plan::where('id', $request->input('id'))->lockForUpdate()->first();
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            if (Order::where('plan_id', $plan->id)->exists()) {
                return $this->fail([400201, '该订阅下存在订单无法删除']);
            }
            if (User::where('plan_id', $plan->id)->exists()) {
                return $this->fail([400201, '该订阅下存在用户无法删除']);
            }
            return $this->success($plan->delete());
        });
    }

    public function update(Request $request)
    {
        // F-P-07-19: show/renew/sell are boolean-semantics columns;
        // validate and normalise them instead of writing arbitrary
        // request strings into the plan's on/off-shelf state.
        $updateData = $request->validate([
            'show' => 'sometimes|boolean',
            'renew' => 'sometimes|boolean',
            'sell' => 'sometimes|boolean',
        ]);
        $updateData = array_map(fn ($v) => (int) (bool) $v, $updateData);

        $plan = Plan::find($request->input('id'));
        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        try {
            $plan->update($updateData);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ]);

        try {
            DB::transaction(function () use ($params): void {
                foreach ($params['ids'] as $position => $id) {
                    if (!is_int($position) || !(is_int($id) || (is_string($id) && ctype_digit($id)))) {
                        throw new ApiException('参数有误');
                    }
                    $record = Plan::query()->lockForUpdate()->find($id);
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
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }
}
