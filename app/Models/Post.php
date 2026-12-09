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
