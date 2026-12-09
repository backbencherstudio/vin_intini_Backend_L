<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\OtpType;
use App\Enums\PlanType;
use App\Jobs\CleanupUserFiles;
use App\Models\Scopes\VisiblePostScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use HasFactory, HasRoles, Notifiable, Prunable, SoftDeletes;

    protected $appends = [
        'profile_image_url',
        'cover_image_url',
    ];

    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'title',
        'email',
        'mobile',
        'password',
        'has_password',
        'profile_image',
        'cover_image',
        'is_verified',
        'stripe_customer_id',
        'terms_accepted_at',
        'two_factor_secret',
        'two_factor_confirmed_at',
        'two_factor_recovery_codes',
        'recovery_email',
        'recovery_email_verified_at',
        'is_suspended',
        'suspended_at',
        'suspension_reason',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'mobile',
        'is_verified',
        'stripe_customer_id',
        'profile_image',
        'cover_image',
        'email_verified_at',
        'created_at',
        'updated_at',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'is_verified' => 'boolean',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'recovery_email_verified_at' => 'datetime',
            'is_suspended' => 'boolean',
            'suspended_at' => 'datetime',
        ];
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'role' => $this->getRoleNames()->first() ?? 'user',
            'is_verified' => (bool) $this->is_verified,
        ];
    }

    /**
     * Resolve a user safely by primary ID or exact username without falling prey
     * to MySQL implicit string-to-integer coercion (e.g. '1-1' matching id = 1).
     */
    public function scopeByIdentifier($query, int|string|null $identifier)
    {
        $raw = trim((string) ($identifier ?? ''));
        if ($raw === '') {
            return $query->whereRaw('1 = 0');
        }

        if (ctype_digit($raw)) {
            return $query->where(function ($q) use ($raw): void {
                $q->where('id', (int) $raw)
                    ->orWhere('username', $raw);
            });
        }

        return $query->where('username', $raw);
    }

    /**
     * Scope a query to exclude users with the administrative role.
     * Prevents administrative accounts from appearing in public member searches,
     * suggestions, directories, or community listings.
     */
    public function scopeExcludeAdmins($query)
    {
        return $query->whereDoesntHave('roles', function ($q): void {
            $q->where('name', 'admin');
        });
    }

    /**
     * Determine if this user account should be completely shielded/invisible from the given viewer.
     * Administrative accounts are shielded from any viewer who does not possess admin privileges.
     */
    public function isShieldedFrom(?User $viewer = null): bool
    {
        if ($this->hasRole('admin')) {
            return ! $viewer || ! $viewer->hasRole('admin');
        }

        return false;
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class, 'group_users', 'user_id', 'group_id')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function educations(): HasMany
    {
        return $this->hasMany(Education::class);
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(Experience::class);
    }

    public function fcmTokens(): HasMany
    {
        return $this->hasMany(FcmToken::class);
    }

    public function routeNotificationForFcm($notification): array
    {
        return $this->fcmTokens()->pluck('fcm_token')->toArray();
    }

    /**
     * Absolute, public URL suitable for the FCM notification image field.
     * Falls back to the app logo when the user has no profile photo.
     */
    public function notificationImageUrl(): string
    {
        return $this->profile_image
            ? (string) $this->profile_image_url
            : asset('logo.png');
    }

    public function connectionRequestsSent(): HasMany
    {
        return $this->hasMany(Connection::class, 'sender_id');
    }

    public function connectionRequestsReceived(): HasMany
    {
        return $this->hasMany(Connection::class, 'receiver_id');
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_follows', 'following_id', 'follower_id')
            ->withTimestamps();
    }

    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_follows', 'follower_id', 'following_id')
            ->withTimestamps();
    }

    public function getProfileImageUrlAttribute(): ?string
    {
        $value = $this->profile_image;
        if (! $value) {
            return null;
        }

        if (preg_match('/^https?:\\/\\//i', $value) === 1) {
            return $value;
        }

        return asset('storage/'.ltrim($value, '/'));
    }

    public function getCoverImageUrlAttribute(): ?string
    {
        $value = $this->cover_image;
        if (! $value) {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $value) === 1) {
            return $value;
        }

        return asset('storage/'.ltrim($value, '/'));
    }

    public function getStatusAttribute(): string
    {
        return $this->is_suspended ? 'suspended' : 'active';
    }

    public function getTierAttribute(): string
    {
        if ($this->industry()->exists() || $this->hasActiveSubscription(PlanType::INDUSTRY)) {
            return 'pro_industry';
        }

        if ($this->hasActiveSubscription(PlanType::PREMIUM)) {
            return 'premium';
        }

        return 'basic';
    }

    public function posts()
    {
        return $this->hasMany(Post::class);
    }

    public function likedPosts()
    {
        return $this->belongsToMany(Post::class, 'post_likes');
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function otps(): HasMany
    {
        return $this->hasMany(Otp::class);
    }

    public function subscriptionOtp(): HasOne
    {
        return $this->hasOne(Otp::class)->where('type', OtpType::SUBSCRIPTION->value);
    }

    public function registrationOtp(): HasOne
    {
        return $this->hasOne(Otp::class)->where('type', OtpType::REGISTRATION->value);
    }

    public function recoveryOtp(): HasOne
    {
        return $this->hasOne(Otp::class)->where('type', OtpType::RECOVERY->value);
    }

    public function recoveryEmailOtp(): HasOne
    {
        return $this->hasOne(Otp::class)->where('type', OtpType::RECOVERY_EMAIL->value);
    }

    public function hasVerifiedBadge(): bool
    {
        return $this->hasActiveSubscription() || $this->industry()->exists();
    }

    /**
     * Batch-resolve user IDs that qualify for the verified badge (premium or industry pro).
     *
     * @return list<int>
     */
    public static function verifiedBadgeUserIds(iterable $userIds): array
    {
        $ids = collect($userIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $subscribedIds = Subscription::whereIn('user_id', $ids)
            ->whereIn('status', ['active', 'trialing'])
            ->get()
            ->filter(fn (Subscription $subscription): bool => $subscription->isActive())
            ->pluck('user_id');

        $industryOwnerIds = Industry::whereIn('created_by', $ids)
            ->pluck('created_by');

        return $subscribedIds
            ->merge($industryOwnerIds)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function hasActiveSubscription(?PlanType $type = null, int $gracePeriodDays = 0): bool
    {
        $now = now();
        $periodEndThreshold = $gracePeriodDays > 0 ? $now->copy()->subDays($gracePeriodDays) : $now;

        return $this->subscriptions()
            ->whereIn('status', ['active', 'trialing'])
            ->where(function ($query) use ($now): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', $now);
            })
            ->where(function ($query) use ($periodEndThreshold): void {
                $query->whereNull('current_period_end')
                    ->orWhere('current_period_end', '>', $periodEndThreshold);
            })
            ->when($type, fn ($query) => $query->whereHas('plan', fn ($query) => $query->where('plan_type', $type->value)))
            ->exists();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    // -----------------------------------------------------------
    // public function education(): HasOne
    // {
    //     return $this->hasOne(Education::class, 'user_id');
    // }
    // --------------------------------------------------------

    public function prunable()
    {
        return static::onlyTrashed()->where('deleted_at', '<=', now()->subDays(30));
    }

    protected static function booted()
    {
        static::deleting(function ($user): void {
            // Delete publications directly owned by this user (Premium user publications)
            $user->publications()->whereNull('industry_id')->delete();

            if ($user->isForceDeleting()) {
                $user->publications()->whereNull('industry_id')->forceDelete();
                $filesToDelete = [];

                if ($user->profile_image) {
                    $filesToDelete[] = $user->profile_image;
                }
                if ($user->cover_image) {
                    $filesToDelete[] = $user->cover_image;
                }

                $user->posts()->withoutGlobalScope(VisiblePostScope::class)->with(['media', 'comments.replies'])->each(function ($post) use (&$filesToDelete): void {

                    foreach ($post->media as $media) {
                        if ($media->file_path) {
                            $filesToDelete[] = $media->file_path;
                        }
                    }

                    foreach ($post->comments as $comment) {
                        if ($comment->image) {
                            $filesToDelete[] = $comment->image;
                        }
                        foreach ($comment->replies as $reply) {
                            if ($reply->image) {
                                $filesToDelete[] = $reply->image;
                            }
                        }
                    }
                });

                $user->comments()->each(function ($comment) use (&$filesToDelete): void {
                    if ($comment->image) {
                        $filesToDelete[] = $comment->image;
                    }
                });

                if (method_exists($user, 'replies')) {
                    $user->replies()->each(function ($reply) use (&$filesToDelete): void {
                        if ($reply->image) {
                            $filesToDelete[] = $reply->image;
                        }
                    });
                }

                if ($filesToDelete !== []) {
                    dispatch(new CleanupUserFiles(array_unique($filesToDelete)));
                }

                LoginActivity::where('user_id', $user->id)->delete();
                $user->profile()?->delete();
                $user->posts()->withoutGlobalScope(VisiblePostScope::class)->delete();
                $user->comments()->delete();
                $user->educations()->delete();
                $user->experiences()->delete();
                $user->socialAccounts()->delete();
                $user->fcmTokens()->delete();
                $user->connectionRequestsSent()->delete();
                $user->connectionRequestsReceived()->delete();
                $user->followers()->detach();
                $user->following()->detach();
                $user->likedPosts()->detach();
                $user->groups()->detach();

                $user->followedIndustries()->detach();
                $user->savedIndustryJobs()->detach();
                $user->likedIndustryJobs()->detach();
            }
        });
    }

    public function followedIndustries(): BelongsToMany
    {
        return $this->belongsToMany(
            Industry::class,
            'industry_follows'
        )->withTimestamps();
    }

    public function industry(): HasOne
    {
        return $this->hasOne(
            Industry::class,
            'created_by'
        );
    }

    public function publications(): HasMany
    {
        return $this->hasMany(Publication::class, 'creator_id');
    }

    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('status', 'active')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '>', now())
            ->whereHas('plan', fn ($query) => $query->where('status', 'active'))
            ->with('plan')
            ->latest('id')
            ->first();
    }

    public function canCreateCompanyPage(): bool
    {
        if ($this->industry()->exists()) {
            return false;
        }

        return (bool) $this->activeSubscription()?->allowsCompanyProfile();
    }

    public function savedIndustryJobs(): BelongsToMany
    {
        return $this->belongsToMany(IndustryJobPost::class, 'industry_job_post_saves', 'user_id', 'industry_job_post_id')
            ->withTimestamps();
    }

    public function likedIndustryJobs(): BelongsToMany
    {
        return $this->belongsToMany(IndustryJobPost::class, 'industry_job_post_likes', 'user_id', 'industry_job_post_id')
            ->withTimestamps();
    }

    public function jobPreference(): HasOne
    {
        return $this->hasOne(UserJobPreference::class);
    }
}
