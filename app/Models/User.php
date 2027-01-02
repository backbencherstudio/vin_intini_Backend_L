<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\OtpType;
use App\Enums\PlanType;
use App\Jobs\CleanupUserFiles;
use App\Models\Scopes\VisiblePostScope;
use App\Services\Social\VerifiedBadges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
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
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected $appends = [
        'profile_image_url',
        'cover_image_url',
        'has_verified_badge',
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
            'purged_at' => 'datetime',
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
        $viewerIsAdmin = $viewer !== null && $viewer->hasRole('admin');

        if ($this->hasRole('admin')) {
            return ! $viewerIsAdmin;
        }

        // Suspended and closed accounts disappear from the network, like a restricted
        // LinkedIn profile. Admins still see them, and the member still sees their own data.
        if (! $this->isVisibleToMembers()) {
            return ! $viewerIsAdmin && $viewer?->id !== $this->id;
        }

        return false;
    }

    /** Suspended and closed accounts, and everything they made, are hidden from other members. */
    public function isVisibleToMembers(): bool
    {
        return ! $this->is_suspended && ! $this->trashed();
    }

    /**
     * Members other people may see: not suspended. Closed accounts are already
     * left out by the soft-delete scope, including inside whereHas('user').
     *
     * Use it on every member-facing list and inside author relations, e.g.
     * Post::whereHas('user', fn ($q) => $q->visibleToMembers()).
     */
    public function scopeVisibleToMembers($query)
    {
        return $query->where($query->qualifyColumn('is_suspended'), false);
    }

    /**
     * Ids of members hidden from the network, for queries that cannot use whereHas
     * (stored counts, joins). Cheap: suspended accounts are rare.
     *
     * @return list<int>
     */
    public static function hiddenMemberIds(): array
    {
        return static::withTrashed()
            ->where(fn ($q) => $q->where('is_suspended', true)->orWhereNotNull('deleted_at'))
            ->pluck('id')
            ->all();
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

    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(UserNotificationPreference::class);
    }

    /**
     * Admin emails (Dashboard > Member Emails) this member received.
     */
    public function memberEmailsReceived(): HasMany
    {
        return $this->hasMany(MemberEmailRecipient::class);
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

    /**
     * Direct messaging (to members you are not connected with) is a paid feature: Premium,
     * Industry Pro, or a company page owner. Basic members message their connections only.
     */
    public function canDirectMessage(): bool
    {
        return $this->hasActiveSubscription() || $this->industry()->exists();
    }

    public function isConnectedWith(User $other): bool
    {
        return Connection::query()
            ->accepted()
            ->where(function ($query) use ($other): void {
                $query->where('sender_id', $this->id)->where('receiver_id', $other->id)
                    ->orWhere('sender_id', $other->id)->where('receiver_id', $this->id);
            })
            ->exists();
    }

    /**
     * Whether this member may send messages to the other in a conversation: connected, or a
     * paid member on either side (a Basic member can answer a Premium member who wrote first).
     */
    public function canMessage(User $other): bool
    {
        return $this->isConnectedWith($other) || $this->canDirectMessage() || $other->canDirectMessage();
    }

    /**
     * Verified badge: shown while the member's plan grants access, and gone when it ends.
     */
    public function hasVerifiedBadge(): bool
    {
        return app(VerifiedBadges::class)->has($this->getKey());
    }

    public function getHasVerifiedBadgeAttribute(): bool
    {
        return $this->hasVerifiedBadge();
    }

    /**
     * Batch-resolve user IDs that show the verified badge.
     *
     * @return list<int>
     */
    public static function verifiedBadgeUserIds(iterable $userIds): array
    {
        $badges = app(VerifiedBadges::class);
        $ids = collect($userIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $badges->prime($ids);

        return $ids->filter(fn (int $id): bool => $badges->has($id))->values()->all();
    }

    /**
     * Whether the member's plan (of the given type, or any) unlocks paid features right now.
     * See Subscription::scopeGrantingAccess for the rule: paid and current, within the grace
     * period after a failed renewal, or a complimentary plan from an admin.
     */
    public function hasActiveSubscription(?PlanType $type = null): bool
    {
        return $this->subscriptions()
            ->grantingAccess()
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

    // Closed accounts are anonymised by AccountPurgeService (accounts:purge-closed),
    // never hard-deleted by model:prune: messages, payments and reports must keep their owner.

    protected static function booted()
    {
        // Closing an account (soft delete) keeps its content: it is hidden while the account
        // is closed, comes back if the member signs in again, and is handed to the platform
        // when AccountPurgeService purges the account.
        static::restoring(function (User $user): void {
            // Accounts closed before this rule had their personal publications soft deleted with them.
            if ($user->deleted_at !== null) {
                $user->publications()->onlyTrashed()
                    ->whereNull('industry_id')
                    ->whereBetween('deleted_at', [$user->deleted_at->copy()->subMinute(), $user->deleted_at->copy()->addMinute()])
                    ->restore();
            }
        });

        static::deleting(function ($user): void {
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

    /**
     * The member's App Store / Google Play subscription that still bills them: one that grants the
     * plan, or one whose renewal failed and that the store is still trying to collect. We cannot
     * stop a store subscription, so while there is one, the website must not bill the member too.
     */
    public function billingStoreSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('platform', 'revenuecat')
            ->where(function ($query): void {
                $query->grantingAccess()
                    ->orWhere(fn ($retrying) => $retrying->where('status', 'past_due')->where('cancel_at_period_end', false));
            })
            ->with('plan')
            ->latest('id')
            ->first();
    }

    public function activeSubscription(): ?Subscription
    {
        // A plan an admin switched off still counts: switching off only hides it from new buyers.
        // A trial does not count here: company pages and company posts need a paid plan.
        return $this->subscriptions()
            ->grantingAccess()
            ->where('status', '!=', 'trialing')
            ->whereHas('plan')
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
