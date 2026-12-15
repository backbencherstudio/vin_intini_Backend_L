<?php

namespace App\Models;

use App\Services\Social\ProfileViews;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member who opened another member's profile on a given day.
 */
class UserProfileView extends Model
{
    use MassPrunable;

    protected $fillable = [
        'profile_user_id',
        'viewer_id',
        'viewed_on',
        'view_count',
        'last_viewed_at',
    ];

    protected function casts(): array
    {
        return [
            'viewed_on' => 'date',
            'view_count' => 'integer',
            'last_viewed_at' => 'datetime',
        ];
    }

    public function profileUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'profile_user_id');
    }

    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'viewer_id');
    }

    /**
     * Viewers are only ever shown for the past 90 days, so older visits are deleted by the
     * daily model:prune run instead of piling up.
     */
    public function prunable(): Builder
    {
        return static::where('viewed_on', '<', today()->subDays(ProfileViews::PERIOD_DAYS)->toDateString());
    }
}
