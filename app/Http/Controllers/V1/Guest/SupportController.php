<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Http\Requests\Guest\GuestSupportAccess;
use App\Http\Requests\Guest\GuestSupportCreate;
use App\Models\User;
use App\Services\AppRateLimitService;
use App\Services\GuestSupportService;
use Illuminate\Http\Request;

/**
 * Guest support channel endpoints (2026-12-18). The verification code
 * itself is sent by the unchanged passport/comm/sendEmailVerify
 * endpoint (Turnstile + existing send budgets); these two endpoints
 * only verify the code and hand out credentials — see
 * GuestSupportService for the identity model and its hard boundary
 * (a registered email is never served here).
 */
class SupportController extends Controller
{
    /** create + access attempts allowed per IP per hour. */
    private const IP_ATTEMPT_LIMIT = 20;

    public function create(GuestSupportCreate $request, GuestSupportService $service)
    {
        if (!$this->withinIpBudget($request)) {
            return $this->fail([429, __('Too many requests, please try again later')]);
        }

        $email = User::normalizeEmail((string) $request->input('email'));
        $service->verifyEmailCode($email, (string) $request->input('email_code'));
        [$user] = $service->submit($email, (string) $request->input('message'));
        $service->consumeEmailCode($email);

        return $this->success($service->issueAuth($user));
    }

    public function access(GuestSupportAccess $request, GuestSupportService $service)
    {
        if (!$this->withinIpBudget($request)) {
            return $this->fail([429, __('Too many requests, please try again later')]);
        }

        $email = User::normalizeEmail((string) $request->input('email'));
        $service->verifyEmailCode($email, (string) $request->input('email_code'));
        $user = $service->access($email);
        $service->consumeEmailCode($email);

        return $this->success($service->issueAuth($user));
    }

    private function withinIpBudget(Request $request): bool
    {
        return app(AppRateLimitService::class)
            ->attempt('GUEST_SUPPORT_IP_RATE_LIMIT', (string) $request->ip(), self::IP_ATTEMPT_LIMIT, 3600);
    }
}
