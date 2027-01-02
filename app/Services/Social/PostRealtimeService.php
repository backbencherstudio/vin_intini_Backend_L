<?php

declare(strict_types=1);

namespace App\Services\Social;

use App\Events\NewsfeedPostCreated;
use App\Models\Connection;
use App\Models\Group;
use App\Models\Industry;
use App\Models\IndustryFollow;
use App\Models\Post;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserFollow;
use App\Notifications\NewPostCreatedNotification;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class PostRealtimeService
{
    public function dispatchForCreatedPost(
        Post $post,
        User $author,
        ?Industry $industry = null,
    ): void {
        $blockedIds = UserBlock::blockedUserIdsFor((int) $author->id);

        if ($industry instanceof Industry) {
            $followers = $this->eligibleIndustryFollowers($industry, $author, $blockedIds);

            if ($followers->isNotEmpty()) {
                Notification::send($followers, new NewPostCreatedNotification($author, $post, $industry));
            }

            if ($post->visibility === 'public') {
                $this->broadcastFeedEvent($post, $author, [new PrivateChannel('newsfeed')], $industry);
            } elseif ($followers->isNotEmpty()) {
                $this->broadcastToUserIds(
                    $post,
                    $author,
                    $followers->pluck('id')->all(),
                    $industry
                );
            }

            return;
        }

        if ($post->visibility === 'groups') {
            $group = $post->groups()->first();
            if (! $group instanceof Group) {
                return;
            }

            $members = $this->eligibleGroupMembers($group, $author, $blockedIds);

            if ($members->isNotEmpty()) {
                // Members who turned this group's notifications off (group menu) still see the
                // post arrive in their feed, but get no notification for it.
                $notified = $members->filter(fn (User $member): bool => (bool) ($member->pivot->notification_status ?? true));
                if ($notified->isNotEmpty()) {
                    Notification::send($notified, new NewPostCreatedNotification($author, $post, null, $group));
                }
                $this->broadcastToUserIds(
                    $post,
                    $author,
                    $members->pluck('id')->all(),
                    null,
                    (int) $group->id
                );
            }

            return;
        }

        $privacy = $author->profile?->privacy_profile_activity ?? 'everyone';
        if ($privacy === 'nobody') {
            return;
        }

        $connectedFollowers = $this->eligibleConnectedFollowers($author, $blockedIds);

        if ($connectedFollowers->isNotEmpty()) {
            Notification::send($connectedFollowers, new NewPostCreatedNotification($author, $post));
        }

        if ($post->visibility === 'public' && $privacy !== 'only_connected') {
            $this->broadcastFeedEvent($post, $author, [new PrivateChannel('newsfeed')]);
        } elseif ($connectedFollowers->isNotEmpty()) {
            $this->broadcastToUserIds(
                $post,
                $author,
                $connectedFollowers->pluck('id')->all()
            );
        }
    }

    /**
     * @param  list<int>  $blockedIds
     * @return Collection<int, User>
     */
    private function eligibleConnectedFollowers(User $author, array $blockedIds): Collection
    {
        $acceptedConnections = Connection::query()
            ->where('status', Connection::STATUS_ACCEPTED)
            ->where(function ($q) use ($author): void {
                $q->where('sender_id', $author->id)
                    ->orWhere('receiver_id', $author->id);
            })
            ->get(['sender_id', 'receiver_id']);

        $connectedUserIds = $acceptedConnections
            ->map(fn (Connection $connection): int => (int) $connection->sender_id === (int) $author->id
                ? (int) $connection->receiver_id
                : (int) $connection->sender_id)
            ->filter(fn (int $id): bool => $id !== (int) $author->id && ! in_array($id, $blockedIds, true))
            ->unique()
            ->values();

        if ($connectedUserIds->isEmpty()) {
            return collect();
        }

        $followerIds = UserFollow::query()
            ->where('following_id', $author->id)
            ->whereIn('follower_id', $connectedUserIds->all())
            ->pluck('follower_id')
            ->map(fn ($id): int => (int) $id)
            ->values();

        if ($followerIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $followerIds->all())
            ->whereNull('deleted_at')
            ->get();
    }

    /**
     * @param  list<int>  $blockedIds
     * @return Collection<int, User>
     */
    private function eligibleGroupMembers(Group $group, User $author, array $blockedIds): Collection
    {
        return $group->users()
            ->where('users.id', '!=', $author->id)
            ->whereNull('users.deleted_at')
            ->wherePivot('status', '!=', 'banned')
            ->when($blockedIds !== [], fn ($q) => $q->whereNotIn('users.id', $blockedIds))
            ->get();
    }

    /**
     * @param  list<int>  $blockedIds
     * @return Collection<int, User>
     */
    private function eligibleIndustryFollowers(Industry $industry, User $author, array $blockedIds): Collection
    {
        $followerIds = IndustryFollow::query()
            ->where('industry_id', $industry->id)
            ->where('user_id', '!=', $author->id)
            ->when($blockedIds !== [], fn ($q) => $q->whereNotIn('user_id', $blockedIds))
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->values();

        if ($followerIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $followerIds->all())
            ->whereNull('deleted_at')
            ->get();
    }

    /**
     * @param  array<int, int|string>  $userIds
     */
    private function broadcastToUserIds(
        Post $post,
        User $author,
        array $userIds,
        ?Industry $industry = null,
        ?int $groupId = null,
    ): void {
        $uniqueIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($uniqueIds === []) {
            return;
        }

        foreach (array_chunk($uniqueIds, 100) as $batch) {
            $channels = array_map(
                static fn (int $userId): PrivateChannel => new PrivateChannel('App.Models.User.'.$userId),
                $batch
            );
            $this->broadcastFeedEvent($post, $author, $channels, $industry, $groupId);
        }
    }

    /**
     * @param  array<int, Channel>  $channels
     */
    private function broadcastFeedEvent(
        Post $post,
        User $author,
        array $channels,
        ?Industry $industry = null,
        ?int $groupId = null,
    ): void {
        if ($channels === []) {
            return;
        }

        try {
            event(NewsfeedPostCreated::fromPost($post, $author, $channels, $industry, $groupId));
        } catch (\Throwable) {
            // Do not fail post creation if real-time socket server is temporarily unavailable.
        }
    }
}
