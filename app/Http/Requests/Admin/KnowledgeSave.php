<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class KnowledgeSave extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            // F-P-10-32 premise correction: v2_knowledge.category is a
            // category NAME string (migration comment 分類名), not an
            // id — converged as string, not integer/exists.
            'category' => 'required|string|max:255',
            'language' => 'required|string|max:5',
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:65535',
            'show' => 'nullable|boolean'
        ];
    }

    public function messages()
    {
        return [
            'title.required' => '标题不能为空',
            'category.required' => '分类不能为空',
            'body.required' => '内容不能为空',
            'language.required' => '语言不能为空',
            'show.boolean' => '显示状态必须为布尔值'
        ];
    }
}
