<?php

namespace App\Services\Auth;

use App\Models\LoginActivity;
use Illuminate\Support\Facades\Cache;

/**
 * Signs a person out of every device: marks their sessions inactive, blacklists
 * the access tokens those sessions carry and revokes every refresh token, so no
 * session can be renewed. The next request from any device gets a 401.
 */
class UserSessionRevoker
{
    public function __construct(private readonly RefreshTokenService $refreshTokens) {}

    /**
     * @return int How many active sessions were ended.
     */
    public function revokeAll(int $userId): int
    {
        $active = LoginActivity::query()->where('user_id', $userId)->where('is_active', true);
        $tokenIds = (clone $active)->pluck('token_id')->all();
        $ended = (clone $active)->update(['is_active' => false]);

        $ttl = now()->addMinutes((int) config('jwt.rolling_window', 43200));
        foreach ($tokenIds as $tokenId) {
            if (is_string($tokenId) && $tokenId !== '') {
                Cache::put("revoked_jti:{$tokenId}", true, $ttl);
            }
        }

        $this->refreshTokens->revokeAllForUser($userId);

        return $ended;
    }
}
