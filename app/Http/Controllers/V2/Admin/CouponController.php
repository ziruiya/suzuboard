<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CouponGenerate;
use App\Http\Requests\Admin\CouponSave;
use App\Models\Coupon;
use App\Traits\AdminFilterWhitelist;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CouponController extends Controller
{
    use AdminFilterWhitelist;

    // FIX-P10: v2_coupon columns open to admin filtering/sorting.
    private const FILTER_AND_SORT_COLUMNS = [
        'id', 'code', 'name', 'type', 'value', 'show', 'limit_use',
        'limit_use_with_user', 'limit_plan_ids', 'limit_period',
        'started_at', 'ended_at', 'created_at', 'updated_at',
    ];

    private function applyFiltersAndSorts(Request $request, $builder)
    {
        if ($request->has('filter')) {
            collect($request->input('filter'))->each(function ($filter) use ($builder) {
                if (!is_array($filter)
                    || !$this->isWhitelistedFilterColumn($filter['id'] ?? null, self::FILTER_AND_SORT_COLUMNS)
                    || !array_key_exists('value', $filter)) {
                    return;
                }
                $key = $filter['id'];
                $value = $filter['value'];
                $builder->where(function ($query) use ($key, $value) {
                    if (is_array($value)) {
                        $query->whereIn($key, $value);
                    } else {
                        $query->where($key, 'like', "%{$value}%");
                    }
                });
            });
        }

        if ($request->has('sort')) {
            collect($request->input('sort'))->each(function ($sort) use ($builder) {
                if (!is_array($sort)
                    || !$this->isWhitelistedFilterColumn($sort['id'] ?? null, self::FILTER_AND_SORT_COLUMNS)) {
                    return;
                }
                $key = $sort['id'];
                $value = !empty($sort['desc']) ? 'DESC' : 'ASC';
                $builder->orderBy($key, $value);
            });
        }
    }
    public function fetch(Request $request)
    {
        // F-P-05-23: bound the pagination parameters; an unchecked
        // pageSize could pull the whole coupon table in one response.
        $request->validate([
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $current = (int) $request->input('current', 1);
        $pageSize = (int) $request->input('pageSize', 10);
        $builder = Coupon::query();
        $this->applyFiltersAndSorts($request, $builder);
        $coupons = $builder
            ->orderBy('created_at', 'desc')
            ->paginate($pageSize, ["*"], 'page', $current);
        return $this->paginate($coupons);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|numeric',
            'show' => 'nullable|boolean'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        try {
            DB::transaction(function () use ($params): void {
                $coupon = Coupon::find($params['id']);
                if (!$coupon) {
                    throw new ApiException('优惠券不存在', 400201);
                }
                if (!$coupon->update($params)) {
                    throw new \RuntimeException('保存失败');
                }
            });
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        $coupon = Coupon::find($request->input('id'));
        if (!$coupon) {
            return $this->fail([400202, '优惠券不存在']);
        }
        $coupon->show = !$coupon->show;
        if (!$coupon->save()) {
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    public function generate(CouponGenerate $request)
    {
        if ($request->input('generate_count')) {
            return $this->multiGenerate($request);
        }

        $params = $request->validated();
        if (!$request->input('id')) {
            if (!isset($params['code'])) {
                $params['code'] = Helper::randomChar(8);
            }
            if (!Coupon::create($params)) {
                return $this->fail([500, '创建失败']);
            }
        } else {
            // F-P-05-20: a missing coupon id must take the same 400202
            // business path as show()/drop(), not dereference null
            // (an \Error the old \Exception catch could not catch).
            $couponToUpdate = Coupon::find($request->input('id'));
            if (!$couponToUpdate) {
                return $this->fail([400202, '优惠券不存在']);
            }
            try {
                $couponToUpdate->update($params);
            } catch (\Throwable $e) {
                \Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }

        return $this->success(true);
    }

    private function multiGenerate(CouponGenerate $request)
    {
        $coupons = [];
        $coupon = $request->validated();
        $coupon['created_at'] = $coupon['updated_at'] = time();
        $coupon['show'] = 1;
        unset($coupon['generate_count']);
        for ($i = 0; $i < $request->input('generate_count'); $i++) {
            $coupon['code'] = Helper::randomChar(8);
            array_push($coupons, $coupon);
        }
        try {
            DB::beginTransaction();
            if (
                !Coupon::insert(array_map(function ($item) use ($coupon) {
                    // format data
                    // F-P-05-22: encode this row's own fields ($item),
                    // not the outer template row's ($coupon).
                    if (isset($item['limit_plan_ids']) && is_array($item['limit_plan_ids'])) {
                        $item['limit_plan_ids'] = json_encode($item['limit_plan_ids']);
                    }
                    if (isset($item['limit_period']) && is_array($item['limit_period'])) {
                        $item['limit_period'] = json_encode($item['limit_period']);
                    }
                    return $item;
                }, $coupons))
            ) {
                throw new \Exception();
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->fail([500, '生成失败']);
        }

        // R2-P2-044 (F-P-05-21): build the export with fputcsv so every
        // field is quoted/escaped per RFC 4180 (commas, quotes and
        // newlines in admin-controlled fields such as the coupon name
        // can no longer break the column structure), neutralize CSV
        // formula injection for spreadsheet readers, and return a real
        // download response instead of a bare echo without headers.
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['名称', '类型', '金额或比例', '开始时间', '结束时间', '可用次数', '可用于订阅', '券码', '生成时间']);
        foreach ($coupons as $coupon) {
            $type = ['', '金额', '比例'][$coupon['type']];
            $value = ['', ($coupon['value'] / 100), $coupon['value']][$coupon['type']];
            $startTime = date('Y-m-d H:i:s', $coupon['started_at']);
            $endTime = date('Y-m-d H:i:s', $coupon['ended_at']);
            $limitUse = $coupon['limit_use'] ?? '不限制';
            $createTime = date('Y-m-d H:i:s', $coupon['created_at']);
            $limitPlanIds = isset($coupon['limit_plan_ids']) ? implode("/", $coupon['limit_plan_ids']) : '不限制';
            fputcsv($stream, array_map(
                fn ($cell) => $this->csvSafeCell($cell),
                [$coupon['name'], $type, $value, $startTime, $endTime, $limitUse, $limitPlanIds, $coupon['code'], $createTime]
            ));
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="coupons.csv"',
        ]);
    }

    /**
     * R2-P2-044 (F-P-05-21): a cell whose first non-whitespace character
     * is one of = + - @ (or a leading tab/CR) is interpreted as a formula
     * by spreadsheet applications; prefix it with a single quote so it is
     * rendered as inert text.
     */
    private function csvSafeCell(mixed $cell): mixed
    {
        if (is_string($cell) && preg_match('/^\s*[=+\-@\t\r]/', $cell)) {
            return "'" . $cell;
        }
        return $cell;
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        $coupon = Coupon::find($request->input('id'));
        if (!$coupon) {
            return $this->fail([400202, '优惠券不存在']);
        }
        if (!$coupon->delete()) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }
}
