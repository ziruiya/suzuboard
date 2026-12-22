<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AuthService;
use Closure;

class Staff
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');
        if (!$authorization) throw new ApiException( '未登录或登陆已过期', 403);

        $user = AuthService::decryptAuthData($authorization);
        if (!$user || !$user['is_staff']) throw new ApiException('未登录或登陆已过期', 403);

        // SB-TA-014: a banned account is rejected at the credential
        // consumption point even if its token was issued before the ban
        // landed. decryptAuthData() does not carry the banned flag, so
        // the flag is read from the user record here.
        $staffUser = User::find($user['id']);
        if ($staffUser && $staffUser->banned) throw new ApiException('账号已被封禁', 403);

        $request->merge([
            'user' => $user
        ]);
        return $next($request);
    }
}
