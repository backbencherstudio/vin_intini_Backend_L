<?php

namespace App\Models;

use App\Services\Social\VerifiedBadges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Industry extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'industry',
        'website',
        'address',
        'company_size',
        'logo',
        'cover_image',
        'tagline',
        'description',
        'views_count',
        'authorization_confirmed',
        'authorization_confirmed_at',
        'created_by',
        'status',
        'paused_at',
    ];

    protected $appends = [
        'has_verified_badge',
    ];

    protected $casts = [
        'authorization_confirmed' => 'boolean',
        'authorization_confirmed_at' => 'datetime',
        'paused_at' => 'datetime',
    ];

    public function isPaused(): bool
    {
        return $this->status === 'paused';
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopePaused($query)
    {
        return $query->where('status', 'paused');
    }

    /**
     * Scope to active, authorized industries owned by verified, non-suspended users.
     */
    public function scopeVerifiedActive(Builder $query): Builder
    {
        return $query
            ->where(function (Builder $q): void {
                $q->where('status', 'active')->orWhereNull('status');
            })
            ->where('authorization_confirmed', true)
            ->whereHas('creator', function (Builder $creatorQuery): void {
                $creatorQuery->where('is_verified', true)
                    ->where('is_suspended', false);
            });
    }

    /**
     * Pages other members may see: ownerless pages, or pages whose owner is not
     * suspended or closed (soft-deleted owners drop out of the whereHas). Pages
     * owned by the platform admin account stay visible.
     */
    public function scopeVisibleToMembers(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereNull($q->qualifyColumn('created_by'))
                ->orWhereHas('creator', fn (Builder $creatorQuery) => $creatorQuery->visibleToMembers());
        });
    }

    /** Whether other members may see this page and everything published under it. */
    public function isVisibleToMembers(): bool
    {
        if ($this->created_by === null) {
            return true;
        }

        $creator = $this->creator;

        return $creator !== null && $creator->isVisibleToMembers();
    }

    protected function logo(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value
                ? (str_starts_with($value, 'http') ? $value : asset('storage/'.ltrim($value, '/')))
                : null
        );
    }

    protected function coverImage(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value
                ? (str_starts_with($value, 'http') ? $value : asset('storage/'.ltrim($value, '/')))
                : null
        );
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(
            IndustryCategory::class,
            'industry_category_id'
        );
    }

    /**
     * An industry page shows the verified badge while its owner's plan grants access.
     */
    public function getHasVerifiedBadgeAttribute(): bool
    {
        return app(VerifiedBadges::class)->has($this->created_by);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_industry', 'industry_id', 'post_id');
    }

    public function follows(): HasMany
    {
        return $this->hasMany(IndustryFollow::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'industry_follows'
        )->withTimestamps();
    }

    public function profileViews(): HasMany
    {
        return $this->hasMany(IndustryProfileView::class);
    }
}
