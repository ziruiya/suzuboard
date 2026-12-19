<?php

namespace App\Http\Requests\Guest;

use Illuminate\Foundation\Http\FormRequest;

class GuestSupportAccess extends FormRequest
{
    public function rules()
    {
        return [
            'email' => 'required|email|max:191',
            'email_code' => 'required|regex:/^\d{6}$/'
        ];
    }

    public function messages()
    {
        return [
            'email.required' => __('Email cannot be empty'),
            'email.email' => __('Email format is incorrect'),
            'email_code.required' => __('Email verification code cannot be empty'),
            'email_code.regex' => __('Email verification code format is incorrect')
        ];
    }
}
