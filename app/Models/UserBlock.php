<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserBlock extends Model
{
    protected $fillable = [
        'blocker_id',
        'blocked_id',
    ];

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocker_id');
    }

    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_id');
    }

    public static function isBlockedBetween(int $userAId, int $userBId): bool
    {
        return static::query()
            ->where(function ($q) use ($userAId, $userBId): void {
                $q->where('blocker_id', $userAId)->where('blocked_id', $userBId)
                    ->orWhere(function ($q) use ($userAId, $userBId): void {
                        $q->where('blocker_id', $userBId)->where('blocked_id', $userAId);
                    });
            })
            ->exists();
    }

    /**
     * Return all user IDs blocked by or blocking the given user.
     *
     * @return list<int>
     */
    public static function blockedUserIdsFor(int $userId): array
    {
        $blockedByMe = static::where('blocker_id', $userId)->pluck('blocked_id')->all();
        $blockingMe = static::where('blocked_id', $userId)->pluck('blocker_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($blockedByMe, $blockingMe))));
    }
}
