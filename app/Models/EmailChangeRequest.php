<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $old_email
 * @property string $new_email
 * @property string $token_hash
 * @property int|null $requested_by
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 */
class EmailChangeRequest extends Model
{
    protected $fillable = [
        'user_id',
        'old_email',
        'new_email',
        'token_hash',
        'requested_by',
        'expires_at',
        'confirmed_at',
        'cancelled_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Neither confirmed nor cancelled, and the link has not expired. */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('confirmed_at')
            ->whereNull('cancelled_at')
            ->where('expires_at', '>', now());
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
