<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CouponGenerate extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'generate_count' => 'nullable|integer|min:1|max:500',
            'name' => 'required|string|max:255',
            'type' => 'required|in:1,2',
            // F-P-10-29: value is cents for type 1 and a percentage for
            // type 2 — never negative, and a percentage never above 100.
            'value' => ['required', 'integer', 'min:0', function ($attribute, $value, $fail): void {
                if ((int) $this->input('type') === 2 && (int) $value > 100) {
                    $fail('比例型优惠券的值不能超过100');
                }
            }],
            'started_at' => 'required|integer',
            'ended_at' => 'required|integer|after_or_equal:started_at',
            'limit_use' => 'nullable|integer|min:0',
            'limit_use_with_user' => 'nullable|integer|min:0',
            'limit_plan_ids' => 'nullable|array',
            'limit_period' => 'nullable|array',
            'code' => ''
        ];
    }

    public function messages()
    {
        return [
            'generate_count.integer' => '生成数量必须为数字',
            'generate_count.max' => '生成数量最大为500个',
            'name.required' => '名称不能为空',
            'type.required' => '类型不能为空',
            'type.in' => '类型格式有误',
            'value.required' => '金额或比例不能为空',
            'value.integer' => '金额或比例格式有误',
            'started_at.required' => '开始时间不能为空',
            'started_at.integer' => '开始时间格式有误',
            'ended_at.required' => '结束时间不能为空',
            'ended_at.integer' => '结束时间格式有误',
            'limit_use.integer' => '最大使用次数格式有误',
            'limit_use_with_user.integer' => '限制用户使用次数格式有误',
            'limit_plan_ids.array' => '指定订阅格式有误',
            'limit_period.array' => '指定周期格式有误'
        ];
    }
}
