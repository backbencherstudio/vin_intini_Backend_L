<?php

namespace App\Services\Social;

use App\Models\Subscription;

/**
 * Decides who shows the verified badge: a member whose plan grants access right
 * now (see Subscription::scopeGrantingAccess). An industry page shows it while its
 * owner does; owning a page earns nothing by itself. Answers are kept for the rest
 * of the request, so prime() a page of user IDs first to answer them all at once.
 */
class VerifiedBadges
{
    /** @var array<int, bool> */
    private array $known = [];

    /**
     * @param  iterable<int|string|null>  $userIds
     */
    public function prime(iterable $userIds): void
    {
        $missing = collect($userIds)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->reject(fn (int $id): bool => array_key_exists($id, $this->known))
            ->values();

        if ($missing->isEmpty()) {
            return;
        }

        $verified = Subscription::query()
            ->whereIn('user_id', $missing)
            ->grantingAccess()
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        foreach ($missing as $id) {
            $this->known[$id] = $verified->has($id);
        }
    }

    public function has(int|string|null $userId): bool
    {
        if (! $userId) {
            return false;
        }

        $userId = (int) $userId;

        if (! array_key_exists($userId, $this->known)) {
            $this->prime([$userId]);
        }

        return $this->known[$userId];
    }

    /**
     * Drop a cached answer after the member's plan changes inside this request.
     */
    public function forget(int|string $userId): void
    {
        unset($this->known[(int) $userId]);
    }
}
