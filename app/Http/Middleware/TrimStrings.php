<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * 不需要去除前后空格的字段名
     * @var array<int, string>
     */
    protected $except = [
        'password',
        'password_confirmation',
        'encrypted_data',
        'signature'
    ];

    protected function clean($request)
    {
        if (!$request->isMethod('POST') || !$request->is('api/v1/guest/telegram/webhook')) {
            parent::clean($request);
            return;
        }

        $except = $this->except;
        $this->except[] = 'access_token';
        try {
            parent::clean($request);
        } finally {
            $this->except = $except;
        }
    }
}
