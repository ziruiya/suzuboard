<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ServerRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RouteController extends Controller
{
    public function fetch(Request $request)
    {
        // F-P-08-13: use the standard success() wrapper and cap the
        // result set instead of returning every route row unbounded.
        $routes = ServerRoute::query()->orderBy('id')->limit(1000)->get();
        return $this->success($routes);
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'id' => 'nullable|integer',
            'remarks' => 'required|string|max:255',
            'match' => 'required|array|min:1',
            'match.*' => 'string|max:255',
            'action' => 'required|in:block,direct,dns,proxy',
            'action_value' => 'nullable|string|max:255'
        ], [
            'remarks.required' => '备注不能为空',
            'match.required' => '匹配值不能为空',
            'action.required' => '动作类型不能为空',
            'action.in' => '动作类型参数有误'
        ]);
        // F-P-08-11: array_filter with an explicit callback - the
        // bare form also dropped the legitimate match string '0'.
        $params['match'] = array_values(array_filter(
            $params['match'],
            fn ($v) => $v !== '' && $v !== null
        ));
        // F-P-08-12: the stale version-TODO marker on the
        // update branch below is removed; the branch is the live
        // update path, not version-gated compatibility code.
        if ($request->input('id')) {
            try {
                $route = ServerRoute::find($request->input('id'));
                if (!$route) {
                    return $this->fail([404, 'route not found']);
                }
                $route->update($params);
                return $this->success(true);
            } catch (\Throwable $e) {
                Log::error($e);
                return $this->fail([500,'保存失败']);
            }
        }
        try{
            ServerRoute::create($params);
            return $this->success(true);
        }catch(\Exception $e){
            Log::error($e);
            return $this->fail([500,'创建失败']);
        }
    }

    public function drop(Request $request)
    {
        $route = ServerRoute::find($request->input('id'));
        if (!$route) throw new ApiException('路由不存在');
        if (!$route->delete()) throw new ApiException('删除失败');
        return [
            'data' => true
        ];
    }
}
