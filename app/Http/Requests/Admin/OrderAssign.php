<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

class OrderAssign extends FormRequest
{
    use NormalizesEmail;
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'plan_id' => 'required|integer|exists:v2_plan,id',
            'email' => 'required|email:strict|max:64',
            'total_amount' => [
                'required',
                'integer',
                'min:0',
                'max:2147483647',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_bool($value)) {
                        $fail('支付金额必须为整数（分）');
                    }
                },
            ],
            'period' => 'required|in:month_price,quarter_price,half_year_price,year_price,two_year_price,three_year_price,onetime_price,reset_price',
            // SB-MONEY-012: business plans need the same fulfilment
            // fields the user checkout collects.
            'enterprise_purpose' => 'nullable|string|max:64',
            'machine_region' => 'nullable|string|max:64'
        ];
    }

    public function messages()
    {
        return [
            'plan_id.required' => '订阅不能为空',
            'email.required' => '邮箱不能为空',
            'total_amount.required' => '支付金额不能为空',
            'total_amount.integer' => '支付金额必须为整数（分）',
            'total_amount.min' => '支付金额不能为负数',
            'total_amount.max' => '支付金额不能超过上限',
            'period.required' => '订阅周期不能为空',
            'period.in' => '订阅周期格式有误'
        ];
    }
}
