<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\CommentLike;
use App\Models\Connection;
use App\Models\GroupUser;
use App\Models\Post;
use App\Models\PostLike;
use App\Models\Reply;
use App\Models\ReplyLike;
use App\Models\User;
use App\Notifications\CommentLikedNotification;
use App\Notifications\PostLikedNotification;
use App\Notifications\ReplyLikedNotification;
use App\Services\Social\VerifiedBadges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class LikeController extends Controller
{
    public function toggleLike(Request $request, $postId)
    {
        $user = auth('api')->user();

        $post = Post::with(['user' => fn ($q) => $q->withTrashed(), 'groups', 'industryLink'])->findOrFail($postId);

        if (! $post->user || $post->user->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'This post is no longer available.',
            ], 404);
        }

        if ($post->visibility === 'connections') {
            $isConnected = Connection::where('status', Connection::STATUS_ACCEPTED)
                ->where(function ($q) use ($user, $post): void {
                    $q->where(function ($q1) use ($user, $post): void {
                        $q1->where('sender_id', $user->id)
                            ->where('receiver_id', $post->user_id);
                    })->orWhere(function ($q2) use ($user, $post): void {
                        $q2->where('sender_id', $post->user_id)
                            ->where('receiver_id', $user->id);
                    });
                })
                ->exists();

            if (! $isConnected) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not connected to like this post',
                ], 403);
            }
        }

        if ($post->visibility === 'groups') {
            $group = $post->groups->first();
            if (! $group) {
                return response()->json(['success' => false, 'message' => 'Invalid group post'], 400);
            }

            if ($group->type === 'private') {
                $isMember = GroupUser::where('user_id', $user->id)
                    ->where('group_id', $group->id)
                    ->exists();

                if (! $isMember) {
                    return response()->json(['success' => false, 'message' => 'You are not a member of this group'], 403);
                }
            }
        }

        if (! $post->canBeSeenBy($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to interact with this post',
            ], 403);
        }

        DB::beginTransaction();
        try {
            $post = Post::with('user')->where('id', $postId)->lockForUpdate()->firstOrFail();
            $existingLike = $post->likes()->where('user_id', $user->id)->first();

            if ($existingLike) {
                $existingLike->delete();
                $post->decrement('total_like');
                $post->refresh();

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Post unliked',
                    'liked' => false,
                    'liked_by_me' => false,
                    'total_like' => $post->total_like,
                ]);
            }

            PostLike::create(['post_id' => $post->id, 'user_id' => $user->id]);
            $post->increment('total_like');
            $post->refresh();

            DB::commit();

            // One alert per liker and post: unlike-then-like must not ring the author's bell again.
            $alertKey = "post-like-alert:{$post->id}:{$user->id}";
            if ($post->user_id !== $user->id && $post->user && ! $post->user->trashed() && Cache::add($alertKey, true, now()->addMonth())) {
                $post->user->notify(new PostLikedNotification($user, $post));
            }

            return response()->json([
                'success' => true,
                'message' => 'Post liked',
                'liked' => true,
                'liked_by_me' => true,
                'total_like' => $post->total_like,
            ]);
        } catch (\Throwable) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function likedList(Request $request, $postId)
    {
        $perPage = max(1, min((int) $request->input('per_page', 10), 50));
        $search = trim((string) $request->input('search', ''));

        $post = Post::with('industryLink')->findOrFail($postId);

        if (! $post->canBeSeenBy(auth('api')->user())) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to view likes on this post',
            ], 403);
        }

        $query = PostLike::with([
            'user:id,username,first_name,last_name,title,profile_image',
            'user.profile:user_id,profession',
        ])
            ->where('post_id', $postId)
            ->whereHas('user', function ($q) use ($search): void {
                $q->whereNull('deleted_at')->visibleToMembers();
                $this->applyLikedUserSearch($q, $search);
            });

        $this->orderViewerFirst($query);

        return $this->formatLikedUsersResponse($query->paginate($perPage), 'Liked users list');
    }

    public function likeComment($commentId)
    {
        $user = auth('api')->user();
        $comment = Comment::find($commentId);
        if (! $comment) {
            return response()->json([
                'success' => false,
                'code' => 'COMMENT_DELETED',
                'message' => 'This comment is no longer available because it was deleted.',
            ], 404);
        }

        if (($error = $this->denyWhenParentPostHidden($user, $comment->post_id)) instanceof JsonResponse) {
            return $error;
        }

        try {
            $created = CommentLike::firstOrCreate([
                'comment_id' => $comment->id,
                'user_id' => $user->id,
            ]);

            if ($created->wasRecentlyCreated) {
                $comment->increment('like_count');
                $comment->refresh();

                if ($comment->user_id != $user->id) {
                    $commentOwner = User::find($comment->user_id);
                    if ($commentOwner && ! $commentOwner->trashed()) {
                        $commentOwner->notify(new CommentLikedNotification($user, $comment));
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Comment liked',
                    'liked' => true,
                    'like_count' => (int) $comment->like_count,
                ]);
            }

            CommentLike::where(['comment_id' => $comment->id, 'user_id' => $user->id])->delete();
            if ($comment->like_count > 0) {
                $comment->decrement('like_count');
                $comment->refresh();
            }

            return response()->json([
                'success' => true,
                'message' => 'Comment unliked',
                'liked' => false,
                'like_count' => (int) $comment->like_count,
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function likeReply($replyId)
    {
        $user = auth('api')->user();
        $reply = Reply::find($replyId);
        if (! $reply) {
            return response()->json([
                'success' => false,
                'code' => 'REPLY_DELETED',
                'message' => 'This reply is no longer available because it was deleted.',
            ], 404);
        }

        if (($error = $this->denyWhenParentPostHidden($user, $reply->post_id)) instanceof JsonResponse) {
            return $error;
        }

        try {
            $created = ReplyLike::firstOrCreate([
                'reply_id' => $reply->id,
                'user_id' => $user->id,
            ]);

            if ($created->wasRecentlyCreated) {
                $reply->increment('like_count');
                $reply->refresh();

                if ($reply->user_id != $user->id) {
                    $replyOwner = User::find($reply->user_id);
                    if ($replyOwner && ! $replyOwner->trashed()) {
                        $replyOwner->notify(new ReplyLikedNotification($user, $reply));
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Reply liked',
                    'liked' => true,
                    'like_count' => (int) $reply->like_count,
                ]);
            }

            ReplyLike::where(['reply_id' => $reply->id, 'user_id' => $user->id])->delete();
            if ($reply->like_count > 0) {
                $reply->decrement('like_count');
                $reply->refresh();
            }

            return response()->json([
                'success' => true,
                'message' => 'Reply unliked',
                'liked' => false,
                'like_count' => (int) $reply->like_count,
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function commentLikedList(Request $request, $commentId)
    {
        $perPage = max(1, min((int) $request->input('per_page', 10), 50));
        $search = trim((string) $request->input('search', ''));

        if (($error = $this->denyWhenParentPostHidden(auth('api')->user(), Comment::findOrFail($commentId)->post_id)) instanceof JsonResponse) {
            return $error;
        }

        $query = CommentLike::with([
            'user:id,username,first_name,last_name,title,profile_image',
            'user.profile:user_id,profession',
        ])
            ->where('comment_id', $commentId)
            ->whereHas('user', function ($q) use ($search): void {
                $q->whereNull('deleted_at')->visibleToMembers();
                $this->applyLikedUserSearch($q, $search);
            });

        $this->orderViewerFirst($query);

        return $this->formatLikedUsersResponse($query->paginate($perPage), 'Comment liked users list');
    }

    public function replyLikedList(Request $request, $replyId)
    {
        $perPage = max(1, min((int) $request->input('per_page', 10), 50));
        $search = trim((string) $request->input('search', ''));

        if (($error = $this->denyWhenParentPostHidden(auth('api')->user(), Reply::findOrFail($replyId)->post_id)) instanceof JsonResponse) {
            return $error;
        }

        $query = ReplyLike::with([
            'user:id,username,first_name,last_name,title,profile_image',
            'user.profile:user_id,profession',
        ])
            ->where('reply_id', $replyId)
            ->whereHas('user', function ($q) use ($search): void {
                $q->whereNull('deleted_at')->visibleToMembers();
                $this->applyLikedUserSearch($q, $search);
            });

        $this->orderViewerFirst($query);

        return $this->formatLikedUsersResponse($query->paginate($perPage), 'Reply liked users list');
    }

    /**
     * The viewer's own like always heads the list; everyone else follows newest first.
     */
    private function orderViewerFirst($query): void
    {
        $viewerId = (int) auth('api')->id();

        $query->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$viewerId])
            ->latest()
            ->orderByDesc('id');
    }

    private function applyLikedUserSearch($query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function ($sub) use ($search): void {
            $sub->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('username', 'like', "%{$search}%")
                ->orWhere('title', 'like', "%{$search}%");
        });
    }

    private function formatLikedUsersResponse($likes, string $message): JsonResponse
    {
        $viewer = auth('api')->user();
        $userIds = collect($likes->items())
            ->pluck('user.id')
            ->filter()
            ->unique()
            ->values()
            ->all();
        app(VerifiedBadges::class)->prime($userIds);

        $connectionMap = [];
        if ($viewer && $userIds !== []) {
            $connections = Connection::query()
                ->where(function ($q) use ($viewer, $userIds): void {
                    $q->where('sender_id', $viewer->id)->whereIn('receiver_id', $userIds);
                })
                ->orWhere(function ($q) use ($viewer, $userIds): void {
                    $q->where('receiver_id', $viewer->id)->whereIn('sender_id', $userIds);
                })
                ->get(['sender_id', 'receiver_id', 'status']);

            foreach ($connections as $connection) {
                $otherId = (int) $connection->sender_id === (int) $viewer->id
                    ? (int) $connection->receiver_id
                    : (int) $connection->sender_id;
                $connectionMap[$otherId] = $connection->status;
            }
        }

        $users = collect($likes->items())->map(function ($like) use ($viewer, $connectionMap): ?array {
            $likeUser = $like->user;
            if (! $likeUser) {
                return null;
            }

            $isSelf = $viewer !== null && (int) $likeUser->id === (int) $viewer->id;
            if ($isSelf) {
                $relationshipStatus = 'self';
            } else {
                $status = $connectionMap[(int) $likeUser->id] ?? null;
                $relationshipStatus = match ($status) {
                    Connection::STATUS_ACCEPTED => 'connected',
                    Connection::STATUS_PENDING => 'pending',
                    default => 'not_connected',
                };
            }

            $professionList = $likeUser->profile?->profession;
            $headline = $likeUser->title
                ?: (is_array($professionList) && $professionList !== []
                    ? implode(', ', array_filter($professionList))
                    : null);

            return [
                'id' => $likeUser->id,
                'username' => $likeUser->username,
                'name' => trim(($likeUser->first_name ?? '').' '.($likeUser->last_name ?? '')),
                'title' => $headline,
                'profile_image' => $likeUser->profile_image_url,
                'has_verified_badge' => (bool) $likeUser?->has_verified_badge,
                'is_self' => $isSelf,
                'relationship_status' => $relationshipStatus,
                'liked_at' => $like->created_at?->diffForHumans(),
            ];
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $users,
            'pagination' => [
                'current_page' => $likes->currentPage(),
                'per_page' => $likes->perPage(),
                'total' => $likes->total(),
                'last_page' => $likes->lastPage(),
            ],
        ]);
    }

    /**
     * Company comments and replies live in the shared tables, so the generic
     * comment and reply endpoints must honour company post visibility too.
     */
    private function denyWhenParentPostHidden(?User $user, ?int $postId): ?JsonResponse
    {
        if (! $postId) {
            return null;
        }

        $post = Post::with('industryLink')->find($postId);

        if ($post && ! $post->canBeSeenBy($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to interact with this post',
            ], 403);
        }

        return null;
    }
}
