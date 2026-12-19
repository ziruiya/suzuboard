<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminTotpCredential;
use App\Models\AdminTotpRecoveryCode;
use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
            $credential->update(['enabled' => true, 'confirmed_at' => now()->timestamp]);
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
        $params = $request->validate(['password' => 'required|string']);
        $actor = $request->user('sanctum');
        if ((int) $actor->id === $userId || !Hash::check($params['password'], $actor->password)) {
            return $this->fail([403, __('Forbidden')]);
        }
        return DB::transaction(function () use ($userId) {
            return $this->clear(User::where('is_admin', true)->lockForUpdate()->findOrFail($userId));
        });
    }

    private function clear(User $user)
    {
        AdminTotpCredential::whereUserId($user->id)->delete();
        AdminTotpRecoveryCode::whereUserId($user->id)->delete();
        return $this->success(true);
    }
}
