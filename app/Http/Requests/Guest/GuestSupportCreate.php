<?php

namespace App\Http\Requests\Guest;

use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

class GuestSupportCreate extends FormRequest
{
    use NormalizesEmail;
    public function rules()
    {
        return [
            'email' => 'required|email:strict|max:64',
            // Same shape RegisterService demands of a code.
            'email_code' => 'required|regex:/^\d{6}$/',
            // 2000 characters max (multibyte-aware), fixed in the
            // guest-support design; the subject is NOT client input —
            // the server stamps GuestSupportService::SUBJECT.
            'message' => 'required|string|max:2000'
        ];
    }

    public function messages()
    {
        return [
            'email.required' => __('Email cannot be empty'),
            'email.email' => __('Email format is incorrect'),
            'email_code.required' => __('Email verification code cannot be empty'),
            'email_code.regex' => __('Email verification code format is incorrect'),
            'message.required' => __('Message cannot be empty'),
            'message.max' => __('Message is too long')
        ];
    }
}
