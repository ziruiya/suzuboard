<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\App;

class Language
{
    /**
     * F-P-10-14: only locales that actually ship with the panel
     * (lang/*.json) may be activated; any other Content-Language value
     * is ignored instead of polluting locale resolution.
     */
    private const SUPPORTED_LOCALES = ['en-US', 'ru-RU', 'zh-CN', 'zh-TW'];

    public function handle($request, Closure $next)
    {
        $locale = $request->header('content-language');
        if (is_string($locale) && in_array($locale, self::SUPPORTED_LOCALES, true)) {
            App::setLocale($locale);
        }
        return $next($request);
    }
}
