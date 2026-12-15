<?php

namespace App\Services\Social;

use App\Models\Connection;
use App\Models\IndustryFollow;
use App\Models\Post;
use App\Models\SavedPost;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Turns posts into the cards the feeds show (newsfeed, saved posts), as seen by one member.
 */
class PostFeedPresenter
{
    /** Relations a feed card needs; eager load them with these constraints. */
    public static function relations(User $user): array
    {
        return [
            'user:id,username,first_name,last_name,profile_image,title',
            'user.profile:user_id,privacy_profile_activity',
            'media',
            'groups:id,name,logo',
            'industryLink:id,post_id,industry_id', 'industryLink.industry:id,created_by,name,slug,tagline,logo',
            'likes' => function ($q) use ($user): void {
                $q->where('user_id', $user->id);
            },
        ];
    }

    /**
     * What the cards need to know about the member: their connections, the groups they run and
     * the industries they follow.
     *
     * @return array{relationshipMap: array<int, string>, adminGroupIds: array<int, int>, followedIndustryIds: Collection<int, int>}
     */
    public function viewerContext(User $user, ?array $relationshipMap = null): array
    {
        if ($relationshipMap === null) {
            $relationshipMap = [];

            Connection::where(fn ($q) => $q->where('sender_id', $user->id)->orWhere('receiver_id', $user->id))
                ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at'))
                ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at'))
                ->get()
                ->each(function (Connection $connection) use ($user, &$relationshipMap): void {
                    $otherUserId = $connection->sender_id == $user->id ? $connection->receiver_id : $connection->sender_id;
                    $relationshipMap[$otherUserId] = $connection->status;
                });
        }

        return [
            'relationshipMap' => $relationshipMap,
            'adminGroupIds' => $user->groups()->wherePivot('role', 'admin')->pluck('groups.id')->toArray(),
            'followedIndustryIds' => IndustryFollow::where('user_id', $user->id)->pluck('industry_id')->flip(),
        ];
    }

    /**
     * Which of these posts the member saved, keyed by post id.
     *
     * @param  iterable<int, int|string>  $postIds
     * @return array<int, true>
     */
    public function savedPostIds(User $user, iterable $postIds): array
    {
        $ids = collect($postIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return SavedPost::where('user_id', $user->id)
            ->whereIn('post_id', $ids)
            ->pluck('post_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    /**
     * @param  array{relationshipMap: array<int, string>, adminGroupIds: array<int, int>, followedIndustryIds: Collection<int, int>}  $context
     * @param  array<int, true>  $savedPostIds
     */
    /**
     * Answer the verified badge for a page of post authors and industry owners at once.
     *
     * @param  iterable<Post>  $posts
     */
    public function primeBadges(iterable $posts): void
    {
        $posts = collect($posts);

        app(VerifiedBadges::class)->prime(
            $posts->pluck('user_id')->merge($posts->map(fn (Post $post) => $post->industryLink?->industry?->created_by))
        );
    }

    public function present(Post $post, User $user, array $context, array $savedPostIds): ?array
    {
        if (! $post->user) {
            return null;
        }

        $canEdit = ($post->user_id === $user->id);
        $canDelete = ($post->user_id === $user->id);

        if (! $canDelete) {
            foreach ($post->groups as $group) {
                if (in_array($group->id, $context['adminGroupIds'])) {
                    $canDelete = true;
                    break;
                }
            }
        }

        if ($post->user_id === $user->id) {
            $relationshipStatus = 'connected';
        } else {
            $status = $context['relationshipMap'][$post->user_id] ?? null;
            $relationshipStatus = match ($status) {
                Connection::STATUS_ACCEPTED => 'connected',
                Connection::STATUS_PENDING => 'pending',
                default => 'not_connected',
            };
        }

        $industry = $post->industryLink?->industry;
        $industryData = null;
        if ($industry) {
            $industryData = [
                'id' => $industry->id,
                'name' => $industry->name,
                'slug' => $industry->slug,
                'tagline' => $industry->tagline,
                'logo' => $industry->logo,
                'has_verified_badge' => (bool) $industry?->has_verified_badge,
                'is_following' => isset($context['followedIndustryIds'][$industry->id]),
            ];
        }

        return [
            'id' => $post->id,
            'user' => $post->user,
            'description' => $post->description,
            'visibility' => $post->visibility,
            'who_can_comment' => $post->who_can_comment,
            'total_like' => $post->total_like ?? 0,
            'total_comment' => $post->total_comment ?? 0,
            'liked_by_me' => $post->likes->isNotEmpty(),
            'saved_by_me' => isset($savedPostIds[$post->id]),
            'relationship_status' => $relationshipStatus,
            'media' => $post->media,
            'group' => $post->groups->first(),
            'industry' => $industryData,
            'created_at' => $post->created_at,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
        ];
    }
}
