<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminTotpCredential;
use App\Models\AdminTotpRecoveryCode;
use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class TotpController extends Controller
{
    public function __construct(private TotpService $totp)
    {
    }

    public function status(Request $request)
    {
        $id = $request->user('sanctum')->id;
        $credential = AdminTotpCredential::whereUserId($id)->first();
        return $this->success([
            'enabled' => $credential?->enabled ?? false,
            'confirmed_at' => $credential?->confirmed_at,
            'recovery_codes_remaining' => AdminTotpRecoveryCode::whereUserId($id)->whereNull('used_at')->count(),
        ]);
    }

    private function mutate(Request $request, callable $operation)
    {
        return DB::transaction(function () use ($request, $operation) {
            $user = User::where('is_admin', true)->lockForUpdate()->findOrFail($request->user('sanctum')->id);
            $credential = AdminTotpCredential::whereUserId($user->id)->lockForUpdate()->first();
            return $operation($user, $credential);
        });
    }

    public function setup(Request $request)
    {
        // F-P-09-05: cap setup-material generation per admin (5 per
        // 10 minutes). TotpService::setup() uses updateOrCreate, so a
        // fresh call already invalidates the previous pending secret;
        // this limit closes the unbounded re-issue surface.
        $key = 'totp_setup:' . $request->user('sanctum')->id;
        $attempts = (int) Cache::get($key, 0);
        if ($attempts >= 5) {
            return $this->fail([429, __('Too many setup attempts')]);
        }
        Cache::put($key, $attempts + 1, now()->addMinutes(10));
        return $this->mutate($request, function ($user, $credential) {
            if ($credential?->enabled) {
                return $this->fail([409, __('Already enabled')]);
            }
            return $this->success($this->totp->setup($user));
        });
    }

    public function enable(Request $request)
    {
        $params = $request->validate(['code' => 'required|string|max:64']);
        return $this->mutate($request, function ($user, $credential) use ($params) {
            if (!$credential || $credential->enabled || !$this->totp->verify($credential, $params['code'])) {
                return $this->fail([400, __('Invalid code or setup')]);
            }
            // R2-P3-056 (F-P-12-24): AdminTotpCredential is mass-assignment
            // closed; this post-verification server-side write uses forceFill.
            $credential->forceFill(['enabled' => true, 'confirmed_at' => now()->timestamp])->save();
            return $this->success(['recovery_codes' => $this->totp->generateSet($user)]);
        });
    }

    public function disable(Request $request)
    {
        return $this->changeEnabled($request, false);
    }

    public function regenerate(Request $request)
    {
        return $this->changeEnabled($request, true);
    }

    private function changeEnabled(Request $request, bool $regenerate)
    {
        $params = $request->validate(['password' => 'required|string', 'code' => 'required|string|max:64']);
        return $this->mutate($request, function ($user, $credential) use ($params, $regenerate) {
            if (!$credential?->enabled || !Hash::check($params['password'], $user->password)
                || (!$this->totp->verify($credential, $params['code']) && !$this->totp->consume($user, $params['code']))) {
                return $this->fail([400, __('Invalid credentials')]);
            }
            if ($regenerate) {
                return $this->success(['recovery_codes' => $this->totp->generateSet($user)]);
            }
            return $this->clear($user);
        });
    }

    public function reset(Request $request, int $userId)
    {
        // F-P-09-04: stripping another admin's second factor is itself a
        // two-factor action. The actor's password alone must never be
        // enough: the actor must also present a valid code from their
        // OWN enabled TOTP credential (or one of their own recovery
        // codes), attempts are rate limited, and every outcome is
        // written to the log in addition to the RequestLog audit row.
        $params = $request->validate(['password' => 'required|string', 'code' => 'required|string|max:64']);
        $actor = $request->user('sanctum');
        $rateKey = 'totp-reset:' . $actor->id;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            Log::warning('totp.reset_by_admin_rate_limited', ['actor_id' => $actor->id, 'target_id' => $userId]);
            return $this->fail([429, __('Too many attempts')]);
        }
        if ((int) $actor->id === $userId || !Hash::check($params['password'], $actor->password)) {
            RateLimiter::hit($rateKey, 600);
            Log::warning('totp.reset_by_admin_denied', ['actor_id' => $actor->id, 'target_id' => $userId]);
            return $this->fail([403, __('Forbidden')]);
        }
        return DB::transaction(function () use ($actor, $userId, $params, $rateKey) {
            $lockedActor = User::where('is_admin', true)->lockForUpdate()->findOrFail($actor->id);
            $target = User::where('is_admin', true)->lockForUpdate()->findOrFail($userId);
            $credential = AdminTotpCredential::whereUserId($lockedActor->id)->lockForUpdate()->first();
            if (!$credential?->enabled
                || (!$this->totp->verify($credential, $params['code']) && !$this->totp->consume($lockedActor, $params['code']))) {
                RateLimiter::hit($rateKey, 600);
                Log::warning('totp.reset_by_admin_denied', ['actor_id' => $actor->id, 'target_id' => $userId]);
                return $this->fail([403, __('Forbidden')]);
            }
            RateLimiter::clear($rateKey);
            $result = $this->clear($target);
            Log::info('totp.reset_by_admin', ['actor_id' => $actor->id, 'target_id' => $userId]);
            return $result;
        });
    }

    private function clear(User $user)
    {
        AdminTotpCredential::whereUserId($user->id)->delete();
        AdminTotpRecoveryCode::whereUserId($user->id)->delete();
        return $this->success(true);
    }
}
