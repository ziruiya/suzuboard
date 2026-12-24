<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * Apply an optional credential change, bump the version and revoke sessions
     * under the same user-row lock used by token issuance.
     */
    public function revokeAllSessionsAndBumpAuthVersion(
        ?callable $change = null,
        ?int $keepSessionId = null
    ): bool {
        return $this->user->getConnection()->transaction(function () use ($change, $keepSessionId) {
            $user = $this->user->newQuery()->lockForUpdate()->findOrFail($this->user->id);
            if ($change !== null && !$change($user)) {
                return false;
            }

            $user->increment('auth_version');
            $sessions = $user->tokens();
            if ($keepSessionId !== null) {
                $sessions->where('id', '!=', $keepSessionId);
            }
            $sessions->delete();

            return true;
        });
    }

    public function generateAuthData(int $authVersion, ?int $issuingSessionId = null): array
    {
        return $this->user->getConnection()->transaction(function () use ($authVersion, $issuingSessionId) {
            $user = $this->user->newQuery()->lockForUpdate()->find($this->user->id);
            if (!$user || $user->banned) {
                throw new ApiException(__('Your account has been suspended'), 403);
            }

            if ((int) $user->auth_version !== $authVersion) {
                throw new ApiException(__('Authentication has expired'), 403);
            }

            if ($issuingSessionId !== null) {
                $session = $user->tokens()->lockForUpdate()->find($issuingSessionId);
                if (!$session || $session->expires_at?->isPast()) {
                    throw new ApiException(__('Authentication has expired'), 403);
                }
            }

            $token = $user->createToken(Str::random(20), ['*'], now()->addYear());
            $tokenParts = explode('|', $token->plainTextToken);

            return [
                'token' => $user->token,
                'auth_data' => 'Bearer ' . ($tokenParts[1] ?? $tokenParts[0]),
                'is_admin' => $user->is_admin,
            ];
        });
    }

    public function getSessions(): array
    {
        return $this->user->tokens()->get()->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        // F-P-15-22: report whether a session was actually deleted, so
        // callers can tell 'removed' from 'never existed / already gone'.
        return $this->user->tokens()->where('id', $sessionId)->delete() > 0;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    /** SB-TA-012: resolve the Sanctum token row behind a bearer token. */
    // F-P-15-23: single bearer-resolution path shared by both lookups below,
    // so the expiry rule can never drift between them.
    private static function resolveAccessToken(string $bearerToken): ?PersonalAccessToken
    {
        $token = str_replace('Bearer ', '', $bearerToken);

        $accessToken = PersonalAccessToken::findToken($token);

        if ($accessToken && $accessToken->expires_at && $accessToken->expires_at->isPast()) {
            return null;
        }

        return $accessToken;
    }

    public static function findAccessTokenByBearerToken(string $bearerToken): ?PersonalAccessToken
    {
        return self::resolveAccessToken($bearerToken);
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $accessToken = self::resolveAccessToken($bearerToken);

        $tokenable = $accessToken?->tokenable;
        
        return $tokenable instanceof User ? $tokenable : null;
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        
        if (!$user) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool)$user->is_admin,
            'is_staff' => (bool)$user->is_staff
        ];
    }
}
