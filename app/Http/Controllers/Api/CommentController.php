<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Connection;
use App\Models\IndustryFollow;
use App\Models\Post;
use App\Models\Reply;
use App\Models\User;
use App\Services\Social\CommentService;
use App\Services\Social\VerifiedBadges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CommentController extends Controller
{
    public function comment(Request $request, $postId, CommentService $commentService)
    {
        $request->validate([
            'comment' => 'nullable|string|max:1000|required_without:image',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|required_without:comment',
            'parent_id' => 'nullable|integer',
            'reply_to_user_id' => 'nullable|integer',
            'reply_to_reply_id' => 'nullable|integer',
        ]);

        $user = auth('api')->user();

        $post = Post::with(['user' => fn ($q) => $q->withTrashed(), 'industryLink'])->find($postId);

        if (! $post) {
            return response()->json([
                'success' => false,
                'code' => 'POST_DELETED',
                'message' => 'This post is no longer available because it was deleted.',
            ], 404);
        }

        if (! $post->user || $post->user->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'This post is no longer available.',
            ], 404);
        }

        if (! $post->canBeSeenBy($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to comment on this post',
            ], 403);
        }

        if ($post->who_can_comment === 'no_one') {
            return response()->json(['success' => false, 'message' => 'Comments are disabled for this post'], 403);
        }

        $post->loadMissing('industryLink.industry');
        $company = $post->industryLink?->industry;
        $isPostCompanyOwner = $company && (int) $company->created_by === $user->id;

        if ($post->who_can_comment === 'connections') {
            if ($post->isCompanyPost()) {
                $isFollower = $company && IndustryFollow::where('industry_id', $company->id)
                    ->where('user_id', $user->id)
                    ->exists();

                if (! $isFollower && ! $isPostCompanyOwner && $user->id !== $post->user_id) {
                    return response()->json(['success' => false, 'message' => 'Only followers can comment on this post'], 403);
                }
            } elseif ($post->visibility === 'groups') {
                $isGroupMember = $post->groups()
                    ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
                    ->exists();

                if (! $isGroupMember && $user->id !== $post->user_id) {
                    return response()->json(['success' => false, 'message' => 'Only group members can comment on this post'], 403);
                }
            } else {
                $isConnected = Connection::where('status', Connection::STATUS_ACCEPTED)
                    ->where(function ($q) use ($user, $post): void {
                        $q->where(function ($q1) use ($user, $post): void {
                            $q1->where('sender_id', $user->id)
                                ->where('receiver_id', $post->user_id);
                        })->orWhere(function ($q2) use ($user, $post): void {
                            $q2->where('sender_id', $post->user_id)
                                ->where('receiver_id', $user->id);
                        });
                    })->exists();

                if (! $isConnected && $user->id !== $post->user_id) {
                    return response()->json(['success' => false, 'message' => 'Only connections can comment on this post'], 403);
                }
            }
        }

        $actingIndustryId = null;
        if ($request->boolean('as_company')) {
            if (! $isPostCompanyOwner) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to comment on behalf of this company.',
                ], 403);
            }

            $actingIndustryId = $company->id;
        }

        $parentComment = null;
        if ($request->filled('parent_id')) {
            $parentComment = Comment::with(['user' => fn ($q) => $q->withTrashed()])
                ->where('id', $request->parent_id)
                ->where('post_id', $post->id)
                ->first();

            if (! $parentComment) {
                return response()->json([
                    'success' => false,
                    'code' => 'PARENT_COMMENT_DELETED',
                    'message' => 'This comment is no longer available because it was deleted.',
                ], 404);
            }

            if (! $parentComment->user || $parentComment->user->trashed()) {
                return response()->json([
                    'success' => false,
                    'code' => 'PARENT_COMMENT_DELETED',
                    'message' => 'This comment is no longer available.',
                ], 404);
            }

            if ($request->filled('reply_to_reply_id')) {
                $targetReplyExists = Reply::where('id', $request->reply_to_reply_id)
                    ->where('comment_id', $parentComment->id)
                    ->exists();

                if (! $targetReplyExists) {
                    return response()->json([
                        'success' => false,
                        'code' => 'TARGET_REPLY_DELETED',
                        'message' => 'The reply you are replying to is no longer available because it was deleted.',
                    ], 404);
                }
            }
        }

        // The person replied to is worked out here, not taken from the client: an arbitrary
        // reply_to_user_id let anyone send any member a "replied to your comment" alert.
        $replyToUserId = null;
        if ($parentComment) {
            $targetReplyAuthorId = $request->filled('reply_to_reply_id')
                ? Reply::where('id', $request->reply_to_reply_id)->where('comment_id', $parentComment->id)->value('user_id')
                : null;
            $replyToUserId = $targetReplyAuthorId ?: $parentComment->user_id;
        }
        if ($replyToUserId && ! User::where('id', $replyToUserId)->whereNull('deleted_at')->exists()) {
            $replyToUserId = null;
        }

        try {
            $result = $commentService->addComment(
                $user,
                $post,
                [
                    'comment' => $request->comment ?? null,
                    'reply_to_user_id' => $replyToUserId,
                    'reply_to_reply_id' => $request->reply_to_reply_id ?? null,
                ],
                $request->file('image'),
                $parentComment,
                $actingIndustryId
            );

            if ($result['is_reply']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Reply added',
                    'data' => $result['comment'],
                    'total_reply' => $result['total_reply'],
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Comment added',
                'data' => $result['comment'],
                'total_comment' => $result['total_comment'],
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function commentList(Request $request, $postId)
    {
        $perPage = min(max((int) $request->get('per_page', 10), 1), 50);
        $targetCommentId = $request->query('target_comment_id');
        $user = auth('api')->user();

        $post = Post::with(['user' => fn ($q) => $q->withTrashed(), 'industryLink'])->findOrFail($postId);

        if (! $post->canBeSeenBy($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to view comments on this post',
            ], 403);
        }

        $query = Comment::with([
            'user:id,username,title,first_name,last_name,profile_image',
            'industry:id,created_by,name,slug,tagline,logo',
            'post',
        ])
            ->whereHas('user', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->withExists(['likes as liked_by_me' => fn ($q) => $q->where('user_id', $user->id)])
            ->where('post_id', $postId);

        if ($targetCommentId && is_numeric($targetCommentId)) {
            $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [(int) $targetCommentId]);
        }

        $comments = $query->latest()
            ->paginate($perPage);

        app(VerifiedBadges::class)->prime(collect($comments->items())->pluck('user_id'));
        $data = collect($comments->items())->map(function ($comment) use ($user): ?array {
            if (! $comment->user) {
                return null;
            }

            $canDelete = ($comment->user_id === $user->id || $comment->post->user_id === $user->id);
            $isCompany = (bool) $comment->industry_id;
            $industry = $isCompany ? $comment->industry : null;

            return [
                'id' => $comment->id,
                'comment' => $comment->comment ?? null,
                'image_url' => $comment->image_url ?? null,
                'industry_id' => $comment->industry_id,
                'is_company_comment' => $isCompany,
                'user' => $isCompany && $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'username' => $industry->slug,
                    'title' => $industry->tagline,
                    'profile_image' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                    'is_company' => true,
                ] : [
                    'id' => $comment->user->id,
                    'name' => trim($comment->user->first_name.' '.$comment->user->last_name),
                    'username' => $comment->user->username,
                    'title' => $comment->user->title,
                    'profile_image' => $comment->user->profile_image_url,
                    'has_verified_badge' => (bool) $comment->user?->has_verified_badge,
                    'is_company' => false,
                ],
                'industry' => $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'slug' => $industry->slug,
                    'tagline' => $industry->tagline,
                    'logo' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                ] : null,
                'like_count' => (int) $comment->like_count,
                'liked_by_me' => (bool) $comment->liked_by_me,
                'replies_count' => (int) $comment->reply_count,
                'comment_time' => $comment->created_at,
                'can_delete' => $canDelete,
            ];
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => 'Comment list',
            'data' => $data,
            'pagination' => [
                'current_page' => $comments->currentPage(),
                'per_page' => $comments->perPage(),
                'total' => $comments->total(),
                'last_page' => $comments->lastPage(),
            ],
        ]);
    }

    public function replyList(Request $request, $commentId)
    {
        $perPage = min(max((int) $request->get('per_page', 10), 1), 50);
        $targetReplyId = $request->query('target_reply_id');
        $user = auth('api')->user();

        $parentComment = Comment::find($commentId);
        if (! $parentComment) {
            return response()->json([
                'status' => false,
                'message' => 'This comment has been deleted.',
                'data' => [],
            ], 404);
        }

        if (($error = $this->denyWhenParentPostHidden($user, $parentComment->post_id)) instanceof JsonResponse) {
            return $error;
        }

        $query = Reply::with([
            'user:id,username,title,first_name,last_name,profile_image',
            'industry:id,created_by,name,slug,tagline,logo',
            'comment.post',
            'replyToUser:id,username,first_name,last_name,is_suspended',
        ])
            ->whereHas('user', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->withExists(['likes as liked_by_me' => fn ($q) => $q->where('user_id', $user->id)])
            ->where('comment_id', $commentId);

        // Replies within a comment thread are ordered in threaded hierarchy:
        // root replies are ordered chronologically, each immediately followed by its sub-replies
        $rawReplies = $query->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $replyMap = $rawReplies->keyBy('id');
        $rootReplies = collect();
        $childrenMap = [];

        foreach ($rawReplies as $r) {
            $parentId = $r->reply_to_reply_id;
            if ($parentId && $replyMap->has($parentId)) {
                $curr = $parentId;
                $visited = [$curr => true];
                while ($replyMap->has($curr) && $replyMap->get($curr)->reply_to_reply_id && $replyMap->has($replyMap->get($curr)->reply_to_reply_id)) {
                    $next = $replyMap->get($curr)->reply_to_reply_id;
                    if (isset($visited[$next])) {
                        break;
                    }
                    $visited[$next] = true;
                    $curr = $next;
                }
                $childrenMap[$curr][] = $r;
            } else {
                $rootReplies->push($r);
            }
        }

        $orderedReplies = collect();
        foreach ($rootReplies as $root) {
            $orderedReplies->push($root);
            if (! empty($childrenMap[$root->id])) {
                foreach ($childrenMap[$root->id] as $child) {
                    $orderedReplies->push($child);
                }
            }
        }

        if ($targetReplyId && is_numeric($targetReplyId)) {
            $targetIndex = $orderedReplies->search(fn ($item) => (int) $item->id === (int) $targetReplyId);
            if ($targetIndex !== false && ($targetIndex + 1) > $perPage) {
                $perPage = max((int) $perPage, $targetIndex + 5);
            }
        }

        $total = $orderedReplies->count();
        $currentPage = max(1, (int) $request->get('page', 1));
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
        $pagedItems = $orderedReplies->slice(($currentPage - 1) * $perPage, $perPage)->values();

        app(VerifiedBadges::class)->prime($pagedItems->pluck('user_id'));
        $data = $pagedItems->map(function ($reply) use ($user): ?array {
            if (! $reply->user) {
                return null;
            }

            $canDelete = ($reply->user_id === $user->id || $reply->comment->user_id === $user->id || $reply->comment->post->user_id === $user->id);
            $isCompany = (bool) $reply->industry_id;
            $industry = $isCompany ? $reply->industry : null;

            $replyToUser = null;
            if ($reply->replyToUser && $reply->replyToUser->isVisibleToMembers()) {
                $replyToUser = [
                    'id' => $reply->replyToUser->id,
                    'name' => trim($reply->replyToUser->first_name.' '.$reply->replyToUser->last_name),
                    'username' => $reply->replyToUser->username,
                ];
            }

            return [
                'id' => $reply->id,
                'reply' => $reply->reply ?? null,
                'image_url' => $reply->image_url ?? null,
                'industry_id' => $reply->industry_id,
                'reply_to_user_id' => $reply->reply_to_user_id,
                'reply_to_reply_id' => $reply->reply_to_reply_id,
                'reply_to_user' => $replyToUser,
                'is_company_reply' => $isCompany,
                'user' => $isCompany && $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'username' => $industry->slug,
                    'title' => $industry->tagline,
                    'profile_image' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                    'is_company' => true,
                ] : [
                    'id' => $reply->user->id,
                    'name' => trim($reply->user->first_name.' '.$reply->user->last_name),
                    'username' => $reply->user->username,
                    'title' => $reply->user->title,
                    'profile_image' => $reply->user->profile_image_url,
                    'has_verified_badge' => (bool) $reply->user?->has_verified_badge,
                    'is_company' => false,
                ],
                'industry' => $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'slug' => $industry->slug,
                    'tagline' => $industry->tagline,
                    'logo' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                ] : null,
                'like_count' => (int) $reply->like_count,
                'liked_by_me' => (bool) $reply->liked_by_me,
                'reply_time' => $reply->created_at,
                'can_delete' => $canDelete,
            ];
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => 'Reply list',
            'data' => $data,
            'pagination' => [
                'current_page' => $currentPage,
                'per_page' => (int) $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    public function deleteComment($commentId)
    {
        $user = auth('api')->user();
        $comment = Comment::with(['post', 'replies'])->findOrFail($commentId);

        if ($comment->user_id !== $user->id && $comment->post->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to delete this comment'], 403);
        }

        DB::beginTransaction();
        try {
            foreach ($comment->replies as $reply) {
                if ($reply->image) {
                    Storage::disk('public')->delete($reply->image);
                }
                $reply->delete();
            }

            if ($comment->image) {
                Storage::disk('public')->delete($comment->image);
            }

            $totalDecrease = 1 + $comment->replies()->count();
            $comment->post->decrement('total_comment', $totalDecrease);
            $comment->delete();

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Comment deleted successfully']);
        } catch (\Throwable) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function deleteReply($replyId)
    {
        $user = auth('api')->user();
        $reply = Reply::with(['comment.post'])->findOrFail($replyId);
        $comment = $reply->comment;

        if ($reply->user_id !== $user->id && $comment->user_id !== $user->id && $reply->comment->post->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to delete this reply'], 403);
        }

        DB::beginTransaction();
        try {
            if ($reply->image) {
                Storage::disk('public')->delete($reply->image);
            }
            $reply->delete();

            if ($comment->reply_count > 0) {
                $comment->decrement('reply_count');
                $comment->refresh();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Reply deleted successfully',
                'total_reply' => (int) $comment->reply_count,
            ]);
        } catch (\Throwable) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => 'Something went wrong'], 500);
        }
    }

    public function myComments(Request $request)
    {
        $user = auth('api')->user();

        $comments = Comment::with([
            'post:id,user_id,description',
            'post.user' => fn ($q) => $q->withTrashed()->select('id', 'first_name', 'last_name'),
        ])
            ->where('user_id', $user->id)
            ->whereHas('post.user', fn ($q) => $q->whereNull('deleted_at'))
            ->latest()
            ->paginate(min(max((int) $request->get('per_page', 10), 1), 50));

        $data = collect($comments->items())->map(function ($comment): ?array {
            if (! $comment->post || ! $comment->post->user) {
                return null;
            }

            return [
                'id' => $comment->id,
                'comment' => $comment->comment,
                'post' => [
                    'id' => $comment->post->id,
                    'description' => $comment->post->description,
                    'posted_by' => [
                        'id' => $comment->post->user->id,
                        'name' => trim($comment->post->user->first_name.' '.$comment->post->user->last_name),
                    ],
                ],
                'comment_time' => $comment->created_at,
            ];
        })->filter()->values();

        return response()->json([
            'status' => true,
            'message' => 'My comment list retrieved successfully',
            'data' => $data,
            'pagination' => [
                'current_page' => $comments->currentPage(),
                'per_page' => $comments->perPage(),
                'total' => $comments->total(),
                'last_page' => $comments->lastPage(),
            ],
        ]);
    }

    /**
     * Locate and check whether a targeted comment or reply exists or has been deleted.
     */
    public function checkTarget(Request $request): JsonResponse
    {
        $postId = $request->query('post_id');
        $commentId = $request->query('comment_id');
        $replyId = $request->query('reply_id');

        // Check reply if reply_id provided
        if ($replyId && is_numeric($replyId)) {
            $reply = Reply::with(['comment', 'user'])->find((int) $replyId);
            if (! $reply || ($reply->user && $reply->user->trashed())) {
                return response()->json([
                    'success' => true,
                    'exists' => false,
                    'type' => 'reply',
                    'message' => 'This reply has been deleted.',
                ]);
            }

            if (! $reply->comment) {
                return response()->json([
                    'success' => true,
                    'exists' => false,
                    'type' => 'comment',
                    'message' => 'The parent comment for this reply has been deleted.',
                ]);
            }

            return response()->json([
                'success' => true,
                'exists' => true,
                'type' => 'reply',
                'reply_id' => $reply->id,
                'comment_id' => $reply->comment_id,
                'post_id' => $reply->post_id ?? $reply->comment?->post_id,
            ]);
        }

        // Check comment if comment_id provided
        if ($commentId && is_numeric($commentId)) {
            $commentQuery = Comment::with(['user'])->where('id', (int) $commentId);
            if ($postId && is_numeric($postId)) {
                $commentQuery->where('post_id', (int) $postId);
            }
            $comment = $commentQuery->first();
            if ($comment && (! $comment->user || ! $comment->user->trashed())) {
                return response()->json([
                    'success' => true,
                    'exists' => true,
                    'type' => 'comment',
                    'comment_id' => $comment->id,
                    'post_id' => $comment->post_id,
                ]);
            }

            // Check if commentId was actually a replyId from legacy notification
            $replyQuery = Reply::with(['comment', 'user'])->where('id', (int) $commentId);
            if ($postId && is_numeric($postId)) {
                $replyQuery->where(function ($q) use ($postId): void {
                    $q->where('post_id', (int) $postId)
                        ->orWhereHas('comment', fn ($cq) => $cq->where('post_id', (int) $postId));
                });
            }
            $legacyReply = $replyQuery->first();
            if ($legacyReply && $legacyReply->comment && (! $legacyReply->user || ! $legacyReply->user->trashed())) {
                return response()->json([
                    'success' => true,
                    'exists' => true,
                    'type' => 'reply',
                    'reply_id' => $legacyReply->id,
                    'comment_id' => $legacyReply->comment_id,
                    'post_id' => $legacyReply->post_id ?? $legacyReply->comment?->post_id,
                ]);
            }

            return response()->json([
                'success' => true,
                'exists' => false,
                'type' => 'comment',
                'message' => 'This comment has been deleted.',
            ]);
        }

        return response()->json([
            'success' => true,
            'exists' => true,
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
