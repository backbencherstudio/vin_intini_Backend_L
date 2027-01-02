<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Group extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (Group $group): void {
            if (empty($group->slug)) {
                $baseSlug = Str::slug($group->name) ?: 'group';
                $finalSlug = $baseSlug;
                $counter = 1;
                while (static::where('slug', $finalSlug)->exists()) {
                    $finalSlug = $baseSlug.'-'.$counter;
                    $counter++;
                }
                $group->slug = $finalSlug;
            }
        });
    }

    protected $appends = [
        'logo_url',
        'cover_photo_url',
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'logo',
        'cover_photo',
        'industry',
        'location',
        'rules',
        'creator_id',
        'type',
        'discoverability',
        'allow_member_invites',
        'require_post_approval',
    ];

    protected $casts = [
        'industry' => 'array',
        'allow_member_invites' => 'boolean',
        'require_post_approval' => 'boolean',
        'suspended_at' => 'datetime',
    ];

    /** Moderator-facing field; members only ever see the reason. */
    protected $hidden = [
        'suspended_by',
    ];

    /**
     * Suspended by Trust & Safety: hidden from everyone except its creator.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Groups members can find, join, post in and read.
     */
    public function scopeNotSuspended(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('suspended_at'));
    }

    /**
     * Whether the group exists for this member: suspended groups are only
     * visible to their creator, so they can read why.
     */
    public function isAvailableTo(?User $user): bool
    {
        return ! $this->isSuspended()
            || ($user instanceof User && (int) $this->creator_id === (int) $user->id);
    }

    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_groups');
    }

    /**
     * Trust & Safety reports filed against this group.
     */
    public function reports(): HasMany
    {
        return $this->hasMany(UserReport::class, 'reportable_id')
            ->where('reportable_type', UserReport::TYPE_GROUP);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_users')->withPivot('role')->withTimestamps();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo ? Storage::disk('public')->url($this->logo) : null;
    }

    public function getCoverPhotoUrlAttribute(): ?string
    {
        return $this->cover_photo ? Storage::disk('public')->url($this->cover_photo) : null;
    }

    public function resolveRouteBinding($value, $field = null): ?Model
    {
        if ($field) {
            return $this->where($field, $value)->firstOrFail();
        }

        return static::byIdentifier($value)->firstOrFail();
    }

    public function scopeByIdentifier(Builder $query, string|int $identifier): Builder
    {
        return is_numeric($identifier)
            ? $query->where('id', (int) $identifier)
            : $query->where('slug', (string) $identifier);
    }

    public static function findByIdentifierOrFail(string|int $identifier): self
    {
        return static::byIdentifier($identifier)->firstOrFail();
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_users')
            ->withPivot('status', 'notification_status');
    }
}
