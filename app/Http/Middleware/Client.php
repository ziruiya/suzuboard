<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use App\Models\User;
use App\Services\SubscriptionTokenService;
use App\Utils\Helper;
use Illuminate\Support\Facades\Auth;

class Client
{
    /**
     * Handle an incoming request.
     *
     * This middleware is the ONLY credential consumption point where a
     * previous-generation subscription token may match (subtoken-grace
     * V1.0, R-05 audit C-1). The prev match lives here and nowhere else —
     * never in the general user auth layer, never in the Telegram plugin.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $routeToken = $request->route('token');
        $token = $routeToken !== null ? $routeToken : $request->query('token');

        if ($token === null || $token === '') {
            throw new ApiException('token is null', 403);
        }
        $token = Helper::validateSubscriptionToken($token);
        if ($token === null) {
            throw new ApiException('token is error', 403);
        }

        $user = User::where('token', $token)->first();
        $viaPrev = false;
        if (!$user) {
            // SG-02: a live prev token authenticates exactly like the
            // current token — no private rate bucket, no extra rejection.
            $user = app(SubscriptionTokenService::class)->resolvePrevUser($token);
            $viaPrev = $user !== null;
        }
        if (!$user || $user->banned) {
            throw new ApiException('token is error', 403);
        }

        Auth::setUser($user);
        $response = $next($request);

        if ($viaPrev && $response->getStatusCode() < 400 && $this->isSubscriptionDocumentRoute($request)) {
            // R-16: successful prev pulls are counted in aggregate only,
            // plus the observation-only anomaly hook (never blocks).
            $service = app(SubscriptionTokenService::class);
            $service->recordPrevPull($user->id);
            $service->observePrevPull($user->id);
        }
        return $response;
    }

    /**
     * Pull counting covers subscription documents, not the static version
     * endpoint. This middleware guards ONLY the C-1 routes (R-05 audit:
     * the two subscribe paths plus app getConfig/getVersion), and the main
     * subscribe route's URI is "{subscribe_path}/{token}" — it carries no
     * 'subscribe' substring — so the rule is: count everything except
     * getVersion.
     */
    private function isSubscriptionDocumentRoute($request): bool
    {
        $uri = $request->route() ? (string) $request->route()->uri() : $request->path();
        return !str_contains($uri, 'getVersion');
    }
}
