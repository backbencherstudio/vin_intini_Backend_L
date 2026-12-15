<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Group;
use App\Models\GroupUser;
use App\Models\Post;
use App\Models\User;
use App\Services\Social\PostFeedPresenter;
use Illuminate\Http\Request;

class TimelineController extends Controller
{
    public function timeline(Request $request, $userId, PostFeedPresenter $presenter)
    {
        $authUser = auth('api')->user();

        $targetUser = User::with('profile:user_id,privacy_profile_activity')
            ->byIdentifier($userId)
            ->first();

        if (! $targetUser || $targetUser->isShieldedFrom($authUser)) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        $actualId = $targetUser->id;
        $isOwnProfile = $authUser->id == $actualId;

        $privacy = $targetUser->profile->privacy_profile_activity ?? 'everyone';
        $relationshipStatus = 'not_connected';

        if ($isOwnProfile) {
            $relationshipStatus = 'connected';
        } else {
            $connection = Connection::where(function ($q) use ($authUser, $actualId): void {
                $q->where(function ($q1) use ($authUser, $actualId): void {
                    $q1->where('sender_id', $authUser->id)->where('receiver_id', $actualId);
                })->orWhere(function ($q2) use ($authUser, $actualId): void {
                    $q2->where('sender_id', $actualId)->where('receiver_id', $authUser->id);
                });
            })->first();

            if ($connection) {
                $relationshipStatus = match ($connection->status) {
                    Connection::STATUS_ACCEPTED => 'connected',
                    Connection::STATUS_PENDING => 'pending',
                    default => 'not_connected',
                };
            }
        }

        $isConnected = $relationshipStatus === 'connected';

        $postsQuery = Post::query()
            ->forUser()
            ->with([
                'user:id,username,first_name,last_name,profile_image,title',
                'media',
                'likes' => function ($q) use ($authUser): void {
                    $q->where('user_id', $authUser->id);
                },
            ])
            ->where('user_id', $actualId);

        $postsQuery->where(function ($query) use ($isOwnProfile, $isConnected, $privacy): void {
            if ($isOwnProfile) {
                $query->whereIn('visibility', ['public', 'connections', 'groups']);
            } else {
                if ($privacy === 'nobody') {
                    $query->whereRaw('1 = 0');
                } elseif ($privacy === 'only_connected') {
                    if ($isConnected) {
                        $query->whereIn('visibility', ['public', 'connections']);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                } else {
                    if ($isConnected) {
                        $query->whereIn('visibility', ['public', 'connections']);
                    } else {
                        $query->where('visibility', 'public');
                    }
                }
            }
        });

        $posts = $postsQuery
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->get('per_page', 10), 1), 50));

        $savedPostIds = $presenter->savedPostIds($authUser, collect($posts->items())->pluck('id'));
        $presenter->primeBadges($posts->items());

        return response()->json([
            'success' => true,
            'message' => 'Timeline fetched successfully',

            'data' => collect($posts->items())->map(fn ($post): array => [
                'id' => $post->id,
                'user' => $post->user,
                'description' => $post->description,
                'visibility' => $post->visibility,
                'who_can_comment' => $post->who_can_comment,
                'total_like' => $post->total_like ?? 0,
                'total_comment' => $post->total_comment ?? 0,
                'liked_by_me' => $post->likes->isNotEmpty(),
                'saved_by_me' => isset($savedPostIds[$post->id]),
                'media' => $post->media,
                'created_at' => $post->created_at,
            ]),

            'meta' => [
                'is_own_profile' => $isOwnProfile,
                'relationship_status' => $relationshipStatus,
            ],

            'pagination' => [
                'current_page' => $posts->currentPage(),
                'per_page' => $posts->perPage(),
                'total' => $posts->total(),
                'last_page' => $posts->lastPage(),
            ],
        ]);
    }

    public function groupPosts(Request $request, $groupId, PostFeedPresenter $presenter)
    {
        $user = auth('api')->user();

        $group = Group::findByIdentifierOrFail($groupId);

        if (! $group->isAvailableTo($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Group not found',
            ], 404);
        }

        $membership = GroupUser::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->first();

        $isCreator = $group->creator_id === $user->id;

        $isMember = $isCreator || ($membership && $membership->status !== 'banned');

        if ($group->type === 'private' && ! $isMember) {
            return response()->json([
                'success' => false,
                'message' => 'This group is private',
            ], 403);
        }

        if (! $isCreator && $membership && $membership->status === 'banned') {
            return response()->json([
                'success' => false,
                'message' => 'You are banned from this group',
            ], 403);
        }

        $relationships = Connection::where(function ($q) use ($user): void {
            $q->where('sender_id', $user->id)
                ->orWhere('receiver_id', $user->id);
        })->get();

        $relationshipMap = [];

        foreach ($relationships as $connection) {

            $otherUserId = $connection->sender_id === $user->id
                ? $connection->receiver_id
                : $connection->sender_id;

            $relationshipMap[$otherUserId] = $connection->status;
        }

        $posts = Post::query()
            ->with([
                'user:id,username,first_name,last_name,profile_image,title',
                'media',
                'groups:id,name',
                'likes' => function ($q) use ($user): void {
                    $q->where('user_id', $user->id);
                },
            ])
            ->where('visibility', 'groups')
            ->whereHas('groups', function ($q) use ($group): void {
                $q->where('groups.id', $group->id);
            })
            ->latest()
            ->paginate(min(max((int) $request->get('per_page', 10), 1), 50));

        $savedPostIds = $presenter->savedPostIds($user, collect($posts->items())->pluck('id'));
        $presenter->primeBadges($posts->items());

        return response()->json([
            'success' => true,
            'message' => 'Group posts fetched successfully',

            'data' => collect($posts->items())->map(function ($post) use (
                $user,
                $relationshipMap,
                $savedPostIds
            ): array {

                if ($post->user_id === $user->id) {
                    $relationshipStatus = 'connected';
                } else {

                    $status = $relationshipMap[$post->user_id] ?? null;

                    $relationshipStatus = match ($status) {
                        Connection::STATUS_ACCEPTED => 'connected',
                        Connection::STATUS_PENDING => 'pending',
                        default => 'not_connected',
                    };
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

                    'media' => $post->media,
                    'groups' => $post->groups,
                    'created_at' => $post->created_at,

                    'can_edit' => $post->user_id === $user->id,
                    'can_delete' => $post->user_id === $user->id,

                    'relationship_status' => $relationshipStatus,
                ];
            }),

            'meta' => [
                'group_id' => $group->id,
                'group_type' => $group->type,
                'is_creator' => $isCreator,
                'is_member' => $isMember,
            ],

            'pagination' => [
                'current_page' => $posts->currentPage(),
                'per_page' => $posts->perPage(),
                'total' => $posts->total(),
                'last_page' => $posts->lastPage(),
            ],
        ]);
    }
}
