<?php

namespace App\Models;

use App\Models\Scopes\VisiblePostScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Post extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'description',
        'visibility',
        'who_can_comment',
        'total_like',
        'total_comment',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hidden_at' => 'datetime',
        ];
    }

    /**
     * Include posts hidden by moderation. Use only for admin and account cleanup flows.
     */
    public static function withModerated(): Builder
    {
        return static::query()->withoutGlobalScope(VisiblePostScope::class);
    }

    /**
     * Plain-text preview of the rich-text caption (tags removed, entities decoded).
     */
    public function plainTextExcerpt(int $limit = 160): string
    {
        $html = preg_replace('/<\s*(br|\/p|\/div|\/li|\/h[1-6])\s*\/?>/i', ' ', (string) $this->description) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return Str::limit($text, $limit);
    }

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    /**
     * Posts this member may open: their own, public ones, their connections' (whom they also
     * follow), those of groups they belong to and are not banned from, and industry posts that
     * are public or for the industry's followers. The same rule as the single post page.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $groupIds = $user->groups()->pluck('groups.id');

        $connectionIds = Connection::query()
            ->where('status', Connection::STATUS_ACCEPTED)
            ->where(fn (Builder $q) => $q->where('sender_id', $user->id)->orWhere('receiver_id', $user->id))
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at'))
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at'))
            ->get(['sender_id', 'receiver_id'])
            ->map(fn (Connection $connection): int => (int) ($connection->sender_id == $user->id ? $connection->receiver_id : $connection->sender_id));

        $followingIds = UserFollow::where('follower_id', $user->id)
            ->whereHas('following', fn ($q) => $q->whereNull('deleted_at'))
            ->pluck('following_id');

        $allowedConnectionIds = $connectionIds->intersect($followingIds)->values();

        return $query
            ->whereHas('user', fn ($q) => $q->whereNull('deleted_at'))
            ->where(function (Builder $query) use ($user, $groupIds, $allowedConnectionIds): void {
                $query->where('posts.user_id', $user->id)
                    ->orWhere(function (Builder $query) use ($groupIds, $allowedConnectionIds, $user): void {
                        $query->where('visibility', 'public')
                            ->orWhere(function (Builder $q) use ($allowedConnectionIds): void {
                                $q->where('visibility', 'connections')
                                    ->whereIn('posts.user_id', $allowedConnectionIds);
                            })
                            ->orWhere(function (Builder $q) use ($groupIds, $user): void {
                                $q->where('visibility', 'groups')
                                    ->whereHas('groups', function ($q2) use ($groupIds, $user): void {
                                        $q2->whereIn('groups.id', $groupIds)
                                            ->whereHas('users', function ($q3) use ($user): void {
                                                $q3->where('group_users.user_id', $user->id)
                                                    ->where('group_users.status', '!=', 'banned');
                                            });
                                    });
                            })
                            ->orWhere(function (Builder $q) use ($user): void {
                                $q->whereExists(function ($sub): void {
                                    $sub->select(DB::raw(1))
                                        ->from('post_industry')
                                        ->whereColumn('post_industry.post_id', 'posts.id');
                                })
                                    ->where(function ($q2) use ($user): void {
                                        $q2->where('visibility', 'public')
                                            ->orWhere(function ($q3) use ($user): void {
                                                $q3->where('visibility', 'followers')
                                                    ->whereExists(function ($sub) use ($user): void {
                                                        $sub->select(DB::raw(1))
                                                            ->from('industry_follows')
                                                            ->join('post_industry', 'post_industry.industry_id', '=', 'industry_follows.industry_id')
                                                            ->whereColumn('post_industry.post_id', 'posts.id')
                                                            ->where('industry_follows.user_id', $user->id);
                                                    });
                                            });
                                    });
                            });
                    });
            });
    }

    /**
     * Restrict a query to posts shared inside a group.
     */
    public function scopeForGroup(Builder $query): Builder
    {
        return $query->whereHas('groups');
    }

    /**
     * Classify the post as `company`, `group`, or `user` for moderation tooling.
     */
    public function postType(): string
    {
        if ($this->isCompanyPost()) {
            return 'company';
        }

        $hasGroup = $this->relationLoaded('groups')
            ? $this->groups->isNotEmpty()
            : $this->groups()->exists();

        return $hasGroup || $this->visibility === 'groups' ? 'group' : 'user';
    }

    public function hiddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_by');
    }

    /**
     * Trust & Safety reports filed against this post.
     */
    public function reports(): HasMany
    {
        return $this->hasMany(UserReport::class, 'reportable_id')
            ->where('reportable_type', UserReport::TYPE_POST);
    }

    /**
     * Restrict a query to company posts only.
     */
    public function scopeForIndustry(Builder $query): Builder
    {
        return $query->whereHas('industryLink');
    }

    /**
     * Restrict a query to regular user posts, excluding company posts.
     */
    public function scopeForUser(Builder $query): Builder
    {
        return $query->whereDoesntHave('industryLink');
    }

    /**
     * Determine whether a company post is readable by the given user.
     *
     * Company posts use the `followers` and `private` visibilities, which the
     * generic post endpoints do not model. Only meaningful when the post
     * belongs to an industry.
     */
    public function isVisibleTo(?User $user): bool
    {
        if ($user instanceof User && (int) $this->user_id === (int) $user->id) {
            return true;
        }

        if ($this->visibility === 'public') {
            return true;
        }

        $industryId = $this->industryLink?->industry_id;

        if ($this->visibility === 'followers' && $industryId) {
            return IndustryFollow::where('industry_id', $industryId)
                ->where('user_id', $user?->id)
                ->exists();
        }

        return false;
    }

    /**
     * Whether the member may read this post and its comments, likes and replies: the
     * company rules for company posts, otherwise the same rules as the feed (connections-only
     * and group posts stay with their audience).
     */
    public function canBeSeenBy(?User $user): bool
    {
        if ($this->isCompanyPost()) {
            return $this->isVisibleTo($user);
        }

        if (! $user instanceof User) {
            return $this->visibility === 'public';
        }

        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    /**
     * Determine whether this post is published on a company page.
     */
    public function isCompanyPost(): bool
    {
        return $this->relationLoaded('industryLink')
            ? $this->industryLink !== null
            : $this->industryLink()->exists();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The mapping row linking this post to a company page, if any.
     */
    public function industryLink(): HasOne
    {
        return $this->hasOne(PostIndustry::class, 'post_id');
    }

    /**
     * The company page(s) this post is published on. A post is limited to one
     * by the unique index on `post_industry.post_id`.
     */
    public function industry(): BelongsToMany
    {
        return $this->belongsToMany(Industry::class, 'post_industry', 'post_id', 'industry_id');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'post_groups');
    }

    /** Members who saved this post. */
    public function saves(): HasMany
    {
        return $this->hasMany(SavedPost::class);
    }

    public function likes(): HasMany
    {
        return $this->hasMany(PostLike::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(PostMedia::class)->orderBy('order');
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new VisiblePostScope);

        static::deleting(function ($post): void {
            $media = $post->relationLoaded('media')
                ? $post->media
                : $post->media()->get();

            $media->each(function ($item): void {
                if ($item->file_path) {
                    Storage::disk('public')->delete($item->file_path);
                }

                $item->delete();
            });

            $comments = $post->relationLoaded('comments')
                ? $post->comments
                : $post->comments()->get();

            $comments->each(function ($comment): void {
                $comment->delete();
            });

            // The mapping is removed explicitly rather than relying on the
            // cascade so that a company page delete, which never loads posts
            // through this hook, cannot leave the post side dangling.
            $post->industryLink()->delete();
        });
    }
}
